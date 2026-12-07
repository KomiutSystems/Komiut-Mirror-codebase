<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A brand's C2B confirmation URL Safaricom accepted (boda:register-paybill got
 * ResponseCode 0). Riders see the Paybill only while this matches the brand's
 * current shortcode and URL. url_hash is sha256 of the URL: the secret is in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('boda_paybill_registrations')) {
            return;
        }

        Schema::create('boda_paybill_registrations', function (Blueprint $table): void {
            $table->id();
            $table->string('brand', 32)->unique();
            $table->string('short_code', 16);
            $table->char('url_hash', 64);
            $table->timestamp('registered_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boda_paybill_registrations');
    }
};
