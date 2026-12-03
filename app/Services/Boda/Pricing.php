<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideClass;
use App\Services\Geo\GeoDistance;

/**
 * Upfront fare. Straight line x road factor because Distance Matrix is billed
 * per call; OSRM can replace it behind quote() later.
 */
final class Pricing
{
    public function __construct(private readonly Tariffs $tariffs) {}

    /**
     * @return array{fare: float, distance_km: float, duration_minutes: int, currency: string}
     */
    public function quote(float $pLat, float $pLng, float $dLat, float $dLng, string $brand, RideClass $class = RideClass::Boda): array
    {
        $t = $this->tariffs->for($brand, $class);

        $km = round(GeoDistance::km($pLat, $pLng, $dLat, $dLng) * (float) config('boda.road_factor', 1.35), 1);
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
