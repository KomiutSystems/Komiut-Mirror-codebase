<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Services\Routing\Point;
use App\Services\Routing\Router;
use App\Services\Routing\RoutingState;
use App\Support\RedisCommandError;
use App\Support\RedisRaw;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Predis\Connection\ConnectionException;
use Predis\Connection\NodeConnectionInterface;
use Tests\TestCase;

final class RoutingStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'routing.state' => 'redis', 'routing.driver' => 'osrm', 'routing.url' => 'http://osrm.test',
            'cache.stores.file.path' => storage_path('framework/cache/routing-state-'.getmypid()),
            'cache.stores.file.lock_path' => storage_path('framework/cache/routing-state-'.getmypid()),
        ]);
        Cache::purge('file');
        Cache::store('file')->flush();
        Http::preventStrayRequests();
        Exceptions::fake();
    }

    protected function tearDown(): void
    {
        Cache::store('file')->flush();
        parent::tearDown();
    }

    #[Test]
    public function programming_errors_are_reported_without_latching_redis_down(): void
    {
        $calls = 0;
        $this->client(function () use (&$calls): array {
            $calls++;

            return [1, '', ''];
        });
        $state = app(RoutingState::class);
        $state->cacheRoute('routing:route:invalid', ['distanceKm' => NAN]);
        Exceptions::assertReported(\JsonException::class);
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
        $this->assertTrue($state->acquire());
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function server_errors_and_malformed_replies_do_not_latch(): void
    {
        $calls = 0;
        $this->client(function (array $args, ?bool &$error) use (&$calls): mixed {
            $calls++;
            $error = $calls === 1;

            return $calls === 1 ? 'ERR invalid command' : 'malformed';
        });
        $state = app(RoutingState::class);
        $this->assertTrue($state->acquire());
        Exceptions::assertReported(RedisCommandError::class);
        $this->assertTrue($state->acquire());
        Exceptions::assertReported(\UnexpectedValueException::class);
        $this->assertSame(2, $calls);
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
    }

    #[Test]
    public function connection_errors_latch_and_log_only_the_class_once_per_minute(): void
    {
        Log::spy();
        $calls = 0;
        $this->client(function () use (&$calls): never {
            $calls++;
            throw $this->connectionError();
        });
        Redis::shouldReceive('purge')->with('boda_fast')->times(3);
        $state = app(RoutingState::class);
        $state->cachedRoute('routing:route:test');
        $state->cachedRoute('routing:route:test');
        $fresh = new RoutingState(app(RedisRaw::class));
        $fresh->cachedRoute('routing:route:test');
        $this->assertSame(1, $calls);
        $this->assertTrue(Cache::store('file')->has('routing-state-down'));
        $this->travel(31)->seconds();
        (new RoutingState(app(RedisRaw::class)))->cachedRoute('routing:route:test');
        Log::shouldHaveReceived('warning')->with('routing.state_down', ['error' => ConnectionException::class])->once();
        $this->travel(30)->seconds();
        (new RoutingState(app(RedisRaw::class)))->cachedRoute('routing:route:test');
        Log::shouldHaveReceived('warning')->with('routing.state_down', ['error' => ConnectionException::class])->twice();
        $this->assertSame(3, $calls);
        Exceptions::assertNothingReported();
    }

    #[Test]
    public function three_osrm_failures_still_open_a_host_breaker_during_redis_outage(): void
    {
        $this->client(fn (): never => throw $this->connectionError());
        Redis::shouldReceive('purge')->with('boda_fast')->once();
        Http::fake(['osrm.test/*' => Http::response([], 503)]);
        $router = app(Router::class);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', $router->route(new Point(-1.2864, 36.825), new Point(-1.2676, 36.8108))->source);
        }
        Http::assertSentCount(3);
        $this->assertTrue(Cache::store('file')->has('routing-osrm-open'));
    }

    #[Test]
    public function host_breaker_resets_on_success_and_fences_expired_probes(): void
    {
        Cache::store('file')->put('routing-state-down', now()->timestamp + 120, 120);
        Redis::shouldReceive('connection')->never();
        $state = new RoutingState(app(RedisRaw::class));
        $state->failure();
        $state->failure();
        $state->record('table', ['road' => 1], true);
        $this->assertNull(Cache::store('file')->get('routing-osrm-fails'));
        $state->failure();
        $state->failure();
        $this->assertTrue($state->acquire());
        $state->failure();
        $this->assertFalse($state->acquire());
        $this->travel(31)->seconds();
        $this->assertTrue($state->acquire());
        Cache::store('file')->forget('routing-osrm-probe');
        $current = new RoutingState(app(RedisRaw::class));
        $this->assertTrue($current->acquire());
        $token = Cache::store('file')->get('routing-osrm-probe');
        $state->success();
        $this->assertSame($token, Cache::store('file')->get('routing-osrm-probe'));
        $current->failure();
        $this->assertFalse($current->acquire());
        $this->travel(31)->seconds();
        $this->assertTrue($state->acquire());
        Cache::store('file')->forget('routing-osrm-probe');
        $this->assertTrue($current->acquire());
        $token = Cache::store('file')->get('routing-osrm-probe');
        $state->failure();
        $this->assertSame($token, Cache::store('file')->get('routing-osrm-probe'));
        $current->success();
        $this->assertTrue($state->acquire());
    }

    #[Test]
    public function host_lock_contention_has_a_bounded_wait_and_fails_closed(): void
    {
        Cache::store('file')->put('routing-state-down', now()->timestamp + 30, 30);
        $state = app(RoutingState::class);
        $this->assertTrue($state->acquire());
        $lock = Cache::store('file')->lock('routing-osrm-lock', 2);
        $this->assertTrue($lock->get());
        try {
            $start = hrtime(true);
            $this->assertFalse($state->acquire());
            $state->failure();
            $this->assertLessThan(0.25, (hrtime(true) - $start) / 1e9);
            $this->assertNotNull(Cache::store('file')->get('routing-osrm-open'));
        } finally {
            $lock->release();
        }
        $state->success();
        $this->assertFalse($state->acquire());
    }

    #[Test]
    public function array_state_is_ignored_outside_unit_tests(): void
    {
        config(['routing.state' => 'array']);
        $this->app->instance('env', 'production');
        $calls = 0;
        $this->client(function () use (&$calls): array {
            $calls++;

            return [1, '', ''];
        });
        try {
            $this->assertTrue(app(RoutingState::class)->acquire());
            $this->assertSame(1, $calls);
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    #[Test]
    public function readonly_server_errors_purge_the_connection_without_becoming_transport_errors(): void
    {
        $this->client(function (array $args, ?bool &$error): string {
            $error = true;

            return 'READONLY You cannot write against a read only replica.';
        });
        Redis::shouldReceive('purge')->with('boda_fast')->once();
        app(RoutingState::class)->failure();
        Exceptions::assertReported(RedisCommandError::class);
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
    }

    private function connectionError(): ConnectionException
    {
        return new ConnectionException(Mockery::mock(NodeConnectionInterface::class), 'Connection lost at 36.825,-1.2864');
    }

    private function client(Closure $execute): void
    {
        $client = new class($execute)
        {
            public function __construct(private readonly Closure $execute) {}

            public function executeRaw(array $args, ?bool &$error = null): mixed
            {
                $error = false;

                return ($this->execute)($args, $error);
            }
        };
        $connection = new class($client)
        {
            public function __construct(private readonly object $client) {}

            public function client(): object
            {
                return $this->client;
            }
        };
        Redis::shouldReceive('connection')->with('boda_fast')->andReturn($connection);
    }
}
