<?php

namespace App\Payments;

use App\Analytics\AnalyticsRecorder;
use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlayStatus;
use App\Enums\PaymentStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\OpenPlayNotifier;
use App\OpenPlays\OpenPlayCapacity;
use App\OpenPlays\OpenPlayLoyalty;
use App\Settlements\OwnerSettlementLedger;
use Illuminate\Validation\ValidationException;

class ApplyOpenPlayPaymentTransition
{
    public function __construct(
        private readonly OpenPlayCapacity $capacity,
        private readonly OpenPlayLoyalty $loyalty,
        private readonly OwnerSettlementLedger $settlements,
        private readonly AnalyticsRecorder $analytics,
        private readonly OpenPlayNotifier $notifications,
    ) {}

    /** Caller must lock Open Play, participant, and payment in that order.
     * @param  array<string, mixed>|null  $metadata
     */
    public function handleLocked(
        Payment $payment,
        OpenPlayParticipant $participant,
        OpenPlay $openPlay,
        PaymentStatus $target,
        string $source,
        ?User $actor = null,
        ?string $externalEventId = null,
        ?string $note = null,
        ?array $metadata = null,
    ): Payment {
        $from = $payment->status;

        if ($from === $target && $externalEventId === null) {
            return $payment;
        }

        if ($from !== $target && ! $this->allows($from, $target)) {
            throw ValidationException::withMessages([
                'payment' => "Payment cannot move from {$from->label()} to {$target->label()}.",
            ]);
        }

        // Payments always belong to the purchaser/root seat. A webhook must
        // transition every guest seat atomically with that one payment.
        $participant = $participant->purchaseRoot();
        $guestSeats = $participant->guestSeats()->lockForUpdate()->get();

        $isCurrentAttempt = ! $participant->payments()
            ->where('id', '>', $payment->getKey())
            ->exists();
        $attributes = ['status' => $target];
        $participantAttributes = $isCurrentAttempt ? ['payment_status' => $target] : [];
        $now = now('UTC');
        $becameConfirmed = false;

        if ($target === PaymentStatus::Paid) {
            $attributes['paid_at'] = $payment->paid_at ?? $now;
            $attributes['verified_by_user_id'] = $actor?->getKey();

            if ($isCurrentAttempt
                && $participant->status === OpenPlayParticipantStatus::PendingPayment
                && $participant->slot_hold_expires_at?->isFuture() === true
                && in_array($openPlay->status, [OpenPlayStatus::Published, OpenPlayStatus::Full], true)) {
                $participantAttributes += [
                    'status' => OpenPlayParticipantStatus::Confirmed,
                    'slot_hold_expires_at' => null,
                    'joined_at' => $participant->joined_at ?? $now,
                ];
                $guestSeats->each(fn (OpenPlayParticipant $seat) => $seat->update([
                    'status' => OpenPlayParticipantStatus::Confirmed,
                    'payment_status' => PaymentStatus::Paid,
                    'slot_hold_expires_at' => null,
                    'joined_at' => $seat->joined_at ?? $now,
                ]));
                $becameConfirmed = true;
            } elseif (! $isCurrentAttempt) {
                $attributes['requires_review'] = true;
                $attributes['review_reason'] = 'Payment arrived for an older Open Play checkout attempt. It did not change the player’s current spot and requires refund review.';
            } elseif (! in_array($participant->status, [
                OpenPlayParticipantStatus::Confirmed,
                OpenPlayParticipantStatus::CheckedIn,
                OpenPlayParticipantStatus::NoShow,
            ], true)) {
                $attributes['requires_review'] = true;
                $attributes['review_reason'] = 'Payment arrived after the Open Play spot hold or session stopped being active. Refund review is required.';
            }
        }

        if ($target === PaymentStatus::Failed || $target === PaymentStatus::Cancelled) {
            $attributes[$target === PaymentStatus::Failed ? 'failed_at' : 'cancelled_at'] = $now;

            if ($isCurrentAttempt && (
                $participant->status === OpenPlayParticipantStatus::PendingPayment
                || ($payment->mode === \App\Enums\PaymentMode::PayAtVenue && $participant->status === OpenPlayParticipantStatus::Confirmed)
            )) {
                $participantAttributes += [
                    'status' => OpenPlayParticipantStatus::Expired,
                    'slot_hold_expires_at' => null,
                    'cancelled_at' => $now,
                    'cancellation_reason' => $target === PaymentStatus::Failed
                        ? ($payment->mode === \App\Enums\PaymentMode::PayAtVenue
                            ? 'Venue payment was not received.'
                            : 'Online payment failed.')
                        : 'Online payment was cancelled.',
                ];
                $guestSeats->each(fn (OpenPlayParticipant $seat) => $seat->update([
                    'status' => OpenPlayParticipantStatus::Expired,
                    'payment_status' => $target,
                    'slot_hold_expires_at' => null,
                    'cancelled_at' => $now,
                    'cancellation_reason' => $target === PaymentStatus::Failed ? 'Online group payment failed.' : 'Online group payment was cancelled.',
                ]));
            }
        }

        if ($target === PaymentStatus::Refunded) {
            $attributes += [
                'refunded_at' => $now,
                'refunded_amount' => $payment->amount,
                'requires_review' => false,
                'review_reason' => null,
            ];
        }

        $payment->update($attributes);
        $participant->update($participantAttributes);
        $payment->transitions()->create([
            'from_status' => $from,
            'to_status' => $target,
            'source' => $source,
            'actor_user_id' => $actor?->getKey(),
            'external_event_id' => $externalEventId,
            'note' => $note,
            'metadata' => $metadata,
        ]);

        $this->capacity->syncStatusLocked($openPlay);

        if ($target === PaymentStatus::Paid && ! $payment->requires_review) {
            $this->settlements->recordPaidPayment($payment);
        } elseif ($target === PaymentStatus::Refunded) {
            $this->settlements->recordRefund($payment, $actor);
            $this->loyalty->reverse($participant);
        }

        if ($becameConfirmed) {
            $participant->refresh();
            $this->analytics->recordOpenPlayJoinPaid($participant);
            $this->notifications->confirmed($participant);

            if ($this->capacity->confirmed($openPlay) >= $openPlay->capacity) {
                $this->analytics->recordOpenPlayFull($openPlay);
                $this->notifications->full($openPlay->refresh());
            }
        } elseif ($target === PaymentStatus::Paid && $payment->requires_review && $from !== $target) {
            $this->notifications->paymentNeedsReview($participant->refresh());
        } elseif ($target === PaymentStatus::Refunded && $from !== $target) {
            $this->notifications->refunded($participant->refresh());
        } elseif ($isCurrentAttempt && in_array($target, [PaymentStatus::Failed, PaymentStatus::Cancelled], true) && $from !== $target) {
            $this->analytics->recordOpenPlayJoinFailed($participant->refresh());
        }

        return $payment->refresh();
    }

    private function allows(PaymentStatus $from, PaymentStatus $to): bool
    {
        return match ($from) {
            PaymentStatus::Pending => in_array($to, [PaymentStatus::Paid, PaymentStatus::Failed, PaymentStatus::Cancelled], true),
            PaymentStatus::Failed, PaymentStatus::Cancelled => $to === PaymentStatus::Paid,
            PaymentStatus::Paid => $to === PaymentStatus::Refunded,
            PaymentStatus::Refunded => false,
        };
    }
}
