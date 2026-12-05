<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class DeliveryCondition
{
    public function __construct(
        public string $kind,
        public string $brand,
        public int $rideId,
        public int $riderId,
        public ?int $offerId,
        public CarbonImmutable $expiresAt,
    ) {
        if (! in_array($kind, ['offer', 'cancelled', 'withdrawn'], true)
            || trim($brand) === '' || $rideId < 1 || $riderId < 1
            || ($offerId !== null && $offerId < 1)
            || (in_array($kind, ['offer', 'withdrawn'], true) && $offerId === null)) {
            throw new InvalidArgumentException('Invalid push delivery condition.');
        }
    }
}
