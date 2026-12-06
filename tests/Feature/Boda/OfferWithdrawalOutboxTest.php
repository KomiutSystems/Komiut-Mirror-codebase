<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Jobs\RelayBodaOfferWithdrawal;
use App\Services\Boda\OfferWithdrawalOutbox;
use App\Services\Boda\OfferWithdrawalPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class OfferWithdrawalOutboxTest extends OfferWithdrawalTestCase
{
    #[Test]
    public function recording_requires_a_transaction_and_a_current_withdrawn_authoritative_offer(): void
    {
        $offer = $this->offer();
        try {
            $this->committed(fn () => app(OfferWithdrawalOutbox::class)->record($offer, 'ride_cancelled'));
            $this->fail('Recording outside a transaction must fail.');
        } catch (LogicException) {
            $this->assertSame(0, $this->fixture->table('boda_offer_withdrawals')->where('offer_id', $offer->id)->count());
        }
        $this->fixture->table('boda_ride_offers')->where('id', $offer->id)->update(['status' => 'pending']);
        try {
            $this->recorded($offer);
            $this->fail('The passed model cannot substitute for the authoritative current state.');
        } catch (LogicException) {
            $this->assertSame(0, $this->fixture->table('boda_offer_withdrawals')->where('offer_id', $offer->id)->count());
        }
        Bus::assertNothingDispatched();
    }

    #[Test]
    public function recording_and_transition_roll_back_together_and_only_outer_commit_publishes(): void
    {
        $offer = $this->offer('pending');
        $this->committed(function () use ($offer): void {
            DB::beginTransaction();
            DB::table('boda_ride_offers')->where('id', $offer->id)->update(['status' => 'withdrawn']);
            DB::transaction(fn () => app(OfferWithdrawalOutbox::class)->record($offer, 'ride_cancelled'));
            $this->assertSame(1, DB::table('boda_offer_withdrawals')->where('offer_id', $offer->id)->count());
            Bus::assertNothingDispatched();
            DB::rollBack();
        });
        $this->assertSame('pending', $this->fixture->table('boda_ride_offers')->where('id', $offer->id)->value('status'));
        $this->assertSame(0, $this->fixture->table('boda_offer_withdrawals')->where('offer_id', $offer->id)->count());
        Bus::assertNothingDispatched();

        $this->committed(function () use ($offer): void {
            DB::beginTransaction();
            DB::table('boda_ride_offers')->where('id', $offer->id)->update(['status' => 'withdrawn']);
            DB::transaction(fn () => app(OfferWithdrawalOutbox::class)->record($offer, 'ride_cancelled'));
            Bus::assertNothingDispatched();
            DB::commit();
        });
        $row = $this->row($offer->id);
        Bus::assertDispatched(RelayBodaOfferWithdrawal::class, fn ($job): bool => $job->withdrawalId === (int) $row->id
            && $job->connection === null && $job->queue === null && $job->afterCommit);
        Bus::assertDispatchedTimes(RelayBodaOfferWithdrawal::class, 1);
        $this->assertNotNull($row->enqueued_at);
    }

    #[Test]
    public function duplicate_recording_preserves_the_first_reason_recipient_and_occurrence(): void
    {
        $offer = $this->offer();
        $time = CarbonImmutable::now()->subSecond();
        $first = $this->recorded($offer, 'ride_cancelled', $time);
        $this->travel(2)->seconds();
        $second = $this->recorded($offer, 'system_cancelled');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('ride_cancelled', $second->reason);
        $this->assertTrue(CarbonImmutable::parse($second->occurred_at)->equalTo($time));
        $this->assertSame($this->recipientId, (int) $second->recipient_user_id);
        $this->assertSame(1, $this->fixture->table('boda_offer_withdrawals')->where('offer_id', $offer->id)->count());
        Bus::assertDispatchedTimes(RelayBodaOfferWithdrawal::class, 1);
        $this->assertStringNotContainsString('@example.test', json_encode($second));
        $this->assertStringNotContainsString('Withdrawal Fixture', json_encode($second));
    }

    #[Test]
    public function claims_are_exclusive_expire_after_twenty_seconds_and_honor_available_at(): void
    {
        $row = $this->recorded();
        $service = app(OfferWithdrawalOutbox::class);
        $first = $this->committed(fn () => $service->claim($row->id));
        $this->assertNotNull($first);
        $this->assertSame(1, (int) $first->attempts);
        $this->assertTrue(CarbonImmutable::parse($first->lease_until)->equalTo(CarbonImmutable::now()->addSeconds(20)));
        $this->assertNull($this->committed(fn () => $service->claim($row->id)));
        $this->travel(20)->seconds();
        $second = $this->committed(fn () => $service->claim($row->id));
        $this->assertNotNull($second);
        $this->assertNotSame($first->lease_token, $second->lease_token);
        $this->assertSame(2, (int) $second->attempts);
        $this->fixture->table('boda_offer_withdrawals')->where('id', $row->id)->update([
            'lease_token' => null, 'lease_until' => null, 'available_at' => now()->addSecond(),
        ]);
        $this->assertNull($this->committed(fn () => $service->claim($row->id)));
        $this->travel(1)->seconds();
        $this->assertNotNull($this->committed(fn () => $service->claim($row->id)));
    }

    #[Test]
    public function successful_processing_publishes_each_channel_once_with_frozen_arguments_and_without_locks(): void
    {
        $row = $this->recorded();
        $publisher = $this->publisher();
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));

        $this->assertSame(['push', 'broadcast'], array_column($publisher->calls, 'channel'));
        $this->assertSame([0, 0], array_column($publisher->calls, 'transaction_level'));
        foreach ($publisher->calls as $call) {
            $this->assertSame([$this->recipientId, 'testing', (int) $row->ride_id, $this->riderId, (int) $row->offer_id, 'ride_cancelled'], array_slice($call['arguments'], 0, 6));
            $this->assertTrue($call['arguments'][6]->equalTo(CarbonImmutable::parse($row->occurred_at)));
        }
        $final = $this->row($row->offer_id);
        $this->assertNotNull($final->broadcast_at);
        $this->assertNotNull($final->push_at);
        $this->assertNotNull($final->completed_at);
        $this->assertNull($final->lease_token);
        $this->assertNull($final->lease_until);
        $this->assertSame(1, (int) $final->attempts);
    }

    #[Test]
    public function process_refuses_an_outer_transaction_before_any_claim_or_publication(): void
    {
        $row = $this->recorded();
        $publisher = $this->publisher();
        try {
            $this->committed(fn () => DB::transaction(fn () => app(OfferWithdrawalOutbox::class)->process($row->id)));
            $this->fail('Publication with an outer transaction must be refused.');
        } catch (LogicException) {
            $this->assertSame([], $publisher->calls);
            $this->assertSame(0, (int) $this->row($row->offer_id)->attempts);
        }
    }

    #[Test]
    #[DataProvider('channelFailures')]
    public function a_failed_channel_does_not_block_the_other_and_only_failed_work_is_retried(string $failedChannel, bool $loggerFails): void
    {
        $row = $this->recorded();
        $fail = true;
        $publisher = $this->publisher(function (string $channel) use (&$fail, $failedChannel): void {
            if ($channel === $failedChannel && $fail) {
                $fail = false;
                throw new RuntimeException('private provider body must not be stored');
            }
        });
        if ($loggerFails) {
            Log::shouldReceive('warning')->once()->with('boda.offer_withdrawal_retry', [
                'stage' => $failedChannel, 'exception' => RuntimeException::class,
            ])->andThrow(new RuntimeException('logger unavailable'));
        }
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));
        $failed = $this->row($row->offer_id);
        $healthyChannel = $failedChannel === 'push' ? 'broadcast' : 'push';
        $this->assertSame(['push', 'broadcast'], array_column($publisher->calls, 'channel'));
        $this->assertNotNull($failed->{$healthyChannel.'_at'});
        $this->assertNull($failed->{$failedChannel.'_at'});
        $this->assertNull($failed->completed_at);
        $this->assertNull($failed->lease_token);
        $this->assertSame($failedChannel.'_failed', $failed->last_error);
        $this->assertTrue(CarbonImmutable::parse($failed->available_at)->equalTo(CarbonImmutable::now()->addSeconds(2)));
        $this->assertStringNotContainsString('private provider', json_encode($failed));
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));
        $this->assertCount(2, $publisher->calls, 'Backoff cannot be bypassed by another job.');
        $this->travel(2)->seconds();
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));

        $this->assertSame(['push', 'broadcast', $failedChannel], array_column($publisher->calls, 'channel'));
        $firstFailure = $failedChannel === 'push' ? 0 : 1;
        $this->assertEquals($publisher->calls[$firstFailure]['arguments'], $publisher->calls[2]['arguments']);
        $this->assertSame($failed->{$healthyChannel.'_at'}, $this->row($row->offer_id)->{$healthyChannel.'_at'});
        $this->assertNotNull($this->row($row->offer_id)->completed_at);
        $this->assertNull($this->row($row->offer_id)->last_error);
    }

    public static function channelFailures(): array
    {
        return [
            'push fails while broadcast succeeds' => ['push', false],
            'broadcast fails after push succeeds' => ['broadcast', false],
            'failed push and warning logger cannot suppress broadcast' => ['push', true],
        ];
    }

    #[Test]
    public function publisher_resolution_failure_is_durable_redacted_and_retried_without_losing_the_claim(): void
    {
        $row = $this->recorded();
        $this->app->bind(OfferWithdrawalPublisher::class, fn () => throw new RuntimeException('private configuration details'));
        Log::shouldReceive('warning')->once()->with('boda.offer_withdrawal_retry', [
            'stage' => 'publication', 'exception' => RuntimeException::class,
        ]);

        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));
        $failed = $this->row($row->offer_id);
        $this->assertSame('publication_failed', $failed->last_error);
        $this->assertNull($failed->lease_token);
        $this->assertNull($failed->lease_until);
        $this->assertNull($failed->push_at);
        $this->assertNull($failed->broadcast_at);
        $this->assertNull($failed->completed_at);
        $this->assertStringNotContainsString('private configuration', json_encode($failed));
        $this->assertTrue(CarbonImmutable::parse($failed->available_at)->equalTo(CarbonImmutable::now()->addSeconds(2)));

        $publisher = $this->publisher();
        $this->travel(2)->seconds();
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));
        $this->assertSame(['push', 'broadcast'], array_column($publisher->calls, 'channel'));
        $this->assertNotNull($this->row($row->offer_id)->completed_at);
        $this->assertNull($this->row($row->offer_id)->last_error);
    }

    #[Test]
    public function repeated_publication_failures_have_a_bounded_sixty_second_backoff(): void
    {
        $row = $this->recorded();
        $publisher = $this->publisher(fn () => throw new RuntimeException('offline provider'));
        $delays = [];
        for ($attempt = 1; $attempt <= 8; $attempt++) {
            $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));
            $failed = $this->row($row->offer_id);
            $delays[] = (int) CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($failed->available_at));
            $this->assertSame($attempt, (int) $failed->attempts);
            $this->assertNull($failed->broadcast_at);
            $this->assertNull($failed->push_at);
            $this->assertSame('push_broadcast_failed', $failed->last_error);
            $this->travelTo(CarbonImmutable::parse($failed->available_at));
        }
        $this->assertSame([2, 4, 8, 16, 32, 60, 60, 60], $delays);
        $this->assertSame(array_merge(...array_fill(0, 8, ['push', 'broadcast'])), array_column($publisher->calls, 'channel'));
    }

    #[Test]
    #[DataProvider('staleCompletions')]
    public function a_stale_worker_cannot_finish_or_release_a_replacement_lease(bool $throw): void
    {
        $row = $this->recorded();
        $replacement = (string) Str::uuid();
        $publisher = $this->publisher(function () use ($row, $replacement, $throw): void {
            $this->fixture->table('boda_offer_withdrawals')->where('id', $row->id)->update([
                'lease_token' => $replacement, 'lease_until' => now()->addSeconds(20),
                'enqueued_at' => now()->addSecond(), 'last_error' => 'replacement_owner',
            ]);
            if ($throw) {
                throw new RuntimeException('late failure');
            }
        });
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));

        $final = $this->row($row->offer_id);
        $this->assertSame(['push'], array_column($publisher->calls, 'channel'));
        $this->assertSame($replacement, $final->lease_token);
        $this->assertSame('replacement_owner', $final->last_error);
        $this->assertNotNull($final->enqueued_at);
        $this->assertNull($final->broadcast_at);
        $this->assertNull($final->push_at);
        $this->assertNull($final->completed_at);
    }

    public static function staleCompletions(): array
    {
        return ['late success' => [false], 'late error' => [true]];
    }

    #[Test]
    public function expired_lease_during_publication_cannot_acknowledge_or_send_the_next_channel(): void
    {
        $row = $this->recorded();
        $publisher = $this->publisher(fn () => $this->travel(20)->seconds());
        $this->committed(fn () => app(OfferWithdrawalOutbox::class)->process($row->id));
        $this->assertSame(['push'], array_column($publisher->calls, 'channel'));
        $this->assertNull($this->row($row->offer_id)->push_at);
        $this->assertNull($this->row($row->offer_id)->broadcast_at);
        $this->assertNull($this->row($row->offer_id)->completed_at);
        $this->assertNotNull($this->committed(fn () => app(OfferWithdrawalOutbox::class)->claim($row->id)));
    }

    #[Test]
    public function lost_queue_publication_is_recoverable_after_thirty_seconds_without_early_replay(): void
    {
        $row = $this->recorded();
        Bus::fake(); // Simulate the previously accepted queue publication being lost.
        $this->assertSame(0, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        $this->travel(29)->seconds();
        $this->assertSame(0, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        $this->travel(1)->seconds();
        $this->assertSame(1, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        Bus::assertDispatchedTimes(RelayBodaOfferWithdrawal::class, 1);
        $this->assertSame(0, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        $this->assertSame(0, (int) $this->row($row->offer_id)->attempts, 'Enqueue does not count as a publication attempt.');
    }

    #[Test]
    public function bounded_recovery_moves_past_the_first_hundred_pending_rows(): void
    {
        $rows = [];
        for ($i = 0; $i < 101; $i++) {
            $rows[] = $this->recorded();
        }
        $this->fixture->table('boda_offer_withdrawals')->whereIn('offer_id', $this->offerIds)->update(['enqueued_at' => null]);
        Bus::fake();
        $this->assertSame(100, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover(100)));
        $this->travel(10)->seconds();
        $this->assertSame(1, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover(100)));
        $this->assertSame(0, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover(100)));
        Bus::assertDispatchedTimes(RelayBodaOfferWithdrawal::class, 101);
        Bus::assertDispatched(RelayBodaOfferWithdrawal::class, fn ($job): bool => $job->withdrawalId === (int) $rows[100]->id);
    }

    #[Test]
    public function enqueue_failure_retains_the_row_defers_five_seconds_and_does_not_fail_the_committed_change(): void
    {
        $originalBus = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('private Redis failure'));
        try {
            $row = $this->recorded();
        } finally {
            Bus::swap($originalBus);
        }
        $this->assertNull($row->enqueued_at);
        $this->assertSame('enqueue_failed', $row->last_error);
        $this->assertTrue(CarbonImmutable::parse($row->available_at)->equalTo(CarbonImmutable::now()->addSeconds(5)));
        $this->assertStringNotContainsString('private Redis', json_encode($row));
        Bus::fake();
        $this->assertSame(0, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        $this->travel(5)->seconds();
        $this->assertSame(1, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        Bus::assertDispatchedTimes(RelayBodaOfferWithdrawal::class, 1);
    }

    #[Test]
    public function delayed_enqueue_failure_does_not_clear_a_newer_publication_marker(): void
    {
        $marker = CarbonImmutable::now()->addSeconds(31);
        Bus::shouldReceive('dispatch')->once()->andReturnUsing(function ($job) use ($marker): void {
            $this->fixture->table('boda_offer_withdrawals')->where('id', $job->withdrawalId)->update([
                'enqueued_at' => $marker, 'available_at' => $marker->addSeconds(10),
            ]);
            throw new RuntimeException('old enqueue returned late');
        });
        $row = $this->recorded();
        $this->assertTrue(CarbonImmutable::parse($row->enqueued_at)->equalTo($marker));
        $this->assertTrue(CarbonImmutable::parse($row->available_at)->equalTo($marker->addSeconds(10)));
        $this->assertNull($row->last_error);
    }

    #[Test]
    public function logger_failure_cannot_turn_a_committed_enqueue_failure_into_an_api_exception(): void
    {
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('logger unavailable'));
        $row = $this->recorded();
        $this->assertSame('enqueue_failed', $row->last_error);
        $this->assertNull($row->enqueued_at);
        $this->assertNull($row->completed_at);
    }

    #[Test]
    public function real_redis_worker_consumes_a_committed_relay_and_duplicate_jobs_do_not_republish(): void
    {
        $host = getenv('BODA_TEST_REDIS_HOST');
        if (! is_string($host) || $host === '') {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }
        config([
            'database.redis.p2b_outbox_worker' => [
                'host' => $host, 'port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379),
                'database' => (int) (getenv('BODA_TEST_REDIS_DB') ?: 5),
                'prefix' => 'p2b-outbox:'.Str::uuid().':', 'timeout' => 1.0, 'read_timeout' => 2.0,
            ],
            'queue.default' => 'redis',
            'queue.connections.redis.connection' => 'p2b_outbox_worker',
        ]);
        Bus::fake()->except([RelayBodaOfferWithdrawal::class]);
        $queue = Queue::connection('redis');
        $redis = Redis::connection('p2b_outbox_worker');
        $publisher = $this->publisher();
        /** @var Worker $worker */
        $worker = app('queue.worker');
        $options = new WorkerOptions(sleep: 0, timeout: 10, maxTries: 3, force: true);

        try {
            $row = $this->recorded();
            $this->assertSame(1, $queue->pendingSize('default'));
            $this->committed(fn () => $worker->runNextJob('redis', 'default', $options));
            $this->assertSame(['push', 'broadcast'], array_column($publisher->calls, 'channel'));
            $this->assertNotNull($this->row($row->offer_id)->completed_at);
            $this->committed(fn () => Bus::dispatch(new RelayBodaOfferWithdrawal($row->id)));
            $this->committed(fn () => $worker->runNextJob('redis', 'default', $options));
            $this->assertCount(2, $publisher->calls);
            $this->assertSame(0, $queue->pendingSize('default'));
            $this->assertSame(0, $queue->reservedSize('default'));
            $this->assertSame([0, 0], array_column($publisher->calls, 'transaction_level'));
        } finally {
            $redis->del('queues:default', 'queues:default:notify', 'queues:default:reserved', 'queues:default:delayed');
            Redis::purge('p2b_outbox_worker');
        }
    }
}
