<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Http\Controllers\Controller;
use App\Services\Boda\CommissionPayments;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — rider
 *
 * Paying Komiut's fee by M-Pesa prompt. Payments settle the oldest owed day
 * first; anything beyond what is owed becomes credit for the next fees.
 * `boda.commission.payment {payment}` on `private-App.Models.User.{id}` follows
 * every status change; while waiting, read the payment every few seconds too.
 */
class RiderCommissionPaymentsController extends Controller
{
    public function __construct(private readonly CommissionPayments $payments) {}

    /**
     * Pay my fee
     *
     * Sends an M-Pesa prompt for `amount` (whole shillings, up to everything
     * owed, today included) to `phone`, or to my phone on file. Each tap on Pay
     * or Send again needs a new `Idempotency-Key`; a network retry reuses its own.
     *
     * Statuses: `pending`, `completed`, `failed`, `cancelled`, `timed_out`.
     * `timed_out` means still waiting: the money may yet arrive. `failure` is
     * `cancelled`, `not_enough_money`, `wrong_pin`, `phone_busy` or `other`.
     *
     * @authenticated
     *
     * @header Idempotency-Key required A new one per tap. Example: 7d1c6c2e-0f7b-4bb1-9d55-2b7f2c1f5a10
     *
     * @bodyParam amount integer required Whole shillings. Example: 168
     * @bodyParam phone string The number to prompt, any Kenyan form. Example: 0712345678
     *
     * @response 202 {"payment": {"id": 41, "amount": 168.0, "currency": "KES", "phone": "254712345678", "via": "stk", "status": "pending", "failure": null, "mpesa_receipt": null, "vat": 23.17, "etims_invoice_number": null, "days": [], "created_at": "2026-12-06T07:00:00+00:00", "completed_at": null}}
     * @response 409 {"error": "You have no fee to pay.", "reason": "nothing_owed"}
     * @response 409 {"error": "That is more than you owe.", "reason": "amount_above_owed", "owed": 168.0, "currency": "KES"}
     * @response 409 {"error": "An M-Pesa prompt is already on its way to your phone.", "reason": "payment_pending", "payment": {"id": 41, "status": "pending"}}
     * @response 503 {"error": "M-Pesa payments are not available right now. Try again later.", "reason": "mpesa_unavailable"}
     */
    public function store(Request $request): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), [
            'amount' => 'required|integer|min:1|max:100000',
            'phone' => 'nullable|string|max:20',
        ]);
        $v->after(function ($v) use ($request): void {
            if ($request->filled('phone') && Phone::msisdn((string) $request->input('phone')) === null) {
                $v->errors()->add('phone', 'Enter a Kenyan mobile number.');
            }
        });
        $key = trim((string) $request->header('Idempotency-Key', ''));
        $v->after(function ($v) use ($key): void {
            if ($key === '') {
                $v->errors()->add('idempotency_key', 'Send an Idempotency-Key header, a new one for each tap.');
            }
        });
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $r = $this->payments->start($rider, (int) $request->input('amount'), $request->filled('phone') ? (string) $request->input('phone') : null, $key);

        return response()->json($r->body, $r->status);
    }

    /**
     * One of my fee payments
     *
     * @authenticated
     *
     * @urlParam payment integer required Example: 41
     *
     * @response 200 {"payment": {"id": 41, "amount": 168.0, "currency": "KES", "phone": "254712345678", "via": "stk", "status": "completed", "failure": null, "mpesa_receipt": "TL4ABC123", "vat": 23.17, "etims_invoice_number": null, "days": [{"date": "2026-12-04", "amount": 168.0}], "created_at": "2026-12-06T07:00:00+00:00", "completed_at": "2026-12-06T07:00:40+00:00"}}
     * @response 404 {"error": "That payment was not found.", "reason": "not_found"}
     */
    public function show(int $payment): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider();
        if ($error !== null) {
            return $error;
        }
        $found = $this->payments->find($rider, $payment);
        if ($found === null) {
            return response()->json(['error' => 'That payment was not found.', 'reason' => 'not_found'], 404);
        }

        return response()->json(['payment' => $this->payments->view($found)]);
    }
}
