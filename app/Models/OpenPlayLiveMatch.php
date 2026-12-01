<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'open_play_id', 'resource_id', 'status', 'started_by_user_id',
    'finished_by_user_id', 'started_at', 'finished_at',
])]
class OpenPlayLiveMatch extends Model
{
    use HasFactory;

    public function openPlay(): BelongsTo
    {
        return $this->belongsTo(OpenPlay::class);
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(CourtResource::class, 'resource_id');
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(OpenPlayParticipant::class, 'open_play_live_match_participants')
            ->withPivot('position')
            ->withTimestamps()
            ->orderBy('open_play_live_match_participants.position');
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
