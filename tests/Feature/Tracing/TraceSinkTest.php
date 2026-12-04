<?php

declare(strict_types=1);

namespace Tests\Feature\Tracing;

use App\Services\Tracing\TraceSink;
use App\Support\RedisRaw;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\UsesTracingRedis;
use Tests\TestCase;

final class TraceSinkTest extends TestCase
{
    use UsesTracingRedis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTracingFileCache();
        config(['tracing.enabled' => true, 'tracing.buffer_max' => 20000]);
        Exceptions::fake();
        Redis::shouldReceive('connection')->never();
    }

    #[Test]
    public function disabled_tracing_never_calls_raw_redis_even_for_invalid_input(): void
    {
        config(['tracing.enabled' => false]);
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval');
        $raw->shouldNotReceive('command');
        app()->instance(RedisRaw::class, $raw);
        Log::spy();

        app(TraceSink::class)->push('boda', $this->fix());
        app(TraceSink::class)->push('invalid', ['la' => INF]);

        Log::shouldNotHaveReceived('warning');
        Exceptions::assertNothingReported();
    }

    #[Test]
    public function an_enabled_push_uses_one_eval_and_only_the_compact_fields(): void
    {
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldReceive('eval')->once()->withArgs(function ($connection, $script, $keys, $args): bool {
            $this->assertSame('boda_fast', $connection);
            $this->assertSame(['trace:buf:boda', 'trace:dropped:boda'], $keys);
            $this->assertSame(20000, $args[1]);
            $this->assertSame(TraceSink::TTL_SECONDS, $args[2]);
            $this->assertSame([
                'i' => 7, 't' => 1796367600123, 'la' => -1.286432, 'lo' => 36.825012,
                's' => 23.5, 'h' => 91, 'a' => 4.5, 'r' => 8, 'd' => 9,
            ], json_decode($args[0], true, 512, JSON_THROW_ON_ERROR));

            return true;
        })->andReturn(1);
        $raw->shouldNotReceive('command');
        app()->instance(RedisRaw::class, $raw);

        app(TraceSink::class)->push('boda', $this->fix() + [
            's' => 23.5, 'h' => 91, 'a' => 4.5, 'r' => 8, 'd' => 9,
            'unwanted' => 'not stored',
        ]);
        Exceptions::assertNothingReported();
    }

    #[Test]
    public function optional_fields_are_null_and_a_runtime_cap_cannot_be_zero(): void
    {
        config(['tracing.buffer_max' => 0]);
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldReceive('eval')->once()->withArgs(function ($connection, $script, $keys, $args): bool {
            $line = json_decode($args[0], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(['i', 't', 'la', 'lo', 's', 'h', 'a', 'r', 'd'], array_keys($line));
            $this->assertSame([null, null, null, null, null], array_values(array_intersect_key($line, array_flip(['s', 'h', 'a', 'r', 'd']))));
            $this->assertSame(1, $args[1]);

            return true;
        })->andReturn(1);
        app()->instance(RedisRaw::class, $raw);

        app(TraceSink::class)->push('matatu', $this->fix());
    }

    public static function invalidFixes(): array
    {
        return [
            'missing coordinate' => [['la' => null]],
            'nonfinite coordinate' => [['lo' => INF]],
            'invalid latitude' => [['la' => -91]],
            'invalid longitude' => [['lo' => 181]],
            'invalid identity' => [['i' => 0]],
            'invalid timestamp' => [['t' => -1]],
            'invalid speed' => [['s' => -1]],
            'invalid heading' => [['h' => 361]],
            'invalid accuracy' => [['a' => 5001]],
            'invalid reference' => [['d' => '9']],
        ];
    }

    #[Test]
    #[DataProvider('invalidFixes')]
    public function invalid_fixes_do_not_reach_redis(array $override): void
    {
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval');
        $raw->shouldNotReceive('command');
        app()->instance(RedisRaw::class, $raw);
        Log::spy();

        app(TraceSink::class)->push('boda', array_replace($this->fix(), $override));

        Log::shouldHaveReceived('warning')->once()->with('tracing.degraded', [
            'op' => 'push', 'kind' => 'boda', 'error' => InvalidArgumentException::class,
        ]);
        Exceptions::assertNothingReported();
    }

    #[Test]
    public function unknown_kinds_are_not_used_as_keys_or_logged_verbatim(): void
    {
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval');
        app()->instance(RedisRaw::class, $raw);
        Log::spy();

        app(TraceSink::class)->push('coordinates=-1.286432,36.825012', $this->fix());

        Log::shouldHaveReceived('warning')->once()->with('tracing.degraded', [
            'op' => 'push', 'kind' => 'unknown', 'error' => InvalidArgumentException::class,
        ]);
    }

    #[Test]
    public function failures_log_only_the_class_once_per_minute_without_touching_routing_state(): void
    {
        $raw = Mockery::mock(new RedisRaw);
        $error = new RuntimeException('GPS=-1.286432,36.825012', 0, new RuntimeException('request with secret GPS'));
        $raw->shouldReceive('eval')->times(3)->andThrow($error);
        app()->instance(RedisRaw::class, $raw);
        Cache::store('file')->put('routing-osrm-open', 12345, 120);
        Log::spy();

        app(TraceSink::class)->push('boda', $this->fix());
        app(TraceSink::class)->push('boda', $this->fix());
        Log::shouldHaveReceived('warning')->once()->with('tracing.degraded', [
            'op' => 'push', 'kind' => 'boda', 'error' => RuntimeException::class,
        ]);
        $this->travel(61)->seconds();
        app(TraceSink::class)->push('boda', $this->fix());

        Log::shouldHaveReceived('warning')->twice()->with('tracing.degraded', [
            'op' => 'push', 'kind' => 'boda', 'error' => RuntimeException::class,
        ]);
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
        $this->assertSame(12345, Cache::store('file')->get('routing-osrm-open'));
        Exceptions::assertNothingReported();
    }

    #[Test]
    public function a_failed_logger_cannot_escape_the_sink(): void
    {
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldReceive('eval')->once()->andThrow(new RuntimeException('Redis unavailable'));
        app()->instance(RedisRaw::class, $raw);
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Logging unavailable'));

        app(TraceSink::class)->push('boda', $this->fix());

        Exceptions::assertNothingReported();
    }

    #[Test]
    public function the_environment_buffer_limit_is_always_positive(): void
    {
        $key = 'TRACING_BUFFER_MAX';
        $original = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        try {
            foreach ([['', 1], ['0', 1], ['-5', 1], ['123', 123]] as [$value, $expected]) {
                putenv($key.'='.$value);
                $_ENV[$key] = $_SERVER[$key] = $value;
                $config = require base_path('config/tracing.php');
                $this->assertSame($expected, $config['buffer_max']);
            }
        } finally {
            [$process, $env, $server] = $original;
            putenv($process === false ? $key : $key.'='.$process);
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }
        }
    }

    private function fix(): array
    {
        return ['i' => 7, 't' => 1796367600123, 'la' => -1.2864324, 'lo' => 36.8250124];
    }
}
