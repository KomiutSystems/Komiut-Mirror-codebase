<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Services\Geo\GeoDistance;

/** Compass heading of a rider's marker. */
final class Heading
{
    /** Bearing from the previous fix only once the rider has moved ~15m, so GPS jitter doesn't spin the arrow. */
    public static function next(?float $prevLat, ?float $prevLng, ?int $prevHeading, float $lat, float $lng): int
    {
        if ($prevLat === null || $prevLng === null || GeoDistance::km($prevLat, $prevLng, $lat, $lng) < 0.015) {
            return $prevHeading ?? 0;
        }

        $p1 = deg2rad($prevLat);
        $p2 = deg2rad($lat);
        $dl = deg2rad($lng - $prevLng);
        $y = sin($dl) * cos($p2);
        $x = cos($p1) * sin($p2) - sin($p1) * cos($p2) * cos($dl);

        return ((int) round(rad2deg(atan2($y, $x))) + 360) % 360;
    }
}
