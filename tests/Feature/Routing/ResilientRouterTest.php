<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Services\Routing\Point;
use App\Services\Routing\Router;
use App\Services\Routing\RoutingState;
use App\Services\Routing\RoutingUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakesOsrm;
use Tests\TestCase;

final class ResilientRouterTest extends TestCase
{
    use FakesOsrm;

    protected function setUp(): void
    {
        parent::setUp();
        config(['routing.driver' => 'osrm', 'routing.url' => 'http://osrm.test', 'routing.state' => 'array']);
        Cache::store('file')->forget('routing-degraded');
        Cache::store('file')->forget('routing-state-down');
        Http::preventStrayRequests();
    }

    private function originPoint(): Point
    {
        return new Point(-1.2864, 36.825);
    }

    private int $trip = 0;

    /** A new trip per call: a fallback is now held for its trip, and these tests count OSRM calls. */
    private function nextOrigin(): Point
    {
        return new Point(-1.2864 - 0.001 * ++$this->trip, 36.825);
    }

    private function destinationPoint(): Point
    {
        return new Point(-1.2676, 36.8108);
    }

    /** @param array<string, int> $expected */
    private function assertStats(array $expected): void
    {
        $memory = (new \ReflectionProperty(RoutingState::class, 'memory'))->getValue(app(RoutingState::class));
        $actual = [];
        foreach ($memory as $key => $entry) {
            if (str_starts_with($key, 'routing:stats:')) {
                $parts = explode(':', $key);
                $outcome = implode(':', array_slice($parts, -2));
                $actual[$outcome] = ($actual[$outcome] ?? 0) + $entry['value'];
            }
        }
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    #[Test]
    public function a_singleton_reads_the_driver_on_every_call(): void
    {
        $this->fakeOsrmRoute();
        $router = app(Router::class);
        $this->assertSame($router, app(Router::class));
        config(['routing.driver' => 'estimate']);
        $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        $this->assertNoOsrmCall();
        config(['routing.driver' => 'osrm']);
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertSentCount(1);
        $this->assertStats(['route:road' => 1]);
    }

    #[Test]
    public function cache_reuses_geometry_across_brands_and_preserves_current_haversine(): void
    {
        $this->fakeOsrmRoute(4.2);
        $router = app(Router::class);
        Context::add('brand', 'first');
        $first = $router->route($this->originPoint(), $this->destinationPoint());
        $this->assertNull($first->polyline);
        Context::add('brand', 'second');
        $second = $router->route(new Point(-1.28641, 36.82501), $this->destinationPoint(), true);
        $this->assertNotNull($second->polyline);
        $this->assertNotSame($first->haversineKm, $second->haversineKm);
        $this->assertSame(4.2, $second->distanceKm);
        $this->assertNotSame($second->engineSeconds, $second->displaySeconds());
        Http::assertSentCount(1);
        $this->assertStats(['route:road' => 2]);
    }

    #[Test]
    public function an_outage_is_held_for_its_trip_then_the_road_is_cached_until_it_expires(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::sequence()->push([], 503)->push($this->osrmRouteBody())->push($this->osrmRouteBody())]);
        $router = app(Router::class);
        $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        $this->assertSame('estimate', app(RoutingState::class)->cachedRoute('routing:route:-1.2864,36.8250:-1.2676,36.8108')['source']);
        $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        $this->travel(121)->seconds();
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        $this->travel(601)->seconds();
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertSentCount(3);
    }

    #[Test]
    public function infrastructure_failures_open_then_a_table_probe_closes_the_breaker(): void
    {
        $table = $this->osrmTableBody([7 => 1.2]);
        $this->fakeOsrm(['*/v1/driving/*' => Http::sequence()->push([], 503)->push([], 503)->push([], 503)->push($table)->push($table)]);
        $router = app(Router::class);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', $router->route($this->nextOrigin(), $this->destinationPoint())->source);
        }
        Http::assertSentCount(3);
        $this->travel(31)->seconds();
        $this->assertSame('road', $router->toOne([7 => $this->originPoint()], $this->destinationPoint())[7]->source);
        $this->assertSame('road', $router->toOne([7 => $this->originPoint()], $this->destinationPoint())[7]->source);
        Http::assertSentCount(5);
        $this->assertStats(['route:error' => 3, 'route:estimate' => 1, 'table:road' => 2]);
    }

    #[Test]
    public function bad_pins_never_open_the_breaker(): void
    {
        $this->fakeOsrmNoSegment();
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', app(Router::class)->route($this->nextOrigin(), $this->destinationPoint())->source);
        }
        Http::assertSentCount(4);
        $this->assertStats(['route:no_route' => 4]);
    }

    /** @return array<string, array{mixed, int}> */
    public static function infrastructureResponses(): array
    {
        return [
            'invalid query' => [['code' => 'InvalidQuery'], 400],
            'invalid URL' => [['code' => 'InvalidUrl'], 400],
            'too big' => [['code' => 'TooBig'], 400],
            'invalid options with HTTP 200' => [['code' => 'InvalidOptions'], 200],
            'HTML proxy response' => ['<html>Not found</html>', 404],
            'JSON rate limit' => [['code' => 'TooManyRequests'], 429],
        ];
    }

    #[Test]
    #[DataProvider('infrastructureResponses')]
    public function misconfiguration_and_proxy_errors_open_the_breaker(mixed $body, int $status): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::response($body, $status)]);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', app(Router::class)->route($this->nextOrigin(), $this->destinationPoint())->source);
        }
        Http::assertSentCount(3);
        $this->assertStats(['route:error' => 3, 'route:estimate' => 1]);
    }

    #[Test]
    public function a_no_segment_table_probe_closes_the_breaker_without_a_cached_route(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::sequence()->push([], 503)->push([], 503)->push([], 503)
            ->push(['code' => 'NoSegment'], 400)->push(['code' => 'NoSegment'], 400)]);
        $router = app(Router::class);
        for ($i = 0; $i < 3; $i++) {
            $router->route($this->nextOrigin(), $this->destinationPoint());
        }
        $this->travel(31)->seconds();
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame('estimate', $router->toOne([7 => $this->originPoint()], $this->destinationPoint())[7]->source);
        }
        Http::assertSentCount(5);
        $this->assertStats(['route:error' => 3, 'table:no_route' => 2]);
    }

    #[Test]
    public function an_invalid_query_probe_keeps_the_breaker_open(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::sequence()->push([], 503)->push([], 503)->push([], 503)->push(['code' => 'InvalidQuery'], 400)]);
        $router = app(Router::class);
        for ($i = 0; $i < 3; $i++) {
            $router->route($this->nextOrigin(), $this->destinationPoint());
        }
        $this->travel(31)->seconds();
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame('estimate', $router->toOne([7 => $this->originPoint()], $this->destinationPoint())[7]->source);
        }
        Http::assertSentCount(4);
        $this->assertStats(['route:error' => 3, 'table:error' => 1, 'table:estimate' => 1]);
    }

    #[Test]
    public function only_consecutive_infrastructure_failures_open_the_breaker(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::sequence()->push([], 503)->push([], 503)
            ->push($this->osrmTableBody([7 => 1.2]))->push([], 503)->push([], 503)->push([], 503)]);
        $router = app(Router::class);
        foreach (['estimate', 'estimate', 'road', 'estimate', 'estimate'] as $expected) {
            $this->assertSame($expected, $router->toOne([7 => $this->originPoint()], $this->destinationPoint())[7]->source);
        }
        $this->assertTrue(app(RoutingState::class)->acquire());
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame('estimate', $router->toOne([7 => $this->originPoint()], $this->destinationPoint())[7]->source);
        }
        Http::assertSentCount(6);
    }

    #[Test]
    public function a_cached_route_does_not_reset_infrastructure_failures(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::sequence()->push($this->osrmRouteBody())->push([], 503)->push([], 503)->push([], 503)]);
        $router = app(Router::class);
        $router->route($this->originPoint(), $this->destinationPoint());
        for ($i = 0; $i < 2; $i++) {
            $router->toOne([7 => $this->originPoint()], $this->destinationPoint());
        }
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        $router->toOne([7 => $this->originPoint()], $this->destinationPoint());
        $router->toOne([7 => $this->originPoint()], $this->destinationPoint());
        Http::assertSentCount(4);
        $this->assertStats(['route:road' => 2, 'table:error' => 3, 'table:estimate' => 1]);
    }

    #[Test]
    public function failures_outside_the_window_do_not_open_the_breaker(): void
    {
        $this->fakeOsrm5xx();
        $router = app(Router::class);
        $router->route($this->nextOrigin(), $this->destinationPoint());
        $router->route($this->nextOrigin(), $this->destinationPoint());
        $this->travel(31)->seconds();
        $router->route($this->nextOrigin(), $this->destinationPoint());
        $this->assertTrue(app(RoutingState::class)->acquire());
        Http::assertSentCount(3);
    }

    #[Test]
    public function connection_errors_fall_back(): void
    {
        $this->fakeOsrmDown();
        $this->assertSame('estimate', app(Router::class)->route($this->originPoint(), $this->destinationPoint())->source);
        $this->assertSame(1, $this->osrmConnectionAttempts);
        $this->assertStats(['route:error' => 1]);
    }

    #[Test]
    public function malformed_bodies_fall_back(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::response('not-json', 200)]);
        $this->assertSame('estimate', app(Router::class)->route($this->originPoint(), $this->destinationPoint())->source);
        $this->assertStats(['route:error' => 1]);
    }

    #[Test]
    public function out_of_bounds_routes_are_counted_without_http(): void
    {
        $this->fakeOsrmRoute();
        $this->assertSame('estimate', app(Router::class)->route(new Point(0, 0), $this->destinationPoint())->source);
        $this->assertNoOsrmCall();
        $this->assertStats(['route:out_of_bbox' => 1]);
    }

    #[Test]
    public function rejected_snaps_do_not_poison_the_breaker(): void
    {
        $this->fakeOsrmRoute(snapM: 250);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', app(Router::class)->route($this->nextOrigin(), $this->destinationPoint())->source);
        }
        Http::assertSentCount(4);
        $this->assertStats(['route:snap_rejected' => 4]);
    }

    #[Test]
    public function malformed_cache_entries_do_not_fail_routing(): void
    {
        $this->fakeOsrmRoute();
        app(RoutingState::class)->cacheRoute('routing:route:-1.2864,36.8250:-1.2676,36.8108', ['bad' => 'entry']);
        $this->assertSame('road', app(Router::class)->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertSentCount(1);
    }

    #[Test]
    public function mixed_tables_count_every_source_outcome_separately(): void
    {
        $this->fakeOsrmTable([10 => 1.2, 20 => null, 30 => 3.4], [30 => 250]);
        $cells = app(Router::class)->toOne([10 => $this->originPoint(), 20 => $this->originPoint(), 30 => $this->originPoint(), 40 => new Point(0, 0)], $this->destinationPoint());
        $this->assertSame([10], array_keys($cells));
        $this->assertSame(1.2, $cells[10]->distanceKm);
        Http::assertSentCount(1);
        $this->assertStats(['table:road' => 1, 'table:no_route' => 1, 'table:snap_rejected' => 1, 'table:out_of_bbox' => 1]);
    }

    #[Test]
    public function an_out_of_bounds_table_destination_rejects_every_source_without_http(): void
    {
        $this->fakeOsrmTable([10 => 1.2]);
        $this->assertSame([], app(Router::class)->toOne([10 => $this->originPoint(), 20 => $this->originPoint()], new Point(0, 0)));
        $this->assertNoOsrmCall();
        $this->assertStats(['table:out_of_bbox' => 2]);
    }

    #[Test]
    public function a_rejected_table_destination_still_returns_no_sources(): void
    {
        $this->fakeOsrmTable([10 => 1.2, 20 => 2.3], destinationSnap: 250);
        $this->assertSame([], app(Router::class)->toOne([10 => $this->originPoint(), 20 => $this->originPoint(), 30 => new Point(0, 0)], $this->destinationPoint()));
        $this->assertStats(['table:snap_rejected' => 2, 'table:out_of_bbox' => 1]);
        $this->assertTrue(app(RoutingState::class)->acquire());
    }

    #[Test]
    public function no_table_returns_estimates_for_every_valid_source(): void
    {
        $this->fakeOsrm(['*/table/v1/driving/*' => Http::response(['code' => 'NoTable'])]);
        $cells = app(Router::class)->toOne([10 => $this->originPoint(), 20 => $this->originPoint(), 30 => new Point(0, 0)], $this->destinationPoint());
        $this->assertSame([10, 20], array_keys($cells));
        foreach ($cells as $cell) {
            $this->assertSame('estimate', $cell->source);
        }
        $this->assertStats(['table:no_route' => 2, 'table:out_of_bbox' => 1]);
    }

    #[Test]
    public function tables_fall_back_during_outages_and_share_the_route_breaker(): void
    {
        $this->fakeOsrm5xx();
        $router = app(Router::class);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('estimate', $router->route($this->nextOrigin(), $this->destinationPoint())->source);
        }
        $cells = $router->toOne([7 => $this->originPoint(), 8 => $this->originPoint(), 9 => new Point(0, 0)], $this->destinationPoint());
        $this->assertSame([7, 8], array_keys($cells));
        $this->assertSame('estimate', $cells[7]->source);
        Http::assertSentCount(3);
        $this->assertStats(['route:error' => 3, 'table:estimate' => 2, 'table:out_of_bbox' => 1]);
    }

    #[Test]
    public function a_failed_call_prices_the_road_a_concurrent_call_cached_and_leaves_it(): void
    {
        $key = 'routing:route:-1.2864,36.8250:-1.2676,36.8108';
        $road = ['distanceKm' => 4.6, 'engineSeconds' => 600, 'source' => 'road', 'haversineKm' => 3.0, 'snapM' => 5, 'polyline' => null, 'at' => now()->timestamp];
        $this->fakeOsrm(function () use ($key, $road) {
            app(RoutingState::class)->cacheRoute($key, $road);

            return Http::response([], 503);
        });

        $this->assertSame(4.6, app(Router::class)->route($this->originPoint(), $this->destinationPoint(), true)->distanceKm);
        $this->assertSame('road', app(RoutingState::class)->cachedRoute($key)['source']);
    }

    #[Test]
    public function degraded_logs_are_throttled_and_never_include_the_previous_connection_exception(): void
    {
        config(['routing.breaker.failures' => 100]);
        Log::spy();
        $this->fakeOsrm(function () {
            throw new ConnectionException('Timeout http://osrm.test/route/v1/driving/36.825,-1.2864;36.8108,-1.2676');
        });
        $router = app(Router::class);
        $router->route($this->nextOrigin(), $this->destinationPoint());
        $router->route($this->nextOrigin(), $this->destinationPoint());
        Log::shouldHaveReceived('warning')->once()->with('routing.degraded', ['error' => RoutingUnavailable::class, 'code' => 'ConnectionError']);
        $this->travel(61)->seconds();
        $router->route($this->nextOrigin(), $this->destinationPoint());
        Log::shouldHaveReceived('warning')->twice()->with('routing.degraded', ['error' => RoutingUnavailable::class, 'code' => 'ConnectionError']);
    }

    #[Test]
    public function degraded_logs_include_only_the_osrm_code_not_its_message(): void
    {
        Log::spy();
        $this->fakeOsrm(['*/v1/driving/*' => Http::response(['code' => 'InvalidQuery', 'message' => 'Invalid coordinates -1.2864,36.825'], 400)]);
        app(Router::class)->route($this->originPoint(), $this->destinationPoint());
        Log::shouldHaveReceived('warning')->once()->with('routing.degraded', ['error' => RoutingUnavailable::class, 'code' => 'InvalidQuery']);
    }

    #[Test]
    public function matching_is_deferred_without_network_or_breaker_changes(): void
    {
        $this->fakeOsrm();
        $this->assertNull(app(Router::class)->matchDistanceKm([$this->originPoint(), $this->destinationPoint()]));
        $this->assertNoOsrmCall();
        $this->assertTrue(app(RoutingState::class)->acquire());
    }
}
