<?php

declare(strict_types=1);

namespace App\Services\Routing;

final class RoutingUnavailable extends \RuntimeException
{
    public function __construct(
        public readonly bool $infrastructure,
        string $message = 'Routing unavailable.',
        ?\Throwable $previous = null,
        public readonly string $outcome = 'no_route',
    ) {
        parent::__construct($message, 0, $previous);
    }
}
