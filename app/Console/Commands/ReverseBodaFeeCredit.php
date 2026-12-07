<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;

/**
 * Support: reverse a fee credit made by hand (book-paybill, match-paybill) that
 * the statement shows wrong. Appends one -amount ledger adjustment (audited),
 * once per payment; the payment and its TransID stay as they are. A wrong rider:
 * reverse here, then credit the right one with a ledger adjustment.
 */
class ReverseBodaFeeCredit extends Command
{
    protected $signature = 'boda:reverse-fee-credit {payment : boda commission payment id}
        {--reason= : why, e.g. "TransID typed wrong, not on the statement" (audit log only)}';

    protected $description = 'Reverse one boda fee credit support made by hand';

    public function handle(CommissionPayments $payments): int
    {
        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('--reason is required.');

            return self::INVALID;
        }
        $result = $payments->reverseManualCredit((int) $this->argument('payment'), $reason);
        if (is_string($result)) {
            $this->error($result === 'not_manual' ? 'not_manual: only a credit support made (book-paybill, match-paybill, settle-payment --adjusted) is reversed here.' : $result);

            return self::FAILURE;
        }
        $this->info("payment {$this->argument('payment')}: reversed (ledger {$result->id}, KES {$result->amount})");

        return self::SUCCESS;
    }
}
