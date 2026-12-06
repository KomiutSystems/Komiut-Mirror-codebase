<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Services\Notifications\PushDeliveryReceipts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class PushDeliveryReceiptTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    #[Test]
    public function receipt_claims_are_exclusive_and_fenced_after_reclaim(): void
    {
        $receipts = app(PushDeliveryReceipts::class);
        $time = CarbonImmutable::now();
        $key = PushDeliveryReceipts::key(1, 'event', 'private-token');
        $first = $receipts->claim($key, $time);
        $this->assertNotNull($first);
        $this->assertNull($receipts->claim($key, $time));
        $this->assertTrue($receipts->stillOwned($key, $first));

        DB::table('push_delivery_receipts')->where('delivery_key', $key)->update(['claimed_until' => now()->subSecond()]);
        $this->assertFalse($receipts->stillOwned($key, $first));
        $second = $receipts->claim($key, $time);
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
        $this->assertFalse($receipts->complete($key, $first, 'accepted'));
        $receipts->release($key, $first);
        $this->assertTrue($receipts->stillOwned($key, $second));
        $this->assertTrue($receipts->complete($key, $second, 'accepted'));
        $this->assertNull($receipts->claim($key, $time));
        $row = DB::table('push_delivery_receipts')->sole();
        $this->assertSame(2, $row->attempts);
        $this->assertNotNull($row->accepted_at);
        $this->assertStringNotContainsString('private-token', json_encode($row));
    }

    #[Test]
    public function release_permits_retry_without_erasing_other_devices_acceptance(): void
    {
        $receipts = app(PushDeliveryReceipts::class);
        $time = CarbonImmutable::now();
        $one = PushDeliveryReceipts::key(1, 'event', 'one');
        $two = PushDeliveryReceipts::key(1, 'event', 'two');
        $first = $receipts->claim($one, $time);
        $receipts->complete($one, $first, 'accepted');
        $claim = $receipts->claim($two, $time);
        $receipts->release($two, $claim);

        $this->assertNull($receipts->claim($one, $time));
        $this->assertNotNull($receipts->claim($two, $time));
        $this->assertNotSame($one, PushDeliveryReceipts::key(2, 'event', 'one'));
    }

    #[Test]
    public function receipts_expire_after_seven_days_and_pruning_preserves_current_claims(): void
    {
        $receipts = app(PushDeliveryReceipts::class);
        $now = CarbonImmutable::now();
        $this->assertNull($receipts->claim(hash('sha256', 'too-old'), $now->subDays(8)));
        foreach (['expired1', 'expired2', 'current'] as $key) {
            $receipts->claim(hash('sha256', $key), $now);
        }
        DB::table('push_delivery_receipts')->whereIn('delivery_key', [hash('sha256', 'expired1'), hash('sha256', 'expired2')])->update(['expires_at' => now()->subSecond()]);
        $this->assertSame(2, $receipts->prune(1));
        $this->assertSame(hash('sha256', 'current'), DB::table('push_delivery_receipts')->sole()->delivery_key);
        $this->artisan('notifications:prune-push-receipts')->expectsOutput('Removed 0 expired push delivery receipts.')->assertExitCode(0);
    }

    #[Test]
    public function pruning_an_empty_table_is_a_safe_no_op(): void
    {
        $this->assertSame(0, app(PushDeliveryReceipts::class)->prune());
        $this->artisan('notifications:prune-push-receipts')->expectsOutput('Removed 0 expired push delivery receipts.')->assertExitCode(0);
    }
}
