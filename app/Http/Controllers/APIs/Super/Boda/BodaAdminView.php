<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\Boda\BodaRiderPresence;
use App\Models\User;
use App\Services\Boda\Presence;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** JSON shapes for the boda console. Unlike RideView, ops see both phones at every stage. */
final class BodaAdminView
{
    /**
     * @param  array<int, User>  $users  keyed by id
     * @param  array<int, float>  $balances  keyed by rider id
     * @return array<string, mixed>
     */
    public static function rider(BodaRider $rider, array $users, array $balances): array
    {
        $user = $users[(int) $rider->user_id] ?? null;
        $p = $rider->relationLoaded('presence') ? $rider->presence : $rider->presence()->first();

        return [
            'id' => (int) $rider->id,
            'brand' => $rider->brand,
            'user' => self::person($user, (int) $rider->user_id),
            'plate' => $rider->plate,
            'class' => $rider->class->value,
            'bike' => ['make' => $rider->bike_make, 'model' => $rider->bike_model, 'color' => $rider->bike_color],
            'status' => $rider->status->value,
            'status_reason' => $rider->status_reason,
            'rating' => $rider->rating_average,
            'rating_count' => (int) $rider->rating_count,
            'online' => (bool) ($p?->online ?? false),
            // online is only cleared by the sweep; fresh says the last fix is usable for matching.
            'fresh' => (bool) ($p?->online ?? false) && app(Presence::class)->isFresh($p),
            'recorded_at' => self::time($p?->recorded_at),
            'balance' => round((float) ($balances[(int) $rider->id] ?? 0), 2),
            'approved_at' => self::time($rider->approved_at),
            'created_at' => self::time($rider->created_at),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function presence(?BodaRiderPresence $p): ?array
    {
        if ($p === null) {
            return null;
        }

        return [
            'online' => (bool) $p->online,
            'fresh' => (bool) $p->online && app(Presence::class)->isFresh($p),
            'latitude' => $p->latitude,
            'longitude' => $p->longitude,
            'heading' => (int) $p->heading,
            'recorded_at' => self::time($p->recorded_at),
        ];
    }

    /**
     * @param  array<int, User>  $users  keyed by id
     * @param  array<int, BodaRider>  $riders  keyed by id
     * @return array<string, mixed>
     */
    public static function ride(BodaRide $ride, array $users, array $riders): array
    {
        $rider = $ride->rider_id !== null ? ($riders[(int) $ride->rider_id] ?? null) : null;

        return [
            'id' => (int) $ride->id,
            'brand' => $ride->brand,
            'status' => $ride->status->value,
            'class' => $ride->class->value,
            'pickup' => ['lat' => (float) $ride->pickup_latitude, 'lng' => (float) $ride->pickup_longitude, 'address' => $ride->pickup_address],
            'dropoff' => ['lat' => (float) $ride->dropoff_latitude, 'lng' => (float) $ride->dropoff_longitude, 'address' => $ride->dropoff_address],
            'distance_km' => (float) $ride->distance_km,
            'duration_minutes' => (int) $ride->duration_minutes,
            'fare' => (float) $ride->fare,
            'commission' => $ride->commission,
            'currency' => (string) config('boda.currency', 'KES'),
            'payment_method' => $ride->payment_method->value,
            'paid' => $ride->paid_at !== null,
            'cancelled_by' => $ride->cancelled_by,
            'cancellation_reason' => $ride->cancellation_reason,
            'passenger' => self::person($users[(int) $ride->passenger_id] ?? null, (int) $ride->passenger_id),
            'rider' => $ride->rider_id === null ? null : [
                'id' => (int) $ride->rider_id,
                'plate' => $rider?->plate,
                'user' => $rider !== null ? self::person($users[(int) $rider->user_id] ?? null, (int) $rider->user_id) : null,
            ],
            'requested_at' => self::time($ride->requested_at),
            'dispatch_deadline' => self::time($ride->dispatch_deadline),
            'accepted_at' => self::time($ride->accepted_at),
            'arrived_at' => self::time($ride->arrived_at),
            'started_at' => self::time($ride->started_at),
            'completed_at' => self::time($ride->completed_at),
            'paid_at' => self::time($ride->paid_at),
            'cancelled_at' => self::time($ride->cancelled_at),
            'created_at' => self::time($ride->created_at),
        ];
    }

    /**
     * Rides with their passengers, riders, open SOS and unresolved reports: a fixed number of queries for the lot.
     *
     * @param  iterable<BodaRide>  $rides
     * @return list<array<string, mixed>>
     */
    public static function rides(iterable $rides): array
    {
        $rides = collect($rides);
        $riders = BodaRider::whereIn('id', $rides->pluck('rider_id')->filter()->unique()->values())->get()->keyBy('id')->all();
        $users = self::users(array_merge(
            $rides->pluck('passenger_id')->all(),
            array_map(fn (BodaRider $r): int => (int) $r->user_id, array_values($riders)),
        ));
        $ids = $rides->pluck('id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $sos = $ids === [] ? [] : array_flip(DB::table('boda_ride_sos')->whereIn('ride_id', $ids)->where('status', 'open')
            ->distinct()->pluck('ride_id')->map(fn ($id): int => (int) $id)->all());
        $reports = $ids === [] ? [] : DB::table('boda_ride_reports')->whereIn('ride_id', $ids)->where('status', '<>', 'resolved')
            ->groupBy('ride_id')->selectRaw('ride_id, count(*) as n')->pluck('n', 'ride_id')->all();

        return $rides->map(fn (BodaRide $r): array => self::ride($r, $users, $riders) + [
            'sos_open' => isset($sos[(int) $r->id]),
            'reports_open' => (int) ($reports[(int) $r->id] ?? 0),
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public static function entry(BodaRiderLedgerEntry $e): array
    {
        return [
            'id' => (int) $e->id,
            'rider_id' => (int) $e->rider_id,
            'ride_id' => $e->ride_id,
            'kind' => $e->kind,
            'amount' => (float) $e->amount,
            'reference' => $e->reference,
            'note' => $e->note,
            'created_by' => $e->created_by,
            'created_at' => self::time($e->created_at),
        ];
    }

    /**
     * Users by id, ignoring tenant scopes (riders and passengers belong to no SACCO).
     *
     * @param  array<int, int|string|null>  $ids
     * @return array<int, User>
     */
    public static function users(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids === [] ? [] : User::withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    /**
     * @param  array<int, int>  $riderIds
     * @return array<int, float>
     */
    public static function balances(array $riderIds): array
    {
        if ($riderIds === []) {
            return [];
        }

        return DB::table('boda_rider_ledger')
            ->whereIn('rider_id', $riderIds)
            ->groupBy('rider_id')
            ->selectRaw('rider_id, coalesce(sum(amount), 0) as balance')
            ->pluck('balance', 'rider_id')
            ->map(fn ($v): float => round((float) $v, 2))
            ->all();
    }

    public static function notFound(string $what): JsonResponse
    {
        return response()->json(['error' => "That {$what} was not found.", 'reason' => 'not_found'], 404);
    }

    public static function time(?CarbonInterface $t): ?string
    {
        return $t?->toIso8601String();
    }

    /** @return array{id: int, name: ?string, phone: ?string} */
    public static function person(?User $user, int $id): array
    {
        return [
            'id' => $id,
            'name' => $user !== null ? (trim(($user->firstname ?? '').' '.($user->lastname ?? '')) ?: null) : null,
            'phone' => $user?->phone,
        ];
    }
}
