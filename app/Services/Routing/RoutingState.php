<?php

declare(strict_types=1);

namespace App\Services\Routing;

use App\Support\RedisRaw;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Predis\Connection\ConnectionException;

final class RoutingState
{
    private const FAILS = 'routing:breaker:fails';

    private const OPEN = 'routing:breaker:open';

    private const PROBE = 'routing:breaker:probe';

    private const DOWN = 'routing-state-down';

    private const LOCAL_KEYS = [
        self::FAILS => 'routing-osrm-fails',
        self::OPEN => 'routing-osrm-open',
        self::PROBE => 'routing-osrm-probe',
    ];

    private const ACQUIRE = <<<'LUA'
        local open = redis.call('GET', KEYS[1])
        if not open then return {1, '', ''} end
        if tonumber(open) > tonumber(ARGV[1]) then return {0, '', ''} end
        if redis.call('SET', KEYS[2], ARGV[2], 'NX', 'EX', ARGV[3]) then
            return {1, ARGV[2], open}
        end
        return {0, '', ''}
        LUA;

    private const PUT_ROUTE = <<<'LUA'
        local current = redis.call('GET', KEYS[1])
        if current and current ~= ARGV[1] then return current end
        redis.call('SET', KEYS[1], ARGV[2], 'EX', ARGV[3])
        return false
        LUA;

    private const FAILURE = <<<'LUA'
        local open = redis.call('GET', KEYS[2])
        if ARGV[5] ~= '' then
            if open ~= ARGV[6] or redis.call('GET', KEYS[3]) ~= ARGV[5] then return 0 end
            redis.call('SET', KEYS[2], ARGV[3], 'EX', ARGV[4])
            redis.call('DEL', KEYS[1], KEYS[3])
            return 1
        end
        if open then return 0 end
        local n = redis.call('INCR', KEYS[1])
        if n == 1 then redis.call('EXPIRE', KEYS[1], ARGV[1]) end
        if n >= tonumber(ARGV[2]) then
            redis.call('SET', KEYS[2], ARGV[3], 'EX', ARGV[4])
            redis.call('DEL', KEYS[1])
        end
        return n
        LUA;

    private const RECORD = <<<'LUA'
        if ARGV[2] == '1' then
            local open = redis.call('GET', KEYS[2])
            if ARGV[4] ~= '' then
                if open == ARGV[3] and redis.call('GET', KEYS[3]) == ARGV[4] then
                    redis.call('DEL', KEYS[1], KEYS[2], KEYS[3])
                end
            elseif not open then
                redis.call('DEL', KEYS[1])
            end
        end
        for i = 4, #KEYS do
            redis.call('INCRBY', KEYS[i], ARGV[i + 1])
            redis.call('EXPIRE', KEYS[i], ARGV[1])
        end
        return 1
        LUA;

    /** @var array<string, array{value: int|string, expires: int}> */
    private array $memory = [];

    private string $probeToken = '';

    private string $probeOpen = '';

    private bool $localProbe = false;

    private int $downUntil = 0;

    private int $checkedDownUntil = 0;

    public function __construct(private readonly RedisRaw $redis) {}

    public function acquire(): bool
    {
        $this->clearProbe();

        return $this->safely(function (): bool {
            if ($this->inMemory()) {
                return $this->acquireStored();
            }
            $result = $this->redis->eval('boda_fast', self::ACQUIRE, [self::OPEN, self::PROBE], [
                now()->timestamp, bin2hex(random_bytes(16)), $this->seconds('probe_seconds', 5),
            ]);
            if (! is_array($result) || count($result) !== 3) {
                throw new \UnexpectedValueException('Invalid routing breaker reply.');
            }
            $this->probeToken = (string) $result[1];
            $this->probeOpen = (string) $result[2];

            return (int) $result[0] === 1;
        }, true, fn (): bool => $this->locally(fn (): bool => $this->acquireStored(true), false));
    }

    public function success(): void
    {
        $this->record('', [], true);
    }

    public function failure(): void
    {
        $this->safely(function (): void {
            if ($this->inMemory()) {
                $this->failureStored();
            } else {
                $this->redis->eval('boda_fast', self::FAILURE, [self::FAILS, self::OPEN, self::PROBE], [
                    $this->seconds('window_seconds', 30), $this->seconds('failures', 3),
                    now()->timestamp + $this->seconds('open_seconds', 30), $this->seconds('open_seconds', 30) + 60,
                    $this->localProbe ? '' : $this->probeToken, $this->probeOpen,
                ]);
            }
        }, degraded: fn () => $this->locally(fn () => $this->failureStored(true), openOnContention: true));
        $this->clearProbe();
    }

    public function count(string $op, string $outcome): void
    {
        $this->record($op, [$outcome => 1]);
    }

    /** @param array<string, int> $outcomes */
    public function record(string $op, array $outcomes, bool $success = false): void
    {
        $this->safely(function () use ($op, $outcomes, $success): void {
            $keys = [self::FAILS, self::OPEN, self::PROBE];
            $args = [8 * 86400, $success ? 1 : 0, $this->probeOpen, $this->localProbe ? '' : $this->probeToken];
            if ($this->inMemory() && $success) {
                $this->successStored();
            }
            foreach ($outcomes as $outcome => $amount) {
                if ($amount <= 0) {
                    continue;
                }
                $key = 'routing:stats:'.now()->format('Ymd-H').':'.$op.':'.$outcome;
                if ($this->inMemory()) {
                    $this->put($key, (int) ($this->get($key) ?? 0) + $amount, 8 * 86400);
                } else {
                    $keys[] = $key;
                    $args[] = $amount;
                }
            }
            if (! $this->inMemory()) {
                $this->redis->eval('boda_fast', self::RECORD, $keys, $args);
            }
        }, degraded: fn () => $success ? $this->locally(fn () => $this->successStored(true)) : null);
        if ($success) {
            $this->clearProbe();
        }
    }

    /** @return array<string, mixed>|null */
    public function cachedRoute(string $key): ?array
    {
        return $this->safely(function () use ($key): ?array {
            $json = $this->inMemory() ? $this->get($key) : $this->redis->command('boda_fast', 'GET', $key);
            if (! is_string($json)) {
                return null;
            }
            $value = json_decode($json, true);

            return is_array($value) ? $value : null;
        });
    }

    /** @param array<string, mixed> $value */
    public function cacheRoute(string $key, array $value, ?int $seconds = null): void
    {
        $this->safely(function () use ($key, $value, $seconds): void {
            $ttl = max(1, $seconds ?? (int) config('routing.route_cache_seconds', 600));
            $json = json_encode($value, JSON_THROW_ON_ERROR);
            if ($this->inMemory()) {
                $this->put($key, $json, $ttl);
            } else {
                $this->redis->command('boda_fast', 'SET', $key, $json, 'EX', $ttl);
            }
        });
    }

    /**
     * The cached entry and its raw JSON, so a later putRoute() can tell whether it changed meanwhile.
     *
     * @return array{0: array<string, mixed>, 1: string}|null
     */
    public function routeEntry(string $key): ?array
    {
        return $this->safely(function () use ($key): ?array {
            $json = $this->inMemory() ? $this->get($key) : $this->redis->command('boda_fast', 'GET', $key);
            if (! is_string($json)) {
                return null;
            }
            $value = json_decode($json, true);

            return [is_array($value) ? $value : [], $json];
        });
    }

    /**
     * Writes $value unless the key no longer holds $read (null: unless it holds anything). One round trip.
     * Returns null when written, else what the key holds now.
     *
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>|null
     */
    public function putRoute(string $key, array $value, int $seconds, ?string $read): ?array
    {
        return $this->safely(function () use ($key, $value, $seconds, $read): ?array {
            $json = json_encode($value, JSON_THROW_ON_ERROR);
            if ($this->inMemory()) {
                $current = $this->get($key);
                if (is_string($current) && $current !== $read) {
                    $held = $current;
                } else {
                    $this->put($key, $json, max(1, $seconds));
                    $held = null;
                }
            } else {
                $held = $this->redis->eval('boda_fast', self::PUT_ROUTE, [$key], [$read ?? '', $json, max(1, $seconds)]);
            }
            if (! is_string($held)) {
                return null;
            }
            $decoded = json_decode($held, true);

            return is_array($decoded) ? $decoded : [];
        });
    }

    /** Restarts a cached route's TTL. */
    public function touchRoute(string $key, int $seconds): void
    {
        $this->safely(function () use ($key, $seconds): void {
            if ($this->inMemory()) {
                if (isset($this->memory[$key])) {
                    $this->memory[$key]['expires'] = now()->timestamp + max(1, $seconds);
                }
            } else {
                $this->redis->command('boda_fast', 'EXPIRE', $key, max(1, $seconds));
            }
        });
    }

    private function safely(Closure $callback, mixed $fallback = null, ?Closure $degraded = null): mixed
    {
        try {
            if (! $this->inMemory() && $this->isDown()) {
                return $degraded === null ? $fallback : $degraded();
            }
            foreach ($this->memory as $key => $entry) {
                if ($entry['expires'] <= now()->timestamp) {
                    unset($this->memory[$key]);
                }
            }

            return $callback();
        } catch (\RedisException|ConnectionException $error) {
            $this->downUntil = now()->timestamp + 30;
            try {
                Cache::store('file')->put(self::DOWN, $this->downUntil, 30);
                if (Cache::store('file')->add('routing-state-down-log', 1, 60)) {
                    Log::warning('routing.state_down', ['error' => $error::class]);
                }
            } catch (\Throwable $loggingError) {
                $this->report($loggingError);
            }

            return $degraded === null ? $fallback : $degraded();
        } catch (\Throwable $error) {
            $this->report($error);

            return $fallback;
        }
    }

    private function isDown(): bool
    {
        $now = now()->timestamp;
        if ($this->downUntil > $now) {
            return true;
        }
        if ($this->checkedDownUntil > $now) {
            return false;
        }
        // One file read per second also lets other workers communicate an outage.
        $this->checkedDownUntil = $now + 1;
        $until = Cache::store('file')->get(self::DOWN);
        if ($until !== null) {
            $this->downUntil = max($now + 1, (int) $until);

            return true;
        }

        return false;
    }

    private function locally(Closure $callback, mixed $fallback = null, bool $openOnContention = false): mixed
    {
        try {
            $lock = Cache::store('file')->lock('routing-osrm-lock', 1);
            $deadline = hrtime(true) + 50_000_000;
            do {
                if ($lock->get()) {
                    try {
                        return $callback();
                    } finally {
                        $lock->release();
                    }
                }
                usleep(1000);
            } while (hrtime(true) < $deadline);
            if ($openOnContention) {
                $seconds = $this->seconds('open_seconds', 30);
                Cache::store('file')->add(self::LOCAL_KEYS[self::OPEN], now()->timestamp + $seconds, $seconds + 60);
            }
        } catch (\Throwable $error) {
            $this->report($error);
        }

        return $fallback;
    }

    private function acquireStored(bool $local = false): bool
    {
        $open = $this->get(self::OPEN, $local);
        if ($open === null) {
            return true;
        }
        if ((int) $open > now()->timestamp || $this->get(self::PROBE, $local) !== null) {
            return false;
        }
        $this->probeToken = bin2hex(random_bytes(16));
        $this->probeOpen = (string) $open;
        $this->localProbe = $local;
        $this->put(self::PROBE, $this->probeToken, $this->seconds('probe_seconds', 5), $local);

        return true;
    }

    private function failureStored(bool $local = false): void
    {
        if ($this->probeToken !== '' && $this->localProbe === $local) {
            if ($this->ownsProbe($local)) {
                $this->openStored($local);
            }

            return;
        }
        if ($this->get(self::OPEN, $local) !== null) {
            return;
        }
        if ($local) {
            Cache::store('file')->add(self::LOCAL_KEYS[self::FAILS], 0, $this->seconds('window_seconds', 30));
            $n = (int) Cache::store('file')->increment(self::LOCAL_KEYS[self::FAILS]);
        } else {
            $n = (int) ($this->get(self::FAILS) ?? 0) + 1;
            $ttl = $n === 1 ? $this->seconds('window_seconds', 30) : $this->memory[self::FAILS]['expires'] - now()->timestamp;
            $this->put(self::FAILS, $n, $ttl);
        }
        if ($n >= $this->seconds('failures', 3)) {
            $this->openStored($local);
        }
    }

    private function openStored(bool $local): void
    {
        $seconds = $this->seconds('open_seconds', 30);
        $this->put(self::OPEN, now()->timestamp + $seconds, $seconds + 60, $local);
        $this->forget([self::FAILS, self::PROBE], $local);
    }

    private function successStored(bool $local = false): void
    {
        if ($this->probeToken !== '' && $this->localProbe === $local) {
            if ($this->ownsProbe($local)) {
                $this->forget([self::OPEN, self::PROBE, self::FAILS], $local);
            }
        } elseif ($this->get(self::OPEN, $local) === null) {
            $this->forget([self::FAILS], $local);
        }
    }

    private function inMemory(): bool
    {
        return config('routing.state', 'redis') === 'array' && app()->runningUnitTests();
    }

    private function seconds(string $setting, int $default): int
    {
        return max(1, (int) config('routing.breaker.'.$setting, $default));
    }

    private function get(string $key, bool $local = false): int|string|null
    {
        return $local ? Cache::store('file')->get(self::LOCAL_KEYS[$key]) : ($this->memory[$key]['value'] ?? null);
    }

    private function put(string $key, int|string $value, int $ttl, bool $local = false): void
    {
        if ($local) {
            Cache::store('file')->put(self::LOCAL_KEYS[$key], $value, $ttl);
        } else {
            $this->memory[$key] = ['value' => $value, 'expires' => now()->timestamp + $ttl];
        }
    }

    /** @param list<string> $keys */
    private function forget(array $keys, bool $local = false): void
    {
        foreach ($keys as $key) {
            if ($local) {
                Cache::store('file')->forget(self::LOCAL_KEYS[$key]);
            } else {
                unset($this->memory[$key]);
            }
        }
    }

    private function ownsProbe(bool $local): bool
    {
        return $this->get(self::PROBE, $local) === $this->probeToken && (string) $this->get(self::OPEN, $local) === $this->probeOpen;
    }

    private function clearProbe(): void
    {
        $this->probeToken = '';
        $this->probeOpen = '';
        $this->localProbe = false;
    }

    private function report(\Throwable $error): void
    {
        try {
            report($error);
        } catch (\Throwable) {
        }
    }
}
