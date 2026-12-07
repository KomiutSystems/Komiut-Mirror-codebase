<?php

declare(strict_types=1);

namespace App\Support\Http;

/** Callback URLs carrying a secret (/c2b/{secret}/...): masked before a path is logged or shown. */
final class SecretPath
{
    public static function redact(string $path): string
    {
        return (string) preg_replace('#(^|/)c2b/[^/?]+(?=/)#', '$1c2b/***', $path);
    }
}
