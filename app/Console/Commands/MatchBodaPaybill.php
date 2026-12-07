<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Boda\BodaRider;
use App\Services\Boda\CommissionPayments;
use App\Services\Boda\CommissionPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Support: credit an unmatched Paybill payment (wrong account typed) to the rider who made it. */
class MatchBodaPaybill extends Command
{
    protected $signature = 'boda:match-paybill {trans_id : the M-Pesa code} {rider : boda rider id}
        {--as-new : book it as a new Paybill payment by the rider, never onto a prompt (a second payment, statement checked)}
        {--any-shortcode : accept a payment to an unlisted shortcode that came on the brand C2B URL (needs --statement-checked)}
        {--statement-checked : the transaction is on the brand M-Pesa statement as kept; required for one kept from an unknown URL or with --any-shortcode}';

    protected $description = 'Attach an unmatched boda fee Paybill payment to a rider and settle it';

    public function handle(CommissionPayments $payments): int
    {
        $rider = BodaRider::find((int) $this->argument('rider'));
        if ($rider === null) {
            $this->error('No such rider.');

            return self::FAILURE;
        }
        $result = $payments->matchPaybill((string) $this->argument('trans_id'), $rider, (bool) $this->option('as-new'), (bool) $this->option('any-shortcode'),
            (bool) $this->option('statement-checked'));
        if (is_string($result)) {
            $this->error(match ($result) {
                'statement_unchecked' => 'statement_unchecked: neither its URL nor its shortcode proves the money reached us. Find it on the M-Pesa statement at KES '
                    .CommissionPolicy::kes((int) DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper(trim((string) $this->argument('trans_id'))))->value('amount_cents'))
                    .' (as kept; another amount there: do not match), then pass --statement-checked.',
                'prompt_receipt_unknown' => CommissionPayments::blockedMessage($payments->blocking()),
                'adjusted' => 'adjusted: its prompt was credited for this TransID by settle-payment --adjusted; nothing more to do.',
                'unmatched' => 'unmatched: kept as '.(DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper(trim((string) $this->argument('trans_id'))))->value('reason') ?? '?')
                    .'. A second payment by this rider on the statement (its prompt paid by another TransID): --as-new.',
                default => $result,
            });

            return self::FAILURE;
        }
        $this->info("payment {$result->id}: {$result->status}, KES ".CommissionPolicy::kes((int) $result->amount_cents).' (check it against the statement)');

        return self::SUCCESS;
    }
}
