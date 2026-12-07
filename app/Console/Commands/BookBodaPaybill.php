<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Boda\BodaRider;
use App\Services\Boda\CommissionPayments;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Support: a fee payment on the statement we do not hold. Never gated on Pull:
 * refused when Safaricom's own copy is kept (row or body) or it is credited, or,
 * credited as new, when the rider has a payment of that amount within the hour.
 * Kept as reason "manual" with what support read, then matched like
 * boda:match-paybill: credited at most once per TransID, a KP payment on its prompt.
 */
class BookBodaPaybill extends Command
{
    protected $signature = 'boda:book-paybill {brand} {trans_id : the M-Pesa code} {amount : KES} {short_code} {account : as typed, e.g. BR12 or KP34}
        {paid_at : when, Nairobi time (Y-m-d H:i:s)}
        {--rider= : boda rider id, if the account does not name one}
        {--as-new : book it as a new Paybill payment, never onto a prompt (as match-paybill --as-new)}
        {--statement-checked : required: the transaction is on the M-Pesa statement as given}';

    protected $description = 'Record and credit one boda fee payment found on the statement that we do not hold';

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
            (string) $this->argument('short_code'), (string) $this->argument('account'), $paidAt, $rider, (bool) $this->option('as-new'));
        if (is_string($result)) {
            $this->error(match ($result) {
                'already_kept' => 'already_kept: Safaricom\'s copy is held, use boda:match-paybill.',
                'prompt_receipt_unknown' => CommissionPayments::blockedMessage($payments->blocking()),
                'in_log' => 'in_log: its body is kept, use boda:ingest-paybill --from-log.',
                'possible_duplicate' => 'possible_duplicate: payment(s) '.implode(', ', $payments->duplicates()).' of that rider, same amount, within an hour, '
                    .'may be this transaction typed wrong. Check the statement: both there, retry with --as-new.',
                default => $result,
            });

            return self::FAILURE;
        }
        $this->info("payment {$result->id}: {$result->status}");

        return self::SUCCESS;
    }
}
