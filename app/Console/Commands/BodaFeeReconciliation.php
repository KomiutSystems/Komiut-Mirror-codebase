<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\CommissionPolicy;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Daily: per brand and shortcode, what fee payments were credited on the day
 * (count, KES), for support to tick against the M-Pesa statement, plus what is
 * still open (kept, unrouted, prompts without a final answer, alerts). Counts
 * and totals only: no TransIDs, phones, accounts or riders.
 */
class BodaFeeReconciliation extends Command
{
    protected $signature = 'boda:fee-reconciliation {--date= : the Nairobi day (Y-m-d), default yesterday}';

    protected $description = 'Daily boda fee totals per shortcode to check against the M-Pesa statement';

    public function handle(PlatformNotifier $notifier): int
    {
        try {
            $day = $this->option('date') !== null
                ? Carbon::createFromFormat('!Y-m-d', trim((string) $this->option('date')), 'Africa/Nairobi')
                : now('Africa/Nairobi')->subDay()->startOfDay();
        } catch (\Throwable) {
            $day = null;
        }
        if (! $day instanceof Carbon) {
            $this->error('--date: Y-m-d.');

            return self::INVALID;
        }
        $date = $day->format('Y-m-d');
        $from = $day->copy()->utc();
        $to = $day->copy()->addDay()->utc();
        $code = "ltrim(coalesce(short_code, ''), '0')";

        // Statement time when Safaricom gave one, else when it settled.
        $credited = DB::table('boda_commission_payments')->whereNotNull('ledger_id')
            ->whereRaw('coalesce(paid_at, completed_at) >= ? and coalesce(paid_at, completed_at) < ?', [$from, $to])
            ->selectRaw("brand, {$code} as code, count(*) as n, sum(amount_cents) as cents, sum(case when mpesa_receipt is null then 1 else 0 end) as receiptless")
            ->groupByRaw("brand, {$code}")->orderByRaw("brand, {$code}")->get();
        $kept = DB::table('boda_paybill_confirmations')->whereNull('payment_id')->whereNotNull('reason')->where('reason', '<>', 'dismissed')
            ->selectRaw('brand, reason, count(*) as n')->groupBy('brand', 'reason')->get();
        $prompts = DB::table('boda_commission_payments')->where('via', 'stk')->whereNull('ledger_id')
            ->whereIn('failure', ['unconfirmed', 'unanswered', 'unverified_receipt'])
            ->selectRaw('brand, failure, count(*) as n')->groupBy('brand', 'failure')->get();
        $alerts = DB::table('platform_notifications')->whereNull('resolved_at')
            ->where(fn ($q) => $q->where('event', 'like', 'boda.payment.%')->orWhere('event', 'like', 'boda.paybill.%'))
            ->selectRaw('brand, count(*) as n')->groupBy('brand')->pluck('n', 'brand');
        $unknownUrl = (int) $kept->where('brand', '')->sum('n');

        foreach (array_map('strval', array_keys((array) config('boda.commission_payments.brands', []))) as $brand) {
            $codes = $credited->where('brand', $brand)->mapWithKeys(fn (object $r): array => [(string) $r->code => [
                'count' => (int) $r->n, 'kes' => CommissionPolicy::kes((int) $r->cents), 'without_receipt' => (int) $r->receiptless,
            ]])->all();
            $keptBy = $kept->where('brand', $brand)->where('reason', '<>', 'unrouted')->pluck('n', 'reason')->map(fn ($n): int => (int) $n)->all();
            $unrouted = (int) $kept->where('brand', $brand)->where('reason', 'unrouted')->sum('n');
            $open = $prompts->where('brand', $brand)->pluck('n', 'failure')->map(fn ($n): int => (int) $n)->all();
            $openAlerts = (int) ($alerts[$brand] ?? 0);
            $data = ['date' => $date, 'credited' => $codes, 'kept' => $keptBy, 'unrouted' => $unrouted, 'kept_unknown_url' => $unknownUrl,
                'open_prompts' => $open, 'open_alerts' => $openAlerts];
            $pending = array_sum($keptBy) + $unrouted + $unknownUrl + array_sum($open) + $openAlerts;

            $lines = $codes === [] ? 'nothing credited' : implode('; ', array_map(
                fn (string $c, array $v): string => "{$c}: {$v['count']} = KES {$v['kes']}".($v['without_receipt'] > 0 ? " ({$v['without_receipt']} without receipt)" : ''),
                array_keys($codes), $codes));
            $summary = "{$brand} {$date}: {$lines}. Open: kept ".array_sum($keptBy).", unrouted {$unrouted}, unknown URL {$unknownUrl}, prompts "
                .array_sum($open).", alerts {$openAlerts}. Tick against the M-Pesa statement.";

            Log::info('boda fee reconciliation', ['brand' => $brand] + $data);
            $this->line($summary);
            try {
                $notifier->dispatch(new PlatformEvent(
                    event: 'boda.fee_reconciliation',
                    severity: $pending > 0 ? 'high' : 'normal',
                    class: 'alert',
                    title: "Boda fee reconciliation {$date}",
                    summary: $summary,
                    brand: $brand,
                    subject: ['type' => 'boda_fee_reconciliation', 'id' => $date],
                    data: $data,
                    dedupeKey: "boda.fee_reconciliation:{$brand}:{$date}",
                    windowMinutes: 1440,
                ));
            } catch (\Throwable $e) {
                report(new \RuntimeException('boda fee reconciliation: alert failed: '.$e::class));
            }
        }

        return self::SUCCESS;
    }
}
