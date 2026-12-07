<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\PaybillPull;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Support: record one fee payment we never received, by its M-Pesa code. Only
 * what Safaricom vouches for: found by Daraja Pull (last 48h), or --from-log, the
 * body our own C2B URL kept in mpesa_logs. Then the live path: kept, routed,
 * credited at most once. A row kept without a time is asked for again.
 * --short-code asks one shortcode only (e.g. an earlier one). Older and not in
 * the log: boda:book-paybill, statement checked.
 */
class IngestBodaPaybill extends Command
{
    protected $signature = 'boda:ingest-paybill {brand} {trans_id : the M-Pesa code}
        {--from-log : replay the body the C2B URL kept in mpesa_logs instead of asking Pull}
        {--hours=48 : how far back to pull, at most 48}
        {--short-code= : pull only this shortcode (default: every current and listed earlier one)}';

    protected $description = 'Record one boda fee payment Safaricom never confirmed, verified by Daraja Pull or our kept body';

    public function handle(PaybillPull $pull): int
    {
        $brand = (string) $this->argument('brand');
        $transId = strtoupper(trim((string) $this->argument('trans_id')));
        $kept = DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->first();
        // Kept without a time and unlinked: asked again, so the time Safaricom gives lets it route.
        if ($kept !== null && ($kept->paid_at !== null || $kept->payment_id !== null)) {
            $this->info("{$transId} is already kept: ".($kept->payment_id !== null ? "payment {$kept->payment_id}" : "reason {$kept->reason}, see boda:match-paybill"));

            return self::SUCCESS;
        }
        // Only a settled holder is done; an unsettled one (unverified callback receipt) is proven by Pull.
        $holder = DB::table('boda_commission_payments')->where('mpesa_receipt', $transId)->whereNotNull('ledger_id')->value('id');
        if ($holder !== null) {
            $this->info("{$transId} is already the receipt of payment {$holder}.");

            return self::SUCCESS;
        }
        if ($this->option('from-log')) {
            $outcome = $pull->replayLogs($transId)[$transId] ?? 'not_in_log';
        } else {
            if (! in_array($brand, $pull->brands(), true)) {
                $this->error("{$brand}: no Daraja consumer keys or shortcode.");

                return self::FAILURE;
            }
            $hours = min(max(1, (int) $this->option('hours')), PaybillPull::MAX_HOURS);
            $code = trim((string) $this->option('short-code'));
            $r = $pull->pull($brand, now()->subHours($hours), now(), $transId, $code !== '' ? [$code] : null);
            $outcome = $r['outcomes'][$transId] ?? ($r['ok'] ? 'not_found_in_pull' : 'no_answer');
        }
        $this->line("{$transId}: {$outcome}");

        return in_array($outcome, ['settled', 'duplicate', 'unmatched', 'wrong_shortcode', 'kept'], true) ? self::SUCCESS : self::FAILURE;
    }
}
