<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Support\StaffCapability;

final class AccessTokenLifetime
{
    public const MOBILE_MINUTES = 10080;

    public const DEFAULT_SHORT_MINUTES = 1440;

    /** Only newly issued eligible tokens may opt into the longer lifetime. */
    public const MOBILE_POLICY = 'mobile_7d_v1';

    public static function shortMinutes(): int
    {
        $minutes = config('sanctum.short_expiration');
        if (! is_scalar($minutes) || (is_float($minutes) && ! is_finite($minutes))) {
            return self::DEFAULT_SHORT_MINUTES;
        }

        // Preserve the former (int) env conversion, including numeric prefixes:
        // a value such as "60.5" already limited legacy tokens to 60 minutes.
        $minutes = (int) $minutes;
        if ($minutes < 0) {
            // Negative configuration previously refused every token. Zero tells
            // the validity policy to keep staff/legacy access fail-closed.
            return 0;
        }

        return $minutes > 0 ? min($minutes, self::DEFAULT_SHORT_MINUTES) : self::DEFAULT_SHORT_MINUTES;
    }

    public static function requiresShortLifetime(User $user): bool
    {
        // The bare registration role is not privilege. Other roles retain their
        // existing short lifetime, including mobile staff and legacy crew roles.
        return StaffCapability::hasBeyondPassengerRole($user);
    }
}
