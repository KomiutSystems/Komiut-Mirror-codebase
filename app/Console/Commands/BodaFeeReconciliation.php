<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Boda\BodaCommissionPayment;
use App\Services\Boda\CommissionPayments;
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
 * still open (kept, unrouted, prompts without a final answer, alerts). Every
 * credit support made by hand that day (book-paybill, match-paybill, settle-payment
 * --adjusted), and every reversal, line by line: TransID, amount, shortcode, rider id, statement time;
 * and every prompt left open (no automated path can settle it), with its KES.
 * Never a phone, name or account. No operator is recorded for artisan runs.
 */
class BodaFeeReconciliation extends Command
{
    protected $signature = 'boda:fee-reconciliation {--date= : the Nairobi day (Y-m-d), default yesterday}';

    protected $description = 'Daily boda fee totals per shortcode to check against the M-Pesa statement';

    /** Open prompts itemised per brand; the rest are counted. */
    private const MAX_LINES = 200;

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

        // Statement time when Safaricom gave one; a prompt without it, when it was on the phone; else when it settled.
        $when = "coalesce(paid_at, case when via = 'stk' then created_at end, completed_at)";
        $credited = DB::table('boda_commission_payments')->whereNotNull('ledger_id')
            ->whereRaw("{$when} >= ? and {$when} < ?", [$from, $to])
            ->selectRaw("brand, {$code} as code, count(*) as n, sum(amount_cents) as cents, sum(case when mpesa_receipt is null then 1 else 0 end) as receiptless")
            ->groupByRaw("brand, {$code}")->orderByRaw("brand, {$code}")->get();
        $kept = DB::table('boda_paybill_confirmations')->whereNull('payment_id')->whereNotNull('reason')->where('reason', '<>', 'dismissed')
            ->selectRaw('brand, reason, count(*) as n')->groupBy('brand', 'reason')->get();
        // Every prompt no automated path settled, line by line until support settles or closes it.
        $prompts = BodaCommissionPayment::where('via', 'stk')->whereNull('ledger_id')
            ->whereIn('failure', ['unconfirmed', 'unanswered', 'unverified_receipt'])->orderBy('id')->get();
        $alerts = DB::table('platform_notifications')->whereNull('resolved_at')
            ->where(fn ($q) => $q->where('event', 'like', 'boda.payment.%')->orWhere('event', 'like', 'boda.paybill.%'))
            ->selectRaw('brand, count(*) as n')->groupBy('brand')->pluck('n', 'brand');
        $unknownUrl = (int) $kept->where('brand', '')->sum('n');
        // A receipt support matched onto a prompt credited without one: a second KP<id> line on the statement was never credited.
        $adopted = DB::table('platform_notifications')->whereNull('resolved_at')->where('event', 'boda.payment.receipt_adopted')->orderBy('id')->get(['brand', 'data']);
        // By the day support made the credit: a booking is always older than 48h.
        $manual = CommissionPayments::manualCredits()->where('completed_at', '>=', $from)->where('completed_at', '<', $to)->orderBy('id')->get();
        // Prompts support credited by adjustment (settle-payment --adjusted), by the day it was recorded.
        $adjusted = BodaCommissionPayment::query()->join('boda_rider_ledger as l', 'l.reference', '=', DB::raw("'commission_payment:' || boda_commission_payments.id || ':adjusted'"))
            ->where('l.created_at', '>=', $from)->where('l.created_at', '<', $to)->orderBy('boda_commission_payments.id')->get(['boda_commission_payments.*']);
        $reversed = BodaCommissionPayment::query()->join('boda_rider_ledger as l', 'l.reference', '=', DB::raw("'commission_payment:' || boda_commission_payments.id || ':reversal'"))
            ->where('l.created_at', '>=', $from)->where('l.created_at', '<', $to)->orderBy('boda_commission_payments.id')->get(['boda_commission_payments.*']);

        foreach (array_map('strval', array_keys((array) config('boda.commission_payments.brands', []))) as $brand) {
            $codes = $credited->where('brand', $brand)->mapWithKeys(fn (object $r): array => [(string) $r->code => [
                'count' => (int) $r->n, 'kes' => CommissionPolicy::kes((int) $r->cents), 'without_receipt' => (int) $r->receiptless,
            ]])->all();
            $keptBy = $kept->where('brand', $brand)->where('reason', '<>', 'unrouted')->pluck('n', 'reason')->map(fn ($n): int => (int) $n)->all();
            $unrouted = (int) $kept->where('brand', $brand)->where('reason', 'unrouted')->sum('n');
            $openPrompts = $prompts->where('brand', $brand);
            $open = $openPrompts->countBy('failure')->sortKeys()->all();
            $openLines = $openPrompts->take(self::MAX_LINES)->map(fn (BodaCommissionPayment $p): array => [
                'payment_id' => (int) $p->id, 'kes' => CommissionPolicy::kes((int) $p->amount_cents), 'short_code' => (string) $p->short_code,
                'rider_id' => (int) $p->rider_id, 'failure' => (string) $p->failure, 'receipt' => $p->mpesa_receipt,
                'created_at' => $p->created_at->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
            ])->values()->all();
            $openAlerts = (int) ($alerts[$brand] ?? 0);
            $manualLines = $manual->where('brand', $brand)->map(fn (BodaCommissionPayment $p): array => self::creditLine($p) + ['by' => (string) ($p->manual ?? 'book')])
                ->concat($adjusted->where('brand', $brand)->map(fn (BodaCommissionPayment $p): array => self::creditLine($p) + ['by' => 'settle-payment --adjusted']))->values()->all();
            $reversedLines = $reversed->where('brand', $brand)->map(fn (BodaCommissionPayment $p): array => self::creditLine($p))->values()->all();
            $adoptedLines = $adopted->where('brand', $brand)->map(fn (object $a): array => array_intersect_key((array) json_decode((string) $a->data, true),
                array_flip(['payment_id', 'trans_id', 'amount', 'rider_id'])))->values()->all();
            $data = ['date' => $date, 'credited' => $codes, 'kept' => $keptBy, 'unrouted' => $unrouted, 'kept_unknown_url' => $unknownUrl,
                'open_prompts' => $open, 'open_prompt_lines' => $openLines, 'receipts_adopted' => $adoptedLines, 'open_alerts' => $openAlerts, 'manual' => $manualLines, 'reversed' => $reversedLines];
            $pending = array_sum($keptBy) + $unrouted + $unknownUrl + array_sum($open) + $openAlerts + count($manualLines);

            $lines = $codes === [] ? 'nothing credited' : implode('; ', array_map(
                fn (string $c, array $v): string => "{$c}: {$v['count']} = KES {$v['kes']}".($v['without_receipt'] > 0 ? " ({$v['without_receipt']} without receipt)" : ''),
                array_keys($codes), $codes));
            // The summary is cut at 300 chars: every line is in data (manual, reversed) and printed here.
            $summary = "{$brand} {$date}: {$lines}.".($manualLines === [] && $reversedLines === [] ? ''
                : ' Credited by support '.count($manualLines).', reversed '.count($reversedLines).' (each listed; one wrong on the statement: boda:reverse-fee-credit).')
                .' Open: kept '.array_sum($keptBy).", unrouted {$unrouted}, unknown URL {$unknownUrl}, prompts ".array_sum($open).", alerts {$openAlerts}. Tick against the M-Pesa statement.";

            Log::info('boda fee reconciliation', ['brand' => $brand] + $data);
            $this->line($summary);
            foreach ($manualLines as $l) {
                $this->line("  by support: {$l['trans_id']} KES {$l['kes']} on {$l['short_code']} rider {$l['rider_id']} paid {$l['paid_at']} ({$l['by']}, payment {$l['payment_id']})");
            }
            foreach ($reversedLines as $l) {
                $this->line("  reversed: {$l['trans_id']} KES {$l['kes']} rider {$l['rider_id']} (payment {$l['payment_id']})");
            }
            foreach ($openLines as $l) {
                $this->line("  open prompt: payment {$l['payment_id']} KES {$l['kes']} on {$l['short_code']} rider {$l['rider_id']} {$l['failure']}"
                    .($l['receipt'] !== null ? " {$l['receipt']}" : '')." since {$l['created_at']}");
            }
            foreach ($adoptedLines as $l) {
                $this->line('  receipt adopted: payment '.($l['payment_id'] ?? '?').' took '.($l['trans_id'] ?? '?').' (KES '.($l['amount'] ?? '?')
                    .'): a second KP'.($l['payment_id'] ?? '?').' line on the statement was never credited');
            }
            if ($openPrompts->count() > self::MAX_LINES) {
                $this->line('  open prompts not listed: '.($openPrompts->count() - self::MAX_LINES));
            }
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

    /** @return array{payment_id: int, trans_id: string, kes: float, short_code: string, rider_id: int, paid_at: ?string} */
    private static function creditLine(BodaCommissionPayment $p): array
    {
        return ['payment_id' => (int) $p->id, 'trans_id' => (string) ($p->mpesa_receipt ?? 'no receipt'), 'kes' => CommissionPolicy::kes((int) $p->amount_cents),
            'short_code' => (string) $p->short_code, 'rider_id' => (int) $p->rider_id,
            'paid_at' => $p->paid_at?->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s')];
    }
}
