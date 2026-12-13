<?php

namespace App\Models;

use App\Enums\SalesFollowUpPriority;
use App\Enums\SalesFollowUpStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'sales_lead_id', 'sales_partner_profile_id', 'created_by_user_id', 'scheduled_at',
    'next_action', 'priority', 'status', 'completed_at', 'cancelled_at',
    'completion_notes', 'cancellation_reason',
])]
class SalesFollowUpTask extends Model
{
    /** @return BelongsTo<SalesLead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class, 'sales_lead_id');
    }

    /** @return BelongsTo<SalesPartnerProfile, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(SalesPartnerProfile::class, 'sales_partner_profile_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return HasMany<SalesFollowUpTaskEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SalesFollowUpTaskEvent::class);
    }

    public function isOverdue(): bool
    {
        return $this->status === SalesFollowUpStatus::Pending && $this->scheduled_at->isPast();
    }

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'immutable_datetime',
            'priority' => SalesFollowUpPriority::class,
            'status' => SalesFollowUpStatus::class,
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}
