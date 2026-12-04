<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Models\User;

final class SessionEligibilityResult
{
    public function __construct(
        public readonly ?User $user = null,
        public readonly ?string $sessionReason = null,
        public readonly ?string $reason = null,
    ) {}
}
