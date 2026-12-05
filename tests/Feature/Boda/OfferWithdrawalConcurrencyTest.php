<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Jobs\RelayBodaOfferWithdrawal;
use App\Services\Boda\OfferWithdrawalOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

final class OfferWithdrawalConcurrencyTest extends OfferWithdrawalTestCase
{
    private string $directory;

    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/withdrawal-race-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    public function simultaneous_postgresql_claims_recheck_the_real_locked_row_and_have_one_owner(): void
    {
        $row = $this->recorded();
        $first = $this->worker('first', $row->id, 'claim_hold');
        $this->awaitFile('first.claimed', $first);
        $second = $this->worker('second', $row->id, 'claim');
        $this->awaitFile('second.started', $second);
        $secondPid = (int) file_get_contents($this->directory.'/second.started');
        $this->awaitDatabaseLock($secondPid, $second);
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);

        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertNotNull($one['claim']);
        $this->assertNull($two['claim']);
        $this->assertSame(1, (int) $this->row($row->offer_id)->attempts);
        $this->assertSame($one['claim'], $this->row($row->offer_id)->lease_token);
    }

    #[Test]
    public function an_overlapping_worker_does_not_publish_while_the_first_is_outside_the_database_in_a_channel(): void
    {
        $row = $this->recorded();
        $first = $this->worker('first', $row->id, holdAt: 'broadcast');
        $this->awaitFile('first.broadcast', $first);
        $second = $this->worker('second', $row->id);
        $two = $this->workerResult($second);
        $this->assertSame([], $two['calls']);
        $this->assertTrue($first->isRunning(), 'The second worker must overlap actual publication.');
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);

        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(['push', 'broadcast'], array_column($this->journal(), 'channel'));
        $this->assertSame([0, 0], array_column($this->journal(), 'transaction_level'));
        $this->assertNotNull($this->row($row->offer_id)->completed_at);
        $this->assertSame(1, (int) $this->row($row->offer_id)->attempts);
    }

    #[Test]
    public function process_death_during_broadcast_is_recovered_without_repeating_the_acknowledged_push(): void
    {
        $row = $this->recorded();
        $first = $this->worker('crashed', $row->id, crashBroadcast: true);
        $this->assertSame(73, $first->wait(), $first->getErrorOutput().$first->getOutput());
        $abandoned = $this->row($row->offer_id);
        $this->assertNotNull($abandoned->push_at);
        $this->assertNull($abandoned->broadcast_at);
        $this->assertNull($abandoned->completed_at);
        $this->assertNotNull($abandoned->lease_token);

        Bus::fake();
        $this->assertSame(0, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        $this->travel(30)->seconds();
        $this->assertSame(1, $this->committed(fn () => app(OfferWithdrawalOutbox::class)->recover()));
        Bus::assertDispatched(RelayBodaOfferWithdrawal::class, fn ($job): bool => $job->withdrawalId === (int) $row->id);
        $second = $this->worker('recovered', $row->id);
        $result = $this->workerResult($second);

        $this->assertSame(['broadcast'], array_column($result['calls'], 'channel'));
        $journal = $this->journal();
        $this->assertSame(['push', 'broadcast', 'broadcast'], array_column($journal, 'channel'));
        $this->assertSame($journal[1]['arguments'], $journal[2]['arguments']);
        $this->assertSame($abandoned->push_at, $this->row($row->offer_id)->push_at);
        $this->assertNotNull($this->row($row->offer_id)->completed_at);
        $this->assertSame(2, (int) $this->row($row->offer_id)->attempts);
    }

    #[Test]
    public function a_late_process_cannot_overwrite_a_newer_completed_claim(): void
    {
        $row = $this->recorded();
        $first = $this->worker('late', $row->id, holdAt: 'broadcast');
        $this->awaitFile('late.broadcast', $first);
        $this->travel(21)->seconds();
        $second = $this->worker('winner', $row->id);
        $winner = $this->workerResult($second);
        $completed = $this->row($row->offer_id);
        $this->assertNotNull($completed->completed_at);
        touch($this->directory.'/late.release');
        $late = $this->workerResult($first);

        $this->assertNotSame($late['pid'], $winner['pid']);
        $this->assertSame(['push', 'broadcast'], array_column($late['calls'], 'channel'));
        $this->assertSame(['broadcast'], array_column($winner['calls'], 'channel'));
        $this->assertEquals($completed, $this->row($row->offer_id));
        $this->assertSame($late['calls'][1]['arguments'], $winner['calls'][0]['arguments'], 'At-least-once socket publication preserves the stable client dedupe identity.');
    }

    #[Test]
    public function two_recovery_hosts_with_the_same_selected_row_only_enqueue_it_once(): void
    {
        $row = $this->recorded();
        $this->fixture->table('boda_offer_withdrawals')->where('id', $row->id)->update(['enqueued_at' => null]);
        $first = $this->worker('stale_selection', $row->id, 'recover', 'selected');
        $this->awaitFile('stale_selection.selected', $first);
        $second = $this->worker('fresh_selection', $row->id, 'recover');
        $two = $this->workerResult($second);
        $this->assertTrue($first->isRunning());
        touch($this->directory.'/stale_selection.release');
        $one = $this->workerResult($first);

        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(1, $two['queued']);
        $this->assertSame(0, $one['queued']);
        $this->assertNotNull($this->row($row->offer_id)->enqueued_at);
        $this->assertSame(0, (int) $this->row($row->offer_id)->attempts);
    }

    private function worker(string $name, int $id, string $action = 'process', ?string $holdAt = null, bool $crashBroadcast = false): Process
    {
        $database = $this->databaseConfig;
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/boda/offer_withdrawal_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'], 'DB_USERNAME' => (string) $database['username'], 'DB_PASSWORD' => (string) $database['password'],
        ], json_encode([
            'config' => [
                'app.env' => 'testing', 'app.key' => config('app.key'), 'app.timezone' => 'UTC',
                'database.default' => 'pgsql', 'database.connections.pgsql' => $database,
                'cache.default' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'null',
            ],
            'directory' => $this->directory, 'name' => $name, 'id' => $id,
            'action' => $action, 'hold_at' => $holdAt, 'crash_broadcast' => $crashBroadcast,
            'now' => CarbonImmutable::now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR), 35);
        $this->workers[] = $process;
        $process->start();

        return $process;
    }

    private function awaitFile(string $name, Process $worker): void
    {
        $deadline = microtime(true) + 12;
        do {
            clearstatcache();
            if (is_file($this->directory.'/'.$name)) {
                return;
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('Withdrawal process barrier timed out: '.$name);
    }

    private function awaitDatabaseLock(int $pid, Process $worker): void
    {
        $deadline = microtime(true) + 10;
        do {
            $activity = $this->fixture->selectOne('select wait_event_type, query from pg_stat_activity where pid = ?', [$pid]);
            if (($activity->wait_event_type ?? null) === 'Lock' && str_contains($activity->query, 'boda_offer_withdrawals')) {
                return;
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('The second process did not wait on the actual PostgreSQL withdrawal row lock.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['transaction_level_at_entry']);
        $this->assertSame(0, $result['transaction_level_at_exit']);

        return $result;
    }

    private function journal(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), file($this->directory.'/channels.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }
}
