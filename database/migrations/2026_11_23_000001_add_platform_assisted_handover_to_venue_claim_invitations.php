<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_claim_invitations', function (Blueprint $table): void {
            $table->string('mode', 40)->default('standard')->after('venue_claim_request_id');
            $table->text('recipient_email')->nullable()->after('mode');
            $table->json('prepared_snapshot')->nullable()->after('recipient_email');
            $table->foreignId('platform_verified_by_user_id')->nullable()->after('created_by_user_id')->constrained('users')->nullOnDelete();
            $table->timestamp('platform_verified_at')->nullable()->after('platform_verified_by_user_id');
            $table->foreignId('accepted_organization_id')->nullable()->after('used_by_user_id')->constrained('organizations')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable()->after('used_at');
            $table->timestamp('handover_confirmed_at')->nullable()->after('accepted_at');

            $table->index(['mode', 'accepted_organization_id', 'handover_confirmed_at'], 'claim_invitation_handover_idx');
        });
    }

    public function down(): void
    {
        Schema::table('venue_claim_invitations', function (Blueprint $table): void {
            $table->dropIndex('claim_invitation_handover_idx');
            $table->dropConstrainedForeignId('accepted_organization_id');
            $table->dropColumn(['mode', 'recipient_email', 'prepared_snapshot', 'platform_verified_at', 'accepted_at', 'handover_confirmed_at']);
            $table->dropConstrainedForeignId('platform_verified_by_user_id');
        });
    }
};
