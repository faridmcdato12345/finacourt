<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_plays', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('resource_id')->constrained('resources')->restrictOnDelete();
            $table->foreignId('sport_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 40)->unique();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->text('rules')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('timezone', 64);
            $table->decimal('price_per_player', 10, 2);
            $table->unsignedSmallInteger('capacity');
            $table->string('skill_level', 32);
            $table->string('visibility', 24)->default('public');
            $table->string('status', 24)->default('draft');
            $table->dateTime('cancellation_cutoff_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->dateTime('full_notified_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'starts_at'], 'open_plays_org_status_start_idx');
            $table->index(['venue_id', 'status', 'starts_at'], 'open_plays_venue_status_start_idx');
            $table->index(['resource_id', 'status', 'starts_at', 'ends_at'], 'open_plays_resource_schedule_idx');
            $table->index(['sport_id', 'visibility', 'status', 'starts_at'], 'open_plays_discovery_idx');
        });

        Schema::create('open_play_participants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('status', 32);
            $table->string('payment_status', 32);
            $table->decimal('amount', 10, 2);
            $table->foreignId('platform_service_fee_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('platform_service_fee_name')->nullable();
            $table->string('platform_service_fee_type', 32)->nullable();
            $table->unsignedInteger('platform_service_fee_rate_basis_points')->nullable();
            $table->decimal('platform_service_fee_fixed_amount', 10, 2)->nullable();
            $table->decimal('service_fee', 10, 2)->default(0);
            $table->decimal('total_paid', 10, 2);
            $table->char('currency', 3)->default('PHP');
            $table->dateTime('slot_hold_expires_at')->nullable();
            $table->dateTime('joined_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('no_show_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->boolean('refund_eligible')->default(false);
            $table->dateTime('confirmation_notified_at')->nullable();
            $table->dateTime('reminder_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['open_play_id', 'user_id']);
            $table->index(['open_play_id', 'status', 'slot_hold_expires_at'], 'open_play_participant_capacity_idx');
            $table->index(['user_id', 'status', 'created_at'], 'open_play_participant_user_idx');
            $table->index(['payment_status', 'created_at'], 'open_play_participant_payment_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('booking_id')->nullable()->change();
            $table->foreignId('open_play_participant_id')
                ->nullable()
                ->after('booking_id')
                ->constrained()
                ->restrictOnDelete();
            $table->index(['open_play_participant_id', 'created_at'], 'payments_open_play_participant_idx');
        });

        Schema::table('owner_settlement_entries', function (Blueprint $table): void {
            $table->foreignId('open_play_participant_id')
                ->nullable()
                ->after('booking_id')
                ->constrained()
                ->nullOnDelete();
            $table->index(['open_play_participant_id', 'type'], 'settlement_open_play_participant_idx');
        });

        Schema::table('analytics_events', function (Blueprint $table): void {
            $table->foreignId('open_play_id')->nullable()->after('booking_id')->constrained()->nullOnDelete();
            $table->foreignId('open_play_participant_id')->nullable()->after('open_play_id')->constrained()->nullOnDelete();
            $table->index(['open_play_id', 'event_type', 'occurred_at'], 'analytics_open_play_type_date_idx');
        });
    }

    public function down(): void
    {
        $openPlayPaymentIds = DB::table('payments')
            ->whereNotNull('open_play_participant_id')
            ->pluck('id');

        if ($openPlayPaymentIds->isNotEmpty()) {
            DB::table('payment_transitions')->whereIn('payment_id', $openPlayPaymentIds)->delete();
            DB::table('owner_settlement_entries')->whereIn('payment_id', $openPlayPaymentIds)->delete();
            DB::table('payments')->whereIn('id', $openPlayPaymentIds)->delete();
        }

        Schema::table('analytics_events', function (Blueprint $table): void {
            $table->dropForeign(['open_play_participant_id']);
            $table->dropForeign(['open_play_id']);
            $table->dropIndex('analytics_open_play_type_date_idx');
            $table->dropColumn(['open_play_participant_id', 'open_play_id']);
        });

        Schema::table('owner_settlement_entries', function (Blueprint $table): void {
            $table->dropForeign(['open_play_participant_id']);
            $table->dropIndex('settlement_open_play_participant_idx');
            $table->dropColumn('open_play_participant_id');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign(['open_play_participant_id']);
            $table->dropIndex('payments_open_play_participant_idx');
            $table->dropColumn('open_play_participant_id');
            $table->foreignId('booking_id')->nullable(false)->change();
        });

        Schema::dropIfExists('open_play_participants');
        Schema::dropIfExists('open_plays');
    }
};
