<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use App\Services\Routing\OsrmRouter;
use App\Services\Routing\Point;
use App\Services\Routing\Polyline;
use App\Services\Routing\RoutingUnavailable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakesOsrm;
use Tests\TestCase;

final class OsrmRouterTest extends TestCase
{
    use FakesOsrm;

    protected function setUp(): void
    {
        parent::setUp();
        config(['routing.url' => 'http://osrm.test:5000', 'routing.max_snap_m' => 200]);
        Http::preventStrayRequests();
    }

    #[Test]
    public function route_parsing_preserves_distance_and_always_requests_full_geometry(): void
    {
        $this->fakeOsrmRoute(4.56789, 9876, 8);
        $result = (new OsrmRouter)->route(new Point(-1.2864, 36.825), new Point(-1.2676, 36.8108));

        $this->assertEqualsWithDelta(4.56789, $result->distanceKm, 0.00000001);
        $this->assertSame(9876, $result->engineSeconds);
        $this->assertSame(8, $result->snapM);
        $this->assertSame('road', $result->source);
        $this->assertNotNull($result->polyline);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/36.825000,-1.286400;36.810800,-1.267600')
                && $query['overview'] === 'full' && $query['geometries'] === 'polyline'
                && $query['steps'] === 'false' && $query['alternatives'] === 'false'
                && $query['generate_hints'] === 'false';
        });
        Http::assertSentCount(1);
    }

    #[Test]
    public function null_cells_are_absent_and_source_ids_are_preserved(): void
    {
        $body = $this->osrmFixture('table_partial_null');
        $this->fakeOsrm(['*/table/*' => Http::response($body)]);
        $sources = [];
        $expectedIds = [];
        foreach ($body['sources'] as $index => $source) {
            $id = 82 + $index * 7;
            $sources[$id] = new Point(-1.28, 36.82);
            if ($body['distances'][$index][0] !== null && $body['durations'][$index][0] !== null) {
                $expectedIds[] = $id;
            }
        }
        $cells = (new OsrmRouter)->toOne($sources, new Point(-1.2864, 36.825));
        $this->assertNotEmpty($cells);
        $this->assertLessThan(count($sources), count($cells));
        $this->assertSame($expectedIds, array_keys($cells));
        foreach ($cells as $id => $cell) {
            $index = (int) (($id - 82) / 7);
            $this->assertSame($body['distances'][$index][0] / 1000, $cell->distanceKm);
            $this->assertSame((int) round($body['durations'][$index][0]), $cell->engineSeconds);
            $this->assertSame((int) ceil(max($body['sources'][$index]['distance'], $body['destinations'][0]['distance'])), $cell->snapM);
        }
    }

    #[Test]
    public function tables_reserve_one_coordinate_for_the_destination_when_chunking(): void
    {
        config(['routing.table_max' => 3]);
        $this->fakeOsrm(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $count = count(explode(';', $query['sources']));
            $this->assertLessThanOrEqual(2, $count);
            $this->assertSame((string) $count, $query['destinations']);
            $this->assertSame('distance,duration', $query['annotations']);
            $this->assertSame('false', $query['generate_hints']);
            $body = $this->osrmFixture('table_ok');
            foreach (['sources', 'distances', 'durations'] as $field) {
                $body[$field] = array_slice($body[$field], 0, $count);
            }

            return Http::response($body);
        });
        $source = new Point(-1.28, 36.82);
        $cells = (new OsrmRouter)->toOne([91 => $source, 4 => $source, 73 => $source, 8 => $source, 19 => $source], new Point(-1.2864, 36.825));

        $this->assertSame([91, 4, 73, 8, 19], array_keys($cells));
        Http::assertSentCount(3);
    }

    #[Test]
    public function an_excessive_destination_snap_rejects_the_entire_table(): void
    {
        $body = $this->osrmFixture('table_ok');
        $body['destinations'][0]['distance'] = 200.1;
        $this->fakeOsrm(['*/table/*' => Http::response($body)]);
        $point = new Point(-1.28, 36.82);
        try {
            (new OsrmRouter)->toOne(array_fill(0, count($body['sources']), $point), $point);
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertFalse($e->infrastructure);
            $this->assertSame('snap_rejected', $e->outcome);
        }
    }

    /** @return array<string, array{0: int, 1: mixed, 2: bool}> */
    public static function invalidResponses(): array
    {
        return [
            'server error' => [503, [], true],
            'bad pin' => [400, ['code' => 'NoSegment'], false],
            'no route' => [200, ['code' => 'NoRoute'], false],
            'no table' => [400, ['code' => 'NoTable'], false],
            'no match' => [200, ['code' => 'NoMatch'], false],
            'invalid query' => [400, ['code' => 'InvalidQuery'], true],
            'invalid URL' => [400, ['code' => 'InvalidUrl'], true],
            'too big' => [400, ['code' => 'TooBig'], true],
            'invalid options' => [200, ['code' => 'InvalidOptions'], true],
            'HTML 404' => [404, '<html>Not found</html>', true],
            'JSON 429' => [429, ['code' => 'TooManyRequests'], true],
            'method not allowed' => [405, [], true],
            'missing code' => [200, [], true],
            'malformed json' => [200, 'not json', true],
            'missing route' => [200, ['code' => 'Ok'], true],
        ];
    }

    #[Test]
    #[DataProvider('invalidResponses')]
    public function it_classifies_server_and_pin_failures(int $status, mixed $body, bool $infrastructure): void
    {
        $this->fakeOsrm(['*' => Http::response($body, $status)]);
        try {
            (new OsrmRouter)->route(new Point(-1.28, 36.82), new Point(-1.27, 36.81));
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertSame($infrastructure, $e->infrastructure);
            if (is_array($body) && isset($body['code']) && $body['code'] !== 'Ok') {
                $this->assertSame($body['code'], $e->getMessage());
            }
        }
        Http::assertSentCount(1);
    }

    /** @return array<string, array{string, string, string}> */
    public static function capturedRequestErrors(): array
    {
        return [
            'real invalid query' => ['error_invalidquery', 'InvalidQuery', 'route'],
            'real oversized table' => ['error_toobig', 'TooBig', 'table'],
        ];
    }

    #[Test]
    #[DataProvider('capturedRequestErrors')]
    public function captured_request_errors_are_infrastructure_failures(string $fixture, string $code, string $service): void
    {
        $body = $this->osrmFixture($fixture);
        $this->assertSame($code, $body['code']);
        $this->fakeOsrm(["*/{$service}/v1/driving/*" => Http::response($body, 400)]);
        $router = new OsrmRouter;
        $from = new Point(-1.2864, 36.825);
        $to = new Point(-1.2676, 36.8108);

        try {
            if ($service === 'route') {
                $router->route($from, $to);
            } else {
                $router->toOne([37 => $from], $to);
            }
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertTrue($e->infrastructure);
            $this->assertSame($code, $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        Http::assertSentCount(1);
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function malformedRoutes(): array
    {
        return [
            'negative distance' => ['routes.0.distance', -1],
            'string distance' => ['routes.0.distance', '4567'],
            'negative duration' => ['routes.0.duration', -1],
            'boolean duration' => ['routes.0.duration', false],
            'missing snap' => ['waypoints.0.distance', null],
            'negative snap' => ['waypoints.1.distance', -0.1],
            'broken geometry' => ['routes.0.geometry', '_p~iF'],
        ];
    }

    #[Test]
    #[DataProvider('malformedRoutes')]
    public function invalid_route_fields_are_infrastructure_failures(string $path, mixed $value): void
    {
        $body = $this->osrmFixture('route_ok');
        data_set($body, $path, $value);
        $this->fakeOsrm(['*' => Http::response($body)]);
        try {
            (new OsrmRouter)->route(new Point(-1.28, 36.82), new Point(-1.27, 36.81));
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertTrue($e->infrastructure);
        }
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function malformedTables(): array
    {
        return [
            'wrong matrix height' => ['distances', [[1300]]],
            'wrong matrix width' => ['durations.0', [177, 55]],
            'negative cell' => ['distances.0.0', -1],
            'string cell' => ['durations.1.0', '368'],
            'missing source snap' => ['sources.0.distance', null],
            'invalid destination snap' => ['destinations.0.distance', false],
            'object row' => ['distances.0', ['distance' => 1300]],
        ];
    }

    #[Test]
    #[DataProvider('malformedTables')]
    public function malformed_table_measurements_do_not_silently_become_zero(string $path, mixed $value): void
    {
        $body = $this->osrmFixture('table_ok');
        $sourceCount = count($body['sources']);
        data_set($body, $path, $value);
        $this->fakeOsrm(['*' => Http::response($body)]);
        $point = new Point(-1.28, 36.82);
        try {
            (new OsrmRouter)->toOne(array_fill(0, $sourceCount, $point), $point);
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertTrue($e->infrastructure);
        }
    }

    #[Test]
    public function empty_tables_and_deferred_matching_do_not_use_http(): void
    {
        $this->fakeOsrm();
        $router = new OsrmRouter;
        $this->assertSame([], $router->toOne([], new Point(-1.28, 36.82)));
        $this->assertNull($router->matchDistanceKm([]));
        $this->assertNoOsrmCall();
    }

    #[Test]
    public function connection_failure_is_not_retried(): void
    {
        $this->fakeOsrmDown();
        try {
            (new OsrmRouter)->route(new Point(-1.28, 36.82), new Point(-1.27, 36.81));
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertTrue($e->infrastructure);
            $this->assertSame('ConnectionError', $e->getMessage());
        }
        $this->assertSame(1, $this->osrmConnectionAttempts);
    }

    /** @return array<string, array{string}> */
    public static function services(): array
    {
        return ['route' => ['route'], 'table' => ['table']];
    }

    #[Test]
    #[DataProvider('services')]
    public function requests_apply_both_configured_timeouts(string $service): void
    {
        config(['routing.connect_timeout' => 0.2, 'routing.timeout' => 0.5]);
        $seen = [];
        $body = $service === 'route' ? $this->osrmRouteBody() : $this->osrmTableBody([1 => 1.2]);
        $this->fakeOsrm(function (Request $request, array $options) use (&$seen, $body) {
            $seen = $options;

            return Http::response($body);
        });
        $router = new OsrmRouter;
        $point = new Point(-1.28, 36.82);
        if ($service === 'route') {
            $router->route($point, new Point(-1.27, 36.81));
        } else {
            $router->toOne([1 => $point], new Point(-1.27, 36.81));
        }
        $this->assertSame(0.5, $seen['timeout']);
        $this->assertSame(0.2, $seen['connect_timeout']);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{int}> */
    public static function shortGeometries(): array
    {
        return ['empty' => [0], 'one point' => [1]];
    }

    #[Test]
    #[DataProvider('shortGeometries')]
    public function identical_points_with_short_geometry_remain_valid_road_routes(int $count): void
    {
        $point = new Point(-1.2864, 36.825);
        $body = $this->osrmRouteBody(0, 0, 0);
        $body['routes'][0]['geometry'] = Polyline::encode(array_fill(0, $count, $point));
        $this->fakeOsrm(['*/route/*' => Http::response($body)]);
        $route = (new OsrmRouter)->route($point, $point, true);
        $this->assertSame('road', $route->source);
        $this->assertSame(0.0, $route->distanceKm);
        $this->assertSame(0, $route->engineSeconds);
        $this->assertEquals([$point, $point], Polyline::decode($route->polyline));
    }

    #[Test]
    public function a_malformed_error_code_cannot_copy_coordinates_into_an_exception(): void
    {
        $this->fakeOsrm(['*' => Http::response(['code' => 'http://osrm/36.825,-1.2864'], 400)]);
        $this->expectException(RoutingUnavailable::class);
        $this->expectExceptionMessage('MalformedResponse');
        (new OsrmRouter)->route(new Point(-1.28, 36.82), new Point(-1.27, 36.81));
    }

    #[Test]
    public function a_no_call_assertion_requires_a_recording_fake(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('requires an active recording HTTP fake');
        $this->assertNoOsrmCall();
    }

    #[Test]
    public function a_second_fake_cannot_silently_append_a_shadowed_stub(): void
    {
        $this->fakeOsrmNoSegment();
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Register exactly one HTTP fake');
        $this->fakeOsrm5xx();
    }
}
