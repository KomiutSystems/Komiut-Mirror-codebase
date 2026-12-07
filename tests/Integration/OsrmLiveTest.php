<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Routing\EstimateRouter;
use App\Services\Routing\Point;
use App\Services\Routing\Router;
use App\Services\Routing\RoutingState;
use App\Support\RedisRaw;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

final class OsrmLiveTest extends TestCase
{
    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', 'host.docker.internal'];

    private string $url;

    private string $cacheDirectory;

    private ?string $lockToken = null;

    protected function setUp(): void
    {
        $url = trim((string) getenv('ROUTING_IT_URL'));
        if ($url === '') {
            $this->markTestSkipped('ROUTING_IT_URL is not set.');
        }
        parent::setUp();

        $parts = parse_url($url);
        $this->assertIsArray($parts);
        $this->assertSame('http', $parts['scheme'] ?? null, 'Use the local HTTP routing harness.');
        $this->assertContains($parts['host'] ?? null, self::LOCAL_HOSTS);
        $this->assertEmpty(array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment'])));
        $this->assertContains($parts['path'] ?? '', ['', '/']);
        $this->url = rtrim($url, '/');

        $redisHost = (string) (getenv('BODA_TEST_REDIS_HOST') ?: $parts['host']);
        $this->assertContains($redisHost, self::LOCAL_HOSTS, 'Live integration uses only the local test Redis.');
        $redisDatabase = (int) (getenv('ROUTING_IT_REDIS_DB') ?: 14);
        $this->assertGreaterThanOrEqual(1, $redisDatabase);
        $this->assertLessThanOrEqual(15, $redisDatabase);
        $client = (string) (getenv('REDIS_CLIENT') ?: (extension_loaded('redis') ? 'phpredis' : 'predis'));
        $this->assertContains($client, ['predis', 'phpredis']);
        if ($client === 'phpredis') {
            $this->assertTrue(extension_loaded('redis'), 'The phpredis gate must load the redis extension.');
        }
        $this->cacheDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'osrm-live-'.bin2hex(random_bytes(8));
        config([
            'database.redis.client' => $client,
            'database.redis.boda_fast' => array_merge(config('database.redis.boda_fast'), [
                'url' => null, 'username' => null, 'password' => null,
                'host' => $redisHost, 'port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 63791),
                'database' => $redisDatabase,
            ]),
            'routing.driver' => 'osrm',
            'routing.url' => $this->url,
            'routing.state' => 'redis',
            'routing.connect_timeout' => 0.2,
            'routing.timeout' => 0.5,
            'routing.max_snap_m' => 200,
            'routing.breaker.failures' => 3,
            'routing.breaker.window_seconds' => 30,
            'routing.breaker.open_seconds' => 30,
            'cache.stores.file.path' => $this->cacheDirectory,
            'cache.stores.file.lock_path' => $this->cacheDirectory,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        Cache::purge('file');
        app()->forgetInstance(RoutingState::class);
        app()->forgetInstance(Router::class);

        $token = bin2hex(random_bytes(16));
        $this->assertNotNull($this->raw('SET', 'routing-it:lock', $token, 'NX', 'EX', 120), 'Another live integration test owns this Redis database.');
        $this->lockToken = $token;
        $this->clearRoutingKeys();

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::allowStrayRequests([$this->url.'/*']);
        Http::globalOptions(['proxy' => '']);
        Http::record();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->lockToken !== null) {
                $this->clearRoutingKeys();
                app(RedisRaw::class)->eval('boda_fast', "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0", ['routing-it:lock'], [$this->lockToken]);
            }
            if (isset($this->cacheDirectory)) {
                Cache::store('file')->flush();
                if (is_dir($this->cacheDirectory)) {
                    rmdir($this->cacheDirectory);
                }
                Redis::purge('boda_fast');
            }
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function every_od_pair_is_a_road_route_within_one_percent_of_the_real_smoke_baseline(): void
    {
        $durations = [];
        $router = app(Router::class);
        foreach ($this->odPairs() as $pair) {
            $start = hrtime(true);
            $route = $router->route($pair['from'], $pair['to'], true);
            $durations[] = (hrtime(true) - $start) / 1000000;
            $this->assertSame('road', $route->source, $pair['name']);
            $this->assertEqualsWithDelta($pair['km'], $route->distanceKm, $pair['km'] * 0.01, $pair['name']);
            $this->assertNotEmpty($route->polyline, $pair['name']);
        }
        Http::assertSentCount(10);
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
        $this->report('10 OD routes, Redis + OSRM', $durations);
    }

    #[Test]
    public function fifteen_riders_return_road_cells_in_less_than_fifty_milliseconds_per_table(): void
    {
        $pickup = new Point(-1.2864, 36.8250);
        $sources = [];
        for ($row = -1; $row <= 1; $row++) {
            for ($column = -2; $column <= 2; $column++) {
                $sources[1001 + count($sources)] = new Point($pickup->lat + $row * 0.0006, $pickup->lng + $column * 0.0006);
            }
        }
        $router = app(Router::class);
        $durations = [];
        for ($sample = 0; $sample < 10; $sample++) {
            $start = hrtime(true);
            $cells = $router->toOne($sources, $pickup);
            $durations[] = (hrtime(true) - $start) / 1000000;
            $this->assertSame(array_keys($sources), array_keys($cells));
            foreach ($cells as $cell) {
                $this->assertSame('road', $cell->source);
                $this->assertGreaterThanOrEqual(0, $cell->distanceKm);
                $this->assertGreaterThanOrEqual(0, $cell->engineSeconds);
            }
        }
        Http::assertSentCount(10);
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
        $this->report('15x1 table, Redis + OSRM', $durations);
        $this->assertLessThan(50.0, max($durations), 'Every live 15x1 table must finish in under 50 ms.');
    }

    #[Test]
    public function an_out_of_bbox_point_uses_the_estimate_without_http(): void
    {
        $from = new Point(0.3476, 32.5825);   // Kampala
        $to = new Point(-1.2864, 36.8250);
        $route = app(Router::class)->route($from, $to, true);

        $this->assertSame('estimate', $route->source);
        $this->assertSame(app(EstimateRouter::class)->route($from, $to)->distanceKm, $route->distanceKm);
        $this->assertNull($route->polyline);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_original_off_road_langata_pin_uses_the_estimate_after_one_http_request(): void
    {
        $from = new Point(-1.3318, 36.7687);
        $to = new Point(-1.3197, 36.6850);
        $route = app(Router::class)->route($from, $to, true);

        $this->assertSame('estimate', $route->source);
        $this->assertSame(app(EstimateRouter::class)->route($from, $to)->distanceKm, $route->distanceKm);
        $this->assertNull($route->polyline);
        Http::assertSentCount(1);
        $response = Http::recorded()->sole()[1];
        $this->assertSame('Ok', $response->json('code'));
        $this->assertGreaterThan(200.0, $response->json('waypoints.0.distance'));
        $this->assertNull($this->raw('GET', 'routing:breaker:open'));
    }

    #[Test]
    public function three_real_http_timeouts_open_the_breaker_and_the_fourth_call_sends_nothing(): void
    {
        $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/routing/http_blackhole.php')], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 3);
            $address = trim((string) fgets($pipes[1]));
            $this->assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $address);
            config(['routing.url' => 'http://'.$address]);
            Http::allowStrayRequests([$this->url.'/*', 'http://'.$address.'/*']);
            $transfers = [];
            Http::globalOptions(['proxy' => '', 'on_stats' => static function (TransferStats $stats) use (&$transfers): void {
                $transfers[] = $stats->getTransferTime() * 1000;
            }]);
            $requests = 0;
            Http::globalRequestMiddleware(static function (RequestInterface $request) use (&$requests): RequestInterface {
                $requests++;

                return $request;
            });
            $router = app(Router::class);
            $from = new Point(-1.2864, 36.8250);
            $to = new Point(-1.2676, 36.8108);
            $durations = [];
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $start = hrtime(true);
                $route = $router->route($from, $to);
                $elapsed = (hrtime(true) - $start) / 1000000;
                $durations[] = $elapsed;
                $this->assertSame('estimate', $route->source);
                $this->assertSame('accepted', trim((string) fgets($pipes[1])));
            }
            $this->assertSame(3, $requests);
            $this->assertNotNull($this->raw('GET', 'routing:breaker:open'));
            $this->assertGreaterThan(0, $this->raw('TTL', 'routing:breaker:open'));
            $this->assertFalse(Cache::store('file')->has('routing-state-down'));

            $start = hrtime(true);
            $fourth = $router->route($from, $to);
            $elapsed = (hrtime(true) - $start) / 1000000;
            $this->assertSame('estimate', $fourth->source);
            $this->assertSame(3, $requests, 'An open breaker must not start another HTTP request.');
            $this->report('real HTTP black hole, Redis breaker', $durations);
            $this->report('real HTTP black hole, HTTP transfer only', $transfers);
            $this->report('open breaker, zero HTTP', [$elapsed]);
            $this->assertCount(3, $transfers);
            $this->assertGreaterThanOrEqual(400.0, min($transfers), 'The connection must wait for the real HTTP read timeout.');
            $this->assertLessThan(800.0, max($durations));
            $this->assertLessThan(150.0, $elapsed);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    /** @return list<array{name: string, from: Point, to: Point, km: float}> */
    private function odPairs(): array
    {
        $rows = [];
        foreach (file(base_path('infra/routing/od-pairs.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (! str_starts_with(ltrim($line), '#')) {
                $rows[] = str_getcsv($line, escape: '');
            }
        }
        $this->assertSame(['name', 'from_lat', 'from_lng', 'to_lat', 'to_lng', 'expected_km'], array_shift($rows));
        $this->assertCount(10, $rows);
        $pairs = [];
        foreach ($rows as $row) {
            $this->assertCount(6, $row);
            foreach (array_slice($row, 1) as $number) {
                $this->assertTrue(is_numeric($number) && is_finite((float) $number), 'Capture real smoke distances before enabling the live integration gate.');
            }
            $this->assertGreaterThan(0, (float) $row[5]);
            $pairs[] = [
                'name' => $row[0],
                'from' => new Point((float) $row[1], (float) $row[2]),
                'to' => new Point((float) $row[3], (float) $row[4]),
                'km' => (float) $row[5],
            ];
        }

        return $pairs;
    }

    private function clearRoutingKeys(): void
    {
        $cursor = '0';
        do {
            [$cursor, $keys] = $this->raw('SCAN', $cursor, 'MATCH', 'routing:*', 'COUNT', 100);
            if ($keys !== []) {
                $this->raw('DEL', ...$keys);
            }
        } while ((string) $cursor !== '0');
    }

    private function raw(string|int|float ...$args): mixed
    {
        return app(RedisRaw::class)->command('boda_fast', ...$args);
    }

    /** @param list<float> $milliseconds */
    private function report(string $label, array $milliseconds): void
    {
        sort($milliseconds);
        $n = count($milliseconds);
        fwrite(STDERR, sprintf("\nOSRM live (%s): %s; n=%d p50=%.3f ms p95=%.3f ms p99=%.3f ms max=%.3f ms\n", config('database.redis.client'), $label, $n, $milliseconds[(int) ceil($n * 0.50) - 1], $milliseconds[(int) ceil($n * 0.95) - 1], $milliseconds[(int) ceil($n * 0.99) - 1], max($milliseconds)));
    }
}
