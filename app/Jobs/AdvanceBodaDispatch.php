<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Services\Boda\Dispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Moves a ride on when its offer window closes. Idempotent: offerNext keeps a
 * live offer and ignores a ride that is no longer requested. Polls and
 * boda:sweep cover a late or lost job.
 */
final class AdvanceBodaDispatch implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $rideId) {}

    public function handle(Dispatcher $dispatcher): void
    {
        $ride = BodaRide::find($this->rideId);
        if ($ride === null || $ride->status !== RideStatus::Requested) {
            return;
        }

        $dispatcher->offerNext($ride);
    }
}
