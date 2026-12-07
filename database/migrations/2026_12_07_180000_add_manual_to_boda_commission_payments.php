<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The support command that credited a payment (book / match and its flags); null when Safaricom's copy or stkQuery did. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('boda_commission_payments', 'manual')) {
            return;
        }
        Schema::table('boda_commission_payments', function (Blueprint $table): void {
            $table->string('manual', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_commission_payments', function (Blueprint $table): void {
            $table->dropColumn('manual');
        });
    }
};
