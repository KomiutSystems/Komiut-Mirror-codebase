<?php

declare(strict_types=1);

namespace App\Services\Routing;

use App\Services\Geo\GeoDistance;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class ResilientRouter implements Router
{
    /** A straight-line answer forced by an outage is kept this long: quote to request, not the whole route TTL. */
    private const OUTAGE_SECONDS = 120;

    /** A trip quoted all day still re-reads its road this often (a rebuilt map, a bad first answer). */
    private const ROAD_MAX_AGE_SECONDS = 3600;

    private const FIELDS = ['distanceKm', 'engineSeconds', 'source', 'haversineKm', 'snapM', 'polyline'];

    public function __construct(
        private readonly OsrmRouter $osrm,
        private readonly EstimateRouter $estimate,
        private readonly RoutingState $state,
    ) {}

    public function route(Point $from, Point $to, bool $withGeometry = false): RouteResult
    {
        if (config('routing.driver') !== 'osrm') {
            return $this->estimate->route($from, $to);
        }

        if (! $this->inside($from) || ! $this->inside($to)) {
            return $this->fallback($from, $to, 'out_of_bbox');
        }

        $key = sprintf('routing:route:%.4F,%.4F:%.4F,%.4F', $from->lat, $from->lng, $to->lat, $to->lng);
        [$value, $read] = $this->state->routeEntry($key) ?? [null, null];
        $cached = $value === null ? null : $this->decode($value);
        $age = now()->timestamp - (int) ($value['at'] ?? 0);
        $staleRoad = null;

        // Every hit restarts its window: the next call (request, or a 409's retry) prices the same.
        if ($cached?->source === 'road' && $this->snapAllowed($cached->snapM)) {
            if (! $withGeometry || $age < self::ROAD_MAX_AGE_SECONDS) {
                $this->state->touchRoute($key, $this->cacheSeconds());
                $this->state->record('route', ['road' => 1]);

                return $this->present($cached, $from, $to, $withGeometry);
            }
            $staleRoad = $cached;   // a quote re-reads it, but keeps it if OSRM can't answer
        }
        if ($cached?->source === 'estimate') {
            $hold = max(1, (int) ($value['hold'] ?? self::OUTAGE_SECONDS));
            if (! $withGeometry) {
                // A request (maybe answering with a 409): its fare holds against quotes too, so 'at' restarts.
                $held = $this->state->putRoute($key, ['at' => now()->timestamp] + $value, $hold, $read);
                $winner = $held === null ? null : $this->decode($held);
                if ($winner?->source === 'road' && $this->snapAllowed($winner->snapM)) {
                    return $this->present($winner, $from, $to, false);
                }

                return $this->fallback($from, $to, 'estimate_cached');
            }
            if ($age < $hold) {
                $this->state->touchRoute($key, $hold);

                return $this->fallback($from, $to, 'estimate_cached');
            }
        }

        if (! $this->state->acquire()) {
            return $staleRoad !== null
                ? $this->keepRoad($key, $staleRoad, $from, $to)
                : $this->hold($key, $read, $this->fallback($from, $to), self::OUTAGE_SECONDS, $from, $to, $withGeometry);
        }

        try {
            $route = $this->osrm->route($from, $to, true);
        } catch (\Throwable $error) {
            $outcome = $this->failed($error);
            if ($staleRoad !== null && ! $this->healthyResponse($error)) {
                return $this->keepRoad($key, $staleRoad, $from, $to);
            }
            $fallback = $this->fallback($from, $to, $outcome, $this->healthyResponse($error));

            // NoRoute/NoSegment answer the same next time; an outage may not.
            return $this->hold($key, $read, $fallback, $this->healthyResponse($error) ? $this->cacheSeconds() : self::OUTAGE_SECONDS, $from, $to, $withGeometry);
        }

        if (! $this->snapAllowed($route->snapM)) {
            return $this->hold($key, $read, $this->fallback($from, $to, 'snap_rejected', true), $this->cacheSeconds(), $from, $to, $withGeometry);
        }

        $this->state->cacheRoute($key, get_object_vars($route) + ['at' => now()->timestamp]);
        $this->state->record('route', ['road' => 1], true);

        return $this->present($route, $from, $to, $withGeometry);
    }

    /** @param array<int, Point> $sources
     * @return array<int, TableCell>
     */
    public function toOne(array $sources, Point $to): array
    {
        if ($sources === []) {
            return [];
        }
        if (config('routing.driver') !== 'osrm') {
            return $this->estimate->toOne($sources, $to);
        }
        if (! $this->inside($to)) {
            $this->state->record('table', ['out_of_bbox' => count($sources)]);

            return [];
        }

        $valid = array_filter($sources, fn (Point $point): bool => $this->inside($point));
        $outcomes = count($valid) < count($sources) ? ['out_of_bbox' => count($sources) - count($valid)] : [];
        if ($valid === []) {
            $this->state->record('table', $outcomes);

            return [];
        }
        if (! $this->state->acquire()) {
            $this->state->record('table', $outcomes + ['estimate' => count($valid)]);

            return $this->estimate->toOne($valid, $to);
        }

        try {
            $cells = $this->osrm->toOne($valid, $to);
        } catch (\Throwable $error) {
            $outcomes[$this->failed($error)] = count($valid);
            $this->state->record('table', $outcomes, $this->healthyResponse($error));

            if ($error instanceof RoutingUnavailable && $error->outcome === 'snap_rejected') {
                return [];
            }

            return $this->estimate->toOne($valid, $to);
        }

        $accepted = [];
        foreach (array_keys($valid) as $id) {
            $cell = $cells[$id] ?? null;
            $outcome = $cell === null ? 'no_route' : ($this->snapAllowed($cell->snapM) ? 'road' : 'snap_rejected');
            $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
            if ($outcome === 'road') {
                $accepted[$id] = $cell;
            }
        }
        $this->state->record('table', $outcomes, true);

        return $accepted;
    }

    public function matchDistanceKm(array $points): ?array
    {
        // Trail matching is introduced with Phase 3C.
        return null;
    }

    /**
     * A straight-line answer is kept for its trip, so the next call prices the same. It is written only if the
     * entry is still what this call read; if another call cached a road meanwhile, that road is what it prices.
     */
    private function hold(string $key, ?string $read, RouteResult $estimate, int $seconds, Point $from, Point $to, bool $geometry): RouteResult
    {
        $held = $this->state->putRoute($key, get_object_vars($estimate) + ['at' => now()->timestamp, 'hold' => $seconds], $seconds, $read);
        $winner = $held === null ? null : $this->decode($held);
        if ($winner?->source === 'road' && $this->snapAllowed($winner->snapM)) {
            return $this->present($winner, $from, $to, $geometry);
        }

        return $estimate;
    }

    /** OSRM couldn't re-read an hour-old road: keep pricing it ('at' unchanged, so the next quote tries again). */
    private function keepRoad(string $key, RouteResult $road, Point $from, Point $to): RouteResult
    {
        $this->state->touchRoute($key, $this->cacheSeconds());

        return $this->present($road, $from, $to, true);
    }

    /** @param array<string, mixed> $value */
    private function decode(array $value): ?RouteResult
    {
        try {
            return new RouteResult(...array_intersect_key($value, array_flip(self::FIELDS)));
        } catch (\Throwable) {
            return null;
        }
    }

    private function cacheSeconds(): int
    {
        return max(1, (int) config('routing.route_cache_seconds', 600));
    }

    private function fallback(Point $from, Point $to, string $outcome = 'estimate', bool $success = false): RouteResult
    {
        $this->state->record('route', [$outcome => 1], $success);

        return $this->estimate->route($from, $to);
    }

    private function failed(\Throwable $error): string
    {
        if ($error instanceof RoutingUnavailable && ! $error->infrastructure) {
            return $error->outcome;
        }

        $this->state->failure();
        try {
            if (Cache::store('file')->add('routing-degraded', true, 60)) {
                $code = $error instanceof RoutingUnavailable && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $error->getMessage()) === 1
                    ? $error->getMessage() : 'UnexpectedError';
                Log::warning('routing.degraded', ['error' => $error::class, 'code' => $code]);
            }
        } catch (\Throwable) {
        }

        return 'error';
    }

    private function healthyResponse(\Throwable $error): bool
    {
        return $error instanceof RoutingUnavailable && ! $error->infrastructure;
    }

    private function inside(Point $point): bool
    {
        return is_finite($point->lat) && is_finite($point->lng)
            && $point->lat >= (float) config('routing.bbox.min_lat', -4.80)
            && $point->lat <= (float) config('routing.bbox.max_lat', 5.50)
            && $point->lng >= (float) config('routing.bbox.min_lng', 33.85)
            && $point->lng <= (float) config('routing.bbox.max_lng', 41.95);
    }

    private function snapAllowed(?int $metres): bool
    {
        return $metres !== null && $metres <= (int) config('routing.max_snap_m', 200);
    }

    private function present(RouteResult $route, Point $from, Point $to, bool $geometry): RouteResult
    {
        return new RouteResult(
            $route->distanceKm, $route->engineSeconds, 'road',
            GeoDistance::km($from->lat, $from->lng, $to->lat, $to->lng),
            $route->snapM, $geometry ? $route->polyline : null,
        );
    }
}
