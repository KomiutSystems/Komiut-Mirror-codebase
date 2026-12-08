<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Jobs\RefreshBodaPickupEta;
use App\Support\RedisRaw;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The rider's road minutes to pickup, cached in Redis by a queued job. Never throws, never touches the DB.
 * Keys (no client prefix): boda:eta:{ride}:{rider} (minutes) on the presence connection, which the poll has open
 * already; boda:eta_gate:{ride}:{rider} (one job per window) on boda.eta.redis_connection.
 */
final class PickupEta
{
    private const GATE = "if redis.call('SET', KEYS[1], '1', 'NX', 'EX', ARGV[1]) then return 1 end return 0";

    private const PARK_SECONDS = 3600;

    /** Ping path and accept: queue one RefreshBodaPickupEta per window. Never inline. */
    public function nudge(int $rideId, int $riderId): void
    {
        if (config('queue.default') === 'sync') {
            return;
        }

        try {
            $won = $this->raw()->eval($this->connection(), self::GATE, [self::gateKey($rideId, $riderId)], [max(1, (int) config('boda.eta.every_seconds', 20))]);
            if ((int) $won === 1) {
                RefreshBodaPickupEta::dispatch($rideId, $riderId)->afterCommit();
            }
        } catch (\Throwable $e) {
            $this->degraded($e);
        }
    }

    /** Poll path: one GET. Null when absent, expired or Redis is down. */
    public function minutes(int $rideId, int $riderId): ?int
    {
        try {
            $value = $this->raw()->command($this->valueConnection(), 'GET', self::key($rideId, $riderId));

            return is_numeric($value) ? (int) $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Job: SET key minutes EX ttl, or DEL when $minutes is null. */
    public function store(int $rideId, int $riderId, ?int $minutes): void
    {
        try {
            if ($minutes === null) {
                $this->raw()->command($this->valueConnection(), 'DEL', self::key($rideId, $riderId));
            } else {
                $this->raw()->command($this->valueConnection(), 'SET', self::key($rideId, $riderId), $minutes, 'EX', max(1, (int) config('boda.eta.ttl_seconds', 45)));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Job: the ride is past accepted, so pings stop queueing jobs. */
    public function park(int $rideId, int $riderId): void
    {
        try {
            $this->raw()->command($this->connection(), 'SET', self::gateKey($rideId, $riderId), '1', 'EX', self::PARK_SECONDS);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function key(int $rideId, int $riderId): string
    {
        return 'boda:eta:'.$rideId.':'.$riderId;
    }

    public static function gateKey(int $rideId, int $riderId): string
    {
        return 'boda:eta_gate:'.$rideId.':'.$riderId;
    }

    /** Resolved per call, untyped, as TraceSink does: a container-bound proxy of the final class still works. */
    private function raw(): mixed
    {
        return app(RedisRaw::class);
    }

    private function connection(): string
    {
        return (string) config('boda.eta.redis_connection', 'boda_fast');
    }

    /** The minutes key: one connection per poll, the one Presence::live reads on. */
    private function valueConnection(): string
    {
        return (string) config('boda.presence_redis_connection', 'boda');
    }

    private function degraded(\Throwable $e): void
    {
        try {
            $first = Cache::store('file')->add('boda-eta-redis-down', true, 60);
        } catch (\Throwable) {
            $first = true;
        }

        // Once a minute: a Redis outage must not flood the logs at ping rate.
        if ($first) {
            report($e);
            Log::warning('boda.eta_redis_down', ['error' => $e::class]);
        }
    }
}
