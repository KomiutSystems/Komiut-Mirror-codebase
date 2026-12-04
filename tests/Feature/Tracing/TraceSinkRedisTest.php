<?php

declare(strict_types=1);

namespace Tests\Feature\Tracing;

use App\Services\Tracing\TraceSink;
use App\Support\RedisCommandError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTracingRedis;
use Tests\TestCase;

final class TraceSinkRedisTest extends TestCase
{
    use UsesTracingRedis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTracingRedis();
    }

    #[Test]
    public function a_compact_fix_is_written_with_a_two_day_ttl_and_without_a_client_prefix(): void
    {
        app(TraceSink::class)->push('boda', $this->fix());

        $lines = Redis::connection('boda')->lrange('trace:buf:boda', 0, -1);
        $this->assertCount(1, $lines);
        $this->assertSame([
            'i' => 7, 't' => 1796367600123, 'la' => -1.286432, 'lo' => 36.825012,
            's' => null, 'h' => null, 'a' => null, 'r' => null, 'd' => null,
        ], json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(0, $this->traceRaw('EXISTS', 'tracing-test-prefix:trace:buf:boda'));
        $this->assertRetention('trace:buf:boda');
    }

    #[Test]
    public function overflow_keeps_the_newest_lines_and_counts_every_dropped_line(): void
    {
        config(['tracing.buffer_max' => 2]);
        foreach (range(1, 5) as $id) {
            app(TraceSink::class)->push('boda', $this->fix($id));
        }

        $lines = $this->traceRaw('LRANGE', 'trace:buf:boda', 0, -1);
        $this->assertSame([4, 5], array_map(fn ($line) => json_decode($line, true)['i'], $lines));
        $this->assertSame('3', $this->traceRaw('GET', 'trace:dropped:boda'));
        $this->assertRetention('trace:buf:boda');
        $this->assertRetention('trace:dropped:boda');
    }

    #[Test]
    public function a_drop_counter_recreated_between_periodic_expiries_still_expires(): void
    {
        config(['tracing.buffer_max' => 2]);
        foreach (range(1, 3) as $id) {
            app(TraceSink::class)->push('boda', $this->fix($id));
        }
        $this->traceRaw('DEL', 'trace:dropped:boda');
        app(TraceSink::class)->push('boda', $this->fix(4));
        $this->assertSame('1', $this->traceRaw('GET', 'trace:dropped:boda'));
        $this->assertRetention('trace:dropped:boda');

        $this->traceRaw('EXPIRE', 'trace:buf:boda', 10);
        $this->traceRaw('EXPIRE', 'trace:dropped:boda', 10);
        app(TraceSink::class)->push('boda', $this->fix(5));
        $this->assertLessThanOrEqual(10, $this->traceRaw('TTL', 'trace:buf:boda'));
        $this->assertLessThanOrEqual(10, $this->traceRaw('TTL', 'trace:dropped:boda'));
    }

    #[Test]
    public function periodic_expiry_refreshes_both_keys_at_the_thousandth_line(): void
    {
        $this->traceRaw('RPUSH', 'trace:buf:boda', ...array_fill(0, 999, '{}'));
        $this->traceRaw('EXPIRE', 'trace:buf:boda', 10);
        $this->traceRaw('SET', 'trace:dropped:boda', 3, 'EX', 10);

        app(TraceSink::class)->push('boda', $this->fix());

        $this->assertSame(1000, $this->traceRaw('LLEN', 'trace:buf:boda'));
        $this->assertRetention('trace:buf:boda');
        $this->assertRetention('trace:dropped:boda');
    }

    #[Test]
    public function a_saturated_buffer_refreshes_expiry_when_the_drop_count_crosses_a_thousand(): void
    {
        config(['tracing.buffer_max' => 2]);
        $this->traceRaw('RPUSH', 'trace:buf:boda', '{}', '{}', '{}');
        $this->traceRaw('EXPIRE', 'trace:buf:boda', 10);
        $this->traceRaw('SET', 'trace:dropped:boda', 999, 'EX', 10);

        app(TraceSink::class)->push('boda', $this->fix());

        $this->assertSame(2, $this->traceRaw('LLEN', 'trace:buf:boda'));
        $this->assertSame('1001', $this->traceRaw('GET', 'trace:dropped:boda'));
        $this->assertRetention('trace:buf:boda');
        $this->assertRetention('trace:dropped:boda');
    }

    #[Test]
    public function the_two_kinds_have_independent_buffers_caps_and_drop_counts(): void
    {
        config(['tracing.buffer_max' => 1]);
        app(TraceSink::class)->push('boda', $this->fix(1));
        app(TraceSink::class)->push('matatu', $this->fix(2));
        app(TraceSink::class)->push('boda', $this->fix(3));

        $this->assertSame(3, json_decode($this->traceRaw('LINDEX', 'trace:buf:boda', 0), true)['i']);
        $this->assertSame(2, json_decode($this->traceRaw('LINDEX', 'trace:buf:matatu', 0), true)['i']);
        $this->assertSame('1', $this->traceRaw('GET', 'trace:dropped:boda'));
        $this->assertNull($this->traceRaw('GET', 'trace:dropped:matatu'));
    }

    #[Test]
    public function a_redis_error_is_private_and_never_changes_the_routing_breaker(): void
    {
        $this->traceRaw('SET', 'trace:buf:boda', 'wrong type');
        $this->traceRaw('SET', 'routing:breaker:open', '12345');
        Log::spy();
        Exceptions::fake();

        app(TraceSink::class)->push('boda', $this->fix());

        $this->assertSame('wrong type', $this->traceRaw('GET', 'trace:buf:boda'));
        $this->assertSame('12345', $this->traceRaw('GET', 'routing:breaker:open'));
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
        Log::shouldHaveReceived('warning')->once()->with('tracing.degraded', [
            'op' => 'push', 'kind' => 'boda', 'error' => RedisCommandError::class,
        ]);
        Exceptions::assertNothingReported();
    }

    private function assertRetention(string $key): void
    {
        $ttl = $this->traceRaw('TTL', $key);
        $this->assertGreaterThan(TraceSink::TTL_SECONDS - 10, $ttl);
        $this->assertLessThanOrEqual(TraceSink::TTL_SECONDS, $ttl);
    }

    private function fix(int $id = 7): array
    {
        return ['i' => $id, 't' => 1796367600123, 'la' => -1.2864324, 'lo' => 36.8250124];
    }
}
