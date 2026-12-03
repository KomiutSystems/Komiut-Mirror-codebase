<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleLocation;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/**
 * The live-map read. The point of interest is not that it returns positions —
 * it is that a SACCO admin cannot reach another SACCO's fleet, including by
 * naming their vehicle ids directly.
 */
final class VehicleLocationsReadTest extends QueueTestCase
{
    /** @return array{0: User, 1: Vehicle, 2: Vehicle} */
    private function twoSaccosWithPositions(): array
    {
        $seat = $this->makeSeat();

        $mine = $this->makeSacco();
        $myAdmin = $this->makeUser([], $mine);
        $myVehicle = $this->makeVehicle($mine, $myAdmin, $seat);

        $theirs = $this->makeSacco();
        $theirOwner = $this->makeUser([], $theirs);
        $theirVehicle = $this->makeVehicle($theirs, $theirOwner, $seat);

        foreach ([$myVehicle, $theirVehicle] as $vehicle) {
            VehicleLocation::withoutGlobalScopes()->create([
                'vehicle_id' => $vehicle->id,
                'latitude' => -1.2921,
                'longitude' => 36.8219,
                'heading' => 90,
                'broadcasting' => true,
                'recorded_at' => now(),
            ]);
        }

        return [$myAdmin, $myVehicle, $theirVehicle];
    }

    #[Test]
    public function it_returns_only_the_callers_sacco_fleet(): void
    {
        [$admin, $mine, $theirs] = $this->twoSaccosWithPositions();
        Sanctum::actingAs($admin);

        $ids = collect($this->getJson('/api/v1/auth/vehicle_locations')->assertOk()->json('data'))
            ->pluck('vehicle_id');

        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id), 'Another SACCO\'s vehicle must never appear.');
    }

    #[Test]
    public function naming_another_saccos_vehicle_id_does_not_widen_the_scope(): void
    {
        // The filter narrows an already-scoped set. If it were applied before
        // scoping, this request would leak a competitor's live positions.
        [$admin, , $theirs] = $this->twoSaccosWithPositions();
        Sanctum::actingAs($admin);

        $data = $this->getJson('/api/v1/auth/vehicle_locations?vehicle_ids='.$theirs->id)
            ->assertOk()
            ->json('data');

        $this->assertSame([], $data, 'Asking for another SACCO\'s vehicle must return nothing, not their position.');
    }

    #[Test]
    public function it_reports_position_fields_and_a_poll_cursor(): void
    {
        [$admin, $mine] = $this->twoSaccosWithPositions();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/auth/vehicle_locations')->assertOk();
        $row = collect($response->json('data'))->firstWhere('vehicle_id', $mine->id);

        $this->assertSame($mine->plate, $row['plate']);
        $this->assertEqualsWithDelta(-1.2921, $row['latitude'], 0.0001);
        $this->assertEqualsWithDelta(36.8219, $row['longitude'], 0.0001);
        $this->assertSame(90, $row['heading']);
        $this->assertTrue($row['broadcasting']);
        $this->assertNotNull($row['recorded_at']);
        $this->assertNotNull($response->json('polled_at'), 'The map needs a cursor for its next poll.');
    }

    #[Test]
    public function stale_positions_are_excluded_by_default(): void
    {
        [$admin, $mine] = $this->twoSaccosWithPositions();
        VehicleLocation::withoutGlobalScopes()
            ->where('vehicle_id', $mine->id)
            ->update(['recorded_at' => now()->subHours(3)]);

        Sanctum::actingAs($admin);

        $fresh = $this->getJson('/api/v1/auth/vehicle_locations')->assertOk()->json('data');
        $this->assertSame([], $fresh, 'A 3-hour-old position is misleading on a live map.');

        $widened = $this->getJson('/api/v1/auth/vehicle_locations?max_age_minutes=240')->assertOk()->json('data');
        $this->assertCount(1, $widened, 'A widened window should surface it again.');
    }

    #[Test]
    public function since_returns_only_what_moved_after_the_cursor(): void
    {
        [$admin, $mine] = $this->twoSaccosWithPositions();
        Sanctum::actingAs($admin);

        // Rows inside the live window are re-sent on every poll (their
        // live/bookable verdict ages), so the cursor has to clear it.
        $future = now()->addMinutes(3)->toIso8601String();
        $this->assertSame([], $this->getJson('/api/v1/auth/vehicle_locations?since='.urlencode($future))
            ->assertOk()->json('data'));

        $past = now()->subMinutes(5)->toIso8601String();
        $this->assertCount(1, $this->getJson('/api/v1/auth/vehicle_locations?since='.urlencode($past))
            ->assertOk()->json('data'));
    }

    #[Test]
    public function an_unparseable_since_is_rejected(): void
    {
        [$admin] = $this->twoSaccosWithPositions();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/auth/vehicle_locations?since=not-a-date')->assertStatus(422);
    }

    #[Test]
    public function an_unauthenticated_request_is_refused_not_crashed(): void
    {
        // The bug this exists to prevent: the route was registered in a group
        // carrying ResolveBrand and CheckAPIUserStatus but NOT auth:sanctum, so
        // an anonymous request reached the controller body and died on a null
        // user with a 500. Every other test here calls actingAs first, so none
        // of them could catch it.
        //
        // A 500 also means the request got past the point where a SACCO would
        // have scoped the fleet -- this asserts the door is shut, not just that
        // the error message changed.
        $this->getJson('/api/v1/auth/vehicle_locations')->assertStatus(401);
    }
}
