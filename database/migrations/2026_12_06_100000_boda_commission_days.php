<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Daily commission cap: frozen per-ride policy, per-Nairobi-day accounts and day allocations. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        if (! Schema::hasColumn('boda_tariffs', 'commission_daily_cap')) {
            Schema::table('boda_tariffs', function (Blueprint $table): void {
                // Null: config('boda.tariff.commission_daily_cap').
                $table->decimal('commission_daily_cap', 10, 2)->nullable();
            });
        }

        if (! Schema::hasColumn('boda_rides', 'commission_daily_cap')) {
            Schema::table('boda_rides', function (Blueprint $table): void {
                // Null cap = legacy policy (uncapped percent), charged exactly as before.
                $table->decimal('commission_daily_cap', 10, 2)->nullable();
                // Frozen at accept: never more than the rider was offered.
                $table->decimal('commission_ceiling', 10, 2)->nullable();
            });
        }

        if (! Schema::hasColumn('boda_ride_offers', 'commission')) {
            Schema::table('boda_ride_offers', function (Blueprint $table): void {
                $table->decimal('commission', 10, 2)->nullable();
            });
        }

        if (! Schema::hasColumn('boda_rider_ledger', 'day')) {
            Schema::table('boda_rider_ledger', function (Blueprint $table): void {
                // Nairobi date a commission charge belongs to.
                $table->date('day')->nullable();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            // Settlement sums only hand-ins, payouts and payments, not one row per ride.
            DB::statement("CREATE INDEX IF NOT EXISTS boda_rider_ledger_settling ON boda_rider_ledger (rider_id, id) WHERE kind <> 'cash_commission'");
        }

        if (! Schema::hasTable('boda_rider_days')) {
            Schema::create('boda_rider_days', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32);
                $table->foreignId('rider_id')->constrained('boda_riders');
                $table->date('day');
                $table->unsignedInteger('rides')->default(0);
                $table->bigInteger('gross_cents')->default(0);
                $table->bigInteger('commission_cents')->default(0);
                $table->bigInteger('paid_cents')->default(0);
                $table->boolean('capped')->default(false);
                $table->timestamps();
                $table->unique(['rider_id', 'day']);
            });
        }

        if (! Schema::hasTable('boda_rider_allocations')) {
            Schema::create('boda_rider_allocations', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32);
                $table->foreignId('rider_id')->constrained('boda_riders');
                $table->foreignId('ledger_id')->constrained('boda_rider_ledger');
                $table->date('day');
                // + settles the day, - reverses an earlier settlement (a correction).
                $table->bigInteger('amount_cents');
                $table->timestamp('created_at')->useCurrent();
                // Not unique: one credit can settle the same day more than once.
                $table->index(['ledger_id', 'day']);
                $table->index(['rider_id', 'day']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boda_rider_allocations');
        Schema::dropIfExists('boda_rider_days');
        DB::statement('DROP INDEX IF EXISTS boda_rider_ledger_settling');
        foreach ([
            'boda_rider_ledger' => ['day'],
            'boda_ride_offers' => ['commission'],
            'boda_rides' => ['commission_daily_cap', 'commission_ceiling'],
            'boda_tariffs' => ['commission_daily_cap'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
