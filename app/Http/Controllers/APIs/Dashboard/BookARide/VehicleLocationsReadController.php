<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Dashboard\BookARide;

use App\Http\Controllers\Controller;
use App\Models\VehicleLocation;
use App\Services\Location\Bookability;
use App\Services\Location\VehicleLocationService;
use App\Services\School\SchoolBuses;
use App\Services\Sql\LikeSql;
use App\Services\Sql\PlateSql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The live-map read: where this SACCO's fleet is now.
 *
 * Until now the platform could only WRITE locations (book_a_ride/location and
 * .../stop), so a map had to fall back to the vehicles list, which carries no
 * position at all.
 *
 * Scoping is the model's, not this controller's: VehicleLocation reaches sacco
 * and brand through its vehicle, so an admin cannot read another SACCO's fleet
 * by asking for its vehicle ids — the filter below narrows an already-scoped
 * set and can never widen it.
 *
 * NOTE ON SPEED: the frontend map asked for speed, and the table has no such
 * column — only heading. Deriving it would need a previous fix per vehicle, and
 * this table keeps exactly one row per vehicle (vehicle_id is unique), so there
 * is no previous fix to derive from. Returning an invented value on a driver
 * safety display would be worse than returning none, so `speed` is absent
 * rather than null: adding it means recording location history first.
 */
final class VehicleLocationsReadController extends Controller
{
    /** Positions older than this are stale enough to be misleading on a map. */
    private const DEFAULT_MAX_AGE_MINUTES = 15;

    /**
     * Authentication is applied here, not on the route.
     *
     * The dashboard routes sit in a group carrying only ResolveBrand and
     * CheckAPIUserStatus; every controller in it adds auth:sanctum itself. This
     * one was registered without it, so an unauthenticated request reached the
     * body and died on a null user with a 500 instead of being refused with a
     * 401 -- and, worse, a request that got that far would have had no SACCO to
     * scope the fleet positions to.
     */
    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    public function index(Request $request): JsonResponse
    {
        $query = VehicleLocation::query()->with('vehicle:id,plate,fleet_no');

        // A caller with no SACCO -- a passenger -- reads this table across
        // tenants (VehicleLocation::$saccoCrossTenantBrowsing), which is fine
        // for matatus on public roads and never for a whole fleet of school
        // buses at once: a school bus is watched one at a time, by someone
        // who saved it by plate (buses/live). A SACCO's own staff are already
        // confined to their fleet by the scope, so a school still sees its own
        // buses here, and a super admin sees everything. See
        // docs/school-bus-tracking.md.
        $user = $request->user();
        if ($user->currentSaccoId() === null && ! $user->isSuperAdmin()) {
            SchoolBuses::excludeFrom($query, 'vehicle_locations.vehicle_id');
        }

        // Find one bus on a map showing the whole fleet. Matched the same way
        // driver login matches a plate -- case- and space-insensitive -- so
        // "kdk380z" finds "KDK 380Z", which is how someone actually types it.
        if (filled($request->input('search'))) {
            $needle = PlateSql::normalise((string) $request->input('search'));
            $query->whereHas('vehicle', function ($q) use ($needle): void {
                $q->whereRaw(PlateSql::normaliseColumn('plate').' LIKE ?', ['%'.$needle.'%'])
                    ->orWhere('fleet_no', LikeSql::op(), '%'.$needle.'%');
            });
        }

        // `since` supports incremental polling: the map asks only for what has
        // moved since its last read instead of refetching the whole fleet.
        if ($request->filled('since')) {
            try {
                $since = Carbon::parse((string) $request->input('since'));
            } catch (\Throwable) {
                return response()->json(['message' => 'Invalid `since` timestamp'], 422);
            }
            // Also re-send every row still inside the live window, and any row
            // touched since (stop() only flips broadcasting): live/bookable
            // change with time, and a row sent once as live would stay live
            // on the client forever.
            $query->where(function ($q) use ($since): void {
                $q->where('recorded_at', '>', $since->copy()->subSeconds(VehicleLocationService::FRESH_SECONDS))
                    ->orWhere('updated_at', '>', $since);
            });
        } else {
            $maxAge = (int) $request->input('max_age_minutes', self::DEFAULT_MAX_AGE_MINUTES);
            $maxAge = max(1, min($maxAge, 1440));
            $query->where(function ($q) use ($maxAge): void {
                $q->where('recorded_at', '>=', now()->subMinutes($maxAge))
                    ->orWhereNull('recorded_at');
            });
        }

        if ($request->filled('vehicle_ids')) {
            $ids = collect(explode(',', (string) $request->input('vehicle_ids')))
                ->map(fn ($id) => (int) trim($id))
                ->filter()
                ->all();

            if ($ids !== []) {
                $query->whereIn('vehicle_id', $ids);
            }
        }

        if ($request->boolean('broadcasting_only')) {
            $query->where('broadcasting', true);
        }

        $rows = $query->orderByDesc('recorded_at')->limit(1000)->get();

        // Judged here, by the server clock, with the passenger list's own
        // rule (Bookability): the map used to mirror FRESH_SECONDS client-side
        // and could not see "live but on no route" at all.
        // Whole seconds, as the passenger list's SQL binding compares.
        $fresh = now()->subSeconds(VehicleLocationService::FRESH_SECONDS)->startOfSecond();
        $isLive = fn (VehicleLocation $row): bool => (bool) $row->broadcasting
            && $row->recorded_at !== null && $row->recorded_at->gte($fresh);
        $whyNot = Bookability::forLiveVehicles($rows->filter($isLive)->pluck('vehicle_id')->all());

        return response()->json([
            'data' => $rows->map(function (VehicleLocation $row) use ($isLive, $whyNot): array {
                $live = $isLive($row);
                $reason = match (true) {
                    ! $row->broadcasting => Bookability::OFFLINE,
                    ! $live => Bookability::STALE_FIX,
                    // null means bookable, so not ??
                    default => array_key_exists((int) $row->vehicle_id, $whyNot) ? $whyNot[(int) $row->vehicle_id] : Bookability::NO_ROUTE,
                };

                return [
                    'vehicle_id' => $row->vehicle_id,
                    'plate' => $row->vehicle?->plate,
                    'fleet_no' => $row->vehicle?->fleet_no,
                    'latitude' => $row->latitude,
                    'longitude' => $row->longitude,
                    'heading' => $row->heading,
                    'broadcasting' => $row->broadcasting,
                    'route_id' => $row->route_id,
                    'queue_id' => $row->queue_id,
                    'recorded_at' => $row->recorded_at?->toIso8601String(),
                    // Broadcasting with a fix inside FRESH_SECONDS: draw it as here now.
                    'live' => $live,
                    // A passenger searching its route can find and book it.
                    'bookable' => $reason === null,
                    // offline | stale_fix | school_bus | no_route, null when bookable.
                    'reason' => $reason,
                ];
            })->values()->all(),
            // Echo back so the map can pass it straight to the next poll.
            'polled_at' => now()->toIso8601String(),
        ]);
    }
}
