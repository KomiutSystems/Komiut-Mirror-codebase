<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Brands\BrandRegistry;
use App\Enums\Boda\OfferStatus;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Services\Routing\Router;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class OwnedOfferTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth/boda/rider/offers/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->instance(Router::class, Mockery::mock(Router::class));
    }

    private function offerFor(BodaRider $rider, string $status = 'pending'): BodaRideOffer
    {
        $ride = $this->rideAcceptedBy($rider, status: 'requested');
        $ride->forceFill(['rider_id' => null])->save();

        return BodaRideOffer::create([
            'brand' => 'testing', 'ride_id' => $ride->id, 'rider_id' => $rider->id, 'status' => $status,
            'distance_km' => 0.4, 'offered_at' => now()->subSeconds(2), 'expires_at' => now()->addSeconds(18),
            'responded_at' => $status === 'pending' ? null : now(),
        ]);
    }

    #[Test]
    #[DataProvider('statuses')]
    public function the_owner_can_read_any_status_without_contact_data_or_future_phase_fields(string $status): void
    {
        $rider = $this->makeRider();
        $offer = $this->offerFor($rider, $status);
        Sanctum::actingAs($rider->user);
        $before = $offer->fresh()->getAttributes();

        $response = $this->getJson(self::BASE.$offer->id)->assertOk()
            ->assertJsonPath('offer.id', $offer->id)->assertJsonPath('offer.status', $status)
            ->assertJsonPath('offer.seconds_left', $status === 'pending' ? 18 : 0);

        $expected = json_decode(file_get_contents(base_path('tests/Fixtures/api_keys/rider_offer.json')), true, flags: JSON_THROW_ON_ERROR);
        // P3B: commission and kept against today's cap.
        array_push($expected, 'offer.commission', 'offer.kept');
        $keys = $this->keys($response->json());
        sort($expected);
        sort($keys);
        $this->assertSame($expected, $keys);
        $this->assertSame($before, $offer->fresh()->getAttributes());
        $this->assertSame(200.0, (float) $response->json('offer.fare'));
        $this->assertSame(10, $response->json('offer.duration_minutes'));
        $this->assertSame(0.4, $response->json('offer.distance_to_pickup_km'));
        $this->assertSame($offer->offered_at->copy()->utc()->toIso8601String(), $response->json('offer.offered_at'));
        $this->assertSame($offer->expires_at->copy()->utc()->toIso8601String(), $response->json('offer.expires_at'));
        $this->assertStringNotContainsString($offer->ride->passenger->phone, $response->getContent());
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public static function statuses(): array
    {
        return array_combine(array_column(OfferStatus::cases(), 'value'), array_map(fn ($status) => [$status->value], OfferStatus::cases()));
    }

    #[Test]
    #[DataProvider('expiryBoundaries')]
    public function a_late_read_projects_expiry_without_mutating_or_healing_the_stored_offer(int $seconds, string $expected): void
    {
        $rider = $this->makeRider(status: 'suspended', attrs: ['licence_expires_on' => now()->subDay()->toDateString()]);
        $offer = $this->offerFor($rider);
        $offer->forceFill(['expires_at' => now()->addSeconds($seconds)])->save();
        Sanctum::actingAs($rider->user);
        $before = $offer->fresh()->getAttributes();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->getJson(self::BASE.$offer->id)->assertOk()
            ->assertJsonPath('offer.status', $expected)->assertJsonPath('offer.seconds_left', 0);

        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'boda_ride_offers') || str_contains($sql, 'boda_rides'));
        DB::disableQueryLog();
        $this->assertCount(2, $queries, 'One scoped offer lookup and one eager ride read; no polling fan-out.');
        foreach ($queries as $sql) {
            $this->assertStringStartsWith('select', strtolower($sql));
        }
        $this->assertSame($before, $offer->fresh()->getAttributes());
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public static function expiryBoundaries(): array
    {
        return ['past deadline' => [-1, 'expired'], 'exact acceptance boundary' => [0, 'pending']];
    }

    #[Test]
    #[DataProvider('inconsistentBrands')]
    public function every_joined_brand_must_match_the_request(string $table): void
    {
        $rider = $this->makeRider();
        $offer = $this->offerFor($rider);
        $id = match ($table) {
            'boda_ride_offers' => $offer->id, 'boda_rides' => $offer->ride_id, default => $rider->id,
        };
        DB::table($table)->where('id', $id)->update(['brand' => 'other']);
        Sanctum::actingAs($rider->user);

        $this->getJson(self::BASE.$offer->id)->assertNotFound()->assertExactJson($this->notFound());
    }

    public static function inconsistentBrands(): array
    {
        return ['offer brand' => ['boda_ride_offers'], 'ride brand' => ['boda_rides'], 'rider brand' => ['boda_riders']];
    }

    #[Test]
    public function authentication_owner_and_request_brand_are_required_with_identical_missing_responses(): void
    {
        $rider = $this->makeRider();
        $offer = $this->offerFor($rider);
        $this->getJson(self::BASE.$offer->id)->assertUnauthorized();
        Sanctum::actingAs($this->makePassenger());
        $this->getJson(self::BASE.$offer->id)->assertNotFound()->assertExactJson($this->notFound());
        Sanctum::actingAs($this->makeRider()->user);
        $this->getJson(self::BASE.$offer->id)->assertNotFound()->assertExactJson($this->notFound());
        Sanctum::actingAs($rider->user);
        foreach (['999999999', '0', str_repeat('9', 60)] as $id) {
            $this->getJson(self::BASE.$id)->assertNotFound()->assertExactJson($this->notFound());
        }
        config(['brands.other' => ['name' => 'Other', 'hosts' => ['other.test'], 'app_key' => 'other-app-key', 'features' => []]]);
        $this->app->forgetInstance(BrandRegistry::class);
        $this->withHeader('X-App-Key', 'other-app-key')->getJson(self::BASE.$offer->id)
            ->assertNotFound()->assertExactJson($this->notFound());
        $this->withHeader('X-App-Key', 'testing-app-key')->getJson('/api/auth/boda/rider/offers/00'.$offer->id)
            ->assertOk()->assertJsonPath('offer.id', $offer->id);
        Http::assertNothingSent();
    }

    private function notFound(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/boda/owned_offer_not_found.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function keys(array $body, string $prefix = ''): array
    {
        $keys = [];
        foreach ($body as $key => $value) {
            $path = $prefix === '' ? $key : $prefix.'.'.$key;
            $keys[] = $path;
            if (is_array($value) && ! array_is_list($value)) {
                $keys = array_merge($keys, $this->keys($value, $path));
            }
        }

        return $keys;
    }
}
