<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Http\Controllers\Concerns\PaginatesResults;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRideReport;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * @group Super — boda reports
 *
 * Problems passengers reported on their rides, newest first. Ops move a
 * report to in_review, then resolved. Resolved is final. Audited.
 */
class ReportsController extends Controller
{
    use PaginatesResults;

    private const PER_PAGE = 20;

    /**
     * List reports
     *
     * @authenticated
     *
     * @queryParam status string open, in_review or resolved. All when absent. Example: open
     * @queryParam reason string paid_more_than_fare, unsafe, lost_item or other. Example: unsafe
     * @queryParam brand string Example: komiut
     * @queryParam rider_id integer Reports on this rider's rides. Example: 4
     * @queryParam page integer Example: 1
     *
     * @response {"reports": [{"id": 3, "brand": "komiut", "ride_id": 12, "side": "passenger", "reason": "lost_item", "note": "Blue umbrella", "status": "open", "reporter": {"id": 91, "name": "Jane Wanjiru", "phone": "254712345678"}, "rider": {"id": 4, "plate": "KMC001A"}, "created_at": "2026-12-08T07:00:00+00:00", "updated_at": "2026-12-08T07:00:00+00:00", "resolved_at": null, "resolved_by": null, "resolution_note": null}], "total": 1, "per_page": 20, "current_page": 1, "last_page": 1}
     */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'status' => 'nullable|string|in:'.implode(',', BodaRideReport::STATUSES),
            'reason' => 'nullable|string|in:'.implode(',', BodaRideReport::REASONS),
            'brand' => 'nullable|string|max:32',
            'rider_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $query = BodaRideReport::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('reason'), fn ($q) => $q->where('reason', $request->input('reason')))
            ->when($request->filled('brand'), fn ($q) => $q->where('brand', $request->input('brand')))
            ->when($request->filled('rider_id'), fn ($q) => $q->whereIn('ride_id', BodaRide::select('id')->where('rider_id', (int) $request->input('rider_id'))));

        $meta = $this->pageMeta($query, $request, self::PER_PAGE, 0);
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')
            ->skip(($meta['current_page'] - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get();

        return response()->json(['reports' => self::items($rows)] + $meta);
    }

    /**
     * Move a report
     *
     * To in_review or resolved. Resolved is final: resolving again returns it
     * unchanged; in_review after resolved is refused.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 3
     *
     * @bodyParam status string required in_review or resolved. Example: resolved
     * @bodyParam note string Kept when resolving, up to 500 characters. Example: Rider returned the umbrella.
     *
     * @response {"report": {"id": 3, "status": "resolved", "resolved_by": 1, "resolution_note": "Rider returned the umbrella."}}
     * @response 409 {"error": "This report is resolved and cannot be moved to in_review.", "reason": "invalid_transition", "status": "resolved"}
     * @response 404 {"error": "That report was not found.", "reason": "not_found"}
     */
    public function status(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'status' => 'required|string|in:'.BodaRideReport::IN_REVIEW.','.BodaRideReport::RESOLVED,
            'note' => 'nullable|string|max:500',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $to = (string) $request->input('status');
        $note = $request->filled('note') ? trim((string) $request->input('note')) : null;
        $staffId = (int) auth()->id();

        $out = DB::transaction(function () use ($id, $to, $note, $staffId): array|null {
            $report = BodaRideReport::whereKey($id)->lockForUpdate()->first();
            if ($report === null) {
                return null;
            }
            $from = $report->status;
            if ($from === $to) {
                return [$report, null];
            }
            if ($from === BodaRideReport::RESOLVED) {
                return [$report, false];
            }
            $report->status = $to;
            if ($to === BodaRideReport::RESOLVED) {
                $report->forceFill(['resolved_at' => now(), 'resolved_by' => $staffId, 'resolution_note' => $note]);
            }
            $report->save();

            return [$report, $from];
        });

        if ($out === null) {
            return BodaAdminView::notFound('report');
        }
        [$report, $from] = $out;
        if ($from === false) {
            return response()->json([
                'error' => "This report is resolved and cannot be moved to {$to}.",
                'reason' => 'invalid_transition',
                'status' => $report->status,
            ], 409);
        }
        if (is_string($from)) {
            // After commit; the row is the record if this fails. No note text: it can hold PII.
            try {
                AuditLogger::record('boda.report.status',
                    ['report_id' => (int) $report->id, 'ride_id' => (int) $report->ride_id, 'from' => $from, 'to' => $to],
                    subject: ['type' => 'boda_ride_report', 'id' => (string) $report->id], brand: $report->brand);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json(['report' => self::items([$report])[0]]);
    }

    /**
     * Rides, riders and people for the lot, no N+1.
     *
     * @param  iterable<BodaRideReport>  $rows
     * @return list<array<string, mixed>>
     */
    private static function items(iterable $rows): array
    {
        $rows = collect($rows);
        $rides = BodaRide::whereIn('id', $rows->pluck('ride_id')->unique()->values())->get(['id', 'rider_id'])->keyBy('id');
        $riders = BodaRider::whereIn('id', $rides->pluck('rider_id')->filter()->unique()->values())->get(['id', 'plate'])->keyBy('id');
        $users = BodaAdminView::users($rows->pluck('reporter_id')->all());

        return $rows->map(function (BodaRideReport $r) use ($rides, $riders, $users): array {
            $riderId = $rides[$r->ride_id]->rider_id ?? null;

            return [
                'id' => (int) $r->id,
                'brand' => $r->brand,
                'ride_id' => (int) $r->ride_id,
                'side' => $r->side,
                'reason' => $r->reason,
                'note' => $r->note,
                'status' => $r->status,
                'reporter' => BodaAdminView::person($users[(int) $r->reporter_id] ?? null, (int) $r->reporter_id),
                'rider' => $riderId === null ? null : ['id' => (int) $riderId, 'plate' => $riders[$riderId]->plate ?? null],
                'created_at' => BodaAdminView::time($r->created_at),
                'updated_at' => BodaAdminView::time($r->updated_at),
                'resolved_at' => BodaAdminView::time($r->resolved_at),
                'resolved_by' => $r->resolved_by,
                'resolution_note' => $r->resolution_note,
            ];
        })->values()->all();
    }
}
