<?php

declare(strict_types=1);

namespace App\Services\Location;

use App\Models\Queue;
use App\Services\School\SchoolBuses;
use Illuminate\Database\Eloquent\Builder;

/**
 * Can a passenger find and book a bus right now -- for the driver's ping
 * response and the dashboard map. The passenger list
 * (BookARideQueuesAPIController::getQueues) applies the same rule in its own
 * SQL; MapSaysWhetherBookableTest holds the two together.
 *
 * Bookable = broadcasting, a fix inside VehicleLocationService::FRESH_SECONDS,
 * not a school bus, and an open (Pending/Active) live run on the vehicle.
 */
final class Bookability
{
    public const OFFLINE = 'offline';

    public const STALE_FIX = 'stale_fix';

    public const SCHOOL_BUS = 'school_bus';

    public const NO_ROUTE = 'no_route';

    /** Open live runs, unscoped: callers narrow to vehicles they may already see. */
    public static function openRuns(): Builder
    {
        return Queue::withoutGlobalScopes()
            ->live()
            ->whereHas('queue_status', fn ($q) => $q->whereIn('status', ['Active', 'Pending']));
    }

    /**
     * Why each of these LIVE vehicles is not bookable, or null when it is.
     * Two queries however many vehicles.
     *
     * @param  list<int>  $vehicleIds
     * @return array<int, ?string>
     */
    public static function forLiveVehicles(array $vehicleIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $vehicleIds))));
        if ($ids === []) {
            return [];
        }

        $school = SchoolBuses::among($ids);

        $running = array_flip(self::openRuns()
            ->whereIn('vehicle_id', $ids)
            ->distinct()
            ->pluck('vehicle_id')->map(fn ($id) => (int) $id)->all());

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = match (true) {
                isset($school[$id]) => self::SCHOOL_BUS,
                isset($running[$id]) => null,
                default => self::NO_ROUTE,
            };
        }

        return $out;
    }
}
