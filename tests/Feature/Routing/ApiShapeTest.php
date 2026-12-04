<?php

declare(strict_types=1);

namespace Tests\Feature\Routing;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Services\Boda\Onboarding\ApplicantTokens;
use App\Services\Boda\Onboarding\Applications;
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
        'P1A' => [
            'onboarding_verify' => ['session_reason', 'reason'],
            'onboarding_application' => [],
            'rider_me' => [],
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
    public function the_rider_me_contract_keeps_its_values_and_has_no_future_feature_placeholders(): void
    {
        $rider = $this->riderNearPickup(0.4);
        Sanctum::actingAs($rider->user);

        $response = $this->getJson(self::API.'/rider/me')->assertOk()
            ->assertJsonPath('rider.id', $rider->id)
            ->assertJsonPath('rider.status', 'approved')
            ->assertJsonPath('rider.status_reason', null)
            ->assertJsonPath('rider.online', true)
            ->assertJsonPath('rider.rating', null)
            ->assertJsonPath('rider.rating_count', 0)
            ->assertJsonPath('rider.bike', ['make' => 'Honda', 'model' => 'Ace 125', 'color' => 'Red'])
            ->assertJsonPath('open_ride', null)
            ->assertJsonPath('offer', null)
            ->assertJsonPath('ready_to_ride', true)
            ->assertJsonPath('missing', []);

        $this->assertSnapshot('rider_me', $response);
        $this->assertSame(0.0, (float) $response->json('balance'));
        $this->assertSame(now()->toIso8601String(), $response->json('rider.recorded_at'));
        $this->assertSame(now()->toIso8601String(), $response->json('rider.approved_at'));
        Http::assertNothingSent();
    }

    #[Test]
    public function rider_me_without_a_rider_preserves_its_explicit_null_contract(): void
    {
        Sanctum::actingAs($this->makePassenger());

        $this->getJson(self::API.'/rider/me')->assertOk()->assertExactJson([
            'rider' => null,
            'balance' => 0.0,
            'open_ride' => null,
            'offer' => null,
            'ready_to_ride' => false,
            'missing' => [],
        ]);

        Http::assertNothingSent();
    }

    #[Test]
    public function the_applicant_view_keeps_its_original_keys_and_localized_item_reason(): void
    {
        $application = app(Applications::class)->firstOrCreate('testing', '0798765432');
        $token = app(ApplicantTokens::class)->mint($application)['token'];
        $this->withToken($token);

        $response = $this->getJson(self::API.'/application')->assertOk()
            ->assertJsonPath('application.id', $application->id)
            ->assertJsonPath('application.status', 'draft')
            ->assertJsonPath('application.phone', '0798765432')
            ->assertJsonPath('application.plate', null)
            ->assertJsonPath('application.colour', null)
            ->assertJsonPath('application.ready_to_ride', false);
        $this->assertSnapshot('onboarding_application', $response);
        $this->assertSame(['face', 'plate', 'bike', 'id_front', 'licence', 'insurance'], array_column($response->json('application.items'), 'key'));
        $this->assertSame(array_fill(0, 6, 'missing'), array_column($response->json('application.items'), 'state'));

        $application->forceFill(['status' => ApplicationStatus::NeedsFix])->save();
        $application->items()->where('key', 'face')->update([
            'state' => ItemState::Fix->value,
            'reason_en' => 'Please retake the photo.',
            'reason_sw' => 'Tafadhali piga picha tena.',
        ]);
        $fixed = $this->withHeader('Accept-Language', 'sw')->getJson(self::API.'/application')->assertOk()
            ->assertJsonPath('application.status', 'needs_fix');
        $this->assertSame([
            'key' => 'face',
            'state' => 'fix',
            'reason' => 'Tafadhali piga picha tena.',
        ], $fixed->json('application.items.0'));
        $this->assertSame(['key' => 'plate', 'state' => 'missing'], $fixed->json('application.items.1'));
        Http::assertNothingSent();
    }

    #[Test]
    public function verified_otp_preserves_the_applicant_contract_with_only_p1a_additions(): void
    {
        $smsUrl = 'https://api.blessedtexts.com/api/sms/v1/sendsms';
        config(['services.blessedtexts.key' => 'test-key', 'services.blessedtexts.sender_id' => 'KOMIUT']);
        Http::fake([$smsUrl => Http::response([['status_code' => '1000', 'status_desc' => 'ok', 'message_id' => 1, 'mobile_number' => '254798765432']])]);
        $this->postJson(self::API.'/otp', ['phone' => '0798765432'])->assertStatus(202);
        [$sent] = Http::recorded()->last();
        $this->assertSame(1, preg_match('/^(\d{6}) is your /', (string) $sent['message'], $matches));

        $response = $this->postJson(self::API.'/otp/verify', ['phone' => '0798765432', 'code' => $matches[1]])
            ->assertOk()
            ->assertJsonPath('session', null)
            ->assertJsonPath('session_reason', null)
            ->assertJsonMissingPath('reason')
            ->assertJsonPath('application.status', 'draft');
        $this->assertSnapshot('onboarding_verify', $response);
        $this->assertArrayHasKey('session_reason', $response->json());
        $this->assertMatchesRegularExpression('/^bap_[A-Za-z0-9]{48}$/', $response->json('token'));
        $this->assertSame(now()->addDays(7)->toIso8601String(), $response->json('token_expires_at'));
        $this->withToken($response->json('token'))->getJson(self::API.'/application')->assertOk()
            ->assertJsonPath('application.id', $response->json('application.id'));
        Http::assertSentCount(1);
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
