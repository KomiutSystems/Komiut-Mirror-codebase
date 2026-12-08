<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Events\Boda\BodaCommissionPaymentChanged;
use App\Http\Controllers\APIs\Payments\BodaCommissionC2bController;
use App\Http\Controllers\APIs\Payments\BodaCommissionCallbackController;
use App\Models\Boda\BodaCommissionPayment;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\Boda\BodaRiderPresence;
use App\Models\MpesaLog;
use App\Models\PlatformNotification as PlatformAlert;
use App\Notifications\PlatformNotification;
use App\Services\Boda\CommissionPayments;
use App\Services\Boda\CommissionPolicy;
use App\Services\Boda\RiderLedger;
use App\Services\Mpesa\DarajaClient;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use App\Support\Http\SecretPath;
use App\Support\Phone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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

    /** @var list<string> CheckoutRequestID of every stkQuery, in order */
    private array $asked = [];

    /** @var list<string> CallBackURL of every push */
    private array $callbackUrls = [];

    /** @var array<string, string>|null shortcode => passkey Daraja accepts a query for, per checkout's own shortcode; null = any */
    private ?array $queryCredentials = null;

    /** @var array<string, string> checkout => shortcode it was pushed on */
    private array $pushedOn = [];

    /** @var array{0: array<string, string>, 1: int}|null an errorCode body stkQuery answers instead, with its status */
    private ?array $queryError = null;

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
        // Prompts need Pull on their shortcode.
        CommissionPayments::recordPullRegistration('testing', '4123456');
        Http::fake([
            '*oauth/v1/generate*' => Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            '*stkpush/v1/processrequest*' => function (Request $req) {
                $this->callbackUrls[] = (string) $req['CallBackURL'];
                if ($this->pushThrows) {
                    throw new ConnectionException('timed out');
                }
                if ($this->pushRefusal !== null) {
                    return Http::response($this->pushRefusal, $this->pushRefusalStatus);
                }
                $this->checkouts++;
                $this->pushedOn['ws_CO_'.$this->checkouts] = (string) $req['BusinessShortCode'];

                return Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_'.$this->checkouts, 'MerchantRequestID' => 'm'.$this->checkouts]);
            },
            '*stkpushquery/v1/query*' => function (Request $req) {
                $this->queries++;
                $this->asked[] = (string) $req['CheckoutRequestID'];
                if ($this->queryError !== null) {
                    return Http::response($this->queryError[0], $this->queryError[1]);
                }
                if ($this->queryCredentials !== null) {
                    // Daraja answers only on the shortcode the checkout was pushed on, signed with its passkey.
                    $on = $this->pushedOn[(string) $req['CheckoutRequestID']] ?? '';
                    $key = $this->queryCredentials[$on] ?? null;
                    if ((string) $req['BusinessShortCode'] !== $on || $key === null || base64_decode((string) $req['Password']) !== $on.$key.$req['Timestamp']) {
                        return Http::response(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid CheckoutRequestID'], 400);
                    }
                }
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
            && $req['Amount'] === 150 && $req['AccountReference'] === 'KP'.$p->id && $req['PartyB'] === 4123456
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

        // Still asked about, but off the home screen after a while. 1037 is no final answer:
        // past the lookback it is never closed, support hears and it is still asked.
        $this->travel(15)->minutes();
        $this->getJson(self::API.'/me')->assertJsonPath('payment', null);
        $this->travel(48)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', 'unanswered', null], [$p->refresh()->status, $p->failure, $p->answered_at]);
        $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.payment.unanswered:testing')->exists());
        // Past the lookback recovery no longer asks; support's ask still closes it on a final answer.
        $this->queryCode = '1';
        $this->travel(1)->days();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('timed_out', $p->refresh()->status);
        $this->artisan('boda:settle-payment', ['id' => $p->id])->assertFailed();
        $this->assertSame(['failed', 'not_enough_money'], [$p->refresh()->status, $p->failure]);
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
    public function a_send_that_timed_out_ignores_a_callback_naming_a_checkout_its_kp_c2b_settles_it_and_a_refusal_is_503(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 80);
        $this->travel(1)->days();

        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 80)->assertStatus(202)->assertJsonPath('payment.status', 'pending')->json('payment.id'));
        $this->assertNull($p->rail_reference);
        // The body is unauthenticated: a checkout it names is never adopted.
        $this->daraja($p, '0', 'TL4AMB', checkout: 'ws_CO_99');
        $this->assertSame(['pending', null, null], [$p->refresh()->status, $p->rail_reference, $p->mpesa_receipt]);
        $this->promptC2b($p, 'TL4AMB');
        $this->assertSame(['completed', 'TL4AMB'], [$p->refresh()->status, $p->mpesa_receipt]);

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
    public function a_callback_reads_its_json_body_never_the_query(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));
        $url = '/api/boda/commission/payments/'.$p->callback_nonce.'/callback';

        // Another tenant's balance result relayed to this URL, the STK verdict only in the query.
        foreach (['0', '1032'] as $code) {
            $this->postJson($url.'?'.http_build_query(['Body' => ['stkCallback' => [
                'CheckoutRequestID' => $p->rail_reference, 'ResultCode' => $code,
                'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TL4QUERY'.$code]]],
            ]]]), ['Result' => ['ResultType' => 0, 'ResultCode' => 0, 'TransactionID' => 'SKL0000000']])->assertOk();
        }

        $this->assertSame('pending', $p->refresh()->status);
        $this->assertNull($p->mpesa_receipt);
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
    public function a_send_whose_push_answer_was_lost_stays_open_unconfirmed_alerted_and_only_its_kp_c2b_settles_it(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 80);
        $this->travel(1)->days();
        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 80)->assertStatus(202)->json('payment.id'));

        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->getJson(self::API.'/me')->assertJsonPath('payment.status', 'timed_out');
        $this->travel(15)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        // Never closed unpaid without a final stkQuery answer: left timed out, marked for support.
        $this->assertSame(['timed_out', 'unconfirmed'], [$p->refresh()->status, $p->failure]);
        $this->getJson(self::API.'/commission/payments/'.$p->id)->assertJsonPath('payment.status', 'timed_out')->assertJsonPath('payment.failure', null);
        $this->getJson(self::API.'/me')->assertJsonPath('payment', null);
        $alert = PlatformAlert::where('event', 'boda.payment.unconfirmed')->sole();
        $this->assertSame('boda.payment.unconfirmed:'.$p->id, $alert->dedupe_key);
        $this->assertStringContainsString('KP'.$p->id, (string) $alert->summary);
        // Past 48h only the statement says: the summary (cut at 300) carries every step.
        $this->assertStringContainsString("settle-payment {$p->id} --adjusted --trans-id=<TransID> --statement-checked. Not paid: --unpaid --statement-checked.",
            (string) $alert->summary);
        $this->assertLessThan(300, mb_strlen((string) $alert->summary));
        $this->assertStringNotContainsString('254712', json_encode($alert->toArray()));

        // A callback can't name its checkout; its own C2B still lands it.
        $this->daraja($p, '0', 'TL4LATE', checkout: 'ws_CO_late');
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', null], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->promptC2b($p, 'TL4LATE');
        $this->assertSame(['completed', 'TL4LATE'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // Its KP confirmation still being routed: the send stays open until recovery lands it.
        $this->owe($rider, 50);
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $this->travel(16)->minutes();
        DB::table('boda_paybill_confirmations')->insert(['brand' => 'testing', 'reason' => CommissionPayments::UNROUTED, 'trans_id' => 'TL4KEPT', 'account' => 'kp-'.$q->id,
            'amount_cents' => 5000, 'short_code' => '4123456', 'paid_at' => $q->created_at->copy()->addSeconds(30), 'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', null], [$q->refresh()->status, $q->failure]);
        $this->travel(2)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', 'TL4KEPT', null], [$q->refresh()->status, $q->mpesa_receipt, $q->failure]);
        $this->assertSame(1, PlatformAlert::where('event', 'boda.payment.unconfirmed')->count());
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

    #[Test]
    public function the_sweep_takes_an_owing_rider_offline_at_midnight_and_tells_them_once(): void
    {
        Notification::fake();
        $this->at('2026-12-05 21:00');
        $rider = $this->makeRider();
        $onTrip = $this->makeRider();
        $this->owe($rider, 100);
        $this->owe($onTrip, 40);
        $this->onlineNearPickup($rider, 0.3);
        $this->onlineNearPickup($onTrip, 0.5);
        $this->assertSame(0, $this->boda()->sweep()['commission_unpaid']); // today's fee never blocks

        // Past midnight on a ride: the ride finishes first.
        $this->rideAcceptedBy($onTrip, status: 'in_progress');
        $this->at('2026-12-06 00:01');
        $this->onlineNearPickup($rider, 0.3); // still pinging
        $this->onlineNearPickup($onTrip, 0.5);
        $this->assertSame(1, $this->boda()->sweep()['commission_unpaid']);
        $this->assertSame(0, $this->boda()->sweep()['commission_unpaid']);
        $this->assertFalse(BodaRiderPresence::findOrFail($rider->id)->online);
        $this->assertTrue(BodaRiderPresence::findOrFail($onTrip->id)->online);

        Notification::assertSentToTimes($rider->user, PlatformNotification::class, 1);
        Notification::assertSentTo($rider->user, PlatformNotification::class, fn (PlatformNotification $n): bool => $n->push?->type === 'rider_offline'
            && $n->push->data === ['reason' => 'commission_unpaid'] && $n->messageKey === 'notifications.boda.offline.commission_unpaid'
            && $n->message === 'Pay your unpaid fee of KSh 100 to go online again.');
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('rider.offline_reason', 'commission_unpaid')
            ->assertJsonPath('owed.amount', fn ($v): bool => (float) $v === 100.0);
        $this->assertStringContainsString('KSh 5', __('notifications.boda.offline.commission_unpaid', ['amount' => '5'], 'sw'));
    }

    #[Test]
    public function an_offer_made_before_midnight_cannot_be_accepted_while_that_day_is_owed(): void
    {
        $this->at('2026-12-05 23:59:30');
        $rider = $this->makeRider();
        $this->owe($rider, 60);
        $this->onlineNearPickup($rider, 0.3);
        $offer = $this->pendingOffer($this->requestRide($this->makePassenger()));

        $this->at('2026-12-06 00:00:05');
        $r = $this->boda()->accept($rider, $offer);
        $this->assertFalse($r->ok);
        $this->assertSame(403, $r->status);
        $this->assertSame('commission_unpaid', $r->reason());
        $this->assertSame('2026-12-05', $r->body['date']);
        $this->assertSame(OfferStatus::Pending, $offer->refresh()->status);
    }

    #[Test]
    public function any_credit_that_clears_the_earlier_days_restarts_the_wait(): void
    {
        $this->at('2026-12-05 21:00');
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->goOnline($rider)->assertOk();
        $before = BodaRiderPresence::findOrFail($rider->id)->online_since;

        // A part payment leaves a day owed: the wait stands.
        $this->at('2026-12-06 00:00:30');
        app(RiderLedger::class)->recordAdjustment($rider->id, 40.0, 'cash to the office');
        app(RiderLedger::class)->settle($rider->id);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online_since->equalTo($before));

        $this->at('2026-12-06 00:00:45');
        app(RiderLedger::class)->recordAdjustment($rider->id, 60.0, 'the rest');
        app(RiderLedger::class)->settle($rider->id);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online_since->equalTo(now()));
    }

    #[Test]
    public function a_brand_that_cannot_collect_never_blocks(): void
    {
        config(['boda.commission_payments.brands.testing' => ['short_code' => '4123456']]);
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        $this->at('2026-12-05 10:00');
        $rider = $this->makeRider();
        $this->owe($rider, 100);

        $this->at('2026-12-06 09:00');
        $this->goOnline($rider)->assertOk();
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonMissingPath('commission');
        $this->assertSame(0, $this->boda()->sweep()['commission_unpaid']);

        // A short Paybill secret is not enough either; a full one is.
        config(['boda.commission_payments.brands.testing' => ['paybill_short_code' => '600000', 'c2b_secret' => 'short', 'consumer_key' => 'ck', 'consumer_secret' => 'cs']]);
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        $this->paybillOn();
        $this->assertTrue(CommissionPayments::gateOn('testing'));
        // Without the app's keys Pull can't run, so the Paybill has no backstop: off.
        config(['boda.commission_payments.brands.testing.consumer_secret' => '']);
        $this->assertFalse(CommissionPayments::gateOn('testing'));
    }

    private const C2B_SECRET = 'c2bSecretForTestsOnly_0123456789abcdefXYZ';

    private function paybillOn(): void
    {
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600000', 'boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET]);
        app(CommissionPayments::class)->recordRegistration('testing', '600000');
        CommissionPayments::recordPullRegistration('testing', '600000');
    }

    /** @param  array<string, mixed>  $over */
    private function c2b(array $over = [], string $secret = self::C2B_SECRET): TestResponse
    {
        return $this->postJson('/api/boda/commission/c2b/'.$secret.'/confirmation', $over + [
            'TransactionType' => 'Pay Bill', 'TransID' => 'TL7PAYBILL1', 'TransTime' => '20261206101500', 'TransAmount' => '150.00',
            'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR1', 'MSISDN' => '254712345678', 'FirstName' => 'Jane',
        ])->assertOk()->assertJsonPath('ResultCode', 0);
    }

    #[Test]
    public function paybill_settles_by_account_once_and_me_shows_the_details(): void
    {
        Event::fake([BodaCommissionPaymentChanged::class]);
        $this->at('2026-12-05 10:00');
        $rider = $this->makeRider();
        $this->owe($rider, 120);
        $this->at('2026-12-06 10:20');

        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertJsonPath('commission.paybill', null);
        $this->paybillOn();
        $this->getJson(self::API.'/me')->assertJsonPath('commission.paybill.business_number', '600000')
            ->assertJsonPath('commission.paybill.account', 'BR'.$rider->id);

        $this->c2b(['BillRefNumber' => ' br-'.$rider->id]);
        $p = BodaCommissionPayment::where('mpesa_receipt', 'TL7PAYBILL1')->firstOrFail();
        $this->assertSame(['paybill', 'completed', 15000, $rider->id], [$p->via, $p->status, $p->amount_cents, $p->rider_id]);
        $this->assertSame('2026-12-06T07:15:00+00:00', $p->paid_at->utc()->toIso8601String());
        $this->getJson(self::API.'/me')->assertJsonPath('owed', null)->assertJsonPath('commission.credit', fn ($v): bool => (float) $v === 30.0);
        $this->getJson(self::API.'/days?from=2026-12-05&to=2026-12-05')->assertJsonPath('days.0.payments.0.mpesa_receipt', 'TL7PAYBILL1');
        Event::assertDispatched(BodaCommissionPaymentChanged::class, fn ($e): bool => $e->payment['via'] === 'paybill' && $e->payment['status'] === 'completed');

        // Safaricom repeats itself: still one payment.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id]);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function paybill_refuses_a_wrong_secret_or_shortcode_and_keeps_an_unknown_account_for_support(): void
    {
        $this->paybillOn();
        config(['services.safaricom.source_ips' => ['127.0.0.1']]);
        $rider = $this->makeRider();
        $this->owe($rider, 50);

        $this->c2b(['BillRefNumber' => 'BR'.$rider->id], secret: str_repeat('x', 40));
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'BusinessShortCode' => '174379', 'TransID' => 'TL7OTHER']);
        $this->assertSame(0, BodaCommissionPayment::count());

        $this->c2b(['BillRefNumber' => 'KDA 123X', 'TransID' => 'tl7typo', 'TransAmount' => '50']);
        $this->c2b(['BillRefNumber' => 'BR999999', 'TransID' => 'TL7NOBODY']);
        $this->assertSame(0, BodaCommissionPayment::count());
        // Every confirmation is kept; these four could credit nobody.
        $this->assertSame(['TL7NOBODY', 'TL7OTHER', 'TL7PAYBILL1', 'TL7TYPO'], DB::table('boda_paybill_confirmations')->whereNotNull('reason')->orderBy('trans_id')->pluck('trans_id')->all());
        $this->assertSame('wrong_shortcode', DB::table('boda_paybill_confirmations')->where('trans_id', 'TL7OTHER')->value('reason'));
        // From Safaricom on a URL nobody owns (old secret): kept, brand unknown, never credited.
        $this->assertSame(['', 'unknown_url'], array_values((array) DB::table('boda_paybill_confirmations')->where('trans_id', 'TL7PAYBILL1')->first(['brand', 'reason'])));
        $this->assertSame(['testing', 'no_rider'], array_values((array) DB::table('boda_paybill_confirmations')->where('trans_id', 'TL7NOBODY')->first(['brand', 'reason'])));

        $this->artisan('boda:match-paybill', ['trans_id' => 'tl7typo', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame(['completed', 5000], [($p = BodaCommissionPayment::firstOrFail())->status, $p->amount_cents]);
        $this->assertSame(['total' => 0.0, 'oldest_date' => null], app(RiderLedger::class)->owed($rider->id));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL7TYPO', 'rider' => $rider->id])->assertFailed();

        // The one on the unknown URL was paid to this brand's shortcode: support can attach it, statement checked.
        $this->owe($rider, 150);
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL7PAYBILL1', 'rider' => $rider->id])
            ->expectsOutputToContain('Find it on the M-Pesa statement at KES 150 (as kept; another amount there: do not match)')->assertFailed();
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL7PAYBILL1', 'rider' => $rider->id, '--statement-checked' => true])->assertSuccessful();
        $this->assertSame('testing', BodaCommissionPayment::where('mpesa_receipt', 'TL7PAYBILL1')->value('brand'));
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    /** C2B registered on the prompt's own shortcode, as Safaricom sends both for a prompt. */
    private function c2bOnPromptShortcode(): void
    {
        config(['boda.commission_payments.brands.testing.paybill_short_code' => null, 'boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET]);
    }

    /** Nairobi YmdHis, as Safaricom sends TransTime. */
    private function transTime(\DateTimeInterface $at): string
    {
        return Carbon::instance($at)->setTimezone('Africa/Nairobi')->format('YmdHis');
    }

    /** The prompt's own C2B confirmation (account KP<id>, paid while on the phone). */
    private function promptC2b(BodaCommissionPayment $p, string $transId, array $over = [], string $secret = self::C2B_SECRET): void
    {
        $this->c2b($over + ['BillRefNumber' => 'KP'.$p->id, 'TransID' => $transId, 'TransAmount' => number_format($p->amount_cents / 100, 2, '.', ''),
            'BusinessShortCode' => '4123456', 'TransTime' => $this->transTime($p->created_at->copy()->addSeconds(40))], $secret);
    }

    /** @return list<list<string>> */
    private static function orders(array $events): array
    {
        if (count($events) <= 1) {
            return [$events];
        }
        $out = [];
        foreach ($events as $i => $e) {
            $rest = $events;
            unset($rest[$i]);
            foreach (self::orders(array_values($rest)) as $tail) {
                $out[] = [$e, ...$tail];
            }
        }

        return $out;
    }

    #[Test]
    public function one_prompt_transaction_credits_once_in_every_order_of_callback_c2b_recovery_support_and_retries(): void
    {
        $this->c2bOnPromptShortcode();
        $unknownUrl = str_repeat('u', 40);
        $runs = [];
        foreach ([['callback', 'c2b', 'recover'], ['callback', 'unknown_then_match', 'recover']] as $set) {
            foreach (self::orders($set) as $order) {
                $runs[] = [...$order, 'c2b_retry', 'recover'];
            }
        }
        $n = 0;
        foreach ($runs as $order) {
            $n++;
            $rider = $this->makeRider();
            $this->owe($rider, 100);
            $this->travel(1)->days();
            $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
            $x = 'TL9X'.$n;
            foreach ($order as $event) {
                match ($event) {
                    'callback' => $this->daraja($p->refresh(), '0', $x),
                    'c2b', 'c2b_retry' => $this->promptC2b($p, $x),
                    'unknown_then_match' => (function () use ($p, $x, $unknownUrl, $rider): void {
                        $this->promptC2b($p, $x, secret: $unknownUrl);
                        $this->artisan('boda:match-paybill', ['trans_id' => $x, 'rider' => $rider->id]);
                    })(),
                    'recover' => (function (): void {
                        $this->travel(3)->minutes();
                        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
                    })(),
                };
            }
            $label = implode(' > ', $order);
            $this->assertSame(1, BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'commission_payment')->count(), $label);
            $this->assertSame(['completed', $x], [$p->refresh()->status, $p->mpesa_receipt], $label);
            $this->assertSame(1, BodaCommissionPayment::where('rider_id', $rider->id)->count(), $label);
            $this->assertSame([$p->id], DB::table('boda_paybill_confirmations')->where('trans_id', $x)->pluck('payment_id')->map(fn ($v): int => (int) $v)->all(), $label);
            $this->assertSame(0.0, app(RiderLedger::class)->owed($rider->id)['total'] - 40.0, $label);
        }
        $this->assertSame(12, $n);
    }

    #[Test]
    public function a_prompt_confirmed_by_c2b_whose_settling_failed_is_finished_by_the_sweep_without_asking_daraja(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->travel(1)->days();
        $this->pushThrows = true; // the send timed out: no checkout to ask about
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));
        $this->assertNull($p->rail_reference);
        // As if settle() threw after the link: receipt and link kept, no credit.
        DB::table('boda_commission_payments')->where('id', $p->id)->update(['mpesa_receipt' => 'TL9STUCK']);
        DB::table('boda_paybill_confirmations')->insert(['brand' => 'testing', 'trans_id' => 'TL9STUCK', 'account' => 'KP'.$p->id, 'amount_cents' => 6000,
            'short_code' => '4123456', 'paid_at' => now(), 'payload' => '{}', 'payment_id' => $p->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->travel(20)->minutes();
        $queries = $this->queries;
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', 'TL9STUCK'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame($queries, $this->queries);
        // A retry from Safaricom changes nothing.
        $this->promptC2b($p, 'TL9STUCK');
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_kp_account_that_is_not_the_prompts_own_transaction_never_lands_on_the_prompt(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->travel(1)->days();
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));

        // Wrong amount; no such prompt; reused hours later; no TransTime at all.
        $this->promptC2b($p, 'TL9AMT', ['TransAmount' => '61']);
        $this->promptC2b($p, 'TL9NONE', ['BillRefNumber' => 'KP999999']);
        $this->promptC2b($p, 'TL9LATER', ['TransTime' => $this->transTime($p->created_at->copy()->addHours(3))]);
        $this->promptC2b($p, 'TL9NOTIME', ['TransTime' => '']);
        $this->assertNull($p->refresh()->mpesa_receipt);
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        $this->assertSame(['prompt_mismatch'], DB::table('boda_paybill_confirmations')->distinct()->pluck('reason')->all());
        $this->assertSame(0, DB::table('boda_paybill_confirmations')->whereNotNull('payment_id')->count());

        // The prompt is then paid and recovered, receipt-less: its own transaction is still the only thing on it.
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', null], [$p->refresh()->status, $p->mpesa_receipt]);

        // Support: one that could be the prompt's own (same amount and code, whatever its time) is never
        // booked apart while the prompt's own receipt is unknown: it becomes that receipt, no second credit.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9LATER', 'rider' => $rider->id, '--as-new' => true])->assertFailed();
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9LATER', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame(['completed', 'TL9LATER'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        // Now the prompt holds another receipt: the next is a second payment, and --as-new books it.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9NOTIME', 'rider' => $rider->id])->assertFailed();
        $this->assertSame([null, 'second_payment'], $this->kept('TL9NOTIME'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9NOTIME', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        // Provably not the prompt's own (another amount): booked as the rider's own.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9AMT', 'rider' => $rider->id])->assertSuccessful();
        $this->assertEqualsCanonicalizing(['TL9NOTIME', 'TL9AMT'], BodaCommissionPayment::whereKeyNot($p->id)->where('via', 'paybill')->pluck('mpesa_receipt')->all());
        $this->assertSame(3, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        $this->assertSame(1, BodaCommissionPayment::where('mpesa_receipt', 'TL9LATER')->count());

        // A second transaction inside the window after the prompt holds its own receipt: kept, not merged.
        $r = BodaCommissionPayment::findOrFail($this->pay($rider, 20)->assertStatus(202)->json('payment.id'));
        $this->daraja($r, '0', 'TL9OWN');
        $this->promptC2b($r, 'TL9SECOND');
        $this->assertSame('TL9OWN', $r->refresh()->mpesa_receipt);
        $this->assertSame('second_payment', DB::table('boda_paybill_confirmations')->where('trans_id', 'TL9SECOND')->value('reason'));
    }

    #[Test]
    public function a_callback_whose_receipt_another_payment_holds_closes_its_own_for_good(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->travel(1)->days();
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL8SHARED', 'TransAmount' => '60', 'BusinessShortCode' => '4123456']);
        $a = BodaCommissionPayment::findOrFail($this->pay($rider, 40)->assertStatus(202)->json('payment.id'));

        $this->daraja($a, '0', 'TL8SHARED');
        $this->assertSame(['failed', null], [$a->refresh()->status, $a->mpesa_receipt]);
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/commission/payments/'.$a->id)->assertJsonPath('payment.failure', 'other');
        $this->travel(10)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertFalse(app(CommissionPayments::class)->settle($a, null, null, 'stk_recovery'));
        $this->assertSame('failed', $a->refresh()->status);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // The rider also pays KP<a> by hand: kept; a plain match never makes it a new payment, --as-new does.
        $this->promptC2b($a, 'TL8HAND', ['TransTime' => $this->transTime($a->created_at->copy()->addMinutes(1))]);
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TL8HAND'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL8HAND', 'rider' => $rider->id])
            ->expectsOutputToContain('unmatched: kept as prompt_mismatch. A second payment by this rider on the statement (its prompt paid by another TransID): --as-new.')->assertFailed();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL8HAND', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        $this->assertSame(['completed', 'paybill'], [BodaCommissionPayment::where('mpesa_receipt', 'TL8HAND')->value('status'), BodaCommissionPayment::where('mpesa_receipt', 'TL8HAND')->value('via')]);
        $this->assertSame(['failed', null], [$a->refresh()->status, $a->mpesa_receipt]);
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL8HAND', 'rider' => $rider->id, '--as-new' => true])->expectsOutputToContain('already_matched');
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_secret_the_route_cannot_carry_leaves_paybill_off_and_secrets_never_reach_the_logs(): void
    {
        foreach (['short' => false, str_repeat('a', 31) => false, 'Ab+/cdEFghIJklMNopQRstUVwxYZ0123456789==' => false, str_repeat('a', 129) => false, str_repeat('a', 32) => true, str_repeat('Z', 128) => true] as $secret => $on) {
            config(['boda.commission_payments.brands.testing' => ['paybill_short_code' => '600000', 'c2b_secret' => (string) $secret, 'consumer_key' => 'ck', 'consumer_secret' => 'cs']]);
            app(CommissionPayments::class)->recordRegistration('testing', '600000');
            CommissionPayments::recordPullRegistration('testing', '600000');
            $this->assertSame($on, CommissionPayments::gateOn('testing'), (string) $secret);
            $this->assertSame($on, app(CommissionPayments::class)->c2bConfirmationUrl('testing') !== null);
        }

        $this->assertSame('/api/boda/commission/c2b/***/confirmation', SecretPath::redact('/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation'));
        $this->assertSame('api/wallet/c2b/***/confirmation', SecretPath::redact('api/wallet/c2b/'.self::C2B_SECRET.'/confirmation'));
        $this->assertSame('/api/boda/rides/12', SecretPath::redact('/api/boda/rides/12'));
    }

    #[Test]
    public function a_paybill_payment_whose_settling_failed_is_settled_by_the_sweep_and_never_expired(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        $p = BodaCommissionPayment::create(['brand' => 'testing', 'rider_id' => $rider->id, 'amount_cents' => 5000, 'via' => 'paybill',
            'status' => 'pending', 'mpesa_receipt' => 'TL7STUCK', 'paid_at' => now()]);
        DB::table('boda_paybill_confirmations')->insert(['brand' => 'testing', 'trans_id' => 'TL7STUCK', 'account' => 'BR'.$rider->id, 'amount_cents' => 5000,
            'short_code' => '600000', 'paid_at' => now(), 'payload' => '{}', 'payment_id' => $p->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->travel(20)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', 'TL7STUCK'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame(0, $this->queries, 'no Daraja query for Paybill');
    }

    private function alerted(string $transId): bool
    {
        return PlatformAlert::where('event', 'boda.paybill.kept')->where('dedupe_key', 'boda.paybill.kept:'.$transId)->exists();
    }

    /** @return list<mixed> */
    private function kept(string $transId, array $columns = ['payment_id', 'reason']): array
    {
        return array_values((array) DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->first($columns));
    }

    #[Test]
    public function a_kp_account_paid_to_the_separate_paybill_is_a_hand_payment_never_the_prompts_own(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->travel(1)->days();
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->assertStatus(202)->json('payment.id'));

        // KP<id> copied from the prompt onto the Paybill, same amount, while the prompt was on the phone.
        $this->promptC2b($p, 'TL5HAND', ['BusinessShortCode' => '600000']);
        $this->assertNull($p->refresh()->mpesa_receipt);
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TL5HAND'));
        $this->assertTrue($this->alerted('TL5HAND'));

        // The prompt's own transaction still settles it; support books the hand payment as the rider's own.
        $this->daraja($p, '0', 'TL5OWN');
        $this->assertSame(['completed', 'TL5OWN'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL5HAND', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame(['paybill', 10000], [($q = BodaCommissionPayment::where('mpesa_receipt', 'TL5HAND')->sole())->via, $q->amount_cents]);
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_kp_payment_after_a_receipt_less_recovery_becomes_its_receipt_and_the_other_transaction_is_a_second_payment(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->travel(1)->days();
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', null], [$p->refresh()->status, $p->mpesa_receipt]);

        // The app showed it timed out, so the rider pays KP<id> again by hand, inside the prompt's window.
        // Settled on stkQuery alone, the prompt takes it as its receipt: no second credit, nothing to alert.
        $this->promptC2b($p, 'TL6AGAIN', ['TransTime' => $this->transTime($p->created_at->copy()->addMinutes(4))]);
        $this->assertSame('TL6AGAIN', $p->refresh()->mpesa_receipt);
        $this->assertSame([$p->id, null], $this->kept('TL6AGAIN'));
        $this->assertFalse($this->alerted('TL6AGAIN'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL6AGAIN', 'rider' => $rider->id, '--as-new' => true])->assertFailed();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // The prompt's own callback then names another transaction: that one is the second payment, kept, and --as-new books it.
        $this->daraja($p, '0', 'TL6OWN');
        $this->assertSame('TL6AGAIN', $p->refresh()->mpesa_receipt);
        $this->assertSame([null, 'second_payment'], $this->kept('TL6OWN'));
        $this->assertTrue($this->alerted('TL6OWN'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL6OWN', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        $this->assertSame(['paybill', 6000], [($q = BodaCommissionPayment::where('mpesa_receipt', 'TL6OWN')->sole())->via, $q->amount_cents]);
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // A prompt's own C2B after a receipt-less recovery: its receipt, and its callback agrees.
        $r = BodaCommissionPayment::findOrFail($this->pay($rider, 40)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->promptC2b($r, 'TL6ROWN');
        $this->assertSame([$r->id, null], $this->kept('TL6ROWN'));
        $this->daraja($r, '0', 'TL6ROWN');
        $this->assertSame(['completed', 'TL6ROWN'], [$r->refresh()->status, $r->mpesa_receipt]);
        $this->assertFalse($this->alerted('TL6ROWN'));
        $this->assertSame(3, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_callback_naming_another_transaction_than_the_row_holds_is_kept_as_a_second_payment(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->travel(1)->days();
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));

        // A hand payment typed KP<id> looks like the prompt's own C2B and settles it first.
        $this->promptC2b($p, 'TL7HAND');
        $this->assertSame(['completed', 'TL7HAND'], [$p->refresh()->status, $p->mpesa_receipt]);
        // The prompt's own transaction is reported afterwards: kept at the prompt's amount, alerted, never lost.
        $this->daraja($p, '0', 'TL7OWN');
        $this->daraja($p, '0', 'TL7OWN');
        $this->assertSame(['testing', 'second_payment', 'KP'.$p->id, 6000, '4123456', null],
            $this->kept('TL7OWN', ['brand', 'reason', 'account', 'amount_cents', 'short_code', 'payment_id']));
        $this->assertSame(1, DB::table('boda_paybill_confirmations')->where('trans_id', 'TL7OWN')->count());
        $this->assertTrue($this->alerted('TL7OWN'));
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL7OWN', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // Unsettled and unverifiable (Daraja down): the other receipt is still kept now, not left to recovery.
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 40)->assertStatus(202)->json('payment.id'));
        DB::table('boda_commission_payments')->where('id', $q->id)->update(['mpesa_receipt' => 'TL7HELD']);
        $this->queryCode = null;
        $this->daraja($q, '0', 'TL7QOWN');
        $this->assertSame([null, 'second_payment'], $this->kept('TL7QOWN'));
        $this->queryCode = '0';
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', 'TL7HELD'], [$q->refresh()->status, $q->mpesa_receipt]);

        // settle() handed a receipt other than the one held: the held one wins, the other is kept.
        $s = BodaCommissionPayment::findOrFail($this->pay($rider, 30)->assertStatus(202)->json('payment.id'));
        DB::table('boda_commission_payments')->where('id', $s->id)->update(['mpesa_receipt' => 'TL7SHELD']);
        $this->assertTrue(app(CommissionPayments::class)->settle($s->refresh(), 'TL7SOTHER', now(), 'stk_callback'));
        $this->assertSame('TL7SHELD', $s->refresh()->mpesa_receipt);
        $this->assertSame([null, 'second_payment'], $this->kept('TL7SOTHER'));
        $this->assertTrue($this->alerted('TL7SOTHER'));
    }

    #[Test]
    public function a_confirmation_stranded_between_keeping_and_routing_is_visible_routed_by_recovery_and_alerted(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 150);
        $fail = true;
        BodaCommissionPayment::creating(function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('connection lost');
            }
        });

        // Routing dies after the confirmation was kept; Safaricom still got its 200.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL8LOST']);
        $this->assertSame([null, CommissionPayments::UNROUTED], $this->kept('TL8LOST'));
        $this->assertFalse($this->alerted('TL8LOST'));
        $this->assertSame(0, BodaCommissionPayment::count());

        // Still failing past the alert threshold: retried every run, and support is told.
        $this->travel(6)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame([null, CommissionPayments::UNROUTED], $this->kept('TL8LOST'));
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.unrouted')->exists());

        // Routing works again: the sweep credits it, once.
        $fail = false;
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $p = BodaCommissionPayment::where('mpesa_receipt', 'TL8LOST')->sole();
        $this->assertSame(['paybill', 'completed', $rider->id], [$p->via, $p->status, $p->rider_id]);
        $this->assertSame([$p->id, null], $this->kept('TL8LOST'));
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_replayed_confirmation_left_unrouted_is_not_marked_done(): void
    {
        $this->paybillOn();
        config(['services.safaricom.source_ips' => ['196.201.214.200']]);
        $rider = $this->makeRider();
        $this->owe($rider, 150);
        $fail = true;
        BodaCommissionPayment::creating(function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('connection lost');
            }
        });
        $this->withServerVariables(['REMOTE_ADDR' => '196.201.215.9'])->postJson('/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation', [
            'TransactionType' => 'Pay Bill', 'TransID' => 'TL8REPLAY', 'TransTime' => '20261206101500', 'TransAmount' => '150.00',
            'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR'.$rider->id, 'MSISDN' => '254712345678',
        ])->assertForbidden();

        $this->artisan('payments:replay-refused', ['--ip' => '196.201.215.9'])->assertFailed();
        $this->assertSame([null, CommissionPayments::UNROUTED], $this->kept('TL8REPLAY'));
        $fail = false;
        $this->artisan('payments:replay-refused', ['--ip' => '196.201.215.9'])->assertSuccessful();
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TL8REPLAY')->sole()->status);
    }

    #[Test]
    public function a_payment_to_an_earlier_shortcode_of_the_brand_credits_when_listed_or_matched_with_an_override(): void
    {
        $this->paybillOn();
        config(['boda.commission_payments.brands.testing.previous_paybill_short_codes' => ' 0500100 , 500200']);
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->assertSame(['600000', '4123456', '500100', '500200'], app(CommissionPayments::class)->paybillShortCodes('testing'));

        // A rider who saved the old Paybill: credited as usual.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL9OLD', 'BusinessShortCode' => '500100', 'TransAmount' => '50']);
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TL9OLD')->sole()->status);

        // An unlisted shortcode on the brand's own URL: kept, alerted, and only the override matches it.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL9UNLISTED', 'BusinessShortCode' => '174379', 'TransAmount' => '60']);
        $this->assertSame([null, 'wrong_shortcode'], $this->kept('TL9UNLISTED'));
        $this->assertTrue($this->alerted('TL9UNLISTED'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9UNLISTED', 'rider' => $rider->id])->assertFailed();
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9UNLISTED', 'rider' => $rider->id, '--any-shortcode' => true])->expectsOutputToContain('statement_unchecked')->assertFailed();
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9UNLISTED', 'rider' => $rider->id, '--any-shortcode' => true, '--statement-checked' => true])->assertSuccessful();
        $this->assertSame(['paybill', 'completed', 6000], [($q = BodaCommissionPayment::where('mpesa_receipt', 'TL9UNLISTED')->sole())->via, $q->status, $q->amount_cents]);
        $this->assertSame((int) $q->id, (int) $this->kept('TL9UNLISTED')[0]);

        // No brand proof (an unknown URL): the override does not apply.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL9NOBRAND', 'BusinessShortCode' => '174379'], secret: str_repeat('u', 40));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TL9NOBRAND', 'rider' => $rider->id, '--any-shortcode' => true, '--statement-checked' => true])->assertFailed();
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function callback_urls_are_built_on_the_configured_root_never_the_requests_host(): void
    {
        config(['boda.commission_payments.callback_root' => 'https://cb.example.test/']);
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        // A forged host: the app's brand comes from X-App-Key, so the request still goes through.
        $this->withHeaders(['X-App-Key' => 'testing-app-key', 'Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example']);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));

        $this->assertSame(['https://cb.example.test/api/boda/commission/payments/'.$p->callback_nonce.'/callback'], $this->callbackUrls);
        $this->paybillOn();
        $this->assertSame('https://cb.example.test/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation', app(CommissionPayments::class)->c2bConfirmationUrl('testing'));
    }

    #[Test]
    public function a_callback_body_without_the_payments_own_checkout_closes_writes_and_keeps_nothing(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->travel(1)->days();
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));

        // The nonce alone (e.g. read from a log): no checkout, so no forged failure or receipt.
        $this->daraja($p, '1032', checkout: '');
        $this->daraja($p, '0', 'TL4FORGED', checkout: '');
        $this->assertSame(['pending', null, null], [$p->refresh()->status, $p->failure, $p->mpesa_receipt]);

        // A send with no checkout, settled by its own C2B: a body naming any checkout keeps no "second payment".
        $this->pushThrows = true;
        $this->travel(3)->minutes();
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->json('payment.id'));
        $this->promptC2b($q, 'TL4OWN');
        $this->assertSame('completed', $q->refresh()->status);
        $this->daraja($q, '0', 'TL4SPOOF', checkout: 'ws_CO_spoof');
        $this->assertSame(0, DB::table('boda_paybill_confirmations')->where('trans_id', 'TL4SPOOF')->count());
        $this->assertSame(0, PlatformAlert::where('event', 'boda.paybill.kept')->count());
    }

    #[Test]
    public function stk_callback_nonces_are_masked_before_a_path_is_logged(): void
    {
        $nonce = str_repeat('ab', 32);
        $this->assertSame('/api/boda/commission/payments/***/callback', SecretPath::redact('/api/boda/commission/payments/'.$nonce.'/callback'));
        $this->assertSame('api/boda/commission/payments/***/callback', SecretPath::redact('api/boda/commission/payments/'.$nonce.'/callback'));
        $this->assertSame('/api/wallet/top-ups/***/callback', SecretPath::redact('/api/wallet/top-ups/'.$nonce.'/callback'));
        $this->assertSame('api/wallet/top-ups/***/callback', SecretPath::redact('api/wallet/top-ups/'.$nonce.'/callback'));
        $this->assertSame('/api/v1/auth/boda/rider/commission/payments/41', SecretPath::redact('/api/v1/auth/boda/rider/commission/payments/41'));
        $this->assertSame('/api/komiut/stk/push/response/***', SecretPath::redact('/api/komiut/stk/push/response/'.$nonce));
        $this->assertSame('api/testing/stk/push/response/***?x=1', SecretPath::redact('api/testing/stk/push/response/'.$nonce.'?x=1'));
    }

    #[Test]
    public function a_receipt_daraja_never_confirmed_is_marked_alerted_and_still_asked_past_the_lookback(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->json('payment.id'));
        $this->queryCode = null; // keys revoked: no answer
        $this->daraja($p, '0', 'TL4HELD');
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();

        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', 'unverified_receipt', 'TL4HELD'], [$p->refresh()->status, $p->failure, $p->mpesa_receipt]);
        $this->assertTrue(PlatformAlert::where('event', 'boda.payment.unverified_receipt')->where('dedupe_key', 'boda.payment.unverified_receipt:'.$p->id)->exists());
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/commission/payments/'.$p->id)->assertJsonPath('payment.status', 'timed_out')->assertJsonPath('payment.failure', null);

        // Keys fixed days later: recovery still asks, and settles it.
        $this->queryCode = '0';
        $this->travel(2)->days();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', null, 'TL4HELD'], [$p->refresh()->status, $p->failure, $p->mpesa_receipt]);
        $this->assertSame(1, PlatformAlert::where('event', 'boda.payment.unverified_receipt')->count());
    }

    #[Test]
    public function support_settles_one_prompt_by_asking_daraja_again(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));
        $this->queryCode = '4999';
        $this->artisan('boda:settle-payment', ['id' => $p->id])->assertFailed();
        $this->assertNull($p->refresh()->ledger_id);

        $this->queryCode = '0';
        $this->artisan('boda:settle-payment', ['id' => $p->id])->assertSuccessful();
        $this->assertSame('completed', $p->refresh()->status);
        $this->assertSame('stk_support', BodaRiderLedgerEntry::where('kind', 'commission_payment')->sole()->note);
        $this->artisan('boda:settle-payment', ['id' => $p->id])->assertSuccessful();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // No checkout to ask about: support is pointed at the statement.
        $this->pushThrows = true;
        $this->travel(3)->minutes();
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 40)->json('payment.id'));
        $this->artisan('boda:settle-payment', ['id' => $q->id])->assertFailed()->expectsOutputToContain('no_checkout');
        $this->artisan('boda:settle-payment', ['id' => 999999])->assertFailed();
    }

    #[Test]
    public function a_prompt_never_asked_about_is_asked_before_anything_closes_after_a_scheduler_outage(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));

        // The scheduler was down for three days; the callback was lost.
        $this->travel(3)->days();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('completed', $p->refresh()->status);
        $this->assertSame(0, PlatformAlert::where('event', 'boda.payment.unanswered')->count());
    }

    #[Test]
    public function a_prompt_daraja_never_answers_is_kept_open_and_alerted_past_the_lookback_and_closes_only_on_an_answer(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));
        $this->queryCode = null;
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame([1, null], [$p->refresh()->checks, $p->answered_at]);

        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', 'unanswered'], [$p->refresh()->status, $p->failure]);
        $this->assertTrue(PlatformAlert::where('event', 'boda.payment.unanswered')->where('dedupe_key', 'boda.payment.unanswered:testing')->exists());
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/commission/payments/'.$p->id)->assertJsonPath('payment.status', 'timed_out')->assertJsonPath('payment.failure', null);

        // Recovery no longer asks it: it stays open. Support's ask on "still processing" is no answer either.
        $this->queryCode = '1';
        $this->travel(1)->days();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', 'unanswered', null], [$p->refresh()->status, $p->failure, $p->answered_at]);
        $this->queryCode = '4999';
        $this->artisan('boda:settle-payment', ['id' => $p->id])->assertFailed();
        $this->assertSame(['timed_out', 'unanswered', null], [$p->refresh()->status, $p->failure, $p->answered_at]);

        // Daraja answers at last, not paid: now it closes.
        $this->queryCode = '1';
        $this->artisan('boda:settle-payment', ['id' => $p->id])->assertFailed();
        $this->assertSame(['failed', 'not_enough_money'], [$p->refresh()->status, $p->failure]);
        $this->assertNotNull($p->answered_at);
    }

    #[Test]
    public function a_prompt_is_verified_on_the_shortcode_it_was_sent_on_and_one_without_credentials_alerts(): void
    {
        $this->queryCredentials = ['4123456' => 'pk'];
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->json('payment.id'));
        $this->assertSame('4123456', $p->short_code);

        // The brand moves to a new shortcode while the prompt is out; the old one is listed with its passkey.
        config(['boda.commission_payments.brands.testing.short_code' => '5999999', 'boda.commission_payments.brands.testing.pass_key' => 'pk2',
            'boda.commission_payments.brands.testing.previous_short_codes' => '04123456:pk']);
        $this->daraja($p, '0', 'TL4OLDCODE');
        $this->assertSame(['completed', 'TL4OLDCODE'], [$p->refresh()->status, $p->mpesa_receipt]);

        // A prompt on a shortcode nobody kept credentials for: support hears, and it settles once they are back.
        $this->queryCredentials = ['5999999' => 'pk2'];
        $this->travel(3)->minutes();
        CommissionPayments::recordPullRegistration('testing', '5999999');
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 40)->json('payment.id'));
        config(['boda.commission_payments.brands.testing.short_code' => '7000000', 'boda.commission_payments.brands.testing.pass_key' => 'pk3',
            'boda.commission_payments.brands.testing.previous_short_codes' => ['4123456' => 'pk']]);
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('timed_out', $q->refresh()->status);
        $this->assertTrue(PlatformAlert::where('event', 'boda.payment.no_credentials')->where('dedupe_key', 'boda.payment.no_credentials:testing:5999999')->exists());
        $this->assertStringNotContainsString('pk2', json_encode(PlatformAlert::where('event', 'boda.payment.no_credentials')->sole()->toArray()));

        config(['boda.commission_payments.brands.testing.previous_short_codes' => '4123456:pk,5999999:pk2']);
        $this->travel(2)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('completed', $q->refresh()->status);
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        // A prompt's own C2B on an earlier prompt shortcode is still this brand's.
        $this->assertEqualsCanonicalizing(['7000000', '4123456', '5999999'], app(CommissionPayments::class)->paybillShortCodes('testing'));
    }

    #[Test]
    public function paybill_is_offered_and_gates_only_once_safaricom_accepted_its_confirmation_url(): void
    {
        // Paybill only, no prompt setup: nothing gates until the URL is registered.
        config(['boda.commission_payments.brands.testing' => ['paybill_short_code' => '600000', 'c2b_secret' => self::C2B_SECRET, 'consumer_key' => 'ck', 'consumer_secret' => 'cs']]);
        $this->at('2026-12-05 10:00');
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->at('2026-12-06 09:00');
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        $this->goOnline($rider)->assertOk();
        $this->getJson(self::API.'/me')->assertOk()->assertJsonMissingPath('commission');
        $this->assertSame(0, $this->boda()->sweep()['commission_unpaid']);

        // Safaricom refuses: still off.
        $answers = [['errorCode' => '500.003.1001', 'errorMessage' => 'Urls are already registered'], ['ResponseCode' => '0', 'ResponseDescription' => 'Success']];
        Http::fake(['*mpesa/c2b/v2/registerurl*' => function () use (&$answers) {
            return Http::response(array_shift($answers), 200);
        }]);
        $this->artisan('boda:register-paybill', ['brand' => 'testing'])->assertFailed();
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        $this->artisan('boda:register-paybill', ['brand' => 'testing'])->expectsOutputToContain('not registered for Pull')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'registerurl') && $r['ShortCode'] === '600000');
        // Not without Pull on it: a confirmation lost there would never be found.
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/me')->assertJsonMissingPath('commission');
        CommissionPayments::recordPullRegistration('testing', '600000');
        $this->assertTrue(CommissionPayments::gateOn('testing'));
        $this->getJson(self::API.'/me')->assertJsonPath('commission.paybill', ['business_number' => '600000', 'account' => 'BR'.$rider->id]);

        // A rotated secret or another Paybill is a URL Safaricom doesn't know yet.
        config(['boda.commission_payments.brands.testing.c2b_secret' => str_repeat('r', 40)]);
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        config(['boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET, 'boda.commission_payments.brands.testing.paybill_short_code' => '600001']);
        $this->assertFalse(CommissionPayments::gateOn('testing'));

        // With a prompt setup the gate is on, but the Paybill is shown only once registered.
        config(['boda.commission_payments.brands.testing' => ['short_code' => '4123456', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'pass_key' => 'pk',
            'paybill_short_code' => '600002', 'c2b_secret' => self::C2B_SECRET]]);
        $this->assertTrue(CommissionPayments::gateOn('testing'));
        $this->getJson(self::API.'/me')->assertJsonPath('commission.paybill', null);
        app(CommissionPayments::class)->recordRegistration('testing', '600002');
        $this->getJson(self::API.'/me')->assertJsonPath('commission.paybill', null);
        CommissionPayments::recordPullRegistration('testing', '600002');
        $this->getJson(self::API.'/me')->assertJsonPath('commission.paybill.business_number', '600002');
    }

    #[Test]
    public function a_confirmation_delivered_to_the_current_url_proves_its_registration(): void
    {
        config(['boda.commission_payments.brands.testing' => ['paybill_short_code' => '600000', 'c2b_secret' => self::C2B_SECRET, 'consumer_key' => 'ck', 'consumer_secret' => 'cs']]);
        $rider = $this->makeRider();
        // The answer to a registration was lost; asked again, Safaricom refuses as already registered.
        Http::fake(['*mpesa/c2b/v2/registerurl*' => Http::response(['errorCode' => '500.003.1001', 'errorMessage' => 'Urls are already registered'])]);
        $this->artisan('boda:register-paybill', ['brand' => 'testing'])->assertFailed();
        $this->assertFalse(CommissionPayments::gateOn('testing'));

        // A payment to another shortcode proves nothing; one to the Paybill proves the URL works.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL7ELSEWHERE', 'BusinessShortCode' => '174379']);
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL7TEST1', 'TransAmount' => '1']);
        $this->assertTrue(CommissionPayments::paybillRegistered('testing'));
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        CommissionPayments::recordPullRegistration('testing', '600000');
        $this->assertTrue(CommissionPayments::gateOn('testing'));
    }

    /**
     * Everything the app log and the exception reporter saw, exception messages and their chains included.
     *
     * @return \Closure(): string
     */
    private function captureLogs(): \Closure
    {
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$lines): void {
            $text = $m->message.' '.json_encode(array_map(fn ($v) => $v instanceof \Throwable ? null : $v, $m->context));
            for ($e = $m->context['exception'] ?? null; $e instanceof \Throwable; $e = $e->getPrevious()) {
                $text .= ' '.$e->getMessage();
            }
            $lines[] = $text;
        });

        return function () use (&$lines): string {
            return implode("\n", $lines);
        };
    }

    #[Test]
    public function a_confirmation_or_callback_that_fails_logs_no_payer_details_and_its_kept_body_is_replayed(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 150);
        $logs = $this->captureLogs();
        $fail = null;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
            if ($fail !== null && str_contains($sql, $fail)) {
                throw new QueryException('pgsql', $sql, ['254712345678', 'Jane', 'BR'.'SECRETACCOUNT', '{"MSISDN":"254712345678"}'], new \PDOException('insert failed'));
            }
        });

        // The DB refuses the confirmation: the payer's number, name and typed account reach no log.
        $fail = 'insert into "boda_paybill_confirmations"';
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL7FAILED', 'MSISDN' => '254712345678', 'FirstName' => 'Jane']);
        $fail = null;
        $this->assertSame(0, DB::table('boda_paybill_confirmations')->count());
        $this->assertStringContainsString('TL7FAILED', $logs());
        foreach (['254712345678', 'Jane', 'BR'.$rider->id, 'SECRETACCOUNT', self::C2B_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $logs(), $secret);
        }
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.record_failed')->where('dedupe_key', 'boda.paybill.record_failed:TL7FAILED')->exists());

        // The body was kept whole first: the scheduled backstop replays it, once.
        $raw = DB::table('mpesa_logs')->where('trans_id', 'TL7FAILED')->sole();
        $this->assertSame(['boda-c2b:testing', 'BR'.$rider->id], [$raw->ip_address, json_decode($raw->log, true)['BillRefNumber']]);
        Http::fake(['*pulltransactions/v1/query*' => Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found'])]);
        $this->travel(3)->minutes();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(['completed', $rider->id], [($p = BodaCommissionPayment::where('mpesa_receipt', 'TL7FAILED')->sole())->status, $p->rider_id]);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // A prompt's callback whose processing fails: identifiers only, never the nonce or the payer's number.
        $this->owe($rider, 50);
        $this->travel(1)->days();
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $fail = 'update "boda_commission_payments"';
        $this->daraja($q, '0', 'TL4CBFAIL');
        $fail = null;
        $this->assertStringContainsString('TL4CBFAIL', $logs());
        // The checkout is, with the nonce, the route's only credential.
        foreach (['254712345678', (string) $q->callback_nonce, (string) $q->rail_reference] as $secret) {
            $this->assertStringNotContainsString($secret, $logs(), $secret);
        }
        $raw = DB::table('mpesa_logs')->where('ip_address', 'boda-stk')->sole();
        $this->assertSame([(string) $q->rail_reference, $q->id], [$raw->trans_id, json_decode($raw->log, true)['payment_id']]);
        $this->assertStringNotContainsString((string) $q->callback_nonce, $raw->log);
    }

    #[Test]
    public function the_sweep_and_day_reconciliation_locks_expire_in_minutes_and_the_pull_backstop_is_scheduled(): void
    {
        $this->app->make(Kernel::class);
        $events = collect(app(Schedule::class)->events());
        $event = fn (string $command) => $events->first(fn ($e): bool => str_contains((string) $e->command, $command));

        $this->assertSame([true, 2, true], [$event('boda:sweep')->withoutOverlapping, $event('boda:sweep')->expiresAt, $event('boda:sweep')->onOneServer]);
        $this->assertSame([true, 90, true], [$event('boda:reconcile-days')->withoutOverlapping, $event('boda:reconcile-days')->expiresAt, $event('boda:reconcile-days')->onOneServer]);
        $this->assertSame([true, 30, true], [$event('boda:pull-paybill')->withoutOverlapping, $event('boda:pull-paybill')->expiresAt, $event('boda:pull-paybill')->onOneServer]);
        // Daily, all Safaricom keeps is read again: a window wrongly taken as quiet is re-read while it still can be.
        $daily = $event('boda:pull-paybill --hours=48');
        $this->assertNotNull($daily);
        $this->assertSame(['50 4 * * *', true, true], [$daily->expression, $daily->withoutOverlapping, $daily->onOneServer]);
    }

    /**
     * Daraja Pull: $rows for shortcode 600000, nothing elsewhere. Asserts no write is open while it answers.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function pullAnswers(array &$rows, ?int &$level): void
    {
        Http::fake([
            '*pulltransactions/v1/query*' => function (Request $req) use (&$rows, &$level) {
                $this->assertSame($level, DB::transactionLevel(), 'Pull asked inside a transaction');
                if ((string) $req['ShortCode'] !== '600000' || (int) $req['OffSetValue'] > 0 || $rows === []) {
                    return Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found']);
                }

                return Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1000', 'ResponseMessage' => 'Success', 'Response' => [$rows]]);
            },
            '*pulltransactions/v1/register*' => Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1001', 'ResponseStatus' => 'Shortcode already registered']),
        ]);
    }

    #[Test]
    public function pull_reads_the_second_page_by_page_number_and_a_repeated_page_is_no_answer(): void
    {
        // Live Pull pages by OffSetValue 0, 1, 2 (100 rows a page); a row offset read page 0 only.
        // Clock first: registration stamps now(), and the real date must not decide the window.
        $this->at('2026-12-05 10:00');
        $this->paybillOn();
        $rider = $this->makeRider();
        $other = $this->makeRider();
        $this->owe($rider, 120);
        $this->at('2026-12-06 10:40');
        $this->c2b(['BillRefNumber' => 'BR'.$other->id, 'TransID' => 'TL8HELD', 'TransTime' => '20261206100000', 'TransAmount' => '30']);
        $row = fn (string $id, string $at, string $ref, string $amount): array => [
            'transactionId' => $id, 'trxDate' => $at, 'msisdn' => '2547****678', 'sender' => 'JANE DOE', 'transactiontype' => 'c2b-pay-bill-debit',
            'billreference' => $ref, 'amount' => $amount, 'organizationname' => 'Komiut'];
        $pages = [[$row('TL8HELD', '2026-12-06T10:00:00Z', 'BR'.$other->id, '30')], [$row('TL8PAGE2', '2026-12-06T09:30:00Z', 'BR'.$rider->id, '120')]];
        $repeat = false;
        Http::fake([
            '*pulltransactions/v1/query*' => function (Request $req) use (&$pages, &$repeat) {
                $page = (int) $req['OffSetValue'];
                $rows = (string) $req['ShortCode'] === '600000' ? ($pages[$repeat ? 0 : $page] ?? []) : [];

                return $rows === []
                    ? Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found'])
                    : Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1000', 'ResponseMessage' => 'Success', 'Response' => [$rows]]);
            },
            '*pulltransactions/v1/register*' => Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1001', 'ResponseStatus' => 'Shortcode already registered']),
        ]);

        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([$rider->id, 'completed'], [BodaCommissionPayment::where('mpesa_receipt', 'TL8PAGE2')->value('rider_id'), BodaCommissionPayment::where('mpesa_receipt', 'TL8PAGE2')->value('status')]);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'pulltransactions/v1/query') && (string) $req['OffSetValue'] === '1');

        // Safaricom answering page 0 for every page: the window is unread, never complete.
        $before = $this->pulledTo('600000');
        $repeat = true;
        $this->travel(2)->hours();
        $this->artisan('boda:pull-paybill');
        $this->assertSame($before, $this->pulledTo('600000'), 'a repeated page does not advance the pulled mark');
    }

    #[Test]
    public function a_paybill_payment_safaricom_never_confirmed_is_found_by_pull_and_credited_once(): void
    {
        // Clock first: registration stamps now(), and the real date must not decide the window.
        $this->at('2026-12-05 10:00');
        $this->paybillOn();
        $rider = $this->makeRider();
        $other = $this->makeRider();
        $this->owe($rider, 120);
        $this->at('2026-12-06 10:40');
        // A confirmation that did arrive: what the pulled clock is checked against.
        $this->c2b(['BillRefNumber' => 'BR'.$other->id, 'TransID' => 'TL7HELD', 'TransTime' => '20261206100000', 'TransAmount' => '30']);

        $level = DB::transactionLevel();
        $row = fn (string $id, string $at, string $ref, string $amount, string $type = 'c2b-pay-bill-debit'): array => [
            'transactionId' => $id, 'trxDate' => $at, 'msisdn' => '2547****678', 'sender' => 'JANE DOE', 'transactiontype' => $type,
            'billreference' => $ref, 'amount' => $amount, 'organizationname' => 'Komiut'];
        $rows = [
            $row('TL7HELD', '2026-12-06T10:00:00Z', 'BR'.$other->id, '30'),
            // Paid by the rider; Safaricom never posted the confirmation.
            $row('TL7LOST', '2026-12-06T09:30:00Z', ' br'.$rider->id, '120'),
            $row('TL7SWEEP', '2026-12-06T09:40:00Z', '', '5000', 'org-to-org-transfer'),
            // Someone else's payment on a shared shortcode.
            $row('TL7FOREIGN', '2026-12-06T09:45:00Z', 'INV-4471', '800'),
        ];
        $this->pullAnswers($rows, $level);

        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $p = BodaCommissionPayment::where('mpesa_receipt', 'TL7LOST')->sole();
        $this->assertSame(['paybill', 'completed', $rider->id, 12000], [$p->via, $p->status, $p->rider_id, $p->amount_cents]);
        $this->assertSame('2026-12-06T06:30:00+00:00', $p->paid_at->utc()->toIso8601String());
        $this->assertSame(['total' => 0.0, 'oldest_date' => null], app(RiderLedger::class)->owed($rider->id));
        $this->assertSame([$p->id, null], $this->kept('TL7LOST'));
        // The registered Paybill's live URL keeps every account, so Pull does too; a transfer is no payment.
        $this->assertSame(0, DB::table('boda_paybill_confirmations')->where('trans_id', 'TL7SWEEP')->count());
        $this->assertSame([null, 'no_rider'], $this->kept('TL7FOREIGN'));
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.pulled')->exists());
        $this->assertSame('boda-pull:testing', DB::table('mpesa_logs')->where('trans_id', 'TL7LOST')->value('ip_address'));

        // Pulled again, then Safaricom's own confirmation turns up late: still one credit.
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL7LOST', 'TransAmount' => '120', 'TransTime' => '20261206093000']);
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count()); // TL7HELD and TL7LOST
        $this->assertSame(1, BodaCommissionPayment::where('mpesa_receipt', 'TL7LOST')->count());

        // Support: one code, verified by Pull; one Pull doesn't have is refused.
        $this->owe($rider, 40);
        $rows[] = $row('TL7SUPPORT', '2026-12-06T10:20:00Z', 'BR'.$rider->id, '40');
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'tl7support'])->assertSuccessful();
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TL7SUPPORT')->value('status'));
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TL7MADEUP'])->assertFailed();
        $this->assertNull(BodaCommissionPayment::where('mpesa_receipt', 'TL7MADEUP')->first());

        // No receipt to check the clock against: a prompt's KP payment never lands on it by a guessed time.
        $this->travel(1)->days();
        $this->owe($rider, 60);
        $this->travel(1)->days();
        $prompt = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $at = $prompt->created_at->copy()->setTimezone('Africa/Nairobi')->addSeconds(30)->format('Y-m-d\TH:i:s\Z');
        $rows = [$row('TL7KP', $at, 'KP'.$prompt->id, '60')];
        $this->travel(15)->minutes();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TL7KP'));
        $this->assertNull($prompt->refresh()->mpesa_receipt);

        // Pull answering nothing while we hold payments: the shortcode isn't registered for it, so the window is not pulled.
        $rows = [];
        $mark = $this->pulledTo('600000');
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TL7SEEN', 'TransAmount' => '10', 'TransTime' => now()->subMinutes(30)->setTimezone('Africa/Nairobi')->format('YmdHis')]);
        $this->artisan('boda:pull-paybill')->expectsOutputToContain('no records though we hold payments: 600000')->assertFailed();
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.pull_blind')->where('dedupe_key', 'boda.paybill.pull_blind:testing:600000')->exists());
        $this->assertSame($mark, $this->pulledTo('600000'));

        // The one-time ops step.
        $this->artisan('boda:pull-paybill', ['--register' => true, '--nominated' => '0712345678'])->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'pulltransactions/v1/register') && $r['ShortCode'] === '600000' && $r['NominatedNumber'] === '254712345678');
    }

    #[Test]
    public function account_parsing(): void
    {
        foreach (['KP12' => 12, 'kp 012' => 12, 'KP0' => null, 'BR12' => null, 'KP12X' => null] as $typed => $id) {
            $this->assertSame($id, CommissionPayments::paymentIdFromAccount((string) $typed), (string) $typed);
        }
        foreach (['BR12' => 12, 'br 12' => 12, 'BR-012' => 12, ' Br12 ' => 12, 'BR0' => null, 'B12' => null, 'BR12X' => null, '' => null, 'KDA123' => null] as $typed => $id) {
            $this->assertSame($id, CommissionPayments::riderIdFromAccount((string) $typed), (string) $typed);
        }
    }

    /**
     * Daraja Pull answering per shortcode: rows, or null for no answer (5xx).
     *
     * @param  array<string, list<array<string, mixed>>|null>  $byCode
     */
    private function pullOn(array &$byCode): void
    {
        Http::fake([
            '*pulltransactions/v1/query*' => function (Request $req) use (&$byCode) {
                $code = (string) $req['ShortCode'];
                if (array_key_exists($code, $byCode) && $byCode[$code] === null) {
                    return Http::response('down', 503);
                }
                $rows = $byCode[$code] ?? [];
                if ((int) $req['OffSetValue'] > 0 || $rows === []) {
                    return Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found']);
                }

                return Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1000', 'ResponseMessage' => 'Success', 'Response' => [$rows]]);
            },
        ]);
    }

    /** A Pull row; $at is when it was paid, written as Pull does (Nairobi digits). */
    private function pulled(string $id, \DateTimeInterface $at, string $ref, string $amount): array
    {
        return ['transactionId' => $id, 'trxDate' => Carbon::instance($at)->setTimezone('Africa/Nairobi')->format('Y-m-d\TH:i:s\Z'),
            'msisdn' => '2547****678', 'transactiontype' => 'c2b-pay-bill-debit', 'billreference' => $ref, 'amount' => $amount];
    }

    #[Test]
    public function a_prompt_needs_pull_registered_on_its_shortcode(): void
    {
        DB::table('boda_pull_shortcodes')->delete();
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        $this->pay($rider, 60)->assertStatus(503)->assertJsonPath('reason', 'mpesa_unavailable');
        $this->assertSame(0, $this->checkouts);

        Http::fake(['*pulltransactions/v1/register*' => Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1001', 'ResponseStatus' => 'Shortcode already registered'])]);
        $this->artisan('boda:pull-paybill', ['--register' => true, '--nominated' => '0712345678'])->assertSuccessful();
        $this->assertTrue(CommissionPayments::gateOn('testing'));
        $this->pay($rider, 60)->assertStatus(202);
    }

    #[Test]
    public function a_paid_prompt_whose_push_answer_was_lost_is_settled_from_pull_once_its_clock_is_known(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $other = $this->makeRider();
        $this->owe($rider, 200);
        $this->travel(1)->days();
        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLLOSTOWN', checkout: 'ws_CO_77');
        $this->travel(20)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', 'unconfirmed'], [$p->refresh()->status, $p->failure]);

        // Pull finds it, but nothing it holds tells its clock: kept without a time, never guessed.
        $byCode = ['4123456' => [$this->pulled('TLLOSTOWN', $p->created_at->copy()->addSeconds(30), 'KP'.$p->id, '60')]];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TLLOSTOWN'));
        $this->assertNull(DB::table('boda_paybill_confirmations')->where('trans_id', 'TLLOSTOWN')->value('paid_at'));
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // A confirmation we hold then shows Pull's clock: the next pull supplies the time and it lands on its prompt.
        $this->c2b(['BillRefNumber' => 'BR'.$other->id, 'TransID' => 'TLCLOCK', 'TransAmount' => '10', 'BusinessShortCode' => '4123456',
            'TransTime' => $this->transTime($p->created_at->copy()->addMinutes(2))]);
        $byCode['4123456'][] = $this->pulled('TLCLOCK', $p->created_at->copy()->addMinutes(2), 'BR'.$other->id, '10');
        $this->travel(1)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(['completed', 'TLLOSTOWN'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame([$p->id, null], $this->kept('TLLOSTOWN'));
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->artisan('boda:settle-payment', ['id' => $p->id])->assertSuccessful();
        $this->assertSame(1, BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_kept_payment_without_a_time_is_routed_by_its_later_copy_or_by_support(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->travel(1)->days();
        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $byCode = ['4123456' => [$this->pulled('TLLATECOPY', $p->created_at->copy()->addSeconds(30), 'KP'.$p->id, '60'),
            $this->pulled('TLSUPPORT', $q->created_at->copy()->addSeconds(30), 'KP'.$q->id, '50')]];
        $this->pullOn($byCode);
        $this->travel(20)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([[null, 'prompt_mismatch'], [null, 'prompt_mismatch']], [$this->kept('TLLATECOPY'), $this->kept('TLSUPPORT')]);
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TLSUPPORT'])->assertFailed(); // still no clock

        // Safaricom's own copy turns up late, with its time: it lands on its prompt.
        $this->promptC2b($p, 'TLLATECOPY');
        $this->assertSame(['completed', 'TLLATECOPY'], [$p->refresh()->status, $p->mpesa_receipt]);

        // No copy ever comes: support's say-so lands it on the prompt it could be the own of, never as a new payment.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLSUPPORT', 'rider' => $rider->id, '--as-new' => true])->assertFailed();
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLSUPPORT', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame(['completed', 'TLSUPPORT'], [$q->refresh()->status, $q->mpesa_receipt]);
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        $this->assertSame(2, BodaCommissionPayment::count());
    }

    #[Test]
    public function a_hand_kp_payment_on_an_open_prompt_lands_and_the_prompts_lost_own_transaction_comes_from_pull_as_a_second_payment(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->travel(1)->days();
        $this->queryCode = null; // Daraja can't say
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('timed_out', $p->refresh()->status);

        // The rider paid the prompt (callback lost), then pays KP<id> again by hand.
        $this->promptC2b($p, 'TLHAND', ['TransTime' => $this->transTime($p->created_at->copy()->addMinutes(4))]);
        $this->assertSame(['completed', 'TLHAND'], [$p->refresh()->status, $p->mpesa_receipt]);

        // Pull on the prompt's shortcode still finds the prompt's own: a second payment, kept, alerted, bookable.
        $byCode = ['4123456' => [$this->pulled('TLHAND', $p->created_at->copy()->addMinutes(4), 'KP'.$p->id, '60'),
            $this->pulled('TLOWNLOST', $p->created_at->copy()->addSeconds(30), 'KP'.$p->id, '60')]];
        $this->pullOn($byCode);
        $this->travel(20)->minutes();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([null, 'second_payment'], $this->kept('TLOWNLOST'));
        $this->assertTrue($this->alerted('TLOWNLOST'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLOWNLOST', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        $this->queryCode = '0';
        $this->travel(2)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_kp_payment_is_not_booked_apart_while_its_prompt_holds_only_an_unverified_receipt(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->travel(1)->days();
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLUNVERIFIED');
        $this->assertSame(['pending', 'TLUNVERIFIED'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->promptC2b($p, 'TLREAL');
        $this->assertSame([null, 'second_payment'], $this->kept('TLREAL'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLREAL', 'rider' => $rider->id, '--as-new' => true])->assertFailed();
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function support_matching_a_kp_payment_outside_the_window_lands_it_on_its_open_prompt_and_recovery_never_credits_twice(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->travel(1)->days();
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        // The prompt's own transaction, its TransTime off by half an hour: kept for support.
        $this->promptC2b($p, 'TLSKEW', ['TransTime' => $this->transTime($p->created_at->copy()->addMinutes(30))]);
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TLSKEW'));

        $this->artisan('boda:match-paybill', ['trans_id' => 'TLSKEW', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame(['completed', 'TLSKEW'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->queryCode = '0';
        $this->travel(5)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(1, BodaCommissionPayment::count());
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_prompt_on_an_earlier_shortcode_is_verified_once_the_current_prompt_setup_is_blanked(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        config(['boda.commission_payments.brands.testing.short_code' => null, 'boda.commission_payments.brands.testing.pass_key' => '',
            'boda.commission_payments.brands.testing.previous_short_codes' => '4123456:pk']);
        $this->queryCode = '0';
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('completed', $p->refresh()->status);
        $this->assertSame(0, PlatformAlert::where('event', 'boda.payment.no_credentials')->count());
    }

    #[Test]
    public function a_confirmation_records_registration_only_for_the_url_it_was_delivered_on(): void
    {
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600000', 'boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET]);
        $rider = $this->makeRider();
        $this->owe($rider, 100);

        // The callback root moved; Safaricom still posts to the old host: credited, but the new URL is not registered.
        config(['boda.commission_payments.callback_root' => 'https://api.new-host.example']);
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLOLDHOST', 'TransAmount' => '10']);
        $this->assertNotNull(BodaCommissionPayment::where('mpesa_receipt', 'TLOLDHOST')->first());
        $this->assertFalse(CommissionPayments::paybillRegistered('testing'));

        // Delivered to the current root's URL: that proves it.
        config(['boda.commission_payments.callback_root' => config('app.url')]);
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLTHISHOST', 'TransAmount' => '10']);
        $this->assertTrue(CommissionPayments::paybillRegistered('testing'));
    }

    #[Test]
    public function a_rotated_c2b_secret_still_routes_what_safaricom_posts_to_the_old_url(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        config(['boda.commission_payments.brands.testing.c2b_secret' => str_repeat('n', 40), 'boda.commission_payments.brands.testing.previous_c2b_secrets' => self::C2B_SECRET]);
        $this->assertTrue(CommissionPayments::paybillRegistered('testing'));
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLOLDSECRET', 'TransAmount' => '10']);
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLOLDSECRET')->value('status'));
        $this->assertSame(0, DB::table('boda_paybill_confirmations')->where('reason', 'unknown_url')->count());
    }

    #[Test]
    public function pull_resumes_from_where_its_last_full_answer_ended_and_alerts_while_it_cannot(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->at('2026-12-06 08:00');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame('2026-12-06 07:50', Carbon::parse(DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('pulled_to'), 'UTC')->setTimezone('Africa/Nairobi')->format('Y-m-d H:i'));

        // Daraja Pull is down for hours while a rider pays and the confirmation is lost.
        $byCode['4123456'] = null;
        $this->at('2026-12-06 09:00');
        $this->artisan('boda:pull-paybill')->assertFailed();
        $this->assertSame(0, PlatformAlert::where('event', 'boda.paybill.pull_stale')->count());
        $this->at('2026-12-06 11:00');
        $this->artisan('boda:pull-paybill')->assertFailed();
        $this->assertSame(1, PlatformAlert::where('event', 'boda.paybill.pull_stale')->count());

        // Back up at 14:00: it pulls from 07:50, not just the last 3 hours, and finds the 08:30 payment.
        $byCode['4123456'] = [$this->pulled('TLOUTAGE', Carbon::parse('2026-12-06 08:30', 'Africa/Nairobi'), 'BR'.$rider->id, '60'),
            $this->pulled('TLOTHERS', Carbon::parse('2026-12-06 08:40', 'Africa/Nairobi'), 'INV-1', '900')];
        $this->at('2026-12-06 14:00');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'pulltransactions/v1/query') && $r['StartDate'] === '2026-12-06 07:50:00');
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLOUTAGE')->value('status'));
        // A prompt shortcode with no C2B URL of ours may be shared: only fee accounts are taken.
        $this->assertNull(DB::table('boda_paybill_confirmations')->where('trans_id', 'TLOTHERS')->first());

        // A mark past what Safaricom keeps: support hears what can no longer be pulled.
        DB::table('boda_pull_shortcodes')->update(['pulled_to' => now()->subHours(60)]);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.pull_gap')->exists());
    }

    #[Test]
    public function a_kept_payment_is_alerted_again_each_day_until_matched_or_dismissed(): void
    {
        $this->paybillOn();
        $this->c2b(['BillRefNumber' => 'NOT-A-RIDER', 'TransID' => 'TLFORGOT', 'TransAmount' => '10']);
        $alerts = fn (): int => PlatformAlert::where('dedupe_key', 'boda.paybill.kept:TLFORGOT')->count();
        $this->assertSame(1, $alerts());
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(1, (int) PlatformAlert::where('dedupe_key', 'boda.paybill.kept:TLFORGOT')->sole()->count);

        $this->travel(25)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(2, $alerts());

        $this->artisan('boda:dismiss-paybill', ['trans_id' => 'tlforgot'])->assertSuccessful();
        $this->travel(25)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(2, $alerts());
        $this->assertSame([null, 'dismissed'], $this->kept('TLFORGOT'));
    }

    #[Test]
    public function nginx_access_logs_mask_callback_secrets(): void
    {
        foreach (['prod', 'staging'] as $env) {
            $conf = (string) file_get_contents(base_path("Docker/{$env}/nginx.conf"));
            $servers = preg_split('/^server \{/m', $conf);
            array_shift($servers);
            $this->assertNotEmpty($servers);
            foreach ($servers as $server) {
                $this->assertMatchesRegularExpression('/^\s*access_log \S+ redacted;/m', $server, "{$env}: a server block logs the full URI");
            }
            preg_match_all('/^\s*"~(\^.*\$)"\s+"([^"]+)";/m', $conf, $m, PREG_SET_ORDER);
            // 5 request-URI masks, then the 2 referer masks for boda share links.
            $this->assertCount(7, $m);
            $mask = function (string $uri) use ($m): string {
                foreach ($m as [, $re, $to]) {
                    if (preg_match('#'.$re.'#', $uri, $g) === 1) {
                        return str_replace(['${pre}', '${post}'], [$g['pre'], $g['post']], $to);
                    }
                }

                return $uri;
            };
            $this->assertSame('/api/boda/commission/c2b/***/confirmation', $mask('/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation'));
            $this->assertSame('/api/boda/commission/payments/***/callback?x=1', $mask('/api/boda/commission/payments/'.str_repeat('ab', 32).'/callback?x=1'));
            $this->assertSame('/api/wallet/top-ups/***/callback', $mask('/api/wallet/top-ups/'.str_repeat('cd', 32).'/callback'));
            $this->assertSame('/api/komiut/stk/push/response/***', $mask('/api/komiut/stk/push/response/'.str_repeat('ef', 32)));
            $this->assertSame('/api/v1/auth/boda/rider/me', $mask('/api/v1/auth/boda/rider/me'));
            $this->assertSame('/t/***', $mask('/t/'.str_repeat('a', 43)));
            $this->assertSame('/api/boda/track/***?x=1', $mask('/api/boda/track/'.str_repeat('b', 43).'?x=1'));
            $this->assertSame('https://komiut.com/t/***', $mask('https://komiut.com/t/'.str_repeat('c', 43)));
            $this->assertSame('/api/v1/auth/boda/rides/12/share', $mask('/api/v1/auth/boda/rides/12/share'));
        }
    }

    #[Test]
    public function a_replayed_confirmation_never_counts_as_registration(): void
    {
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600000', 'boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET,
            'boda.commission_payments.callback_root' => config('app.url'), 'services.safaricom.source_ips' => ['196.201.214.200']]);
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->postJson('/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation', [
            'TransactionType' => 'Pay Bill', 'TransID' => 'TLREPLAYED', 'TransTime' => '20261206101500', 'TransAmount' => '10',
            'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR'.$rider->id, 'MSISDN' => '254712345678'])->assertForbidden();
        $this->artisan('payments:replay-refused', ['--ip' => '10.9.9.9'])->assertSuccessful();
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLREPLAYED')->value('status'));
        $this->assertFalse(CommissionPayments::paybillRegistered('testing'));
    }

    #[Test]
    public function a_prompt_refused_by_its_last_final_answer_closes_past_the_lookback_with_an_alert(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        // A success callback with no receipt; Daraja's answer to verify it is a final no.
        $this->queryCode = '2001';
        $this->postJson('/api/boda/commission/payments/'.$p->callback_nonce.'/callback', ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm', 'CheckoutRequestID' => $p->rail_reference, 'ResultCode' => 0, 'ResultDesc' => 'x']]])->assertOk();
        $this->assertSame('pending', $p->refresh()->status);
        $this->assertNotNull($p->answered_at);

        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['failed', 'other'], [$p->refresh()->status, $p->failure]);
        $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.payment.closed_past_lookback:'.$p->id)->exists());
    }

    #[Test]
    public function a_kept_own_transaction_without_a_time_is_linked_when_its_prompt_settles_on_that_receipt(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->promptC2b($p, 'TLNOTIME', ['TransTime' => '']);
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TLNOTIME'));
        $this->queryCode = '0';
        $this->daraja($p, '0', 'TLNOTIME');
        $this->assertSame(['completed', 'TLNOTIME'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame([$p->id, null], $this->kept('TLNOTIME'));
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_late_callback_racing_an_adoption_keeps_its_receipt_as_a_second_payment(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', null], [$p->refresh()->status, $p->mpesa_receipt]);

        // A KP payment is adopted as its receipt right after the callback loaded the row (the controller's id lookup aside).
        $once = false;
        BodaCommissionPayment::retrieved(function (BodaCommissionPayment $m) use ($p, &$once): void {
            if (! $once && (int) $m->id === (int) $p->id && array_key_exists('rail_reference', $m->getAttributes())) {
                $once = true;
                DB::table('boda_commission_payments')->where('id', $p->id)->update(['mpesa_receipt' => 'TLADOPTED']);
            }
        });
        $this->daraja($p, '0', 'TLRACED');
        $this->assertSame([null, 'second_payment'], $this->kept('TLRACED'));
        $this->assertTrue($this->alerted('TLRACED'));
        $this->assertSame('TLADOPTED', $p->refresh()->mpesa_receipt);
    }

    #[Test]
    public function pull_settles_a_prompt_holding_its_transaction_only_as_an_unverified_callback_receipt(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->travel(1)->days();
        $this->queryCode = null; // stkQuery never gives a final answer
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLOWN');
        $this->assertSame(['pending', 'TLOWN', null], [$p->refresh()->status, $p->mpesa_receipt, $p->ledger_id]);
        // The rider pays KP<id> again by hand: a second payment, not bookable while the prompt's own is unproven.
        $this->promptC2b($p, 'TLHAND2', ['TransTime' => $this->transTime($p->created_at->copy()->addMinutes(4))]);
        $this->assertSame([null, 'second_payment'], $this->kept('TLHAND2'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLHAND2', 'rider' => $rider->id, '--as-new' => true])->assertFailed();

        // Pull returns the prompt's own transaction: Safaricom's proof settles the prompt.
        $byCode = ['4123456' => [$this->pulled('TLOWN', $p->created_at->copy()->addSeconds(30), 'KP'.$p->id, '60'),
            $this->pulled('TLHAND2', $p->created_at->copy()->addMinutes(4), 'KP'.$p->id, '60')]];
        $this->pullOn($byCode);
        $this->travel(30)->minutes();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(['completed', 'TLOWN'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame([$p->id, null], $this->kept('TLOWN'));
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // Now the hand payment is provably a second one.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLHAND2', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function support_ingests_a_transaction_an_unsettled_prompt_holds_as_an_unverified_receipt(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLUNSETTLED');
        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('unverified_receipt', $p->refresh()->failure);

        $byCode = ['4123456' => [$this->pulled('TLUNSETTLED', $p->created_at->copy()->addSeconds(30), 'KP'.$p->id, '60')]];
        $this->pullOn($byCode);
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TLUNSETTLED'])->assertSuccessful();
        $this->assertSame(['completed', 'TLUNSETTLED'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        // Settled now: asked again, it is done.
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TLUNSETTLED'])->assertSuccessful();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    /** Pull per $mode: ok (1001 / $rows on 4123456), an error body, a mid-set error, or endless pages (wider than $narrow seconds). */
    private function pullModes(string &$mode, array &$rows, int &$narrow): void
    {
        Http::fake([
            '*pulltransactions/v1/query*' => function (Request $req) use (&$mode, &$rows, &$narrow) {
                $page = ['ResponseRefID' => 'r', 'ResponseCode' => '1000', 'ResponseMessage' => 'Success'];
                $width = Carbon::parse((string) $req['EndDate'])->diffInSeconds(Carbon::parse((string) $req['StartDate']), true);
                $offset = (int) $req['OffSetValue'];

                return match (true) {
                    $mode === 'busy' => Http::response(['requestId' => 'x', 'errorCode' => '500.003.02', 'errorMessage' => 'System is busy'], 503),
                    $mode === 'token' => Http::response(['requestId' => 'x', 'errorCode' => '404.001.03', 'errorMessage' => 'Invalid Access Token'], 401),
                    $mode === 'spike' => Http::response(['requestId' => 'x', 'errorCode' => '500.003.02', 'errorMessage' => 'Spike arrest violation'], 429),
                    $mode === 'midset' && $offset > 0 => Http::response(['requestId' => 'x', 'errorCode' => '500.003.02', 'errorMessage' => 'Spike arrest violation'], 429),
                    $mode === 'endless' && ($narrow === 0 || $width > $narrow) => Http::response($page + ['Response' => [[$this->pulled('TLJUNK'.$offset, now(), 'INV-'.$offset, '5')]]]),
                    (string) $req['ShortCode'] !== '4123456' || $offset > 0 || $rows === [] || $mode === 'endless' => Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found']),
                    default => Http::response($page + ['Response' => [$rows]]),
                };
            },
        ]);
    }

    private function pulledTo(string $code = '4123456'): ?string
    {
        $at = DB::table('boda_pull_shortcodes')->where('short_code', $code)->value('pulled_to');

        return $at === null ? null : Carbon::parse((string) $at, 'UTC')->setTimezone('Africa/Nairobi')->format('Y-m-d H:i');
    }

    #[Test]
    public function a_daraja_error_body_is_no_answer_so_the_mark_holds_and_the_outage_is_pulled_later(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $mode = 'ok';
        $rows = [];
        $narrow = 0;
        $this->pullModes($mode, $rows, $narrow);
        $this->at('2026-12-06 08:00');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame('2026-12-06 07:50', $this->pulledTo());

        // Gateway errors, a refused token, a rate limit, then an error on page 2: none is a quiet window.
        $rows = [$this->pulled('TLMIDSET', Carbon::parse('2026-12-06 08:20', 'Africa/Nairobi'), 'BR'.$rider->id, '60')];
        foreach (['09:00' => 'busy', '10:00' => 'token', '11:00' => 'spike', '12:00' => 'midset'] as $at => $m) {
            $mode = $m;
            $this->at("2026-12-06 {$at}");
            $this->artisan('boda:pull-paybill')->assertFailed();
            $this->assertSame('2026-12-06 07:50', $this->pulledTo(), $m);
        }
        $this->assertNull(DB::table('boda_paybill_confirmations')->where('trans_id', 'TLMIDSET')->first());
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.pull_stale')->exists());
        $mode = 'busy';
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TLMIDSET'])->expectsOutputToContain('no_answer')->assertFailed();

        // Answering again: the outage window is pulled from the mark.
        $mode = 'ok';
        $rows[] = $this->pulled('TLOUTAGE2', Carbon::parse('2026-12-06 08:30', 'Africa/Nairobi'), 'BR'.$rider->id, '40');
        $this->at('2026-12-06 13:00');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'pulltransactions/v1/query') && $r['StartDate'] === '2026-12-06 07:50:00');
        $this->assertSame(['completed', 'completed'], [BodaCommissionPayment::where('mpesa_receipt', 'TLMIDSET')->value('status'), BodaCommissionPayment::where('mpesa_receipt', 'TLOUTAGE2')->value('status')]);
        $this->assertSame('2026-12-06 12:50', $this->pulledTo());
    }

    #[Test]
    public function a_window_cut_off_at_the_page_limit_is_split_never_taken_as_complete(): void
    {
        $rows = [];
        $mode = 'ok';
        $narrow = 0;
        $this->pullModes($mode, $rows, $narrow);
        $this->at('2026-12-06 08:00');
        $this->artisan('boda:pull-paybill')->assertSuccessful();

        // Daraja pages without end at any width: no answer, the mark holds.
        $mode = 'endless';
        $this->at('2026-12-06 09:00');
        $this->artisan('boda:pull-paybill')->assertFailed();
        $this->assertSame('2026-12-06 07:50', $this->pulledTo());

        // Endless only for windows over 30 minutes: halves are read whole.
        $narrow = 1800;
        $this->at('2026-12-06 09:30');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame('2026-12-06 09:20', $this->pulledTo());
    }

    #[Test]
    public function a_code_never_pulled_starts_from_its_registration_at_most_48h_back(): void
    {
        $this->at('2026-12-06 02:00');
        DB::table('boda_pull_shortcodes')->update(['registered_at' => now()]);
        $mode = 'busy';
        $rows = [];
        $narrow = 0;
        $this->pullModes($mode, $rows, $narrow);
        $this->at('2026-12-06 08:00');
        $this->artisan('boda:pull-paybill')->assertFailed();
        $mode = 'ok';
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'pulltransactions/v1/query') && $r['StartDate'] === '2026-12-06 02:00:00');
    }

    #[Test]
    public function earlier_prompt_and_paybill_shortcodes_are_still_pulled_and_the_unconfirmed_alert_says_whether_pull_covers_it(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->travel(1)->days();
        $this->pushThrows = true;
        $r = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        // Prompts move to a new shortcode and the old one is not listed: nothing will find R.
        config(['boda.commission_payments.brands.testing.short_code' => '4999999']);
        $this->travel(20)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertStringContainsString('Pull does not cover 4123456', (string) PlatformAlert::where('dedupe_key', 'boda.payment.unconfirmed:'.$r->id)->value('summary'));

        config(['boda.commission_payments.brands.testing.short_code' => '4123456']);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        // Rotated, the old code listed with its passkey; the Paybill rotated too.
        config(['boda.commission_payments.brands.testing.short_code' => '4999999', 'boda.commission_payments.brands.testing.previous_short_codes' => '4123456:pk',
            'boda.commission_payments.brands.testing.paybill_short_code' => '600001', 'boda.commission_payments.brands.testing.previous_paybill_short_codes' => '600000']);
        $this->travel(20)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['timed_out', 'unconfirmed'], [$p->refresh()->status, $p->failure]);
        $this->assertStringContainsString('Pull finds it if paid (48h)', (string) PlatformAlert::where('dedupe_key', 'boda.payment.unconfirmed:'.$p->id)->value('summary'));

        CommissionPayments::recordPullRegistration('testing', '4999999');
        CommissionPayments::recordPullRegistration('testing', '600001');
        $byCode = ['4123456' => [$this->pulled('TLOLDCODE', $p->created_at->copy()->addSeconds(30), 'KP'.$p->id, '60')],
            '600000' => [$this->pulled('TLOLDPAYBILL', now()->subMinutes(30), 'BR'.$rider->id, '40'), $this->pulled('TLOLDOTHER', now()->subMinutes(30), 'INV-9', '900')]];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        Http::assertSent(fn (Request $q): bool => str_contains($q->url(), 'pulltransactions/v1/query') && $q['ShortCode'] === '4123456');
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLOLDPAYBILL')->value('status'));
        // An earlier Paybill still listed delivered every account to us: a mistyped one is kept for support.
        $this->assertSame([null, 'no_rider'], $this->kept('TLOLDOTHER'));
        $this->assertNotNull(DB::table('boda_paybill_confirmations')->where('trans_id', 'TLOLDCODE')->first());
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLOLDCODE', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame(['completed', 'TLOLDCODE'], [$p->refresh()->status, $p->mpesa_receipt]);

        // Support can ask one earlier shortcode; --register covers it too.
        $byCode['4123456'][] = $this->pulled('TLASKED', now()->subMinutes(20), 'BR'.$rider->id, '10');
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TLASKED', '--short-code' => '4123456'])->assertSuccessful();
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLASKED')->value('status'));
        Http::fake(['*pulltransactions/v1/register*' => Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1001', 'ResponseStatus' => 'Shortcode already registered'])]);
        $this->artisan('boda:pull-paybill', ['--register' => true, '--nominated' => '0712345678'])->assertSuccessful();
        foreach (['4123456', '600000', '4999999', '600001'] as $code) {
            Http::assertSent(fn (Request $q): bool => str_contains($q->url(), 'pulltransactions/v1/register') && $q['ShortCode'] === $code);
        }
    }

    /** The open gap's end as the alert gives it. */
    private function gapTo(string $code): string
    {
        return Carbon::parse((string) DB::table('boda_pull_shortcodes')->where('short_code', $code)->value('gap_to'), 'UTC')->toIso8601String();
    }

    #[Test]
    public function a_pull_gap_is_alerted_daily_until_support_closes_it(): void
    {
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        DB::table('boda_pull_shortcodes')->update(['pulled_to' => now()->subHours(60)]);
        $gaps = fn (): int => PlatformAlert::where('dedupe_key', 'boda.paybill.pull_gap:testing:4123456')->count();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(1, $gaps());
        $this->assertStringContainsString('boda:book-paybill', (string) PlatformAlert::where('event', 'boda.paybill.pull_gap')->value('summary'));

        // The mark has moved on; the gap has not.
        $this->travel(25)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(2, $gaps());

        $this->artisan('boda:close-pull-gap', ['brand' => 'testing', 'short_code' => '4123456', '--checked-to' => $this->gapTo('4123456')])->assertSuccessful();
        $this->travel(25)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(2, $gaps());
        $this->artisan('boda:close-pull-gap', ['brand' => 'testing', 'short_code' => '4123456', '--checked-to' => now()->toIso8601String()])->assertFailed();
    }

    #[Test]
    public function support_books_only_a_hand_payment_never_a_prompts_own(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->travel(1)->days();
        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->pushThrows = false;
        $this->travel(20)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->queryCode = null;
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $this->daraja($q, '0', 'TLHELDONLY');
        $this->travel(3)->days();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['unconfirmed', 'unverified_receipt'], [$p->refresh()->failure, $q->refresh()->failure]);
        $paid = $p->created_at->copy()->addSeconds(30)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s');
        $book = fn (string $id, string $amount, string $account, array $extra = []) => $this->artisan('boda:book-paybill', $extra + [
            'brand' => 'testing', 'trans_id' => $id, 'amount' => $amount, 'short_code' => '4123456', 'account' => $account, 'paid_at' => $paid, '--statement-checked' => true]);

        $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => 'TLBYHAND', 'amount' => '40', 'short_code' => '4123456', 'account' => 'BR'.$rider->id, 'paid_at' => $paid])->assertExitCode(2);
        // A KP<id> line, however written, is its prompt's: never booked, nothing kept, the prompts untouched.
        foreach (['KP'.$p->id, 'kp '.$p->id, 'KP-0'.$q->id] as $account) {
            $book('TLBOOKED', '60', $account)->expectsOutputToContain('prompt_account')->assertFailed();
            $book('TLBOOKED', '60', $account, ['--rider' => $rider->id])->expectsOutputToContain('prompt_account')->assertFailed();
        }
        $this->assertSame(0, DB::table('boda_paybill_confirmations')->count());
        $this->assertSame([null, 'TLHELDONLY'], [$p->refresh()->mpesa_receipt, $q->refresh()->mpesa_receipt]);
        // A held (unverified) prompt receipt is a payment's TransID: never booked apart.
        $book('TLHELDONLY', '50', 'BR'.$rider->id)->expectsOutputToContain('already_paid')->assertFailed();

        $book('TLBYHAND', '40', 'BR'.$rider->id)->assertSuccessful();
        $byHand = BodaCommissionPayment::where('mpesa_receipt', 'TLBYHAND')->sole();
        $this->assertSame(['paybill', 'completed', 'book'], [$byHand->via, $byHand->status, $byHand->manual]);
        $book('TLBYHAND', '40', 'BR'.$rider->id)->expectsOutputToContain('already_kept')->assertFailed();
        $book('TLELSEWHERE', '40', 'BR'.$rider->id, ['short_code' => '174379'])->assertFailed();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_refused_callback_that_cannot_be_kept_reports_no_secret_or_payer(): void
    {
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600000', 'boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET,
            'services.safaricom.source_ips' => ['196.201.214.200']]);
        $logs = $this->captureLogs();
        $path = '/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation';
        DB::connection()->beforeExecuting(function (string $sql) use ($path): void {
            if (str_contains($sql, 'insert into "refused_callbacks"')) {
                throw new QueryException('pgsql', $sql, [$path, '{"MSISDN":"254712345678","FirstName":"Jane"}'], new \PDOException('insert failed'));
            }
        });
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->postJson($path, [
            'TransactionType' => 'Pay Bill', 'TransID' => 'TLREFUSED', 'TransTime' => '20261206101500', 'TransAmount' => '10',
            'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR1', 'MSISDN' => '254712345678', 'FirstName' => 'Jane'])->assertForbidden();
        $this->assertStringContainsString('TLREFUSED', $logs());
        foreach ([self::C2B_SECRET, '254712345678', 'Jane'] as $secret) {
            $this->assertStringNotContainsString($secret, $logs(), $secret);
        }
    }

    #[Test]
    public function another_merchants_confirmation_on_an_unknown_url_is_not_kept(): void
    {
        $this->paybillOn();
        $this->c2b(['TransID' => 'TLFOREIGN', 'BusinessShortCode' => '999111', 'BillRefNumber' => 'INV-1'], secret: str_repeat('y', 40));
        $this->assertNull(DB::table('boda_paybill_confirmations')->where('trans_id', 'TLFOREIGN')->first());
        $this->assertNull(DB::table('mpesa_logs')->where('trans_id', 'TLFOREIGN')->first());
        $this->assertFalse(PlatformAlert::where('event', 'boda.paybill.unknown_url')->exists());
        // One of ours on an unknown URL is kept only while the sender's address is checked.
        $this->c2b(['TransID' => 'TLFORGED', 'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR1'], secret: str_repeat('y', 40));
        $this->assertNull(DB::table('boda_paybill_confirmations')->where('trans_id', 'TLFORGED')->first());
        $this->assertNull(DB::table('mpesa_logs')->where('trans_id', 'TLFORGED')->first());
        $this->assertFalse(PlatformAlert::where('event', 'boda.paybill.unknown_url')->exists());
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.unknown_url_unverified')->exists());
        config(['services.safaricom.source_ips' => ['127.0.0.1']]);
        $this->c2b(['TransID' => 'TLOURS', 'BusinessShortCode' => '600000'], secret: str_repeat('y', 40));
        $this->assertSame(['', 'unknown_url'], array_values((array) DB::table('boda_paybill_confirmations')->where('trans_id', 'TLOURS')->first(['brand', 'reason'])));
    }

    #[Test]
    public function a_prompt_stays_verifiable_when_its_passkey_is_blanked_but_listed_as_an_earlier_one(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        config(['boda.commission_payments.brands.testing.pass_key' => '', 'boda.commission_payments.brands.testing.previous_short_codes' => '4123456:pk']);
        $this->queryCode = '0';
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('completed', $p->refresh()->status);
        $this->assertSame(0, PlatformAlert::where('event', 'boda.payment.no_credentials')->count());
    }

    private function pullsOf(string $code): int
    {
        return count(Http::recorded(fn (Request $q): bool => str_contains($q->url(), 'pulltransactions/v1/query') && $q['ShortCode'] === $code));
    }

    #[Test]
    public function a_shortcode_dropped_from_config_is_still_pulled_48h_past_its_last_sighting(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $byCode = ['600000' => [], '4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();

        // The Paybill moves and the old one is not listed; a confirmation on it was lost just before.
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600001']);
        CommissionPayments::recordPullRegistration('testing', '600001');
        $byCode['600000'] = [$this->pulled('TLDROPPED', now()->subMinutes(5), 'BR'.$rider->id, '200'), $this->pulled('TLDROPOTHER', now()->subMinutes(5), 'INV-1', '900')];
        $this->travel(20)->minutes();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([null, 'wrong_shortcode'], $this->kept('TLDROPPED'));
        $this->assertTrue($this->alerted('TLDROPPED'));
        $this->assertNull(DB::table('boda_paybill_confirmations')->where('trans_id', 'TLDROPOTHER')->first());
        // Pull still knows the code for the brand: matched without the override.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLDROPPED', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLDROPPED')->value('status'));

        // Pulled until 48h past when it was last configured, then left alone.
        $this->travel(24)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->travel(25)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $pulls = $this->pullsOf('600000');
        $this->travel(1)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame($pulls, $this->pullsOf('600000'));
        $this->assertFalse(PlatformAlert::where('event', 'boda.paybill.pull_gap')->exists());
    }

    #[Test]
    public function a_code_not_registered_for_pull_is_never_counted_pulled_and_what_it_took_before_opens_a_gap(): void
    {
        $this->at('2026-12-06 12:00');
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600000', 'boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET]);
        app(CommissionPayments::class)->recordRegistration('testing', '600000');
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLBEFORE', 'TransAmount' => '10']);
        $byCode = ['4123456' => [], '600000' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->expectsOutputToContain('not registered for Pull: 600000')->assertFailed();
        $this->assertNull($this->pulledTo('600000'));
        $this->assertSame(0, $this->pullsOf('600000'));
        $this->assertStringContainsString('Not registered for Pull: 600000', (string) PlatformAlert::where('event', 'boda.paybill.pull_stale')->value('summary'));

        // Registered later: the window it took payments in, never pullable, is a gap.
        $this->travel(1)->hours();
        CommissionPayments::recordPullRegistration('testing', '600000');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame('2026-12-06T07:15:00+00:00', Carbon::parse((string) DB::table('boda_pull_shortcodes')->where('short_code', '600000')->value('gap_from'), 'UTC')->toIso8601String());
        $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.paybill.pull_gap:testing:600000')->exists());

        // Support books from the statement inside or outside the gap once Pull can no longer return it: its coverage never refuses it.
        $book = fn (string $id, string $at) => $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => $id, 'amount' => '20', 'short_code' => '600000',
            'account' => 'BR'.$rider->id, 'paid_at' => $at, '--statement-checked' => true]);
        $this->travel(30)->minutes();
        CommissionPayments::recordPullRegistration('testing', '600000'); // registered again: the first registration still counts
        $book('TLAFTERREG', '2026-12-06 13:20:00')->expectsOutputToContain('within_pull')->assertFailed();
        $this->travel(48)->hours();
        $book('TLAFTERREG', '2026-12-06 13:20:00')->assertSuccessful();
        $book('TLLOSTBEFORE', '2026-12-06 11:30:00')->assertSuccessful();
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLAFTERREG')->value('status'));
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLLOSTBEFORE')->value('status'));
    }

    #[Test]
    public function an_unregistered_code_dropped_from_config_leaves_a_gap_for_what_it_took(): void
    {
        $this->at('2026-12-06 12:00');
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600000', 'boda.commission_payments.brands.testing.c2b_secret' => self::C2B_SECRET]);
        app(CommissionPayments::class)->recordRegistration('testing', '600000');
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLBLIND', 'TransAmount' => '10']);
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertFailed();

        config(['boda.commission_payments.brands.testing.paybill_short_code' => null]);
        $this->travel(1)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $gap = DB::table('boda_pull_shortcodes')->where('short_code', '600000')->first();
        $this->assertSame(['2026-12-06T07:15:00+00:00', '2026-12-08T09:00:00+00:00'],
            [Carbon::parse((string) $gap->gap_from, 'UTC')->toIso8601String(), Carbon::parse((string) $gap->gap_to, 'UTC')->toIso8601String()]);
        $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.paybill.pull_gap:testing:600000')->exists());
        // Its end is still ahead: nobody can have checked that yet. Once past, support closes it and it stays closed.
        $this->artisan('boda:close-pull-gap', ['brand' => 'testing', 'short_code' => '600000', '--checked-to' => $this->gapTo('600000')])->assertExitCode(2);
        $this->travelTo(Carbon::parse($this->gapTo('600000'))->addMinute());
        $this->artisan('boda:close-pull-gap', ['brand' => 'testing', 'short_code' => '600000', '--checked-to' => $this->gapTo('600000')])->assertSuccessful();
        $this->travel(1)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertNull(DB::table('boda_pull_shortcodes')->where('short_code', '600000')->value('gap_from'));
    }

    #[Test]
    public function a_dropped_code_pull_never_finished_becomes_a_gap_once_past_48h(): void
    {
        $this->at('2026-12-06 12:00');
        $this->paybillOn();
        $byCode = ['600000' => [], '4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600001']);
        CommissionPayments::recordPullRegistration('testing', '600001');
        $byCode['600000'] = null;
        $this->travel(1)->hours();
        $this->artisan('boda:pull-paybill')->assertFailed();

        $this->travel(97)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $gap = DB::table('boda_pull_shortcodes')->where('short_code', '600000')->first();
        $this->assertSame(['2026-12-06T08:50:00+00:00', '2026-12-08T09:00:00+00:00'],
            [Carbon::parse((string) $gap->gap_from, 'UTC')->toIso8601String(), Carbon::parse((string) $gap->gap_to, 'UTC')->toIso8601String()]);
        $pulls = $this->pullsOf('600000');
        $this->travel(1)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame($pulls, $this->pullsOf('600000'));

        // Support books a payment from the gap on the code no longer configured: credited once.
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $book = fn () => $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => 'TLINGAP', 'amount' => '40', 'short_code' => '600000',
            'account' => 'BR'.$rider->id, 'paid_at' => '2026-12-07 10:00:00', '--statement-checked' => true]);
        $book()->assertSuccessful();
        $book()->assertFailed();
        $this->assertSame('completed', BodaCommissionPayment::where('mpesa_receipt', 'TLINGAP')->value('status'));
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function a_brand_without_daraja_keys_is_alerted_never_skipped(): void
    {
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        config(['boda.commission_payments.brands.testing.consumer_key' => '']);
        $this->travel(3)->hours();
        $this->artisan('boda:pull-paybill')->assertFailed();
        $this->assertStringContainsString('no Daraja consumer key', (string) PlatformAlert::where('event', 'boda.paybill.pull_stale')->value('summary'));
        $this->travel(48)->hours();
        $this->artisan('boda:pull-paybill')->assertFailed();
        $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.paybill.pull_gap:testing:4123456')->exists());
    }

    #[Test]
    public function nginx_writes_no_error_log_for_callback_paths_carrying_a_secret(): void
    {
        foreach (['prod', 'staging'] as $env) {
            $servers = preg_split('/^server \{/m', (string) file_get_contents(base_path("Docker/{$env}/nginx.conf")));
            array_shift($servers);
            $this->assertNotEmpty($servers);
            foreach ($servers as $server) {
                $this->assertSame(1, preg_match('/^\s*location ~ (\^\/api\/\S+) \{\s*error_log \/dev\/null;/m', $server, $m), "{$env}: a server block logs secret paths' errors");
                // The first regex location, so it wins over the generic ones.
                preg_match('/^\s*location ~ (\S+)/m', $server, $first);
                $this->assertSame($m[1], $first[1], $env);
                foreach (['/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation', '/api/boda/commission/c2b/'.self::C2B_SECRET.'/validation',
                    '/api/wallet/c2b/'.self::C2B_SECRET.'/confirmation', '/api/boda/commission/payments/'.str_repeat('ab', 32).'/callback',
                    '/api/wallet/top-ups/'.str_repeat('cd', 32).'/callback', '/api/komiut/stk/push/response/'.str_repeat('ef', 32)] as $uri) {
                    $this->assertMatchesRegularExpression('#'.$m[1].'#', $uri, $env);
                }
                foreach (['/api/v1/auth/boda/rider/me', '/api/wallet/top-ups/12', '/api/up'] as $uri) {
                    $this->assertDoesNotMatchRegularExpression('#'.$m[1].'#', $uri, $env);
                }
            }
        }
    }

    #[Test]
    public function book_paybill_takes_only_what_safaricom_can_no_longer_deliver(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $book = fn (string $id, Carbon $at, string $amount = '50') => $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => $id, 'amount' => $amount,
            'short_code' => '4123456', 'account' => 'BR'.$rider->id, 'paid_at' => $at->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'), '--statement-checked' => true]);
        $old = now()->subHours(60);

        // Pull may still return it (48h, plus its clock slack): refused, with when it may be booked.
        $this->travelTo(now()->startOfSecond());
        $at = now()->subHours(47)->subMinutes(59);
        $book('TLRECENT', $at)->expectsOutputToContain('within_pull: Pull may still deliver it. boda:ingest-paybill now, or book from '
            .CommissionPayments::bookableFrom($at)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'))->assertFailed();
        $book('TLRECENT', now()->subHours(48))->expectsOutputToContain('within_pull')->assertFailed();
        // Any trace of Safaricom's copy: a kept body, Pull's log, a refused post replay-refused can deliver, a payment's receipt.
        MpesaLog::create(['trans_id' => 'TLLOGGED', 'log' => '{}', 'ip_address' => 'boda-c2b:testing']);
        MpesaLog::create(['trans_id' => 'TLPULLED', 'log' => '{}', 'ip_address' => 'boda-pull:testing']);
        $refused = (int) DB::table('refused_callbacks')->insertGetId(['source' => 'safaricom', 'ip' => '10.9.9.9', 'method' => 'POST', 'path' => 'api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation',
            'body' => json_encode(['TransID' => 'TLREFUSED', 'TransAmount' => '50', 'BusinessShortCode' => '4123456']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('refused_callbacks')->insert(['source' => 'safaricom', 'ip' => '10.9.9.9', 'method' => 'POST', 'path' => 'api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation',
            'body' => json_encode(['TransID' => 'TLREFUSEDX', 'BillRefNumber' => 'TLNOTANID1']), 'created_at' => now(), 'updated_at' => now()]);
        $this->queryCode = null;
        $held = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($held, '0', 'TLHELD');
        $book('TLLOGGED', $old)->expectsOutputToContain('in_log')->assertFailed();
        $book('TLPULLED', $old)->expectsOutputToContain('in_pull_log')->assertFailed();
        $book('TLREFUSED', $old)->expectsOutputToContain("refused for its address (refused_callbacks {$refused} from 10.9.9.9). Never replay it to credit")->assertFailed();
        $book('TLHELD', $old)->expectsOutputToContain('already_paid')->assertFailed();
        $this->assertSame(0, DB::table('boda_paybill_confirmations')->count());
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());

        // A TransID found only inside another one's value, or logged by another system (a matatu till), is no trace of
        // Safaricom's copy to us; past 48h with none, it is credited once.
        MpesaLog::create(['trans_id' => 'TLNOTANID', 'log' => '{}', 'ip_address' => 'daraja-pull']);
        $book('TLNOTANID', $old)->assertSuccessful();
        $book('TLOLD', $old)->assertSuccessful();
        $book('TLOLD', $old)->expectsOutputToContain('already_kept')->assertFailed();
        $this->assertSame(['completed', 'completed'], BodaCommissionPayment::whereIn('mpesa_receipt', ['TLNOTANID', 'TLOLD'])->pluck('status')->all());
        $this->assertSame(2, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function pull_keeps_every_account_on_our_paybill_after_the_callback_root_moves(): void
    {
        $this->paybillOn();
        config(['boda.commission_payments.callback_root' => 'https://api.new-host.example']);
        $this->assertFalse(CommissionPayments::paybillRegistered('testing'));
        $byCode = ['600000' => [$this->pulled('TLTYPED', now()->subMinutes(30), '0712345678', '50')]];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([null, 'no_rider'], $this->kept('TLTYPED'));
    }

    #[Test]
    public function pull_keeps_every_account_on_an_earlier_paybill_still_listed(): void
    {
        $this->paybillOn();
        $byCode = ['600000' => [], '4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600001', 'boda.commission_payments.brands.testing.previous_paybill_short_codes' => '600000']);
        app(CommissionPayments::class)->recordRegistration('testing', '600001');
        CommissionPayments::recordPullRegistration('testing', '600001');
        $byCode['600000'] = [$this->pulled('TLOLDTYPED', now()->subMinutes(30), '0712345678', '50')];
        $this->travel(20)->minutes();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame([null, 'no_rider'], $this->kept('TLOLDTYPED'));
    }

    #[Test]
    public function a_dismissed_payment_delivered_again_stays_dismissed(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->promptC2b($p, 'TLDISMISSED', ['TransTime' => '']);
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TLDISMISSED'));
        $this->artisan('boda:dismiss-paybill', ['trans_id' => 'TLDISMISSED'])->assertSuccessful();

        // A later copy with its time (replay, Pull) never undoes support's decision.
        $this->promptC2b($p, 'TLDISMISSED');
        $this->assertSame([null, 'dismissed'], $this->kept('TLDISMISSED'));
        $this->assertSame(0, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
        // Support still can.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLDISMISSED', 'rider' => $rider->id])->assertSuccessful();
        $this->assertSame(1, BodaRiderLedgerEntry::where('kind', 'commission_payment')->count());
    }

    #[Test]
    public function the_fee_prompt_callback_is_taken_only_from_safaricom(): void
    {
        config(['services.safaricom.source_ips' => ['196.201.214.200']]);
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->postJson('/api/boda/commission/payments/'.$p->callback_nonce.'/callback', ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm', 'CheckoutRequestID' => $p->rail_reference, 'ResultCode' => 0, 'ResultDesc' => 'x',
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TLFORGED']]]]]])->assertForbidden();
        $this->assertNull($p->refresh()->mpesa_receipt);
    }

    #[Test]
    public function an_empty_pull_answer_over_payments_we_hold_is_blind_so_the_mark_holds_and_support_can_book(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $answer = '1001';
        $rows = [];
        Http::fake(['*pulltransactions/v1/query*' => function (Request $req) use (&$answer, &$rows) {
            if ($rows !== [] && (int) $req['OffSetValue'] === 0) {
                return Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1000', 'ResponseMessage' => 'Success', 'Response' => [$rows]]);
            }

            return $answer === '500' ? Http::response(['ResponseCode' => '500', 'ResponseMessage' => 'Failed to retrieve'], 500)
                : Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found']);
        }]);
        $this->at('2026-12-06 08:00');
        DB::table('boda_pull_shortcodes')->update(['registered_at' => now()->subDay()]);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame('2026-12-06 07:50', $this->pulledTo());

        // A prompt paid at 10:15 is settled on its callback receipt: the window's money sits in the payments table.
        $this->at('2026-12-06 10:14');
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLSTKHELD');
        $this->assertSame('completed', $p->refresh()->status);

        // The keys moved to an app Pull is not registered on: "no records", for a 1001 and for the 500 body alike.
        foreach (['11:00' => '1001', '12:00' => '500'] as $at => $a) {
            $answer = $a;
            $this->at("2026-12-06 {$at}");
            $this->artisan('boda:pull-paybill')->assertFailed();
            $this->assertSame('2026-12-06 07:50', $this->pulledTo(), $a);
        }
        $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.paybill.pull_blind:testing:4123456')->exists());
        $this->assertStringContainsString('no records though we hold payments: 4123456', (string) PlatformAlert::where('event', 'boda.paybill.pull_stale')->value('summary'));

        // A statement payment on the blind code: Pull does not supply it, and it is booked only once Pull can no longer.
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TLLOSTBLIND'])->expectsOutputToContain('pull_blind')->assertFailed();
        $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => 'TLLOSTBLIND', 'amount' => '50', 'short_code' => '4123456',
            'account' => 'BR'.$rider->id, 'paid_at' => '2026-12-06 09:00:00', '--statement-checked' => true])->expectsOutputToContain('within_pull')->assertFailed();

        // Rows again, but without TLSTKHELD we hold: still blind, the mark holds.
        $rows = [$this->pulled('TLOTHERROW', Carbon::parse('2026-12-06 10:30', 'Africa/Nairobi'), '0712345678', '20')];
        $answer = '1001';
        $this->at('2026-12-06 13:00');
        $this->artisan('boda:pull-paybill')->assertFailed();
        $this->assertSame('2026-12-06 07:50', $this->pulledTo());
        $this->assertNotNull(DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('blind_at'));

        // Pull returns all we hold: no longer blind. The held window is read from the mark.
        $rows[] = $this->pulled('TLSTKHELD', Carbon::parse('2026-12-06 10:15', 'Africa/Nairobi'), 'KP'.$p->id, '60');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'pulltransactions/v1/query') && $r['StartDate'] === '2026-12-06 07:50:00' && $r['EndDate'] === '2026-12-06 12:50:00');
        $this->assertSame('2026-12-06 12:50', $this->pulledTo());
        $this->assertNull(DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('blind_at'));

        // Blind again while live C2B still delivers, then past what Safaricom keeps: a gap, so support checks the statement.
        $rows = [];
        $this->c2bOnPromptShortcode();
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLC2BSEEN', 'TransAmount' => '10', 'BusinessShortCode' => '4123456', 'TransTime' => '20261206133000']);
        $this->at('2026-12-06 14:00');
        $this->artisan('boda:pull-paybill')->assertFailed();
        $this->at('2026-12-08 15:00');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame('2026-12-06 12:50', Carbon::parse((string) DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('gap_from'), 'UTC')
            ->setTimezone('Africa/Nairobi')->format('Y-m-d H:i'));
        $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.paybill.pull_gap:testing:4123456')->exists());
    }

    #[Test]
    public function re_registering_a_lost_or_rekeyed_pull_registration_leaves_the_uncovered_window_as_a_gap(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $gapFrom = fn (): ?string => ($g = DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('gap_from')) === null ? null
            : Carbon::parse((string) $g, 'UTC')->setTimezone('Africa/Nairobi')->format('Y-m-d H:i');
        foreach (['rekeyed' => 'ck-k2', 'blind' => null] as $case => $key) {
            $this->at($case === 'rekeyed' ? '2026-12-06 08:00' : '2026-12-09 08:00');
            DB::table('boda_pull_shortcodes')->update(['registered_at' => now()->subDays(3), 'gap_from' => null, 'gap_to' => null, 'blind_at' => null,
                'app_key_hash' => hash('sha256', 'ck'), 'pulled_to' => now()->subHour()]);
            config(['boda.commission_payments.brands.testing.consumer_key' => 'ck']);
            $byCode = ['4123456' => []];
            $this->pullOn($byCode);
            Http::fake(['*pulltransactions/v1/register*' => Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1001', 'ResponseStatus' => 'Shortcode already registered'])]);
            $this->artisan('boda:pull-paybill')->assertSuccessful();
            $mark = $this->pulledTo();

            // The registration is lost (or the keys move to another app); a BR payment's confirmation is lost meanwhile.
            $key !== null ? config(['boda.commission_payments.brands.testing.consumer_key' => $key])
                : DB::table('boda_pull_shortcodes')->update(['blind_at' => now()]);
            $this->travel(6)->hours();
            $this->artisan('boda:pull-paybill', ['--register' => true, '--nominated' => '0712345678'])->assertSuccessful();
            $this->assertSame($mark, $gapFrom(), $case);

            // Pull now returns only what came after the new registration: the gap stays until support closes it.
            $byCode['4123456'] = [$this->pulled('TLAFTER'.strtoupper($case), now()->addMinutes(5), 'BR'.$rider->id, '10')];
            $this->travel(30)->minutes();
            $this->artisan('boda:pull-paybill')->assertSuccessful();
            $this->assertSame($mark, $gapFrom(), $case);
            $this->assertTrue(PlatformAlert::where('dedupe_key', 'boda.paybill.pull_gap:testing:4123456')->exists());
            $lost = fn () => $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => 'TLLOST'.strtoupper($case), 'amount' => '200', 'short_code' => '4123456',
                'account' => 'BR'.$rider->id, 'paid_at' => $mark.':00', '--statement-checked' => true]);
            $lost()->expectsOutputToContain('within_pull')->assertFailed();
            $this->travel(48)->hours();
            $lost()->assertSuccessful();
        }
        $this->assertSame(2, BodaCommissionPayment::whereIn('mpesa_receipt', ['TLLOSTREKEYED', 'TLLOSTBLIND'])->where('status', 'completed')->count());
    }

    #[Test]
    public function a_payment_safaricom_posted_from_an_address_we_refused_is_never_booked_by_hand(): void
    {
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        // A new Safaricom address not yet listed: its C2B and its prompt callback are refused and kept as they came.
        config(['services.safaricom.source_ips' => ['196.201.214.200']]);
        $from = $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9']);
        $from->postJson('/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation', ['TransactionType' => 'Pay Bill', 'TransID' => 'TLREFUSEDC2B',
            'TransTime' => '20261206101500', 'TransAmount' => '40', 'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR'.$rider->id, 'MSISDN' => '254712345678'])->assertForbidden();
        $from->postJson('/api/boda/commission/payments/'.$p->callback_nonce.'/callback', ['Body' => ['stkCallback' => ['MerchantRequestID' => 'm',
            'CheckoutRequestID' => $p->rail_reference, 'ResultCode' => 0, 'ResultDesc' => 'x',
            'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => 60], ['Name' => 'MpesaReceiptNumber', 'Value' => 'TLREFUSEDSTK']]]]]])->assertForbidden();
        $this->assertSame(2, DB::table('refused_callbacks')->count());
        $this->assertNull($p->refresh()->mpesa_receipt);

        // Past Pull's 48h: payments:replay-refused can still deliver either, so neither is booked by hand.
        $this->travel(3)->days();
        foreach (['TLREFUSEDC2B' => '40', 'TLREFUSEDSTK' => '60'] as $id => $amount) {
            $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => $id, 'amount' => $amount, 'short_code' => '600000', 'account' => 'BR'.$rider->id,
                'paid_at' => now()->subDays(3)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'), '--statement-checked' => true])
                ->expectsOutputToContain('refused_callback')->assertFailed();
        }
        $this->assertSame([0, 0], [DB::table('boda_paybill_confirmations')->count(), BodaRiderLedgerEntry::where('kind', 'commission_payment')->count()]);
    }

    #[Test]
    public function a_pull_registration_counts_only_under_the_daraja_app_it_was_made_with(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(hash('sha256', 'ck'), DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('app_key_hash'));

        // Ops points the brand at another Daraja app: Pull there answers "no records", so nothing counts as covered.
        config(['boda.commission_payments.brands.testing.consumer_key' => 'ck-new-app']);
        $this->assertFalse(CommissionPayments::gateOn('testing'));
        $this->pay($rider, 60)->assertStatus(503)->assertJsonPath('reason', 'mpesa_unavailable');
        $pulls = $this->pullsOf('4123456');
        $this->travel(3)->hours();
        $this->artisan('boda:pull-paybill')->expectsOutputToContain('not registered for Pull: 4123456')->assertFailed();
        $this->assertSame($pulls, $this->pullsOf('4123456'));
        $this->assertStringContainsString('under other Daraja keys', (string) PlatformAlert::where('event', 'boda.paybill.pull_stale')->value('summary'));

        Http::fake(['*pulltransactions/v1/register*' => Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1001', 'ResponseStatus' => 'Shortcode already registered'])]);
        $this->artisan('boda:pull-paybill', ['--register' => true, '--nominated' => '0712345678'])->assertSuccessful();
        $row = DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->first();
        $this->assertSame(hash('sha256', 'ck-new-app'), $row->app_key_hash);
        $this->assertTrue(CommissionPayments::gateOn('testing'));
        $this->pay($rider, 60)->assertStatus(202);

        // A row from before the hash existed is not trusted.
        DB::table('boda_pull_shortcodes')->update(['app_key_hash' => null]);
        $this->assertFalse(CommissionPayments::pullRegistered('testing', '4123456'));
    }

    #[Test]
    public function book_paybill_is_the_same_whatever_state_pull_is_in(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $book = fn (string $id, string $account = 'BR', array $extra = []) => $this->artisan('boda:book-paybill', $extra + ['brand' => 'testing', 'trans_id' => $id,
            'amount' => '20', 'short_code' => '4123456', 'account' => $account === 'BR' ? 'BR'.$rider->id : $account,
            'paid_at' => now()->subHours(50)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'), '--statement-checked' => true]);
        $states = [
            'TLHEALTHY' => ['registered_at' => now()->subDays(3), 'pulled_to' => now()->subMinutes(30), 'blind_at' => null, 'gap_from' => null, 'gap_to' => null],
            'TLSTALE' => ['pulled_to' => now()->subHours(3)],
            'TLBLINDCODE' => ['pulled_to' => now()->subMinutes(30), 'blind_at' => now()],
            'TLINGAP' => ['blind_at' => null, 'gap_from' => now()->subHours(2), 'gap_to' => now()],
            'TLREKEYED' => ['gap_from' => null, 'gap_to' => null, 'app_key_hash' => hash('sha256', 'other-key')],
        ];
        foreach (array_keys($states) as $i => $id) {
            DB::table('boda_pull_shortcodes')->update($states[$id]);
            $book($id, 'BR', ['amount' => (string) (20 + $i)])->assertSuccessful();
        }
        $book('TLTYPEDPHONE', '0712345678', ['--rider' => $rider->id, 'amount' => '30'])->assertSuccessful();
        $this->assertSame(6, BodaCommissionPayment::where('status', 'completed')->count());
    }

    #[Test]
    public function stk_query_refused_outright_alerts_hourly_per_shortcode_without_the_checkout(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCredentials = ['4123456' => 'not-the-passkey'];
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $logs = $this->captureLogs();
        // A rate limit or an expired token is transient: no alert.
        foreach ([[['errorCode' => '500.003.02', 'errorMessage' => 'Spike arrest violation'], 429], [['errorCode' => '404.001.03', 'errorMessage' => 'Invalid Access Token'], 401]] as $err) {
            $this->queryError = $err;
            $this->travel(3)->minutes();
            $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        }
        $this->assertGreaterThan(0, $this->queries);
        $this->assertFalse(PlatformAlert::where('event', 'boda.payment.query_refused')->exists());
        $this->queryError = null;
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->travel(5)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $alert = PlatformAlert::where('dedupe_key', 'boda.payment.query_refused:testing:4123456')->sole();
        $this->assertSame('critical', $alert->severity);
        $this->assertStringContainsString('400.002.02', (string) $alert->summary);
        $this->assertStringNotContainsString((string) $p->rail_reference, (string) $alert->summary.json_encode($alert->data).$logs());
        $this->assertNull($p->refresh()->ledger_id);
    }

    #[Test]
    public function an_empty_pull_answer_never_closes_a_prompt_past_the_lookback(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        DB::table('boda_pull_shortcodes')->update(['registered_at' => now()->subDay()]);
        $this->queryCode = '1037';
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('1037', DB::table('boda_commission_payments')->where('id', $p->id)->value('query_code'));

        // Pull answers "no records" cleanly over p's whole window, healthy, not blind, no gap, every hour.
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->travel(20)->minutes();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->travel(10)->minutes();
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->travel(49)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertNull(DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('blind_at'));
        $asked = $this->queries;
        foreach (range(1, 3) as $i) {
            $this->artisan('boda:settle-commission-payments')->assertSuccessful();
            $this->travel(1)->hours();
        }

        // Neither is closed: both left open, marked, in one deduped per-brand alert, and no longer asked.
        $this->assertSame(['timed_out', 'unanswered'], [$p->refresh()->status, $p->failure]);
        $this->assertSame(['timed_out', 'unanswered'], [$q->refresh()->status, $q->failure]);
        $this->assertSame($asked, $this->queries);
        $unanswered = PlatformAlert::where('event', 'boda.payment.unanswered')->sole();
        $this->assertSame('boda.payment.unanswered:testing', $unanswered->dedupe_key);
        $this->assertSame([(int) $p->id, (int) $q->id], $unanswered->data['payment_ids']);
        $this->assertStringEndsWith('paid past 48h: settle-payment <id> --adjusted --trans-id=<TransID> --statement-checked; absent: --unpaid --statement-checked.', (string) $unanswered->summary);
        $this->assertSame(0, PlatformAlert::where('event', 'like', 'boda.payment.%')->where('dedupe_key', 'like', '%:'.$p->id)->count());

        // Its own KP<id> confirmation still settles it.
        $this->promptC2b($p, 'TL4PLATE');
        $this->assertSame(['completed', 'TL4PLATE'], [$p->refresh()->status, $p->mpesa_receipt]);
    }

    #[Test]
    public function prompts_inside_the_lookback_are_asked_before_dead_ones_past_it_which_are_capped_per_run(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->queryCode = '1037';
        $old = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(5)->minutes();
        $fresh = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        // The dead one has waited longer than the fresh one's second check.
        DB::table('boda_commission_payments')->where('id', $old->id)->update(['created_at' => now()->subHours(50), 'status' => 'timed_out', 'next_check_at' => now()->subHours(2)]);
        DB::table('boda_commission_payments')->where('id', $fresh->id)->update(['status' => 'timed_out', 'checks' => 1, 'next_check_at' => now()->subMinute()]);
        $this->asked = [];
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame([(string) $fresh->rail_reference, (string) $old->rail_reference], $this->asked);
        // Past the lookback without a receipt: asked once, never again.
        $this->asked = [];
        $this->travel(2)->days();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertNotContains((string) $old->rail_reference, $this->asked);
        $this->assertSame('unanswered', $old->refresh()->failure);

        foreach (range(1, 24) as $i) {
            DB::table('boda_commission_payments')->insert(['brand' => 'testing', 'rider_id' => $rider->id, 'amount_cents' => 1000, 'phone' => '254712345678',
                'via' => 'stk', 'status' => 'timed_out', 'short_code' => '4123456', 'rail_reference' => 'ws_CO_dead'.$i, 'callback_nonce' => bin2hex(random_bytes(32)),
                'idempotency_key' => 'dead'.$i, 'checks' => 0, 'created_at' => now()->subHours(60), 'updated_at' => now()->subHours(60)]);
        }
        $this->asked = [];
        $this->travel(2)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertCount(20, array_filter($this->asked, fn (string $c): bool => str_starts_with($c, 'ws_CO_dead')));
    }

    #[Test]
    public function stk_query_refusing_a_checkout_past_the_lookback_raises_no_passkey_alert(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCode = null;
        $this->pay($rider, 60)->assertStatus(202);
        $this->travel(49)->hours();
        $this->queryCredentials = ['4123456' => 'not-the-passkey'];
        $before = $this->queries;
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertGreaterThan($before, $this->queries);
        $this->assertFalse(PlatformAlert::where('event', 'boda.payment.query_refused')->exists());
    }

    #[Test]
    public function stack_traces_never_carry_secrets_nonces_or_phone_numbers(): void
    {
        // The image loads no php.ini: the built-in default keeps call arguments in traces.
        $this->assertMatchesRegularExpression('#echo \'zend\.exception_ignore_args=On\';[^}]*\} > /usr/local/etc/php/conf\.d/hardening\.ini#', (string) file_get_contents(base_path('Dockerfile')));
        $sensitive = [
            [BodaCommissionC2bController::class, 'confirmation', 'secret'], [BodaCommissionC2bController::class, 'validation', 'secret'],
            [BodaCommissionCallbackController::class, '__invoke', 'nonce'],
            [CommissionPayments::class, 'brandForC2bSecret', 'candidate'], [CommissionPayments::class, 'applyCallback', 'nonce'],
            [CommissionPayments::class, 'start', 'phone'], [CommissionPayments::class, 'prompt', 'msisdn'], [CommissionPayments::class, 'noteDelivered', 'deliveredTo'],
            [DarajaClient::class, '__construct', 'consumerKey'], [DarajaClient::class, '__construct', 'consumerSecret'], [DarajaClient::class, '__construct', 'passKey'],
            [DarajaClient::class, 'stkPush', 'msisdn'], [DarajaClient::class, 'stkPush', 'callbackUrl'], [DarajaClient::class, 'stkQuery', 'checkoutRequestId'],
        ];
        foreach ($sensitive as [$class, $method, $name]) {
            $param = collect((new \ReflectionMethod($class, $method))->getParameters())->firstOrFail(fn (\ReflectionParameter $p): bool => $p->getName() === $name);
            $this->assertNotEmpty($param->getAttributes(\SensitiveParameter::class), "{$class}::{$method} \${$name}");
        }

        // Where traces do keep arguments, a cache blip under a prompt logs no phone number.
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $ini = [ini_get('zend.exception_ignore_args'), ini_get('zend.exception_string_param_max_len')];
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '15');
        Cache::shouldReceive('remember')->andReturnUsing(fn () => throw new \RuntimeException('cache down'));
        try {
            app(CommissionPayments::class)->start($rider, 60, '0712345678', 'trace-key');
            $this->fail('the cache error should surface');
        } catch (\RuntimeException $e) {
            $trace = $e->getTraceAsString();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ini[0]);
            ini_set('zend.exception_string_param_max_len', (string) $ini[1]);
        }
        $this->assertStringContainsString('SensitiveParameterValue', $trace);
        $this->assertStringNotContainsString('712345678', $trace);
    }

    #[Test]
    public function a_repeated_alert_with_a_long_summary_is_still_recorded(): void
    {
        $event = fn (): PlatformEvent => new PlatformEvent(event: 'boda.test.long', severity: 'high', class: 'alert', title: 't', summary: str_repeat('s', 400),
            dedupeKey: 'boda.test.long', windowMinutes: 60);
        app(PlatformNotifier::class)->dispatch($event());
        app(PlatformNotifier::class)->dispatch($event());
        $this->assertSame(2, PlatformAlert::where('dedupe_key', 'boda.test.long')->value('count'));
    }

    #[Test]
    public function support_asking_pull_for_one_payment_never_clears_the_blind_mark(): void
    {
        DB::table('boda_pull_shortcodes')->update(['registered_at' => now()->subDay(), 'pulled_to' => now()->subMinutes(30), 'blind_at' => now()]);
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:ingest-paybill', ['brand' => 'testing', 'trans_id' => 'TLASKED', '--hours' => 1])->assertFailed();
        $this->assertNotNull(DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('blind_at'));
        // An empty window holding nothing of ours proves nothing: the mark stays, re-alerted daily (alerts only).
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertNotNull(DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('blind_at'));
        $this->travel(25)->hours();
        DB::table('boda_pull_shortcodes')->update(['pulled_to' => now()->subMinutes(30)]);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(2, PlatformAlert::where('dedupe_key', 'boda.paybill.pull_blind:testing:4123456')->count());
        // The scheduled pull returning what we hold clears it.
        DB::table('boda_paybill_confirmations')->insert(['brand' => 'testing', 'reason' => 'no_rider', 'trans_id' => 'TLHELD', 'account' => 'X', 'amount_cents' => 100,
            'short_code' => '4123456', 'paid_at' => now()->subMinutes(40), 'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $byCode['4123456'] = [$this->pulled('TLHELD', now()->subMinutes(40), 'X', '1')];
        $this->travel(1)->hours();
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertNull(DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->value('blind_at'));
    }

    #[Test]
    public function closing_a_pull_gap_clears_only_the_window_support_checked(): void
    {
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        // Pull stops answering, its mark stuck 60h back: each run widens the gap's end.
        DB::table('boda_pull_shortcodes')->update(['pulled_to' => now()->subHours(60)]);
        $byCode['4123456'] = null;
        $this->artisan('boda:pull-paybill')->assertFailed();
        $alerted = $this->gapTo('4123456');
        $from = Carbon::parse((string) DB::table('boda_pull_shortcodes')->value('gap_from'), 'UTC');
        $this->travel(11)->hours();
        $this->artisan('boda:pull-paybill')->assertFailed();
        $close = fn (array $o) => $this->artisan('boda:close-pull-gap', ['brand' => 'testing', 'short_code' => '4123456'] + $o);

        // Only the alert's own timestamps: a bare (zone-less) time, a relative one or a future one changes nothing.
        $close([])->assertExitCode(2);
        $close(['--checked-to' => Carbon::parse($alerted)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s')])->assertExitCode(2);
        $close(['--checked-to' => 'now'])->assertExitCode(2);
        $close(['--checked-to' => now()->addHour()->toIso8601String()])->assertExitCode(2);
        $this->assertSame([$from->toIso8601String(), Carbon::parse($alerted)->addHours(11)->toIso8601String()],
            [Carbon::parse((string) DB::table('boda_pull_shortcodes')->value('gap_from'), 'UTC')->toIso8601String(), $this->gapTo('4123456')]);
        // Support checked what the alert said: the gap narrows to what grew since, still open.
        $close(['--checked-to' => $alerted])->expectsOutputToContain('narrowed')->assertFailed();
        $gap = DB::table('boda_pull_shortcodes')->first();
        $this->assertSame([$alerted, Carbon::parse($alerted)->addHours(11)->toIso8601String()],
            [Carbon::parse((string) $gap->gap_from, 'UTC')->toIso8601String(), $this->gapTo('4123456')]);
        // A check that began after the gap's start clears nothing.
        $close(['--checked-from' => Carbon::parse($alerted)->addHour()->toIso8601String(), '--checked-to' => $this->gapTo('4123456')])
            ->expectsOutputToContain('not closed')->assertFailed();
        $this->assertNotNull(DB::table('boda_pull_shortcodes')->value('gap_from'));

        // Re-registering a blind code widens it to now: the earlier check still leaves that open.
        DB::table('boda_pull_shortcodes')->update(['blind_at' => now()]);
        $before = $this->gapTo('4123456');
        CommissionPayments::recordPullRegistration('testing', '4123456');
        $close(['--checked-to' => $before])->expectsOutputToContain('narrowed')->assertFailed();
        $this->assertSame(now()->toIso8601String(), $this->gapTo('4123456'));
        $close(['--checked-from' => $from->toIso8601String(), '--checked-to' => $this->gapTo('4123456')])->assertSuccessful();
        $this->assertNull(DB::table('boda_pull_shortcodes')->value('gap_from'));
    }

    #[Test]
    public function a_relayed_callback_with_c2b_fields_in_its_query_string_is_never_kept_or_credited(): void
    {
        $this->paybillOn();
        config(['services.safaricom.source_ips' => ['127.0.0.1']]);
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $q = fn (string $id): string => '?'.http_build_query(['TransID' => $id, 'TransTime' => $this->transTime(now()), 'TransAmount' => '100',
            'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR'.$rider->id, 'TransactionType' => 'Pay Bill']);
        $url = fn (string $secret): string => '/api/boda/commission/c2b/'.$secret.'/confirmation';

        // Another tenant's STK callback relayed to an unknown URL of ours, and a balance result to the real one.
        $this->postJson($url(str_repeat('z', 40)).$q('TLFAKE01'), ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'ws_CO_x', 'ResultCode' => 1032]]])->assertOk();
        $this->postJson($url(self::C2B_SECRET).$q('TLFAKE02'), ['Result' => ['ResultType' => 0, 'ResultCode' => 0, 'TransactionID' => 'X']])->assertOk();
        // A query string on a whole body, and a body short of its own shortcode.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLFAKE03']);
        $this->postJson($url(self::C2B_SECRET).'?x=1', ['TransID' => 'TLFAKE04', 'TransAmount' => '100', 'BusinessShortCode' => '600000', 'BillRefNumber' => 'BR'.$rider->id])->assertOk();
        $this->postJson($url(self::C2B_SECRET), ['TransID' => 'TLFAKE05', 'TransAmount' => '100', 'BillRefNumber' => 'BR'.$rider->id])->assertOk();

        $this->assertSame(['TLFAKE03'], DB::table('boda_paybill_confirmations')->pluck('trans_id')->all());
        $this->assertSame(['TLFAKE03'], MpesaLog::where('ip_address', 'like', 'boda-c2b:%')->pluck('trans_id')->all());
        $this->assertSame(['TLFAKE03'], BodaCommissionPayment::whereNotNull('ledger_id')->pluck('mpesa_receipt')->all());
        $this->assertFalse(PlatformAlert::where('event', 'boda.paybill.unknown_url')->exists());
    }

    #[Test]
    public function a_dropped_paybills_post_on_a_rotated_url_is_kept_and_matchable_once_checked(): void
    {
        $this->paybillOn();
        config(['services.safaricom.source_ips' => ['127.0.0.1']]);
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        // Moved to a new Paybill with a new secret; neither the old code nor the old secret listed.
        config(['boda.commission_payments.brands.testing.paybill_short_code' => '600001',
            'boda.commission_payments.brands.testing.c2b_secret' => 'c2bRotatedSecretForTests_0123456789abcdef']);
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLSTALE', 'TransAmount' => '70']);
        $this->assertSame(['', 'unknown_url'], $this->kept('TLSTALE', ['brand', 'reason']));
        $this->assertTrue(PlatformAlert::where('event', 'boda.paybill.unknown_url')->exists());
        $this->assertStringContainsString('statement', (string) PlatformAlert::where('event', 'boda.paybill.unknown_url')->value('summary'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLSTALE', 'rider' => $rider->id])->assertFailed();
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLSTALE', 'rider' => $rider->id, '--statement-checked' => true])->assertSuccessful();
        $this->assertSame(['testing', 'completed'], [($p = BodaCommissionPayment::where('mpesa_receipt', 'TLSTALE')->sole())->brand, $p->status]);
        // A code no brand ever had is still another merchant's: not kept.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLELSE', 'BusinessShortCode' => '777777']);
        $this->assertSame([], $this->kept('TLELSE'));
    }

    #[Test]
    public function payments_pull_recorded_without_a_time_never_make_a_covered_code_blind(): void
    {
        $this->at('2026-12-06 06:00');
        DB::table('boda_pull_shortcodes')->delete();
        CommissionPayments::recordPullRegistration('testing', '4123456');
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 5000);
        // Live C2B down: Pull is the only feed, and nothing we hold tells its clock.
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = $this->pulled('TLONLY'.$i, Carbon::parse('2026-12-06 07:00', 'Africa/Nairobi')->addMinutes(7 * $i), 'BR'.$rider->id, '10');
        }
        Http::fake(['*pulltransactions/v1/query*' => function (Request $req) use ($rows) {
            $from = Carbon::parse((string) $req['StartDate'], 'Africa/Nairobi');
            $to = Carbon::parse((string) $req['EndDate'], 'Africa/Nairobi');
            $in = (string) $req['ShortCode'] === '600000' && (int) $req['OffSetValue'] === 0
                ? array_values(array_filter($rows, fn (array $r): bool => Carbon::parse(rtrim($r['trxDate'], 'Z'), 'Africa/Nairobi')->betweenIncluded($from, $to))) : [];

            return $in === [] ? Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found'])
                : Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1000', 'ResponseMessage' => 'Success', 'Response' => [$in]]);
        }]);
        for ($h = 7; $h <= 13; $h++) {
            $this->at("2026-12-06 {$h}:25");
            $this->artisan('boda:pull-paybill')->assertSuccessful();
            $this->assertNull(DB::table('boda_pull_shortcodes')->where('short_code', '600000')->value('blind_at'), "blind at {$h}:25");
        }
        $this->assertFalse(PlatformAlert::where('event', 'boda.paybill.pull_blind')->exists());
        $this->assertGreaterThan(40, BodaCommissionPayment::whereNotNull('ledger_id')->count());
        // No made-up time: settled without Safaricom's, the rider's breakdown still shows when it settled.
        $p = BodaCommissionPayment::whereNotNull('ledger_id')->orderBy('id')->firstOrFail();
        $this->assertSame([null, true], [$p->paid_at, $p->completed_at !== null]);
        // Safaricom's own copy arriving late supplies the time, to the kept row and its payment.
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => (string) $p->mpesa_receipt, 'TransAmount' => '10', 'TransTime' => '20261206070000']);
        $this->assertSame('2026-12-06T04:00:00+00:00', $p->refresh()->paid_at?->toIso8601String());
        $this->assertNotNull(DB::table('boda_paybill_confirmations')->where('trans_id', $p->mpesa_receipt)->value('paid_at'));
        $this->assertSame(1, BodaRiderLedgerEntry::where('reference', 'commission_payment:'.$p->id)->count());
    }

    #[Test]
    public function a_pull_registration_and_its_gap_commit_together(): void
    {
        DB::table('boda_pull_shortcodes')->update(['pulled_to' => now()->subHours(3), 'blind_at' => now()->subHour()]);
        $fail = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
            if ($fail && str_contains($sql, 'update') && str_contains($sql, '"gap_from"')) {
                throw new \RuntimeException('connection lost');
            }
        });
        try {
            CommissionPayments::recordPullRegistration('testing', '4123456');
            $this->fail('expected the gap write to fail');
        } catch (\RuntimeException) {
        }
        // Nothing stored: still blind, never read as a fresh healthy registration without its gap.
        $row = DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->first();
        $this->assertSame([true, null], [$row->blind_at !== null, $row->gap_from]);
        $fail = false;
        CommissionPayments::recordPullRegistration('testing', '4123456');
        $row = DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->first();
        $this->assertSame([null, now()->subHours(3)->toIso8601String()], [$row->blind_at, Carbon::parse((string) $row->gap_from, 'UTC')->toIso8601String()]);
    }

    #[Test]
    public function a_query_error_is_reported_without_its_bindings(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logged): void {
            $logged[] = $m->message.' '.json_encode($m->context);
        });
        report(new QueryException('pgsql', 'insert into "boda_commission_payments" ("phone", "callback_nonce") values (?, ?)', ['254712345678', 'nonce-abc123'],
            new \PDOException('SQLSTATE[23505]: Unique violation: DETAIL: Key (phone)=(254712345678) already exists.')));
        $all = implode("\n", $logged);
        $this->assertStringContainsString('boda_commission_payments', $all);
        $this->assertStringNotContainsString('712345678', $all);
        $this->assertStringNotContainsString('nonce-abc123', $all);
    }

    #[Test]
    public function a_settlement_without_safaricoms_time_stores_none(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->assertStatus(202)->json('payment.id'));
        $body = ['Body' => ['stkCallback' => ['MerchantRequestID' => 'm', 'CheckoutRequestID' => $p->rail_reference, 'ResultCode' => 0,
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TLNODATE']]]]]];
        $this->postJson('/api/boda/commission/payments/'.$p->callback_nonce.'/callback', $body)->assertOk();
        $this->assertSame(['completed', 'TLNODATE', null], [$p->refresh()->status, $p->mpesa_receipt, $p->paid_at]);

        // Settled on stkQuery alone: no time either.
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $this->travel(5)->minutes();
        $this->artisan('boda:settle-payment', ['id' => $q->id])->assertSuccessful();
        $this->assertSame(['completed', null], [$q->refresh()->status, $q->paid_at]);
    }

    #[Test]
    public function the_stk_callback_reads_only_its_json_body(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 100)->assertStatus(202)->json('payment.id'));
        $query = http_build_query(['Body' => ['stkCallback' => ['CheckoutRequestID' => $p->rail_reference, 'ResultCode' => 0,
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TLQUERY']]]]]]);
        $this->postJson('/api/boda/commission/payments/'.$p->callback_nonce.'/callback?'.$query, [])->assertOk();
        $this->assertSame([null, null], [$p->refresh()->mpesa_receipt, $p->ledger_id]);
    }

    #[Test]
    public function a_kp_payment_kept_apart_from_a_prompt_whose_own_transaction_is_unknown_is_not_matched_whatever_the_amount(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $this->travel(1)->days();
        // Paid, callback lost, settled on stkQuery alone: its own transaction is unknown.
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', null], [$p->refresh()->status, $p->mpesa_receipt]);
        // Safaricom's copies kept for support (KP<id> paid later, or another amount).
        $keep = fn (string $id, int $cents, string $account) => DB::table('boda_paybill_confirmations')->insert(['brand' => 'testing', 'reason' => 'prompt_mismatch',
            'trans_id' => $id, 'account' => $account, 'amount_cents' => $cents, 'short_code' => '4123456', 'paid_at' => now(), 'payload' => '{}',
            'created_at' => now(), 'updated_at' => now()]);
        $match = fn (string $id, array $extra = []) => $this->artisan('boda:match-paybill', $extra + ['trans_id' => $id, 'rider' => $rider->id]);

        // 600 for 60, or as new: refused, the prompt named.
        $keep('TLX0', 60000, 'KP'.$p->id);
        $keep('TLX1', 6000, 'KP'.$p->id);
        $match('TLX0')->expectsOutputToContain('prompt_receipt_unknown: prompt(s) '.$p->id)->assertFailed();
        $match('TLX1', ['--as-new' => true])->expectsOutputToContain('prompt_receipt_unknown')->assertFailed();
        $this->assertSame(1, $this->credits());
        // Its own amount, it lands on its prompt as the receipt: no second credit.
        $match('TLX1')->assertSuccessful();
        $this->assertSame(['completed', 'TLX1'], [$p->refresh()->status, $p->mpesa_receipt]);
        $this->assertSame(1, $this->credits());

        // Another of the rider's prompts left open without a final answer blocks a KP payment apart on that code,
        // whatever prompt id it names; support closes it from the statement, then the match goes through.
        $this->queryCode = null;
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 50)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $keep('TLX2', 7500, 'KP'.$p->id);
        $match('TLX2')->expectsOutputToContain('prompt(s) '.$q->id)->assertFailed();
        $this->artisan('boda:settle-payment', ['id' => $q->id, '--unpaid' => true])->assertExitCode(2);
        $this->artisan('boda:settle-payment', ['id' => $q->id, '--unpaid' => true, '--statement-checked' => true])->assertSuccessful();
        $this->assertSame(['failed', 'statement_unpaid'], [$q->refresh()->status, $q->failure]);
        $this->getJson(self::API.'/commission/payments/'.$q->id)->assertJsonPath('payment.failure', 'other');
        $match('TLX2')->assertSuccessful();
        $this->assertSame(2, $this->credits());
        $this->assertSame('match', BodaCommissionPayment::where('mpesa_receipt', 'TLX2')->value('manual'));

        // A closed prompt's own C2B still settles it.
        $this->c2bOnPromptShortcode();
        $this->promptC2b($q, 'TLQOWN');
        $this->assertSame(['completed', 'TLQOWN', null], [$q->refresh()->status, $q->mpesa_receipt, $q->manual]);
    }

    #[Test]
    public function a_late_callback_proving_a_double_credit_is_alerted_and_the_booking_reversed(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 300);
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', null], [$p->refresh()->status, $p->mpesa_receipt]);
        // Past Pull's 48h support books the prompt's own transaction under a BR account typed wrong: a second credit.
        $paid = now()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s');
        $this->travel(49)->hours();
        $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => 'TLDOUBLE', 'amount' => '60', 'short_code' => '4123456',
            'account' => 'BR'.$rider->id, 'paid_at' => $paid, '--statement-checked' => true])->assertSuccessful();
        $this->assertSame(2, $this->credits());

        $this->daraja($p, '0', 'TLDOUBLE');
        $alert = PlatformAlert::where('event', 'boda.payment.double_credit')->sole();
        $this->assertSame(['critical', 'boda.payment.double_credit:'.$p->id], [$alert->severity, $alert->dedupe_key]);
        $booked = BodaCommissionPayment::where('mpesa_receipt', 'TLDOUBLE')->sole();
        $this->assertSame((int) $booked->id, $alert->data['other_payment_id']);
        $this->assertNull($p->refresh()->mpesa_receipt);

        // Support reverses the booking: one -60 adjustment, once; a credit Safaricom's copy or stkQuery made is never reversed here.
        $this->artisan('boda:reverse-fee-credit', ['payment' => $booked->id])->assertExitCode(2);
        $this->artisan('boda:reverse-fee-credit', ['payment' => $p->id, '--reason' => 'x'])->expectsOutputToContain('not_manual')->assertFailed();
        $balance = app(RiderLedger::class)->balance((int) $rider->id);
        $this->artisan('boda:reverse-fee-credit', ['payment' => $booked->id, '--reason' => 'prompt 1 own transaction booked as BR'])->assertSuccessful();
        $this->artisan('boda:reverse-fee-credit', ['payment' => $booked->id, '--reason' => 'again'])->expectsOutputToContain('already_reversed')->assertFailed();
        $this->assertSame($balance - 60.0, app(RiderLedger::class)->balance((int) $rider->id));
        $entry = BodaRiderLedgerEntry::where('reference', 'commission_payment:'.$booked->id.':reversal')->sole();
        $this->assertSame(['adjustment', -60.0, 'reversal of fee payment '.$booked->id], [$entry->kind, $entry->amount, $entry->note]);
        $this->assertSame(['completed', 'TLDOUBLE'], [$booked->refresh()->status, $booked->mpesa_receipt]);
        $audit = DB::table('audit_logs')->where('action', 'boda.fee_credit.reversed')->sole();
        $this->assertSame((string) $booked->id, $audit->subject_id);
        $this->assertStringContainsString('booked as BR', (string) $audit->data);
    }

    #[Test]
    public function the_daily_fee_reconciliation_counts_yesterday_per_shortcode_with_no_payer_data(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 500);
        // Nairobi 2026-12-06: 00:30 is still 12-05 in UTC; 23:50 is 20:50 UTC on the 6th. 12-07 00:10 is the next day.
        foreach (['TLR1' => ['2026-12-06 00:30:00', '50'], 'TLR2' => ['2026-12-06 23:50:00', '70'], 'TLR3' => ['2026-12-07 00:10:00', '90'],
            'TLR4' => ['2026-12-05 23:59:00', '30']] as $id => [$at, $amount]) {
            $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => $id, 'TransAmount' => $amount, 'BusinessShortCode' => '4123456',
                'TransTime' => Carbon::parse($at, 'Africa/Nairobi')->format('YmdHis')]);
        }
        $this->c2b(['BillRefNumber' => '0712345678', 'TransID' => 'TLKEPT', 'TransAmount' => '20', 'BusinessShortCode' => '4123456', 'TransTime' => '20261206120000']);
        $this->queryCode = null;
        $this->pay($rider, 60)->assertStatus(202);
        DB::table('boda_commission_payments')->where('via', 'stk')->update(['status' => 'timed_out', 'failure' => 'unanswered']);

        $this->at('2026-12-07 08:15');
        $this->artisan('boda:fee-reconciliation')->assertSuccessful();
        $alert = PlatformAlert::where('event', 'boda.fee_reconciliation')->where('brand', 'testing')->sole();
        $this->assertSame(['testing', 'high', 'boda.fee_reconciliation:testing:2026-12-06'], [$alert->brand, $alert->severity, $alert->dedupe_key]);
        $this->assertSame(['4123456' => ['count' => 2, 'kes' => 120, 'without_receipt' => 0]], $alert->data['credited']);
        $this->assertSame(['no_rider' => 1], $alert->data['kept']);
        $this->assertSame(['unanswered' => 1], $alert->data['open_prompts']);
        $this->assertStringContainsString('4123456: 2 = KES 120', (string) $alert->summary);
        $dump = json_encode($alert->toArray());
        foreach (['TLR1', 'TLR2', 'TLKEPT', '0712345678', '254712345678', 'BR'.$rider->id] as $private) {
            $this->assertStringNotContainsString($private, $dump);
        }
        // Another day asked for by support; run twice, one alert per day.
        $this->artisan('boda:fee-reconciliation', ['--date' => '2026-12-05'])->assertSuccessful();
        $this->artisan('boda:fee-reconciliation', ['--date' => '2026-12-05'])->assertSuccessful();
        $this->assertSame(['4123456' => ['count' => 1, 'kes' => 30, 'without_receipt' => 0]],
            PlatformAlert::where('dedupe_key', 'boda.fee_reconciliation:testing:2026-12-05')->sole()->data['credited']);
        $this->artisan('boda:fee-reconciliation', ['--date' => 'yesterday'])->assertExitCode(2);

        $this->app->make(Kernel::class);
        $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'boda:fee-reconciliation'));
        $this->assertSame(['15 8 * * *', 'Africa/Nairobi', true, true], [$event->expression, $event->timezone, $event->onOneServer, $event->withoutOverlapping]);
    }

    #[Test]
    public function the_daily_fee_reconciliation_lists_each_credit_support_made_and_each_reversal(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 500);
        $this->at('2026-12-06 10:00');
        // Booked on the 6th for a payment of the 3rd; matched by support; Safaricom's own, not listed.
        $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => 'TLBOOK1', 'amount' => '40', 'short_code' => '4123456',
            'account' => 'BR'.$rider->id, 'paid_at' => '2026-12-03 09:15:00', '--statement-checked' => true])->assertSuccessful();
        $this->c2b(['BillRefNumber' => '0712345678', 'TransID' => 'TLMATCH1', 'TransAmount' => '30', 'BusinessShortCode' => '4123456', 'TransTime' => '20261206093000']);
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLMATCH1', 'rider' => $rider->id, '--statement-checked' => true])->assertSuccessful();
        $this->c2b(['BillRefNumber' => 'BR'.$rider->id, 'TransID' => 'TLAUTO', 'TransAmount' => '20', 'BusinessShortCode' => '4123456', 'TransTime' => '20261206094000']);
        $booked = BodaCommissionPayment::where('mpesa_receipt', 'TLBOOK1')->sole();
        $matched = BodaCommissionPayment::where('mpesa_receipt', 'TLMATCH1')->sole();
        $this->artisan('boda:reverse-fee-credit', ['payment' => $booked->id, '--reason' => 'typed wrong'])->assertSuccessful();

        $this->at('2026-12-07 08:15');
        $booked->refresh();
        $this->artisan('boda:fee-reconciliation')
            ->expectsOutputToContain("by support: TLBOOK1 KES 40 on 4123456 rider {$rider->id} paid 2026-12-03 09:15:00 (book, payment {$booked->id})")
            ->expectsOutputToContain("by support: TLMATCH1 KES 30 on 4123456 rider {$rider->id} paid 2026-12-06 09:30:00 (match --statement-checked, payment {$matched->id})")
            ->expectsOutputToContain("reversed: TLBOOK1 KES 40 rider {$rider->id} (payment {$booked->id})")->assertSuccessful();
        $alert = PlatformAlert::where('event', 'boda.fee_reconciliation')->where('brand', 'testing')->sole();
        $line = fn (BodaCommissionPayment $p, string $id, int $kes, string $paid): array => ['payment_id' => (int) $p->id, 'trans_id' => $id, 'kes' => $kes,
            'short_code' => '4123456', 'rider_id' => (int) $rider->id, 'paid_at' => $paid];
        $this->assertSame([$line($booked, 'TLBOOK1', 40, '2026-12-03 09:15:00') + ['by' => 'book'],
            $line($matched, 'TLMATCH1', 30, '2026-12-06 09:30:00') + ['by' => 'match --statement-checked']], $alert->data['manual']);
        $this->assertSame([$line($booked, 'TLBOOK1', 40, '2026-12-03 09:15:00')], $alert->data['reversed']);
        $this->assertSame('high', $alert->severity);
        $this->assertStringContainsString('Credited by support 2, reversed 1', (string) $alert->summary);
        $this->assertStringNotContainsString('TLAUTO', json_encode($alert->data));
        $dump = json_encode($alert->toArray());
        foreach (['0712345678', '254712345678', 'BR'.$rider->id, 'typed wrong'] as $private) {
            $this->assertStringNotContainsString($private, $dump);
        }
        // Listed on the day support credited it, not the day it was paid.
        $this->artisan('boda:fee-reconciliation', ['--date' => '2026-12-03'])->assertSuccessful();
        $this->assertSame([], PlatformAlert::where('dedupe_key', 'boda.fee_reconciliation:testing:2026-12-03')->sole()->data['manual']);
    }

    #[Test]
    public function a_pull_gap_after_a_long_outage_reaches_the_hour_pull_is_not_trusted_for(): void
    {
        $byCode = ['4123456' => []];
        $this->pullOn($byCode);
        DB::table('boda_pull_shortcodes')->update(['pulled_to' => now()->subHours(50)]);
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame(now()->subHours(47)->toIso8601String(), $this->gapTo('4123456'));
    }

    private function credits(): int
    {
        return BodaRiderLedgerEntry::where('kind', 'commission_payment')->count();
    }

    #[Test]
    public function a_blind_code_is_never_counted_pulled_by_a_window_holding_nothing_so_register_opens_the_blind_spell_as_a_gap(): void
    {
        DB::table('boda_pull_shortcodes')->delete();
        $this->at('2026-12-05 08:00');
        CommissionPayments::recordPullRegistration('testing', '4123456');
        $rows = [];
        Http::fake(['*pulltransactions/v1/query*' => function (Request $req) use (&$rows) {
            return $rows !== [] && (int) $req['OffSetValue'] === 0
                ? Http::response(['ResponseRefID' => 'r', 'ResponseCode' => '1000', 'ResponseMessage' => 'Success', 'Response' => [$rows]])
                : Http::response(['ResponseCode' => '1001', 'ResponseMessage' => 'No records found']);
        }]);
        $rider = $this->makeRider();
        BodaCommissionPayment::create(['brand' => 'testing', 'rider_id' => $rider->id, 'amount_cents' => 5000, 'phone' => '254712345678', 'via' => 'stk',
            'status' => 'completed', 'short_code' => '4123456', 'mpesa_receipt' => 'TLHELD1', 'paid_at' => Carbon::parse('2026-12-06 09:30', 'Africa/Nairobi')->utc(),
            'callback_nonce' => str_repeat('a', 64), 'idempotency_key' => 'k1']);
        $rows = [['transactionId' => 'TLHELD1', 'trxDate' => '2026-12-06T09:30:00', 'msisdn' => '2547****678', 'transactiontype' => 'c2b-pay-bill-debit', 'billreference' => 'KP1', 'amount' => '50']];
        $state = fn (): object => DB::table('boda_pull_shortcodes')->where('short_code', '4123456')->first();

        $this->at('2026-12-06 10:00');
        $this->artisan('boda:pull-paybill')->assertSuccessful();
        $this->assertSame('2026-12-06 06:50:00', (string) $state()->pulled_to);
        // Pull goes ineffective: blind, and later windows hold nothing of ours, which never clears it nor moves pulled_to.
        $rows = [];
        foreach (['11:00', '12:00', '13:00', '14:00'] as $t) {
            $this->at("2026-12-06 {$t}");
            $this->artisan('boda:pull-paybill')->run();
        }
        $this->assertNotNull($state()->blind_at);
        $this->assertSame('2026-12-06 06:50:00', (string) $state()->pulled_to);
        CommissionPayments::recordPullRegistration('testing', '4123456');
        $this->assertSame(['2026-12-06 06:50:00', '2026-12-06 11:00:00'], [(string) $state()->gap_from, (string) $state()->gap_to]);
    }

    #[Test]
    public function only_a_refused_post_a_replay_would_deliver_as_safaricoms_copy_stops_a_booking_and_the_amount_is_the_statements(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 900);
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 70)->assertStatus(202)->json('payment.id'));
        $this->daraja($q, '0', 'TLHELDQ');
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $stk = fn (string $receipt, ?string $checkout = null, int $code = 0): array => ['Body' => ['stkCallback' => ['MerchantRequestID' => 'm',
            'CheckoutRequestID' => $checkout ?? $p->rail_reference, 'ResultCode' => $code, 'ResultDesc' => 'x',
            'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => 60], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt]]]]]];
        $c2bBody = fn (string $id, array $over = []): array => $over + ['TransactionType' => 'Pay Bill', 'TransID' => $id, 'TransTime' => '20261206101500',
            'TransAmount' => '5000', 'BusinessShortCode' => '4123456', 'BillRefNumber' => 'BR'.$rider->id];
        // Anyone, from any address, through the real middleware: a guessed secret or nonce is kept as refused, and proves nothing.
        config(['services.safaricom.source_ips' => ['196.201.214.200']]);
        $from = $this->withServerVariables(['REMOTE_ADDR' => '10.6.6.6']);
        $from->postJson('/api/boda/commission/c2b/'.str_repeat('g', 40).'/confirmation', $c2bBody('TLGUESSED'))->assertForbidden();
        $from->postJson('/api/boda/commission/payments/'.str_repeat('ab', 32).'/callback', $stk('TLNONCE'))->assertForbidden();
        $from->postJson('/api/boda/commission/c2b/'.self::C2B_SECRET.'/validation', $c2bBody('TLVALIDATION'))->assertForbidden();
        $this->assertSame(3, DB::table('refused_callbacks')->count());
        $row = fn (string $path, array $body, array $over = []) => DB::table('refused_callbacks')->insertGetId($over + ['source' => 'safaricom', 'ip' => '10.6.6.6',
            'method' => 'POST', 'path' => $path, 'body' => json_encode($body), 'created_at' => now(), 'updated_at' => now()]);
        $c2bPath = '/api/boda/commission/c2b/'.self::C2B_SECRET.'/confirmation';
        $row($c2bPath, $c2bBody('TLREPLAYED'), ['replayed_at' => now(), 'replay_note' => 'accepted']);
        $row($c2bPath, $c2bBody('TLFOREIGN', ['BusinessShortCode' => '174379']));
        $row($c2bPath, $c2bBody('TLNAMEDONLY', ['TransID' => 'TLOTHER1', 'BillRefNumber' => 'TLNAMEDONLY']));
        $row($c2bPath.'?x=1', $c2bBody('TLQUERY'));
        $row($c2bPath, $c2bBody('TLNOAMOUNT', ['TransAmount' => '0']));
        $nonce = '/api/boda/commission/payments/'.$p->callback_nonce.'/callback';
        $row($nonce, $stk('TLCHECKOUT', 'ws_CO_other'));
        $row($nonce, $stk('TLFAILEDCB', null, 1032));
        $row('/api/boda/commission/payments/'.$q->callback_nonce.'/callback', $stk('TLHELDQ', $q->rail_reference));
        // Deliverable: Safaricom's copy on our secret for our shortcode, or on a real prompt's nonce and checkout.
        $realC2b = $row($c2bPath, $c2bBody('TLREALC2B'));
        $realStk = $row(ltrim($nonce, '/'), $stk('TLREALSTK'));

        $this->travel(3)->days();
        $book = fn (string $id) => $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => $id, 'amount' => '50', 'short_code' => '4123456',
            'account' => 'BR'.$rider->id, 'paid_at' => now()->subDays(3)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'), '--statement-checked' => true]);
        $book('TLREALC2B')->expectsOutputToContain("refused_callbacks {$realC2b} from 10.6.6.6). Never replay it to credit: only once Safaricom confirms")->assertFailed();
        $book('TLREALSTK')->expectsOutputToContain("refused_callbacks {$realStk} from 10.6.6.6")->assertFailed();
        // The prompt already holds it: delivered, so the receipt says so, not the refused row.
        $book('TLHELDQ')->expectsOutputToContain('already_paid')->assertFailed();
        $ids = ['TLGUESSED', 'TLNONCE', 'TLVALIDATION', 'TLREPLAYED', 'TLFOREIGN', 'TLNAMEDONLY', 'TLQUERY', 'TLNOAMOUNT', 'TLCHECKOUT', 'TLFAILEDCB'];
        foreach ($ids as $id) {
            $book($id)->expectsOutputToContain('completed, KES 50')->assertSuccessful();
        }
        // Each at the statement's amount as typed, never the 5000 a post claimed.
        $this->assertSame(array_fill(0, count($ids), 5000), BodaCommissionPayment::whereIn('mpesa_receipt', $ids)->pluck('amount_cents')->all());
        $this->assertSame(count($ids) + 1, $this->credits());
    }

    #[Test]
    public function support_adopting_a_receipt_for_a_prompt_credited_without_one_keeps_its_day_and_is_alerted(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $svc = app(CommissionPayments::class);
        $this->at('2026-12-01 10:00');
        $p = BodaCommissionPayment::create(['brand' => 'testing', 'rider_id' => $rider->id, 'amount_cents' => 5000, 'phone' => '254712345678',
            'via' => 'stk', 'status' => 'timed_out', 'short_code' => '4123456', 'rail_reference' => 'ws_CO_1',
            'callback_nonce' => str_repeat('a', 64), 'idempotency_key' => 'k1']);
        // Callback lost, stkQuery 0: credited without a receipt; its own transaction is never seen.
        $this->assertTrue($svc->settle($p, null, null, 'stk_recovery'));
        $completed = $p->refresh()->completed_at->toIso8601String();
        // Days later the rider pays KP<p> again by Paybill: kept, and support matches it.
        $this->at('2026-12-05 12:00');
        $this->c2b(['TransID' => 'TLSECOND', 'TransAmount' => '50.00', 'BusinessShortCode' => '4123456', 'BillRefNumber' => 'KP'.$p->id, 'TransTime' => '20261205120000']);
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLSECOND', 'rider' => $rider->id])->assertSuccessful();

        $p->refresh();
        $this->assertSame(['TLSECOND', null, $completed, 1], [$p->mpesa_receipt, $p->paid_at, $p->completed_at->toIso8601String(), $this->credits()]);
        $alert = PlatformAlert::where('event', 'boda.payment.receipt_adopted')->sole();
        $this->assertSame(['high', 'boda.payment.receipt_adopted:'.$p->id, 'TLSECOND'], [$alert->severity, $alert->dedupe_key, $alert->data['trans_id']]);
        $this->assertStringContainsString('TLSECOND matched as its receipt', (string) $alert->summary);
        $this->assertStringContainsString("super ledger adjustment, note 'fee payment {$p->id} <TransID>'.", (string) $alert->summary);
        // Still counted on the day it was on the phone, and the alert stays open in every report until resolved.
        $this->artisan('boda:fee-reconciliation', ['--date' => '2026-12-01'])->assertSuccessful();
        $report = PlatformAlert::where('dedupe_key', 'boda.fee_reconciliation:testing:2026-12-01')->sole();
        $this->assertSame(['4123456' => ['count' => 1, 'kes' => 50, 'without_receipt' => 0]], $report->data['credited']);
        $this->assertSame(PlatformAlert::where('brand', 'testing')->whereNull('resolved_at')->where('event', 'like', 'boda.payment.%')->count()
            + PlatformAlert::where('brand', 'testing')->whereNull('resolved_at')->where('event', 'like', 'boda.paybill.%')->count(), $report->data['open_alerts']);
        $this->assertGreaterThanOrEqual(1, $report->data['open_alerts']);
        $this->assertSame([['payment_id' => (int) $p->id, 'amount' => 50, 'rider_id' => (int) $rider->id, 'trans_id' => 'TLSECOND']], $report->data['receipts_adopted']);
        $this->artisan('boda:fee-reconciliation', ['--date' => '2026-12-04'])
            ->expectsOutputToContain("receipt adopted: payment {$p->id} took TLSECOND (KES 50): a second KP{$p->id} line on the statement was never credited")->assertSuccessful();
    }

    #[Test]
    public function a_support_match_whose_settle_failed_is_still_marked_manual_when_recovery_credits_it(): void
    {
        $this->at('2026-12-06 10:20');
        $this->paybillOn();
        $rider = $this->makeRider();
        $this->owe($rider, 50);
        $this->c2b(['BillRefNumber' => 'KDA 123X', 'TransID' => 'TL7TYPO', 'TransAmount' => '50']);
        $this->assertSame([null, 'no_rider'], $this->kept('TL7TYPO'));
        // A lock timeout or DB error between the link and the credit.
        DB::unprepared(<<<'SQL'
            create or replace function fail_fee_credit() returns trigger language plpgsql as $$
            begin
              if current_setting('test.fail_credit', true) = 'on' and new.kind = 'commission_payment' then raise exception 'settle fails'; end if;
              return new;
            end $$;
            create trigger fail_fee_credit before insert on boda_rider_ledger for each row execute function fail_fee_credit();
        SQL);
        DB::statement("select set_config('test.fail_credit', 'on', false)");
        try {
            app(CommissionPayments::class)->matchPaybill('TL7TYPO', $rider);
            $this->fail('settle should have thrown');
        } catch (QueryException) {
        }
        DB::statement("select set_config('test.fail_credit', 'off', false)");
        $id = (int) DB::table('boda_paybill_confirmations')->where('trans_id', 'TL7TYPO')->value('payment_id');
        $this->assertNull(BodaCommissionPayment::findOrFail($id)->ledger_id);

        $this->at('2026-12-06 10:23');
        app(CommissionPayments::class)->recover();
        $payment = BodaCommissionPayment::findOrFail($id);
        $this->assertSame(['completed', 'match'], [$payment->status, $payment->manual]);
        $this->artisan('boda:fee-reconciliation', ['--date' => '2026-12-06'])
            ->expectsOutputToContain("by support: TL7TYPO KES 50 on 600000 rider {$rider->id}")->assertSuccessful();
        $this->artisan('boda:reverse-fee-credit', ['payment' => $id, '--reason' => 'wrong rider'])->assertSuccessful();
    }

    #[Test]
    public function a_prompt_credited_without_safaricoms_time_counts_on_the_day_it_was_on_the_phone(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->at('2026-12-01 23:58');
        $p = BodaCommissionPayment::create(['brand' => 'testing', 'rider_id' => $rider->id, 'amount_cents' => 5000, 'phone' => '254712345678',
            'via' => 'stk', 'status' => 'timed_out', 'short_code' => '4123456', 'rail_reference' => 'ws_CO_1',
            'callback_nonce' => str_repeat('a', 64), 'idempotency_key' => 'k1']);
        // Callback lost; recovery settles it on stkQuery after midnight, with no time from Safaricom.
        $this->at('2026-12-02 00:01');
        $this->assertTrue(app(CommissionPayments::class)->settle($p, null, null, 'stk_recovery'));
        $this->assertNull($p->refresh()->paid_at);
        // A hand payment settled late keeps its own statement time.
        $this->c2b(['TransID' => 'TLBR', 'TransAmount' => '30', 'BusinessShortCode' => '4123456', 'BillRefNumber' => 'BR'.$rider->id, 'TransTime' => '20261202000500']);

        $this->at('2026-12-03 08:15');
        foreach (['2026-12-01' => ['count' => 1, 'kes' => 50, 'without_receipt' => 1], '2026-12-02' => ['count' => 1, 'kes' => 30, 'without_receipt' => 0]] as $day => $want) {
            $this->artisan('boda:fee-reconciliation', ['--date' => $day])->assertSuccessful();
            $this->assertSame(['4123456' => $want], PlatformAlert::where('dedupe_key', "boda.fee_reconciliation:testing:{$day}")->sole()->data['credited'], $day);
        }
    }

    #[Test]
    public function a_prompt_paid_but_missed_past_48h_is_listed_open_until_credited_by_the_ledger_adjustment_and_closed(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 100);
        $this->queryCode = null;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLUV1');
        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('unverified_receipt', $p->refresh()->failure);
        $alert = PlatformAlert::where('event', 'boda.payment.unverified_receipt')->sole();
        $from = CommissionPayments::bookableFrom($p->created_at)->setTimezone('Africa/Nairobi')->format('m-d H:i');
        $this->assertStringContainsString("Paid, none credited after {$from}: settle-payment {$p->id} --adjusted --trans-id=TLUV1 --statement-checked.",
            (string) $alert->summary);
        $this->assertLessThan(300, mb_strlen((string) $alert->summary));

        // Listed open, with its KES, every day until settled or closed.
        $line = "open prompt: payment {$p->id} KES 60 on 4123456 rider {$rider->id} unverified_receipt TLUV1 since ".$p->created_at->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s');
        $this->artisan('boda:fee-reconciliation')->expectsOutputToContain($line)->assertSuccessful();
        $this->assertSame([['payment_id' => (int) $p->id, 'kes' => 60, 'short_code' => '4123456', 'rider_id' => (int) $rider->id, 'failure' => 'unverified_receipt',
            'receipt' => 'TLUV1', 'created_at' => $p->created_at->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s')]],
            PlatformAlert::where('event', 'boda.fee_reconciliation')->where('brand', 'testing')->sole()->data['open_prompt_lines']);

        // One step credits and closes it, holding its own TransID; never before Pull's 48h (+slack) is over.
        $adjusted = fn (string $t = 'TLUV1') => $this->artisan('boda:settle-payment', ['id' => $p->id, '--adjusted' => true, '--trans-id' => $t, '--statement-checked' => true]);
        $this->artisan('boda:settle-payment', ['id' => $p->id, '--adjusted' => true, '--statement-checked' => true])->assertExitCode(2);
        $this->artisan('boda:settle-payment', ['id' => $p->id, '--adjusted' => true, '--trans-id' => 'TLUV1'])->assertExitCode(2);
        $this->travelTo(CommissionPayments::bookableFrom($p->created_at)->subMinute());
        $adjusted()->expectsOutputToContain('within_pull')->assertFailed();
        $this->travel(2)->minutes();
        $adjusted('TL-UV1')->expectsOutputToContain('invalid')->assertFailed();
        $adjusted('TLOTHER')->expectsOutputToContain('other_receipt')->assertFailed();
        $this->assertSame(0, BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->count());
        $adjusted(' tluv1 ')->expectsOutputToContain("payment {$p->id}: KES 60 credited by adjustment, closed holding TLUV1")->assertSuccessful();
        $this->assertSame(['failed', 'duplicate', null, 'TLUV1'], [$p->refresh()->status, $p->failure, $p->ledger_id, $p->mpesa_receipt]);
        $entry = BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->sole();
        $this->assertSame([60.0, 'commission_payment:'.$p->id.':adjusted', "fee payment {$p->id} TLUV1"], [(float) $entry->amount, $entry->reference, $entry->note]);
        $audit = json_decode((string) DB::table('audit_logs')->where('action', 'boda.fee_prompt.closed_adjusted')->sole()->data, true);
        $this->assertSame(['unverified_receipt', 'TLUV1', (int) $entry->id], [$audit['was'], $audit['trans_id'], $audit['ledger_entry_id']]);
        // Run twice: nothing more.
        $adjusted()->expectsOutputToContain('not_open')->assertFailed();
        $this->assertSame(1, BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->count());

        // Daraja answering 0 later never credits it again: not asked by recovery, refused by support's ask.
        $this->queryCode = '0';
        $asked = $this->queries;
        $this->travel(2)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame($asked, $this->queries);
        $this->artisan('boda:settle-payment', ['id' => $p->id])->expectsOutputToContain('duplicate')->assertFailed();
        $this->assertSame(0, $this->credits());
        $day = $entry->created_at->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d');
        $this->artisan('boda:fee-reconciliation', ['--date' => $day])->doesntExpectOutputToContain('open prompt:')
            ->expectsOutputToContain("(settle-payment --adjusted, payment {$p->id})")->assertSuccessful();
        $line = PlatformAlert::where('dedupe_key', "boda.fee_reconciliation:testing:{$day}")->sole()->data['manual'][0];
        $this->assertSame(['TLUV1', 60, '4123456', (int) $rider->id], [$line['trans_id'], $line['kes'], $line['short_code'], $line['rider_id']]);
        // Found wrong on the statement: reversed once, like any support credit.
        $this->artisan('boda:reverse-fee-credit', ['payment' => $p->id, '--reason' => 'wrong line'])->assertSuccessful();
        $this->assertSame(0.0, (float) BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->sum('amount'));
    }

    /** A prompt support credited --adjusted: its KP<id> copy is linked, never credited, whether matched or delivered. */
    #[Test]
    public function an_adjusted_prompts_own_transaction_is_never_credited_again(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->pushThrows = true;
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->pushThrows = false;
        // Its copy came on no brand's URL (a rotated secret): kept, never routed.
        app(CommissionPayments::class)->keep('', ['TransID' => 'TLKPONE', 'TransAmount' => '60.00', 'BusinessShortCode' => '4123456', 'BillRefNumber' => 'KP'.$p->id,
            'TransTime' => $this->transTime($p->created_at->copy()->addSeconds(30)), 'MSISDN' => '254712345678'], 'unknown_url');
        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('unconfirmed', $p->refresh()->failure);
        $this->artisan('boda:settle-payment', ['id' => $p->id, '--adjusted' => true, '--trans-id' => 'TLKPONE', '--statement-checked' => true])->assertSuccessful();
        $money = fn (): array => [(float) BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'commission_payment')->sum('amount'),
            (float) BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->sum('amount')];
        $this->assertSame([0.0, 60.0], $money());

        // The kept row's daily alert steers support to match it: linked to the prompt, nothing credited, no longer kept.
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLKPONE', 'rider' => $rider->id, '--statement-checked' => true])
            ->expectsOutputToContain('adjusted: its prompt was credited for this TransID')->assertFailed();
        $this->assertSame([(int) $p->id, null], [(int) DB::table('boda_paybill_confirmations')->where('trans_id', 'TLKPONE')->value('payment_id'),
            DB::table('boda_paybill_confirmations')->where('trans_id', 'TLKPONE')->value('reason')]);
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLKPONE', 'rider' => $rider->id, '--as-new' => true, '--statement-checked' => true])->assertFailed();
        $this->assertSame([0.0, 60.0], $money());
        $this->assertSame(['failed', 'duplicate', null], [$p->refresh()->status, $p->failure, $p->manual]);

        // A Safaricom copy (a later Pull row) of it: linked or refused, never credited.
        $this->assertSame('duplicate', app(CommissionPayments::class)->recordPaybill('testing', ['TransID' => 'TLKPONE', 'TransAmount' => '60', 'BusinessShortCode' => '4123456',
            'BillRefNumber' => 'KP'.$p->id, 'TransTime' => '', 'Source' => 'daraja-pull']));
        // A different KP<id> line by the rider is a new payment only with --as-new.
        $this->c2b(['BillRefNumber' => 'KP'.$p->id, 'TransID' => 'TLKPTWO', 'TransAmount' => '60', 'BusinessShortCode' => '4123456', 'TransTime' => $this->transTime(now())]);
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TLKPTWO'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLKPTWO', 'rider' => $rider->id])->expectsOutputToContain('unmatched: kept as second_payment')->assertFailed();
        $this->assertSame([0.0, 60.0], $money());
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLKPTWO', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        $this->assertSame([60.0, 60.0], $money());
        $this->assertSame('match --as-new', BodaCommissionPayment::where('mpesa_receipt', 'TLKPTWO')->value('manual'));
    }

    /** An unanswered prompt whose untimed Pull copy was kept: support credits it --adjusted, then the copy's alert leads to a match. */
    #[Test]
    public function an_adjusted_unanswered_prompts_kept_pull_copy_is_never_credited_again(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 200);
        $this->queryCode = '4999';
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $svc = app(CommissionPayments::class);
        $this->assertSame('unmatched', $svc->recordPaybill('testing', ['TransID' => 'TLKPTWO', 'TransAmount' => '60', 'BusinessShortCode' => '4123456',
            'BillRefNumber' => 'KP'.$p->id, 'TransTime' => '', 'Source' => 'daraja-pull']));
        $this->assertSame('prompt_mismatch', DB::table('boda_paybill_confirmations')->where('trans_id', 'TLKPTWO')->value('reason'));
        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame('unanswered', $p->refresh()->failure);

        $this->artisan('boda:settle-payment', ['id' => $p->id, '--adjusted' => true, '--trans-id' => 'TLKPTWO', '--statement-checked' => true])->assertSuccessful();
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLKPTWO', 'rider' => $rider->id])->expectsOutputToContain('adjusted:')->assertFailed();
        $this->artisan('boda:book-paybill', ['brand' => 'testing', 'trans_id' => 'TLKPTWO', 'amount' => '60', 'short_code' => '4123456', 'account' => 'BR'.$rider->id,
            'paid_at' => now()->subHours(49)->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'), '--statement-checked' => true])->assertFailed();
        $this->assertSame(0, $this->credits());
        $this->assertSame(60.0, (float) BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->sum('amount'));
        // Another payment already holding a TransID: never taken by --adjusted.
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 30)->assertStatus(202)->json('payment.id'));
        $this->travel(49)->hours();
        $this->artisan('boda:settle-payment', ['id' => $q->id, '--adjusted' => true, '--trans-id' => 'TLKPTWO', '--statement-checked' => true])
            ->expectsOutputToContain('receipt_taken')->assertFailed();
        $this->assertSame(1, BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->count());
    }

    /** A receipt-less credited prompt sent over 48h before a KP<id> payment can't be its own: it no longer blocks it. */
    #[Test]
    public function an_old_receiptless_prompt_no_longer_blocks_a_later_second_payment(): void
    {
        $this->c2bOnPromptShortcode();
        $rider = $this->makeRider();
        $this->owe($rider, 600);
        $this->travel(1)->days();
        // Q: callback lost, settled on stkQuery alone; its own transaction never reaches us.
        $q = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->travel(3)->minutes();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['completed', null], [$q->refresh()->status, $q->mpesa_receipt]);
        // A KP<Q> payment inside 48h of Q may be Q's own: still refused as new.
        $this->promptC2b($q, 'TLNEAR', ['TransTime' => $this->transTime(now()->addHours(5))]);
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLNEAR', 'rider' => $rider->id, '--as-new' => true])
            ->expectsOutputToContain('prompt(s) '.$q->id)->assertFailed();
        // Weeks later P is paid normally, then the rider pays KP<P> again by hand.
        $this->travel(20)->days();
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLR1');
        $this->travel(1)->hours();
        // A KP<P> row on no brand's URL proves no time: Q still blocks it, whatever TransTime it names.
        app(CommissionPayments::class)->keep('', ['TransID' => 'TLNOURL', 'TransAmount' => '60.00', 'BusinessShortCode' => '4123456', 'BillRefNumber' => 'KP'.$p->id,
            'TransTime' => $this->transTime(now()), 'MSISDN' => '254712345678'], 'unknown_url');
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLNOURL', 'rider' => $rider->id, '--as-new' => true, '--statement-checked' => true])
            ->expectsOutputToContain('prompt(s) '.$q->id)->assertFailed();
        $this->promptC2b($p, 'TLR2', ['TransTime' => $this->transTime(now())]);
        $this->assertSame([null, 'prompt_mismatch'], $this->kept('TLR2'));
        $this->artisan('boda:match-paybill', ['trans_id' => 'TLR2', 'rider' => $rider->id, '--as-new' => true])->assertSuccessful();
        $this->assertSame(['paybill', 'match --as-new'], [BodaCommissionPayment::where('mpesa_receipt', 'TLR2')->value('via'), BodaCommissionPayment::where('mpesa_receipt', 'TLR2')->value('manual')]);
        $this->assertSame(3, $this->credits());
    }

    /** A prompt closed past the lookback on a final refusal, found paid on the statement: --adjusted credits it. */
    #[Test]
    public function a_prompt_closed_past_the_lookback_found_paid_is_credited_adjusted(): void
    {
        $rider = $this->makeRider();
        $this->owe($rider, 600);
        $this->travel(1)->days();
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->queryCode = '1032';
        $this->daraja($p, '0', '');
        $this->assertNotNull($p->refresh()->answered_at);
        $this->queryCode = null;
        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['failed', 'other'], [$p->refresh()->status, $p->failure]);
        $alert = PlatformAlert::where('event', 'boda.payment.closed_past_lookback')->sole();
        $this->assertStringContainsString("settle-payment {$p->id} --adjusted --trans-id=<TransID> --statement-checked.", (string) $alert->summary);
        $this->assertLessThan(300, mb_strlen((string) $alert->summary));
        $this->artisan('boda:settle-payment', ['id' => $p->id, '--adjusted' => true, '--trans-id' => 'TLLATE', '--statement-checked' => true])->assertSuccessful();
        $this->assertSame(['failed', 'duplicate', 'TLLATE'], [$p->refresh()->status, $p->failure, $p->mpesa_receipt]);
        $this->assertSame([0, 60.0], [$this->credits(), (float) BodaRiderLedgerEntry::where('rider_id', $rider->id)->where('kind', 'adjustment')->sum('amount')]);
    }

    /** Recovery's stkQuery and support's --adjusted race on one prompt: exactly one credits, in either order. */
    #[Test]
    public function recovery_and_adjusted_never_both_credit_one_prompt(): void
    {
        $rider = $this->makeRider();
        $other = $this->makeRider();
        $this->owe($rider, 300);
        $this->owe($other, 300);
        $this->queryCode = '4999';
        $p = BodaCommissionPayment::findOrFail($this->pay($rider, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($p, '0', 'TLUV9');
        $q = BodaCommissionPayment::findOrFail($this->pay($other, 60)->assertStatus(202)->json('payment.id'));
        $this->daraja($q, '0', 'TLUV8');
        $this->travel(49)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame(['unverified_receipt', 'unverified_receipt'], [$p->refresh()->failure, $q->refresh()->failure]);
        $money = fn (BodaRider $r): array => [(float) BodaRiderLedgerEntry::where('rider_id', $r->id)->where('kind', 'commission_payment')->sum('amount'),
            (float) BodaRiderLedgerEntry::where('rider_id', $r->id)->where('kind', 'adjustment')->sum('amount')];

        // Recovery first: --adjusted records nothing.
        $this->queryCodes = ['ws_CO_1' => '0'];
        $this->travel(2)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertTrue($p->refresh()->isSettled());
        $this->artisan('boda:settle-payment', ['id' => $p->id, '--adjusted' => true, '--trans-id' => 'TLUV9', '--statement-checked' => true])
            ->expectsOutputToContain('settled: it is already credited; nothing recorded.')->assertFailed();
        $this->assertSame([60.0, 0.0], $money($rider));

        // --adjusted first: recovery's later 0 credits nothing.
        $this->artisan('boda:settle-payment', ['id' => $q->id, '--adjusted' => true, '--trans-id' => 'TLUV8', '--statement-checked' => true])->assertSuccessful();
        $this->queryCodes = ['ws_CO_2' => '0'];
        $this->assertFalse(app(CommissionPayments::class)->settle($q->refresh(), 'TLUV8', null, 'stk_recovery'));
        $this->travel(2)->hours();
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $this->assertSame([0.0, 60.0], $money($other));
        $this->assertNull($q->refresh()->ledger_id);
    }

    #[Test]
    public function the_unanswered_alert_keeps_every_step_inside_the_summary_cut_at_realistic_sizes(): void
    {
        $rider = $this->makeRider();
        DB::statement("select setval('boda_commission_payments_id_seq', 1234567)");
        $rows = [];
        foreach (range(1, 400) as $i) {
            $rows[] = ['brand' => 'testing', 'rider_id' => $rider->id, 'amount_cents' => 5000, 'phone' => '254712345678', 'via' => 'stk', 'status' => 'timed_out',
                'short_code' => '4123456', 'rail_reference' => 'ws_CO_x'.$i, 'callback_nonce' => hash('sha256', (string) $i), 'idempotency_key' => 'k'.$i,
                'answered_at' => null, 'checks' => 1, 'next_check_at' => now()->addDays(9), 'created_at' => now()->subHours(49), 'updated_at' => now()];
        }
        DB::table('boda_commission_payments')->insert($rows);
        $this->artisan('boda:settle-commission-payments')->assertSuccessful();
        $alert = PlatformAlert::where('event', 'boda.payment.unanswered')->sole();
        $this->assertStringStartsWith('400 testing prompt(s)', (string) $alert->summary);
        $this->assertStringEndsWith('absent: --unpaid --statement-checked.', (string) $alert->summary);
        $this->assertLessThan(300, mb_strlen((string) $alert->summary));
        $this->assertStringContainsString('boda:match-paybill', $alert->data['steps']);
    }
}
