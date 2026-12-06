<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideClass;
use App\Services\Geo\GeoDistance;
use App\Services\Routing\RouteResult;

/** Upfront fares use capped distance and average speed, never engine durations. */
final class Pricing
{
    public function __construct(private readonly Tariffs $tariffs) {}

    /**
     * @return array{fare: float, distance_km: float, duration_minutes: int, currency: string}
     */
    public function quote(float $pLat, float $pLng, float $dLat, float $dLng, string $brand, RideClass $class = RideClass::Boda, ?RouteResult $route = null): array
    {
        $t = $this->tariffs->for($brand, $class);

        $km = config('boda.fare_distance', 'straight') === 'road' && $route?->source === 'road'
            ? $this->fareKm($route)
            : round(GeoDistance::km($pLat, $pLng, $dLat, $dLng) * (float) config('boda.road_factor', 1.35), 1);
        $minutes = max(1, (int) ceil($km / (float) config('boda.avg_kmh', 22) * 60));

        $raw = $t['base_fare'] + $t['per_km'] * $km + $t['per_minute'] * $minutes;
        $fare = max($t['minimum_fare'], round($raw / 10) * 10);

        return [
            'fare' => (float) $fare,
            'distance_km' => (float) $km,
            'duration_minutes' => $minutes,
            'currency' => (string) config('boda.currency', 'KES'),
        ];
    }

    /** The shadow fare uses the same cap for distance and chargeable minutes. */
    public function roadFare(RouteResult $route, string $brand, RideClass $class): ?float
    {
        if ($route->source !== 'road') {
            return null;
        }

        $t = $this->tariffs->for($brand, $class);
        $km = $this->fareKm($route);
        $minutes = max(1, (int) ceil($km / (float) config('boda.avg_kmh', 22) * 60));

        $raw = $t['base_fare'] + $t['per_km'] * $km + $t['per_minute'] * $minutes;

        return (float) max($t['minimum_fare'], round($raw / 10) * 10);
    }

    private function fareKm(RouteResult $route): float
    {
        return round(min($route->distanceKm, $route->haversineKm * (float) config('boda.fare_ratio_cap', 2.0)), 1);
    }

    /** Commission on a fare at the brand's rate, to the cent. */
    public function commission(float $fare, string $brand, RideClass $class = RideClass::Boda): float
    {
        return $this->commissionAt($fare, $this->tariffs->for($brand, $class)['commission_percent']);
    }

    /** Commission on a fare at a given rate, to the cent. */
    public function commissionAt(float $fare, float $percent): float
    {
        return round($fare * $percent / 100, 2);
    }
}
