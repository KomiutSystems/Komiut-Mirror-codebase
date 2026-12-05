<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRiderMoved;
use App\Events\Boda\BodaRideUpdated;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\User;
use App\Services\Boda\CommissionPolicy;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\RiderLedger;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P3B money races in independent processes and connections, on committed rows;
 * intentionally no RefreshDatabase. Two completions for one rider cannot overlap:
 * boda_rides_one_open_per_rider allows one open ride per rider.
 */
final class CommissionRaceTest extends TestCase
{
    private Connection $database;

    private Connection $observer;

    private string $directory;

    private array $workers = [];

    private array $userIds = [];

    private ?int $genderId = null;

    private ?int $riderId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        if (! Schema::hasTable('boda_rider_allocations')) {
            Artisan::call('migrate', ['--force' => true]);
        }
        $this->database = DB::connection();
        $this->assertSame(0, $this->database->transactionLevel(), 'Fixtures must be committed, never wrapped by RefreshDatabase.');
        Http::preventStrayRequests();
        Bus::fake();
        Event::fake([BodaRideOffered::class, BodaRideUpdated::class, BodaRiderMoved::class]);
        Context::add('brand', 'testing');

        $config = config('database.connections.pgsql');
        $config['url'] = null;
        config(['database.connections.boda_race_observer' => $config]);
        $this->observer = DB::connection('boda_race_observer');

        $identity = strtoupper(bin2hex(random_bytes(6)));
        $this->directory = sys_get_temp_dir().'/boda-race-'.$identity;
        mkdir($this->directory, 0700, true);
        $this->genderId = (int) $this->database->table('genders')->insertGetId([
            'name' => 'Boda race '.$identity, 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $riderUser = $this->user($identity.'r');
        $this->riderId = (int) BodaRider::create([
            'user_id' => $riderUser, 'brand' => 'testing', 'class' => 'boda',
            'plate' => BodaRider::normalisePlate('KR'.substr($identity, 0, 3).'A'), 'status' => 'approved', 'approved_at' => now(),
            'licence_number' => 'DLR'.$identity, 'national_id' => (string) random_int(30000000, 39999999),
            'licence_verified_at' => now(), 'licence_expires_on' => now()->addYear()->toDateString(),
            'insurer' => 'Jubilee', 'insurance_number' => 'INSR'.$identity,
            'insurance_verified_at' => now(), 'insurance_expires_on' => now()->addYear()->toDateString(),
        ])->id;
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if ($this->riderId !== null) {
                $this->database->table('boda_rider_allocations')->where('rider_id', $this->riderId)->delete();
                $this->database->table('boda_rider_days')->where('rider_id', $this->riderId)->delete();
                $this->database->table('boda_rider_ledger')->where('rider_id', $this->riderId)->delete();
                $this->database->table('boda_rides')->where('rider_id', $this->riderId)->delete();
                $this->database->table('boda_rider_presence')->where('rider_id', $this->riderId)->delete();
                $this->database->table('boda_riders')->where('id', $this->riderId)->delete();
            }
            if ($this->userIds !== []) {
                $this->database->table('notifications')->where('notifiable_type', User::class)->whereIn('notifiable_id', $this->userIds)->delete();
                $this->database->table('users')->whereIn('id', $this->userIds)->delete();
            }
            if ($this->genderId !== null) {
                $this->database->table('genders')->where('id', $this->genderId)->delete();
            }
            DB::purge('boda_race_observer');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    public function a_hand_in_racing_a_completion_settles_every_cent_once(): void
    {
        $this->completedYesterday(200);   // owes 30.00 for yesterday
        $ride = $this->inProgress(400);   // will owe 60.00 today

        $handIn = $this->worker('handin', 'adjust', ['rider_id' => $this->riderId, 'amount' => 100], hold: true);
        $this->awaitFile('handin.held', $handIn);
        $complete = $this->worker('complete', 'complete_system', ['ride_id' => $ride->id]);
        $started = $this->awaitFile('complete.started', $complete);
        $this->awaitLockWait($complete, (int) $started['pid']);
        $this->assertTrue($handIn->isRunning());
        touch($this->directory.'/handin.release');
        $this->workerResult($handIn);
        $this->assertTrue($this->workerResult($complete)['ok']);

        $ledger = app(RiderLedger::class);
        $this->assertSame(['total' => 0.0, 'oldest_date' => null], $ledger->owed($this->riderId));
        $this->assertSame(1000, $ledger->unappliedCents($this->riderId));
        $this->assertSame(9000, (int) $this->database->table('boda_rider_allocations')->where('rider_id', $this->riderId)->sum('amount_cents'));
        $this->assertBooksBalance();
    }

    #[Test]
    public function rider_and_staff_completing_one_ride_charge_it_once(): void
    {
        $ride = $this->inProgress(600);

        $staff = $this->worker('staff', 'complete_system', ['ride_id' => $ride->id], hold: true);
        $this->awaitFile('staff.held', $staff);
        $rider = $this->worker('rider', 'complete_rider', ['ride_id' => $ride->id, 'rider_id' => $this->riderId]);
        $started = $this->awaitFile('rider.started', $rider);
        $this->awaitLockWait($rider, (int) $started['pid']);
        touch($this->directory.'/staff.release');
        $this->assertTrue($this->workerResult($staff)['ok']);
        $second = $this->workerResult($rider);

        $this->assertTrue($second['ok'], 'The rider sees the completed ride as a retry.');
        $this->assertSame('completed', $second['ride_status']);
        $this->assertSame(1, BodaRiderLedgerEntry::where('ride_id', $ride->id)->count());
        $day = $this->database->table('boda_rider_days')->where('rider_id', $this->riderId)->sole();
        $this->assertSame(1, (int) $day->rides);
        $this->assertSame(9000, (int) $day->commission_cents);
        $this->assertBooksBalance();
    }

    private function user(string $tag): int
    {
        $id = (int) $this->database->table('users')->insertGetId([
            'firstname' => 'Boda', 'lastname' => 'Race', 'email' => strtolower($tag).'@example.test',
            'phone' => '2547'.random_int(10000000, 99999999), 'password' => 'unused-offline-password',
            'dob' => '1990-01-01', 'gender_id' => $this->genderId, 'status' => true, 'type' => 'passenger',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userIds[] = $id;

        return $id;
    }

    private function inProgress(float $fare): BodaRide
    {
        return BodaRide::create([
            'brand' => 'testing', 'class' => 'boda', 'passenger_id' => $this->user('p'.bin2hex(random_bytes(4))),
            'rider_id' => $this->riderId, 'status' => 'in_progress',
            'pickup_latitude' => -1.2864, 'pickup_longitude' => 36.825, 'dropoff_latitude' => -1.2676, 'dropoff_longitude' => 36.8108,
            'distance_km' => 3.4, 'duration_minutes' => 10, 'fare' => $fare, 'commission_percent' => 15, 'payment_method' => 'cash',
            'requested_at' => now(), 'accepted_at' => now(), 'arrived_at' => now(), 'started_at' => now(),
        ]);
    }

    private function completedYesterday(float $fare): void
    {
        $ride = $this->inProgress($fare);
        $this->travelTo(now()->subDay());
        try {
            $this->assertTrue(app(Dispatcher::class)->completeBySystem($ride)->ok);
        } finally {
            $this->travelBack();
        }
    }

    private function worker(string $name, string $action, array $args, bool $hold = false): Process
    {
        $db = config('database.connections.pgsql');
        $db['url'] = null;
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/boda/money_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $db['host'], 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => (string) $db['database'], 'DB_USERNAME' => (string) $db['username'],
            'DB_PASSWORD' => (string) $db['password'],
        ], json_encode($args + [
            'config' => [
                'app.env' => 'testing', 'app.key' => config('app.key'), 'app.timezone' => 'UTC',
                'database.default' => 'pgsql', 'database.connections.pgsql' => $db,
                'cache.default' => 'array', 'queue.default' => 'sync', 'brands' => config('brands'),
                'boda.presence_driver' => 'database',
            ],
            'directory' => $this->directory, 'name' => $name, 'action' => $action, 'hold' => $hold,
        ], JSON_THROW_ON_ERROR), 40);
        $this->workers[] = $worker;
        $worker->start();

        return $worker;
    }

    private function awaitFile(string $name, Process $worker): array
    {
        $deadline = microtime(true) + 15;
        do {
            clearstatcache();
            if (is_file($this->directory.'/'.$name)) {
                return json_decode(file_get_contents($this->directory.'/'.$name), true, 512, JSON_THROW_ON_ERROR);
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('Worker never reached '.$name.'.');
    }

    /** The second worker must be blocked on an advisory lock held by the paused first. */
    private function awaitLockWait(Process $worker, int $pid): void
    {
        $deadline = microtime(true) + 10;
        do {
            $state = $this->observer->selectOne('select wait_event_type, wait_event from pg_stat_activity where pid = ?', [$pid]);
            if ($state?->wait_event_type === 'Lock' && $state->wait_event === 'advisory') {
                return;
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('The second worker never waited on the advisory lock.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['transaction_level_at_exit']);

        return $result;
    }

    private function assertBooksBalance(): void
    {
        $ledger = app(RiderLedger::class);
        $days = $this->database->table('boda_rider_days')->where('rider_id', $this->riderId)
            ->selectRaw('coalesce(sum(commission_cents),0) c, coalesce(sum(paid_cents),0) p')->first();
        $this->assertSame(
            -CommissionPolicy::cents($ledger->balance($this->riderId)),
            (int) $days->c - (int) $days->p - $ledger->unappliedCents($this->riderId),
        );
        $this->artisan('boda:reconcile-days')->assertExitCode(0);
    }
}
