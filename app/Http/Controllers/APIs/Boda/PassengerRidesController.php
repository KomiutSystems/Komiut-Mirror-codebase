<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Enums\Boda\RideClass;
use App\Enums\Boda\RideStatus;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideReport;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\Presence;
use App\Services\Boda\Pricing;
use App\Services\Boda\Ratings;
use App\Services\Boda\RideReports;
use App\Services\Boda\RideView;
use App\Services\Boda\Tariffs;
use App\Services\Geo\GeoDistance;
use App\Services\Routing\Point;
use App\Services\Routing\Router;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — passenger rides
 *
 * On-demand boda rides. The fare is quoted upfront and the passenger pays it
 * to the rider directly, however the two agree; Komiut never handles it. A request is offered to one nearby rider at a
 * time; poll `rides/current` (or listen on `private-boda.ride.{id}`) for the
 * rider accepting, arriving, starting and completing, and on
 * `private-boda.ride.{id}.passenger` for the rider's live position.
 *
 * Refusals are `{error, reason}`: 409 for a state conflict, 422 otherwise.
 */
class PassengerRidesController extends Controller
{
    /** Pickup and drop-off closer than this (straight line) is not a trip. */
    private const MIN_TRIP_KM = 0.2;

    /** Cap on the riders_nearby count in a quote. */
    private const NEARBY_CAP = 20;

    private const PER_PAGE = 20;

    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly Pricing $pricing,
        private readonly Tariffs $tariffs,
        private readonly Presence $presence,
        private readonly Ratings $ratings,
        private readonly Router $router,
    ) {}

    /**
     * Quote a trip
     *
     * The upfront fare for a trip and how many riders are free nearby now.
     * Pass `fare` back as `expected_fare` when requesting.
     *
     * @authenticated
     *
     * @queryParam pickup_latitude number required Example: -1.2864
     * @queryParam pickup_longitude number required Example: 36.825
     * @queryParam dropoff_latitude number required Example: -1.2676
     * @queryParam dropoff_longitude number required Example: 36.8108
     * @queryParam class string Only `boda` for now. Example: boda
     *
     * @response 200 {"fare": 200.0, "distance_km": 3.4, "duration_minutes": 10, "currency": "KES", "riders_nearby": 3, "class": "boda", "route": {"polyline": "_p~iF~ps|U_ulLnnqC", "distance_m": 3400, "duration_s": 557}}
     * @response 422 {"error": "Your pickup and drop-off are the same place.", "reason": "same_place"}
     */
    public function quote(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), $this->pointRules() + [
            'class' => 'nullable|string|in:'.RideClass::Boda->value,
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        [$pLat, $pLng, $dLat, $dLng] = $this->points($request);
        if (($refused = $this->samePlace($pLat, $pLng, $dLat, $dLng)) !== null) {
            return $refused;
        }

        $brand = (string) (Context::get('brand') ?? '');
        if ($brand === '') {
            return response()->json(['error' => 'We could not tell which app this request came from.', 'reason' => 'no_brand'], 422);
        }

        $class = RideClass::from((string) ($request->input('class') ?: RideClass::Boda->value));
        $route = $this->router->route(new Point($pLat, $pLng), new Point($dLat, $dLng), withGeometry: true);
        $quote = $this->pricing->quote($pLat, $pLng, $dLat, $dLng, $brand, $class, $route);
        $tariff = $this->tariffs->for($brand, $class);
        $nearby = $this->presence->nearestAvailable($brand, $class, $pLat, $pLng, $tariff['search_radius_km'], self::NEARBY_CAP, [], (int) auth()->id());

        return response()->json($quote + [
            'riders_nearby' => count($nearby),
            'class' => $class->value,
            // The road to draw; null when not routed by road (outside the area, router off or down, snap too far).
            'route' => $route->source === 'road' && $route->polyline !== null ? [
                'polyline' => $route->polyline,
                'distance_m' => (int) round($route->distanceKm * 1000),
                'duration_s' => $route->displaySeconds(),
            ] : null,
        ]);
    }

    /**
     * Request a ride
     *
     * Creates the ride and offers it to the nearest free rider. Send an
     * `Idempotency-Key` header so a retried tap returns the same ride.
     *
     * @authenticated
     *
     * @bodyParam pickup_latitude number required Example: -1.2864
     * @bodyParam pickup_longitude number required Example: 36.825
     * @bodyParam pickup_address string Example: Kencom, Moi Avenue
     * @bodyParam dropoff_latitude number required Example: -1.2676
     * @bodyParam dropoff_longitude number required Example: 36.8108
     * @bodyParam dropoff_address string Example: Sarit Centre, Westlands
     * @bodyParam payment_method string Only `cash` for now. Example: cash
     * @bodyParam expected_fare number The quoted fare; a different current fare is refused with 409 fare_changed. Example: 200
     *
     * @response 201 {"ride": {"id": 12, "status": "requested", "class": "boda", "pickup": {"lat": -1.2864, "lng": 36.825, "address": "Kencom, Moi Avenue"}, "dropoff": {"lat": -1.2676, "lng": 36.8108, "address": "Sarit Centre, Westlands"}, "distance_km": 3.4, "duration_minutes": 10, "fare": 200.0, "currency": "KES", "payment_method": "cash", "paid": false, "cancelled_by": null, "cancellation_reason": null, "requested_at": "2026-12-03T10:00:00+03:00", "searching_until": "2026-12-03T10:03:00+03:00", "accepted_at": null, "arrived_at": null, "started_at": null, "completed_at": null, "cancelled_at": null, "can_cancel": true, "rider": null}}
     * @response 409 {"error": "The fare has changed. Please confirm the new price.", "reason": "fare_changed", "fare": 210.0, "quote": {"fare": 210.0, "distance_km": 3.6, "duration_minutes": 10, "currency": "KES"}}
     * @response 409 {"error": "You already have a ride in progress.", "reason": "open_ride_exists", "ride_id": 12}
     * @response 422 {"error": "No riders are available near you right now. Please try again shortly.", "reason": "no_riders_nearby"}
     */
    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), $this->pointRules() + [
            'pickup_address' => 'nullable|string|max:255',
            'dropoff_address' => 'nullable|string|max:255',
            'payment_method' => 'nullable|string|in:cash',
            'class' => 'nullable|string|in:'.RideClass::Boda->value,
            'expected_fare' => 'nullable|numeric|min:0',
        ], [
            'payment_method.in' => 'Boda fares are paid to the rider directly.',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        [$pLat, $pLng, $dLat, $dLng] = $this->points($request);
        if (($refused = $this->samePlace($pLat, $pLng, $dLat, $dLng)) !== null) {
            return $refused;
        }

        $trip = $v->validated();
        $expected = isset($trip['expected_fare']) ? (float) $trip['expected_fare'] : null;
        unset($trip['expected_fare']);

        $r = $this->dispatcher->request($request->user(), $trip, $expected);

        return response()->json($r->body, $r->status);
    }

    /**
     * My current ride
     *
     * The open ride (requested, accepted, arrived or in progress), or null.
     * A search this poll ends may come back once as `no_rider`; if a ride you
     * held turns null, GET `rides/{id}` for how it ended.
     *
     * @authenticated
     *
     * @response 200 {"ride": null}
     */
    public function current(): JsonResponse
    {
        $ride = BodaRide::where('passenger_id', auth()->id())
            ->whereIn('status', RideStatus::OPEN)
            ->orderByDesc('id')
            ->first();

        if ($ride === null) {
            return response()->json(['ride' => null]);
        }

        return response()->json(['ride' => RideView::forPassenger($this->dispatcher->healIfStalled($ride))]);
    }

    /**
     * My ride history
     *
     * Newest first, 20 a page.
     *
     * @authenticated
     *
     * @queryParam page integer Example: 1
     *
     * @response 200 {"current_page": 1, "last_page": 1, "total": 1, "rides": [{"id": 12, "status": "completed", "fare": 200.0, "...": "the ride shape"}]}
     */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['page' => 'nullable|integer|min:1']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $page = BodaRide::where('passenger_id', auth()->id())
            ->with(['rider.user', 'rider.presence', 'passengerRating', 'passengerReports'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'rides' => collect($page->items())->map(fn (BodaRide $r): array => RideView::forPassenger($r))->values(),
        ]);
    }

    /**
     * One of my rides
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 12
     *
     * @response 404 {"error": "That ride was not found.", "reason": "not_found"}
     */
    public function show(string $ride): JsonResponse
    {
        $found = $this->own($ride);
        if ($found === null) {
            return $this->notFound();
        }

        return response()->json(['ride' => RideView::forPassenger($this->dispatcher->healIfStalled($found))]);
    }

    /**
     * Cancel my ride
     *
     * Allowed until the trip starts. Cancelling twice returns the cancelled ride.
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 12
     *
     * @bodyParam reason string Why, in a few words. Example: changed_my_mind
     *
     * @response 409 {"error": "Your ride has started, so it can no longer be cancelled.", "reason": "ride_in_progress"}
     * @response 409 {"error": "This ride is already closed.", "reason": "ride_closed", "status": "completed"}
     */
    public function cancel(Request $request, string $ride): JsonResponse
    {
        $found = $this->own($ride);
        if ($found === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->all(), ['reason' => 'nullable|string|max:255']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $reason = $request->input('reason');
        $r = $this->dispatcher->cancelByPassenger($found, is_string($reason) ? $reason : null);

        return response()->json($r->body, $r->status);
    }

    /**
     * Rate my rider
     *
     * Once per ride, after it is completed.
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 12
     *
     * @bodyParam stars integer required 1 to 5. Example: 5
     * @bodyParam comment string Example: Careful rider, had a spare helmet.
     * @bodyParam tags string[] Only below 4 stars: unsafe_riding, no_helmet, overcharged, rude, late. Example: ["late"]
     *
     * @response 201 {"rating": {"ride_id": 12, "rater": "passenger", "stars": 5, "comment": "Careful rider, had a spare helmet.", "created_at": "2026-12-03T10:20:00+03:00", "tags": []}}
     * @response 422 {"error": "Tags are only for ratings below 4 stars.", "reason": "tags_not_allowed"}
     * @response 409 {"error": "You can rate a ride once it is completed.", "reason": "ride_not_completed"}
     * @response 409 {"error": "You have already rated this ride.", "reason": "already_rated"}
     */
    public function rate(Request $request, string $ride): JsonResponse
    {
        $found = $this->own($ride);
        if ($found === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->all(), [
            'stars' => 'required|integer|between:1,5',
            'comment' => 'nullable|string|max:500',
            'tags' => 'nullable|array|max:5',
            'tags.*' => 'string|distinct|in:'.implode(',', BodaRating::PASSENGER_TAGS),
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $stars = (int) $request->input('stars');
        $tags = array_values((array) ($request->input('tags') ?? []));
        if ($tags !== [] && $stars >= 4) {
            return response()->json(['error' => 'Tags are only for ratings below 4 stars.', 'reason' => 'tags_not_allowed'], 422);
        }

        $comment = $request->input('comment');
        $r = $this->ratings->rate($found, BodaRating::PASSENGER, $stars, is_string($comment) ? $comment : null, $tags);

        return response()->json($r->body, $r->status);
    }

    /**
     * Report a problem
     *
     * On my own ride, once it has ended and up to 7 days after. One open report
     * per reason per ride: a repeat returns the same report, its note unchanged.
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 12
     *
     * @bodyParam reason string required paid_more_than_fare, unsafe, lost_item or other. Example: lost_item
     * @bodyParam note string Up to 200 characters. Example: Left a blue umbrella on the bike.
     *
     * @response 201 {"report": {"id": 3, "ride_id": 12, "reason": "lost_item", "note": "Left a blue umbrella on the bike.", "status": "open", "created_at": "2026-12-03T07:30:00+00:00"}}
     * @response 409 {"error": "You can report a ride once it has ended.", "reason": "ride_not_ended", "status": "in_progress"}
     * @response 409 {"error": "This ride never had a rider.", "reason": "not_reportable", "status": "no_rider"}
     * @response 409 {"error": "Reports can be made up to 7 days after a ride.", "reason": "report_window_closed"}
     * @response 404 {"error": "That ride was not found.", "reason": "not_found"}
     */
    public function report(Request $request, RideReports $reports, string $ride): JsonResponse
    {
        $found = $this->own($ride);
        if ($found === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->all(), [
            'reason' => 'required|string|in:'.implode(',', BodaRideReport::REASONS),
            'note' => 'nullable|string|max:200',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $note = $request->input('note');
        $r = $reports->report($found, $request->user(), (string) $request->input('reason'), is_string($note) ? $note : null);

        return response()->json($r->body, $r->status);
    }

    /** @return array<string, string> */
    private function pointRules(): array
    {
        return [
            'pickup_latitude' => 'required|numeric|between:-90,90',
            'pickup_longitude' => 'required|numeric|between:-180,180',
            'dropoff_latitude' => 'required|numeric|between:-90,90',
            'dropoff_longitude' => 'required|numeric|between:-180,180',
        ];
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} */
    private function points(Request $request): array
    {
        return [
            (float) $request->input('pickup_latitude'),
            (float) $request->input('pickup_longitude'),
            (float) $request->input('dropoff_latitude'),
            (float) $request->input('dropoff_longitude'),
        ];
    }

    private function samePlace(float $pLat, float $pLng, float $dLat, float $dLng): ?JsonResponse
    {
        if (GeoDistance::km($pLat, $pLng, $dLat, $dLng) >= self::MIN_TRIP_KM) {
            return null;
        }

        return response()->json(['error' => 'Your pickup and drop-off are the same place.', 'reason' => 'same_place'], 422);
    }

    /** The caller's own ride, or null (someone else's is indistinguishable from none). */
    private function own(string $id): ?BodaRide
    {
        return BodaRide::where('id', (int) $id)->where('passenger_id', auth()->id())->first();
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'That ride was not found.', 'reason' => 'not_found'], 404);
    }
}
