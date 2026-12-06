<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\PlatformNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class UrgentPushQueueRedisTest extends QueueTestCase
{
    #[Test]
    public function urgent_monitor_reads_the_real_prefixed_pending_queue_without_counting_other_work(): void
    {
        $host = getenv('BODA_TEST_REDIS_HOST');
        if (! is_string($host) || $host === '') {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }
        $prefix = 'p2a-monitor:'.Str::uuid().':';
        $redisConfig = [
            'host' => $host,
            'port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379),
            'database' => (int) (getenv('BODA_TEST_REDIS_DB') ?: 5),
            'prefix' => $prefix,
            'timeout' => 1.0,
            'read_timeout' => 2.0,
        ];
        config([
            'database.redis.p2a_monitor' => $redisConfig,
            'database.redis.p2a_monitor_other' => array_merge($redisConfig, ['prefix' => $prefix.'other:']),
            'queue.connections.urgent.connection' => 'p2a_monitor',
        ]);
        $queue = Queue::connection('urgent');
        $redis = Redis::connection('p2a_monitor');
        $payload = static fn (int $age): string => json_encode([
            'id' => (string) Str::uuid(), 'displayName' => 'P2A monitor fixture',
            'createdAt' => time() - $age, 'attempts' => 0,
        ], JSON_THROW_ON_ERROR);

        try {
            $queue->pushRaw($payload(600), 'default');
            // Reserved and delayed jobs are not pending. Their safety comes
            // from the consumer timeout and delivery deadline, not this alert.
            $redis->zadd('queues:urgent:reserved', time() + 30, $payload(600));
            $redis->zadd('queues:urgent:delayed', time() + 30, $payload(600));
            $this->artisan('platform:check-queue-backlog --urgent')
                ->expectsOutputToContain('Queue healthy')->assertSuccessful();
            $this->assertDatabaseMissing('platform_notifications', ['dedupe_key' => 'platform.queue.backlog.urgent']);

            $queue->pushRaw($payload(6), 'urgent');
            $this->artisan('platform:check-queue-backlog --urgent')
                ->expectsOutputToContain('Queue backlog flagged')->assertSuccessful();

            $notice = PlatformNotification::where('dedupe_key', 'platform.queue.backlog.urgent')->sole();
            $this->assertSame(1, $notice->data['depth']);
            $this->assertSame(1, $notice->data['reservedJobs']);
            $this->assertGreaterThanOrEqual(6, $notice->data['oldestJobAgeSeconds']);
            $this->assertSame(1, $redis->llen('queues:default'));
            $this->assertSame(1, $redis->llen('queues:urgent'));
            // Same DB, different explicit prefix: the production-prefix path
            // must not read an unprefixed or another deployment's queue.
            $this->assertSame(0, Redis::connection('p2a_monitor_other')->llen('queues:urgent'));
        } finally {
            foreach (['default', 'urgent'] as $name) {
                $redis->del('queues:'.$name, 'queues:'.$name.':notify', 'queues:'.$name.':reserved', 'queues:'.$name.':delayed');
            }
            Redis::purge('p2a_monitor');
            Redis::purge('p2a_monitor_other');
        }
    }
}
