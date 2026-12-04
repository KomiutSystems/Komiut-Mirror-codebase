<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Brands\BrandRegistry;
use App\Http\Controllers\APIs\Boda\RiderController;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Boda\Onboarding\ApplicantTokens;
use App\Services\Boda\Onboarding\Applications;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class RiderIntroTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth/boda/rider';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    #[Test]
    public function first_acknowledgement_uses_server_time_and_retries_preserve_it(): void
    {
        $mine = $this->makeRider();
        $other = $this->makeRider();
        Sanctum::actingAs($mine->user);
        $instant = now()->utc()->toIso8601String();

        $this->getJson(self::BASE.'/me')->assertOk()->assertJsonPath('intro_seen_at', null);
        $this->withHeader('Idempotency-Key', 'intro-first')->postJson(self::BASE.'/intro/seen', [
            'rider_id' => $other->id, 'user_id' => $other->user_id, 'brand' => 'other',
            'intro_seen_at' => '1990-01-01T00:00:00Z',
        ])->assertOk()->assertExactJson(['intro_seen_at' => $instant]);
        $writtenAt = $mine->refresh()->updated_at->toIso8601String();
        $this->assertNull($other->refresh()->intro_seen_at);

        $this->travel(90)->seconds();
        foreach (['intro-first', 'intro-new-key'] as $key) {
            $this->withHeader('Idempotency-Key', $key)->postJson(self::BASE.'/intro/seen', [
                'rider_id' => $other->id, 'user_id' => $other->user_id, 'brand' => 'other',
                'intro_seen_at' => '1990-01-01T00:00:00Z',
            ])->assertOk()->assertExactJson(['intro_seen_at' => $instant]);
        }
        $this->assertSame($writtenAt, $mine->refresh()->updated_at->toIso8601String());
        $this->getJson(self::BASE.'/me')->assertOk()->assertJsonPath('intro_seen_at', $instant)
            ->assertJsonMissingPath('rider.intro_seen_at');
        Http::assertNothingSent();
    }

    #[Test]
    public function authentication_and_an_own_brand_rider_are_required(): void
    {
        $this->postJson(self::BASE.'/intro/seen')->assertUnauthorized();
        $application = app(Applications::class)->firstOrCreate('testing', '0798765432');
        $token = app(ApplicantTokens::class)->mint($application)['token'];
        $this->withToken($token)->postJson(self::BASE.'/intro/seen')->assertUnauthorized();
        $this->flushHeaders();
        Sanctum::actingAs($this->makePassenger());
        $this->postJson(self::BASE.'/intro/seen')->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->getJson(self::BASE.'/me')->assertOk()->assertJsonPath('intro_seen_at', null);

        $otherBrand = $this->makeRider(attrs: ['brand' => 'other']);
        Sanctum::actingAs($otherBrand->user);
        $this->postJson(self::BASE.'/intro/seen')->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->assertNull($otherBrand->refresh()->intro_seen_at);
    }

    #[Test]
    public function missing_brand_context_fails_closed_without_changing_legacy_resolver(): void
    {
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        Context::forget('brand');
        $response = app(RiderController::class)->introSeen();
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('not_a_rider', $response->getData(true)['reason']);
        $this->assertNull($rider->refresh()->intro_seen_at);
    }

    #[Test]
    public function idempotency_replays_cannot_bypass_the_current_brand_guard_in_either_order(): void
    {
        config(['brands.other' => [
            'name' => 'Other', 'connection' => config('database.default'),
            'hosts' => ['other.test'], 'app_key' => 'other-app-key', 'features' => [],
        ]]);
        $this->app->forgetInstance(BrandRegistry::class);
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        $this->withHeaders(['X-App-Key' => 'testing-app-key', 'Idempotency-Key' => 'own-then-other'])
            ->postJson(self::BASE.'/intro/seen')->assertOk();
        $instant = $rider->refresh()->intro_seen_at->utc()->toIso8601String();
        $this->withHeader('X-App-Key', 'other-app-key')->postJson(self::BASE.'/intro/seen')
            ->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->withHeader('X-App-Key', 'testing-app-key')->postJson(self::BASE.'/intro/seen')
            ->assertOk()->assertExactJson(['intro_seen_at' => $instant]);

        $this->withHeaders(['X-App-Key' => 'other-app-key', 'Idempotency-Key' => 'other-then-own'])
            ->postJson(self::BASE.'/intro/seen')->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->withHeader('X-App-Key', 'testing-app-key')->postJson(self::BASE.'/intro/seen')
            ->assertOk()->assertExactJson(['intro_seen_at' => $instant]);
        $this->assertSame($instant, $rider->refresh()->intro_seen_at->utc()->toIso8601String());
    }

    #[Test]
    #[DataProvider('unreadyRiders')]
    public function acknowledgement_does_not_require_or_change_riding_eligibility(string $status, bool $expired): void
    {
        $rider = $this->makeRider(status: $status, attrs: $expired ? ['licence_expires_on' => now()->subDay()] : []);
        $before = $rider->missingForRide();
        $approval = $rider->approved_at?->toIso8601String();
        Sanctum::actingAs($rider->user);
        $this->postJson(self::BASE.'/intro/seen')->assertOk();
        $this->assertNotNull($rider->refresh()->intro_seen_at);
        $this->assertSame($before, $rider->missingForRide());
        $this->assertSame($status, $rider->status->value);
        $this->assertSame($approval, $rider->approved_at?->toIso8601String());
        $this->assertSame(0, BodaRiderPresence::count());
    }

    public static function unreadyRiders(): array
    {
        return [['pending', false], ['suspended', false], ['rejected', false], ['approved', true]];
    }

    #[Test]
    public function gate_is_off_by_default_and_only_the_top_level_me_shape_changes(): void
    {
        $this->assertFalse(config('boda.require_intro'));
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        $this->postJson(self::BASE.'/online', ['latitude' => -1.28, 'longitude' => 36.82])
            ->assertOk()->assertJsonPath('rider.online', true)->assertJsonMissingPath('rider.intro_seen_at');
        $this->assertNull($rider->refresh()->intro_seen_at);
        $this->postJson(self::BASE.'/offline')->assertOk()->assertJsonMissingPath('rider.intro_seen_at');
        Http::assertNothingSent();
    }

    #[Test]
    public function enabled_gate_refuses_before_presence_and_allows_acknowledged_riders(): void
    {
        config(['boda.require_intro' => true]);
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        $this->postJson(self::BASE.'/online', ['latitude' => -1.28, 'longitude' => 36.82])
            ->assertForbidden()->assertJsonPath('reason', 'intro_not_seen');
        $this->assertSame(0, BodaRiderPresence::count());
        $this->postJson(self::BASE.'/intro/seen')->assertOk();
        $this->postJson(self::BASE.'/online', ['latitude' => -1.28, 'longitude' => 36.82])
            ->assertOk()->assertJsonPath('rider.online', true);
        Http::assertNothingSent();
    }

    #[Test]
    public function existing_approval_and_document_refusals_keep_precedence(): void
    {
        config(['boda.require_intro' => true]);
        foreach ([['pending', [], 'not_approved'], ['approved', ['insurance_verified_at' => null], 'not_ready_to_ride']] as [$status, $attrs, $reason]) {
            $rider = $this->makeRider(status: $status, attrs: $attrs);
            Sanctum::actingAs($rider->user);
            $this->postJson(self::BASE.'/online', ['latitude' => -1.28, 'longitude' => 36.82])
                ->assertForbidden()->assertJsonPath('reason', $reason);
        }
        $this->assertSame(0, BodaRiderPresence::count());
    }
}
