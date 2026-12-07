<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideClass;
use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Geo\GeoDistance;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Presence in Postgres only: every ping is a write. The fallback when Redis is down, and the test default. */
final class DatabasePresenceIndex implements PresenceIndex
{
    public function goOnline(BodaRider $rider, float $lat, float $lng, CarbonInterface $at): PingResult
    {
        $p = $this->write($rider, $lat, $lng, $at, true, BodaRiderPresence::find($rider->id));

        return new PingResult(true, $p, $this->openRideIdFor((int) $rider->id));
    }

    public function goOffline(BodaRider $rider, ?string $reason = null): void
    {
        BodaRiderPresence::where('rider_id', $rider->id)
            // A server reason only for a rider the server takes offline now, as on Redis.
            ->when($reason !== null, fn ($q) => $q->where('online', true))
            ->update(['online' => false, 'online_since' => null, 'offline_reason' => $reason, 'updated_at' => now()]);
    }

    public function ping(BodaRider $rider, float $lat, float $lng, CarbonInterface $at, ?CarbonInterface $fixedAt): PingResult
    {
        $held = BodaRiderPresence::find($rider->id);
        // A late, older fix (a phone flushing its queue) must not move the rider backwards.
        if ($fixedAt !== null && $held?->recorded_at !== null && $fixedAt->lt($held->recorded_at)) {
            return new PingResult(false, $held, $this->openRideIdFor((int) $rider->id));
        }

        $p = $this->write($rider, $lat, $lng, $at, null, $held);

        return new PingResult(true, $p, $this->openRideIdFor((int) $rider->id));
    }

    public function nearestAvailable(string $brand, RideClass $class, float $lat, float $lng, float $radiusKm, int $limit, array $excludeRiderIds, ?int $excludeUserId): array
    {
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
            ->tap(fn ($q) => RiderLedger::whereNotOwing($q, $brand))
            ->where('u.status', true)
            ->whereNull('u.deleted_at')
            ->where('p.online', true)
            ->where('p.recorded_at', '>=', $now->copy()->subSeconds(Presence::freshSeconds()))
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

    public function live(int $riderId, ?BodaRiderPresence $stored): ?BodaRiderPresence
    {
        return $stored;
    }

    public function rideAssigned(int $riderId, int $rideId): void {}

    public function rideReleased(int $riderId, int $rideId): void {}

    public function forget(int $riderId): void {}

    public function sweep(CarbonInterface $now): array
    {
        $offline = DB::table('boda_rider_presence')
            ->where('online', true)
            ->where(fn ($q) => $q->whereNull('recorded_at')
                ->orWhere('recorded_at', '<', $now->copy()->subSeconds((int) config('boda.offline_after_seconds', 120))))
            ->update(['online' => false, 'online_since' => null, 'offline_reason' => 'no_location', 'updated_at' => $now]);

        // A document expired or was unverified (or the rider was suspended): off the map.
        $notReady = DB::table('boda_rider_presence')
            ->where('online', true)
            ->whereIn('rider_id', fn ($q) => BodaRider::whereNotReadyToRide($q->select('boda_riders.id')->from('boda_riders')))
            ->update(['online' => false, 'online_since' => null, 'offline_reason' => 'not_ready_to_ride', 'updated_at' => $now]);

        return ['offline' => $offline, 'not_ready' => $notReady];
    }

    public function riderForUser(int $userId): ?BodaRider
    {
        return BodaRider::where('user_id', $userId)->first();
    }

    public function forgetRider(int $userId): void {}

    public function rideIdFor(int $riderId): ?int
    {
        $id = DB::table('boda_rides')->where('rider_id', $riderId)->whereIn('status', RideStatus::RIDER_OPEN)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** rideIdFor for a ping: a failed read is null, never a failed ping. */
    private function openRideIdFor(int $riderId): ?int
    {
        try {
            return $this->rideIdFor($riderId);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private function write(BodaRider $rider, float $lat, float $lng, CarbonInterface $at, ?bool $online, ?BodaRiderPresence $prev): BodaRiderPresence
    {
        $this->upsert($rider, $lat, $lng, $at, $online, Heading::next($prev?->latitude, $prev?->longitude, $prev?->heading, $lat, $lng));

        return BodaRiderPresence::findOrFail($rider->id);
    }

    /** Upsert the row; $online null leaves it as it is. Also the Redis index's durable write. */
    public function upsert(BodaRider $rider, float $lat, float $lng, CarbonInterface $at, ?bool $online, int $heading): void
    {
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
            $values['online_since'] = $online ? now() : null;
            $values['offline_reason'] = null;
            $update[] = 'online';
            $update[] = 'offline_reason';
            // Only the offline-to-online edge restarts the wait; a repeated online keeps it.
            $update['online_since'] = $online
                ? DB::raw('CASE WHEN boda_rider_presence.online AND boda_rider_presence.online_since IS NOT NULL THEN boda_rider_presence.online_since ELSE excluded.online_since END')
                : null;
        }

        DB::table('boda_rider_presence')->upsert(
            [['rider_id' => $rider->id, 'online' => $online ?? false] + $values],
            ['rider_id'],
            $update,
        );
    }
}
