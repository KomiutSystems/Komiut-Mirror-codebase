<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Who is offered a ride first: online_since. Its indexes build concurrently in the next migration. */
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

    }

    public function down(): void
    {
        if (Schema::hasColumn('boda_rider_presence', 'online_since')) {
            Schema::table('boda_rider_presence', fn (Blueprint $t) => $t->dropColumn('online_since'));
        }
    }
};
