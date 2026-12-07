<?php

declare(strict_types=1);

namespace App\Support\Http;

/**
 * Callback URLs carrying a secret (/c2b/{secret}/...) or an STK callback's nonce
 * (.../payments|top-ups/{nonce}/callback): masked before a path is logged or shown.
 */
final class SecretPath
{
    public static function redact(string $path): string
    {
        $path = (string) preg_replace('#(^|/)c2b/[^/?]+(?=/)#', '$1c2b/***', $path);

        return (string) preg_replace('#(^|/)(payments|top-ups)/[^/?]+(?=/callback(?:[/?]|$))#', '$1$2/***', $path);
    }
}
