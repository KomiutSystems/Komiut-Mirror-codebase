<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RiderStatus;
use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Ride lock before rider/presence rows; no provider calls or second ride lock. */
final class OfferTransitions
{
    public const REASONS = [
        'ride_cancelled', 'system_cancelled', 'rider_offline', 'rider_unavailable',
        'rider_suspended', 'account_deleted', 'assigned_elsewhere', 'rider_cancelled',
    ];

    public static function lockRide(int $rideId): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(?)', [(int) crc32("boda-ride:{$rideId}")]);
        }
    }

    /** @param list<OfferStatus> $from */
    public function withdrawForRide(int $rideId, string $reason, ?int $riderId = null, array $from = [OfferStatus::Pending]): int
    {
        $this->validateReason($reason);

        return DB::transaction(function () use ($rideId, $reason, $riderId, $from): int {
            self::lockRide($rideId);
            $offers = BodaRideOffer::where('ride_id', $rideId)
                ->when($riderId !== null, fn ($query) => $query->where('rider_id', $riderId))
                ->whereIn('status', array_map(fn (OfferStatus $status) => $status->value, $from))
                ->orderBy('id')->lockForUpdate()->get();
            $changed = 0;
            foreach ($offers as $offer) {
                $changed += (int) $this->withdraw($offer, $reason);
            }

            return $changed;
        });
    }

    /** @return list<int> Ride IDs ready for redispatch after this transaction. */
    public function withdrawForRider(BodaRider $rider, ?string $reason = null): array
    {
        if ($reason !== null) {
            $this->validateReason($reason);
        }
        // The partial unique index permits only one pending offer for this rider.
        $rideId = BodaRideOffer::where('rider_id', $rider->id)
            ->where('status', OfferStatus::Pending->value)->value('ride_id');
        if ($rideId === null) {
            return [];
        }

        return DB::transaction(function () use ($rider, $reason, $rideId): array {
            self::lockRide((int) $rideId);
            $current = BodaRider::whereKey($rider->id)->lockForUpdate()->first();
            $presence = BodaRiderPresence::where('rider_id', $rider->id)->sharedLock()->first();
            $ride = BodaRide::find($rideId);
            if ($current === null || $ride === null) {
                return [];
            }
            $currentReason = $this->unavailableReason($current, $presence, $ride);
            if ($currentReason === null) {
                return [];
            }
            $offer = BodaRideOffer::where('ride_id', $rideId)->where('rider_id', $rider->id)
                ->where('status', OfferStatus::Pending->value)->lockForUpdate()->first();

            return $offer !== null && $this->withdraw($offer, $reason ?? $currentReason) ? [(int) $rideId] : [];
        });
    }

    /** Bounded repair for a crash between deactivation and its withdrawal. @return list<int> */
    public function reconcileUnavailable(int $limit = 500): array
    {
        $riderIds = DB::table('boda_ride_offers as offers')
            ->join('boda_rides as rides', 'rides.id', '=', 'offers.ride_id')
            ->join('boda_riders as riders', 'riders.id', '=', 'offers.rider_id')
            ->join('users', 'users.id', '=', 'riders.user_id')
            ->leftJoin('boda_rider_presence as presence', 'presence.rider_id', '=', 'riders.id')
            ->where('offers.status', OfferStatus::Pending->value)
            ->where(function ($query): void {
                $query->where('rides.status', '!=', RideStatus::Requested->value)
                    ->orWhereNotNull('rides.rider_id')
                    ->orWhere('users.status', false)->orWhereNotNull('users.deleted_at')
                    ->orWhereNull('presence.rider_id')->orWhere('presence.online', false)
                    ->orWhere(fn ($query) => BodaRider::whereNotReadyToRide($query, 'riders'))
                    ->orWhereExists(fn ($query) => $query->selectRaw('1')->from('boda_rides as active')
                        ->whereColumn('active.rider_id', 'riders.id')->whereIn('active.status', RideStatus::RIDER_OPEN));
            })
            ->orderBy('offers.id')->limit(min(1000, max(1, $limit)))->pluck('riders.id');
        $rides = [];
        foreach ($riderIds as $riderId) {
            $rider = BodaRider::find($riderId);
            if ($rider !== null) {
                array_push($rides, ...$this->withdrawForRider($rider));
            }
        }

        return $rides;
    }

    private function unavailableReason(BodaRider $rider, ?BodaRiderPresence $presence, BodaRide $ride): ?string
    {
        if ($rider->status_reason === 'account_deleted') {
            return 'account_deleted';
        }
        if ($ride->status === RideStatus::Cancelled) {
            return $ride->cancelled_by === 'passenger' ? 'ride_cancelled' : 'system_cancelled';
        }
        if ($ride->status !== RideStatus::Requested || $ride->rider_id !== null
            || BodaRide::where('rider_id', $rider->id)->whereIn('status', RideStatus::RIDER_OPEN)->exists()) {
            return 'assigned_elsewhere';
        }
        if ($rider->status === RiderStatus::Suspended) {
            return 'rider_suspended';
        }
        if (! $rider->readyToRide() || ! User::whereKey($rider->user_id)->where('status', true)->exists()) {
            return 'rider_unavailable';
        }

        return $presence === null || ! $presence->online ? 'rider_offline' : null;
    }

    private function withdraw(BodaRideOffer $offer, string $reason): bool
    {
        $now = CarbonImmutable::now();
        // Timing out is its own terminal state, even when cleanup discovers it.
        if ($offer->status === OfferStatus::Pending && $offer->expires_at->lt($now)) {
            $offer->forceFill(['status' => OfferStatus::Expired, 'responded_at' => $now])->save();

            return false;
        }
        $offer->forceFill(['status' => OfferStatus::Withdrawn, 'responded_at' => $now])->save();
        app(OfferWithdrawalOutbox::class)->record($offer, $reason, $now);

        return true;
    }

    private function validateReason(string $reason): void
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('Unsupported offer withdrawal reason.');
        }
    }
}
