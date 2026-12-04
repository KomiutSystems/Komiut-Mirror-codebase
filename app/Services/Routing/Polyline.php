<?php

declare(strict_types=1);

namespace App\Services\Routing;

use App\Services\Geo\GeoDistance;

final class Polyline
{
    /** @return list<Point> */
    public static function decode(string $encoded): array
    {
        $points = [];
        $offset = $lat = $lng = 0;
        while ($offset < strlen($encoded)) {
            $lat += self::component($encoded, $offset);
            $lng += self::component($encoded, $offset);
            if (abs($lat) > 9000000 || abs($lng) > 18000000) {
                throw new \InvalidArgumentException('Invalid polyline coordinate.');
            }
            $points[] = new Point($lat / 100000, $lng / 100000);
        }

        return $points;
    }

    /** @param  list<Point>  $points */
    public static function encode(array $points): string
    {
        $encoded = '';
        $previousLat = $previousLng = 0;
        foreach ($points as $point) {
            $lat = (int) round($point->lat * 100000);
            $lng = (int) round($point->lng * 100000);
            $encoded .= self::encodeComponent($lat - $previousLat).self::encodeComponent($lng - $previousLng);
            $previousLat = $lat;
            $previousLng = $lng;
        }

        return $encoded;
    }

    /**
     * @param  list<Point>  $points
     * @return list<Point>
     */
    public static function simplify(array $points, float $toleranceM = 10): array
    {
        if (count($points) <= 2) {
            return $points;
        }

        $xy = self::project($points);
        $last = count($xy) - 1;
        $keep = [0 => true, $last => true];
        $pending = [[0, $last]];
        while ($pending !== []) {
            [$start, $end] = array_pop($pending);
            $furthest = null;
            $distance = max(0, $toleranceM);
            for ($i = $start + 1; $i < $end; $i++) {
                $candidate = self::segmentDistance($xy[$i], $xy[$start], $xy[$end]);
                if ($candidate > $distance) {
                    $distance = $candidate;
                    $furthest = $i;
                }
            }
            if ($furthest !== null) {
                $keep[$furthest] = true;
                $pending[] = [$start, $furthest];
                $pending[] = [$furthest, $end];
            }
        }

        ksort($keep);

        return array_map(fn (int $i): Point => $points[$i], array_keys($keep));
    }

    /** @param  list<Point>  $line */
    public static function distanceToLine(Point $point, array $line): float
    {
        if ($line === []) {
            return INF;
        }

        $xy = self::project([$point, ...$line]);
        $distance = hypot($xy[0][0] - $xy[1][0], $xy[0][1] - $xy[1][1]);
        for ($i = 2; $i < count($xy); $i++) {
            $distance = min($distance, self::segmentDistance($xy[0], $xy[$i - 1], $xy[$i]));
        }

        return $distance;
    }

    private static function component(string $encoded, int &$offset): int
    {
        $value = $shift = 0;
        do {
            if ($offset >= strlen($encoded) || $shift > 30) {
                throw new \InvalidArgumentException('Truncated polyline.');
            }
            $byte = ord($encoded[$offset++]) - 63;
            if ($byte < 0 || $byte > 63) {
                throw new \InvalidArgumentException('Invalid polyline byte.');
            }
            $value |= ($byte & 31) << $shift;
            $shift += 5;
        } while ($byte >= 32);

        return ($value & 1) !== 0 ? ~($value >> 1) : ($value >> 1);
    }

    private static function encodeComponent(int $value): string
    {
        $value = $value < 0 ? ~($value << 1) : $value << 1;
        $encoded = '';
        while ($value >= 32) {
            $encoded .= chr((32 | ($value & 31)) + 63);
            $value >>= 5;
        }

        return $encoded.chr($value + 63);
    }

    /**
     * @param  list<Point>  $points
     * @return list<array{0: float, 1: float}>
     */
    private static function project(array $points): array
    {
        $meanLat = array_sum(array_map(fn (Point $p): float => $p->lat, $points)) / count($points);
        $metres = GeoDistance::EARTH_RADIUS_KM * 1000 * M_PI / 180;
        $scaleX = $metres * cos(deg2rad($meanLat));

        return array_map(fn (Point $p): array => [$p->lng * $scaleX, $p->lat * $metres], $points);
    }

    /**
     * @param  array{0: float, 1: float}  $point
     * @param  array{0: float, 1: float}  $start
     * @param  array{0: float, 1: float}  $end
     */
    private static function segmentDistance(array $point, array $start, array $end): float
    {
        $dx = $end[0] - $start[0];
        $dy = $end[1] - $start[1];
        $lengthSquared = $dx * $dx + $dy * $dy;
        $t = $lengthSquared === 0.0 ? 0 : max(0, min(1, (($point[0] - $start[0]) * $dx + ($point[1] - $start[1]) * $dy) / $lengthSquared));

        return hypot($point[0] - ($start[0] + $t * $dx), $point[1] - ($start[1] + $t * $dy));
    }
}
