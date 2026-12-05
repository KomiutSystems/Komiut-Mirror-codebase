<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\OfferWithdrawalOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RecoverBodaOfferWithdrawals extends Command
{
    protected $signature = 'boda:recover-offer-withdrawals {--limit=100}';

    protected $description = 'Retry committed offer withdrawal publications in bounded batches';

    public function handle(OfferWithdrawalOutbox $outbox): int
    {
        $queued = $outbox->recover((int) $this->option('limit'));
        $overdue = DB::table('boda_offer_withdrawals')->whereNull('completed_at')
            ->where('occurred_at', '<', now()->subMinute())->count();
        if ($overdue > 0) {
            Log::warning('boda.offer_withdrawal_backlog', ['overdue' => $overdue, 'queued' => $queued]);
        }
        $this->info("Queued {$queued} offer withdrawals; {$overdue} pending over one minute.");

        return self::SUCCESS;
    }
}
