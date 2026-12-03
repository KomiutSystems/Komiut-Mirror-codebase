<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Models\Boda\BodaRider;
use App\Services\Boda\Presence;
use App\Services\Platform\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Staff writes on an application (spec §10) other than approval: item verdicts,
 * identity, documents, verification, reject and needs_fix. Each runs under a row
 * lock and is audited in the same transaction (no ID numbers or names in the
 * audit). Files and notifications follow the commit.
 */
class StaffReview
{
    private const REVIEWABLE = [ApplicationStatus::UnderReview, ApplicationStatus::NeedsFix];

    private const DOCUMENT_FIELDS = [
        'licence' => ['licence_number', 'licence_expires_on'],
        'insurance' => ['insurer', 'insurance_number', 'insurance_expires_on'],
    ];

    public function __construct(
        private readonly Applications $applications,
        private readonly ApplicationFlags $flags,
        private readonly PhotoStore $photos,
        private readonly Approval $approval,
        private readonly ApplicantNotifier $notifier,
    ) {}

    /** ok or fix on one item. Under review / needs_fix; licence and insurance also once approved. */
    public function reviewItem(string $applicationId, string $key, ItemState $state, ?string $reasonEn, ?string $reasonSw, int $staffId): OnboardingResult
    {
        return DB::transaction(function () use ($applicationId, $key, $state, $reasonEn, $reasonSw, $staffId): OnboardingResult {
            $application = $this->lock($applicationId);
            if ($application === null) {
                return $this->notFound();
            }
            $this->applications->lapseExpiredDocuments($application, $staffId);
            $isDocument = in_array($key, BodaApplication::DOCUMENT_KEYS, true);
            $open = in_array($application->status, self::REVIEWABLE, true)
                || ($isDocument && $application->status === ApplicationStatus::Approved);
            if (! $open) {
                return $this->invalidStatus($application);
            }
            if ($isDocument && $application->getAttribute($key.'_verified_at') !== null) {
                return $this->documentVerified($key);
            }

            $this->applications->ensureItems($application);
            $item = BodaApplicationItem::where('application_id', $application->id)->where('key', $key)->lockForUpdate()->firstOrFail();
            $present = $key === 'plate' ? $application->plate !== null : $item->hasFile();
            if ($state === ItemState::Ok && ! $present) {
                return OnboardingResult::refused(422, 'There is nothing to approve: the applicant has not sent this yet.', 'nothing_to_review', ['item' => $key]);
            }

            $before = $item->state->value;
            // No touch: last_activity_at is the applicant's (purge clock).
            $this->applications->review($item, $state, $reasonEn, $reasonSw, $staffId);

            $this->audit('boda.application.item_reviewed', $application, [
                'item' => $key,
                'before' => $before,
                'after' => $state->value,
                'reason' => $state === ItemState::Fix ? trim((string) $reasonEn) : null,
            ], $staffId);

            return OnboardingResult::ok([]);
        });
    }

    /** The ID number (digits) and the name on the ID; recomputes the flags. */
    public function setIdentity(string $applicationId, string $nationalId, string $idName, int $staffId): OnboardingResult
    {
        return DB::transaction(function () use ($applicationId, $nationalId, $idName, $staffId): OnboardingResult {
            $application = $this->lock($applicationId);
            if ($application === null) {
                return $this->notFound();
            }
            if (! in_array($application->status, self::REVIEWABLE, true)) {
                return $this->invalidStatus($application);
            }

            $digits = (string) preg_replace('/\D+/', '', $nationalId);
            $hmac = Hmac::nationalId($digits);
            $name = trim((string) preg_replace('/\s+/', ' ', $idName));
            $before = ['national_id_set' => $application->national_id_hmac !== null, 'id_name_set' => $application->id_name !== null];
            $changed = ['national_id' => $application->national_id_hmac !== $hmac, 'id_name' => $application->id_name !== $name];

            $application->forceFill([
                'national_id' => $digits,
                'national_id_hmac' => $hmac,
                'id_name' => $name,
            ])->save();
            $flags = $this->flags->refresh($application);
            $this->flags->flagOtherHolders($application);

            $this->audit('boda.application.identity_set', $application, [
                'before' => $before,
                'after' => ['national_id_set' => true, 'id_name_set' => true],
                'changed' => $changed,
                'duplicate_id_number' => (bool) ($flags['duplicate_id_number'] ?? false),
            ], $staffId);

            return OnboardingResult::ok([]);
        });
    }

    /**
     * Licence/insurance details. Only the keys given change (null clears). A
     * verified document is fixed.
     *
     * @param  array<string, mixed>  $fields
     */
    public function setDocuments(string $applicationId, array $fields, int $staffId): OnboardingResult
    {
        return DB::transaction(function () use ($applicationId, $fields, $staffId): OnboardingResult {
            $application = $this->lock($applicationId);
            if ($application === null) {
                return $this->notFound();
            }
            if (! $this->documentsOpen($application)) {
                return $this->invalidStatus($application);
            }
            $this->applications->lapseExpiredDocuments($application, $staffId);

            $before = [];
            $after = [];
            foreach (self::DOCUMENT_FIELDS as $doc => $names) {
                $given = array_values(array_filter($names, fn (string $n): bool => array_key_exists($n, $fields)));
                if ($given === []) {
                    continue;
                }
                if ($application->getAttribute($doc.'_verified_at') !== null) {
                    return $this->documentVerified($doc);
                }
                foreach ($given as $n) {
                    $value = $fields[$n];
                    $value = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
                    $before[$n] = $this->auditValue($n, $application->getAttribute($n));
                    $application->setAttribute($n, $value);
                    $after[$n] = $this->auditValue($n, $application->getAttribute($n));
                }
            }
            $application->save();

            $this->audit('boda.application.documents_set', $application, ['before' => $before, 'after' => $after], $staffId);

            return OnboardingResult::ok([]);
        });
    }

    /**
     * Verify licence and/or insurance: image there, number and expiry set, not
     * expired (Nairobi). Item goes ok, fields are copied to the linked rider, the
     * image is deleted after commit. All or nothing.
     *
     * @param  list<string>  $documents  subset of DOCUMENT_KEYS
     */
    public function verifyDocuments(string $applicationId, array $documents, int $staffId): OnboardingResult
    {
        $result = DB::transaction(function () use ($applicationId, $documents, $staffId): OnboardingResult {
            $application = $this->lock($applicationId);
            if ($application === null) {
                return $this->notFound();
            }
            if (! $this->documentsOpen($application)) {
                return $this->invalidStatus($application);
            }
            $this->applications->lapseExpiredDocuments($application, $staffId);
            $application->load('items');
            $today = BodaRider::today();

            foreach ($documents as $doc) {
                if ($application->getAttribute($doc.'_verified_at') !== null) {
                    return $this->documentVerified($doc);
                }
                $item = $application->item($doc);
                $expires = $application->getAttribute($doc.'_expires_on');
                $missing = [];
                if ($item === null || ! $this->photos->exists($item)) {
                    $missing[] = 'image';
                }
                if (trim((string) $application->getAttribute($doc.'_number')) === '') {
                    $missing[] = 'number';
                }
                if ($expires === null) {
                    $missing[] = 'expiry';
                } elseif ($expires->toDateString() < $today) {
                    $missing[] = 'expired';
                }
                if ($missing !== []) {
                    return OnboardingResult::refused(422, 'This document cannot be verified yet.', 'document_incomplete', ['document' => $doc, 'missing' => $missing]);
                }
            }

            $now = now();
            $rider = $application->rider_id !== null ? BodaRider::whereKey($application->rider_id)->lockForUpdate()->first() : null;
            foreach ($documents as $doc) {
                $application->setAttribute($doc.'_verified_at', $now);
                $item = BodaApplicationItem::where('application_id', $application->id)->where('key', $doc)->lockForUpdate()->firstOrFail();
                $before = $item->state->value;
                $this->applications->review($item, ItemState::Ok, null, null, $staffId);
                if ($rider !== null) {
                    foreach ([...self::DOCUMENT_FIELDS[$doc], $doc.'_verified_at'] as $n) {
                        $rider->setAttribute($n, $application->getAttribute($n));
                    }
                }
                $this->audit('boda.application.document_verified', $application, [
                    'item' => $doc,
                    'before' => $before,
                    'after' => ItemState::Ok->value,
                    'expires_on' => $application->getAttribute($doc.'_expires_on')?->toDateString(),
                    'rider_id' => $rider?->id,
                ], $staffId);
            }
            $application->save();
            $rider?->save();

            return OnboardingResult::ok([]);
        });

        if ($result->ok) {
            $application = BodaApplication::with('items')->findOrFail($applicationId);
            if ($application->rider_id !== null) {
                $userId = DB::table('boda_riders')->where('id', $application->rider_id)->value('user_id');
                if ($userId !== null) {
                    app(Presence::class)->forgetRider((int) $userId);
                }
            }
            foreach ($documents as $doc) {
                $item = $application->item($doc);
                if ($item !== null && $item->hasFile()) {
                    try {
                        $this->photos->deleteItemFile($item);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            }
            $this->notifier->updated($application, 'documents_verified', array_values(array_intersect(BodaApplication::DOCUMENT_KEYS, $documents)));
        }

        return $result;
    }

    /** approve | reject | needs_fix. */
    public function decide(string $applicationId, string $decision, ?string $reason, int $staffId): OnboardingResult
    {
        return match ($decision) {
            'approve' => $this->approval->approve($applicationId, $staffId, $reason),
            'reject' => $this->reject($applicationId, (string) $reason, $staffId),
            default => $this->needsFix($applicationId, $reason, $staffId),
        };
    }

    public function reject(string $applicationId, string $reason, int $staffId): OnboardingResult
    {
        $result = DB::transaction(function () use ($applicationId, $reason, $staffId): OnboardingResult {
            $application = $this->lock($applicationId);
            if ($application === null) {
                return $this->notFound();
            }
            $was = $application->status;
            if (! in_array($was, self::REVIEWABLE, true)) {
                return $this->invalidStatus($application);
            }
            $application->forceFill([
                'status' => ApplicationStatus::Rejected,
                'decided_at' => now(),
                'decided_by' => $staffId,
                'decision_reason' => trim($reason),
                'last_activity_at' => now(),
            ])->save();

            $this->audit('boda.application.rejected', $application, [
                'before' => ['status' => $was->value],
                'after' => ['status' => ApplicationStatus::Rejected->value],
                'reason' => trim($reason),
            ], $staffId);

            return OnboardingResult::ok([]);
        });

        if ($result->ok) {
            $application = BodaApplication::with('items')->findOrFail($applicationId);
            $this->approval->deleteDecisionImages($application);
            $this->notifier->updated($application, 'rejected');
        }

        return $result;
    }

    /** Back to the applicant: at least one item must be in fix. */
    public function needsFix(string $applicationId, ?string $reason, int $staffId): OnboardingResult
    {
        $result = DB::transaction(function () use ($applicationId, $reason, $staffId): OnboardingResult {
            $application = $this->lock($applicationId);
            if ($application === null) {
                return $this->notFound();
            }
            $was = $application->status;
            if (! in_array($was, self::REVIEWABLE, true)) {
                return $this->invalidStatus($application);
            }
            $fix = BodaApplicationItem::where('application_id', $application->id)->where('state', ItemState::Fix->value)->pluck('key')->all();
            if ($fix === []) {
                return OnboardingResult::refused(422, 'Mark at least one item as needing a fix first.', 'no_fix_items');
            }
            $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
            $application->forceFill([
                'status' => ApplicationStatus::NeedsFix,
                'decision_reason' => $reason,
                'last_activity_at' => now(),
            ])->save();

            $this->audit('boda.application.needs_fix', $application, [
                'before' => ['status' => $was->value],
                'after' => ['status' => ApplicationStatus::NeedsFix->value],
                'items' => array_values($fix),
                'reason' => $reason,
            ], $staffId);

            return OnboardingResult::ok([]);
        });

        if ($result->ok) {
            $this->notifier->updated(BodaApplication::findOrFail($applicationId), 'needs_fix');
        }

        return $result;
    }

    private function lock(string $applicationId): ?BodaApplication
    {
        return BodaApplication::whereKey($applicationId)->lockForUpdate()->first();
    }

    private function documentsOpen(BodaApplication $application): bool
    {
        return in_array($application->status, [...self::REVIEWABLE, ApplicationStatus::Approved], true);
    }

    /** Dates as-is; numbers and insurer only as "set or not". */
    private function auditValue(string $field, mixed $value): mixed
    {
        if (str_ends_with($field, '_expires_on')) {
            return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        return $value !== null && $value !== '';
    }

    /** @param  array<string, mixed>  $data */
    private function audit(string $action, BodaApplication $application, array $data, int $staffId): void
    {
        AuditLogger::record(
            $action,
            ['staff_id' => $staffId] + $data,
            subject: ['type' => 'boda_application', 'id' => (string) $application->id],
            brand: $application->brand,
        );
    }

    private function notFound(): OnboardingResult
    {
        return OnboardingResult::refused(404, 'That application was not found.', 'not_found');
    }

    private function invalidStatus(BodaApplication $application): OnboardingResult
    {
        return OnboardingResult::refused(409, 'This application is '.$application->status->value.' and cannot be changed that way.', 'invalid_status', ['status' => $application->status->value]);
    }

    private function documentVerified(string $doc): OnboardingResult
    {
        return OnboardingResult::refused(409, 'This document is already verified.', 'document_verified', ['document' => $doc]);
    }
}
