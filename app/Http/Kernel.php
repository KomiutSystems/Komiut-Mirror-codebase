<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // First, so it is the last to see the response: the body it measures
        // is final. Lets nginx's gzip_min_length tell small from big.
        \App\Http\Middleware\SetContentLength::class,
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        // A minimal 'web' group exists again so routes/web.php can serve a plain
        // landing response. The clients (Next.js dashboard, mobile apps) remain
        // token-authenticated and use the 'api' group below.
        //
        // EncryptCookies and VerifyCsrfToken are NOT optional here. Without them
        // this group starts a session and sets cookies with no encryption and no
        // CSRF protection. That is harmless for a route returning a static
        // string, but the group is inherited by whatever gets added next — so
        // leaving them out sets a trap rather than saving four lines.
        // The framework classes directly, NOT App\Http\Middleware\{EncryptCookies,
        // VerifyCsrfToken} — those app-level subclasses were deleted along with the
        // Blade dashboard, so naming them here would throw "class not found" the
        // first time a web route was hit.
        'web' => [
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
        'api' => [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class . ':api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\TouchLastActive::class,
            // Crew phones send Accept-Language: sw; error sentences follow.
            \App\Http\Middleware\SetLocaleFromHeader::class,
            // A number-plate (crew) session reaches only the crew app's routes.
            \App\Http\Middleware\CrewSessionLimits::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used instead of class names to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        // ...
        'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
        'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
        'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        //...
        'user_status_api'=>\App\Http\Middleware\CheckAPIUserStatus::class,
        'partner.bank'=>\App\Http\Middleware\BankPartnerAuth::class,
        'brand'=>\App\Http\Middleware\ResolveBrand::class,
        'brand.route'=>\App\Http\Middleware\ResolveBrandFromRoute::class,
        'super'=>\App\Http\Middleware\EnsureSuperAdmin::class,
        // A POST the client may retry: same Idempotency-Key, same response, one write.
        'idempotent'=>\App\Http\Middleware\IdempotentRequest::class,
        // Boda applicant (no account): `bap_` bearer -> request attribute boda_application.
        'boda.applicant'=>\App\Http\Middleware\BodaApplicant::class,
        // A payment notification: only its sender's addresses may post (refusals are kept for replay).
        'callback.source'=>\App\Http\Middleware\CallbackSourceAllowlist::class,
        'bank.source'=>\App\Http\Middleware\CallbackSourceAllowlist::class,
    ];
}
