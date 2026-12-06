<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Who is offered a ride first: online_since, plus the indexes the ranking reads. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        if (! Schema::hasColumn('boda_rider_presence', 'online_since')) {
            Schema::table('boda_rider_presence', function (Blueprint $table): void {
                // Set on going online, cleared on going offline.
                $table->timestamp('online_since')->nullable();
            });
            DB::table('boda_rider_presence')->where('online', true)->update(['online_since' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
        }

        if (DB::getDriverName() === 'pgsql') {
            // A rider's latest offers: the missed-offer streak.
            DB::statement('CREATE INDEX IF NOT EXISTS boda_ride_offers_rider_recent ON boda_ride_offers (rider_id, id)');
            // Completed-ride count (up to the new-rider threshold) and the last completion.
            DB::statement("CREATE INDEX IF NOT EXISTS boda_rides_completed_by_rider ON boda_rides (rider_id, completed_at) WHERE status = 'completed'");
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS boda_rides_completed_by_rider');
        DB::statement('DROP INDEX IF EXISTS boda_ride_offers_rider_recent');
        if (Schema::hasColumn('boda_rider_presence', 'online_since')) {
            Schema::table('boda_rider_presence', fn (Blueprint $t) => $t->dropColumn('online_since'));
        }
    }
};
