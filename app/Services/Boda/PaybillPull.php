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
 * Strictly additive: Pull finds and records payments and raises alerts. Its
 * state (pulled_to, blind, gaps) never closes a prompt, refuses a credit or
 * gates a support command; it only gates offering new prompts and the Paybill.
 *
 * Each shortcode's pulled_to is where the last fully answered window ended: the
 * next run starts there (at most 48h back), so an outage is pulled once it ends.
 * A code is pulled only once registered for Pull under the app's current keys,
 * and still 48h after it was last seen in config. An answer missing a payment we
 * hold in the window is blind: alerted daily until Pull returns them.
 */
final class PaybillPull
{
    /** Pages per window; a fuller window is split. */
    private const MAX_PAGES = 50;

    /** Halvings of a full window before it counts as unanswered. */
    private const MAX_SPLITS = 4;

    /** Confirmations younger than this may still be on their way. */
    private const LAG_MINUTES = 10;

    /** Safaricom keeps about this much. */
    public const MAX_HOURS = 48;

    /** A mark older than this is stale: alerted. */
    public const STALE_HOURS = 2;

    public function __construct(private readonly CommissionPayments $payments) {}

    /** @return list<string> brands with a shortcode and consumer keys */
    public function brands(): array
    {
        return array_values(array_filter($this->allBrands(), fn (string $b): bool => $this->payments->c2bClient($b) !== null));
    }

    /** @return list<string> every configured brand: one without keys is alerted, never skipped */
    public function allBrands(): array
    {
        return array_map('strval', array_keys((array) config('boda.commission_payments.brands', [])));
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
            if (! is_array($fields) || ($brand !== '' && ! array_key_exists($brand, (array) config('boda.commission_payments.brands', [])))
                || ($brand === '' && ! $this->payments->anyBrandShortCode($fields['BusinessShortCode'] ?? null))) {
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
     * $only limits recording to one TransID (support), $codes the shortcodes asked,
     * $starts a later start per shortcode.
     *
     * @param  list<string>|null  $codes
     * @param  array<string, Carbon>  $starts
     * @return array{ok: bool, pulled: int, missing: list<string>, outcomes: array<string, string>, unanswered: list<string>, clean: list<string>, blind: list<string>}
     */
    public function pull(string $brand, Carbon $from, Carbon $to, ?string $only = null, ?array $codes = null, array $starts = []): array
    {
        $out = ['ok' => true, 'pulled' => 0, 'missing' => [], 'outcomes' => [], 'unanswered' => [], 'clean' => [], 'blind' => []];
        $client = $this->payments->c2bClient($brand);
        if ($client === null) {
            return ['ok' => false] + $out;
        }
        $only = $only !== null ? strtoupper(trim($only)) : null;

        // Every page first: no write until Safaricom has answered.
        $byCode = [];
        foreach ($codes ?? $this->codes($brand) as $code) {
            $rows = $this->fetch($client, $code, $starts[$code] ?? $from, $to);
            if ($rows === null) {
                $out['unanswered'][] = $code;
                $out['ok'] = false;

                continue;
            }
            $byCode[] = [$code, $rows];
        }

        foreach ($byCode as [$code, $rows]) {
            // Complete only if every payment we hold on the code in the window came back (before any filter):
            // "no records" or a partial answer over held money means Pull no longer sees the code.
            $returned = array_flip(array_map(fn ($r): string => strtoupper(trim((string) (array_change_key_case((array) $r, CASE_LOWER)['transactionid'] ?? ''))), $rows));
            $held = $this->heldIds($brand, $code, $starts[$code] ?? $from, $to);
            $complete = array_diff_key(array_flip($held), $returned) === [];
            if (! $complete) {
                $this->markBlind($brand, $code);
                $out['blind'][] = $code;
                $out['ok'] = false;
            } elseif ($only === null && $held !== []) {
                // Cleared only by proof (held payments returned), never by an empty window; support's one-off ask never.
                DB::table('boda_pull_shortcodes')->where('brand', $brand)->whereNotNull('blind_at')
                    ->whereRaw("ltrim(short_code, '0') = ?", [self::norm($code)])->update(['blind_at' => null, 'updated_at' => now()]);
            }
            // Still blind (a window holding nothing proves nothing): never counted pulled, so pulled_to stays before the blind spell.
            $counted = $complete && ! self::blind($brand, $code);
            // Safaricom's copy of a TransID support booked by hand: compared (and alerted if it differs), never recorded again.
            $this->checkBookings($code, $this->payments($rows, false));
            if ($rows === []) {
                if ($counted) {
                    $out['clean'][] = $code;
                }

                continue;
            }
            $payments = $this->payments($rows, ! $this->allAccounts($brand, $code));
            $out['pulled'] += count($payments);
            if ($payments === []) {
                if ($counted) {
                    $out['clean'][] = $code;
                }

                continue;
            }
            $ids = array_map('strval', array_keys($payments));
            $kept = DB::table('boda_paybill_confirmations')->whereIn('trans_id', $ids)->get(['trans_id', 'paid_at', 'payment_id'])->keyBy('trans_id');
            $held = DB::table('boda_commission_payments')->whereIn('mpesa_receipt', $ids)->get(['mpesa_receipt', 'paid_at', 'ledger_id']);
            $receipts = $held->pluck('paid_at', 'mpesa_receipt');
            // Only a settled holder is done: an unsettled one (an unverified callback receipt) takes Pull as its proof.
            $settled = $held->whereNotNull('ledger_id')->pluck('mpesa_receipt', 'mpesa_receipt');
            // Safaricom's times only (a row kept or settled without one has none): a kept copy's, else the receipt's.
            $utc = $this->clock($payments, $kept->map(fn (object $k) => $k->paid_at)->filter()->union($receipts->filter())->all());

            $clean = true;
            foreach ($payments as $transId => $row) {
                $transId = (string) $transId;
                $k = $kept->get($transId);
                // Kept without a time and still unlinked: recorded again once the clock is known.
                $untimed = $k !== null && $k->paid_at === null && $k->payment_id === null && $utc !== null;
                if (($k !== null && ! $untimed) || $settled->has($transId) || ($only !== null && $transId !== $only)) {
                    continue;
                }
                $out['missing'][] = $transId;
                $out['outcomes'][$transId] = $this->record($brand, $code, $transId, $row, $utc);
                $clean = $clean && $out['outcomes'][$transId] !== 'failed';
            }
            if ($clean && $counted) {
                $out['clean'][] = $code;
            }
        }
        if ($out['missing'] !== [] && $only === null) {
            $this->alertRecovered($brand, $out['outcomes']);
        }

        return $out;
    }

    /**
     * Scheduled: replay, then pull each shortcode from where its last fully answered
     * pull ended (never pulled: from its Pull registration), at most 48h back and
     * at least the last $hours. A window past 48h is a gap: alerted daily until
     * support closes it (boda:close-pull-gap). A code not registered for Pull, or a
     * brand without keys, is never counted pulled: alerted as stale.
     *
     * @param  list<string>|null  $brands
     */
    public function run(int $hours = 3, ?array $brands = null): array
    {
        $result = ['replayed' => $this->replayLogs(null, min(max(6, $hours), self::MAX_HOURS)), 'pulled' => []];
        $to = now()->subMinutes(self::LAG_MINUTES);
        $floor = now()->subHours(self::MAX_HOURS);
        // Pull's oldest hour is not trusted (heldIds skips it): a gap reaches up to here.
        $edge = now()->subHours(self::MAX_HOURS - 1);
        $trailing = now()->subHours(min(max(1, $hours), self::MAX_HOURS));
        foreach ($brands ?? $this->allBrands() as $brand) {
            $this->alertShared($brand);
            $configured = $this->codes($brand);
            $this->noteConfigured($brand, $configured);
            $state = $this->state($brand);
            $codes = [...$configured, ...$this->dropped($brand, $configured, $state)];
            if ($codes === []) {
                continue;
            }
            $starts = [];
            $pullable = [];
            $unregistered = [];
            foreach ($codes as $code) {
                $row = $state->get(self::norm($code));
                $since = $row?->registered_at === null ? null : Carbon::parse((string) ($row->pulled_to ?? $row->registered_at), 'UTC');
                if ($since?->lt($edge)) {
                    $this->openGap($brand, $code, $since, $edge);
                }
                // Registered under other keys (the app changed) is not registered: never queried, never counted pulled.
                if ($since === null || ! CommissionPayments::pullCovered($row, $brand)) {
                    $unregistered[] = $code;

                    continue;
                }
                $pullable[] = $code;
                $starts[$code] = $since->max($floor)->min($trailing);
            }
            $r = $this->pull($brand, $trailing, $to, null, $pullable, $starts) + ['unregistered' => $unregistered];
            $r['ok'] = $r['ok'] && $unregistered === [];
            foreach ($r['clean'] as $code) {
                DB::table('boda_pull_shortcodes')->upsert([[
                    'brand' => $brand, 'short_code' => $state->get(self::norm($code))?->short_code ?? $code, 'pulled_to' => $to, 'created_at' => now(), 'updated_at' => now(),
                ]], ['brand', 'short_code'], ['pulled_to', 'updated_at']);
            }
            $failing = array_values(array_diff($codes, $r['clean']));
            if ($failing !== []) {
                Log::warning('boda paybill pull: Safaricom did not answer', ['brand' => $brand, 'short_codes' => $failing]);
                $this->alertStale($brand, $failing, $state, $unregistered);
            }
            // Blind codes and open gaps are re-alerted daily until fixed or closed.
            foreach ($this->state($brand)->whereNotNull('blind_at') as $row) {
                if (! DB::table('platform_notifications')->where('dedupe_key', "boda.paybill.pull_blind:{$brand}:{$row->short_code}")->where('occurred_at', '>=', now()->subDay())->exists()) {
                    $this->alertBlind($brand, (string) $row->short_code);
                }
            }
            foreach ($this->state($brand)->whereNotNull('gap_from') as $row) {
                $this->alertGap($brand, (string) $row->short_code, Carbon::parse((string) $row->gap_from, 'UTC'), Carbon::parse((string) $row->gap_to, 'UTC'));
            }
            $result['pulled'][$brand] = $r;
        }

        return $result;
    }

    /** @param  list<string>  $codes  configured now */
    private function noteConfigured(string $brand, array $codes): void
    {
        $state = $this->state($brand);
        $rows = array_map(fn (string $c): array => ['brand' => $brand, 'short_code' => $state->get(self::norm($c))?->short_code ?? $c,
            'last_configured_at' => now(), 'created_at' => now(), 'updated_at' => now()], $codes);
        if ($rows !== []) {
            DB::table('boda_pull_shortcodes')->upsert($rows, ['brand', 'short_code'], ['last_configured_at', 'updated_at']);
        }
    }

    /**
     * Codes no longer configured whose last 48h in config are not fully pulled
     * yet: payments there may still be lost confirmations (kept as wrong_shortcode).
     * One Pull can't finish (never registered, or past 48h) opens a gap instead.
     *
     * @param  list<string>  $configured
     * @param  Collection<string, object>  $state
     * @return list<string>
     */
    private function dropped(string $brand, array $configured, Collection $state): array
    {
        $now = array_map(self::norm(...), $configured);
        $out = [];
        foreach ($state as $norm => $row) {
            $last = $row->last_configured_at ?? $row->registered_at;
            if (in_array((string) $norm, $now, true) || $last === null) {
                continue;
            }
            $until = Carbon::parse((string) $last, 'UTC')->addHours(self::MAX_HOURS);
            if ($row->pulled_to !== null && Carbon::parse((string) $row->pulled_to, 'UTC')->gte($until)) {
                continue;
            }
            // Never registered (under the current keys), or past what Safaricom keeps: Pull can't finish it.
            if (! CommissionPayments::pullCovered($row, $brand) || now()->subHours(self::MAX_HOURS - 1)->gte($until)) {
                $since = $row->registered_at === null ? CommissionPayments::takenSince($brand, (string) $row->short_code)
                    : Carbon::parse((string) ($row->pulled_to ?? $row->registered_at), 'UTC');
                if ($since !== null && $since->lt($until)) {
                    $this->openGap($brand, (string) $row->short_code, $since, $until);
                }
                // Done with it: the gap (if any) stands for what Pull never covered.
                DB::table('boda_pull_shortcodes')->where('id', $row->id)->update(['pulled_to' => $until, 'updated_at' => now()]);

                continue;
            }
            $out[] = (string) $row->short_code;
        }

        return $out;
    }

    /** @return Collection<string, object> keyed by shortcode without leading zeros */
    private function state(string $brand): Collection
    {
        return DB::table('boda_pull_shortcodes')->where('brand', $brand)->get()->keyBy(fn (object $r): string => self::norm((string) $r->short_code));
    }

    private static function norm(string $code): string
    {
        return ltrim(trim($code), '0');
    }

    /** A window Pull can no longer return: kept open (widened, never narrowed) until support closes it. */
    private function openGap(string $brand, string $code, Carbon $from, Carbon $to): void
    {
        $row = $this->state($brand)->get(self::norm($code));
        $gapFrom = $row?->gap_from !== null ? Carbon::parse((string) $row->gap_from, 'UTC')->min($from) : $from;
        $gapTo = $row?->gap_to !== null ? Carbon::parse((string) $row->gap_to, 'UTC')->max($to) : $to;
        DB::table('boda_pull_shortcodes')->where('brand', $brand)->where('id', $row?->id)
            ->update(['gap_from' => $gapFrom, 'gap_to' => $gapTo, 'updated_at' => now()]);
        Log::error('boda paybill pull: gap past what Safaricom keeps', ['brand' => $brand, 'short_code' => $code]);
    }

    /**
     * Support checked [checkedFrom (default: the gap's start), checkedTo] against
     * the statement. Only a gap wholly inside that is cleared; one that widened
     * since starts at checkedTo instead, still open and alerted. A check that
     * began after the gap's start clears nothing. Compare-and-set on the window
     * as read, so a run widening it meanwhile is never cleared unseen.
     *
     * @return array{0: string, 1: ?Carbon, 2: ?Carbon} closed|narrowed|unchecked|none, and the window still open
     */
    public function closeGap(string $brand, string $code, Carbon $checkedTo, ?Carbon $checkedFrom = null): array
    {
        $row = $this->state($brand)->get(self::norm($code));
        if ($row === null || $row->gap_from === null) {
            return ['none', null, null];
        }
        $from = Carbon::parse((string) $row->gap_from, 'UTC');
        $to = Carbon::parse((string) $row->gap_to, 'UTC');
        $asRead = fn () => DB::table('boda_pull_shortcodes')->where('id', $row->id)->where('gap_from', $row->gap_from)->where('gap_to', $row->gap_to);
        if ($checkedFrom !== null && $checkedFrom->gt($from)) {
            return ['unchecked', $from, $to];
        }
        if ($checkedTo->gte($to)) {
            return $asRead()->update(['gap_from' => null, 'gap_to' => null, 'updated_at' => now()]) > 0 ? ['closed', null, null] : ['unchecked', $from, $to];
        }
        if ($checkedTo->gt($from) && $asRead()->update(['gap_from' => $checkedTo, 'updated_at' => now()]) > 0) {
            return ['narrowed', $checkedTo, $to];
        }

        return ['unchecked', $from, $to];
    }

    /** Whether the code's Pull answers left out payments we hold (cleared once one returns them). Alerts only. */
    public static function blind(string $brand, string $code): bool
    {
        return DB::table('boda_pull_shortcodes')->where('brand', $brand)->whereNotNull('blind_at')
            ->whereRaw("ltrim(short_code, '0') = ?", [self::norm($code)])->exists();
    }

    /**
     * Every account on the brand's Paybill once our URL was registered on it (even
     * under an earlier root or secret), and on an earlier Paybill still listed:
     * Safaricom delivered them all to us. A prompt shortcode never C2B-registered
     * here may be shared: BR/KP only.
     */
    private function allAccounts(string $brand, string $code): bool
    {
        // An earlier Paybill listed as such delivered every account to our URL while it was registered.
        $previous = config("boda.commission_payments.brands.{$brand}.previous_paybill_short_codes");
        $previous = array_map(fn ($c): string => ltrim(trim((string) $c), '0'), is_array($previous) ? $previous : explode(',', (string) $previous));
        if (self::norm($code) !== '' && in_array(self::norm($code), $previous, true)) {
            return true;
        }
        $paybill = ltrim((string) $this->payments->paybillShortCode($brand), '0');
        if ($paybill === '' || ltrim($code, '0') !== $paybill) {
            return false;
        }

        return CommissionPayments::paybillRegistered($brand)
            || DB::table('boda_paybill_registrations')->where('brand', $brand)->pluck('short_code')->contains(fn ($c): bool => ltrim((string) $c, '0') === $paybill);
    }

    /**
     * The brand's Paybill and prompt shortcodes, current and earlier ones still listed.
     *
     * @return list<string>
     */
    public function codes(string $brand): array
    {
        return $this->payments->pullShortCodes($brand);
    }

    /**
     * Every row in the window, or null unless every page carried Pull's own answer.
     * A window cut off at MAX_PAGES is split in halves, never taken as complete.
     *
     * @return list<mixed>|null
     */
    private function fetch(DarajaClient $client, string $code, Carbon $from, Carbon $to, int $depth = 0): ?array
    {
        $rows = [];
        for ($page = 0, $offset = 0; $page < self::MAX_PAGES; $page++) {
            $res = $client->pullQuery($code, self::nairobi($from), self::nairobi($to), $offset);
            if (! self::answered($res, $page)) {
                return null;
            }
            $batch = PullTransactionImporter::rowsOf($res);
            if ($batch === []) {
                return $rows;
            }
            array_push($rows, ...$batch);
            $offset += count($batch);
        }
        if ($depth >= self::MAX_SPLITS || $from->diffInSeconds($to) < 600) {
            Log::warning('boda paybill pull: window too full to read whole', ['short_code' => $code]);

            return null;
        }
        $mid = $from->copy()->addSeconds(intdiv((int) $from->diffInSeconds($to), 2));
        $first = $this->fetch($client, $code, $from, $mid, $depth + 1);
        $second = $first === null ? null : $this->fetch($client, $code, $mid, $to, $depth + 1);

        return $second === null ? null : [...$first, ...$second];
    }

    /**
     * Pull's own answer: ResponseCode 1000/1001, or on the first page the 500 body
     * Safaricom gives a shortcode with no transactions. Never a gateway error
     * (errorCode), a refused token or rate limit, or a body without ResponseCode.
     *
     * @param  array<string, mixed>|null  $res
     */
    private static function answered(?array $res, int $page): bool
    {
        if ($res === null || array_key_exists('errorCode', $res) || in_array((int) ($res['_http'] ?? 0), [401, 403, 429], true)) {
            return false;
        }
        $code = trim((string) ($res['ResponseCode'] ?? ''));
        $http = (int) ($res['_http'] ?? 200);

        return (in_array($code, ['1000', '1001'], true) && $http < 500)
            || ($code === '500' && $page === 0 && PullTransactionImporter::rowsOf($res) === []);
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

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    private static function fields(string $code, string $transId, array $row, ?\DateTimeInterface $when): array
    {
        return [
            'TransactionType' => (string) ($row['transactiontype'] ?? ''), 'TransID' => $transId,
            'TransTime' => $when?->format('YmdHis') ?? '', 'TransAmount' => (string) $row['amount'],
            'BusinessShortCode' => $code, 'BillRefNumber' => (string) ($row['billreference'] ?? ''),
            'MSISDN' => (string) ($row['msisdn'] ?? ''), 'Source' => 'daraja-pull',
        ];
    }

    /**
     * Pull's rows (any account) for TransIDs support booked by hand: each is
     * compared with the booking. A live C2B is compared as it is kept.
     *
     * @param  array<string, array<string, mixed>>  $payments
     */
    private function checkBookings(string $code, array $payments): void
    {
        if ($payments === []) {
            return;
        }
        $booked = DB::table('boda_paybill_confirmations')->whereIn('trans_id', array_map('strval', array_keys($payments)))
            ->whereRaw("payload->>'Source' = 'support'")->get();
        foreach ($booked as $k) {
            try {
                $this->payments->checkBooked($k, self::fields($code, (string) $k->trans_id, $payments[(string) $k->trans_id], null));
            } catch (\Throwable $e) {
                Log::error('boda paybill pull: comparing a support booking failed', ['trans_id' => $k->trans_id, 'exception' => $e::class]);
            }
        }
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
            return $this->payments->recordPaybill($brand, self::fields($code, $transId, $row, $when));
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

    /** An open gap: a window Pull can no longer return. Daily until support closes it. */
    private function alertGap(string $brand, string $code, Carbon $from, Carbon $to): void
    {
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.pull_gap',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee payments may be missing',
            summary: "{$brand} shortcode {$code} was never fully pulled from {$from->toIso8601String()} to {$to->toIso8601String()}, and Pull keeps only "
                .self::MAX_HOURS.'h. Check the statement for BR/KP payments in that window we do not hold and record each with boda:book-paybill, then boda:close-pull-gap '
                ."{$brand} {$code} --checked-from={$from->toIso8601String()} --checked-to={$to->toIso8601String()} (the window you checked).",
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'pull_gap'],
            data: ['short_code' => $code, 'gap_from' => $from->toIso8601String(), 'gap_to' => $to->toIso8601String()],
            dedupeKey: "boda.paybill.pull_gap:{$brand}:{$code}",
            windowMinutes: 1440,
        ));
    }

    /**
     * Shortcodes not fully pulled now whose last full pull (or Pull registration,
     * if never pulled) is over 2h old, or that were never pulled nor registered.
     *
     * @param  list<string>  $failing
     * @param  Collection<string, object>  $state
     * @param  list<string>  $unregistered
     */
    private function alertStale(string $brand, array $failing, Collection $state, array $unregistered = []): void
    {
        $stale = array_values(array_filter($failing, function (string $code) use ($state): bool {
            $row = $state->get(self::norm($code));
            $since = $row?->pulled_to ?? $row?->registered_at;

            return $since === null || Carbon::parse((string) $since, 'UTC')->lt(now()->subHours(self::STALE_HOURS));
        }));
        if ($stale === []) {
            return;
        }
        $why = $this->payments->c2bClient($brand) === null ? ' The brand has no Daraja consumer key and secret set, so Pull cannot run.' : '';
        $why .= array_intersect($stale, $unregistered) !== [] ? ' Not registered for Pull: '.implode(', ', array_intersect($stale, $unregistered))
            .' (never, or under other Daraja keys: run boda:pull-paybill --register).' : '';
        $blind = array_values(array_filter($stale, fn (string $c): bool => self::blind($brand, $c)));
        $why .= $blind !== [] ? ' Pull answers no records though we hold payments: '.implode(', ', $blind).'.' : '';
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.pull_stale',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee Pull failing',
            summary: "Daraja Pull has not fully answered for {$brand} (".implode(', ', $stale).') for over '.self::STALE_HOURS.'h.'.$why.' It catches up once it answers, up to '.self::MAX_HOURS
                .'h back (older is alerted as a gap); check Daraja, the error log and boda:pull-paybill --register.',
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'pull_stale'],
            data: ['short_codes' => $stale],
            dedupeKey: "boda.paybill.pull_stale:{$brand}",
            windowMinutes: 60,
        ));
    }

    /**
     * TransIDs we hold on the code paid inside the window Pull must answer for
     * (from its registration, clear of the 48h edge and the lag, minus clock
     * slack at both ends): kept confirmations and payment receipts.
     *
     * @return list<string>
     */
    private function heldIds(string $brand, string $code, Carbon $from, Carbon $to): array
    {
        $registered = $this->state($brand)->get(self::norm($code))?->registered_at;
        $slack = PullTransactionImporter::MAX_CLOCK_DRIFT;
        $lo = $from->copy()->max(now()->subHours(self::MAX_HOURS - 1));
        $lo = ($registered === null ? $lo : $lo->max(Carbon::parse((string) $registered, 'UTC')))->addSeconds($slack);
        $hi = $to->copy()->min(now()->subMinutes(self::LAG_MINUTES))->subSeconds($slack);
        if ($lo->gt($hi)) {
            return [];
        }
        $on = fn ($q) => $q->whereRaw("ltrim(coalesce(short_code, ''), '0') = ?", [self::norm($code)])->whereBetween('paid_at', [$lo, $hi]);

        // A support booking Safaricom never confirmed is support's claim, not its record (maybe typed wrong): never makes a code blind.
        return array_values(array_unique(array_map(fn ($id): string => strtoupper(trim((string) $id)), [
            ...$on(DB::table('boda_paybill_confirmations'))->whereNotIn('trans_id', CommissionPayments::bookingOnlyIds())->pluck('trans_id')->all(),
            ...$on(DB::table('boda_commission_payments'))->whereNotNull('mpesa_receipt')->whereNotIn('mpesa_receipt', CommissionPayments::bookingOnlyIds())->pluck('mpesa_receipt')->all(),
        ])));
    }

    /** Pull answering without payments we hold in the window: not registered (or lost) for this app. */
    private function markBlind(string $brand, string $code): void
    {
        DB::table('boda_pull_shortcodes')->where('brand', $brand)->whereRaw("ltrim(short_code, '0') = ?", [self::norm($code)])
            ->update(['blind_at' => now(), 'updated_at' => now()]);
        Log::warning('boda paybill pull: shortcode answers without payments we hold', ['brand' => $brand, 'short_code' => $code]);
        $this->alertBlind($brand, $code);
    }

    private function alertBlind(string $brand, string $code): void
    {
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.pull_blind',
            severity: 'high',
            class: 'alert',
            title: 'Boda fee shortcode not registered for Pull',
            summary: "Pull answers without payments we hold for {$brand} shortcode {$code}, so a lost confirmation there would not be found. "
                .'Run boda:pull-paybill --register. The daily fee reconciliation is the check meanwhile: a statement payment we lack, boda:book-paybill.',
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'pull_blind'],
            data: ['short_code' => $code],
            dedupeKey: "boda.paybill.pull_blind:{$brand}:{$code}",
            windowMinutes: 1440,
        ));
    }

    /** A shortcode listed for two brands: neither collects on it (gateOn) until config is fixed. */
    private function alertShared(string $brand): void
    {
        $shared = CommissionPayments::sharedShortCodes($brand);
        if ($shared === []) {
            return;
        }
        Log::error('boda paybill: shortcode configured for more than one brand', ['brand' => $brand, 'short_codes' => $shared]);
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.shared_short_code',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee shortcode configured for two brands',
            summary: "{$brand} lists shortcode(s) ".implode(', ', $shared).' that another brand lists too. Safaricom keeps one confirmation URL per shortcode, '
                .'so fee collection is off for both until config is fixed. Payments already kept under the other brand: boda:match-paybill.',
            brand: $brand,
            subject: ['type' => 'boda_paybill', 'id' => 'shared_short_code'],
            data: ['short_codes' => $shared],
            dedupeKey: "boda.paybill.shared_short_code:{$brand}",
            windowMinutes: 60,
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
