<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Enums\Boda\RideStatus;
use App\Http\Controllers\Concerns\PaginatesResults;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRideReport;
use App\Models\Boda\BodaRideShare;
use App\Models\Boda\BodaRideSos;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\DispatchResult;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Super — boda rides
 *
 * Every ride across brands, newest first, and one ride with the offers that
 * went out for it. Ops can close a ride the app left open (audited).
 */
class RidesController extends Controller
{
    use PaginatesResults;

    private const PER_PAGE = 20;

    /**
     * List rides
     *
     * Dates are Nairobi calendar days on when the ride was created (requested).
     *
     * @authenticated
     *
     * @queryParam status string requested, accepted, arrived, in_progress, completed, cancelled or no_rider. Example: completed
     * @queryParam from string Y-m-d, inclusive. Example: 2026-12-01
     * @queryParam to string Y-m-d, inclusive. Example: 2026-12-03
     * @queryParam rider_id integer Example: 4
     * @queryParam passenger_id integer Example: 91
     * @queryParam brand string Example: komiut
     * @queryParam page integer Example: 1
     *
     * @response {"rides": [{"id": 12, "brand": "komiut", "status": "completed", "class": "boda", "pickup": {"lat": -1.2864, "lng": 36.825, "address": "Kencom"}, "dropoff": {"lat": -1.2676, "lng": 36.8108, "address": "Westlands"}, "distance_km": 3.4, "duration_minutes": 10, "fare": 200.0, "commission": 30.0, "currency": "KES", "payment_method": "cash", "paid": true, "cancelled_by": null, "cancellation_reason": null, "passenger": {"id": 91, "name": "Jane Wanjiru", "phone": "254712345678"}, "rider": {"id": 4, "plate": "KMC001A", "user": {"id": 77, "name": "Otieno Juma", "phone": "254722000000"}}, "requested_at": "2026-12-03T10:00:00+00:00", "completed_at": "2026-12-03T10:14:00+00:00"}], "total": 1, "per_page": 20, "current_page": 1, "last_page": 1}
     */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'status' => ['nullable', Rule::in(array_column(RideStatus::cases(), 'value'))],
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'rider_id' => 'nullable|integer|min:1',
            'passenger_id' => 'nullable|integer|min:1',
            'brand' => 'nullable|string|max:32',
            'page' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $tz = 'Africa/Nairobi';
        $query = BodaRide::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('brand'), fn ($q) => $q->where('brand', $request->input('brand')))
            ->when($request->filled('rider_id'), fn ($q) => $q->where('rider_id', (int) $request->input('rider_id')))
            ->when($request->filled('passenger_id'), fn ($q) => $q->where('passenger_id', (int) $request->input('passenger_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', Carbon::createFromFormat('Y-m-d', (string) $request->input('from'), $tz)->startOfDay()->utc()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', Carbon::createFromFormat('Y-m-d', (string) $request->input('to'), $tz)->startOfDay()->addDay()->utc()));

        $meta = $this->pageMeta($query, $request, self::PER_PAGE, 0);
        $rides = $query->orderByDesc('id')
            ->skip(($meta['current_page'] - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get();

        return response()->json(['rides' => BodaAdminView::rides($rides)] + $meta);
    }

    /**
     * One ride
     *
     * With every offer that went out (who, how far, what they did), the
     * ratings, the ledger rows it produced, its SOS alerts (details in the SOS
     * queue), the passenger's reports and who shared a link (never the link).
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 12
     *
     * @response {"ride": {"id": 12, "status": "completed", "fare": 200.0, "commission": 30.0, "sos_open": false, "reports_open": 1, "offers": [{"id": 30, "rider_id": 4, "plate": "KMC001A", "status": "accepted", "distance_km": 0.8, "offered_at": "2026-12-03T10:00:01+00:00", "expires_at": "2026-12-03T10:00:21+00:00", "responded_at": "2026-12-03T10:00:09+00:00"}], "ratings": [{"rater": "passenger", "stars": 2, "comment": null, "created_at": "2026-12-03T10:15:00+00:00", "tags": ["late"]}], "ledger": [{"id": 8, "rider_id": 4, "ride_id": 12, "kind": "cash_commission", "amount": -30.0, "reference": "ride:12:cash_commission", "note": null, "created_by": null, "created_at": "2026-12-03T10:14:00+00:00"}], "sos": [], "reports": [{"id": 3, "side": "passenger", "reason": "lost_item", "note": "Blue umbrella", "status": "open", "created_at": "2026-12-03T10:20:00+00:00", "resolved_at": null}], "shares": [{"side": "passenger", "created_at": "2026-12-03T10:05:00+00:00"}]}}
     * @response 404 {"error": "That ride was not found.", "reason": "not_found"}
     */
    public function show(int $id): JsonResponse
    {
        $ride = BodaRide::find($id);
        if ($ride === null) {
            return BodaAdminView::notFound('ride');
        }

        $offers = BodaRideOffer::where('ride_id', $ride->id)->orderBy('offered_at')->orderBy('id')->get();
        $plates = BodaRider::whereIn('id', $offers->pluck('rider_id')->unique()->values())->pluck('plate', 'id');

        return response()->json(['ride' => BodaAdminView::rides([$ride])[0] + [
            'offers' => $offers->map(fn (BodaRideOffer $o): array => [
                'id' => (int) $o->id,
                'rider_id' => (int) $o->rider_id,
                'plate' => $plates[$o->rider_id] ?? null,
                'status' => $o->status->value,
                'distance_km' => (float) $o->distance_km,
                'offered_at' => BodaAdminView::time($o->offered_at),
                'expires_at' => BodaAdminView::time($o->expires_at),
                'responded_at' => BodaAdminView::time($o->responded_at),
            ])->values(),
            'ratings' => BodaRating::where('ride_id', $ride->id)->orderBy('id')->get()->map(fn (BodaRating $r): array => [
                'rater' => $r->rater,
                'stars' => (int) $r->stars,
                'comment' => $r->comment,
                'created_at' => BodaAdminView::time($r->created_at),
                'tags' => array_values($r->tags ?? []),
            ])->values(),
            'ledger' => BodaRiderLedgerEntry::where('ride_id', $ride->id)->orderBy('id')->get()
                ->map(fn (BodaRiderLedgerEntry $e): array => BodaAdminView::entry($e))->values(),
            // Who raised it and the people involved: GET super/boda/sos.
            'sos' => BodaRideSos::where('ride_id', $ride->id)->orderBy('id')->get()->map(fn (BodaRideSos $s): array => [
                'id' => (int) $s->id,
                'side' => $s->side,
                'status' => $s->status,
                'raised_count' => (int) $s->raised_count,
                'location' => ['lat' => (float) $s->latitude, 'lng' => (float) $s->longitude, 'accuracy' => $s->accuracy_m],
                'created_at' => BodaAdminView::time($s->created_at),
                'last_raised_at' => BodaAdminView::time($s->last_raised_at),
                'resolved_at' => BodaAdminView::time($s->resolved_at),
            ])->values(),
            'reports' => BodaRideReport::where('ride_id', $ride->id)->orderBy('id')->get()->map(fn (BodaRideReport $r): array => [
                'id' => (int) $r->id,
                'side' => $r->side,
                'reason' => $r->reason,
                'note' => $r->note,
                'status' => $r->status,
                'created_at' => BodaAdminView::time($r->created_at),
                'resolved_at' => BodaAdminView::time($r->resolved_at),
            ])->values(),
            // Never the token.
            'shares' => BodaRideShare::where('ride_id', $ride->id)->orderBy('id')->get(['side', 'created_at'])
                ->map(fn (BodaRideShare $s): array => ['side' => $s->side, 'created_at' => BodaAdminView::time($s->created_at)])->values(),
        ]]);
    }

    /**
     * Cancel a ride
     *
     * Closes any open ride (requested, accepted, arrived or in_progress), e.g.
     * one whose rider vanished mid-trip. No commission is charged. Both sides
     * are told. Audited.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 12
     *
     * @bodyParam reason string Stored as the cancellation reason, max 64. Example: rider_unreachable
     *
     * @response {"ride": {"id": 12, "status": "cancelled", "cancelled_by": "system", "cancellation_reason": "rider_unreachable"}}
     * @response 409 {"error": "This ride can no longer be cancelled.", "reason": "ride_closed", "status": "completed"}
     * @response 404 {"error": "That ride was not found.", "reason": "not_found"}
     */
    public function cancel(Request $request, Dispatcher $dispatcher, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), ['reason' => 'nullable|string|max:64']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $ride = BodaRide::find($id);
        if ($ride === null) {
            return BodaAdminView::notFound('ride');
        }

        $reason = $request->filled('reason') ? trim((string) $request->input('reason')) : 'support';

        return $this->closed($dispatcher->cancelBySystem($ride, $reason, RideStatus::OPEN), 'boda.ride.cancelled', ['reason' => $reason]);
    }

    /**
     * Complete a ride
     *
     * For a trip in progress the rider never completed: marks it complete and
     * paid in cash, and records the commission the rider owes, exactly as the
     * rider's own complete would. Audited.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 12
     *
     * @response {"ride": {"id": 12, "status": "completed", "fare": 200.0, "commission": 30.0}}
     * @response 409 {"error": "Only a ride in progress can be completed. This one is accepted.", "reason": "wrong_status", "status": "accepted"}
     * @response 404 {"error": "That ride was not found.", "reason": "not_found"}
     */
    public function complete(Dispatcher $dispatcher, int $id): JsonResponse
    {
        $ride = BodaRide::find($id);
        if ($ride === null) {
            return BodaAdminView::notFound('ride');
        }

        return $this->closed($dispatcher->completeBySystem($ride), 'boda.ride.completed', []);
    }

    /** @param  array<string, mixed>  $data */
    private function closed(DispatchResult $r, string $action, array $data): JsonResponse
    {
        if (! $r->ok) {
            return response()->json($r->body, $r->status);
        }

        $ride = $r->ride->refresh();

        // After the Dispatcher's own commit; the ride row is the record if this fails.
        try {
            AuditLogger::record(
                $action,
                $data + ['ride_id' => (int) $ride->id, 'rider_id' => $ride->rider_id, 'commission' => $ride->commission],
                subject: ['type' => 'boda_ride', 'id' => (string) $ride->id],
                brand: $ride->brand,
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['ride' => BodaAdminView::rides([$ride])[0]]);
    }
}
