<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Services\Boda\RiderLedger;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * @group Super — boda rider ledger
 *
 * + the platform owes the rider, - the rider owes the platform. Cash rides
 * leave each rider owing the commission; ops record the rider handing it in
 * (a positive adjustment) or the platform paying a rider (a payout). No
 * balance is ever set: every change is a row with an actor and a note.
 */
class LedgerController extends Controller
{
    private const MAX_AMOUNT = 1000000;

    public function __construct(private readonly RiderLedger $ledger) {}

    /**
     * One rider's ledger
     *
     * @authenticated
     *
     * @queryParam rider_id integer required Example: 4
     * @queryParam page integer Example: 1
     *
     * @response {"rider_id": 4, "balance": -30.0, "entries": [{"id": 8, "rider_id": 4, "ride_id": 12, "kind": "cash_commission", "amount": -30.0, "reference": "ride:12:cash_commission", "note": null, "created_by": null, "created_at": "2026-12-03T10:14:00+00:00"}], "total": 1, "per_page": 20, "current_page": 1, "last_page": 1}
     * @response 404 {"error": "That rider was not found.", "reason": "not_found"}
     */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'rider_id' => 'required|integer|min:1',
            'page' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $rider = BodaRider::find((int) $request->input('rider_id'));
        if ($rider === null) {
            return BodaAdminView::notFound('rider');
        }

        $page = $this->ledger->entries((int) $rider->id, 20, (int) $request->input('page', 1));

        return response()->json([
            'rider_id' => (int) $rider->id,
            'balance' => $this->ledger->balance((int) $rider->id),
            'entries' => collect($page->items())->map(fn (BodaRiderLedgerEntry $e): array => BodaAdminView::entry($e))->values(),
            'total' => $page->total(),
            'per_page' => $page->perPage(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    /**
     * Record a payout to a rider
     *
     * A positive amount the platform paid the rider; stored as a negative entry.
     *
     * @authenticated
     *
     * @urlParam id integer required The rider. Example: 4
     * @bodyParam amount number required KES, more than 0. Example: 500
     * @bodyParam note string required Example: M-Pesa B2C QWE123RTY
     *
     * @response 201 {"entry": {"id": 9, "rider_id": 4, "ride_id": null, "kind": "payout", "amount": -500.0, "reference": "payout:5f0c...", "note": "M-Pesa B2C QWE123RTY", "created_by": 1, "created_at": "2026-12-03T10:20:00+00:00"}, "balance": -530.0}
     */
    public function payout(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:0.01|max:'.self::MAX_AMOUNT,
            'note' => 'required|string|max:255',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $amount = round((float) $request->input('amount'), 2);
        if ($amount < 0.01) {
            return response()->json(['errors' => ['amount' => ['The amount must be at least 0.01.']]], 400);
        }

        return $this->post($id, 'payout', $amount, trim((string) $request->input('note')));
    }

    /**
     * Record an adjustment
     *
     * Signed: + when the rider hands in commission they owe, - to correct the other way.
     *
     * @authenticated
     *
     * @urlParam id integer required The rider. Example: 4
     * @bodyParam amount number required KES, signed, not 0. Example: 30
     * @bodyParam note string required Example: Commission handed in at the office
     *
     * @response 201 {"entry": {"id": 10, "rider_id": 4, "ride_id": null, "kind": "adjustment", "amount": 30.0, "reference": "adjustment:7a1b...", "note": "Commission handed in at the office", "created_by": 1, "created_at": "2026-12-03T10:21:00+00:00"}, "balance": 0.0}
     */
    public function adjust(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:-'.self::MAX_AMOUNT.'|max:'.self::MAX_AMOUNT,
            'note' => 'required|string|max:255',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $amount = round((float) $request->input('amount'), 2);
        if (abs($amount) < 0.01) {
            return response()->json(['errors' => ['amount' => ['The amount must not be zero.']]], 400);
        }

        return $this->post($id, 'adjustment', $amount, trim((string) $request->input('note')));
    }

    private function post(int $riderId, string $kind, float $amount, string $note): JsonResponse
    {
        $rider = BodaRider::find($riderId);
        if ($rider === null) {
            return BodaAdminView::notFound('rider');
        }

        $by = (int) auth()->id();
        $entry = DB::transaction(function () use ($rider, $kind, $amount, $note, $by): BodaRiderLedgerEntry {
            $entry = $kind === 'payout'
                ? $this->ledger->recordPayout((int) $rider->id, $amount, $note, $by)
                : $this->ledger->recordAdjustment((int) $rider->id, $amount, $note, $by);

            AuditLogger::record(
                'boda.ledger.'.$kind,
                ['rider_id' => (int) $rider->id, 'entry_id' => (int) $entry->id, 'amount' => (float) $entry->amount],
                subject: ['type' => 'boda_rider', 'id' => (string) $rider->id],
                brand: $rider->brand,
            );

            return $entry;
        });

        return response()->json([
            'entry' => BodaAdminView::entry($entry),
            'balance' => $this->ledger->balance((int) $rider->id),
        ], 201);
    }
}
