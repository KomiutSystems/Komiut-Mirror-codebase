<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\RideClass;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Services\Boda\CommissionPayments;
use App\Services\Boda\CommissionPolicy;
use App\Services\Boda\RiderLedger;
use App\Services\Boda\Tariffs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** P3B: daily commission cap, frozen per-ride policy, Nairobi day accounts and settlement. */
final class CommissionDaysTest extends QueueTestCase
{
    use BodaFixtures;

    private const API = '/api/v1/auth/boda/rider';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBodaFixtures();
        Http::preventStrayRequests();
    }

    private function capOn(float $percent = 9, float $cap = 150): void
    {
        // Riders can pay (STK), so me shows the fee block.
        config(['boda.commission_cap_enabled' => true, 'boda.commission_payments.brands.testing' => [
            'short_code' => '4123456', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'pass_key' => 'pk',
        ]]);
        CommissionPayments::recordPullRegistration('testing', '4123456');
        app(Tariffs::class)->update('testing', RideClass::Boda, ['commission_percent' => $percent, 'commission_daily_cap' => $cap]);
    }

    /** Nairobi wall-clock time, as the test clock. */
    private function at(string $nairobi): void
    {
        Carbon::setTestNow(Carbon::parse($nairobi, 'Africa/Nairobi')->utc());
    }

    /** An in-progress ride under the given frozen policy. */
    private function onTrip(BodaRider $rider, float $fare, ?float $ceiling, ?float $cap = 150, float $percent = 9): BodaRide
    {
        $ride = $this->rideAcceptedBy($rider, status: 'in_progress');
        $ride->forceFill([
            'fare' => $fare, 'commission_percent' => $percent,
            'commission_daily_cap' => $cap, 'commission_ceiling' => $ceiling,
            'started_at' => now(), 'arrived_at' => now(),
        ])->save();

        return $ride->refresh();
    }

    private function complete(BodaRide $ride, BodaRider $rider): BodaRide
    {
        $r = $this->boda()->complete($ride, $rider);
        $this->assertTrue($r->ok, json_encode($r->body));

        return $ride->refresh();
    }

    private function day(BodaRider $rider, string $date): ?object
    {
        return DB::table('boda_rider_days')->where('rider_id', $rider->id)->where('day', $date)->first();
    }

    /** The day accounts tie to the immutable ledger: days owed less unapplied credit = -balance. */
    private function assertBooksBalance(BodaRider $rider): void
    {
        $ledger = app(RiderLedger::class);
        $days = DB::table('boda_rider_days')->where('rider_id', $rider->id)
            ->selectRaw('coalesce(sum(commission_cents),0) c, coalesce(sum(paid_cents),0) p')->first();
        $charges = -CommissionPolicy::cents((float) BodaRiderLedgerEntry::where('rider_id', $rider->id)
            ->where('kind', BodaRiderLedgerEntry::CASH_COMMISSION)->sum('amount'));
        $allocated = (int) DB::table('boda_rider_allocations')->where('rider_id', $rider->id)->sum('amount_cents');
        $this->assertSame($charges, (int) $days->c, 'Day commission must equal ledger charges.');
        $this->assertSame($allocated, (int) $days->p, 'Day paid must equal allocations.');
        $this->assertSame(
            -CommissionPolicy::cents($ledger->balance((int) $rider->id)),
            (int) $days->c - (int) $days->p - $ledger->unappliedCents((int) $rider->id),
        );
        $this->assertSame(0, DB::table('boda_rider_days')->where('rider_id', $rider->id)->whereColumn('paid_cents', '>', 'commission_cents')->count());
        $this->assertSame(0, DB::table('boda_rider_days')->where('rider_id', $rider->id)->where('paid_cents', '<', 0)->count());
    }

    #[Test]
    public function with_the_cap_off_charging_is_unchanged_and_the_day_is_recorded(): void
    {
        $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->assertNull($ride->commission_daily_cap);
        $this->assertSame(round($ride->fare * 15 / 100, 2), $offer->commission);
        $rider = BodaRider::findOrFail($offer->rider_id);

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/offer')->assertOk()
            ->assertJsonPath('offer.commission', fn ($v): bool => (float) $v === $offer->commission)
            ->assertJsonPath('offer.kept', fn ($v): bool => (float) $v === round($ride->fare - $offer->commission, 2));

        $this->assertTrue($this->boda()->accept($rider, $offer)->ok);
        $this->assertSame($offer->commission, $ride->refresh()->commission_ceiling);
        $this->getJson(self::API.'/rides/'.$ride->id)->assertOk()->assertJsonPath('ride.commission', fn ($v): bool => (float) $v === $offer->commission);
        $this->boda()->arrived($ride, $rider);
        $this->boda()->start($ride->refresh(), $rider);
        $ride = $this->complete($ride->refresh(), $rider);

        $this->assertSame(round($ride->fare * 15 / 100, 2), $ride->commission);
        $today = CommissionPolicy::day(now());
        $row = $this->day($rider, $today);
        $this->assertSame(1, (int) $row->rides);
        $this->assertSame(CommissionPolicy::cents($ride->fare), (int) $row->gross_cents);
        $this->assertSame(CommissionPolicy::cents($ride->commission), (int) $row->commission_cents);
        $this->assertFalse((bool) $row->capped);
        $this->assertSame($today, BodaRiderLedgerEntry::sole()->day);
        $this->assertBooksBalance($rider);

        $this->getJson(self::API.'/earnings')->assertOk()
            ->assertJsonPath('today.takings', fn ($v): bool => (float) $v === $ride->fare)
            ->assertJsonPath('today.owed', fn ($v): bool => (float) $v === $ride->commission)
            ->assertJsonPath('today.paid', 0)
            ->assertJsonPath('today.cap_left', null);
        // The app's fee screens switch on with this key, so it waits for the cap switch.
        $this->getJson(self::API.'/me')->assertOk()->assertJsonMissingPath('commission');
        $this->getJson(self::API.'/days')->assertOk()
            ->assertJsonPath('days.0.date', $today)
            ->assertJsonPath('days.0.commission', fn ($v): bool => (float) $v === $ride->commission)
            ->assertJsonPath('owed.oldest_date', $today)
            ->assertJsonPath('owed.total', fn ($v): bool => (float) $v === $ride->commission);
    }

    #[Test]
    public function capped_rides_charge_until_the_daily_cap_and_no_further(): void
    {
        $this->capOn();
        $this->at('2026-12-03 09:00');
        $rider = $this->makeRider();

        $charged = [];
        foreach ([90.0, 90.0, 90.0] as $ceiling) {
            $charged[] = $this->complete($this->onTrip($rider, 1000, $ceiling), $rider)->commission;
        }

        $this->assertSame([90.0, 60.0, 0.0], $charged);
        $row = $this->day($rider, '2026-12-03');
        $this->assertSame(3, (int) $row->rides);
        $this->assertSame(300000, (int) $row->gross_cents);
        $this->assertSame(15000, (int) $row->commission_cents);
        $this->assertTrue((bool) $row->capped);
        $this->assertSame(3, BodaRiderLedgerEntry::where('kind', 'cash_commission')->count());
        $this->assertBooksBalance($rider);

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/days/2026-12-03')->assertOk()->assertExactJson(['day' => [
            'date' => '2026-12-03', 'rides' => 3, 'takings' => 3000, 'commission' => 150, 'paid' => 0,
            'owed' => 150, 'capped' => true, 'vat' => 20.69, 'etims_invoice_number' => null, 'payments' => [],
        ]]);
        $this->getJson(self::API.'/earnings')->assertOk()->assertJsonPath('today.cap_left', 0);
        $this->getJson(self::API.'/me')->assertOk()
            ->assertJsonPath('commission', ['percent' => 9, 'daily_cap' => 150, 'currency' => 'KES', 'credit' => 0, 'paybill' => null]);
    }

    #[Test]
    public function the_offer_shows_what_todays_cap_leaves_and_accept_freezes_it(): void
    {
        $this->capOn();
        $rider = $this->riderNearPickup(0.3);
        $this->complete($this->onTrip($rider, 1500, 135), $rider);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);

        $this->assertSame(150.0, $ride->commission_daily_cap);
        $this->assertSame(9.0, $ride->commission_percent);
        $this->assertSame(min(round($ride->fare * 9 / 100), 15.0), $offer->commission);
        $this->assertTrue($this->boda()->accept($rider, $offer)->ok);
        $ride->refresh();
        $this->assertSame($offer->commission, $ride->commission_ceiling);

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/rides/'.$ride->id)->assertOk()
            ->assertJsonPath('ride.commission', fn ($v): bool => (float) $v === $offer->commission)
            ->assertJsonPath('ride.kept', fn ($v): bool => (float) $v === round($ride->fare - $offer->commission, 2));
    }

    #[Test]
    public function a_zero_ceiling_accepted_before_midnight_stays_zero_after_it(): void
    {
        $this->capOn();
        $this->at('2026-12-03 23:58');
        $rider = $this->riderNearPickup(0.3);
        $this->complete($this->onTrip($rider, 2000, 150), $rider);
        $this->onlineNearPickup($rider, 0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->assertSame(0.0, $offer->commission);
        $this->assertTrue($this->boda()->accept($rider, $offer)->ok);
        $this->assertSame(0.0, $ride->refresh()->commission_ceiling);

        $this->at('2026-12-04 00:01');
        $this->boda()->arrived($ride, $rider);
        $this->boda()->start($ride->refresh(), $rider);
        $ride = $this->complete($ride->refresh(), $rider);

        $this->assertSame(0.0, $ride->commission);
        $this->assertSame(0, (int) $this->day($rider, '2026-12-04')->commission_cents);
        $this->assertSame(1, (int) $this->day($rider, '2026-12-04')->rides);
        $this->assertSame('2026-12-04', BodaRiderLedgerEntry::where('ride_id', $ride->id)->sole()->day);
        $this->assertBooksBalance($rider);
    }

    #[Test]
    public function a_ceiling_from_one_day_is_charged_against_the_completion_days_cap(): void
    {
        $this->capOn();
        $rider = $this->makeRider();
        $this->at('2026-12-03 23:59:59');
        $this->complete($this->onTrip($rider, 1000, 90), $rider);
        $late = $this->onTrip($rider, 1000, 90);

        $this->at('2026-12-04 00:00:00');
        $this->assertSame(90.0, $this->complete($late, $rider)->commission, 'A new Nairobi day starts with a full cap.');
        $this->assertSame(9000, (int) $this->day($rider, '2026-12-03')->commission_cents);
        $this->assertSame(9000, (int) $this->day($rider, '2026-12-04')->commission_cents);

        // The completion day's cap limits a ceiling frozen earlier.
        DB::table('boda_rider_days')->where('rider_id', $rider->id)->where('day', '2026-12-04')->update(['commission_cents' => 10000]);
        $this->assertSame(50.0, $this->complete($this->onTrip($rider, 1000, 90), $rider)->commission);
        $this->assertTrue((bool) $this->day($rider, '2026-12-04')->capped);
    }

    #[Test]
    public function a_ride_requested_before_the_cutover_keeps_the_legacy_charge(): void
    {
        $rider = $this->makeRider();
        $this->capOn();
        $this->complete($this->onTrip($rider, 2000, 150), $rider);
        $legacy = $this->onTrip($rider, 1000, null, cap: null, percent: 15);

        $this->assertSame(150.0, $this->complete($legacy, $rider)->commission, 'Uncapped percent, as before the cutover.');
        $this->assertSame(30000, (int) $this->day($rider, CommissionPolicy::day(now()))->commission_cents);
        $this->assertBooksBalance($rider);
    }

    #[Test]
    public function an_offer_made_before_offers_carried_commission_gets_todays_preview_at_accept(): void
    {
        $this->capOn();
        $rider = $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        DB::table('boda_ride_offers')->where('id', $offer->id)->update(['commission' => null]);

        $this->assertTrue($this->boda()->accept($rider, $offer->refresh())->ok);
        $this->assertSame(round($ride->fare * 9 / 100), $ride->refresh()->commission_ceiling);
    }

    #[Test]
    public function repeat_and_staff_completion_charge_and_count_each_ride_once(): void
    {
        $rider = $this->makeRider();
        $ride = $this->onTrip($rider, 400, null, cap: null, percent: 15);
        $this->complete($ride, $rider);
        $this->complete($ride, $rider);
        $staff = $this->onTrip($rider, 600, null, cap: null, percent: 15);
        $this->assertTrue($this->boda()->completeBySystem($staff)->ok);
        $this->assertSame(409, $this->boda()->completeBySystem($staff)->status);
        $this->complete($staff, $rider);

        $row = $this->day($rider, CommissionPolicy::day(now()));
        $this->assertSame(2, (int) $row->rides);
        $this->assertSame(15000, (int) $row->commission_cents);
        $this->assertSame(2, BodaRiderLedgerEntry::count());
        $this->assertBooksBalance($rider);
    }

    #[Test]
    public function hand_ins_settle_the_oldest_day_first_and_corrections_reverse_the_newest(): void
    {
        $ledger = app(RiderLedger::class);
        $rider = $this->makeRider();
        $this->at('2026-12-01 10:00');
        $this->complete($this->onTrip($rider, 1000, null, cap: null, percent: 15), $rider);
        $this->at('2026-12-02 10:00');
        $this->complete($this->onTrip($rider, 600, null, cap: null, percent: 15), $rider);
        $paid = fn (string $d): int => (int) $this->day($rider, $d)->paid_cents;

        $ledger->recordAdjustment($rider->id, 200, 'handed in');
        $this->assertSame([15000, 5000], [$paid('2026-12-01'), $paid('2026-12-02')]);
        $this->assertSame(['total' => 40.0, 'oldest_date' => '2026-12-02'], $ledger->owed($rider->id));
        $this->assertBooksBalance($rider);

        $ledger->recordAdjustment($rider->id, -100, 'recorded twice');
        $this->assertSame([10000, 0], [$paid('2026-12-01'), $paid('2026-12-02')]);
        $this->assertSame(['total' => 140.0, 'oldest_date' => '2026-12-01'], $ledger->owed($rider->id));
        $this->assertBooksBalance($rider);

        $ledger->recordAdjustment($rider->id, 300, 'handed in');
        $this->assertSame(16000, $ledger->unappliedCents($rider->id));
        $ledger->recordPayout($rider->id, 100, 'refund');
        $this->assertSame(6000, $ledger->unappliedCents($rider->id));
        $this->assertSame(['total' => 0.0, 'oldest_date' => null], $ledger->owed($rider->id));
        $this->assertBooksBalance($rider);

        // Leftover credit settles a later charge from the oldest credit with any left.
        $this->at('2026-12-03 10:00');
        $this->complete($this->onTrip($rider, 600, null, cap: null, percent: 15), $rider);
        $this->assertSame(6000, $paid('2026-12-03'));
        $this->assertSame(0, $ledger->unappliedCents($rider->id));
        $third = BodaRiderLedgerEntry::where('kind', 'adjustment')->where('amount', 300)->value('id');
        $this->assertSame([$third], DB::table('boda_rider_allocations')->where('day', '2026-12-03')->pluck('ledger_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(['total' => 30.0, 'oldest_date' => '2026-12-03'], $ledger->owed($rider->id));
        $this->assertBooksBalance($rider);

        // A debit beyond every settlement is owed even though it has no day.
        $ledger->recordPayout($rider->id, 500, 'mistake');
        $this->assertSame(['total' => 530.0, 'oldest_date' => '2026-12-01'], $ledger->owed($rider->id));
        $this->assertSame(0, (int) DB::table('boda_rider_days')->where('rider_id', $rider->id)->sum('paid_cents'));
        $this->assertBooksBalance($rider);
    }

    #[Test]
    public function the_days_range_is_dense_bounded_and_validated(): void
    {
        $this->at('2026-12-05 12:00');
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);

        $default = $this->getJson(self::API.'/days')->assertOk()->json('days');
        $this->assertCount(56, $default);
        $this->assertSame('2026-12-05', $default[0]['date']);
        $this->assertSame('2026-10-11', $default[55]['date']);
        $this->assertSame(0, $default[3]['rides']);

        $this->assertCount(93, $this->getJson(self::API.'/days?from=2026-09-04&to=2026-12-05')->assertOk()->json('days'));
        $this->getJson(self::API.'/days?from=2026-09-03&to=2026-12-05')->assertStatus(400);
        $this->getJson(self::API.'/days?from=2026-12-05&to=2026-12-04')->assertStatus(400);
        $this->getJson(self::API.'/days?to=2026-12-06')->assertStatus(400);
        $this->getJson(self::API.'/days?from=2026-02-31')->assertStatus(400);
        $this->getJson(self::API.'/days/2026-12-06')->assertStatus(400);
        $this->getJson(self::API.'/days/2026-02-30')->assertStatus(400);
        $this->getJson(self::API.'/days?from=2026-12-05&to=2026-12-05')->assertOk()->assertJsonCount(1, 'days');

        Sanctum::actingAs($this->makePassenger());
        $this->getJson(self::API.'/days')->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
    }

    #[Test]
    public function the_nairobi_day_boundary_is_midnight_not_the_business_day(): void
    {
        $rider = $this->makeRider();
        $this->at('2026-12-04 00:30');
        $this->complete($this->onTrip($rider, 1000, null, cap: null, percent: 15), $rider);
        $this->at('2026-12-03 23:30');
        $this->complete($this->onTrip($rider, 1000, null, cap: null, percent: 15), $rider);

        $this->assertSame(1, (int) $this->day($rider, '2026-12-04')->rides);
        $this->assertSame(1, (int) $this->day($rider, '2026-12-03')->rides);
        $this->assertSame('2026-12-03', CommissionPolicy::day(CarbonImmutable::parse('2026-12-03 20:59:59', 'UTC')));
        $this->assertSame('2026-12-04', CommissionPolicy::day(CarbonImmutable::parse('2026-12-03 21:00:00', 'UTC')));
    }

    #[Test]
    public function leftover_credit_settles_several_completions_on_one_day(): void
    {
        $ledger = app(RiderLedger::class);
        $rider = $this->makeRider();
        $this->at('2026-12-03 08:00');
        $ledger->recordAdjustment($rider->id, 500, 'float');
        foreach (['09:00', '10:00', '11:00'] as $time) {
            $this->at('2026-12-03 '.$time);
            $this->complete($this->onTrip($rider, 400, null, cap: null, percent: 15), $rider);
        }
        $this->complete($this->onTrip($rider, 1000, null, cap: null, percent: 15), $rider);
        $ledger->recordAdjustment($rider->id, 100, 'round-up');
        $this->complete($this->onTrip($rider, 400, null, cap: null, percent: 15), $rider);

        $day = $this->day($rider, '2026-12-03');
        $this->assertSame(5, (int) $day->rides);
        $this->assertSame(39000, (int) $day->commission_cents);
        $this->assertSame(39000, (int) $day->paid_cents);
        $this->assertSame(21000, $ledger->unappliedCents($rider->id));
        $this->assertSame(5, DB::table('boda_rider_allocations')->where('ledger_id', BodaRiderLedgerEntry::where('amount', 500)->value('id'))->count());
        $this->assertBooksBalance($rider);
    }

    #[Test]
    public function reconcile_backfills_charges_from_before_day_accounts_and_flags_drift(): void
    {
        $ledger = app(RiderLedger::class);
        $rider = $this->makeRider();
        $this->at('2026-12-01 10:00');
        $this->complete($this->onTrip($rider, 1000, null, cap: null, percent: 15), $rider);
        $this->at('2026-12-02 23:30');
        $this->complete($this->onTrip($rider, 600, null, cap: null, percent: 15), $rider);
        $ledger->recordAdjustment($rider->id, 100, 'handed in');
        // As if charged before P3B: undated charges, no day accounts or allocations.
        DB::table('boda_rider_allocations')->delete();
        DB::table('boda_rider_days')->delete();
        DB::table('boda_rider_ledger')->update(['day' => null]);

        // A completion on new code lands before the backfill runs.
        $this->at('2026-12-02 23:45');
        $this->complete($this->onTrip($rider, 400, null, cap: null, percent: 15), $rider);
        $this->artisan('boda:reconcile-days')->assertExitCode(1);
        $this->artisan('boda:reconcile-days --backfill')->assertExitCode(0);
        $this->artisan('boda:reconcile-days --backfill')->assertExitCode(0);
        $this->assertSame(['2026-12-01', '2026-12-02'], DB::table('boda_rider_days')->orderBy('day')->pluck('day')->map(fn ($d): string => substr((string) $d, 0, 10))->all());
        $this->assertSame(2, (int) $this->day($rider, '2026-12-02')->rides);
        $this->assertSame(15000, (int) $this->day($rider, '2026-12-02')->commission_cents);
        $this->assertSame(10000, (int) DB::table('boda_rider_days')->sum('paid_cents'));
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'cash_commission')->whereNull('day')->count());
        $this->assertBooksBalance($rider);

        DB::table('boda_rider_days')->where('day', '2026-12-02')->update(['commission_cents' => 1]);
        $this->artisan('boda:reconcile-days')->assertExitCode(1);
    }

    #[Test]
    public function cent_arithmetic_is_exact(): void
    {
        $this->assertSame(1350, CommissionPolicy::percentOf(15000, 9));
        $this->assertSame(1, CommissionPolicy::percentOf(10, 5));      // 0.5 cent rounds up
        $this->assertSame(1357, CommissionPolicy::percentOf(11000, 12.34)); // 13.574
        $this->assertSame(2069, CommissionPolicy::vat(15000));
        $this->assertSame(0, CommissionPolicy::limit(9000, 15000, 16000));
        // Capped policy: whole shillings, half up.
        $this->assertSame([1400, 1200, 1100, 700], array_map(fn (int $fare): int => CommissionPolicy::shillingsOf($fare * 100, 9), [150, 130, 120, 80]));
        $this->assertSame(2759, CommissionPolicy::vat(20000));
        $this->assertSame(17700, CommissionPolicy::room(20000, 2250)); // a legacy 22.50 leaves 177, not 177.50
        $this->assertSame(0, CommissionPolicy::room(20000, 20050));
    }

    #[Test]
    public function the_fee_is_whole_shillings_and_seventeen_rides_at_130_reach_the_200_cap(): void
    {
        $this->capOn(9, 200);
        $this->at('2026-12-03 09:00');
        $rider = $this->makeRider();

        $charged = [];
        foreach ([150, 130, 120, 80] as $fare) {
            $charged[] = $this->complete($this->onTrip($rider, $fare, null, cap: 200), $rider)->commission;
        }
        $this->assertSame([14.0, 12.0, 11.0, 7.0], $charged);

        $this->at('2026-12-04 09:00');
        $charged = [];
        for ($i = 0; $i < 18; $i++) {
            $charged[] = $this->complete($this->onTrip($rider, 130, null, cap: 200), $rider)->commission;
        }
        $this->assertSame(168.0, array_sum(array_slice($charged, 0, 14)));
        $this->assertSame([8.0, 0.0], array_slice($charged, 16));
        $row = $this->day($rider, '2026-12-04');
        $this->assertSame(20000, (int) $row->commission_cents);
        $this->assertTrue((bool) $row->capped);
        $this->assertBooksBalance($rider);
    }

    #[Test]
    public function credit_never_goes_negative_when_a_debit_has_nothing_to_reverse(): void
    {
        $this->capOn(9, 200);
        $rider = $this->makeRider();
        $ledger = app(RiderLedger::class);
        $ledger->recordPayout($rider->id, 50, 'payout with no hand-in');
        $ledger->recordAdjustment($rider->id, 30, 'handed in');
        $this->assertSame(-2000, $ledger->unappliedCents($rider->id));

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('commission.credit', 0);
        $this->getJson(self::API.'/days')->assertOk()->assertJsonPath('owed.total', 20);

        $ledger->recordAdjustment($rider->id, 45, 'handed in');
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('commission.credit', 25);
        $this->getJson(self::API.'/days')->assertOk()->assertJsonPath('owed.total', 0);
        $this->assertBooksBalance($rider);
    }

    #[Test]
    public function a_legacy_fee_with_cents_leaves_a_whole_shilling_cap(): void
    {
        $this->capOn(9, 200);
        $this->at('2026-12-03 09:00');
        $rider = $this->makeRider();
        $this->complete($this->onTrip($rider, 150, null, cap: null, percent: 15), $rider); // 22.50
        $this->assertSame(177.0, $this->complete($this->onTrip($rider, 5000, null, cap: 200), $rider)->commission);
        $this->assertTrue((bool) $this->day($rider, '2026-12-03')->capped, 'Fifty cents left is no room.');
        $this->assertSame(0.0, $this->complete($this->onTrip($rider, 500, null, cap: 200), $rider)->commission);

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/earnings')->assertOk()->assertJsonPath('today.cap_left', 0);
    }
}
