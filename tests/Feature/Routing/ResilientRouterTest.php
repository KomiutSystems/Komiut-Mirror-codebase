<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Services\Routing\Point;
use App\Services\Routing\Router;
use App\Services\Routing\RoutingState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ResilientRouterTest extends TestCase
{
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

    private function destinationPoint(): Point
    {
        return new Point(-1.2676, 36.8108);
    }

    /** @return array<string, mixed> */
    private function response(float $snap = 5): array
    {
        return [
            'code' => 'Ok',
            'routes' => [['distance' => 4200, 'duration' => 9876, 'geometry' => '_p~iF~ps|U_ulLnnqC_mqNvxq`@']],
            'waypoints' => [['distance' => $snap], ['distance' => 0]],
        ];
    }

    #[Test]
    public function a_singleton_reads_the_driver_on_every_call(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->response())]);
        $router = app(Router::class);
        $this->assertSame($router, app(Router::class));
        config(['routing.driver' => 'estimate']);
        $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertNothingSent();
        config(['routing.driver' => 'osrm']);
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertSentCount(1);
    }

    #[Test]
    public function cache_reuses_geometry_across_brands_and_preserves_current_haversine(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->response())]);
        $router = app(Router::class);
        Context::add('brand', 'first');
        $first = $router->route($this->originPoint(), $this->destinationPoint());
        $this->assertNull($first->polyline);
        Context::add('brand', 'second');
        $second = $router->route(new Point(-1.28641, 36.82501), $this->destinationPoint(), true);
        $this->assertNotNull($second->polyline);
        $this->assertNotSame($first->haversineKm, $second->haversineKm);
        $this->assertSame(4200 / 1000, $second->distanceKm);
        $this->assertNotSame($second->engineSeconds, $second->displaySeconds());
        Http::assertSentCount(1);
    }

    #[Test]
    public function estimates_are_not_cached_and_cache_expires(): void
    {
        Http::fake(['osrm.test/*' => Http::sequence()->push([], 503)->push($this->response())->push($this->response())]);
        $router = app(Router::class);
        $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        $this->travel(601)->seconds();
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertSentCount(3);
    }

    #[Test]
    public function infrastructure_failures_open_then_probe_and_close_the_breaker(): void
    {
        Http::fake(['osrm.test/*' => Http::sequence()->push([], 503)->push([], 503)->push([], 503)->push($this->response())]);
        $router = app(Router::class);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        }
        Http::assertSentCount(3);
        $this->travel(31)->seconds();
        $this->assertSame('road', $router->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertSentCount(4);
        $this->assertTrue(app(RoutingState::class)->acquire());
    }

    #[Test]
    public function bad_pins_never_open_the_breaker(): void
    {
        Http::fake(['osrm.test/*' => Http::response(['code' => 'NoSegment'], 400)]);
        $router = app(Router::class);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        }
        Http::assertSentCount(4);
    }

    #[Test]
    public function failures_outside_the_window_do_not_open_the_breaker(): void
    {
        Http::fake(['osrm.test/*' => Http::response([], 503)]);
        $router = app(Router::class);
        $router->route($this->originPoint(), $this->destinationPoint());
        $router->route($this->originPoint(), $this->destinationPoint());
        $this->travel(31)->seconds();
        $router->route($this->originPoint(), $this->destinationPoint());
        $this->assertTrue(app(RoutingState::class)->acquire());
        Http::assertSentCount(3);
    }

    #[Test]
    public function connection_errors_fall_back(): void
    {
        Http::fake(['osrm.test/*' => Http::failedConnection()]);
        $this->assertSame('estimate', app(Router::class)->route($this->originPoint(), $this->destinationPoint())->source);
    }

    #[Test]
    public function malformed_bodies_fall_back(): void
    {
        Http::fake(['osrm.test/*' => Http::response('not-json', 200)]);
        $this->assertSame('estimate', app(Router::class)->route($this->originPoint(), $this->destinationPoint())->source);
    }

    #[Test]
    public function bounds_and_snap_guards_do_not_poison_the_breaker(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->response(250))]);
        $router = app(Router::class);
        $this->assertSame('estimate', $router->route(new Point(0, 0), $this->destinationPoint())->source);
        Http::assertNothingSent();
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        }
        Http::assertSentCount(4);
    }

    #[Test]
    public function malformed_cache_entries_do_not_fail_routing(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->response())]);
        app(RoutingState::class)->cacheRoute('routing:route:-1.2864,36.8250:-1.2676,36.8108', ['bad' => 'entry']);
        $this->assertSame('road', app(Router::class)->route($this->originPoint(), $this->destinationPoint())->source);
        Http::assertSentCount(1);
    }

    #[Test]
    public function tables_omit_invalid_sources_unroutable_cells_and_bad_snaps(): void
    {
        Http::fake(['osrm.test/*' => Http::response([
            'code' => 'Ok', 'distances' => [[1200], [null], [3400]], 'durations' => [[80], [null], [200]],
            'sources' => [['distance' => 1], ['distance' => 2], ['distance' => 250]],
            'destinations' => [['distance' => 2]],
        ])]);
        $cells = app(Router::class)->toOne([10 => $this->originPoint(), 20 => $this->originPoint(), 30 => $this->originPoint(), 40 => new Point(0, 0)], $this->destinationPoint());
        $this->assertSame([10], array_keys($cells));
        $this->assertSame(1.2, $cells[10]->distanceKm);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_bad_table_destination_rejects_every_source(): void
    {
        Http::fake(['osrm.test/*' => Http::response([
            'code' => 'Ok', 'distances' => [[1200]], 'durations' => [[80]],
            'sources' => [['distance' => 1]], 'destinations' => [['distance' => 250]],
        ])]);
        $router = app(Router::class);
        $this->assertSame([], $router->toOne([10 => $this->originPoint()], new Point(0, 0)));
        Http::assertNothingSent();
        $this->assertSame([], $router->toOne([10 => $this->originPoint()], $this->destinationPoint()));
    }

    #[Test]
    public function definitive_table_failures_are_absent_without_opening_the_breaker(): void
    {
        Http::fake(['osrm.test/*' => Http::sequence()
            ->push(['code' => 'NoTable'])->push(['code' => 'NoSegment'], 400)
            ->push(['code' => 'NoRoute'])->push(['code' => 'NoTable'])]);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame([], app(Router::class)->toOne([10 => $this->originPoint()], $this->destinationPoint()));
        }
        Http::assertSentCount(4);
    }

    #[Test]
    public function tables_fall_back_during_outages_and_share_the_route_breaker(): void
    {
        Http::fake(['osrm.test/*' => Http::response([], 503)]);
        $router = app(Router::class);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('estimate', $router->route($this->originPoint(), $this->destinationPoint())->source);
        }
        $cells = $router->toOne([7 => $this->originPoint(), 9 => new Point(0, 0)], $this->destinationPoint());
        $this->assertSame([7], array_keys($cells));
        $this->assertSame('estimate', $cells[7]->source);
        Http::assertSentCount(3);
    }

    #[Test]
    public function matching_is_deferred_without_network_or_breaker_changes(): void
    {
        $this->assertNull(app(Router::class)->matchDistanceKm([$this->originPoint(), $this->destinationPoint()]));
        Http::assertNothingSent();
        $this->assertTrue(app(RoutingState::class)->acquire());
    }
}
