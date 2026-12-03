<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What each rider owes the platform (-) or is owed (+). Cash only in v1. */
final class RiderLedger
{
    public function balance(int $riderId): float
    {
        return round((float) BodaRiderLedgerEntry::where('rider_id', $riderId)->sum('amount'), 2);
    }

    public function entries(int $riderId, int $perPage = 20, ?int $page = null): LengthAwarePaginator
    {
        return BodaRiderLedgerEntry::where('rider_id', $riderId)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Idempotent on $reference: false when it was already recorded.
     */
    public function record(BodaRider|int $rider, string $kind, float $amount, string $reference, ?int $rideId = null, ?string $note = null, ?int $by = null): bool
    {
        $rider = $rider instanceof BodaRider ? $rider : BodaRider::findOrFail($rider);

        return DB::table('boda_rider_ledger')->insertOrIgnore([
            'brand' => $rider->brand,
            'rider_id' => $rider->id,
            'ride_id' => $rideId,
            'kind' => $kind,
            'amount' => round($amount, 2),
            'reference' => $reference,
            'note' => $note,
            'created_by' => $by,
            'created_at' => now(),
        ]) === 1;
    }

    /** -commission for a completed cash ride, once. */
    public function recordCashCommission(BodaRide $ride): bool
    {
        if ($ride->rider_id === null || $ride->commission === null) {
            return false;
        }

        return $this->record(
            (int) $ride->rider_id,
            BodaRiderLedgerEntry::CASH_COMMISSION,
            -1 * (float) $ride->commission,
            "ride:{$ride->id}:cash_commission",
            (int) $ride->id,
        );
    }

    /** The platform paid the rider: a positive amount, stored negative. */
    public function recordPayout(int $riderId, float $amount, ?string $note = null, ?int $by = null): BodaRiderLedgerEntry
    {
        $ref = 'payout:'.Str::uuid()->toString();
        $this->record($riderId, BodaRiderLedgerEntry::PAYOUT, -abs($amount), $ref, null, $note, $by);

        return BodaRiderLedgerEntry::where('reference', $ref)->firstOrFail();
    }

    /** Signed correction, e.g. + when the rider hands in the commission they owe. */
    public function recordAdjustment(int $riderId, float $amount, ?string $note = null, ?int $by = null): BodaRiderLedgerEntry
    {
        $ref = 'adjustment:'.Str::uuid()->toString();
        $this->record($riderId, BodaRiderLedgerEntry::ADJUSTMENT, $amount, $ref, null, $note, $by);

        return BodaRiderLedgerEntry::where('reference', $ref)->firstOrFail();
    }

    /**
     * Completed rides since local midnight (Africa/Nairobi).
     *
     * @return array{rides: int, gross: float, commission: float, net: float}
     */
    public function today(int $riderId): array
    {
        $from = now('Africa/Nairobi')->startOfDay()->utc();

        $row = BodaRide::where('rider_id', $riderId)
            ->where('status', RideStatus::Completed->value)
            ->where('completed_at', '>=', $from)
            ->selectRaw('count(*) as rides, coalesce(sum(fare), 0) as gross, coalesce(sum(commission), 0) as commission')
            ->first();

        $gross = round((float) ($row->gross ?? 0), 2);
        $commission = round((float) ($row->commission ?? 0), 2);

        return [
            'rides' => (int) ($row->rides ?? 0),
            'gross' => $gross,
            'commission' => $commission,
            'net' => round($gross - $commission, 2),
        ];
    }
}
