<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

/**
 * A write the client may safely retry.
 *
 * A phone on a matatu route loses responses, not requests: the booking was
 * created, the expense was recorded, and the app never heard. Its HTTP layer
 * then retries the POST -- and the second one creates a second booking or
 * records the fuel twice. The client cannot know which happened; only the
 * server can, and only if the client tells it "this is the same attempt".
 *
 * So: send `Idempotency-Key: <any unique string per attempt>` (a UUID minted
 * when the user taps, reused on every retry of that tap). The first request
 * to arrive with a key runs; its status and body are kept for 24 hours; every
 * later request with the same key gets that stored response back, byte for
 * byte, with `Idempotent-Replayed: true`, and writes nothing. Two duplicates
 * in flight at once are serialised on a lock, so the second waits for the
 * first and replays it rather than racing it.
 *
 * Keys are scoped to the authenticated user AND the path: one passenger's key
 * can never replay another's response, and the same key on two endpoints is
 * two attempts. 5xx and 429 are not stored -- those are the server's fault
 * and a retry should genuinely run again. Everything below 500 is stored,
 * including a 422: the answer to "this exact attempt" does not change.
 *
 * Options: 'brand' scopes the key to the resolved brand; 'sealed' stores the body
 * encrypted (APP_KEY), for a response carrying a bearer secret such as a share link.
 *
 * Without the header nothing here happens; the endpoint behaves as before.
 * Redis in production (shared across both app hosts), so a retry landing on
 * the other host still sees the first attempt.
 */
class IdempotentRequest
{
    private const TTL_SECONDS = 24 * 3600;

    private const LOCK_SECONDS = 30;

    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        $sealed = in_array('sealed', $options, true);
        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '' || ! $request->isMethod('POST')) {
            return $next($request);
        }

        if (strlen($key) > 128) {
            return response()->json(['error' => 'Idempotency-Key must be 128 characters or fewer.'], 400);
        }

        // A boda applicant has no user: scope by its application (boda.applicant runs first).
        $applicant = $request->attributes->get(BodaApplicant::ATTRIBUTE);
        $cacheKey = sprintf(
            'idempotency:%s:%s:%s',
            (string) ($request->user()?->getAuthIdentifier() ?? ($applicant !== null ? 'bap:'.$applicant->getKey() : 'anon')),
            $request->path(),
            hash('sha256', $key),
        );

        // Opt-in for new brand-scoped endpoints; preserve every legacy key.
        // Use only the server-resolved brand, never a body/header assertion.
        if (in_array('brand', $options, true)) {
            $brand = Context::get('brand');
            if (! is_string($brand) || $brand === '') {
                return $next($request);
            }
            $cacheKey .= ':brand:'.hash('sha256', $brand);
        }

        if (($replay = $this->replay(Cache::get($cacheKey))) !== null) {
            return $replay;
        }

        $lock = Cache::lock($cacheKey.':lock', self::LOCK_SECONDS);

        if ($lock->get()) {
            try {
                return $this->runAndStore($request, $next, $cacheKey, $sealed);
            } finally {
                $lock->release();
            }
        }

        // The same attempt is running on another request right now. Wait for
        // it -- block() hands us the lock when it lets go -- then replay what
        // it produced; if it ended in a status we do not store, run this one.
        try {
            $lock->block(self::LOCK_SECONDS - 5);
        } catch (LockTimeoutException) {
            return response()->json(['error' => 'This request is still being processed. Try again in a moment.'], 409);
        }

        try {
            if (($replay = $this->replay(Cache::get($cacheKey))) !== null) {
                return $replay;
            }

            return $this->runAndStore($request, $next, $cacheKey, $sealed);
        } finally {
            $lock->release();
        }
    }

    /** Run the request and keep its answer for the retries. Caller holds the lock. */
    private function runAndStore(Request $request, Closure $next, string $cacheKey, bool $sealed): Response
    {
        $response = $next($request);

        $status = $response->getStatusCode();
        if ($status < 500 && $status !== 429) {
            $body = (string) $response->getContent();
            Cache::put($cacheKey, [
                'status' => $status,
                'body' => $sealed ? Crypt::encryptString($body) : $body,
                'content_type' => $response->headers->get('Content-Type', 'application/json'),
            ] + ($sealed ? ['sealed' => true] : []), self::TTL_SECONDS);
        }

        $response->headers->set('Idempotent-Replayed', 'false');

        return $response;
    }

    /**
     * Null: nothing stored, or a sealed body that no longer decrypts (APP_KEY rotated), so the request runs.
     *
     * @param  array{status: int, body: string, content_type: string, sealed?: bool}|null  $stored
     */
    private function replay(?array $stored): ?Response
    {
        if ($stored === null) {
            return null;
        }
        if ($stored['sealed'] ?? false) {
            try {
                $stored['body'] = Crypt::decryptString($stored['body']);
            } catch (DecryptException) {
                return null;
            }
        }

        return response($stored['body'], $stored['status'])->withHeaders([
            'Content-Type' => $stored['content_type'],
            'Idempotent-Replayed' => 'true',
        ]);
    }
}
