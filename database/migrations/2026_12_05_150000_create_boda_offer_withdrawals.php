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
        if (Schema::hasTable('boda_offer_withdrawals')) {
            return;
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
        // No historical inference/backfill: only new authoritative transitions.
        Schema::create('boda_offer_withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->unique()->constrained('boda_ride_offers')->cascadeOnDelete();
            $table->string('brand', 32);
            $table->unsignedBigInteger('ride_id');
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('recipient_user_id');
            $table->string('reason', 40);
            $table->timestamp('occurred_at');
            $table->timestamp('available_at');
            $table->timestamp('enqueued_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('broadcast_at')->nullable();
            $table->timestamp('push_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('last_error', 32)->nullable();
            $table->index(['completed_at', 'available_at', 'enqueued_at'], 'boda_withdrawal_recovery');
            $table->index(['brand', 'occurred_at'], 'boda_withdrawal_brand_time');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('boda_offer_withdrawals')) {
            return;
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
        Schema::drop('boda_offer_withdrawals');
    }
};
