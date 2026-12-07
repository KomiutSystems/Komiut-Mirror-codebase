<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Enums\Boda\RideClass;
use App\Services\Boda\Pricing;
use App\Services\Geo\GeoDistance;
use App\Services\Routing\OsrmRouter;
use App\Services\Routing\Point;
use App\Services\Routing\Router;
use App\Services\Routing\RoutingState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;
use Tests\Support\FakesOsrm;

final class RoadQuoteTest extends QueueTestCase
{
    use BodaFixtures;
    use FakesOsrm;

    private const API = '/api/v1/auth/boda';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBodaFixtures();
        config(['routing.driver' => 'osrm', 'routing.url' => 'http://osrm.test', 'boda.fare_distance' => 'road', 'boda.fare_ratio_cap' => 2.0]);
        Cache::flush();
    }

    private function quote(array $over = []): TestResponse
    {
        Sanctum::actingAs($this->makePassenger());

        return $this->getJson(self::API.'/quote?'.http_build_query(array_intersect_key($this->trip($over), array_flip(['pickup_latitude', 'pickup_longitude', 'dropoff_latitude', 'dropoff_longitude']))))->assertOk();
    }

    private function straightKm(array $over = []): float
    {
        $t = $this->trip($over);

        return round(GeoDistance::km((float) $t['pickup_latitude'], (float) $t['pickup_longitude'], (float) $t['dropoff_latitude'], (float) $t['dropoff_longitude']) * 1.35, 1);
    }

    #[Test]
    public function a_quote_inside_the_area_prices_the_road_and_returns_it(): void
    {
        $this->fakeOsrmRoute(4.56789, 9876, 5);
        $r = $this->quote();

        $r->assertJsonPath('distance_km', 4.6)
            ->assertJsonPath('route.distance_m', 4568)
            ->assertJsonPath('route.duration_s', (int) ceil(4.56789 / 22 * 3600));
        $this->assertNotSame('', (string) $r->json('route.polyline'));
        $this->assertNotSame($this->straightKm(), 4.6);
        $this->assertSame(['fare', 'distance_km', 'duration_minutes', 'currency', 'riders_nearby', 'class', 'route'], array_keys($r->json()));
        Http::assertSent(fn ($req): bool => str_contains($req->url(), 'alternatives=true'));
    }

    #[Test]
    public function the_road_is_capped_at_twice_the_straight_line(): void
    {
        $this->fakeOsrmRoute(500.0, 9876, 5);
        $t = $this->trip();
        $cap = round(GeoDistance::km((float) $t['pickup_latitude'], (float) $t['pickup_longitude'], (float) $t['dropoff_latitude'], (float) $t['dropoff_longitude']) * 2.0, 1);

        $this->quote()->assertJsonPath('distance_km', $cap)->assertJsonPath('route.distance_m', 500000);
    }

    #[Test]
    public function outside_the_area_the_router_is_not_asked_and_the_fare_is_the_straight_line(): void
    {
        $this->fakeOsrmRoute();
        $over = ['dropoff_latitude' => -1.60, 'dropoff_longitude' => 36.90];

        $this->quote($over)->assertJsonPath('route', null)->assertJsonPath('distance_km', $this->straightKm($over));
        Http::assertNothingSent();
    }

    #[Test]
    public function with_the_router_down_or_off_the_fare_is_the_straight_line_and_route_null(): void
    {
        $this->fakeOsrm(['*/route/v1/driving/*' => Http::response([], 503)]);
        $this->quote()->assertJsonPath('route', null)->assertJsonPath('distance_km', $this->straightKm());

        config(['routing.driver' => 'estimate']);
        $this->quote()->assertJsonPath('route', null)->assertJsonPath('distance_km', $this->straightKm());
    }

    #[Test]
    public function with_road_pricing_off_the_road_is_drawn_and_the_fare_stays_straight(): void
    {
        config(['boda.fare_distance' => 'straight']);
        $this->fakeOsrmRoute(4.56789, 9876, 5);

        $this->quote()->assertJsonPath('distance_km', $this->straightKm())->assertJsonPath('route.distance_m', 4568);
    }

    #[Test]
    public function a_snap_too_far_from_the_road_is_not_a_road_route(): void
    {
        $this->fakeOsrmRoute(4.56789, 9876, 900);

        $this->quote()->assertJsonPath('route', null)->assertJsonPath('distance_km', $this->straightKm());
    }

    #[Test]
    public function a_request_after_its_quote_prices_the_same_road_even_with_the_router_down(): void
    {
        $this->fakeOsrm(['*/route/v1/driving/*' => Http::sequence()->push($this->osrmRouteBody(4.56789, 9876, 5))->whenEmpty(Http::response([], 503))]);
        $this->riderNearPickup(0.4);
        $fare = (float) $this->quote()->json('fare');

        $r = $this->boda()->request($this->makePassenger(), $this->trip(), $fare);
        $this->assertTrue($r->ok, json_encode($r->body));
        $this->assertSame([$fare, 4.6], [(float) $r->ride->fare, (float) $r->ride->distance_km]);
        Http::assertSentCount(1);

        // Past the cache with the router down: the estimate, and the passenger is asked again.
        // (the test route cache lives in the RoutingState instance)
        app()->forgetInstance(RoutingState::class);
        app()->forgetInstance(Router::class);
        $other = $this->boda()->request($this->makePassenger(), $this->trip(), $fare);
        $this->assertSame([409, 'fare_changed'], [$other->status, $other->reason()]);
        $this->assertSame($this->straightKm(), (float) $other->body['quote']['distance_km']);
    }

    #[Test]
    public function with_straight_pricing_a_request_never_asks_the_router(): void
    {
        config(['boda.fare_distance' => 'straight']);
        $this->fakeOsrmRoute();
        $this->riderNearPickup(0.4);

        $this->requestRide($this->makePassenger());
        Http::assertNothingSent();
    }

    #[Test]
    public function of_two_roads_the_shorter_is_priced(): void
    {
        $body = $this->osrmRouteBody(20.8, 1500, 5);
        $shorter = $body['routes'][0];
        $shorter['distance'] = 15300;
        $shorter['duration'] = 1900;
        $body['routes'][] = $shorter;
        $this->fakeOsrm(['*/route/v1/driving/*' => Http::response($body)]);

        $route = app(OsrmRouter::class)->route(new Point(-1.2864, 36.825), new Point(-1.3200, 36.7100));
        $this->assertEqualsWithDelta(15.3, $route->distanceKm, 0.0001);
        $this->assertSame(1900, $route->engineSeconds);
        $this->assertNotNull(app(Pricing::class)->roadFare($route, 'testing', RideClass::Boda));
    }
}
