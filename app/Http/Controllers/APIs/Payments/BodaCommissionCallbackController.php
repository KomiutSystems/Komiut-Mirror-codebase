<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Payments;

use App\Http\Controllers\Controller;
use App\Services\Boda\CommissionPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Safaricom's verdict on a rider's fee prompt. Unauthenticated, so nothing in
 * the body is trusted: a success is re-checked with stkQuery and the amount is
 * the one we prompted for. Always 200, so Safaricom never retries into a storm.
 */
class BodaCommissionCallbackController extends Controller
{
    public function __construct(private readonly CommissionPayments $payments) {}

    public function __invoke(Request $request, string $nonce): JsonResponse
    {
        // The JSON body only, never a query string merged into it.
        $callback = (array) $request->json('Body.stkCallback', []);
        try {
            if ($this->payments->applyCallback($nonce, $callback) === null) {
                Log::warning('boda commission callback: unknown nonce', ['result_code' => $callback['ResultCode'] ?? null]);
            }
        } catch (\Throwable $e) {
            // The payment stays unsettled; recovery re-asks Daraja.
            Log::error('boda commission callback failed', ['exception' => $e::class, 'error' => $e->getMessage()]);
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
