<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Models\Queue;
use App\Models\Sacco;
use App\Models\VehicleLocation;
use App\Models\VehicleUser;
use App\Services\Location\VehicleLocationService;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * The dashboard map says, per bus, whether it is live and whether a passenger
 * can book it -- by the same rule as the passenger list, so an operator who
 * sees a bus on the map also sees why passengers cannot (2026-12-03).
 */
final class MapSaysWhetherBookableTest extends QueueTestCase
{
    private const MAP = '/api/v1/auth/vehicle_locations';

    private function rowFor(int $vehicleId): array
    {
        $row = collect($this->getJson(self::MAP)->assertOk()->json('data'))->firstWhere('vehicle_id', $vehicleId);
        $this->assertNotNull($row, 'The bus should be on the map.');

        return $row;
    }

    #[Test]
    public function live_on_a_route_is_bookable(): void
    {
        $w = $this->makeWorld();
        $run = $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $this->makeQueueStatus('Active', 'Active'), $w['owner']);
        $this->pingFrom($w['vehicle'], $run);
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $row = $this->rowFor($w['vehicle']->id);
        $this->assertTrue($row['live']);
        $this->assertTrue($row['bookable']);
        $this->assertNull($row['reason']);
    }

    #[Test]
    public function a_pending_run_is_bookable_too(): void
    {
        $w = $this->makeWorld();
        $run = $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $this->makeQueueStatus('Pending', 'Pending'), $w['owner']);
        $this->pingFrom($w['vehicle'], $run);
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $this->assertTrue($this->rowFor($w['vehicle']->id)['bookable']);
    }

    #[Test]
    public function on_the_map_with_no_route_is_live_but_not_bookable(): void
    {
        // The case behind "I can see it, my passengers can't".
        $w = $this->makeWorld();
        $this->pingFrom($w['vehicle']);
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $row = $this->rowFor($w['vehicle']->id);
        $this->assertTrue($row['live']);
        $this->assertFalse($row['bookable']);
        $this->assertSame('no_route', $row['reason']);
    }

    #[Test]
    public function a_stage_queue_or_a_finished_run_is_not_a_route(): void
    {
        $w = $this->makeWorld();
        $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $this->makeQueueStatus('Active', 'Active'), $w['owner'], 'QN-1', Queue::KIND_STAGE);
        $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $this->makeQueueStatus('Completed', 'Completed'), $w['owner'], 'QN-2');
        $this->pingFrom($w['vehicle']);
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $this->assertSame('no_route', $this->rowFor($w['vehicle']->id)['reason']);
    }

    #[Test]
    public function a_fix_past_the_window_is_stale_but_still_on_the_map(): void
    {
        $w = $this->makeWorld();
        $run = $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $this->makeQueueStatus('Active', 'Active'), $w['owner']);
        $this->pingFrom($w['vehicle'], $run, 121);
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $row = $this->rowFor($w['vehicle']->id);
        $this->assertFalse($row['live']);
        $this->assertFalse($row['bookable']);
        $this->assertSame('stale_fix', $row['reason']);
    }

    #[Test]
    public function a_bus_that_stopped_broadcasting_is_offline(): void
    {
        $w = $this->makeWorld();
        $run = $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $this->makeQueueStatus('Active', 'Active'), $w['owner']);
        $this->pingFrom($w['vehicle'], $run);
        VehicleLocation::withoutGlobalScopes()->where('vehicle_id', $w['vehicle']->id)->update(['broadcasting' => false]);
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $row = $this->rowFor($w['vehicle']->id);
        $this->assertFalse($row['live']);
        $this->assertFalse($row['bookable']);
        $this->assertSame('offline', $row['reason']);
    }

    #[Test]
    public function a_school_bus_live_on_its_route_is_never_bookable(): void
    {
        $w = $this->makeWorld();
        $w['sacco']->forceFill(['kind' => Sacco::KIND_SCHOOL])->save();
        $run = $this->makeQueue($w['vehicle'], $w['terminus'], $w['route'], $this->makeQueueStatus('Active', 'Active'), $w['owner']);
        $this->pingFrom($w['vehicle'], $run);
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $row = $this->rowFor($w['vehicle']->id);
        $this->assertTrue($row['live']);
        $this->assertFalse($row['bookable']);
        $this->assertSame('school_bus', $row['reason']);
    }

    #[Test]
    public function a_map_polling_with_since_hears_when_a_bus_goes_stale_or_stops(): void
    {
        $active = $this->makeQueueStatus('Active', 'Active');
        $w = $this->makeWorld();
        $quiet = $w['vehicle'];
        $stopping = $this->makeVehicle($w['sacco'], $w['owner'], $w['seat']);
        foreach ([$quiet, $stopping] as $n => $bus) {
            $this->pingFrom($bus, $this->makeQueue($bus, $w['terminus'], $w['route'], $active, $w['owner'], 'QN-'.$n));
        }
        Sanctum::actingAs($this->makeUser([], $w['sacco']));

        $since = $this->getJson(self::MAP)->assertOk()->json('polled_at');

        // One phone goes quiet past the window; the other driver taps stop.
        $this->travel(5)->seconds();
        app(VehicleLocationService::class)->stop($stopping->id);
        $this->travel(125)->seconds();

        $rows = collect($this->getJson(self::MAP.'?since='.urlencode($since))->assertOk()->json('data'))->keyBy('vehicle_id');
        $this->assertSame('stale_fix', $rows[$quiet->id]['reason'] ?? 'not re-sent');
        $this->assertSame('offline', $rows[$stopping->id]['reason'] ?? 'not re-sent');
    }

    #[Test]
    public function the_ping_sees_a_bus_become_a_school_bus_at_once(): void
    {
        // The ping used a ten-minute cache nobody cleared; the map and the
        // list read the database. Now all three do.
        $this->makeQueueStatus('Active', 'Active');
        $w = $this->makeWorld();
        $driver = $this->makeUser([], $w['sacco']);
        VehicleUser::create([
            'user_id' => $driver->id, 'vehicle_id' => $w['vehicle']->id,
            'sacco_id' => $w['sacco']->id, 'status' => true, 'start_date' => now(),
        ]);
        Sanctum::actingAs($driver);
        $ping = ['latitude' => -1.2, 'longitude' => 36.9, 'route_id' => $w['route']->id];

        $this->postJson('/api/v1/auth/book_a_ride/location', $ping)->assertStatus(202)->assertJsonPath('bookable', true);

        $w['sacco']->forceFill(['kind' => Sacco::KIND_SCHOOL])->save();

        $this->postJson('/api/v1/auth/book_a_ride/location', $ping)->assertStatus(202)
            ->assertJsonPath('bookable', false)->assertJsonPath('reason', 'school_bus');
    }

    #[Test]
    public function the_map_and_the_passenger_list_agree_bus_for_bus(): void
    {
        $active = $this->makeQueueStatus('Active', 'Active');
        $w = $this->makeWorld();
        $fleet = [$w['vehicle']];
        for ($i = 0; $i < 4; $i++) {
            $fleet[] = $this->makeVehicle($w['sacco'], $w['owner'], $w['seat']);
        }
        [$onRoute, $noRoute, $stale, $stopped, $secondOnRoute] = $fleet;

        foreach ([$onRoute, $stale, $stopped, $secondOnRoute] as $n => $bus) {
            $run = $this->makeQueue($bus, $w['terminus'], $w['route'], $active, $w['owner'], 'QN-'.$n);
            $this->pingFrom($bus, $run, $bus->is($stale) ? 300 : 0);
        }
        $this->pingFrom($noRoute);
        VehicleLocation::withoutGlobalScopes()->where('vehicle_id', $stopped->id)->update(['broadcasting' => false]);

        Sanctum::actingAs($this->makeUser([], $w['sacco']));
        $map = collect($this->getJson(self::MAP)->assertOk()->json('data'));
        $this->assertCount(5, $map);
        $bookableOnMap = $map->where('bookable', true)->pluck('vehicle_id')->sort()->values()->all();

        Sanctum::actingAs($this->makeUser());
        $listed = collect($this->getJson('/api/v1/auth/book_a_ride/queues')->assertOk()->json('queues'))
            ->pluck('vehicle_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        $expected = collect([$onRoute->id, $secondOnRoute->id])->sort()->values()->all();
        $this->assertSame($expected, $bookableOnMap);
        $this->assertSame($expected, $listed);
    }
}
