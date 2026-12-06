<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Models\Boda\BodaApplication;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ApplicationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private array $workerConfig;

    private array $applicationIds = [];

    /** @var list<Process> */
    private array $workers = [];

    private ConnectionInterface $fixtureDatabase;

    protected function setUp(): void
    {
        if (! getenv('BODA_TEST_REDIS_HOST')) {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is required for shared-cache concurrency tests.');
        }
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'Concurrency tests require PostgreSQL.');
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'onboarding-race-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $database = config('database.connections.pgsql');
        $database['url'] = null;
        config(['database.connections.onboarding_fixture' => $database]);
        $this->fixtureDatabase = DB::connection('onboarding_fixture');
        // This connection commits fixtures; RefreshDatabase's transaction is not shared by workers.
        $this->assertSame(0, $this->fixtureDatabase->transactionLevel());
        $client = getenv('REDIS_CLIENT') ?: (extension_loaded('redis') ? 'phpredis' : 'predis');
        $this->workerConfig = [
            'app.env' => 'testing',
            'app.key' => config('app.key'),
            'database.default' => 'pgsql',
            'database.connections.pgsql' => $database,
            'database.redis.client' => $client,
            'database.redis.options.prefix' => 'p1a-client:',
            'database.redis.onboarding_test' => [
                'url' => null,
                'host' => getenv('BODA_TEST_REDIS_HOST'),
                'port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379),
                'database' => (int) (getenv('BODA_TEST_REDIS_DB') ?: 12),
                'username' => null,
                'password' => null,
                'timeout' => 2,
                'read_timeout' => 2,
                'read_write_timeout' => 2,
            ],
            'cache.default' => 'onboarding_concurrency',
            'cache.limiter' => 'onboarding_concurrency',
            'cache.stores.onboarding_concurrency' => [
                'driver' => 'redis',
                'connection' => 'onboarding_test',
                'lock_connection' => 'onboarding_test',
                'prefix' => basename($this->directory).':',
            ],
            'filesystems.disks.boda_kyc' => [
                'driver' => 'local',
                'root' => $this->directory.'/photos',
                'throw' => true,
            ],
            'boda.onboarding.decode_slot_dir' => $this->directory.'/decode',
            'boda.onboarding.uploads_per_application_hour' => 40,
        ];
        config($this->workerConfig);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstances();
        Cache::purge('onboarding_concurrency');
        $this->app->forgetInstance(CacheRateLimiter::class);
        RateLimiter::clearResolvedInstance(CacheRateLimiter::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
        if (isset($this->fixtureDatabase)) {
            foreach ($this->applicationIds as $id) {
                RateLimiter::clear('boda-upload:'.$id);
                Cache::store('onboarding_concurrency')->forget('boda-upload-inflight:'.$id);
                $this->fixtureDatabase->table('boda_applications')->where('id', $id)->delete();
            }
            DB::purge('onboarding_fixture');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    public function overlapping_uploads_on_independent_workers_charge_only_the_lock_holder(): void
    {
        $id = $this->application('draft');
        $first = $this->startWorker($id, 'upload', 'first', 'put');
        $this->awaitFile('first.entered', $first);
        $this->assertSame(1, (int) RateLimiter::attempts('boda-upload:'.$id));

        $second = $this->startWorker($id, 'upload', 'second');
        $refused = $this->workerResult($second);
        $this->assertSame(429, $refused['status']);
        $this->assertSame('upload_busy', $refused['body']['reason']);
        $this->assertSame('5', $refused['retry_after']);
        $this->assertSame(1, (int) RateLimiter::attempts('boda-upload:'.$id));
        $this->assertNull($this->item($id)->file_path);

        touch($this->directory.'/first.release');
        $accepted = $this->workerResult($first);
        $this->assertSame(200, $accepted['status']);
        $this->assertNotSame($accepted['pid'], $refused['pid']);
        $this->assertFileExists($this->directory.'/photos/'.$this->item($id)->file_path);
        $this->assertSame(1, (int) RateLimiter::attempts('boda-upload:'.$id));
        $third = $this->workerResult($this->startWorker($id, 'upload', 'third'));
        $this->assertSame(200, $third['status']);
        $this->assertSame(2, (int) RateLimiter::attempts('boda-upload:'.$id));
    }

    #[Test]
    public function concurrent_reopens_wait_on_the_real_row_lock_and_reset_only_once(): void
    {
        $id = $this->application('rejected');
        $first = $this->startWorker($id, 'reopen', 'first', 'purge');
        $this->awaitFile('first.entered', $first);
        $second = $this->startWorker($id, 'reopen', 'second');
        $this->awaitFile('second.started', $second);
        $pid = json_decode(file_get_contents($this->directory.'/second.started'), true, 512, JSON_THROW_ON_ERROR)['pid'];
        $deadline = microtime(true) + 15;
        do {
            $activity = $this->fixtureDatabase->selectOne('select wait_event_type from pg_stat_activity where pid = ?', [$pid]);
            if (($activity->wait_event_type ?? null) === 'Lock') {
                break;
            }
            $this->assertTrue($second->isRunning(), $second->getErrorOutput().$second->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->assertSame('Lock', $activity->wait_event_type ?? null, 'Second worker never waited on the first reopen transaction.');

        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);
        $this->assertSame(200, $one['status']);
        $this->assertSame(200, $two['status']);
        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(1, (int) $this->fixtureDatabase->table('boda_applications')->where('id', $id)->value('reapply_count'));
        $this->assertSame("purge\n", file_get_contents($this->directory.'/purges'));

        $upload = $this->workerResult($this->startWorker($id, 'upload', 'upload'));
        $this->assertSame(200, $upload['status']);
        $path = $this->item($id)->file_path;
        $repeat = $this->workerResult($this->startWorker($id, 'reopen', 'repeat'));
        $this->assertSame(200, $repeat['status']);
        $this->assertSame($path, $this->item($id)->file_path);
        $this->assertFileExists($this->directory.'/photos/'.$path);
        $this->assertSame("purge\n", file_get_contents($this->directory.'/purges'));
    }

    private function application(string $status): string
    {
        $id = (string) Str::uuid();
        $this->applicationIds[] = $id;
        $this->fixtureDatabase->table('boda_applications')->insert([
            'id' => $id, 'brand' => 'testing', 'phone' => '2547'.random_int(10000000, 99999999),
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (BodaApplication::ITEM_KEYS as $key) {
            $this->fixtureDatabase->table('boda_application_items')->insert([
                'application_id' => $id, 'key' => $key, 'state' => 'missing', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    private function item(string $id): object
    {
        return $this->fixtureDatabase->table('boda_application_items')->where('application_id', $id)->where('key', 'face')->first();
    }

    private function startWorker(string $id, string $action, string $name, ?string $hold = null): Process
    {
        $database = $this->workerConfig['database.connections.pgsql'];
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/boda/onboarding_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => $database['database'], 'DB_USERNAME' => $database['username'], 'DB_PASSWORD' => $database['password'],
        ], json_encode([
            'config' => $this->workerConfig, 'directory' => $this->directory, 'application' => $id,
            'action' => $action, 'worker' => $name, 'hold' => $hold,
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
        $this->assertFileExists($this->directory.'/'.$name, 'Worker did not reach its barrier.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['transaction_level_before'], 'The worker must not inherit a test transaction.');
        $client = $this->workerConfig['database.redis.client'];
        $this->assertSame($client === 'predis' ? 'Predis\\Client' : 'Redis', $result['redis_client']);

        return $result;
    }
}
