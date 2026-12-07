<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daraja Pull per brand shortcode: registered_at once --register got 1000/1001
 * (prompts need it: Pull is a prompt's only second proof), pulled_to the end of
 * the last window every page of which was answered and recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('boda_pull_shortcodes')) {
            return;
        }

        Schema::create('boda_pull_shortcodes', function (Blueprint $table): void {
            $table->id();
            $table->string('brand', 32);
            $table->string('short_code', 16);
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('pulled_to')->nullable();
            $table->timestamps();
            $table->unique(['brand', 'short_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boda_pull_shortcodes');
    }
};
