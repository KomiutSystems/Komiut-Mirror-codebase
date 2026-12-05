<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideClass;
use App\Models\Boda\BodaTariff;
use App\Models\Boda\BodaTariffChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Platform pricing per brand and class; config/boda.php when no row exists. */
final class Tariffs
{
    public const FIELDS = [
        'base_fare', 'per_km', 'per_minute', 'minimum_fare',
        'commission_percent', 'commission_daily_cap', 'search_radius_km', 'offer_seconds',
    ];

    /**
     * @return array{base_fare: float, per_km: float, per_minute: float, minimum_fare: float, commission_percent: float, commission_daily_cap: float, search_radius_km: float, offer_seconds: int}
     */
    public function for(string $brand, RideClass $class = RideClass::Boda): array
    {
        $row = BodaTariff::where('brand', $brand)->where('class', $class->value)->first();

        return $this->shape($row !== null ? $row->only(self::FIELDS) : (array) config('boda.tariff', []));
    }

    /** Whether the brand has its own row (false = config defaults). */
    public function isCustom(string $brand, RideClass $class = RideClass::Boda): bool
    {
        return BodaTariff::where('brand', $brand)->where('class', $class->value)->exists();
    }

    /**
     * Upsert the brand's tariff and log before/after. Unknown keys are ignored.
     *
     * @param  array<string, mixed>  $values
     * @return array{base_fare: float, per_km: float, per_minute: float, minimum_fare: float, commission_percent: float, commission_daily_cap: float, search_radius_km: float, offer_seconds: int}
     */
    public function update(string $brand, RideClass $class, array $values, ?User $by = null): array
    {
        return DB::transaction(function () use ($brand, $class, $values, $by): array {
            // A row-lock cannot hold a row that does not exist yet: two first writes would both insert.
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [(int) crc32("boda-tariff:{$brand}:{$class->value}")]);
            }

            $row = BodaTariff::where('brand', $brand)->where('class', $class->value)->lockForUpdate()->first();
            $before = $row !== null ? $this->shape($row->only(self::FIELDS)) : null;
            $after = $this->shape(array_merge($before ?? $this->for($brand, $class), array_intersect_key($values, array_flip(self::FIELDS))));

            if ($row === null) {
                $row = BodaTariff::create(['brand' => $brand, 'class' => $class->value] + $after + ['updated_by' => $by?->id]);
            } else {
                $row->fill($after + ['updated_by' => $by?->id])->save();
            }

            BodaTariffChange::create([
                'tariff_id' => $row->id,
                'brand' => $brand,
                'class' => $class->value,
                'before' => $before,
                'after' => $after,
                'user_id' => $by?->id,
            ]);

            return $after;
        });
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array{base_fare: float, per_km: float, per_minute: float, minimum_fare: float, commission_percent: float, commission_daily_cap: float, search_radius_km: float, offer_seconds: int}
     */
    private function shape(array $v): array
    {
        $d = (array) config('boda.tariff', []);

        return [
            'base_fare' => (float) ($v['base_fare'] ?? $d['base_fare'] ?? 50),
            'per_km' => (float) ($v['per_km'] ?? $d['per_km'] ?? 30),
            'per_minute' => (float) ($v['per_minute'] ?? $d['per_minute'] ?? 3),
            'minimum_fare' => (float) ($v['minimum_fare'] ?? $d['minimum_fare'] ?? 100),
            'commission_percent' => (float) ($v['commission_percent'] ?? $d['commission_percent'] ?? 15),
            'commission_daily_cap' => (float) ($v['commission_daily_cap'] ?? $d['commission_daily_cap'] ?? 200),
            'search_radius_km' => (float) ($v['search_radius_km'] ?? $d['search_radius_km'] ?? 5),
            'offer_seconds' => (int) ($v['offer_seconds'] ?? $d['offer_seconds'] ?? 20),
        ];
    }
}
