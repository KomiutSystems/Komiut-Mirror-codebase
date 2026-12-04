<?php

declare(strict_types=1);

namespace App\Services\Routing;

interface Router
{
    public function route(Point $from, Point $to, bool $withGeometry = false): RouteResult;

    /**
     * @param  array<int, Point>  $sources
     * @return array<int, TableCell>
     */
    public function toOne(array $sources, Point $to): array;

    /**
     * @param  list<array{lat: float, lng: float, timestamp: int, accuracy?: ?float}>  $points
     * @return array{distance_km: float, coverage: float}|null
     */
    public function matchDistanceKm(array $points): ?array;
}
