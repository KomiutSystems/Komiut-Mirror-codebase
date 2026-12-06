<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A rider paying Komiut's fee: one row per M-Pesa prompt or Paybill payment. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('boda_commission_payments')) {
            return;
        }
        // The foreign keys lock boda_riders and boda_rider_ledger briefly: fail fast, never queue writes.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::create('boda_commission_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('brand', 32);
            $table->foreignId('rider_id')->constrained('boda_riders');
            $table->bigInteger('amount_cents');
            $table->string('phone', 20)->nullable();
            $table->string('via', 8);
            $table->string('status', 12);
            $table->string('failure', 24)->nullable();
            $table->string('short_code', 16)->nullable();
            // CheckoutRequestID: what stkQuery verifies.
            $table->string('rail_reference', 64)->nullable()->unique();
            $table->char('callback_nonce', 64)->nullable()->unique();
            // One receipt settles one payment, whatever path it arrives by.
            $table->string('mpesa_receipt', 32)->nullable()->unique();
            $table->string('idempotency_key', 128)->nullable();
            $table->foreignId('ledger_id')->nullable()->unique()->constrained('boda_rider_ledger');
            // Recovery backoff: how often Daraja was asked, and when to ask next.
            $table->unsignedSmallInteger('checks')->default(0);
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['rider_id', 'idempotency_key']);
            $table->index(['rider_id', 'id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boda_commission_payments');
    }
};
