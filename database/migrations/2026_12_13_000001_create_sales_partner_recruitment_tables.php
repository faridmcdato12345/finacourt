<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_partner_recruitment_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('public_recruitment_enabled')->default(false);
            $table->boolean('auto_close_at_verified_venues')->default(true);
            $table->unsignedInteger('verified_venue_threshold')->default(50);
            $table->unsignedInteger('max_active_partners')->nullable();
            $table->string('closure_message', 500)->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::table('sales_partner_recruitment_settings')->insert([
            'id' => 1,
            'public_recruitment_enabled' => false,
            'auto_close_at_verified_venues' => true,
            'verified_venue_threshold' => 50,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        Schema::create('sales_partner_applications', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('first_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('last_name', 100);
            $table->string('email', 255);
            $table->string('normalized_email', 255)->index();
            // Non-null only while an application blocks re-application. MySQL
            // permits many NULLs, so rejected/withdrawn/activated history stays immutable.
            $table->string('active_email_key', 255)->nullable()->unique();
            $table->string('mobile_number', 32);
            $table->string('province', 120);
            $table->string('city', 120);
            $table->string('territory', 160);
            $table->text('reason');
            $table->text('sales_experience')->nullable();
            $table->string('occupation', 160)->nullable();
            $table->text('connections')->nullable();
            $table->text('additional_information')->nullable();
            $table->string('terms_version', 40);
            $table->string('privacy_version', 40);
            $table->timestamp('terms_accepted_at');
            $table->string('status', 40)->index();
            $table->timestamp('email_verified_at')->nullable()->index();
            $table->char('email_verification_token_hash', 64)->nullable()->unique();
            $table->timestamp('email_verification_expires_at')->nullable();
            $table->timestamp('email_verification_sent_at')->nullable();
            // A separate, hash-only token lets an applicant check the limited
            // public state of their application without making an email address
            // a public lookup key.
            $table->char('status_token_hash', 64)->nullable()->unique();
            $table->timestamp('status_expires_at')->nullable();
            $table->timestamp('status_sent_at')->nullable();
            $table->char('activation_token_hash', 64)->nullable()->unique();
            $table->timestamp('activation_expires_at')->nullable();
            $table->timestamp('activation_sent_at')->nullable();
            $table->timestamp('capacity_reserved_at')->nullable()->index();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sales_partner_profile_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'sp_application_status_created_idx');
            $table->index(['province', 'city'], 'sp_application_location_idx');
        });

        Schema::create('sales_partner_application_events', function (Blueprint $table): void {
            $table->id();
            // MySQL limits identifiers to 64 characters. Laravel's generated
            // name for this long table/column pair exceeds that limit.
            $table->foreignId('sales_partner_application_id');
            $table->foreign('sales_partner_application_id', 'sp_app_event_application_fk')
                ->references('id')
                ->on('sales_partner_applications')
                ->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['sales_partner_application_id', 'id'], 'sp_application_events_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_partner_application_events');
        Schema::dropIfExists('sales_partner_applications');
        Schema::dropIfExists('sales_partner_recruitment_settings');
    }
};
