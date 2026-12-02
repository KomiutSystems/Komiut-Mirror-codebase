<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The operator code a bus had before the bank re-filed it. Co-op is moving
 * MetroTrans from plate-style codes ("KDW 274J") to new ones ("M687") on its
 * own clock; until it has, a push under the new code is refused with no
 * prompt, and one retry under this code raises it. Clear it once the new code
 * has prompted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('vehicles', 'coop_operator_code_fallback')) {
            return;
        }
        DB::statement("SET LOCAL lock_timeout = '5s'");
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('coop_operator_code_fallback', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn('coop_operator_code_fallback');
        });
    }
};
