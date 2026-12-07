<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Boda\BodaRiderLedgerEntry;
use App\Services\Boda\CommissionPolicy;
use App\Services\Boda\RiderLedger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ties every rider's day accounts to the immutable ledger. --backfill first dates
 * charges made before day accounts existed, or by a host still on old code (idempotent).
 */
class ReconcileBodaRiderDays extends Command
{
    protected $signature = 'boda:reconcile-days {--backfill : Date undated charges and add them to their days first}';

    protected $description = 'Check boda rider day accounts against the ledger; exit 1 on any mismatch';

    public function handle(RiderLedger $ledger): int
    {
        if ($this->option('backfill')) {
            $this->info('Backfilled '.$this->backfill($ledger).' rider(s).');
        }

        $problems = [];
        $riders = BodaRiderLedgerEntry::query()->distinct()->pluck('rider_id');
        foreach ($riders as $riderId) {
            $riderId = (int) $riderId;
            // Under the rider's lock: no payment or charge lands between the reads.
            $problems = [...$problems, ...DB::transaction(function () use ($ledger, $riderId): array {
                $ledger->lockRider($riderId);
                $found = [];
                $undated = BodaRiderLedgerEntry::where('rider_id', $riderId)->where('kind', BodaRiderLedgerEntry::CASH_COMMISSION)->whereNull('day')->count();
                if ($undated > 0) {
                    $found[] = "rider {$riderId}: {$undated} charge(s) without a day (run --backfill)";

                    return $found;
                }
                $byDay = DB::table('boda_rider_ledger')->where('rider_id', $riderId)->where('kind', BodaRiderLedgerEntry::CASH_COMMISSION)
                    ->groupBy('day')->selectRaw('day, count(*) as rides, -sum(amount) as commission')->get()
                    ->keyBy(fn ($r): string => substr((string) $r->day, 0, 10));
                $days = DB::table('boda_rider_days')->where('rider_id', $riderId)->get()
                    ->keyBy(fn ($r): string => substr((string) $r->day, 0, 10));
                $alloc = DB::table('boda_rider_allocations')->where('rider_id', $riderId)
                    ->groupBy('day')->selectRaw('day, sum(amount_cents) as cents')->pluck('cents', 'day')
                    ->mapWithKeys(fn ($c, $d): array => [substr((string) $d, 0, 10) => (int) $c]);

                foreach ($byDay->keys()->merge($days->keys())->unique() as $day) {
                    $want = $byDay->get($day);
                    $have = $days->get($day);
                    $wantCents = $want !== null ? CommissionPolicy::cents((float) $want->commission) : 0;
                    if ($have === null || (int) $have->commission_cents !== $wantCents || (int) $have->rides !== (int) ($want->rides ?? 0)) {
                        $found[] = "rider {$riderId} {$day}: day account does not match its ledger charges";
                    }
                    if ($have !== null && ((int) $have->paid_cents !== ($alloc[$day] ?? 0) || (int) $have->paid_cents < 0 || (int) $have->paid_cents > (int) $have->commission_cents)) {
                        $found[] = "rider {$riderId} {$day}: paid does not match allocations";
                    }
                }

                $owedDays = (int) $days->sum(fn ($r): int => (int) $r->commission_cents - (int) $r->paid_cents);
                if ($owedDays - $ledger->unappliedCents($riderId) !== -CommissionPolicy::cents($ledger->balance($riderId))) {
                    $found[] = "rider {$riderId}: day balances do not tie to the ledger balance";
                }

                return $found;
            })];
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }
        $this->info(count($riders).' rider(s) checked, '.count($problems).' problem(s).');

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }

    /** Dates every undated charge (pre-day-account, or from a host still on old code) and adds it to its day. */
    private function backfill(RiderLedger $ledger): int
    {
        $riders = BodaRiderLedgerEntry::where('kind', BodaRiderLedgerEntry::CASH_COMMISSION)->whereNull('day')->distinct()->pluck('rider_id');

        foreach ($riders as $riderId) {
            DB::transaction(function () use ($ledger, $riderId): void {
                $ledger->lockRider((int) $riderId);
                $charges = DB::table('boda_rider_ledger as l')->leftJoin('boda_rides as r', 'r.id', '=', 'l.ride_id')
                    ->where('l.rider_id', $riderId)->where('l.kind', BodaRiderLedgerEntry::CASH_COMMISSION)->whereNull('l.day')
                    ->get(['l.id', 'l.brand', 'l.amount', 'l.created_at', 'r.completed_at', 'r.fare']);
                $days = [];
                foreach ($charges as $c) {
                    $day = CommissionPolicy::day(CarbonImmutable::parse((string) ($c->completed_at ?? $c->created_at), 'UTC'));
                    DB::table('boda_rider_ledger')->where('id', $c->id)->update(['day' => $day]);
                    $days[$day] ??= ['brand' => (string) $c->brand, 'rides' => 0, 'gross' => 0, 'commission' => 0];
                    $days[$day]['rides']++;
                    $days[$day]['gross'] += CommissionPolicy::cents((float) ($c->fare ?? 0));
                    $days[$day]['commission'] -= CommissionPolicy::cents((float) $c->amount);
                }
                foreach ($days as $day => $d) {
                    // Additive: the day may already hold charges made on new code.
                    DB::statement(
                        'INSERT INTO boda_rider_days (brand, rider_id, day, rides, gross_cents, commission_cents, paid_cents, capped, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, 0, false, ?, ?)
                         ON CONFLICT (rider_id, day) DO UPDATE SET
                            rides = boda_rider_days.rides + excluded.rides,
                            gross_cents = boda_rider_days.gross_cents + excluded.gross_cents,
                            commission_cents = boda_rider_days.commission_cents + excluded.commission_cents,
                            updated_at = excluded.updated_at',
                        [$d['brand'], $riderId, $day, $d['rides'], $d['gross'], $d['commission'], now(), now()],
                    );
                }
                $ledger->settle((int) $riderId);
            });
        }

        return count($riders);
    }
}
