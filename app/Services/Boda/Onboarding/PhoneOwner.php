<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Models\User;

/**
 * SessionEligibility::lookup. Three cases for approval:
 * user + eligible = link only if phoneProven, else refuse (phone_unverified_account);
 * !eligible = refuse (phone_not_eligible); no user + eligible = create a passenger.
 */
final class PhoneOwner
{
    public function __construct(
        public readonly ?User $user,
        public readonly bool $eligible,
        public readonly ?string $reason = null,
    ) {}

    public function exists(): bool
    {
        return $this->user !== null;
    }
}
