<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PushDeliveryConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $key;

    private ConnectionInterface $fixture;

    private array $database;

    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->assertSame('pgsql', config('database.default'));
        $this->database = config('database.connections.pgsql');
        $this->database['url'] = null;
        config(['database.connections.push_receipt_fixture' => $this->database]);
        $this->fixture = DB::connection('push_receipt_fixture');
        $this->assertSame(0, $this->fixture->transactionLevel());
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'push-receipt-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $this->key = hash('sha256', random_bytes(32));
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
        if (isset($this->fixture, $this->key)) {
            $this->fixture->table('push_delivery_receipts')->where('delivery_key', $this->key)->delete();
            DB::purge('push_receipt_fixture');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    public function two_real_processes_contending_for_one_delivery_only_claim_it_once(): void
    {
        $first = $this->worker('first', true);
        $this->awaitFile('first.claimed', $first);
        $second = $this->worker('second', false);
        $this->awaitFile('second.started', $second);
        $pid = (int) file_get_contents($this->directory.'/second.started');
        $deadline = microtime(true) + 10;
        do {
            $activity = $this->fixture->selectOne('select wait_event_type from pg_stat_activity where pid = ?', [$pid]);
            if (($activity->wait_event_type ?? null) === 'Lock') {
                break;
            }
            $this->assertTrue($second->isRunning(), $second->getErrorOutput().$second->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->assertSame('Lock', $activity->wait_event_type ?? null, 'Both claims must overlap at the real unique key/row lock.');
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);

        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertTrue($one['claimed']);
        $this->assertFalse($two['claimed']);
        $this->assertSame(0, $one['transaction_level']);
        $this->assertSame(0, $two['transaction_level']);
        $row = $this->fixture->table('push_delivery_receipts')->where('delivery_key', $this->key)->sole();
        $this->assertSame(1, $row->attempts);
        $this->assertSame('accepted', $row->outcome);
        $this->assertNotNull($row->accepted_at);
    }

    private function worker(string $name, bool $hold): Process
    {
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/notifications/push_receipt_worker.php')], base_path());
        $process->setInput(json_encode([
            'config' => ['database.default' => 'pgsql', 'database.connections.pgsql' => $this->database, 'cache.default' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'null'],
            'directory' => $this->directory, 'name' => $name, 'hold' => $hold,
            'key' => $this->key, 'created_at' => CarbonImmutable::now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout(30);
        $process->start();
        $this->workers[] = $process;

        return $process;
    }

    private function awaitFile(string $name, Process $worker): void
    {
        $deadline = microtime(true) + 15;
        do {
            clearstatcache();
            if (is_file($this->directory.'/'.$name)) {
                return;
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('Worker barrier timed out: '.$name);
    }

    private function workerResult(Process $worker): array
    {
        $worker->wait();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());

        return json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
