<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A window Pull can no longer return (past 48h): open until support closes it. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('boda_pull_shortcodes', 'gap_from')) {
            return;
        }
        Schema::table('boda_pull_shortcodes', function (Blueprint $table): void {
            $table->timestamp('gap_from')->nullable();
            $table->timestamp('gap_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_pull_shortcodes', function (Blueprint $table): void {
            $table->dropColumn(['gap_from', 'gap_to']);
        });
    }
};
