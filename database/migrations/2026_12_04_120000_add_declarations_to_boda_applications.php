<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boda_applications', function (Blueprint $table): void {
            // Existing applications have no recorded consent; leave it unknown.
            $table->timestamp('terms_accepted_at')->nullable();
            $table->string('terms_version', 80)->nullable();
            $table->timestamp('safety_gear_declared_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boda_applications', function (Blueprint $table): void {
            $table->dropColumn(['terms_accepted_at', 'terms_version', 'safety_gear_declared_at']);
        });
    }
};
