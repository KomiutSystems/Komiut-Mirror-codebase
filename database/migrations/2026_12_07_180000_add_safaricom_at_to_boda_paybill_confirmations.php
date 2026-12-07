<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A support booking: when Safaricom's own copy of that TransID was first seen (null: only support vouches for it). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('boda_paybill_confirmations', 'safaricom_at')) {
            return;
        }
        Schema::table('boda_paybill_confirmations', function (Blueprint $table): void {
            $table->timestamp('safaricom_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_paybill_confirmations', function (Blueprint $table): void {
            $table->dropColumn('safaricom_at');
        });
    }
};
