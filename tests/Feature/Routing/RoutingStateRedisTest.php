<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Services\Routing\Point;
use App\Services\Routing\Router;
use App\Services\Routing\RoutingState;
use App\Support\RedisCommandError;
use App\Support\RedisRaw;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\RedisPresenceTest;
use Tests\Feature\Queues\QueueTestCase;

final class RoutingStateRedisTest extends QueueTestCase
{
    private string $cacheDirectory;

    protected function setUp(): void
    {
        if (RedisPresenceTest::redisHost() === null) {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }
        parent::setUp();
        $this->cacheDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'routing-redis-'.bin2hex(random_bytes(8));
        RedisPresenceTest::useTestRedis($this);
        Redis::connection('boda')->flushdb();
        config([
            'database.redis.boda_fast' => array_merge(config('database.redis.boda_fast'), Arr::only(config('database.redis.boda'), ['host', 'port', 'database'])),
            'routing.state' => 'redis',
            'routing.driver' => 'osrm',
            'routing.url' => 'http://osrm.test',
            'cache.stores.file.path' => $this->cacheDirectory,
            'cache.stores.file.lock_path' => $this->cacheDirectory,
        ]);
        Cache::purge('file');
        Cache::store('file')->flush();
        // RedisManager snapshots all connection config when the first connection resolves.
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        Cache::store('file')->forget('routing-state-down');
        Cache::store('file')->forget('routing-degraded');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->app)) {
            Cache::store('file')->flush();
            if (isset($this->cacheDirectory) && is_dir($this->cacheDirectory)) {
                rmdir($this->cacheDirectory);
            }
        }
        parent::tearDown();
    }

    #[Test]
    public function raw_commands_and_lua_ignore_a_nonempty_client_prefix(): void
    {
        config(['database.redis.boda_fast.prefix' => 'prod-prefix:']);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        $raw = app(RedisRaw::class);
        $raw->command('boda_fast', 'SET', 'routing:raw-test', 'value', 'EX', 30);
        $this->assertSame('value', $raw->eval('boda_fast', "return redis.call('GET', KEYS[1])", ['routing:raw-test']));
        $this->assertSame('value', Redis::connection('boda')->get('routing:raw-test'));
        $this->assertNull($raw->command('boda_fast', 'GET', 'prod-prefix:routing:raw-test'));
        $this->assertGreaterThan(0, $raw->command('boda_fast', 'TTL', 'routing:raw-test'));

        $state = app(RoutingState::class);
        $value = ['distanceKm' => 3.5, 'engineSeconds' => 123, 'snapM' => 0, 'polyline' => 'encoded'];
        $state->cacheRoute('routing:route:test', $value);
        $this->assertSame($value, $state->cachedRoute('routing:route:test'));
        $this->assertSame($value, json_decode(Redis::connection('boda')->get('routing:route:test'), true, 512, JSON_THROW_ON_ERROR));
        $this->assertNull($raw->command('boda_fast', 'GET', 'prod-prefix:routing:route:test'));
        $this->assertGreaterThan(590, $raw->command('boda_fast', 'TTL', 'routing:route:test'));
        [$read, $json] = $state->routeEntry('routing:route:test');
        $this->assertSame($value, $read);
        $this->assertSame($value, $state->putRoute('routing:route:test', ['source' => 'estimate'], 120, null));
        $this->assertSame($value, $state->putRoute('routing:route:test', ['source' => 'estimate'], 120, '{"other":1}'));
        $this->assertNull($state->putRoute('routing:route:test', ['source' => 'estimate'], 120, $json));
        $this->assertSame(['source' => 'estimate'], $state->cachedRoute('routing:route:test'));
        $this->assertLessThanOrEqual(120, $raw->command('boda_fast', 'TTL', 'routing:route:test'));
        $this->assertNull($state->putRoute('routing:route:absent', ['source' => 'estimate'], 120, null));
        $this->assertSame(['source' => 'estimate'], $state->cachedRoute('routing:route:absent'));
        $state->touchRoute('routing:route:absent', 50);
        $this->assertLessThanOrEqual(50, $raw->command('boda_fast', 'TTL', 'routing:route:absent'));
        $this->assertNull($raw->command('boda_fast', 'GET', 'prod-prefix:routing:route:absent'));
        $this->open($state);
        $this->assertFalse($state->acquire());
        $this->assertNotNull($raw->command('boda_fast', 'GET', 'routing:breaker:open'));
        $this->assertNotEmpty(Redis::connection('boda')->get('routing:breaker:open'));
        $this->assertNull($raw->command('boda_fast', 'GET', 'prod-prefix:routing:breaker:open'));
    }

    #[Test]
    public function three_failures_open_the_breaker_and_only_one_probe_can_recover_it(): void
    {
        $state = app(RoutingState::class);
        $this->open($state);
        $this->assertFalse($state->acquire());

        $this->travel(31)->seconds();
        $this->assertTrue($state->acquire());
        $other = new RoutingState(app(RedisRaw::class));
        $this->assertFalse($other->acquire());
        $state->success();
        $this->assertTrue($other->acquire());
        $this->assertNull($this->raw('GET', 'routing:breaker:open'));
        $this->assertNull($this->raw('GET', 'routing:breaker:probe'));
    }

    #[Test]
    public function a_late_closed_request_cannot_close_a_newly_opened_breaker(): void
    {
        $late = new RoutingState(app(RedisRaw::class));
        $this->assertTrue($late->acquire());
        $current = new RoutingState(app(RedisRaw::class));
        $this->open($current);
        $late->success();
        $this->assertFalse($current->acquire());
    }

    #[Test]
    public function an_expired_probe_cannot_close_or_extend_a_new_probe(): void
    {
        $old = new RoutingState(app(RedisRaw::class));
        $this->open($old);
        $this->travel(31)->seconds();
        $this->assertTrue($old->acquire());

        $this->raw('DEL', 'routing:breaker:probe');
        $current = new RoutingState(app(RedisRaw::class));
        $this->assertTrue($current->acquire());
        $token = $this->raw('GET', 'routing:breaker:probe');
        $old->success();
        $this->assertSame($token, $this->raw('GET', 'routing:breaker:probe'));
        $this->assertNotNull($this->raw('GET', 'routing:breaker:open'));
        $current->failure();
        $this->assertFalse($current->acquire());

        $this->travel(31)->seconds();
        $this->assertTrue($old->acquire());
        $this->raw('DEL', 'routing:breaker:probe');
        $this->assertTrue($current->acquire());
        $token = $this->raw('GET', 'routing:breaker:probe');
        $until = $this->raw('GET', 'routing:breaker:open');
        $old->failure();
        $this->assertSame($token, $this->raw('GET', 'routing:breaker:probe'));
        $this->assertSame($until, $this->raw('GET', 'routing:breaker:open'));
        $current->success();
        $this->assertNull($this->raw('GET', 'routing:breaker:open'));
    }

    #[Test]
    public function router_recovers_after_travel_with_redis_state(): void
    {
        $body = json_decode(file_get_contents(base_path('tests/Fixtures/osrm/table_ok.json')), true, 512, JSON_THROW_ON_ERROR);
        Http::fake(['osrm.test/*' => Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(503)->push($body)]);
        $router = app(Router::class);
        $from = new Point(-1.2864, 36.825);
        $to = new Point(-1.2676, 36.8108);
        for ($i = 0; $i < 4; $i++) {
            // A new trip each time: a fallback is held for its own trip.
            $this->assertSame('estimate', $router->route(new Point($from->lat - 0.001 * $i, $from->lng), $to)->source);
        }
        Http::assertSentCount(3);
        $this->travel(31)->seconds();
        $sources = [];
        foreach ($body['sources'] as $index => $source) {
            $sources[$index + 1] = new Point($source['location'][1], $source['location'][0]);
        }
        $cells = $router->toOne($sources, $to);
        $this->assertSame(array_keys($sources), array_keys($cells));
        foreach ($cells as $cell) {
            $this->assertSame('road', $cell->source);
        }
        Http::assertSentCount(4);
        $this->assertNull($this->raw('GET', 'routing:breaker:open'));
    }

    #[Test]
    public function stats_and_breaker_keys_have_expiries(): void
    {
        $state = app(RoutingState::class);
        $state->count('route', 'estimate');
        $state->count('route', 'estimate');
        $key = 'routing:stats:'.now()->format('Ymd-H').':route:estimate';
        $this->assertSame('2', (string) $this->raw('GET', $key));
        $this->assertGreaterThan(7 * 86400, $this->raw('TTL', $key));
        $state->acquire();
        $state->failure();
        $this->assertGreaterThan(0, $this->raw('TTL', 'routing:breaker:fails'));
        $this->assertLessThanOrEqual(config('routing.breaker.window_seconds'), $this->raw('TTL', 'routing:breaker:fails'));
        $state->acquire();
        $state->failure();
        $state->acquire();
        $state->failure();
        $this->assertGreaterThan(0, $this->raw('TTL', 'routing:breaker:open'));
        $this->travel(31)->seconds();
        $state->acquire();
        $this->assertGreaterThan(0, $this->raw('TTL', 'routing:breaker:probe'));
    }

    #[Test]
    public function redis_failure_is_bounded_and_the_file_flag_skips_further_calls(): void
    {
        config(['database.redis.boda_fast.port' => 1]);
        Http::fake(function (): never {
            usleep(500000);
            throw new ConnectionException('Simulated OSRM timeout.');
        });
        $start = hrtime(true);
        $router = app(Router::class);
        $this->assertSame('estimate', $router->route(new Point(-1.2864, 36.825), new Point(-1.2676, 36.8108))->source);
        $elapsed = (hrtime(true) - $start) / 1e9;
        fwrite(STDERR, sprintf("\nDead Redis + simulated 500ms OSRM timeout: %.3f s\n", $elapsed));
        $this->assertLessThan(1.0, $elapsed);
        $this->assertTrue(Cache::store('file')->has('routing-state-down'));

        config(['database.redis.boda_fast.port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379)]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        $state = new RoutingState(app(RedisRaw::class));
        $state->cacheRoute('routing:route:skipped', ['source' => 'road']);
        $this->assertNull($state->cachedRoute('routing:route:skipped'));
        $state->count('route', 'road');
        $state->failure();
        $this->assertTrue($state->acquire());
        $this->assertEmpty(Redis::connections());
        $this->assertNull($this->raw('GET', 'routing:stats:'.now()->format('Ymd-H').':route:road'));
        $this->assertNull($this->raw('GET', 'routing:breaker:fails'));
        $this->assertNull($this->raw('GET', 'routing:route:skipped'));
    }

    #[Test]
    public function estimate_driver_does_not_touch_redis_or_http(): void
    {
        config(['database.redis.boda_fast.port' => 1, 'routing.driver' => 'estimate']);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        Http::fake();
        $router = app(Router::class);
        $from = new Point(-1.2864, 36.825);
        $to = new Point(-1.2676, 36.8108);
        $this->assertSame('estimate', $router->route($from, $to)->source);
        $this->assertSame('estimate', $router->toOne([12 => $from], $to)[12]->source);
        Http::assertNothingSent();
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
        $this->assertEmpty(Redis::connections());
    }

    #[Test]
    public function the_real_fast_connection_keeps_its_latency_configuration(): void
    {
        $this->assertSame(0.05, config('database.redis.boda_fast.timeout'));
        $this->assertSame(0.05, config('database.redis.boda_fast.read_timeout'));
        $this->assertSame(0.05, config('database.redis.boda_fast.read_write_timeout'));
        $this->assertSame(0, config('database.redis.boda_fast.max_retries'));
        $this->assertSame('', config('database.redis.boda_fast.prefix'));
    }

    #[Test]
    public function a_real_server_error_is_a_command_error_and_does_not_latch_state(): void
    {
        $this->raw('SET', 'routing:breaker:fails', 'not-an-integer', 'EX', 30);
        Exceptions::fake();
        app(RoutingState::class)->failure();
        Exceptions::assertReported(RedisCommandError::class);
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
        $this->raw('DEL', 'routing:breaker:fails');
        app(RoutingState::class)->failure();
        $this->assertSame('1', (string) Redis::connection('boda')->get('routing:breaker:fails'));
    }

    #[Test]
    public function raw_commands_reconnect_after_their_client_is_killed(): void
    {
        $connection = Redis::connection('boda_fast');
        $id = $this->raw('CLIENT', 'ID');
        $this->assertSame(1, (int) app(RedisRaw::class)->command('boda', 'CLIENT', 'KILL', 'ID', $id));
        try {
            $this->raw('PING');
        } catch (\RedisException|\Predis\Connection\ConnectionException) {
            $this->assertNotSame($connection, Redis::connection('boda_fast'));
        }
        $this->assertNotSame((string) $id, (string) $this->raw('CLIENT', 'ID'));
        $this->raw('SET', 'routing:reconnected', 'value', 'EX', 30);
        $this->assertSame('value', $this->raw('GET', 'routing:reconnected'));
    }

    #[Test]
    public function real_success_resets_failures_with_stats_but_cached_success_does_not(): void
    {
        $state = app(RoutingState::class);
        $state->failure();
        $state->failure();
        $state->record('table', ['road' => 2, 'snap_rejected' => 1], true);
        $this->assertNull($this->raw('GET', 'routing:breaker:fails'));
        $state->failure();
        $state->failure();
        $this->assertTrue($state->acquire());
        $state->count('route', 'road');
        $state->failure();
        $this->assertFalse($state->acquire());
        $this->assertSame('2', (string) Redis::connection('boda')->get('routing:stats:'.now()->format('Ymd-H').':table:road'));
        $this->assertSame('1', (string) Redis::connection('boda')->get('routing:stats:'.now()->format('Ymd-H').':table:snap_rejected'));
    }

    #[Test]
    public function a_failed_route_holds_its_estimate_for_two_minutes(): void
    {
        Http::fake(['osrm.test/*' => Http::response([], 503)]);
        $from = new Point(-1.2864, 36.825);
        $to = new Point(-1.2676, 36.8108);
        $this->assertSame('estimate', app(Router::class)->route($from, $to)->source);
        $key = sprintf('routing:route:%.4F,%.4F:%.4F,%.4F', $from->lat, $from->lng, $to->lat, $to->lng);
        $this->assertSame('estimate', app(RoutingState::class)->cachedRoute($key)['source']);
        $ttl = $this->raw('TTL', $key);
        $this->assertGreaterThan(100, $ttl);
        $this->assertLessThanOrEqual(120, $ttl);
    }

    #[Test]
    public function a_black_hole_redis_and_osrm_timeout_stay_within_eight_tenths_of_a_second(): void
    {
        $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/routing/redis_blackhole.php')], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 2);
            $address = trim((string) fgets($pipes[1]));
            $this->assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $address);
            config(['database.redis.boda_fast.host' => '127.0.0.1', 'database.redis.boda_fast.port' => (int) substr(strrchr($address, ':'), 1)]);
            app()->forgetInstance('redis');
            Redis::clearResolvedInstances();
            $httpStart = $httpEnd = 0;
            Http::fake(function () use (&$httpStart, &$httpEnd): never {
                $httpStart = hrtime(true);
                usleep(500000);
                $httpEnd = hrtime(true);
                throw new ConnectionException('Simulated OSRM timeout.');
            });
            $start = hrtime(true);
            $router = app(Router::class);
            $resolved = hrtime(true);
            $result = $router->route(new Point(-1.2864, 36.825), new Point(-1.2676, 36.8108));
            $finished = hrtime(true);
            $elapsed = ($finished - $start) / 1e9;
            fwrite(STDERR, sprintf("\nBlack-hole Redis + simulated 500ms OSRM timeout: %.3f s\n", $elapsed));
            fwrite(STDERR, sprintf("Resolution %.3f s; before HTTP %.3f s; after HTTP %.3f s\n", ($resolved - $start) / 1e9, ($httpStart - $resolved) / 1e9, ($finished - $httpEnd) / 1e9));
            $this->assertSame('estimate', $result->source);
            $this->assertLessThan(0.8, $elapsed);
            $this->assertSame('accepted', trim((string) fgets($pipes[1])));
            $this->assertTrue(Cache::store('file')->has('routing-state-down'));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    private function open(RoutingState $state): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($state->acquire());
            $state->failure();
        }
    }

    private function raw(string|int|float ...$args): mixed
    {
        return app(RedisRaw::class)->command('boda_fast', ...$args);
    }
}
