<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use Illuminate\Support\Facades\DB;

/** A user deleting their account: the boda side of it. Rides and ledger stay; identity goes. */
final class AccountDeletion
{
    public function __construct(private readonly Dispatcher $dispatcher) {}

    /** Inside the deletion transaction: KYC redacted, plate freed, rider suspended and off the map. */
    public function scrub(int $userId): void
    {
        $riderId = DB::table('boda_riders')->where('user_id', $userId)->value('id');
        if ($riderId === null) {
            return;
        }

        // '-' never survives normalisePlate, so no applicant's plate can collide with these.
        $tag = 'DEL-'.$riderId;
        DB::table('boda_riders')->where('id', $riderId)->update([
            'national_id' => $tag,
            'licence_number' => $tag,
            'plate' => $tag,
            'status' => 'suspended',
            'status_reason' => 'account_deleted',
            'updated_at' => now(),
        ]);

        DB::table('boda_rider_presence')->where('rider_id', $riderId)->update([
            'online' => false,
            'latitude' => null,
            'longitude' => null,
            'updated_at' => now(),
        ]);
    }

    /** After commit: hand back a pending offer and close rides nobody can now finish from this account. */
    public function closeOut(int $userId): void
    {
        $rider = BodaRider::where('user_id', $userId)->first();
        if ($rider !== null) {
            $offer = BodaRideOffer::where('rider_id', $rider->id)->where('status', OfferStatus::Pending->value)->first();
            if ($offer !== null) {
                $this->dispatcher->decline($rider, $offer);
            }

            $ride = BodaRide::where('rider_id', $rider->id)->whereIn('status', RideStatus::RIDER_OPEN)->first();
            if ($ride !== null) {
                $this->dispatcher->cancelBySystem($ride, 'account_deleted', RideStatus::RIDER_OPEN);
            }
        }

        // A trip already under way is the rider's to complete.
        $ride = BodaRide::where('passenger_id', $userId)->whereIn('status', RideStatus::PASSENGER_CANCELLABLE)->first();
        if ($ride !== null) {
            $this->dispatcher->cancelBySystem($ride, 'account_deleted');
        }
    }
}
