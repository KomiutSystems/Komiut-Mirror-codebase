<?php

declare(strict_types=1);

namespace App\Support;

/** Kenyan mobile numbers in the 2547XXXXXXXX / 2541XXXXXXXX gateway form. */
final class Msisdn
{
    /**
     * 0712345678, 254712345678, +254712345678, 712345678 -> 254712345678.
     * Anything else is null: an SMS to a wrong handset is worse than none.
     */
    public static function normalise(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '254')) {
            $msisdn = $digits;
        } elseif (str_starts_with($digits, '0')) {
            $msisdn = '254'.ltrim($digits, '0');
        } elseif (strlen($digits) === 9) {
            $msisdn = '254'.$digits;
        } else {
            return null;
        }

        return preg_match('/^254[17]\d{8}$/', $msisdn) === 1 ? $msisdn : null;
    }

    /** 254712345678 -> 0712345678. */
    public static function local(string $msisdn): string
    {
        $n = self::normalise($msisdn) ?? $msisdn;

        return str_starts_with($n, '254') ? '0'.substr($n, 3) : $n;
    }

    /** 254712345678 -> 2547****678, for logs. */
    public static function mask(string $msisdn): string
    {
        return strlen($msisdn) > 7 ? substr($msisdn, 0, 4).'****'.substr($msisdn, -3) : '****';
    }

    /**
     * Every stored shape of this number (users.phone holds all of them).
     *
     * @return list<string>
     */
    public static function storedForms(string $msisdn): array
    {
        $n = self::normalise($msisdn);
        if ($n === null) {
            return [];
        }

        return [$n, '+'.$n, '0'.substr($n, 3), substr($n, 3)];
    }
}
