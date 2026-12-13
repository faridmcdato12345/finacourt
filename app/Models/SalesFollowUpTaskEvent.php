<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable(['sales_follow_up_task_id', 'actor_user_id', 'event', 'from_scheduled_at', 'to_scheduled_at', 'notes', 'created_at'])]
class SalesFollowUpTaskEvent extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Follow-up history is append-only.'));
        static::deleting(fn () => throw new LogicException('Follow-up history cannot be deleted.'));
    }

    /** @return BelongsTo<SalesFollowUpTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(SalesFollowUpTask::class, 'sales_follow_up_task_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    protected function casts(): array
    {
        return [
            'from_scheduled_at' => 'immutable_datetime',
            'to_scheduled_at' => 'immutable_datetime',
        ];
    }
}
