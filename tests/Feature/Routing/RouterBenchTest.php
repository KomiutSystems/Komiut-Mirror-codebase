<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Services\Routing\Point;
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

    /** @param  list<float>  $milliseconds */
    private function report(string $label, array $milliseconds): void
    {
        sort($milliseconds);
        $n = count($milliseconds);
        fwrite(STDERR, sprintf("\nRouter benchmark: %s; n=%d p50=%.3f ms p99=%.3f ms\n", $label, $n, $milliseconds[(int) ceil($n * 0.50) - 1], $milliseconds[(int) ceil($n * 0.99) - 1]));
    }
}
