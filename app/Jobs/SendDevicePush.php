<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Notifications\PlatformNotification;
use App\Services\Boda\BodaPushDeliveryGuard;
use App\Services\Notifications\DeviceRegistrations;
use App\Services\Notifications\FcmMessage;
use App\Services\Notifications\FcmSender;
use App\Services\Notifications\PushDeliveryReceipts;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendDevicePush implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 10;

    public int $tries = 3;

    public readonly CarbonImmutable $createdAt;

    public readonly CarbonImmutable $deadline;

    private ?string $deliveryBrand = null;

    private ?int $deliveryDeviceId = null;

    public function __construct(
        public readonly int $recipientUserId,
        public readonly int $deviceId,
        public readonly string $deviceToken,
        public readonly PlatformNotification $notification,
    ) {
        $this->createdAt = $notification->pushCreatedAt ?? CarbonImmutable::now();
        $this->deadline = $notification->push->deadline($this->createdAt);
        $this->afterCommit();
        if ($notification->push->urgent) {
            $this->onConnection('urgent')->onQueue('urgent');
        }
    }

    public function retryUntil(): CarbonImmutable
    {
        // Let handle record stale delivery itself during a rolling deploy;
        // an old worker may already have consumed several queue attempts.
        return $this->deadline->addSeconds(30);
    }

    public function backoff(): array
    {
        return [1, 2, 4];
    }

    public function handle(
        DeviceRegistrations $devices,
        BodaPushDeliveryGuard $guard,
        FcmSender $sender,
        PushDeliveryReceipts $receipts,
    ): void {
        if ($this->deadline->lte(CarbonImmutable::now()->addSecond())) {
            $this->recordOutcome('expired');

            return;
        }
        $key = PushDeliveryReceipts::key($this->recipientUserId, $this->notification->pushIdentity(), $this->deviceToken);
        $claim = $receipts->claim($key, $this->createdAt);
        if ($claim === null) {
            $this->recordOutcome('already_claimed');

            return;
        }

        try {
            $this->deliver($devices, $guard, $sender, $receipts, $key, $claim);
        } finally {
            // Ordinary exceptions can retry promptly. A killed process retains
            // its lease until expiry; urgent retry_after is longer than that lease.
            $receipts->release($key, $claim);
        }
    }

    private function deliver(DeviceRegistrations $devices, BodaPushDeliveryGuard $guard, FcmSender $sender, PushDeliveryReceipts $receipts, string $key, string $claim): void
    {
        $message = $this->message($devices, $guard);
        if ($message === null) {
            $receipts->complete($key, $claim, 'skipped');
            $this->recordOutcome('skipped');

            return;
        }
        $result = $sender->sendPush(
            $this->deviceToken,
            $message,
            fn (FcmMessage $current): ?FcmMessage => $receipts->stillOwned($key, $claim) ? $this->message($devices, $guard) : null,
            fn () => DB::table('firebase_tokens')->where('id', $this->deliveryDeviceId)
                ->where('user_id', $this->recipientUserId)->where('firebase_token', $this->deviceToken)
                ->where('brand', $this->deliveryBrand)->delete(),
        );
        if ($result->status !== 'retryable') {
            $receipts->complete($key, $claim, $result->status);
            $this->recordOutcome($result->status);

            return;
        }

        $delay = max(2 ** max(0, $this->attempts() - 1), $result->retryAfterSeconds ?? 1);
        if ($this->attempts() >= $this->tries || CarbonImmutable::now()->addSeconds($delay + 1)->gte($this->deadline)) {
            $receipts->complete($key, $claim, 'retry_exhausted');
            $this->recordOutcome('retry_exhausted');

            return;
        }
        $receipts->release($key, $claim);
        $this->recordOutcome('retryable');
        $this->release($delay);
    }

    private function message(DeviceRegistrations $devices, BodaPushDeliveryGuard $guard): ?FcmMessage
    {
        $push = $this->notification->push;
        // A queued withdrawal must never become a visible legacy alert after a flag rollback.
        if (($push->modernOnly ?? false) && ! config('notifications.boda_push_v2', false)) {
            return null;
        }
        $device = $devices->currentForDelivery($this->deviceId, $this->recipientUserId, $this->deviceToken, $push->audience);
        if ($device === null) {
            return null;
        }
        if (($push->modernOnly ?? false) && $push->condition?->kind === 'withdrawn'
            && $device->brand !== $push->condition->brand) {
            return null;
        }
        $deadline = $this->deadline;
        if ($push->condition !== null) {
            $eligibleUntil = $guard->deadlineFor($this->recipientUserId, $push->condition);
            if ($eligibleUntil === null) {
                return null;
            }
            if ($eligibleUntil->lt($deadline)) {
                $deadline = $eligibleUntil;
            }
        }
        if ($deadline->lte(CarbonImmutable::now()->addSecond())) {
            return null;
        }
        $modern = (bool) config('notifications.boda_push_v2', false);
        $text = $this->notification->fcmFor($device->locale);
        $data = ['type' => $this->notification->type->value, 'referenceId' => (string) $this->notification->referenceId];
        if ($modern) {
            $data = array_merge($data, $push->data, ['type' => $push->type, 'title' => $text['title'], 'body' => $text['message']]);
            if ($push->condition?->kind === 'offer') {
                $data['expiresAt'] = $deadline->utc()->toIso8601String();
            }
        }
        $brand = filled($device->brand) ? (string) $device->brand : (string) Context::get('brand', 'komiut');
        $this->deliveryBrand = $device->brand;
        $this->deliveryDeviceId = (int) $device->id;

        return new FcmMessage(
            brand: $brand,
            title: $text['title'],
            body: $text['message'],
            data: $data,
            expiresAt: $deadline,
            dataOnly: $modern && $push->dataOnly,
            highPriority: $push->urgent,
            channelId: $modern && $push->audience === 'rider' ? 'rider_updates' : null,
            collapseKey: $modern ? $push->transportCollapseKey() : null,
            notificationTag: $modern ? $push->visibleTag($this->createdAt) : null,
        );
    }

    private function recordOutcome(string $outcome): void
    {
        Log::info('push: delivery attempt', [
            'outcome' => $outcome,
            'queue' => $this->notification->push->urgent ? 'urgent' : 'default',
            'age_ms' => max(0, (int) $this->createdAt->diffInMilliseconds(CarbonImmutable::now(), false)),
            'remaining_ms' => max(0, (int) CarbonImmutable::now()->diffInMilliseconds($this->deadline, false)),
        ]);
    }
}
