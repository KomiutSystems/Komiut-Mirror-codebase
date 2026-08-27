<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Enums\UserType;
use App\Models\Booking;
use App\Models\Queue;
use App\Models\Sacco;
use App\Models\SaccoTerminus;
use App\Models\Seat;
use App\Models\SeatArrangement;
use App\Models\SeatBooking;
use App\Models\Terminus;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;

/**
 * The two things that stood between this platform and its first completed
 * booking, and the proof that they no longer do.
 *
 * Frankfurt has never taken a booking. Not because booking is broken — because
 * two reference tables were empty, and each one fails at a different point:
 *
 *   `seat_arrangements` (0 rows)  → addBooking validates every selected seat
 *                                   with SeatArrangement::find() and refuses:
 *                                   "One of the selected seats does not exist."
 *   a terminus at the route origin → addQueue refuses:
 *                                   "Terminus has a different place from route"
 *                                   so there is no trip to book onto at all.
 *
 * Unlike the rest of this suite, the seat maps here are NOT fabricated. The test
 * runs `legacy:import-seats` against the real export committed at
 * database/legacy/seat_arrangements.json, so what it proves is that the actual
 * production data completes an actual booking — not that a synthetic four-seat
 * layout does.
 */
final class FirstBookingSliceTest extends QueueTestCase
{
    /** Every layout and cell legacy holds, and the one layout that is coherent. */
    private const LEGACY_CELLS = 139;

    private const COHERENT_LAYOUT = 2; // "33-seater": 33 cells for 33 declared seats.

    private function importSeats(array $options = []): int
    {
        return Artisan::call('legacy:import-seats', $options);
    }

    // ---------------------------------------------------------------- seats

    #[Test]
    public function the_legacy_seat_maps_import_with_their_ids_and_names_preserved(): void
    {
        $this->assertSame(0, SeatArrangement::count(), 'precondition: the table starts empty');

        $this->assertSame(0, $this->importSeats());

        $this->assertSame(self::LEGACY_CELLS, SeatArrangement::count());
        $this->assertSame(5, Seat::count());

        // Ids are preserved: seat_bookings.seat_id points at these permanently,
        // and legacy bookings already reference them.
        $this->assertSame(1, (int) SeatArrangement::min('id'));
        $this->assertSame(self::LEGACY_CELLS, (int) SeatArrangement::max('id'));

        // Names carry over verbatim — crews and passengers already know them,
        // and addBooking echoes them back ("Seat 12 already booked").
        $this->assertSame('SEAT 1', SeatArrangement::find(1)->name);
        $this->assertSame(33, SeatArrangement::where('seat_id', self::COHERENT_LAYOUT)->count());
        $this->assertSame(
            ['1', '2', '3'],
            SeatArrangement::where('seat_id', self::COHERENT_LAYOUT)->orderBy('id')->limit(3)->pluck('name')->all(),
        );

        // The hand-drawn geometry survives: the 33-seater's column 3 is the
        // aisle, empty on every row but the full-width back row.
        $aisle = SeatArrangement::where('seat_id', self::COHERENT_LAYOUT)->where('column', 3)->get();
        $this->assertCount(1, $aisle);
        $this->assertSame(9, (int) $aisle->first()->row);
    }

    #[Test]
    public function the_import_reports_the_layouts_that_do_not_match_their_declared_capacity(): void
    {
        $this->importSeats();
        $output = Artisan::output();

        // Three of the five legacy layouts are incoherent and are imported
        // exactly as they are. The report is how that reaches a human.
        $this->assertStringContainsString('MISMATCH', $output);
        $this->assertStringContainsString('do not match their declared capacity', $output);
        $this->assertStringContainsString('business decision', $output);
    }

    #[Test]
    public function the_import_writes_nothing_on_a_dry_run(): void
    {
        $this->assertSame(0, $this->importSeats(['--dry-run' => true]));

        $this->assertSame(0, SeatArrangement::count());
        $this->assertStringContainsString('rolled back', Artisan::output());
    }

    #[Test]
    public function the_import_is_idempotent(): void
    {
        $this->importSeats();
        $this->importSeats();

        $this->assertSame(self::LEGACY_CELLS, SeatArrangement::count());
        $this->assertSame(5, Seat::count());
    }

    #[Test]
    public function the_import_refuses_to_overwrite_seat_maps_it_did_not_write(): void
    {
        $this->importSeats();

        // A seat created through the app after the import — id past the legacy
        // range. Re-importing must not silently reshape a live seat map.
        $layout = Seat::create(['name' => 'Local layout', 'seats' => 2, 'rows' => 2, 'columns' => 1, 'status' => true]);
        SeatArrangement::create(['name' => 'X1', 'row' => 1, 'column' => 1, 'seat_id' => $layout->id, 'status' => true]);

        $this->assertSame(1, $this->importSeats(), 'the second import should refuse');
        $this->assertStringContainsString('created outside this import', Artisan::output());
    }

    #[Test]
    public function two_seats_cannot_occupy_the_same_cell_of_a_layout(): void
    {
        $this->importSeats();
        $seat = SeatArrangement::where('seat_id', self::COHERENT_LAYOUT)->firstOrFail();

        $this->expectException(\Illuminate\Database\QueryException::class);
        SeatArrangement::create([
            'name' => 'duplicate',
            'row' => $seat->row,
            'column' => $seat->column,
            'seat_id' => $seat->seat_id,
            'status' => true,
        ]);
    }

    // -------------------------------------------------------------- termini

    #[Test]
    public function provisioning_creates_a_terminus_at_a_route_origin_and_links_it_to_the_sacco(): void
    {
        $world = $this->worldWithoutTerminus();

        $this->assertSame(0, Terminus::where('place_id', $world['from']->id)->count());

        $this->assertSame(0, Artisan::call('termini:provision', [
            '--sacco' => $world['sacco']->id,
            '--user' => $world['operator']->id,
        ]));

        $terminus = Terminus::where('place_id', $world['from']->id)->firstOrFail();
        $this->assertSame($world['from']->name, $terminus->name);
        $this->assertTrue((bool) $terminus->status);

        $this->assertTrue(
            SaccoTerminus::withoutGlobalScopes()
                ->where('sacco_id', $world['sacco']->id)
                ->where('terminus_id', $terminus->id)
                ->exists()
        );
    }

    #[Test]
    public function provisioning_reuses_a_terminus_that_already_stands_at_that_place(): void
    {
        $world = $this->worldWithoutTerminus();
        $existing = $this->makeTerminus($world['from']);

        Artisan::call('termini:provision', [
            '--sacco' => $world['sacco']->id,
            '--user' => $world['operator']->id,
        ]);

        $this->assertSame(1, Terminus::where('place_id', $world['from']->id)->count());
        $this->assertTrue(
            SaccoTerminus::withoutGlobalScopes()
                ->where('sacco_id', $world['sacco']->id)
                ->where('terminus_id', $existing->id)
                ->exists()
        );
        $this->assertStringContainsString('terminus reused', Artisan::output());
    }

    #[Test]
    public function provisioning_is_idempotent(): void
    {
        $world = $this->worldWithoutTerminus();
        $args = ['--sacco' => $world['sacco']->id, '--user' => $world['operator']->id];

        Artisan::call('termini:provision', $args);
        Artisan::call('termini:provision', $args);

        $this->assertSame(1, Terminus::where('place_id', $world['from']->id)->count());
        $this->assertSame(1, SaccoTerminus::withoutGlobalScopes()->where('sacco_id', $world['sacco']->id)->count());
    }

    #[Test]
    public function provisioning_refuses_to_guess_who_is_attaching_the_terminus(): void
    {
        $world = $this->worldWithoutTerminus();

        // The obvious default — "the only superadmin" — would sign every
        // attachment on the platform with a departed employee's account.
        $this->assertSame(1, Artisan::call('termini:provision', ['--sacco' => $world['sacco']->id]));
        $this->assertStringContainsString('--user=<id> is required', Artisan::output());
        $this->assertSame(0, SaccoTerminus::withoutGlobalScopes()->count());
    }

    #[Test]
    public function provisioning_says_so_when_a_sacco_has_no_routes_to_infer_from(): void
    {
        $sacco = $this->makeSacco();
        $operator = $this->makeOperator();

        $this->assertSame(0, Artisan::call('termini:provision', [
            '--sacco' => $sacco->id,
            '--user' => $operator->id,
        ]));
        $this->assertStringContainsString('no active routes', Artisan::output());
        $this->assertSame(0, SaccoTerminus::withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------- the whole path

    #[Test]
    public function a_passenger_can_book_a_seat_on_an_imported_layout(): void
    {
        // 1. The seat maps arrive.
        $this->importSeats();
        $layout = Seat::findOrFail(self::COHERENT_LAYOUT); // "33-seater" — 85 of NICCO's buses
        $world = $this->worldWithoutTerminus($layout);

        // 2. The SACCO gets a terminus at its route origin.
        Artisan::call('termini:provision', [
            '--sacco' => $world['sacco']->id,
            '--user' => $world['operator']->id,
        ]);
        $terminus = Terminus::where('place_id', $world['from']->id)->firstOrFail();

        // 3. A dispatcher raises the trip through the real endpoint — this is
        //    the call that used to fail on "Terminus has a different place from
        //    route", because no terminus stood at the origin.
        $pending = $this->makeQueueStatus('Pending', 'Pending');
        Sanctum::actingAs($this->makeUser(['Add Queues'], $world['sacco']));

        $this->postJson('/api/auth/queues/add', [
            'id' => 0,
            'vehicle' => $world['vehicle']->id,
            'terminus' => $terminus->id,
            'status' => $pending->id,
            'route' => $world['route']->id,
            'choice' => 0,
            'amount' => 150,
        ])->assertOk()->assertJsonPath('success', 'Queue updated successfully!');

        $queue = Queue::firstOrFail();

        // 4. A passenger opens the seat map. It is no longer an empty grid.
        $passenger = $this->makeUser([], $world['sacco']);
        Sanctum::actingAs($passenger);

        $map = $this->getJson('/api/auth/book_a_ride/seats?bus_id='.$world['vehicle']->id.'&id='.$queue->id)
            ->assertOk()
            ->assertJsonCount(0, 'booked')
            ->json();
        $this->assertCount(33, $map['seats']['seat']['seat_arrangements']);

        // 5. They pick two seats and book. This is the call that used to fail on
        //    "One of the selected seats does not exist."
        $seats = SeatArrangement::where('seat_id', $layout->id)->orderBy('id')->limit(2)->pluck('id');

        $this->postJson('/api/auth/book_a_ride/booking/add', [
            'id' => $queue->id,
            'seats' => '['.$seats->implode(',').']',
            'name' => 'Wanjiku',
            'phone' => '0722123456',
            'fromId' => $world['from']->id,
            'toId' => $world['to']->id,
            'amount' => 9999, // ignored; the server prices the ride
            'payment_method' => 'mpesa',
        ])->assertOk()->assertJsonPath('amount', 150);

        // The first booking this platform has ever completed.
        $booking = Booking::firstOrFail();
        $this->assertSame(2, (int) $booking->passengers);
        $this->assertEqualsCanonicalizing(
            $seats->all(),
            SeatBooking::where('booking_id', $booking->id)->pluck('seat_id')->map(fn ($id) => (int) $id)->all(),
        );

        // 6. And those seats now read as taken on the same map.
        $this->getJson('/api/auth/book_a_ride/seats?bus_id='.$world['vehicle']->id.'&id='.$queue->id)
            ->assertOk()
            ->assertJsonCount(2, 'booked');
    }

    /**
     * The consequence of importing the incoherent layouts, pinned so it cannot
     * arrive unnoticed.
     *
     * Layout 1 "9-seater" carries SEVEN cells for nine declared seats, and 625
     * of the platform's 895 vehicles ride on it. From the moment the import
     * runs, every one of those buses offers a seven-seat map and can sell no
     * more than seven seats. This test does not bless that — it makes the
     * majority-of-the-fleet effect visible in the suite and in review, so the
     * layout question is answered deliberately rather than discovered from a
     * conductor's complaint.
     */
    #[Test]
    public function a_bus_on_the_incomplete_9_seater_layout_can_only_ever_sell_seven_seats(): void
    {
        $this->importSeats();
        $layout = Seat::findOrFail(1); // "9-seater": 9 declared, 7 cells.

        $this->assertSame(9, (int) $layout->seats, 'the header still claims nine');
        $this->assertSame(7, SeatArrangement::where('seat_id', 1)->count(), 'the map only holds seven');

        $world = $this->worldWithoutTerminus($layout);
        Artisan::call('termini:provision', ['--sacco' => $world['sacco']->id, '--user' => $world['operator']->id]);
        $terminus = Terminus::where('place_id', $world['from']->id)->firstOrFail();
        $pending = $this->makeQueueStatus('Pending', 'Pending');
        $queue = $this->makeQueue($world['vehicle'], $terminus, $world['route'], $pending, $world['operator']);

        Sanctum::actingAs($this->makeUser([], $world['sacco']));

        // The passenger is offered seven seats, not nine.
        $map = $this->getJson('/api/auth/book_a_ride/seats?bus_id='.$world['vehicle']->id.'&id='.$queue->id)
            ->assertOk()->json();
        $this->assertCount(7, $map['seats']['seat']['seat_arrangements']);

        // And the two seats the bus declares but has no map for cannot be
        // reached by posting a neighbouring layout's ids instead.
        $foreign = SeatArrangement::where('seat_id', self::COHERENT_LAYOUT)->orderBy('id')->firstOrFail();
        $this->postJson('/api/auth/book_a_ride/booking/add', [
            'id' => $queue->id,
            'seats' => (string) $foreign->id,
            'name' => 'Wanjiku',
            'phone' => '0722123456',
        ])->assertStatus(400)->assertJsonPath('error', 'That seat is not on this vehicle. Reload the seat map and pick again.');

        $this->assertSame(0, Booking::count());
    }

    /**
     * Checking only that a seat id EXISTS lets a passenger post any id in the
     * table. Unreachable while seat_arrangements was empty; armed the moment it
     * is imported, which is why the check lands in the same change.
     */
    #[Test]
    public function a_seat_from_another_layout_cannot_be_booked_on_this_bus(): void
    {
        $this->importSeats();
        $layout = Seat::findOrFail(self::COHERENT_LAYOUT);
        $world = $this->worldWithoutTerminus($layout);
        Artisan::call('termini:provision', ['--sacco' => $world['sacco']->id, '--user' => $world['operator']->id]);
        $terminus = Terminus::where('place_id', $world['from']->id)->firstOrFail();
        $pending = $this->makeQueueStatus('Pending', 'Pending');
        $queue = $this->makeQueue($world['vehicle'], $terminus, $world['route'], $pending, $world['operator']);

        // A cell of the 51-seater, on a bus that is a 33-seater.
        $foreign = SeatArrangement::where('seat_id', 4)->orderBy('id')->firstOrFail();
        $mine = SeatArrangement::where('seat_id', $layout->id)->orderBy('id')->firstOrFail();

        Sanctum::actingAs($this->makeUser([], $world['sacco']));
        $this->postJson('/api/auth/book_a_ride/booking/add', [
            'id' => $queue->id,
            'seats' => '['.$mine->id.','.$foreign->id.']',
            'name' => 'Wanjiku',
            'phone' => '0722123456',
        ])->assertStatus(400)->assertJsonPath('error', 'That seat is not on this vehicle. Reload the seat map and pick again.');

        // Refused whole — not partially written.
        $this->assertSame(0, Booking::count());
        $this->assertSame(0, SeatBooking::count());
    }

    #[Test]
    public function the_same_seat_cannot_be_sold_twice_on_one_segment(): void
    {
        $this->importSeats();
        $layout = Seat::findOrFail(self::COHERENT_LAYOUT);
        $world = $this->worldWithoutTerminus($layout);
        Artisan::call('termini:provision', ['--sacco' => $world['sacco']->id, '--user' => $world['operator']->id]);
        $terminus = Terminus::where('place_id', $world['from']->id)->firstOrFail();

        $pending = $this->makeQueueStatus('Pending', 'Pending');
        $queue = $this->makeQueue($world['vehicle'], $terminus, $world['route'], $pending, $world['operator']);
        $seat = SeatArrangement::where('seat_id', $layout->id)->orderBy('id')->firstOrFail();

        $payload = [
            'id' => $queue->id,
            'seats' => (string) $seat->id,
            'name' => 'Wanjiku',
            'phone' => '0722123456',
            'fromId' => $world['from']->id,
            'toId' => $world['to']->id,
        ];

        Sanctum::actingAs($this->makeUser([], $world['sacco']));
        $this->postJson('/api/auth/book_a_ride/booking/add', $payload)->assertOk();

        Sanctum::actingAs($this->makeUser([], $world['sacco']));
        $this->postJson('/api/auth/book_a_ride/booking/add', $payload)
            ->assertStatus(400)
            ->assertJsonPath('error', 'Seat '.$seat->name.' already booked. Try a different seat!');
    }

    // --------------------------------------------------------------- world

    /**
     * The graph a SACCO really has in Frankfurt: routes, stages and a flat fare,
     * but NO terminus at the origin and no sacco_termini link — the state
     * `termini:provision` exists to resolve.
     *
     * @return array{sacco: Sacco, operator: User, from: \App\Models\Place, to: \App\Models\Place, route: \App\Models\Route, vehicle: \App\Models\Vehicle}
     */
    private function worldWithoutTerminus(?Seat $layout = null): array
    {
        $sacco = $this->makeSacco();
        $operator = $this->makeOperator();
        $owner = $this->makeUser([], $sacco);

        $from = $this->makePlace('Nairobi CBD '.$this->nextSequence());
        $to = $this->makePlace('Thika Main Stage '.$this->nextSequence());
        $route = $this->makeRoute($from, $to);
        $this->makeSaccoRoute($sacco, $route, $owner, 150);
        $this->makeRouteStage($route, $from, 0);
        $this->makeRouteStage($route, $to, 40.9627);

        $vehicle = $this->makeVehicle($sacco, $owner, $layout ?? $this->makeSeat());

        return compact('sacco', 'operator', 'from', 'to', 'route', 'vehicle');
    }

    /** The person recorded as attaching a terminus to a SACCO. */
    private function makeOperator(): User
    {
        $user = $this->makeUser();
        DB::table('users')->where('id', $user->id)->update(['type' => UserType::Superadmin->value]);

        return $user->refresh();
    }
}
