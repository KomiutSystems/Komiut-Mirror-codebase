<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use App\Services\Geo\GeoDistance;
use App\Services\Routing\EstimateRouter;
use App\Services\Routing\Point;
use App\Services\Routing\RouteResult;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class EstimateRouterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['boda.road_factor' => 1.35, 'boda.avg_kmh' => 22]);
    }

    #[Test]
    public function estimates_keep_unrounded_distance_and_every_source_key(): void
    {
        $from = new Point(-1.2864, 36.825);
        $to = new Point(-1.2676, 36.8108);
        $router = new EstimateRouter;
        $km = GeoDistance::km($from->lat, $from->lng, $to->lat, $to->lng);
        $result = $router->route($from, $to, true);

        $this->assertSame($km * 1.35, $result->distanceKm);
        $this->assertSame($km, $result->haversineKm);
        $this->assertSame('estimate', $result->source);
        $this->assertSame((int) round($km * 1.35 / 22 * 3600), $result->engineSeconds);
        $this->assertNull($result->polyline);
        $this->assertNull($result->snapM);
        $cells = $router->toOne([61 => $from, 7 => $to], $to);
        $this->assertSame([61, 7], array_keys($cells));
        $this->assertSame($result->distanceKm, $cells[61]->distanceKm);
        $this->assertSame(0.0, $cells[7]->distanceKm);
        $this->assertSame([], $router->toOne([], $to));
        $this->assertNull($router->matchDistanceKm([]));
    }

    #[Test]
    public function display_seconds_never_uses_engine_seconds_and_config_is_read_per_call(): void
    {
        config(['boda.avg_kmh' => 20]);
        $route = new RouteResult(2, 9876, 'road', 1.5);
        $this->assertSame(360, $route->displaySeconds());
        config(['boda.avg_kmh' => 10]);
        $this->assertSame(720, $route->displaySeconds());
        $this->assertSame(60, (new RouteResult(0, 9876, 'road', 0))->displaySeconds());

        config(['boda.road_factor' => 1.7]);
        $from = new Point(-1.28, 36.82);
        $to = new Point(-1.27, 36.81);
        $result = (new EstimateRouter)->route($from, $to);
        $this->assertSame($result->haversineKm * 1.7, $result->distanceKm);
        $this->assertSame((int) round($result->distanceKm / 10 * 3600), $result->engineSeconds);
    }
}
