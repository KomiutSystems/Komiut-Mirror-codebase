<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\UserType;
use App\Models\User;

/**
 * Does this account carry staff capability?
 *
 * POSITIVE evidence only: an admin/superadmin type, or a role, or a direct
 * permission. A missing `type` is not read as privilege. Three signals because
 * they fail in different directions: a SACCO admin whose type was never
 * updated is still a SACCO admin.
 */
final class StaffCapability
{
    /** Registration gives every app passenger this role; it carries no staff power on its own. */
    public const PASSENGER_ROLE = 'User';

    public static function has(User $user): bool
    {
        return in_array($user->type, [UserType::Admin, UserType::Superadmin], true)
            || $user->roles()->exists()
            || $user->permissions()->exists();
    }

    /**
     * has(), except the bare passenger role (no permissions on it) does not count.
     * For boda session eligibility: app-registered passengers all hold that role.
     */
    public static function hasBeyondPassengerRole(User $user): bool
    {
        return in_array($user->type, [UserType::Admin, UserType::Superadmin], true)
            || $user->permissions()->exists()
            || $user->roles()
                ->where(fn ($q) => $q->where('name', '!=', self::PASSENGER_ROLE)
                    ->orWhereHas('permissions'))
                ->exists();
    }
}
