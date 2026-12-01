<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_plays', function (Blueprint $table): void {
            $table->unsignedTinyInteger('players_per_court')->default(4)->after('capacity');
            $table->dateTime('live_started_at')->nullable()->after('completed_at');
            $table->dateTime('live_ended_at')->nullable()->after('live_started_at');
        });

        Schema::create('open_play_resources', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('open_play_id');
            $table->unsignedBigInteger('resource_id');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['open_play_id', 'resource_id'], 'open_play_resource_unique');
            $table->index(['resource_id', 'open_play_id'], 'open_play_resource_lookup_idx');
            $table->foreign('open_play_id', 'op_resource_session_fk')->references('id')->on('open_plays')->restrictOnDelete();
            $table->foreign('resource_id', 'op_resource_court_fk')->references('id')->on('resources')->restrictOnDelete();
        });

        // Existing sessions retain their original court as their first linked court.
        DB::table('open_plays')->orderBy('id')->each(function (object $session): void {
            DB::table('open_play_resources')->insert([
                'open_play_id' => $session->id,
                'resource_id' => $session->resource_id,
                'position' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Schema::create('open_play_live_queue_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('open_play_id');
            $table->unsignedBigInteger('open_play_participant_id');
            $table->string('status', 24)->default('queued'); // queued, playing, paused
            $table->unsignedBigInteger('queue_position')->default(0);
            $table->unsignedInteger('games_played')->default(0);
            $table->dateTime('queued_at')->nullable();
            $table->dateTime('assigned_at')->nullable();
            $table->timestamps();

            $table->unique('open_play_participant_id', 'open_play_live_queue_participant_unique');
            $table->index(['open_play_id', 'status', 'queue_position'], 'open_play_live_queue_order_idx');
            $table->foreign('open_play_id', 'op_live_queue_session_fk')->references('id')->on('open_plays')->restrictOnDelete();
            $table->foreign('open_play_participant_id', 'op_live_queue_player_fk')->references('id')->on('open_play_participants')->restrictOnDelete();
        });

        Schema::create('open_play_live_matches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('open_play_id');
            $table->unsignedBigInteger('resource_id');
            $table->string('status', 24)->default('active'); // active, finished
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->unsignedBigInteger('finished_by_user_id')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['open_play_id', 'status'], 'open_play_live_match_session_status_idx');
            $table->index(['resource_id', 'status'], 'open_play_live_match_resource_status_idx');
            $table->foreign('open_play_id', 'op_live_match_session_fk')->references('id')->on('open_plays')->restrictOnDelete();
            $table->foreign('resource_id', 'op_live_match_court_fk')->references('id')->on('resources')->restrictOnDelete();
            $table->foreign('started_by_user_id', 'op_live_match_starter_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('finished_by_user_id', 'op_live_match_finisher_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('open_play_live_match_participants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('open_play_live_match_id');
            $table->unsignedBigInteger('open_play_participant_id');
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['open_play_live_match_id', 'open_play_participant_id'], 'open_play_live_match_player_unique');
            $table->index('open_play_participant_id', 'open_play_live_match_player_lookup_idx');
            $table->foreign('open_play_live_match_id', 'op_live_match_player_match_fk')->references('id')->on('open_play_live_matches')->restrictOnDelete();
            $table->foreign('open_play_participant_id', 'op_live_match_player_participant_fk')->references('id')->on('open_play_participants')->restrictOnDelete();
        });

        Schema::create('open_play_live_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('open_play_id');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('type', 48);
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['open_play_id', 'created_at'], 'open_play_live_event_session_idx');
            $table->foreign('open_play_id', 'op_live_event_session_fk')->references('id')->on('open_plays')->restrictOnDelete();
            $table->foreign('actor_user_id', 'op_live_event_actor_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_live_events');
        Schema::dropIfExists('open_play_live_match_participants');
        Schema::dropIfExists('open_play_live_matches');
        Schema::dropIfExists('open_play_live_queue_entries');
        Schema::dropIfExists('open_play_resources');

        Schema::table('open_plays', function (Blueprint $table): void {
            $table->dropColumn(['players_per_court', 'live_started_at', 'live_ended_at']);
        });
    }
};
