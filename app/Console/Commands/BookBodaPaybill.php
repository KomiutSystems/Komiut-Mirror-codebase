<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Boda\BodaRider;
use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Support: a hand (BR<rider id>) fee payment on the statement that Safaricom can
 * no longer deliver: paid over Pull's 48h ago, with no copy or trace of it held.
 * A KP<id> (prompt) payment is never booked. Kept as reason "manual", credited
 * once, marked manual (daily reconciliation; boda:reverse-fee-credit).
 */
class BookBodaPaybill extends Command
{
    protected $signature = 'boda:book-paybill {brand} {trans_id : the M-Pesa code} {amount : KES} {short_code} {account : as typed, e.g. BR12}
        {paid_at : when, Nairobi time (Y-m-d H:i:s)}
        {--rider= : boda rider id, if the account does not name one}
        {--statement-checked : required: the transaction is on the M-Pesa statement as given}';

    protected $description = 'Record and credit one boda fee Paybill payment found on the statement that Safaricom can no longer deliver';

    public function handle(CommissionPayments $payments): int
    {
        if (! $this->option('statement-checked')) {
            $this->error('Check the transaction on the M-Pesa statement first, then pass --statement-checked.');

            return self::INVALID;
        }
        $brand = (string) $this->argument('brand');
        if (! array_key_exists($brand, (array) config('boda.commission_payments.brands', []))) {
            $this->error("{$brand}: not a boda brand.");

            return self::INVALID;
        }
        try {
            $paidAt = Carbon::createFromFormat('Y-m-d H:i:s', trim((string) $this->argument('paid_at')), 'Africa/Nairobi')->utc();
        } catch (\Throwable) {
            $this->error('paid_at: Y-m-d H:i:s, Nairobi time.');

            return self::INVALID;
        }
        $amount = (string) $this->argument('amount');
        $rider = $this->option('rider') !== null ? BodaRider::find((int) $this->option('rider')) : null;
        if ($this->option('rider') !== null && $rider === null) {
            $this->error('No such rider.');

            return self::FAILURE;
        }
        $result = $payments->bookPaybill($brand, (string) $this->argument('trans_id'), is_numeric($amount) ? (float) $amount : 0.0,
            (string) $this->argument('short_code'), (string) $this->argument('account'), $paidAt, $rider);
        if (is_string($result)) {
            $this->error(match ($result) {
                'prompt_account' => 'prompt_account: a KP<id> payment is its prompt\'s, never booked. boda:settle-payment <id> asks M-Pesa; kept, boda:match-paybill; '
                    .'within 48h, boda:ingest-paybill; not on the statement, boda:settle-payment <id> --unpaid --statement-checked.',
                'within_pull' => 'within_pull: Pull may still deliver it. boda:ingest-paybill now, or book from '
                    .CommissionPayments::bookableFrom($paidAt)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s').' Nairobi.',
                'already_kept' => 'already_kept: Safaricom\'s copy is held, use boda:match-paybill.',
                'in_log' => 'in_log: Safaricom delivered its C2B body (mpesa_logs): boda:ingest-paybill --from-log, then boda:match-paybill if kept.',
                'in_pull_log' => 'in_pull_log: Pull returned it and recording it failed (see the error log): fix that, then boda:ingest-paybill within 48h.',
                'refused_callback' => 'refused_callback: Safaricom posted it and the address check refused it (refused_callbacks '
                    .implode(', ', $payments->refusedCallbackIds()).'): payments:replay-refused once the sender is confirmed.',
                'already_paid' => 'already_paid: a fee payment holds that TransID.',
                default => $result,
            });

            return self::FAILURE;
        }
        $this->info("payment {$result->id}: {$result->status}");

        return self::SUCCESS;
    }
}
