<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Events\Boda\BodaRiderMoved;
use App\Models\User;
use App\Services\Boda\Presence;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Who may listen to a boda ride: the routes/channels.php callbacks, called directly (no Pusher SDK locally). */
final class BodaChannelTest extends QueueTestCase
{
    use BodaFixtures;

    private function admits(User $user, string $pattern, int $rideId): bool
    {
        $callback = app(BroadcastManager::class)->driver()->getChannels()[$pattern];

        return (bool) $callback($user, $rideId);
    }

    #[Test]
    public function the_rider_position_channel_admits_the_passenger_only(): void
    {
        $passenger = $this->makePassenger();
        $riderUser = $this->makePassenger();
        $ride = $this->rideAcceptedBy($this->makeRider($riderUser), $passenger);
        $stranger = $this->makePassenger();

        $this->assertTrue($this->admits($passenger, 'boda.ride.{rideId}', $ride->id));
        $this->assertTrue($this->admits($riderUser, 'boda.ride.{rideId}', $ride->id));
        $this->assertFalse($this->admits($stranger, 'boda.ride.{rideId}', $ride->id));

        $this->assertTrue($this->admits($passenger, 'boda.ride.{rideId}.passenger', $ride->id));
        $this->assertFalse($this->admits($riderUser, 'boda.ride.{rideId}.passenger', $ride->id));
        $this->assertFalse($this->admits($stranger, 'boda.ride.{rideId}.passenger', $ride->id));
        $this->assertFalse($this->admits($passenger, 'boda.ride.{rideId}.passenger', 999999));
    }

    #[Test]
    public function rider_pings_go_to_the_passenger_channel_not_the_shared_one(): void
    {
        $rider = $this->makeRider();
        $presence = app(Presence::class);
        $p = $presence->goOnline($rider, $this->pickupLat, $this->pickupLng);
        $ride = $this->rideAcceptedBy($rider);

        $presence->announce($rider, $p);

        Event::assertDispatched(BodaRiderMoved::class, fn (BodaRiderMoved $e): bool => array_map(fn ($c) => $c->name, $e->broadcastOn())
            === ['private-boda.ride.'.$ride->id.'.passenger']);
    }
}
