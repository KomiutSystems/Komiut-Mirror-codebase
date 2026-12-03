<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Brands\BrandRegistry;
use App\Models\Boda\BodaOtpChallenge;
use App\Services\Sms\BlessedTexts;
use App\Support\Msisdn;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Phone OTP for boda applicants and riders. Every limit is counted on
 * boda_otp_challenges (DB, so it holds across instances). Only the code's HMAC
 * is stored; the code is never logged. The answer to send() never depends on
 * whether the phone is known anywhere.
 */
class PhoneVerification
{
    public const GLOBAL_LOCK = 'boda-otp:global';

    public function __construct(private readonly BlessedTexts $sms) {}

    /**
     * Send a code. 202 {sent, resend_after, expires_in}; 400 {errors:{phone}};
     * 429 too_many_requests + Retry-After; 503 sms_unavailable.
     */
    public function send(string $brand, ?string $phone, ?string $ip = null, ?string $deviceId = null): OnboardingResult
    {
        $msisdn = Msisdn::normalise($phone);
        if ($msisdn === null) {
            return OnboardingResult::invalid('phone', 'Enter a valid Kenyan mobile number, for example 0712345678.');
        }
        $ip = $ip !== null && $ip !== '' ? substr($ip, 0, 45) : null;
        $deviceId = $deviceId !== null && trim($deviceId) !== '' ? substr(trim($deviceId), 0, 100) : null;

        $cfg = (array) config('boda.onboarding');
        $ttl = (int) $cfg['otp_ttl_seconds'];
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now();

        /** @var OnboardingResult|BodaOtpChallenge $made */
        $made = DB::transaction(function () use ($brand, $msisdn, $ip, $deviceId, $code, $now, $ttl): OnboardingResult|BodaOtpChallenge {
            // The IP, device and global windows are shared across phones: one sender at a
            // time (global first, then the phone; always that order), so a burst can't all pass.
            self::lock(self::GLOBAL_LOCK);
            self::lock(self::phoneLock($msisdn));

            $refusal = $this->sendLimit($msisdn, $ip, $deviceId, $now);
            if ($refusal !== null) {
                return $refusal;
            }

            BodaOtpChallenge::where('brand', $brand)->where('phone', $msisdn)->whereNull('consumed_at')->update(['consumed_at' => $now]);

            return BodaOtpChallenge::create([
                'brand' => $brand,
                'phone' => $msisdn,
                'code_hmac' => Hmac::otp($msisdn, $code),
                'expires_at' => $now->copy()->addSeconds($ttl),
                'attempts' => 0,
                'ip' => $ip,
                'device_id' => $deviceId,
            ]);
        });

        if ($made instanceof OnboardingResult) {
            return $made;
        }

        // Outside the transaction: the gateway can take seconds.
        try {
            $sent = $this->sms->send($msisdn, $this->message($brand, $code, $ttl));
        } catch (Throwable) {
            $sent = false;
        }

        if (! $sent) {
            BodaOtpChallenge::whereKey($made->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);

            return OnboardingResult::refused(503, 'We could not send the code right now. Try again shortly.', 'sms_unavailable');
        }

        return OnboardingResult::ok([
            'sent' => true,
            'resend_after' => (int) $cfg['resend_cooldown_seconds'],
            'expires_in' => $ttl,
        ], 202, $msisdn);
    }

    /**
     * Check a code. OTP step only: on success 200 {phone} with ->phone set to
     * the 2547XXXXXXXX form; the caller then creates the application and token.
     * 400 {errors}; 429 too_many_requests; 422 otp_expired | otp_invalid.
     */
    public function verify(string $brand, ?string $phone, ?string $code): OnboardingResult
    {
        $msisdn = Msisdn::normalise($phone);
        if ($msisdn === null) {
            return OnboardingResult::invalid('phone', 'Enter a valid Kenyan mobile number, for example 0712345678.');
        }
        $code = trim((string) $code);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return OnboardingResult::invalid('code', 'Enter the 6-digit code.');
        }

        $cfg = (array) config('boda.onboarding');
        $max = (int) $cfg['otp_max_attempts'];
        $now = now();

        return DB::transaction(function () use ($brand, $msisdn, $code, $max, $now, $cfg): OnboardingResult {
            // Counted under the phone's lock, so parallel verifies can't overshoot the day's cap.
            self::lock(self::phoneLock($msisdn));
            $refusal = $this->verifyLimit($msisdn, (int) $cfg['verifies_per_phone_day'], $now);
            if ($refusal !== null) {
                return $refusal;
            }

            $challenge = BodaOtpChallenge::where('brand', $brand)
                ->where('phone', $msisdn)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', $now)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($challenge === null) {
                return OnboardingResult::refused(422, 'That code has expired. Request a new one.', 'otp_expired');
            }
            if ($challenge->attempts >= $max) {
                return OnboardingResult::refused(422, 'Too many wrong tries. Request a new code.', 'otp_invalid');
            }

            if (! hash_equals((string) $challenge->code_hmac, Hmac::otp($msisdn, $code))) {
                DB::table('boda_otp_challenges')->where('id', $challenge->id)->update(['attempts' => DB::raw('attempts + 1')]);

                return OnboardingResult::refused(422, 'Incorrect code.', 'otp_invalid');
            }

            if (! $this->consume((int) $challenge->id)) {
                return OnboardingResult::refused(422, 'Incorrect code.', 'otp_invalid');
            }

            return OnboardingResult::ok(['phone' => $msisdn], 200, $msisdn);
        });
    }

    /** Transaction-scoped advisory lock (Postgres only). */
    private static function lock(string $key): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(?)', [crc32($key)]);
        }
    }

    public static function phoneLock(string $msisdn): string
    {
        return 'boda-otp:'.$msisdn;
    }

    /** Single use: true for exactly one caller per challenge. */
    public function consume(int $challengeId): bool
    {
        return DB::table('boda_otp_challenges')
            ->where('id', $challengeId)
            ->whereNull('consumed_at')
            ->where('attempts', '<', (int) config('boda.onboarding.otp_max_attempts'))
            ->update(['consumed_at' => now()]) === 1;
    }

    private function message(string $brand, string $code, int $ttl): string
    {
        $name = app(BrandRegistry::class)->get($brand)?->name ?? (string) config('app.name');
        $minutes = max(1, intdiv($ttl, 60));

        return "{$code} is your {$name} verification code. It expires in {$minutes} minutes. Do not share it.";
    }

    private function sendLimit(string $msisdn, ?string $ip, ?string $deviceId, CarbonInterface $now): ?OnboardingResult
    {
        $cfg = (array) config('boda.onboarding');

        $cooldown = (int) $cfg['resend_cooldown_seconds'];
        $last = BodaOtpChallenge::where('phone', $msisdn)->orderByDesc('created_at')->value('created_at');
        if ($last !== null) {
            $wait = Carbon::parse($last)->getTimestamp() + $cooldown - $now->getTimestamp();
            if ($wait > 0) {
                return OnboardingResult::tooMany($wait);
            }
        }

        $checks = [
            [fn () => BodaOtpChallenge::where('phone', $msisdn), (int) $cfg['sends_per_phone_15m'], 900],
            [fn () => BodaOtpChallenge::where('phone', $msisdn), (int) $cfg['sends_per_phone_day'], 86400],
            [fn () => BodaOtpChallenge::query(), (int) $cfg['sends_global_hour'], 3600],
        ];
        if ($ip !== null) {
            $checks[] = [fn () => BodaOtpChallenge::where('ip', $ip), (int) $cfg['sends_per_ip_hour'], 3600];
        }
        if ($deviceId !== null) {
            $checks[] = [fn () => BodaOtpChallenge::where('device_id', $deviceId), (int) $cfg['sends_per_device_hour'], 3600];
        }

        foreach ($checks as [$query, $limit, $window]) {
            $wait = $this->windowWait($query, $limit, $window, $now);
            if ($wait !== null) {
                return OnboardingResult::tooMany($wait);
            }
        }

        return null;
    }

    /**
     * Seconds until the window has room again, or null if it has room now.
     *
     * @param  callable(): Builder<BodaOtpChallenge>  $query
     */
    private function windowWait(callable $query, int $limit, int $window, CarbonInterface $now): ?int
    {
        $since = $now->copy()->subSeconds($window);
        if ($query()->where('created_at', '>', $since)->count() < $limit) {
            return null;
        }

        // When the limit-th newest leaves the window, there is room for one.
        $nth = $query()->where('created_at', '>', $since)->orderByDesc('created_at')->skip(max(0, $limit - 1))->value('created_at');

        return $nth === null ? 1 : Carbon::parse($nth)->getTimestamp() + $window - $now->getTimestamp();
    }

    /** Wrong codes in 24h, summed over the phone's challenges. */
    private function verifyLimit(string $msisdn, int $limit, CarbonInterface $now): ?OnboardingResult
    {
        $since = $now->copy()->subDay();
        $used = (int) BodaOtpChallenge::where('phone', $msisdn)->where('created_at', '>', $since)->sum('attempts');
        if ($used < $limit) {
            return null;
        }

        $first = BodaOtpChallenge::where('phone', $msisdn)->where('created_at', '>', $since)->where('attempts', '>', 0)->min('created_at');

        return OnboardingResult::tooMany($first === null ? 60 : Carbon::parse($first)->getTimestamp() + 86400 - $now->getTimestamp());
    }
}
