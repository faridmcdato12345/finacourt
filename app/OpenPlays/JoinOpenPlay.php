<?php

namespace App\OpenPlays;

use App\Analytics\AnalyticsRecorder;
use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlayStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentMode;
use App\Enums\PlayerPaymentOption;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\Payment;
use App\Models\User;
use App\Payments\CreatePaymentAttempt;
use App\Payments\PaymentProviderRegistry;
use App\Payments\PlatformServiceFeeCalculator;
use App\Notifications\OpenPlayNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JoinOpenPlay
{
    public function __construct(
        private readonly OpenPlayCapacity $capacity,
        private readonly PlatformServiceFeeCalculator $serviceFees,
        private readonly PaymentProviderRegistry $providers,
        private readonly CreatePaymentAttempt $payments,
        private readonly AnalyticsRecorder $analytics,
        private readonly OpenPlayNotifier $notifications,
    ) {}

    /** @return array{participant: OpenPlayParticipant, payment: Payment} */
    public function handle(OpenPlay $openPlay, User $player, Request $request): array
    {
        return DB::transaction(function () use ($openPlay, $player, $request): array {
            $locked = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $this->capacity->expireLocked($locked);

            if (! in_array($locked->status, [OpenPlayStatus::Published, OpenPlayStatus::Full], true) || ! $locked->starts_at->isFuture()) {
                throw ValidationException::withMessages(['open_play' => 'This Open Play is not accepting players.']);
            }

            $existing = $locked->participants()->where('user_id', $player->getKey())->lockForUpdate()->first();

            if ($existing?->payments()->where('requires_review', true)->exists()) {
                throw ValidationException::withMessages([
                    'open_play' => 'Your earlier payment for this Open Play is still under review. Please wait for FinACourt to resolve it before trying again.',
                ]);
            }

            if ($existing?->hasActiveHold()) {
                $payment = $existing->payments()->where('status', PaymentStatus::Pending)->latest('id')->lockForUpdate()->firstOrFail();

                return ['participant' => $existing, 'payment' => $payment];
            }

            if ($existing && in_array($existing->status, [
                OpenPlayParticipantStatus::Confirmed,
                OpenPlayParticipantStatus::CheckedIn,
                OpenPlayParticipantStatus::NoShow,
            ], true)) {
                throw ValidationException::withMessages(['open_play' => 'You already have a confirmed spot in this Open Play.']);
            }

            if ($this->capacity->occupiedLocked($locked) >= $locked->capacity) {
                $locked->update(['status' => OpenPlayStatus::Full]);
                throw ValidationException::withMessages(['open_play' => 'This Open Play is full. No payment was started.']);
            }

            $option = PlayerPaymentOption::tryFrom((string) $request->input('payment_option', PlayerPaymentOption::Online->value));
            $provider = $option === null ? null : $this->providers->forPlayerOption($option);

            if ($provider === null || ($provider->mode() === PaymentMode::HostedCheckout && ! $provider->supportsHostedCheckout())) {
                throw ValidationException::withMessages(['payment_option' => 'That payment option is temporarily unavailable. Your spot was not reserved.']);
            }

            // Pay-at-venue is a direct venue collection. It never passes through
            // FinACourt checkout, so it must not inherit the online service fee
            // or its fee-rule snapshot.
            $quote = $provider->mode() === PaymentMode::PayAtVenue
                ? $this->serviceFees->emptyQuoteFromAmount($locked->price_per_player)
                : $this->serviceFees->quote($locked->price_per_player, 'PHP');
            $holdExpiresAt = now('UTC')->addMinutes((int) config('open_play.slot_hold_minutes', 15));

            if ($holdExpiresAt->greaterThan($locked->starts_at)) {
                $holdExpiresAt = $locked->starts_at;
            }

            $attributes = [
                'status' => $provider->mode() === PaymentMode::PayAtVenue
                    ? OpenPlayParticipantStatus::Confirmed
                    : OpenPlayParticipantStatus::PendingPayment,
                'payment_status' => PaymentStatus::Pending,
                'amount' => $locked->price_per_player,
                ...collect($quote)->only([
                    'platform_service_fee_rule_id', 'platform_service_fee_name',
                    'platform_service_fee_type', 'platform_service_fee_rate_basis_points',
                    'platform_service_fee_fixed_amount',
                ])->all(),
                'service_fee' => $quote['platform_service_fee_amount'],
                'total_paid' => $quote['player_total_amount'],
                'currency' => 'PHP',
                'slot_hold_expires_at' => $provider->mode() === PaymentMode::PayAtVenue ? null : $holdExpiresAt,
                'joined_at' => $provider->mode() === PaymentMode::PayAtVenue ? now('UTC') : null,
                'cancelled_at' => null,
                'checked_in_at' => null,
                'no_show_at' => null,
                'cancellation_reason' => null,
                'refund_eligible' => false,
            ];

            if ($existing) {
                $existing->update($attributes);
                $participant = $existing->refresh();
            } else {
                $participant = $locked->participants()->create([
                    'user_id' => $player->getKey(),
                    ...$attributes,
                ]);
            }

            $payment = $this->payments->handleOpenPlayParticipant($participant, $player, $provider->key());
            $this->analytics->recordOpenPlayJoinStarted($request, $participant);
            $this->capacity->syncStatusLocked($locked);

            if ($provider->mode() === PaymentMode::PayAtVenue) {
                $this->notifications->confirmed($participant->refresh());
            }

            return ['participant' => $participant, 'payment' => $payment];
        }, 5);
    }
}
