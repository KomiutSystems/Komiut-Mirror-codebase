<?php

declare(strict_types=1);

namespace App\Services\Ncba;

use App\Brands\BrandContext;
use App\Brands\BrandRegistry;
use App\Http\Controllers\APIs\MpesaPaymentsController;
use App\Models\MpesaBookingCallback;
use App\Models\MpesaQrcodePayment;
use App\Models\MpesaStkCallback;
use App\Models\Vehicle;
use App\Services\Mpesa\StandInReceipt;
use App\Services\Mpesa\StkPushSubject;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

/**
 * Find out how an NCBA push ended, and settle it.
 *
 * NCBA Till STK Push has no callback, so where Daraja tells us, here we ask:
 * stk-push/query answers SUCCESS or FAILED. The answer is applied through
 * MpesaPaymentsController::applyStkResult -- the same settlement a Daraja
 * callback gets -- so an NCBA fare leaves exactly the trail a Safaricom one
 * does. Called by PollNcbaStkPush while the prompt is live, and by
 * payments:reconcile for anything still open after it.
 *
 * Idempotent: a settled push (processed_at) is never queried again, and the
 * settlement itself refuses to apply twice.
 */
class NcbaStkSettlement
{
    public const SETTLED = 'settled';

    public const FAILED = 'failed';

    /** NCBA has not decided yet; ask again. */
    public const PENDING = 'pending';

    /** No usable answer (NCBA unreachable, no token); ask again. */
    public const UNKNOWN = 'unknown';

    /** Already settled, or not an NCBA push: nothing to do. */
    public const DONE = 'done';

    public function __construct(private readonly NcbaStkClient $ncba) {}

    public function check(MpesaStkCallback $push): string
    {
        if ($push->isProcessed() || ! $push->isNcba() || $push->checkout_request_id === null) {
            return self::DONE;
        }

        $answer = $this->ncba->query($push->checkout_request_id);
        if ($answer === null) {
            return self::UNKNOWN;
        }

        $a = array_change_key_case($answer, CASE_LOWER);
        $status = strtoupper(trim((string) ($a['status'] ?? '')));
        $description = isset($a['description']) ? (string) $a['description'] : null;

        if ($status === 'SUCCESS') {
            [$vehicle, $amount] = StkPushSubject::of($push);
            $restore = $this->asTheBus($vehicle);
            try {
                app(MpesaPaymentsController::class)->applyStkResult($push, $vehicle?->brand, 0, $description, [
                    'amount' => $amount,
                    'transid' => $this->receipt($push, $vehicle, $amount),
                    // Nairobi wall-clock, as Daraja's TransactionDate is.
                    'transdate' => Carbon::now('Africa/Nairobi')->format('Y-m-d H:i:s'),
                    'phone' => (string) $push->phone,
                ], ['source' => 'ncba_stk_query', 'TransactionID' => $push->checkout_request_id, 'answer' => $answer]);
            } finally {
                $restore();
            }

            return self::SETTLED;
        }

        if ($status === 'FAILED') {
            // result_code stays null: NCBA gives no code, and Daraja's numbers
            // mean specific things on the status screen (1 is "insufficient
            // funds"). NCBA's own description is what the passenger is shown.
            [$vehicle] = StkPushSubject::of($push);
            $restore = $this->asTheBus($vehicle);
            try {
                app(MpesaPaymentsController::class)->applyStkResult($push, $vehicle?->brand, null, $description ?: 'Payment was not completed.', null, $answer);
            } finally {
                $restore();
            }

            return self::FAILED;
        }

        return self::PENDING;
    }

    /**
     * The M-Pesa receipt, when NCBA's confirmation of this payment is already in.
     *
     * The query answer carries no receipt. The money itself arrives on the
     * confirmation NCBA posts for every 880100 payment, filed against the bus's
     * till as the account number: the first such payment of this amount since
     * the prompt went out, not already claimed by another push, is this one.
     * If it has not landed yet, NCBA's TransactionID stands in -- unique per
     * push, which the receipt column needs, and enough to find it later.
     */
    /**
     * Settle under the BUS's brand, as CoopStkSettlement does. The poll job
     * carries the brand of whoever pushed, and a passenger on the other app
     * would otherwise settle a booking that brand cannot see.
     *
     * Returns the undo: payments:reconcile checks many pushes in one process
     * and its later passes must not inherit the last bus's brand.
     */
    private function asTheBus(?Vehicle $vehicle): \Closure
    {
        $previous = Context::has('brand') ? (string) Context::get('brand') : null;

        $brand = filled($vehicle?->brand) ? app(BrandRegistry::class)->get((string) $vehicle->brand) : null;
        $brand !== null ? app(BrandContext::class)->apply($brand) : Context::forget('brand');

        return static function () use ($previous): void {
            $back = $previous === null ? null : app(BrandRegistry::class)->get($previous);
            $back !== null ? app(BrandContext::class)->apply($back) : Context::forget('brand');
        };
    }

    private function receipt(MpesaStkCallback $push, ?Vehicle $vehicle, float $amount): string
    {
        $fallback = StandInReceipt::forNcba((string) $push->checkout_request_id);
        if ($vehicle === null || ! filled($vehicle->till_number)) {
            return $fallback;
        }

        $receipt = DB::table('mpesas')
            ->where('BusinessShortCode', $this->ncba->paybill())
            ->where('BillRefNumber', (string) $vehicle->till_number)
            ->whereRaw('CAST("TransAmount" AS numeric) = ?', [$amount])
            ->where('created_at', '>=', $push->created_at->copy()->subMinute())
            // Not a receipt another push already settled with.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from((new MpesaBookingCallback)->getTable().' as b')->whereColumn('b.transid', 'mpesas.TransID'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from((new MpesaQrcodePayment)->getTable().' as q')->whereColumn('q.transid', 'mpesas.TransID'))
            ->orderBy('created_at')
            ->value('TransID');

        return is_string($receipt) && $receipt !== '' ? $receipt : $fallback;
    }
}
