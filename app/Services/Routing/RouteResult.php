<?php

declare(strict_types=1);

namespace App\Services\Routing;

final readonly class RouteResult
{
    public function __construct(
        public float $distanceKm,
        public int $engineSeconds,
        public string $source,
        public float $haversineKm,
        public ?int $snapM = null,
        public ?string $polyline = null,
    ) {}

    public function displaySeconds(): int
    {
        return max(60, (int) ceil($this->distanceKm / (float) config('boda.avg_kmh', 22) * 3600));
    }
}
