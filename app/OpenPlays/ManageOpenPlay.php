<?php

namespace App\OpenPlays;

use App\Analytics\AnalyticsRecorder;
use App\Bookings\AvailabilityService;
use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlayStatus;
use App\Enums\PaymentStatus;
use App\Models\CourtResource;
use App\Models\OpenPlay;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\OpenPlayNotifier;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageOpenPlay
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly OpenPlayCapacity $capacity,
        private readonly OpenPlayLoyalty $loyalty,
        private readonly AnalyticsRecorder $analytics,
        private readonly OpenPlayNotifier $notifications,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(Organization $organization, User $creator, array $data): OpenPlay
    {
        return DB::transaction(function () use ($organization, $creator, $data): OpenPlay {
            $resources = $this->lockResources($organization, $data['resource_ids']);
            $resource = $resources->first();
            [$window, $attributes] = $this->schedule($resource, $data);
            $this->ensureCompatibleResources($resources);

            foreach ($resources as $selected) {
                $this->availability->ensureBookable($selected, $window);
            }
            $publish = (bool) ($data['publish_now'] ?? false);

            if ($publish) {
                $this->ensurePublishable($resources, $window->utcStart, $window->utcEnd);
            }

            $session = OpenPlay::query()->create([
                'organization_id' => $organization->getKey(),
                'venue_id' => $resource->venue_id,
                'resource_id' => $resource->getKey(),
                'sport_id' => $resource->sport_id,
                'created_by_user_id' => $creator->getKey(),
                'reference' => $this->reference(),
                ...$attributes,
                ...$this->loyaltySnapshot($resource, (bool) ($data['loyalty_eligible'] ?? false)),
                'status' => $publish ? OpenPlayStatus::Published : OpenPlayStatus::Draft,
                'published_at' => $publish ? now('UTC') : null,
            ]);

            $session->resources()->attach($resources->values()->mapWithKeys(
                fn (CourtResource $selected, int $position) => [$selected->getKey() => ['position' => $position]],
            )->all());

            return $session->load('resources');
        }, 5);
    }

    /** @param array<string, mixed> $data */
    public function update(OpenPlay $openPlay, array $data): OpenPlay
    {
        return DB::transaction(function () use ($openPlay, $data): OpenPlay {
            $locked = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $resources = $this->lockResources($locked->organization, $data['resource_ids']);
            $resource = $resources->first();
            [$window, $attributes] = $this->schedule($resource, $data);
            $this->ensureCompatibleResources($resources);
            foreach ($resources as $selected) {
                $this->availability->ensureBookable($selected, $window);
            }
            $currentResourceIds = $locked->resources()->orderBy('resources.id')->pluck('resources.id')->map(fn ($id) => (int) $id)->all();
            if ($currentResourceIds === []) {
                $currentResourceIds = [(int) $locked->resource_id];
            }
            $nextResourceIds = $resources->pluck('id')->map(fn ($id) => (int) $id)->all();
            $risky = $currentResourceIds !== $nextResourceIds
                || ! $locked->starts_at->equalTo($window->utcStart)
                || ! $locked->ends_at->equalTo($window->utcEnd)
                || $locked->price_per_player !== $attributes['price_per_player']
                || $locked->capacity !== $attributes['capacity']
                || $locked->players_per_court !== $attributes['players_per_court'];

            $hasCommittedPlayers = $locked->participants()->where(function ($query): void {
                $query->where('payment_status', PaymentStatus::Paid)
                    ->orWhere(function ($query): void {
                        $query->where('status', OpenPlayParticipantStatus::PendingPayment)
                            ->where('slot_hold_expires_at', '>', now('UTC'));
                    });
            })->exists();

            if ($risky && (in_array($locked->status, [OpenPlayStatus::Published, OpenPlayStatus::Full], true) || $hasCommittedPlayers)) {
                throw ValidationException::withMessages([
                    'session' => 'Court, schedule, price, and capacity cannot change after publishing or while a player has an active checkout hold or payment. Cancel this session and create a new one instead.',
                ]);
            }

            if (in_array($locked->status, [OpenPlayStatus::Published, OpenPlayStatus::Full], true)) {
                $this->ensurePublishable($resources, $window->utcStart, $window->utcEnd, $locked->getKey());
            }

            if ($attributes['capacity'] < $locked->confirmedCount()) {
                throw ValidationException::withMessages(['capacity' => 'Capacity cannot be lower than the confirmed player count.']);
            }

            $locked->update([
                'venue_id' => $resource->venue_id,
                'resource_id' => $resource->getKey(),
                'sport_id' => $resource->sport_id,
                ...$attributes,
                ...$this->loyaltySnapshot($resource, (bool) ($data['loyalty_eligible'] ?? false)),
            ]);
            $locked->resources()->sync($resources->values()->mapWithKeys(
                fn (CourtResource $selected, int $position) => [$selected->getKey() => ['position' => $position]],
            )->all());
            $this->capacity->syncStatusLocked($locked);

            return $locked->refresh()->load('resources');
        }, 5);
    }

    public function publish(OpenPlay $openPlay): OpenPlay
    {
        return DB::transaction(function () use ($openPlay): OpenPlay {
            $locked = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $resources = $this->lockedSessionResources($locked);

            if (! in_array($locked->status, [OpenPlayStatus::Draft, OpenPlayStatus::Published, OpenPlayStatus::Full], true)) {
                throw ValidationException::withMessages(['session' => 'Only a draft or active Open Play can be published.']);
            }

            $this->ensurePublishable($resources, $locked->starts_at, $locked->ends_at, $locked->getKey());
            $locked->update([
                'status' => OpenPlayStatus::Published,
                'published_at' => $locked->published_at ?? now('UTC'),
            ]);

            return $locked->refresh();
        }, 5);
    }

    public function cancel(OpenPlay $openPlay, User $actor, string $reason): OpenPlay
    {
        return DB::transaction(function () use ($openPlay, $actor, $reason): OpenPlay {
            $locked = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $this->lockedSessionResources($locked);

            if (in_array($locked->status, [OpenPlayStatus::Cancelled, OpenPlayStatus::Completed], true)) {
                throw ValidationException::withMessages(['session' => 'This Open Play can no longer be cancelled.']);
            }

            $participants = $locked->participants()->with('payments')->lockForUpdate()->get();

            foreach ($participants as $participant) {
                $paidPayments = $participant->payments->filter(fn ($payment) => $payment->status === PaymentStatus::Paid);
                $pendingPayments = $participant->payments->filter(fn ($payment) => $payment->status === PaymentStatus::Pending);

                foreach ($pendingPayments as $pendingPayment) {
                    $pendingPayment->update([
                        'status' => PaymentStatus::Cancelled,
                        'cancelled_at' => now('UTC'),
                    ]);
                    $pendingPayment->transitions()->create([
                        'from_status' => PaymentStatus::Pending,
                        'to_status' => PaymentStatus::Cancelled,
                        'source' => 'owner_open_play_cancellation',
                        'actor_user_id' => $actor->getKey(),
                        'note' => 'Organizer cancelled the Open Play before checkout completed.',
                    ]);
                }

                $participant->update([
                    'status' => OpenPlayParticipantStatus::Cancelled,
                    'payment_status' => $paidPayments->isNotEmpty() ? PaymentStatus::Paid : ($pendingPayments->isNotEmpty() ? PaymentStatus::Cancelled : $participant->payment_status),
                    'slot_hold_expires_at' => null,
                    'cancelled_at' => now('UTC'),
                    'cancellation_reason' => 'Session cancelled by the organizer: '.$reason,
                    'refund_eligible' => $paidPayments->isNotEmpty(),
                ]);

                foreach ($paidPayments as $paidPayment) {
                    $paidPayment->update([
                        'requires_review' => true,
                        'review_reason' => 'Open Play was cancelled by the organizer. External refund is required.',
                    ]);
                }
            }

            $locked->update([
                'status' => OpenPlayStatus::Cancelled,
                'cancelled_at' => now('UTC'),
                'cancellation_reason' => $reason,
                'live_ended_at' => $locked->live_ended_at ?? now('UTC'),
            ]);

            $this->analytics->recordOpenPlayCancellation($locked);
            $this->notifications->sessionCancelled($locked);

            return $locked->refresh();
        }, 5);
    }

    public function complete(OpenPlay $openPlay): OpenPlay
    {
        return DB::transaction(function () use ($openPlay): OpenPlay {
            $locked = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();

            if ($locked->ends_at->isFuture()) {
                throw ValidationException::withMessages(['session' => 'An Open Play can only be completed after it ends.']);
            }

            if (in_array($locked->status, [OpenPlayStatus::Cancelled, OpenPlayStatus::Completed], true)) {
                throw ValidationException::withMessages(['session' => 'This Open Play cannot be completed from its current status.']);
            }

            if ($locked->liveMatches()->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['session' => 'Finish every active court game before completing this Open Play.']);
            }

            $locked->update([
                'status' => OpenPlayStatus::Completed,
                'completed_at' => now('UTC'),
                'live_ended_at' => $locked->live_ended_at ?? now('UTC'),
            ]);

            // Completion is the final guard: a player must be checked in, have
            // paid online, and be on a session explicitly opted into the
            // separate Open Play program before a stamp can exist.
            $locked->participants()
                ->where('status', OpenPlayParticipantStatus::CheckedIn)
                ->get()
                ->each(fn ($participant) => $this->loyalty->award($participant));

            return $locked->refresh();
        }, 5);
    }

    /** @param array<string, mixed> $data
     * @return array{0: \App\Bookings\BookingWindow, 1: array<string, mixed>}
     */
    private function schedule(CourtResource $resource, array $data): array
    {
        $window = $this->availability->window(
            $resource,
            $data['session_date'],
            $data['start_time'],
            $data['end_time'],
        );
        $this->availability->ensureBookable($resource, $window);
        $cutoff = $window->utcStart->subHours((int) config('open_play.cancellation_cutoff_hours', 12));

        return [$window, [
            'title' => $data['title'],
            'description' => ($data['description'] ?? null) ?: null,
            'rules' => ($data['rules'] ?? null) ?: null,
            'starts_at' => $window->utcStart,
            'ends_at' => $window->utcEnd,
            'timezone' => $resource->venue->organization->timezone,
            'price_per_player' => Money::format(Money::cents((string) $data['price_per_player'])),
            'capacity' => (int) $data['capacity'],
            'players_per_court' => (int) $data['players_per_court'],
            'skill_level' => $data['skill_level'],
            'visibility' => $data['visibility'],
            'cancellation_cutoff_at' => $cutoff,
        ]];
    }

    /** @param Collection<int, CourtResource> $resources */
    private function ensurePublishable(Collection $resources, $start, $end, ?int $ignoreId = null): void
    {
        if ($resources->contains(fn (CourtResource $resource) => ! $resource->venue->is_published)) {
            throw ValidationException::withMessages(['session' => 'Publish the venue before publishing an Open Play.']);
        }

        foreach ($resources as $resource) {
            if ($this->availability->hasConflict($resource->getKey(), $start, $end, null, $ignoreId)) {
                throw ValidationException::withMessages(['session' => "{$resource->name} overlaps a booking, court block, or another Open Play."]);
            }
        }
    }

    /** @param array<int, mixed> $resourceIds @return Collection<int, CourtResource> */
    private function lockResources(Organization $organization, array $resourceIds): Collection
    {
        $ids = collect($resourceIds)->map(fn ($id) => (int) $id)->unique()->sort()->values();
        $resources = CourtResource::query()
            ->whereIn('id', $ids)
            ->whereHas('venue', fn ($query) => $query->where('organization_id', $organization->getKey()))
            ->with(['venue.organization', 'venue.operatingHours', 'sport'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($resources->count() !== $ids->count()) {
            throw (new ModelNotFoundException)->setModel(CourtResource::class, $ids->all());
        }

        return $resources;
    }

    /** @return Collection<int, CourtResource> */
    private function lockedSessionResources(OpenPlay $session): Collection
    {
        $ids = $session->resources()->pluck('resources.id')->all();
        if ($ids === []) {
            $ids = [$session->resource_id];
        }

        return CourtResource::query()->whereIn('id', $ids)->with(['venue.organization', 'venue.operatingHours', 'sport'])
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** @param Collection<int, CourtResource> $resources */
    private function ensureCompatibleResources(Collection $resources): void
    {
        $primary = $resources->first();
        if ($resources->contains(fn (CourtResource $resource) => $resource->venue_id !== $primary->venue_id || $resource->sport_id !== $primary->sport_id)) {
            throw ValidationException::withMessages(['resource_ids' => 'Open Play courts must belong to one venue and one sport.']);
        }
    }

    private function reference(): string
    {
        do {
            $reference = 'OP-'.Str::ulid();
        } while (OpenPlay::query()->where('reference', $reference)->exists());

        return $reference;
    }

    /** @return array<string, mixed> */
    private function loyaltySnapshot(CourtResource $resource, bool $eligible): array
    {
        $venue = $resource->venue;

        if (! $eligible || ! $venue->open_play_loyalty_active) {
            return [
                'loyalty_eligible' => false,
                'loyalty_terms_version' => null,
                'loyalty_stamps_required' => null,
                'loyalty_discount_percent' => null,
                'loyalty_discount_cap' => null,
            ];
        }

        return [
            'loyalty_eligible' => true,
            'loyalty_terms_version' => $venue->open_play_loyalty_terms_version,
            'loyalty_stamps_required' => $venue->open_play_loyalty_stamps_required,
            'loyalty_discount_percent' => $venue->open_play_loyalty_discount_percent,
            'loyalty_discount_cap' => $venue->open_play_loyalty_discount_cap,
        ];
    }
}
