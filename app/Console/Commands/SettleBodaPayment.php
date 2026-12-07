<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;

/** Support: ask M-Pesa again about one fee prompt and settle it if paid. */
class SettleBodaPayment extends Command
{
    protected $signature = 'boda:settle-payment {id : boda commission payment id (a prompt)}';

    protected $description = 'Re-check one boda fee prompt with M-Pesa (stkQuery) and settle it if paid';

    public function handle(CommissionPayments $payments): int
    {
        $result = $payments->settleByQuery((int) $this->argument('id'));
        if (is_string($result)) {
            $this->error($result === 'no_checkout' ? 'no_checkout: M-Pesa never gave this prompt a checkout. The hourly Pull finds it if paid; else find its KP payment on the statement: boda:ingest-paybill <brand> <TransID> --short-code=<its shortcode> within 48h, then boda:match-paybill <TransID> <rider>; older: boda:book-paybill.' : $result);

            return self::FAILURE;
        }
        $this->info("payment {$result->id}: {$result->status}");

        return $result->isSettled() ? self::SUCCESS : self::FAILURE;
    }
}
