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
        // A request prices whatever its quote left here; only a quote may replace an old entry.
        $stale = false;
        try {
            $value = $this->state->cachedRoute($key);
            $age = now()->timestamp - (int) ($value['at'] ?? 0);
            unset($value['at']);
            $cached = $value === null ? null : new RouteResult(...$value);
            if ($cached instanceof RouteResult && $cached->source === 'road' && $this->snapAllowed($cached->snapM)
                && (! $withGeometry || $age < self::ROAD_MAX_AGE_SECONDS)) {
                $this->state->record('route', ['road' => 1]);
                if ($withGeometry) {
                    // A quote: its request should still find this, so the window starts now.
                    $this->state->touchRoute($key, $this->cacheSeconds());
                }

                return $this->present($cached, $from, $to, $withGeometry);
            }
            if ($cached instanceof RouteResult && $cached->source === 'estimate'
                && (! $withGeometry || $age < self::OUTAGE_SECONDS)) {
                if ($withGeometry) {
                    $this->state->touchRoute($key, self::OUTAGE_SECONDS);
                }

                // Priced on the straight line moments ago: the request prices the same.
                return $this->fallback($from, $to, 'estimate_cached');
            }
            $stale = $cached !== null;
        } catch (\Throwable) {
            // A cache outage must not turn a usable route into a failed request.
        }

        if (! $this->state->acquire()) {
            return $this->remember($key, $this->fallback($from, $to), self::OUTAGE_SECONDS, $stale);
        }

        try {
            $route = $this->osrm->route($from, $to, true);
        } catch (\Throwable $error) {
            $outcome = $this->failed($error);
            $fallback = $this->fallback($from, $to, $outcome, $this->healthyResponse($error));

            // NoRoute/NoSegment answer the same next time; an outage may not.
            return $this->remember($key, $fallback, $this->healthyResponse($error) ? $this->cacheSeconds() : self::OUTAGE_SECONDS, $stale);
        }

        if (! $this->snapAllowed($route->snapM)) {
            return $this->remember($key, $this->fallback($from, $to, 'snap_rejected', true), $this->cacheSeconds(), $stale);
        }

        try {
            $this->state->cacheRoute($key, get_object_vars($route) + ['at' => now()->timestamp]);
        } catch (\Throwable) {
        }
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
     * A straight-line answer is kept for its trip, so the next call (the request, or a 409's retry) prices the same.
     * It never displaces a fresh road another call just cached; it replaces the old entry this call refreshed.
     */
    private function remember(string $key, RouteResult $estimate, int $seconds, bool $replace): RouteResult
    {
        try {
            $value = get_object_vars($estimate) + ['at' => now()->timestamp];
            $replace ? $this->state->cacheRoute($key, $value, $seconds) : $this->state->cacheRouteIfAbsent($key, $value, $seconds);
        } catch (\Throwable) {
        }

        return $estimate;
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
            && $point->lat >= (float) config('routing.bbox.min_lat', -1.50)
            && $point->lat <= (float) config('routing.bbox.max_lat', -1.05)
            && $point->lng >= (float) config('routing.bbox.min_lng', 36.60)
            && $point->lng <= (float) config('routing.bbox.max_lng', 37.15);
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
