<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Services\Boda\BodaPushDeliveryGuard;
use App\Services\Notifications\DeliveryCondition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class BodaPushDeliveryGuardTest extends QueueTestCase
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
    public function a_live_offer_is_checked_in_one_query_without_request_brand_or_network(): void
    {
        [$rider, $ride, $offer, $condition] = $this->liveOffer();
        Context::forget('brand');
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        $deadline = app(BodaPushDeliveryGuard::class)->deadlineFor($rider->user_id, $condition);

        $this->assertCount(1, DB::connection()->getQueryLog());
        DB::connection()->disableQueryLog();
        $this->assertTrue($deadline->equalTo($offer->expires_at));
        Http::assertNothingSent();
    }

    #[Test]
    public function current_expiry_can_shorten_but_never_extend_the_queued_deadline(): void
    {
        [$rider, $ride, $offer, $condition] = $this->liveOffer();
        $guard = app(BodaPushDeliveryGuard::class);
        $offer->forceFill(['expires_at' => now()->addMinute()])->save();
        $this->assertTrue($guard->deadlineFor($rider->user_id, $condition)->equalTo($condition->expiresAt));
        $offer->forceFill(['expires_at' => now()->addSeconds(5)])->save();
        $this->assertTrue($guard->deadlineFor($rider->user_id, $condition)->equalTo($offer->expires_at));
        $this->travel(5)->seconds();
        $this->assertNull($guard->deadlineFor($rider->user_id, $condition));
    }

    #[Test]
    #[DataProvider('staleOffers')]
    public function obsolete_or_ineligible_offers_are_suppressed(string $table, string $column, mixed $value): void
    {
        [$rider, $ride, $offer, $condition] = $this->liveOffer();
        $id = match ($table) {
            'boda_rides' => $ride->id,
            'boda_ride_offers' => $offer->id,
            'boda_riders', 'boda_rider_presence' => $rider->id,
            'users' => $rider->user_id,
            'passengers' => $ride->passenger_id,
        };
        $key = $table === 'boda_rider_presence' ? 'rider_id' : 'id';
        $value = match ($value) {
            '@rider' => $rider->id,
            '@now' => now(),
            '@yesterday' => now()->subDay()->toDateString(),
            default => $value,
        };
        DB::table($table === 'passengers' ? 'users' : $table)->where($key, $id)->update([$column => $value]);

        $this->assertNull(app(BodaPushDeliveryGuard::class)->deadlineFor($rider->user_id, $condition));
        Http::assertNothingSent();
    }

    public static function staleOffers(): array
    {
        return [
            'accepted offer' => ['boda_ride_offers', 'status', 'accepted'],
            'declined offer' => ['boda_ride_offers', 'status', 'declined'],
            'withdrawn offer' => ['boda_ride_offers', 'status', 'withdrawn'],
            'expired status' => ['boda_ride_offers', 'status', 'expired'],
            'expiry boundary' => ['boda_ride_offers', 'expires_at', '@now'],
            'wrong offer brand' => ['boda_ride_offers', 'brand', 'another'],
            'cancelled ride' => ['boda_rides', 'status', 'cancelled'],
            'accepted ride' => ['boda_rides', 'status', 'accepted'],
            'already assigned' => ['boda_rides', 'rider_id', '@rider'],
            'wrong ride brand' => ['boda_rides', 'brand', 'another'],
            'wrong rider brand' => ['boda_riders', 'brand', 'another'],
            'suspended rider' => ['boda_riders', 'status', 'suspended'],
            'unverified licence' => ['boda_riders', 'licence_verified_at', null],
            'expired licence' => ['boda_riders', 'licence_expires_on', '@yesterday'],
            'unverified insurance' => ['boda_riders', 'insurance_verified_at', null],
            'expired insurance' => ['boda_riders', 'insurance_expires_on', '@yesterday'],
            'offline rider' => ['boda_rider_presence', 'online', false],
            'wrong presence brand' => ['boda_rider_presence', 'brand', 'another'],
            'inactive user' => ['users', 'status', false],
            'deleted user' => ['users', 'deleted_at', '@now'],
            'inactive passenger' => ['passengers', 'status', false],
            'deleted passenger' => ['passengers', 'deleted_at', '@now'],
        ];
    }

    #[Test]
    public function recipient_brand_ids_and_stale_snapshots_are_not_trusted(): void
    {
        [$rider, $ride, $offer, $condition] = $this->liveOffer();
        $guard = app(BodaPushDeliveryGuard::class);
        $this->assertNull($guard->deadlineFor($ride->passenger_id, $condition));
        foreach ([
            new DeliveryCondition('offer', 'another', $ride->id, $rider->id, $offer->id, CarbonImmutable::now()->addMinute()),
            new DeliveryCondition('offer', 'testing', $ride->id, $rider->id, $offer->id, CarbonImmutable::now()),
            new DeliveryCondition('offer', 'testing', $ride->id + 1000, $rider->id, $offer->id, CarbonImmutable::now()->addMinute()),
        ] as $invalid) {
            $this->assertNull($guard->deadlineFor($rider->user_id, $invalid));
        }
    }

    #[Test]
    public function cancellation_uses_authoritative_state_and_time_without_a_readiness_or_pending_gate(): void
    {
        $rider = $this->makeRider(status: 'suspended');
        $this->onlineNearPickup($rider, 0.5, online: false);
        $ride = $this->rideAcceptedBy($rider);
        $condition = new DeliveryCondition('cancelled', 'testing', $ride->id, $rider->id, null, CarbonImmutable::now()->addHour());
        $guard = app(BodaPushDeliveryGuard::class);
        $this->assertNull($guard->deadlineFor($rider->user_id, $condition));
        $ride->forceFill(['status' => RideStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => 'system'])->save();
        DB::table('users')->where('id', $ride->passenger_id)->update(['status' => false]);

        $this->assertTrue($guard->deadlineFor($rider->user_id, $condition)->equalTo(now()->addMinutes(5)));
        $this->assertNull($guard->deadlineFor($ride->passenger_id, $condition));
        $this->travel(5)->minutes();
        $this->assertNull($guard->deadlineFor($rider->user_id, $condition));
    }

    #[Test]
    public function authoritative_withdrawal_survives_offer_expiry_and_ride_reassignment(): void
    {
        [$rider, $ride, $offer] = $this->liveOffer();
        $condition = new DeliveryCondition('withdrawn', 'testing', $ride->id, $rider->id, $offer->id, CarbonImmutable::now()->addMinutes(5));
        $guard = app(BodaPushDeliveryGuard::class);
        $this->assertNull($guard->deadlineFor($rider->user_id, $condition));
        $offer->forceFill(['status' => OfferStatus::Withdrawn, 'expires_at' => now()->subMinute()])->save();
        $replacement = $this->makeRider();
        $ride->forceFill(['status' => RideStatus::Accepted, 'rider_id' => $replacement->id])->save();
        DB::table('users')->where('id', $ride->passenger_id)->update(['deleted_at' => now()]);
        $rider->forceFill(['status' => 'suspended'])->save();
        $this->onlineNearPickup($rider, 0.5, online: false);

        $this->assertTrue($guard->deadlineFor($rider->user_id, $condition)->equalTo($condition->expiresAt));
        $this->assertNull($guard->deadlineFor($replacement->user_id, $condition));
        $offer->forceFill(['status' => OfferStatus::Expired])->save();
        $this->assertNull($guard->deadlineFor($rider->user_id, $condition));
    }

    private function liveOffer(): array
    {
        $rider = $this->riderNearPickup(0.6);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);

        return [$rider, $ride, $offer, new DeliveryCondition('offer', 'testing', $ride->id, $rider->id, $offer->id, CarbonImmutable::instance($offer->expires_at))];
    }
}
