<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Jobs\RelayBodaOfferWithdrawal;
use App\Services\Boda\OfferWithdrawalOutbox;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class OfferWithdrawalSchemaTest extends QueueTestCase
{
    use BodaFixtures;

    #[Test]
    public function additive_schema_is_guarded_reversible_and_does_not_infer_old_withdrawals(): void
    {
        $rider = $this->riderNearPickup(0.3);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $offer->forceFill(['status' => 'withdrawn', 'responded_at' => now()])->save();
        $migration = require database_path('migrations/2026_12_05_150000_create_boda_offer_withdrawals.php');
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('boda_offer_withdrawals'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumns('boda_offer_withdrawals', [
            'offer_id', 'reason', 'recipient_user_id', 'available_at', 'enqueued_at',
            'lease_token', 'lease_until', 'broadcast_at', 'push_at', 'completed_at', 'last_error',
        ]));
        $this->assertSame(0, DB::table('boda_offer_withdrawals')->count());
        app(OfferWithdrawalOutbox::class)->record($offer, 'ride_cancelled');
        $migration->up();
        $this->assertSame(1, DB::table('boda_offer_withdrawals')->where('offer_id', $offer->id)->count());
        $this->assertTrue(Schema::hasIndex('boda_offer_withdrawals', ['offer_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('boda_offer_withdrawals', 'boda_withdrawal_recovery'));
        $this->assertSame('withdrawn', $offer->fresh()->status->value);
    }

    #[Test]
    public function recovery_has_a_short_shared_scheduler_lock_and_the_lease_outlives_the_worker(): void
    {
        $job = new RelayBodaOfferWithdrawal(123);
        $this->assertNull($job->connection);
        $this->assertNull($job->queue);
        $this->assertTrue($job->afterCommit);
        $this->assertLessThan(OfferWithdrawalOutbox::CLAIM_SECONDS, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.redis.retry_after'), OfferWithdrawalOutbox::CLAIM_SECONDS);
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains($event->command ?? '', 'boda:recover-offer-withdrawals'));
        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(1, $event->expiresAt);
        $this->assertFalse($event->runInBackground);
        $this->assertNull($event->repeatSeconds);
        $this->assertSame('* * * * *', $event->expression);
    }
}
