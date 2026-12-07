<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Paybill payments to a boda shortcode whose account matched no rider: kept for support to match. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('boda_paybill_unmatched')) {
            return;
        }

        Schema::create('boda_paybill_unmatched', function (Blueprint $table): void {
            $table->id();
            $table->string('brand', 32);
            $table->string('trans_id', 32)->unique();
            $table->string('account', 64)->nullable();
            $table->bigInteger('amount_cents');
            $table->string('msisdn', 128)->nullable();
            $table->string('short_code', 16)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('payload');
            // Set when support attaches it to a rider (boda:match-paybill).
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->timestamps();
            $table->index(['brand', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boda_paybill_unmatched');
    }
};
