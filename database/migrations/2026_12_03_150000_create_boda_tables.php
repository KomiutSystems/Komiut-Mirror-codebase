<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Boda ride-hailing: independent riders, platform dispatch, no SACCOs or stages.
 * Isolated from the matatu tables on purpose; riders are not `vehicles` rows.
 * The one-open-ride and one-pending-offer rules live in partial unique indexes
 * so a race is refused by Postgres, not by a check-then-insert.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('boda_tariffs')) {
            Schema::create('boda_tariffs', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32);
                $table->string('class', 16)->default('boda');
                $table->decimal('base_fare', 10, 2);
                $table->decimal('per_km', 10, 2);
                $table->decimal('per_minute', 10, 2);
                $table->decimal('minimum_fare', 10, 2);
                $table->decimal('commission_percent', 5, 2);
                $table->decimal('search_radius_km', 5, 2)->default(5);
                $table->smallInteger('offer_seconds')->default(20);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['brand', 'class']);
            });
        }

        if (! Schema::hasTable('boda_tariff_changes')) {
            Schema::create('boda_tariff_changes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tariff_id');
                $table->string('brand', 32);
                $table->string('class', 16);
                $table->json('before')->nullable();
                $table->json('after');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['brand', 'class', 'created_at']);
            });
        }

        if (! Schema::hasTable('boda_riders')) {
            Schema::create('boda_riders', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->string('brand', 32)->nullable();
                $table->string('class', 16)->default('boda');
                $table->string('plate', 20)->unique();
                $table->string('bike_make', 60)->nullable();
                $table->string('bike_model', 60)->nullable();
                $table->string('bike_color', 30)->nullable();
                $table->string('licence_number', 40);
                $table->string('national_id', 20);
                $table->string('status', 16)->default('pending');
                $table->string('status_reason', 255)->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->unsignedInteger('rating_sum')->default(0);
                $table->unsignedInteger('rating_count')->default(0);
                $table->timestamps();
                $table->index(['brand', 'status']);
            });
        }

        // Hot row, overwritten on every ping: one index only (write amplification).
        if (! Schema::hasTable('boda_rider_presence')) {
            Schema::create('boda_rider_presence', function (Blueprint $table): void {
                $table->foreignId('rider_id')->primary()->constrained('boda_riders')->cascadeOnDelete();
                $table->string('brand', 32)->nullable();
                $table->boolean('online')->default(false);
                $table->double('latitude')->nullable();
                $table->double('longitude')->nullable();
                $table->smallInteger('heading')->default(0);
                $table->timestamp('recorded_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->index(['online', 'recorded_at']);
            });
        }

        if (! Schema::hasTable('boda_rides')) {
            Schema::create('boda_rides', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->string('class', 16)->default('boda');
                $table->foreignId('passenger_id')->constrained('users');
                $table->foreignId('rider_id')->nullable()->constrained('boda_riders');
                $table->string('status', 16)->default('requested');
                $table->double('pickup_latitude');
                $table->double('pickup_longitude');
                $table->string('pickup_address', 255)->nullable();
                $table->double('dropoff_latitude');
                $table->double('dropoff_longitude');
                $table->string('dropoff_address', 255)->nullable();
                $table->decimal('distance_km', 8, 2);
                $table->integer('duration_minutes');
                $table->decimal('fare', 10, 2);
                $table->decimal('commission', 10, 2)->nullable();
                // The tariff's rate when the ride was priced; complete() charges this one.
                $table->decimal('commission_percent', 5, 2)->nullable();
                $table->string('payment_method', 16)->default('cash');
                $table->timestamp('paid_at')->nullable();
                $table->unsignedBigInteger('wallet_transaction_id')->nullable();
                $table->string('cancelled_by', 16)->nullable();
                $table->string('cancellation_reason', 64)->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('dispatch_deadline')->nullable();
                $table->timestamp('accepted_at')->nullable();
                $table->timestamp('arrived_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();
                $table->index(['brand', 'status', 'created_at']);
                $table->index(['passenger_id', 'created_at']);
                $table->index(['rider_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('boda_ride_offers')) {
            Schema::create('boda_ride_offers', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->foreignId('ride_id')->constrained('boda_rides')->cascadeOnDelete();
                $table->foreignId('rider_id')->constrained('boda_riders')->cascadeOnDelete();
                $table->string('status', 16)->default('pending');
                $table->decimal('distance_km', 6, 2);
                $table->timestamp('offered_at');
                $table->timestamp('expires_at');
                $table->timestamp('responded_at')->nullable();
                $table->unique(['ride_id', 'rider_id']);
            });
        }

        if (! Schema::hasTable('boda_ratings')) {
            Schema::create('boda_ratings', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->foreignId('ride_id')->constrained('boda_rides')->cascadeOnDelete();
                $table->string('rater', 16);
                $table->smallInteger('stars');
                $table->string('comment', 500)->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['ride_id', 'rater']);
            });
        }

        // + the platform owes the rider, - the rider owes the platform.
        if (! Schema::hasTable('boda_rider_ledger')) {
            Schema::create('boda_rider_ledger', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->foreignId('rider_id')->constrained('boda_riders');
                $table->unsignedBigInteger('ride_id')->nullable();
                $table->string('kind', 24);
                $table->decimal('amount', 10, 2);
                $table->string('reference', 64)->unique();
                $table->string('note', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['rider_id', 'created_at']);
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS boda_rides_one_open_per_passenger ON boda_rides (passenger_id) WHERE status IN ('requested','accepted','arrived','in_progress')");
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS boda_rides_one_open_per_rider ON boda_rides (rider_id) WHERE status IN ('accepted','arrived','in_progress')");
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS boda_ride_offers_one_pending_per_rider ON boda_ride_offers (rider_id) WHERE status = 'pending'");
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS boda_ride_offers_one_pending_per_ride ON boda_ride_offers (ride_id) WHERE status = 'pending'");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS boda_ride_offers_one_pending_per_ride');
            DB::statement('DROP INDEX IF EXISTS boda_ride_offers_one_pending_per_rider');
            DB::statement('DROP INDEX IF EXISTS boda_rides_one_open_per_rider');
            DB::statement('DROP INDEX IF EXISTS boda_rides_one_open_per_passenger');
        }

        Schema::dropIfExists('boda_rider_ledger');
        Schema::dropIfExists('boda_ratings');
        Schema::dropIfExists('boda_ride_offers');
        Schema::dropIfExists('boda_rides');
        Schema::dropIfExists('boda_rider_presence');
        Schema::dropIfExists('boda_riders');
        Schema::dropIfExists('boda_tariff_changes');
        Schema::dropIfExists('boda_tariffs');
    }
};
