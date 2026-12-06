<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideClass;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use Carbon\CarbonInterface;

/** Where rider positions live. Presence picks one by config('boda.presence_driver'). */
interface PresenceIndex
{
    public function goOnline(BodaRider $rider, float $lat, float $lng, CarbonInterface $at): PingResult;

    /** $reason is why the server took the rider offline (me.rider.offline_reason); null when the rider chose to. */
    public function goOffline(BodaRider $rider, ?string $reason = null): void;

    /** A fix at $at. With $fixedAt older than the held fix it is refused (accepted=false), nothing written. */
    public function ping(BodaRider $rider, float $lat, float $lng, CarbonInterface $at, ?CarbonInterface $fixedAt): PingResult;

    /**
     * @param  array<int, int>  $excludeRiderIds
     * @return list<array{rider_id: int, distance_km: float}>
     */
    public function nearestAvailable(string $brand, RideClass $class, float $lat, float $lng, float $radiusKm, int $limit, array $excludeRiderIds, ?int $excludeUserId): array;

    /** The newest position known for the rider, or $stored. Never changes online. */
    public function live(int $riderId, ?BodaRiderPresence $stored): ?BodaRiderPresence;

    /** The rider's open ride, as the index holds it. */
    public function rideIdFor(int $riderId): ?int;

    public function rideAssigned(int $riderId, int $rideId): void;

    public function rideReleased(int $riderId, int $rideId): void;

    /** Off the map for good (account deleted). */
    public function forget(int $riderId): void;

    /** @return array{offline: int, not_ready: int} */
    public function sweep(CarbonInterface $now): array;

    public function riderForUser(int $userId): ?BodaRider;

    public function forgetRider(int $userId): void;
}
