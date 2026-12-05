<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Enums\UserType;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Boda\AccountDeletion;
use App\Services\Boda\OfferTransitions;
use App\Services\Boda\OfferWithdrawalOutbox;
use App\Services\Boda\Presence;
use App\Support\RedisRaw;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Tests\Feature\Queues\QueueTestCase;

final class OfferWithdrawalLifecycleTest extends QueueTestCase
{
    use BodaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Notification::fake();
        config(['boda.presence_driver' => 'database']);
    }

    #[Test]
    #[DataProvider('cancellations')]
    public function cancellation_records_one_immutable_reason_with_the_offer(string $cause, string $reason): void
    {
        $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $call = fn () => $cause === 'passenger' ? $this->boda()->cancelByPassenger($ride, 'private supplied text')
            : $this->boda()->cancelBySystem($ride, $cause === 'deleted' ? 'account_deleted' : 'private supplied text');
        $this->assertTrue($call()->ok);
        $this->assertWithdrawal($offer, $reason);
        $this->assertSame(RideStatus::Cancelled, $ride->refresh()->status);
        $call();
        $this->assertSame(1, DB::table('boda_offer_withdrawals')->count());
        $this->assertSame($reason, DB::table('boda_offer_withdrawals')->sole()->reason);
        Http::assertNothingSent();
    }

    public static function cancellations(): array
    {
        return [['passenger', 'ride_cancelled'], ['system', 'system_cancelled'], ['deleted', 'account_deleted']];
    }

    #[Test]
    public function offline_withdraws_the_current_offer_and_redispatches_without_relabelling_a_decline(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $next = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        Sanctum::actingAs($rider->user);
        $this->postJson('/api/v1/auth/boda/rider/offline')->assertOk();

        $this->assertWithdrawal($offer, 'rider_offline');
        $this->assertSame($next->id, $this->pendingOffer($ride)->rider_id);
        $this->postJson('/api/v1/auth/boda/rider/offline')->assertOk();
        $this->assertSame(1, DB::table('boda_offer_withdrawals')->count());
    }

    #[Test]
    public function staff_suspension_uses_a_machine_reason_and_keeps_the_old_offer(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $next = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $admin = $this->makeUser(['View Boda', 'Manage Boda']);
        $admin->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/super/boda/riders/'.$rider->id.'/suspend', ['reason' => 'private review text'])->assertOk();

        $this->assertWithdrawal($offer, 'rider_suspended');
        $this->assertSame($next->id, $this->pendingOffer($ride)->rider_id);
    }

    #[Test]
    public function deleting_the_account_preserves_the_offer_and_records_the_forced_withdrawal(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $next = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        Sanctum::actingAs($rider->user);
        $this->deleteJson('/api/v1/auth/account', ['phone' => $rider->user->phone])->assertOk();

        $this->assertWithdrawal($offer, 'account_deleted');
        $this->assertSame($next->id, $this->pendingOffer($ride)->rider_id);
    }

    #[Test]
    public function an_accepted_handback_has_its_own_durable_reason_after_the_offer_window(): void
    {
        $first = $this->riderNearPickup(0.3);
        $next = $this->riderNearPickup(0.9);
        $ride = $this->acceptedRide($this->makePassenger());
        $offer = BodaRideOffer::where('ride_id', $ride->id)->sole();
        $this->travel(25)->seconds();
        $this->onlineNearPickup($next, 0.9);
        $this->assertTrue($this->boda()->cancelByRider($ride, $first, 'private puncture details')->ok);

        $this->assertWithdrawal($offer, 'rider_cancelled');
        $this->assertSame($next->id, $this->pendingOffer($ride)->rider_id);
        $this->boda()->cancelByRider($ride, $first);
        $this->assertSame(1, DB::table('boda_offer_withdrawals')->count());
    }

    #[Test]
    public function voluntary_decline_and_elapsed_offers_keep_their_distinct_terminal_states(): void
    {
        $first = $this->riderNearPickup(0.3);
        $next = $this->riderNearPickup(0.9);
        $ride = $this->requestRide($this->makePassenger());
        $declined = $this->pendingOffer($ride);
        $this->assertTrue($this->boda()->decline($first, $declined)->ok);
        $this->assertSame(OfferStatus::Declined, $declined->refresh()->status);
        $expired = $this->pendingOffer($ride);
        $this->assertSame($next->id, $expired->rider_id);
        $this->travel(21)->seconds();
        $this->assertTrue($this->boda()->cancelByPassenger($ride)->ok);
        $this->assertSame(OfferStatus::Expired, $expired->refresh()->status);
        $this->assertSame(0, DB::table('boda_offer_withdrawals')->count());
        $this->assertSame('offer_gone', $this->boda()->accept($next, $expired)->body['reason']);
    }

    #[Test]
    public function outbox_failure_rolls_back_both_the_offer_and_ride_cancellation(): void
    {
        $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $outbox = Mockery::mock(OfferWithdrawalOutbox::class);
        $outbox->shouldReceive('record')->once()->andThrow(new RuntimeException('test record failure'));
        $this->app->instance(OfferWithdrawalOutbox::class, $outbox);
        try {
            $this->boda()->cancelByPassenger($ride);
            $this->fail('The cancellation must not commit without its outbox row.');
        } catch (RuntimeException $error) {
            $this->assertSame('test record failure', $error->getMessage());
        }
        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
        $this->assertSame(RideStatus::Requested, $ride->refresh()->status);
        $this->assertSame(0, DB::table('boda_offer_withdrawals')->count());
    }

    #[Test]
    public function failed_cleanup_and_logging_do_not_turn_a_committed_offline_into_an_error(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $transitions = Mockery::mock(new OfferTransitions);
        $transitions->shouldReceive('withdrawForRider')->once()->andThrow(new RuntimeException('test cleanup failure'));
        $this->app->instance(OfferTransitions::class, $transitions);
        Log::swap(new class extends NullLogger
        {
            public function warning(string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('test logger failure');
            }
        });
        Sanctum::actingAs($rider->user);
        $this->postJson('/api/v1/auth/boda/rider/offline')->assertOk();
        $this->assertFalse(BodaRiderPresence::findOrFail($rider->id)->online);
        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
        $this->app->instance(OfferTransitions::class, new OfferTransitions);
        $this->boda()->sweep();
        $this->assertWithdrawal($offer, 'rider_offline');
    }

    #[Test]
    public function stale_unavailability_does_not_withdraw_a_rider_who_is_eligible_again(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        app(Presence::class)->goOffline($rider);
        app(Presence::class)->goOnline($rider, $this->pickupLat, $this->pickupLng);
        $this->assertSame([], app(OfferTransitions::class)->withdrawForRider($rider, 'rider_offline'));
        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
        $this->assertSame(0, DB::table('boda_offer_withdrawals')->count());
    }

    #[Test]
    public function passenger_deletion_crash_is_refused_then_recovered_without_redispatch(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $this->riderNearPickup(0.9);
        $passenger = $this->makePassenger();
        $ride = $this->requestRide($passenger);
        $offer = $this->pendingOffer($ride);
        DB::transaction(function () use ($passenger): void {
            app(AccountDeletion::class)->scrub((int) $passenger->id, $passenger->phone);
            $passenger->forceFill(['status' => false, 'deleted_at' => now()])->save();
        });
        // Deliberately omit closeOut(), as if the request died after commit.
        $this->assertSame('offer_gone', $this->boda()->accept($rider, $offer)->reason());
        $this->assertNull($this->boda()->offerNext($ride));
        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
        $this->boda()->sweep();
        $this->assertSame(RideStatus::Cancelled, $ride->refresh()->status);
        $this->assertSame('account_deleted', $ride->cancellation_reason);
        $this->assertWithdrawal($offer, 'account_deleted');
        $this->boda()->sweep();
        $this->assertSame(1, DB::table('boda_offer_withdrawals')->where('ride_id', $ride->id)->count());
        $this->assertSame(1, DB::table('boda_ride_offers')->where('ride_id', $ride->id)->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function sweep_repairs_a_preexisting_pending_offer_for_an_already_assigned_rider(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->rideAcceptedBy($rider);
        $result = $this->boda()->sweep();
        $this->assertSame(1, $result['withdrawn']);
        $this->assertWithdrawal($offer, 'assigned_elsewhere');
    }

    #[Test]
    #[DataProvider('presenceDrivers')]
    public function readiness_sweep_withdraws_and_redispatches_on_both_presence_drivers(string $driver): void
    {
        $brand = 'withdraw-'.bin2hex(random_bytes(4));
        if ($driver === 'redis') {
            if (! RedisPresenceTest::redisHost()) {
                $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
            }
            RedisPresenceTest::useTestRedis($this);
            Cache::store('file')->forget('boda-presence-redis-down');
        }
        Context::add('brand', $brand);
        $rider = $this->makeRider(attrs: ['brand' => $brand]);
        $next = $this->makeRider(attrs: ['brand' => $brand]);
        $presence = app(Presence::class);
        try {
            $presence->goOnline($rider, $this->pickupLat + 0.3 / 111.195, $this->pickupLng);
            $presence->goOnline($next, $this->pickupLat + 0.9 / 111.195, $this->pickupLng);
            // Redis has the current fix; its persisted PG snapshot can lag.
            if ($driver === 'redis') {
                DB::table('boda_rider_presence')->where('rider_id', $rider->id)->update(['recorded_at' => now()->subMinutes(5)]);
            }
            $ride = $this->requestRide($this->makePassenger());
            $offer = $this->pendingOffer($ride);
            $this->assertSame($rider->id, $offer->rider_id);
            $rider->forceFill(['insurance_expires_on' => now()->subDay()->toDateString()])->save();
            $result = $this->boda()->sweep();
            $this->assertSame(1, $result['withdrawn']);
            $this->assertWithdrawal($offer, 'rider_unavailable');
            $this->assertSame($next->id, $this->pendingOffer($ride)->rider_id);
            if ($driver === 'redis') {
                $this->assertFalse(Cache::store('file')->has('boda-presence-redis-down'), 'Must exercise Redis, not fallback.');
            }
        } finally {
            if ($driver === 'redis') {
                (new RedisRaw)->command('boda', 'DEL', 'boda:geo:'.$brand.':boda', 'boda:seen:'.$brand.':boda',
                    'boda:rider:'.$rider->id, 'boda:rider:'.$next->id, 'boda:rider_user:'.$rider->user_id, 'boda:rider_user:'.$next->user_id);
            }
        }
        Http::assertNothingSent();
    }

    public static function presenceDrivers(): array
    {
        return [['database'], ['redis']];
    }

    private function assertWithdrawal(BodaRideOffer $offer, string $reason): void
    {
        $this->assertSame(OfferStatus::Withdrawn, $offer->refresh()->status);
        $row = DB::table('boda_offer_withdrawals')->where('offer_id', $offer->id)->sole();
        $this->assertSame($reason, $row->reason);
        $this->assertSame((int) $offer->ride_id, (int) $row->ride_id);
        $this->assertSame((int) $offer->rider_id, (int) $row->rider_id);
        $this->assertSame($offer->brand, $row->brand);
        $this->assertSame($offer->responded_at->format('Y-m-d H:i:s'), $row->occurred_at);
    }
}
