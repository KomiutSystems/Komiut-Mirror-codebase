<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Services\Routing\Point;
use App\Services\Routing\Polyline;
use App\Services\Routing\Router;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakesOsrm;
use Tests\TestCase;

final class RouterBenchTest extends TestCase
{
    use FakesOsrm;

    protected function setUp(): void
    {
        if (getenv('ROUTING_BENCH') !== '1') {
            $this->markTestSkipped('ROUTING_BENCH is not set.');
        }
        parent::setUp();
        config(['routing.driver' => 'osrm', 'routing.url' => 'http://osrm.test', 'routing.state' => 'array']);
        Http::preventStrayRequests();
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function routeScenarios(): array
    {
        return ['success' => ['success', 100], 'timeout' => ['timeout', 20], 'open' => ['open', 100]];
    }

    #[Test]
    #[DataProvider('routeScenarios')]
    public function report_isolated_route_latency(string $scenario, int $samples): void
    {
        config(['routing.breaker.failures' => $scenario === 'timeout' ? 9999 : 3]);
        $body = $this->osrmFixture('route_ok');
        Http::fake(function (Request $request) use ($scenario, $body) {
            if ($scenario === 'timeout') {
                usleep(500000);

                return Http::failedConnection('Simulated 500 ms timeout.')($request);
            }

            return $scenario === 'open' ? Http::response([], 503) : Http::response($body);
        });
        $router = app(Router::class);
        $to = new Point(-1.2676, 36.8108);
        if ($scenario === 'open') {
            for ($i = 0; $i < 3; $i++) {
                $router->route(new Point(-1.2864, 36.825), $to);
            }
        }

        $durations = [];
        for ($i = 0; $i < $samples; $i++) {
            $start = hrtime(true);
            $result = $router->route(new Point(-1.30 + $i * 0.0002, 36.825), $to);
            $durations[] = (hrtime(true) - $start) / 1000000;
            $this->assertSame($scenario === 'success' ? 'road' : 'estimate', $result->source);
        }
        Http::assertSentCount($scenario === 'open' ? 3 : $samples);
        $this->report('route '.$scenario.' (array state, cache misses)', $durations);
    }

    /** @return array<string, array{0: int}> */
    public static function tableScenarios(): array
    {
        return ['immediate' => [0], '30ms' => [30]];
    }

    #[Test]
    #[DataProvider('tableScenarios')]
    public function report_isolated_fifteen_source_table_latency(int $delayMs): void
    {
        $body = $this->osrmFixture('table_ok');
        $body['sources'] = array_fill(0, 15, $body['sources'][0]);
        $body['distances'] = array_fill(0, 15, [1300]);
        $body['durations'] = array_fill(0, 15, [177]);
        Http::fake(function () use ($body, $delayMs) {
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }

            return Http::response($body);
        });
        $router = app(Router::class);
        $sources = array_fill(1, 15, new Point(-1.28, 36.82));
        $to = new Point(-1.2676, 36.8108);
        $durations = [];
        for ($i = 0; $i < 50; $i++) {
            $start = hrtime(true);
            $cells = $router->toOne($sources, $to);
            $durations[] = (hrtime(true) - $start) / 1000000;
            $this->assertCount(15, $cells);
        }
        Http::assertSentCount(50);
        $this->report('table 15x1 (array state, '.$delayMs.' ms fake delay)', $durations);
    }

    #[Test]
    public function report_two_thousand_point_geometry_on_cache_misses_and_hits(): void
    {
        $points = $this->roadLikeGeometry(2000);
        $body = $this->osrmFixture('route_ok');
        $body['routes'][0]['geometry'] = Polyline::encode($points);
        Http::fake(['osrm.test/*' => Http::response($body)]);
        $router = app(Router::class);
        $to = $points[array_key_last($points)];
        $misses = $hits = [];

        for ($i = 0; $i < 100; $i++) {
            $from = new Point($points[0]->lat + intdiv($i, 10) * 0.0002, $points[0]->lng + ($i % 10) * 0.0002);
            $start = hrtime(true);
            $miss = $router->route($from, $to, true);
            $misses[] = (hrtime(true) - $start) / 1000000;
            $start = hrtime(true);
            $hit = $router->route($from, $to, true);
            $hits[] = (hrtime(true) - $start) / 1000000;

            $this->assertSame('road', $miss->source);
            $this->assertSame('road', $hit->source);
            $this->assertNotNull($miss->polyline);
            $this->assertSame($miss->polyline, $hit->polyline);
        }

        $this->assertGreaterThan(2, count(Polyline::decode($miss->polyline)));
        $this->assertLessThan(count($points), count(Polyline::decode($miss->polyline)));
        Http::assertSentCount(100);
        $this->report('route 2000-point geometry (array state, cache misses)', $misses);
        $this->report('route 2000-point geometry (array state, cache hits)', $hits);
    }

    /** @return list<Point> */
    private function roadLikeGeometry(int $count): array
    {
        $corners = [
            [-1.2864, 36.8250], [-1.2834, 36.8246], [-1.2807, 36.8242],
            [-1.2800, 36.8213], [-1.2787, 36.8190], [-1.2757, 36.8171],
            [-1.2731, 36.8154], [-1.2702, 36.8134], [-1.2676, 36.8108],
        ];
        $points = [];
        for ($i = 0; $i < $count; $i++) {
            $progress = $i / ($count - 1) * (count($corners) - 1);
            $segment = min((int) $progress, count($corners) - 2);
            $fraction = $progress - $segment;
            [$lat, $lng] = $corners[$segment];
            [$nextLat, $nextLng] = $corners[$segment + 1];
            $curve = sin($fraction * M_PI) * 0.0001;
            $points[] = new Point($lat + ($nextLat - $lat) * $fraction + $curve, $lng + ($nextLng - $lng) * $fraction);
        }

        return $points;
    }

    /** @param  list<float>  $milliseconds */
    private function report(string $label, array $milliseconds): void
    {
        sort($milliseconds);
        $n = count($milliseconds);
        fwrite(STDERR, sprintf("\nRouter benchmark: %s; n=%d p50=%.3f ms p99=%.3f ms\n", $label, $n, $milliseconds[(int) ceil($n * 0.50) - 1], $milliseconds[(int) ceil($n * 0.99) - 1]));
    }
}
