<?php

declare(strict_types=1);

namespace App\Events\Boda;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** The durable relay acknowledges this only after synchronous publication succeeds. */
final class BodaOfferWithdrawn implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $riderUserId,
        public readonly int $rideId,
        public readonly int $offerId,
        public readonly string $reason,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->riderUserId)];
    }

    public function broadcastAs(): string
    {
        return 'boda.offer.withdrawn';
    }

    public function broadcastWith(): array
    {
        return ['ride_id' => $this->rideId, 'offer_id' => $this->offerId, 'reason' => $this->reason];
    }
}
