<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Http\Middleware\BodaApplicant;
use App\Models\Boda\BodaApplicantToken;
use App\Models\Boda\BodaApplication;
use App\Services\Boda\Onboarding\ApplicantTokens;
use App\Services\Boda\Onboarding\Applications;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Applicant tokens: sha256 only, 7-day expiry, revocation, the 5-per-application cap, and isolation from Sanctum both ways. */
final class ApplicantTokenTest extends QueueTestCase
{
    private const PROBE = '/api/test/boda-applicant-probe';

    protected function setUp(): void
    {
        parent::setUp();
        Context::add('brand', 'testing');
        Carbon::setTestNow(Carbon::now()->startOfSecond());

        Route::middleware(['brand', 'boda.applicant'])->get(self::PROBE, fn (Request $r) => response()->json([
            'application' => $r->attributes->get(BodaApplicant::ATTRIBUTE)?->id,
            'user' => auth()->id(),
        ]));
    }

    private function tokens(): ApplicantTokens
    {
        return app(ApplicantTokens::class);
    }

    private function application(string $phone = '0712345678', string $brand = 'testing'): BodaApplication
    {
        return app(Applications::class)->firstOrCreate($brand, $phone);
    }

    #[Test]
    public function a_minted_token_is_stored_as_its_sha256_only(): void
    {
        $app = $this->application();
        $minted = $this->tokens()->mint($app);

        $this->assertMatchesRegularExpression('/^bap_[A-Za-z0-9]{48}$/', $minted['token']);
        $this->assertTrue($minted['expires_at']->equalTo(now()->addDays(7)));
        $row = (array) DB::table('boda_applicant_tokens')->first();
        $this->assertSame(hash('sha256', $minted['token']), $row['token_hash']);
        $this->assertStringNotContainsString(substr($minted['token'], 4), json_encode($row));

        $this->assertSame($app->id, $this->tokens()->resolve($minted['token'])?->id);
    }

    #[Test]
    public function garbage_expired_and_revoked_tokens_resolve_to_nothing(): void
    {
        $app = $this->application();
        $token = $this->tokens()->mint($app)['token'];

        $this->assertNull($this->tokens()->resolve(null));
        $this->assertNull($this->tokens()->resolve(''));
        $this->assertNull($this->tokens()->resolve('bap_nope'));
        $this->assertNull($this->tokens()->resolve(substr($token, 4)));

        $this->travel(7)->days();
        $this->travel(1)->seconds();
        $this->assertNull($this->tokens()->resolve($token));

        $fresh = $this->tokens()->mint($app)['token'];
        $this->assertTrue($this->tokens()->revoke($fresh));
        $this->assertNull($this->tokens()->resolve($fresh));
        $this->assertFalse($this->tokens()->revoke($fresh));
    }

    #[Test]
    public function only_the_five_newest_tokens_stay_live(): void
    {
        $app = $this->application();
        $tokens = [];
        for ($i = 0; $i < 6; $i++) {
            $tokens[] = $this->tokens()->mint($app)['token'];
            $this->travel(1)->seconds();
        }

        $this->assertNull($this->tokens()->resolve($tokens[0]));
        foreach (array_slice($tokens, 1) as $t) {
            $this->assertNotNull($this->tokens()->resolve($t));
        }
        $this->assertSame(5, BodaApplicantToken::whereNull('revoked_at')->count());

        $this->assertSame(5, $this->tokens()->revokeAll($app));
        $this->assertNull($this->tokens()->resolve($tokens[5]));
    }

    #[Test]
    public function last_used_is_touched_at_most_once_a_minute(): void
    {
        $token = $this->tokens()->mint($this->application())['token'];

        $this->tokens()->resolve($token);
        $first = BodaApplicantToken::firstOrFail()->last_used_at;
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        $this->tokens()->resolve($token);
        $this->assertTrue(BodaApplicantToken::firstOrFail()->last_used_at->equalTo($first));

        $this->travel(31)->seconds();
        $this->tokens()->resolve($token);
        $this->assertTrue(BodaApplicantToken::firstOrFail()->last_used_at->gt($first));
    }

    #[Test]
    public function the_middleware_puts_the_application_on_the_request_and_signs_in_nobody(): void
    {
        $app = $this->application();
        $token = $this->tokens()->mint($app)['token'];

        $this->withToken($token)->getJson(self::PROBE)
            ->assertOk()
            ->assertExactJson(['application' => $app->id, 'user' => null]);
    }

    #[Test]
    public function the_middleware_refuses_missing_expired_revoked_and_other_brand_tokens(): void
    {
        $this->getJson(self::PROBE)->assertStatus(401)->assertExactJson([
            'error' => 'Your session has expired. Verify your phone again.',
            'reason' => 'applicant_token_invalid',
        ]);

        $other = $this->tokens()->mint($this->application('0722222222', 'safiri'))['token'];
        $this->withToken($other)->getJson(self::PROBE)->assertStatus(401)->assertJsonPath('reason', 'applicant_token_invalid');

        $token = $this->tokens()->mint($this->application())['token'];
        $this->tokens()->revoke($token);
        $this->withToken($token)->getJson(self::PROBE)->assertStatus(401)->assertJsonPath('reason', 'applicant_token_invalid');

        $old = $this->tokens()->mint($this->application())['token'];
        $this->travel(8)->days();
        $this->withToken($old)->getJson(self::PROBE)->assertStatus(401)->assertJsonPath('reason', 'applicant_token_invalid');
    }

    #[Test]
    public function a_user_sanctum_token_is_not_an_applicant_token(): void
    {
        $user = $this->makeUser();
        $this->application();
        $sanctum = $user->createToken('mobile')->plainTextToken;

        $this->withToken($sanctum)->getJson(self::PROBE)
            ->assertStatus(401)
            ->assertJsonPath('reason', 'applicant_token_invalid');
    }

    #[Test]
    public function an_applicant_token_opens_no_sanctum_route(): void
    {
        $token = $this->tokens()->mint($this->application())['token'];

        $this->withToken($token)->getJson('/api/v1/auth/boda/rider/me')->assertStatus(401);
        $this->withToken($token)->postJson('/api/v1/auth/user')->assertStatus(401);
        $this->withToken($token)->getJson('/api/auth/boda/rides')->assertStatus(401);
    }
}
