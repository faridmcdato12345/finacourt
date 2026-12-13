<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_follow_up_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_partner_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // MySQL TIMESTAMP is capped at 2038. Follow-up reminders are business
            // records, not infrastructure timestamps, so keep the full DATETIME range.
            $table->dateTime('scheduled_at');
            $table->string('next_action', 500);
            $table->string('priority', 16)->default('normal');
            $table->string('status', 16)->default('pending');
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->text('completion_notes')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['sales_partner_profile_id', 'status', 'scheduled_at'], 'sales_follow_up_partner_status_due_idx');
            $table->index(['sales_lead_id', 'status', 'scheduled_at'], 'sales_follow_up_lead_status_due_idx');
        });

        Schema::create('sales_lead_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('activity_type', 40);
            $table->string('channel', 32)->nullable();
            $table->string('outcome', 48)->nullable();
            $table->string('objection_category', 48)->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('occurred_at');
            $table->string('source', 32)->default('partner_reported');
            $table->string('next_action', 500)->nullable();
            $table->foreignId('follow_up_task_id')->nullable()->constrained('sales_follow_up_tasks')->restrictOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['sales_lead_id', 'occurred_at'], 'sales_lead_activity_lead_occurred_idx');
            $table->index(['activity_type', 'occurred_at'], 'sales_lead_activity_type_occurred_idx');
            $table->index(['outcome', 'occurred_at'], 'sales_lead_activity_outcome_occurred_idx');
            $table->index(['objection_category', 'occurred_at'], 'sales_lead_activity_objection_occurred_idx');
        });

        Schema::create('sales_follow_up_task_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_follow_up_task_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 32);
            $table->dateTime('from_scheduled_at')->nullable();
            $table->dateTime('to_scheduled_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['sales_follow_up_task_id', 'created_at'], 'sales_follow_up_event_task_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_follow_up_task_events');
        Schema::dropIfExists('sales_lead_activities');
        Schema::dropIfExists('sales_follow_up_tasks');
    }
};
