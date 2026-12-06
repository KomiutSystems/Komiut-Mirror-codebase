<?php

namespace App\Http\Controllers\APIs\Dashboard\BookARide;

use App\Http\Controllers\Concerns\ResolvesDriverVehicle;
use App\Http\Controllers\Controller;
use App\Models\Queue;
use App\Models\VehicleUser;
use App\Services\Booking\ArrivalAlerts;
use App\Services\Booking\BookingCancellation;
use App\Services\Location\Bookability;
use App\Services\Location\VehicleLocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * @group Live tracking
 */
class VehicleLocationController extends Controller
{
    use ResolvesDriverVehicle;

    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * Broadcast the driver's position
     *
     * The driver app calls this every few seconds while on a trip. It updates the
     * live index and pushes a `vehicle.moved` event over Reverb on the trip's
     * private channel, so every passenger who booked this queue sees the vehicle
     * move in real time. Only the vehicle's crew/owner may broadcast for it.
     *
     * @authenticated
     *
     * @bodyParam queue_id integer The active trip (queue) id. Optional -- omit it
     *   and the trip is resolved from your own open assignment. Example: 7
     * @bodyParam route_id integer The route you went live on. This is what makes
     *   the bus bookable: the first ping on a route opens a live run on it
     *   (`queue_id` in the response), later pings on the same route reuse it,
     *   and a ping on a different route is a change of route. Send it on every
     *   ping while live. A stage queue never supplies one -- being in a stage's
     *   line is not being live. Required unless the bus is already on a live
     *   run: no bus (school buses too) broadcasts without a route. Example: 1973
     * @bodyParam latitude number required Current latitude. Example: -1.2833
     * @bodyParam longitude number required Current longitude. Example: 36.8167
     * @bodyParam accuracy number GPS accuracy in metres (0-5000). Example: 8
     * @bodyParam speed number GPS speed in km/h (0-200). Example: 22
     *
     * @response 202 {"status": "broadcasting", "heading": 74, "queue_id": 7, "live": true, "bookable": true, "reason": null, "message": null}
     * @response 422 {"error": "Choose the route you are driving to go live.", "reason": "route_required"}
     * @response 400 {"errors": {"route_id": ["The selected route id is invalid."]}}
     * @response 403 {"error": "You do not crew this vehicle."}
     * @response 403 {"error": "You have no active vehicle assignment."}
     */
    public function broadcastLocation(Request $request, VehicleLocationService $service)
    {
        $validator = Validator::make($request->all(), [
            'queue_id' => 'sometimes|integer|min:1|exists:queues,id',
            'route_id' => 'sometimes|integer|min:1|exists:routes,id',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|between:0,5000',
            'speed' => 'nullable|numeric|between:0,200',
            // When the phone's GPS actually produced this fix. Optional, but
            // send it: "live" is judged from THIS, not from when the ping
            // arrived, so a heartbeat re-sending a two-hour-old fix does not
            // paint the bus as live somewhere it left two hours ago.
            'fixed_at' => 'sometimes|date',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }

        // BEING LIVE AND BEING ON A TRIP ARE INDEPENDENT. This used to refuse
        // with 422 "You are not currently on a trip", which welded location
        // broadcasting to the queue lifecycle: a driver could not show on the
        // map while waiting at the stage, and a bus running with the app closed
        // and reopened mid-route could not start broadcasting at all. Going
        // live is a driver saying "I am here, on this route, with these seats";
        // the queue is a separate fact about the stage.
        //
        // The ASSIGNMENT is the authorisation boundary — vehicle() resolves the
        // caller's own open assignment and nothing else — so a queue is no
        // longer needed to prove anything.
        // A trip is optional CONTEXT, not a precondition. When the bus is on one
        // the ping carries the queue, so passengers who booked it keep the
        // moving pin; when it is not, the ping is still recorded and still
        // surfaces in `nearby`.
        //
        // The queue path is checked FIRST and keeps its own authorisation.
        // crews() admits the vehicle's OWNER as well as its crew, and resolving
        // through the assignment instead would have quietly withdrawn that --
        // narrowing who may broadcast is not part of decoupling it from trips.
        $queue = $this->trip($request);

        if ($queue !== null) {
            if (! $this->crews($queue)) {
                return response()->json(['error' => 'You do not crew this vehicle.'], 403);
            }

            $vehicleId = (int) $queue->vehicle_id;
        } else {
            $vehicle = $this->vehicle();
            if ($vehicle === null) {
                return $this->noAssignment();
            }

            $vehicleId = (int) $vehicle->id;
        }

        // A stage queue authorised the ping above and goes no further. Waiting
        // in a stage's line is not being live: only the route the driver chose
        // makes the bus bookable, so the ping carries the live run or nothing.
        // An ended run is not one either: a phone still naming it after the
        // trip ended must not keep the bus on it.
        $run = $queue !== null && $queue->isLive() && ! BookingCancellation::isTripOver($queue) ? $queue : null;

        // No route, no broadcast (school buses too): the route comes from
        // route_id, the live run the ping names, or the bus's own open live
        // run (an app naming a stale queue). Otherwise nothing is written.
        if ($run === null && ! $request->filled('route_id')) {
            $run = $this->currentLiveRun($vehicleId);
        }
        if ($run === null && ! $request->filled('route_id')) {
            return response()->json([
                'error' => 'Choose the route you are driving to go live.',
                'reason' => 'route_required',
            ], 422);
        }

        $location = $service->update(
            $vehicleId,
            (float) $request->latitude,
            (float) $request->longitude,
            $run,
            $request->filled('route_id') ? (int) $request->route_id : null,
            (int) auth()->id(),
            $request->filled('fixed_at') ? Carbon::parse((string) $request->fixed_at) : null,
            $request->filled('accuracy') ? (float) $request->input('accuracy') : null,
        );

        // "Your bus is arriving" for paid passengers it is now near. Never at
        // the cost of the ping: a failure here must not stop the bus showing
        // on the map. See ArrivalAlerts.
        if ($location->queue_id !== null) {
            try {
                $alertRun = $run?->id === (int) $location->queue_id ? $run : Queue::withoutGlobalScopes()->find($location->queue_id);
                if ($alertRun !== null) {
                    app(ArrivalAlerts::class)->check($alertRun, (float) $request->latitude, (float) $request->longitude);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // queue_id is the trip this ping belongs to -- created on this very
        // ping if the bus went live on a route with none. The driver app can
        // read it back rather than asking twice. `live` says whether this fix
        // will be shown as the bus's current position.
        $live = $location->recorded_at !== null
            && $location->recorded_at->gte(now()->subSeconds(VehicleLocationService::FRESH_SECONDS));
        [$bookable, $reason] = $this->bookability($live, $vehicleId, $queue, $request->filled('route_id'));

        return response()->json([
            'status' => 'broadcasting',
            'heading' => $location->heading,
            'queue_id' => $location->queue_id === null ? null : (int) $location->queue_id,
            'live' => $live,
            // Whether a passenger searching this route can find and book the
            // bus off this ping. `live` alone could not say it: a bus pinging
            // with no route is on the map and offered to nobody, and the
            // driver was told "broadcasting" all the same.
            'bookable' => $bookable,
            'reason' => $reason,
            'message' => $reason === null ? null : self::NOT_BOOKABLE[$reason],
        ], 202);
    }

    /** What the driver is told when passengers cannot see the bus. */
    private const NOT_BOOKABLE = [
        'stale_fix' => 'Your phone is not getting a fresh GPS position, so passengers cannot see you. Check that location is on.',
        'stage_queue' => 'Passengers cannot book you while you wait in a stage queue. Go live on the route you are driving to be bookable.',
        'trip_ended' => 'Your trip has ended, so passengers cannot book you. Go live on a route to start taking bookings again.',
        'no_route' => 'You are on the map, but passengers cannot book you. Choose the route you are driving to go live.',
        'school_bus' => 'This is a school bus: anyone who saved it can see you live. It is never offered to passengers.',
    ];

    /**
     * Can a passenger book this bus off this ping, and if not, why.
     *
     * Bookable means exactly what the passenger list asks of a bus
     * (BookARideQueuesAPIController::getQueues): a fresh fix, and an open
     * (Pending or Active) LIVE run on the vehicle -- the same test, so the
     * driver is never told one thing while passengers are shown another.
     * Everything else is a reason the driver can act on.
     *
     * @return array{0: bool, 1: ?string}
     */
    private function bookability(bool $live, int $vehicleId, ?Queue $named, bool $sentRoute): array
    {
        if (! $live) {
            return [false, 'stale_fix'];
        }

        // Uncached, like the map and the passenger list: a cached school-bus
        // answer let the ping disagree with both for up to ten minutes.
        $why = Bookability::forLiveVehicles([$vehicleId]);
        $reason = array_key_exists($vehicleId, $why) ? $why[$vehicleId] : Bookability::NO_ROUTE;
        if ($reason === null) {
            return [true, null];
        }
        // Never bookable, by design (see docs/school-bus-tracking.md).
        if ($reason === Bookability::SCHOOL_BUS) {
            return [false, 'school_bus'];
        }
        // The app names the trip it last knew about and stops sending a
        // route once it has one: the queue it names says what went wrong.
        if ($named !== null && ! $sentRoute) {
            return [false, $named->isLive() ? 'trip_ended' : 'stage_queue'];
        }

        return [false, 'no_route'];
    }

    /**
     * Stop broadcasting
     *
     * Called when the trip ends — the vehicle drops off the live map.
     *
     * @authenticated
     *
     * @bodyParam queue_id integer The trip (queue) id. Optional for a driver.
     *   Example: 7
     */
    public function stopBroadcasting(Request $request, VehicleLocationService $service)
    {
        $validator = Validator::make($request->all(), [
            'queue_id' => 'sometimes|integer|min:1|exists:queues,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }

        // Resolved from the assignment, not from a trip. Requiring one here was
        // worse than the same fault on the write path: a driver who ended their
        // trip and then tried to go offline had no live queue left to resolve,
        // so the stop was refused and the bus kept showing as broadcasting
        // until the record went stale on its own.
        $queue = $this->trip($request);

        if ($queue !== null) {
            if (! $this->crews($queue)) {
                return response()->json(['error' => 'You do not crew this vehicle.'], 403);
            }

            $vehicleId = (int) $queue->vehicle_id;
        } else {
            $vehicle = $this->vehicle();
            if ($vehicle === null) {
                return $this->noAssignment();
            }

            $vehicleId = (int) $vehicle->id;
        }

        $service->stop($vehicleId);

        return response()->json(['status' => 'stopped']);
    }

    /**
     * Live vehicles near me
     *
     * Returns broadcasting vehicles within radius (km) of a point — freshest and
     * nearest first — for the "matatus approaching my stop" map. Optionally
     * constrained to a route.
     *
     * @authenticated
     *
     * @queryParam latitude number required Your latitude. Example: -1.2921
     * @queryParam longitude number required Your longitude. Example: 36.8219
     * @queryParam radius number Search radius in km (default 5). Example: 3
     * @queryParam route_id integer Only vehicles on this route. Example: 5
     *
     * Every field is snake_case, like the rest of this API. `capacity`, `sacco`,
     * `route_id`, `route_name`, `queue_id` and `recorded_at` may be null.
     *
     * @response 200 {"vehicles": [{"vehicle_id": 3, "plate": "KDA001A", "capacity": 14, "sacco": "Super Metro", "route_id": 5, "route_name": "Nairobi - Thika", "queue_id": 7, "latitude": -1.29, "longitude": 36.82, "heading": 74, "distance_km": 0.4, "recorded_at": "2026-08-07T09:14:22+00:00"}]}
     */
    public function nearby(Request $request, VehicleLocationService $service)
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'radius' => 'numeric|nullable|min:0.1|max:50',
            'route_id' => 'integer|nullable|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }

        $vehicles = $service->nearby(
            (float) $request->latitude,
            (float) $request->longitude,
            $request->filled('radius') ? (float) $request->radius : 5.0,
            $request->filled('route_id') ? (int) $request->route_id : null,
        );

        return response()->json(['vehicles' => $vehicles]);
    }

    /** The authenticated user drives or owns this queue's vehicle. */
    /**
     * The trip being broadcast for.
     *
     * The driver app posts {vehicleId, latitude, longitude, routeId} every four
     * seconds and never sends queue_id, so a required queue_id 400'd every GPS
     * ping and the matatu never appeared on the live map.
     *
     * Resolving it from the caller's own assignment is also the better rule:
     * the dashboard still passes an explicit id (it broadcasts on behalf of a
     * vehicle it manages), but a driver does not have to name a queue at all,
     * and therefore cannot name someone else's. crews() still gates both paths.
     */
    private function trip(Request $request): ?Queue
    {
        if ($request->filled('queue_id')) {
            return Queue::with('vehicle')->find($request->input('queue_id'));
        }

        $vehicle = $this->vehicle();
        if ($vehicle === null) {
            return null;
        }

        // The live run only: a stage queue is not a trip a ping belongs to.
        return $this->currentLiveRun((int) $vehicle->id)?->load('vehicle');
    }

    private function crews(?Queue $queue): bool
    {
        if ($queue === null || $queue->vehicle === null) {
            return false;
        }
        $userId = auth()->id();

        return (int) $queue->vehicle->user_id === (int) $userId
            || VehicleUser::where('vehicle_id', $queue->vehicle_id)
                ->where('user_id', $userId)
                ->where('status', true)
                ->exists();
    }
}
