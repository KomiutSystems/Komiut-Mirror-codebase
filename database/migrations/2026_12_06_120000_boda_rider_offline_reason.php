<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** me.rider.offline_reason: why the server last took the rider offline. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        if (! Schema::hasColumn('boda_rider_presence', 'offline_reason')) {
            Schema::table('boda_rider_presence', function (Blueprint $table): void {
                $table->string('offline_reason', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('boda_rider_presence', 'offline_reason')) {
            Schema::table('boda_rider_presence', fn (Blueprint $t) => $t->dropColumn('offline_reason'));
        }
    }
};
