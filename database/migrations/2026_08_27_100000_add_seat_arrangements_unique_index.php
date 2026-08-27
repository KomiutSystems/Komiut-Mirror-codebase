<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One physical seat per cell of a layout.
 *
 * `seat_arrangements` has never had a constraint beyond its primary key, and it
 * is about to receive its first rows — the legacy seat maps, via
 * `legacy:import-seats`. Two rows at the same (seat_id, row, column) would draw
 * two seats on top of each other in the seat map and let the same physical seat
 * be sold twice, which no downstream check would catch: SegmentSeatAvailability
 * reasons about seat *ids*, and two ids at one position are two different seats
 * as far as it can tell.
 *
 * Added now, while the table is empty, because that is the only moment it can be
 * added without first resolving collisions. `seat_bookings.seat_id` points at
 * these ids permanently and there are no database backups, so the ids written by
 * the first import are the ids forever — this is the guard that keeps a second,
 * careless import from doubling them up.
 *
 * The legacy export satisfies this already: all 139 rows are unique on
 * (seat_id, row, column) — verified against the source before writing it.
 *
 * Reversible: dropping an index loses nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_arrangements', function (Blueprint $table) {
            $table->unique(['seat_id', 'row', 'column'], 'seat_arrangements_seat_row_column_unique');
        });
    }

    public function down(): void
    {
        Schema::table('seat_arrangements', function (Blueprint $table) {
            $table->dropUnique('seat_arrangements_seat_row_column_unique');
        });
    }
};
