<?php

declare(strict_types=1);

namespace App\Services\Notifications;

final readonly class FcmSendResult
{
    public function __construct(public string $status, public ?int $retryAfterSeconds = null) {}
}
