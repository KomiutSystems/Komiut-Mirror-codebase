<?php

declare(strict_types=1);

namespace App\Services\Routing;

use App\Services\Geo\GeoDistance;
use Illuminate\Support\Facades\Http;

final class OsrmRouter implements Router
{
    public function route(Point $from, Point $to, bool $withGeometry = false): RouteResult
    {
        $body = $this->get('route', [$from, $to], [
            'overview' => 'full', 'geometries' => 'polyline', 'steps' => 'false', 'alternatives' => 'true',
            'generate_hints' => 'false',
        ]);
        if (! is_array($body['routes'] ?? null) || ! array_is_list($body['routes']) || $body['routes'] === []
            || ! is_array($body['waypoints'] ?? null) || ! array_is_list($body['waypoints']) || count($body['waypoints']) !== 2) {
            throw new RoutingUnavailable(true, 'MalformedRoute');
        }
        // The shortest road is the one priced (OSRM puts the fastest first).
        $route = null;
        foreach ($body['routes'] as $candidate) {
            if (! is_array($candidate) || ! is_string($candidate['geometry'] ?? null)) {
                throw new RoutingUnavailable(true, 'MalformedRoute');
            }
            if ($route === null || $this->number($candidate['distance'] ?? null) < $this->number($route['distance'] ?? null)) {
                $route = $candidate;
            }
        }

        $distanceKm = $this->number($route['distance'] ?? null) / 1000;
        $seconds = (int) round($this->number($route['duration'] ?? null));
        $snap = max($this->snap($body['waypoints'][0]), $this->snap($body['waypoints'][1]));
        try {
            $points = Polyline::decode($route['geometry']);
            if (count($points) < 2) {
                $points = [$from, $to];
            }
            $polyline = Polyline::encode(Polyline::simplify($points));
        } catch (\InvalidArgumentException $e) {
            throw new RoutingUnavailable(true, 'MalformedGeometry', $e);
        }

        return new RouteResult($distanceKm, $seconds, 'road', GeoDistance::km($from->lat, $from->lng, $to->lat, $to->lng), (int) ceil($snap), $polyline);
    }

    /**
     * @param  array<int, Point>  $sources
     * @return array<int, TableCell>
     */
    public function toOne(array $sources, Point $to): array
    {
        $cells = [];
        foreach (array_chunk($sources, max(1, (int) config('routing.table_max', 100) - 1), true) as $chunk) {
            $count = count($chunk);
            $body = $this->get('table', [...array_values($chunk), $to], [
                'sources' => implode(';', range(0, $count - 1)),
                'destinations' => (string) $count,
                'annotations' => 'distance,duration',
                'generate_hints' => 'false',
            ]);
            foreach (['sources', 'distances', 'durations'] as $field) {
                if (! is_array($body[$field] ?? null) || ! array_is_list($body[$field]) || count($body[$field]) !== $count) {
                    throw new RoutingUnavailable(true, 'MalformedTable');
                }
            }
            if (! is_array($body['destinations'] ?? null) || ! array_is_list($body['destinations']) || count($body['destinations']) !== 1) {
                throw new RoutingUnavailable(true, 'MalformedDestination');
            }
            $destinationSnap = $this->snap($body['destinations'][0]);
            // TableCell has no separate destination field, so reject the whole table here.
            if ($destinationSnap > (int) config('routing.max_snap_m', 200)) {
                throw new RoutingUnavailable(false, 'SnapRejected', outcome: 'snap_rejected');
            }

            foreach (array_keys($chunk) as $i => $id) {
                $snap = max($destinationSnap, $this->snap($body['sources'][$i]));
                if (! is_array($body['distances'][$i]) || ! array_is_list($body['distances'][$i]) || count($body['distances'][$i]) !== 1 || ! is_array($body['durations'][$i]) || ! array_is_list($body['durations'][$i]) || count($body['durations'][$i]) !== 1) {
                    throw new RoutingUnavailable(true, 'MalformedCell');
                }
                $distance = $body['distances'][$i][0];
                $duration = $body['durations'][$i][0];
                if ($distance === null || $duration === null) {
                    continue;
                }
                $cells[$id] = new TableCell($this->number($distance) / 1000, (int) round($this->number($duration)), 'road', (int) ceil($snap));
            }
        }

        return $cells;
    }

    public function matchDistanceKm(array $points): ?array
    {
        // Matching is introduced with measured trip distance in Phase 3C.
        return null;
    }

    /**
     * @param  list<Point>  $points
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function get(string $service, array $points, array $query): array
    {
        $url = rtrim((string) config('routing.url'), '/');
        if ($url === '') {
            throw new RoutingUnavailable(true, 'MissingUrl');
        }
        $coordinates = implode(';', array_map(fn (Point $p): string => sprintf('%.6F,%.6F', $p->lng, $p->lat), $points));
        try {
            $response = Http::connectTimeout((float) config('routing.connect_timeout', 0.2))
                ->timeout((float) config('routing.timeout', 0.5))
                ->acceptJson()
                ->withoutRedirecting()
                ->get("{$url}/{$service}/v1/driving/{$coordinates}", $query);
        } catch (\Throwable $e) {
            throw new RoutingUnavailable(true, 'ConnectionError', $e);
        }

        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ($body['code'] ?? null) !== 'Ok') {
            throw $this->unavailable($body);
        }

        return $body;
    }

    private function unavailable(mixed $body): RoutingUnavailable
    {
        $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : 'MalformedResponse';

        return new RoutingUnavailable(
            ! in_array($code, ['NoSegment', 'NoRoute', 'NoTable', 'NoMatch'], true),
            preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $code) === 1 ? $code : 'MalformedResponse',
        );
    }

    private function number(mixed $value): float
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0 || $value >= PHP_INT_MAX) {
            throw new RoutingUnavailable(true, 'InvalidMeasurement');
        }

        return (float) $value;
    }

    private function snap(mixed $waypoint): float
    {
        return $this->number(is_array($waypoint) ? ($waypoint['distance'] ?? null) : null);
    }
}
