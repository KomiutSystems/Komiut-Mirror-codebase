<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Give every SACCO a terminus it can actually queue at.
 *
 * A trip in this system is a `queues` row, and `addQueue` refuses any queue
 * whose terminus sits at a different place from the route's origin:
 *
 *     if ($route->from_id != $terminus->place_id) → "Terminus has a different
 *     place from route"
 *
 * Frankfurt holds 41 termini and NOT ONE of them is at a route origin any SACCO
 * actually runs — NICCO's two routes start at places 1981 (Nairobi CBD) and 1969
 * (Ambassadeur), and no terminus exists at either. `sacco_termini` is empty
 * platform-wide. So no queue can be raised, and with no queue there is no trip
 * to book onto. This command closes that.
 *
 * WHY NOT IMPORT THE LEGACY ROWS. Legacy has 22 termini and 6 `sacco_termini`
 * links (four of them NICCO's: Best Lady, Kimbo, Githurai, Juja). They are not
 * transferable. Legacy termini are anchored to LEGACY place ids — legacy place 1
 * is "Nairobi", Frankfurt place 1 is "Thika" — and the places two of NICCO's
 * legacy termini stand at ("Best Lady", "Kimbo") do not exist in Frankfurt at
 * all. Carrying those rows over would attach termini to arbitrary wrong places.
 * The seat maps ARE imported for exactly the opposite reason: their geometry is
 * self-contained and irreplaceable (see legacy:import-seats).
 *
 * WHAT IT WRITES. Per SACCO, the distinct origins of its active routes — the
 * same inference App\Services\Driver\AvailableTermini and
 * TerminusAPIController::saccoTerminusIds already make at read time when nothing
 * is configured. This makes that guess durable and consistent, so the driver's
 * terminus picker, the SACCO's terminus screen and `addQueue` all agree. An
 * EXISTING active terminus at that place is always reused; a new one is created
 * only where the place has none, named after the place and carrying its
 * coordinates.
 *
 * Idempotent: reuses termini and links that already exist, so re-running writes
 * nothing new. `--dry-run` measures the same work inside a rolled-back
 * transaction.
 */
class ProvisionSaccoTermini extends Command
{
    protected $signature = 'termini:provision
        {--sacco= : Only this SACCO id (default: every SACCO with active routes)}
        {--user= : REQUIRED. User id recorded as the author of each sacco_termini link}
        {--dry-run : Report what would change and write nothing}';

    protected $description = 'Ensure every SACCO has a terminus at each of its route origins';

    public function handle(): int
    {
        $authorId = $this->resolveAuthor();
        if ($authorId === null) {
            return self::FAILURE;
        }

        $saccoFilter = $this->option('sacco') !== null ? (int) $this->option('sacco') : null;

        // withoutGlobalScopes is not available on the query builder and is not
        // needed: sacco_id is the thing being grouped on, so there is no tenant
        // to leak between.
        $links = DB::table('sacco_routes')
            ->join('routes', 'routes.id', '=', 'sacco_routes.route_id')
            ->where('sacco_routes.status', true)
            ->where('routes.status', true)
            ->whereNotNull('routes.from_id')
            ->when($saccoFilter !== null, fn ($q) => $q->where('sacco_routes.sacco_id', $saccoFilter))
            ->select('sacco_routes.sacco_id', 'routes.from_id')
            ->distinct()
            ->get();

        if ($links->isEmpty()) {
            $this->warn($saccoFilter !== null
                ? "SACCO {$saccoFilter} has no active routes — nothing to provision."
                : 'No SACCO has an active route on file. Nothing to provision.');
            $this->line('  A terminus is only defensible at a route origin, so routes come first.');

            return self::SUCCESS;
        }

        $counts = ['termini_created' => 0, 'termini_reused' => 0, 'links_created' => 0, 'links_existing' => 0];
        $rows = [];

        $apply = function () use ($links, $authorId, &$counts, &$rows) {
            foreach ($links as $link) {
                $saccoId = (int) $link->sacco_id;
                $placeId = (int) $link->from_id;

                $place = DB::table('places')->where('id', $placeId)
                    ->first(['id', 'name', 'longitude', 'latitude']);
                if ($place === null) {
                    // A route pointing at a place that does not exist is a
                    // broken route, not a missing terminus. Say so and move on.
                    $rows[] = [$saccoId, $placeId, '(place missing)', '-', 'SKIPPED — route origin does not exist'];

                    continue;
                }

                // Lowest id wins so repeated runs settle on the same terminus
                // rather than oscillating between duplicates at one place.
                $terminusId = DB::table('termini')
                    ->where('place_id', $placeId)
                    ->where('status', true)
                    ->orderBy('id')
                    ->value('id');

                $created = false;
                if ($terminusId === null) {
                    $terminusId = DB::table('termini')->insertGetId([
                        'name' => $place->name,
                        'longitude' => $place->longitude,
                        'latitude' => $place->latitude,
                        'place_id' => $placeId,
                        'status' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $created = true;
                    $counts['termini_created']++;
                } else {
                    $counts['termini_reused']++;
                }

                $linkExists = DB::table('sacco_termini')
                    ->where('terminus_id', $terminusId)
                    ->where('sacco_id', $saccoId)
                    ->exists();

                if ($linkExists) {
                    $counts['links_existing']++;
                } else {
                    DB::table('sacco_termini')->insert([
                        'terminus_id' => $terminusId,
                        'sacco_id' => $saccoId,
                        'user_id' => $authorId,
                        // geofence_radius stays null — the SACCO sets its own
                        // arrival radius, and a guessed one would either strand
                        // drivers outside it or wave them through from the road.
                        'status' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $counts['links_created']++;
                }

                $rows[] = [
                    $saccoId,
                    $placeId,
                    $place->name,
                    $terminusId,
                    ($created ? 'terminus created' : 'terminus reused').', '.($linkExists ? 'link already there' : 'link created'),
                ];
            }
        };

        if ($this->option('dry-run')) {
            DB::beginTransaction();
            try {
                $apply();
            } finally {
                DB::rollBack();
            }
            $this->report($counts, $rows);
            $this->info('Dry run — everything above was rolled back. Nothing was written.');

            return self::SUCCESS;
        }

        DB::transaction($apply);
        $this->report($counts, $rows);
        $this->info('Provisioning complete.');

        return self::SUCCESS;
    }

    /**
     * Who gets recorded as having made these links. `sacco_termini.user_id` is
     * NOT NULL and means "the operator who attached this terminus" — an audit
     * fact, so it is never guessed.
     *
     * There IS an obvious default here and it is the wrong one. Frankfurt has
     * exactly ONE superadmin, `jaygithiora@gmail.com` — James Githiora, who has
     * left the company. Falling back to "the only superadmin" would silently
     * sign every terminus attachment on the platform with a departed employee's
     * account, on the command's DEFAULT path. Better to stop and ask.
     */
    private function resolveAuthor(): ?int
    {
        if ($this->option('user') === null) {
            $this->error('--user=<id> is required: sacco_termini.user_id records WHO attached each terminus.');
            $this->line('  It is not guessed. Pass the id of the person running this migration.');
            $this->line('  Candidates: php artisan tinker --execute="echo App\Models\User::whereIn(\'type\',[\'admin\',\'superadmin\'])->pluck(\'email\',\'id\');"');

            return null;
        }

        $id = (int) $this->option('user');
        $user = DB::table('users')->where('id', $id)->first(['id', 'email', 'type']);
        if ($user === null) {
            $this->error("--user={$id} is not a user.");

            return null;
        }

        $this->line("  Attributing these attachments to #{$user->id} <{$user->email}>.");

        return $id;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function report(array $counts, array $rows): void
    {
        $this->newLine();
        $this->table(['sacco', 'origin place', 'place name', 'terminus', 'action'], $rows);
        $this->table(['what', 'rows'], collect($counts)->map(fn ($v, $k) => [$k, $v])->values()->all());
    }
}
