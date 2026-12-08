<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Http\Controllers\Concerns\PaginatesResults;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRideSos;
use App\Services\Boda\Safety\SosAlerts;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Super — boda SOS
 *
 * The SOS queue: every SOS raised by a passenger or a rider, newest first,
 * with where it was raised. Ops see both phones. Resolving is audited.
 */
class SosController extends Controller
{
    use PaginatesResults;

    private const PER_PAGE = 20;

    /**
     * List SOS alerts
     *
     * @authenticated
     *
     * @queryParam status string open (default), resolved or all. Example: open
     * @queryParam brand string Example: komiut
     * @queryParam page integer Example: 1
     *
     * @response {"sos": [{"id": 7, "brand": "komiut", "ride_id": 12, "ride_status": "in_progress", "side": "passenger", "status": "open", "raised_count": 1, "location": {"lat": -1.28, "lng": 36.82, "accuracy": 12.0}, "raised_by": {"id": 91, "name": "Jane Wanjiru", "phone": "254712345678"}, "rider": {"id": 4, "plate": "KMC001A", "user": {"id": 77, "name": "Otieno Juma", "phone": "254722000000"}}, "share_live": true, "created_at": "2026-12-08T07:00:00+00:00", "last_raised_at": "2026-12-08T07:00:00+00:00", "resolved_at": null, "resolved_by": null, "resolution_note": null}], "total": 1, "per_page": 20, "current_page": 1, "last_page": 1}
     */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'status' => 'nullable|string|in:open,resolved,all',
            'brand' => 'nullable|string|max:32',
            'page' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $status = (string) ($request->input('status') ?: BodaRideSos::OPEN);
        $query = BodaRideSos::query()
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->filled('brand'), fn ($q) => $q->where('brand', $request->input('brand')));

        $meta = $this->pageMeta($query, $request, self::PER_PAGE, 0);
        $rows = $query->orderByDesc('last_raised_at')->orderByDesc('id')
            ->skip(($meta['current_page'] - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get();

        return response()->json(['sos' => self::items($rows)] + $meta);
    }

    /**
     * Resolve an SOS
     *
     * Closes it and its console alert. Resolving twice returns it unchanged.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 7
     *
     * @bodyParam note string Up to 500 characters. Example: Called the passenger, all well.
     *
     * @response 404 {"error": "That SOS was not found.", "reason": "not_found"}
     */
    public function resolve(Request $request, SosAlerts $alerts, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), ['note' => 'nullable|string|max:500']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $sos = BodaRideSos::find($id);
        if ($sos === null) {
            return BodaAdminView::notFound('SOS');
        }

        $wasOpen = $sos->status === BodaRideSos::OPEN;
        $sos = $alerts->resolve($sos, (int) auth()->id(), $request->filled('note') ? trim((string) $request->input('note')) : null);
        if ($wasOpen) {
            try {
                AuditLogger::record('boda.sos.resolved', ['sos_id' => (int) $sos->id, 'ride_id' => (int) $sos->ride_id],
                    subject: ['type' => 'boda_sos', 'id' => (string) $sos->id], brand: $sos->brand);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json(['sos' => self::items([$sos])[0]]);
    }

    /**
     * Rides, riders and people for the lot, no N+1.
     *
     * @param  iterable<BodaRideSos>  $rows
     * @return list<array<string, mixed>>
     */
    private static function items(iterable $rows): array
    {
        $rows = collect($rows);
        $rides = BodaRide::whereIn('id', $rows->pluck('ride_id')->unique()->values())->get(['id', 'status'])->keyBy('id');
        $riders = BodaRider::whereIn('id', $rows->pluck('rider_id')->filter()->unique()->values())->get(['id', 'user_id', 'plate'])->keyBy('id');
        $users = BodaAdminView::users(array_merge($rows->pluck('user_id')->all(), $riders->pluck('user_id')->all()));

        return $rows->map(function (BodaRideSos $s) use ($rides, $riders, $users): array {
            $ride = $rides[$s->ride_id] ?? null;
            $rider = $s->rider_id !== null ? ($riders[$s->rider_id] ?? null) : null;

            return [
                'id' => (int) $s->id,
                'brand' => $s->brand,
                'ride_id' => (int) $s->ride_id,
                'ride_status' => $ride?->status->value,
                'side' => $s->side,
                'status' => $s->status,
                'raised_count' => (int) $s->raised_count,
                'location' => ['lat' => (float) $s->latitude, 'lng' => (float) $s->longitude, 'accuracy' => $s->accuracy_m],
                'raised_by' => BodaAdminView::person($users[(int) $s->user_id] ?? null, (int) $s->user_id),
                'rider' => $s->rider_id === null ? null : [
                    'id' => (int) $s->rider_id,
                    'plate' => $rider?->plate,
                    'user' => $rider !== null ? BodaAdminView::person($users[(int) $rider->user_id] ?? null, (int) $rider->user_id) : null,
                ],
                'share_live' => $s->share_id !== null && $ride !== null && $ride->status->isOpen(),
                'created_at' => BodaAdminView::time($s->created_at),
                'last_raised_at' => BodaAdminView::time($s->last_raised_at),
                'resolved_at' => BodaAdminView::time($s->resolved_at),
                'resolved_by' => $s->resolved_by,
                'resolution_note' => $s->resolution_note,
            ];
        })->values()->all();
    }
}
