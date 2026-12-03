<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Enums\Boda\RiderStatus;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\Boda\BodaRide;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\Presence;
use App\Services\Boda\RideView;
use App\Services\Boda\RiderLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — rider
 *
 * A rider is an ordinary account with a boda_riders profile: apply once, ops
 * approve, then go online and take offers. The rider is always the caller's
 * own profile, never an id from the request. v1 is cash only: the rider
 * collects the fare and owes the platform its commission (earnings).
 */
class RiderController extends Controller
{
    public function __construct(
        private readonly Presence $presence,
        private readonly RiderLedger $ledger,
        private readonly Dispatcher $dispatcher,
    ) {}

    /**
     * The caller's rider profile, or a refusal.
     *
     * @return array{0: ?BodaRider, 1: ?JsonResponse}
     */
    public static function resolveRider(bool $mustBeApproved = false): array
    {
        $rider = BodaRider::where('user_id', (int) auth()->id())->first();
        if ($rider === null) {
            return [null, response()->json(['error' => 'You are not registered as a rider.', 'reason' => 'not_a_rider'], 403)];
        }
        if ($mustBeApproved && ! $rider->isApproved()) {
            return [null, response()->json([
                'error' => match ($rider->status) {
                    RiderStatus::Pending => 'Your rider application is still being reviewed.',
                    RiderStatus::Suspended => 'Your rider account is suspended.',
                    default => 'Your rider account is not approved.',
                },
                'reason' => 'not_approved',
                'status' => $rider->status->value,
            ], 403)];
        }

        return [$rider, null];
    }

    /**
     * My rider profile
     *
     * The home screen's one call: profile, what I owe or am owed, my open ride
     * and my live offer. `rider` is null when the caller has never applied.
     *
     * @authenticated
     *
     * @response 200 {"rider": {"id": 4, "status": "approved", "status_reason": null, "class": "boda", "plate": "KMCA123A", "bike": {"make": "Honda", "model": "Ace 125", "color": "Red"}, "rating": 4.8, "rating_count": 12, "online": true, "latitude": -1.2864, "longitude": 36.825, "recorded_at": "2026-12-03T10:00:00+00:00", "approved_at": "2026-12-01T09:00:00+00:00"}, "balance": -90.0, "open_ride": null, "offer": null}
     */
    public function me(): JsonResponse
    {
        $rider = BodaRider::where('user_id', (int) auth()->id())->with('presence')->first();
        if ($rider === null) {
            return response()->json(['rider' => null, 'balance' => 0.0, 'open_ride' => null, 'offer' => null]);
        }

        $openId = $this->presence->openRideIdFor($rider);
        $open = $openId !== null ? BodaRide::with('passenger')->find($openId) : null;
        $offer = $rider->isApproved() && $open === null ? $this->dispatcher->currentOfferFor($rider) : null;

        return response()->json([
            'rider' => RideView::rider($rider),
            'balance' => $this->ledger->balance((int) $rider->id),
            'open_ride' => $open !== null ? RideView::forRider($open) : null,
            'offer' => $offer !== null ? RideView::offer($offer) : null,
        ]);
    }

    /**
     * Apply to ride
     *
     * Files a rider application (pending until ops approve it). Allowed once;
     * again only after a rejection. The plate is stored as uppercase letters
     * and digits, and one plate belongs to one rider.
     *
     * @authenticated
     *
     * @bodyParam plate string required The bike's number plate. Example: KMCA 123A
     * @bodyParam licence_number string required Riding licence number. Example: DL1234567
     * @bodyParam national_id string required Example: 30123456
     * @bodyParam bike_make string Example: Honda
     * @bodyParam bike_model string Example: Ace 125
     * @bodyParam bike_color string Example: Red
     *
     * @response 201 {"rider": {"id": 4, "status": "pending", "status_reason": null, "class": "boda", "plate": "KMCA123A", "bike": {"make": "Honda", "model": "Ace 125", "color": "Red"}, "rating": null, "rating_count": 0, "online": false, "latitude": null, "longitude": null, "recorded_at": null, "approved_at": null}}
     * @response 409 {"error": "You have already applied to ride.", "reason": "already_applied", "status": "pending"}
     * @response 422 {"error": "That plate is already registered to another rider.", "reason": "plate_taken"}
     */
    public function apply(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'plate' => 'required|string|max:40',
            'licence_number' => 'required|string|max:40',
            'national_id' => 'required|string|max:20',
            'bike_make' => 'nullable|string|max:60',
            'bike_model' => 'nullable|string|max:60',
            'bike_color' => 'nullable|string|max:30',
        ]);
        $plate = BodaRider::normalisePlate((string) $request->input('plate', ''));
        $v->after(function ($v) use ($plate): void {
            if ($v->errors()->has('plate')) {
                return;
            }
            if (strlen($plate) < 2 || strlen($plate) > 20) {
                $v->errors()->add('plate', 'Enter the bike\'s number plate.');
            }
        });
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $userId = (int) auth()->id();
        $mine = BodaRider::where('user_id', $userId)->first();
        if ($mine !== null && $mine->status !== RiderStatus::Rejected) {
            return $this->alreadyApplied($mine);
        }
        if (BodaRider::where('plate', $plate)->where('user_id', '!=', $userId)->exists()) {
            return $this->plateTaken();
        }

        $values = [
            'plate' => $plate,
            'licence_number' => trim((string) $request->input('licence_number')),
            'national_id' => trim((string) $request->input('national_id')),
            'bike_make' => $this->text($request->input('bike_make')),
            'bike_model' => $this->text($request->input('bike_model')),
            'bike_color' => $this->text($request->input('bike_color')),
            'status' => RiderStatus::Pending->value,
            'status_reason' => null,
            'approved_at' => null,
            'approved_by' => null,
        ];

        try {
            if ($mine !== null) {
                // Re-apply after a rejection: guarded so a concurrent approval isn't overwritten.
                $updated = BodaRider::whereKey($mine->id)->where('status', RiderStatus::Rejected->value)->update($values + ['updated_at' => now()]);
                if ($updated !== 1) {
                    return $this->alreadyApplied($mine->refresh());
                }
                $rider = $mine->refresh();
            } else {
                $rider = BodaRider::create($values + ['user_id' => $userId, 'class' => 'boda']);
            }
        } catch (UniqueConstraintViolationException) {
            // A race: either this user applied twice at once, or the plate was just taken.
            $existing = $mine === null ? BodaRider::where('user_id', $userId)->first() : null;

            return $existing !== null ? $this->alreadyApplied($existing) : $this->plateTaken();
        }

        return response()->json(['rider' => RideView::rider($rider->load('presence'))], 201);
    }

    /**
     * Go online
     *
     * Approved riders only. Starts receiving ride offers near this position.
     *
     * @authenticated
     *
     * @bodyParam latitude number required Example: -1.2864
     * @bodyParam longitude number required Example: 36.825
     *
     * @response 200 {"rider": {"id": 4, "status": "approved", "online": true, "latitude": -1.2864, "longitude": 36.825, "recorded_at": "2026-12-03T10:00:00+00:00"}}
     * @response 403 {"error": "Your rider application is still being reviewed.", "reason": "not_approved", "status": "pending"}
     */
    public function online(Request $request): JsonResponse
    {
        [$rider, $error] = self::resolveRider(true);
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), $this->positionRules());
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $p = $this->presence->goOnline($rider, (float) $request->input('latitude'), (float) $request->input('longitude'));
        $this->presence->announce($rider, $p);

        return response()->json(['rider' => RideView::rider($rider->setRelation('presence', $p))]);
    }

    /**
     * Go offline
     *
     * Stops new offers. A ride already under way is not affected.
     *
     * @authenticated
     *
     * @response 200 {"rider": {"id": 4, "status": "approved", "online": false}}
     */
    public function offline(): JsonResponse
    {
        [$rider, $error] = self::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $this->presence->goOffline($rider);

        return response()->json(['rider' => RideView::rider($rider->load('presence'))]);
    }

    /**
     * Send my position
     *
     * Every few seconds while online. Has its own rate limit (30 a minute),
     * separate from the rest of the API. While on a ride the passenger sees it
     * live. A fix older than the one already held is ignored.
     *
     * @authenticated
     *
     * @bodyParam latitude number required Example: -1.2864
     * @bodyParam longitude number required Example: 36.825
     * @bodyParam fixed_at string When the GPS fix was taken (ISO 8601). Defaults to now. Example: 2026-12-03T10:00:00+03:00
     *
     * @response 202 {"accepted": true, "ride_id": 812, "recorded_at": "2026-12-03T07:00:00+00:00"}
     */
    public function location(Request $request): JsonResponse
    {
        [$rider, $error] = self::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), $this->positionRules() + ['fixed_at' => 'nullable|date']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        // In the app's zone: the column has no offset, so a +03:00 fix must be converted before it is written.
        $fixedAt = $request->filled('fixed_at') ? Carbon::parse((string) $request->input('fixed_at'))->setTimezone((string) config('app.timezone')) : null;
        $held = $rider->presence()->first();
        // A late, older fix (a phone flushing its queue) must not move the rider backwards.
        if ($fixedAt !== null && $held?->recorded_at !== null && $fixedAt->lt($held->recorded_at)) {
            return response()->json(['accepted' => false, 'ride_id' => $this->presence->openRideIdFor($rider), 'recorded_at' => $held->recorded_at->toIso8601String()], 202);
        }

        $p = $this->presence->ping($rider, (float) $request->input('latitude'), (float) $request->input('longitude'), $fixedAt);
        $rideId = $this->presence->announce($rider, $p);

        return response()->json(['accepted' => true, 'ride_id' => $rideId, 'recorded_at' => $p->recorded_at?->toIso8601String()], 202);
    }

    /**
     * My earnings
     *
     * `balance` is what the platform owes me (+) or I owe it (-): each cash
     * ride adds minus its commission; payouts and adjustments settle it.
     * `today` counts completed rides since midnight Nairobi time.
     *
     * @authenticated
     *
     * @queryParam page integer Example: 1
     *
     * @response 200 {"balance": -90.0, "today": {"rides": 3, "gross": 600.0, "commission": 90.0, "net": 510.0}, "entries": [{"id": 9, "kind": "cash_commission", "amount": -30.0, "ride_id": 812, "note": null, "created_at": "2026-12-03T07:20:00+00:00"}], "current_page": 1, "last_page": 1, "total": 1}
     */
    public function earnings(Request $request): JsonResponse
    {
        [$rider, $error] = self::resolveRider();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), ['page' => 'nullable|integer|min:1']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $page = $this->ledger->entries((int) $rider->id, 20, $request->filled('page') ? (int) $request->input('page') : null);

        return response()->json([
            'balance' => $this->ledger->balance((int) $rider->id),
            'today' => $this->ledger->today((int) $rider->id),
            'entries' => collect($page->items())->map(fn (BodaRiderLedgerEntry $e): array => [
                'id' => (int) $e->id,
                'kind' => $e->kind,
                'amount' => (float) $e->amount,
                'ride_id' => $e->ride_id !== null ? (int) $e->ride_id : null,
                'note' => $e->note,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    /** @return array<string, string> */
    private function positionRules(): array
    {
        return [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ];
    }

    private function alreadyApplied(BodaRider $rider): JsonResponse
    {
        return response()->json([
            'error' => 'You have already applied to ride.',
            'reason' => 'already_applied',
            'status' => $rider->status->value,
        ], 409);
    }

    private function plateTaken(): JsonResponse
    {
        return response()->json(['error' => 'That plate is already registered to another rider.', 'reason' => 'plate_taken'], 422);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
