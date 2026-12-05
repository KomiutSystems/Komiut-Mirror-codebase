<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\FirebaseToken;
use Carbon\CarbonImmutable;
use Closure;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends an FCM push in the shape the mobile app actually reads.
 *
 * The pre-existing SendFCMMessageController emits data{payload, bookingid}, but
 * the app's push handler deep-links off data{type, referenceId} and shows a
 * banner only when a `notification` block is present — so this sends both a
 * `notification` block (title/body) AND data{type, referenceId, notificationId},
 * with type=trip + referenceId=bookingId opening the ticket screen.
 *
 * Best-effort by design (mirrors the C# service): if credentials are missing or
 * a send fails, it logs and returns false — a dead token or unconfigured brand
 * must never break the dispatch or, worse, a payment flow upstream.
 *
 * Per-brand: each brand has its own Firebase project, and its key comes from
 * SSM (see FirebaseCredentials). An unconfigured brand no-ops (no push) rather
 * than erroring.
 */
class FcmSender
{
    public function send(string $token, string $title, string $body, array $data): bool
    {
        $brand = self::brandOfToken($token);
        $config = $this->brandConfig($brand);
        if ($config === null) {
            Log::warning('fcm: no firebase config for brand, skipping push', ['brand' => $brand]);

            return false;
        }

        $accessToken = $this->accessToken($config['credentials']);
        if ($accessToken === null) {
            return false;
        }

        try {
            $res = Http::withToken($accessToken)->timeout(15)->post(
                "https://fcm.googleapis.com/v1/projects/{$config['project_id']}/messages:send",
                [
                    'message' => [
                        'token' => $token,
                        'notification' => ['title' => $title, 'body' => $body],
                        'data' => array_map('strval', $data), // FCM data values must be strings
                    ],
                ],
            );

            if ($res->failed()) {
                if (self::isDeadToken($res->status(), $res->json())) {
                    $this->forget($token);

                    return false;
                }

                Log::warning('fcm: send failed', ['status' => $res->status(), 'body' => $res->body()]);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('fcm: send threw', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Typed delivery only. The local callback refreshes ownership and domain
     * eligibility after OAuth latency; it is never serialized onto the queue.
     *
     * @param  ?Closure(FcmMessage): ?FcmMessage  $beforeSend
     */
    public function sendPush(string $token, FcmMessage $message, ?Closure $beforeSend = null, ?Closure $onUnregistered = null): FcmSendResult
    {
        if ($message->secondsLeft() < 1) {
            return new FcmSendResult('skipped');
        }
        $config = $this->brandConfig($message->brand);
        if ($config === null) {
            return new FcmSendResult('permanent');
        }

        try {
            $accessToken = $this->typedAccessToken($config['credentials'], min(2, $message->secondsLeft()));
            if ($accessToken === null) {
                return new FcmSendResult('retryable', 1);
            }
            $credentialBrand = $message->brand;
            if ($beforeSend !== null) {
                $message = $beforeSend($message);
            }
            if ($message === null || $message->secondsLeft() < 1) {
                return new FcmSendResult('skipped');
            }
            if ($message->brand !== $credentialBrand) {
                return new FcmSendResult('retryable', 1);
            }
            $wire = $message->wire($token);
            if (strlen(json_encode($wire['message'], JSON_THROW_ON_ERROR)) > 4096) {
                return new FcmSendResult('permanent');
            }
            $response = Http::withToken($accessToken)->connectTimeout(1)
                ->timeout(min(3, $message->secondsLeft()))
                ->post("https://fcm.googleapis.com/v1/projects/{$config['project_id']}/messages:send", $wire);
            if ($response->successful()) {
                return new FcmSendResult('accepted');
            }
            foreach ((array) data_get($response->json(), 'error.details', []) as $detail) {
                if (data_get($detail, 'errorCode') === 'UNREGISTERED') {
                    // The typed caller fences cleanup against an account/brand
                    // reassignment while this HTTP request was in flight.
                    $onUnregistered?->__invoke();

                    return new FcmSendResult('permanent');
                }
            }
            if ($response->status() === 429 || $response->serverError()) {
                $retryAfter = $this->retryAfter($response->header('Retry-After'));

                return new FcmSendResult('retryable', max($response->status() === 429 ? 60 : 1, $retryAfter));
            }

            return new FcmSendResult('permanent');
        } catch (Throwable) {
            // Never log provider bodies, bearer tokens, recipient IDs or payload text.
            Log::warning('push: typed provider attempt failed');

            return new FcmSendResult('retryable', 1);
        }
    }

    private function retryAfter(?string $value): int
    {
        if ($value === null || trim($value) === '') {
            return 0;
        }
        if (ctype_digit(trim($value))) {
            return min(2419200, (int) $value);
        }
        try {
            return max(0, min(2419200, (int) ceil(CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($value), false))));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function typedAccessToken(array|string $credentials, int $timeout): ?string
    {
        return $this->accessToken($credentials, $timeout);
    }

    protected function typedAuthHttpClient(int $timeout): ClientInterface
    {
        return new HttpClient(['timeout' => $timeout, 'connect_timeout' => min(1, $timeout)]);
    }

    protected function typedGoogleClient(): GoogleClient
    {
        return new GoogleClient;
    }

    /**
     * Firebase says this device is gone: the app was uninstalled, its data
     * cleared, or the token rotated. Only that answer -- 404 / UNREGISTERED.
     *
     * Deliberately narrow. INVALID_ARGUMENT is also how FCM rejects a bad
     * PAYLOAD, and SENDER_ID_MISMATCH is a live token from the other brand's
     * Firebase project; deleting on either would wipe working devices.
     *
     * @param  mixed  $body  the decoded error response
     */
    public static function isDeadToken(int $status, mixed $body): bool
    {
        if ($status === 404) {
            return true;
        }

        foreach ((array) data_get($body, 'error.details', []) as $detail) {
            if (data_get($detail, 'errorCode') === 'UNREGISTERED') {
                return true;
            }
        }

        return false;
    }

    /**
     * Stop sending to a device that no longer exists. Every user's row for it
     * goes: a token belongs to one install, whoever registered it. Without
     * this the list only ever grew -- 1,150 rows for 455 people by November,
     * and 1,055 sends a day to devices that were never coming back.
     */
    private function forget(string $token): void
    {
        $removed = FirebaseToken::where('firebase_token', $token)->delete();

        Log::info('fcm: device no longer registered, token removed', ['rows' => $removed]);
    }

    /**
     * OAuth token for the service account, cached ~55 min (Google tokens live 1h).
     * Keyed by the key's own id, so each brand -- and each rotation -- gets its
     * own token.
     *
     * @param  array<string, mixed>|string  $credentials  the decoded key, or a path to it
     */
    private function accessToken(array|string $credentials, ?int $timeout = null): ?string
    {
        try {
            return Cache::remember(FirebaseCredentials::cacheKey($credentials), now()->addMinutes(55), function () use ($credentials, $timeout) {
                $client = $timeout === null ? new GoogleClient : $this->typedGoogleClient();
                $client->setAuthConfig($credentials);
                $client->addScope('https://www.googleapis.com/auth/firebase.messaging');
                if ($timeout === null) {
                    $client->refreshTokenWithAssertion();
                } else {
                    // The assertion refresh alias ignores setHttpClient; pass the bounded client explicitly.
                    $client->fetchAccessTokenWithAssertion($this->typedAuthHttpClient($timeout));
                }

                return $client->getAccessToken()['access_token'] ?? null;
            });
        } catch (Throwable $e) {
            Log::warning('fcm: could not obtain access token', $timeout === null ? ['error' => $e->getMessage()] : []);

            return null;
        }
    }

    /**
     * The brand's Firebase project and key -- from SSM, or a local file on a
     * developer machine. See FirebaseCredentials.
     *
     * @return array{project_id: string, credentials: array<string, mixed>|string}|null
     */
    private function brandConfig(?string $brand = null): ?array
    {
        $brand ??= Context::has('brand') ? (string) Context::get('brand') : 'komiut';
        $resolved = FirebaseCredentials::forBrand($brand)
            ?? FirebaseCredentials::forBrand('default');

        return $resolved === null
            ? null
            : ['project_id' => $resolved['project_id'], 'credentials' => $resolved['credentials']];
    }

    /**
     * The Firebase project a token belongs to: the app that registered it.
     * Not the brand in context, which is whoever TRIGGERED the push -- a
     * Komiut passenger's booking pushes to a crew phone on the 2Safiri app,
     * and a payment settled as the bus's brand pushes to the passenger's.
     * Tokens registered before the column existed fall back to the context.
     */
    public static function brandOfToken(string $token): string
    {
        $brand = FirebaseToken::where('firebase_token', $token)->whereNotNull('brand')->value('brand');
        if (is_string($brand) && $brand !== '') {
            return $brand;
        }

        return Context::has('brand') ? (string) Context::get('brand') : 'komiut';
    }
}
