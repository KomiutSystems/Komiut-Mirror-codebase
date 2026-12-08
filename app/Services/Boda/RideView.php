<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRideReport;
use App\Models\Boda\BodaRiderPresence;
use App\Models\User;
use App\Services\Geo\GeoDistance;
use Carbon\CarbonInterface;

/** The one Ride JSON shape, for the passenger and for the rider. */
final class RideView
{
    /** @return array<string, mixed> */
    public static function forPassenger(BodaRide $ride): array
    {
        $status = $ride->status;
        $rider = $ride->rider_id !== null ? ($ride->relationLoaded('rider') ? $ride->rider : $ride->rider()->with(['user', 'presence'])->first()) : null;

        return self::base($ride) + [
            'can_cancel' => $status->passengerCanCancel(),
            'rider' => $rider !== null ? self::riderCard($ride, $rider, $status->isActiveForRider()) : null,
            'rating' => self::passengerRating($ride),
            'reports' => self::passengerReports($ride),
        ];
    }

    /** @return array<string, mixed> */
    public static function forRider(BodaRide $ride): array
    {
        $status = $ride->status;
        $passenger = $ride->relationLoaded('passenger') ? $ride->passenger : $ride->passenger()->first();
        $assigned = $ride->rider_id !== null;

        // Charged once completed; while the trip is live, the ceiling frozen at accept.
        $commission = $ride->commission ?? ($status->isActiveForRider() ? $ride->commission_ceiling : null);

        return self::base($ride) + [
            'can_cancel' => $assigned && $status->riderCanCancel(),
            'commission' => $commission,
            'kept' => self::kept($ride, $commission),
            'passenger' => $assigned && $passenger !== null ? [
                'name' => self::name($passenger),
                // Phone only while the trip is live: no contact after it ends.
                'phone' => $status->isActiveForRider() ? $passenger->phone : null,
            ] : null,
        ];
    }

    /**
     * A pending offer as the rider sees it.
     *
     * @return array<string, mixed>
     */
    public static function offer(BodaRideOffer $offer): array
    {
        $ride = $offer->relationLoaded('ride') ? $offer->ride : $offer->ride()->first();

        return [
            'id' => (int) $offer->id,
            'ride_id' => (int) $offer->ride_id,
            'status' => $offer->status->value,
            'pickup' => self::point($ride->pickup_latitude, $ride->pickup_longitude, $ride->pickup_address),
            'dropoff' => self::point($ride->dropoff_latitude, $ride->dropoff_longitude, $ride->dropoff_address),
            'fare' => (float) $ride->fare,
            'currency' => (string) config('boda.currency', 'KES'),
            'payment_method' => $ride->payment_method->value,
            'distance_km' => (float) $ride->distance_km,
            'duration_minutes' => (int) $ride->duration_minutes,
            'distance_to_pickup_km' => (float) $offer->distance_km,
            // Against today's cap when offered; null on offers made before this was recorded.
            'commission' => $offer->commission,
            'kept' => self::kept($ride, $offer->commission),
            'offered_at' => self::time($offer->offered_at),
            'expires_at' => self::time($offer->expires_at),
            'seconds_left' => max(0, (int) now()->diffInSeconds($offer->expires_at, false)),
        ];
    }

    /** Late taps can show expiry before the sweep, without mutating the offer or dispatch. */
    public static function historicalOffer(BodaRideOffer $offer): array
    {
        $view = self::offer($offer);
        $pending = $offer->status === OfferStatus::Pending;
        if ($pending && $offer->expires_at->lt(now())) {
            $view['status'] = OfferStatus::Expired->value;
        }
        if (! $pending || $view['status'] === OfferStatus::Expired->value) {
            $view['seconds_left'] = 0;
        }
        $view['offered_at'] = $offer->offered_at?->copy()->utc()->toIso8601String();
        $view['expires_at'] = $offer->expires_at?->copy()->utc()->toIso8601String();

        return $view;
    }

    /**
     * The rider's own profile card (GET boda/rider/me).
     *
     * @return array<string, mixed>
     */
    public static function rider(BodaRider $rider): array
    {
        $presence = app(Presence::class)->live($rider);

        return [
            'id' => (int) $rider->id,
            'status' => $rider->status->value,
            'status_reason' => $rider->status_reason,
            'class' => $rider->class->value,
            'plate' => $rider->plate,
            'bike' => self::bike($rider),
            'rating' => $rider->rating_average,
            'rating_count' => (int) $rider->rating_count,
            'online' => (bool) ($presence?->online ?? false),
            'latitude' => $presence?->latitude,
            'longitude' => $presence?->longitude,
            'recorded_at' => self::time($presence?->recorded_at),
            'approved_at' => self::time($rider->approved_at),
            // Why the server last took the rider offline; null once they go online or offline themselves.
            'offline_reason' => ($presence?->online ?? false) ? null : $presence?->offline_reason,
        ];
    }

    /** @return array<string, mixed> */
    private static function base(BodaRide $ride): array
    {
        return [
            'id' => (int) $ride->id,
            'status' => $ride->status->value,
            'class' => $ride->class->value,
            'pickup' => self::point($ride->pickup_latitude, $ride->pickup_longitude, $ride->pickup_address),
            'dropoff' => self::point($ride->dropoff_latitude, $ride->dropoff_longitude, $ride->dropoff_address),
            'distance_km' => (float) $ride->distance_km,
            'duration_minutes' => (int) $ride->duration_minutes,
            'fare' => (float) $ride->fare,
            'currency' => (string) config('boda.currency', 'KES'),
            'payment_method' => $ride->payment_method->value,
            'paid' => $ride->paid_at !== null,
            'cancelled_by' => $ride->cancelled_by,
            'cancellation_reason' => $ride->cancellation_reason,
            'requested_at' => self::time($ride->requested_at),
            'searching_until' => $ride->status === RideStatus::Requested ? self::time($ride->dispatch_deadline) : null,
            'accepted_at' => self::time($ride->accepted_at),
            'arrived_at' => self::time($ride->arrived_at),
            'started_at' => self::time($ride->started_at),
            'completed_at' => self::time($ride->completed_at),
            'cancelled_at' => self::time($ride->cancelled_at),
        ];
    }

    /** @return array<string, mixed> */
    private static function riderCard(BodaRide $ride, BodaRider $rider, bool $live): array
    {
        $user = $rider->relationLoaded('user') ? $rider->user : $rider->user()->first();
        // The live fix only while it is shown: Postgres lags Redis by up to the persist interval.
        $p = $live ? app(Presence::class)->live($rider) : null;

        return [
            'id' => (int) $rider->id,
            'name' => $user !== null ? self::name($user) : null,
            'phone' => $live ? $user?->phone : null,
            'plate' => $rider->plate,
            'bike' => self::bike($rider),
            'rating' => $rider->rating_average,
            // Position only while the rider is on the way or riding.
            'latitude' => $live ? $p?->latitude : null,
            'longitude' => $live ? $p?->longitude : null,
            'heading' => $live ? $p?->heading : null,
            'recorded_at' => $live ? self::time($p?->recorded_at) : null,
            'distance_to_pickup_km' => $ride->status === RideStatus::Accepted ? self::riderToPickupKm($ride, $p) : null,
            // One Redis GET, only while accepted; the job fills it from the router.
            'minutes_to_pickup' => $live && $ride->status === RideStatus::Accepted ? app(PickupEta::class)->minutes((int) $ride->id, (int) $rider->id) : null,
        ];
    }

    /**
     * The passenger's own rating. Only a completed ride can be rated: no query otherwise (the poll stays as it is).
     *
     * @return array{stars: int, tags: list<string>, comment: ?string}|null
     */
    private static function passengerRating(BodaRide $ride): ?array
    {
        if ($ride->status !== RideStatus::Completed) {
            return null;
        }
        $r = $ride->relationLoaded('passengerRating') ? $ride->passengerRating : $ride->passengerRating()->first();

        return $r instanceof BodaRating ? ['stars' => (int) $r->stars, 'tags' => array_values($r->tags ?? []), 'comment' => $r->comment] : null;
    }

    /**
     * The passenger's reports. Only an ended ride with a rider can have one: no query otherwise.
     *
     * @return list<array{id: int, reason: string, status: string}>
     */
    private static function passengerReports(BodaRide $ride): array
    {
        if (! in_array($ride->status, [RideStatus::Completed, RideStatus::Cancelled], true)) {
            return [];
        }
        $reports = $ride->relationLoaded('passengerReports') ? $ride->passengerReports : $ride->passengerReports()->get();

        return $reports->map(fn (BodaRideReport $r): array => ['id' => (int) $r->id, 'reason' => $r->reason, 'status' => $r->status])->values()->all();
    }

    /** @return array{make: ?string, model: ?string, color: ?string} */
    private static function bike(BodaRider $rider): array
    {
        return ['make' => $rider->bike_make, 'model' => $rider->bike_model, 'color' => $rider->bike_color];
    }

    /** @return array{lat: float, lng: float, address: ?string} */
    private static function point(mixed $lat, mixed $lng, ?string $address): array
    {
        return ['lat' => (float) $lat, 'lng' => (float) $lng, 'address' => $address];
    }

    private static function name(User $user): string
    {
        return trim(($user->firstname ?? '').' '.($user->lastname ?? '')) ?: (string) ($user->name ?? '');
    }

    /** The fare less commission, or null while there is no commission figure. */
    private static function kept(BodaRide $ride, ?float $commission): ?float
    {
        return $commission === null ? null : round((float) $ride->fare - $commission, 2);
    }

    private static function time(?CarbonInterface $t): ?string
    {
        return $t?->toIso8601String();
    }

    /** Straight-line km from the rider's last fix to the pickup, or null. */
    private static function riderToPickupKm(BodaRide $ride, ?BodaRiderPresence $p): ?float
    {
        if ($p === null || $p->latitude === null || $p->longitude === null) {
            return null;
        }

        return round(GeoDistance::km($p->latitude, $p->longitude, $ride->pickup_latitude, $ride->pickup_longitude), 2);
    }
}
