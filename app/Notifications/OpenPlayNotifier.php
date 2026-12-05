<?php

namespace App\Notifications;

use App\Enums\MembershipRole;
use App\Enums\OrganizationPermission;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\User;

/**
 * Notification adapter for Open Play.
 *
 * Open Play deliberately uses the same delivery pipeline as bookings rather
 * than a parallel mail-only path.  This keeps email, in-app, and push delivery
 * preferences, queued delivery, and idempotency in one place.
 */
class OpenPlayNotifier
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function confirmed(OpenPlayParticipant $participant): void
    {
        $participant = $participant->purchaseRoot();
        $participant->loadMissing(['user', 'openPlay.venue', 'openPlay.resource']);

        if ($participant->user === null || $participant->confirmation_notified_at !== null) {
            return;
        }

        $session = $participant->openPlay;
        $start = $session->starts_at->setTimezone($session->timezone);
        $this->dispatch($participant, 'booking.confirmed', [
            'title' => 'Open Play spot confirmed',
            'message' => "{$session->title} at {$session->venue->name} on {$start->format('M j')} at {$start->format('g:i A') }. {$participant->group_size} seat(s) are included.",
            'url' => route('player.open-plays.show', $session->reference),
            'action_label' => 'View my spot',
            'open_play_reference' => $session->reference,
        ], 'confirmed');

        $this->notifyManagersOfConfirmation($participant);

        $participant->forceFill(['confirmation_notified_at' => now('UTC')])->saveQuietly();
    }

    public function reminder(OpenPlayParticipant $participant): void
    {
        $participant->loadMissing(['user', 'openPlay.venue']);

        if ($participant->user === null || $participant->reminder_notified_at !== null) {
            return;
        }

        $session = $participant->openPlay;
        $start = $session->starts_at->setTimezone($session->timezone);
        $this->dispatch($participant, 'booking.reminder', [
            'title' => 'Open Play reminder',
            'message' => "{$session->title} starts tomorrow at {$start->format('g:i A')} at {$session->venue->name}.",
            'url' => route('player.open-plays.show', $session->reference),
            'action_label' => 'View my spot',
            'open_play_reference' => $session->reference,
        ], 'reminder');

        $participant->forceFill(['reminder_notified_at' => now('UTC')])->saveQuietly();
    }

    public function participantCancelled(OpenPlayParticipant $participant): void
    {
        $participant->loadMissing(['user', 'openPlay.venue']);

        $root = $participant->purchaseRoot();
        if ($root->user === null) {
            return;
        }

        $this->dispatch($root, 'booking.cancelled', [
            'title' => 'Open Play spot cancelled',
            'message' => "Your place in {$participant->openPlay->title} was cancelled.",
            'url' => route('player.open-plays.show', $participant->openPlay->reference),
            'action_label' => 'View my spot',
            'open_play_reference' => $participant->openPlay->reference,
        ], 'participant-cancelled');
    }

    public function sessionCancelled(OpenPlay $session): void
    {
        $session->loadMissing(['venue', 'participants.user']);

        foreach ($session->participants as $participant) {
            if ($participant->user === null) {
                continue;
            }

            $this->dispatch($participant, 'booking.cancelled', [
                'title' => 'Open Play cancelled',
                'message' => "{$session->title} at {$session->venue->name} was cancelled by the organizer.",
                'url' => route('player.open-plays.show', $session->reference),
                'action_label' => 'View my spot',
                'open_play_reference' => $session->reference,
            ], 'session-cancelled');
        }
    }

    public function paymentNeedsReview(OpenPlayParticipant $participant): void
    {
        $participant->loadMissing(['user', 'openPlay.venue']);
        if ($participant->user === null) {
            return;
        }

        $this->dispatch($participant, 'refund.review_required', [
            'title' => 'Open Play payment needs review',
            'message' => 'We received an Open Play payment after the spot could no longer be confirmed. Our team will review it.',
            'url' => route('player.open-plays.show', $participant->openPlay->reference),
            'action_label' => 'View payment',
            'open_play_reference' => $participant->openPlay->reference,
        ], 'payment-review');
    }

    public function refunded(OpenPlayParticipant $participant): void
    {
        $participant->loadMissing(['user', 'openPlay.venue']);
        if ($participant->user === null) {
            return;
        }

        $this->dispatch($participant, 'payment.refunded', [
            'title' => 'Open Play refund completed',
            'message' => "A refund for {$participant->openPlay->title} was recorded.",
            'url' => route('player.open-plays.show', $participant->openPlay->reference),
            'action_label' => 'View my spot',
            'open_play_reference' => $participant->openPlay->reference,
        ], 'refunded');
    }

    public function refundDeclined(OpenPlayParticipant $participant): void
    {
        $participant->loadMissing(['user', 'openPlay.venue']);
        if ($participant->user === null) {
            return;
        }

        $this->dispatch($participant, 'refund.rejected', [
            'title' => 'Open Play seat refund declined',
            'message' => "The venue declined a refund request for {$participant->openPlay->title}. Your remaining confirmed seats are unchanged.",
            'url' => route('player.open-plays.show', $participant->openPlay->reference),
            'action_label' => 'View my Open Play',
            'open_play_reference' => $participant->openPlay->reference,
        ], 'refund-declined');
    }

    public function refundRequested(OpenPlayParticipant $purchaser, OpenPlayParticipant $seat): void
    {
        $purchaser = $purchaser->purchaseRoot();
        $purchaser->loadMissing(['openPlay.organization.memberships.user', 'openPlay.venue', 'user']);
        $session = $purchaser->openPlay;
        $managers = $session->organization->memberships()
            ->active()
            ->with('user')
            ->get()
            ->filter(fn ($membership): bool => $membership->role === MembershipRole::Owner
                || $membership->hasPermission(OrganizationPermission::ManageBookings))
            ->pluck('user')
            ->filter(fn (?User $user): bool => $user !== null);

        foreach ($managers as $manager) {
            $this->dispatcher->dispatch($manager, 'refund.requested', [
                'title' => 'Open Play seat refund requested',
                'message' => "{$purchaser->displayName()} requested a refund for {$seat->displayName()} in {$session->title}.",
                'url' => route('owner.open-plays.show', $session),
                'action_label' => 'Review seat refund',
                'open_play_reference' => $session->reference,
                'open_play_participant_id' => $seat->getKey(),
            ], venue: $session->venue, occurrence: "open-play:{$seat->getKey()}:refund-request:{$manager->getKey()}");
        }
    }

    public function full(OpenPlay $session): void
    {
        // Capacity state is displayed live. We intentionally do not send a
        // marketing blast merely because a session becomes full.
    }

    /** @param array<string, mixed> $payload */
    private function dispatch(OpenPlayParticipant $participant, string $event, array $payload, string $occurrence): void
    {
        $this->dispatcher->dispatch(
            $participant->user,
            $event,
            $payload,
            venue: $participant->openPlay->venue,
            occurrence: "open-play:{$participant->getKey()}:{$occurrence}",
        );
    }

    private function notifyManagersOfConfirmation(OpenPlayParticipant $participant): void
    {
        $participant = $participant->purchaseRoot();
        $participant->loadMissing(['openPlay.organization.memberships.user', 'openPlay.venue', 'user', 'guestSeats']);
        $session = $participant->openPlay;
        $start = $session->starts_at->setTimezone($session->timezone);
        $managers = $session->organization->memberships()
            ->active()
            ->with('user')
            ->get()
            ->filter(fn ($membership): bool => $membership->role === MembershipRole::Owner
                || $membership->hasPermission(OrganizationPermission::ManageBookings))
            ->pluck('user')
            ->filter(fn (?User $user): bool => $user !== null);

        foreach ($managers as $manager) {
            $this->dispatcher->dispatch($manager, 'booking.confirmed', [
                'title' => 'New Open Play player',
                'message' => "{$participant->user->name} joined {$session->title} with {$participant->group_size} player(s) at {$session->venue->name} on {$start->format('M j')} at {$start->format('g:i A')}.",
                'url' => route('owner.open-plays.show', $session),
                'action_label' => 'View roster',
                'open_play_reference' => $session->reference,
            ], venue: $session->venue, occurrence: "open-play:{$participant->getKey()}:manager:{$manager->getKey()}");
        }
    }
}
