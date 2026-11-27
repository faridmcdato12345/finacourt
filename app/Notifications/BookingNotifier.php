<?php

namespace App\Notifications;

use App\Enums\BookingStatus;
use App\Enums\MembershipRole;
use App\Enums\OrganizationPermission;
use App\Enums\PaymentMode;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

class BookingNotifier
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function confirmed(Booking $booking): void
    {
        if ($booking->player_user_id === null || $booking->status !== BookingStatus::Confirmed) {
            return;
        }

        $booking->loadMissing(['player', 'venue', 'resource', 'organization']);

        if ($booking->confirmation_notified_at === null) {
            $start = $booking->start_at->setTimezone($booking->timezone);
            $payload = [
                'kind' => 'booking_confirmed',
                'title' => 'Reservation confirmed',
                'message' => "{$booking->venue->name} · {$booking->resource->name} on {$start->format('M j')} at {$start->format('H:i')}.",
                'url' => route('player.bookings.show', $booking->reference),
                'booking_reference' => $booking->reference,
            ];

            $this->deliver($booking, $payload);
            $booking->forceFill(['confirmation_notified_at' => now()])->saveQuietly();
        }

        $this->notifyOwnersOfConfirmation($booking);
    }

    public function paymentReceived(Booking $booking): void
    {
        if ($booking->player_user_id === null || $booking->payment_notified_at !== null) {
            return;
        }

        $booking->loadMissing(['player', 'venue']);
        $payload = [
            'kind' => 'payment_confirmed',
            'title' => 'Payment confirmed',
            'message' => "Payment of {$booking->currency} ".number_format((float) $booking->player_total_amount, 2)." was recorded for {$booking->venue->name}.",
            'url' => route('player.bookings.show', $booking->reference),
            'booking_reference' => $booking->reference,
        ];

        $this->deliver($booking, $payload);
        $booking->forceFill(['payment_notified_at' => now()])->saveQuietly();
    }

    public function paymentFailed(Booking $booking): void
    {
        if ($booking->player_user_id === null) {
            return;
        }

        $booking->loadMissing(['player', 'venue']);
        $this->dispatcher->dispatch($booking->player, 'payment.failed', [
            'title' => 'Payment was not completed',
            'message' => "We could not confirm payment for {$booking->venue->name}. The court time is no longer held.",
            'url' => route('player.bookings.show', $booking->reference),
            'action_label' => 'View booking',
            'booking_reference' => $booking->reference,
        ], $booking, $booking->venue, 'payment-failed');
    }

    public function reminder(Booking $booking): void
    {
        if ($booking->player_user_id === null || $booking->reminder_notified_at !== null) {
            return;
        }

        $booking->loadMissing(['player', 'venue', 'resource']);
        $start = $booking->start_at->setTimezone($booking->timezone);
        $payload = [
            'kind' => 'booking_reminder',
            'title' => 'Court booking tomorrow',
            'message' => "{$booking->venue->name} · {$booking->resource->name} at {$start->format('H:i')} ({$booking->timezone}).",
            'url' => route('player.bookings.show', $booking->reference),
            'booking_reference' => $booking->reference,
        ];

        $this->deliver($booking, $payload);
        $booking->forceFill(['reminder_notified_at' => now()])->saveQuietly();
    }

    public function cancelled(Booking $booking): void
    {
        $booking->loadMissing(['player', 'venue', 'resource', 'organization']);
        $start = $booking->start_at->setTimezone($booking->timezone);
        $payload = [
            'title' => 'Reservation cancelled',
            'message' => "{$booking->venue->name} · {$booking->resource->name} on {$start->format('M j')} at {$start->format('H:i')} was cancelled.",
            'url' => route('player.bookings.show', $booking->reference),
            'action_label' => 'View booking',
            'booking_reference' => $booking->reference,
        ];

        if ($booking->player !== null) {
            $this->dispatcher->dispatch($booking->player, 'booking.cancelled', $payload, $booking, $booking->venue);
        }

        $ownerUrl = route('owner.bookings.index', ['date' => $start->toDateString()]);
        foreach ($this->bookingManagers($booking) as $manager) {
            $this->dispatcher->dispatch($manager, 'booking.cancelled', [
                ...$payload,
                'message' => "A reservation at {$booking->venue->name} on {$start->format('M j')} at {$start->format('H:i')} was cancelled.",
                'url' => $ownerUrl,
                'action_label' => 'View bookings',
            ], $booking, $booking->venue, 'manager');
        }
    }

    /** @param array<string, string> $payload */
    private function deliver(Booking $booking, array $payload): void
    {
        $event = match ($payload['kind']) {
            'booking_confirmed' => 'booking.confirmed',
            'payment_confirmed' => 'payment.confirmed',
            'booking_reminder' => 'booking.reminder',
        };
        $this->dispatcher->dispatch($booking->player, $event, $payload, $booking, $booking->venue);
    }

    private function notifyOwnersOfConfirmation(Booking $booking): void
    {
        if ($booking->owner_confirmation_notified_at !== null) {
            return;
        }

        $members = $booking->organization->memberships()
            ->active()
            ->with('user')
            ->get()
            ->filter(fn ($membership): bool => $membership->role === MembershipRole::Owner || $membership->hasPermission(OrganizationPermission::ManageBookings));
        $owners = $members->where('role', MembershipRole::Owner)->pluck('user')->filter(fn (User $user): bool => filled($user->email));
        $staff = $members->where('role', MembershipRole::Staff)->pluck('user');

        if ($owners->isEmpty() && $staff->isEmpty()) {
            return;
        }

        $start = $booking->start_at->setTimezone($booking->timezone);
        $end = $booking->end_at->setTimezone($booking->timezone);
        $ownerUrl = route('owner.bookings.index', ['date' => $start->toDateString()]);
        $operationalPayload = [
            'title' => 'New confirmed booking',
            'message' => "{$booking->customer_name} booked {$booking->venue->name} · {$booking->resource->name} on {$start->format('M j')} at {$start->format('H:i')}.",
            'url' => $ownerUrl,
            'action_label' => 'View booking',
            'booking_reference' => $booking->reference,
        ];

        foreach ($owners as $owner) {
            $this->dispatcher->dispatch($owner, 'booking.confirmed', $operationalPayload, $booking, $booking->venue, 'owner', ['in_app', 'web_push']);
        }
        foreach ($staff as $member) {
            $this->dispatcher->dispatch($member, 'booking.confirmed', $operationalPayload, $booking, $booking->venue, 'staff');
        }

        // Keep the detailed owner email while newer channels use the central
        // dispatcher. This avoids a duplicate email during the migration.
        if ($owners->isEmpty()) {
            $booking->forceFill(['owner_confirmation_notified_at' => now()])->saveQuietly();

            return;
        }

        $paymentLabel = $booking->payment_mode === PaymentMode::HostedCheckout
            ? 'Paid online'
            : 'Pay at the venue';

        Notification::send($owners, new OwnerBookingConfirmedNotification(
            bookingReference: $booking->reference,
            organizationName: $booking->organization->name,
            venueName: $booking->venue->name,
            courtName: $booking->resource->name,
            playerName: $booking->customer_name,
            playerEmail: $booking->customer_email,
            playerPhone: $booking->customer_phone,
            date: $start->format('D, M j, Y'),
            time: $start->format('H:i').'–'.$end->format('H:i'),
            timezone: $booking->timezone,
            paymentLabel: $paymentLabel,
            bookingValue: $booking->currency.' '.number_format((float) $booking->total_amount, 2),
            ownerBookingUrl: route('owner.bookings.index', ['date' => $start->toDateString()]),
        ));

        // Confirmation callers hold the booking row lock. Recording the queue
        // handoff inside that transaction prevents player retries or duplicate
        // provider webhooks from scheduling the same owner email twice.
        $booking->forceFill(['owner_confirmation_notified_at' => now()])->saveQuietly();
    }

    /** @return Collection<int, User> */
    private function bookingManagers(Booking $booking): Collection
    {
        return $booking->organization->memberships()
            ->active()
            ->with('user')
            ->get()
            ->filter(fn ($membership): bool => $membership->role === MembershipRole::Owner || $membership->hasPermission(OrganizationPermission::ManageBookings))
            ->pluck('user')
            ->filter();
    }
}
