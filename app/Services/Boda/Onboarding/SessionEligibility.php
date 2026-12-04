<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\UserType;
use App\Models\Boda\BodaApplication;
use App\Models\User;
use App\Support\Msisdn;
use App\Support\StaffCapability;
use Illuminate\Support\Facades\DB;

/**
 * Who may get a passenger session from a boda phone OTP: an active passenger
 * with no staff capability and no SACCO or crew ties. Never a driver, admin,
 * superadmin, role holder (beyond the plain passenger role) or crew member.
 */
class SessionEligibility
{
    /** Call only after OTP verification; this result reveals account eligibility. */
    public function forApplication(BodaApplication $application): SessionEligibilityResult
    {
        if ($application->status === ApplicationStatus::Approved && $application->user_id !== null) {
            $user = User::withTrashed()->find($application->user_id);
            if ($user !== null) {
                if (Msisdn::normalise($user->phone) !== $application->phone) {
                    return new SessionEligibilityResult(sessionReason: 'phone_changed');
                }

                $reason = $this->ineligibleReason($user);
                if ($reason !== null) {
                    return new SessionEligibilityResult(sessionReason: $reason === 'inactive' ? 'account_inactive' : 'phone_not_eligible');
                }

                // Keep the approved link authoritative; never select a different account by phone.
                return new SessionEligibilityResult(user: $user);
            }
        }

        $owner = $this->lookup((string) $application->phone);
        $conflict = $owner->eligible && $owner->user !== null
            && ! $this->phoneProven($owner->user, (string) $application->phone);

        return new SessionEligibilityResult(
            sessionReason: $application->status === ApplicationStatus::Approved
                ? ($conflict ? 'phone_on_other_account' : 'account_inactive')
                : null,
            reason: $conflict ? 'phone_on_other_account' : null,
        );
    }

    /** The account behind this phone (any stored shape) and whether it is eligible. */
    public function lookup(string $phone): PhoneOwner
    {
        $forms = Msisdn::storedForms($phone);
        if ($forms === []) {
            return new PhoneOwner(null, false, 'invalid_phone');
        }

        // Legacy rows can hold one number in two shapes: any ineligible match makes it ineligible.
        $users = User::withTrashed()->whereIn('phone', $forms)->orderBy('id')->get();
        $crew = DB::table('crews')->whereIn('phone', $forms)->where('status', true)->exists();

        if ($users->isEmpty()) {
            return new PhoneOwner(null, ! $crew, $crew ? 'crew' : null);
        }

        foreach ($users as $user) {
            $reason = $this->ineligibleReason($user);
            if ($reason !== null) {
                return new PhoneOwner($user, false, $reason);
            }
        }
        if ($crew) {
            return new PhoneOwner($users->first(), false, 'crew');
        }

        return new PhoneOwner($users->first(), true);
    }

    /** The eligible user for this phone, or null (none, or not eligible). */
    public function eligibleUserForPhone(string $phone): ?User
    {
        $owner = $this->lookup($phone);

        return $owner->eligible ? $owner->user : null;
    }

    /**
     * users.phone is never verified (register, profile edits), so only a link made by
     * Approval itself proves this user holds the number: an approved application with
     * this phone linked to them, and the user still on that phone.
     */
    public function phoneProven(User $user, string $phone): bool
    {
        $msisdn = Msisdn::normalise($phone);
        if ($msisdn === null || Msisdn::normalise($user->phone) !== $msisdn) {
            return false;
        }

        return self::approvedLinkExists((int) $user->id, $msisdn);
    }

    /** An approved application for this phone is linked to this user (any brand). */
    public static function approvedLinkExists(int $userId, string $msisdn): bool
    {
        return DB::table('boda_applications')
            ->where('user_id', $userId)
            ->where('phone', $msisdn)
            ->where('status', 'approved')
            ->exists();
    }

    public function isEligible(User $user): bool
    {
        return $this->ineligibleReason($user) === null;
    }

    /** null when eligible, else inactive | not_passenger | staff | crew. */
    public function ineligibleReason(User $user): ?string
    {
        if ($user->trashed() || ! (bool) $user->status || $user->suspended_at !== null) {
            return 'inactive';
        }
        if ($user->type !== UserType::Passenger) {
            return 'not_passenger';
        }
        if (StaffCapability::hasBeyondPassengerRole($user) || trim((string) $user->financier) !== '') {
            return 'staff';
        }
        if ($user->sacco_id !== null || $this->hasCrewOrSaccoTies($user)) {
            return 'crew';
        }

        return null;
    }

    private function hasCrewOrSaccoTies(User $user): bool
    {
        $id = (int) $user->id;

        return DB::table('sacco_users')->where('user_id', $id)->where('status', true)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>', now()))->exists()
            || DB::table('vehicle_users')->where('user_id', $id)->where('status', true)->whereNull('deleted_at')->exists()
            || DB::table('crews')->where('user_id', $id)->where('status', true)->exists();
    }
}
