<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What each rider owes the platform (-) or is owed (+). Cash only in v1. */
final class RiderLedger
{
    /** pg_advisory_xact_lock(class, rider): its own key space, apart from ride locks. */
    private const MONEY_LOCK = 4207;

    /** A literal, so the planner can use the boda_rider_ledger_settling partial index. */
    private const SETTLING = "kind <> 'cash_commission'";

    public function balance(int $riderId): float
    {
        return round((float) BodaRiderLedgerEntry::where('rider_id', $riderId)->sum('amount'), 2);
    }

    public function entries(int $riderId, int $perPage = 20, ?int $page = null): LengthAwarePaginator
    {
        return BodaRiderLedgerEntry::where('rider_id', $riderId)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Idempotent on $reference: false when it was already recorded.
     */
    public function record(BodaRider|int $rider, string $kind, float $amount, string $reference, ?int $rideId = null, ?string $note = null, ?int $by = null, ?string $day = null): bool
    {
        $rider = $rider instanceof BodaRider ? $rider : BodaRider::findOrFail($rider);

        return DB::table('boda_rider_ledger')->insertOrIgnore([
            'brand' => $rider->brand,
            'rider_id' => $rider->id,
            'ride_id' => $rideId,
            'kind' => $kind,
            'amount' => round($amount, 2),
            'reference' => $reference,
            'note' => $note,
            'created_by' => $by,
            'created_at' => now(),
            'day' => $day,
        ]) === 1;
    }

    /** Serialises every money write for one rider. Transaction-scoped; take it after any ride lock. */
    public function lockRider(int $riderId): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [self::MONEY_LOCK, $riderId]);
        }
    }

    /**
     * -commission for a completed cash ride, once, on its Nairobi day. Call under
     * lockRider in the completing transaction; a replay changes nothing.
     */
    public function recordCashCommission(BodaRide $ride, ?string $day = null, bool $capped = false): bool
    {
        if ($ride->rider_id === null || $ride->commission === null) {
            return false;
        }
        $day ??= CommissionPolicy::day($ride->completed_at ?? now());

        $inserted = $this->record(
            (int) $ride->rider_id,
            BodaRiderLedgerEntry::CASH_COMMISSION,
            -1 * (float) $ride->commission,
            "ride:{$ride->id}:cash_commission",
            (int) $ride->id,
            day: $day,
        );
        if ($inserted) {
            $this->addToDay($ride, $day, $capped);
            $this->settle((int) $ride->rider_id);
        }

        return $inserted;
    }

    /** The platform paid the rider: a positive amount, stored negative. */
    public function recordPayout(int $riderId, float $amount, ?string $note = null, ?int $by = null): BodaRiderLedgerEntry
    {
        return $this->recordSettling($riderId, BodaRiderLedgerEntry::PAYOUT, -abs($amount), 'payout:', $note, $by);
    }

    /** Signed correction, e.g. + when the rider hands in the commission they owe. */
    public function recordAdjustment(int $riderId, float $amount, ?string $note = null, ?int $by = null): BodaRiderLedgerEntry
    {
        return $this->recordSettling($riderId, BodaRiderLedgerEntry::ADJUSTMENT, $amount, 'adjustment:', $note, $by);
    }

    private function recordSettling(int $riderId, string $kind, float $amount, string $prefix, ?string $note, ?int $by): BodaRiderLedgerEntry
    {
        return DB::transaction(function () use ($riderId, $kind, $amount, $prefix, $note, $by): BodaRiderLedgerEntry {
            $this->lockRider($riderId);
            $ref = $prefix.Str::uuid()->toString();
            $this->record($riderId, $kind, $amount, $ref, null, $note, $by);
            $this->settle($riderId);

            return BodaRiderLedgerEntry::where('reference', $ref)->firstOrFail();
        });
    }

    private function addToDay(BodaRide $ride, string $day, bool $capped): void
    {
        $now = now();
        DB::statement(
            'INSERT INTO boda_rider_days (brand, rider_id, day, rides, gross_cents, commission_cents, paid_cents, capped, created_at, updated_at)
             VALUES (?, ?, ?, 1, ?, ?, 0, ?, ?, ?)
             ON CONFLICT (rider_id, day) DO UPDATE SET
                rides = boda_rider_days.rides + 1,
                gross_cents = boda_rider_days.gross_cents + excluded.gross_cents,
                commission_cents = boda_rider_days.commission_cents + excluded.commission_cents,
                capped = boda_rider_days.capped OR excluded.capped,
                updated_at = excluded.updated_at',
            [
                (string) $ride->brand, (int) $ride->rider_id, $day,
                CommissionPolicy::cents((float) $ride->fare), CommissionPolicy::cents((float) $ride->commission),
                $capped, $now, $now,
            ],
        );
    }

    /**
     * Applies unapplied credit to owed days, oldest first; when debits exceed
     * credit, reverses the newest settlements first. State-based, so a rerun
     * allocates nothing. Allocation rows are append-only. Call under lockRider.
     */
    public function settle(int $riderId): void
    {
        $credit = $this->unappliedCents($riderId);
        if ($credit === 0) {
            return;
        }
        $rider = BodaRider::findOrFail($riderId);

        if ($credit > 0) {
            // Hours online while blocked for an earlier day are not waiting: once
            // that debt clears, dispatch order restarts the rider's wait.
            $watch = CommissionPayments::gateOn((string) $rider->brand);
            $wasOwing = $watch && $this->owesEarlierDay($riderId);
            $sources = $this->creditSources($riderId);
            $days = DB::table('boda_rider_days')->where('rider_id', $riderId)
                ->whereColumn('commission_cents', '>', 'paid_cents')
                ->orderBy('day')->get(['day', 'commission_cents', 'paid_cents']);
            foreach ($days as $day) {
                $owed = (int) $day->commission_cents - (int) $day->paid_cents;
                while ($owed > 0 && $credit > 0 && $sources !== []) {
                    $take = min($owed, $credit, $sources[0]['left']);
                    $this->allocate($rider, $sources[0]['id'], (string) $day->day, $take);
                    $owed -= $take;
                    $credit -= $take;
                    $sources[0]['left'] -= $take;
                    if ($sources[0]['left'] === 0) {
                        array_shift($sources);
                    }
                }
                if ($credit === 0 || $sources === []) {
                    break;
                }
            }

            if ($wasOwing && ! $this->owesEarlierDay($riderId)) {
                DB::table('boda_rider_presence')->where('rider_id', $riderId)->where('online', true)
                    ->update(['online_since' => now(), 'updated_at' => now()]);
            }

            return;
        }

        // Debits beyond credit: undo the newest settlements, charged to the latest debit.
        $debit = BodaRiderLedgerEntry::where('rider_id', $riderId)
            ->whereRaw(self::SETTLING)
            ->where('amount', '<', 0)->orderByDesc('id')->value('id');
        $over = -$credit;
        $days = DB::table('boda_rider_days')->where('rider_id', $riderId)->where('paid_cents', '>', 0)
            ->orderByDesc('day')->get(['day', 'paid_cents']);
        foreach ($days as $day) {
            if ($over === 0 || $debit === null) {
                break;
            }
            $take = min($over, (int) $day->paid_cents);
            $this->allocate($rider, (int) $debit, (string) $day->day, -$take);
            $over -= $take;
        }
    }

    private function owesEarlierDay(int $riderId): bool
    {
        return DB::table('boda_rider_days')->where('rider_id', $riderId)->where('day', '<', CommissionPolicy::day(now()))
            ->whereColumn('commission_cents', '>', 'paid_cents')->exists();
    }

    private function allocate(BodaRider $rider, int $ledgerId, string $day, int $cents): void
    {
        DB::table('boda_rider_allocations')->insert([
            'brand' => $rider->brand, 'rider_id' => $rider->id, 'ledger_id' => $ledgerId,
            'day' => $day, 'amount_cents' => $cents, 'created_at' => now(),
        ]);
        DB::table('boda_rider_days')->where('rider_id', $rider->id)->where('day', $day)
            ->update(['paid_cents' => DB::raw('paid_cents + '.$cents), 'updated_at' => now()]);
    }

    /**
     * Credit not yet applied to a day (+), or debits not covered by any
     * settlement (-): non-commission entries less allocations.
     */
    public function unappliedCents(int $riderId): int
    {
        $entries = (string) (BodaRiderLedgerEntry::where('rider_id', $riderId)
            ->whereRaw(self::SETTLING)->sum('amount') ?? '0');
        $allocated = (int) DB::table('boda_rider_allocations')->where('rider_id', $riderId)->sum('amount_cents');

        return CommissionPolicy::cents((float) $entries) - $allocated;
    }

    /**
     * Positive entries with credit left, oldest first. Consumed = settlements made
     * plus debits that were absorbed by credit rather than reversing a settlement.
     *
     * @return list<array{id: int, left: int}>
     */
    private function creditSources(int $riderId): array
    {
        $alloc = DB::table('boda_rider_allocations')->where('rider_id', $riderId)
            ->selectRaw('coalesce(sum(case when amount_cents > 0 then amount_cents else 0 end), 0) as made, coalesce(sum(case when amount_cents < 0 then -amount_cents else 0 end), 0) as reversed')
            ->first();
        $debits = -CommissionPolicy::cents((float) (BodaRiderLedgerEntry::where('rider_id', $riderId)
            ->whereRaw(self::SETTLING)->where('amount', '<', 0)->sum('amount') ?? 0));
        $consumed = (int) $alloc->made + max(0, $debits - (int) $alloc->reversed);

        $sources = [];
        $credits = BodaRiderLedgerEntry::where('rider_id', $riderId)
            ->whereRaw(self::SETTLING)->where('amount', '>', 0)
            ->orderBy('id')->get(['id', 'amount']);
        foreach ($credits as $entry) {
            $left = CommissionPolicy::cents((float) $entry->amount);
            $used = min($left, $consumed);
            $consumed -= $used;
            if ($left - $used > 0) {
                $sources[] = ['id' => (int) $entry->id, 'left' => $left - $used];
            }
        }

        return $sources;
    }

    /**
     * Everything still owed: unpaid days plus any debit not tied to a day.
     *
     * @return array{total: float, oldest_date: ?string}
     */
    public function owed(int $riderId): array
    {
        $row = DB::table('boda_rider_days')->where('rider_id', $riderId)
            ->whereColumn('commission_cents', '>', 'paid_cents')
            ->selectRaw('coalesce(sum(commission_cents - paid_cents), 0) as owed, min(day) as oldest')
            ->first();
        $loose = max(0, -$this->unappliedCents($riderId));

        return [
            'total' => CommissionPolicy::kes((int) $row->owed + $loose),
            'oldest_date' => $row->oldest !== null ? substr((string) $row->oldest, 0, 10) : null,
        ];
    }

    /**
     * Earlier Nairobi days still owed (today's running fee excluded), plus any
     * debit not tied to a day. Net of credit, since credit settles days first.
     *
     * @return array{cents: int, date: ?string, days: int}
     */
    public function owedBefore(int $riderId, string $today): array
    {
        $row = DB::table('boda_rider_days')->where('rider_id', $riderId)->where('day', '<', $today)
            ->whereColumn('commission_cents', '>', 'paid_cents')
            ->selectRaw('coalesce(sum(commission_cents - paid_cents), 0) as owed, min(day) as oldest, count(*) as days')
            ->first();

        return [
            'cents' => (int) $row->owed + max(0, -$this->unappliedCents($riderId)),
            'date' => $row->oldest !== null ? substr((string) $row->oldest, 0, 10) : null,
            'days' => (int) $row->days,
        ];
    }

    /**
     * SQL for "rider r.id owes before today", the same test as owedBefore()'s
     * cents > 0: an earlier day not fully paid, or debits beyond all credit.
     * One binding: today's Nairobi date.
     */
    public static function owingSql(): string
    {
        return '(EXISTS (SELECT 1 FROM boda_rider_days d WHERE d.rider_id = r.id AND d.day < ? AND d.commission_cents > d.paid_cents)'
            ." OR (SELECT COALESCE(ROUND(SUM(l.amount) * 100), 0) FROM boda_rider_ledger l WHERE l.rider_id = r.id AND l.kind <> 'cash_commission')"
            .' < (SELECT COALESCE(SUM(a.amount_cents), 0) FROM boda_rider_allocations a WHERE a.rider_id = r.id))';
    }

    /**
     * While the brand collects the fee in the app, keep riders (aliased r) owing
     * an earlier day out of every "who is available" query: no offers until paid.
     */
    public static function whereNotOwing(Builder $q, string $brand): void
    {
        if (CommissionPayments::gateOn($brand)) {
            $q->whereRaw('NOT '.self::owingSql(), [CommissionPolicy::day(now())]);
        }
    }

    /**
     * One entry per Nairobi date from $from to $to inclusive, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function days(int $riderId, string $from, string $to): array
    {
        $rows = DB::table('boda_rider_days')->where('rider_id', $riderId)
            ->whereBetween('day', [$from, $to])->get()
            ->keyBy(fn ($r): string => substr((string) $r->day, 0, 10));
        $payments = $this->paymentsByDay($riderId, $from, $to);

        $out = [];
        for ($d = CarbonImmutable::parse($to); $d->toDateString() >= $from; $d = $d->subDay()) {
            $out[] = self::dayView($d->toDateString(), $rows->get($d->toDateString()), $payments[$d->toDateString()] ?? []);
        }

        return $out;
    }

    /**
     * What still pays each day, by ledger entry: allocations replayed in order,
     * a negative one (a correction) undoing the newest positive ones first.
     *
     * @return array<string, array<int, int>> day => [ledger_id => cents], days ascending
     */
    public function standing(int $riderId, string $from, string $to): array
    {
        $rows = DB::table('boda_rider_allocations')->where('rider_id', $riderId)->whereBetween('day', [$from, $to])
            ->orderBy('id')->get(['day', 'ledger_id', 'amount_cents']);
        $stacks = [];
        foreach ($rows as $r) {
            $day = substr((string) $r->day, 0, 10);
            $cents = (int) $r->amount_cents;
            if ($cents > 0) {
                $stacks[$day][] = [(int) $r->ledger_id, $cents];

                continue;
            }
            $undo = -$cents;
            while ($undo > 0 && ($stacks[$day] ?? []) !== []) {
                $top = (int) array_key_last($stacks[$day]);
                $take = min($undo, $stacks[$day][$top][1]);
                $stacks[$day][$top][1] -= $take;
                $undo -= $take;
                if ($stacks[$day][$top][1] === 0) {
                    array_pop($stacks[$day]);
                }
            }
        }

        $out = [];
        foreach ($stacks as $day => $stack) {
            foreach ($stack as [$ledgerId, $cents]) {
                $out[$day][$ledgerId] = ($out[$day][$ledgerId] ?? 0) + $cents;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * M-Pesa fee payments still paying each day: the part standing on that day
     * (see standing()), not the whole transfer.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function paymentsByDay(int $riderId, string $from, string $to): array
    {
        $standing = $this->standing($riderId, $from, $to);
        $ledgerIds = [];
        foreach ($standing as $byLedger) {
            foreach (array_keys($byLedger) as $id) {
                $ledgerIds[$id] = $id;
            }
        }
        if ($ledgerIds === []) {
            return [];
        }
        $payments = DB::table('boda_commission_payments')->where('rider_id', $riderId)->whereIn('ledger_id', array_values($ledgerIds))
            ->orderBy('id')->get(['id', 'ledger_id', 'mpesa_receipt', 'paid_at', 'completed_at', 'via']);

        $out = [];
        foreach ($standing as $day => $byLedger) {
            foreach ($payments as $p) {
                $cents = $byLedger[(int) $p->ledger_id] ?? 0;
                if ($cents > 0) {
                    $out[$day][] = [
                        'id' => (int) $p->id,
                        'mpesa_receipt' => $p->mpesa_receipt,
                        'amount' => CommissionPolicy::kes($cents),
                        'via' => $p->via,
                        // Settled without Safaricom's time (stkQuery, an untimed Pull row): when it settled, as before.
                        'paid_at' => ($p->paid_at ?? $p->completed_at) !== null ? CarbonImmutable::parse((string) ($p->paid_at ?? $p->completed_at), 'UTC')->toIso8601String() : null,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>
     */
    public static function dayView(string $date, ?object $row, array $payments = []): array
    {
        $commission = (int) ($row->commission_cents ?? 0);
        $paid = (int) ($row->paid_cents ?? 0);
        $gross = CommissionPolicy::kes((int) ($row->gross_cents ?? 0));

        return [
            'date' => $date,
            'rides' => (int) ($row->rides ?? 0),
            // Every completed ride is paid (no paid-by step), so takings is gross.
            'takings' => $gross,
            'commission' => CommissionPolicy::kes($commission),
            'paid' => CommissionPolicy::kes($paid),
            'owed' => CommissionPolicy::kes(max(0, $commission - $paid)),
            'capped' => (bool) ($row->capped ?? false),
            'vat' => CommissionPolicy::kes(CommissionPolicy::vat($commission)),
            'etims_invoice_number' => null,
            'payments' => $payments,
        ];
    }

    /**
     * Completed rides since local midnight (Africa/Nairobi).
     *
     * @return array{rides: int, gross: float, commission: float, net: float, takings: float, paid: float, owed: float}
     */
    public function today(int $riderId): array
    {
        $from = now('Africa/Nairobi')->startOfDay()->utc();
        $day = DB::table('boda_rider_days')->where('rider_id', $riderId)
            ->where('day', CommissionPolicy::day(now()))->first(['commission_cents', 'paid_cents']);

        $row = BodaRide::where('rider_id', $riderId)
            ->where('status', RideStatus::Completed->value)
            ->where('completed_at', '>=', $from)
            ->selectRaw('count(*) as rides, coalesce(sum(fare), 0) as gross, coalesce(sum(commission), 0) as commission')
            ->first();

        $gross = round((float) ($row->gross ?? 0), 2);
        $commission = round((float) ($row->commission ?? 0), 2);

        return [
            'rides' => (int) ($row->rides ?? 0),
            'gross' => $gross,
            'commission' => $commission,
            'net' => round($gross - $commission, 2),
            // No paid-by step: every completed ride counts as taken.
            'takings' => $gross,
            'paid' => CommissionPolicy::kes((int) ($day->paid_cents ?? 0)),
            'owed' => CommissionPolicy::kes(max(0, (int) ($day->commission_cents ?? 0) - (int) ($day->paid_cents ?? 0))),
        ];
    }
}
