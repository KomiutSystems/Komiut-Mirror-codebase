<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Models\Boda\BodaApplicantToken;
use App\Models\Boda\BodaApplication;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Bearer tokens for applicants (no account yet). Plaintext `bap_` + 48 chars,
 * shown once; only its sha256 is stored. Never a Sanctum token.
 */
class ApplicantTokens
{
    public const PREFIX = 'bap_';

    /** last_used_at is written at most this often. */
    private const TOUCH_SECONDS = 60;

    /**
     * A new token for the application; the oldest live ones beyond the cap are revoked.
     *
     * @return array{token: string, expires_at: CarbonInterface, model: BodaApplicantToken}
     */
    public function mint(BodaApplication $application): array
    {
        $plain = self::PREFIX.Str::random(48);
        $expires = now()->addDays((int) config('boda.onboarding.applicant_token_days', 7));

        $model = BodaApplicantToken::create([
            'application_id' => $application->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => $expires,
        ]);

        $keep = BodaApplicantToken::where('application_id', $application->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(max(1, (int) config('boda.onboarding.max_tokens_per_application', 5)))
            ->pluck('id');

        BodaApplicantToken::where('application_id', $application->id)
            ->whereNull('revoked_at')
            ->whereNotIn('id', $keep)
            ->update(['revoked_at' => now()]);

        return ['token' => $plain, 'expires_at' => $expires, 'model' => $model];
    }

    /** The token's live row (unexpired, not revoked), or null. Touches last_used_at. */
    public function find(?string $plain): ?BodaApplicantToken
    {
        if ($plain === null || ! str_starts_with($plain, self::PREFIX) || strlen($plain) > 200) {
            return null;
        }

        $token = BodaApplicantToken::where('token_hash', hash('sha256', $plain))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
        if ($token === null) {
            return null;
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subSeconds(self::TOUCH_SECONDS))) {
            BodaApplicantToken::whereKey($token->id)->update(['last_used_at' => now()]);
        }

        return $token;
    }

    /** The application behind a live token, or null. */
    public function resolve(?string $plain): ?BodaApplication
    {
        $token = $this->find($plain);

        return $token !== null ? BodaApplication::find($token->application_id) : null;
    }

    public function revoke(string $plain): bool
    {
        return BodaApplicantToken::where('token_hash', hash('sha256', $plain))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]) === 1;
    }

    /** Every live token of the application (e.g. on reject or account deletion). */
    public function revokeAll(BodaApplication $application): int
    {
        return BodaApplicantToken::where('application_id', $application->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}
