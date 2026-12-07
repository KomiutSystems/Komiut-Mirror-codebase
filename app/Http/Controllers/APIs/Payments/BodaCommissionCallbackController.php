<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Payments;

use App\Http\Controllers\Controller;
use App\Models\Boda\BodaCommissionPayment;
use App\Models\MpesaLog;
use App\Services\Boda\CommissionPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Safaricom's verdict on a rider's fee prompt. Unauthenticated, so nothing in
 * the body is trusted: a success is re-checked with stkQuery and the amount is
 * the one we prompted for. Always 200, so Safaricom never retries into a storm.
 * The raw body (never the nonce) goes to mpesa_logs first; the app log gets
 * the payment id only, never the checkout (with the nonce, the route's only credential).
 */
class BodaCommissionCallbackController extends Controller
{
    public function __construct(private readonly CommissionPayments $payments) {}

    public function __invoke(Request $request, #[\SensitiveParameter] string $nonce): JsonResponse
    {
        // The JSON body only, never a query string merged into it.
        $callback = (array) $request->json('Body.stkCallback', []);
        $paymentId = rescue(fn () => BodaCommissionPayment::where('callback_nonce', $nonce)->value('id'), null, false);
        $checkout = is_scalar($callback['CheckoutRequestID'] ?? null) ? mb_substr(trim((string) $callback['CheckoutRequestID']), 0, 64) : '';
        try {
            MpesaLog::create(['trans_id' => $checkout, 'log' => json_encode(['payment_id' => $paymentId] + (array) $request->json()->all()), 'ip_address' => 'boda-stk']);
        } catch (\Throwable $e) {
            Log::error('boda commission callback: raw body not kept', ['payment_id' => $paymentId, 'exception' => $e::class]);
        }
        try {
            if ($this->payments->applyCallback($nonce, $callback) === null) {
                Log::warning('boda commission callback: unknown nonce', ['result_code' => $callback['ResultCode'] ?? null]);
            }
        } catch (\Throwable $e) {
            // The payment stays unsettled; recovery re-asks Daraja. Never the message: a DB error carries its bindings.
            $receipt = '';
            foreach ((array) ($callback['CallbackMetadata']['Item'] ?? []) as $item) {
                $item = (array) $item;
                if (($item['Name'] ?? null) === 'MpesaReceiptNumber' && is_scalar($item['Value'] ?? null)) {
                    $receipt = (string) $item['Value'];
                }
            }
            Log::error('boda commission callback failed', [
                'payment_id' => $paymentId, 'result_code' => $callback['ResultCode'] ?? null,
                'receipt' => preg_match('/^[A-Za-z0-9]{1,32}$/', $receipt) === 1 ? $receipt : null, 'exception' => $e::class,
            ]);
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
