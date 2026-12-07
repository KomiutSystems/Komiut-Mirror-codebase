<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Events\Boda\BodaCommissionPaymentChanged;
use App\Models\Boda\BodaCommissionPayment;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Services\Boda\CommissionPayments;
use App\Services\Boda\CommissionPolicy;
use App\Services\Boda\RiderLedger;
use App\Support\Phone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Backend prompt 2.5.3-2.5.7: riders paying Komiut's fee by M-Pesa prompt. */
final class CommissionPaymentsTest extends QueueTestCase
{
    use BodaFixtures;

    private const API = '/api/v1/auth/boda/rider';

    /** What stkQuery answers; null = Daraja unreachable. */
    private ?string $queryCode = '0';

    private int $checkouts = 0;

    private bool $pushThrows = false;

    private array|string|null $pushRefusal = null;

    private int $pushRefusalStatus = 400;

    /** @var array<string, ?string> stkQuery answer per checkout, over */
    private array $queryCodes = [];

    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBodaFixtures();
        Http::preventStrayRequests();
        config([
            'boda.commission_cap_enabled' => true,
            'boda.commission_payments.brands.testing' => [
                'short_code' => '4123456', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'pass_key' => 'pk',
            ],
        ]);
        Http::fake([
            '*oauth/v1/generate*' => Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            '*stkpush/v1/processrequest*' => function () {
                if ($this->pushThrows) {
                    throw new ConnectionException('timed out');
                }
                if ($this->pushRefusal !== null) {
                    return Http::response($this->pushRefusal, $this->pushRefusalStatus);
                }
                $this->checkouts++;

                return Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_'.$this->checkouts, 'MerchantRequestID' => 'm'.$this->checkouts]);
            },
            '*stkpushquery/v1/query*' => function (Request $req) {
                $this->queries++;
                $code = array_key_exists((string) $req['CheckoutRequestID'], $this->queryCodes) ? $this->queryCodes[(string) $req['CheckoutRequestID']] : $this->queryCode;

                return $code === null ? Http::response('busy', 500) : Http::response(['ResultCode' => $code, 'ResultDesc' => 'x']);
            },
        ]);
    }

    private function at(string $nairobi): void
    {
        Carbon::setTestNow(Carbon::parse($nairobi, 'Africa/Nairobi')->utc());
    }

    /** A completed ride charging exactly $fee on the current Nairobi day. */
    private function owe(BodaRider $rider, float $fee): BodaRide
    {
        $ride = $this->rideAcceptedBy($rider, status: 'in_progress');
        $ride->forceFill(['fare' => round($fee * 10, 2), 'commission_percent' => 10, 'commission_daily_cap' => null, 'commission_ceiling' => null, 'started_at' => now(), 'arrived_at' => now()])->save();
        $this->assertTrue($this->boda()->complete($ride->refresh(), $rider)->ok);

        return $ride->refresh();
    }

    private function pay(BodaRider $rider, int $amount, ?string $key = null, array $extra = []): TestResponse
    {
        Sanctum::actingAs($rider->user);

        return $this->withHeader('Idempotency-Key', $key ?? bin2hex(random_bytes(8)))
            ->postJson(self::API.'/commission/payments', ['amount' => $amount] + $extra);
    }

    private function daraja(BodaCommissionPayment $p, string $code, ?string $receipt = null, ?string $checkout = null): void
    {
        $body = ['Body' => ['stkCallback' => array_filter([
            'MerchantRequestID' => 'm', 'CheckoutRequestID' => $checkout ?? $p->rail_reference, 'ResultCode' => (int) $code, 'ResultDesc' => 'whatever Safaricom says',
            'CallbackMetadata' => $code === '0' ? ['Item' => [
                ['Name' => 'Amount', 'Value' => 99999], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt ?? 'TL4R'.$p->id],
                ['Name' => 'TransactionDate', 'Value' => 20261206101500], ['Name' => 'PhoneNumber', 'Value' => 254712345678],
            ]] : null,
        ], fn ($v) => $v !== null)]];
        $this->postJson('/api/boda/commission/payments/'.$p->callback_nonce.'/callback', $body)->assertOk()->assertJsonPath('ResultCode', 0);
    }

    private function day(BodaRider $rider, string $date): object
    {
        return DB::table('boda_rider_days')->where('rider_id', $rider->id)->where('day', $date)->first();
    }

    #[Test]
    public function a_prompt_pays_the_oldest_day_first_and_shows_on_the_days(): void
    {
        Event::fake([BodaCommissionPaymentChanged::class]);
        $rider = $this->makeRider();
        $this->at('2026-12-04 10:00');
        $this->owe($rider, 120);
        $this->at('2026-12-05 10:00');
        $this->owe($rider, 90);
        $this->at('2026-12-06 09:00');
        $this->owe($rider, 14);

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertOk()
            ->assertJsonPath('owed.amount', fn ($v): bool => (float) $v === 210.0)->assertJsonPath('owed.date', '2026-12-04')->assertJsonPath('owed.days', 2)->assertJsonPath('owed.currency', 'KES')
            ->assertJsonPath('payment', null);

        $r = $this->pay($rider, 150)->assertStatus(202)
            ->assertJsonPath('payment.status', 'pending')->assertJsonPath('payment.amount', fn ($v): bool => (float) $v === 150.0)
            ->assertJsonPath('payment.via', 'stk')->assertJsonPath('payment.days', []);
        $p = BodaCommissionPayment::findOrFail($r->json('payment.id'));
        $this->assertSame('ws_CO_1', $p->rail_reference);
        Http::assertSent(fn (Request $req): bool => str_contains($req->url(), 'processrequest')
            && $req['Amount'] === 150 && $req['AccountReference'] === 'BR'.$rider->id && $req['PartyB'] === 4123456
            && str_ends_with($req['CallBackURL'], '/api/boda/commission/payments/'.$p->callback_nonce.'/callback')
            && (string) $req['PhoneNumber'] === Phone::msisdn((string) $rider->user->phone));
        $this->getJson(self::API.'/me')->assertJsonPath('payment.id', $p->id);

        $this->daraja($p, '0', 'TL4ABC');
        $p->refresh();
        $this->assertSame('completed', $p->status);
        $this->assertSame('TL4ABC', $p->mpesa_receipt);
        $this->assertSame(['2026-12-04' => 12000, '2026-12-05' => 3000, '2026-12-06' => 0], [
            '2026-12-04' => (int) $this->day($rider, '2026-12-04')->paid_cents,
            '2026-12-05' => (int) $this->day($rider, '2026-12-05')->paid_cents,
            '2026-12-06' => (int) $this->day($rider, '2026-12-06')->paid_cents,
        ]);
        $this->assertSame(15000, CommissionPolicy::cents((float) BodaRiderLedgerEntry::where('kind', 'commission_payment')->sum('amount')));

        $this->getJson(self::API.'/commission/payments/'.$p->id)->assertOk()
            ->assertJsonPath('payment.mpesa_receipt', 'TL4ABC')
            ->assertJsonPath('payment.days.0.date', '2026-12-04')->assertJsonPath('payment.days.0.amount', fn ($v): bool => (float) $v === 120.0)->assertJsonPath('payment.days.1.date', '2026-12-05')->assertJsonPath('payment.days.1.amount', fn ($v): bool => (float) $v === 30.0)
            ->assertJsonPath('payment.vat', fn ($v): bool => (float) $v === 20.69);
        $this->getJson(self::API.'/days?from=2026-12-04&to=2026-12-06')->assertOk()
            ->assertJsonPath('days.1.payments.0.amount', fn ($v): bool => (float) $v === 30.0)
            ->assertJsonPath('days.1.payments.0.mpesa_receipt', 'TL4ABC')
            ->assertJsonPath('days.2.payments.0.amount', fn ($v): bool => (float) $v === 120.0)
            ->assertJsonPath('days.0.payments', []);
        $this->getJson(self::API.'/me')->assertOk()
            ->assertJsonPath('owed.amount', fn ($v): bool => (float) $v === 60.0)->assertJsonPath('owed.date', '2026-12-05')->assertJsonPath('owed.days', 1)
            ->assertJsonPath('payment', null);
        // Never a passenger wallet credit.
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        Event::assertDispatched(BodaCommissionPaymentChanged::class, fn ($e): bool => $e->riderUserId === (int) $rider->user_id
            && $e->payment['status'] === 'completed' && $e->broadcastAs() === 'boda.commission.payment');
    }

    #[Test]
    public function refusals_nothing_owed_too_much_and_no_shortcode(): void
    {
        $rider = $this->makeRider();
        $this->pay($rider, 10)->assertStatus(409)->assertJsonPath('reason', 'nothing_owed');

        $this->owe($rider, 50);
        $this->pay($rider, 51)->assertStatus(409)->assertJsonPath('reason', 'amount_above_owed')->assertJsonPath('owed', fn ($v): bool => (float) $v === 50.0);
        $this->pay($rider, 0)->assertStatus(400);
        $this->pay($rider, 10, extra: ['phone' => '12345'])->assertStatus(400)->assertJsonValidationErrorFor('phone', 'errors');
        Sanctum::actingAs($rider->user);
        $this->postJson(self::API.'/commission/payments', ['amount' => 10])->assertStatus(400);

        config(['boda.commission_payments.brands.testing.short_code' => null]);
        $this->pay($rider, 50)->assertStatus(503)->assertJsonPath('reason', 'mpesa_unavailable');
        Http::assertNotSent(fn (Request $req): bool => str_contains($req->url(), 'processrequest'));
        $this->assertSame(0, BodaCommissionPayment::count());
    }

    #[Test]
    public function one_prompt_at_a_time_inside_its_two_minutes_and_a_key_is_one_payment(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);

        $first = $this->pay($rider, 40, 'tap-1')->assertStatus(202)->json('payment.id');
        $this->pay($rider, 40, 'tap-1')->assertStatus(202)->assertJsonPath('payment.id', $first);
        $this->assertSame(1, app(CommissionPayments::class)->start($rider, 40, null, 'tap-1')->body['payment']['id'] === $first ? 1 : 0);
        $this->pay($rider, 40, 'tap-2')->assertStatus(409)->assertJsonPath('reason', 'payment_pending')->assertJsonPath('payment.id', $first);
        $this->assertSame(1, $this->checkouts);

        $this->travel(121)->seconds();
        $second = $this->pay($rider, 40, 'tap-3')->assertStatus(202)->json('payment.id');
        $this->assertNotSame($first, $second);
        $this->assertSame(2, $this->checkouts);
    }

    #[Test]
    public function failures_carry_a_code_and_no_answer_is_never_a_failure(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $codes = ['1032' => ['cancelled', 'cancelled'], '1' => ['failed', 'not_enough_money'], '2001' => ['failed', 'wrong_pin'], '1001' => ['failed', 'phone_busy'], '17' => ['failed', 'other']];
        foreach ($codes as $code => [$status, $failure]) {
            $p = BodaCommissionPayment::findOrFail($this->pay($rider, 10)->assertStatus(202)->json('payment.id'));
            $this->daraja($p, (string) $code);
            $this->getJson(self::API.'/commission/payments/'.$p->id)
                ->assertJsonPath('payment.status', $status)->assertJsonPath('payment.failure', $failure);
            $this->assertStringNotContainsString('Safaricom', (string) json_encode($p->refresh()->toArray()));
        }

        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 10)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '1037');
        $this->assertSame('pending', $p->refresh()->status);
        $this->travel(151)->seconds();
        $this->queryCode = '1037';
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->getJson(self::API.'/me')->assertJsonPath('payment.status', 'timed_out')->assertJsonPath('payment.failure', null);

        // Still asked about, but off the home screen after a while; closed past the lookback.
        $this->travel(15)->minutes();
        $this->getJson(self::API.'/me')->assertJsonPath('payment', null);
        $this->travel(48)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['failed', 'other'], [$p->refresh()->status, $p->failure]);
    }

    #[Test]
    public function an_unverified_success_waits_for_recovery_and_a_later_failure_cannot_close_it(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->json('payment.id'));

        $this->queryCode = null;
        $this->daraja($p, '0', 'TL4LATE');
        $this->assertSame('pending', $p->refresh()->status);
        $this->assertSame('TL4LATE', $p->mpesa_receipt);
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // A forged failure for the same nonce changes nothing once a receipt is held.
        $this->daraja($p, '1032');
        $this->assertSame('pending', $p->refresh()->status);

        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('timed_out', $p->refresh()->status);

        $this->queryCode = '0';
        $this->travel(1)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('completed', $p->refresh()->status);
        $this->assertSame('TL4LATE', $p->mpesa_receipt);
        $this->assertSame(['total' => 0.0, 'oldest_date' => null], app(RiderLedger::class)->owed($rider->id));

        // Replays settle nothing twice.
        $this->daraja($p, '0', 'TL4LATE');
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function two_real_payments_leave_the_surplus_as_credit_for_the_next_fees(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 60);
        $a = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));
        $this->travel(121)->seconds();
        $b = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));

        $this->daraja($b, '0', 'TL4B');
        $this->daraja($a, '0', 'TL4A');
        $this->assertSame(['completed', 'completed'], [$a->refresh()->status, $b->refresh()->status]);

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertJsonPath('commission.credit', fn ($v): bool => (float) $v === 60.0)->assertJsonPath('owed', null);
        $this->pay($rider, 1)->assertStatus(409)->assertJsonPath('reason', 'nothing_owed');

        $this->owe($rider, 25);
        $this->getJson(self::API.'/me')->assertJsonPath('commission.credit', fn ($v): bool => (float) $v === 35.0);
    }

    #[Test]
    public function a_legacy_fee_with_cents_can_be_paid_off_in_whole_shillings(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 168.5);
        $this->pay($rider, 170)->assertStatus(409)->assertJsonPath('reason', 'amount_above_owed')->assertJsonPath('owed', fn ($v): bool => (float) $v === 168.5);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 169)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0');

        $ledger = app(RiderLedger::class);
        $this->assertSame(['total' => 0.0, 'oldest_date' => null], $ledger->owed($rider->id));
        $this->assertSame(50, $ledger->unappliedCents($rider->id));
    }

    #[Test]
    public function a_send_that_timed_out_is_settled_by_its_callback_and_a_refusal_is_503(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 80);

        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 80)->assertStatus(202)->assertJsonPath('payment.status', 'pending')->json('payment.id'));
        $this->assertNull($p->rail_reference);
        $this->daraja($p, '0', 'TL4AMB', checkout: 'ws_CO_99');
        $this->assertSame(['completed', 'ws_CO_99'], [$p->refresh()->status, $p->rail_reference]);

        $this->owe($rider, 30);
        $this->pushThrows = false;
        $this->pushRefusal = ['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PhoneNumber'];
        $this->pay($rider, 30)->assertStatus(503)->assertJsonPath('reason', 'mpesa_unavailable')
            ->assertJsonPath('payment.status', 'failed')->assertJsonPath('payment.failure', 'other');
    }

    #[Test]
    public function a_callback_for_another_checkout_or_an_unknown_nonce_moves_nothing(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));

        $this->daraja($p, '0', 'TL4FORGED', checkout: 'ws_CO_other');
        $this->assertSame('pending', $p->refresh()->status);
        $this->assertNull($p->mpesa_receipt);
        $this->postJson('/api/boda/commission/payments/'.str_repeat('a', 64).'/callback', ['Body' => ['stkCallback' => ['ResultCode' => 0]]])->assertOk();
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function one_receipt_settles_one_payment(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $a = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));
        $this->daraja($a, '0', 'TL4SAME');
        $this->travel(121)->seconds();
        $b = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));

        $this->daraja($b, '0', 'TL4SAME');
        $this->assertFalse(app(CommissionPayments::class)->settle($b->refresh(), 'TL4SAME', null, 'test'));
        $this->assertNull($b->refresh()->ledger_id);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_payment_is_only_its_riders(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        $id = $this->pay($rider, 50)->json('payment.id');

        Sanctum::actingAs($this->makeRider()->user);
        $this->getJson(self::API.'/commission/payments/'.$id)->assertNotFound()->assertJsonPath('reason', 'not_found');
    }

    #[Test]
    public function me_hides_owed_and_payment_while_the_switch_is_off(): void
    {
        config(['boda.commission_cap_enabled' => false]);
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonMissingPath('owed')->assertJsonMissingPath('payment');
    }

    #[Test]
    public function recovery_asks_again_on_a_non_final_answer_and_a_late_callback_adds_the_receipt(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));

        // 4999 "still processing" never closes a payment.
        $this->travel(3)->minutes();
        $this->queryCode = '4999';
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', 1], [$p->refresh()->status, $p->checks]);
        $asked = $this->queries;
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame($asked, $this->queries, 'backs off before asking again');

        $this->travel(1)->minutes();
        $this->queryCode = '0';
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('completed', $p->refresh()->status);
        $this->assertNull($p->mpesa_receipt);

        $this->daraja($p, '0', 'TL4AFTER');
        $this->assertSame('TL4AFTER', $p->refresh()->mpesa_receipt);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // A final answer does close one.
        $this->travel(3)->minutes();
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 40)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->queryCode = '1032';
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['cancelled', 'cancelled'], [$q->refresh()->status, $q->failure]);
    }

    #[Test]
    public function prompts_nobody_answers_never_crowd_out_a_paid_one(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $rows = [];
        for ($i = 0; $i < 210; $i++) {
            $rows[] = ['brand' => 'testing', 'rider_id' => $rider->id, 'amount_cents' => 1000, 'via' => 'stk', 'status' => 'timed_out',
                'rail_reference' => 'ws_old_'.$i, 'checks' => 3, 'next_check_at' => now()->subSecond(), 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()];
            $this->queryCodes['ws_old_'.$i] = '1037';
        }
        DB::table('boda_commission_payments')->insert($rows);

        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('completed', $p->refresh()->status);
        $this->assertSame(210, BodaCommissionPayment::where('status', 'timed_out')->count());
    }

    #[Test]
    public function a_send_no_callback_claims_closes_and_a_late_callback_still_settles_it(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 80);
        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 80)->assertStatus(202)->json('payment.id'));

        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->getJson(self::API.'/me')->assertJsonPath('payment.status', 'timed_out');
        $this->travel(15)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['failed', 'other'], [$p->refresh()->status, $p->failure]);
        $this->getJson(self::API.'/me')->assertJsonPath('payment', null);

        $this->daraja($p, '0', 'TL4LATE', checkout: 'ws_CO_late');
        $this->assertSame(['completed', 'TL4LATE'], [$p->refresh()->status, $p->mpesa_receipt]);
    }

    #[Test]
    public function a_bare_gateway_error_may_have_sent_the_prompt_and_a_refusal_replays_as_503(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 80);
        $this->pushRefusal = '<html>Gateway Timeout</html>';
        $this->pushRefusalStatus = 504;
        $this->pay($rider, 30)->assertStatus(202)->assertJsonPath('payment.status', 'pending');

        // Daraja's own errorCode on a 5xx, or an HTML 403: no prompt went out.
        $refusals = [[['requestId' => 'x', 'errorCode' => '500.001.1001', 'errorMessage' => 'Merchant does not exist'], 500], ['<html>Forbidden</html>', 403]];
        foreach ($refusals as $i => [$body, $status]) {
            $this->travel(121)->seconds();
            [$this->pushRefusal, $this->pushRefusalStatus] = [$body, $status];
            $this->pay($rider, 30, 'key-'.$i)->assertStatus(503)->assertJsonPath('reason', 'mpesa_unavailable');
            $this->pay($rider, 30, 'key-'.$i)->assertStatus(503)->assertJsonPath('reason', 'mpesa_unavailable')->assertJsonPath('payment.status', 'failed');
        }
    }

    #[Test]
    public function a_day_lists_only_the_payments_still_paying_it(): void
    {
        $this->at('2026-12-06 09:00');
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        $a = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));
        $this->daraja($a, '0', 'TL4A');

        // A correction takes the money back off the day; the rider pays again.
        app(RiderLedger::class)->recordAdjustment($rider->id, -50.0, 'reversed');
        app(RiderLedger::class)->settle($rider->id);
        $this->travel(121)->seconds();
        $b = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));
        $this->daraja($b, '0', 'TL4B');

        $this->getJson(self::API.'/days?from=2026-12-06&to=2026-12-06')->assertOk()
            ->assertJsonCount(1, 'days.0.payments')
            ->assertJsonPath('days.0.payments.0.mpesa_receipt', 'TL4B');
        $this->getJson(self::API.'/commission/payments/'.$a->id)->assertJsonPath('payment.days', []);
        $this->getJson(self::API.'/commission/payments/'.$b->id)->assertJsonPath('payment.days.0.date', '2026-12-06');
    }

    #[Test]
    public function a_day_re_paid_by_a_correction_lists_no_payment(): void
    {
        $this->at('2026-12-06 09:00');
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        $a = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));
        $this->daraja($a, '0', 'TL4A');

        $ledger = app(RiderLedger::class);
        $ledger->recordAdjustment($rider->id, -50.0, 'reversed');
        $ledger->settle($rider->id);
        $ledger->recordAdjustment($rider->id, 50.0, 'waived');
        $ledger->settle($rider->id);

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/days?from=2026-12-06&to=2026-12-06')->assertOk()->assertJsonPath('days.0.payments', []);
        $this->getJson(self::API.'/commission/payments/'.$a->id)->assertJsonPath('payment.days', []);
    }

    private function goOnline(BodaRider $rider): TestResponse
    {
        Sanctum::actingAs($rider->user);

        return $this->postJson(self::API.'/online', ['latitude' => -1.2864, 'longitude' => 36.825]);
    }

    #[Test]
    public function an_earlier_unpaid_day_keeps_the_rider_offline_until_it_is_paid(): void
    {
        $this->at('2026-12-05 10:00');
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->goOnline($rider)->assertOk(); // today's own fee never blocks

        $this->at('2026-12-06 09:00');
        $this->goOnline($rider)->assertStatus(403)->assertJsonPath('reason', 'commission_unpaid')
            ->assertJsonPath('amount', fn ($v): bool => (float) $v === 100.0)
            ->assertJsonPath('currency', 'KES')->assertJsonPath('date', '2026-12-05');

        config(['boda.commission_cap_enabled' => false]);
        $this->goOnline($rider)->assertOk();
        config(['boda.commission_cap_enabled' => true]);

        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TL4GATE');
        $this->goOnline($rider)->assertOk();
    }

    #[Test]
    public function a_rider_online_since_before_midnight_is_taken_offline_by_the_refusal_and_waits_afresh_after_paying(): void
    {
        $this->at('2026-12-05 21:00');
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->goOnline($rider)->assertOk();

        // Still online at 09:00 and paying: the wait restarts, the hours blocked don't count.
        $this->at('2026-12-06 09:00');
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TL4MORNING');
        $this->assertSame(now()->toIso8601String(), Carbon::parse((string) DB::table('boda_rider_presence')->where('rider_id', $rider->id)->value('online_since'))->toIso8601String());

        // Owing again from an earlier day and asking to go online: refused and taken offline.
        $this->at('2026-12-06 10:00');
        $this->owe($rider, 50);
        $this->at('2026-12-07 09:00');
        $this->goOnline($rider)->assertStatus(403)->assertJsonPath('reason', 'commission_unpaid');
        $this->assertFalse((bool) DB::table('boda_rider_presence')->where('rider_id', $rider->id)->value('online'));
    }

    #[Test]
    public function debt_not_tied_to_a_day_also_blocks(): void
    {
        $rider = $this->makeRider();
        app(RiderLedger::class)->recordAdjustment($rider->id, -30.0, 'charge');
        app(RiderLedger::class)->settle($rider->id);
        $this->goOnline($rider)->assertStatus(403)->assertJsonPath('reason', 'commission_unpaid')
            ->assertJsonPath('amount', fn ($v): bool => (float) $v === 30.0);

        // The only rider nearby owes: the passenger is told at once, and the quote counts nobody.
        $this->onlineNearPickup($rider, 0.3);
        $r = $this->boda()->request($this->makePassenger(), $this->trip(), null);
        $this->assertFalse($r->ok);
        $this->assertSame('no_riders_nearby', $r->body['reason'] ?? null);
    }

    #[Test]
    public function dispatch_skips_a_rider_owing_an_earlier_day(): void
    {
        $this->at('2026-12-05 10:00');
        $owing = $this->makeRider();
        $this->owe($owing, 50);
        $today = $this->makeRider();

        $this->at('2026-12-06 09:00');
        $this->owe($today, 50); // today's fee: still offered rides
        $this->onlineNearPickup($owing, 0.3);
        $this->onlineNearPickup($today, 3.0);

        // A pool of one: the owing rider must not take the only slot.
        config(['boda.max_candidates' => 1, 'boda.dispatch.pool' => 1]);
        $this->assertSame($today->id, (int) $this->pendingOffer($this->requestRide($this->makePassenger()))->rider_id);

        config(['boda.commission_cap_enabled' => false]);
        $this->assertSame($owing->id, (int) $this->pendingOffer($this->requestRide($this->makePassenger()))->rider_id);
    }
}
