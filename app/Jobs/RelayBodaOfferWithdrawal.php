<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Boda\OfferWithdrawalOutbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RelayBodaOfferWithdrawal implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 10;

    public int $tries = 3;

    public function __construct(public readonly int $withdrawalId)
    {
        $this->onConnection('urgent')->onQueue('urgent')->afterCommit();
    }

    public function handle(OfferWithdrawalOutbox $outbox): void
    {
        $outbox->process($this->withdrawalId);
    }
}
