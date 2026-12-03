<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Http\Controllers\APIs\AuthController;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaApplication;
use App\Models\User;
use App\Services\Auth\TokenPair;
use App\Services\Boda\Onboarding\ApplicantTokens;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\ApplicationView;
use App\Services\Boda\Onboarding\PhoneVerification;
use App\Services\Boda\Onboarding\SessionEligibility;
use App\Support\Msisdn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * @group Boda — rider onboarding
 *
 * Phone OTP for rider applicants (no account needed) and for riders signing in.
 */
class OtpController extends Controller
{
    public function __construct(
        private readonly PhoneVerification $otp,
        private readonly Applications $applications,
        private readonly ApplicantTokens $tokens,
        private readonly SessionEligibility $eligibility,
    ) {}

    /**
     * Send a code
     *
     * The answer is the same whether or not the phone is known.
     *
     * @unauthenticated
     *
     * @bodyParam phone string required Kenyan mobile. Example: 0712345678
     *
     * @response 202 {"sent": true, "resend_after": 30, "expires_in": 300}
     * @response 429 {"error": "Too many requests. Try again shortly.", "reason": "too_many_requests"}
     * @response 503 {"error": "We could not send the code right now. Try again shortly.", "reason": "sms_unavailable"}
     */
    public function send(Request $request): JsonResponse
    {
        return $this->otp->send(
            (string) Context::get('brand'),
            self::str($request->input('phone')),
            $request->ip(),
            $request->header('X-Device-Id'),
        )->toResponse();
    }

    /**
     * Verify the code
     *
     * Returns an applicant token for the (brand, phone) application, created as a
     * draft on first verify. `session` is a passenger sign-in (the login response)
     * only for an approved application whose linked user may have one, else null.
     *
     * @unauthenticated
     *
     * @bodyParam phone string required Example: 0712345678
     * @bodyParam code string required The 6 digits from the SMS. Example: 123456
     *
     * @response 200 {"token": "bap_...", "token_expires_at": "2026-12-10T10:00:00+00:00", "application": {"id": "9f0c...", "status": "draft", "phone": "0712345678", "plate": null, "colour": null, "items": [{"key": "face", "state": "missing"}], "ready_to_ride": false}, "session": null}
     * @response 422 {"error": "Incorrect code.", "reason": "otp_invalid"}
     */
    public function verify(Request $request): JsonResponse
    {
        $brand = (string) Context::get('brand');
        $result = $this->otp->verify($brand, self::str($request->input('phone')), self::str($request->input('code')));
        if (! $result->ok) {
            return $result->toResponse();
        }

        $application = $this->applications->firstOrCreate($brand, (string) $result->phone);
        $this->applications->touch($application);
        $this->applications->refreshPhoneFlag($application);
        $minted = $this->tokens->mint($application);

        return response()->json([
            'token' => $minted['token'],
            'token_expires_at' => $minted['expires_at']->toIso8601String(),
            'application' => ApplicationView::forApplicant($application, ApplicationView::localeFrom($request)),
            'session' => $this->session($application),
        ]);
    }

    /** The passenger sign-in for an approved application's eligible user, else null. */
    private function session(BodaApplication $application): ?array
    {
        if ($application->status !== ApplicationStatus::Approved || $application->user_id === null) {
            return null;
        }
        $user = User::find($application->user_id);
        // The OTP proved this phone; a user who has since moved to another number gets no session from it.
        if ($user === null || Msisdn::normalise($user->phone) !== $application->phone || ! $this->eligibility->isEligible($user)) {
            return null;
        }

        return AuthController::loginPayload($user, TokenPair::issue($user, TokenPair::nameFor($user)));
    }

    private static function str(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
