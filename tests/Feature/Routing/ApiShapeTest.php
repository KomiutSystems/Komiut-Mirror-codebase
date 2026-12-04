<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class ApiShapeTest extends QueueTestCase
{
    use BodaFixtures;

    private const API = '/api/v1/auth/boda';

    private const ENGINE_SECONDS = 987654321;

    private const ADDITIVE_KEYS_BY_PHASE = [
        '1A' => [
            'quote' => [],
            'rider_offer' => [],
            'passenger_ride' => [],
            'rider_ride' => [],
            'rider_location' => [],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['routing.driver' => 'osrm', 'routing.url' => 'http://osrm.test']);
        Http::preventStrayRequests();
        Http::fake(['osrm.test/*' => Http::response([
            'code' => 'Ok',
            'routes' => [['distance' => 3400, 'duration' => self::ENGINE_SECONDS, 'geometry' => '_p~iF~ps|U_ulLnnqC_mqNvxq`@']],
            'waypoints' => [['distance' => 1], ['distance' => 2]],
        ])]);
    }

    #[Test]
    public function the_quote_keeps_its_original_keys_and_duration_formula(): void
    {
        $this->riderNearPickup(0.4);
        Sanctum::actingAs($this->makePassenger());

        $response = $this->getJson(self::API.'/quote?'.http_build_query($this->trip()))->assertOk();

        $this->assertSnapshot('quote', $response);
        $this->assertSame(
            max(1, (int) ceil((float) $response->json('distance_km') / (float) config('boda.avg_kmh') * 60)),
            $response->json('duration_minutes'),
        );
    }

    #[Test]
    public function the_offer_keeps_its_original_keys(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $this->requestRide($this->makePassenger());
        Sanctum::actingAs($rider->user);

        $response = $this->getJson(self::API.'/rider/offer')->assertOk();

        $this->assertSnapshot('rider_offer', $response);
    }

    #[Test]
    public function the_passenger_ride_keeps_its_original_keys(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $passenger = $this->makePassenger();
        $ride = $this->rideAcceptedBy($rider, $passenger);
        Sanctum::actingAs($passenger);

        $response = $this->getJson(self::API.'/rides/'.$ride->id)->assertOk();

        $this->assertSnapshot('passenger_ride', $response);
    }

    #[Test]
    public function the_rider_ride_keeps_its_original_keys(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $ride = $this->rideAcceptedBy($rider);
        Sanctum::actingAs($rider->user);

        $response = $this->getJson(self::API.'/rider/rides/'.$ride->id)->assertOk();

        $this->assertSnapshot('rider_ride', $response);
    }

    #[Test]
    public function the_location_acknowledgement_keeps_its_original_keys(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $this->rideAcceptedBy($rider);
        Sanctum::actingAs($rider->user);

        $response = $this->postJson(self::API.'/rider/location', [
            'latitude' => $this->pickupLat,
            'longitude' => $this->pickupLng,
        ])->assertStatus(202);

        $this->assertSnapshot('rider_location', $response);
    }

    #[Test]
    public function the_phase_one_a_api_paths_make_no_http_calls(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $passenger = $this->makePassenger();
        Sanctum::actingAs($passenger);
        $this->getJson(self::API.'/quote?'.http_build_query($this->trip()))->assertOk();

        $ride = $this->requestRide($passenger);
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/rider/offer')->assertOk();
        $offer = $this->pendingOffer($ride);
        $this->assertNotNull($offer);
        $this->assertTrue($this->boda()->accept($rider, $offer)->ok);

        Sanctum::actingAs($passenger);
        $this->getJson(self::API.'/rides/'.$ride->id)->assertOk();
        $this->getJson(self::API.'/rides/current')->assertOk();
        Sanctum::actingAs($rider->user);
        $this->getJson(self::API.'/rider/rides/'.$ride->id)->assertOk();
        $this->getJson(self::API.'/rider/me')->assertOk();
        $this->postJson(self::API.'/rider/location', [
            'latitude' => $this->pickupLat,
            'longitude' => $this->pickupLng,
        ])->assertStatus(202);

        Http::assertNothingSent();
    }

    private function assertSnapshot(string $name, TestResponse $response): void
    {
        $expected = json_decode(file_get_contents(base_path('tests/Fixtures/api_keys/'.$name.'.json')), true, flags: JSON_THROW_ON_ERROR);
        $actual = $this->keyPaths($response->json());
        $allowed = [];
        foreach (self::ADDITIVE_KEYS_BY_PHASE as $phase) {
            array_push($allowed, ...($phase[$name] ?? []));
        }
        $this->assertSame([], array_values(array_diff($expected, $actual)), 'Original API keys are missing.');
        $this->assertSame([], array_values(array_diff($actual, $expected, $allowed)), 'New API keys need an explicit phase allowlist entry.');
        $this->assertStringNotContainsString((string) self::ENGINE_SECONDS, $response->getContent());
    }

    /** @param array<string, mixed> $value
     * @return list<string>
     */
    private function keyPaths(array $value, string $prefix = ''): array
    {
        $paths = [];
        foreach ($value as $key => $child) {
            $path = $prefix.$key;
            $paths[] = $path;
            if (is_array($child)) {
                array_push($paths, ...$this->keyPaths($child, $path.'.'));
            }
        }
        sort($paths);

        return $paths;
    }
}
