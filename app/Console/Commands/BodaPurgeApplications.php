<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Boda\Onboarding\Retention;
use Illuminate\Console\Command;

/** Daily: stale applications and their files, decided ID/document images, dead tokens and OTP codes, orphaned and unreferenced files; expired documents reopened for renewal. */
class BodaPurgeApplications extends Command
{
    protected $signature = 'boda:purge-applications';

    protected $description = 'Delete stale boda rider applications and KYC images that are no longer needed';

    public function handle(Retention $retention): int
    {
        $stale = $retention->purgeStale();
        $images = $retention->purgeDecidedImages();
        $tokens = $retention->purgeTokens();
        $challenges = $retention->purgeChallenges();
        $orphans = $retention->purgeOrphanDirectories();
        $unreferenced = $retention->purgeUnreferencedFiles();
        $lapsed = $retention->lapseExpiredDocuments();
        $failed = $stale['failed'] + $images['failed'] + $orphans['failed'] + $unreferenced['failed'] + $lapsed['failed'];

        $this->info(sprintf(
            'applications %d, decided_images %d, tokens %d, otp_challenges %d, orphan_dirs %d, unreferenced_files %d, lapsed_documents %d, failed %d',
            $stale['deleted'], $images['deleted'], $tokens, $challenges, $orphans['deleted'], $unreferenced['deleted'], $lapsed['lapsed'], $failed,
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
