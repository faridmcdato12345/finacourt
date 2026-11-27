<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('venue_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('database_notification_id')->nullable()->index();
            $table->string('event_type', 100);
            $table->string('category', 40);
            $table->string('channel', 24);
            $table->char('idempotency_key', 64);
            $table->string('status', 24)->default('pending');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('provider_message_id', 255)->nullable();
            $table->json('payload');
            $table->string('failure_reason', 500)->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('skipped_at')->nullable();
            $table->timestamps();
            $table->unique(['recipient_user_id', 'channel', 'idempotency_key'], 'notification_delivery_once_idx');
            $table->index(['status', 'channel', 'queued_at'], 'notification_delivery_queue_idx');
            $table->index(['event_type', 'created_at'], 'notification_delivery_event_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
