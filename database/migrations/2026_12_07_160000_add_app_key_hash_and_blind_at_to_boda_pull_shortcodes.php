<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * app_key_hash: sha256 of the consumer key the Pull registration was made under
 * (a row without one is not registered). blind_at: Pull answered no records for
 * a window we hold payments in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boda_pull_shortcodes', function (Blueprint $table): void {
            if (! Schema::hasColumn('boda_pull_shortcodes', 'app_key_hash')) {
                $table->string('app_key_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('boda_pull_shortcodes', 'blind_at')) {
                $table->timestamp('blind_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('boda_pull_shortcodes', function (Blueprint $table): void {
            $table->dropColumn(['app_key_hash', 'blind_at']);
        });
    }
};
