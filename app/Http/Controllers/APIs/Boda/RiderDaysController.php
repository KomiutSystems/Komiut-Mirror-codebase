<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Http\Controllers\Controller;
use App\Services\Boda\CommissionPolicy;
use App\Services\Boda\RiderLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — rider
 *
 * Commission by Nairobi day: the fee screen, receipts, statement and week/month totals.
 */
class RiderDaysController extends Controller
{
    private const DEFAULT_DAYS = 56;

    private const MAX_DAYS = 93;

    public function __construct(private readonly RiderLedger $ledger) {}

    /**
     * My days
     *
     * Every Nairobi date from `from` to `to` inclusive, newest first, empty days
     * included. Defaults to the last 8 weeks ending today; at most 93 days.
     * `paid` is what settled that day (oldest owed day first); `payments` lists
     * the M-Pesa fee payments that settled it, each with the part that went to that day.
     *
     * @authenticated
     *
     * @queryParam from string Y-m-d. Example: 2026-11-01
     * @queryParam to string Y-m-d, not after today. Example: 2026-12-05
     *
     * @response 200 {"days": [{"date": "2026-12-03", "rides": 16, "takings": 2400.0, "commission": 200.0, "paid": 200.0, "owed": 0.0, "capped": true, "vat": 27.59, "etims_invoice_number": null, "payments": []}], "owed": {"total": 0.0, "oldest_date": null}}
     * @response 400 {"errors": {"from": ["The from field must be a date before or equal to to."]}}
     */
    public function index(Request $request): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $today = CommissionPolicy::day(now());
        $v = Validator::make($request->query(), [
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|before_or_equal:'.$today,
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $to = CarbonImmutable::parse((string) ($request->query('to') ?? $today));
        $from = $request->filled('from') ? CarbonImmutable::parse((string) $request->query('from')) : $to->subDays(self::DEFAULT_DAYS - 1);
        if ($from->gt($to)) {
            return response()->json(['errors' => ['from' => ['The from field must be a date before or equal to to.']]], 400);
        }
        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            return response()->json(['errors' => ['from' => ['At most '.self::MAX_DAYS.' days at a time.']]], 400);
        }

        return response()->json([
            'days' => $this->ledger->days((int) $rider->id, $from->toDateString(), $to->toDateString()),
            'owed' => $this->ledger->owed((int) $rider->id),
        ]);
    }

    /**
     * One day
     *
     * @authenticated
     *
     * @urlParam date string required Y-m-d, not after today. Example: 2026-12-03
     *
     * @response 200 {"day": {"date": "2026-12-03", "rides": 16, "takings": 2400.0, "commission": 200.0, "paid": 200.0, "owed": 0.0, "capped": true, "vat": 27.59, "etims_invoice_number": null, "payments": []}}
     * @response 400 {"errors": {"date": ["The date field must be a date before or equal to 2026-12-05."]}}
     */
    public function show(string $date): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d|before_or_equal:'.CommissionPolicy::day(now())]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $row = DB::table('boda_rider_days')->where('rider_id', $rider->id)->where('day', $date)->first();

        return response()->json(['day' => RiderLedger::dayView($date, $row, $this->ledger->paymentsByDay((int) $rider->id, $date, $date)[$date] ?? [])]);
    }
}
