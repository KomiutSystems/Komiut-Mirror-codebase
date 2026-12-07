<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Payments;

use App\Http\Controllers\Controller;
use App\Services\Boda\CommissionPayments;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Safaricom's C2B confirmation for a boda brand's own shortcode: a rider paying
 * Komiut's fee by Paybill, account BR<rider id>.
 *
 * Same locks as the wallet float's confirmation: the secret in the registered
 * URL authenticates (unset: nothing settles), callback.source:safaricom checks
 * the sender's address (a refused post is kept for replay), and the body's
 * shortcode must be the brand's.
 * Always 200 with Safaricom's expected body; rejections go to the log.
 */
class BodaCommissionC2bController extends Controller
{
    public function __construct(private CommissionPayments $payments) {}

    public function confirmation(Request $request, string $secret): Response
    {
        $brand = $this->payments->brandForC2bSecret($secret);
        if ($brand === null) {
            Log::warning('boda paybill: confirmation secret rejected', ['ip' => $request->ip()]);

            return $this->ack();
        }

        $fields = (array) $request->all();
        try {
            $outcome = $this->payments->recordPaybill($brand, $fields);
            Log::info('boda paybill: confirmation', ['brand' => $brand, 'trans_id' => $fields['TransID'] ?? null, 'outcome' => $outcome]);
        } catch (\Throwable $e) {
            // Kept whole in the log: Safaricom will not send it again.
            Log::error('boda paybill: recording failed', [
                'brand' => $brand, 'trans_id' => $fields['TransID'] ?? null, 'amount' => $fields['TransAmount'] ?? null,
                'account' => $fields['BillRefNumber'] ?? null, 'error' => $e->getMessage(),
            ]);
            report($e);
        }

        return $this->ack();
    }

    /** Only called if Safaricom enables external validation: every payment is accepted. */
    public function validation(Request $request, string $secret): Response
    {
        return $this->ack();
    }

    private function ack(): Response
    {
        $response = new Response(json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']));
        $response->headers->set('Content-Type', 'text/xml; charset=utf-8');

        return $response;
    }
}
