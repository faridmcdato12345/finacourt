<?php

namespace App\Payments;

use App\Enums\PaymentMode;
use App\Enums\PaymentStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransitionOpenPlayManualPayment
{
    public function __construct(private readonly ApplyOpenPlayPaymentTransition $transitions) {}

    public function handle(int $participantId, int $organizationId, User $actor, PaymentStatus $target, ?string $note = null): Payment
    {
        return DB::transaction(function () use ($participantId, $organizationId, $actor, $target, $note): Payment {
            $participant = OpenPlayParticipant::query()->whereKey($participantId)->first();
            if ($participant === null) {
                throw (new ModelNotFoundException)->setModel(OpenPlayParticipant::class, [$participantId]);
            }
            $openPlay = OpenPlay::query()->whereKey($participant->open_play_id)
                ->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $participant = OpenPlayParticipant::query()->whereKey($participantId)->lockForUpdate()->firstOrFail();
            $payment = $participant->payments()->latest('id')->lockForUpdate()->firstOrFail();

            if ($payment->mode !== PaymentMode::PayAtVenue) {
                throw ValidationException::withMessages(['payment' => 'Online payments can only be changed by a verified payment-provider notification.']);
            }
            if ($payment->amount !== $participant->total_paid || $payment->currency !== $participant->currency) {
                throw ValidationException::withMessages(['payment' => 'Payment amount or currency does not match the Open Play price snapshot.']);
            }

            return $this->transitions->handleLocked($payment, $participant, $openPlay, $target, 'manual_owner', $actor, note: $note);
        }, 5);
    }
}
