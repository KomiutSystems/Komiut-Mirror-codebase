<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('firebase_tokens')) {
            return;
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
        Schema::table('firebase_tokens', function (Blueprint $table): void {
            if (! Schema::hasColumn('firebase_tokens', 'role')) {
                $table->string('role', 20)->nullable();
            }
            if (! Schema::hasColumn('firebase_tokens', 'registration_key')) {
                // Legacy duplicates stay untouched; only a new authenticated claim receives this key.
                $table->char('registration_key', 64)->nullable()->unique();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('firebase_tokens')) {
            return;
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
        Schema::table('firebase_tokens', function (Blueprint $table): void {
            if (Schema::hasColumn('firebase_tokens', 'registration_key')) {
                $table->dropUnique(['registration_key']);
                $table->dropColumn('registration_key');
            }
            if (Schema::hasColumn('firebase_tokens', 'role')) {
                $table->dropColumn('role');
            }
        });
    }
};
