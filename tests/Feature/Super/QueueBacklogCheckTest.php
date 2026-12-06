<?php

declare(strict_types=1);

namespace Tests\Feature\Super;

use App\Models\Boda\BodaTariff;
use App\Models\PlatformNotification;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * platform:check-queue-backlog reads the queue the worker consumes. It used to
 * count the database `jobs` table whatever the driver, and production queues
 * on Redis: the table is always empty there, so it could never raise the alert.
 */
final class QueueBacklogCheckTest extends QueueTestCase
{
    private function pending(int $ageSeconds, string $queue = 'default'): void
    {
        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => json_encode(['displayName' => 'App\\Jobs\\Example', 'createdAt' => time() - $ageSeconds]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time() - $ageSeconds,
            'created_at' => time() - $ageSeconds,
        ]);
    }

    #[Test]
    public function a_job_waiting_too_long_on_the_configured_queue_raises_the_alert(): void
    {
        config(['queue.default' => 'database']);
        $this->pending(600);   // over the 300s default

        $this->artisan('platform:check-queue-backlog')->expectsOutputToContain('Queue backlog flagged')->assertSuccessful();

        $this->assertDatabaseHas('platform_notifications', ['dedupe_key' => 'platform.queue.backlog']);
    }

    #[Test]
    public function the_check_asks_the_configured_connection_not_the_jobs_table(): void
    {
        // A stale row in `jobs` on a box whose queue is elsewhere is not a backlog.
        $this->pending(600);
        config(['queue.default' => 'sync']);

        $this->artisan('platform:check-queue-backlog')->expectsOutputToContain('Queue healthy')->assertSuccessful();

        $this->assertDatabaseMissing('platform_notifications', ['dedupe_key' => 'platform.queue.backlog']);
    }

    #[Test]
    public function urgent_age_is_checked_separately_from_the_default_backlog(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.urgent' => array_merge(config('queue.connections.database'), ['queue' => 'urgent']),
        ]);
        $this->pending(600);
        $this->artisan('platform:check-queue-backlog --urgent')->expectsOutputToContain('Queue healthy')->assertSuccessful();
        $this->pending(6, 'urgent');

        $this->artisan('platform:check-queue-backlog --urgent')->expectsOutputToContain('Queue backlog flagged')->assertSuccessful();
        $this->artisan('platform:check-queue-backlog')->assertSuccessful();

        $urgent = PlatformNotification::where('dedupe_key', 'platform.queue.backlog.urgent')->sole();
        $this->assertSame('urgent', $urgent->subject['id']);
        $this->assertSame(5, $urgent->data['thresholdOldestJobAgeSeconds']);
        $this->assertSame(1, $urgent->data['depth']);
        $this->assertSame(0, $urgent->data['reservedJobs']);
        $this->assertDatabaseHas('platform_notifications', ['dedupe_key' => 'platform.queue.backlog']);
    }

    #[Test]
    public function urgent_warning_uses_the_shortest_offer_window_without_changing_tariffs(): void
    {
        config(['queue.connections.urgent' => array_merge(config('queue.connections.database'), ['queue' => 'urgent'])]);
        // A previously configured short value must not wait for a generic 300s
        // warning. This test deliberately bypasses today's API minimum of 10s.
        $tariff = BodaTariff::create([
            'brand' => 'testing', 'class' => 'boda', 'base_fare' => 50,
            'per_km' => 30, 'per_minute' => 3, 'minimum_fare' => 100,
            'commission_percent' => 15, 'search_radius_km' => 5, 'offer_seconds' => 4,
        ]);
        $this->pending(3, 'urgent');

        $this->artisan('platform:check-queue-backlog --urgent')->expectsOutputToContain('Queue backlog flagged')->assertSuccessful();

        $notice = PlatformNotification::where('dedupe_key', 'platform.queue.backlog.urgent')->sole();
        $this->assertSame(2, $notice->data['thresholdOldestJobAgeSeconds']);
        $this->assertSame(4, $notice->data['shortestConfiguredOfferSeconds']);
        $this->assertSame(4, $tariff->fresh()->offer_seconds);
    }
}
