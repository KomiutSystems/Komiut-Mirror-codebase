<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Enums\Boda\RideStatus;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRide;
use App\Services\Boda\Safety\SafetyLocale;
use App\Services\Boda\Safety\SosAlerts;
use App\Services\Boda\Safety\TripShares;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — safety
 *
 * Share a live trip link with emergency contacts, and raise an SOS. Both sides
 * share one implementation; the passenger refuses with `ride_closed`, the rider
 * with `wrong_status`. Texts go out in Accept-Language, else the device's locale.
 * Send a new Idempotency-Key for a deliberate "Try again": the same key replays.
 */
class RideSafetyController extends Controller
{
    public function __construct(
        private readonly TripShares $shares,
        private readonly SosAlerts $sos,
    ) {}

    /**
     * Share my trip
     *
     * One link per ride, live until the ride ends or the share is deleted. A
     * repeat returns the same link and texts only contacts not texted yet.
     * Omit contact_ids to text every contact.
     *
     * @authenticated
     *
     * @urlParam ride integer required Example: 12
     *
     * @bodyParam contact_ids integer[] Example: [1, 2]
     *
     * @response 200 {"share": {"url": "https://komiut.com/t/AbC", "texted": [1], "failed": [2]}}
     * @response 409 {"error": "This ride is not under way.", "reason": "ride_closed", "status": "completed"}
     * @response 422 {"error": "Choose your own emergency contacts.", "reason": "unknown_contact", "contact_ids": [9]}
     */
    public function passengerShare(Request $request, string $ride): JsonResponse
    {
        $found = $this->passengerRide($ride);

        return $found === null ? $this->notFound() : $this->share($request, $found, TripShares::PASSENGER, null, 'ride_closed');
    }

    /**
     * Stop sharing my trip
     *
     * The link stops working at once.
     *
     * @authenticated
     *
     * @response 200 {"share": null}
     */
    public function passengerUnshare(string $ride): JsonResponse
    {
        $found = $this->passengerRide($ride);
        if ($found === null) {
            return $this->notFound();
        }
        $r = $this->shares->revoke($found, TripShares::PASSENGER, (int) auth()->id());

        return response()->json($r->body, $r->status);
    }

    /**
     * SOS
     *
     * Alerts Komiut operations with the location, starts the share if there is
     * none and texts every contact the link. A repeat (new Idempotency-Key)
     * updates the location and texts only the ones that failed.
     *
     * @authenticated
     *
     * @bodyParam latitude number required Example: -1.2864
     * @bodyParam longitude number required Example: 36.825
     * @bodyParam accuracy number Metres. Example: 12
     *
     * @response 200 {"sos": {"id": 7, "share": {"url": "https://komiut.com/t/AbC"}, "texted": [1, 2], "failed": []}}
     */
    public function passengerSos(Request $request, string $ride): JsonResponse
    {
        $found = $this->passengerRide($ride);

        return $found === null ? $this->notFound() : $this->raise($request, $found, TripShares::PASSENGER, null, 'ride_closed');
    }

    /**
     * Share my trip (rider)
     *
     * @authenticated
     *
     * @response 200 {"share": {"url": "https://komiut.com/t/AbC", "texted": [1], "failed": []}}
     * @response 409 {"error": "This ride is not under way.", "reason": "wrong_status", "status": "completed"}
     */
    public function riderShare(Request $request, string $ride): JsonResponse
    {
        [$rider, $refused] = RiderController::resolveRider();
        if ($refused !== null) {
            return $refused;
        }
        $found = $this->riderRide($ride, (int) $rider->id);

        return $found === null ? $this->notFound() : $this->share($request, $found, TripShares::RIDER, (int) $rider->id, 'wrong_status');
    }

    /**
     * Stop sharing my trip (rider)
     *
     * @authenticated
     *
     * @response 200 {"share": null}
     */
    public function riderUnshare(string $ride): JsonResponse
    {
        [$rider, $refused] = RiderController::resolveRider();
        if ($refused !== null) {
            return $refused;
        }
        $found = $this->riderRide($ride, (int) $rider->id);
        if ($found === null) {
            return $this->notFound();
        }
        $r = $this->shares->revoke($found, TripShares::RIDER, (int) auth()->id());

        return response()->json($r->body, $r->status);
    }

    /**
     * SOS (rider)
     *
     * @authenticated
     *
     * @response 200 {"sos": {"id": 7, "share": {"url": "https://komiut.com/t/AbC"}, "texted": [1], "failed": []}}
     */
    public function riderSos(Request $request, string $ride): JsonResponse
    {
        [$rider, $refused] = RiderController::resolveRider();
        if ($refused !== null) {
            return $refused;
        }
        $found = $this->riderRide($ride, (int) $rider->id);

        return $found === null ? $this->notFound() : $this->raise($request, $found, TripShares::RIDER, (int) $rider->id, 'wrong_status');
    }

    private function share(Request $request, BodaRide $ride, string $side, ?int $riderId, string $refusal): JsonResponse
    {
        $v = Validator::make($request->all(), ['contact_ids' => 'nullable|array|max:3', 'contact_ids.*' => 'integer|distinct']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $ids = $request->input('contact_ids');
        $r = $this->shares->share($ride, $side, $request->user(), $riderId,
            is_array($ids) ? array_map('intval', $ids) : null,
            SafetyLocale::for($request, (int) auth()->id(), $side), RideStatus::RIDER_OPEN, $refusal);

        return response()->json($r->body, $r->status);
    }

    private function raise(Request $request, BodaRide $ride, string $side, ?int $riderId, string $refusal): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|between:0,5000',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $accuracy = $request->input('accuracy');
        $r = $this->sos->raise($ride, $side, $request->user(), $riderId,
            (float) $request->input('latitude'), (float) $request->input('longitude'), $accuracy === null ? null : (float) $accuracy,
            SafetyLocale::for($request, (int) auth()->id(), $side), RideStatus::RIDER_OPEN, $refusal);

        return response()->json($r->body, $r->status);
    }

    private function passengerRide(string $id): ?BodaRide
    {
        return BodaRide::where('id', (int) $id)->where('passenger_id', auth()->id())->first();
    }

    private function riderRide(string $id, int $riderId): ?BodaRide
    {
        return BodaRide::where('id', (int) $id)->where('rider_id', $riderId)->first();
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'That ride was not found.', 'reason' => 'not_found'], 404);
    }
}
