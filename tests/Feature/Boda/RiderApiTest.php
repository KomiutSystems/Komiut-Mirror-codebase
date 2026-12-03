<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Events\Boda\BodaRiderMoved;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\Boda\BodaRiderPresence;
use App\Models\User;
use App\Services\Boda\RiderLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * The rider app's API (2026-12-03): apply, go online, ping, take offers and
 * run the trip. The rider is always the caller's own profile; another
 * rider's offer or ride is a 404.
 */
final class RiderApiTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth/boda/rider';

    /** JSON drops a whole float's .0, so money is compared as a float. */
    private static function money(float $expected): \Closure
    {
        return fn (mixed $actual): bool => is_numeric($actual) && abs((float) $actual - $expected) < 0.001;
    }

    private function actAs(User|BodaRider $who): void
    {
        Sanctum::actingAs($who instanceof BodaRider ? $who->user : $who);
        Context::add('brand', 'testing');
    }

    /** @return array<string, string> */
    private function application(array $over = []): array
    {
        return array_merge([
            'plate' => 'kmca 123a',
            'licence_number' => 'DL998877',
            'national_id' => '31234567',
            'bike_make' => 'Honda',
            'bike_model' => 'Ace 125',
            'bike_color' => 'Red',
        ], $over);
    }

    /** A requested ride with a pending offer to $rider, inserted directly. */
    private function offerTo(BodaRider $rider, ?User $passenger = null): BodaRideOffer
    {
        // 'requested' is outside the one-open-ride-per-rider index, so this never collides.
        $ride = $this->rideAcceptedBy($rider, $passenger, 'requested');
        $ride->forceFill(['rider_id' => null])->save();

        return BodaRideOffer::create([
            'brand' => 'testing',
            'ride_id' => $ride->id,
            'rider_id' => $rider->id,
            'status' => 'pending',
            'distance_km' => 0.4,
            'offered_at' => now(),
            'expires_at' => now()->addSeconds(20),
        ]);
    }

    // ---- profile and application ----

    #[Test]
    public function me_for_someone_who_never_applied_has_a_null_rider(): void
    {
        $this->actAs($this->makePassenger());

        $this->getJson(self::BASE.'/me')
            ->assertOk()
            ->assertJsonPath('rider', null)
            ->assertJsonPath('open_ride', null)
            ->assertJsonPath('offer', null);
    }

    #[Test]
    public function applying_files_a_pending_application_with_a_normalised_plate(): void
    {
        $user = $this->makePassenger();
        $this->actAs($user);

        $r = $this->postJson(self::BASE.'/apply', $this->application())
            ->assertCreated()
            ->assertJsonPath('rider.status', 'pending')
            ->assertJsonPath('rider.plate', 'KMCA123A')
            ->assertJsonPath('rider.online', false)
            ->assertJsonPath('rider.bike.make', 'Honda');

        $this->assertArrayNotHasKey('national_id', $r->json('rider'));
        $rider = BodaRider::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('testing', $rider->brand);
        $this->assertSame('31234567', $rider->national_id);
        $this->assertSame((int) $rider->id, $r->json('rider.id'));

        $this->getJson(self::BASE.'/me')->assertOk()->assertJsonPath('rider.status', 'pending')->assertJsonPath('balance', self::money(0.0));
    }

    #[Test]
    public function a_second_application_is_refused_unless_the_first_was_rejected(): void
    {
        foreach (['pending', 'approved', 'suspended'] as $status) {
            $rider = $this->makeRider(null, $status);
            $this->actAs($rider);

            $this->postJson(self::BASE.'/apply', $this->application(['plate' => 'KDA '.$rider->id.'B']))
                ->assertStatus(409)
                ->assertJsonPath('reason', 'already_applied')
                ->assertJsonPath('status', $status);
        }
    }

    #[Test]
    public function a_rejected_rider_can_apply_again_and_goes_back_to_pending(): void
    {
        $rider = $this->makeRider(null, 'rejected', ['status_reason' => 'Blurry licence']);
        $this->actAs($rider);

        $this->postJson(self::BASE.'/apply', $this->application(['plate' => 'KMDD 777Z']))
            ->assertCreated()
            ->assertJsonPath('rider.id', (int) $rider->id)
            ->assertJsonPath('rider.status', 'pending')
            ->assertJsonPath('rider.status_reason', null)
            ->assertJsonPath('rider.plate', 'KMDD777Z');

        $this->assertSame(1, BodaRider::where('user_id', $rider->user_id)->count());
    }

    #[Test]
    public function a_plate_already_registered_to_another_rider_is_refused(): void
    {
        $taken = $this->makeRider();
        $this->actAs($this->makePassenger());

        // Same plate, different spacing and case.
        $spaced = strtolower(substr($taken->plate, 0, 3).'-'.substr($taken->plate, 3));
        $this->postJson(self::BASE.'/apply', $this->application(['plate' => $spaced]))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'plate_taken');

        // A rejected rider keeping their own plate is not "taken".
        $rejected = $this->makeRider(null, 'rejected');
        $this->actAs($rejected);
        $this->postJson(self::BASE.'/apply', $this->application(['plate' => $rejected->plate]))->assertCreated();
    }

    #[Test]
    public function an_incomplete_application_is_a_validation_error(): void
    {
        $this->actAs($this->makePassenger());

        $this->postJson(self::BASE.'/apply', [])
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['plate', 'licence_number', 'national_id']]);

        $this->postJson(self::BASE.'/apply', $this->application(['plate' => '- -']))
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['plate']]);

        $this->postJson(self::BASE.'/apply', $this->application(['national_id' => str_repeat('9', 21)]))
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['national_id']]);

        $this->assertSame(0, BodaRider::count());
    }

    #[Test]
    public function me_shows_the_profile_balance_open_ride_and_live_offer(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.3);
        app(RiderLedger::class)->recordAdjustment((int) $rider->id, -45.5, 'opening');
        $offer = $this->offerTo($rider);
        $this->actAs($rider);

        $this->getJson(self::BASE.'/me')
            ->assertOk()
            ->assertJsonPath('rider.status', 'approved')
            ->assertJsonPath('rider.plate', $rider->plate)
            ->assertJsonPath('rider.online', true)
            ->assertJsonPath('balance', self::money(-45.5))
            ->assertJsonPath('open_ride', null)
            ->assertJsonPath('offer.id', (int) $offer->id);

        // On a ride: the ride shows, no offer.
        $offer->forceFill(['status' => 'withdrawn'])->save();
        $ride = $this->rideAcceptedBy($rider);
        $this->getJson(self::BASE.'/me')
            ->assertOk()
            ->assertJsonPath('open_ride.id', (int) $ride->id)
            ->assertJsonPath('open_ride.status', 'accepted')
            ->assertJsonPath('open_ride.passenger.phone', $ride->passenger->phone)
            ->assertJsonPath('offer', null);
    }

    // ---- who may do what ----

    #[Test]
    public function someone_who_is_not_a_rider_is_refused_everywhere_but_apply_and_me(): void
    {
        $this->actAs($this->makePassenger());

        $calls = [
            ['POST', '/online', ['latitude' => -1.28, 'longitude' => 36.82]],
            ['POST', '/offline', []],
            ['POST', '/location', ['latitude' => -1.28, 'longitude' => 36.82]],
            ['GET', '/earnings', []],
            ['GET', '/offer', []],
            ['POST', '/offers/1/accept', []],
            ['POST', '/offers/1/decline', []],
            ['GET', '/rides', []],
            ['GET', '/rides/1', []],
            ['POST', '/rides/1/arrived', []],
            ['POST', '/rides/1/start', []],
            ['POST', '/rides/1/complete', []],
            ['POST', '/rides/1/cancel', []],
            ['POST', '/rides/1/rate', ['stars' => 5]],
        ];

        foreach ($calls as [$method, $path, $body]) {
            $this->json($method, self::BASE.$path, $body)
                ->assertStatus(403)
                ->assertJsonPath('reason', 'not_a_rider');
        }
    }

    #[Test]
    public function a_rider_who_is_not_approved_cannot_go_online_or_take_offers(): void
    {
        foreach (['pending', 'suspended', 'rejected'] as $status) {
            $rider = $this->makeRider(null, $status);
            $offer = $this->offerTo($rider);
            $this->actAs($rider);

            $this->postJson(self::BASE.'/online', ['latitude' => -1.28, 'longitude' => 36.82])
                ->assertStatus(403)->assertJsonPath('reason', 'not_approved')->assertJsonPath('status', $status);
            $this->getJson(self::BASE.'/offer')->assertStatus(403)->assertJsonPath('reason', 'not_approved');
            $this->postJson(self::BASE."/offers/{$offer->id}/accept")->assertStatus(403)->assertJsonPath('reason', 'not_approved');
            $this->postJson(self::BASE."/offers/{$offer->id}/decline")->assertStatus(403)->assertJsonPath('reason', 'not_approved');

            $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
            $offer->forceFill(['status' => 'withdrawn'])->save();
        }
    }

    // ---- online, offline, location ----

    #[Test]
    public function an_approved_rider_goes_online_and_offline(): void
    {
        $rider = $this->makeRider();
        $this->actAs($rider);

        $this->postJson(self::BASE.'/online', ['latitude' => 100, 'longitude' => 36.82])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['latitude']]);

        $this->postJson(self::BASE.'/online', ['latitude' => -1.2864, 'longitude' => 36.825])
            ->assertOk()
            ->assertJsonPath('rider.online', true)
            ->assertJsonPath('rider.latitude', -1.2864)
            ->assertJsonPath('rider.recorded_at', now()->toIso8601String());
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online);

        $this->postJson(self::BASE.'/offline')->assertOk()->assertJsonPath('rider.online', false);
        $this->assertFalse(BodaRiderPresence::findOrFail($rider->id)->online);
    }

    #[Test]
    public function a_location_ping_moves_the_rider_and_is_quiet_off_a_ride(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 1.0, 20);
        $this->actAs($rider);

        $this->postJson(self::BASE.'/location', ['latitude' => -1.2800, 'longitude' => 36.8200])
            ->assertStatus(202)
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('ride_id', null)
            ->assertJsonPath('recorded_at', now()->toIso8601String());

        $p = BodaRiderPresence::findOrFail($rider->id);
        $this->assertSame(-1.28, (float) $p->latitude);
        $this->assertTrue($p->online);   // a ping never changes online
        Event::assertNotDispatched(BodaRiderMoved::class);

        $this->postJson(self::BASE.'/location', ['latitude' => 'north', 'longitude' => 36.82])->assertStatus(400);
        $this->postJson(self::BASE.'/location', ['latitude' => -1.28, 'longitude' => 36.82, 'fixed_at' => 'yesterday-ish'])->assertStatus(400);
    }

    #[Test]
    public function a_ping_on_an_open_ride_reaches_the_passenger(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.5);
        $ride = $this->rideAcceptedBy($rider);
        $this->actAs($rider);

        $this->postJson(self::BASE.'/location', ['latitude' => -1.2850, 'longitude' => 36.8250])
            ->assertStatus(202)
            ->assertJsonPath('ride_id', (int) $ride->id);

        Event::assertDispatched(BodaRiderMoved::class, fn (BodaRiderMoved $e): bool => $e->rideId === (int) $ride->id
            && abs($e->latitude - -1.2850) < 1e-9 && abs($e->longitude - 36.8250) < 1e-9
            && $e->recordedAt === now()->toIso8601String());
    }

    #[Test]
    public function an_older_fix_does_not_move_the_rider_back_and_offsets_are_honoured(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.5, 25);
        $this->actAs($rider);

        // A Nairobi-time fix 10s ago is stored as the same instant.
        $tenAgo = now()->subSeconds(10);
        $this->postJson(self::BASE.'/location', [
            'latitude' => -1.2700, 'longitude' => 36.8100,
            'fixed_at' => $tenAgo->copy()->setTimezone('Africa/Nairobi')->toIso8601String(),
        ])->assertStatus(202)->assertJsonPath('accepted', true)->assertJsonPath('recorded_at', $tenAgo->toIso8601String());
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->recorded_at->eq($tenAgo));

        // A fix older than the one held is ignored.
        $this->postJson(self::BASE.'/location', [
            'latitude' => -1.2000, 'longitude' => 36.9000,
            'fixed_at' => now()->subSeconds(30)->toIso8601String(),
        ])->assertStatus(202)->assertJsonPath('accepted', false);
        $this->assertSame(-1.27, (float) BodaRiderPresence::findOrFail($rider->id)->latitude);
    }

    #[Test]
    public function location_pings_have_their_own_rate_limit_bucket(): void
    {
        $route = app('router')->getRoutes()->match(Request::create(self::BASE.'/location', 'POST'));
        $middleware = app('router')->gatherRouteMiddleware($route);
        $this->assertContains(\Illuminate\Routing\Middleware\ThrottleRequests::class.':30,1,boda-ping', $middleware);
        $this->assertNotContains(\Illuminate\Routing\Middleware\ThrottleRequests::class.':api', $middleware);

        $rider = $this->makeRider();
        $this->actAs($rider);

        for ($i = 0; $i < 30; $i++) {
            $this->postJson(self::BASE.'/location', ['latitude' => -1.28, 'longitude' => 36.82])->assertStatus(202);
        }
        // The shared 60/min still has all 60 for other calls: the pings did not count against it.
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(self::BASE.'/me')->assertOk();
        }
        $this->getJson(self::BASE.'/me')->assertStatus(429);   // and that limiter is live here
        // The ping bucket itself is 30 a minute.
        $this->postJson(self::BASE.'/location', ['latitude' => -1.28, 'longitude' => 36.82])->assertStatus(429);
    }

    // ---- offers ----

    #[Test]
    public function the_offered_rider_sees_the_offer_and_takes_the_ride(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $other = $this->riderNearPickup(2.0);
        $passenger = $this->makePassenger();
        $ride = $this->requestRide($passenger);
        $offer = $this->pendingOffer($ride);
        $this->assertSame((int) $rider->id, (int) $offer->rider_id);

        $this->actAs($other);
        $this->getJson(self::BASE.'/offer')->assertOk()->assertJsonPath('offer', null);

        $this->actAs($rider);
        $this->getJson(self::BASE.'/offer')
            ->assertOk()
            ->assertJsonPath('offer.id', (int) $offer->id)
            ->assertJsonPath('offer.ride_id', (int) $ride->id)
            ->assertJsonPath('offer.fare', self::money((float) $ride->fare))
            ->assertJsonPath('offer.payment_method', 'cash')
            ->assertJsonPath('offer.seconds_left', 20);

        $this->postJson(self::BASE."/offers/{$offer->id}/accept")
            ->assertOk()
            ->assertJsonPath('ride.id', (int) $ride->id)
            ->assertJsonPath('ride.status', 'accepted')
            ->assertJsonPath('ride.can_cancel', true)
            ->assertJsonPath('ride.passenger.phone', $passenger->phone);

        $this->assertSame(RideStatus::Accepted, $ride->refresh()->status);
        $this->assertSame((int) $rider->id, $ride->rider_id);
        $this->getJson(self::BASE.'/offer')->assertOk()->assertJsonPath('offer', null);
    }

    #[Test]
    public function another_riders_offer_is_a_404(): void
    {
        $mine = $this->makeRider();
        $offer = $this->offerTo($mine);
        $intruder = $this->makeRider();
        $this->actAs($intruder);

        $this->postJson(self::BASE."/offers/{$offer->id}/accept")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->postJson(self::BASE."/offers/{$offer->id}/decline")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->postJson(self::BASE.'/offers/999999/accept')->assertNotFound()->assertJsonPath('reason', 'not_found');

        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
        $this->assertSame(RideStatus::Requested, $offer->ride->refresh()->status);
    }

    #[Test]
    public function an_expired_offer_cannot_be_taken(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);

        $this->travel(21)->seconds();
        $this->actAs($rider);

        $this->postJson(self::BASE."/offers/{$offer->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'offer_gone');
        $this->assertNull($ride->refresh()->rider_id);
    }

    #[Test]
    public function declining_passes_the_ride_to_the_next_rider(): void
    {
        $near = $this->riderNearPickup(0.4);
        $next = $this->riderNearPickup(1.2);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->assertSame((int) $near->id, (int) $offer->rider_id);

        $this->actAs($near);
        $this->postJson(self::BASE."/offers/{$offer->id}/decline")
            ->assertOk()
            ->assertJsonPath('declined', true)
            ->assertJsonPath('offer_id', (int) $offer->id);
        // Repeating it is harmless.
        $this->postJson(self::BASE."/offers/{$offer->id}/decline")->assertOk();

        $this->assertSame(OfferStatus::Declined, $offer->refresh()->status);
        $this->assertSame((int) $next->id, (int) $this->pendingOffer($ride)->rider_id);
    }

    #[Test]
    public function an_accepted_offer_cannot_be_declined(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $ride = $this->acceptedRide($this->makePassenger());
        $offer = BodaRideOffer::where('ride_id', $ride->id)->where('rider_id', $rider->id)->firstOrFail();
        $this->actAs($rider);

        $this->postJson(self::BASE."/offers/{$offer->id}/decline")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'already_accepted')
            ->assertJsonPath('ride_id', (int) $ride->id);
        $this->assertSame(RideStatus::Accepted, $ride->refresh()->status);
    }

    #[Test]
    public function a_rider_already_on_a_ride_cannot_take_another(): void
    {
        $rider = $this->makeRider();
        $this->rideAcceptedBy($rider);
        $offer = $this->offerTo($rider);
        $this->actAs($rider);

        $this->postJson(self::BASE."/offers/{$offer->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'already_on_a_ride');

        // Rolled back whole: the offer is still pending, the ride unassigned.
        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
        $this->assertNull($offer->ride->refresh()->rider_id);
    }

    // ---- the trip ----

    #[Test]
    public function the_rider_runs_the_trip_from_arrival_to_cash_completion(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider);
        $this->actAs($rider);
        $base = self::BASE."/rides/{$ride->id}";

        $this->postJson($base.'/arrived')->assertOk()->assertJsonPath('ride.status', 'arrived')->assertJsonPath('ride.arrived_at', now()->toIso8601String());
        $this->postJson($base.'/arrived')->assertOk()->assertJsonPath('ride.status', 'arrived');   // a retry
        $this->postJson($base.'/start')->assertOk()->assertJsonPath('ride.status', 'in_progress')->assertJsonPath('ride.can_cancel', false);
        $this->postJson($base.'/complete')
            ->assertOk()
            ->assertJsonPath('ride.status', 'completed')
            ->assertJsonPath('ride.paid', true)
            ->assertJsonPath('ride.commission', self::money(30.0))
            ->assertJsonPath('ride.passenger.phone', null);
        $this->postJson($base.'/complete')->assertOk();   // a retry writes nothing more

        $this->assertSame(1, BodaRiderLedgerEntry::where('rider_id', $rider->id)->count());
        $this->getJson(self::BASE.'/earnings')
            ->assertOk()
            ->assertJsonPath('balance', self::money(-30.0))
            ->assertJsonPath('today.rides', 1)
            ->assertJsonPath('today.gross', self::money(200.0))
            ->assertJsonPath('today.commission', self::money(30.0))
            ->assertJsonPath('today.net', self::money(170.0))
            ->assertJsonPath('entries.0.kind', 'cash_commission')
            ->assertJsonPath('entries.0.amount', self::money(-30.0))
            ->assertJsonPath('entries.0.ride_id', (int) $ride->id)
            ->assertJsonPath('total', 1);

        $this->getJson($base)->assertOk()->assertJsonPath('ride.status', 'completed');
    }

    #[Test]
    public function a_step_out_of_order_is_refused(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider);
        $this->actAs($rider);

        $this->postJson(self::BASE."/rides/{$ride->id}/complete")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'wrong_status')
            ->assertJsonPath('status', 'accepted');

        $ride->forceFill(['status' => 'cancelled', 'cancelled_by' => 'passenger', 'cancelled_at' => now()])->save();
        $this->postJson(self::BASE."/rides/{$ride->id}/arrived")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'wrong_status')
            ->assertJsonPath('status', 'cancelled');
        $this->postJson(self::BASE."/rides/{$ride->id}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ride_closed');
    }

    #[Test]
    public function another_riders_ride_is_a_404_for_every_step(): void
    {
        $owner = $this->makeRider();
        $ride = $this->rideAcceptedBy($owner, null, 'in_progress');
        $intruder = $this->makeRider();
        $this->actAs($intruder);

        $this->getJson(self::BASE."/rides/{$ride->id}")->assertNotFound()->assertJsonPath('reason', 'not_found');
        foreach (['arrived', 'start', 'complete', 'cancel'] as $step) {
            $this->postJson(self::BASE."/rides/{$ride->id}/{$step}")->assertNotFound()->assertJsonPath('reason', 'not_found');
        }
        $ride->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
        $this->postJson(self::BASE."/rides/{$ride->id}/rate", ['stars' => 1])->assertNotFound()->assertJsonPath('reason', 'not_found');

        $this->assertSame(RideStatus::Completed, $ride->refresh()->status);
        $this->assertSame((int) $owner->id, $ride->rider_id);
        $this->assertSame(0, BodaRiderLedgerEntry::count());
        $this->assertSame(0, BodaRating::count());
        $this->getJson(self::BASE.'/rides')->assertOk()->assertJsonPath('total', 0);
    }

    #[Test]
    public function handing_a_ride_back_sends_it_to_the_next_rider_never_this_one(): void
    {
        $first = $this->riderNearPickup(0.4);
        $second = $this->riderNearPickup(1.5);
        $ride = $this->acceptedRide($this->makePassenger());
        $this->assertSame((int) $first->id, $ride->rider_id);
        $this->actAs($first);

        $this->postJson(self::BASE."/rides/{$ride->id}/cancel", ['reason' => 'Puncture'])
            ->assertOk()
            ->assertJsonPath('ride.status', 'requested')
            ->assertJsonPath('ride.can_cancel', false)
            ->assertJsonPath('ride.passenger', null);

        $ride->refresh();
        $this->assertSame(RideStatus::Requested, $ride->status);
        $this->assertNull($ride->rider_id);
        $this->assertSame((int) $second->id, (int) $this->pendingOffer($ride)->rider_id);

        // No longer mine.
        $this->getJson(self::BASE."/rides/{$ride->id}")->assertNotFound();
        $this->getJson(self::BASE.'/offer')->assertOk()->assertJsonPath('offer', null);
        $this->postJson(self::BASE."/rides/{$ride->id}/cancel")->assertNotFound();
    }

    #[Test]
    public function a_started_ride_cannot_be_handed_back(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, null, 'in_progress');
        $this->actAs($rider);

        $this->postJson(self::BASE."/rides/{$ride->id}/cancel", ['reason' => str_repeat('x', 256)])->assertStatus(400);
        $this->postJson(self::BASE."/rides/{$ride->id}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ride_in_progress');
        $this->assertSame(RideStatus::InProgress, $ride->refresh()->status);
    }

    #[Test]
    public function a_rider_suspended_mid_trip_can_still_finish_it(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, null, 'in_progress');
        $rider->forceFill(['status' => 'suspended'])->save();
        $this->actAs($rider);

        $this->postJson(self::BASE.'/location', ['latitude' => -1.28, 'longitude' => 36.82])->assertStatus(202);
        $this->postJson(self::BASE."/rides/{$ride->id}/complete")->assertOk()->assertJsonPath('ride.status', 'completed');
        $this->postJson(self::BASE.'/offline')->assertOk();
        $this->getJson(self::BASE.'/earnings')->assertOk()->assertJsonPath('balance', self::money(-30.0));
    }

    #[Test]
    public function the_rider_rates_the_passenger_once_after_completion(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, null, 'in_progress');
        $this->actAs($rider);
        $url = self::BASE."/rides/{$ride->id}/rate";

        $this->postJson($url, ['stars' => 5])->assertStatus(409)->assertJsonPath('reason', 'ride_not_completed');

        $ride->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
        $this->postJson($url, ['stars' => 6])->assertStatus(400)->assertJsonStructure(['errors' => ['stars']]);
        $this->postJson($url, [])->assertStatus(400);

        $this->postJson($url, ['stars' => 4, 'comment' => 'On time'])
            ->assertCreated()
            ->assertJsonPath('rating.rater', 'rider')
            ->assertJsonPath('rating.stars', 4)
            ->assertJsonPath('rating.comment', 'On time');
        $this->postJson($url, ['stars' => 5])->assertStatus(409)->assertJsonPath('reason', 'already_rated');

        // The rider rating the passenger does not touch the rider's own average.
        $this->assertSame(0, (int) $rider->refresh()->rating_count);
    }

    #[Test]
    public function ride_history_lists_only_my_rides_newest_first(): void
    {
        $rider = $this->makeRider();
        $old = $this->rideAcceptedBy($rider, null, 'completed');
        $new = $this->rideAcceptedBy($rider, null, 'accepted');
        $this->rideAcceptedBy($this->makeRider(), null, 'completed');
        $this->actAs($rider);

        $this->getJson(self::BASE.'/rides')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 1)
            ->assertJsonPath('rides.0.id', (int) $new->id)
            ->assertJsonPath('rides.1.id', (int) $old->id)
            ->assertJsonPath('rides.1.passenger.phone', null);

        $this->getJson(self::BASE.'/rides?page=0')->assertStatus(400);
    }

    #[Test]
    public function earnings_show_payouts_and_adjustments_in_the_balance(): void
    {
        $rider = $this->makeRider();
        $ledger = app(RiderLedger::class);
        $ledger->record($rider, BodaRiderLedgerEntry::CASH_COMMISSION, -60, 'ride:test:cash_commission');
        $ledger->recordAdjustment((int) $rider->id, 60, 'Paid in at the office');
        $ledger->recordPayout((int) $rider->id, 25, 'Bonus paid');
        $this->actAs($rider);

        $r = $this->getJson(self::BASE.'/earnings')
            ->assertOk()
            ->assertJsonPath('balance', self::money(-25.0))
            ->assertJsonPath('today.rides', 0)
            ->assertJsonPath('total', 3);

        $this->assertEqualsCanonicalizing(['cash_commission', 'adjustment', 'payout'], array_column($r->json('entries'), 'kind'));
        $this->getJson(self::BASE.'/earnings?page=abc')->assertStatus(400);
    }
}
