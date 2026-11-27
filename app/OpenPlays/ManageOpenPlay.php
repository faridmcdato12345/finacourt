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
            $resource = $this->lockResource($organization, (int) $data['resource_id']);
            [$window, $attributes] = $this->schedule($resource, $data);
            $publish = (bool) ($data['publish_now'] ?? false);

            if ($publish) {
                $this->ensurePublishable($resource, $window->utcStart, $window->utcEnd);
            }

            return OpenPlay::query()->create([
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
        }, 5);
    }

    /** @param array<string, mixed> $data */
    public function update(OpenPlay $openPlay, array $data): OpenPlay
    {
        return DB::transaction(function () use ($openPlay, $data): OpenPlay {
            $locked = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $resource = $this->lockResource($locked->organization, (int) $data['resource_id']);
            [$window, $attributes] = $this->schedule($resource, $data);
            $risky = $locked->resource_id !== $resource->getKey()
                || ! $locked->starts_at->equalTo($window->utcStart)
                || ! $locked->ends_at->equalTo($window->utcEnd)
                || $locked->price_per_player !== $attributes['price_per_player']
                || $locked->capacity !== $attributes['capacity'];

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
                $this->ensurePublishable($resource, $window->utcStart, $window->utcEnd, $locked->getKey());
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
            $this->capacity->syncStatusLocked($locked);

            return $locked->refresh();
        }, 5);
    }

    public function publish(OpenPlay $openPlay): OpenPlay
    {
        return DB::transaction(function () use ($openPlay): OpenPlay {
            $locked = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $resource = CourtResource::query()->whereKey($locked->resource_id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [OpenPlayStatus::Draft, OpenPlayStatus::Published, OpenPlayStatus::Full], true)) {
                throw ValidationException::withMessages(['session' => 'Only a draft or active Open Play can be published.']);
            }

            $this->ensurePublishable($resource, $locked->starts_at, $locked->ends_at, $locked->getKey());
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
            CourtResource::query()->whereKey($locked->resource_id)->lockForUpdate()->firstOrFail();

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

            $locked->update(['status' => OpenPlayStatus::Completed, 'completed_at' => now('UTC')]);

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

    private function lockResource(Organization $organization, int $resourceId): CourtResource
    {
        $resource = CourtResource::query()
            ->whereKey($resourceId)
            ->whereHas('venue', fn ($query) => $query->where('organization_id', $organization->getKey()))
            ->with(['venue.organization', 'venue.operatingHours', 'sport'])
            ->lockForUpdate()
            ->first();

        if (! $resource) {
            throw (new ModelNotFoundException)->setModel(CourtResource::class, [$resourceId]);
        }

        return $resource;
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
            'skill_level' => $data['skill_level'],
            'visibility' => $data['visibility'],
            'cancellation_cutoff_at' => $cutoff,
        ]];
    }

    private function ensurePublishable(CourtResource $resource, $start, $end, ?int $ignoreId = null): void
    {
        if (! $resource->venue->is_published) {
            throw ValidationException::withMessages(['session' => 'Publish the venue before publishing an Open Play.']);
        }

        if ($this->availability->hasConflict($resource->getKey(), $start, $end, null, $ignoreId)) {
            throw ValidationException::withMessages(['session' => 'That court time overlaps a booking, court block, or another Open Play.']);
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
