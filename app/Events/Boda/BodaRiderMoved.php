<?php

declare(strict_types=1);

namespace App\Events\Boda;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The assigned rider's position, only while the ride is accepted, arrived or in_progress.
 * Passenger-only channel: a rider who handed the ride back keeps any old subscription.
 */
class BodaRiderMoved implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $rideId = 0;

    public float $latitude = 0.0;

    public float $longitude = 0.0;

    public int $heading = 0;

    public ?string $recordedAt = null;

    public function __construct(int $rideId, float $latitude, float $longitude, int $heading = 0, ?string $recordedAt = null)
    {
        $this->rideId = $rideId;
        $this->latitude = $latitude;
        $this->longitude = $longitude;
        $this->heading = $heading;
        $this->recordedAt = $recordedAt;
    }

    public function broadcastOn(): array
    {
        return $this->rideId > 0 ? [new PrivateChannel('boda.ride.'.$this->rideId.'.passenger')] : [];
    }

    public function broadcastAs(): string
    {
        return 'boda.rider.moved';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'ride_id' => $this->rideId,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'heading' => $this->heading,
            'recorded_at' => $this->recordedAt,
        ];
    }
}
