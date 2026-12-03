<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Enums\Boda\RiderStatus;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaRider;
use Illuminate\Support\Facades\DB;

/**
 * Reviewer flags, recomputed at submit and on identity changes. Each flag is set
 * when it holds and cleared when it no longer does. Never shown to the applicant.
 */
class ApplicationFlags
{
    public const FREQUENT_REAPPLY_AT = 2;

    public function __construct(private readonly Applications $applications) {}

    /** All four flags. Saves. Returns the flags now set. @return array<string, bool> */
    public function refresh(BodaApplication $application): array
    {
        $this->applications->refreshPhoneFlag($application);
        $this->applications->setFlag($application, 'duplicate_id_number', $this->duplicateIdNumber($application));
        $this->applications->setFlag($application, 'plate_on_active_rider', $this->plateOnActiveRider($application));
        $this->applications->setFlag($application, 'frequent_reapply', (int) $application->reapply_count >= self::FREQUENT_REAPPLY_AT);

        return (array) $application->flags;
    }

    /** Another application, or a rider not linked to this one, holds the same ID HMAC. */
    public function duplicateIdNumber(BodaApplication $application): bool
    {
        $hmac = $application->national_id_hmac;
        if ($hmac === null || $hmac === '') {
            return false;
        }

        return BodaApplication::where('national_id_hmac', $hmac)->where('id', '!=', $application->id)->exists()
            || $this->otherRiders($application)->where('national_id_hmac', $hmac)->exists();
    }

    /** An approved or suspended rider (not this application's own) has the same normalised plate. */
    public function plateOnActiveRider(BodaApplication $application): bool
    {
        if ($application->plate === null || $application->plate === '') {
            return false;
        }

        return $this->otherRiders($application)
            ->where('plate', BodaRider::normalisePlate((string) $application->plate))
            ->whereIn('status', [RiderStatus::Approved->value, RiderStatus::Suspended->value])
            ->exists();
    }

    /** Also flag the other applications sharing this ID number (only ever adds). */
    public function flagOtherHolders(BodaApplication $application): void
    {
        $hmac = $application->national_id_hmac;
        if ($hmac === null || $hmac === '') {
            return;
        }
        BodaApplication::where('national_id_hmac', $hmac)->where('id', '!=', $application->id)->get()
            ->each(fn (BodaApplication $other) => $this->applications->setFlag($other, 'duplicate_id_number', true));
    }

    private function otherRiders(BodaApplication $application)
    {
        return DB::table('boda_riders')
            ->when($application->rider_id !== null, fn ($q) => $q->where('id', '!=', $application->rider_id))
            ->where(fn ($q) => $q->whereNull('application_id')->orWhere('application_id', '!=', $application->id));
    }
}
