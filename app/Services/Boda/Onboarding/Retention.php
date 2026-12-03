<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Models\Boda\BodaApplicantToken;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaOtpChallenge;
use App\Models\Boda\BodaRider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** What onboarding keeps and for how long: stale applications, decided ID/document images, unreferenced files, dead tokens and codes; expired documents reopened. */
class Retention
{
    /** Idle in these for draft_purge_days: deleted with their files. */
    public const PURGEABLE = [ApplicationStatus::Draft, ApplicationStatus::Rejected, ApplicationStatus::NeedsFix];

    public const OTP_KEEP_DAYS = 2;

    /** An unreferenced file younger than this may be an upload not yet committed. */
    public const UNREFERENCED_GRACE_MINUTES = 60;

    public function __construct(
        private readonly PhotoStore $photos,
        private readonly Applications $applications,
    ) {}

    /**
     * Verified licences/insurance past their expiry open for renewal
     * (Applications::lapseExpiredDocuments), each under its row lock.
     *
     * @return array{lapsed: int, failed: int}
     */
    public function lapseExpiredDocuments(): array
    {
        $today = BodaRider::today();
        $result = ['lapsed' => 0, 'failed' => 0];

        BodaApplication::query()
            ->where(function ($q) use ($today): void {
                foreach (BodaApplication::DOCUMENT_KEYS as $doc) {
                    $q->orWhere(fn ($q) => $q->whereNotNull($doc.'_verified_at')->where($doc.'_expires_on', '<', $today));
                }
            })
            ->select('id')->chunkById(200, function ($rows) use (&$result): void {
                foreach ($rows as $row) {
                    try {
                        $lapsed = DB::transaction(function () use ($row): array {
                            $application = BodaApplication::whereKey($row->id)->lockForUpdate()->first();

                            return $application === null ? [] : $this->applications->lapseExpiredDocuments($application);
                        });
                        $result['lapsed'] += count($lapsed);
                    } catch (Throwable $e) {
                        report($e);
                        $result['failed']++;
                    }
                }
            });

        return $result;
    }

    /**
     * Stale applications go: each row locked, its files deleted, then the row
     * (items and tokens cascade). A failed file delete keeps the row for the next run.
     *
     * @return array{deleted: int, failed: int}
     */
    public function purgeStale(): array
    {
        $cutoff = now()->subDays((int) config('boda.onboarding.draft_purge_days', 90));
        $result = ['deleted' => 0, 'failed' => 0];

        $this->stale(BodaApplication::query(), $cutoff)->select('id')->chunkById(200, function ($rows) use ($cutoff, &$result): void {
            foreach ($rows as $row) {
                try {
                    if ($this->deleteIfStale((string) $row->id, $cutoff)) {
                        $result['deleted']++;
                    }
                } catch (Throwable $e) {
                    report($e);
                    $result['failed']++;
                }
            }
        });

        return $result;
    }

    /**
     * Safety net behind the decision handlers: on a rejected application the ID,
     * licence and insurance images go; on an approved one the ID image, and each
     * document once verified (an unverified one is still waiting for staff).
     *
     * @return array{deleted: int, failed: int}
     */
    public function purgeDecidedImages(): array
    {
        $rows = DB::table('boda_application_items as i')
            ->join('boda_applications as a', 'a.id', '=', 'i.application_id')
            ->whereNotNull('i.file_path')
            ->where(function ($q): void {
                $q->where(fn ($q) => $q->where('a.status', ApplicationStatus::Rejected->value)->whereIn('i.key', ['id_front', 'licence', 'insurance']))
                    ->orWhere(fn ($q) => $q->where('a.status', ApplicationStatus::Approved->value)->where(function ($q): void {
                        $q->where('i.key', 'id_front')
                            ->orWhere(fn ($q) => $q->where('i.key', 'licence')->whereNotNull('a.licence_verified_at'))
                            ->orWhere(fn ($q) => $q->where('i.key', 'insurance')->whereNotNull('a.insurance_verified_at'));
                    }));
            })
            ->orderBy('i.id')
            ->get(['i.id', 'i.file_path']);

        $result = ['deleted' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            try {
                $this->photos->deletePath((string) $row->file_path);
                // Only if it still points at that file: a reopen + new upload keeps its own.
                DB::table('boda_application_items')->where('id', $row->id)->where('file_path', $row->file_path)
                    ->update(['file_path' => null, 'updated_at' => now()]);
                $result['deleted']++;
            } catch (Throwable $e) {
                report($e);
                $result['failed']++;
            }
        }

        return $result;
    }

    /** Expired tokens (and ones revoked over OTP_KEEP_DAYS ago). */
    public function purgeTokens(): int
    {
        return BodaApplicantToken::query()
            ->where('expires_at', '<', now())
            ->orWhere('revoked_at', '<', now()->subDays(self::OTP_KEEP_DAYS))
            ->delete();
    }

    /** OTP challenges older than OTP_KEEP_DAYS (longer than any limit window). */
    public function purgeChallenges(): int
    {
        return BodaOtpChallenge::query()->where('created_at', '<', now()->subDays(self::OTP_KEEP_DAYS))->delete();
    }

    /**
     * Directories under applications/ whose application row is gone (a file
     * delete that failed after the row went). The row always exists before the
     * first upload, so no age check is needed.
     *
     * @return array{deleted: int, failed: int}
     */
    public function purgeOrphanDirectories(): array
    {
        $result = ['deleted' => 0, 'failed' => 0];
        $byId = [];
        foreach (Storage::disk(PhotoStore::DISK)->directories('applications') as $dir) {
            $id = basename($dir);
            if (Str::isUuid($id)) {
                $byId[strtolower($id)] = $id;
            }
        }

        foreach (array_chunk(array_keys($byId), 500) as $ids) {
            $live = BodaApplication::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id) => strtolower((string) $id))->all();
            foreach (array_diff($ids, $live) as $id) {
                try {
                    $this->photos->purgeApplicationFiles($byId[$id]);
                    $result['deleted']++;
                } catch (Throwable $e) {
                    report($e);
                    $result['failed']++;
                }
            }
        }

        return $result;
    }

    /**
     * Files in a live application's directory that no item references (an old
     * photo whose delete failed after a replace). Only ones older than the grace
     * period: a fresh one may belong to an upload still committing.
     *
     * @return array{deleted: int, failed: int}
     */
    public function purgeUnreferencedFiles(): array
    {
        $disk = Storage::disk(PhotoStore::DISK);
        $cutoff = now()->subMinutes(self::UNREFERENCED_GRACE_MINUTES)->getTimestamp();
        $result = ['deleted' => 0, 'failed' => 0];

        $ids = [];
        foreach ($disk->directories('applications') as $dir) {
            if (Str::isUuid(basename($dir))) {
                $ids[] = basename($dir);
            }
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            $live = BodaApplication::query()->whereIn('id', $chunk)->pluck('id')->map(fn ($id) => strtolower((string) $id))->all();
            $referenced = array_flip(DB::table('boda_application_items')->whereIn('application_id', $live)->whereNotNull('file_path')->pluck('file_path')->all());
            foreach ($chunk as $id) {
                // Dead directories are purgeOrphanDirectories' job.
                if (! in_array(strtolower($id), $live, true)) {
                    continue;
                }
                foreach ($disk->files('applications/'.$id) as $path) {
                    if (isset($referenced[$path])) {
                        continue;
                    }
                    try {
                        if ($disk->lastModified($path) < $cutoff) {
                            $disk->delete($path);
                            $result['deleted']++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        $result['failed']++;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Delete these applications' files now (rows already gone). Failures are reported, not thrown.
     *
     * @param  list<string>  $applicationIds
     */
    public function purgeFilesOf(array $applicationIds): void
    {
        foreach ($applicationIds as $id) {
            try {
                $this->photos->purgeApplicationFiles((string) $id);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * @param  Builder<BodaApplication>  $query
     * @return Builder<BodaApplication>
     */
    private function stale(Builder $query, Carbon $cutoff): Builder
    {
        return $query
            ->whereIn('status', array_map(fn (ApplicationStatus $s): string => $s->value, self::PURGEABLE))
            ->whereRaw('COALESCE(last_activity_at, created_at) < ?', [$cutoff]);
    }

    private function deleteIfStale(string $id, Carbon $cutoff): bool
    {
        return DB::transaction(function () use ($id, $cutoff): bool {
            // Re-checked under the lock: activity since the scan keeps it.
            $application = $this->stale(BodaApplication::query(), $cutoff)->whereKey($id)->lockForUpdate()->first();
            if ($application === null) {
                return false;
            }
            // Files first: if the disk throws, the row (and this lock) roll back and the next run retries.
            $this->photos->purgeApplicationFiles($application);
            BodaApplication::query()->whereKey($id)->delete();

            return true;
        });
    }
}
