<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Boda\BodaRider;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Queues\QueueTestCase;

final class DeviceRegistrationConcurrencyTest extends QueueTestCase
{
    private Connection $fixtureDatabase;

    private string $directory;

    private array $workerConfig;

    private array $workers = [];

    private array $userIds = [];

    private ?int $genderId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->directory = sys_get_temp_dir().'/device-claim-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $database = config('database.connections.pgsql');
        $database['url'] = null;
        config(['database.connections.device_fixture' => $database]);
        $this->fixtureDatabase = DB::connection('device_fixture');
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
            $this->fixtureDatabase->table('firebase_tokens')->whereIn('user_id', $this->userIds)->delete();
            $this->fixtureDatabase->table('boda_riders')->whereIn('user_id', $this->userIds)->delete();
            $this->fixtureDatabase->table('users')->whereIn('id', $this->userIds)->delete();
            if ($this->genderId !== null) {
                $this->fixtureDatabase->table('genders')->where('id', $this->genderId)->delete();
            }
            DB::purge('device_fixture');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('initialStates')]
    public function overlapping_claims_have_one_final_owner_and_never_keep_the_previous_role(string $initial): void
    {
        $firstUser = $this->user(true);
        $secondUser = $this->user();
        $token = 'race-'.bin2hex(random_bytes(8));
        if ($initial === 'canonical') {
            $this->device($firstUser, $token, ['registration_key' => hash('sha256', $token), 'role' => 'rider']);
        } elseif ($initial === 'legacy_duplicates') {
            $this->device($firstUser, $token);
            $this->device($secondUser, $token, ['brand' => 'other']);
        }
        $unrelated = $this->device($firstUser, $token.'-unrelated');

        $first = $this->startWorker($firstUser, $token, 'first', ['role' => 'rider', 'locale' => 'sw', 'device_id' => 'first-phone'], true);
        $this->awaitFile('first.locked', $first);
        $firstPid = (int) file_get_contents($this->directory.'/first.locked');
        $second = $this->startWorker($secondUser, $token, 'second', ['device_id' => 'second-phone']);
        $this->awaitFile('second.entered', $second);
        $secondPid = (int) file_get_contents($this->directory.'/second.entered');
        $this->assertNotSame($firstPid, $secondPid);
        $this->awaitDatabaseLock($secondPid, $second);
        // The second claim is executing against the first's uncommitted database lock.
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);
        $this->assertSame(0, $one['transaction_level_at_entry']);
        $this->assertSame(0, $two['transaction_level_at_entry']);
        $this->assertSame($one['id'], $two['id']);
        $this->assertSame($firstUser, $one['user_id']);
        $this->assertSame('rider', $one['role']);
        $this->assertSame($secondUser, $two['user_id']);
        $this->assertNull($two['role']);
        $rows = $this->fixtureDatabase->table('firebase_tokens')->where('firebase_token', $token)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($secondUser, (int) $rows[0]->user_id);
        $this->assertSame(hash('sha256', $token), $rows[0]->registration_key);
        $this->assertNull($rows[0]->role);
        $this->assertSame('second-phone', $rows[0]->device_id);
        $this->assertSame('en', $rows[0]->locale);
        $this->assertNotNull($this->fixtureDatabase->table('firebase_tokens')->find($unrelated));
    }

    public static function initialStates(): array
    {
        return ['absent token' => ['absent'], 'canonical token' => ['canonical'], 'duplicate legacy owners' => ['legacy_duplicates']];
    }

    #[Test]
    public function a_claim_retains_its_row_lock_while_former_owner_cleanup_waits_and_rechecks_ownership(): void
    {
        $oldOwner = $this->user(true);
        $newOwner = $this->user();
        $token = 'delete-race-'.bin2hex(random_bytes(8));
        $id = $this->device($oldOwner, $token, ['registration_key' => hash('sha256', $token), 'role' => 'rider']);
        $claim = $this->startWorker($newOwner, $token, 'claim', ['role' => 'passenger'], true, holdAt: 'upsert');
        $this->awaitFile('claim.locked', $claim);
        $delete = $this->startWorker($oldOwner, $token, 'delete', [], action: 'delete');
        $this->awaitFile('delete.entered', $delete);
        $deletePid = (int) file_get_contents($this->directory.'/delete.entered');
        $this->awaitDatabaseLock($deletePid, $delete);
        touch($this->directory.'/claim.release');
        $claimed = $this->workerResult($claim);
        $deleted = $this->workerResult($delete);
        $this->assertNotSame($claimed['pid'], $deleted['pid']);
        $this->assertSame(0, $claimed['transaction_level_at_entry']);
        $this->assertSame(0, $deleted['transaction_level_at_entry']);
        $this->assertSame(0, $deleted['removed']);
        $row = $this->fixtureDatabase->table('firebase_tokens')->find($id);
        $this->assertNotNull($row);
        $this->assertSame($newOwner, (int) $row->user_id);
        $this->assertSame('passenger', $row->role);
    }

    private function user(bool $rider = false): int
    {
        $nonce = bin2hex(random_bytes(8));
        $this->genderId ??= (int) $this->fixtureDatabase->table('genders')->insertGetId([
            'name' => 'Device '.$nonce, 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (int) $this->fixtureDatabase->table('users')->insertGetId([
            'firstname' => 'Device', 'lastname' => 'Race', 'email' => $nonce.'@example.test',
            'phone' => '2547'.random_int(10000000, 99999999), 'password' => 'unused-test-password',
            'dob' => '1990-01-01', 'gender_id' => $this->genderId, 'status' => true, 'type' => 'passenger',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userIds[] = $id;
        if ($rider) {
            BodaRider::on('device_fixture')->create([
                'user_id' => $id, 'brand' => 'testing', 'class' => 'boda', 'plate' => 'K'.$nonce,
                'licence_number' => 'DL'.$nonce, 'national_id' => (string) random_int(10000000, 99999999),
                'status' => 'pending',
            ]);
        }

        return $id;
    }

    private function device(int $user, string $token, array $attributes = []): int
    {
        return (int) $this->fixtureDatabase->table('firebase_tokens')->insertGetId(array_replace([
            'user_id' => $user, 'firebase_token' => $token, 'device_id' => null, 'brand' => 'testing',
            'role' => null, 'registration_key' => null, 'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    private function startWorker(int $user, string $token, string $name, array $attributes, bool $hold = false, string $action = 'register', string $holdAt = 'locked_read'): Process
    {
        $database = $this->workerConfig['database.connections.pgsql'];
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/notifications/device_registration_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'], 'DB_USERNAME' => (string) $database['username'], 'DB_PASSWORD' => (string) $database['password'],
        ], json_encode([
            'config' => $this->workerConfig, 'directory' => $this->directory, 'user_id' => $user,
            'token' => $token, 'worker' => $name, 'attributes' => $attributes, 'hold' => $hold,
            'action' => $action, 'hold_at' => $holdAt,
        ], JSON_THROW_ON_ERROR), 35);
        $this->workers[] = $worker;
        $worker->start();

        return $worker;
    }

    private function awaitFile(string $name, Process $worker): void
    {
        $deadline = microtime(true) + 12;
        while (! is_file($this->directory.'/'.$name) && microtime(true) < $deadline) {
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
            clearstatcache();
        }
        $this->assertFileExists($this->directory.'/'.$name, $worker->getErrorOutput().$worker->getOutput());
    }

    private function awaitDatabaseLock(int $pid, Process $worker): void
    {
        $deadline = microtime(true) + 8;
        do {
            $state = $this->fixtureDatabase->selectOne('select wait_event_type, query from pg_stat_activity where pid = ?', [$pid]);
            if ($state !== null && $state->wait_event_type === 'Lock' && str_contains($state->query, 'firebase_tokens')) {
                return;
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('The second PostgreSQL connection never waited on the claim lock.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());

        return json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
