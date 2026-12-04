<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Models\Boda\BodaRider;
use App\Services\Platform\AuditLogger;
use App\Support\Msisdn;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

/**
 * Applications and their items: creation, the applicant's edits and the
 * reviewer's verdicts as state transitions. Permission/status rules for the
 * HTTP layer are the *Editable() helpers; callers decide the response.
 */
class Applications
{
    public function __construct(
        private readonly PhotoStore $photos,
        private readonly SessionEligibility $eligibility,
    ) {}

    /** The (brand, phone) application, created as a draft with all six items missing. Race-safe. */
    public function firstOrCreate(string $brand, string $phone): BodaApplication
    {
        $msisdn = Msisdn::normalise($phone) ?? throw new InvalidArgumentException('Not a Kenyan mobile number.');

        $application = BodaApplication::where('brand', $brand)->where('phone', $msisdn)->first();
        if ($application === null) {
            try {
                // Savepoint when nested, so a lost race doesn't poison the caller's transaction.
                $application = DB::transaction(fn (): BodaApplication => BodaApplication::create([
                    'brand' => $brand,
                    'phone' => $msisdn,
                    'status' => ApplicationStatus::Draft->value,
                    'last_activity_at' => now(),
                ]));
            } catch (UniqueConstraintViolationException) {
                $application = BodaApplication::where('brand', $brand)->where('phone', $msisdn)->firstOrFail();
            }
        }

        $this->ensureItems($application);

        return $application->load('items');
    }

    /** Every key in ITEM_KEYS has a row (missing if new). */
    public function ensureItems(BodaApplication $application): void
    {
        $now = now();
        DB::table('boda_application_items')->insertOrIgnore(array_map(fn (string $key): array => [
            'application_id' => $application->id,
            'key' => $key,
            'state' => ItemState::Missing->value,
            'created_at' => $now,
            'updated_at' => $now,
        ], BodaApplication::ITEM_KEYS));
        $application->unsetRelation('items');
    }

    /** The applicant changed an item: missing -> in_review, fix -> updated, ok -> in_review; others stay. */
    public static function stateAfterApplicantChange(ItemState $state): ItemState
    {
        return match ($state) {
            ItemState::Missing, ItemState::Ok => ItemState::InReview,
            ItemState::Fix => ItemState::Updated,
            default => $state,
        };
    }

    /** Plate, colour and the core photos: draft or needs_fix only. */
    public function plateEditable(BodaApplication $application): bool
    {
        return $application->status->applicantEditable();
    }

    /**
     * May the applicant upload this kind now?
     * face/bike/id_front: draft, or needs_fix while that item is fix/updated.
     * licence/insurance: any status but rejected, until that document is verified.
     */
    public function photoEditable(BodaApplication $application, string $kind): bool
    {
        if (in_array($kind, BodaApplication::DOCUMENT_KEYS, true)) {
            // A verified one whose expiry has passed is open for renewal (lapseExpiredDocuments).
            return $application->status !== ApplicationStatus::Rejected
                && ($application->getAttribute($kind.'_verified_at') === null || self::documentLapsed($application, $kind));
        }
        if (! in_array($kind, BodaApplication::CORE_PHOTO_KEYS, true)) {
            return false;
        }
        if ($application->status === ApplicationStatus::Draft) {
            return true;
        }

        return $application->status === ApplicationStatus::NeedsFix
            && in_array($application->item($kind)?->state, [ItemState::Fix, ItemState::Updated], true);
    }

    /**
     * Upload limit (uploads_per_application_hour). Caller holds the upload guard.
     * Returns null when allowed, else seconds until the next slot.
     */
    private function takeUploadSlot(BodaApplication $application): ?int
    {
        $key = 'boda-upload:'.$application->id;
        if (RateLimiter::tooManyAttempts($key, (int) config('boda.onboarding.uploads_per_application_hour', 40))) {
            return max(1, RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 3600);

        return null;
    }

    /** Verified, but its expiry (Nairobi) has passed. */
    public static function documentLapsed(BodaApplication $application, string $doc): bool
    {
        $expires = $application->getAttribute($doc.'_expires_on');

        return $application->getAttribute($doc.'_verified_at') !== null
            && $expires !== null
            && $expires->toDateString() < BodaRider::today();
    }

    /**
     * Renewal: a verified licence/insurance past its expiry loses verified_at on the
     * application and its item goes back to missing, so it can be uploaded, edited
     * and verified again. The rider keeps the old (expired) copy until then, so it
     * stays not ready. Caller holds the application row lock. Saves; audited.
     *
     * @return list<string> the lapsed documents
     */
    public function lapseExpiredDocuments(BodaApplication $application, ?int $staffId = null): array
    {
        $lapsed = array_values(array_filter(BodaApplication::DOCUMENT_KEYS, fn (string $doc): bool => self::documentLapsed($application, $doc)));
        if ($lapsed === []) {
            return [];
        }

        foreach ($lapsed as $doc) {
            $application->setAttribute($doc.'_verified_at', null);
        }
        $application->save();
        BodaApplicationItem::where('application_id', $application->id)->whereIn('key', $lapsed)->update([
            'state' => ItemState::Missing->value,
            'reason_en' => null,
            'reason_sw' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'updated_at' => now(),
        ]);
        $application->unsetRelation('items');

        AuditLogger::record(
            'boda.application.document_lapsed',
            ['documents' => $lapsed, 'staff_id' => $staffId],
            subject: ['type' => 'boda_application', 'id' => (string) $application->id],
            brand: $application->brand,
        );

        return $lapsed;
    }

    /**
     * Run the photo pipeline and make it the item's file; the old file is deleted
     * at once. State: missing -> in_review, fix -> updated. One upload at a time
     * per application (else busy); editability is re-checked under the row lock
     * (else not_editable). Only the guard holder consumes an upload attempt.
     *
     * @throws PhotoRejected
     */
    public function attachPhoto(BodaApplication $application, string $kind, ?UploadedFile $file): BodaApplicationItem
    {
        if (! in_array($kind, BodaApplication::PHOTO_KEYS, true)) {
            throw new InvalidArgumentException('Not a photo item: '.$kind);
        }

        $inflight = Cache::lock('boda-upload-inflight:'.$application->id, 120);
        if (! $inflight->get()) {
            throw new PhotoRejected('upload_busy');
        }
        try {
            $wait = $this->takeUploadSlot($application);
            if ($wait !== null) {
                throw new PhotoRejected('too_many_requests', $wait);
            }

            return $this->attachPhotoNow($application, $kind, $file);
        } finally {
            $inflight->release();
        }
    }

    /** @throws PhotoRejected */
    private function attachPhotoNow(BodaApplication $application, string $kind, ?UploadedFile $file): BodaApplicationItem
    {
        $reapplyCount = (int) $application->reapply_count;
        $this->ensureItems($application);

        $path = $this->photos->put($application, $file);
        $old = null;

        try {
            $item = DB::transaction(function () use ($application, $kind, $path, $reapplyCount, &$old): BodaApplicationItem {
                // Application, then item: the order staff writes lock in. A verify or a
                // decision that ran while the photo was processed wins.
                $locked = BodaApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
                // A reopen may have deleted this upload's file while it was processed.
                if ((int) $locked->reapply_count !== $reapplyCount) {
                    throw new PhotoRejected('not_editable');
                }
                $this->lapseExpiredDocuments($locked);
                if (! $this->photoEditable($locked->load('items'), $kind)) {
                    throw new PhotoRejected('not_editable');
                }

                $item = BodaApplicationItem::where('application_id', $application->id)->where('key', $kind)->lockForUpdate()->firstOrFail();
                $old = $item->file_path;
                $item->forceFill([
                    'file_path' => $path,
                    'uploaded_at' => now(),
                    'state' => self::stateAfterApplicantChange($item->state),
                ])->save();
                $this->touch($application);

                return $item;
            });
        } catch (Throwable $e) {
            $this->photos->deletePath($path);
            throw $e;
        }

        if ($old !== null && $old !== $path) {
            try {
                $this->photos->deletePath($old);
            } catch (Throwable $e) {
                // The new photo is in; the nightly purge removes unreferenced files.
                report($e);
            }
        }
        $application->unsetRelation('items');

        return $item;
    }

    /**
     * Plate (stored as displayPlate(), e.g. "KMFA 123A") and colour. The plate item
     * moves on when missing/fix, or when an ok plate actually changed.
     */
    public function setPlateAndColour(BodaApplication $application, string $plate, string $colour): BodaApplication
    {
        $display = BodaApplication::displayPlate($plate) ?? throw new InvalidArgumentException('Not a boda plate.');
        if (! in_array($colour, BodaApplication::COLOURS, true)) {
            throw new InvalidArgumentException('Not a colour.');
        }
        $this->ensureItems($application);

        DB::transaction(function () use ($application, $display, $colour): void {
            $item = BodaApplicationItem::where('application_id', $application->id)->where('key', 'plate')->lockForUpdate()->firstOrFail();
            $changed = $application->plate !== $display;
            if (in_array($item->state, [ItemState::Missing, ItemState::Fix], true) || ($changed && $item->state === ItemState::Ok)) {
                $item->forceFill(['state' => self::stateAfterApplicantChange($item->state)])->save();
            }
            $application->forceFill(['plate' => $display, 'colour' => $colour, 'last_activity_at' => now()])->save();
        });

        return $application->load('items');
    }

    /**
     * Required for submit and not there (plate, colour, face, bike, id_front),
     * including any required item still in fix. Empty = complete.
     *
     * @return list<string>
     */
    public function missingForSubmit(BodaApplication $application): array
    {
        $missing = [];
        foreach (BodaApplication::REQUIRED_KEYS as $key) {
            if ($key === 'colour') {
                if ($application->colour === null || $application->colour === '') {
                    $missing[] = 'colour';
                }

                continue;
            }
            $item = $application->item($key);
            $present = $key === 'plate' ? $application->plate !== null : ($item?->hasFile() ?? false);
            if (! $present || $item === null || in_array($item->state, [ItemState::Missing, ItemState::Fix], true)) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /** Staff verdict on one item. ok clears the reasons; fix needs reason_en. */
    public function review(BodaApplicationItem $item, ItemState $state, ?string $reasonEn, ?string $reasonSw, int $staffId): BodaApplicationItem
    {
        if (! in_array($state, [ItemState::Ok, ItemState::Fix], true)) {
            throw new InvalidArgumentException('A review is ok or fix.');
        }
        if ($state === ItemState::Fix && trim((string) $reasonEn) === '') {
            throw new InvalidArgumentException('A fix needs reason_en.');
        }

        $item->forceFill([
            'state' => $state,
            'reason_en' => $state === ItemState::Fix ? trim((string) $reasonEn) : null,
            'reason_sw' => $state === ItemState::Fix && trim((string) $reasonSw) !== '' ? trim((string) $reasonSw) : null,
            'reviewed_by' => $staffId,
            'reviewed_at' => now(),
        ])->save();

        return $item;
    }

    /** Reopen after a rejection: every file deleted, every item back to missing. Status is the caller's. */
    public function resetItems(BodaApplication $application): void
    {
        $this->photos->purgeApplicationFiles($application);
        BodaApplicationItem::where('application_id', $application->id)->update([
            'state' => ItemState::Missing->value,
            'reason_en' => null,
            'reason_sw' => null,
            'file_path' => null,
            'uploaded_at' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'updated_at' => now(),
        ]);
        $this->ensureItems($application);
    }

    public function touch(BodaApplication $application): void
    {
        $application->forceFill(['last_activity_at' => now()])->save();
    }

    /** flags.phone_is_staff_or_crew from SessionEligibility (for the reviewer). Saves. */
    public function refreshPhoneFlag(BodaApplication $application): bool
    {
        $owner = $this->eligibility->lookup($application->phone);
        $flag = ! $owner->eligible;
        $this->setFlag($application, 'phone_is_staff_or_crew', $flag);

        return $flag;
    }

    /** Set or clear one flag (false removes the key). Saves. */
    public function setFlag(BodaApplication $application, string $name, bool $on): void
    {
        $flags = $application->flags ?? [];
        if ($on) {
            $flags[$name] = true;
        } else {
            unset($flags[$name]);
        }
        // Empty stays a JSON object ({}), never [].
        $application->forceFill(['flags' => $flags === [] ? (object) [] : $flags])->save();
    }
}
