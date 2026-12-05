<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Queues\QueueTestCase;

final class OfferTransitionConcurrencyTest extends QueueTestCase
{
    private Connection $fixtureDatabase;

    private Connection $observerDatabase;

    private string $directory;

    private string $brand;

    private array $workerConfig;

    private array $workers = [];

    private array $userIds = [];

    private array $rideIds = [];

    private array $riderIds = [];

    private ?int $genderId = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->assertSame('pgsql', config('database.default'));
        $this->brand = 'offer-race-'.bin2hex(random_bytes(6));
        $this->directory = sys_get_temp_dir().'/'.$this->brand;
        mkdir($this->directory, 0700, true);
        $database = config('database.connections.pgsql');
        $database['url'] = null;
        config(['database.connections.offer_fixture' => $database, 'database.connections.offer_observer' => $database]);
        $this->fixtureDatabase = DB::connection('offer_fixture');
        $this->observerDatabase = DB::connection('offer_observer');
        $this->assertSame(0, $this->fixtureDatabase->transactionLevel());
        $this->assertSame(0, $this->observerDatabase->transactionLevel());
        $this->assertNotSame(
            $this->fixtureDatabase->selectOne('select pg_backend_pid() as pid')->pid,
            $this->observerDatabase->selectOne('select pg_backend_pid() as pid')->pid,
        );
        $this->workerConfig = [
            'app.env' => 'testing', 'app.key' => config('app.key'), 'app.timezone' => 'UTC',
            'database.default' => 'pgsql', 'database.connections.pgsql' => $database,
            'cache.default' => 'array', 'brands' => config('brands'),
            'boda.presence_driver' => 'database', 'boda.tariff.offer_seconds' => 60,
            'routing.driver' => 'estimate', 'tracing.enabled' => false,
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
            while ($this->fixtureDatabase->transactionLevel() > 0) {
                $this->fixtureDatabase->rollBack();
            }
            $this->fixtureDatabase->table('boda_offer_withdrawals')->whereIn('ride_id', $this->rideIds)->delete();
            $this->fixtureDatabase->table('boda_ride_offers')->whereIn('ride_id', $this->rideIds)->delete();
            $this->fixtureDatabase->table('boda_rides')->whereIn('id', $this->rideIds)->delete();
            $this->fixtureDatabase->table('boda_rider_presence')->whereIn('rider_id', $this->riderIds)->delete();
            $this->fixtureDatabase->table('boda_riders')->whereIn('id', $this->riderIds)->delete();
            $this->fixtureDatabase->table('users')->whereIn('id', $this->userIds)->delete();
            if ($this->genderId !== null) {
                $this->fixtureDatabase->table('genders')->where('id', $this->genderId)->delete();
            }
            DB::purge('offer_fixture');
            DB::purge('offer_observer');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    public function a_candidate_selected_before_another_acceptance_is_rechecked_before_insert(): void
    {
        $rider = $this->rider();
        $waitingRide = $this->ride();
        $selection = $this->startWorker('selection', 'offer', $rider, $waitingRide, holdAt: 'candidate');
        $this->awaitFile('selection.held', $selection);
        // The first query has actually selected the candidate, with no offer yet.
        $this->assertSame(0, $this->fixtureDatabase->table('boda_ride_offers')->where('ride_id', $waitingRide)->count());
        $acceptedRide = $this->ride();
        $acceptedOffer = $this->offer($acceptedRide, $rider);
        $acceptance = $this->startWorker('acceptance', 'accept', $rider, $acceptedRide, $acceptedOffer);
        $accepted = $this->workerResult($acceptance);
        $this->assertSame(200, $accepted['status']);
        touch($this->directory.'/selection.release');
        $selected = $this->workerResult($selection);
        $this->assertNotSame($accepted['pid'], $selected['pid']);
        $this->assertNull($selected['offer_id']);
        $this->assertSame('accepted', $this->fixtureDatabase->table('boda_rides')->where('id', $acceptedRide)->value('status'));
        $this->assertSame(0, $this->fixtureDatabase->table('boda_ride_offers')->where('ride_id', $waitingRide)->count());
    }

    #[Test]
    #[DataProvider('deactivations')]
    public function acceptance_waiting_on_deactivation_rechecks_the_committed_state(string $change, string $reason, int $status): void
    {
        $rider = $this->rider();
        $ride = $this->ride();
        $offer = $this->offer($ride, $rider);
        $this->fixtureDatabase->beginTransaction();
        if ($change === 'offline') {
            $this->fixtureDatabase->table('boda_rider_presence')->where('rider_id', $rider)->update(['online' => false]);
        } else {
            $this->fixtureDatabase->table('boda_riders')->where('id', $rider)->update(['insurance_verified_at' => null]);
        }
        $accept = $this->startWorker('accept', 'accept', $rider, $ride, $offer);
        $this->awaitFile('accept.entered', $accept);
        $this->awaitDatabaseLock((int) file_get_contents($this->directory.'/accept.entered'), $accept, $change === 'offline' ? 'boda_rider_presence' : 'boda_riders');
        $this->fixtureDatabase->commit();
        $result = $this->workerResult($accept);
        $this->assertSame($status, $result['status']);
        $this->assertSame($change === 'offline' ? 'offer_gone' : 'not_ready_to_ride', $result['reason']);
        $cleanup = $this->workerResult($this->startWorker('cleanup', 'withdraw', $rider, $ride, $offer, reason: $reason));
        $this->assertNotSame($result['pid'], $cleanup['pid']);
        $this->assertSame('withdrawn', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
        $this->assertSame($reason, $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->sole()->reason);
        $this->assertSame('requested', $this->fixtureDatabase->table('boda_rides')->where('id', $ride)->value('status'));
    }

    public static function deactivations(): array
    {
        return [['offline', 'rider_offline', 409], ['readiness', 'rider_unavailable', 403]];
    }

    #[Test]
    #[DataProvider('deactivations')]
    public function a_selected_candidate_cannot_be_offered_after_deactivation_cleanup_finished(string $change, string $reason, int $status): void
    {
        $rider = $this->rider();
        $ride = $this->ride();
        $selection = $this->startWorker('selection', 'offer', $rider, $ride, holdAt: 'candidate');
        $this->awaitFile('selection.held', $selection);
        $this->assertSame(0, $this->fixtureDatabase->table('boda_ride_offers')->where('ride_id', $ride)->count());
        if ($change === 'readiness') {
            $this->fixtureDatabase->table('boda_riders')->where('id', $rider)->update(['insurance_verified_at' => null]);
        }
        $deactivation = $this->workerResult($this->startWorker('deactivate', $change === 'offline' ? 'offline' : 'withdraw', $rider, $ride, reason: $reason));
        // Cleanup found no offer. The stale candidate must still be rejected on insert.
        $this->assertSame(0, $this->fixtureDatabase->table('boda_ride_offers')->where('ride_id', $ride)->count());
        touch($this->directory.'/selection.release');
        $selected = $this->workerResult($selection);
        $this->assertNotSame($selected['pid'], $deactivation['pid']);
        $this->assertNull($selected['offer_id']);
        $this->assertSame(0, $this->fixtureDatabase->table('boda_ride_offers')->where('ride_id', $ride)->count());
        $this->assertSame(0, $this->fixtureDatabase->table('boda_offer_withdrawals')->where('ride_id', $ride)->count());
    }

    #[Test]
    #[DataProvider('acceptCancelOrders')]
    public function acceptance_and_passenger_cancellation_serialize_on_the_same_ride(string $firstAction): void
    {
        $rider = $this->rider();
        $ride = $this->ride();
        $offer = $this->offer($ride, $rider);
        $first = $this->startWorker('first', $firstAction, $rider, $ride, $offer, $firstAction === 'accept' ? 'presence' : 'withdrawal');
        $this->awaitFile('first.held', $first);
        $second = $this->startWorker('second', $firstAction === 'accept' ? 'cancel_passenger' : 'accept', $rider, $ride, $offer);
        $this->awaitFile('second.entered', $second);
        $this->awaitDatabaseLock((int) file_get_contents($this->directory.'/second.entered'), $second, 'pg_advisory_xact_lock');
        $this->assertSame('pending', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);
        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(200, $one['status']);
        $this->assertSame('cancelled', $this->fixtureDatabase->table('boda_rides')->where('id', $ride)->value('status'));
        if ($firstAction === 'accept') {
            // Cancellation is allowed after acceptance; the accepted offer stays an audit fact.
            $this->assertSame(200, $two['status']);
            $this->assertSame('accepted', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
            $this->assertSame(0, $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->count());
        } else {
            $this->assertSame(409, $two['status']);
            $this->assertSame('offer_gone', $two['reason']);
            $this->assertSame('withdrawn', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
            $this->assertSame('ride_cancelled', $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->sole()->reason);
        }
    }

    public static function acceptCancelOrders(): array
    {
        return [['accept'], ['cancel_passenger']];
    }

    #[Test]
    public function passenger_reactivation_while_recovery_waits_does_not_cancel_the_requested_ride(): void
    {
        $rider = $this->rider();
        $ride = $this->ride();
        $offer = $this->offer($ride, $rider);
        $passenger = $this->fixtureDatabase->table('boda_rides')->where('id', $ride)->value('passenger_id');
        $this->fixtureDatabase->table('users')->where('id', $passenger)->update(['status' => false]);
        $this->fixtureDatabase->beginTransaction();
        $this->fixtureDatabase->statement('SELECT pg_advisory_xact_lock(?)', [(int) crc32("boda-ride:{$ride}")]);
        $sweep = $this->startWorker('sweep', 'sweep', $rider, $ride, $offer);
        $this->awaitFile('sweep.entered', $sweep);
        $this->awaitDatabaseLock((int) file_get_contents($this->directory.'/sweep.entered'), $sweep, 'pg_advisory_xact_lock');
        $this->fixtureDatabase->table('users')->where('id', $passenger)->update(['status' => true]);
        $this->fixtureDatabase->commit();
        $this->workerResult($sweep);
        $this->assertSame('requested', $this->fixtureDatabase->table('boda_rides')->where('id', $ride)->value('status'));
        $this->assertSame('pending', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
        $this->assertSame(0, $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->count());
    }

    #[Test]
    public function an_acceptance_that_wins_the_presence_lock_is_not_later_relabelled_withdrawn(): void
    {
        $rider = $this->rider();
        $ride = $this->ride();
        $offer = $this->offer($ride, $rider);
        $accept = $this->startWorker('accept', 'accept', $rider, $ride, $offer, 'presence');
        $this->awaitFile('accept.held', $accept);
        $offline = $this->startWorker('offline', 'offline', $rider, $ride, $offer);
        $this->awaitFile('offline.entered', $offline);
        $this->awaitDatabaseLock((int) file_get_contents($this->directory.'/offline.entered'), $offline, 'boda_rider_presence');
        touch($this->directory.'/accept.release');
        $accepted = $this->workerResult($accept);
        $offlined = $this->workerResult($offline);
        $this->assertNotSame($accepted['pid'], $offlined['pid']);
        $this->assertSame(200, $accepted['status']);
        $this->assertSame('accepted', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
        $this->assertFalse($this->fixtureDatabase->table('boda_rider_presence')->where('rider_id', $rider)->value('online'));
        $this->assertSame(0, $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->count());
    }

    #[Test]
    public function expiry_is_evaluated_after_a_blocking_rider_lock_has_been_released(): void
    {
        $rider = $this->rider();
        $ride = $this->ride();
        $offer = $this->offer($ride, $rider);
        $accept = $this->startWorker('accept', 'accept', $rider, $ride, $offer, 'before_action');
        $this->awaitFile('accept.ready', $accept);
        // Commit the original deadline before acceptance starts; never change it afterwards.
        $expiresAt = now()->addSeconds(3)->startOfSecond();
        $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->update(['expires_at' => $expiresAt]);
        $this->fixtureDatabase->beginTransaction();
        $this->fixtureDatabase->table('boda_riders')->where('id', $rider)->lockForUpdate()->first();
        touch($this->directory.'/accept.release');
        $this->awaitFile('accept.entered', $accept);
        $this->awaitDatabaseLock((int) file_get_contents($this->directory.'/accept.entered'), $accept, 'boda_riders');
        $this->assertLessThan($expiresAt->getTimestamp(), microtime(true), 'Acceptance must begin waiting while the offer is still live.');
        while (microtime(true) <= $expiresAt->getTimestamp() + 0.15) {
            $this->assertTrue($accept->isRunning(), $accept->getErrorOutput());
            usleep(10000);
        }
        $this->fixtureDatabase->commit();
        $result = $this->workerResult($accept);
        $this->assertSame(409, $result['status']);
        $this->assertSame('offer_gone', $result['reason']);
        $this->assertSame('requested', $this->fixtureDatabase->table('boda_rides')->where('id', $ride)->value('status'));
        $this->assertSame('pending', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
        $this->assertSame($expiresAt->format('Y-m-d H:i:s'), $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('expires_at'));
        $this->assertSame(0, $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->count());
    }

    #[Test]
    public function overlapping_forced_cancellations_commit_one_reason_and_one_outbox_row(): void
    {
        $rider = $this->rider();
        $ride = $this->ride();
        $offer = $this->offer($ride, $rider);
        $first = $this->startWorker('passenger', 'cancel_passenger', $rider, $ride, $offer, 'withdrawal');
        $this->awaitFile('passenger.held', $first);
        $this->assertSame('pending', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
        $this->assertSame(0, $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->count());
        $second = $this->startWorker('system', 'cancel_system', $rider, $ride, $offer);
        $this->awaitFile('system.entered', $second);
        $this->awaitDatabaseLock((int) file_get_contents($this->directory.'/system.entered'), $second, 'pg_advisory_xact_lock');
        touch($this->directory.'/passenger.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);
        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(200, $one['status']);
        $this->assertSame(409, $two['status']);
        $this->assertSame('withdrawn', $this->fixtureDatabase->table('boda_ride_offers')->where('id', $offer)->value('status'));
        $this->assertSame('ride_cancelled', $this->fixtureDatabase->table('boda_offer_withdrawals')->where('offer_id', $offer)->sole()->reason);
    }

    private function user(): int
    {
        $nonce = bin2hex(random_bytes(8));
        $this->genderId ??= (int) $this->fixtureDatabase->table('genders')->insertGetId([
            'name' => 'Offer '.$nonce, 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (int) $this->fixtureDatabase->table('users')->insertGetId([
            'firstname' => 'Offer', 'lastname' => 'Race', 'email' => $nonce.'@example.test',
            'phone' => '2547'.random_int(10000000, 99999999), 'password' => 'unused-test-password',
            'dob' => '1990-01-01', 'gender_id' => $this->genderId, 'status' => true, 'type' => 'passenger',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userIds[] = $id;

        return $id;
    }

    private function rider(): int
    {
        $nonce = bin2hex(random_bytes(8));
        $rider = BodaRider::on('offer_fixture')->create([
            'user_id' => $this->user(), 'brand' => $this->brand, 'class' => 'boda',
            'plate' => 'K'.$nonce, 'licence_number' => 'DL'.$nonce, 'status' => 'approved',
            'approved_at' => now(), 'licence_verified_at' => now(), 'licence_expires_on' => now()->addYear()->toDateString(),
            'insurance_verified_at' => now(), 'insurance_expires_on' => now()->addYear()->toDateString(),
        ]);
        $id = (int) $rider->id;
        $this->riderIds[] = $id;
        $this->fixtureDatabase->table('boda_rider_presence')->insert([
            'rider_id' => $id, 'brand' => $this->brand, 'online' => true,
            'latitude' => -1.2864, 'longitude' => 36.8250, 'heading' => 0,
            'recorded_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function ride(): int
    {
        $ride = BodaRide::on('offer_fixture')->create([
            'brand' => $this->brand, 'class' => 'boda', 'passenger_id' => $this->user(),
            'status' => 'requested', 'pickup_latitude' => -1.2864, 'pickup_longitude' => 36.8250,
            'dropoff_latitude' => -1.2676, 'dropoff_longitude' => 36.8108,
            'distance_km' => 3.4, 'duration_minutes' => 10, 'fare' => 200,
            'payment_method' => 'cash', 'requested_at' => now(), 'dispatch_deadline' => now()->addMinutes(3),
        ]);
        $this->rideIds[] = (int) $ride->id;

        return (int) $ride->id;
    }

    private function offer(int $ride, int $rider): int
    {
        return (int) $this->fixtureDatabase->table('boda_ride_offers')->insertGetId([
            'brand' => $this->brand, 'ride_id' => $ride, 'rider_id' => $rider, 'status' => 'pending',
            'distance_km' => 0.3, 'offered_at' => now(), 'expires_at' => now()->addSeconds(60),
        ]);
    }

    private function startWorker(string $name, string $action, int $rider, int $ride, ?int $offer = null, string $holdAt = '', string $reason = ''): Process
    {
        $database = $this->workerConfig['database.connections.pgsql'];
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/boda/offer_transition_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'], 'DB_USERNAME' => (string) $database['username'], 'DB_PASSWORD' => (string) $database['password'],
        ], json_encode([
            'config' => $this->workerConfig, 'directory' => $this->directory, 'brand' => $this->brand,
            'worker' => $name, 'action' => $action, 'rider_id' => $rider, 'ride_id' => $ride,
            'offer_id' => $offer, 'hold_at' => $holdAt, 'reason' => $reason,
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

    private function awaitDatabaseLock(int $pid, Process $worker, string $queryPart): void
    {
        $deadline = microtime(true) + 8;
        do {
            $state = $this->observerDatabase->selectOne('select wait_event_type, query from pg_stat_activity where pid = ?', [$pid]);
            if ($state !== null && $state->wait_event_type === 'Lock' && str_contains($state->query, $queryPart)) {
                return;
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('The independent PostgreSQL worker never waited on '.$queryPart.'.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['transaction_level_at_entry']);

        return $result;
    }
}
