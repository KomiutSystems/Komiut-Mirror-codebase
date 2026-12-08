<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Services\Boda\Onboarding\Retention;
use App\Services\Boda\Onboarding\SessionEligibility;
use App\Support\Msisdn;
use Illuminate\Support\Facades\DB;

/** A user deleting their account: the boda side of it. Rides and ledger stay; identity goes. */
final class AccountDeletion
{
    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly Retention $retention,
        private readonly Presence $presence,
    ) {}

    /**
     * Inside the deletion transaction: applications (by user, or by a proven phone,
     * any brand) deleted, KYC redacted, plate freed, rider suspended and off the map.
     * $phone is the user's phone as it was before the account was scrubbed.
     * Returns the deleted application ids: pass them to closeOut() for the files.
     *
     * @return list<string>
     */
    public function scrub(int $userId, ?string $phone = null): array
    {
        $msisdn = Msisdn::normalise($phone);

        // Passengers too, so before the rider-only part: contacts go, and any live share link dies.
        DB::table('boda_safety_contacts')->where('user_id', $userId)->delete();
        DB::table('boda_ride_shares')->where('user_id', $userId)->delete();

        // users.phone is unverified: by phone only when Approval proved this user holds it,
        // and only unlinked ones (one linked to someone else, who held the number before, is theirs).
        $byPhone = $msisdn !== null && SessionEligibility::approvedLinkExists($userId, $msisdn);
        $applicationIds = BodaApplication::query()
            ->where(fn ($q) => $q->where('user_id', $userId)
                ->when($byPhone, fn ($q) => $q->orWhere(fn ($q) => $q->where('phone', $msisdn)->whereNull('user_id'))))
            ->pluck('id')->map(fn ($id): string => (string) $id)->all();
        if ($applicationIds !== []) {
            // Items and applicant tokens cascade.
            BodaApplication::query()->whereIn('id', $applicationIds)->delete();
        }
        // OTP challenges stay: they are the send/verify rate-limit ledger. Retention purges them after 2 days.

        $riderId = DB::table('boda_riders')->where('user_id', $userId)->value('id');
        if ($riderId === null) {
            return $applicationIds;
        }

        // '-' never survives normalisePlate, so no applicant's plate can collide with these.
        $tag = 'DEL-'.$riderId;
        DB::table('boda_riders')->where('id', $riderId)->update([
            'national_id' => null,
            'national_id_hmac' => null,
            'licence_number' => $tag,
            'insurance_number' => null,
            'application_id' => null,
            'plate' => $tag,
            'status' => 'suspended',
            'status_reason' => 'account_deleted',
            'updated_at' => now(),
        ]);

        DB::table('boda_rider_presence')->where('rider_id', $riderId)->update([
            'online' => false,
            'online_since' => null,
            'latitude' => null,
            'longitude' => null,
            'updated_at' => now(),
        ]);

        return $applicationIds;
    }

    /**
     * After commit: hand back a pending offer, close rides nobody can now finish
     * from this account, then delete the scrubbed applications' files.
     *
     * @param  list<string>  $applicationIds  what scrub() returned
     */
    public function closeOut(int $userId, array $applicationIds = []): void
    {
        try {
            $this->closeRides($userId);
        } finally {
            $this->offTheMap($userId);   // never throws
            // A failed delete is reported; boda:purge-applications removes orphaned directories.
            $this->retention->purgeFilesOf($applicationIds);
        }
    }

    private function offTheMap(int $userId): void
    {
        try {
            $riderId = DB::table('boda_riders')->where('user_id', $userId)->value('id');
            if ($riderId !== null) {
                $this->presence->forget((int) $riderId, $userId);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function closeRides(int $userId): void
    {
        $rider = BodaRider::where('user_id', $userId)->first();
        if ($rider !== null) {
            $this->dispatcher->withdrawForRider($rider, 'account_deleted');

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
