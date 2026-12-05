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

            $seatCount = max(1, min(4, (int) $request->input('seat_count', 1)));
            $guestNames = collect($request->input('guest_names', []))
                ->map(fn ($name) => trim((string) $name))
                ->filter()
                ->values();

            if ($seatCount > 1 && $guestNames->count() !== $seatCount - 1) {
                throw ValidationException::withMessages(['guest_names' => 'Add a name for every additional player.']);
            }

            $existing = $locked->participants()
                ->where('user_id', $player->getKey())
                ->whereNull('group_root_participant_id')
                ->lockForUpdate()
                ->first();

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

            if ($this->capacity->occupiedLocked($locked) + $seatCount > $locked->capacity) {
                $locked->update(['status' => OpenPlayStatus::Full]);
                throw ValidationException::withMessages(['open_play' => "Only ".max(0, $locked->capacity - $this->capacity->occupiedLocked($locked))." spot(s) remain for this Open Play."]);
            }

            $option = PlayerPaymentOption::tryFrom((string) $request->input('payment_option', PlayerPaymentOption::Online->value));
            $provider = $option === null ? null : $this->providers->forPlayerOption($option);

            if ($provider === null || ($provider->mode() === PaymentMode::HostedCheckout && ! $provider->supportsHostedCheckout())) {
                throw ValidationException::withMessages(['payment_option' => 'That payment option is temporarily unavailable. Your spot was not reserved.']);
            }

            if ($seatCount > 1 && $provider->mode() !== PaymentMode::HostedCheckout) {
                throw ValidationException::withMessages(['payment_option' => 'Group Open Play purchases use one secure online checkout.']);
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
                // The purchaser row owns the accumulated checkout snapshot.
                'amount' => number_format((float) $locked->price_per_player * $seatCount, 2, '.', ''),
                ...collect($quote)->only([
                    'platform_service_fee_rule_id', 'platform_service_fee_name',
                    'platform_service_fee_type', 'platform_service_fee_rate_basis_points',
                    'platform_service_fee_fixed_amount',
                ])->all(),
                'service_fee' => number_format((float) $quote['platform_service_fee_amount'] * $seatCount, 2, '.', ''),
                'total_paid' => number_format((float) $quote['player_total_amount'] * $seatCount, 2, '.', ''),
                'unit_amount' => $locked->price_per_player,
                'unit_service_fee' => $quote['platform_service_fee_amount'],
                'unit_total' => $quote['player_total_amount'],
                'seat_number' => 1,
                'is_purchaser' => true,
                'group_size' => $seatCount,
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
                // Keep the old guest audit trail intact. These rows are no
                // longer active, so the replacement group is the only one
                // counted toward capacity.
                $existing->guestSeats()
                    ->whereIn('status', [OpenPlayParticipantStatus::PendingPayment, OpenPlayParticipantStatus::Expired, OpenPlayParticipantStatus::Cancelled])
                    ->update(['status' => OpenPlayParticipantStatus::Expired, 'slot_hold_expires_at' => null]);
                $existing->update($attributes);
                $participant = $existing->refresh();
            } else {
                $participant = $locked->participants()->create([
                    'user_id' => $player->getKey(),
                    ...$attributes,
                ]);
            }

            if ($seatCount > 1) {
                foreach ($guestNames as $index => $guestName) {
                    $participant->guestSeats()->create([
                        'open_play_id' => $locked->getKey(),
                        'guest_name' => $guestName,
                        'seat_number' => $index + 2,
                        'is_purchaser' => false,
                        'group_size' => 1,
                        'status' => $attributes['status'],
                        'payment_status' => $attributes['payment_status'],
                        'amount' => $locked->price_per_player,
                        'unit_amount' => $locked->price_per_player,
                        'platform_service_fee_rule_id' => $attributes['platform_service_fee_rule_id'] ?? null,
                        'platform_service_fee_name' => $attributes['platform_service_fee_name'] ?? null,
                        'platform_service_fee_type' => $attributes['platform_service_fee_type'] ?? null,
                        'platform_service_fee_rate_basis_points' => $attributes['platform_service_fee_rate_basis_points'] ?? null,
                        'platform_service_fee_fixed_amount' => $attributes['platform_service_fee_fixed_amount'] ?? null,
                        'service_fee' => $quote['platform_service_fee_amount'],
                        'unit_service_fee' => $quote['platform_service_fee_amount'],
                        'total_paid' => $quote['player_total_amount'],
                        'unit_total' => $quote['player_total_amount'],
                        'currency' => 'PHP',
                        'slot_hold_expires_at' => $attributes['slot_hold_expires_at'],
                        'joined_at' => $attributes['joined_at'],
                    ]);
                }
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
