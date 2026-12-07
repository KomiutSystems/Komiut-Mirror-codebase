<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When stkQuery last gave a ResultCode for the payment: a prompt never answered is never closed unasked. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('boda_commission_payments', 'answered_at')) {
            return;
        }
        Schema::table('boda_commission_payments', function (Blueprint $table): void {
            $table->timestamp('answered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_commission_payments', function (Blueprint $table): void {
            $table->dropColumn('answered_at');
        });
    }
};
