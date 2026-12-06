<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boda_riders', function (Blueprint $table): void {
            $table->timestamp('intro_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_riders', function (Blueprint $table): void {
            $table->dropColumn('intro_seen_at');
        });
    }
};
