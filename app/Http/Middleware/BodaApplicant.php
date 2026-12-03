<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Boda\Onboarding\ApplicantTokens;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * boda.applicant: a `bap_` bearer token resolves to a boda application, put on
 * the request as attribute `boda_application`. Authenticates no User and never
 * touches the Sanctum guard.
 */
class BodaApplicant
{
    public const ATTRIBUTE = 'boda_application';

    public function __construct(private readonly ApplicantTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $application = $this->tokens->resolve($request->bearerToken());

        // A token is only good on its own brand's API.
        if ($application === null || (Context::has('brand') && (string) $application->brand !== (string) Context::get('brand'))) {
            return response()->json([
                'error' => 'Your session has expired. Verify your phone again.',
                'reason' => 'applicant_token_invalid',
            ], 401);
        }

        $request->attributes->set(self::ATTRIBUTE, $application);

        return $next($request);
    }
}
