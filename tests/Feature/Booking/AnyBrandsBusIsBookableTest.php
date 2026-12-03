<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Brands\BrandRegistry;
use App\Enums\UserType;
use App\Models\Booking;
use App\Models\FirebaseToken;
use App\Models\MpesaPaymentSetting;
use App\Models\RouteFare;
use App\Models\Sacco;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Fares\FareResolver;
use App\Services\Notifications\FcmSender;
use App\Services\Seats\SeatMapGenerator;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * A bus live on a route is bookable from either app (decided 2026-12-03).
 *
 * Production shape: NICCO's SACCO row is Komiut, KDW 978G is one of its 54
 * Co-op-financed buses and so 2Safiri. A Komiut passenger on Alsops ->
 * Ambassadeur was shown no bus at all; a 2Safiri passenger was shown it with
 * no SACCO and no stop fare. Brands exist for the banks, not for riders.
 *
 * Here the SACCO is the default test brand and the bus is brand `other`.
 */
final class AnyBrandsBusIsBookableTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['brands.other' => [
            'name' => 'Other',
            'connection' => config('database.default'),
            'hosts' => [],
            'app_key' => 'other-app-key',
            'features' => [],
        ]]);
        $this->app->forgetInstance(BrandRegistry::class);
    }

    private function passenger(): User
    {
        $u = $this->makeUser();
        $u->forceFill(['type' => UserType::Passenger])->save();

        return $u->fresh();
    }

    /** @return array<string, mixed> */
    private function liveOtherBrandBus(): array
    {
        $w = $this->makeWorld();
        $w['sacco']->forceFill(['brand' => config('brand.default', 'komiut')])->save();
        $w['vehicle']->forceFill(['brand' => 'other', 'plate' => 'KDW 978G', 'till_number' => '9512052'])->save();
        app(SeatMapGenerator::class)->generateFor($w['seat']);

        $queue = $this->makeQueue(
            $w['vehicle'], $w['terminus'], $w['route'],
            $this->makeQueueStatus('Active '.$this->nextSequence(), 'Active'), $w['owner'],
        );
        $this->pingFrom($w['vehicle'], $queue);

        // A stop fare, so "no fare for 2Safiri riders of a Komiut SACCO" shows.
        RouteFare::withoutGlobalScopes()->create([
            'sacco_id' => $w['sacco']->id, 'route_id' => $w['route']->id,
            'from_place_id' => $w['from']->id, 'to_place_id' => $w['to']->id,
            'amount' => 150, 'status' => true,
        ]);
        app(FareResolver::class)->forget((int) $w['sacco']->id, (int) $w['route']->id);

        return $w + ['queue' => $queue];
    }

    /** @return array<string, string> */
    private function app(bool $other): array
    {
        return $other ? ['X-App-Key' => 'other-app-key'] : [];
    }

    #[Test]
    public function a_passenger_on_either_app_finds_prices_and_books_the_live_bus(): void
    {
        $w = $this->liveOtherBrandBus();

        foreach ([false, true] as $otherApp) {
            Sanctum::actingAs($this->passenger());
            $h = $this->app($otherApp);

            $queues = $this->getJson('/api/v1/auth/book_a_ride/queues?'.http_build_query([
                'from_id' => $w['from']->id, 'to_id' => $w['to']->id,
            ]), $h)->assertOk()->json('queues');
            $this->assertSame([$w['queue']->id], array_column($queues, 'id'), 'the live bus is listed in both apps');
            $this->assertSame('KDW 978G', $queues[0]['vehicle']['plate']);
            $this->assertSame($w['sacco']->name, $queues[0]['vehicle']['sacco']['name'], 'and names its SACCO');

            $fare = $this->getJson('/api/v1/auth/book_a_ride/fare?'.http_build_query([
                'sacco_id' => $w['sacco']->id, 'route_id' => $w['route']->id,
                'from_id' => $w['from']->id, 'to_id' => $w['to']->id,
            ]), $h)->assertOk()->json('fare');
            $this->assertSame(150.0, (float) $fare['amount'], 'the same stop fare in both apps');

            $seats = $this->getJson('/api/v1/auth/book_a_ride/seats?'.http_build_query([
                'bus_id' => $w['vehicle']->id, 'id' => $w['queue']->id,
            ]), $h)->assertOk()->json('seats.seat.seat_arrangements');

            $booked = $this->postJson('/api/v1/auth/book_a_ride/booking/add', [
                'id' => $w['queue']->id, 'seats' => '['.$seats[0]['id'].']',
                'name' => 'Wanjiku', 'phone' => '0712345678',
                'fromId' => $w['from']->id, 'toId' => $w['to']->id,
            ], $h)->assertOk()->json('booking_id');
            $this->assertSame(150.0, (float) Booking::withoutGlobalScopes()->findOrFail($booked)->amount);

            // ...and it is in their bookings afterwards.
            $mine = $this->getJson('/api/v1/auth/bookings/passengers', $h)->assertOk()->json();
            $this->assertStringContainsString('"id":'.$booked, json_encode($mine));
        }
    }

    #[Test]
    public function paying_the_booking_runs_as_the_buses_brand(): void
    {
        Http::fake([
            'api.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'tok', 'expires_in' => '3599']),
            'api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'ws_CO_B_1', 'ResponseCode' => '0',
                'ResponseDescription' => 'Success', 'CustomerMessage' => 'Success',
            ]),
        ]);
        $w = $this->liveOtherBrandBus();
        MpesaPaymentSetting::withoutGlobalScopes()->create([
            'sacco_id' => $w['sacco']->id,
            'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'pass_key' => 'pk',
            'business_short_code' => '7071220', 'payment_mode' => 'CustomerBuyGoodsOnline',
            'is_live' => true, 'status' => true,
        ]);
        Sanctum::actingAs($this->passenger());
        $seat = $this->getJson('/api/v1/auth/book_a_ride/seats?bus_id='.$w['vehicle']->id.'&id='.$w['queue']->id)
            ->assertOk()->json('seats.seat.seat_arrangements.0.id');
        $booking = $this->postJson('/api/v1/auth/book_a_ride/booking/add', [
            'id' => $w['queue']->id, 'seats' => '['.$seat.']', 'name' => 'W', 'phone' => '0712345678',
            'fromId' => $w['from']->id, 'toId' => $w['to']->id,
        ])->assertOk()->json('booking_id');

        $this->postJson('/api/v1/auth/mpesa/stk', ['booking_id' => $booking, 'phone' => '0798881260'])
            ->assertOk()->assertJsonPath('CheckoutRequestID', 'ws_CO_B_1');

        // Safaricom calls back on the BUS's brand, where the booking is seen.
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), '/processrequest')
            && $r['PartyB'] === 9512052
            && str_contains($r['CallBackURL'], '/api/other/stk/push/response/'));
    }

    #[Test]
    public function a_push_goes_through_the_app_that_registered_the_token(): void
    {
        $user = $this->passenger();

        Context::add('brand', 'other');
        FirebaseToken::create(['firebase_token' => 'tok-other', 'user_id' => $user->id, 'device_id' => 'd1']);
        Context::add('brand', 'komiut');
        FirebaseToken::create(['firebase_token' => 'tok-komiut', 'user_id' => $user->id, 'device_id' => 'd2']);

        // Whoever triggers the push, each phone is reached through its own app.
        $this->assertSame('other', FcmSender::brandOfToken('tok-other'));
        $this->assertSame('komiut', FcmSender::brandOfToken('tok-komiut'));

        // A token from before the column existed keeps the old behaviour.
        FirebaseToken::where('firebase_token', 'tok-komiut')->update(['brand' => null]);
        $this->assertSame('komiut', FcmSender::brandOfToken('tok-komiut'));
        Context::forget('brand');
    }

    #[Test]
    public function brand_still_walls_off_a_caller_who_is_not_a_passenger(): void
    {
        $w = $this->liveOtherBrandBus();
        // A tenantless admin -- not a rider, not a SACCO, not a bank.
        $admin = $this->makeUser();
        $admin->forceFill(['type' => UserType::Admin])->save();
        Sanctum::actingAs($admin->fresh());

        $queues = $this->getJson('/api/v1/auth/book_a_ride/queues')->assertOk()->json('queues');
        $this->assertNotContains($w['queue']->id, array_column($queues, 'id'));
    }

    #[Test]
    public function the_seat_map_is_the_trips_own_bus_and_carries_no_money_fields(): void
    {
        $w = $this->liveOtherBrandBus();
        $w['vehicle']->forceFill(['coop_till' => '01101233137021', 'financier' => 'coop-bank'])->save();
        $elsewhere = $this->makeWorld()['vehicle'];
        Sanctum::actingAs($this->passenger());

        $seats = $this->getJson('/api/v1/auth/book_a_ride/seats?bus_id='.$w['vehicle']->id.'&id='.$w['queue']->id)
            ->assertOk()->json('seats');
        $this->assertSame('KDW 978G', $seats['plate']);
        $this->assertNotEmpty($seats['seat']['seat_arrangements']);
        foreach (['till_number', 'merchant_short_code', 'coop_till', 'ncba_till', 'financier', 'user_id', 'mpesa_payment_setting_id'] as $money) {
            $this->assertArrayNotHasKey($money, $seats);
        }

        // Any other bus id against this trip is not a way to read that bus.
        $this->getJson('/api/v1/auth/book_a_ride/seats?bus_id='.$elsewhere->id.'&id='.$w['queue']->id)->assertNotFound();
    }
}
