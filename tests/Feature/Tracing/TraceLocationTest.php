<?php

declare(strict_types=1);

namespace Tests\Feature\Tracing;

use App\Events\VehicleMoved;
use App\Models\Boda\BodaRiderPresence;
use App\Models\VehicleLocation;
use App\Services\Routing\Router;
use App\Support\RedisRaw;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTracingRedis;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class TraceLocationTest extends QueueTestCase
{
    use BodaFixtures;
    use UsesTracingRedis;

    protected function setUp(): void
    {
        parent::setUp();
        config(['boda.presence_driver' => 'database', 'tracing.enabled' => true]);
        $this->useTracingFileCache();
        Event::fake([VehicleMoved::class]);
        Http::preventStrayRequests();
        Http::fake();
        $router = Mockery::mock(Router::class);
        $router->shouldNotReceive('route', 'toOne', 'matchDistanceKm');
        app()->instance(Router::class, $router);
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['boda' => ['boda'], 'matatu' => ['matatu']];
    }

    #[Test]
    #[DataProvider('kinds')]
    public function disabled_tracing_preserves_the_legacy_response_without_redis(string $kind): void
    {
        config(['tracing.enabled' => false]);
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval', 'command');
        app()->instance(RedisRaw::class, $raw);
        $context = $this->pingContext($kind);

        $response = $this->postJson($context['url'], $context['payload'])->assertStatus(202);
        $this->assertSame($this->expectedResponse($kind, $context), $response->json());
    }

    #[Test]
    public function an_accepted_boda_fix_traces_its_held_timestamp_heading_and_ride(): void
    {
        $context = $this->pingContext('boda');
        $line = null;
        $this->capturePush('boda', $line);
        $this->postJson($context['url'], $context['payload'] + [
            'fixed_at' => now()->addMinute()->toIso8601String(), 'accuracy' => 8.25, 'speed' => 31.5,
        ])->assertStatus(202)->assertJsonPath('accepted', true);
        $presence = BodaRiderPresence::findOrFail($context['id']);

        $this->assertSame([
            'i' => $context['id'], 't' => $presence->recorded_at->getTimestampMs(),
            'la' => round($presence->latitude, 6), 'lo' => round($presence->longitude, 6),
            's' => 31.5, 'h' => $presence->heading, 'a' => 8.25, 'r' => null, 'd' => $context['ride_id'],
        ], $line);
        $this->assertSame(now()->getTimestampMs(), $line['t']);
    }

    #[Test]
    public function a_matatu_fix_traces_computed_speed_and_the_persisted_route(): void
    {
        $context = $this->pingContext('matatu');
        VehicleLocation::create([
            'vehicle_id' => $context['id'], 'route_id' => $context['route_id'], 'queue_id' => $context['queue_id'],
            'latitude' => $context['payload']['latitude'] - 0.002, 'longitude' => $context['payload']['longitude'],
            'heading' => 0, 'speed_kmh' => null, 'broadcasting' => true, 'recorded_at' => now()->subSeconds(30),
        ]);
        $line = null;
        $this->capturePush('matatu', $line);
        $this->postJson($context['url'], $context['payload'] + ['accuracy' => 12.5, 'speed' => 199])
            ->assertStatus(202)->assertJsonPath('status', 'broadcasting');
        $location = VehicleLocation::where('vehicle_id', $context['id'])->firstOrFail();

        $this->assertNotNull($location->speed_kmh);
        $this->assertNotEquals(199, $location->speed_kmh);
        $this->assertSame([
            'i' => $context['id'], 't' => $location->recorded_at->getTimestampMs(),
            'la' => round($location->latitude, 6), 'lo' => round($location->longitude, 6),
            's' => $location->speed_kmh, 'h' => $location->heading, 'a' => 12.5, 'r' => $context['route_id'], 'd' => null,
        ], $line);
    }

    #[Test]
    #[DataProvider('kinds')]
    public function omitted_optional_measurements_are_null_in_the_trace(string $kind): void
    {
        $context = $this->pingContext($kind);
        $line = null;
        $this->capturePush($kind, $line);
        $this->postJson($context['url'], $context['payload'])->assertStatus(202);
        $this->assertNull($line['a']);
        $this->assertNull($line['s']);
    }

    #[Test]
    public function an_older_boda_fix_is_not_traced(): void
    {
        $context = $this->pingContext('boda');
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval', 'command');
        app()->instance(RedisRaw::class, $raw);
        $this->postJson($context['url'], $context['payload'] + ['fixed_at' => now()->subMinute()->toIso8601String()])
            ->assertStatus(202)->assertExactJson([
                'accepted' => false, 'ride_id' => $context['ride_id'], 'recorded_at' => now()->toIso8601String(),
            ]);
    }

    #[Test]
    #[DataProvider('kinds')]
    public function dead_trace_redis_does_not_change_a_normal_ping_response(string $kind): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($socket);
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        config(['database.redis.boda_fast' => array_replace(config('database.redis.boda_fast'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => $port, 'username' => null, 'password' => null,
        ])]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        $context = $this->pingContext($kind);

        $response = $this->postJson($context['url'], $context['payload'])->assertStatus(202);
        $this->assertSame($this->expectedResponse($kind, $context), $response->json());
        $this->assertTrue(Cache::store('file')->has('tracing-degraded'));
        $this->assertFalse(Cache::store('file')->has('routing-state-down'));
    }

    /** @return array<string, array{string, string, mixed}> */
    public static function invalidMeasurements(): array
    {
        $cases = [];
        foreach (['boda', 'matatu'] as $kind) {
            foreach (['accuracy' => [-0.1, 5000.1, 'bad'], 'speed' => [-0.1, 200.1, 'bad']] as $field => $values) {
                foreach ($values as $value) {
                    $cases[$kind.' '.$field.' '.$value] = [$kind, $field, $value];
                }
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('invalidMeasurements')]
    public function optional_measurements_keep_the_normal_validation_error_shape(string $kind, string $field, mixed $value): void
    {
        $context = $this->pingContext($kind);
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval', 'command');
        app()->instance(RedisRaw::class, $raw);
        $this->postJson($context['url'], $context['payload'] + [$field => $value])
            ->assertStatus(400)->assertJsonStructure(['errors' => [$field]]);
    }

    /** @return array<string, array{string, ?float, ?float}> */
    public static function validBoundaries(): array
    {
        return [
            'boda zero' => ['boda', 0.0, 0.0], 'matatu zero' => ['matatu', 0.0, 0.0],
            'boda maximum' => ['boda', 5000.0, 200.0], 'matatu maximum' => ['matatu', 5000.0, 200.0],
            'boda null' => ['boda', null, null], 'matatu null' => ['matatu', null, null],
        ];
    }

    #[Test]
    #[DataProvider('validBoundaries')]
    public function optional_measurements_accept_zero_maximum_and_null(string $kind, ?float $accuracy, ?float $speed): void
    {
        $context = $this->pingContext($kind);
        $line = null;
        $this->capturePush($kind, $line);
        $this->postJson($context['url'], $context['payload'] + ['accuracy' => $accuracy, 'speed' => $speed])->assertStatus(202);
        $this->assertEquals($accuracy, $line['a']);
        if ($kind === 'boda') {
            $this->assertEquals($speed, $line['s']);
        }
    }

    #[Test]
    public function trace_measurement_rules_do_not_change_the_go_online_endpoint(): void
    {
        $rider = $this->makeRider();
        Sanctum::actingAs($rider->user);
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval', 'command');
        app()->instance(RedisRaw::class, $raw);
        $this->postJson('/api/v1/auth/boda/rider/online', [
            'latitude' => $this->pickupLat, 'longitude' => $this->pickupLng, 'accuracy' => 'ignored', 'speed' => 999,
        ])->assertOk()->assertJsonPath('rider.online', true);
    }

    private function capturePush(string $kind, ?array &$line): void
    {
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldReceive('eval')->once()->withArgs(function (string $connection, string $script, array $keys, array $args) use ($kind, &$line): bool {
            $line = json_decode($args[0], true, flags: JSON_THROW_ON_ERROR);

            return $connection === 'boda_fast' && $keys === ['trace:buf:'.$kind, 'trace:dropped:'.$kind];
        })->andReturn(1);
        app()->instance(RedisRaw::class, $raw);
    }

    private function pingContext(string $kind): array
    {
        $payload = ['latitude' => -1.2864124, 'longitude' => 36.8250124];
        if ($kind === 'boda') {
            $rider = $this->makeRider();
            $this->onlineAt($rider, $payload['latitude'], $payload['longitude']);
            $ride = $this->rideAcceptedBy($rider);
            Sanctum::actingAs($rider->user);

            return ['url' => '/api/v1/auth/boda/rider/location', 'payload' => $payload, 'id' => (int) $rider->id, 'ride_id' => (int) $ride->id];
        }

        $world = $this->makeWorld();
        $queue = $this->makeQueue($world['vehicle'], $world['terminus'], $world['route'], $this->makeQueueStatus('Active', 'Active'), $world['owner']);
        Sanctum::actingAs($world['owner']);

        return [
            'url' => '/api/v1/auth/book_a_ride/location', 'payload' => $payload + ['queue_id' => $queue->id],
            'id' => (int) $world['vehicle']->id, 'route_id' => (int) $world['route']->id, 'queue_id' => (int) $queue->id,
        ];
    }

    private function expectedResponse(string $kind, array $context): array
    {
        return $kind === 'boda'
            ? ['accepted' => true, 'ride_id' => $context['ride_id'], 'recorded_at' => now()->toIso8601String()]
            : ['status' => 'broadcasting', 'heading' => 0, 'queue_id' => $context['queue_id'], 'live' => true, 'bookable' => true, 'reason' => null, 'message' => null];
    }
}
