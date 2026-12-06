<?php

declare(strict_types=1);

namespace App\Events\Boda;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A ride offered to one rider, on their user channel. GET boda/rider/offer stays the source of truth. */
class BodaRideOffered implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    // Defaults so a worker on another image can unserialize a payload missing a field.
    public int $riderUserId = 0;

    public int $rideId = 0;

    /** @var array<string, mixed> */
    public array $offer = [];

    /** @param  array<string, mixed>  $offer  RideView::offer() */
    public function __construct(int $riderUserId, int $rideId, array $offer)
    {
        $this->riderUserId = $riderUserId;
        $this->rideId = $rideId;
        $this->offer = $offer;
    }

    public function broadcastOn(): array
    {
        return $this->riderUserId > 0 ? [new PrivateChannel('App.Models.User.'.$this->riderUserId)] : [];
    }

    public function broadcastAs(): string
    {
        return 'boda.offer';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['ride_id' => $this->rideId, 'offer' => $this->offer];
    }
}
