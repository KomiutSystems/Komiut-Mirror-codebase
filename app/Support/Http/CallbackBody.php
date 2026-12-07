<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\Request;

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
}
