<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaRider;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class RiderIntroConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private array $workerConfig;

    private ConnectionInterface $fixtureDatabase;

    private array $userIds = [];

    private ?int $genderId = null;

    /** @var list<Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'Concurrency tests require PostgreSQL.');
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'intro-race-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $database = config('database.connections.pgsql');
        $database['url'] = null;
        config(['database.connections.intro_fixture' => $database]);
        $this->fixtureDatabase = DB::connection('intro_fixture');
        // Commit fixtures independently: children cannot see RefreshDatabase's wrapping transaction.
        $this->assertSame(0, $this->fixtureDatabase->transactionLevel());
        $this->workerConfig = [
            'app.env' => 'testing', 'app.key' => config('app.key'), 'app.timezone' => 'UTC',
            'database.default' => 'pgsql', 'database.connections.pgsql' => $database,
            'cache.default' => 'array', 'brands' => config('brands'),
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
        if (isset($this->fixtureDatabase)) {
            $this->fixtureDatabase->table('boda_riders')->whereIn('user_id', $this->userIds)->delete();
            $this->fixtureDatabase->table('users')->whereIn('id', $this->userIds)->delete();
            if ($this->genderId !== null) {
                $this->fixtureDatabase->table('genders')->where('id', $this->genderId)->delete();
            }
            DB::purge('intro_fixture');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    public function overlapping_first_acknowledgements_preserve_the_first_completed_write(): void
    {
        $rider = $this->rider();
        $first = $this->startWorker($rider, 'ack', 'first', '2026-12-04T10:00:00Z', true);
        $second = $this->startWorker($rider, 'ack', 'second', '2026-12-04T10:01:00Z', true);
        $this->awaitFile('first.entered', $first);
        $this->awaitFile('second.entered', $second);
        $this->assertNull($this->row($rider)->intro_seen_at);
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $writtenAt = $this->row($rider)->updated_at;
        touch($this->directory.'/second.release');
        $two = $this->workerResult($second);

        $this->assertSame(200, $one['status']);
        $this->assertSame(200, $two['status']);
        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(['intro_seen_at' => '2026-12-04T10:00:00+00:00'], $one['body']);
        $this->assertSame($one['body'], $two['body']);
        $this->assertSame('2026-12-04 10:00:00', $this->row($rider)->intro_seen_at);
        $this->assertSame($writtenAt, $this->row($rider)->updated_at);
    }

    #[Test]
    public function acknowledgement_after_a_backfill_batch_read_is_not_overwritten_by_its_late_write(): void
    {
        $rider = $this->rider();
        $backfill = $this->startWorker($rider, 'backfill', 'backfill', '2026-12-04T10:00:00Z', true);
        $this->awaitFile('backfill.entered', $backfill);
        // The command has selected the null candidate and is paused immediately before UPDATE.
        $this->assertNull($this->row($rider)->intro_seen_at);
        $ack = $this->workerResult($this->startWorker($rider, 'ack', 'ack', '2026-12-04T10:02:00Z'));
        $writtenAt = $this->row($rider)->updated_at;
        touch($this->directory.'/backfill.release');
        $result = $this->workerResult($backfill);

        $this->assertSame(200, $ack['status']);
        $this->assertSame(0, $result['status']);
        $this->assertNotSame($ack['pid'], $result['pid']);
        $this->assertStringContainsString('eligible: 1; written: 0', $result['output']);
        $this->assertSame('2026-12-04 10:02:00', $this->row($rider)->intro_seen_at);
        $this->assertSame($writtenAt, $this->row($rider)->updated_at);
        $this->assertSame('2026-12-01 00:00:00', $this->row($rider)->approved_at);
    }

    private function rider(): BodaRider
    {
        $nonce = bin2hex(random_bytes(7));
        $this->genderId ??= (int) $this->fixtureDatabase->table('genders')->insertGetId([
            'name' => 'Intro '.$nonce, 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = (int) $this->fixtureDatabase->table('users')->insertGetId([
            'firstname' => 'Intro', 'lastname' => 'Race', 'email' => $nonce.'@example.test',
            'phone' => '2547'.random_int(10000000, 99999999), 'password' => 'unused-test-password',
            'dob' => '1990-01-01', 'gender_id' => $this->genderId, 'status' => true, 'type' => 'passenger',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userIds[] = $userId;

        return BodaRider::on('intro_fixture')->create([
            'user_id' => $userId, 'brand' => 'testing', 'class' => 'boda', 'plate' => 'K'.$nonce,
            'licence_number' => 'DL'.$nonce, 'national_id' => (string) random_int(10000000, 99999999),
            'status' => 'approved', 'approved_at' => '2026-12-01 00:00:00',
        ]);
    }

    private function row(BodaRider $rider): object
    {
        return $this->fixtureDatabase->table('boda_riders')->where('id', $rider->id)->first();
    }

    private function startWorker(BodaRider $rider, string $action, string $name, string $clock, bool $hold = false): Process
    {
        $database = $this->workerConfig['database.connections.pgsql'];
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/boda/intro_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => $database['database'], 'DB_USERNAME' => $database['username'], 'DB_PASSWORD' => $database['password'],
        ], json_encode([
            'config' => $this->workerConfig, 'directory' => $this->directory, 'user_id' => $rider->user_id,
            'action' => $action, 'worker' => $name, 'hold' => $hold, 'clock' => $clock,
        ], JSON_THROW_ON_ERROR), 45);
        $this->workers[] = $worker;
        $worker->start();

        return $worker;
    }

    private function awaitFile(string $name, Process $worker): void
    {
        $deadline = microtime(true) + 20;
        while (! is_file($this->directory.'/'.$name) && microtime(true) < $deadline) {
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
            clearstatcache();
        }
        $this->assertFileExists($this->directory.'/'.$name, 'Worker did not reach its database barrier.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['transaction_level_before'], 'Workers must not inherit test transactions.');

        return $result;
    }
}
