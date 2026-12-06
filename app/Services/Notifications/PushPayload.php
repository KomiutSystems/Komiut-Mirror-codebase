<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Serializable push options; the existing stored/broadcast notification stays separate. */
final readonly class PushPayload
{
    /** @param array<string, string> $data */
    public function __construct(
        public string $type,
        public array $data = [],
        public ?string $audience = null,
        public bool $dataOnly = false,
        public bool $urgent = false,
        public ?CarbonImmutable $expiresAt = null,
        public ?DeliveryCondition $condition = null,
        public ?string $collapseKey = null,
        public ?string $notificationTag = null,
        public ?string $dedupeKey = null,
        public bool $modernOnly = false,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $type)
            || ! in_array($audience, [null, 'passenger', 'rider'], true)) {
            throw new InvalidArgumentException('Invalid push type or audience.');
        }
        foreach ($data as $key => $value) {
            if (! is_string($key) || ! is_string($value) || $key === ''
                || in_array($key, ['from', 'message_type', 'type', 'title', 'body'], true)
                || str_starts_with($key, 'google.') || str_starts_with($key, 'gcm.')) {
                throw new InvalidArgumentException('Push data must use non-reserved string keys and values.');
            }
        }
        foreach ([$collapseKey, $notificationTag, $dedupeKey] as $key) {
            if ($key !== null && (trim($key) === '' || strlen($key) > 512)) {
                throw new InvalidArgumentException('Invalid push identity.');
            }
        }
    }

    /** Document identity is intrinsic: callers cannot accidentally merge licence and insurance. */
    public function dedupeIdentity(string $fallback): string
    {
        return hash('sha256', json_encode([$this->type, $this->data['document'] ?? null, $this->dedupeKey ?? $fallback], JSON_THROW_ON_ERROR));
    }

    public function visibleTag(CarbonImmutable $createdAt): ?string
    {
        if (isset($this->data['document'])) {
            return 'rider-document-'.substr(hash('sha256', $this->data['document']), 0, 16).'-'.$createdAt->setTimezone('Africa/Nairobi')->toDateString();
        }

        return $this->notificationTag;
    }

    public function transportCollapseKey(): ?string
    {
        if (isset($this->data['document']) && $this->collapseKey !== null) {
            return 'document-'.substr(hash('sha256', $this->data['document']), 0, 16);
        }

        return $this->collapseKey;
    }

    public function deadline(CarbonImmutable $createdAt): CarbonImmutable
    {
        $deadline = $this->expiresAt ?? $this->condition?->expiresAt ?? $createdAt->addHour();

        return $this->condition !== null && $this->condition->expiresAt->lt($deadline)
            ? $this->condition->expiresAt : $deadline;
    }
}
