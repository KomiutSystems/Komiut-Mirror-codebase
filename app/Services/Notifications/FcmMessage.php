<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Carbon\CarbonImmutable;

/** One device's localized message. Constructed in the worker, never from request input. */
final readonly class FcmMessage
{
    /** @param array<string, string> $data */
    public function __construct(
        public string $brand,
        public string $title,
        public string $body,
        public array $data,
        public CarbonImmutable $expiresAt,
        public bool $dataOnly = false,
        public bool $highPriority = false,
        public ?string $channelId = null,
        public ?string $collapseKey = null,
        public ?string $notificationTag = null,
    ) {}

    public function secondsLeft(): int
    {
        return max(0, (int) floor(CarbonImmutable::now()->diffInSeconds($this->expiresAt, false)));
    }

    /** @return array<string, mixed> */
    public function wire(string $token): array
    {
        $android = ['ttl' => min(2419200, $this->secondsLeft()).'s'];
        if ($this->highPriority) {
            $android['priority'] = 'HIGH';
        }
        if ($this->collapseKey !== null) {
            $android['collapse_key'] = $this->collapseKey;
        }
        $message = ['token' => $token, 'data' => $this->data];
        if (! $this->dataOnly) {
            $message['notification'] = ['title' => $this->title, 'body' => $this->body];
            if ($this->channelId !== null) {
                $android['notification']['channel_id'] = $this->channelId;
            }
            if ($this->notificationTag !== null) {
                $android['notification']['tag'] = $this->notificationTag;
            }
        }
        $message['android'] = $android;

        return ['message' => $message];
    }
}
