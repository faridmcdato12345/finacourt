<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'open_play_id', 'open_play_participant_id', 'status', 'queue_position',
    'games_played', 'queued_at', 'assigned_at',
])]
class OpenPlayLiveQueueEntry extends Model
{
    use HasFactory;

    public function openPlay(): BelongsTo
    {
        return $this->belongsTo(OpenPlay::class);
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(OpenPlayParticipant::class, 'open_play_participant_id');
    }

    protected function casts(): array
    {
        return [
            'queue_position' => 'integer',
            'games_played' => 'integer',
            'queued_at' => 'immutable_datetime',
            'assigned_at' => 'immutable_datetime',
        ];
    }
}
