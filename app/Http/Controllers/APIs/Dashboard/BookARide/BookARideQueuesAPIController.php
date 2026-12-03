<?php

namespace App\Http\Controllers\APIs\Dashboard\BookARide;

use App\Enums\BookingType;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Concerns\PaginatesResults;
use App\Http\Controllers\Controller;
use App\Jobs\SendFCMJob;
use App\Models\Booking;
use App\Models\FirebaseToken;
use App\Models\Place;
use App\Models\Queue;
use App\Models\QueueStatus;
use App\Models\SeatArrangement;
use App\Models\SeatBooking;
use App\Models\Vehicle;
use App\Models\VehicleLocation;
use App\Services\Booking\SegmentSeatAvailability;
use App\Services\Fares\BusFares;
use App\Services\Fares\FareResolver;
use App\Services\Location\VehicleLocationService;
use App\Services\School\SchoolBuses;
use App\Services\Sql\LikeSql;
use App\Services\Sql\PlateSql;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Book a ride
 */
class BookARideQueuesAPIController extends Controller
{
    use PaginatesResults;

    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * List available trips (queues)
     *
     * Live vehicles queued to depart, optionally narrowed to a pickup→dropoff
     * pair. Stops are matched by id (not name): a route qualifies only if it has
     * the pickup stop before the dropoff stop (by distance) on the same route.
     * School buses are never listed.
     *
     * @authenticated
     *
     * @queryParam from_id integer Pickup stop (place) id. Example: 12
     * @queryParam to_id integer Dropoff stop (place) id. Example: 18
     * @queryParam sacco string Exact SACCO name to filter by. Example: Nairobi CBD SACCO
     * @queryParam search string Match vehicle plate or fleet number. Example: KDA
     * @queryParam page integer Page number (20 per page). Example: 1
     */
    public function getQueues(Request $request, SegmentSeatAvailability $seatAvailability)
    {
        $page = $request->has('page') ? intval($request->page) : 1;
        $page--;
        $offset = $page * 20;
        $statuses = QueueStatus::where('status', 'Active')->orWhere('status', 'Pending')->pluck('id');
        $queues = Queue::select('queues.*')->with(['terminus', 'queue_status', 'vehicle.sacco',
            'vehicle.seat', 'route.route_stages.place', 'route.from', 'route.to',
            'terminus.place'])->whereIn('queue_status_id', $statuses)
            // LIVE RUNS ONLY. A place in a stage's line is not an offer: the
            // driver goes live by choosing the route they are running, and that
            // run is what a passenger books. A stage queue used to be listed
            // whenever its bus was broadcasting, on whatever route the stage
            // implied -- KDN 458N, live on Nairobi - Thika, showed up queued
            // at Ambassadeur on Ambassadeur - Alsops (2026-10-06).
            ->where('queues.kind', Queue::KIND_LIVE);

        // A BUS IS AVAILABLE WHEN IT IS LIVE, NOT WHEN IT IS QUEUED. Decided
        // 2026-09-12. At the main terminus passengers walk on and pay the
        // conductor; the booking flow is for the bus on the road, and the
        // driver's phone broadcasting is the offer. So only trips whose bus
        // has pinged inside the live window are listed -- a queue whose driver
        // has not gone live is not on offer, and a bus that has gone quiet
        // drops off. Going live on a route creates the trip (LiveRun), which
        // is why a live bus always has a row here to be listed.
        //
        // vehicle_locations keeps one row per vehicle, so this is one indexed
        // lookup per queue, not a scan.
        $queues = $queues->whereExists(function ($q) {
            $q->selectRaw('1')
                ->from('vehicle_locations as live')
                ->whereColumn('live.vehicle_id', 'queues.vehicle_id')
                ->where('live.broadcasting', true)
                ->where('live.recorded_at', '>=', now()->subSeconds(VehicleLocationService::FRESH_SECONDS));
        });

        // A school bus is live on a route like any matatu, but it carries
        // children and is never offered to passengers, in either brand. See
        // docs/school-bus-tracking.md.
        SchoolBuses::excludeFrom($queues, 'queues.vehicle_id');

        if ($request->sacco != '') {
            $queues = $queues->whereHas('vehicle.sacco', function ($query) use ($request) {
                $query->where('name', $request->sacco);
            });
        }
        // Only filter when a term was actually typed. An empty box turns this
        // into LIKE '%%' on every column in the group, OR'd with any whereHas
        // below — none of it indexable. The guard wraps the WHOLE group on
        // purpose: guarding one column leaves the orWhere siblings matching
        // unconditionally, which is worse than no guard.
        if (filled($request->search)) {
            $queues = $queues->whereHas('vehicle', function ($query) use ($request) {
                $query->whereRaw(PlateSql::matchSql('plate'), [PlateSql::matchBinding((string) $request->search)])
                    ->orWhere('fleet_no', LikeSql::op(), '%'.$request->search.'%');
            });
        }

        // Direction-aware pickup/dropoff filter by stop id.
        if (intval($request->from_id) > 0 && intval($request->to_id) > 0) {
            $queues = $queues->join('route_stages as pickup', 'pickup.route_id', 'queues.route_id')
                ->join('route_stages as dropoff', function ($join) {
                    $join->on('dropoff.route_id', 'pickup.route_id')->on('pickup.distance', '<', 'dropoff.distance');
                })
                ->where('pickup.place_id', intval($request->from_id))
                ->where('dropoff.place_id', intval($request->to_id))
                ->distinct();
        }

        $__meta = $this->pageMeta($queues, $request, 20);
        $queues = $queues->skip($offset)->take(20)
            ->orderBy('queues.created_at', 'DESC')->get();

        // Attach a REAL free-seat count per queue. Without it the app fell back
        // to raw vehicle capacity and could offer a full matatu as available.
        $this->attachAvailableSeats($queues, $seatAvailability, $request);
        $this->attachFares($queues, $request);

        // Where each bus is right now, so the list can say "2 km away, heading
        // your way" instead of only naming a plate. One query for the page.
        $positions = VehicleLocation::withoutGlobalScopes()
            ->whereIn('vehicle_id', $queues->pluck('vehicle_id')->all())
            ->get()
            ->keyBy('vehicle_id');
        foreach ($queues as $queue) {
            $live = $positions->get($queue->vehicle_id);
            $queue->setAttribute('live', $live === null ? null : [
                'latitude' => (float) $live->latitude,
                'longitude' => (float) $live->longitude,
                'heading' => $live->heading === null ? null : (int) $live->heading,
                'recorded_at' => $live->recorded_at?->toIso8601String(),
                'age_seconds' => $live->recorded_at === null ? null : max(0, (int) now()->diffInSeconds($live->recorded_at, true)),
            ]);
        }

        return response()->json(array_merge(['queues' => $queues], $__meta));
    }

    /**
     * Stamp each queue with `fare`: what THIS bus charges for the passenger's
     * stops (the route's ends when none are given). Two buses on one route can
     * differ now that crew set their own price, so the list says which costs
     * what. Exactly what addBooking will charge per seat. One query for the
     * page's crew prices; SACCO prices come from the cached bundle.
     *
     * @param  Collection<int, Queue>  $queues
     */
    private function attachFares($queues, Request $request): void
    {
        if ($queues->isEmpty()) {
            return;
        }

        $fares = app(FareResolver::class);
        $crew = BusFares::load($queues->pluck('vehicle_id')->all());
        $from = intval($request->from_id) > 0 ? intval($request->from_id) : null;
        $to = intval($request->to_id) > 0 ? intval($request->to_id) : null;

        foreach ($queues as $queue) {
            if ($queue->vehicle === null || $queue->route === null) {
                $queue->setAttribute('fare', null);

                continue;
            }
            $q = $fares->quoteForBus(
                (int) $queue->vehicle_id,
                (int) $queue->vehicle->sacco_id,
                (int) $queue->route_id,
                $from ?? (int) $queue->route->from_id,
                $to ?? (int) $queue->route->to_id,
                null,
                $crew[(int) $queue->vehicle_id][(int) $queue->route_id] ?? [],
            );
            $queue->setAttribute('fare', $q['amount'] === null ? null : [
                'amount' => $q['amount'],
                'usual' => $q['usual'],
                'set_by_crew' => in_array($q['source'], ['crew', 'crew_scaled'], true),
                'is_fallback' => $q['is_fallback'],
            ]);
        }
    }

    /**
     * Stamp each queue with `total_seats` (physical capacity) and
     * `available_seats` (real seats free right now), so the app never falls
     * back to raw capacity and shows a full vehicle as bookable.
     *
     * Occupancy reuses SegmentSeatAvailability — the same segment-aware source
     * of truth the seat map and addBooking use — so what's shown free here can't
     * be rejected at booking time. When both pickup/dropoff are supplied the
     * count is for that segment; otherwise it's the whole route (the service's
     * conservative [0, ∞) fallback).
     *
     * N+1: the list can be long, and occupiedSeatIds() runs one query per queue.
     * We first fetch, in ONE query, the ids of queues that actually hold a live
     * seat row, and only run the per-queue occupancy query for those. Freshly
     * queued, still-empty matatus (the common case) cost no extra query and just
     * report full capacity. A single shared $seatAvailability instance also
     * memoises route-stage positions, so queues on the same route resolve their
     * stop order once rather than per row.
     *
     * @param  Collection<int, Queue>  $queues
     */
    private function attachAvailableSeats($queues, SegmentSeatAvailability $seatAvailability, Request $request): void
    {
        if ($queues->isEmpty()) {
            return;
        }

        // Segment-aware only when BOTH ends are known; otherwise count against
        // the whole route.
        $from = intval($request->from_id) > 0 ? intval($request->from_id) : null;
        $to = intval($request->to_id) > 0 ? intval($request->to_id) : null;
        if ($from === null || $to === null) {
            $from = $to = null;
        }

        // One query for the whole page: which of these queues holds any active
        // seat row at all. A queue with none cannot have an occupied seat, so we
        // skip its per-queue occupancy query and report full capacity.
        $bookedQueueIds = array_flip(
            Booking::withoutGlobalScopes()
                ->whereIn('queue_id', $queues->pluck('id')->all())
                ->where('status', true)
                ->whereHas('seats', fn ($q) => $q->where('status', true))
                ->distinct()
                ->pluck('queue_id')
                ->map(fn ($id) => (int) $id)
                ->all()
        );

        foreach ($queues as $queue) {
            $total = (int) ($queue->vehicle?->seat?->seats ?? 0);

            $occupied = isset($bookedQueueIds[(int) $queue->id])
                ? count($seatAvailability->occupiedSeatIds($queue, $from, $to))
                : 0;

            $queue->setAttribute('total_seats', $total);
            $queue->setAttribute('available_seats', max(0, $total - $occupied));
        }
    }

    /**
     * Create a booking (reserve seats)
     *
     * Reserves seats on a queue. The fare is resolved server-side from the SACCO's
     * pricing (the client's amount is ignored), the seat check + reservation run
     * inside a locked transaction so two passengers can't grab the same seat, and
     * the occupancy check shares one definition with the seat map. Returns the
     * server-set `amount` to charge next.
     *
     * @authenticated
     *
     * @bodyParam id integer required The queue (trip) id. Example: 7
     * @bodyParam passengers integer How many people are travelling (1-5). Send this and let the server label the seats; `seats` is then optional. Example: 2
     * @bodyParam seats string Comma-separated seat-arrangement ids, e.g. "[3,4]" -- labels only, since a booking is not a seat hold. Required only when `passengers` is absent. Example: [3,4]
     * @bodyParam name string required Passenger name. Example: Jane Doe
     * @bodyParam phone string required Payer phone (10–12 digits). Example: 0712345678
     * @bodyParam fromId integer Pickup stop (place) id; defaults to the route origin. Example: 12
     * @bodyParam toId integer Dropoff stop (place) id; defaults to the route destination. Example: 18
     * @bodyParam expected_fare number The per-seat fare the passenger was shown; a different current fare is refused with 409 `fare_changed` and the new `fare`. Example: 120
     * @bodyParam payment_method string The chosen rail: mpesa, ncba_till, coop_till, wallet or loyalty_points. Example: mpesa
     * @bodyParam booking_id integer Existing booking id to amend instead of creating. Example: 41
     *
     * @response 200 {"success": "Booking successful!", "booking_id": 41, "amount": 120}
     * @response 422 {"error": "No fare is set for this route yet. Please contact the SACCO."}
     */
    public function addBooking(Request $request, FareResolver $fares)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:1|exists:queues,id', // queue id
            'booking_id' => 'integer|min:1|nullable',
            // A booking is a passenger COUNT, not a seat hold (2026-09-12). The
            // app says how many are travelling and the server labels the
            // seats; `seats` is kept for a client that still picks them, and
            // the two never both drive the count.
            'passengers' => 'required_without:seats|integer|min:1|max:'.Booking::MAX_SEATS,
            'seats' => 'required_without:passengers|string',
            'name' => 'required|string',
            'phone' => 'required|digits_between:10,12',
            'fromId' => 'integer|min:0|nullable',
            'toId' => 'integer|min:0|nullable',
            // The per-seat fare the passenger was shown. Send it: a crew can
            // change their bus's price at any moment, and a mismatch is refused
            // with the new fare rather than charged.
            'expected_fare' => 'nullable|numeric|min:0',
            'payment_method' => ['nullable', Rule::in(array_column(PaymentMethod::cases(), 'value'))],
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }

        // AUTHORISE FIRST, before seats, fares or anything else. Placed after the
        // business logic, a caller amending a booking that was not theirs got
        // whatever the seat or fare check said first -- a 400 about seats rather
        // than a 403 -- so the refusal depended on the shape of the request
        // instead of on who was making it. Answer "may you?" before "does it
        // work?".
        if ($request->booking_id > 0) {
            $existing = Booking::find($request->booking_id);

            if ($existing === null) {
                return response()->json(['error' => 'Invalid booking id'], 404);
            }

            $isStaff = auth()->user()->can('Edit Passengers');
            $isOwner = (int) $existing->user_id === (int) auth()->id()
                || (int) $existing->created_by === (int) auth()->id();

            if (! $isStaff && ! $isOwner) {
                return response()->json(['error' => 'This booking is not yours.'], 403);
            }

            if ((bool) $existing->paid) {
                return response()->json(['error' => 'A paid booking cannot be changed.'], 422);
            }
        }

        $phone = $request->phone;
        if (strlen($request->phone) < 12) {
            $phone = '254'.intval($request->phone);
        }

        if ($request->filled('seats')) {
            $seats = explode(',', str_replace(']', '', str_replace('[', '', (string) $request->seats)));
            $all_seats = array_values(array_unique(array_filter(array_map('trim', $seats), fn ($s) => $s !== '')));
        } else {
            // No seat picker on the app: label the first N seats of the bus's
            // map, the same way broadcast/reserve does. A bus with no map gets
            // no labels and the booking is a bare count -- like a cash boarding.
            $all_seats = $this->seatLabels((int) $request->id, (int) $request->passengers);
        }
        $seats = $all_seats;
        // The count the fare and the manifest run on: what the app said, else
        // how many labels it sent.
        $passengerCount = $request->filled('passengers') ? (int) $request->passengers : count($all_seats);

        if (count($all_seats) === 0 && ! $request->filled('passengers')) {
            return response()->json(['error' => 'Pick at least one seat.'], 400);
        }
        if (count($all_seats) > Booking::MAX_SEATS) {
            return response()->json([
                'error' => 'You can book up to '.Booking::MAX_SEATS.' seats at a time: yourself and '.(Booking::MAX_SEATS - 1).' others.',
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($request, $fares, $phone, $all_seats, $passengerCount) {
                // Serialize all bookings on this queue so the seat check can't race.
                $queue = Queue::with('vehicle.sacco', 'route.from', 'route.to', 'queue_status')
                    ->where(fn ($q) => SchoolBuses::excludeFrom($q, 'queues.vehicle_id'))
                    ->lockForUpdate()->find($request->id);

                // Only a bus whose driver went live on a route can be booked. A
                // stage queue is a place in a line, with no route to price or
                // pick up along. A school bus is never bookable, and is refused
                // in exactly the words a bus that is not live gets, so the
                // answer does not tell a stranger which trip ids are school runs.
                if ($queue === null || ! $queue->isLive() || $queue->route === null) {
                    return ['status' => 422, 'body' => ['error' => 'This vehicle is not live for booking. Pick a bus that is live on your route.']];
                }

                $from = intval($request->fromId) > 0 ? intval($request->fromId) : $queue->route->from_id;
                $to = intval($request->toId) > 0 ? intval($request->toId) : $queue->route->to_id;

                // Server-authoritative fare — the passenger cannot set the price.
                // This bus's price: its crew's where they set one.
                $farePerSeat = $fares->resolveForBus(
                    (int) $queue->vehicle_id,
                    (int) $queue->vehicle->sacco_id,
                    (int) $queue->route_id,
                    (int) $from,
                    (int) $to,
                );
                if ($farePerSeat === null) {
                    return ['status' => 422, 'body' => ['error' => 'No fare is set for this route yet. Please contact the SACCO.']];
                }
                if ($request->filled('expected_fare') && abs((float) $request->expected_fare - (float) $farePerSeat) >= 0.01) {
                    return ['status' => 409, 'body' => [
                        'error' => 'The fare on this bus has changed. Please confirm the new fare.',
                        'reason' => 'fare_changed',
                        'fare' => (float) $farePerSeat,
                    ]];
                }

                // bookings.amount IS THE WHOLE FARE: per-seat fare x seats. It
                // used to be the per-seat fare alone while `passengers` counted
                // the seats, and everything downstream read it as the price --
                // the STK push charged it, the points redemption priced on it,
                // the refund credited it. Booking #7 (2026-09-12): four seats,
                // amount 150. M-Pesa would have collected one fare for four.
                $amount = round((float) $farePerSeat * max(1, $passengerCount), 2);

                // A BOOKING IS NOT A SEAT HOLD. Decided 2026-09-12. A matatu
                // does not sell numbered seats: the driver broadcasting is the
                // driver saying "there is room", and a booking is a count of
                // passengers to pick up, not a lock on seat 3 until someone pays.
                // The app has no seat picker -- it sends whatever seat ids it has
                // -- and this used to answer the second passenger "Seat 1 already
                // booked. Try a different seat!" (bookings 8, 9, 10: each had to
                // land on a fresh seat id, with 400s in between).
                //
                // So the seat ids are labels: they must exist, and that is all.
                // Nothing here reads occupancy, nothing here is refused for it,
                // and SegmentSeatAvailability -- still consulted by the seat map
                // for display -- decides nothing about whether a booking happens.
                foreach ($all_seats as $seatId) {
                    if (SeatArrangement::find($seatId) === null) {
                        return ['status' => 400, 'body' => ['error' => 'One of the selected seats does not exist.']];
                    }
                }

                // AMENDING an existing booking, not creating one. Booking::find
                // by a caller-supplied id with no ownership test let any signed-in
                // account take over any booking on the platform: the lines just
                // below overwrite name, phone, seats, pickup, dropoff, amount AND
                // user_id, so the row stops being the victim's and starts being
                // the caller's, at a price the caller chose.
                //
                // Booking opts into cross-tenant browsing (it has to — a passenger
                // belongs to no SACCO and must read their own trip), which means
                // the tenant scope narrows nothing here. The controller IS the
                // boundary on this path, so it has to actually be one.
                // Ownership was settled before the transaction opened. The paid
                // check is repeated here against a race: the row could have been
                // paid between the two points, and moving a fare after the money
                // arrived is the one outcome worth a second query.
                $booking = new Booking;

                if ($request->booking_id > 0) {
                    $booking = Booking::find($request->booking_id);

                    if ($booking === null) {
                        return ['status' => 404, 'body' => ['error' => 'Invalid booking id']];
                    }

                    if ((bool) $booking->paid) {
                        return ['status' => 422, 'body' => ['error' => 'A paid booking cannot be changed.']];
                    }
                }
                // Set the mode once, at creation: a queue that has already
                // departed (Active) is picking passengers up along the road;
                // otherwise the matatu is still at the terminus.
                if (! $booking->exists) {
                    $booking->booking_type = BookingType::forQueueStatus($queue->queue_status?->status);
                }
                $booking->name = $request->name;
                $booking->phone = $phone;
                $booking->passengers = max(1, $passengerCount);
                $booking->user_id = auth()->user()->id;
                $booking->queue_id = $request->id;
                $booking->from_id = $from;
                $booking->to_id = $to;
                $booking->amount = $amount;
                if ($request->filled('payment_method')) {
                    $booking->payment_method = $request->payment_method;
                }
                $booking->created_by = auth()->user()->id;
                $booking->save();

                // Sync the seat rows to exactly the selected set.
                SeatBooking::where('booking_id', $booking->id)->whereNotIn('seat_id', $all_seats)->delete();
                foreach ($all_seats as $seatId) {
                    SeatBooking::firstOrCreate(['booking_id' => $booking->id, 'seat_id' => $seatId], ['status' => true]);
                }

                return [
                    'status' => 200,
                    'booking' => $booking,
                    'queue' => $queue,
                    'from' => $from,
                    'to' => $to,
                    'amount' => $amount,
                    'fare_per_seat' => (float) $farePerSeat,
                ];
            });
        } catch (\Throwable $e) {
            \Log::error('addBooking failed', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Unable to complete booking!'], 400);
        }

        if (isset($result['status']) && $result['status'] !== 200) {
            return response()->json($result['body'], $result['status']);
        }

        // Notify the crew + booker outside the transaction.
        $this->notifyCrew($result['queue'], $result['from'], $result['to']);

        return response()->json([
            'success' => 'Booking successful!',
            'booking_id' => $result['booking']->id,
            // `amount` is what the booking costs -- all seats. The per-seat fare
            // rides along for the screen that still wants to show "KES 150 x 4".
            'amount' => $result['amount'],
            'fare_per_seat' => $result['fare_per_seat'],
            'passengers' => (int) $result['booking']->passengers,
        ]);
    }

    /**
     * The first N seat-map ids of the queue's bus, as labels for the ticket and
     * the manifest -- never a claim on a seat. Empty for a bus with no map.
     *
     * @return array<int, string>
     */
    private function seatLabels(int $queueId, int $count): array
    {
        $vehicleId = Queue::withoutGlobalScopes()->whereKey($queueId)->value('vehicle_id');
        $layout = $vehicleId === null ? null : Vehicle::withoutGlobalScopes()->whereKey($vehicleId)->value('seat_id');

        if ($layout === null) {
            return [];
        }

        return SeatArrangement::where('seat_id', $layout)
            ->where('status', true)
            ->orderBy('id')
            ->limit(max(1, $count))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    private function notifyCrew(Queue $queue, $from, $to): void
    {
        $pickup = Place::find($from);
        $dropoff = Place::find($to);
        $departure = $pickup !== null ? $pickup->name : ($queue->route->from->name ?? '');
        $destination = $dropoff !== null ? $dropoff->name : ($queue->route->to->name ?? '');

        $tokens = FirebaseToken::whereHas('user.vehicle_users', function ($query) use ($queue) {
            $query->where('vehicle_id', $queue->vehicle->id)->where('status', true);
        })->orWhere('user_id', Auth::user()->id)->pluck('firebase_token');

        if ($tokens->isEmpty()) {
            return;
        }
        $message = Auth::user()->firstname.' has booked '.$queue->vehicle->plate." from $departure to $destination. Booking is awaiting payment!";
        $title = 'Booking from '.Auth::user()->firstname;
        foreach ($tokens as $token) {
            dispatch(new SendFCMJob($token, $title, $message, 'bookings_screen', 0));
        }
    }
}
