<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideClass;
use App\Enums\Boda\RideStatus;
use App\Enums\UserType;
use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRiderMoved;
use App\Events\Boda\BodaRideUpdated;
use App\Models\AuditLog;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\Boda\BodaRiderPresence;
use App\Models\User;
use App\Services\Boda\Tariffs;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Stuck trips, the hand-back reply, the commission rate, request throttling, account deletion. */
final class BodaHardeningTest extends QueueTestCase
{
    use BodaFixtures;

    private const SUPER = '/api/v1/super/boda';

    private const API = '/api/v1/auth/boda';

    /** @param  array<int, string>  $permissions */
    private function actAsAdmin(array $permissions = ['View Boda', 'Manage Boda']): User
    {
        $admin = $this->makeUser($permissions);
        $admin->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($admin);

        return $admin;
    }

    /** Requested, accepted and started through the dispatcher. */
    private function startedRide(User $passenger): BodaRide
    {
        $ride = $this->acceptedRide($passenger);
        $r = $this->boda()->start($ride, BodaRider::findOrFail($ride->rider_id));
        $this->assertTrue($r->ok);

        return $ride->refresh();
    }

    // ---- a trip left in progress ----

    #[Test]
    public function the_sweep_cancels_a_trip_left_in_progress_and_frees_both_sides(): void
    {
        $this->riderNearPickup(0.3);
        $passenger = $this->makePassenger();
        $ride = $this->startedRide($passenger);
        $rider = BodaRider::findOrFail($ride->rider_id);

        $this->travel(11)->hours();
        $this->assertSame(0, $this->boda()->sweep()['stale_trips']);
        $this->assertSame(RideStatus::InProgress, $ride->refresh()->status);

        $this->travel(2)->hours();
        $this->artisan('boda:sweep')->assertSuccessful();

        $ride->refresh();
        $this->assertSame(RideStatus::Cancelled, $ride->status);
        $this->assertSame('system', $ride->cancelled_by);
        $this->assertSame('stale_trip', $ride->cancellation_reason);
        $this->assertNull($ride->commission);
        $this->assertSame(0, BodaRiderLedgerEntry::where('ride_id', $ride->id)->count());

        // Both one-open-ride slots are free again.
        $this->onlineNearPickup($rider, 0.3);
        $again = $this->requestRide($passenger);
        $this->assertSame($rider->id, $this->pendingOffer($again)->rider_id);
    }

    #[Test]
    public function ops_complete_a_stuck_trip_with_the_commission_ledgered_and_audited(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, null, 'in_progress');
        $this->actAsAdmin();

        $this->postJson(self::SUPER."/rides/{$ride->id}/complete")
            ->assertOk()
            ->assertJsonPath('ride.status', 'completed')
            ->assertJsonPath('ride.commission', 30)
            ->assertJsonPath('ride.paid', true);

        $this->assertSame(-30.0, (float) BodaRiderLedgerEntry::where('ride_id', $ride->id)->sole()->amount);
        $this->assertSame(1, AuditLog::where('action', 'boda.ride.completed')->count());

        // Twice is refused and ledgers nothing more.
        $this->postJson(self::SUPER."/rides/{$ride->id}/complete")
            ->assertStatus(409)->assertJsonPath('reason', 'wrong_status')->assertJsonPath('status', 'completed');
        $this->assertSame(1, BodaRiderLedgerEntry::where('ride_id', $ride->id)->count());

        $accepted = $this->rideAcceptedBy($this->makeRider());
        $this->postJson(self::SUPER."/rides/{$accepted->id}/complete")->assertStatus(409)->assertJsonPath('status', 'accepted');
        $this->postJson(self::SUPER.'/rides/999999/complete')->assertNotFound()->assertJsonPath('reason', 'not_found');
    }

    #[Test]
    public function ops_cancel_an_in_progress_ride_with_no_commission_and_the_passenger_can_ride_again(): void
    {
        $passenger = $this->makePassenger();
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, $passenger, 'in_progress');
        $this->actAsAdmin();

        $this->postJson(self::SUPER."/rides/{$ride->id}/cancel", ['reason' => str_repeat('x', 65)])->assertStatus(400);

        $this->postJson(self::SUPER."/rides/{$ride->id}/cancel", ['reason' => 'rider_unreachable'])
            ->assertOk()
            ->assertJsonPath('ride.status', 'cancelled')
            ->assertJsonPath('ride.cancelled_by', 'system')
            ->assertJsonPath('ride.cancellation_reason', 'rider_unreachable');
        $this->assertSame(0, BodaRiderLedgerEntry::where('ride_id', $ride->id)->count());
        $this->assertSame(1, AuditLog::where('action', 'boda.ride.cancelled')->count());

        $this->postJson(self::SUPER."/rides/{$ride->id}/cancel")->assertStatus(409)->assertJsonPath('reason', 'ride_closed');

        $this->riderNearPickup(0.4);
        $this->assertTrue($this->boda()->request($passenger, $this->trip())->ok);
    }

    #[Test]
    public function closing_a_ride_needs_manage_boda(): void
    {
        $ride = $this->rideAcceptedBy($this->makeRider(), null, 'in_progress');
        $this->actAsAdmin(['View Boda']);

        $this->postJson(self::SUPER."/rides/{$ride->id}/cancel")->assertForbidden();
        $this->postJson(self::SUPER."/rides/{$ride->id}/complete")->assertForbidden();
        $this->assertSame(RideStatus::InProgress, $ride->refresh()->status);
    }

    // ---- the hand-back reply ----

    #[Test]
    public function the_hand_back_reply_never_shows_the_next_riders_assignment(): void
    {
        $first = $this->riderNearPickup(0.3);
        $second = $this->riderNearPickup(0.9);
        $ride = $this->acceptedRide($this->makePassenger());
        $this->assertSame($first->id, $ride->rider_id);

        // The next rider takes the ride the moment it is offered, before the hand-back replies.
        Event::fake([BodaRideUpdated::class, BodaRiderMoved::class]);
        Event::listen(BodaRideOffered::class, function (BodaRideOffered $e): void {
            $offer = BodaRideOffer::where('ride_id', $e->rideId)->where('status', OfferStatus::Pending->value)->firstOrFail();
            $this->boda()->accept(BodaRider::findOrFail($offer->rider_id), $offer);
        });

        $r = $this->boda()->cancelByRider($ride, $first, 'Puncture');

        $this->assertTrue($r->ok);
        $this->assertSame('requested', $r->body['ride']['status']);
        $this->assertNull($r->body['ride']['passenger']);
        $this->assertFalse($r->body['ride']['can_cancel']);

        $ride->refresh();
        $this->assertSame(RideStatus::Accepted, $ride->status);
        $this->assertSame($second->id, $ride->rider_id);
    }

    // ---- the commission rate ----

    #[Test]
    public function commission_is_charged_at_the_rate_the_ride_was_priced_under(): void
    {
        $this->riderNearPickup(0.3);
        $ride = $this->startedRide($this->makePassenger());
        $this->assertSame(15.0, $ride->commission_percent);

        app(Tariffs::class)->update('testing', RideClass::Boda, ['commission_percent' => 40]);

        $this->assertTrue($this->boda()->complete($ride, BodaRider::findOrFail($ride->rider_id))->ok);

        $expected = round($ride->fare * 0.15, 2);
        $this->assertSame($expected, $ride->refresh()->commission);
        $this->assertSame(-$expected, (float) BodaRiderLedgerEntry::where('ride_id', $ride->id)->sole()->amount);
    }

    // ---- request throttling ----

    #[Test]
    public function requesting_has_a_small_per_user_bucket_and_cancelling_is_never_throttled(): void
    {
        $router = app('router');
        $middleware = fn (string $uri): array => $router->gatherRouteMiddleware($router->getRoutes()->match(Request::create($uri, 'POST')));
        $this->assertContains(ThrottleRequests::class.':10,1,boda-request', $middleware(self::API.'/rides'));
        $this->assertNotContains(ThrottleRequests::class.':10,1,boda-request', $middleware(self::API.'/rides/1/cancel'));

        Sanctum::actingAs($this->makePassenger());
        for ($i = 0; $i < 10; $i++) {
            $this->postJson(self::API.'/rides', $this->trip())->assertStatus(422)->assertJsonPath('reason', 'no_riders_nearby');
        }
        $this->postJson(self::API.'/rides', $this->trip())->assertStatus(429);
        // A spent request bucket never blocks a cancel (ride 999999 is nobody's: a 404, not a 429).
        $this->postJson(self::API.'/rides/999999/cancel')->assertNotFound();

        // Another passenger has their own bucket.
        Sanctum::actingAs($this->makePassenger());
        $this->postJson(self::API.'/rides', $this->trip())->assertStatus(422);
    }

    // ---- account deletion ----

    #[Test]
    public function a_rider_deleting_their_account_takes_their_kyc_and_plate_and_hands_back_their_offer(): void
    {
        $riderUser = $this->makePassenger();
        $rider = $this->riderNearPickup(0.3, $riderUser);
        $next = $this->riderNearPickup(0.9);
        $plate = $rider->plate;
        $ride = $this->requestRide($this->makePassenger());
        $this->assertSame($rider->id, $this->pendingOffer($ride)->rider_id);

        Sanctum::actingAs($riderUser);
        $this->deleteJson('/api/v1/auth/account', ['phone' => $riderUser->phone])->assertOk();

        $rider->refresh();
        $this->assertNull($rider->national_id);
        $this->assertNull($rider->national_id_hmac);
        $this->assertSame('DEL-'.$rider->id, $rider->licence_number);
        $this->assertSame('DEL-'.$rider->id, $rider->plate);
        $this->assertSame('suspended', $rider->status->value);
        $this->assertSame('account_deleted', $rider->status_reason);

        $presence = BodaRiderPresence::findOrFail($rider->id);
        $this->assertFalse($presence->online);
        $this->assertNull($presence->latitude);

        // The offer moved on, and the plate is free for whoever owns the bike now.
        $this->assertSame($next->id, $this->pendingOffer($ride)->rider_id);
        $this->makeRider(null, 'pending', ['plate' => $plate]);
    }

    #[Test]
    public function deleting_an_account_closes_the_rides_nobody_can_finish_from_it(): void
    {
        $passenger = $this->makePassenger();
        $searching = $this->rideAcceptedBy($this->makeRider(), $passenger, 'requested');
        $searching->update(['rider_id' => null]);

        $riderUser = $this->makePassenger();
        $onTrip = $this->rideAcceptedBy($this->makeRider($riderUser), null, 'in_progress');

        foreach ([$passenger, $riderUser] as $user) {
            Sanctum::actingAs($user);
            $this->deleteJson('/api/v1/auth/account', ['phone' => $user->phone])->assertOk();
        }

        foreach ([$searching, $onTrip] as $ride) {
            $ride->refresh();
            $this->assertSame(RideStatus::Cancelled, $ride->status);
            $this->assertSame('account_deleted', $ride->cancellation_reason);
        }
    }
}
