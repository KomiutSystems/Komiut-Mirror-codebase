<?php

declare(strict_types=1);

namespace App\Support\Http;

use App\Http\Middleware\CallbackSourceAllowlist;
use App\Services\Super\Money\PaymentReconciliationAlerter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * A payment callback's own body, never its query string.
 *
 * all()/input() fill a key missing from the body from the query, and Safaricom
 * posts any Daraja tenant's callback (STK, balance, status) to the URL that
 * tenant chose, query string kept, from the same addresses a real confirmation
 * comes from. So a receiver reads the body only and refuses any query string.
 */
final class CallbackBody
{
    /**
     * The JSON body for a JSON post, the form body otherwise: what all() reads, minus the query.
     *
     * @return array<string, mixed>
     */
    public static function fields(Request $request): array
    {
        if ($request->isJson()) {
            return (array) $request->json()->all();
        }

        // On a GET Laravel's request bag is the query.
        return in_array($request->getRealMethod(), ['GET', 'HEAD'], true) ? [] : (array) $request->request->all();
    }

    public static function hasQuery(Request $request): bool
    {
        return $request->getQueryString() !== null || $request->query->count() > 0;
    }

    /**
     * Does the body itself carry every one of these, scalar and non-blank?
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $keys
     */
    public static function carries(array $fields, array $keys): bool
    {
        foreach ($keys as $key) {
            if (! is_scalar($fields[$key] ?? null) || trim((string) $fields[$key]) === '') {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $fields */
    public static function transId(array $fields): ?string
    {
        $id = $fields['TransID'] ?? null;

        return is_scalar($id) ? mb_substr(trim((string) $id), 0, 32) : null;
    }

    /**
     * TransID, amount and shortcode, scalar and short: what a refusal may log. Never the payer.
     *
     * @param  array<string, mixed>  $fields
     * @return array{trans_id: ?string, amount: ?string, short_code: ?string}
     */
    public static function ids(array $fields): array
    {
        $short = fn (string $k): ?string => is_scalar($fields[$k] ?? null) ? mb_substr(trim((string) $fields[$k]), 0, 32) : null;

        return ['trans_id' => self::transId($fields), 'amount' => $short('TransAmount'), 'short_code' => $short('BusinessShortCode')];
    }

    /**
     * Username/Password masked at any depth, as CallbackSourceAllowlist masks a kept body.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function masked(array $fields): array
    {
        array_walk_recursive($fields, function (&$value, $key): void {
            if (is_string($key) && preg_match('/^(?:'.CallbackSourceAllowlist::CREDENTIALS.')$/i', $key)) {
                $value = '***';
            }
        });

        return $fields;
    }

    /**
     * A refused post whose body carries its own TransID may be real money: the console is told
     * (TransID and amount only), so support can check the statement and record it.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function alertRefused(array $fields): void
    {
        $transId = self::transId($fields);
        if ($transId === null || $transId === '') {
            return;
        }
        $amount = $fields['TransAmount'] ?? null;

        app(PaymentReconciliationAlerter::class)->recordRefused(
            Context::has('brand') ? (string) Context::get('brand') : null,
            $transId,
            is_numeric($amount) ? (float) $amount : 0.0,
        );
    }
}
