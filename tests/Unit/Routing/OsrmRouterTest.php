<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use App\Services\Routing\OsrmRouter;
use App\Services\Routing\Point;
use App\Services\Routing\RoutingUnavailable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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
                && $query['steps'] === 'false' && $query['alternatives'] === 'false';
        });
        Http::assertSentCount(1);
    }

    #[Test]
    public function null_cells_are_absent_and_source_ids_are_preserved(): void
    {
        Http::fake(['*/table/*' => Http::response($this->osrmFixture('table_partial_null'))]);
        $cells = (new OsrmRouter)->toOne([82 => new Point(-1.28, 36.82), 6 => new Point(-1.27, 36.81)], new Point(-1.2864, 36.825));

        $this->assertSame([82], array_keys($cells));
        $this->assertSame(1.3, $cells[82]->distanceKm);
        $this->assertSame(177, $cells[82]->engineSeconds);
        $this->assertSame(3, $cells[82]->snapM);
    }

    #[Test]
    public function tables_reserve_one_coordinate_for_the_destination_when_chunking(): void
    {
        config(['routing.table_max' => 3]);
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $count = count(explode(';', $query['sources']));
            $this->assertLessThanOrEqual(2, $count);
            $this->assertSame((string) $count, $query['destinations']);
            $this->assertSame('distance,duration', $query['annotations']);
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
        Http::fake(['*/table/*' => Http::response($body)]);
        $point = new Point(-1.28, 36.82);
        try {
            (new OsrmRouter)->toOne([1 => $point, 2 => $point], $point);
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
            'missing code' => [200, [], true],
            'malformed json' => [200, 'not json', true],
            'missing route' => [200, ['code' => 'Ok'], true],
        ];
    }

    #[Test]
    #[DataProvider('invalidResponses')]
    public function it_classifies_server_and_pin_failures(int $status, mixed $body, bool $infrastructure): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        try {
            (new OsrmRouter)->route(new Point(-1.28, 36.82), new Point(-1.27, 36.81));
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertSame($infrastructure, $e->infrastructure);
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
            'empty geometry' => ['routes.0.geometry', ''],
        ];
    }

    #[Test]
    #[DataProvider('malformedRoutes')]
    public function invalid_route_fields_are_infrastructure_failures(string $path, mixed $value): void
    {
        $body = $this->osrmFixture('route_ok');
        data_set($body, $path, $value);
        Http::fake(['*' => Http::response($body)]);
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
        data_set($body, $path, $value);
        Http::fake(['*' => Http::response($body)]);
        $point = new Point(-1.28, 36.82);
        try {
            (new OsrmRouter)->toOne([1 => $point, 2 => $point], $point);
            $this->fail('Expected RoutingUnavailable.');
        } catch (RoutingUnavailable $e) {
            $this->assertTrue($e->infrastructure);
        }
    }

    #[Test]
    public function empty_tables_and_deferred_matching_do_not_use_http(): void
    {
        $router = new OsrmRouter;
        $this->assertSame([], $router->toOne([], new Point(-1.28, 36.82)));
        $this->assertNull($router->matchDistanceKm([]));
        Http::assertNothingSent();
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
            $this->assertSame('Routing request failed.', $e->getMessage());
        }
        Http::assertSentCount(1);
    }
}
