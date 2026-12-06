<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRider;
use App\Services\Notifications\DeliveryCondition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Re-read authoritative state without holding a lock across provider calls. */
final class BodaPushDeliveryGuard
{
    public function deadlineFor(int $recipientUserId, DeliveryCondition $condition): ?CarbonImmutable
    {
        $now = CarbonImmutable::now();
        if ($recipientUserId <= 0 || $condition->brand === '' || $condition->expiresAt->lte($now)) {
            return null;
        }

        if ($condition->kind === 'cancelled') {
            $ride = $this->ownedRide($recipientUserId, $condition)
                ->where('rides.status', RideStatus::Cancelled->value)
                ->where('rides.rider_id', $condition->riderId)
                ->first(['rides.id', 'rides.cancelled_at']);
            if ($ride === null) {
                return null;
            }
            $deadline = $ride->cancelled_at === null ? $condition->expiresAt
                : $condition->expiresAt->min(CarbonImmutable::parse($ride->cancelled_at)->addMinutes(5));

            return $deadline->gt($now) ? $deadline : null;
        }

        if (! in_array($condition->kind, ['offer', 'withdrawn'], true) || $condition->offerId === null) {
            return null;
        }

        $query = $this->ownedRide($recipientUserId, $condition)
            ->join('boda_ride_offers as offers', 'offers.ride_id', '=', 'rides.id')
            ->where('offers.id', $condition->offerId)
            ->where('offers.rider_id', $condition->riderId)
            ->where('offers.brand', $condition->brand);

        // A withdrawn offer belongs to its former rider even after reassignment.
        if ($condition->kind === 'withdrawn') {
            return $query->where('offers.status', OfferStatus::Withdrawn->value)->exists()
                ? $condition->expiresAt : null;
        }

        BodaRider::whereReadyToRide($query, 'riders');
        $expiresAt = $query->join('users as passengers', 'passengers.id', '=', 'rides.passenger_id')
            ->where('passengers.status', true)->whereNull('passengers.deleted_at')
            ->join('boda_rider_presence as presence', 'presence.rider_id', '=', 'riders.id')
            ->where('presence.brand', $condition->brand)
            ->where('presence.online', true)
            ->where('rides.status', RideStatus::Requested->value)
            ->whereNull('rides.rider_id')
            ->whereColumn('rides.class', 'riders.class')
            ->where('offers.status', OfferStatus::Pending->value)
            ->where('offers.expires_at', '>', $now)
            ->value('offers.expires_at');

        return $expiresAt === null ? null : $condition->expiresAt->min(CarbonImmutable::parse($expiresAt));
    }

    private function ownedRide(int $recipientUserId, DeliveryCondition $condition): Builder
    {
        return DB::table('boda_rides as rides')
            ->join('boda_riders as riders', fn ($join) => $join->where('riders.id', $condition->riderId))
            ->join('users', 'users.id', '=', 'riders.user_id')
            ->where('rides.id', $condition->rideId)
            ->where('rides.brand', $condition->brand)
            ->where('riders.brand', $condition->brand)
            ->where('riders.user_id', $recipientUserId)
            ->where('users.status', true)
            ->whereNull('users.deleted_at');
    }
}
