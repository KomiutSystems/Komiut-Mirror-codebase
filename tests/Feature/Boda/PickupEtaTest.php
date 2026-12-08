<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Jobs\RefreshBodaPickupEta;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Services\Boda\PickupEta;
use App\Support\RedisRaw;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;
use Tests\Support\FakesOsrm;

/**
 * rider.minutes_to_pickup: gated in Redis, filled by a queued router call, read with one GET.
 * Needs BODA_TEST_REDIS_HOST; flushes that db. Redis TTLs run on Redis's clock, so expiry is forced, not travelled.
 */
final class PickupEtaTest extends QueueTestCase
{
    use BodaFixtures;
    use FakesOsrm;

    private const API = '/api/v1/auth/boda';

    private const ENGINE_SECONDS = 98765;

    protected function setUp(): void
    {
        if (! RedisPresenceTest::redisHost()) {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }

        parent::setUp();
        RedisPresenceTest::useTestRedis($this);
        Redis::connection('boda')->flushdb();
        Cache::store('file')->forget('boda-eta-redis-down');
        Notification::fake();
        config([
            'boda.presence_driver' => 'database',
            'boda.eta.redis_connection' => 'boda',
            'queue.default' => 'redis',
            'routing.url' => 'http://osrm.test',
        ]);
    }

    protected function assertPostConditions(): void
    {
        $this->assertFalse(Cache::store('file')->has('boda-eta-redis-down'), 'ETA Redis was unreachable');
    }

    private function raw(string ...$args): mixed
    {
        return app(RedisRaw::class)->command('boda', ...$args);
    }

    /** @return array{0: BodaRider, 1: BodaRide} */
    private function acceptedFixture(string $status = 'accepted'): array
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 2.0, 5);
        $ride = $this->rideAcceptedBy($rider, null, $status);

        return [$rider, $ride];
    }

    private function ping(BodaRider $rider, float $lat = -1.2700): void
    {
        Sanctum::actingAs($rider->user);
        $this->postJson(self::API.'/rider/location', ['latitude' => $lat, 'longitude' => $this->pickupLng])
            ->assertStatus(202)->assertJsonPath('accepted', true);
    }

    private function poll(BodaRide $ride): mixed
    {
        Sanctum::actingAs($ride->passenger);

        return $this->getJson(self::API.'/rides/current')->assertOk()->json('ride.rider.minutes_to_pickup');
    }

    private function runJob(BodaRide $ride, BodaRider $rider): void
    {
        $this->app->call([new RefreshBodaPickupEta((int) $ride->id, (int) $rider->id), 'handle']);
    }

    private function fakeTable(float $km): void
    {
        $body = $this->osrmTableBody([$km]);
        $body['durations'] = [[self::ENGINE_SECONDS]];
        $this->fakeOsrm(['*/table/v1/driving/*' => Http::response($body)]);
    }

    #[Test]
    public function pings_queue_one_job_per_window_and_never_call_the_router(): void
    {
        Http::fake();
        [$rider, $ride] = $this->acceptedFixture();

        $this->ping($rider);
        Bus::assertDispatchedTimes(RefreshBodaPickupEta::class, 1);
        Bus::assertDispatched(RefreshBodaPickupEta::class, fn (RefreshBodaPickupEta $j): bool => $j->rideId === $ride->id
            && $j->riderId === $rider->id && $j->connection === null && $j->queue === null);
        $ttl = (int) $this->raw('TTL', PickupEta::gateKey($ride->id, $rider->id));
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual((int) config('boda.eta.every_seconds'), $ttl);

        $this->travel(5)->seconds();
        $this->ping($rider, -1.2705);
        Bus::assertDispatchedTimes(RefreshBodaPickupEta::class, 1);

        // The window closing (Redis's clock, so forced here) lets the next ping queue again.
        $this->raw('DEL', PickupEta::gateKey($ride->id, $rider->id));
        $this->travel(16)->seconds();
        $this->ping($rider, -1.2710);
        Bus::assertDispatchedTimes(RefreshBodaPickupEta::class, 2);

        $this->assertNull($this->poll($ride));
        Http::assertNothingSent();
    }

    #[Test]
    public function on_a_sync_queue_a_ping_queues_nothing(): void
    {
        Http::fake();
        config(['queue.default' => 'sync']);
        [$rider, $ride] = $this->acceptedFixture();

        $this->ping($rider);

        Bus::assertNotDispatched(RefreshBodaPickupEta::class);
        $this->assertNull($this->raw('GET', PickupEta::gateKey($ride->id, $rider->id)));
        Http::assertNothingSent();
    }

    #[Test]
    public function an_accept_seeds_the_estimate(): void
    {
        Http::fake();
        $rider = $this->riderNearPickup(0.6);
        $ride = $this->acceptedRide($this->makePassenger());

        Bus::assertDispatchedTimes(RefreshBodaPickupEta::class, 1);
        Bus::assertDispatched(RefreshBodaPickupEta::class, fn (RefreshBodaPickupEta $j): bool => $j->rideId === $ride->id && $j->riderId === $rider->id);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_job_stores_road_minutes_and_the_poll_shows_them_without_engine_seconds(): void
    {
        config(['routing.driver' => 'osrm']);
        $this->fakeTable(2.2);
        [$rider, $ride] = $this->acceptedFixture();

        $this->runJob($ride, $rider);

        $expected = max(1, (int) ceil(2.2 / (float) config('boda.avg_kmh') * 60));
        Sanctum::actingAs($ride->passenger);
        $response = $this->getJson(self::API.'/rides/current')->assertOk();
        $this->assertSame($expected, $response->json('ride.rider.minutes_to_pickup'));
        $this->assertStringNotContainsString((string) self::ENGINE_SECONDS, $response->getContent());
        $ttl = (int) $this->raw('TTL', PickupEta::key($ride->id, $rider->id));
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual((int) config('boda.eta.ttl_seconds'), $ttl);
        Http::assertSentCount(1);
    }

    #[Test]
    #[DataProvider('noRoad')]
    public function without_a_road_answer_the_figure_is_null(string $why): void
    {
        [$rider, $ride] = $this->acceptedFixture();
        app(PickupEta::class)->store($ride->id, $rider->id, 7);
        $this->assertSame(7, $this->poll($ride));
        match ($why) {
            'osrm 5xx' => [config(['routing.driver' => 'osrm']), $this->fakeOsrm5xx()],
            'osrm down' => [config(['routing.driver' => 'osrm']), $this->fakeOsrmDown()],
            'estimate driver' => [config(['routing.driver' => 'estimate']), Http::fake()],
        };

        $this->runJob($ride, $rider);

        $this->assertNull($this->poll($ride));
        if ($why === 'estimate driver') {
            Http::assertNothingSent();
        }
    }

    public static function noRoad(): array
    {
        return ['osrm 5xx' => ['osrm 5xx'], 'osrm down' => ['osrm down'], 'estimate driver' => ['estimate driver']];
    }

    #[Test]
    public function a_stale_fix_reads_null(): void
    {
        Http::fake();
        config(['routing.driver' => 'osrm']);
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 2.0, 120);
        $ride = $this->rideAcceptedBy($rider);
        app(PickupEta::class)->store($ride->id, $rider->id, 7);

        $this->runJob($ride, $rider);

        $this->assertNull($this->raw('GET', PickupEta::key($ride->id, $rider->id)));
        Http::assertNothingSent();
    }

    #[Test]
    public function past_accepted_the_job_parks_the_gate_and_the_figure_is_gone(): void
    {
        Http::fake();
        [$rider, $ride] = $this->acceptedFixture('arrived');
        app(PickupEta::class)->store($ride->id, $rider->id, 5);

        $this->runJob($ride, $rider);

        $this->assertNull($this->raw('GET', PickupEta::key($ride->id, $rider->id)));
        $this->assertGreaterThan((int) config('boda.eta.every_seconds'), (int) $this->raw('TTL', PickupEta::gateKey($ride->id, $rider->id)));
        $this->ping($rider);
        Bus::assertNotDispatched(RefreshBodaPickupEta::class);
        $this->assertNull($this->poll($ride));

        $this->assertTrue($this->boda()->start($ride, $rider)->ok);
        app(PickupEta::class)->store($ride->id, $rider->id, 5);   // even a stray value is not shown
        Sanctum::actingAs($ride->passenger);
        $this->getJson(self::API.'/rides/current')->assertOk()
            ->assertJsonPath('ride.status', 'in_progress')
            ->assertJsonPath('ride.rider.minutes_to_pickup', null);
        Http::assertNothingSent();
    }

    #[Test]
    public function after_a_hand_back_the_old_riders_figure_is_never_read(): void
    {
        Http::fake();
        $first = $this->riderNearPickup(0.4);
        $ride = $this->acceptedRide($this->makePassenger());
        $this->assertSame($first->id, $ride->rider_id);
        app(PickupEta::class)->store($ride->id, $first->id, 4);
        $this->assertSame(4, $this->poll($ride));

        $second = $this->riderNearPickup(0.8);
        $this->assertTrue($this->boda()->cancelByRider($ride, $first)->ok);
        $offer = $this->pendingOffer($ride);
        $this->assertNotNull($offer);
        $this->assertSame($second->id, $offer->rider_id);
        $this->assertTrue($this->boda()->accept($second, $offer)->ok);

        Sanctum::actingAs($ride->passenger);
        $this->getJson(self::API.'/rides/current')->assertOk()
            ->assertJsonPath('ride.rider.id', $second->id)
            ->assertJsonPath('ride.rider.minutes_to_pickup', null);
        $this->assertSame('4', $this->raw('GET', PickupEta::key($ride->id, $first->id)));

        app(PickupEta::class)->store($ride->id, $second->id, 3);
        $this->assertSame(3, $this->poll($ride));
        Http::assertNothingSent();
    }

    #[Test]
    public function an_expired_figure_reads_null(): void
    {
        Http::fake();
        [$rider, $ride] = $this->acceptedFixture();
        app(PickupEta::class)->store($ride->id, $rider->id, 6);
        $this->assertSame(6, $this->poll($ride));

        // ttl_seconds on Redis's clock: forced to lapse now.
        $this->raw('PEXPIRE', PickupEta::key($ride->id, $rider->id), '1');
        usleep(20_000);

        $this->assertNull($this->poll($ride));
    }

    #[Test]
    public function the_poll_reads_the_eta_on_the_presence_connection_never_a_second_one(): void
    {
        [, $ride] = $this->acceptedFixture();
        // The gate's connection is unreachable: the poll and the job's write must not need it.
        config([
            'database.redis.boda_eta_dead' => ['host' => RedisPresenceTest::redisHost(), 'port' => 1, 'database' => 0, 'prefix' => '', 'timeout' => 0.05, 'read_timeout' => 0.05],
            'boda.eta.redis_connection' => 'boda_eta_dead',
        ]);

        app(PickupEta::class)->store((int) $ride->id, (int) $ride->rider_id, 7);
        $this->assertSame('7', (string) $this->raw('GET', PickupEta::key((int) $ride->id, (int) $ride->rider_id)));
        $this->assertSame(7, $this->poll($ride));
    }
}
