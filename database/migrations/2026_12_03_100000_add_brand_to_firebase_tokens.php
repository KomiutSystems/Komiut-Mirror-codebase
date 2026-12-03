<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which app registered a push token. Each brand has its own Firebase project,
 * and a token only works through the project that issued it -- so a push must
 * go through the RECIPIENT's app, not the brand of whoever triggered it (a
 * Komiut passenger booking a 2Safiri bus, a crew member on the other app).
 * Null for tokens registered before this; those fall back to the context brand.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('firebase_tokens', 'brand')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('firebase_tokens', function (Blueprint $table): void {
            $table->string('brand', 30)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('firebase_tokens', 'brand')) {
            Schema::table('firebase_tokens', function (Blueprint $table): void {
                $table->dropColumn('brand');
            });
        }
    }
};
