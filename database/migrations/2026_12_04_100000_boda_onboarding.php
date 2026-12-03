<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Boda rider onboarding: phone OTP, account-less applications reviewed per
 * item, applicant tokens, KYC view log. boda_riders gets an encrypted ID
 * number (+ HMAC for lookups) and verified documents; it had 0 rows in prod.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('boda_otp_challenges')) {
            Schema::create('boda_otp_challenges', function (Blueprint $table): void {
                $table->id();
                $table->string('brand', 32)->nullable();
                $table->string('phone', 15);
                $table->string('code_hmac', 64);
                $table->timestamp('expires_at');
                $table->smallInteger('attempts')->default(0);
                $table->timestamp('consumed_at')->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('device_id', 100)->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['phone', 'created_at']);
                $table->index(['ip', 'created_at']);
                $table->index(['device_id', 'created_at']);
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('boda_applications')) {
            Schema::create('boda_applications', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('brand', 32)->nullable();
                $table->string('phone', 15);
                $table->string('status', 16)->default('draft');
                $table->string('plate', 12)->nullable();
                $table->string('colour', 16)->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->text('decision_reason')->nullable();
                $table->smallInteger('reapply_count')->default(0);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('rider_id')->nullable();
                $table->jsonb('flags')->default('{}');
                $table->text('national_id')->nullable();
                $table->string('national_id_hmac', 64)->nullable()->index();
                $table->string('id_name', 120)->nullable();
                $table->string('licence_number', 40)->nullable();
                $table->date('licence_expires_on')->nullable();
                $table->timestamp('licence_verified_at')->nullable();
                $table->string('insurer', 80)->nullable();
                $table->string('insurance_number', 60)->nullable();
                $table->date('insurance_expires_on')->nullable();
                $table->timestamp('insurance_verified_at')->nullable();
                $table->timestamp('last_activity_at')->nullable();
                $table->timestamps();
                $table->unique(['brand', 'phone']);
                $table->index(['status', 'submitted_at']);
                $table->index('last_activity_at');
            });
        }

        if (! Schema::hasTable('boda_application_items')) {
            Schema::create('boda_application_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignUuid('application_id')->constrained('boda_applications')->cascadeOnDelete();
                $table->string('key', 16);
                $table->string('state', 16)->default('missing');
                $table->text('reason_en')->nullable();
                $table->text('reason_sw')->nullable();
                $table->string('file_path', 255)->nullable();
                $table->timestamp('uploaded_at')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
                $table->unique(['application_id', 'key']);
            });
        }

        if (! Schema::hasTable('boda_applicant_tokens')) {
            Schema::create('boda_applicant_tokens', function (Blueprint $table): void {
                $table->id();
                $table->foreignUuid('application_id')->constrained('boda_applications')->cascadeOnDelete();
                $table->char('token_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['application_id', 'created_at']);
                $table->index('expires_at');
            });
        }

        if (! Schema::hasTable('boda_kyc_views')) {
            Schema::create('boda_kyc_views', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('staff_user_id');
                $table->uuid('application_id');
                $table->string('item_key', 16);
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('viewed_at')->useCurrent();
                $table->index('application_id');
            });
        }

        // Plaintext ID out; encrypted text + HMAC in. Two calls: one Blueprint can't drop and re-add a name.
        if (Schema::hasColumn('boda_riders', 'national_id') && ! Schema::hasColumn('boda_riders', 'national_id_hmac')) {
            Schema::table('boda_riders', function (Blueprint $table): void {
                $table->dropColumn('national_id');
            });
        }

        Schema::table('boda_riders', function (Blueprint $table): void {
            if (! Schema::hasColumn('boda_riders', 'national_id')) {
                $table->text('national_id')->nullable();
            }
            if (! Schema::hasColumn('boda_riders', 'national_id_hmac')) {
                $table->char('national_id_hmac', 64)->nullable();
            }
            $table->string('licence_number', 40)->nullable()->change();
            if (! Schema::hasColumn('boda_riders', 'colour')) {
                $table->string('colour', 16)->nullable();
                $table->uuid('application_id')->nullable();
                $table->date('licence_expires_on')->nullable();
                $table->timestamp('licence_verified_at')->nullable();
                $table->string('insurer', 80)->nullable();
                $table->string('insurance_number', 60)->nullable();
                $table->date('insurance_expires_on')->nullable();
                $table->timestamp('insurance_verified_at')->nullable();
            }
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            // One active rider per ID number.
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS boda_riders_one_active_per_national_id ON boda_riders (national_id_hmac) WHERE status IN ('pending','approved','suspended') AND national_id_hmac IS NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS boda_riders_one_active_per_national_id');
        }

        Schema::table('boda_riders', function (Blueprint $table): void {
            $table->dropColumn([
                'national_id', 'national_id_hmac', 'colour', 'application_id',
                'licence_expires_on', 'licence_verified_at',
                'insurer', 'insurance_number', 'insurance_expires_on', 'insurance_verified_at',
            ]);
        });
        Schema::table('boda_riders', function (Blueprint $table): void {
            $table->string('national_id', 20)->nullable();
        });

        Schema::dropIfExists('boda_kyc_views');
        Schema::dropIfExists('boda_applicant_tokens');
        Schema::dropIfExists('boda_application_items');
        Schema::dropIfExists('boda_applications');
        Schema::dropIfExists('boda_otp_challenges');
    }
};
