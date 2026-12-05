<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->foreignId('group_root_participant_id')->nullable()->after('open_play_id');
            $table->string('guest_name', 120)->nullable()->after('user_id');
            $table->unsignedTinyInteger('seat_number')->default(1)->after('guest_name');
            $table->boolean('is_purchaser')->default(true)->after('seat_number');
            $table->unsignedTinyInteger('group_size')->default(1)->after('is_purchaser');
            $table->decimal('unit_amount', 10, 2)->nullable()->after('amount');
            $table->decimal('unit_service_fee', 10, 2)->nullable()->after('service_fee');
            $table->decimal('unit_total', 10, 2)->nullable()->after('total_paid');
            $table->index(['group_root_participant_id', 'seat_number'], 'open_play_participant_group_seat_idx');
        });

        // MySQL allows multiple NULL values in the existing unique index, so
        // a purchaser remains unique per session while named guest seats can
        // be represented without accounts.
        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreign('group_root_participant_id', 'open_play_participant_group_root_fk')
                ->references('id')->on('open_play_participants')->restrictOnDelete();
        });

        DB::table('open_play_participants')->update([
            'unit_amount' => DB::raw('amount'),
            'unit_service_fee' => DB::raw('service_fee'),
            'unit_total' => DB::raw('total_paid'),
        ]);
    }

    public function down(): void
    {
        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->dropForeign('open_play_participant_group_root_fk');
            $table->dropIndex('open_play_participant_group_seat_idx');
            $table->dropColumn([
                'group_root_participant_id', 'guest_name', 'seat_number', 'is_purchaser',
                'group_size', 'unit_amount', 'unit_service_fee', 'unit_total',
            ]);
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};
