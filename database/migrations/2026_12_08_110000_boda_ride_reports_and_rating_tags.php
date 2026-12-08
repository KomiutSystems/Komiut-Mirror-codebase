<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Boda: passenger problem reports on a ride, and tags on a passenger's rating. */
return new class extends Migration
{
    public function up(): void
    {
        // The foreign keys lock users and boda_rides briefly: fail fast, never queue writes.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        if (! Schema::hasTable('boda_ride_reports')) {
            Schema::create('boda_ride_reports', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->foreignId('ride_id')->constrained('boda_rides');
                $table->foreignId('reporter_id')->constrained('users');
                $table->string('side', 16)->default('passenger');
                $table->string('reason', 32);
                $table->string('note', 200)->nullable();
                $table->string('status', 16)->default('open');
                $table->timestamp('resolved_at')->nullable();
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->string('resolution_note', 500)->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at']);
                $table->index(['brand', 'status']);
                $table->index(['ride_id']);
            });
            if (DB::getDriverName() === 'pgsql') {
                // One unresolved report per reason per ride and side: a repeat returns it.
                DB::statement("CREATE UNIQUE INDEX boda_ride_reports_one_open ON boda_ride_reports (ride_id, side, reason) WHERE status <> 'resolved'");
            }
        }

        if (Schema::hasTable('boda_ratings') && ! Schema::hasColumn('boda_ratings', 'tags')) {
            Schema::table('boda_ratings', function (Blueprint $table): void {
                $table->jsonb('tags')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('boda_ratings', 'tags')) {
            Schema::table('boda_ratings', function (Blueprint $table): void {
                $table->dropColumn('tags');
            });
        }
        Schema::dropIfExists('boda_ride_reports');
    }
};
