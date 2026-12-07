<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;

/** Support: ask M-Pesa again about one fee prompt and settle it if paid, or close it once the statement shows it unpaid. */
class SettleBodaPayment extends Command
{
    protected $signature = 'boda:settle-payment {id : boda commission payment id (a prompt)}
        {--unpaid : close it instead: the statement has no transaction for its KP<id> account (needs --statement-checked)}
        {--statement-checked : the M-Pesa statement was checked for KP<id>}';

    protected $description = 'Re-check one boda fee prompt with M-Pesa (stkQuery) and settle it if paid, or close it as unpaid from the statement';

    public function handle(CommissionPayments $payments): int
    {
        if ($this->option('unpaid')) {
            if (! $this->option('statement-checked')) {
                $this->error('Check the M-Pesa statement for the prompt\'s KP<id> account first, then pass --statement-checked.');

                return self::INVALID;
            }
            $closed = $payments->closeUnpaid((int) $this->argument('id'));
            if (is_string($closed)) {
                $this->error($closed === 'holds_receipt' ? 'holds_receipt: it names its transaction; check that on the statement and ask M-Pesa again (boda:settle-payment <id>).' : $closed);

                return self::FAILURE;
            }
            $this->info("payment {$closed->id}: {$closed->status}");

            return self::SUCCESS;
        }
        $result = $payments->settleByQuery((int) $this->argument('id'));
        if (is_string($result)) {
            $this->error($result === 'no_checkout' ? 'no_checkout: M-Pesa never gave this prompt a checkout. The hourly Pull finds it if paid; else find its KP payment on the statement: boda:ingest-paybill <brand> <TransID> --short-code=<its shortcode> within 48h, then boda:match-paybill <TransID> <rider>; not there: --unpaid --statement-checked.' : $result);

            return self::FAILURE;
        }
        $this->info("payment {$result->id}: {$result->status}");

        return $result->isSettled() ? self::SUCCESS : self::FAILURE;
    }
}
