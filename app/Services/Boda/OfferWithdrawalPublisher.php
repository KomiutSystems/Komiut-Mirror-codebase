<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\NotificationType;
use App\Events\Boda\BodaOfferWithdrawn;
use App\Models\User;
use App\Services\Notifications\DeliveryCondition;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\PushPayload;
use Carbon\CarbonImmutable;

/** Publish an immutable outbox identity, never request-supplied recipients or free text. */
class OfferWithdrawalPublisher
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function broadcast(int $recipientUserId, string $brand, int $rideId, int $riderId, int $offerId, string $reason, CarbonImmutable $occurredAt): void
    {
        // Same cutoff as push: a stale removal is useless, and the row must finish.
        if ($occurredAt->addMinutes(5)->lte(CarbonImmutable::now())) {
            return;
        }
        if ($this->recipient($recipientUserId, $brand, $rideId, $riderId, $offerId, $reason) === null) {
            return;
        }

        BodaOfferWithdrawn::dispatch($recipientUserId, $rideId, $offerId, $reason);
    }

    public function push(int $recipientUserId, string $brand, int $rideId, int $riderId, int $offerId, string $reason, CarbonImmutable $occurredAt): void
    {
        $deadline = $occurredAt->addMinutes(5);
        if (! config('notifications.boda_push_v2', false) || $deadline->lte(CarbonImmutable::now()->addSecond())) {
            return;
        }
        $recipient = $this->recipient($recipientUserId, $brand, $rideId, $riderId, $offerId, $reason);
        if ($recipient === null) {
            return;
        }

        $this->notifications->dispatch(
            $recipient, NotificationType::Ride, 'Ride offer withdrawn', 'This ride offer is no longer available.',
            (string) $rideId, channels: ['fcm'],
            titleKey: 'notifications.boda.withdrawn.title', messageKey: 'notifications.boda.withdrawn.body',
            push: new PushPayload(
                type: 'ride_offer_withdrawn',
                data: ['referenceId' => (string) $rideId, 'offerId' => (string) $offerId],
                audience: 'rider', dataOnly: true, urgent: true, expiresAt: $deadline,
                condition: new DeliveryCondition('withdrawn', $brand, $rideId, $riderId, $offerId, $deadline),
                collapseKey: 'offer:'.$offerId.':withdrawn', dedupeKey: 'offer:'.$offerId.':withdrawn', modernOnly: true,
            ),
        );
    }

    private function recipient(int $recipientUserId, string $brand, int $rideId, int $riderId, int $offerId, string $reason): ?User
    {
        if (min($recipientUserId, $rideId, $riderId, $offerId) < 1 || $brand === '' || ! in_array($reason, OfferTransitions::REASONS, true)) {
            return null;
        }

        return User::whereKey($recipientUserId)->where('status', true)
            ->whereExists(function ($query) use ($recipientUserId, $brand, $rideId, $riderId, $offerId): void {
                $query->selectRaw('1')->from('boda_ride_offers as offers')
                    ->join('boda_riders as riders', 'riders.id', '=', 'offers.rider_id')
                    ->join('boda_rides as rides', 'rides.id', '=', 'offers.ride_id')
                    ->where('offers.id', $offerId)->where('offers.status', OfferStatus::Withdrawn->value)
                    ->where('offers.brand', $brand)->where('rides.brand', $brand)->where('riders.brand', $brand)
                    ->where('rides.id', $rideId)->where('riders.id', $riderId)->where('riders.user_id', $recipientUserId);
            })->first();
    }
}
