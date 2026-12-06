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
    public function authentication_and_an_owned_rider_are_required(): void
    {
        $this->postJson(self::BASE.'/intro/seen')->assertUnauthorized();
        $application = app(Applications::class)->firstOrCreate('testing', '0798765432');
        $token = app(ApplicantTokens::class)->mint($application)['token'];
        $this->withToken($token)->postJson(self::BASE.'/intro/seen')->assertUnauthorized();
        $this->flushHeaders();
        Sanctum::actingAs($this->makePassenger());
        $this->postJson(self::BASE.'/intro/seen')->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->getJson(self::BASE.'/me')->assertOk()->assertJsonPath('intro_seen_at', null);

    }

    #[Test]
    public function acknowledgement_uses_the_same_owner_lookup_as_the_existing_rider_resolver(): void
    {
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        Context::forget('brand');
        [$resolved, $error] = RiderController::resolveRider();
        $this->assertNull($error);
        $this->assertSame($rider->id, $resolved->id);

        $response = app(RiderController::class)->introSeen();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['intro_seen_at' => now()->utc()->toIso8601String()], $response->getData(true));
        $this->assertNotNull($rider->refresh()->intro_seen_at);
    }

    #[Test]
    #[DataProvider('brandOrders')]
    public function idempotency_retries_across_brands_preserve_the_same_owned_rider_timestamp(string $firstBrand, string $secondBrand): void
    {
        config(['brands.other' => [
            'name' => 'Other', 'connection' => config('database.default'),
            'hosts' => ['other.test'], 'app_key' => 'other-app-key', 'features' => [],
        ]]);
        $this->app->forgetInstance(BrandRegistry::class);
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        $this->withHeaders(['X-App-Key' => $firstBrand.'-app-key', 'Idempotency-Key' => 'intro-across-brands'])
            ->postJson(self::BASE.'/intro/seen')->assertOk();
        $instant = $rider->refresh()->intro_seen_at->utc()->toIso8601String();
        $updatedAt = $rider->updated_at->toIso8601String();
        $this->travel(90)->seconds();
        $this->withHeader('X-App-Key', $secondBrand.'-app-key')->postJson(self::BASE.'/intro/seen')
            ->assertOk()->assertExactJson(['intro_seen_at' => $instant]);
        $this->withHeader('X-App-Key', $firstBrand.'-app-key')->postJson(self::BASE.'/intro/seen')
            ->assertOk()->assertExactJson(['intro_seen_at' => $instant]);
        $this->assertSame($instant, $rider->refresh()->intro_seen_at->utc()->toIso8601String());
        $this->assertSame($updatedAt, $rider->updated_at->toIso8601String());
        $this->assertSame('testing', $rider->brand);
    }

    public static function brandOrders(): array
    {
        return ['stored brand first' => ['testing', 'other'], 'other brand first' => ['other', 'testing']];
    }

    #[Test]
    public function a_rider_stored_under_another_brand_can_acknowledge_and_go_online_with_the_intro_gate(): void
    {
        config(['boda.require_intro' => true]);
        $mine = $this->makeRider(attrs: ['brand' => 'other']);
        $otherUser = $this->makeRider();
        Sanctum::actingAs($mine->user);
        $this->getJson(self::BASE.'/me')->assertOk()->assertJsonPath('rider.id', $mine->id)
            ->assertJsonPath('intro_seen_at', null)->assertJsonPath('ready_to_ride', true);
        $this->postJson(self::BASE.'/online', ['latitude' => -1.28, 'longitude' => 36.82])
            ->assertForbidden()->assertJsonPath('reason', 'intro_not_seen');
        $this->assertSame(0, BodaRiderPresence::count());

        $instant = now()->utc()->toIso8601String();
        $this->postJson(self::BASE.'/intro/seen', [
            'rider_id' => $otherUser->id, 'user_id' => $otherUser->user_id, 'brand' => 'testing',
        ])->assertOk()->assertExactJson(['intro_seen_at' => $instant]);
        $this->assertSame('other', $mine->refresh()->brand);
        $this->assertNull($otherUser->refresh()->intro_seen_at);
        $this->getJson(self::BASE.'/me')->assertOk()->assertJsonPath('rider.id', $mine->id)
            ->assertJsonPath('intro_seen_at', $instant);
        $this->postJson(self::BASE.'/online', ['latitude' => -1.28, 'longitude' => 36.82])
            ->assertOk()->assertJsonPath('rider.id', $mine->id)->assertJsonPath('rider.online', true);
        $this->assertTrue((bool) BodaRiderPresence::findOrFail($mine->id)->online);
        $this->assertNull(BodaRiderPresence::find($otherUser->id));
        Http::assertNothingSent();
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
