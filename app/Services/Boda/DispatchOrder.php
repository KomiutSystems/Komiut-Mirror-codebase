<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Who is offered a ride first (config boda.dispatch). Still one rider at a time.
 *
 * Riders within tie_minutes of the nearest rider's minutes count as equally close.
 * Among them riders with fewer than new_rider_rides completed rides go first, then
 * the longest waiting: since the later of their last completed ride and coming
 * online. Riders outside the band follow, nearest first. A rider whose last
 * missed_offers offers since coming online all ran out is skipped, and the sweep
 * takes them offline. Accepts and declines break the streak; withdrawals don't count.
 */
final class DispatchOrder
{
    /** Straight-line km as riding minutes, the way the fare quote converts them. */
    public static function minutes(float $km): float
    {
        return $km * (float) config('boda.road_factor', 1.35) / (float) config('boda.avg_kmh', 22) * 60;
    }

    /** Nearest riders to fetch per offer. */
    public static function poolSize(): int
    {
        return max((int) config('boda.max_candidates', 5), (int) config('boda.dispatch.pool', 30));
    }

    /**
     * @param  list<array{rider_id: int, distance_km: float}>  $pool
     * @return list<array{rider_id: int, distance_km: float}>
     */
    public function rank(array $pool): array
    {
        $tie = (float) config('boda.dispatch.tie_minutes', 2);
        $missed = (int) config('boda.dispatch.missed_offers', 3);
        $newRides = (int) config('boda.dispatch.new_rider_rides', 10);
        usort($pool, fn (array $a, array $b): int => $a['distance_km'] <=> $b['distance_km'] ?: $a['rider_id'] <=> $b['rider_id']);
        if ($pool === [] || ($tie <= 0 && $missed <= 0)) {
            return $pool;
        }

        $facts = $this->facts(array_column($pool, 'rider_id'), $tie > 0 ? $newRides : 0, $missed);
        $pool = array_values(array_filter($pool, fn (array $c): bool => ! ($facts[$c['rider_id']]['streak'] ?? false)));
        if ($pool === [] || $tie <= 0) {
            return $pool;
        }

        $edge = self::minutes($pool[0]['distance_km']) + $tie;
        $band = $rest = [];
        foreach ($pool as $c) {
            if (self::minutes($c['distance_km']) <= $edge + 1e-9) {
                $band[] = $c;
            } else {
                $rest[] = $c;
            }
        }

        usort($band, function (array $a, array $b) use ($facts, $newRides): int {
            $fa = $facts[$a['rider_id']] ?? ['rides' => PHP_INT_MAX, 'waiting' => null];
            $fb = $facts[$b['rider_id']] ?? ['rides' => PHP_INT_MAX, 'waiting' => null];

            return (int) ($fb['rides'] < $newRides) <=> (int) ($fa['rides'] < $newRides)
                // Unknown wait sorts last.
                ?: ($fa['waiting'] ?? PHP_FLOAT_MAX) <=> ($fb['waiting'] ?? PHP_FLOAT_MAX)
                ?: $a['distance_km'] <=> $b['distance_km']
                ?: $a['rider_id'] <=> $b['rider_id'];
        });

        return array_merge($band, $rest);
    }

    /** Online riders whose last missed_offers offers since coming online all ran out. */
    public function streakedOnline(): array
    {
        $missed = (int) config('boda.dispatch.missed_offers', 3);
        if ($missed <= 0) {
            return [];
        }

        return array_map('intval', DB::table('boda_rider_presence as p')
            ->where('p.online', true)
            ->whereNotNull('p.online_since')
            ->whereRaw('('.self::missedSql().') >= ?', [$missed, $missed])
            ->orderBy('p.rider_id')
            ->limit(500)
            ->pluck('p.rider_id')
            ->all());
    }

    /** One rider, re-read: still online and still on a streak. */
    public function streaked(int $riderId): bool
    {
        $missed = (int) config('boda.dispatch.missed_offers', 3);

        return $missed > 0 && DB::table('boda_rider_presence as p')
            ->where('p.rider_id', $riderId)
            ->where('p.online', true)
            ->whereNotNull('p.online_since')
            ->whereRaw('('.self::missedSql().') >= ?', [$missed, $missed])
            ->exists();
    }

    /**
     * One query for the pool: completed rides (counted up to $newRides), when each
     * started waiting, and whether each is on a missed-offer streak.
     *
     * @param  list<int>  $ids
     * @return array<int, array{rides: int, waiting: ?float, streak: bool}>
     */
    private function facts(array $ids, int $newRides, int $missed): array
    {
        $completed = RideStatus::Completed->value;
        $rows = DB::table('boda_riders as r')
            ->leftJoin('boda_rider_presence as p', 'p.rider_id', '=', 'r.id')
            ->whereIn('r.id', $ids)
            ->selectRaw('r.id')
            ->selectRaw('(SELECT count(*) FROM (SELECT 1 FROM boda_rides b WHERE b.rider_id = r.id AND b.status = ? LIMIT ?) d) AS rides', [$completed, max(0, $newRides)])
            ->selectRaw('GREATEST(p.online_since, (SELECT max(b.completed_at) FROM boda_rides b WHERE b.rider_id = r.id AND b.status = ?)) AS waiting', [$completed])
            ->when($missed > 0,
                fn ($q) => $q->selectRaw('('.self::missedSql().') AS missed', [$missed]),
                fn ($q) => $q->selectRaw('0 AS missed'))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->id] = [
                'rides' => (int) $row->rides,
                'waiting' => $row->waiting !== null ? (float) Carbon::parse((string) $row->waiting)->format('U.u') : null,
                'streak' => $missed > 0 && (int) $row->missed >= $missed,
            ];
        }

        return $out;
    }

    /**
     * Expired among the rider's last N answered offers since coming online (N is the one binding).
     * boda_ride_offers_rider_answered bounds the scan at online_since, however long the history.
     */
    private static function missedSql(): string
    {
        $expired = OfferStatus::Expired->value;
        $answered = implode(',', array_map(fn (string $s): string => "'".$s."'", [OfferStatus::Accepted->value, OfferStatus::Declined->value, $expired]));

        return "SELECT COALESCE(SUM(CASE WHEN s.status = '{$expired}' THEN 1 ELSE 0 END), 0) FROM ("
            ."SELECT o.status FROM boda_ride_offers o WHERE o.rider_id = p.rider_id AND o.status IN ({$answered}) "
            .'AND o.offered_at >= p.online_since ORDER BY o.offered_at DESC, o.id DESC LIMIT ?) s';
    }
}
