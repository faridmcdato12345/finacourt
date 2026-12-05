<?php

namespace App\OpenPlays;

use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlayStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayLiveMatch;
use App\Models\OpenPlayLiveQueueEntry;
use App\Models\OpenPlayParticipant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Runs the operational part of an Open Play. It deliberately never changes a
 * booking/payment status: only checked-in, confirmed participants may enter
 * the live queue and all court assignments remain staff actions.
 */
class RunOpenPlaySession
{
    public function start(OpenPlay $openPlay, User $actor): OpenPlay
    {
        return DB::transaction(function () use ($openPlay, $actor): OpenPlay {
            $session = $this->lockSession($openPlay);
            $this->ensureRunnable($session);
            $session->update(['live_started_at' => $session->live_started_at ?? now('UTC')]);

            $session->participants()
                ->where('status', OpenPlayParticipantStatus::CheckedIn)
                ->orderBy('checked_in_at')->orderBy('id')
                ->get()
                ->each(fn (OpenPlayParticipant $participant) => $this->enqueueLocked($session, $participant));

            $this->event($session, $actor, 'session_started');

            return $session->refresh();
        }, 5);
    }

    public function queueParticipant(OpenPlay $openPlay, OpenPlayParticipant $participant): void
    {
        DB::transaction(function () use ($openPlay, $participant): void {
            $session = $this->lockSession($openPlay);
            $lockedParticipant = OpenPlayParticipant::query()->whereKey($participant)->lockForUpdate()->firstOrFail();
            if ($session->live_started_at !== null && $session->live_ended_at === null
                && $lockedParticipant->status === OpenPlayParticipantStatus::CheckedIn) {
                $this->enqueueLocked($session, $lockedParticipant);
            }
        }, 5);
    }

    /** @param array<int, int> $participantIds */
    public function startMatch(OpenPlay $openPlay, User $actor, int $resourceId, array $participantIds): OpenPlayLiveMatch
    {
        return DB::transaction(function () use ($openPlay, $actor, $resourceId, $participantIds): OpenPlayLiveMatch {
            $session = $this->lockSession($openPlay);
            $this->ensureRunnable($session);
            if ($session->live_started_at === null) {
                throw ValidationException::withMessages(['session' => 'Start the live session before assigning a court.']);
            }

            $resourceIds = $this->sessionResourceIds($session);
            if (! in_array($resourceId, $resourceIds, true)) {
                throw ValidationException::withMessages(['resource_id' => 'Choose a court assigned to this Open Play.']);
            }
            if ($session->liveMatches()->where('resource_id', $resourceId)->where('status', 'active')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['resource_id' => 'That court already has an active game.']);
            }

            $ids = collect($participantIds)->map(fn ($id) => (int) $id)->unique()->values();
            if ($ids->count() !== $session->players_per_court) {
                throw ValidationException::withMessages(['participant_ids' => "Select exactly {$session->players_per_court} checked-in players."]);
            }

            $entries = OpenPlayLiveQueueEntry::query()
                ->where('open_play_id', $session->getKey())
                ->whereIn('open_play_participant_id', $ids)
                ->lockForUpdate()->get();
            if ($entries->count() !== $ids->count() || $entries->contains(fn (OpenPlayLiveQueueEntry $entry) => $entry->status !== 'queued')) {
                throw ValidationException::withMessages(['participant_ids' => 'Every selected player must currently be in the queue.']);
            }

            $match = $session->liveMatches()->create([
                'resource_id' => $resourceId,
                'status' => 'active',
                'started_by_user_id' => $actor->getKey(),
                'started_at' => now('UTC'),
            ]);
            $match->players()->attach($ids->mapWithKeys(fn (int $id, int $position) => [$id => ['position' => $position]])->all());
            OpenPlayLiveQueueEntry::query()->whereIn('id', $entries->modelKeys())->update([
                'status' => 'playing', 'assigned_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->event($session, $actor, 'match_started', ['match_id' => $match->getKey(), 'resource_id' => $resourceId, 'participant_ids' => $ids->all()]);

            return $match->load(['resource:id,name', 'players.user:id,name']);
        }, 5);
    }

    public function finishMatch(OpenPlay $openPlay, OpenPlayLiveMatch $match, User $actor): OpenPlayLiveMatch
    {
        return DB::transaction(function () use ($openPlay, $match, $actor): OpenPlayLiveMatch {
            $session = $this->lockSession($openPlay);
            $lockedMatch = OpenPlayLiveMatch::query()->whereKey($match)->where('open_play_id', $session->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedMatch->status !== 'active') {
                throw ValidationException::withMessages(['match' => 'That game has already finished.']);
            }

            $entries = OpenPlayLiveQueueEntry::query()->where('open_play_id', $session->getKey())
                ->whereIn('open_play_participant_id', $lockedMatch->players()->pluck('open_play_participant_id'))
                ->lockForUpdate()->get();
            $lastPosition = (int) OpenPlayLiveQueueEntry::query()->where('open_play_id', $session->getKey())
                ->where('status', 'queued')->lockForUpdate()->max('queue_position');
            foreach ($entries as $entry) {
                $entry->update([
                    'status' => 'queued', 'queue_position' => ++$lastPosition,
                    'games_played' => $entry->games_played + 1, 'queued_at' => now('UTC'), 'assigned_at' => null,
                ]);
            }
            $lockedMatch->update(['status' => 'finished', 'finished_by_user_id' => $actor->getKey(), 'finished_at' => now('UTC')]);
            $this->event($session, $actor, 'match_finished', ['match_id' => $lockedMatch->getKey()]);

            return $lockedMatch->refresh();
        }, 5);
    }

    public function setQueueState(OpenPlay $openPlay, OpenPlayParticipant $participant, User $actor, string $status): void
    {
        DB::transaction(function () use ($openPlay, $participant, $actor, $status): void {
            $session = $this->lockSession($openPlay);
            $entry = OpenPlayLiveQueueEntry::query()->where('open_play_id', $session->getKey())
                ->where('open_play_participant_id', $participant->getKey())->lockForUpdate()->firstOrFail();
            if ($entry->status === 'playing') {
                throw ValidationException::withMessages(['participant' => 'Finish the active game before changing this player’s queue state.']);
            }
            $entry->update(['status' => $status, 'queued_at' => $status === 'queued' ? now('UTC') : $entry->queued_at]);
            $this->event($session, $actor, $status === 'paused' ? 'player_paused' : 'player_requeued', ['participant_id' => $participant->getKey()]);
        }, 5);
    }

    /**
     * Suggest a fair next group without reserving a court or changing the queue.
     * Staff must still explicitly start the suggested match.
     *
     * @return array<string, mixed>
     */
    public function recommendation(OpenPlay $openPlay, int $resourceId): array
    {
        $session = OpenPlay::query()->whereKey($openPlay)->with('resources:id,name')->firstOrFail();

        if ($session->live_started_at === null || $session->live_ended_at !== null) {
            throw ValidationException::withMessages(['session' => 'Start the live session before requesting a fair group.']);
        }

        $resourceIds = $this->sessionResourceIds($session);
        if (! in_array($resourceId, $resourceIds, true)) {
            throw ValidationException::withMessages(['resource_id' => 'Choose a court assigned to this Open Play.']);
        }

        if ($session->liveMatches()->where('resource_id', $resourceId)->where('status', 'active')->exists()) {
            return [
                'available' => false,
                'reason' => 'That court already has an active game.',
                'participant_ids' => [],
                'players' => [],
                'fairness' => $this->completionFairness($session),
            ];
        }

        $queue = $this->queuedEntries($session);
        $fairness = $this->fairnessSummary($queue);
        if ($queue->count() < $session->players_per_court) {
            return [
                'available' => false,
                'reason' => "{$session->players_per_court} checked-in players are needed to start a court game.",
                'participant_ids' => [],
                'players' => [],
                'fairness' => $fairness,
            ];
        }

        $remaining = $session->players_per_court;
        $selected = collect();
        foreach ($queue->groupBy('games_played')->sortKeys() as $sameGameCount) {
            if ($remaining === 0) {
                break;
            }

            // No player with more completed games can be chosen before this
            // cohort. The order within a tied cohort is deliberately shuffled
            // so the same names do not always win a FIFO tie.
            $picked = $sameGameCount->shuffle()->take($remaining);
            $selected = $selected->concat($picked);
            $remaining -= $picked->count();
        }

        $selectedIds = $selected->pluck('open_play_participant_id')->map(fn ($id) => (int) $id)->values();
        $projectedScores = $queue->map(fn (OpenPlayLiveQueueEntry $entry) =>
            $entry->games_played + ($selectedIds->contains((int) $entry->open_play_participant_id) ? 1 : 0)
        );

        return [
            'available' => true,
            'reason' => null,
            'participant_ids' => $selectedIds->all(),
            'players' => $selected->map(fn (OpenPlayLiveQueueEntry $entry) => [
                'participant_id' => $entry->open_play_participant_id,
                'name' => $entry->participant->displayName(),
                'games_played' => $entry->games_played,
            ])->values()->all(),
            'fairness' => $fairness,
            'projected' => $this->scoreSummary($projectedScores),
            'tie_breaker' => 'Players with the same lowest completed-game count are randomly mixed.',
        ];
    }

    /** @return array<string, mixed> */
    public function completionFairness(OpenPlay $openPlay): array
    {
        return $this->fairnessSummary($this->queuedEntries($openPlay));
    }

    /** @return array<string, mixed> */
    public function state(OpenPlay $session, ?OpenPlayParticipant $viewer = null): array
    {
        $session->loadMissing(['resources:id,name', 'liveQueueEntries.participant.user:id,name', 'liveMatches' => fn ($query) => $query->where('status', 'active')->with(['resource:id,name', 'players.user:id,name'])]);
        $queue = $session->liveQueueEntries->where('status', 'queued')->sortBy('queue_position')->values();

        $payload = [
            'started' => $session->live_started_at !== null,
            'ended' => $session->live_ended_at !== null,
            'queue_count' => $queue->count(),
            'queue' => $queue->map(fn (OpenPlayLiveQueueEntry $entry) => [
                'id' => $entry->getKey(), 'participant_id' => $entry->open_play_participant_id,
                'name' => $entry->participant->displayName(), 'position' => $entry->queue_position,
                'games_played' => $entry->games_played,
            ])->values(),
            'paused' => $session->liveQueueEntries->where('status', 'paused')->map(fn (OpenPlayLiveQueueEntry $entry) => [
                'participant_id' => $entry->open_play_participant_id, 'name' => $entry->participant->displayName(),
            ])->values(),
            'matches' => $session->liveMatches->map(fn (OpenPlayLiveMatch $match) => [
                'id' => $match->getKey(), 'court' => $match->resource->name,
                'players' => $match->players->map(fn (OpenPlayParticipant $participant) => ['id' => $participant->getKey(), 'name' => $participant->displayName()])->values(),
            ])->values(),
            'fairness' => $this->fairnessSummary($queue),
        ];

        if ($viewer !== null) {
            $entry = $session->liveQueueEntries->firstWhere('open_play_participant_id', $viewer->getKey());
            $payload['you'] = $entry === null ? null : [
                'status' => $entry->status, 'position' => $entry->status === 'queued' ? $queue->search(fn ($item) => $item->open_play_participant_id === $viewer->getKey()) + 1 : null,
                'games_played' => $entry->games_played,
            ];
            unset($payload['queue'], $payload['paused']);
        }

        return $payload;
    }

    private function lockSession(OpenPlay $openPlay): OpenPlay
    {
        return OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
    }

    private function ensureRunnable(OpenPlay $session): void
    {
        if (in_array($session->status, [OpenPlayStatus::Cancelled, OpenPlayStatus::Completed], true) || $session->live_ended_at !== null) {
            throw ValidationException::withMessages(['session' => 'This Open Play is not available for live operations.']);
        }

        if ($session->starts_at->isFuture()) {
            throw ValidationException::withMessages(['session' => 'The live queue can start when the scheduled session begins.']);
        }
    }

    private function enqueueLocked(OpenPlay $session, OpenPlayParticipant $participant): void
    {
        $entry = OpenPlayLiveQueueEntry::query()->where('open_play_participant_id', $participant->getKey())->lockForUpdate()->first();
        if ($entry !== null) return;
        $position = (int) OpenPlayLiveQueueEntry::query()->where('open_play_id', $session->getKey())->lockForUpdate()->max('queue_position');
        $session->liveQueueEntries()->create([
            'open_play_participant_id' => $participant->getKey(), 'status' => 'queued', 'queue_position' => $position + 1, 'queued_at' => now('UTC'),
        ]);
    }

    /** @return Collection<int, OpenPlayLiveQueueEntry> */
    private function queuedEntries(OpenPlay $session): Collection
    {
        return OpenPlayLiveQueueEntry::query()
            ->where('open_play_id', $session->getKey())
            ->where('status', 'queued')
            ->with('participant.user:id,name')
            ->orderBy('queue_position')
            ->get();
    }

    /**
     * An Open Play used to store only its primary resource_id. Newer sessions
     * also have rows in the open_play_resources pivot so that one session can
     * run across multiple courts. Include both representations while old
     * sessions remain in the system.
     *
     * @return array<int, int>
     */
    private function sessionResourceIds(OpenPlay $session): array
    {
        return $session->resources()
            ->pluck('resources.id')
            ->push($session->resource_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @param Collection<int, OpenPlayLiveQueueEntry> $entries
     * @return array<string, mixed>
     */
    private function fairnessSummary(Collection $entries): array
    {
        return $this->scoreSummary($entries->map(fn (OpenPlayLiveQueueEntry $entry) => $entry->games_played), $entries);
    }

    /** @param Collection<int, int> $scores
     * @param Collection<int, OpenPlayLiveQueueEntry>|null $entries
     * @return array<string, mixed>
     */
    private function scoreSummary(Collection $scores, ?Collection $entries = null): array
    {
        $lowest = $scores->min();
        $highest = $scores->max();

        return [
            'eligible_count' => $scores->count(),
            'lowest_games' => $lowest,
            'highest_games' => $highest,
            'gap' => $scores->isEmpty() ? 0 : $highest - $lowest,
            'requires_completion_confirmation' => ! $scores->isEmpty() && ($highest - $lowest) > 1,
            'players' => $entries?->map(fn (OpenPlayLiveQueueEntry $entry) => [
                'participant_id' => $entry->open_play_participant_id,
                'name' => $entry->participant->displayName(),
                'games_played' => $entry->games_played,
            ])->values()->all() ?? [],
        ];
    }

    /** @param array<string, mixed> $payload */
    private function event(OpenPlay $session, User $actor, string $type, array $payload = []): void
    {
        DB::table('open_play_live_events')->insert([
            'open_play_id' => $session->getKey(), 'actor_user_id' => $actor->getKey(), 'type' => $type,
            'payload' => json_encode($payload), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }
}
