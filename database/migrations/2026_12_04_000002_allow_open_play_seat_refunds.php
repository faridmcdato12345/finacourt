<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table): void {
            // MySQL uses the original unique index to support this foreign key.
            // Replace it with a normal lookup index before allowing more than one
            // refund request to reference a group payment.
            $table->dropForeign(['payment_id']);
            $table->dropUnique('refund_requests_payment_id_unique');
            $table->index('payment_id', 'refund_requests_payment_lookup_idx');
            $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete();
            $table->foreignId('booking_id')->nullable()->change();
            $table->foreignId('open_play_participant_id')->nullable()->after('booking_id')
                ->constrained()->restrictOnDelete();
            $table->unique('open_play_participant_id', 'refund_requests_open_play_seat_unique');
        });
    }

    public function down(): void
    {
        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->dropForeign(['payment_id']);
            $table->dropForeign(['open_play_participant_id']);
            $table->dropUnique('refund_requests_open_play_seat_unique');
            $table->dropIndex('refund_requests_payment_lookup_idx');
            $table->dropColumn('open_play_participant_id');
            $table->foreignId('booking_id')->nullable(false)->change();
            $table->unique('payment_id');
            $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete();
        });
    }
};
