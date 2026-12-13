<?php

namespace App\Models;

use App\Enums\SalesLeadActivityType;
use App\Enums\SalesLeadContactOutcome;
use App\Enums\SalesLeadObjectionCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'sales_lead_id', 'actor_user_id', 'activity_type', 'channel', 'outcome',
    'objection_category', 'notes', 'occurred_at', 'source', 'next_action',
    'follow_up_task_id', 'metadata',
])]
class SalesLeadActivity extends Model
{
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Lead activities are append-only. Record a correction as a new activity.'));
        static::deleting(fn () => throw new LogicException('Lead activities cannot be deleted.'));
    }

    /** @return BelongsTo<SalesLead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class, 'sales_lead_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return BelongsTo<SalesFollowUpTask, $this> */
    public function followUpTask(): BelongsTo
    {
        return $this->belongsTo(SalesFollowUpTask::class, 'follow_up_task_id');
    }

    protected function casts(): array
    {
        return [
            'activity_type' => SalesLeadActivityType::class,
            'outcome' => SalesLeadContactOutcome::class,
            'objection_category' => SalesLeadObjectionCategory::class,
            'occurred_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }
}
