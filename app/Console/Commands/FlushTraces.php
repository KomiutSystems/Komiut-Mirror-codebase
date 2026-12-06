<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Tracing\TraceSink;
use App\Support\RedisRaw;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FlushTraces extends Command
{
    protected $signature = 'tracing:flush';

    protected $description = 'Archive buffered GPS traces to the private traces disk';

    private const BATCH_SIZE = 1000;

    private const MAX_LINES = 50000;

    private const DRAIN = <<<'LUA'
local lines = redis.call('LRANGE', KEYS[1], 0, 999)
redis.call('LTRIM', KEYS[1], 1000, -1)
return lines
LUA;

    private const RESTORE = <<<'LUA'
local n = redis.call('LPUSH', KEYS[1], unpack(ARGV, 3))
local cap = tonumber(ARGV[1])
if n > cap then
    redis.call('LTRIM', KEYS[1], -cap, -1)
    redis.call('INCRBY', KEYS[2], n - cap)
end
redis.call('EXPIRE', KEYS[1], ARGV[2])
redis.call('EXPIRE', KEYS[2], ARGV[2])
return n
LUA;

    private const TAKE_DROPPED = <<<'LUA'
local dropped = redis.call('GET', KEYS[1])
redis.call('DEL', KEYS[1])
return dropped or '0'
LUA;

    public function handle(): int
    {
        if (! config('tracing.enabled', false)) {
            return self::SUCCESS;
        }

        foreach (['matatu', 'boda'] as $kind) {
            $pending = [];
            try {
                // A crash or a lost drain reply before storage can lose that batch.
                while (count($pending) < self::MAX_LINES) {
                    $batch = app(RedisRaw::class)->eval('boda_fast', self::DRAIN, ['trace:buf:'.$kind]);
                    if (! is_array($batch) || ! array_is_list($batch)) {
                        throw new \UnexpectedValueException('Invalid trace drain response.');
                    }
                    if ($batch === []) {
                        break;
                    }
                    $pending = [...$pending, ...$batch];
                }
                if ($pending === []) {
                    continue;
                }

                $gzip = $this->compress(implode("\n", $pending)."\n");
                $time = now('Africa/Nairobi');
                $host = preg_replace('/[^a-zA-Z0-9.-]/', '_', gethostname() ?: 'unknown');
                $path = sprintf('traces/%s/dt=%s/%s-%s-%s.ndjson.gz', $kind, $time->format('Y-m-d'), $time->format('His'), $host, bin2hex(random_bytes(3)));
                if (! Storage::disk('traces')->put($path, $gzip, ['visibility' => 'private'])) {
                    throw new \RuntimeException('Trace storage write failed.');
                }
                $count = count($pending);
                $pending = [];
                $dropped = app(RedisRaw::class)->eval('boda_fast', self::TAKE_DROPPED, ['trace:dropped:'.$kind]);
                $this->log('info', 'tracing.flushed', ['kind' => $kind, 'lines' => $count, 'bytes' => strlen($gzip), 'dropped' => (int) $dropped]);
            } catch (\Throwable $error) {
                if ($pending !== []) {
                    try {
                        $this->restore($kind, $pending);
                    } catch (\Throwable $restoreError) {
                        $this->log('warning', 'tracing.restore_failed', ['kind' => $kind, 'error' => $restoreError::class]);
                    }
                }
                $this->log('warning', 'tracing.flush_failed', ['kind' => $kind, 'error' => $error::class]);

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    protected function compress(string $lines): string
    {
        $gzip = gzencode($lines);
        if ($gzip === false) {
            throw new \RuntimeException('Trace compression failed.');
        }

        return $gzip;
    }

    /** @param list<string> $lines */
    private function restore(string $kind, array $lines): void
    {
        foreach (array_chunk(array_reverse($lines), self::BATCH_SIZE) as $batch) {
            app(RedisRaw::class)->eval('boda_fast', self::RESTORE, ['trace:buf:'.$kind, 'trace:dropped:'.$kind], [max(1, (int) config('tracing.buffer_max', 20000)), TraceSink::TTL_SECONDS, ...$batch]);
        }
    }

    /** @param array<string, int|string> $context */
    private function log(string $level, string $message, array $context): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (\Throwable) {
        }
    }
}
