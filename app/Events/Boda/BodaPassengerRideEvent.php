<?php

declare(strict_types=1);

namespace App\Events\Boda;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A passenger lifecycle event (PassengerUpdates::TYPES) with the ride in the passenger shape.
 * Passenger-only channel: a rider who handed the ride back keeps any old subscription.
 */
class BodaPassengerRideEvent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /** @param array<string, mixed> $ride */
    public function __construct(
        public int $rideId,
        public string $type,
        public array $ride,
    ) {}

    public function broadcastOn(): array
    {
        return $this->rideId > 0 ? [new PrivateChannel('boda.ride.'.$this->rideId.'.passenger')] : [];
    }

    public function broadcastAs(): string
    {
        return $this->type;
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['ride' => $this->ride];
    }
}
