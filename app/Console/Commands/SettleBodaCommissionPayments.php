<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;

/** Ages out unanswered fee prompts and re-asks Daraja about any not yet settled. */
class SettleBodaCommissionPayments extends Command
{
    protected $signature = 'boda:settle-commission-payments';

    protected $description = 'Time out unanswered boda fee prompts and settle any Daraja confirms as paid';

    public function handle(CommissionPayments $payments): int
    {
        // Recovery first: nothing is closed past the lookback before it was asked about once more.
        $r = $payments->recover();
        $expired = $payments->expire();
        if ($expired + $r['recovered'] + $r['closed'] + $r['failures'] > 0) {
            $this->info("timed_out={$expired} recovered={$r['recovered']} closed={$r['closed']} failures={$r['failures']}");
        }

        return self::SUCCESS;
    }
}
