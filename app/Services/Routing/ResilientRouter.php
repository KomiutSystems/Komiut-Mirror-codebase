<?php

declare(strict_types=1);

namespace App\Services\Routing;

use App\Services\Geo\GeoDistance;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class ResilientRouter implements Router
{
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
        try {
            $value = $this->state->cachedRoute($key);
            $cached = $value === null ? null : new RouteResult(...$value);
            if ($cached instanceof RouteResult && $cached->source === 'road' && $this->snapAllowed($cached->snapM)) {
                $this->state->count('route', 'road');

                return $this->present($cached, $from, $to, $withGeometry);
            }
        } catch (\Throwable) {
            // A cache outage must not turn a usable route into a failed request.
        }

        if (! $this->state->acquire()) {
            return $this->fallback($from, $to);
        }

        try {
            $route = $this->osrm->route($from, $to, true);
            $this->state->success();
        } catch (\Throwable $error) {
            return $this->fallback($from, $to, $this->failed($error));
        }

        if (! $this->snapAllowed($route->snapM)) {
            return $this->fallback($from, $to, 'snap_rejected');
        }

        try {
            $this->state->cacheRoute($key, get_object_vars($route));
        } catch (\Throwable) {
        }
        $this->state->count('route', 'road');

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
            $this->state->count('table', 'out_of_bbox');

            return [];
        }

        $valid = array_filter($sources, fn (Point $point): bool => $this->inside($point));
        if ($valid === []) {
            $this->state->count('table', 'out_of_bbox');

            return [];
        }
        if (! $this->state->acquire()) {
            $this->state->count('table', 'estimate');

            return $this->estimate->toOne($valid, $to);
        }

        try {
            $cells = $this->osrm->toOne($valid, $to);
            $this->state->success();
        } catch (\Throwable $error) {
            $this->state->count('table', $this->failed($error));

            if ($error instanceof RoutingUnavailable && ! $error->infrastructure) {
                return [];
            }

            return $this->estimate->toOne($valid, $to);
        }

        $accepted = array_filter($cells, fn (TableCell $cell): bool => $this->snapAllowed($cell->snapM));
        $this->state->count('table', count($accepted) < count($cells) ? 'snap_rejected' : ($accepted === [] ? 'no_route' : 'road'));

        return $accepted;
    }

    public function matchDistanceKm(array $points): ?array
    {
        // Trail matching is introduced with Phase 3C.
        return null;
    }

    private function fallback(Point $from, Point $to, string $outcome = 'estimate'): RouteResult
    {
        $this->state->count('route', $outcome);

        return $this->estimate->route($from, $to);
    }

    private function failed(\Throwable $error): string
    {
        if ($error instanceof RoutingUnavailable && ! $error->infrastructure) {
            $this->state->success();

            return $error->outcome;
        }

        $this->state->failure();
        try {
            if (Cache::store('file')->add('routing-degraded', true, 60)) {
                // Exception messages can contain GPS coordinates in the request URL.
                Log::warning('routing.degraded', ['error' => $error::class]);
            }
        } catch (\Throwable) {
        }

        return 'error';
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
