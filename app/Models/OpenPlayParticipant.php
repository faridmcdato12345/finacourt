<?php

namespace App\Models;

use App\Enums\OpenPlayParticipantStatus;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'open_play_id', 'user_id', 'status', 'payment_status', 'amount',
    'group_root_participant_id', 'guest_name', 'seat_number', 'is_purchaser', 'group_size',
    'unit_amount', 'unit_service_fee', 'unit_total',
    'platform_service_fee_rule_id', 'platform_service_fee_name', 'platform_service_fee_type',
    'platform_service_fee_rate_basis_points', 'platform_service_fee_fixed_amount',
    'service_fee', 'total_paid', 'currency', 'slot_hold_expires_at', 'joined_at',
    'cancelled_at', 'checked_in_at', 'no_show_at', 'cancellation_reason',
    'refund_eligible', 'confirmation_notified_at', 'reminder_notified_at',
])]
class OpenPlayParticipant extends Model
{
    use HasFactory;

    public function openPlay(): BelongsTo
    {
        return $this->belongsTo(OpenPlay::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The account holder who owns payment and communication for this group. */
    public function groupRoot(): BelongsTo
    {
        return $this->belongsTo(self::class, 'group_root_participant_id');
    }

    /** Named guest seats purchased in the same checkout. */
    public function guestSeats(): HasMany
    {
        return $this->hasMany(self::class, 'group_root_participant_id')->orderBy('seat_number');
    }

    public function purchaseRoot(): self
    {
        return $this->group_root_participant_id === null ? $this : ($this->groupRoot ?? $this);
    }

    public function isPurchaseRoot(): bool
    {
        return $this->group_root_participant_id === null && $this->is_purchaser;
    }

    public function displayName(): string
    {
        return $this->user?->name ?? $this->guest_name ?? 'Guest player';
    }

    public function platformServiceFeeRule(): BelongsTo
    {
        return $this->belongsTo(PlatformServiceFeeRule::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    public function refundRequest(): HasOne
    {
        return $this->hasOne(RefundRequest::class);
    }

    public function hasActiveHold(): bool
    {
        return $this->status === OpenPlayParticipantStatus::PendingPayment
            && $this->slot_hold_expires_at?->isFuture() === true;
    }

    protected function casts(): array
    {
        return [
            'status' => OpenPlayParticipantStatus::class,
            'payment_status' => PaymentStatus::class,
            'amount' => 'decimal:2',
            'unit_amount' => 'decimal:2',
            'platform_service_fee_fixed_amount' => 'decimal:2',
            'service_fee' => 'decimal:2',
            'unit_service_fee' => 'decimal:2',
            'total_paid' => 'decimal:2',
            'unit_total' => 'decimal:2',
            'seat_number' => 'integer',
            'group_size' => 'integer',
            'is_purchaser' => 'boolean',
            'slot_hold_expires_at' => 'immutable_datetime',
            'joined_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'checked_in_at' => 'immutable_datetime',
            'no_show_at' => 'immutable_datetime',
            'refund_eligible' => 'boolean',
            'confirmation_notified_at' => 'immutable_datetime',
            'reminder_notified_at' => 'immutable_datetime',
        ];
    }
}
