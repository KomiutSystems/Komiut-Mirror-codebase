<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The last ResultCode stkQuery gave for the payment (any, final or not). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('boda_commission_payments', 'query_code')) {
            return;
        }
        Schema::table('boda_commission_payments', function (Blueprint $table): void {
            $table->string('query_code', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_commission_payments', function (Blueprint $table): void {
            $table->dropColumn('query_code');
        });
    }
};
