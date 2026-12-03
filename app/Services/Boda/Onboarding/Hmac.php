<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

/** Keyed hashes: an 8-digit ID or a 6-digit code is brute-forceable as a plain hash. */
final class Hmac
{
    /** National ID lookup key: digits only, so "12 345 678" and "12345678" match. */
    public static function nationalId(string $id): string
    {
        return self::hash((string) preg_replace('/\D+/', '', $id));
    }

    /** OTP code bound to its phone (2547XXXXXXXX). */
    public static function otp(string $phone, string $code): string
    {
        return self::hash($phone.'|'.$code);
    }

    private static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
