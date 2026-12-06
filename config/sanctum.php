<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
        '%s%s',
        'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
        Sanctum::currentApplicationUrlWithPort()
    ))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. If this value is null, personal access tokens do
    | not expire. This won't tweak the lifetime of first-party sessions.
    |
    */

    /*
     * Finite outer ceiling for authentication AND sanctum:prune-expired.
     * Newly marked app tokens can last seven days. AccessTokenValidity adds
     * the shorter age bound for staff and every unmarked/legacy token, so
     * raising this ceiling cannot revive an old token expired after 24h.
     * A 24h outer ceiling would also prune valid app tokens after two days.
     *
     * First-party session cookies are unaffected — those are governed by
     * config/session.php.
     */
    'expiration' => 10080,

    /*
     * Preserve SANCTUM_EXPIRATION as the staff/legacy age limit. The shared
     * policy preserves the previous scalar integer conversion, capped at 24h.
     * A zero/missing value now uses 24h instead of being unbounded; a negative
     * value refuses staff/legacy tokens until corrected. Staff also receive
     * explicit expires_at.
     * Rebuild the config cache with the matching lifetime callback deployed.
     */
    'short_expiration' => env('SANCTUM_EXPIRATION', 1440),

    /*
     * Sanctum stamps personal_access_tokens.last_used_at during authentication.
     * Kept ON -- it is the only per-token activity trail -- but App\Models\
     * PersonalAccessToken (registered in AppServiceProvider) writes it at most
     * every 5 minutes instead of on every request: that UPDATE was a
     * synchronous write and WAL flush (~3ms) before each controller, 1% of the
     * database's load.
     */
    'last_used_at' => (bool) env('SANCTUM_LAST_USED_AT', true),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => PreventRequestForgery::class,
    ],
];
