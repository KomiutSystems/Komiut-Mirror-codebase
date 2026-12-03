<?php

declare(strict_types=1);

namespace App\Services\Fares;

use App\Models\BusFare;
use App\Models\BusFareChange;
use Illuminate\Support\Facades\DB;

/**
 * Crew-set fares, read per request (one indexed query) rather than through
 * FareResolver's cached SACCO bundle: a crew change must be what the next
 * passenger is quoted AND charged, with no cache to go stale between the two.
 */
final class BusFares
{
    /**
     * Crew prices for these buses on these routes.
     *
     * @param  list<int>  $vehicleIds
     * @return array<int, array<int, array<string, array{amount: float, set_at: ?string}>>> [vehicle][route]["from:to"]
     */
    public static function load(array $vehicleIds, ?int $routeId = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $vehicleIds))));
        if ($ids === []) {
            return [];
        }

        $out = [];
        BusFare::query()
            ->whereIn('vehicle_id', $ids)
            ->when($routeId !== null, fn ($q) => $q->where('route_id', $routeId))
            ->get(['vehicle_id', 'route_id', 'from_place_id', 'to_place_id', 'amount', 'updated_at'])
            ->each(function (BusFare $f) use (&$out): void {
                $out[(int) $f->vehicle_id][(int) $f->route_id][$f->from_place_id.':'.$f->to_place_id] = [
                    'amount' => (float) $f->amount,
                    'set_at' => $f->updated_at?->toIso8601String(),
                ];
            });

        return $out;
    }

    /** @return array<string, array{amount: float, set_at: ?string}> */
    public static function forBus(int $vehicleId, int $routeId): array
    {
        return self::load([$vehicleId], $routeId)[$vehicleId][$routeId] ?? [];
    }

    /** Set one leg's price on this bus, and log it: both or neither. */
    public static function set(int $vehicleId, ?int $saccoId, int $routeId, int $from, int $to, float $amount, ?int $userId): void
    {
        $key = ['vehicle_id' => $vehicleId, 'route_id' => $routeId, 'from_place_id' => $from, 'to_place_id' => $to];

        DB::transaction(function () use ($key, $vehicleId, $saccoId, $routeId, $from, $to, $amount, $userId): void {
            // A first price inserts; insertOrIgnore so two at once cannot 500 on
            // the unique index. Otherwise lock the row and log what it was.
            $inserted = BusFare::query()->insertOrIgnore([$key + ['amount' => $amount, 'set_by' => $userId, 'created_at' => now(), 'updated_at' => now()]]);
            $old = null;
            if ($inserted === 0) {
                $row = BusFare::query()->where($key)->lockForUpdate()->firstOrFail();
                $old = (float) $row->amount;
                $row->forceFill(['amount' => $amount, 'set_by' => $userId])->save();
            }

            self::log($vehicleId, $saccoId, $routeId, $from, $to, $old, $amount, $userId);
        });
    }

    /**
     * Back to the SACCO's fare: one leg, or every crew price on the route.
     *
     * @return int how many legs were reset
     */
    public static function reset(int $vehicleId, ?int $saccoId, int $routeId, ?int $from, ?int $to, ?int $userId): int
    {
        return DB::transaction(function () use ($vehicleId, $saccoId, $routeId, $from, $to, $userId): int {
            $rows = BusFare::query()
                ->where('vehicle_id', $vehicleId)
                ->where('route_id', $routeId)
                ->when($from !== null, fn ($q) => $q->where('from_place_id', $from)->where('to_place_id', $to))
                ->lockForUpdate()
                ->get();

            $count = 0;
            foreach ($rows as $row) {
                // Only what this call actually removed is logged.
                if (BusFare::query()->whereKey($row->id)->delete() === 1) {
                    self::log($vehicleId, $saccoId, $routeId, (int) $row->from_place_id, (int) $row->to_place_id, (float) $row->amount, null, $userId);
                    $count++;
                }
            }

            return $count;
        });
    }

    private static function log(int $vehicleId, ?int $saccoId, int $routeId, int $from, int $to, ?float $old, ?float $new, ?int $userId): void
    {
        BusFareChange::create([
            'vehicle_id' => $vehicleId, 'sacco_id' => $saccoId, 'route_id' => $routeId,
            'from_place_id' => $from, 'to_place_id' => $to,
            'old_amount' => $old, 'new_amount' => $new, 'user_id' => $userId,
        ]);
    }
}
