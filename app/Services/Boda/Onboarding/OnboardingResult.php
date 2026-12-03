<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use Illuminate\Http\JsonResponse;

/**
 * What an onboarding service did. Controllers: return $r->toResponse().
 * Refusals are {error, reason, ...extra}; validation is 400 {errors}.
 */
final class OnboardingResult
{
    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly bool $ok,
        public readonly int $status,
        public readonly array $body,
        public readonly array $headers = [],
        public readonly ?string $phone = null,
    ) {}

    /** @param  array<string, mixed>  $body */
    public static function ok(array $body, int $status = 200, ?string $phone = null): self
    {
        return new self(true, $status, $body, [], $phone);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public static function refused(int $status, string $error, string $reason, array $extra = [], array $headers = []): self
    {
        return new self(false, $status, ['error' => $error, 'reason' => $reason] + $extra, $headers);
    }

    /** 429 with Retry-After (whole seconds, at least 1). */
    public static function tooMany(int $retryAfter): self
    {
        $retryAfter = max(1, $retryAfter);

        return self::refused(429, 'Too many requests. Try again shortly.', 'too_many_requests', [], ['Retry-After' => (string) $retryAfter]);
    }

    /** 400 {errors: {field: [message]}}. */
    public static function invalid(string $field, string $message): self
    {
        return new self(false, 400, ['errors' => [$field => [$message]]]);
    }

    public function reason(): ?string
    {
        return $this->ok ? null : ($this->body['reason'] ?? null);
    }

    public function toResponse(): JsonResponse
    {
        return response()->json($this->body, $this->status, $this->headers);
    }
}
