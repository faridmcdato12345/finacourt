<?php

namespace App\OpenPlays;

use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlayStatus;
use App\Enums\PaymentStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;

class OpenPlayCapacity
{
    /** Expire stale holds while the caller owns the Open Play row lock. */
    public function expireLocked(OpenPlay $openPlay): int
    {
        // Payment is attached only to the purchaser/root row. Expire each
        // checkout once, then release every named seat in that checkout.
        $expired = $openPlay->participants()
            ->where('status', OpenPlayParticipantStatus::PendingPayment)
            ->whereNull('group_root_participant_id')
            ->where('slot_hold_expires_at', '<=', now('UTC'))
            ->lockForUpdate()
            ->get();

        foreach ($expired as $participant) {
            $attributes = [
                'status' => OpenPlayParticipantStatus::Expired,
                'payment_status' => PaymentStatus::Cancelled,
                'slot_hold_expires_at' => null,
                'cancelled_at' => now('UTC'),
                'cancellation_reason' => 'Checkout hold expired before verified payment.',
            ];
            $participant->update($attributes);
            $participant->guestSeats()->update($attributes);

            $payment = $participant->payments()
                ->where('status', PaymentStatus::Pending)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($payment) {
                $payment->update([
                    'status' => PaymentStatus::Cancelled,
                    'cancelled_at' => now('UTC'),
                ]);
                $payment->transitions()->create([
                    'from_status' => PaymentStatus::Pending,
                    'to_status' => PaymentStatus::Cancelled,
                    'source' => 'open_play_hold_expiry',
                    'note' => 'Open Play checkout hold expired.',
                ]);
            }
        }

        $this->syncStatusLocked($openPlay);

        return $expired->count();
    }

    public function occupiedLocked(OpenPlay $openPlay): int
    {
        return $openPlay->participants()
            ->where(function ($query): void {
                $query->whereIn('status', [
                    OpenPlayParticipantStatus::Confirmed,
                    OpenPlayParticipantStatus::CheckedIn,
                    OpenPlayParticipantStatus::NoShow,
                ])->orWhere(function ($query): void {
                    $query->where('status', OpenPlayParticipantStatus::PendingPayment)
                        ->where('slot_hold_expires_at', '>', now('UTC'));
                });
            })
            ->count();
    }

    public function confirmed(OpenPlay $openPlay): int
    {
        return $openPlay->participants()
            ->whereIn('status', [
                OpenPlayParticipantStatus::Confirmed,
                OpenPlayParticipantStatus::CheckedIn,
                OpenPlayParticipantStatus::NoShow,
            ])->count();
    }

    public function syncStatusLocked(OpenPlay $openPlay): void
    {
        if (! in_array($openPlay->status, [OpenPlayStatus::Published, OpenPlayStatus::Full], true)) {
            return;
        }

        $target = $this->occupiedLocked($openPlay) >= $openPlay->capacity
            ? OpenPlayStatus::Full
            : OpenPlayStatus::Published;

        if ($openPlay->status !== $target) {
            $openPlay->update(['status' => $target]);
        }
    }

    public function releaseParticipantLocked(OpenPlayParticipant $participant, string $reason): void
    {
        $root = $participant->purchaseRoot();
        $attributes = [
            'status' => OpenPlayParticipantStatus::Expired,
            'payment_status' => PaymentStatus::Cancelled,
            'slot_hold_expires_at' => null,
            'cancelled_at' => now('UTC'),
            'cancellation_reason' => $reason,
        ];
        $root->update($attributes);
        $root->guestSeats()->update($attributes);
    }
}
