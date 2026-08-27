<?php

/**
 * Re-export the legacy seat layouts and their seat maps.
 *
 * Run ON the legacy Mumbai app box, against komiut_latest_app:
 *
 *   docker cp scripts/export-legacy-seats.php komiut-app-1:/tmp/x.php
 *   docker exec -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp komiut-app-1 \
 *       php artisan tinker /tmp/x.php > seat_arrangements.json
 *
 * Read-only. The output is the input to `php artisan legacy:import-seats`,
 * and a copy is committed at database/legacy/seat_arrangements.json so the
 * import is reviewable and reproducible without legacy access.
 *
 * SSM's StandardOutputContent truncates at 24,000 characters — this payload is
 * ~14 KB, but if the tables grow, fetch the file with S3 output rather than
 * reading the command result inline.
 */

use Illuminate\Support\Facades\DB;

$out = [
    'source' => 'komiut_latest_app (legacy Mumbai) — read-only export',
    'exported_by' => 'scripts/export-legacy-seats.php',
    'seats' => DB::table('seats')->orderBy('id')
        ->get(['id', 'name', 'seats', 'rows', 'columns', 'status'])->toArray(),
    'seat_arrangements' => DB::table('seat_arrangements')->orderBy('id')
        ->get(['id', 'seat_id', 'name', 'row', 'column', 'status', 'created_at'])->toArray(),
];

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
