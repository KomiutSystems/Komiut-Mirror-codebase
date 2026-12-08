<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideClass;
use App\Enums\Boda\RideStatus;
use App\Events\Boda\BodaRiderMoved;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Tracing\TraceSink;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Where riders are and who can take a ride now. The index is Redis
 * (boda.presence_driver=redis) or Postgres; a Redis failure falls back to
 * Postgres for that call, so an outage degrades dispatch rather than breaking it.
 */
final class Presence
{
    /** Boda-specific: the matatu window (120s) is far too loose for dispatch. */
    public const FRESH_SECONDS = 30;

    public function __construct(private readonly DatabasePresenceIndex $database) {}

    public static function freshSeconds(): int
    {
        return (int) config('boda.fresh_seconds', self::FRESH_SECONDS);
    }

    public function index(): PresenceIndex
    {
        return config('boda.presence_driver') === 'redis' ? app(RedisPresenceIndex::class) : $this->database;
    }

    public function goOnline(BodaRider $rider, float $lat, float $lng): BodaRiderPresence
    {
        return $this->run('online', fn (PresenceIndex $i): PingResult => $i->goOnline($rider, $lat, $lng, now()))->presence;
    }

    /** $reason: no_location, not_ready_to_ride, rest_required or missed_offers; null when the rider chose to. */
    public function goOffline(BodaRider $rider, ?string $reason = null): void
    {
        $this->run('offline', fn (PresenceIndex $i) => $i->goOffline($rider, $reason));
    }

    /** A position fix. Does not change online; a future fix is capped at now. */
    public function ping(BodaRider $rider, float $lat, float $lng, ?CarbonInterface $fixedAt = null): BodaRiderPresence
    {
        return $this->run('ping', fn (PresenceIndex $i): PingResult => $i->ping($rider, $lat, $lng, $this->capped($fixedAt), null))->presence;
    }

    /**
     * The rider app's ping: a fix older than the held one is refused, else it
     * is written and, on a ride, broadcast. On Redis this touches Postgres at
     * most once a persist interval.
     */
    public function report(BodaRider $rider, float $lat, float $lng, ?CarbonInterface $fixedAt = null, ?float $accuracy = null, ?float $speed = null): PingResult
    {
        $r = $this->run('ping', fn (PresenceIndex $i): PingResult => $i->ping($rider, $lat, $lng, $this->capped($fixedAt), $fixedAt));
        if ($r->accepted) {
            app(TraceSink::class)->push('boda', [
                'i' => (int) $rider->id,
                't' => $r->presence->recorded_at->getTimestampMs(),
                'la' => $r->presence->latitude,
                'lo' => $r->presence->longitude,
                's' => $speed,
                'h' => $r->presence->heading,
                'a' => $accuracy,
                'd' => $r->rideId,
            ]);
            $this->broadcast($r->rideId, $r->presence);
        }
        // Gate in Redis, router in a queued job: never on the ping itself.
        if ($r->accepted && $r->rideId !== null) {
            app(PickupEta::class)->nudge($r->rideId, (int) $rider->id);
        }

        return $r;
    }

    /** The ride this rider is on (accepted, arrived or in_progress), if any. Postgres. */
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
            $rideId = $this->run('ride', fn (PresenceIndex $i): ?int => $i->rideIdFor((int) $rider->id));
            $this->broadcast($rideId, $p);

            return $rideId;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Fresh by the newest fix known (Postgres lags Redis by up to the persist interval). */
    public function isFresh(?BodaRiderPresence $p): bool
    {
        if ($p !== null && $p->rider_id !== null) {
            $p = $this->liveFix((int) $p->rider_id, $p);
        }

        return $p !== null && $p->recorded_at !== null
            && $p->recorded_at->gte(now()->subSeconds(self::freshSeconds()));
    }

    /** The rider's presence row with the newest position known. online is Postgres's. */
    public function live(BodaRider $rider): ?BodaRiderPresence
    {
        $stored = $rider->relationLoaded('presence') ? $rider->presence : $rider->presence()->first();

        return $this->liveFix((int) $rider->id, $stored);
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

        return $this->run('match', fn (PresenceIndex $i): array => $i->nearestAvailable($brand, $class, $lat, $lng, $radiusKm, $limit, $excludeRiderIds, $excludeUserId));
    }

    /** After an accept commits. Never throws. */
    public function rideAssigned(int $riderId, int $rideId): void
    {
        $this->quietly('ride', fn (PresenceIndex $i) => $i->rideAssigned($riderId, $rideId));
    }

    /** After a ride the rider was on closes or is handed back. Never throws. */
    public function rideReleased(?int $riderId, int $rideId): void
    {
        if ($riderId !== null) {
            $this->quietly('ride', fn (PresenceIndex $i) => $i->rideReleased($riderId, $rideId));
        }
    }

    /** Account deleted: off the map and out of the rider cache. Never throws. */
    public function forget(int $riderId, int $userId): void
    {
        $this->quietly('forget', fn (PresenceIndex $i) => $i->forget($riderId));
        $this->forgetRider($userId);
    }

    /**
     * boda:sweep: silent riders and riders no longer ready to ride go offline.
     *
     * @return array{offline: int, not_ready: int}
     */
    public function sweep(CarbonInterface $now): array
    {
        return $this->run('sweep', fn (PresenceIndex $i): array => $i->sweep($now));
    }

    /** The caller's rider for a ping (cached ~60 s on Redis). */
    public function riderForUser(int $userId): ?BodaRider
    {
        return $this->run('rider', fn (PresenceIndex $i): ?BodaRider => $i->riderForUser($userId));
    }

    /** Status or documents changed: drop the cached rider row. Never throws. */
    public function forgetRider(int $userId): void
    {
        $this->quietly('rider', fn (PresenceIndex $i) => $i->forgetRider($userId));
    }

    private function liveFix(int $riderId, ?BodaRiderPresence $stored): ?BodaRiderPresence
    {
        try {
            return $this->run('live', fn (PresenceIndex $i): ?BodaRiderPresence => $i->live($riderId, $stored));
        } catch (\Throwable $e) {
            report($e);

            return $stored;
        }
    }

    private function capped(?CarbonInterface $fixedAt): CarbonInterface
    {
        $now = now();

        return $fixedAt === null || $fixedAt->gt($now) ? $now : $fixedAt;
    }

    private function broadcast(?int $rideId, BodaRiderPresence $p): void
    {
        if ($rideId === null || $p->latitude === null || $p->longitude === null) {
            return;
        }

        try {
            BodaRiderMoved::dispatch($rideId, (float) $p->latitude, (float) $p->longitude, (int) $p->heading, $p->recorded_at?->toIso8601String());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * $fn on the configured index; on a Redis failure, again on Postgres.
     *
     * @template T
     *
     * @param  \Closure(PresenceIndex): T  $fn
     * @return T
     */
    private function run(string $op, \Closure $fn): mixed
    {
        $index = $this->index();
        if ($index === $this->database) {
            return $fn($index);
        }

        try {
            return $fn($index);
        } catch (QueryException|\PDOException $e) {
            throw $e;   // Postgres, not Redis: the fallback would fail the same way
        } catch (\Throwable $e) {
            $this->degraded($op, $e);

            return $fn($this->database);
        }
    }

    private function quietly(string $op, \Closure $fn): void
    {
        try {
            $this->run($op, $fn);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Logged at most once a minute per host. */
    private function degraded(string $op, \Throwable $e): void
    {
        try {
            $first = Cache::store('file')->add('boda-presence-redis-down', true, 60);
        } catch (\Throwable) {
            $first = true;
        }

        if ($first) {
            Log::warning('boda.presence_redis_down', ['op' => $op, 'error' => $e::class.': '.$e->getMessage()]);
        }
    }
}
