<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every C2B confirmation to a boda fee shortcode, kept before it is routed: one
 * row per TransID. payment_id is the one payment it settles; reason says why
 * support must look at it instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('boda_paybill_confirmations')) {
            return;
        }

        Schema::create('boda_paybill_confirmations', function (Blueprint $table): void {
            $table->id();
            // '' when it came on a URL no brand's secret matches.
            $table->string('brand', 32);
            $table->string('trans_id', 32)->unique();
            $table->string('account', 64)->nullable();
            $table->bigInteger('amount_cents');
            $table->string('msisdn', 128)->nullable();
            $table->string('short_code', 16)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('payload');
            $table->foreignId('payment_id')->nullable()->constrained('boda_commission_payments');
            // unrouted (not yet routed: recovery retries it), no_rider, prompt_mismatch,
            // prompt_settled_unverified, second_payment, unknown_url, wrong_shortcode
            $table->string('reason', 32)->nullable();
            $table->timestamps();
            $table->index(['brand', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boda_paybill_confirmations');
    }
};
