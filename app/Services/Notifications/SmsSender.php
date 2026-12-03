<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Jobs\SendSMSJob;
use App\Support\Msisdn;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one way a notification reaches a phone. Mirrors FcmSender: normalise,
 * hand off, never throw.
 *
 * Why this exists at all: SMS is the ONLY channel that actually reaches this
 * user base. Push has 6 device tokens registered across 4 users out of 6,808 —
 * 99.94% of accounts cannot receive a push, so any "we notified them" that only
 * went to FCM notified nobody. Every SMS in the codebase today is a bare
 * `dispatch(new SendSMSJob(...))` written out by hand at the call site
 * (AuthController:255, BookingsAPIController:166), which is why no notification
 * class can declare SMS as a channel. This is the seam that lets it.
 *
 * Delegates to SendSMSJob rather than calling SendSMSController inline so SMS
 * keeps the queue's retry/backoff and one dead gateway call cannot stall the
 * notification job mid-way through its other channels.
 */
class SmsSender
{
    public function send(?string $phone, string $message): bool
    {
        $msisdn = $this->normalise($phone);

        if ($msisdn === null) {
            // Not an error worth raising: plenty of rows carry junk or empty
            // phones. Log and move on rather than poisoning the queued job.
            Log::warning('sms: unusable recipient number, skipping', ['phone' => $phone]);

            return false;
        }

        if (trim($message) === '') {
            return false;
        }

        try {
            SendSMSJob::dispatch($msisdn, $message);

            return true;
        } catch (Throwable $e) {
            Log::warning('sms: could not enqueue', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** See App\Support\Msisdn: the rules live there now. */
    private function normalise(?string $phone): ?string
    {
        return Msisdn::normalise($phone);
    }
}
