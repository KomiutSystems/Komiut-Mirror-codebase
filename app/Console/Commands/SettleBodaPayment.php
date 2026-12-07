<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPayments;
use App\Services\Boda\CommissionPolicy;
use Illuminate\Console\Command;

/** Support: ask M-Pesa again about one fee prompt and settle it if paid; or, from the statement, close it unpaid or credit it (--adjusted). */
class SettleBodaPayment extends Command
{
    protected $signature = 'boda:settle-payment {id : boda commission payment id (a prompt)}
        {--unpaid : close it instead: the statement has no transaction for its KP<id> account (needs --statement-checked)}
        {--adjusted : credit it instead by an adjustment of its amount and close it holding that TransID; on the statement past 48h, never credited (needs --trans-id and --statement-checked)}
        {--trans-id= : with --adjusted, the TransID of its KP<id> line on the statement}
        {--statement-checked : the M-Pesa statement was checked for KP<id>}';

    protected $description = 'Re-check one boda fee prompt with M-Pesa (stkQuery) and settle it if paid, or close it from the statement';

    public function handle(CommissionPayments $payments): int
    {
        if ($this->option('adjusted')) {
            if (! $this->option('statement-checked') || $this->option('unpaid') || trim((string) $this->option('trans-id')) === '') {
                $this->error('Find its KP<id> transaction on the M-Pesa statement first, then pass --trans-id=<TransID> --statement-checked (never with --unpaid).');

                return self::INVALID;
            }
            $closed = $payments->closeAdjusted((int) $this->argument('id'), (string) $this->option('trans-id'));
            if (is_string($closed)) {
                $this->error(match ($closed) {
                    'invalid' => 'invalid: --trans-id is an M-Pesa code (letters and digits).',
                    'within_pull' => 'within_pull: Pull may still deliver it (48h); boda:ingest-paybill now.',
                    'settled' => 'settled: it is already credited; nothing recorded.',
                    'not_open' => 'not_open: it was closed as a duplicate (its money already credited).',
                    'other_receipt' => 'other_receipt: it holds another TransID; check that one on the statement (boda:settle-payment <id> asks M-Pesa).',
                    'receipt_taken' => 'receipt_taken: another payment already holds that TransID; nothing recorded.',
                    default => $closed,
                });

                return self::FAILURE;
            }
            $this->info("payment {$closed->id}: KES ".CommissionPolicy::kes((int) $closed->amount_cents)." credited by adjustment, closed holding {$closed->mpesa_receipt}");

            return self::SUCCESS;
        }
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
            $this->error($result === 'no_checkout' ? 'no_checkout: M-Pesa never gave this prompt a checkout. The hourly Pull finds it if paid; else find its KP payment on the statement: boda:ingest-paybill <brand> <TransID> --short-code=<its shortcode> within 48h, then boda:match-paybill <TransID> <rider>; there past 48h: --adjusted --trans-id=<TransID> --statement-checked; not there: --unpaid --statement-checked.' : $result);

            return self::FAILURE;
        }
        $this->info("payment {$result->id}: {$result->status}");

        return $result->isSettled() ? self::SUCCESS : self::FAILURE;
    }
}
