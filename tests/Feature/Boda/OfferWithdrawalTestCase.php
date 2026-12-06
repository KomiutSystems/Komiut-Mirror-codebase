<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaRideOffer;
use App\Services\Boda\OfferWithdrawalOutbox;
use App\Services\Boda\OfferWithdrawalPublisher;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Queues\QueueTestCase;

/** Committed, individually tracked fixtures so process() never inherits the test transaction. */
abstract class OfferWithdrawalTestCase extends QueueTestCase
{
    protected Connection $fixture;

    protected array $databaseConfig;

    protected array $rideIds = [];

    protected array $offerIds = [];

    protected array $userIds = [];

    protected ?int $genderId = null;

    protected int $recipientId;

    protected int $passengerId;

    protected int $riderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        Http::preventStrayRequests();
        Context::add('brand', 'testing');
        $this->travelTo(now()->startOfSecond());
        $this->databaseConfig = config('database.connections.pgsql');
        $this->databaseConfig['url'] = null;
        config(['database.connections.withdrawal_fixture' => $this->databaseConfig]);
        $this->fixture = DB::connection('withdrawal_fixture');
        // RefreshDatabase's special manager treats level one as a test wrapper;
        // this independent connection has no wrapper and must use real commits.
        $this->fixture->setTransactionManager(new DatabaseTransactionsManager);
        $this->assertSame(0, $this->fixture->transactionLevel());
        $this->recipientId = $this->committedUser();
        $this->passengerId = $this->committedUser();
        $nonce = bin2hex(random_bytes(8));
        $this->riderId = (int) $this->fixture->table('boda_riders')->insertGetId([
            'user_id' => $this->recipientId, 'brand' => 'testing', 'class' => 'boda',
            'plate' => 'K'.$nonce, 'licence_number' => 'DL'.$nonce, 'national_id' => (string) random_int(10000000, 99999999),
            'status' => 'approved', 'approved_at' => now(),
            'licence_verified_at' => now(), 'licence_expires_on' => now()->addYear()->toDateString(),
            'insurance_verified_at' => now(), 'insurance_expires_on' => now()->addYear()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            while ($this->fixture->transactionLevel() > 0) {
                $this->fixture->rollBack();
            }
            $this->fixture->table('boda_offer_withdrawals')->whereIn('offer_id', $this->offerIds)->delete();
            $this->fixture->table('boda_ride_offers')->whereIn('id', $this->offerIds)->delete();
            $this->fixture->table('boda_rides')->whereIn('id', $this->rideIds)->delete();
            $this->fixture->table('boda_riders')->whereIn('user_id', $this->userIds)->delete();
            $this->fixture->table('users')->whereIn('id', $this->userIds)->delete();
            if ($this->genderId !== null) {
                $this->fixture->table('genders')->where('id', $this->genderId)->delete();
            }
            DB::purge('withdrawal_fixture');
        }
        parent::tearDown();
    }

    protected function committed(callable $action): mixed
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('withdrawal_fixture');
        try {
            return $action();
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    protected function offer(string $status = 'withdrawn'): BodaRideOffer
    {
        $rideId = (int) $this->fixture->table('boda_rides')->insertGetId([
            'brand' => 'testing', 'class' => 'boda', 'passenger_id' => $this->passengerId,
            'rider_id' => null, 'status' => 'cancelled',
            'pickup_latitude' => -1.2864, 'pickup_longitude' => 36.825,
            'dropoff_latitude' => -1.2676, 'dropoff_longitude' => 36.8108,
            'distance_km' => 3.4, 'duration_minutes' => 10, 'fare' => 200,
            'payment_method' => 'cash', 'requested_at' => now()->subMinute(),
            'cancelled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->rideIds[] = $rideId;
        $offerId = (int) $this->fixture->table('boda_ride_offers')->insertGetId([
            'brand' => 'testing', 'ride_id' => $rideId, 'rider_id' => $this->riderId,
            'status' => $status, 'distance_km' => 0.6,
            'offered_at' => now()->subSeconds(10), 'expires_at' => now()->addSeconds(10),
            'responded_at' => $status === 'pending' ? null : now(),
        ]);
        $this->offerIds[] = $offerId;

        return BodaRideOffer::on('withdrawal_fixture')->findOrFail($offerId);
    }

    protected function recorded(?BodaRideOffer $offer = null, string $reason = 'ride_cancelled', ?CarbonImmutable $occurredAt = null): object
    {
        $offer ??= $this->offer();
        $this->committed(fn () => DB::transaction(fn () => app(OfferWithdrawalOutbox::class)->record($offer, $reason, $occurredAt)));

        return $this->row((int) $offer->id);
    }

    protected function row(int $offerId): object
    {
        return $this->fixture->table('boda_offer_withdrawals')->where('offer_id', $offerId)->sole();
    }

    protected function publisher(?Closure $action = null): RecordingOfferWithdrawalPublisher
    {
        $publisher = new RecordingOfferWithdrawalPublisher($action);
        $this->app->instance(OfferWithdrawalPublisher::class, $publisher);

        return $publisher;
    }

    private function committedUser(): int
    {
        $nonce = bin2hex(random_bytes(8));
        $this->genderId ??= (int) $this->fixture->table('genders')->insertGetId([
            'name' => 'Withdrawal '.$nonce, 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (int) $this->fixture->table('users')->insertGetId([
            'firstname' => 'Withdrawal', 'lastname' => 'Fixture', 'email' => $nonce.'@example.test',
            'phone' => '2547'.random_int(10000000, 99999999), 'password' => 'unused-test-password',
            'dob' => '1990-01-01', 'gender_id' => $this->genderId, 'status' => true, 'type' => 'passenger',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userIds[] = $id;

        return $id;
    }
}

class RecordingOfferWithdrawalPublisher extends OfferWithdrawalPublisher
{
    public array $calls = [];

    public function __construct(private readonly ?Closure $action = null) {}

    public function broadcast(int $recipientUserId, string $brand, int $rideId, int $riderId, int $offerId, string $reason, CarbonImmutable $occurredAt): void
    {
        $this->record('broadcast', func_get_args());
    }

    public function push(int $recipientUserId, string $brand, int $rideId, int $riderId, int $offerId, string $reason, CarbonImmutable $occurredAt): void
    {
        $this->record('push', func_get_args());
    }

    private function record(string $channel, array $arguments): void
    {
        $this->calls[] = ['channel' => $channel, 'arguments' => $arguments, 'transaction_level' => DB::transactionLevel()];
        ($this->action)?->__invoke($channel, $arguments);
    }
}
