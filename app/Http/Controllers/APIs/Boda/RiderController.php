<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Enums\Boda\RiderStatus;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Boda\CommissionPayments;
use App\Services\Boda\CommissionPolicy;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\Presence;
use App\Services\Boda\RiderLedger;
use App\Services\Boda\RideView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — rider
 *
 * A rider is an ordinary account with a boda_riders profile, created when
 * staff approve an onboarding application; then go online and take offers. The rider is always the caller's
 * own profile, never an id from the request. v1 is cash only: the rider
 * collects the fare and owes the platform its commission (earnings).
 */
class RiderController extends Controller
{
    public function __construct(
        private readonly Presence $presence,
        private readonly RiderLedger $ledger,
        private readonly Dispatcher $dispatcher,
        private readonly CommissionPolicy $commissions,
        private readonly CommissionPayments $payments,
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
     * `ready_to_ride` is false until approved with a verified, in-date licence
     * and insurance; `missing` says what is lacking (not_approved, licence,
     * licence_expired, insurance, insurance_expired). `commission` appears only
     * once the daily cap is switched on: `credit` is money paid beyond what was
     * owed; `paybill` is null until the brand's shortcode is provisioned.
     *
     * @authenticated
     *
     * @response 200 {"rider": {"id": 4, "status": "approved", "status_reason": null, "class": "boda", "plate": "KMCA123A", "bike": {"make": "Honda", "model": "Ace 125", "color": "Red"}, "rating": 4.8, "rating_count": 12, "online": true, "latitude": -1.2864, "longitude": 36.825, "recorded_at": "2026-12-03T10:00:00+00:00", "approved_at": "2026-12-01T09:00:00+00:00"}, "balance": -90.0, "open_ride": null, "offer": null, "ready_to_ride": true, "missing": []}
     */
    public function me(): JsonResponse
    {
        $rider = BodaRider::where('user_id', (int) auth()->id())->with('presence')->first();
        if ($rider === null) {
            return response()->json(['rider' => null, 'balance' => 0.0, 'open_ride' => null, 'offer' => null, 'ready_to_ride' => false, 'missing' => [], 'intro_seen_at' => null]);
        }

        $openId = $this->presence->openRideIdFor($rider);
        $open = $openId !== null ? BodaRide::with('passenger')->find($openId) : null;
        $offer = $rider->isApproved() && $open === null ? $this->dispatcher->currentOfferFor($rider) : null;

        $me = [
            'rider' => RideView::rider($rider),
            'balance' => $this->ledger->balance((int) $rider->id),
            'open_ride' => $open !== null ? RideView::forRider($open) : null,
            'offer' => $offer !== null ? RideView::offer($offer) : null,
            'ready_to_ride' => $rider->readyToRide(),
            'missing' => $rider->missingForRide(),
            'intro_seen_at' => $rider->intro_seen_at?->copy()->utc()->toIso8601String(),
        ];
        // The app turns its in-app fee screens on when this key appears: only once riders can pay.
        if (CommissionPayments::gateOn((string) $rider->brand)) {
            $me['commission'] = $this->commissions->terms($rider) + [
                // Debt not tied to a day is already in owed; credit never goes below zero.
                'credit' => CommissionPolicy::kes(max(0, $this->ledger->unappliedCents((int) $rider->id))),
                'paybill' => $this->payments->paybill($rider),
            ];
            // Earlier days only; today's running fee is in earnings.today.
            $owed = $this->ledger->owedBefore((int) $rider->id, CommissionPolicy::day(now()));
            $me['owed'] = $owed['cents'] > 0 ? ['amount' => CommissionPolicy::kes($owed['cents']), 'currency' => config('boda.currency', 'KES'), 'date' => $owed['date'], 'days' => $owed['days']] : null;
            $waiting = $this->payments->waiting((int) $rider->id);
            $me['payment'] = $waiting !== null ? $this->payments->view($waiting) : null;
        }

        return response()->json($me);
    }

    /** Record the caller's first intro acknowledgement, without changing rider eligibility. */
    public function introSeen(): JsonResponse
    {
        $query = BodaRider::where('user_id', (int) auth()->id());
        // One conditional write also serializes simultaneous first acknowledgements.
        (clone $query)->whereNull('intro_seen_at')->update(['intro_seen_at' => now()]);
        $rider = $query->first();
        if ($rider === null) {
            return response()->json(['error' => 'You are not registered as a rider.', 'reason' => 'not_a_rider'], 403);
        }

        return response()->json(['intro_seen_at' => $rider->intro_seen_at?->copy()->utc()->toIso8601String()]);
    }

    /**
     * Go online
     *
     * Ready riders only (approved, licence and insurance verified and in
     * date). Starts receiving ride offers near this position.
     *
     * @authenticated
     *
     * @bodyParam latitude number required Example: -1.2864
     * @bodyParam longitude number required Example: 36.825
     *
     * @response 200 {"rider": {"id": 4, "status": "approved", "online": true, "latitude": -1.2864, "longitude": 36.825, "recorded_at": "2026-12-03T10:00:00+00:00"}}
     * @response 403 {"error": "Your rider application is still being reviewed.", "reason": "not_approved", "status": "pending"}
     * @response 403 {"error": "Your licence and insurance must be verified and in date before you can go online.", "reason": "not_ready_to_ride", "missing": ["insurance"]}
     * @response 403 {"error": "Pay the fee for earlier days to go online.", "reason": "commission_unpaid", "amount": 168.0, "currency": "KES", "date": "2026-12-04"}
     */
    public function online(Request $request): JsonResponse
    {
        [$rider, $error] = self::resolveRider(true);
        if ($error !== null) {
            return $error;
        }
        if (! $rider->readyToRide()) {
            return response()->json([
                'error' => 'Your licence and insurance must be verified and in date before you can go online.',
                'reason' => 'not_ready_to_ride',
                'missing' => $rider->missingForRide(),
            ], 403);
        }
        // An earlier day's fee must be paid first; today's own fee never blocks.
        if (CommissionPayments::gateOn((string) $rider->brand)) {
            $owed = $this->ledger->owedBefore((int) $rider->id, CommissionPolicy::day(now()));
            if ($owed['cents'] > 0) {
                // Online since before midnight: off now, so the app and the server agree.
                if (BodaRiderPresence::where('rider_id', $rider->id)->where('online', true)->exists()) {
                    $this->presence->goOffline($rider, 'commission_unpaid');
                    $this->dispatcher->withdrawForRider($rider, 'rider_offline');
                }

                return response()->json([
                    'error' => 'Pay the fee for earlier days to go online.',
                    'reason' => 'commission_unpaid',
                    'amount' => CommissionPolicy::kes($owed['cents']),
                    'currency' => config('boda.currency', 'KES'),
                    'date' => $owed['date'],
                ], 403);
            }
        }
        if (config('boda.require_intro', false) && $rider->intro_seen_at === null) {
            return response()->json(['error' => 'Read the rider introduction before going online.', 'reason' => 'intro_not_seen'], 403);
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
        $this->dispatcher->withdrawForRider($rider, 'rider_offline');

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
     * @bodyParam accuracy number GPS accuracy in metres (0-5000). Example: 8
     * @bodyParam speed number GPS speed in km/h (0-200). Example: 22
     *
     * @response 202 {"accepted": true, "ride_id": 812, "recorded_at": "2026-12-03T07:00:00+00:00"}
     */
    public function location(Request $request): JsonResponse
    {
        // Cached ~60 s: this runs every few seconds per rider.
        $rider = $this->presence->riderForUser((int) auth()->id());
        if ($rider === null) {
            return response()->json(['error' => 'You are not registered as a rider.', 'reason' => 'not_a_rider'], 403);
        }

        $v = Validator::make($request->all(), $this->positionRules() + [
            'fixed_at' => 'nullable|date',
            'accuracy' => 'nullable|numeric|between:0,5000',
            'speed' => 'nullable|numeric|between:0,200',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        // In the app's zone: the column has no offset, so a +03:00 fix must be converted before it is written.
        $fixedAt = $request->filled('fixed_at') ? Carbon::parse((string) $request->input('fixed_at'))->setTimezone((string) config('app.timezone')) : null;
        // A late, older fix (a phone flushing its queue) is refused inside: it must not move the rider backwards.
        $r = $this->presence->report(
            $rider,
            (float) $request->input('latitude'),
            (float) $request->input('longitude'),
            $fixedAt,
            $request->filled('accuracy') ? (float) $request->input('accuracy') : null,
            $request->filled('speed') ? (float) $request->input('speed') : null,
        );

        return response()->json(['accepted' => $r->accepted, 'ride_id' => $r->rideId, 'recorded_at' => $r->presence->recorded_at?->toIso8601String()], 202);
    }

    /**
     * My earnings
     *
     * `balance` is what the platform owes me (+) or I owe it (-): each cash
     * ride adds minus its commission; payouts and adjustments settle it.
     * `today` counts completed rides since midnight Nairobi time; `takings`
     * equals `gross`, `paid`/`owed` are today's commission settled and not,
     * `cap_left` what today's cap still leaves (null while no cap applies).
     *
     * @authenticated
     *
     * @queryParam page integer Example: 1
     *
     * @response 200 {"balance": -54.0, "today": {"rides": 3, "gross": 600.0, "commission": 54.0, "net": 546.0, "takings": 600.0, "paid": 0.0, "owed": 54.0, "cap_left": 146.0}, "entries": [{"id": 9, "kind": "cash_commission", "amount": -18.0, "ride_id": 812, "note": null, "created_at": "2026-12-03T07:20:00+00:00"}], "current_page": 1, "last_page": 1, "total": 1}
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
            'today' => $this->ledger->today((int) $rider->id) + ['cap_left' => $this->commissions->capLeft($rider, now())],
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
}
