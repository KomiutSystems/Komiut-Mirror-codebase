<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Enums\Boda\RideClass;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Boda\Presence;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

/** ready_to_ride (approved + licence and insurance verified and in date, Nairobi) holds on online, matching, accept and the sweep. */
final class ReadyToRideTest extends QueueTestCase
{
    use BodaFixtures;

    private const RIDER = '/api/v1/auth/boda/rider';

    /** @param  array<string, mixed>  $attrs */
    private function unready(array $attrs): BodaRider
    {
        return $this->makeRider(null, 'approved', $attrs);
    }

    #[Test]
    public function missing_for_ride_names_each_gap(): void
    {
        $this->assertSame([], $this->makeRider()->missingForRide());
        $this->assertTrue($this->makeRider()->readyToRide());

        $this->assertSame(['licence'], $this->unready(['licence_verified_at' => null])->missingForRide());
        $this->assertSame(['insurance'], $this->unready(['insurance_expires_on' => null])->missingForRide());
        $this->assertSame(['licence_expired', 'insurance_expired'], $this->unready([
            'licence_expires_on' => now()->subDays(2)->toDateString(),
            'insurance_expires_on' => now()->subDays(2)->toDateString(),
        ])->missingForRide());
        $this->assertSame(['not_approved'], $this->makeRider(null, 'suspended')->missingForRide());
        $this->assertFalse($this->makeRider(null, 'pending')->readyToRide());
    }

    #[Test]
    public function expiry_is_judged_by_the_date_in_nairobi(): void
    {
        // 22:00 UTC on the 3rd is 01:00 on the 4th in Nairobi.
        Carbon::setTestNow(Carbon::parse('2026-12-03 22:00:00', 'UTC'));
        $lapsed = $this->unready(['licence_expires_on' => '2026-12-03']);
        $today = $this->unready(['licence_expires_on' => '2026-12-04']);

        $this->assertSame(['licence_expired'], $lapsed->missingForRide());
        $this->assertTrue($today->readyToRide());

        $this->onlineNearPickup($lapsed, 0.2);
        $this->onlineNearPickup($today, 0.5);
        $found = app(Presence::class)->nearestAvailable('testing', RideClass::Boda, $this->pickupLat, $this->pickupLng, 5);
        $this->assertSame([(int) $today->id], array_column($found, 'rider_id'));
    }

    #[Test]
    public function an_unready_rider_cannot_go_online(): void
    {
        $rider = $this->unready(['insurance_verified_at' => null, 'licence_expires_on' => now()->subDays(3)->toDateString()]);
        Sanctum::actingAs($rider->user);

        $this->postJson(self::RIDER.'/online', ['latitude' => $this->pickupLat, 'longitude' => $this->pickupLng])
            ->assertStatus(403)
            ->assertJsonPath('reason', 'not_ready_to_ride')
            ->assertJsonPath('missing', ['licence_expired', 'insurance']);
        $this->assertNull(BodaRiderPresence::find($rider->id));

        // Not approved stays the first answer.
        Sanctum::actingAs($this->makeRider(null, 'pending', ['insurance_verified_at' => null])->user);
        $this->postJson(self::RIDER.'/online', ['latitude' => $this->pickupLat, 'longitude' => $this->pickupLng])
            ->assertStatus(403)
            ->assertJsonPath('reason', 'not_approved');
    }

    #[Test]
    public function a_ready_rider_goes_online_and_me_says_so(): void
    {
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);

        $this->postJson(self::RIDER.'/online', ['latitude' => $this->pickupLat, 'longitude' => $this->pickupLng])->assertOk();
        $this->getJson(self::RIDER.'/me')->assertOk()->assertJsonPath('ready_to_ride', true)->assertJsonPath('missing', []);

        $rider->forceFill(['insurance_expires_on' => now()->subDay()->toDateString()])->save();
        $this->getJson(self::RIDER.'/me')->assertOk()->assertJsonPath('ready_to_ride', false)->assertJsonPath('missing', ['insurance_expired']);
    }

    #[Test]
    public function me_without_a_rider_profile_is_not_ready(): void
    {
        Sanctum::actingAs($this->makePassenger());

        $this->getJson(self::RIDER.'/me')->assertOk()->assertJsonPath('rider', null)->assertJsonPath('ready_to_ride', false)->assertJsonPath('missing', []);
    }

    #[Test]
    public function matching_skips_unready_riders_even_when_they_are_online_and_nearest(): void
    {
        // Online rows written directly, as if they went online before lapsing.
        $unverified = $this->unready(['licence_verified_at' => null]);
        $expired = $this->unready(['insurance_expires_on' => now()->subDay()->toDateString()]);
        $this->onlineNearPickup($unverified, 0.1);
        $this->onlineNearPickup($expired, 0.2);
        $ready = $this->riderNearPickup(0.9);

        $found = app(Presence::class)->nearestAvailable('testing', RideClass::Boda, $this->pickupLat, $this->pickupLng, 5);
        $this->assertSame([(int) $ready->id], array_column($found, 'rider_id'));

        $ride = $this->requestRide($this->makePassenger());
        $this->assertSame((int) $ready->id, (int) $this->pendingOffer($ride)->rider_id);
    }

    #[Test]
    public function with_only_unready_riders_nearby_nobody_is_available(): void
    {
        $this->onlineNearPickup($this->unready(['licence_verified_at' => null]), 0.1);

        $r = $this->boda()->request($this->makePassenger(), $this->trip(), null);
        $this->assertFalse($r->ok);
        $this->assertSame('no_riders_nearby', $r->reason());
    }

    #[Test]
    public function accept_rechecks_and_refuses_a_rider_whose_document_lapsed(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->assertSame((int) $rider->id, (int) $offer->rider_id);

        // Lapsed after the offer went out; the in-memory model is stale on purpose.
        BodaRider::whereKey($rider->id)->update(['licence_expires_on' => now()->subDay()->toDateString()]);

        $r = $this->boda()->accept($rider, $offer);
        $this->assertFalse($r->ok);
        $this->assertSame(403, $r->status);
        $this->assertSame('not_ready_to_ride', $r->reason());
        $this->assertSame(['licence_expired'], $r->body['missing']);
        $this->assertSame('requested', $ride->refresh()->status->value);
        $this->assertSame('pending', BodaRideOffer::findOrFail($offer->id)->status->value);
    }

    #[Test]
    public function accept_over_http_is_refused_too(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        BodaRider::whereKey($rider->id)->update(['insurance_verified_at' => null]);

        Sanctum::actingAs($rider->user);
        $this->postJson(self::RIDER.'/offers/'.$offer->id.'/accept')
            ->assertStatus(403)
            ->assertJsonPath('reason', 'not_ready_to_ride')
            ->assertJsonPath('missing', ['insurance']);
    }

    #[Test]
    public function the_sweep_takes_lapsed_riders_offline(): void
    {
        $ready = $this->riderNearPickup(0.3);
        $lapsing = $this->riderNearPickup(0.5);
        $suspended = $this->riderNearPickup(0.7);

        // Expires today; tomorrow it has lapsed.
        $lapsing->forceFill(['licence_expires_on' => now('Africa/Nairobi')->toDateString()])->save();
        $suspended->forceFill(['status' => 'suspended'])->save();

        $out = $this->boda()->sweep();
        $this->assertSame(1, $out['not_ready']);
        $this->assertFalse(BodaRiderPresence::findOrFail($suspended->id)->online);
        $this->assertTrue(BodaRiderPresence::findOrFail($lapsing->id)->online);

        $this->travel(1)->days();
        $this->onlineNearPickup($ready, 0.3);
        $this->onlineNearPickup($lapsing, 0.5);
        $this->artisan('boda:sweep')->assertSuccessful();

        $this->assertTrue(BodaRiderPresence::findOrFail($ready->id)->online);
        $this->assertFalse(BodaRiderPresence::findOrFail($lapsing->id)->online);
    }
}
