<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Notifications\PlatformNotification;
use App\Services\Boda\DispatchOrder;
use App\Services\Boda\Presence;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Backend prompt 2.2.9: who is offered a ride first, and missed offers. */
final class DispatchOrderTest extends QueueTestCase
{
    use BodaFixtures;

    /** km north of the pickup that is $minutes of riding. */
    private function km(float $minutes): float
    {
        return $minutes / DispatchOrder::minutes(1.0);
    }

    private function waitingSince(BodaRider $rider, int $minutesAgo): void
    {
        DB::table('boda_rider_presence')->where('rider_id', $rider->id)->update(['online_since' => now()->subMinutes($minutesAgo)]);
    }

    private function completed(BodaRider $rider, int $rides, int $minutesAgo = 120): void
    {
        for ($i = 0; $i < $rides; $i++) {
            $this->rideAcceptedBy($rider, status: 'completed')->forceFill(['completed_at' => now()->subMinutes($minutesAgo + $i)])->save();
        }
    }

    private function firstOfferedFor(): int
    {
        $ride = $this->requestRide($this->makePassenger());

        return (int) $this->pendingOffer($ride)->rider_id;
    }

    #[Test]
    public function a_new_rider_a_minute_further_out_is_offered_first(): void
    {
        $veteran = $this->riderNearPickup(0.3);
        $this->completed($veteran, 10);
        $new = $this->riderNearPickup(0.3 + $this->km(1));
        $this->completed($new, 9);
        $this->waitingSince($veteran, 60);
        $this->waitingSince($new, 5);

        $this->assertSame($new->id, $this->firstOfferedFor());
    }

    #[Test]
    public function a_longer_waiting_rider_inside_the_band_goes_before_a_nearer_one(): void
    {
        $near = $this->riderNearPickup(0.3);
        $far = $this->riderNearPickup(0.3 + $this->km(1.5));
        $this->completed($near, 10, minutesAgo: 1);   // online an hour, but just finished a ride
        $this->completed($far, 10);
        $this->waitingSince($near, 60);
        $this->waitingSince($far, 30);

        $this->assertSame($far->id, $this->firstOfferedFor());
    }

    #[Test]
    public function a_rider_three_minutes_further_than_the_nearest_is_not_in_the_band(): void
    {
        $near = $this->riderNearPickup(0.3);
        $this->completed($near, 10);
        $this->waitingSince($near, 1);
        $far = $this->riderNearPickup(0.3 + $this->km(3));
        $this->waitingSince($far, 90);   // new and waiting longest, still outside the band

        $this->assertSame($near->id, $this->firstOfferedFor());
    }

    #[Test]
    public function going_offline_and_back_on_restarts_the_wait_and_a_repeated_online_does_not(): void
    {
        $a = $this->riderNearPickup(0.3);
        $b = $this->riderNearPickup(0.3 + $this->km(1));
        $this->completed($a, 10);
        $this->completed($b, 10);
        $this->waitingSince($a, 30);
        $this->waitingSince($b, 10);

        $presence = app(Presence::class);
        $p = BodaRiderPresence::findOrFail($a->id);
        $presence->goOffline($a);
        $this->assertNull(BodaRiderPresence::findOrFail($a->id)->online_since);
        $this->travel(5)->seconds();
        $presence->goOnline($a, (float) $p->latitude, (float) $p->longitude);
        $since = BodaRiderPresence::findOrFail($a->id)->online_since;
        $this->assertTrue($since->equalTo(now()));

        $this->travel(5)->seconds();
        $presence->goOnline($a, (float) $p->latitude, (float) $p->longitude);
        $this->assertTrue(BodaRiderPresence::findOrFail($a->id)->online_since->equalTo($since), 'Online while online keeps the wait.');
        $this->onlineNearPickup($b, 0.3 + $this->km(1));

        $this->assertSame($b->id, $this->firstOfferedFor());
    }

    #[Test]
    public function the_third_expiry_in_a_row_takes_the_rider_offline_and_tells_them(): void
    {
        Bus::fake();
        Notification::fake();
        $rider = $this->riderNearPickup(0.3);
        $this->waitingSince($rider, 1);

        $this->missOffers($rider, 2);
        $this->assertSame(0, $this->boda()->sweep()['missed_offers']);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online);

        $this->missOffers($rider, 1);
        // Already skipped before the sweep runs.
        $other = $this->riderNearPickup(0.3 + $this->km(2.5));
        $this->assertSame($other->id, $this->firstOfferedFor());
        $this->assertSame(1, $this->boda()->sweep()['missed_offers']);

        $presence = BodaRiderPresence::findOrFail($rider->id);
        $this->assertFalse($presence->online);
        $this->assertNull($presence->online_since);
        Notification::assertSentTo($rider->user, PlatformNotification::class, fn (PlatformNotification $n): bool => $n->push?->type === 'rider_offline'
            && $n->push->data === ['reason' => 'missed_offers'] && $n->push->audience === 'rider'
            && $n->referenceId === null && $n->messageKey === 'notifications.boda.offline.missed_offers'
            && $n->title === 'We took you offline' && $n->message === "You missed 3 trip requests in a row. Go online again when you're ready.");
        $this->assertSame('We took you offline', __('notifications.boda.offline.title', [], 'en'));
        $this->assertSame("You missed 3 trip requests in a row. Go online again when you're ready.", __('notifications.boda.offline.missed_offers', ['count' => 3], 'en'));
        $this->assertSame('Tumekuondoa mtandaoni', __('notifications.boda.offline.title', [], 'sw'));
    }

    #[Test]
    public function me_says_why_until_the_rider_goes_online_or_offline_themselves(): void
    {
        Bus::fake();
        $rider = $this->riderNearPickup(0.3);
        $this->waitingSince($rider, 1);
        $this->missOffers($rider, 3);
        $this->boda()->sweep();

        Sanctum::actingAs($rider->user);
        $this->getJson('/api/v1/auth/boda/rider/me')->assertOk()
            ->assertJsonPath('rider.online', false)
            ->assertJsonPath('rider.offline_reason', 'missed_offers');

        $this->postJson('/api/v1/auth/boda/rider/offline')->assertOk();
        $this->getJson('/api/v1/auth/boda/rider/me')->assertJsonPath('rider.offline_reason', null);
        // Suspending a rider already offline doesn't claim the server took them offline.
        app(Presence::class)->goOffline($rider, 'not_ready_to_ride');
        $this->getJson('/api/v1/auth/boda/rider/me')->assertJsonPath('rider.offline_reason', null);

        $lat = $this->pickupLat + 0.3 / 111.195;
        app(Presence::class)->goOnline($rider, $lat, $this->pickupLng);
        $this->missOffers($rider, 3);
        $this->assertSame(1, $this->boda()->sweep()['missed_offers']);
        $this->getJson('/api/v1/auth/boda/rider/me')->assertJsonPath('rider.offline_reason', 'missed_offers');

        app(Presence::class)->goOnline($rider, $lat, $this->pickupLng);
        $this->getJson('/api/v1/auth/boda/rider/me')->assertOk()
            ->assertJsonPath('rider.online', true)
            ->assertJsonPath('rider.offline_reason', null);
    }

    #[Test]
    public function a_decline_in_between_breaks_the_streak(): void
    {
        Bus::fake();
        $rider = $this->riderNearPickup(0.3);
        $this->waitingSince($rider, 1);

        $this->missOffers($rider, 2);
        $ride = $this->requestRide($this->makePassenger());
        $this->assertTrue($this->boda()->decline($rider, $this->pendingOffer($ride))->ok);
        $this->missOffers($rider, 1);

        $this->assertSame(0, $this->boda()->sweep()['missed_offers']);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online);
    }

    #[Test]
    public function coming_back_online_after_missed_offers_starts_a_fresh_count(): void
    {
        Bus::fake();
        $rider = $this->riderNearPickup(0.3);
        $this->waitingSince($rider, 1);
        $this->missOffers($rider, 3);
        $this->assertSame(1, $this->boda()->sweep()['missed_offers']);

        $this->travel(5)->seconds();
        app(Presence::class)->goOnline($rider, $this->pickupLat + 0.3 / 111.195, $this->pickupLng);
        $this->assertSame(0, $this->boda()->sweep()['missed_offers']);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online);
        $this->assertSame($rider->id, $this->firstOfferedFor());
    }

    #[Test]
    public function all_zero_is_plain_nearest_first_and_nobody_goes_offline(): void
    {
        Bus::fake();
        config(['boda.dispatch.tie_minutes' => 0, 'boda.dispatch.new_rider_rides' => 0, 'boda.dispatch.missed_offers' => 0]);
        $near = $this->riderNearPickup(0.3);
        $this->completed($near, 10, minutesAgo: 1);
        $this->waitingSince($near, 1);
        $far = $this->riderNearPickup(0.3 + $this->km(0.5));
        $this->waitingSince($far, 90);
        $this->assertSame($near->id, $this->firstOfferedFor());

        $this->travel(30)->seconds();
        BodaRideOffer::expireOverdue();
        BodaRide::query()->update(['status' => 'cancelled']);
        $this->missOffers($near, 3, except: [$far]);
        $this->assertSame(0, $this->boda()->sweep()['missed_offers']);
        $this->assertTrue(BodaRiderPresence::findOrFail($near->id)->online);
    }

    /**
     * $count offers to $rider, each left to run out. The sweep is the caller's.
     *
     * @param  list<BodaRider>  $except  other riders kept offline meanwhile
     */
    private function missOffers(BodaRider $rider, int $count, array $except = []): void
    {
        foreach ($except as $other) {
            DB::table('boda_rider_presence')->where('rider_id', $other->id)->update(['online' => false]);
        }
        for ($i = 0; $i < $count; $i++) {
            $this->onlineNearPickup($rider, 0.3);
            $ride = $this->requestRide($this->makePassenger());
            $offer = $this->pendingOffer($ride);
            $this->assertSame($rider->id, (int) $offer->rider_id);
            $this->travel((int) config('boda.tariff.offer_seconds', 20) + 1)->seconds();
            BodaRideOffer::expireOverdue();
            $this->assertSame('expired', $offer->refresh()->status->value);
            // Close the ride so the next request isn't refused on an open ride or offered again.
            $ride->forceFill(['status' => 'cancelled'])->save();
        }
        foreach ($except as $other) {
            DB::table('boda_rider_presence')->where('rider_id', $other->id)->update(['online' => true]);
        }
    }
}
