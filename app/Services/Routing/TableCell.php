<?php

declare(strict_types=1);

namespace App\Services\Routing;

final readonly class TableCell
{
    public function __construct(
        public float $distanceKm,
        public int $engineSeconds,
        public string $source,
        public ?int $snapM,
    ) {}
}
