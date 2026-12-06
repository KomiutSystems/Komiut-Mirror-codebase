<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\NotificationType;
use App\Jobs\AdvanceBodaDispatch;
use App\Jobs\SendDevicePush;
use App\Models\FirebaseToken;
use App\Services\Notifications\FcmMessage;
use App\Services\Notifications\FcmSender;
use App\Services\Notifications\FcmSendResult;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\PushPayload;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class UrgentPushWorkerTest extends QueueTestCase
{
    #[Test]
    public function real_redis_worker_consumes_committed_encrypted_pushes_and_leaves_dispatch_work_alone(): void
    {
        $host = getenv('BODA_TEST_REDIS_HOST');
        if (! is_string($host) || $host === '') {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }
        Context::add('brand', 'testing');
        Http::preventStrayRequests();
        config([
            'notifications.boda_push_v2' => true,
            'notifications.legacy_device_role_fallback' => false,
            'database.redis.p2a_worker' => [
                'host' => $host,
                'port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379),
                'database' => (int) (getenv('BODA_TEST_REDIS_DB') ?: 5),
                'prefix' => 'p2a-worker:'.Str::uuid().':',
                'timeout' => 1.0, 'read_timeout' => 2.0,
            ],
            'queue.default' => 'p2a_default',
            'queue.connections.p2a_default' => array_merge(config('queue.connections.redis'), ['connection' => 'p2a_worker', 'queue' => 'default']),
            'queue.connections.urgent.connection' => 'p2a_worker',
        ]);
        Bus::fake()->except([SendQueuedNotifications::class, SendDevicePush::class, AdvanceBodaDispatch::class]);
        $sender = new class extends FcmSender
        {
            public array $messages = [];

            public function sendPush(string $token, FcmMessage $message, ?Closure $beforeSend = null, ?Closure $onUnregistered = null): FcmSendResult
            {
                $current = $beforeSend !== null ? $beforeSend($message) : $message;
                if ($current === null) {
                    return new FcmSendResult('skipped');
                }
                $this->messages[] = $current->wire($token);

                return new FcmSendResult('accepted');
            }
        };
        app()->instance(FcmSender::class, $sender);
        $user = $this->makeUser();
        $device = FirebaseToken::create([
            'user_id' => $user->id, 'firebase_token' => 'private-worker-token',
            'brand' => 'testing', 'locale' => 'sw',
        ]);
        $device->forceFill(['role' => 'rider'])->save();
        $this->assertSame('rider', $device->fresh()->role);
        $send = fn () => app(NotificationService::class)->dispatch(
            $user, NotificationType::System, 'Test title', 'Test body', channels: ['fcm'],
            push: new PushPayload(
                type: 'system', audience: 'rider', urgent: true,
                expiresAt: CarbonImmutable::now()->addMinute(), dedupeKey: 'worker-test',
            ),
        );
        $queue = Queue::connection('urgent');
        $redis = Redis::connection('p2a_worker');
        /** @var Worker $worker */
        $worker = app('queue.worker');
        $options = new WorkerOptions(sleep: 0, timeout: 10, maxTries: 3, force: true);

        try {
            DB::beginTransaction();
            $send();
            $this->assertSame(0, $queue->pendingSize('urgent'));
            DB::rollBack();
            $this->assertSame(0, $queue->pendingSize('urgent'));

            AdvanceBodaDispatch::dispatch(987654321);
            DB::transaction($send);
            $this->assertSame(1, $queue->pendingSize('urgent'));
            $this->assertSame(1, $queue->pendingSize('default'));
            $worker->runNextJob('urgent', 'urgent', $options);
            $this->assertCount(0, $sender->messages, 'Fanout itself must not call the provider.');
            $this->assertSame(1, $queue->pendingSize('urgent'));
            $child = json_decode($redis->lindex('queues:urgent', 0), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(SendDevicePush::class, $child['data']['commandName']);
            $this->assertStringNotContainsString('private-worker-token', $child['data']['command']);
            $worker->runNextJob('urgent', 'urgent', $options);

            $this->assertCount(1, $sender->messages);
            $this->assertSame('rider_updates', $sender->messages[0]['message']['android']['notification']['channel_id']);
            $this->assertSame(0, $queue->pendingSize('urgent'));
            $this->assertSame(0, $queue->reservedSize('urgent'));
            $this->assertSame(1, $queue->pendingSize('default'), 'The urgent worker cannot consume dispatch work.');
            $this->assertSame(1, DB::table('push_delivery_receipts')->where('outcome', 'accepted')->count());
            Http::assertNothingSent();
        } finally {
            foreach (['urgent', 'default'] as $name) {
                $redis->del('queues:'.$name, 'queues:'.$name.':notify', 'queues:'.$name.':reserved', 'queues:'.$name.':delayed');
            }
            Redis::purge('p2a_worker');
        }
    }
}
