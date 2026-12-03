<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideClass;
use App\Enums\Boda\RideStatus;
use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRiderMoved;
use App\Events\Boda\BodaRideUpdated;
use App\Jobs\AdvanceBodaDispatch;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Boda\Presence;
use App\Services\Boda\Ratings;
use App\Services\Boda\RiderLedger;
use App\Services\Boda\RideView;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * Boda dispatch, driven through the services: one ride offered to one rider
 * at a time, nearest first, refused cleanly under races (2026-12-03).
 */
final class DispatcherTest extends QueueTestCase
{
    use BodaFixtures;

    #[Test]
    public function no_riders_nearby_refuses_and_creates_no_ride(): void
    {
        $r = $this->boda()->request($this->makePassenger(), $this->trip(), null);

        $this->assertFalse($r->ok);
        $this->assertSame(422, $r->status);
        $this->assertSame('no_riders_nearby', $r->body['reason']);
        $this->assertSame(0, BodaRide::count());
    }

    #[Test]
    public function a_changed_fare_is_refused_with_the_new_price(): void
    {
        $this->riderNearPickup(0.5);
        $passenger = $this->makePassenger();

        $r = $this->boda()->request($passenger, $this->trip(), 1.0);

        $this->assertSame(409, $r->status);
        $this->assertSame('fare_changed', $r->body['reason']);
        $this->assertIsFloat($r->body['fare']);
        $this->assertSame(0, BodaRide::count());

        // The quoted fare goes through.
        $this->assertTrue($this->boda()->request($passenger, $this->trip(), $r->body['fare'])->ok);
    }

    #[Test]
    public function a_request_is_offered_to_the_nearest_available_rider(): void
    {
        $far = $this->riderNearPickup(1.5);
        $near = $this->riderNearPickup(0.4);
        $passenger = $this->makePassenger();

        $r = $this->boda()->request($passenger, $this->trip(), null);

        $this->assertTrue($r->ok);
        $this->assertSame(201, $r->status);
        $ride = $r->ride;
        $this->assertSame(RideStatus::Requested, $ride->status);
        $this->assertSame('testing', $ride->brand);
        $this->assertTrue($ride->dispatch_deadline->eq($ride->requested_at->copy()->addMinutes(3)));
        $this->assertSame('requested', $r->body['ride']['status']);
        $this->assertNull($r->body['ride']['rider']);
        $this->assertTrue($r->body['ride']['can_cancel']);

        $offer = $this->pendingOffer($ride);
        $this->assertSame($near->id, $offer->rider_id);
        $this->assertSame('testing', $offer->brand);
        $this->assertTrue($offer->expires_at->eq(now()->addSeconds(20)));
        $this->assertEqualsWithDelta(0.4, $offer->distance_km, 0.02);
        $this->assertSame(0, BodaRideOffer::where('rider_id', $far->id)->count());

        Event::assertDispatched(BodaRideOffered::class, fn (BodaRideOffered $e) => $e->riderUserId === $near->user_id
            && $e->rideId === $ride->id
            && $e->broadcastOn()[0]->name === 'private-App.Models.User.'.$near->user_id);
        Bus::assertDispatched(AdvanceBodaDispatch::class, fn (AdvanceBodaDispatch $j) => $j->rideId === $ride->id);

        $this->assertSame($offer->id, $this->boda()->currentOfferFor($near)?->id);
        $this->assertNull($this->boda()->currentOfferFor($far));
    }

    #[Test]
    public function suspended_offline_stale_busy_other_brand_and_own_riders_are_skipped(): void
    {
        $passenger = $this->makePassenger();

        $suspended = $this->makeRider(null, 'suspended');
        $this->onlineNearPickup($suspended, 0.1);
        $pending = $this->makeRider(null, 'pending');
        $this->onlineNearPickup($pending, 0.12);
        $offline = $this->makeRider();
        $this->onlineNearPickup($offline, 0.15, 0, false);
        $stale = $this->makeRider();
        $this->onlineNearPickup($stale, 0.2, 45);
        $busy = $this->riderNearPickup(0.25);
        $this->rideAcceptedBy($busy);
        $otherBrand = $this->makeRider(null, 'approved', ['brand' => 'other']);
        $this->onlineNearPickup($otherBrand, 0.3);
        $own = $this->riderNearPickup(0.05, $passenger);
        $outside = $this->riderNearPickup(6.0);
        $eligible = $this->riderNearPickup(2.0);

        $ride = $this->requestRide($passenger);

        $this->assertSame($eligible->id, $this->pendingOffer($ride)->rider_id);
        $this->assertSame(1, BodaRideOffer::count());

        // Nobody else left: declining ends in no further offer (deadline not passed yet).
        $this->boda()->decline($eligible, $this->pendingOffer($ride));
        $this->assertNull($this->pendingOffer($ride));
        $this->assertSame(RideStatus::Requested, $ride->refresh()->status);
        unset($suspended, $pending, $offline, $stale, $otherBrand, $own, $outside);
    }

    #[Test]
    public function a_decline_moves_the_ride_to_the_next_rider(): void
    {
        $first = $this->riderNearPickup(0.3);
        $second = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->assertSame($first->id, $offer->rider_id);

        $r = $this->boda()->decline($first, $offer);

        $this->assertTrue($r->ok);
        $this->assertSame(OfferStatus::Declined, $offer->refresh()->status);
        $this->assertSame($second->id, $this->pendingOffer($ride)->rider_id);

        // Declining someone else's offer is a 404.
        $this->assertSame(404, $this->boda()->decline($first, $this->pendingOffer($ride))->status);
    }

    #[Test]
    public function an_expired_offer_moves_on_and_frees_the_rider_for_other_rides(): void
    {
        $first = $this->riderNearPickup(0.3);
        $second = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());
        $stale = $this->pendingOffer($ride);
        $this->assertSame($first->id, $stale->rider_id);

        $this->travel(21)->seconds();
        $this->onlineNearPickup($first, 0.3);
        $this->onlineNearPickup($second, 0.9);

        // Overdue reads as gone before anything has expired it.
        $this->assertNull($this->boda()->currentOfferFor($second));
        $gone = $this->boda()->accept($first, $stale);
        $this->assertSame(409, $gone->status);
        $this->assertSame('offer_gone', $gone->body['reason']);

        // Another passenger's ride can go to the first rider: the global expiry frees them.
        $other = $this->requestRide($this->makePassenger());
        $this->assertSame($first->id, $this->pendingOffer($other)->rider_id);
        $this->assertSame(OfferStatus::Expired, $stale->refresh()->status);

        // The first ride moves on to the second rider, never back to the first.
        $this->boda()->offerNext($ride);
        $this->assertSame($second->id, $this->pendingOffer($ride)->rider_id);
    }

    #[Test]
    public function a_rider_polling_an_expired_offer_heals_the_ride(): void
    {
        $first = $this->riderNearPickup(0.3);
        $second = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());

        $this->travel(21)->seconds();
        $this->onlineNearPickup($second, 0.9);

        $this->assertNull($this->boda()->currentOfferFor($first));
        $this->assertSame($second->id, $this->pendingOffer($ride)->rider_id);

        // A live offer is left alone.
        $offerId = $this->pendingOffer($ride)->id;
        $this->boda()->healIfStalled($ride->refresh());
        $this->assertSame($offerId, $this->pendingOffer($ride)->id);
    }

    #[Test]
    public function only_the_first_accept_wins(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $passenger = $this->makePassenger();
        $ride = $this->requestRide($passenger);
        $offer = $this->pendingOffer($ride);

        $r = $this->boda()->accept($rider, $offer);
        $this->assertTrue($r->ok);
        $this->assertSame('accepted', $r->body['ride']['status']);
        $this->assertSame($passenger->phone, $r->body['ride']['passenger']['phone']);
        $ride->refresh();
        $this->assertSame(RideStatus::Accepted, $ride->status);
        $this->assertSame($rider->id, $ride->rider_id);
        $this->assertNotNull($ride->accepted_at);
        Event::assertDispatched(BodaRideUpdated::class, fn (BodaRideUpdated $e) => $e->rideId === $ride->id && $e->status === 'accepted');

        $again = $this->boda()->accept($rider, $offer->refresh());
        $this->assertSame(409, $again->status);
        $this->assertSame('offer_gone', $again->body['reason']);

        // The passenger now sees the rider.
        $view = RideView::forPassenger($ride);
        $this->assertSame($rider->plate, $view['rider']['plate']);
        $this->assertNotNull($view['rider']['latitude']);
        $this->assertTrue($view['can_cancel']);
    }

    #[Test]
    public function a_rider_already_on_a_ride_cannot_accept_and_the_transaction_survives(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $this->rideAcceptedBy($rider);

        $ride = BodaRide::create([
            'brand' => 'testing', 'class' => 'boda', 'passenger_id' => $this->makePassenger()->id,
            'status' => 'requested', 'pickup_latitude' => $this->pickupLat, 'pickup_longitude' => $this->pickupLng,
            'dropoff_latitude' => $this->dropoffLat, 'dropoff_longitude' => $this->dropoffLng,
            'distance_km' => 3, 'duration_minutes' => 9, 'fare' => 180, 'payment_method' => 'cash',
            'requested_at' => now(), 'dispatch_deadline' => now()->addMinutes(3),
        ]);
        $offer = BodaRideOffer::create([
            'ride_id' => $ride->id, 'rider_id' => $rider->id, 'status' => 'pending',
            'distance_km' => 0.3, 'offered_at' => now(), 'expires_at' => now()->addSeconds(20),
        ]);

        $r = $this->boda()->accept($rider, $offer);

        $this->assertSame(409, $r->status);
        $this->assertSame('already_on_a_ride', $r->body['reason']);
        // Rolled back to a savepoint: the offer is still pending, the ride still requested, and the connection works.
        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
        $this->assertSame(RideStatus::Requested, $ride->refresh()->status);
        $this->assertSame(2, BodaRide::count());
    }

    #[Test]
    public function a_second_request_while_one_is_open_is_refused_by_the_index(): void
    {
        $this->riderNearPickup(0.3);
        $this->riderNearPickup(0.6);   // a candidate for the second request, so it reaches the insert
        $passenger = $this->makePassenger();
        $first = $this->requestRide($passenger);

        $r = $this->boda()->request($passenger, $this->trip(), null);

        $this->assertSame(409, $r->status);
        $this->assertSame('open_ride_exists', $r->body['reason']);
        $this->assertSame($first->id, $r->body['ride_id']);
        $this->assertSame(1, BodaRide::count());
        // The connection is usable after the violation.
        $this->assertSame(1, BodaRideOffer::count());
    }

    #[Test]
    public function an_open_ride_with_no_riders_left_still_says_open_ride_exists(): void
    {
        $this->riderNearPickup(0.3);
        $passenger = $this->makePassenger();
        $first = $this->requestRide($passenger);

        $r = $this->boda()->request($passenger, $this->trip(), null);

        $this->assertSame(409, $r->status);
        $this->assertSame('open_ride_exists', $r->body['reason']);
        $this->assertSame($first->id, $r->body['ride_id']);
    }

    #[Test]
    public function a_rider_cancel_redispatches_with_a_fresh_deadline_and_never_back_to_them(): void
    {
        $first = $this->riderNearPickup(0.3);
        $second = $this->riderNearPickup(0.9);
        $passenger = $this->makePassenger();
        $ride = $this->acceptedRide($passenger);
        $this->assertSame($first->id, $ride->rider_id);
        $deadline = $ride->dispatch_deadline->copy();

        $this->travel(2)->minutes();
        $this->onlineNearPickup($first, 0.3);
        $this->onlineNearPickup($second, 0.9);

        $r = $this->boda()->cancelByRider($ride, $first, 'Puncture');

        $this->assertTrue($r->ok);
        $ride->refresh();
        $this->assertSame(RideStatus::Requested, $ride->status);
        $this->assertNull($ride->rider_id);
        $this->assertNull($ride->accepted_at);
        $this->assertTrue($ride->dispatch_deadline->eq(now()->addMinutes(3)));
        $this->assertTrue($ride->dispatch_deadline->gt($deadline));
        $this->assertSame($second->id, $this->pendingOffer($ride)->rider_id);
        $this->assertSame(OfferStatus::Withdrawn, BodaRideOffer::where('ride_id', $ride->id)->where('rider_id', $first->id)->first()->status);

        // No longer theirs.
        $this->assertSame(404, $this->boda()->cancelByRider($ride, $first)->status);
    }

    #[Test]
    public function a_rider_cannot_hand_back_a_ride_in_progress(): void
    {
        $this->riderNearPickup(0.3);
        $ride = $this->acceptedRide($this->makePassenger());
        $rider = BodaRider::findOrFail($ride->rider_id);
        $this->assertTrue($this->boda()->start($ride, $rider)->ok);

        $r = $this->boda()->cancelByRider($ride->refresh(), $rider);

        $this->assertSame(409, $r->status);
        $this->assertSame('ride_in_progress', $r->body['reason']);
    }

    #[Test]
    public function past_the_deadline_with_nobody_left_the_ride_ends_as_no_rider(): void
    {
        $only = $this->riderNearPickup(0.3);
        $passenger = $this->makePassenger();
        $ride = $this->requestRide($passenger);
        $this->boda()->decline($only, $this->pendingOffer($ride));
        $this->assertSame(RideStatus::Requested, $ride->refresh()->status);

        $this->travel(181)->seconds();
        $this->assertNull($this->boda()->offerNext($ride));

        $ride->refresh();
        $this->assertSame(RideStatus::NoRider, $ride->status);
        $this->assertSame('system', $ride->cancelled_by);
        $this->assertNotNull($ride->cancelled_at);
        Event::assertDispatched(BodaRideUpdated::class, fn (BodaRideUpdated $e) => $e->rideId === $ride->id && $e->status === 'no_rider');

        // The passenger can ask again.
        $this->onlineNearPickup($only, 0.3);
        $this->assertTrue($this->boda()->request($passenger, $this->trip(), null)->ok);
    }

    #[Test]
    public function the_full_lifecycle_ledgers_the_cash_commission_once(): void
    {
        $this->riderNearPickup(0.3);
        $ride = $this->acceptedRide($this->makePassenger());
        $rider = BodaRider::findOrFail($ride->rider_id);

        $early = $this->boda()->complete($ride, $rider);
        $this->assertSame(409, $early->status);
        $this->assertSame('wrong_status', $early->body['reason']);

        $this->assertSame('arrived', $this->boda()->arrived($ride, $rider)->body['ride']['status']);
        $this->assertSame('in_progress', $this->boda()->start($ride->refresh(), $rider)->body['ride']['status']);
        $done = $this->boda()->complete($ride->refresh(), $rider);

        $this->assertTrue($done->ok);
        $ride->refresh();
        $commission = round($ride->fare * 15 / 100, 2);
        $this->assertSame(RideStatus::Completed, $ride->status);
        $this->assertSame($commission, $ride->commission);
        $this->assertNotNull($ride->paid_at);
        $this->assertNotNull($ride->arrived_at);
        $this->assertNotNull($ride->started_at);
        $this->assertTrue($done->body['ride']['paid']);

        $again = $this->boda()->complete($ride, $rider);
        $this->assertTrue($again->ok);

        $entry = BodaRiderLedgerEntry::sole();
        $this->assertSame(BodaRiderLedgerEntry::CASH_COMMISSION, $entry->kind);
        $this->assertSame(-$commission, $entry->amount);
        $this->assertSame("ride:{$ride->id}:cash_commission", $entry->reference);
        $this->assertSame($ride->id, $entry->ride_id);
        $this->assertSame('testing', $entry->brand);
        $this->assertSame(-$commission, app(RiderLedger::class)->balance($rider->id));

        $today = app(RiderLedger::class)->today($rider->id);
        $this->assertSame(1, $today['rides']);
        $this->assertSame($ride->fare, $today['gross']);
        $this->assertSame(round($ride->fare - $commission, 2), $today['net']);

        // The rider pays in what they owe.
        app(RiderLedger::class)->recordAdjustment($rider->id, $commission, 'Paid at the office');
        $this->assertSame(0.0, app(RiderLedger::class)->balance($rider->id));

        // Free for the next ride.
        $this->assertSame([$rider->id], array_column(
            app(Presence::class)->nearestAvailable('testing', RideClass::Boda, $this->pickupLat, $this->pickupLng, 5),
            'rider_id',
        ));
    }

    #[Test]
    public function only_the_assigned_rider_moves_the_ride(): void
    {
        $this->riderNearPickup(0.3);
        $ride = $this->acceptedRide($this->makePassenger());
        $stranger = $this->riderNearPickup(0.5);

        $this->assertSame(404, $this->boda()->arrived($ride, $stranger)->status);
        $this->assertSame(RideStatus::Accepted, $ride->refresh()->status);
    }

    #[Test]
    public function the_passenger_may_cancel_until_the_ride_starts(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $passenger = $this->makePassenger();

        // While searching: the pending offer is withdrawn.
        $ride = $this->requestRide($passenger);
        $offer = $this->pendingOffer($ride);
        $r = $this->boda()->cancelByPassenger($ride, 'Changed my mind');
        $this->assertTrue($r->ok);
        $this->assertSame('cancelled', $r->body['ride']['status']);
        $this->assertFalse($r->body['ride']['can_cancel']);
        $this->assertSame('passenger', $ride->refresh()->cancelled_by);
        $this->assertSame('Changed my mind', $ride->cancellation_reason);
        $this->assertSame(OfferStatus::Withdrawn, $offer->refresh()->status);
        $this->assertSame(409, $this->boda()->accept($rider, $offer)->status);
        $this->assertTrue($this->boda()->cancelByPassenger($ride)->ok);   // a retry

        // Once accepted.
        $accepted = $this->acceptedRide($passenger);
        $this->assertTrue($this->boda()->cancelByPassenger($accepted)->ok);
        $this->assertSame(RideStatus::Cancelled, $accepted->refresh()->status);

        // Not once it has started.
        $started = $this->acceptedRide($passenger);
        $this->boda()->start($started, $rider);
        $refused = $this->boda()->cancelByPassenger($started->refresh());
        $this->assertSame(409, $refused->status);
        $this->assertSame('ride_in_progress', $refused->body['reason']);
        $this->assertSame(RideStatus::InProgress, $started->refresh()->status);
    }

    #[Test]
    public function each_side_rates_once_and_the_passengers_stars_feed_the_rider_average(): void
    {
        $this->riderNearPickup(0.3);
        $ratings = app(Ratings::class);

        $ride = $this->acceptedRide($this->makePassenger());
        $rider = BodaRider::findOrFail($ride->rider_id);

        $early = $ratings->rate($ride, BodaRating::PASSENGER, 5);
        $this->assertSame(409, $early->status);
        $this->assertSame('ride_not_completed', $early->body['reason']);

        $this->boda()->start($ride, $rider);
        $this->boda()->complete($ride->refresh(), $rider);
        $ride->refresh();

        $this->assertSame(201, $ratings->rate($ride, BodaRating::PASSENGER, 4, 'Safe rider')->status);
        $twice = $ratings->rate($ride, BodaRating::PASSENGER, 1);
        $this->assertSame(409, $twice->status);
        $this->assertSame('already_rated', $twice->body['reason']);
        $this->assertSame(201, $ratings->rate($ride, BodaRating::RIDER, 5)->status);

        $rider->refresh();
        $this->assertSame(1, $rider->rating_count);
        $this->assertSame(4.0, $rider->rating_average);
        $this->assertSame(2, BodaRating::count());

        // A second ride rated 5 -> 4.5.
        $this->onlineNearPickup($rider, 0.3);
        $next = $this->acceptedRide($this->makePassenger());
        $this->boda()->start($next, $rider);
        $this->boda()->complete($next->refresh(), $rider);
        $ratings->rate($next->refresh(), BodaRating::PASSENGER, 5);
        $this->assertSame(4.5, $rider->refresh()->rating_average);
    }

    #[Test]
    public function the_sweep_advances_ends_offlines_and_abandons(): void
    {
        $first = $this->riderNearPickup(0.3);
        $second = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());

        $silent = $this->riderNearPickup(1.2);
        $abandonedRider = $this->riderNearPickup(1.5);
        $abandoned = $this->rideAcceptedBy($abandonedRider);

        $this->travel(21)->seconds();
        $this->onlineNearPickup($second, 0.9);

        $out = $this->boda()->sweep();
        $this->assertSame(1, $out['advanced']);
        $this->assertSame($second->id, $this->pendingOffer($ride)->rider_id);

        $this->travel(61)->minutes();
        $this->onlineNearPickup($second, 0.9);
        $this->artisan('boda:sweep')->assertSuccessful();

        $this->assertSame(RideStatus::NoRider, $ride->refresh()->status);
        $this->assertFalse(BodaRiderPresence::findOrFail($silent->id)->online);
        $this->assertFalse(BodaRiderPresence::findOrFail($first->id)->online);
        $this->assertTrue(BodaRiderPresence::findOrFail($second->id)->online);
        $abandoned->refresh();
        $this->assertSame(RideStatus::Cancelled, $abandoned->status);
        $this->assertSame('system', $abandoned->cancelled_by);
        $this->assertSame('abandoned', $abandoned->cancellation_reason);
    }

    #[Test]
    public function presence_goes_online_pings_and_goes_offline(): void
    {
        $rider = $this->makeRider();
        $presence = app(Presence::class);

        $p = $presence->goOnline($rider, $this->pickupLat, $this->pickupLng);
        $this->assertTrue($p->online);
        $this->assertSame('testing', $p->brand);

        // A future fix is capped at now; moving north turns the heading to ~0.
        $p = $presence->ping($rider, $this->pickupLat + 0.01, $this->pickupLng, now()->addMinutes(5));
        $this->assertTrue($p->recorded_at->eq(now()));
        $this->assertTrue($p->online);
        $this->assertContains($p->heading, [0, 359, 1]);

        // Idle: nothing to announce. On a ride: the passenger's channel hears it.
        $this->assertNull($presence->announce($rider, $p));
        $ride = $this->rideAcceptedBy($rider);
        $this->assertSame($ride->id, $presence->announce($rider, $p));
        Event::assertDispatched(BodaRiderMoved::class, fn ($e) => $e->rideId === $ride->id
            && $e->broadcastOn()[0]->name === 'private-boda.ride.'.$ride->id.'.passenger');
        $ride->update(['status' => 'completed']);

        $presence->goOffline($rider);
        $this->assertFalse(BodaRiderPresence::findOrFail($rider->id)->online);
        $this->assertSame([], $presence->nearestAvailable('testing', RideClass::Boda, $this->pickupLat, $this->pickupLng, 5));
    }
}
