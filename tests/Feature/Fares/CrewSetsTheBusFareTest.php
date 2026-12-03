<?php

declare(strict_types=1);

namespace Tests\Feature\Fares;

use App\Enums\UserType;
use App\Models\Booking;
use App\Models\BusFareChange;
use App\Models\RouteFare;
use App\Models\SaccoRoute;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleUser;
use App\Services\Fares\FareResolver;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * The crew price their own bus (2026-12-03): until reset, no cap, every change
 * logged. The whole-route fare scales every leg; a leg can be priced alone.
 * Whatever the passenger is quoted for that bus is what they are charged.
 */
final class CrewSetsTheBusFareTest extends QueueTestCase
{
    private const FARES = '/api/v1/auth/driver/fares';

    /** SACCO prices: whole route 200, origin to the middle stop 100. */
    private function world(): array
    {
        $active = $this->makeQueueStatus('Active', 'Active');
        $w = $this->makeWorld();
        $w['mid'] = $this->makePlace('Ruiru '.$this->nextSequence());
        $this->makeRouteStage($w['route'], $w['mid'], 20);
        $this->makeRouteFare($w['sacco'], $w['route'], $w['from'], $w['mid'], 100);
        $w['run'] = $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $active, $w['owner']);
        $this->pingFrom($w['vehicle'], $w['run']);

        return $w;
    }

    private function crew(array $w, ?Vehicle $bus = null): User
    {
        $u = $this->makeUser([], $w['sacco']);
        $u->forceFill(['type' => UserType::Driver])->save();
        VehicleUser::create([
            'user_id' => $u->id, 'vehicle_id' => ($bus ?? $w['vehicle'])->id,
            'sacco_id' => $w['sacco']->id, 'status' => true, 'start_date' => now(),
        ]);

        return $u;
    }

    private function passenger(): User
    {
        $u = $this->makeUser();
        $u->forceFill(['type' => UserType::Passenger])->save();

        return $u;
    }

    private function fare(array $w, $from, $to, ?Vehicle $bus = null): array
    {
        $q = http_build_query(array_filter([
            'sacco_id' => $w['sacco']->id, 'route_id' => $w['route']->id,
            'from_id' => $from->id, 'to_id' => $to->id, 'vehicle_id' => $bus?->id,
        ]));

        return $this->getJson('/api/v1/auth/book_a_ride/fare?'.$q)->assertOk()->json('fare');
    }

    #[Test]
    public function the_whole_route_fare_moves_every_leg_by_the_same_proportion(): void
    {
        $w = $this->world();
        Sanctum::actingAs($this->crew($w));

        $sheet = $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertOk();
        $this->assertSame(300.0, (float) $sheet->json('whole_route.amount'));
        $this->assertSame(200.0, (float) $sheet->json('whole_route.usual'));
        $this->assertTrue($sheet->json('whole_route.set_by_crew'));

        Sanctum::actingAs($this->passenger());
        $whole = $this->fare($w, $w['from'], $w['to'], $w['vehicle']);
        $this->assertSame([300.0, 200.0, true], [(float) $whole['amount'], (float) $whole['usual'], $whole['set_by_crew']]);
        // 100 x 300/200
        $this->assertSame(150.0, (float) $this->fare($w, $w['from'], $w['mid'], $w['vehicle'])['amount']);

        // And that is what booking charges, per seat.
        $this->postJson('/api/v1/auth/book_a_ride/booking/add', [
            'id' => $w['run']->id, 'passengers' => 2, 'name' => 'Wanjiru', 'phone' => '0722123456',
            'fromId' => $w['from']->id, 'toId' => $w['mid']->id,
        ])->assertOk()->assertJsonPath('amount', 300);
    }

    #[Test]
    public function a_leg_priced_on_its_own_beats_the_scaling(): void
    {
        $w = $this->world();
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertOk();
        $sheet = $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 120, 'from_id' => $w['from']->id, 'to_id' => $w['mid']->id])->assertOk();

        $leg = collect($sheet->json('legs'))->first(fn ($l) => $l['from']['id'] === $w['from']->id && $l['to']['id'] === $w['mid']->id);
        $this->assertSame([120.0, 100.0, 120.0], [(float) $leg['amount'], (float) $leg['usual'], (float) $leg['crew']]);

        Sanctum::actingAs($this->passenger());
        $this->assertSame(120.0, (float) $this->fare($w, $w['from'], $w['mid'], $w['vehicle'])['amount']);
        $this->assertSame(300.0, (float) $this->fare($w, $w['from'], $w['to'], $w['vehicle'])['amount']);
    }

    #[Test]
    public function only_that_bus_changes_and_the_sacco_fare_stands_without_a_bus(): void
    {
        $w = $this->world();
        $other = $this->makeVehicle($w['sacco'], $w['owner'], $w['seat']);
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertOk();

        Sanctum::actingAs($this->passenger());
        $this->assertSame(200.0, (float) $this->fare($w, $w['from'], $w['to'], $other)['amount']);
        $this->assertFalse($this->fare($w, $w['from'], $w['to'], $other)['set_by_crew']);
        $this->assertSame(200.0, (float) $this->fare($w, $w['from'], $w['to'])['amount']);
    }

    #[Test]
    public function the_trip_list_shows_each_bus_at_its_own_price(): void
    {
        $w = $this->world();
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 250])->assertOk();

        Sanctum::actingAs($this->passenger());
        $row = collect($this->getJson('/api/v1/auth/book_a_ride/queues')->assertOk()->json('queues'))->firstWhere('id', $w['run']->id);
        $this->assertSame(250.0, (float) $row['fare']['amount']);
        $this->assertSame(200.0, (float) $row['fare']['usual']);
        $this->assertTrue($row['fare']['set_by_crew']);
    }

    #[Test]
    public function a_booking_already_made_keeps_its_price(): void
    {
        $w = $this->world();
        Sanctum::actingAs($this->passenger());
        $id = $this->postJson('/api/v1/auth/book_a_ride/booking/add', [
            'id' => $w['run']->id, 'passengers' => 1, 'name' => 'Otieno', 'phone' => '0722123456',
        ])->assertOk()->json('booking_id');

        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 400])->assertOk();

        $this->assertSame(200.0, (float) Booking::withoutGlobalScopes()->find($id)->amount);
    }

    #[Test]
    public function the_crew_resets_and_every_change_is_logged(): void
    {
        $w = $this->world();
        $driver = $this->crew($w);
        Sanctum::actingAs($driver);
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertOk();
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 350])->assertOk();
        $this->deleteJson(self::FARES, ['route_id' => $w['route']->id])->assertOk()
            ->assertJsonPath('whole_route.amount', 200)->assertJsonPath('whole_route.set_by_crew', false);

        $log = BusFareChange::query()->orderBy('id')->get()->map(fn ($c) => [$c->old_amount, $c->new_amount, (int) $c->user_id])->all();
        $this->assertSame([[null, 300.0, $driver->id], [300.0, 350.0, $driver->id], [350.0, null, $driver->id]], $log);
    }

    #[Test]
    public function the_sacco_sees_the_changes_and_puts_the_bus_back(): void
    {
        $w = $this->world();
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertOk();

        $admin = $this->makeUser(['View Fares', 'Edit Fares'], $w['sacco']);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/auth/saccos/bus-fares')->assertOk()
            ->assertJsonPath('fares.0.vehicle.plate', $w['vehicle']->plate)
            ->assertJsonPath('fares.0.amount', 300);
        $this->getJson('/api/v1/auth/saccos/bus-fares/changes')->assertOk()
            ->assertJsonPath('changes.0.new_amount', 300)->assertJsonPath('total', 1);

        $this->postJson('/api/v1/auth/saccos/bus-fares/reset', ['vehicle_id' => $w['vehicle']->id])->assertOk()->assertJsonPath('reset', 1);

        Sanctum::actingAs($this->passenger());
        $this->assertSame(200.0, (float) $this->fare($w, $w['from'], $w['to'], $w['vehicle'])['amount']);

        // Another SACCO's admin cannot see or touch it.
        $stranger = $this->makeUser(['View Fares', 'Edit Fares'], $this->makeSacco());
        Sanctum::actingAs($stranger);
        $this->postJson('/api/v1/auth/saccos/bus-fares/reset', ['vehicle_id' => $w['vehicle']->id])->assertNotFound();
        $this->getJson('/api/v1/auth/saccos/bus-fares/changes')->assertOk()->assertJsonPath('total', 0);
    }

    #[Test]
    public function only_the_crew_on_their_own_routes(): void
    {
        $w = $this->world();

        // An owner holds an assignment too, but is not crew.
        $owner = $this->makeUser([], $w['sacco']);
        $owner->forceFill(['type' => UserType::Admin])->save();
        VehicleUser::create(['user_id' => $owner->id, 'vehicle_id' => $w['vehicle']->id, 'sacco_id' => $w['sacco']->id, 'status' => true, 'start_date' => now()]);
        Sanctum::actingAs($owner);
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertForbidden();

        // Another SACCO's route.
        $elsewhere = $this->makeWorld();
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $elsewhere['route']->id, 'amount' => 300])->assertNotFound();

        // A leg run backwards.
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 50, 'from_id' => $w['mid']->id, 'to_id' => $w['from']->id])->assertStatus(422);

        $this->assertSame(0, BusFareChange::query()->count());
    }

    #[Test]
    public function the_driver_route_list_shows_the_buses_own_fare(): void
    {
        $w = $this->world();
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 260])->assertOk();

        $route = collect($this->getJson('/api/v1/auth/driver/routes')->assertOk()->json('routes'))->firstWhere('id', $w['route']->id);
        $this->assertSame([260.0, 200.0], [(float) $route['fare'], (float) $route['usual_fare']]);
    }

    #[Test]
    public function a_leg_the_sacco_priced_keeps_its_price_when_the_sacco_has_no_whole_route_fare(): void
    {
        $w = $this->world();
        SaccoRoute::withoutGlobalScopes()->where('route_id', $w['route']->id)->update(['amount' => 0]);
        app(FareResolver::class)->forget($w['sacco']->id, $w['route']->id);
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertOk();

        Sanctum::actingAs($this->passenger());
        $this->assertSame(100.0, (float) $this->fare($w, $w['from'], $w['mid'], $w['vehicle'])['amount']);
        $this->assertSame(300.0, (float) $this->fare($w, $w['from'], $w['to'], $w['vehicle'])['amount']);
    }

    #[Test]
    public function a_free_leg_stays_free_and_the_sacco_fare_typed_back_moves_nothing(): void
    {
        $w = $this->world();
        $free = $this->makePlace('Free '.$this->nextSequence());
        $this->makeRouteStage($w['route'], $free, 10);
        $this->makeRouteFare($w['sacco'], $w['route'], $w['from'], $free, 0);
        RouteFare::withoutGlobalScopes()->where('to_place_id', $w['mid']->id)->update(['amount' => 45]);
        app(FareResolver::class)->forget($w['sacco']->id, $w['route']->id);
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 400])->assertOk();

        Sanctum::actingAs($this->passenger());
        $this->assertSame(0.0, (float) $this->fare($w, $w['from'], $free, $w['vehicle'])['amount']);

        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 200])->assertOk();
        Sanctum::actingAs($this->passenger());
        $this->assertSame(45.0, (float) $this->fare($w, $w['from'], $w['mid'], $w['vehicle'])['amount']);
    }

    #[Test]
    public function a_quote_without_the_bus_says_it_may_vary_and_a_changed_fare_is_not_charged(): void
    {
        $w = $this->world();
        Sanctum::actingAs($this->crew($w));
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 300])->assertOk();
        $this->putJson(self::FARES, ['route_id' => $w['route']->id, 'amount' => 250.5])->assertStatus(400);

        Sanctum::actingAs($this->passenger());
        $this->assertTrue($this->fare($w, $w['from'], $w['to'])['may_vary_by_bus']);
        $this->assertFalse($this->fare($w, $w['from'], $w['to'], $w['vehicle'])['may_vary_by_bus']);

        $stranger = $this->makeWorld()['vehicle'];
        $this->getJson('/api/v1/auth/book_a_ride/fare?'.http_build_query([
            'sacco_id' => $w['sacco']->id, 'route_id' => $w['route']->id, 'vehicle_id' => $stranger->id,
        ]))->assertStatus(422);

        // Shown 200 (the SACCO's), the bus now charges 300: refused, not charged.
        $this->postJson('/api/v1/auth/book_a_ride/booking/add', [
            'id' => $w['run']->id, 'passengers' => 1, 'name' => 'Akinyi', 'phone' => '0722123456', 'expected_fare' => 200,
        ])->assertStatus(409)->assertJsonPath('reason', 'fare_changed')->assertJsonPath('fare', 300);
        $this->assertSame(0, Booking::withoutGlobalScopes()->where('queue_id', $w['run']->id)->count());

        $this->postJson('/api/v1/auth/book_a_ride/booking/add', [
            'id' => $w['run']->id, 'passengers' => 1, 'name' => 'Akinyi', 'phone' => '0722123456', 'expected_fare' => 300,
        ])->assertOk()->assertJsonPath('amount', 300);
    }
}
