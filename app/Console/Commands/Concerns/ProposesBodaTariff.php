<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Enums\Boda\RideClass;
use App\Models\Boda\BodaTariff;
use App\Services\Boda\Tariffs;

/** Read-only: an owner must review the scoped row before applying any tariff. */
trait ProposesBodaTariff
{
    /** @param array<string, mixed> $change */
    private function propose(Tariffs $tariffs, array $change, string $activation): int
    {
        $brand = (string) $this->option('brand');
        $class = RideClass::tryFrom((string) $this->option('class'));
        if ($brand === '' || ! array_key_exists($brand, (array) config('brands')) || $class === null) {
            $this->error('Specify one configured --brand and a supported --class. No data was changed.');

            return self::INVALID;
        }
        $row = BodaTariff::where('brand', $brand)->where('class', $class->value)->first();
        $before = $row?->only(Tariffs::FIELDS) ?? $tariffs->for($brand, $class);
        $snapshot = [
            'brand' => $brand, 'class' => $class->value,
            'row_id' => $row?->id, 'updated_at' => $row?->updated_at?->toIso8601String(),
            'source' => $row === null ? 'config_defaults' : 'brand_override',
            'before' => $before,
        ];
        $this->line(json_encode([
            'applied' => false,
            'requires_owner_review' => true,
            'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
            'scope' => $snapshot,
            'proposed' => array_replace($before, $change),
            'activation' => $activation,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
