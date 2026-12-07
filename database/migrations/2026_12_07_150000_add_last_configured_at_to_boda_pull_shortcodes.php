<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When Pull last saw the shortcode in config: a code dropped from it is still pulled 48h past that. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('boda_pull_shortcodes', 'last_configured_at')) {
            return;
        }
        Schema::table('boda_pull_shortcodes', function (Blueprint $table): void {
            $table->timestamp('last_configured_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_pull_shortcodes', function (Blueprint $table): void {
            $table->dropColumn('last_configured_at');
        });
    }
};
