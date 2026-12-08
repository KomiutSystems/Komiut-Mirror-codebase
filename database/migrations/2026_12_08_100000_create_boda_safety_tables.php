<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Boda safety: emergency contacts, trip share links, SOS alerts and the SMS ledger (also the cap counter). */
return new class extends Migration
{
    public function up(): void
    {
        // The foreign keys lock users and boda_rides briefly: fail fast, never queue writes.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        if (! Schema::hasTable('boda_safety_contacts')) {
            Schema::create('boda_safety_contacts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('name', 60);
                $table->string('phone', 16);
                $table->timestamps();
                $table->unique(['user_id', 'phone']);
            });
        }

        if (! Schema::hasTable('boda_ride_shares')) {
            Schema::create('boda_ride_shares', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->foreignId('ride_id')->constrained('boda_rides');
                $table->string('side', 16);
                $table->foreignId('user_id')->constrained('users');
                $table->unsignedBigInteger('rider_id')->nullable();
                $table->char('token_hash', 64)->unique();
                $table->text('token_encrypted');
                $table->timestamps();
                $table->unique(['ride_id', 'side', 'user_id']);
            });
        }

        if (! Schema::hasTable('boda_ride_sos')) {
            Schema::create('boda_ride_sos', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->foreignId('ride_id')->constrained('boda_rides');
                $table->string('side', 16);
                $table->foreignId('user_id')->constrained('users');
                $table->unsignedBigInteger('rider_id')->nullable();
                $table->foreignId('share_id')->nullable()->constrained('boda_ride_shares')->nullOnDelete();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->decimal('accuracy_m', 7, 1)->nullable();
                $table->string('status', 16)->default('open');
                $table->unsignedInteger('raised_count')->default(1);
                $table->timestamp('last_raised_at');
                $table->unsignedBigInteger('platform_notification_id')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->string('resolution_note', 500)->nullable();
                $table->timestamps();
                $table->index(['status', 'last_raised_at']);
                $table->index(['brand', 'status']);
                $table->index(['ride_id']);
                $table->index(['share_id']);   // a share delete's ON DELETE SET NULL
            });
            if (DB::getDriverName() === 'pgsql') {
                // One open SOS per raiser: rider B never updates rider A's after a hand-back.
                DB::statement("CREATE UNIQUE INDEX boda_ride_sos_one_open ON boda_ride_sos (ride_id, side, user_id) WHERE status = 'open'");
            }
        }

        if (! Schema::hasTable('boda_safety_texts')) {
            Schema::create('boda_safety_texts', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedBigInteger('ride_id');
                $table->string('side', 16);
                $table->string('kind', 8);
                $table->foreignId('share_id')->nullable()->constrained('boda_ride_shares')->nullOnDelete();
                $table->foreignId('sos_id')->nullable()->constrained('boda_ride_sos')->nullOnDelete();
                $table->foreignId('contact_id')->nullable()->constrained('boda_safety_contacts')->nullOnDelete();
                $table->string('status', 16);
                $table->timestamps();
                $table->index(['share_id', 'contact_id']);
                $table->index(['sos_id', 'contact_id']);
                $table->index(['contact_id']);   // a contact delete's ON DELETE SET NULL
                $table->index(['user_id', 'created_at']);
                $table->index(['ride_id', 'side', 'created_at']);
                $table->index(['created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boda_safety_texts');
        Schema::dropIfExists('boda_ride_sos');
        Schema::dropIfExists('boda_ride_shares');
        Schema::dropIfExists('boda_safety_contacts');
    }
};
