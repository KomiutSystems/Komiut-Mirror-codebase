<?php

declare(strict_types=1);

namespace App\Services\Routing;

final readonly class Point
{
    public function __construct(public float $lat, public float $lng) {}
}
