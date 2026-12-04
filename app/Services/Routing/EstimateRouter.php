<?php

declare(strict_types=1);

namespace App\Services\Routing;

use App\Services\Geo\GeoDistance;

final class EstimateRouter implements Router
{
    public function route(Point $from, Point $to, bool $withGeometry = false): RouteResult
    {
        $haversineKm = GeoDistance::km($from->lat, $from->lng, $to->lat, $to->lng);
        $distanceKm = $haversineKm * (float) config('boda.road_factor', 1.35);

        return new RouteResult(
            $distanceKm,
            (int) round($distanceKm / (float) config('boda.avg_kmh', 22) * 3600),
            'estimate',
            $haversineKm,
        );
    }

    /**
     * @param  array<int, Point>  $sources
     * @return array<int, TableCell>
     */
    public function toOne(array $sources, Point $to): array
    {
        $cells = [];
        foreach ($sources as $id => $point) {
            $route = $this->route($point, $to);
            $cells[$id] = new TableCell($route->distanceKm, $route->engineSeconds, 'estimate', null);
        }

        return $cells;
    }

    public function matchDistanceKm(array $points): ?array
    {
        return null;
    }
}
