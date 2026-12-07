<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\Dispatcher;
use Illuminate\Console\Command;

/** Every minute: reconcile withdrawals, advance dispatch and close stale rides. */
class BodaSweep extends Command
{
    protected $signature = 'boda:sweep';

    protected $description = 'Advance boda dispatch, end stale searches, mark silent riders offline, cancel abandoned and stale rides';

    public function handle(Dispatcher $dispatcher): int
    {
        $r = $dispatcher->sweep();

        $this->info(sprintf(
            'advanced %d, no_rider %d, offline %d, not_ready %d, withdrawn %d, abandoned %d, stale_trips %d, missed_offers %d, commission_unpaid %d',
            $r['advanced'], $r['no_rider'], $r['offline'], $r['not_ready'], $r['withdrawn'], $r['abandoned'], $r['stale_trips'], $r['missed_offers'], $r['commission_unpaid'],
        ));

        return self::SUCCESS;
    }
}
