<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Enums\Boda\RideClass;
use App\Services\Boda\Pricing;
use App\Services\Boda\Tariffs;
use App\Services\Geo\GeoDistance;
use App\Services\Routing\EstimateRouter;
use App\Services\Routing\Point;
use App\Services\Routing\RouteResult;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class PricingRoutingTest extends QueueTestCase
{
    use BodaFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        config(['boda.fare_distance' => 'straight', 'boda.road_factor' => 1.35, 'boda.avg_kmh' => 22]);
        Http::preventStrayRequests();
        Http::fake();
    }

    #[Test]
    public function straight_fares_match_the_frozen_formula_for_two_hundred_nairobi_pairs(): void
    {
        mt_srand(42);
        for ($i = 0; $i < 200; $i++) {
            $this->assertLegacyFare([
                mt_rand(-1500000, -1050000) / 1000000,
                mt_rand(36600000, 37150000) / 1000000,
                mt_rand(-1500000, -1050000) / 1000000,
                mt_rand(36600000, 37150000) / 1000000,
            ]);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function straight_fares_round_once_at_distance_boundaries(): void
    {
        foreach ([1.2499, 1.2501, 3.6499, 3.6501, 9.9499, 9.9501] as $estimatedKm) {
            $latDelta = rad2deg($estimatedKm / 1.35 / GeoDistance::EARTH_RADIUS_KM);
            $points = [$this->pickupLat, $this->pickupLng, $this->pickupLat + $latDelta, $this->pickupLng];
            $actualKm = GeoDistance::km(...$points) * 1.35;
            $this->assertEqualsWithDelta($estimatedKm, $actualKm, 0.00000001);
            $this->assertLegacyFare($points);
        }
    }

    #[Test]
    public function the_road_flag_still_uses_the_legacy_formula_for_missing_or_estimated_routes(): void
    {
        config(['boda.fare_distance' => 'road']);
        $points = [$this->pickupLat, $this->pickupLng, $this->dropoffLat, $this->dropoffLng];
        $pricing = app(Pricing::class);
        $estimate = new RouteResult(9999.99, 987654321, 'estimate', 999.0);

        $this->assertSame($this->legacyQuote($points), $pricing->quote(...[...$points, 'testing']));
        $this->assertSame($this->legacyQuote($points), $pricing->quote(...[...$points, 'testing', RideClass::Boda, $estimate]));
        $this->assertNull($pricing->roadFare($estimate, 'testing', RideClass::Boda));
        Http::assertNothingSent();
    }

    #[Test]
    public function the_shadow_and_enabled_road_fare_cap_both_distance_and_minutes(): void
    {
        config(['boda.fare_ratio_cap' => 2.0]);
        $pricing = app(Pricing::class);
        $route = new RouteResult(10.0, 987654321, 'road', 1.0);

        $this->assertSame(130.0, $pricing->roadFare($route, 'testing', RideClass::Boda));

        config(['boda.fare_distance' => 'road']);
        $quote = $pricing->quote($this->pickupLat, $this->pickupLng, $this->dropoffLat, $this->dropoffLng, 'testing', route: $route);
        $this->assertSame(['fare' => 130.0, 'distance_km' => 2.0, 'duration_minutes' => 6, 'currency' => 'KES'], $quote);
        $this->assertSame($pricing->roadFare($route, 'testing', RideClass::Boda), $quote['fare']);
        Http::assertNothingSent();
    }

    #[Test]
    public function road_fares_ignore_engine_duration_and_respect_tariffs_and_config(): void
    {
        $pricing = app(Pricing::class);
        app(Tariffs::class)->update('testing', RideClass::Boda, ['per_km' => 40]);
        config(['boda.fare_ratio_cap' => 1.5, 'boda.avg_kmh' => 15]);

        $slowEngine = new RouteResult(10.0, 987654321, 'road', 2.0);
        $fastEngine = new RouteResult(10.0, 1, 'road', 2.0);

        $this->assertSame(210.0, $pricing->roadFare($slowEngine, 'testing', RideClass::Boda));
        $this->assertSame($pricing->roadFare($slowEngine, 'testing', RideClass::Boda), $pricing->roadFare($fastEngine, 'testing', RideClass::Boda));
    }

    /** @param array{float, float, float, float} $points */
    private function assertLegacyFare(array $points): void
    {
        [$pLat, $pLng, $dLat, $dLng] = $points;
        $pricing = app(Pricing::class);
        $estimate = app(EstimateRouter::class)->route(new Point($pLat, $pLng), new Point($dLat, $dLng));
        $road = new RouteResult(9999.99, 987654321, 'road', $estimate->haversineKm);
        $expected = $this->legacyQuote($points);

        foreach ([null, $estimate, $road] as $route) {
            $this->assertSame($expected, $pricing->quote($pLat, $pLng, $dLat, $dLng, 'testing', route: $route));
        }
    }

    /**
     * @param  array{float, float, float, float}  $points
     * @return array{fare: float, distance_km: float, duration_minutes: int, currency: string}
     */
    private function legacyQuote(array $points): array
    {
        $km = round(GeoDistance::km(...$points) * 1.35, 1);
        $minutes = max(1, (int) ceil($km / 22 * 60));
        $raw = 50 + 30 * $km + 3 * $minutes;

        return [
            'fare' => (float) max(100, round($raw / 10) * 10),
            'distance_km' => (float) $km,
            'duration_minutes' => $minutes,
            'currency' => 'KES',
        ];
    }
}
