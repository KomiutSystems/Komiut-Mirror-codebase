<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\RideClass;
use App\Enums\UserType;
use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRiderMoved;
use App\Events\Boda\BodaRideUpdated;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Boda\Presence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * Rider presence on Redis (boda.presence_driver=redis). Runs only with
 * BODA_TEST_REDIS_HOST (and _PORT, _DB) set; it flushes that Redis db.
 */
final class RedisPresenceTest extends QueueTestCase
{
    use BodaFixtures;

    private const RIDER = '/api/v1/auth/boda/rider';

    protected function setUp(): void
    {
        if (! self::redisHost()) {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }

        parent::setUp();
        self::useTestRedis($this);
        Redis::connection('boda')->flushdb();
        Cache::store('file')->forget('boda-presence-redis-down');
    }

    /** Every test but the outage one must have run on Redis, not quietly on the fallback. */
    protected function assertPostConditions(): void
    {
        if ($this->name() !== 'a_redis_outage_falls_back_to_postgres_and_logs_once') {
            $this->assertFalse(Cache::store('file')->has('boda-presence-redis-down'), 'fell back to Postgres');
        }
    }

    public static function redisHost(): ?string
    {
        $host = getenv('BODA_TEST_REDIS_HOST');

        return is_string($host) && $host !== '' ? $host : null;
    }

    /** Point the boda connection at the test Redis and switch the driver on. */
    public static function useTestRedis(QueueTestCase $test, ?int $port = null): void
    {
        config([
            'database.redis.client' => extension_loaded('redis') ? 'phpredis' : 'predis',
            'database.redis.boda' => [
                'host' => self::redisHost(),
                'port' => $port ?? (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379),
                'database' => (int) (getenv('BODA_TEST_REDIS_DB') ?: 5),
                'prefix' => '',
                'timeout' => 1.0,
                'read_timeout' => 1.0,
            ],
            'boda.presence_driver' => 'redis',
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
    }

    private function presence(): Presence
    {
        return app(Presence::class);
    }

    /** @return array<string, string> */
    private function hash(BodaRider $rider): array
    {
        return (array) Redis::connection('boda')->client()->hgetall('boda:rider:'.$rider->id);
    }

    private function onMap(BodaRider $rider): bool
    {
        $score = Redis::connection('boda')->client()->zscore('boda:geo:testing:boda', (string) $rider->id);

        return $score !== null && $score !== false;
    }

    private function goOnlineNearPickup(BodaRider $rider, float $km): void
    {
        $this->presence()->goOnline($rider, $this->pickupLat + $km / 111.195, $this->pickupLng);
    }

    private function nearest(int $limit = 5, array $exclude = [], ?int $excludeUser = null): array
    {
        return $this->presence()->nearestAvailable('testing', RideClass::Boda, $this->pickupLat, $this->pickupLng, 5, $limit, $exclude, $excludeUser);
    }

    // ---- ping ----

    #[Test]
    public function a_ping_touches_redis_only_and_reaches_postgres_once_a_minute(): void
    {
        $rider = $this->makeRider();
        $this->presence()->goOnline($rider, $this->pickupLat, $this->pickupLng);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online);
        $this->assertTrue($this->onMap($rider));
        $t0 = now();

        $this->travel(5)->seconds();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = $this->presence()->report($rider, $this->pickupLat + 0.001, $this->pickupLng);
        $this->assertSame([], DB::getQueryLog(), 'a warm ping must not query Postgres');
        DB::disableQueryLog();

        $this->assertTrue($r->accepted);
        $this->assertNull($r->rideId);
        $this->assertTrue($r->presence->recorded_at->eq(now()));
        $this->assertContains($r->presence->heading, [0, 359, 1]);
        $h = $this->hash($rider);
        $this->assertSame((string) now()->getTimestamp(), $h['recorded_at']);
        $this->assertSame('1', $h['online']);
        $this->assertSame('', $h['ride_id']);
        // Postgres still holds the online fix.
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->recorded_at->eq($t0));

        $this->travel(50)->seconds();   // t0+55: still inside the interval
        $this->presence()->report($rider, $this->pickupLat + 0.002, $this->pickupLng);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->recorded_at->eq($t0));

        $this->travel(6)->seconds();    // t0+61
        $this->presence()->report($rider, $this->pickupLat + 0.003, $this->pickupLng);
        $p = BodaRiderPresence::findOrFail($rider->id);
        $this->assertTrue($p->recorded_at->eq(now()));
        $this->assertEqualsWithDelta($this->pickupLat + 0.003, $p->latitude, 1e-9);
        $this->assertTrue($p->online);
    }

    #[Test]
    public function the_location_endpoint_keeps_its_contract_on_redis(): void
    {
        $rider = $this->makeRider();
        $this->presence()->goOnline($rider, $this->pickupLat, $this->pickupLng);
        Sanctum::actingAs($rider->user);

        $tenAgo = now()->subSeconds(10);
        $this->travel(1)->seconds();
        $this->postJson(self::RIDER.'/location', ['latitude' => -1.2800, 'longitude' => 36.8200])
            ->assertStatus(202)
            ->assertExactJson(['accepted' => true, 'ride_id' => null, 'recorded_at' => now()->toIso8601String()]);

        // Older than the held fix: refused, nothing moves.
        $this->postJson(self::RIDER.'/location', ['latitude' => -1.2000, 'longitude' => 36.9000, 'fixed_at' => $tenAgo->toIso8601String()])
            ->assertStatus(202)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('recorded_at', now()->toIso8601String());
        $this->assertSame('-1.28', $this->hash($rider)['lat']);

        // The rider row is cached: a second ping reads no rider, presence or ride from Postgres.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson(self::RIDER.'/location', ['latitude' => -1.2801, 'longitude' => 36.8200])->assertStatus(202);
        $boda = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'boda_'));
        DB::disableQueryLog();
        $this->assertSame([], array_values($boda));

        // Not a rider: same refusal as before.
        Sanctum::actingAs($this->makePassenger());
        $this->postJson(self::RIDER.'/location', ['latitude' => -1.28, 'longitude' => 36.82])
            ->assertStatus(403)->assertJsonPath('reason', 'not_a_rider');
    }

    #[Test]
    public function suspending_busts_the_cached_rider_row(): void
    {
        $rider = $this->makeRider();
        $this->assertSame('approved', $this->presence()->riderForUser($rider->user_id)->status->value);

        $admin = $this->makeUser(['View Boda', 'Manage Boda']);
        $admin->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/super/boda/riders/{$rider->id}/suspend", ['reason' => 'x'])->assertOk();

        $this->assertSame('suspended', $this->presence()->riderForUser($rider->user_id)->status->value);
    }

    // ---- matching ----

    #[Test]
    public function matching_is_nearest_first_and_agrees_with_the_database_index(): void
    {
        $a = $this->makeRider();
        $b = $this->makeRider();
        $c = $this->makeRider();
        $this->goOnlineNearPickup($a, 1.0);
        $this->goOnlineNearPickup($b, 0.5);
        $this->goOnlineNearPickup($c, 2.0);

        $redis = $this->nearest();
        $this->assertSame([$b->id, $a->id, $c->id], array_column($redis, 'rider_id'));
        $this->assertSame([0.5, 1.0, 2.0], array_column($redis, 'distance_km'));
        $this->assertSame([$b->id], array_column($this->nearest(1), 'rider_id'));

        config(['boda.presence_driver' => 'database']);
        $this->assertSame($redis, $this->nearest());
    }

    #[Test]
    public function a_stale_fix_is_not_matched(): void
    {
        $old = $this->makeRider();
        $this->goOnlineNearPickup($old, 0.3);
        $this->travel(Presence::freshSeconds() + 1)->seconds();
        $new = $this->makeRider();
        $this->goOnlineNearPickup($new, 1.0);

        $this->assertSame([$new->id], array_column($this->nearest(), 'rider_id'));

        // A ping makes it fresh again.
        $this->presence()->report($old, $this->pickupLat + 0.3 / 111.195, $this->pickupLng);
        $this->assertSame([$old->id, $new->id], array_column($this->nearest(), 'rider_id'));
    }

    #[Test]
    public function matching_excludes_what_postgres_says_is_unavailable(): void
    {
        $ok = $this->makeRider();
        $excluded = $this->makeRider();
        $own = $this->makeRider();
        $onRide = $this->makeRider();
        $offered = $this->makeRider();
        $lapsed = $this->makeRider();
        $inactive = $this->makeRider();
        $far = $this->makeRider();
        foreach ([$ok, $excluded, $own, $onRide, $offered, $lapsed, $inactive] as $i => $r) {
            $this->goOnlineNearPickup($r, 0.2 + $i * 0.1);
        }
        $this->goOnlineNearPickup($far, 6.0);

        $this->rideAcceptedBy($onRide);
        $requested = $this->rideAcceptedBy($this->makeRider(), null, 'requested');
        $requested->forceFill(['rider_id' => null])->save();
        BodaRideOffer::create([
            'brand' => 'testing', 'ride_id' => $requested->id, 'rider_id' => $offered->id, 'status' => 'pending',
            'distance_km' => 0.4, 'offered_at' => now(), 'expires_at' => now()->addSeconds(20),
        ]);
        $lapsed->forceFill(['licence_expires_on' => now()->subDays(2)->toDateString()])->save();
        $inactive->user->forceFill(['status' => false])->save();

        $this->assertSame([$ok->id], array_column($this->nearest(10, [$excluded->id], (int) $own->user_id), 'rider_id'));
    }

    #[Test]
    public function busy_riders_filling_the_count_window_do_not_hide_a_free_one(): void
    {
        config(['boda.max_candidates' => 1]);   // first window: COUNT 20
        for ($i = 0; $i < 21; $i++) {
            $busy = $this->makeRider();
            $this->goOnlineNearPickup($busy, 0.10 + $i * 0.01);
            $this->rideAcceptedBy($busy);
        }
        $free = $this->makeRider();
        $this->goOnlineNearPickup($free, 1.0);

        $redis = $this->nearest();
        $this->assertSame([['rider_id' => $free->id, 'distance_km' => 1.0]], $redis);

        config(['boda.presence_driver' => 'database']);
        $this->assertSame($redis, $this->nearest());
    }

    #[Test]
    public function an_offline_rider_leaves_the_map_and_pings_do_not_bring_them_back(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $since = BodaRiderPresence::findOrFail($rider->id)->online_since;
        $this->assertTrue($since->eq(now()));
        $this->travel(10)->seconds();
        $this->presence()->report($rider, $this->pickupLat + 0.6 / 111.195, $this->pickupLng);
        $this->goOnlineNearPickup($rider, 0.6);
        $this->assertTrue(BodaRiderPresence::findOrFail($rider->id)->online_since->eq($since), 'Online while online keeps the wait.');

        $this->presence()->goOffline($rider, 'missed_offers');
        $this->assertNull(BodaRiderPresence::findOrFail($rider->id)->online_since);
        $this->assertSame('missed_offers', BodaRiderPresence::findOrFail($rider->id)->offline_reason);
        // The rider's own offline, while already offline, clears it.
        $this->presence()->goOffline($rider);
        $this->assertNull(BodaRiderPresence::findOrFail($rider->id)->offline_reason);
        // A server reason never lands on a rider who was already offline.
        $this->presence()->goOffline($rider, 'not_ready_to_ride');
        $this->assertNull(BodaRiderPresence::findOrFail($rider->id)->offline_reason);
        $this->assertFalse($this->onMap($rider));
        $p = BodaRiderPresence::findOrFail($rider->id);
        $this->assertFalse($p->online);
        // The last Redis fix reached Postgres on the way out.
        $this->assertTrue($p->recorded_at->eq(now()));
        $this->assertSame('0', $this->hash($rider)['online']);

        $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);
        $this->assertFalse($this->onMap($rider));
        $this->assertSame([], $this->nearest());
    }

    // ---- sweep ----

    #[Test]
    public function the_sweep_takes_silent_and_unready_riders_off_the_map(): void
    {
        $silent = $this->makeRider();
        $this->goOnlineNearPickup($silent, 0.5);
        $this->travel((int) config('boda.offline_after_seconds', 120) + 1)->seconds();
        $live = $this->makeRider();
        $this->goOnlineNearPickup($live, 1.0);
        $lapsed = $this->makeRider();
        $this->goOnlineNearPickup($lapsed, 1.5);
        $lapsed->forceFill(['insurance_verified_at' => null])->save();

        $r = $this->boda()->sweep();

        $this->assertSame(1, $r['offline']);
        $this->assertSame(1, $r['not_ready']);
        $this->assertFalse($this->onMap($silent));
        $this->assertFalse($this->onMap($lapsed));
        $this->assertTrue($this->onMap($live));
        $this->assertSame('0', $this->hash($silent)['online']);
        $this->assertFalse(BodaRiderPresence::findOrFail($silent->id)->online);
        $this->assertNull(BodaRiderPresence::findOrFail($silent->id)->online_since);
        $this->assertNull(BodaRiderPresence::findOrFail($lapsed->id)->online_since);
        $this->assertNotNull(BodaRiderPresence::findOrFail($live->id)->online_since);
        $this->assertSame('no_location', BodaRiderPresence::findOrFail($silent->id)->offline_reason);
        $this->assertSame('not_ready_to_ride', BodaRiderPresence::findOrFail($lapsed->id)->offline_reason);
        $this->assertNull(BodaRiderPresence::findOrFail($live->id)->offline_reason);
        $this->assertFalse(BodaRiderPresence::findOrFail($lapsed->id)->online);
        $this->assertTrue(BodaRiderPresence::findOrFail($live->id)->online);

        // Online in Postgres but gone from Redis (flushed): the sweep still catches it.
        $lost = $this->makeRider();
        $this->onlineNearPickup($lost, 0.5, 200);
        $this->assertSame(1, $this->boda()->sweep()['offline']);
        $this->assertFalse(BodaRiderPresence::findOrFail($lost->id)->online);
    }

    // ---- ride_id ----

    #[Test]
    public function ride_id_follows_accept_and_every_close_and_pings_broadcast_only_on_a_ride(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $ping = fn () => $this->presence()->report($rider, $this->pickupLat + 0.4 / 111.195, $this->pickupLng);

        $this->assertNull($ping()->rideId);
        Event::assertNotDispatched(BodaRiderMoved::class);

        // Accept, then complete.
        $ride = $this->acceptedRide($this->makePassenger());
        $this->assertSame((string) $ride->id, $this->hash($rider)['ride_id']);
        $this->assertSame((int) $ride->id, $ping()->rideId);
        Event::assertDispatched(BodaRiderMoved::class, fn (BodaRiderMoved $e): bool => $e->rideId === (int) $ride->id);
        $this->assertSame((int) $ride->id, $this->presence()->announce($rider, BodaRiderPresence::findOrFail($rider->id)));
        $this->boda()->start($ride, $rider);
        $this->boda()->complete($ride->refresh(), $rider);
        $this->assertSame('', $this->hash($rider)['ride_id']);

        Event::fake([BodaRideOffered::class, BodaRideUpdated::class, BodaRiderMoved::class]);
        $this->assertNull($ping()->rideId);
        Event::assertNotDispatched(BodaRiderMoved::class);

        // The rider hands one back.
        $ride = $this->acceptedRide($this->makePassenger());
        $this->assertSame((string) $ride->id, $this->hash($rider)['ride_id']);
        $this->boda()->cancelByRider($ride, $rider);
        $this->assertSame('', $this->hash($rider)['ride_id']);

        // The passenger cancels.
        $this->travel(1)->minutes();
        $ping();
        $ride = $this->acceptedRide($this->makePassenger());
        $this->assertSame((string) $ride->id, $this->hash($rider)['ride_id']);
        $this->boda()->cancelByPassenger($ride);
        $this->assertSame('', $this->hash($rider)['ride_id']);

        // Ops cancel.
        $ride = $this->acceptedRide($this->makePassenger());
        $this->boda()->cancelBySystem($ride, 'ops');
        $this->assertSame('', $this->hash($rider)['ride_id']);
    }

    /** Runs $fn once, right after the persist ping's heal read of Postgres. */
    private function afterHealRead(\Closure $fn): void
    {
        $done = false;
        DB::listen(function ($q) use (&$done, $fn): void {
            if (! $done && str_contains($q->sql, 'boda_rider_presence') && str_contains($q->sql, 'as "ride_id"')) {
                $done = true;
                $fn();
            }
        });
    }

    #[Test]
    public function a_ride_closed_during_a_persist_ping_is_not_brought_back(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $ride = $this->acceptedRide($this->makePassenger());
        $this->boda()->start($ride, $rider);
        $this->travel(61)->seconds();   // the next ping persists and heals
        Event::fake([BodaRideOffered::class, BodaRideUpdated::class, BodaRiderMoved::class]);

        $this->afterHealRead(fn () => $this->boda()->complete($ride->refresh(), $rider));
        $r = $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);

        $this->assertSame('completed', $ride->refresh()->status->value);
        $this->assertNull($r->rideId);
        $this->assertSame('', $this->hash($rider)['ride_id']);
        $this->travel(5)->seconds();
        $this->assertNull($this->presence()->report($rider, $this->pickupLat, $this->pickupLng)->rideId);
        Event::assertNotDispatched(BodaRiderMoved::class);
    }

    #[Test]
    public function a_ride_accepted_during_a_persist_ping_is_not_wiped(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $this->travel(55)->seconds();
        $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);   // fresh, not yet persisting
        $this->travel(6)->seconds();
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->assertSame($rider->id, $offer?->rider_id);

        $this->afterHealRead(fn () => $this->assertTrue($this->boda()->accept($rider, $offer)->ok));
        $r = $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);

        $this->assertSame('accepted', $ride->refresh()->status->value);
        $this->assertSame((int) $ride->id, $r->rideId);
        $this->assertSame((string) $ride->id, $this->hash($rider)['ride_id']);
        $this->travel(5)->seconds();
        $this->assertSame((int) $ride->id, $this->presence()->report($rider, $this->pickupLat, $this->pickupLng)->rideId);
        Event::assertDispatched(BodaRiderMoved::class, fn (BodaRiderMoved $e): bool => $e->rideId === (int) $ride->id);
    }

    #[Test]
    public function going_offline_during_a_persist_ping_is_not_undone(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $this->travel(61)->seconds();

        $this->afterHealRead(fn () => $this->presence()->goOffline($rider));
        $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);

        $this->assertSame('0', $this->hash($rider)['online']);
        $this->assertFalse($this->onMap($rider));
        $this->assertFalse(BodaRiderPresence::findOrFail($rider->id)->online);
    }

    #[Test]
    public function a_lost_hash_is_rebuilt_from_postgres_on_the_next_ping(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $ride = $this->rideAcceptedBy($rider);   // straight into Postgres: Redis never heard of it
        Redis::connection('boda')->client()->del('boda:rider:'.$rider->id);

        $r = $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);

        $this->assertSame((int) $ride->id, $r->rideId);
        Event::assertDispatched(BodaRiderMoved::class);
        $h = $this->hash($rider);
        $this->assertSame('1', $h['online']);
        $this->assertSame((string) $ride->id, $h['ride_id']);
    }

    #[Test]
    public function an_online_switch_taken_on_the_fallback_is_healed_at_the_next_persist(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $this->presence()->goOffline($rider);
        // Redis was down when the rider went back online: only Postgres heard it.
        DB::table('boda_rider_presence')->where('rider_id', $rider->id)->update(['online' => true]);

        $this->travel(5)->seconds();
        $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);
        $this->assertFalse($this->onMap($rider));   // inside the interval: Redis still says offline

        $this->travel(61)->seconds();
        $this->presence()->report($rider, $this->pickupLat + 0.5 / 111.195, $this->pickupLng);
        $this->assertTrue($this->onMap($rider));
        $this->assertSame([$rider->id], array_column($this->nearest(), 'rider_id'));

        // And the other way: offline in Postgres only comes off the map at the next persist.
        DB::table('boda_rider_presence')->where('rider_id', $rider->id)->update(['online' => false]);
        $this->travel(61)->seconds();
        $this->presence()->report($rider, $this->pickupLat, $this->pickupLng);
        $this->assertFalse($this->onMap($rider));
    }

    #[Test]
    public function a_passenger_sees_the_live_fix_not_the_last_persisted_one(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);
        $passenger = $this->makePassenger();
        $ride = $this->rideAcceptedBy($rider, $passenger);
        $this->travel(5)->seconds();
        $this->presence()->report($rider, -1.2850, 36.8250);

        Sanctum::actingAs($passenger);
        $this->getJson('/api/v1/auth/boda/rides/'.$ride->id)
            ->assertOk()
            ->assertJsonPath('ride.rider.latitude', -1.285)
            ->assertJsonPath('ride.rider.recorded_at', now()->toIso8601String());

        Sanctum::actingAs($rider->user);
        $this->getJson(self::RIDER.'/me')->assertOk()->assertJsonPath('rider.latitude', -1.285);
    }

    #[Test]
    public function account_deletion_takes_the_rider_off_the_map(): void
    {
        $rider = $this->makeRider();
        $this->goOnlineNearPickup($rider, 0.5);

        $this->presence()->forget($rider->id, $rider->user_id);

        $this->assertFalse($this->onMap($rider));
        $this->assertSame([], $this->hash($rider));
    }

    // ---- outage ----

    #[Test]
    public function a_redis_outage_falls_back_to_postgres_and_logs_once(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.5, 5);
        self::useTestRedis($this, 1);   // nothing listens there
        Log::spy();

        $r = $this->presence()->report($rider, -1.2850, 36.8250);
        $this->presence()->report($rider, -1.2851, 36.8250);

        $this->assertTrue($r->accepted);
        $this->assertSame(-1.2851, BodaRiderPresence::findOrFail($rider->id)->latitude);
        $this->assertSame([$rider->id], array_column($this->nearest(), 'rider_id'));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => $m === 'boda.presence_redis_down')->once();
    }
}
