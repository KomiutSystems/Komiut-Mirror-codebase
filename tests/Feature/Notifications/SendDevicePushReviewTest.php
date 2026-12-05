<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\NotificationType;
use App\Jobs\SendDevicePush;
use App\Models\FirebaseToken;
use App\Notifications\PlatformNotification;
use App\Services\Notifications\DeviceRegistrations;
use App\Services\Notifications\FcmMessage;
use App\Services\Notifications\FcmSender;
use App\Services\Notifications\FcmSendResult;
use App\Services\Notifications\PushPayload;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class SendDevicePushReviewTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Context::add('brand', 'testing');
        $this->travelTo(now()->startOfSecond());
    }

    #[Test]
    #[DataProvider('deadlines')]
    public function the_default_worker_uses_the_deadline_despite_old_host_attempts_and_records_expiry_itself(bool $expired): void
    {
        $host = getenv('BODA_TEST_REDIS_HOST');
        if (! is_string($host) || $host === '') {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }
        config([
            'notifications.boda_push_v2' => true,
            'database.redis.p2a_review' => [
                'host' => $host, 'port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379),
                'database' => (int) (getenv('BODA_TEST_REDIS_DB') ?: 5),
                'prefix' => 'p2a-review:'.Str::uuid().':', 'timeout' => 1, 'read_timeout' => 2,
            ],
            'queue.connections.p2a_review' => array_merge(config('queue.connections.redis'), [
                'connection' => 'p2a_review', 'queue' => 'default', 'after_commit' => false,
            ]),
        ]);
        $device = $this->device();
        $deadline = CarbonImmutable::now()->addSeconds($expired ? -5 : 60);
        $job = new SendDevicePush($device->user_id, $device->id, $device->firebase_token, $this->notification($deadline));
        $this->assertNull($job->connection, 'This is the default-queue rolling-deploy case.');
        $this->assertTrue($job->retryUntil()->equalTo($deadline->addSeconds(30)));
        $this->assertTrue($job->deadline->equalTo($deadline), 'Worker grace must never extend actual delivery.');
        $sender = $this->sender();
        $this->app->instance(FcmSender::class, $sender);
        Bus::fake()->except([SendDevicePush::class]);
        Log::spy();
        $redis = Redis::connection('p2a_review');
        $queue = Queue::connection('p2a_review');
        $failures = DB::table('failed_jobs')->count();

        try {
            $queue->push($job->beforeCommit());
            $payload = json_decode($redis->command('lpop', ['queues:default']), true, flags: JSON_THROW_ON_ERROR);
            $payload['attempts'] = 7; // Old worker could not load the new job class.
            $redis->command('rpush', ['queues:default', json_encode($payload, JSON_THROW_ON_ERROR)]);
            app('queue.worker')->runNextJob('p2a_review', 'default', new WorkerOptions(sleep: 0, timeout: 10, maxTries: 3, force: true));

            $this->assertSame(0, $queue->size('default'));
            $this->assertSame($failures, DB::table('failed_jobs')->count());
            $this->assertSame($expired ? 0 : 1, $sender->sent);
            Log::shouldHaveReceived('info')->with('push: delivery attempt', \Mockery::on(
                fn (array $context): bool => $context['outcome'] === ($expired ? 'expired' : 'accepted'),
            ))->once();
        } finally {
            $redis->command('del', ['queues:default', 'queues:default:reserved', 'queues:default:delayed', 'queues:default:notify']);
            Redis::purge('p2a_review');
        }
        Http::assertNothingSent();
    }

    public static function deadlines(): array
    {
        return ['live after old-worker failures' => [false], 'expired inside worker grace' => [true]];
    }

    #[Test]
    public function a_queued_old_registration_delivers_and_unregisters_only_the_current_owned_row(): void
    {
        $device = $this->device();
        $job = new SendDevicePush($device->user_id, $device->id, $device->firebase_token, $this->notification(CarbonImmutable::now()->addMinute()));
        $current = app(DeviceRegistrations::class)->register($device->user, $device->firebase_token, ['role' => 'passenger']);
        $this->assertNotSame($device->id, $current->id);
        $this->assertNull($device->fresh());
        $sender = $this->sender(unregistered: true);
        $this->app->call([$job, 'handle'], ['sender' => $sender]);
        $this->assertSame(1, $sender->sent);
        $this->assertNull($current->fresh());
        Http::assertNothingSent();
    }

    #[Test]
    public function urgent_backlog_check_runs_in_the_scheduler_with_shared_overlap_locks(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(
            fn ($event): bool => str_contains($event->command ?? '', 'platform:check-queue-backlog --urgent'),
        );
        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame(10, $event->repeatSeconds);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertFalse($event->runInBackground);
    }

    private function device(): FirebaseToken
    {
        $user = $this->makeUser();
        $device = FirebaseToken::create(['user_id' => $user->id, 'firebase_token' => 'p2a-review-token', 'brand' => 'testing', 'locale' => 'sw']);
        $device->forceFill(['role' => 'passenger'])->save();

        return $device;
    }

    private function notification(CarbonImmutable $deadline): PlatformNotification
    {
        return new PlatformNotification(NotificationType::Ride, 'Ride update', 'Your ride changed.', '42', channels: ['fcm'],
            push: new PushPayload('ride', audience: 'passenger', expiresAt: $deadline, dedupeKey: 'p2a-review'));
    }

    private function sender(bool $unregistered = false): FcmSender
    {
        return new class($unregistered) extends FcmSender
        {
            public int $sent = 0;

            public function __construct(private readonly bool $unregistered) {}

            public function sendPush(string $token, FcmMessage $message, ?Closure $beforeSend = null, ?Closure $onUnregistered = null): FcmSendResult
            {
                if ($beforeSend !== null && $beforeSend($message) === null) {
                    return new FcmSendResult('skipped');
                }
                $this->sent++;
                if ($this->unregistered) {
                    $onUnregistered?->__invoke();
                }

                return new FcmSendResult($this->unregistered ? 'unregistered' : 'accepted');
            }
        };
    }
}
