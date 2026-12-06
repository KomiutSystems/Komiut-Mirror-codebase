<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Enums\Boda\OfferStatus;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\DispatchResult;
use App\Services\Boda\Ratings;
use App\Services\Boda\RideView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — rider rides
 *
 * The rider's side of a trip: take or pass on an offer, then arrived, start,
 * complete (the rider confirms the cash) or hand the ride back before the
 * start, when it goes to the next rider. Offers and rides are only ever the
 * caller's own; anyone else's is a 404.
 *
 * Only approved riders get and take offers. A ride already taken can be
 * finished by its rider whatever happens to their account meanwhile, so the
 * passenger is never left on an open ride.
 */
class RiderRidesController extends Controller
{
    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly Ratings $ratings,
    ) {}

    /**
     * My current offer
     *
     * The ride offered to me right now, or null. Poll it every few seconds
     * while online (the `boda.offer` socket event only speeds it up). Count
     * down from `expires_at`.
     *
     * @authenticated
     *
     * @response 200 {"offer": {"id": 31, "ride_id": 812, "status": "pending", "pickup": {"lat": -1.2864, "lng": 36.825, "address": "Kencom"}, "dropoff": {"lat": -1.2676, "lng": 36.8108, "address": "Sarit Centre"}, "fare": 200.0, "currency": "KES", "payment_method": "cash", "distance_km": 3.4, "duration_minutes": 10, "distance_to_pickup_km": 0.4, "offered_at": "2026-12-03T07:00:00+00:00", "expires_at": "2026-12-03T07:00:20+00:00", "seconds_left": 18}}
     */
    public function offer(): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider(true);
        if ($error !== null) {
            return $error;
        }

        $offer = $this->dispatcher->currentOfferFor($rider);

        return response()->json(['offer' => $offer !== null ? RideView::offer($offer) : null]);
    }

    /** An owned historical offer; reading never heals dispatch or reveals passenger identity. */
    public function showOffer(string $offer): JsonResponse
    {
        $id = ltrim($offer, '0');
        $maximum = (string) PHP_INT_MAX;
        $brand = Context::get('brand');
        if ($id === '' || ! ctype_digit($id) || strlen($id) > strlen($maximum)
            || (strlen($id) === strlen($maximum) && strcmp($id, $maximum) > 0)
            || ! is_string($brand) || $brand === '') {
            return $this->offerNotFound();
        }

        $row = BodaRideOffer::whereKey((int) $id)->where('brand', $brand)
            ->whereHas('rider', fn ($query) => $query->where('user_id', (int) auth()->id())->where('brand', $brand))
            ->whereHas('ride', fn ($query) => $query->where('brand', $brand))
            ->with('ride')->first();

        return $row === null ? $this->offerNotFound()
            : response()->json(['offer' => RideView::historicalOffer($row)]);
    }

    /**
     * Take an offer
     *
     * @authenticated
     *
     * @urlParam offer integer required Example: 31
     *
     * @response 200 {"ride": {"id": 812, "status": "accepted", "fare": 200.0, "can_cancel": true, "commission": 30.0, "kept": 170.0, "passenger": {"name": "Jane W", "phone": "254700000001"}}}
     * @response 409 {"error": "This ride is no longer available.", "reason": "offer_gone"}
     * @response 409 {"error": "Finish your current ride before taking another.", "reason": "already_on_a_ride"}
     */
    public function accept(int $offer): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider(true);
        if ($error !== null) {
            return $error;
        }

        $row = $this->ownOffer($rider, $offer);
        if ($row === null) {
            return $this->offerNotFound();
        }

        return $this->reply($this->dispatcher->accept($rider, $row));
    }

    /**
     * Pass on an offer
     *
     * The ride goes to the next nearest rider. Repeating it is harmless.
     *
     * @authenticated
     *
     * @urlParam offer integer required Example: 31
     *
     * @response 200 {"declined": true, "offer_id": 31}
     * @response 409 {"error": "You took this ride. Hand it back from the ride instead.", "reason": "already_accepted", "ride_id": 812}
     */
    public function decline(int $offer): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider(true);
        if ($error !== null) {
            return $error;
        }

        $row = $this->ownOffer($rider, $offer);
        if ($row === null) {
            return $this->offerNotFound();
        }
        if ($row->status === OfferStatus::Accepted) {
            return response()->json([
                'error' => 'You took this ride. Hand it back from the ride instead.',
                'reason' => 'already_accepted',
                'ride_id' => (int) $row->ride_id,
            ], 409);
        }

        return $this->reply($this->dispatcher->decline($rider, $row));
    }

    /**
     * One of my rides
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 812
     *
     * @response 200 {"ride": {"id": 812, "status": "in_progress", "fare": 200.0, "can_cancel": false, "commission": 30.0, "kept": 170.0, "passenger": {"name": "Jane W", "phone": "254700000001"}}}
     * @response 404 {"error": "That ride was not found.", "reason": "not_found"}
     */
    public function show(int $ride): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $row = $this->ownRide($rider, $ride);
        if ($row === null) {
            return $this->rideNotFound();
        }

        return response()->json(['ride' => RideView::forRider($row)]);
    }

    /**
     * I have arrived at the pickup
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 812
     *
     * @response 200 {"ride": {"id": 812, "status": "arrived"}}
     * @response 409 {"error": "This ride is cancelled, so that step does not apply.", "reason": "wrong_status", "status": "cancelled"}
     */
    public function arrived(int $ride): JsonResponse
    {
        return $this->step($ride, fn (BodaRide $r, BodaRider $me): DispatchResult => $this->dispatcher->arrived($r, $me));
    }

    /**
     * Start the trip
     *
     * From arrived, or straight from accepted. The passenger can no longer
     * cancel after this.
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 812
     *
     * @response 200 {"ride": {"id": 812, "status": "in_progress"}}
     */
    public function start(int $ride): JsonResponse
    {
        return $this->step($ride, fn (BodaRide $r, BodaRider $me): DispatchResult => $this->dispatcher->start($r, $me));
    }

    /**
     * Complete the trip
     *
     * The passenger pays the fare to me directly, however we agree. Completing
     * adds the platform's commission to what I owe (see earnings).
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 812
     *
     * @response 200 {"ride": {"id": 812, "status": "completed", "paid": true, "fare": 200.0, "commission": 30.0, "kept": 170.0}}
     */
    public function complete(int $ride): JsonResponse
    {
        return $this->step($ride, fn (BodaRide $r, BodaRider $me): DispatchResult => $this->dispatcher->complete($r, $me));
    }

    /**
     * Hand the ride back
     *
     * Before the trip starts only. The passenger is not stranded: the ride
     * goes to the next nearest rider, never back to me.
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 812
     *
     * @bodyParam reason string Why, in a few words. Example: Bike broke down
     *
     * @response 200 {"ride": {"id": 812, "status": "requested", "can_cancel": false, "passenger": null}}
     * @response 409 {"error": "You have started this ride. Complete it instead.", "reason": "ride_in_progress"}
     */
    public function cancel(Request $request, int $ride): JsonResponse
    {
        return $this->step($ride, fn (BodaRide $r, BodaRider $me): DispatchResult => $this->dispatcher->cancelByRider(
            $r,
            $me,
            $request->filled('reason') ? (string) $request->input('reason') : null,
        ), $request, ['reason' => 'nullable|string|max:255']);
    }

    /**
     * Rate the passenger
     *
     * Once, after the ride is completed.
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 812
     *
     * @bodyParam stars integer required 1 to 5. Example: 5
     * @bodyParam comment string Example: Ready at the pickup.
     *
     * @response 201 {"rating": {"ride_id": 812, "rater": "rider", "stars": 5, "comment": "Ready at the pickup.", "created_at": "2026-12-03T07:30:00+00:00"}}
     * @response 409 {"error": "You have already rated this ride.", "reason": "already_rated"}
     * @response 409 {"error": "You can rate a ride once it is completed.", "reason": "ride_not_completed"}
     */
    public function rate(Request $request, int $ride): JsonResponse
    {
        return $this->step($ride, fn (BodaRide $r): DispatchResult => $this->ratings->rate(
            $r,
            BodaRating::RIDER,
            (int) $request->input('stars'),
            $request->filled('comment') ? (string) $request->input('comment') : null,
        ), $request, [
            'stars' => 'required|integer|between:1,5',
            'comment' => 'nullable|string|max:500',
        ]);
    }

    /**
     * My ride history
     *
     * Newest first, 20 a page. Rides I handed back are not listed.
     *
     * @authenticated
     *
     * @queryParam page integer Example: 1
     *
     * @response 200 {"rides": [{"id": 812, "status": "completed", "fare": 200.0, "commission": 30.0}], "current_page": 1, "last_page": 1, "total": 1}
     */
    public function index(Request $request): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), ['page' => 'nullable|integer|min:1']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $page = BodaRide::where('rider_id', $rider->id)
            ->with('passenger')
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'page', $request->filled('page') ? (int) $request->input('page') : null);

        return response()->json([
            'rides' => collect($page->items())->map(fn (BodaRide $r): array => RideView::forRider($r))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    /**
     * Resolve the rider and their own ride, validate the body, then run $action.
     *
     * @param  callable(BodaRide, BodaRider): DispatchResult  $action
     * @param  array<string, string>  $rules
     */
    private function step(int $rideId, callable $action, ?Request $request = null, array $rules = []): JsonResponse
    {
        [$rider, $error] = RiderController::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $ride = $this->ownRide($rider, $rideId);
        if ($ride === null) {
            return $this->rideNotFound();
        }

        if ($request !== null && $rules !== []) {
            $v = Validator::make($request->all(), $rules);
            if ($v->fails()) {
                return response()->json(['errors' => $v->messages()], 400);
            }
        }

        return $this->reply($action($ride, $rider));
    }

    private function ownRide(BodaRider $rider, int $rideId): ?BodaRide
    {
        return BodaRide::where('id', $rideId)->where('rider_id', $rider->id)->first();
    }

    private function ownOffer(BodaRider $rider, int $offerId): ?BodaRideOffer
    {
        return BodaRideOffer::where('id', $offerId)->where('rider_id', $rider->id)->first();
    }

    private function reply(DispatchResult $r): JsonResponse
    {
        return response()->json($r->body, $r->status);
    }

    private function rideNotFound(): JsonResponse
    {
        return response()->json(['error' => 'That ride was not found.', 'reason' => 'not_found'], 404);
    }

    private function offerNotFound(): JsonResponse
    {
        return response()->json(['error' => 'That offer was not found.', 'reason' => 'not_found'], 404);
    }
}
