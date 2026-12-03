<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Models\Boda\BodaRiderPresence;

/** A position write: the fix now held, the rider's open ride, and whether this fix was taken. */
final class PingResult
{
    public function __construct(
        public readonly bool $accepted,
        public readonly BodaRiderPresence $presence,
        public readonly ?int $rideId,
    ) {}
}
