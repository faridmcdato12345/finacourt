<?php

namespace App\OpenPlays;

use App\Analytics\AnalyticsRecorder;
use App\Enums\OpenPlayParticipantStatus;
use App\Enums\PaymentStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\User;
use App\Enums\RefundRequestStatus;
use App\Notifications\OpenPlayNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CancelOpenPlayParticipation
{
    public function __construct(
        private readonly OpenPlayCapacity $capacity,
        private readonly AnalyticsRecorder $analytics,
        private readonly OpenPlayNotifier $notifications,
    ) {}

    public function handle(OpenPlay $openPlay, User $player, ?string $reason = null, ?int $seatId = null): OpenPlayParticipant
    {
        $cancelled = DB::transaction(function () use ($openPlay, $player, $reason, $seatId): OpenPlayParticipant {
            $session = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $root = OpenPlayParticipant::query()
                ->where('open_play_id', $session->getKey())
                ->where('user_id', $player->getKey())
                ->whereNull('group_root_participant_id')
                ->lockForUpdate()
                ->firstOrFail();
            $participant = $seatId === null || $seatId === $root->getKey()
                ? $root
                : OpenPlayParticipant::query()
                    ->where('open_play_id', $session->getKey())
                    ->where('group_root_participant_id', $root->getKey())
                    ->whereKey($seatId)->lockForUpdate()->firstOrFail();

            if ($session->starts_at->isPast() || ! in_array($participant->status, [
                OpenPlayParticipantStatus::PendingPayment,
                OpenPlayParticipantStatus::Confirmed,
            ], true)) {
                throw ValidationException::withMessages(['open_play' => 'This Open Play spot can no longer be cancelled.']);
            }

            $payment = $root->payments()->latest('id')->lockForUpdate()->first();

            if ($payment?->status === PaymentStatus::Pending && $root->group_size > 1) {
                // The provider checkout contains the combined amount. A seat
                // cannot be removed beneath it; cancel the whole unpaid hold
                // and let the purchaser restart with the right group.
                $seats = $root->guestSeats()->lockForUpdate()->get()->push($root);
                $seats->each(fn (OpenPlayParticipant $seat) => $seat->update([
                    'status' => OpenPlayParticipantStatus::Cancelled,
                    'payment_status' => PaymentStatus::Cancelled,
                    'slot_hold_expires_at' => null,
                    'cancelled_at' => now('UTC'),
                    'cancellation_reason' => 'Purchaser cancelled the group checkout before payment.',
                ]));
                $payment->update(['status' => PaymentStatus::Cancelled, 'cancelled_at' => now('UTC')]);
                $payment->transitions()->create([
                    'from_status' => PaymentStatus::Pending, 'to_status' => PaymentStatus::Cancelled,
                    'source' => 'player_open_play_group_cancellation', 'actor_user_id' => $player->getKey(),
                    'note' => 'Purchaser cancelled the group before completing checkout.',
                ]);
                $this->capacity->syncStatusLocked($session);

                return $participant->refresh();
            }
            $eligible = $payment?->status === PaymentStatus::Paid
                && now('UTC')->lessThan($session->cancellation_cutoff_at ?? $session->starts_at);

            $participant->update([
                'status' => OpenPlayParticipantStatus::Cancelled,
                'slot_hold_expires_at' => null,
                'cancelled_at' => now('UTC'),
                'cancellation_reason' => $reason ?: 'Cancelled by player.',
                'refund_eligible' => $eligible,
            ]);

            if ($payment?->status === PaymentStatus::Pending) {
                $payment->update(['status' => PaymentStatus::Cancelled, 'cancelled_at' => now('UTC')]);
                $payment->transitions()->create([
                    'from_status' => PaymentStatus::Pending,
                    'to_status' => PaymentStatus::Cancelled,
                    'source' => 'player_open_play_cancellation',
                    'actor_user_id' => $player->getKey(),
                    'note' => 'Player cancelled before completing checkout.',
                ]);
                $participant->update(['payment_status' => PaymentStatus::Cancelled]);
            } elseif ($eligible && $payment) {
                $payment->update([
                    'requires_review' => true,
                    'review_reason' => 'Player cancelled before the Open Play cutoff. External refund is required.',
                ]);

                // One request belongs to one named seat. The original payment
                // remains paid until the provider confirms its partial refund.
                RefundRequest::query()->firstOrCreate(
                    ['open_play_participant_id' => $participant->getKey()],
                    [
                        'organization_id' => $session->organization_id,
                        'booking_id' => null,
                        'payment_id' => $payment->getKey(),
                        'reference' => 'RFD-'.Str::ulid(),
                        'status' => RefundRequestStatus::Requested,
                        'amount' => $participant->unit_total ?? $participant->total_paid,
                        'currency' => $payment->currency,
                        'reason' => $reason ?: 'Open Play seat cancelled by purchaser.',
                        'requested_by_user_id' => $player->getKey(),
                        'provider' => $payment->provider,
                        'provider_payment_reference' => $payment->provider_payment_reference,
                        'requested_at' => now('UTC'),
                    ],
                );
            }

            $this->capacity->syncStatusLocked($session);
            $participant->refresh();
            $this->analytics->recordOpenPlayCancellation($session, $participant);
            $this->notifications->participantCancelled($participant);

            return $participant;
        }, 5);

        if ($cancelled->refund_eligible) {
            $this->notifications->refundRequested($cancelled->purchaseRoot(), $cancelled);
        }

        return $cancelled;
    }
}
