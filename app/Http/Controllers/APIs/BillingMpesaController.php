<?php

namespace App\Http\Controllers\APIs;

use App\Http\Controllers\Controller;
use App\Services\Billing\InvoiceService;
use App\Support\Http\CallbackBody;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * @group Billing M-Pesa callbacks
 *
 * Unauthenticated C2B endpoints Safaricom posts to when a SACCO pays a billing
 * invoice. The invoice is matched by `BillRefNumber` = `invoice_number`.
 *
 * C2B payloads carry no signature. Here: body only, no query string, and only money
 * paid to the billing Paybill (services.billing.short_code). In InvoiceService: receipt dedupe (unique `mpesa_receipt`), an amount clamp (balance
 * never goes negative), and the payload never sets status directly — we record
 * the payment and recompute from the sum of payments. This mirrors the STK
 * hardening that closed the forged-callback free-ride hole.
 */
class BillingMpesaController extends Controller
{
    /**
     * C2B validation
     *
     * Accepts every reference (invoices are not pre-registered with Safaricom).
     *
     * @unauthenticated
     */
    public function validation()
    {
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    /**
     * C2B confirmation
     *
     * Records a SACCO invoice payment. Always ACKs (ResultCode 0) so Safaricom
     * does not retry; unmatched references are logged for manual reconciliation.
     *
     * @unauthenticated
     *
     * @bodyParam BillRefNumber string required The invoice number paid. Example: INV-1-202608
     * @bodyParam TransAmount number required Amount paid in KES. Example: 800
     * @bodyParam BusinessShortCode string required The billing Paybill. Example: 600900
     * @bodyParam TransID string required M-Pesa receipt (deduped). Example: QGH12ABCD
     * @bodyParam MSISDN string Payer phone number. Example: 254700111222
     */
    public function confirmation(Request $request, InvoiceService $service)
    {
        // The body only, and no query string at all: input() fills a missing key from the query (see CallbackBody).
        $body = CallbackBody::fields($request);
        $reference = $body['BillRefNumber'] ?? $body['bill_ref_number'] ?? null;
        $amount = $body['TransAmount'] ?? $body['amount'] ?? null;
        $receipt = $body['TransID'] ?? $body['receipt'] ?? null;
        $phone = $body['MSISDN'] ?? $body['phone'] ?? null;

        // Any Daraja tenant can point its own paybill's confirmations here: only money paid to ours settles an invoice.
        $ours = trim((string) config('services.billing.short_code'));
        $code = $body['BusinessShortCode'] ?? null;
        $otherPaybill = is_scalar($code) && trim((string) $code) !== '' && trim((string) $code) !== $ours;
        $ids = ['TransID' => $receipt, 'TransAmount' => $amount, 'BusinessShortCode' => $code];
        $invoiceRef = is_scalar($reference) ? mb_substr((string) $reference, 0, 40) : null;

        if (CallbackBody::hasQuery($request)
            || ! CallbackBody::carries(['r' => $reference, 'a' => $amount, 't' => $receipt], ['r', 'a', 't'])) {
            Log::warning('billing C2B: post is not a C2B confirmation body, not recorded', [
                'query' => CallbackBody::hasQuery($request), 'invoice' => $invoiceRef,
            ] + CallbackBody::ids($ids));
            if (! $otherPaybill) {
                CallbackBody::alertRefused($ids);
            }

            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Received']);
        }
        if ($ours === '' || ! is_scalar($code) || trim((string) $code) !== $ours) {
            Log::log($ours === '' ? 'error' : 'warning', $ours === ''
                ? 'billing C2B: BILLING_MPESA_SHORT_CODE is not set, confirmation not recorded'
                : 'billing C2B: confirmation is not for the billing paybill, not recorded', ['invoice' => $invoiceRef] + CallbackBody::ids($ids));

            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Received']);
        }
        [$reference, $amount, $receipt] = [(string) $reference, (float) $amount, (string) $receipt];
        $phone = is_scalar($phone) ? (string) $phone : null;

        $invoice = $service->matchByReference($reference);
        if (! $invoice) {
            Log::warning('billing C2B: no invoice for reference', [
                'reference' => $reference,
                'receipt' => $receipt,
                'amount' => $amount,
            ]);

            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Received']);
        }

        $service->recordPayment($invoice, $amount, [
            'method' => 'mpesa',
            'mpesa_receipt' => $receipt,
            'phone' => $phone,
            'raw' => $body,
        ]);

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Confirmed']);
    }
}
