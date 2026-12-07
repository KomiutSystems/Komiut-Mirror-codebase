<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Payments;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CallbackSourceAllowlist;
use App\Models\MpesaLog;
use App\Services\Boda\CommissionPayments;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Safaricom's C2B confirmation for a boda brand's own shortcode: a rider paying
 * Komiut's fee by Paybill (account BR<rider id>), or a prompt's (KP<payment id>).
 *
 * Same locks as the wallet float's confirmation: the secret in the registered
 * URL authenticates (unset: nothing settles), callback.source:safaricom checks
 * the sender's address (a refused post is kept for replay), and the body's
 * shortcode must be the brand's. A post on a URL no secret matches is kept only
 * while that address check is on. Only the JSON body is read, and it must carry
 * the confirmation's own fields: a query string is refused outright.
 * The raw body goes to mpesa_logs first, so a run that failed can be replayed
 * (boda:ingest-paybill); the app log gets identifiers only, never the payer.
 * Always 200 with Safaricom's expected body; rejections go to the log.
 */
class BodaCommissionC2bController extends Controller
{
    public function __construct(private CommissionPayments $payments) {}

    public function confirmation(Request $request, #[\SensitiveParameter] string $secret): Response
    {
        // The JSON body only: input() would fill a missing key from the query string, and Safaricom relays any
        // Daraja tenant's callback (STK, balance, status) to the URL that tenant chose, query string and all.
        $fields = (array) $request->json()->all();
        if ($request->getQueryString() !== null || ! self::confirmationShaped($fields)) {
            Log::warning('boda paybill: post is not a C2B confirmation body, not kept', ['trans_id' => self::safeTransId($fields)]);

            return $this->ack();
        }
        $brand = $this->payments->brandForC2bSecret($secret);
        if ($brand === null && ! $this->payments->anyBrandShortCode($fields['BusinessShortCode'] ?? null)) {
            // Another merchant's shortcode pointed at a URL of ours: not our money, so its payer is not kept.
            Log::warning('boda paybill: confirmation for a shortcode no brand has, on an unknown URL, not kept', [
                'trans_id' => self::safeTransId($fields), 'short_code' => is_scalar($fields['BusinessShortCode'] ?? null) ? mb_substr((string) $fields['BusinessShortCode'], 0, 16) : null]);

            return $this->ack();
        }
        if ($brand === null && (array) config('services.safaricom.source_ips', []) === [] && $request->attributes->get(CallbackSourceAllowlist::REPLAY) !== true) {
            // No secret and no address check: anyone could have sent it. Not kept; Pull records it if it is real.
            Log::error('boda paybill: confirmation on an unknown URL with the Safaricom address check off, not kept', ['trans_id' => self::safeTransId($fields)]);
            $this->alertUnverified();

            return $this->ack();
        }
        $this->keepRaw($brand ?? '', $fields);
        if ($brand === null) {
            // From Safaricom's address (callback.source passed), on a URL no brand owns:
            // a rotated secret or stale registration. Kept, so the payment is never lost.
            Log::error('boda paybill: confirmation on an unknown URL, kept for support', ['ip' => $request->ip()]);
            try {
                $this->payments->keep('', $fields, 'unknown_url');
            } catch (\Throwable $e) {
                $this->failed('', $fields, $e);
            }
            try {
                app(PlatformNotifier::class)->dispatch(new PlatformEvent(
                    event: 'boda.paybill.unknown_url',
                    severity: 'critical',
                    class: 'alert',
                    title: 'Boda Paybill payment on an unregistered URL',
                    summary: 'A C2B post reached an old or unknown URL and was kept, not credited. Check each kept TransID on the M-Pesa statement first; '
                        .'only then boda:match-paybill <TransID> <rider> --statement-checked. Run boda:register-paybill for the brand.',
                    subject: ['type' => 'boda_paybill', 'id' => 'unknown_url'],
                    data: ['ip' => $request->ip()],
                    dedupeKey: 'boda.paybill.unknown_url',
                    windowMinutes: 60,
                ));
            } catch (\Throwable $e) {
                report(new \RuntimeException('boda paybill: unknown URL alert failed: '.$e::class));
            }

            return $this->ack();
        }

        try {
            $outcome = $this->payments->recordPaybill($brand, $fields);
            if ($request->attributes->get(CallbackSourceAllowlist::REPLAY) !== true) {
                $this->payments->noteDelivered($brand, $fields, $request->getHost().'/'.$request->path());
            }
            Log::info('boda paybill: confirmation', ['brand' => $brand, 'trans_id' => self::safeTransId($fields), 'outcome' => $outcome]);
        } catch (\Throwable $e) {
            $this->failed($brand, $fields, $e);
        }

        return $this->ack();
    }

    private function alertUnverified(): void
    {
        try {
            app(PlatformNotifier::class)->dispatch(new PlatformEvent(
                event: 'boda.paybill.unknown_url_unverified',
                severity: 'critical',
                class: 'alert',
                title: 'Boda Paybill post on an unregistered URL not kept',
                summary: 'A C2B confirmation reached an old URL while SAFARICOM_SOURCE_IPS is empty, so its sender cannot be checked: not kept. Pull records it if real. Set SAFARICOM_SOURCE_IPS and run boda:register-paybill.',
                subject: ['type' => 'boda_paybill', 'id' => 'unknown_url_unverified'],
                data: [],
                dedupeKey: 'boda.paybill.unknown_url_unverified',
                windowMinutes: 60,
            ));
        } catch (\Throwable $e) {
            report(new \RuntimeException('boda paybill: unknown URL alert failed: '.$e::class));
        }
    }

    /** @param  array<string, mixed>  $fields */
    private function keepRaw(string $brand, array $fields): void
    {
        try {
            MpesaLog::create(['trans_id' => mb_substr((string) (self::safeTransId($fields) ?? ''), 0, 64), 'log' => json_encode($fields), 'ip_address' => 'boda-c2b:'.$brand]);
        } catch (\Throwable $e) {
            Log::error('boda paybill: raw body not kept', ['brand' => $brand, 'trans_id' => self::safeTransId($fields), 'exception' => $e::class]);
        }
    }

    /**
     * Identifiers only: a DB error's message carries its bindings (the payer's
     * number, name and typed account), so neither it nor the exception is logged.
     * The body is in mpesa_logs; the Pull backstop and support replay it.
     *
     * @param  array<string, mixed>  $fields
     */
    private function failed(string $brand, array $fields, \Throwable $e): void
    {
        $transId = self::safeTransId($fields);
        $amount = is_numeric($fields['TransAmount'] ?? null) ? (string) $fields['TransAmount'] : null;
        Log::error('boda paybill: recording failed', ['brand' => $brand, 'trans_id' => $transId, 'amount' => $amount, 'exception' => $e::class]);
        report(new \RuntimeException('boda paybill: recording failed: '.$e::class));
        try {
            app(PlatformNotifier::class)->dispatch(new PlatformEvent(
                event: 'boda.paybill.record_failed',
                severity: 'critical',
                class: 'alert',
                title: 'Boda fee payment not recorded',
                summary: 'M-Pesa '.($transId ?? '(no TransID)').' (KES '.($amount ?? '?').') could not be recorded. Its body is in mpesa_logs: boda:ingest-paybill '.($brand !== '' ? $brand : '<brand>').' '.($transId ?? '<TransID>').' --from-log.',
                brand: $brand !== '' ? $brand : null,
                subject: ['type' => 'boda_paybill', 'id' => $transId ?? 'unknown'],
                data: ['trans_id' => $transId, 'amount' => $amount, 'exception' => $e::class],
                dedupeKey: 'boda.paybill.record_failed:'.($transId ?? 'unknown'),
                windowMinutes: 1440,
            ));
        } catch (\Throwable) {
            // The DB may be what failed: the Pull backstop still finds the payment.
        }
    }

    /** A body that itself carries what a C2B confirmation must: TransID, TransAmount and BusinessShortCode. */
    private static function confirmationShaped(array $fields): bool
    {
        foreach (['TransID', 'TransAmount', 'BusinessShortCode'] as $key) {
            if (! is_scalar($fields[$key] ?? null) || trim((string) $fields[$key]) === '') {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $fields */
    private static function safeTransId(array $fields): ?string
    {
        $id = is_scalar($fields['TransID'] ?? null) ? strtoupper(trim((string) $fields['TransID'])) : '';

        return preg_match('/^[A-Z0-9]{1,32}$/', $id) === 1 ? $id : null;
    }

    /** Only called if Safaricom enables external validation: every payment is accepted. */
    public function validation(Request $request, #[\SensitiveParameter] string $secret): Response
    {
        return $this->ack();
    }

    private function ack(): Response
    {
        $response = new Response(json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']));
        $response->headers->set('Content-Type', 'text/xml; charset=utf-8');

        return $response;
    }
}
