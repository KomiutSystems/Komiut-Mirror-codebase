<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Enums\Boda\RiderStatus;
use App\Enums\Boda\RideStatus;
use App\Http\Controllers\Concerns\PaginatesResults;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\User;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\Presence;
use App\Services\Boda\RiderLedger;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Super — boda riders
 *
 * Vetting riders: approve, reject, suspend, reinstate. Every move is guarded
 * (only from the states listed) and audited. Cross-brand; `brand` filters.
 */
class RidersController extends Controller
{
    use PaginatesResults;

    private const PER_PAGE = 20;

    /** action => [from states, to state, audit action] */
    private const MOVES = [
        'approve' => [[RiderStatus::Pending, RiderStatus::Rejected], RiderStatus::Approved, 'boda.rider.approved'],
        'reject' => [[RiderStatus::Pending], RiderStatus::Rejected, 'boda.rider.rejected'],
        'suspend' => [[RiderStatus::Approved], RiderStatus::Suspended, 'boda.rider.suspended'],
        'reinstate' => [[RiderStatus::Suspended], RiderStatus::Approved, 'boda.rider.reinstated'],
    ];

    /**
     * List riders
     *
     * @authenticated
     *
     * @queryParam status string pending, approved, suspended or rejected. Example: pending
     * @queryParam q string Plate, name or phone. Example: KMC001A
     * @queryParam brand string Only this brand. Example: komiut
     * @queryParam page integer Example: 1
     *
     * @response {"riders": [{"id": 4, "brand": "komiut", "user": {"id": 91, "name": "Jane Wanjiru", "phone": "254712345678"}, "plate": "KMC001A", "class": "boda", "bike": {"make": "Honda", "model": "Ace 125", "color": "Red"}, "status": "pending", "status_reason": null, "rating": 4.8, "rating_count": 12, "online": false, "fresh": false, "recorded_at": null, "balance": -45.0, "approved_at": null, "created_at": "2026-12-03T10:00:00+00:00"}], "total": 1, "per_page": 20, "current_page": 1, "last_page": 1}
     */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'status' => ['nullable', Rule::in(array_column(RiderStatus::cases(), 'value'))],
            'q' => 'nullable|string|max:100',
            'brand' => 'nullable|string|max:32',
            'page' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $query = BodaRider::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('brand'), fn ($q) => $q->where('brand', $request->input('brand')))
            ->when($request->filled('q'), fn ($q) => $this->search($q, trim((string) $request->input('q'))));

        $meta = $this->pageMeta($query, $request, self::PER_PAGE, 0);
        $riders = $query->with('presence')->orderByDesc('id')
            ->skip(($meta['current_page'] - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get();

        $users = BodaAdminView::users($riders->pluck('user_id')->all());
        $balances = BodaAdminView::balances($riders->pluck('id')->map(fn ($id): int => (int) $id)->all());

        return response()->json(['riders' => $riders->map(fn (BodaRider $r): array => BodaAdminView::rider($r, $users, $balances))->values()] + $meta);
    }

    /**
     * One rider
     *
     * Profile with the KYC fields (licence, national ID), presence, ledger
     * balance, today's takings, the last 10 rides and how often passengers
     * ticked each rating tag on this rider.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 4
     *
     * @response {"rider": {"id": 4, "plate": "KMC001A", "status": "approved", "licence_number": "DL1234", "national_id": "*****001", "approved_by": 1, "presence": {"online": true, "fresh": true, "latitude": -1.2864, "longitude": 36.825, "heading": 90, "recorded_at": "2026-12-03T10:00:00+00:00"}, "balance": -45.0, "today": {"rides": 2, "gross": 400.0, "commission": 60.0, "net": 340.0}, "open_ride_id": null, "recent_rides": [], "rating_tags": {"unsafe_riding": 0, "no_helmet": 1, "overcharged": 0, "rude": 0, "late": 2}}}
     * @response 404 {"error": "That rider was not found.", "reason": "not_found"}
     */
    public function show(int $id): JsonResponse
    {
        $rider = BodaRider::with('presence')->find($id);
        if ($rider === null) {
            return BodaAdminView::notFound('rider');
        }

        return response()->json(['rider' => $this->detail($rider)]);
    }

    /**
     * Approve a rider
     *
     * From pending or rejected.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 4
     *
     * @bodyParam reason string Optional note. Example: Documents checked
     *
     * @response {"rider": {"id": 4, "status": "approved"}}
     * @response 409 {"error": "This rider is suspended and cannot be approved.", "reason": "invalid_transition", "status": "suspended"}
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        return $this->move($request, $id, 'approve');
    }

    /**
     * Reject a rider
     *
     * From pending. The reason is shown to the rider.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 4
     *
     * @bodyParam reason string Example: Licence photo unreadable
     *
     * @response {"rider": {"id": 4, "status": "rejected", "status_reason": "Licence photo unreadable"}}
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        return $this->move($request, $id, 'reject');
    }

    /**
     * Suspend a rider
     *
     * From approved. Takes them offline and passes on any offer they hold. A
     * ride they are already on is left to finish (`open_ride_id` says which).
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 4
     *
     * @bodyParam reason string Example: Passenger complaint under review
     *
     * @response {"rider": {"id": 4, "status": "suspended"}, "open_ride_id": null}
     */
    public function suspend(Request $request, int $id): JsonResponse
    {
        return $this->move($request, $id, 'suspend');
    }

    /**
     * Reinstate a rider
     *
     * From suspended.
     *
     * @authenticated
     *
     * @urlParam id integer required Example: 4
     *
     * @bodyParam reason string Example: Complaint closed
     *
     * @response {"rider": {"id": 4, "status": "approved"}}
     */
    public function reinstate(Request $request, int $id): JsonResponse
    {
        return $this->move($request, $id, 'reinstate');
    }

    private function move(Request $request, int $id, string $action): JsonResponse
    {
        $v = Validator::make($request->all(), ['reason' => 'nullable|string|max:255']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        [$from, $to, $auditAction] = self::MOVES[$action];
        $reason = $request->filled('reason') ? trim((string) $request->input('reason')) : null;
        $actorId = (int) auth()->id();

        $result = DB::transaction(function () use ($id, $from, $to, $auditAction, $reason, $actorId): array|string|null {
            $rider = BodaRider::whereKey($id)->lockForUpdate()->first();
            if ($rider === null) {
                return null;
            }
            $was = $rider->status;
            if (! in_array($was, $from, true)) {
                return $was->value;
            }

            $rider->status = $to;
            $rider->status_reason = $to === RiderStatus::Approved ? null : $reason;
            if ($to === RiderStatus::Approved && $was !== RiderStatus::Suspended) {
                $rider->approved_at = now();
                $rider->approved_by = $actorId;
            }
            $rider->save();

            AuditLogger::record(
                $auditAction,
                ['from' => $was->value, 'to' => $to->value, 'reason' => $reason],
                subject: ['type' => 'boda_rider', 'id' => (string) $rider->id],
                brand: $rider->brand,
            );

            return [$rider];
        });

        if ($result === null) {
            return BodaAdminView::notFound('rider');
        }
        if (is_string($result)) {
            return response()->json([
                'error' => 'This rider is '.$result.' and cannot be '.$this->pastTense($action).'.',
                'reason' => 'invalid_transition',
                'status' => $result,
            ], 409);
        }

        $rider = $result[0];
        app(Presence::class)->forgetRider((int) $rider->user_id);
        $body = [];
        if ($action === 'suspend') {
            $body['open_ride_id'] = $this->afterSuspend($rider);
        }

        $rider->load('presence');

        return response()->json(['rider' => $this->detail($rider)] + $body);
    }

    /** Offline now, hand back any offer; an open ride is only logged. */
    private function afterSuspend(BodaRider $rider): ?int
    {
        try {
            app(Presence::class)->goOffline($rider, 'not_ready_to_ride');
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            app(Dispatcher::class)->withdrawForRider($rider, 'rider_suspended');
        } catch (\Throwable $e) {
            report($e);
        }

        $openRideId = $this->openRideId($rider);
        if ($openRideId !== null) {
            Log::info('boda.rider_suspended_on_ride', ['rider_id' => (int) $rider->id, 'ride_id' => $openRideId]);
        }

        return $openRideId;
    }

    private function openRideId(BodaRider $rider): ?int
    {
        $id = BodaRide::where('rider_id', $rider->id)->whereIn('status', RideStatus::RIDER_OPEN)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** @return array<string, mixed> */
    private function detail(BodaRider $rider): array
    {
        $ledger = app(RiderLedger::class);
        $users = BodaAdminView::users([$rider->user_id]);
        $balance = $ledger->balance((int) $rider->id);

        $recent = BodaRide::where('rider_id', $rider->id)->orderByDesc('id')->limit(10)->get();

        return BodaAdminView::rider($rider, $users, [(int) $rider->id => $balance]) + [
            'licence_number' => $rider->licence_number,
            'national_id' => $this->nationalId($rider),
            'approved_by' => $rider->approved_by,
            'presence' => BodaAdminView::presence($rider->presence),
            'today' => $ledger->today((int) $rider->id),
            'open_ride_id' => $this->openRideId($rider),
            'recent_rides' => BodaAdminView::rides($recent),
            'rating_tags' => $this->ratingTags((int) $rider->id),
        ];
    }

    /** @return array<string, int> every passenger tag, zero-filled */
    private function ratingTags(int $riderId): array
    {
        $counts = collect(DB::select(
            "SELECT t.tag, count(*) AS n FROM boda_ratings r JOIN boda_rides d ON d.id = r.ride_id
             CROSS JOIN LATERAL jsonb_array_elements_text(CASE WHEN jsonb_typeof(r.tags) = 'array' THEN r.tags ELSE '[]'::jsonb END) AS t(tag)
             WHERE d.rider_id = ? AND r.rater = ? AND r.tags IS NOT NULL GROUP BY t.tag",
            [$riderId, BodaRating::PASSENGER],
        ))->pluck('n', 'tag');

        $out = [];
        foreach (BodaRating::PASSENGER_TAGS as $tag) {
            $out[$tag] = (int) ($counts[$tag] ?? 0);
        }

        return $out;
    }

    /** The ID number is KYC: in full (and audited) only for Review Boda, else its last 3 digits. */
    private function nationalId(BodaRider $rider): ?string
    {
        $id = $rider->national_id;
        if ($id === null || $id === '') {
            return null;
        }
        $user = auth()->user();
        if (! $user instanceof User || ! $user->checkPermissionTo('Review Boda')) {
            return str_repeat('*', max(0, strlen($id) - 3)).substr($id, -3);
        }

        AuditLogger::record(
            'boda.rider.national_id_viewed',
            ['staff_id' => (int) $user->id],
            subject: ['type' => 'boda_rider', 'id' => (string) $rider->id],
            brand: $rider->brand,
        );

        return $id;
    }

    /** Plate (normalised), name, or phone by its last 9 digits so 07.. finds 2547... */
    private function search($query, string $q): void
    {
        $plate = BodaRider::normalisePlate($q);
        $digits = (string) preg_replace('/\D+/', '', $q);
        // Phone only for an all-number q of 4+ digits, else a plate's digits match random phones.
        $tail = preg_match('/[A-Za-z]/', $q) === 1 || strlen($digits) < 4 ? '' : (strlen($digits) >= 9 ? substr($digits, -9) : $digits);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $query->where(function ($w) use ($plate, $tail, $like): void {
            if ($plate !== '') {
                $w->orWhere('plate', 'like', '%'.$plate.'%');
            }
            $w->orWhereIn('user_id', function ($u) use ($tail, $like): void {
                $u->select('id')->from('users')->where(function ($m) use ($tail, $like): void {
                    $m->where('firstname', 'ilike', $like)
                        ->orWhere('lastname', 'ilike', $like)
                        ->orWhereRaw("concat_ws(' ', firstname, lastname) ilike ?", [$like]);
                    if ($tail !== '') {
                        $m->orWhere('phone', 'like', '%'.$tail.'%');
                    }
                });
            });
        });
    }

    private function pastTense(string $action): string
    {
        return match ($action) {
            'approve' => 'approved',
            'reject' => 'rejected',
            'suspend' => 'suspended',
            default => 'reinstated',
        };
    }
}
