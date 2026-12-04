<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use RuntimeException;

/**
 * A photo the pipeline refused. photo_too_large | photo_type | photo_unreadable: 422;
 * busy (no decode slot), upload_busy or too_many_requests: 429; not_editable: 409.
 */
final class PhotoRejected extends RuntimeException
{
    private const MESSAGES = [
        'photo_too_large' => 'That photo is too large. Retake it and try again.',
        'photo_type' => 'Send a JPEG or PNG photo.',
        'photo_unreadable' => 'We could not read that photo. Retake it and try again.',
        'not_editable' => "Your application can't be changed now.",
        'upload_busy' => 'Another photo is still uploading. Try again shortly.',
    ];

    /** Seconds a busy client waits before retrying. */
    public const BUSY_RETRY_AFTER = 5;

    public function __construct(public readonly string $reason, private readonly ?int $retryAfter = null)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'That photo was refused.');
    }

    public function toResult(): OnboardingResult
    {
        return match ($this->reason) {
            'busy' => OnboardingResult::tooMany(self::BUSY_RETRY_AFTER),
            'upload_busy' => OnboardingResult::refused(429, $this->getMessage(), 'upload_busy', [], ['Retry-After' => (string) self::BUSY_RETRY_AFTER]),
            'too_many_requests' => OnboardingResult::tooMany($this->retryAfter ?? self::BUSY_RETRY_AFTER),
            'not_editable' => OnboardingResult::refused(409, $this->getMessage(), 'not_editable'),
            default => OnboardingResult::refused(422, $this->getMessage(), $this->reason),
        };
    }
}
