<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venues', function (Blueprint $table): void {
            $table->boolean('open_play_loyalty_active')->default(false)->after('loyalty_active');
            $table->unsignedInteger('open_play_loyalty_terms_version')->default(1)->after('open_play_loyalty_active');
            $table->unsignedTinyInteger('open_play_loyalty_stamps_required')->default(5)->after('open_play_loyalty_terms_version');
            $table->decimal('open_play_loyalty_discount_percent', 5, 2)->default(10)->after('open_play_loyalty_stamps_required');
            $table->decimal('open_play_loyalty_discount_cap', 12, 2)->default(100)->after('open_play_loyalty_discount_percent');
        });

        Schema::table('open_plays', function (Blueprint $table): void {
            // A published session snapshots the reward terms. Pausing the venue
            // program later must not withdraw a promise already made to players.
            $table->boolean('loyalty_eligible')->default(false)->after('full_notified_at');
            $table->unsignedInteger('loyalty_terms_version')->nullable()->after('loyalty_eligible');
            $table->unsignedTinyInteger('loyalty_stamps_required')->nullable()->after('loyalty_terms_version');
            $table->decimal('loyalty_discount_percent', 5, 2)->nullable()->after('loyalty_stamps_required');
            $table->decimal('loyalty_discount_cap', 12, 2)->nullable()->after('loyalty_discount_percent');
        });

        Schema::create('open_play_loyalty_stamps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('venue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('open_play_participant_id')->unique()->constrained()->cascadeOnDelete();
            $table->date('local_play_date');
            $table->unsignedInteger('terms_version');
            $table->unsignedTinyInteger('stamps_required');
            $table->decimal('discount_percent', 5, 2);
            $table->decimal('discount_cap', 12, 2);
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['venue_id', 'player_user_id', 'reversed_at'], 'open_play_stamp_balance_idx');
            $table->index(['venue_id', 'player_user_id', 'local_play_date'], 'open_play_stamp_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_loyalty_stamps');

        Schema::table('open_plays', function (Blueprint $table): void {
            $table->dropColumn([
                'loyalty_eligible', 'loyalty_terms_version', 'loyalty_stamps_required',
                'loyalty_discount_percent', 'loyalty_discount_cap',
            ]);
        });

        Schema::table('venues', function (Blueprint $table): void {
            $table->dropColumn([
                'open_play_loyalty_active', 'open_play_loyalty_terms_version',
                'open_play_loyalty_stamps_required', 'open_play_loyalty_discount_percent',
                'open_play_loyalty_discount_cap',
            ]);
        });
    }
};
