<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fares the crew set for their own bus (decided 2026-12-03): the people on the
 * road price the trip -- December, rain, a match -- not only the SACCO office.
 *
 * bus_fares: one price per (bus, route, stop pair). The pair that is the
 * route's own two ends is the whole-route fare, and every other leg on that
 * bus scales with it unless the crew priced that leg too. Kept until the crew
 * or the SACCO resets it.
 *
 * bus_fare_changes: every set and reset, append-only. There is no cap on what
 * crew may charge, so this log is the guardrail.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bus_fares')) {
            Schema::create('bus_fares', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
                $table->foreignId('route_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('from_place_id');
                $table->unsignedBigInteger('to_place_id');
                $table->decimal('amount', 10, 2);
                $table->unsignedBigInteger('set_by')->nullable();
                $table->timestamps();

                $table->unique(['vehicle_id', 'route_id', 'from_place_id', 'to_place_id']);
            });
        }

        if (! Schema::hasTable('bus_fare_changes')) {
            Schema::create('bus_fare_changes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('vehicle_id');
                $table->unsignedBigInteger('sacco_id')->nullable();
                $table->unsignedBigInteger('route_id');
                $table->unsignedBigInteger('from_place_id');
                $table->unsignedBigInteger('to_place_id');
                $table->decimal('old_amount', 10, 2)->nullable();
                $table->decimal('new_amount', 10, 2)->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['vehicle_id', 'created_at']);
                $table->index(['sacco_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bus_fare_changes');
        Schema::dropIfExists('bus_fares');
    }
};
