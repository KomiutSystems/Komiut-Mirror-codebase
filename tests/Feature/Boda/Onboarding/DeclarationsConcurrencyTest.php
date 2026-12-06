<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class DeclarationsConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private array $database;

    private ConnectionInterface $fixtureDatabase;

    private array $applicationIds = [];

    /** @var list<Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'Consent concurrency requires PostgreSQL.');
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'declarations-race-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $this->database = config('database.connections.pgsql');
        $this->database['url'] = null;
        config(['database.connections.declarations_fixture' => $this->database]);
        $this->fixtureDatabase = DB::connection('declarations_fixture');
        $this->assertSame(0, $this->fixtureDatabase->transactionLevel());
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
                $this->fixtureDatabase->table('boda_applications')->where('id', $id)->delete();
            }
            DB::purge('declarations_fixture');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('overlappingDeclarations')]
    public function independent_submit_processes_keep_first_consent_and_do_not_lose_complementary_values(array $firstValues, array $secondValues): void
    {
        $id = (string) Str::uuid();
        $this->applicationIds[] = $id;
        $this->fixtureDatabase->table('boda_applications')->insert([
            'id' => $id, 'brand' => 'testing', 'phone' => '2547'.random_int(10000000, 99999999),
            'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $first = $this->startWorker($id, 'first', $firstValues, 'v1', '2026-12-04T08:00:00+00:00', true);
        $this->awaitFile('first.entered', $first);
        $second = $this->startWorker($id, 'second', $secondValues, 'v2', '2026-12-04T08:01:00+00:00', false);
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
        $this->assertSame('Lock', $activity->wait_event_type ?? null, 'Second submit did not wait on the real application row lock.');

        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);
        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(422, $one['status']);
        $this->assertSame(422, $two['status']);
        $this->assertSame(count($firstValues) === 2 ? 'incomplete' : 'declarations_required', $one['body']['reason']);
        $this->assertSame('incomplete', $two['body']['reason']);

        $stored = $this->fixtureDatabase->table('boda_applications')->where('id', $id)->first();
        $this->assertSame(isset($firstValues['terms_accepted']) ? '2026-12-04 08:00:00' : '2026-12-04 08:01:00', $stored->terms_accepted_at);
        $this->assertSame(isset($firstValues['safety_gear']) ? '2026-12-04 08:00:00' : '2026-12-04 08:01:00', $stored->safety_gear_declared_at);
        $this->assertSame(isset($firstValues['terms_accepted']) ? 'v1' : 'v2', $stored->terms_version);
        $this->assertSame('draft', $stored->status);
        $this->assertNull($stored->submitted_at);
    }

    public static function overlappingDeclarations(): array
    {
        return [
            'same affirmative values with differing server policies' => [
                ['terms_accepted' => true, 'safety_gear' => true], ['terms_accepted' => true, 'safety_gear' => true],
            ],
            'terms then safety' => [['terms_accepted' => true], ['safety_gear' => true]],
            'safety then terms' => [['safety_gear' => true], ['terms_accepted' => true]],
        ];
    }

    private function startWorker(string $id, string $name, array $values, string $version, string $time, bool $hold): Process
    {
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/boda/declarations_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $this->database['host'], 'DB_PORT' => (string) $this->database['port'],
            'DB_DATABASE' => $this->database['database'], 'DB_USERNAME' => $this->database['username'], 'DB_PASSWORD' => $this->database['password'],
        ], json_encode([
            'config' => [
                'app.env' => 'testing', 'app.key' => config('app.key'), 'database.default' => 'pgsql',
                'database.connections.pgsql' => $this->database, 'cache.default' => 'array',
                'boda.onboarding.declarations.brands' => ['testing' => [
                    'required' => true, 'version' => $version, 'url' => 'https://terms.example.test/'.$version,
                ]],
            ],
            'directory' => $this->directory, 'application' => $id,
            'worker' => $name, 'values' => $values, 'time' => $time, 'hold' => $hold,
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
        $this->assertFileExists($this->directory.'/'.$name, 'Consent worker did not reach its barrier.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['transaction_level_before'], 'Workers must not inherit a test transaction.');

        return $result;
    }
}
