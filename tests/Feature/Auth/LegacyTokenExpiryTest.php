<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\UserType;
use App\Models\PersonalAccessToken;
use App\Services\Auth\AccessTokenLifetime;
use App\Services\Auth\TokenPair;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class LegacyTokenExpiryTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-12-05 08:00:00', 'UTC'));
        $this->assertSame(10080, config('sanctum.expiration'), 'Production Sanctum config must use the finite seven-day outer ceiling.');
        config(['sanctum.short_expiration' => 1440, 'sanctum.guard' => []]);
    }

    #[Test]
    #[DataProvider('legacyTokens')]
    public function unmarked_and_unknown_tokens_keep_the_previous_effective_lifetime(string $name, ?int $explicitMinutes, ?string $policy, ?UserType $type = null): void
    {
        $issuedAt = now();
        $user = $this->makeUser();
        if ($type !== null) {
            $user->forceFill(['type' => $type])->save();
        }
        $plain = $user->createToken($name, ['*'], $explicitMinutes === null ? null : now()->addMinutes($explicitMinutes))->plainTextToken;
        $token = PersonalAccessToken::findToken($plain);
        if ($policy !== null) {
            $token->forceFill(['expiry_policy' => $policy])->save();
        }
        $this->travelTo($issuedAt->copy()->addDay()->subSecond());
        $this->hit($plain)->assertOk();
        $lastUsed = $token->refresh()->last_used_at->toIso8601String();
        $this->travelTo($issuedAt->copy()->addDay());
        $this->hit($plain)->assertUnauthorized();
        $this->travelTo($issuedAt->copy()->addHours(25));

        // Changing the outer ceiling cannot revive a credential already refused under the old ceiling.
        config(['sanctum.expiration' => 1440]);
        $this->hit($plain)->assertUnauthorized();
        config(['sanctum.expiration' => 10080]);
        $this->hit($plain)->assertUnauthorized();
        $this->assertSame($lastUsed, $token->refresh()->last_used_at->toIso8601String());
    }

    public static function legacyTokens(): array
    {
        return [
            'null explicit expiry' => ['legacy', null, null],
            'legacy admin with null expiry' => ['legacy-admin', null, null, UserType::Admin],
            'legacy superadmin with null expiry' => ['legacy-superadmin', null, null, UserType::Superadmin],
            'old advertised seven days' => ['legacy', 10080, null],
            'unknown future policy' => ['legacy', 10080, 'future_unrecognized_v9'],
            'empty policy' => ['legacy', 10080, ''],
            'long advertised crew shift' => ['driver-KAA123A', 1500, null],
        ];
    }

    #[Test]
    public function an_earlier_explicit_expiry_still_refuses_a_legacy_token(): void
    {
        $plain = $this->makeUser()->createToken('shorter', ['*'], now()->addMinutes(30))->plainTextToken;
        $this->travel(29)->minutes();
        $this->hit($plain)->assertOk();
        $this->travel(2)->minutes();
        $this->hit($plain)->assertUnauthorized();
    }

    #[Test]
    #[DataProvider('historicalPositiveCeilings')]
    public function a_shorter_configured_legacy_ceiling_is_preserved(mixed $configured, int $minutes): void
    {
        config(['sanctum.short_expiration' => $configured]);
        $plain = $this->makeUser()->createToken('legacy')->plainTextToken;
        $issuedAt = now();
        $this->travelTo($issuedAt->copy()->addMinutes($minutes)->subSecond());
        $this->hit($plain)->assertOk();
        $this->travelTo($issuedAt->copy()->addMinutes($minutes));
        $this->hit($plain)->assertUnauthorized();
    }

    public static function historicalPositiveCeilings(): array
    {
        return [
            'integer' => [60, 60],
            'fractional string previously cast to sixty' => ['60.5', 60],
            'suffixed string previously cast to sixty' => ['60 minutes', 60],
            'boolean previously cast to one' => [true, 1],
            'exponent string previously cast to one hundred' => ['1e2', 100],
            'fractional number previously cast to sixty' => [60.5, 60],
            'signed string previously cast to sixty' => ['+60', 60],
        ];
    }

    #[Test]
    #[DataProvider('negativeCeilingAccounts')]
    public function a_previously_negative_ceiling_cannot_revive_an_unmarked_null_expiry_token(UserType $type, bool $futureCreated): void
    {
        config(['sanctum.short_expiration' => '-1']);
        $user = $this->makeUser();
        $user->forceFill(['type' => $type])->save();
        $plain = $user->createToken('negative-ceiling')->plainTextToken;
        $token = PersonalAccessToken::findToken($plain);
        if ($futureCreated) {
            $token->forceFill(['created_at' => now()->addSeconds(30)])->save();
        }

        $this->hit($plain)->assertUnauthorized();
        $this->assertNull($token->refresh()->last_used_at);
        $this->assertNull($token->expires_at);
    }

    public static function negativeCeilingAccounts(): array
    {
        return [
            'ordinary legacy token' => [UserType::Passenger, false],
            'legacy admin null expiry' => [UserType::Admin, false],
            'legacy superadmin null expiry' => [UserType::Superadmin, false],
            'future-created legacy staff also fails closed' => [UserType::Admin, true],
        ];
    }

    #[Test]
    public function negative_short_configuration_issues_immediately_expired_staff_tokens_and_preserves_new_mobile_policy(): void
    {
        config(['sanctum.short_expiration' => '-1']);
        $issuedAt = now();
        $staff = $this->makeUser();
        $staff->forceFill(['type' => UserType::Admin])->save();
        $staffPair = TokenPair::issue($staff, 'staff-negative');
        $staffToken = PersonalAccessToken::findToken($staffPair['access_token']);
        $this->assertSame($issuedAt->toIso8601String(), $staffPair['expires_at']);
        $this->assertTrue($staffToken->expires_at->equalTo($issuedAt));
        $this->assertNull($staffToken->expiry_policy);
        $this->hit($staffPair['access_token'])->assertUnauthorized();

        $passenger = $this->makeUser();
        $passenger->forceFill(['type' => UserType::Passenger])->save();
        $mobilePair = TokenPair::issue($passenger, 'mobile-negative');
        $this->assertSame($issuedAt->copy()->addDays(7)->toIso8601String(), $mobilePair['expires_at']);
        $this->assertSame(AccessTokenLifetime::MOBILE_POLICY, PersonalAccessToken::findToken($mobilePair['access_token'])->expiry_policy);
        $this->hit($mobilePair['access_token'])->assertOk();
        $passenger->forceFill(['type' => UserType::Admin])->save();
        $this->hit($mobilePair['access_token'])->assertUnauthorized();
        // This checks current capability; removing it restores only the original mobile lifetime.
        $passenger->forceFill(['type' => UserType::Passenger])->save();
        $this->hit($mobilePair['access_token'])->assertOk();
        $this->travelTo($issuedAt->copy()->addDay()->addSecond());
        $this->hit($mobilePair['access_token'])->assertOk();
        $this->travelTo($issuedAt->copy()->addDays(7));
        $this->hit($mobilePair['access_token'])->assertUnauthorized();
    }

    #[Test]
    public function a_known_policy_without_explicit_expiry_fails_closed(): void
    {
        $plain = $this->makeUser()->createToken('malformed')->plainTextToken;
        $token = PersonalAccessToken::findToken($plain);
        $token->forceFill(['expiry_policy' => AccessTokenLifetime::MOBILE_POLICY])->save();
        $this->hit($plain)->assertUnauthorized();
        $this->assertNull($token->refresh()->last_used_at);
    }

    #[Test]
    public function scheduled_pruning_keeps_live_mobile_tokens_and_cannot_make_legacy_rows_usable(): void
    {
        $user = $this->makeUser();
        $live = TokenPair::issue($user, 'mobile');
        $liveToken = PersonalAccessToken::findToken($live['access_token']);
        $oldNull = $user->createToken('old-null')->accessToken;
        $oldNull->forceFill(['created_at' => now()->subDays(9)])->save();
        $expired = $user->createToken('explicit-expired', ['*'], now()->subHours(25))->accessToken;
        $legacy = $user->createToken('legacy-null')->plainTextToken;
        $this->travel(3)->days();

        $this->assertSame(0, Artisan::call('sanctum:prune-expired', ['--hours' => 24]));
        $this->assertNotNull($liveToken->fresh(), 'The scheduled command must not prune a live seven-day token by the old age ceiling.');
        $this->hit($live['access_token'])->assertOk();
        $this->assertNull($oldNull->fresh());
        $this->assertNull($expired->fresh());
        $this->assertNotNull(PersonalAccessToken::findToken($legacy), 'Legacy null-expiry rows may be retained until the outer pruning horizon.');
        $this->hit($legacy)->assertUnauthorized();
    }

    #[Test]
    public function policy_metadata_is_hidden_not_mass_assignable_and_does_not_break_activity_throttling(): void
    {
        $pair = TokenPair::issue($this->makeUser(), 'mobile');
        $token = PersonalAccessToken::findToken($pair['access_token']);
        $this->assertSame(AccessTokenLifetime::MOBILE_POLICY, $token->expiry_policy);
        $this->assertFalse($token->isFillable('expiry_policy'));
        $this->assertArrayNotHasKey('expiry_policy', $token->toArray());
        $this->assertArrayNotHasKey('token', $token->toArray());
        $this->hit($pair['access_token'])->assertOk();
        $first = $token->refresh()->last_used_at->toIso8601String();
        $this->travel(3)->minutes();
        $this->hit($pair['access_token'])->assertOk();
        $this->assertSame($first, $token->refresh()->last_used_at->toIso8601String());
        $this->travel(3)->minutes();
        $this->hit($pair['access_token'])->assertOk();
        $this->assertNotSame($first, $token->refresh()->last_used_at->toIso8601String());

        $token->forceFill(['expiry_policy' => null, 'last_used_at' => now()])->save();
        $this->assertNull(DB::table('personal_access_tokens')->where('id', $token->id)->value('expiry_policy'), 'The stamp throttle must not swallow policy changes.');
    }

    private function hit(string $plain): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($plain)->postJson('/api/v1/auth/user');
    }
}
