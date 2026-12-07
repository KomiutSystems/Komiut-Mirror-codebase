<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Models\MpesaLog;
use App\Services\Mpesa\DarajaClient;
use App\Services\Mpesa\PullTransactionImporter;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use Illuminate\Support\Carbon;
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
 * land on a prompt by a guessed time: it is kept for support instead.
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
        $q = MpesaLog::query()->where('ip_address', 'like', 'boda-c2b:%')->where('trans_id', '<>', '')
            ->whereNotExists(fn ($s) => $s->from('boda_paybill_confirmations as c')->whereColumn('c.trans_id', 'mpesa_logs.trans_id'));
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
     * @return array{ok: bool, pulled: int, missing: list<string>, outcomes: array<string, string>, unanswered: list<string>}
     */
    public function pull(string $brand, Carbon $from, Carbon $to, ?string $only = null): array
    {
        $out = ['ok' => true, 'pulled' => 0, 'missing' => [], 'outcomes' => [], 'unanswered' => []];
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
            $payments = $this->payments($rows);
            $out['pulled'] += count($payments);
            if ($payments === []) {
                $this->alertIfBlind($brand, $code, $from, $to);

                continue;
            }
            $ids = array_map('strval', array_keys($payments));
            $kept = DB::table('boda_paybill_confirmations')->whereIn('trans_id', $ids)->pluck('paid_at', 'trans_id');
            $receipts = DB::table('boda_commission_payments')->whereIn('mpesa_receipt', $ids)->pluck('paid_at', 'mpesa_receipt');
            $utc = $this->clock($payments, $kept->union($receipts)->all());

            foreach ($payments as $transId => $row) {
                $transId = (string) $transId;
                if ($kept->has($transId) || $receipts->has($transId) || ($only !== null && $transId !== $only)) {
                    continue;
                }
                $out['missing'][] = $transId;
                $out['outcomes'][$transId] = $this->record($brand, $code, $transId, $row, $utc);
            }
        }
        if ($out['missing'] !== [] && $only === null) {
            $this->alertRecovered($brand, $out['outcomes']);
        }

        return $out;
    }

    /**
     * Scheduled: replay, then pull each brand over the last $hours.
     *
     * @param  list<string>|null  $brands
     */
    public function run(int $hours = 3, ?array $brands = null): array
    {
        $result = ['replayed' => $this->replayLogs(null, min(max(6, $hours), self::MAX_HOURS)), 'pulled' => []];
        $to = now()->subMinutes(self::LAG_MINUTES);
        $from = now()->subHours(min(max(1, $hours), self::MAX_HOURS));
        foreach ($brands ?? $this->brands() as $brand) {
            $r = $this->pull($brand, $from, $to);
            if ($r['unanswered'] !== []) {
                Log::warning('boda paybill pull: Safaricom did not answer', ['brand' => $brand, 'short_codes' => $r['unanswered']]);
            }
            $result['pulled'][$brand] = $r;
        }

        return $result;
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
     * Customer payments to a BR/KP account only; the importer's type rule keeps sweeps and transfers out.
     *
     * @param  list<mixed>  $rows
     * @return array<string, array<string, mixed>> trans_id => lower-cased row
     */
    private function payments(array $rows): array
    {
        $out = [];
        foreach ($rows as $raw) {
            $row = array_change_key_case((array) $raw, CASE_LOWER);
            $type = strtolower((string) ($row['transactiontype'] ?? ''));
            $id = strtoupper(trim((string) ($row['transactionid'] ?? '')));
            $ref = (string) ($row['billreference'] ?? '');
            // Only BR/KP accounts: a shortcode shared with other collections must not flood support with their payments.
            if ((float) ($row['amount'] ?? 0) <= 0 || ($type !== '' && ! str_contains($type, 'c2b')) || preg_match('/^[A-Z0-9]{1,32}$/', $id) !== 1
                || (CommissionPayments::riderIdFromAccount($ref) === null && CommissionPayments::paymentIdFromAccount($ref) === null)) {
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
