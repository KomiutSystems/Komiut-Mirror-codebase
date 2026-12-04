<?php

declare(strict_types=1);

namespace App\Services\Routing;

use App\Support\RedisRaw;
use Closure;
use Illuminate\Support\Facades\Cache;

final class RoutingState
{
    private const FAILS = 'routing:breaker:fails';

    private const OPEN = 'routing:breaker:open';

    private const PROBE = 'routing:breaker:probe';

    private const DOWN = 'routing-state-down';

    private const ACQUIRE = <<<'LUA'
        local open = redis.call('GET', KEYS[1])
        if not open then return {1, '', ''} end
        if tonumber(open) > tonumber(ARGV[1]) then return {0, '', ''} end
        if redis.call('SET', KEYS[2], ARGV[2], 'NX', 'EX', ARGV[3]) then
            return {1, ARGV[2], open}
        end
        return {0, '', ''}
        LUA;

    private const SUCCESS = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] and redis.call('GET', KEYS[2]) == ARGV[2] then
            redis.call('DEL', KEYS[1], KEYS[2], KEYS[3])
        end
        return 1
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

    private const COUNT = <<<'LUA'
        local n = redis.call('INCR', KEYS[1])
        redis.call('EXPIRE', KEYS[1], ARGV[1])
        return n
        LUA;

    /** @var array<string, array{value: int|string, expires: int}> */
    private array $memory = [];

    private string $probeToken = '';

    private string $probeOpen = '';

    private int $downUntil = 0;

    public function __construct(private readonly RedisRaw $redis) {}

    public function acquire(): bool
    {
        $this->probeToken = '';
        $this->probeOpen = '';

        return $this->safely(function (): bool {
            $token = bin2hex(random_bytes(16));
            if ($this->inMemory()) {
                $open = $this->get(self::OPEN);
                if ($open === null) {
                    return true;
                }
                if ((int) $open > now()->timestamp || $this->get(self::PROBE) !== null) {
                    return false;
                }
                $this->put(self::PROBE, $token, $this->seconds('probe_seconds', 5));
                $result = [1, $token, (string) $open];
            } else {
                $result = $this->redis->eval('boda_fast', self::ACQUIRE, [self::OPEN, self::PROBE], [now()->timestamp, $token, $this->seconds('probe_seconds', 5)]);
            }
            $this->probeToken = (string) $result[1];
            $this->probeOpen = (string) $result[2];

            return (int) $result[0] === 1;
        }, true);
    }

    public function success(): void
    {
        // Only the owned probe may close a circuit that other in-flight calls opened.
        if ($this->probeToken === '') {
            return;
        }
        $this->safely(function (): void {
            if ($this->inMemory()) {
                if ($this->ownsProbe()) {
                    unset($this->memory[self::OPEN], $this->memory[self::PROBE], $this->memory[self::FAILS]);
                }
            } else {
                $this->redis->eval('boda_fast', self::SUCCESS, [self::OPEN, self::PROBE, self::FAILS], [$this->probeOpen, $this->probeToken]);
            }
        });
        $this->probeToken = '';
        $this->probeOpen = '';
    }

    public function failure(): void
    {
        $this->safely(function (): void {
            $openSeconds = $this->seconds('open_seconds', 30);
            $openUntil = now()->timestamp + $openSeconds;
            if ($this->inMemory()) {
                if ($this->probeToken !== '') {
                    if ($this->ownsProbe()) {
                        $this->put(self::OPEN, $openUntil, $openSeconds + 60);
                        unset($this->memory[self::FAILS], $this->memory[self::PROBE]);
                    }

                    return;
                }
                if ($this->get(self::OPEN) !== null) {
                    return;
                }
                $n = (int) ($this->get(self::FAILS) ?? 0) + 1;
                $ttl = $n === 1 ? $this->seconds('window_seconds', 30) : $this->memory[self::FAILS]['expires'] - now()->timestamp;
                $this->put(self::FAILS, $n, $ttl);
                if ($n >= $this->seconds('failures', 3)) {
                    $this->put(self::OPEN, $openUntil, $openSeconds + 60);
                    unset($this->memory[self::FAILS]);
                }
            } else {
                $this->redis->eval('boda_fast', self::FAILURE, [self::FAILS, self::OPEN, self::PROBE], [
                    $this->seconds('window_seconds', 30), $this->seconds('failures', 3),
                    $openUntil, $openSeconds + 60, $this->probeToken, $this->probeOpen,
                ]);
            }
        });
        $this->probeToken = '';
        $this->probeOpen = '';
    }

    public function count(string $op, string $outcome): void
    {
        $this->safely(function () use ($op, $outcome): void {
            $key = 'routing:stats:'.now()->format('Ymd-H').':'.$op.':'.$outcome;
            if ($this->inMemory()) {
                $this->put($key, (int) ($this->get($key) ?? 0) + 1, 8 * 86400);
            } else {
                $this->redis->eval('boda_fast', self::COUNT, [$key], [8 * 86400]);
            }
        });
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
    public function cacheRoute(string $key, array $value): void
    {
        $this->safely(function () use ($key, $value): void {
            $ttl = max(1, (int) config('routing.route_cache_seconds', 600));
            $json = json_encode($value, JSON_THROW_ON_ERROR);
            if ($this->inMemory()) {
                $this->put($key, $json, $ttl);
            } else {
                $this->redis->command('boda_fast', 'SET', $key, $json, 'EX', $ttl);
            }
        });
    }

    private function safely(Closure $callback, mixed $fallback = null): mixed
    {
        try {
            if (! $this->inMemory() && ($this->downUntil > now()->timestamp || Cache::store('file')->has(self::DOWN))) {
                return $fallback;
            }
            foreach ($this->memory as $key => $entry) {
                if ($entry['expires'] <= now()->timestamp) {
                    unset($this->memory[$key]);
                }
            }

            return $callback();
        } catch (\Throwable) {
            $this->downUntil = now()->timestamp + 30;
            try {
                Cache::store('file')->add(self::DOWN, 1, 30);
            } catch (\Throwable) {
            }

            return $fallback;
        }
    }

    private function inMemory(): bool
    {
        return config('routing.state', 'redis') === 'array';
    }

    private function seconds(string $setting, int $default): int
    {
        return max(1, (int) config('routing.breaker.'.$setting, $default));
    }

    private function get(string $key): int|string|null
    {
        return $this->memory[$key]['value'] ?? null;
    }

    private function put(string $key, int|string $value, int $ttl): void
    {
        $this->memory[$key] = ['value' => $value, 'expires' => now()->timestamp + $ttl];
    }

    private function ownsProbe(): bool
    {
        return $this->get(self::PROBE) === $this->probeToken && (string) $this->get(self::OPEN) === $this->probeOpen;
    }
}
