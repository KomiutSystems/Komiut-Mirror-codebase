<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Enums\Boda\RiderStatus;
use App\Enums\UserType;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaRider;
use App\Models\User;
use App\Services\Boda\Presence;
use App\Services\Platform\AuditLogger;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Approving an application (spec §9): create the passenger, or link one whose
 * phone is proven (SessionEligibility::phoneProven); refuse a staff/crew phone or
 * an unproven account on it; create the approved rider. All in one
 * transaction; a unique-index clash rolls it back and becomes a 409. Image
 * deletion and notifications run only after commit.
 */
class Approval
{
    /** Must all be ok before approval. */
    public const REVIEWED_KEYS = ['face', 'plate', 'bike', 'id_front'];

    /** Same role registration gives a passenger. */
    public const PASSENGER_ROLE = 'User';

    public function __construct(
        private readonly SessionEligibility $eligibility,
        private readonly Applications $applications,
        private readonly PhotoStore $photos,
        private readonly ApplicantNotifier $notifier,
    ) {}

    public function approve(string $applicationId, int $staffId, ?string $reason = null): OnboardingResult
    {
        try {
            $result = DB::transaction(fn (): OnboardingResult => $this->approveLocked($applicationId, $staffId, $reason));
        } catch (UniqueConstraintViolationException $e) {
            return $this->clash($e);
        }

        if ($result->ok) {
            app(Presence::class)->forgetRider((int) $result->body['user_id']);
            $application = BodaApplication::with('items')->findOrFail($applicationId);
            $this->deleteDecisionImages($application);
            $this->notifier->updated($application, 'approved');
        }

        return $result;
    }

    /**
     * On approve or reject: id_front goes; licence/insurance go too unless the
     * application is approved and that document still awaits verification.
     */
    public function deleteDecisionImages(BodaApplication $application): void
    {
        foreach (['id_front', ...BodaApplication::DOCUMENT_KEYS] as $key) {
            $item = $application->item($key);
            if ($item === null || ! $item->hasFile()) {
                continue;
            }
            $pending = in_array($key, BodaApplication::DOCUMENT_KEYS, true)
                && $application->status === ApplicationStatus::Approved
                && $application->getAttribute($key.'_verified_at') === null;
            if (! $pending) {
                try {
                    $this->photos->deleteItemFile($item);
                } catch (\Throwable $e) {
                    // The purge command's safety net retries it.
                    report($e);
                }
            }
        }
    }

    private function approveLocked(string $applicationId, int $staffId, ?string $reason): OnboardingResult
    {
        $application = BodaApplication::whereKey($applicationId)->lockForUpdate()->first();
        if ($application === null) {
            return OnboardingResult::refused(404, 'That application was not found.', 'not_found');
        }
        $was = $application->status;
        if (! in_array($was, [ApplicationStatus::UnderReview, ApplicationStatus::NeedsFix], true)) {
            return OnboardingResult::refused(409, 'Only an application under review or needing fixes can be approved.', 'invalid_status', ['status' => $was->value]);
        }

        $application->load('items');
        $notOk = array_values(array_filter(self::REVIEWED_KEYS, fn (string $k): bool => $application->item($k)?->state !== ItemState::Ok));
        if ($notOk !== []) {
            return OnboardingResult::refused(422, 'Mark every required item ok first.', 'items_not_ok', ['items' => $notOk]);
        }
        if ($application->national_id === null || $application->national_id_hmac === null || trim((string) $application->id_name) === '') {
            return OnboardingResult::refused(422, 'Enter the ID number and the name on the ID first.', 'identity_missing');
        }

        $owner = $this->eligibility->lookup((string) $application->phone);
        if (! $owner->eligible) {
            $this->applications->setFlag($application, 'phone_is_staff_or_crew', true);

            return OnboardingResult::refused(409, 'This phone belongs to a staff or crew account and cannot be a rider.', 'phone_not_eligible');
        }

        // The applicant proved the phone by OTP; an account merely claiming it did not.
        if ($owner->user !== null && ! $this->eligibility->phoneProven($owner->user, (string) $application->phone)) {
            $this->applications->setFlag($application, 'phone_has_unverified_account', true);

            return OnboardingResult::refused(409, 'Another account holds this phone without proving it, so it cannot be linked.', 'phone_unverified_account');
        }

        // Friendly answer; the partial unique index is what holds under a race.
        $idTaken = BodaRider::where('national_id_hmac', $application->national_id_hmac)
            ->whereIn('status', [RiderStatus::Pending->value, RiderStatus::Approved->value, RiderStatus::Suspended->value])
            ->exists();
        if ($idTaken) {
            return $this->idInUse();
        }

        $created = $owner->user === null;
        $user = $owner->user ?? $this->createPassenger($application);

        $rider = BodaRider::where('user_id', $user->id)->lockForUpdate()->first();
        if ($rider !== null && $rider->status !== RiderStatus::Rejected) {
            return OnboardingResult::refused(409, 'This account already has a rider profile.', 'already_a_rider', ['rider_id' => (int) $rider->id]);
        }
        $rider ??= new BodaRider;
        $rider->forceFill([
            'user_id' => $user->id,
            'brand' => $application->brand,
            'class' => 'boda',
            'plate' => BodaRider::normalisePlate((string) $application->plate),
            'colour' => $application->colour,
            'bike_color' => $application->colour !== null ? ucfirst((string) $application->colour) : null,
            'national_id' => $application->national_id,
            'national_id_hmac' => $application->national_id_hmac,
            'licence_number' => $application->licence_number,
            'licence_expires_on' => $application->licence_expires_on,
            'licence_verified_at' => $application->licence_verified_at,
            'insurer' => $application->insurer,
            'insurance_number' => $application->insurance_number,
            'insurance_expires_on' => $application->insurance_expires_on,
            'insurance_verified_at' => $application->insurance_verified_at,
            'application_id' => $application->id,
            'status' => RiderStatus::Approved,
            'status_reason' => null,
            'approved_at' => now(),
            'approved_by' => $staffId,
        ])->save();

        $application->forceFill([
            'status' => ApplicationStatus::Approved,
            'decided_at' => now(),
            'decided_by' => $staffId,
            'decision_reason' => $reason,
            'user_id' => $user->id,
            'rider_id' => $rider->id,
            'last_activity_at' => now(),
        ])->save();

        AuditLogger::record(
            'boda.application.approved',
            [
                'before' => ['status' => $was->value],
                'after' => ['status' => ApplicationStatus::Approved->value],
                'reason' => $reason,
                'staff_id' => $staffId,
                'user_id' => (int) $user->id,
                'user_created' => $created,
                'rider_id' => (int) $rider->id,
            ],
            subject: ['type' => 'boda_application', 'id' => (string) $application->id],
            brand: $application->brand,
        );

        return OnboardingResult::ok(['application_id' => (string) $application->id, 'user_id' => (int) $user->id, 'rider_id' => (int) $rider->id, 'user_created' => $created]);
    }

    /** A passenger as registration makes one: local 07.. phone, unusable password, the User role. */
    private function createPassenger(BodaApplication $application): User
    {
        $parts = preg_split('/\s+/', trim((string) $application->id_name), 2) ?: [];

        $user = new User;
        $user->forceFill([
            'firstname' => $parts[0] ?? null,
            'lastname' => $parts[1] ?? null,
            'phone' => Phone::normalise((string) $application->phone),
            'password' => Str::random(64),
            'type' => UserType::Passenger,
            'status' => true,
        ])->save();

        $role = Role::where('name', self::PASSENGER_ROLE)->where('guard_name', 'web')->first()
            ?? Role::create(['name' => self::PASSENGER_ROLE, 'guard_name' => 'web']);
        $user->assignRole($role);

        return $user;
    }

    private function clash(UniqueConstraintViolationException $e): OnboardingResult
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'boda_riders_one_active_per_national_id') => $this->idInUse(),
            str_contains($message, 'boda_riders_plate_unique') => OnboardingResult::refused(409, 'Another rider already has this plate.', 'plate_in_use'),
            str_contains($message, 'boda_riders_user_id_unique') => OnboardingResult::refused(409, 'This account already has a rider profile.', 'already_a_rider'),
            default => OnboardingResult::refused(409, 'Something changed while approving. Try again.', 'conflict'),
        };
    }

    private function idInUse(): OnboardingResult
    {
        return OnboardingResult::refused(409, 'An active rider already has this ID number.', 'id_number_in_use');
    }
}
