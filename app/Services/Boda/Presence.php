<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideClass;
use App\Enums\Boda\RideStatus;
use App\Events\Boda\BodaRiderMoved;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Geo\GeoDistance;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Where riders are and who can take a ride now. Postgres at pilot scale; Redis GEO can sit behind nearestAvailable later. */
final class Presence
{
    /** Boda-specific: the matatu window (120s) is far too loose for dispatch. */
    public const FRESH_SECONDS = 30;

    public static function freshSeconds(): int
    {
        return (int) config('boda.fresh_seconds', self::FRESH_SECONDS);
    }

    public function goOnline(BodaRider $rider, float $lat, float $lng): BodaRiderPresence
    {
        return $this->write($rider, $lat, $lng, now(), true);
    }

    public function goOffline(BodaRider $rider): void
    {
        BodaRiderPresence::where('rider_id', $rider->id)->update(['online' => false, 'updated_at' => now()]);
    }

    /** A position fix. Does not change online; a future fix is capped at now. */
    public function ping(BodaRider $rider, float $lat, float $lng, ?CarbonInterface $fixedAt = null): BodaRiderPresence
    {
        $now = now();
        $at = $fixedAt === null || $fixedAt->gt($now) ? $now : $fixedAt;

        return $this->write($rider, $lat, $lng, $at, null);
    }

    /** The ride this rider is on (accepted, arrived or in_progress), if any. */
    public function openRideIdFor(BodaRider $rider): ?int
    {
        $id = DB::table('boda_rides')->where('rider_id', $rider->id)->whereIn('status', RideStatus::RIDER_OPEN)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * After a ping: BodaRiderMoved to the rider's open ride, if any. Never
     * throws; returns the ride id it went to.
     */
    public function announce(BodaRider $rider, BodaRiderPresence $p): ?int
    {
        try {
            $rideId = $this->openRideIdFor($rider);
            if ($rideId !== null && $p->latitude !== null && $p->longitude !== null) {
                BodaRiderMoved::dispatch($rideId, (float) $p->latitude, (float) $p->longitude, (int) $p->heading, $p->recorded_at?->toIso8601String());
            }

            return $rideId;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function isFresh(?BodaRiderPresence $p): bool
    {
        return $p !== null && $p->recorded_at !== null
            && $p->recorded_at->gte(now()->subSeconds(self::freshSeconds()));
    }

    /**
     * Ready-to-ride, online, fresh riders of the brand and class inside the radius,
     * with no open ride and no live offer, nearest first.
     *
     * @param  array<int, int>  $excludeRiderIds
     * @return list<array{rider_id: int, distance_km: float}>
     */
    public function nearestAvailable(
        string $brand,
        RideClass $class,
        float $lat,
        float $lng,
        float $radiusKm,
        int $limit = 5,
        array $excludeRiderIds = [],
        ?int $excludeUserId = null,
    ): array {
        BodaRideOffer::expireOverdue();

        $now = now();
        $dLat = $radiusKm / 111.045;
        $dLng = $radiusKm / (111.045 * max(0.01, cos(deg2rad($lat))));

        $rows = DB::table('boda_rider_presence as p')
            ->join('boda_riders as r', 'r.id', '=', 'p.rider_id')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.brand', $brand)
            ->where('r.class', $class->value)
            // Ready to ride: approved, documents verified and in date (checked here, in SQL).
            ->tap(fn ($q) => BodaRider::whereReadyToRide($q, 'r'))
            ->where('u.status', true)
            ->whereNull('u.deleted_at')
            ->where('p.online', true)
            ->where('p.recorded_at', '>=', $now->copy()->subSeconds(self::freshSeconds()))
            ->whereBetween('p.latitude', [$lat - $dLat, $lat + $dLat])
            ->whereBetween('p.longitude', [$lng - $dLng, $lng + $dLng])
            ->when($excludeRiderIds !== [], fn ($q) => $q->whereNotIn('r.id', array_values($excludeRiderIds)))
            ->when($excludeUserId !== null, fn ($q) => $q->where('r.user_id', '!=', $excludeUserId))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('boda_rides as br')
                ->whereColumn('br.rider_id', 'r.id')
                ->whereIn('br.status', RideStatus::RIDER_OPEN))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('boda_ride_offers as o')
                ->whereColumn('o.rider_id', 'r.id')
                ->where('o.status', OfferStatus::Pending->value)
                ->where('o.expires_at', '>=', $now))
            ->get(['r.id', 'p.latitude', 'p.longitude']);

        $out = [];
        foreach ($rows as $row) {
            $km = GeoDistance::km($lat, $lng, (float) $row->latitude, (float) $row->longitude);
            if ($km <= $radiusKm) {
                $out[] = ['rider_id' => (int) $row->id, 'distance_km' => round($km, 2)];
            }
        }

        usort($out, fn (array $a, array $b): int => $a['distance_km'] <=> $b['distance_km'] ?: $a['rider_id'] <=> $b['rider_id']);

        return array_slice($out, 0, max(0, $limit));
    }

    private function write(BodaRider $rider, float $lat, float $lng, CarbonInterface $at, ?bool $online): BodaRiderPresence
    {
        $prev = BodaRiderPresence::find($rider->id);
        $heading = $prev?->heading ?? 0;

        // Bearing only once the rider has moved ~15m, so GPS jitter doesn't spin the arrow.
        if ($prev !== null && $prev->latitude !== null && $prev->longitude !== null
            && GeoDistance::km($prev->latitude, $prev->longitude, $lat, $lng) >= 0.015) {
            $heading = $this->bearing($prev->latitude, $prev->longitude, $lat, $lng);
        }

        $values = [
            'brand' => $rider->brand,
            'latitude' => $lat,
            'longitude' => $lng,
            'heading' => $heading,
            'recorded_at' => $at,
            'updated_at' => now(),
        ];
        $update = array_keys($values);
        if ($online !== null) {
            $values['online'] = $online;
            $update[] = 'online';
        }

        DB::table('boda_rider_presence')->upsert(
            [['rider_id' => $rider->id, 'online' => $online ?? false] + $values],
            ['rider_id'],
            $update,
        );

        return BodaRiderPresence::findOrFail($rider->id);
    }

    private function bearing(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dl = deg2rad($lng2 - $lng1);
        $y = sin($dl) * cos($p2);
        $x = cos($p1) * sin($p2) - sin($p1) * cos($p2) * cos($dl);

        return ((int) round(rad2deg(atan2($y, $x))) + 360) % 360;
    }
}
