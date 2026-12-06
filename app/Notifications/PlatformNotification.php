<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\Channels\SmsChannel;
use App\Services\Boda\BodaPushDeliveryGuard;
use App\Services\Notifications\PushPayload;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * One notification class for the whole platform — the Laravel equivalent of the
 * C# single-dispatcher pattern. Every event builds one of these (via
 * NotificationService) with a type, title, message, optional referenceId, and
 * the channels it should reach. One payload shape feeds all three channels
 * (in-app, realtime, push), so REST, broadcast and FCM never diverge — exactly
 * the property the app depends on.
 *
 * CRITICAL — this is ShouldQueue and dispatched afterCommit. It is fired from
 * inside payment transactions (booking marked paid); if it ran synchronously and
 * a push/email throw bubbled up, the transaction would roll back and a paid
 * booking would be lost. Queueing moves the work out of the transaction, and
 * afterCommit guarantees the job is never even enqueued until the payment commits.
 */
class PlatformNotification extends Notification implements ShouldQueue
{
    use Queueable;

    // Defaults also apply when a pre-deploy queued notification is unserialized.
    public ?PushPayload $push = null;

    public ?CarbonImmutable $pushCreatedAt = null;

    /**
     * @param  array<int, string>  $channels  any of: database, broadcast, fcm, sms, mail
     */
    public function __construct(
        public readonly NotificationType $type,
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $referenceId = null,
        public readonly ?string $organizationId = null,
        public readonly array $channels = ['database', 'broadcast', 'fcm'],
        // Optional translation keys. $title/$message stay the English copy for
        // the in-app, realtime and SMS channels; only the push varies by the
        // language of the phone receiving it (see fcmFor).
        public readonly ?string $titleKey = null,
        public readonly ?string $messageKey = null,
        public readonly array $params = [],
        ?PushPayload $push = null,
    ) {
        $this->push = $push;
        $this->pushCreatedAt = $push !== null ? CarbonImmutable::now() : null;
        // Enqueue only after the surrounding DB transaction commits, so a push or
        // email failure can never roll back the payment that triggered this.
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return array_map(
            fn (string $c) => match ($c) {
                'fcm' => FcmChannel::class,
                'sms' => SmsChannel::class,
                default => $c,
            },
            $this->channels,
        );
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->push === null ? $this->payload() : $this->payload() + [
            '_pushDedupeKey' => $this->push->dedupeIdentity(($this->referenceId ?? '').'|'.$this->title),
        ];
    }

    public function pushIdentity(): string
    {
        // Without a semantic event key, do not extend the legacy dedupe window
        // to the receipt retention period or suppress repeat generic messages.
        return $this->push->dedupeIdentity((string) $this->id);
    }

    public function viaConnections(): array
    {
        return $this->push?->urgent ? [FcmChannel::class => 'urgent'] : [];
    }

    public function viaQueues(): array
    {
        return $this->push?->urgent ? [FcmChannel::class => 'urgent'] : [];
    }

    public function retryUntil(): ?CarbonImmutable
    {
        // Laravel creates one wrapper per channel. Keep mixed-channel history
        // persistent; shouldSend separately suppresses its stale FCM fanout.
        return $this->push !== null && $this->channels === ['fcm']
            ? $this->push->deadline($this->pushCreatedAt ?? CarbonImmutable::now()) : null;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel !== FcmChannel::class || $this->push === null) {
            return true;
        }
        if (($this->push->modernOnly ?? false) && ! config('notifications.boda_push_v2', false)) {
            return false;
        }
        $createdAt = $this->pushCreatedAt ?? CarbonImmutable::now();
        if ($this->push->deadline($createdAt)->lte(CarbonImmutable::now()->addSecond())) {
            return false;
        }

        return $this->push->condition === null
            || app(BodaPushDeliveryGuard::class)->deadlineFor((int) $notifiable->getKey(), $this->push->condition) !== null;
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->broadcastWith());
    }

    /**
     * The socket payload, in the SAME shape NotificationResource returns.
     *
     * DEFINED BECAUSE LARAVEL WOULD OTHERWISE OVERWRITE `type`.
     * BroadcastNotificationCreated::broadcastWith() does
     * `array_merge($this->data, ['id' => ..., 'type' => $this->broadcastType()])`
     * and broadcastType() defaults to get_class($notification) — so a live
     * notification arrived with type "App\Notifications\PlatformNotification"
     * while the same notification fetched over REST said "trip". Any client
     * switching on type would have handled the stored copy and fallen through on
     * the realtime one. Laravel checks for this method on the notification first,
     * so defining it takes the payload back.
     *
     * isRead is always false — this fires the instant it is created. createdAt is
     * stamped here rather than read from the row because the database channel may
     * not have written it yet; it is the same moment either way.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload() + [
            'id' => $this->id,
            'isRead' => false,
            'createdAt' => now()->toIso8601String(),
        ];
    }

    /** Consumed by FcmChannel to build the push. @return array<string, mixed> */
    public function toFcm(object $notifiable): array
    {
        return $this->payload();
    }

    /**
     * The push text for one device's language.
     *
     * Rendered with an explicit locale rather than App::setLocale, because this
     * runs in a long-lived queue worker where a global would leak into the next
     * job. Falls back to the literal copy when no key was given.
     *
     * @return array{title: string, message: string}
     */
    public function fcmFor(?string $locale): array
    {
        $locale = $locale === 'sw' ? 'sw' : 'en';

        return [
            'title' => $this->titleKey !== null
                ? (string) __($this->titleKey, $this->params, $locale)
                : $this->title,
            'message' => $this->messageKey !== null
                ? (string) __($this->messageKey, $this->params, $locale)
                : $this->message,
        ];
    }

    /**
     * The SMS body: the message alone, deliberately WITHOUT the title.
     *
     * SMS is billed per 160-character GSM-7 segment, and every message this
     * platform sends already restates its own subject ("Your booking is
     * confirmed and paid."). Prefixing the title would duplicate that and push
     * routine notifications over the segment boundary — doubling the bill on the
     * only channel that reaches 6,808 users.
     */
    public function toSms(object $notifiable): string
    {
        return $this->message;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->payload();
    }

    /**
     * The single shape stored and sent everywhere. Keys are camelCase to match
     * the app's NotificationModel.fromJson without any transform layer.
     *
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'type' => $this->type->value,
            'title' => $this->title,
            'message' => $this->message,
            'referenceId' => $this->referenceId,
            'organizationId' => $this->organizationId,
        ];
    }
}
