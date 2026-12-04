<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Services\Routing\Point;
use App\Services\Routing\Router;
use App\Services\Routing\RoutingState;
use App\Support\RedisRaw;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\RedisPresenceTest;
use Tests\Feature\Queues\QueueTestCase;

final class RoutingStateRedisTest extends QueueTestCase
{
    protected function setUp(): void
    {
        if (RedisPresenceTest::redisHost() === null) {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }
        parent::setUp();
        RedisPresenceTest::useTestRedis($this);
        Redis::connection('boda')->flushdb();
        config([
            'database.redis.boda_fast' => array_merge(config('database.redis.boda'), [
                'timeout' => 0.1, 'read_timeout' => 0.1, 'read_write_timeout' => 0.1,
                'max_retries' => 0, 'retry_interval' => 0,
            ]),
            'routing.state' => 'redis',
            'routing.driver' => 'osrm',
            'routing.url' => 'http://osrm.test',
        ]);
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
            Cache::store('file')->forget('routing-state-down');
            Cache::store('file')->forget('routing-degraded');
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
        $this->assertNull($raw->command('boda_fast', 'GET', 'prod-prefix:routing:raw-test'));
        $this->assertGreaterThan(0, $raw->command('boda_fast', 'TTL', 'routing:raw-test'));

        $state = app(RoutingState::class);
        $value = ['distanceKm' => 3.5, 'engineSeconds' => 123, 'snapM' => 0, 'polyline' => 'encoded'];
        $state->cacheRoute('routing:route:test', $value);
        $this->assertSame($value, $state->cachedRoute('routing:route:test'));
        $this->assertNull($raw->command('boda_fast', 'GET', 'prod-prefix:routing:route:test'));
        $this->assertGreaterThan(590, $raw->command('boda_fast', 'TTL', 'routing:route:test'));
        $this->open($state);
        $this->assertFalse($state->acquire());
        $this->assertNotNull($raw->command('boda_fast', 'GET', 'routing:breaker:open'));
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
        $body = json_decode(file_get_contents(base_path('tests/Fixtures/osrm/route_ok.json')), true, 512, JSON_THROW_ON_ERROR);
        Http::fake(['osrm.test/*' => Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(503)->push($body)]);
        $router = app(Router::class);
        $from = new Point(-1.2864, 36.825);
        $to = new Point(-1.2676, 36.8108);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', $router->route($from, $to)->source);
        }
        Http::assertSentCount(3);
        $this->travel(31)->seconds();
        $this->assertSame('road', $router->route($from, $to)->source);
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
        $state = app(RoutingState::class);
        $state->cacheRoute('routing:route:skipped', ['source' => 'road']);
        $this->assertNull($state->cachedRoute('routing:route:skipped'));
        $state->count('route', 'road');
        $state->failure();
        $this->assertTrue($state->acquire());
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
