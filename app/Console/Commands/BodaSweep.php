<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\Dispatcher;
use Illuminate\Console\Command;

/** Every minute: advance stalled rides, end searches past their deadline, offline silent and not-ready riders, cancel abandoned and stale rides. */
class BodaSweep extends Command
{
    protected $signature = 'boda:sweep';

    protected $description = 'Advance boda dispatch, end stale searches, mark silent riders offline, cancel abandoned and stale rides';

    public function handle(Dispatcher $dispatcher): int
    {
        $r = $dispatcher->sweep();

        $this->info(sprintf(
            'advanced %d, no_rider %d, offline %d, not_ready %d, abandoned %d, stale_trips %d',
            $r['advanced'], $r['no_rider'], $r['offline'], $r['not_ready'], $r['abandoned'], $r['stale_trips'],
        ));

        return self::SUCCESS;
    }
}
