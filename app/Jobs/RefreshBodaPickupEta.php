<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Services\Boda\PickupEta;
use App\Services\Boda\Presence;
use App\Services\Routing\Point;
use App\Services\Routing\Router;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One router call for the passenger's minutes_to_pickup. Default queue, never urgent (push jobs only).
 * A road answer only; estimates, a breaker or an outage read as null.
 */
final class RefreshBodaPickupEta implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 10;

    public function __construct(public readonly int $rideId, public readonly int $riderId) {}

    public function handle(Presence $presence, Router $router, PickupEta $eta): void
    {
        $ride = BodaRide::find($this->rideId);
        if ($ride === null || $ride->status !== RideStatus::Accepted || (int) $ride->rider_id !== $this->riderId) {
            $eta->store($this->rideId, $this->riderId, null);
            $eta->park($this->rideId, $this->riderId);

            return;
        }

        $rider = BodaRider::find($this->riderId);
        $p = $rider !== null ? $presence->live($rider) : null;
        if ($p === null || $p->latitude === null || $p->longitude === null || $p->recorded_at === null
            || $p->recorded_at->lt(now()->subSeconds(Presence::freshSeconds()))) {
            $eta->store($this->rideId, $this->riderId, null);

            return;
        }

        $cells = $router->toOne(
            [0 => new Point((float) $p->latitude, (float) $p->longitude)],
            new Point((float) $ride->pickup_latitude, (float) $ride->pickup_longitude),
        );
        $cell = $cells[0] ?? null;
        if ($cell === null || $cell->source !== 'road') {
            $eta->store($this->rideId, $this->riderId, null);

            return;
        }

        // RouteResult::displaySeconds's speed model; engine seconds never reach the app.
        $minutes = max(1, (int) ceil($cell->distanceKm / max(1.0, (float) config('boda.avg_kmh', 22)) * 60));
        $eta->store($this->rideId, $this->riderId, $minutes);
    }
}
