<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['recipient_user_id', 'venue_id', 'booking_id', 'database_notification_id', 'event_type', 'category', 'channel', 'idempotency_key', 'status', 'attempt_count', 'provider_message_id', 'payload', 'failure_reason', 'queued_at', 'processing_at', 'accepted_at', 'delivered_at', 'failed_at', 'skipped_at'])]
class NotificationDelivery extends Model
{
    /** @return BelongsTo<User, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'queued_at' => 'immutable_datetime',
            'processing_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'skipped_at' => 'immutable_datetime',
        ];
    }
}
