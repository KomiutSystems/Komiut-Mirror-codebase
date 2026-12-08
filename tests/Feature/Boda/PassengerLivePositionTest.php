<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaRiderPresence;
use App\Services\Boda\Presence;
use App\Services\Geo\GeoDistance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** The rider's position on the passenger's rides/current: live, cheap, and gone once the ride ends. */
final class PassengerLivePositionTest extends QueueTestCase
{
    use BodaFixtures;

    private const API = '/api/v1/auth/boda';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Notification::fake();
        config(['boda.presence_driver' => 'database']);
    }

    #[Test]
    public function the_passenger_sees_the_pinged_position_until_the_ride_ends(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.5, 5);
        $passenger = $this->makePassenger();
        $ride = $this->rideAcceptedBy($rider, $passenger);
        [$lat, $lng] = [-1.2840, 36.8245];

        Sanctum::actingAs($rider->user);
        $ack = $this->postJson(self::API.'/rider/location', ['latitude' => $lat, 'longitude' => $lng])
            ->assertStatus(202)->assertJsonPath('accepted', true)->assertJsonPath('ride_id', $ride->id);
        $heading = BodaRiderPresence::findOrFail($rider->id)->heading;

        Sanctum::actingAs($passenger);
        $card = $this->getJson(self::API.'/rides/current')->assertOk()->json('ride.rider');
        $this->assertSame($lat, $card['latitude']);
        $this->assertSame($lng, $card['longitude']);
        $this->assertSame($heading, $card['heading']);
        $this->assertSame($ack->json('recorded_at'), $card['recorded_at']);
        $this->assertSame(round(GeoDistance::km($lat, $lng, $this->pickupLat, $this->pickupLng), 2), $card['distance_to_pickup_km']);
        $this->assertArrayHasKey('minutes_to_pickup', $card);
        $this->assertNull($card['minutes_to_pickup']);   // sync queue: no job, so no figure

        $this->assertTrue($this->boda()->arrived($ride, $rider)->ok);
        $this->assertTrue($this->boda()->start($ride, $rider)->ok);
        $card = $this->getJson(self::API.'/rides/current')->assertOk()->assertJsonPath('ride.status', 'in_progress')->json('ride.rider');
        $this->assertSame($lat, $card['latitude']);
        $this->assertSame($lng, $card['longitude']);
        $this->assertNotNull($card['recorded_at']);
        $this->assertNull($card['distance_to_pickup_km']);
        $this->assertNull($card['minutes_to_pickup']);

        $this->assertTrue($this->boda()->complete($ride, $rider)->ok);
        $this->getJson(self::API.'/rides/current')->assertOk()->assertJsonPath('ride', null);
        $card = $this->getJson(self::API.'/rides/'.$ride->id)->assertOk()->assertJsonPath('ride.status', 'completed')->json('ride.rider');
        foreach (['phone', 'latitude', 'longitude', 'heading', 'recorded_at', 'distance_to_pickup_km', 'minutes_to_pickup'] as $gone) {
            $this->assertArrayHasKey($gone, $card);
            $this->assertNull($card[$gone], $gone.' after the ride ended');
        }
        $this->assertSame($rider->plate, $card['plate']);
        $this->assertNotNull($card['name']);
        $this->assertSame(['make' => 'Honda', 'model' => 'Ace 125', 'color' => 'Red'], $card['bike']);
        Http::assertNothingSent();
    }

    #[Test]
    public function on_redis_the_poll_returns_the_newest_fix_not_the_persisted_one(): void
    {
        if (! RedisPresenceTest::redisHost()) {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }
        RedisPresenceTest::useTestRedis($this);
        config(['boda.eta.redis_connection' => 'boda']);
        Redis::connection('boda')->flushdb();
        Cache::store('file')->forget('boda-presence-redis-down');

        $rider = $this->makeRider();
        app(Presence::class)->goOnline($rider, $this->pickupLat + 0.5 / 111.195, $this->pickupLng);
        $passenger = $this->makePassenger();
        $ride = $this->acceptedRide($passenger);
        $this->assertSame($rider->id, $ride->rider_id);

        Sanctum::actingAs($rider->user);
        $this->travel(1)->seconds();
        $this->postJson(self::API.'/rider/location', ['latitude' => -1.2850, 'longitude' => 36.8250])->assertStatus(202)->assertJsonPath('accepted', true);
        $this->travel(3)->seconds();
        $this->postJson(self::API.'/rider/location', ['latitude' => -1.2855, 'longitude' => 36.8252])->assertStatus(202)->assertJsonPath('accepted', true);
        $pingB = now();

        // Postgres lags: it has not seen B.
        $this->assertNotSame(-1.2855, BodaRiderPresence::findOrFail($rider->id)->latitude);

        Sanctum::actingAs($passenger);
        $card = $this->getJson(self::API.'/rides/current')->assertOk()->json('ride.rider');
        $this->assertSame(-1.2855, $card['latitude']);
        $this->assertSame(36.8252, $card['longitude']);
        $this->assertSame($pingB->toIso8601String(), $card['recorded_at']);
        $this->assertLessThan(10, Carbon::parse($card['recorded_at'])->diffInSeconds(now()));
        $this->assertFalse(Cache::store('file')->has('boda-presence-redis-down'), 'fell back to Postgres');
        Http::assertNothingSent();
    }

    #[Test]
    public function the_poll_stays_cheap_and_makes_no_http_call(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.5, 5);
        $passenger = $this->makePassenger();
        $this->rideAcceptedBy($rider, $passenger);
        Sanctum::actingAs($passenger);
        $this->getJson(self::API.'/rides/current')->assertOk();   // warm caches

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(self::API.'/rides/current')->assertOk()->assertJsonPath('ride.status', 'accepted');
        $boda = array_values(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'boda_')));
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(5, count($boda), json_encode(array_column($boda, 'query')));
        Http::assertNothingSent();
    }
}
