<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Support\Msisdn;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BlessedTexts, for boda OTP codes only. Synchronous with no retry: a retry
 * could deliver a code twice. Never logs the key, the message or the code.
 */
class BlessedTexts
{
    private static bool $warnedUnconfigured = false;

    public function send(string $msisdn, string $message): bool
    {
        $key = (string) config('services.blessedtexts.key');
        $sender = (string) config('services.blessedtexts.sender_id');
        if ($key === '' || $sender === '') {
            if (! self::$warnedUnconfigured) {
                self::$warnedUnconfigured = true;
                Log::warning('blessedtexts: not configured');
            }

            return false;
        }

        $masked = Msisdn::mask($msisdn);

        try {
            $response = Http::timeout((int) config('services.blessedtexts.timeout', 10))
                ->acceptJson()
                ->asJson()
                ->post((string) config('services.blessedtexts.url'), [
                    'api_key' => $key,
                    'sender_id' => $sender,
                    'message' => $message,
                    'phone' => $msisdn,
                ]);
        } catch (Throwable $e) {
            // The exception text can carry the request; log its class only.
            Log::warning('blessedtexts: request failed', ['phone' => $masked, 'exception' => $e::class]);

            return false;
        }

        $code = self::statusCode($response->json());

        if ($code === '1009') {
            Log::critical('blessedtexts: low credit');
        }

        if (! $response->successful() || $code !== '1000') {
            Log::warning('blessedtexts: not sent', ['phone' => $masked, 'http' => $response->status(), 'status_code' => $code]);

            return false;
        }

        return true;
    }

    /**
     * One message to several numbers, sent in parallel. Never inside a DB transaction.
     *
     * @param  array<int|string, ?string>  $msisdns  key => 2547...
     * @return array<int|string, bool>
     */
    public function sendMany(array $msisdns, string $message, ?float $timeout = null): array
    {
        $out = array_fill_keys(array_keys($msisdns), false);
        $key = (string) config('services.blessedtexts.key');
        $sender = (string) config('services.blessedtexts.sender_id');
        if ($key === '' || $sender === '') {
            if (! self::$warnedUnconfigured) {
                self::$warnedUnconfigured = true;
                Log::warning('blessedtexts: not configured');
            }

            return $out;
        }

        $send = array_filter($msisdns, fn (?string $m): bool => $m !== null && $m !== '');
        if ($send === []) {
            return $out;
        }

        $url = (string) config('services.blessedtexts.url');
        $responses = Http::pool(function (Pool $pool) use ($send, $url, $key, $sender, $message, $timeout): array {
            $requests = [];
            foreach ($send as $k => $msisdn) {
                $requests[] = $pool->as((string) $k)->connectTimeout(3)->timeout($timeout ?? 10)->acceptJson()->asJson()
                    ->post($url, ['api_key' => $key, 'sender_id' => $sender, 'message' => $message, 'phone' => $msisdn]);
            }

            return $requests;
        });

        $lowCredit = false;
        foreach ($send as $k => $msisdn) {
            $response = $responses[(string) $k] ?? null;
            $masked = Msisdn::mask((string) $msisdn);
            if (! $response instanceof Response) {
                // A ConnectionException or other Throwable: its text can carry the request.
                Log::warning('blessedtexts: request failed', ['phone' => $masked, 'exception' => is_object($response) ? $response::class : 'none']);

                continue;
            }
            $code = self::statusCode($response->json());
            $lowCredit = $lowCredit || $code === '1009';
            if (! $response->successful() || $code !== '1000') {
                Log::warning('blessedtexts: not sent', ['phone' => $masked, 'http' => $response->status(), 'status_code' => $code]);

                continue;
            }
            $out[$k] = true;
        }
        if ($lowCredit) {
            Log::critical('blessedtexts: low credit');
        }

        return $out;
    }

    /** The first item's status_code, or null when the body is not that shape. */
    public static function statusCode(mixed $body): ?string
    {
        if (! is_array($body) || ! array_is_list($body) || $body === [] || ! is_array($body[0])) {
            return null;
        }
        $code = $body[0]['status_code'] ?? null;

        return is_scalar($code) ? (string) $code : null;
    }

    /** Tests: let the "not configured" warning fire again. */
    public static function resetWarning(): void
    {
        self::$warnedUnconfigured = false;
    }
}
