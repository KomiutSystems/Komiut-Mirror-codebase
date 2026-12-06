<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/** Additional expiry restrictions only; Sanctum's other refusals always take precedence. */
final class AccessTokenValidity
{
    public static function allows(PersonalAccessToken $token): bool
    {
        $createdAt = $token->created_at;
        $now = now();
        if ($createdAt === null || ($token->expires_at !== null && $token->expires_at->lt($now))) {
            return false;
        }

        $shortMinutes = AccessTokenLifetime::shortMinutes();
        $withinShortLifetime = $shortMinutes > 0 && $createdAt->gt($now->copy()->subMinutes($shortMinutes));
        if ($token->expiry_policy !== AccessTokenLifetime::MOBILE_POLICY) {
            // Old explicit seven-day expiries were also capped at 24 hours. Do not revive them.
            return $withinShortLifetime;
        }
        if ($token->expires_at === null || ! $createdAt->gt($now->copy()->subMinutes(AccessTokenLifetime::MOBILE_MINUTES))) {
            return false;
        }
        if ($withinShortLifetime) {
            return true;
        }

        // A new staff grant must not inherit an older mobile token's longer lifetime.
        $user = $token->tokenable;

        return $user instanceof User && ! AccessTokenLifetime::requiresShortLifetime($user);
    }
}
