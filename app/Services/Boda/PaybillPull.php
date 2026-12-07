<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Models\MpesaLog;
use App\Services\Mpesa\DarajaClient;
use App\Services\Mpesa\PullTransactionImporter;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The backstop for fee payments Safaricom took but never confirmed to us. First
 * replays confirmation bodies kept in mpesa_logs that never became a row, then
 * asks Daraja Pull for each brand's shortcodes and feeds every TransID we don't
 * hold through recordPaybill, so dedupe and routing are the live ones. All HTTP
 * runs before any write, never inside a transaction.
 *
 * Pull's trxDate zone is not trusted: it is checked against receipts we hold.
 * With nothing to check against, the time is left out, so a KP payment can't
 * land on a prompt by a guessed time: it is kept for support instead, and a
 * later pull that can judge the clock (or the live copy) supplies the time.
 *
 * Each shortcode's pulled_to is where the last fully answered window ended: the
 * next run starts there (at most 48h back), so an outage is pulled once it ends.
 */
final class PaybillPull
{
    /** Pages beyond this are a runaway. */
    private const MAX_PAGES = 50;

    /** Confirmations younger than this may still be on their way. */
    private const LAG_MINUTES = 10;

    /** Safaricom keeps about this much. */
    public const MAX_HOURS = 48;

    public function __construct(private readonly CommissionPayments $payments) {}

    /** @return list<string> brands with a shortcode and consumer keys */
    public function brands(): array
    {
        return array_values(array_filter(array_map('strval', array_keys((array) config('boda.commission_payments.brands', []))),
            fn (string $b): bool => $this->payments->c2bClient($b) !== null));
    }

    /**
     * Bodies the C2B URL kept in mpesa_logs whose TransID has no confirmation row
     * (recording failed): sent through the same path again.
     *
     * @return array<string, string> trans_id => outcome
     */
    public function replayLogs(?string $transId = null, int $hours = self::MAX_HOURS): array
    {
        // One asked for by support may also be a row kept without a time: its kept body supplies it.
        $q = MpesaLog::query()->where('ip_address', 'like', 'boda-c2b:%')->where('trans_id', '<>', '')
            ->whereNotExists(fn ($s) => $s->from('boda_paybill_confirmations as c')->whereColumn('c.trans_id', 'mpesa_logs.trans_id')
                ->when($transId !== null, fn ($s) => $s->where(fn ($s) => $s->whereNotNull('c.paid_at')->orWhereNotNull('c.payment_id'))));
        $q = $transId !== null ? $q->where('trans_id', strtoupper(trim($transId)))
            : $q->where('created_at', '>=', now()->subHours($hours))->where('created_at', '<', now()->subMinutes(2));
        $out = [];
        foreach ($q->orderBy('id')->limit(200)->get() as $log) {
            $brand = substr((string) $log->ip_address, strlen('boda-c2b:'));
            $fields = json_decode((string) $log->log, true);
            if (! is_array($fields) || ($brand !== '' && ! array_key_exists($brand, (array) config('boda.commission_payments.brands', [])))) {
                $out[(string) $log->trans_id] = 'unreadable';

                continue;
            }
            try {
                $out[(string) $log->trans_id] = $brand === ''
                    ? ($this->payments->keep('', $fields, 'unknown_url') !== null ? 'kept' : 'invalid')
                    : $this->payments->recordPaybill($brand, $fields);
            } catch (\Throwable $e) {
                $out[(string) $log->trans_id] = 'failed';
                Log::error('boda paybill: replaying a kept body failed', ['brand' => $brand, 'trans_id' => $log->trans_id, 'exception' => $e::class]);
            }
        }
        if ($out !== []) {
            Log::warning('boda paybill: kept bodies replayed', ['outcomes' => $out]);
        }

        return $out;
    }

    /**
     * Pull the brand's shortcodes over the window and record what we don't hold.
     * $only limits recording to one TransID (support).
     *
     * @return array{ok: bool, pulled: int, missing: list<string>, outcomes: array<string, string>, unanswered: list<string>, clean: list<string>}
     */
    public function pull(string $brand, Carbon $from, Carbon $to, ?string $only = null): array
    {
        $out = ['ok' => true, 'pulled' => 0, 'missing' => [], 'outcomes' => [], 'unanswered' => [], 'clean' => []];
        $client = $this->payments->c2bClient($brand);
        if ($client === null) {
            return ['ok' => false] + $out;
        }
        $only = $only !== null ? strtoupper(trim($only)) : null;

        // Every page first: no write until Safaricom has answered.
        $byCode = [];
        foreach ($this->codes($brand) as $code) {
            $rows = $this->fetch($client, $code, $from, $to);
            if ($rows === null) {
                $out['unanswered'][] = $code;
                $out['ok'] = false;

                continue;
            }
            $byCode[] = [$code, $rows];
        }

        foreach ($byCode as [$code, $rows]) {
            $payments = $this->payments($rows, ! $this->allAccounts($brand, $code));
            $out['pulled'] += count($payments);
            if ($payments === []) {
                $this->alertIfBlind($brand, $code, $from, $to);
                $out['clean'][] = $code;

                continue;
            }
            $ids = array_map('strval', array_keys($payments));
            $kept = DB::table('boda_paybill_confirmations')->whereIn('trans_id', $ids)->get(['trans_id', 'paid_at', 'payment_id'])->keyBy('trans_id');
            $receipts = DB::table('boda_commission_payments')->whereIn('mpesa_receipt', $ids)->pluck('paid_at', 'mpesa_receipt');
            $utc = $this->clock($payments, $kept->map(fn (object $k) => $k->paid_at)->union($receipts)->all());

            $clean = true;
            foreach ($payments as $transId => $row) {
                $transId = (string) $transId;
                $k = $kept->get($transId);
                // Kept without a time and still unlinked: recorded again once the clock is known.
                $untimed = $k !== null && $k->paid_at === null && $k->payment_id === null && $utc !== null;
                if (($k !== null && ! $untimed) || $receipts->has($transId) || ($only !== null && $transId !== $only)) {
                    continue;
                }
                $out['missing'][] = $transId;
                $out['outcomes'][$transId] = $this->record($brand, $code, $transId, $row, $utc);
                $clean = $clean && $out['outcomes'][$transId] !== 'failed';
            }
            if ($clean) {
                $out['clean'][] = $code;
            }
        }
        if ($out['missing'] !== [] && $only === null) {
            $this->alertRecovered($brand, $out['outcomes']);
        }

        return $out;
    }

    /**
     * Scheduled: replay, then pull each brand over the last $hours, or from where
     * its last fully answered pull ended if that is earlier (at most 48h back).
     *
     * @param  list<string>|null  $brands
     */
    public function run(int $hours = 3, ?array $brands = null): array
    {
        $result = ['replayed' => $this->replayLogs(null, min(max(6, $hours), self::MAX_HOURS)), 'pulled' => []];
        $to = now()->subMinutes(self::LAG_MINUTES);
        $floor = now()->subHours(self::MAX_HOURS);
        foreach ($brands ?? $this->brands() as $brand) {
            $from = now()->subHours(min(max(1, $hours), self::MAX_HOURS));
            $state = DB::table('boda_pull_shortcodes')->where('brand', $brand)->get()->keyBy('short_code');
            foreach ($this->codes($brand) as $code) {
                $mark = $state->get($code)?->pulled_to;
                if ($mark === null) {
                    continue;
                }
                $mark = Carbon::parse((string) $mark, 'UTC');
                if ($mark->lt($floor)) {
                    $this->alertGap($brand, $code, $mark);
                }
                $from = $from->min($mark->max($floor));
            }
            $r = $this->pull($brand, $from, $to);
            foreach ($r['clean'] as $code) {
                DB::table('boda_pull_shortcodes')->upsert([[
                    'brand' => $brand, 'short_code' => $code, 'pulled_to' => $to, 'created_at' => now(), 'updated_at' => now(),
                ]], ['brand', 'short_code'], ['pulled_to', 'updated_at']);
            }
            $failing = array_values(array_diff($this->codes($brand), $r['clean']));
            if ($failing !== []) {
                Log::warning('boda paybill pull: Safaricom did not answer', ['brand' => $brand, 'short_codes' => $failing]);
                $this->alertStale($brand, $failing, $state);
            }
            $result['pulled'][$brand] = $r;
        }

        return $result;
    }

    /**
     * Every account on the brand's registered Paybill: its live URL receives them all
     * anyway. A prompt shortcode not C2B-registered here may be shared: BR/KP only.
     */
    private function allAccounts(string $brand, string $code): bool
    {
        return CommissionPayments::paybillRegistered($brand) && ltrim($code, '0') === ltrim((string) $this->payments->paybillShortCode($brand), '0');
    }

    /**
     * The brand's Paybill and prompt shortcodes.
     *
     * @return list<string>
     */
    public function codes(string $brand): array
    {
        $codes = [];
        foreach ([$this->payments->paybillShortCode($brand), $this->payments->shortCode($brand)] as $code) {
            if ($code !== null) {
                $codes[ltrim($code, '0')] = $code;
            }
        }

        return array_values($codes);
    }

    /** @return list<mixed>|null null when a page went unanswered */
    private function fetch(DarajaClient $client, string $code, Carbon $from, Carbon $to): ?array
    {
        $rows = [];
        for ($page = 0, $offset = 0; $page < self::MAX_PAGES; $page++) {
            $res = $client->pullQuery($code, self::nairobi($from), self::nairobi($to), $offset);
            if ($res === null) {
                return null;
            }
            $batch = PullTransactionImporter::rowsOf($res);
            if ($batch === []) {
                break;
            }
            array_push($rows, ...$batch);
            $offset += count($batch);
        }

        return $rows;
    }

    /**
     * Customer payments (the importer's type rule keeps sweeps and transfers out),
     * to a BR/KP account only when $feeAccountsOnly.
     *
     * @param  list<mixed>  $rows
     * @return array<string, array<string, mixed>> trans_id => lower-cased row
     */
    private function payments(array $rows, bool $feeAccountsOnly = true): array
    {
        $out = [];
        foreach ($rows as $raw) {
            $row = array_change_key_case((array) $raw, CASE_LOWER);
            $type = strtolower((string) ($row['transactiontype'] ?? ''));
            $id = strtoupper(trim((string) ($row['transactionid'] ?? '')));
            $ref = (string) ($row['billreference'] ?? '');
            // Only BR/KP accounts: a shortcode shared with other collections must not flood support with their payments.
            if ((float) ($row['amount'] ?? 0) <= 0 || ($type !== '' && ! str_contains($type, 'c2b')) || preg_match('/^[A-Z0-9]{1,32}$/', $id) !== 1
                || ($feeAccountsOnly && CommissionPayments::riderIdFromAccount($ref) === null && CommissionPayments::paymentIdFromAccount($ref) === null)) {
                continue;
            }
            $out[$id] = $row;
        }
        uasort($out, fn (array $a, array $b): int => strcmp((string) ($a['trxdate'] ?? ''), (string) ($b['trxdate'] ?? '')));

        return $out;
    }

    /**
     * How to read trxDate, judged on receipts we hold: false = Nairobi digits,
     * true = UTC, null = can't tell (no overlap, or neither agrees).
     *
     * @param  array<string, array<string, mixed>>  $payments
     * @param  array<string, mixed>  $held  trans_id => our paid_at (UTC)
     */
    private function clock(array $payments, array $held): ?bool
    {
        foreach ([false, true] as $utc) {
            $drifts = [];
            foreach ($held as $id => $paidAt) {
                $pulled = PullTransactionImporter::wallClock((string) ($payments[(string) $id]['trxdate'] ?? ''), $utc);
                if ($pulled !== null && $paidAt !== null) {
                    $ours = Carbon::parse((string) $paidAt, 'UTC')->setTimezone('Africa/Nairobi')->shiftTimezone('UTC');
                    $drifts[] = abs($ours->diffInSeconds($pulled, false));
                }
            }
            if ($drifts !== []) {
                sort($drifts);
                if ($drifts[intdiv(count($drifts), 2)] <= PullTransactionImporter::MAX_CLOCK_DRIFT) {
                    return $utc;
                }
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $row */
    private function record(string $brand, string $code, string $transId, array $row, ?bool $utc): string
    {
        try {
            MpesaLog::create(['trans_id' => $transId, 'log' => json_encode($row), 'ip_address' => 'boda-pull:'.$brand]);
        } catch (\Throwable $e) {
            Log::error('boda paybill pull: raw row not kept', ['brand' => $brand, 'trans_id' => $transId, 'exception' => $e::class]);
        }
        $when = $utc === null ? null : PullTransactionImporter::wallClock((string) ($row['trxdate'] ?? ''), $utc);
        try {
            return $this->payments->recordPaybill($brand, [
                'TransactionType' => (string) ($row['transactiontype'] ?? ''), 'TransID' => $transId,
                'TransTime' => $when?->format('YmdHis') ?? '', 'TransAmount' => (string) $row['amount'],
                'BusinessShortCode' => $code, 'BillRefNumber' => (string) ($row['billreference'] ?? ''),
                'MSISDN' => (string) ($row['msisdn'] ?? ''), 'Source' => 'daraja-pull',
            ]);
        } catch (\Throwable $e) {
            Log::error('boda paybill pull: recording failed', ['brand' => $brand, 'trans_id' => $transId, 'exception' => $e::class]);

            return 'failed';
        }
    }

    /** @param  array<string, string>  $outcomes */
    private function alertRecovered(string $brand, array $outcomes): void
    {
        $ids = array_map('strval', array_keys($outcomes));
        sort($ids);
        $list = implode(', ', array_map(fn (string $id): string => "{$id} ({$outcomes[$id]})", $ids));
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.pulled',
            severity: 'high',
            class: 'alert',
            title: 'Boda fee payments Safaricom never confirmed',
            summary: count($ids)." fee payment(s) on the {$brand} shortcodes were never confirmed by Safaricom and were recorded from Pull: {$list}.",
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'pulled'],
            data: ['trans_ids' => $ids, 'outcomes' => $outcomes],
            dedupeKey: 'boda.paybill.pulled:'.$brand.':'.sha1(implode(',', $ids)),
            windowMinutes: 1440,
        ));
    }

    /** The last fully answered pull ended more than 48h ago: what fell in between Pull can no longer return. */
    private function alertGap(string $brand, string $code, Carbon $mark): void
    {
        Log::error('boda paybill pull: gap past what Safaricom keeps', ['brand' => $brand, 'short_code' => $code]);
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.pull_gap',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee payments may be missing',
            summary: "{$brand} shortcode {$code} was last fully pulled up to {$mark->toIso8601String()}, over ".self::MAX_HOURS.'h ago. Payments before then that Safaricom never confirmed must be found on the statement and booked by hand.',
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'pull_gap'],
            data: ['short_code' => $code, 'pulled_to' => $mark->toIso8601String()],
            dedupeKey: "boda.paybill.pull_gap:{$brand}:{$code}",
            windowMinutes: 1440,
        ));
    }

    /**
     * Shortcodes not fully pulled now whose last full pull (or Pull registration,
     * if never pulled) is over 2h old.
     *
     * @param  list<string>  $failing
     * @param  Collection<string, object>  $state
     */
    private function alertStale(string $brand, array $failing, Collection $state): void
    {
        $stale = array_values(array_filter($failing, function (string $code) use ($state): bool {
            $since = $state->get($code)?->pulled_to ?? $state->get($code)?->registered_at;

            return $since !== null && Carbon::parse((string) $since, 'UTC')->lt(now()->subHours(2));
        }));
        if ($stale === []) {
            return;
        }
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.pull_stale',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee Pull failing',
            summary: "Daraja Pull has not fully answered for {$brand} (".implode(', ', $stale).') for over 2h. It catches up once it answers, up to '.self::MAX_HOURS.'h back; check Daraja and the error log.',
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'pull_stale'],
            data: ['short_codes' => $stale],
            dedupeKey: "boda.paybill.pull_stale:{$brand}",
            windowMinutes: 60,
        ));
    }

    /** Pull answering nothing for a window we hold confirmations in: the shortcode is not registered for Pull. */
    private function alertIfBlind(string $brand, string $code, Carbon $from, Carbon $to): void
    {
        $held = DB::table('boda_paybill_confirmations')->where('brand', $brand)->whereRaw("ltrim(coalesce(short_code, ''), '0') = ?", [ltrim($code, '0')])
            ->whereBetween('paid_at', [$from, $to])->exists();
        if (! $held) {
            return;
        }
        Log::warning('boda paybill pull: shortcode answers no records though we hold payments', ['brand' => $brand, 'short_code' => $code]);
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.pull_blind',
            severity: 'high',
            class: 'alert',
            title: 'Boda fee shortcode not registered for Pull',
            summary: "Pull answers no records for {$brand} shortcode {$code} although we hold payments in the window, so a lost confirmation there would not be found. Run boda:pull-paybill --register.",
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'pull_blind'],
            data: ['short_code' => $code],
            dedupeKey: "boda.paybill.pull_blind:{$brand}:{$code}",
            windowMinutes: 1440,
        ));
    }

    private function alert(PlatformEvent $event): void
    {
        try {
            app(PlatformNotifier::class)->dispatch($event);
        } catch (\Throwable $e) {
            report(new \RuntimeException('boda paybill pull: alert failed: '.$e::class));
        }
    }

    private static function nairobi(Carbon $at): string
    {
        return $at->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s');
    }
}
