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
        if (Schema::hasColumn('personal_access_tokens', 'expiry_policy')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            // Null remains the legacy short policy; no existing credential gains lifetime.
            $table->string('expiry_policy', 32)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('personal_access_tokens', 'expiry_policy')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropColumn('expiry_policy');
        });
    }
};
