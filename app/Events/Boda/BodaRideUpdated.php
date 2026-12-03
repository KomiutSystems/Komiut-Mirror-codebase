<?php

declare(strict_types=1);

namespace App\Events\Boda;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A ride changed status. Thin on purpose: passenger and rider share the channel
 * but see different views, so clients refetch the ride.
 */
class BodaRideUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $rideId = 0;

    public string $status = '';

    public ?string $at = null;

    public function __construct(int $rideId, string $status, ?string $at = null)
    {
        $this->rideId = $rideId;
        $this->status = $status;
        $this->at = $at ?? now()->toIso8601String();
    }

    public function broadcastOn(): array
    {
        return $this->rideId > 0 ? [new PrivateChannel('boda.ride.'.$this->rideId)] : [];
    }

    public function broadcastAs(): string
    {
        return 'boda.ride.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['ride_id' => $this->rideId, 'status' => $this->status, 'at' => $this->at];
    }
}
