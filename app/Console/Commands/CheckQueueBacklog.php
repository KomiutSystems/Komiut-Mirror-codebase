<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use App\Services\Platform\Thresholds;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * platform.queue.backlog (alert / high) — depth and oldest-job age of the queue
 * the worker consumes, against the queue_backlog threshold. Platform-wide
 * (brand-null).
 *
 * Asks the configured queue connection, whatever its driver. It used to count
 * the database `jobs` table, but production queues on Redis: that table exists
 * (the migration does) and is always empty, so this reported "healthy" however
 * far behind the worker fell. Pending jobs only -- not the ones a worker is
 * running or that wait out a retry delay, which are not a backlog.
 */
class CheckQueueBacklog extends Command
{
    protected $signature = 'platform:check-queue-backlog {--urgent : Check the dedicated short-lived push queue}';

    protected $description = 'Alert when the pending-jobs backlog exceeds the configured depth / age';

    public function handle(PlatformNotifier $notifier): int
    {
        $threshold = (array) Thresholds::get(null, 'queue_backlog');
        $maxDepth = (int) ($threshold['depth'] ?? 1000);
        $maxAge = (int) ($threshold['oldest_job_age_s'] ?? 300);

        $urgent = (bool) $this->option('urgent');
        $queueName = $urgent ? 'urgent' : null;
        $queue = Queue::connection($urgent ? 'urgent' : null);
        $depth = (int) $queue->pendingSize($queueName);
        $oldestCreatedAt = $queue->creationTimeOfOldestPendingJob($queueName); // unix timestamp
        $oldestAge = $oldestCreatedAt !== null ? max(0, time() - (int) $oldestCreatedAt) : 0;
        $offerWindow = null;
        if ($urgent) {
            $offerWindow = max(1, (int) config('boda.tariff.offer_seconds', 20));
            if ($depth > 0) {
                $customWindow = DB::table('boda_tariffs')->where('offer_seconds', '>', 0)->min('offer_seconds');
                $offerWindow = min($offerWindow, (int) ($customWindow ?? PHP_INT_MAX));
            }
            // Derive the threshold from half the shortest configured offer window.
            // Sampling is diagnostic, not a promise to warn before expiry;
            // individual sends additionally check their immutable actual expiry.
            $maxAge = max(1, min(5, (int) config('notifications.urgent_queue_max_age_seconds', 5), intdiv($offerWindow, 2)));
        }

        if ($depth < $maxDepth && $oldestAge < $maxAge) {
            $this->info("Queue healthy — depth {$depth}, oldest {$oldestAge}s.");

            return self::SUCCESS;
        }

        $notifier->dispatch(new PlatformEvent(
            event: 'platform.queue.backlog',
            severity: 'high',
            class: 'alert',
            title: $urgent ? 'Urgent push queue backlog' : 'Queue backlog',
            summary: mb_substr("Jobs pending: {$depth} (max {$maxDepth}); oldest {$oldestAge}s (max {$maxAge}s).", 0, 140),
            brand: null,
            subject: ['type' => 'queue', 'id' => $urgent ? 'urgent' : 'default'],
            data: [
                'depth' => $depth,
                'oldestJobAgeSeconds' => $oldestAge,
                'thresholdDepth' => $maxDepth,
                'thresholdOldestJobAgeSeconds' => $maxAge,
            ] + ($urgent ? [
                'shortestConfiguredOfferSeconds' => $offerWindow,
                'reservedJobs' => (int) $queue->reservedSize($queueName),
            ] : []),
            dedupeKey: $urgent ? 'platform.queue.backlog.urgent' : 'platform.queue.backlog',
            windowMinutes: 30,
        ));

        $this->warn("Queue backlog flagged — depth {$depth}, oldest {$oldestAge}s.");

        return self::SUCCESS;
    }
}
