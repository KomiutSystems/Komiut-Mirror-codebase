<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import the seat maps — `seat_arrangements` — from the legacy Mumbai database.
 *
 * `seat_arrangements` holds one row per physical seat of a layout: its name, its
 * (row, column) on the seat map, and the `seats` layout it belongs to. Those row
 * ids are what a passenger picks, what `GET book_a_ride/seats` returns, and what
 * `seat_bookings.seat_id` stores. The table is EMPTY in Frankfurt, and
 * `addBooking` validates every selected seat with `SeatArrangement::find()` —
 * so with no rows, every booking fails on "One of the selected seats does not
 * exist." before it can write anything. This import is what ends that.
 *
 * The maps are IMPORTED, not generated. Legacy holds 139 real rows that were
 * drawn by hand — the aisle column, the door gap, the full-width back row — and
 * 1,458 legacy bookings already reference them through `seat_bookings`. Which
 * cells a layout omits is not derivable from (seats, rows, columns): a
 * "33-seater" is 9x5 = 45 cells with an aisle down column 3 and two gaps for the
 * door, and no arithmetic recovers that. Generating cells would invent seat
 * names no SACCO recognises and collide with ids that are meant to be preserved.
 *
 * Legacy primary keys are PRESERVED, per the migration rule the other
 * legacy:import-* commands follow. Postgres sequences are re-synced afterwards,
 * or the next seat created through the app collides with an imported id.
 *
 * Layout headers (`seats`) are inserted ONLY when missing and are never updated.
 * All five already exist in Frankfurt with identical values; leaving them alone
 * means this command can never silently rewrite a layout's declared capacity.
 *
 * THREE OF THE FIVE LEGACY LAYOUTS ARE INCOHERENT, and they are imported exactly
 * as they are, then reported. They are not this command's decision to make:
 *
 *   layout 1 "9-seater"   7 cells for 9 declared seats   (625 vehicles ride on it)
 *   layout 3 "45-Seater"  51 cells across 11 rows        — that is a 51-seater map
 *   layout 4 "51-seater"  45 cells across 10 rows        — that is a 45-seater map
 *   layout 5 "14-Seater"  3 cells for 14 declared seats  (abandoned half-finished)
 *
 * Layouts 3 and 4 look swapped, but "swapped" could mean the cells are attached
 * to the wrong header OR that the headers are misnamed, and dozens of real buses
 * ride on each answer. A flag that silently rewrote which physical bus a
 * passenger is buying a seat on would be a business decision wearing a CLI
 * argument. The coherence report at the end of every run is the decision memo;
 * fixing it is a deliberate, separate act.
 *
 * Layout 2 "33-seater" IS complete and coherent — 33 cells, 33 declared seats —
 * and 85 of NICCO's vehicles ride on it. That alone unblocks the first booking.
 *
 * Idempotent: re-running matches on id and updates in place rather than
 * duplicating. Safe to rehearse.
 */
class ImportLegacySeatArrangements extends Command
{
    protected $signature = 'legacy:import-seats
        {--file= : Path to the JSON export (default: database/legacy/seat_arrangements.json)}
        {--dry-run : Report what would change and write nothing}';

    protected $description = 'Import seat layouts and their seat maps from the legacy system';

    public function handle(): int
    {
        $path = (string) ($this->option('file') ?: database_path('legacy/seat_arrangements.json'));
        if (! is_readable($path)) {
            $this->error("Cannot read --file={$path}");

            return self::FAILURE;
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['seat_arrangements'])) {
            $this->error('Export does not look like a legacy seat dump (no "seat_arrangements" key).');

            return self::FAILURE;
        }

        $layouts = $data['seats'] ?? [];
        $cells = $data['seat_arrangements'];
        if ($cells === []) {
            $this->error('Export contains no seat arrangements.');

            return self::FAILURE;
        }

        $this->line(sprintf('Export: %d layouts, %d seat cells. Source: %s',
            count($layouts), count($cells), $data['source'] ?? 'unknown'));

        // The same guard the other legacy imports use. Overwriting seat maps that
        // real bookings already point at is not recoverable — there are no
        // database backups — so refuse rather than merge.
        $maxLegacyId = max(array_map(fn ($c) => (int) $c['id'], $cells));
        if (DB::table('seat_arrangements')->where('id', '>', $maxLegacyId)->exists()) {
            $this->error("seat_arrangements already contains rows created outside this import (id > {$maxLegacyId}).");
            $this->line('Refusing to run. Import into an empty table, or clear the newer rows first.');

            return self::FAILURE;
        }

        // A cell whose layout exists in neither the export nor the database would
        // be an orphan the seat map can never reach. Catch it before writing.
        $knownLayouts = array_map(fn ($l) => (int) $l['id'], $layouts);
        $existingLayouts = DB::table('seats')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $resolvable = array_merge($knownLayouts, $existingLayouts);
        $orphans = array_values(array_unique(array_filter(
            array_map(fn ($c) => (int) $c['seat_id'], $cells),
            fn (int $id) => ! in_array($id, $resolvable, true),
        )));
        if ($orphans !== []) {
            $this->error('Export has seat cells for layouts that exist nowhere: '.implode(', ', $orphans));

            return self::FAILURE;
        }

        $counts = ['layouts_inserted' => 0, 'layouts_left_alone' => 0, 'cells' => 0];

        $apply = function () use ($layouts, $cells, &$counts) {
            foreach ($layouts as $l) {
                // Insert if missing; NEVER update. All five layout headers already
                // exist in Frankfurt with identical values, and a layout's declared
                // capacity is edited through the super console, not from here.
                if (DB::table('seats')->where('id', $l['id'])->exists()) {
                    $counts['layouts_left_alone']++;

                    continue;
                }
                DB::table('seats')->insert([
                    'id' => $l['id'],
                    'name' => $l['name'],
                    'seats' => (int) $l['seats'],
                    'rows' => (int) $l['rows'],
                    'columns' => (int) $l['columns'],
                    'status' => (bool) $l['status'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $counts['layouts_inserted']++;
            }

            foreach ($cells as $c) {
                DB::table('seat_arrangements')->updateOrInsert(['id' => $c['id']], [
                    'seat_id' => (int) $c['seat_id'],
                    // The passenger-visible seat label, echoed back by addBooking
                    // ("Seat 12 already booked"). Kept verbatim: crews and
                    // passengers already know these names from the old system.
                    'name' => (string) $c['name'],
                    'row' => (int) $c['row'],
                    'column' => (int) $c['column'],
                    'status' => (bool) $c['status'],
                    'created_at' => $c['created_at'] ?? now(),
                    'updated_at' => now(),
                ]);
                $counts['cells']++;
            }
        };

        if ($this->option('dry-run')) {
            // Rolled back, so the counts and the coherence report below are
            // measured against a real write rather than predicted.
            DB::beginTransaction();
            try {
                $apply();
                $this->report($counts);
            } finally {
                DB::rollBack();
            }
            $this->info('Dry run — everything above was rolled back. Nothing was written.');

            return self::SUCCESS;
        }

        DB::transaction($apply);
        $this->resyncSequences(['seats', 'seat_arrangements']);
        $this->report($counts);
        $this->info('Import complete.');

        return self::SUCCESS;
    }

    /**
     * Explicit ids do not advance a Postgres identity sequence, so without this
     * the first seat created through the app collides with an imported id.
     *
     * @param  array<int, string>  $tables
     */
    private function resyncSequences(array $tables): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($tables as $t) {
            DB::statement("SELECT setval(pg_get_serial_sequence('{$t}', 'id'), COALESCE((SELECT MAX(id) FROM {$t}), 1))");
            $this->line("  sequence re-synced: {$t}");
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function report(array $counts): void
    {
        $this->newLine();
        $this->table(['what', 'rows'], collect($counts)->map(fn ($v, $k) => [$k, $v])->values()->all());

        $rows = [];
        $incoherent = 0;

        $layouts = DB::table('seats')->orderBy('id')->get(['id', 'name', 'seats', 'rows', 'columns']);
        foreach ($layouts as $layout) {
            $cells = DB::table('seat_arrangements')->where('seat_id', $layout->id);
            $present = (clone $cells)->count();
            $maxRow = (clone $cells)->max('row');
            $maxCol = (clone $cells)->max('column');
            $vehicles = DB::table('vehicles')->where('seat_id', $layout->id)->count();

            $verdict = match (true) {
                $present === 0 => 'NO SEAT MAP — cannot be booked',
                $present === (int) $layout->seats => 'ok',
                default => sprintf('MISMATCH — %d cells for %d declared seats', $present, $layout->seats),
            };
            if ($verdict !== 'ok') {
                $incoherent++;
            }

            $rows[] = [
                $layout->id,
                $layout->name,
                $layout->seats,
                sprintf('%dx%d', $layout->rows, $layout->columns),
                $present,
                $present > 0 ? sprintf('%dx%d', $maxRow, $maxCol) : '-',
                $vehicles,
                $verdict,
            ];
        }

        $this->newLine();
        $this->line('Coherence of every layout after this run:');
        $this->table(
            ['id', 'name', 'declared', 'declared grid', 'cells', 'actual grid', 'vehicles', 'verdict'],
            $rows,
        );

        if ($incoherent === 0) {
            return;
        }

        $this->warn("{$incoherent} layout(s) do not match their declared capacity. They were imported EXACTLY as legacy holds them.");
        $this->line('  A bus on such a layout can only ever sell the seats its map actually contains.');
        $this->line('  Resolving these is a business decision — which physical bus is which layout —');
        $this->line('  and is deliberately not guessed here. Fix them through the super console.');
    }
}
