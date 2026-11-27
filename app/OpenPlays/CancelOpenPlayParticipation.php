<?php

namespace App\OpenPlays;

use App\Analytics\AnalyticsRecorder;
use App\Enums\OpenPlayParticipantStatus;
use App\Enums\PaymentStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\OpenPlayNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CancelOpenPlayParticipation
{
    public function __construct(
        private readonly OpenPlayCapacity $capacity,
        private readonly AnalyticsRecorder $analytics,
        private readonly OpenPlayNotifier $notifications,
    ) {}

    public function handle(OpenPlay $openPlay, User $player, ?string $reason = null): OpenPlayParticipant
    {
        return DB::transaction(function () use ($openPlay, $player, $reason): OpenPlayParticipant {
            $session = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $participant = OpenPlayParticipant::query()
                ->where('open_play_id', $session->getKey())
                ->where('user_id', $player->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($session->starts_at->isPast() || ! in_array($participant->status, [
                OpenPlayParticipantStatus::PendingPayment,
                OpenPlayParticipantStatus::Confirmed,
            ], true)) {
                throw ValidationException::withMessages(['open_play' => 'This Open Play spot can no longer be cancelled.']);
            }

            $payment = $participant->payments()->latest('id')->lockForUpdate()->first();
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
            }

            $this->capacity->syncStatusLocked($session);
            $participant->refresh();
            $this->analytics->recordOpenPlayCancellation($session, $participant);
            $this->notifications->participantCancelled($participant);

            return $participant;
        }, 5);
    }
}
