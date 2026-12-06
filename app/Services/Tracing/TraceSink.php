<?php

declare(strict_types=1);

namespace App\Services\Tracing;

use App\Support\RedisRaw;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class TraceSink
{
    public const TTL_SECONDS = 172800;

    private const PUSH = <<<'LUA'
        local n = redis.call('RPUSH', KEYS[1], ARGV[1])
        local cap = tonumber(ARGV[2])
        local refresh = n == 1 or n % 1000 == 0
        if n > cap then
            redis.call('LTRIM', KEYS[1], -cap, -1)
            local overflow = n - cap
            local dropped = redis.call('INCRBY', KEYS[2], overflow)
            -- Once capped, n stops growing; use drop milestones and new counters too.
            refresh = refresh or dropped == overflow
                or math.floor(dropped / 1000) > math.floor((dropped - overflow) / 1000)
        end
        if refresh then
            redis.call('EXPIRE', KEYS[1], ARGV[3])
            redis.call('EXPIRE', KEYS[2], ARGV[3])
        end
        return n
        LUA;

    /** @param array{i: int, t: int, la: float, lo: float, s?: ?float, h?: ?float, a?: ?float, r?: ?int, d?: ?int} $fix */
    public function push(string $kind, array $fix): void
    {
        try {
            if (! config('tracing.enabled', false)) {
                return;
            }
            if (! in_array($kind, ['matatu', 'boda'], true)) {
                throw new InvalidArgumentException('Invalid trace kind.');
            }

            app(RedisRaw::class)->eval('boda_fast', self::PUSH,
                ['trace:buf:'.$kind, 'trace:dropped:'.$kind],
                [$this->line($fix), max(1, (int) config('tracing.buffer_max', 20000)), self::TTL_SECONDS],
            );
        } catch (Throwable $error) {
            $this->degraded($kind, $error);
        }
    }

    private function line(array $fix): string
    {
        if (! isset($fix['i'], $fix['t']) || ! is_int($fix['i']) || $fix['i'] < 1
            || ! is_int($fix['t']) || $fix['t'] < 0) {
            throw new InvalidArgumentException('Invalid trace identity or timestamp.');
        }

        $line = [
            'i' => $fix['i'],
            't' => $fix['t'],
            'la' => round($this->number($fix['la'] ?? null, -90, 90), 6),
            'lo' => round($this->number($fix['lo'] ?? null, -180, 180), 6),
        ];
        foreach (['s' => 200, 'h' => 360, 'a' => 5000] as $key => $maximum) {
            $line[$key] = isset($fix[$key]) ? $this->number($fix[$key], 0, $maximum) : null;
        }
        foreach (['r', 'd'] as $key) {
            $value = $fix[$key] ?? null;
            if ($value !== null && (! is_int($value) || $value < 1)) {
                throw new InvalidArgumentException('Invalid trace reference.');
            }
            $line[$key] = $value;
        }

        return json_encode($line, JSON_THROW_ON_ERROR);
    }

    private function number(mixed $value, float $minimum, float $maximum): float
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)
            || $value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException('Invalid trace measurement.');
        }

        return (float) $value;
    }

    private function degraded(string $kind, Throwable $error): void
    {
        try {
            if (Cache::store('file')->add('tracing-degraded', true, 60)) {
                Log::warning('tracing.degraded', [
                    'op' => 'push',
                    'kind' => in_array($kind, ['matatu', 'boda'], true) ? $kind : 'unknown',
                    'error' => $error::class,
                ]);
            }
        } catch (Throwable) {
        }
    }
}
