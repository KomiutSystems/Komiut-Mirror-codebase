<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Mpesa;
use App\Models\MpesaLog;
use App\Models\Subscription;
use App\Models\SubscriptionType;
use App\Models\Transaction;
use App\Services\Billing\InvoiceService;
use App\Support\Http\CallbackBody;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * Safaricom posts any Daraja tenant's callback (STK, balance, status) to the URL
 * that tenant chose, query string kept, from its real addresses. all()/input()
 * fill a key missing from the body from that query, so a tenant could make
 * Safaricom write money into a bus's takings or an invoice. Receivers read the
 * body only and refuse any query string.
 */
final class CallbackBodyOnlyTest extends QueueTestCase
{
    private const SAFARICOM = '196.201.214.200';

    private const SHORTCODE = '7100466';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.safaricom.source_ips' => [self::SAFARICOM], 'services.ncba.source_ips' => ['196.28.11.2']]);
    }

    /** @return array<string, string> */
    private function confirmation(string $transId, array $override = []): array
    {
        return array_merge([
            'TransactionType' => 'Buy Goods', 'TransID' => $transId, 'TransTime' => '20261207120000',
            'TransAmount' => '5000.00', 'BusinessShortCode' => self::SHORTCODE, 'BillRefNumber' => '',
            'OrgAccountBalance' => '9000.00', 'MSISDN' => '254700111222', 'FirstName' => 'JANE',
        ], $override);
    }

    /** What a tenant's AccountBalance ResultURL post looks like. */
    private function balanceResult(): array
    {
        return ['Result' => ['ResultType' => 0, 'ResultCode' => 0, 'ResultDesc' => 'ok', 'TransactionID' => 'SKL0000000']];
    }

    private function fromSafaricom(string $url, array $body): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::SAFARICOM])->postJson($url, $body);
    }

    private function bus(): void
    {
        $world = $this->makeWorld();
        $world['vehicle']->forceFill(['merchant_short_code' => self::SHORTCODE])->save();
    }

    private function recorded(string $transId): bool
    {
        $mpesa = Mpesa::withoutGlobalScopes()->where('TransID', $transId)->first();

        return $mpesa !== null && Transaction::withoutGlobalScopes()->where('mpesa_id', $mpesa->id)->exists();
    }

    #[Test]
    public function per_till_confirmation_takes_no_field_from_the_query(): void
    {
        $this->bus();

        $this->fromSafaricom('/api/confirmation/4?'.http_build_query($this->confirmation('RELAY00001')), $this->balanceResult())
            ->assertOk()->assertSee('Success');
        $this->assertSame(0, Mpesa::withoutGlobalScopes()->count());

        // A real body is refused too once a query string rides along: Safaricom's own posts carry none.
        $this->fromSafaricom('/api/confirmation/4?x=1', $this->confirmation('RELAY00002'))->assertOk()->assertSee('Success');
        $this->assertFalse($this->recorded('RELAY00002'));
        $this->assertTrue(MpesaLog::where('trans_id', 'RELAY00002')->exists(), 'the raw body is still traced');

        $this->fromSafaricom('/api/confirmation/4', $this->confirmation('REAL000001'))->assertOk();
        $this->assertTrue($this->recorded('REAL000001'));
    }

    #[Test]
    public function per_till_confirmation_needs_its_own_shortcode_in_the_body(): void
    {
        $this->bus();
        $body = $this->confirmation('NOSHORT001');
        unset($body['BusinessShortCode']);

        $this->fromSafaricom('/api/confirmation/4', $body)->assertOk();

        $this->assertSame(0, Mpesa::withoutGlobalScopes()->count());
    }

    #[Test]
    public function a_form_encoded_confirmation_still_records_from_its_body(): void
    {
        $this->bus();

        $this->withServerVariables(['REMOTE_ADDR' => self::SAFARICOM])
            ->call('POST', '/api/confirmation/4', $this->confirmation('FORM000001'))->assertOk();

        $this->assertTrue($this->recorded('FORM000001'));
    }

    #[Test]
    public function legacy_ncba_rest_path_takes_no_field_from_the_query(): void
    {
        $this->bus();
        $url = '/api/testing/rest/mpesa/confirmation';

        $this->fromSafaricom($url.'?'.http_build_query($this->confirmation('NRELAY0001')), $this->balanceResult())
            ->assertOk()->assertSee('"ResultCode":1', false);
        $this->fromSafaricom($url.'?x=1', $this->confirmation('NRELAY0002'))->assertOk()->assertSee('"ResultCode":1', false);
        $body = $this->confirmation('NRELAY0003');
        unset($body['BusinessShortCode']);
        $this->fromSafaricom($url, $body)->assertOk()->assertSee('"ResultCode":1', false);
        $this->assertSame(0, Mpesa::withoutGlobalScopes()->count());

        $this->fromSafaricom($url, $this->confirmation('NREAL00001'))->assertOk()->assertSee('"ResultCode":0', false);
        $this->assertTrue($this->recorded('NREAL00001'));
    }

    #[Test]
    public function ncba_rest_confirmation_refuses_a_query_string(): void
    {
        config(['services.ncba.username' => 'ncbauser', 'services.ncba.password' => 'ncbapass']);
        $this->bus();
        $body = ['Username' => 'ncbauser', 'Password' => 'ncbapass'] + $this->confirmation('NCBAQ00001');

        $this->withServerVariables(['REMOTE_ADDR' => '196.28.11.2'])->postJson('/api/rest/mpesa/confirmation_new?x=1', $body)
            ->assertOk()->assertSee('"ResultCode":1', false);
        $this->assertSame(0, Mpesa::withoutGlobalScopes()->count());

        $body['TransID'] = 'NCBAQ00002';
        $this->withServerVariables(['REMOTE_ADDR' => '196.28.11.2'])->postJson('/api/rest/mpesa/confirmation_new', $body)
            ->assertOk()->assertSee('"ResultCode":0', false);
        $this->assertTrue($this->recorded('NCBAQ00002'));
    }

    private function invoice(): Invoice
    {
        $world = $this->makeWorld();
        $plan = SubscriptionType::create(['name' => 'Standard', 'billing_cycle' => 'monthly', 'base_fee' => 500,
            'per_vehicle_fee' => 100, 'currency' => 'KES', 'is_active' => true]);
        Subscription::withoutGlobalScopes()->create(['sacco_id' => $world['sacco']->id, 'subscription_type_id' => $plan->id,
            'starts_on' => now()->startOfDay(), 'next_invoice_date' => now()->startOfDay(), 'is_active' => true]);
        app(InvoiceService::class)->generateDueInvoices();

        return Invoice::withoutGlobalScopes()->firstOrFail();
    }

    #[Test]
    public function billing_confirmation_takes_no_field_from_the_query(): void
    {
        $invoice = $this->invoice();
        $url = '/api/testing/billing/mpesa/confirmation';
        $body = ['TransID' => 'BILLQ00001', 'TransAmount' => '600', 'BillRefNumber' => $invoice->invoice_number];

        $this->fromSafaricom($url.'?'.http_build_query($body), $this->balanceResult())->assertOk();
        $this->fromSafaricom($url.'?x=1', ['TransID' => 'BILLQ00002'] + $body)->assertOk();
        $this->fromSafaricom($url, ['TransID' => 'BILLQ00003', 'BillRefNumber' => $invoice->invoice_number])->assertOk();
        $this->assertSame(0, InvoicePayment::withoutGlobalScopes()->count());

        $this->fromSafaricom($url, $body)->assertOk()->assertSee('Confirmed');
        $this->assertTrue(InvoicePayment::withoutGlobalScopes()->where('mpesa_receipt', 'BILLQ00001')->exists());
    }

    #[Test]
    public function the_body_reader_never_sees_the_query(): void
    {
        $json = Request::create('/x?TransAmount=9&TransID=Q', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"TransID":"A"}');
        $this->assertSame(['TransID' => 'A'], CallbackBody::fields($json));
        $this->assertTrue(CallbackBody::hasQuery($json));

        $form = Request::create('/x?TransAmount=9', 'POST', ['TransID' => 'B']);
        $this->assertSame(['TransID' => 'B'], CallbackBody::fields($form));

        $this->assertSame([], CallbackBody::fields(Request::create('/x?TransID=C', 'GET')));
        $this->assertFalse(CallbackBody::hasQuery(Request::create('/x', 'POST', ['TransID' => 'B'])));
    }
}
