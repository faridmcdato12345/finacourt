<?php

namespace App\Models;

use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlaySkillLevel;
use App\Enums\OpenPlayStatus;
use App\Enums\OpenPlayVisibility;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'organization_id', 'venue_id', 'resource_id', 'sport_id', 'created_by_user_id',
    'reference', 'title', 'description', 'rules', 'starts_at', 'ends_at', 'timezone',
    'price_per_player', 'capacity', 'players_per_court', 'skill_level', 'visibility', 'status',
    'cancellation_cutoff_at', 'published_at', 'cancelled_at', 'completed_at',
    'cancellation_reason', 'full_notified_at', 'live_started_at', 'live_ended_at', 'loyalty_eligible',
    'loyalty_terms_version', 'loyalty_stamps_required', 'loyalty_discount_percent', 'loyalty_discount_cap',
])]
class OpenPlay extends Model
{
    use HasFactory;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(CourtResource::class, 'resource_id');
    }

    /**
     * Courts reserved by this session. `resource_id` remains the primary court
     * for legacy records and URLs; this relation is authoritative for schedule
     * conflict checks and all new multi-court sessions.
     */
    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(CourtResource::class, 'open_play_resources', 'open_play_id', 'resource_id')
            ->withPivot('position')
            ->withTimestamps()
            ->orderBy('open_play_resources.position');
    }

    public function sport(): BelongsTo
    {
        return $this->belongsTo(Sport::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(OpenPlayParticipant::class);
    }

    public function liveQueueEntries(): HasMany
    {
        return $this->hasMany(OpenPlayLiveQueueEntry::class);
    }

    public function liveMatches(): HasMany
    {
        return $this->hasMany(OpenPlayLiveMatch::class);
    }

    public function scopePublicUpcoming(Builder $query): void
    {
        $query->where('visibility', OpenPlayVisibility::Public)
            ->whereIn('status', [OpenPlayStatus::Published, OpenPlayStatus::Full])
            ->where('starts_at', '>', now('UTC'))
            ->whereHas('venue', fn (Builder $query) => $query->marketplace());
    }

    public function scopeBlocking(Builder $query, ?int $ignoreId = null): void
    {
        $query->whereIn('status', [OpenPlayStatus::Published, OpenPlayStatus::Full])
            ->when($ignoreId, fn (Builder $query) => $query->where($query->qualifyColumn('id'), '!=', $ignoreId));
    }

    public function confirmedCount(): int
    {
        return $this->participants()
            ->whereIn('status', [
                OpenPlayParticipantStatus::Confirmed,
                OpenPlayParticipantStatus::CheckedIn,
                OpenPlayParticipantStatus::NoShow,
            ])->count();
    }

    public function occupiedCount(): int
    {
        return $this->participants()
            ->where(function (Builder $query): void {
                $query->whereIn('status', [
                    OpenPlayParticipantStatus::Confirmed,
                    OpenPlayParticipantStatus::CheckedIn,
                    OpenPlayParticipantStatus::NoShow,
                ])->orWhere(function (Builder $query): void {
                    $query->where('status', OpenPlayParticipantStatus::PendingPayment)
                        ->where('slot_hold_expires_at', '>', now('UTC'));
                });
            })->count();
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'price_per_player' => 'decimal:2',
            'capacity' => 'integer',
            'players_per_court' => 'integer',
            'skill_level' => OpenPlaySkillLevel::class,
            'visibility' => OpenPlayVisibility::class,
            'status' => OpenPlayStatus::class,
            'cancellation_cutoff_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'live_started_at' => 'immutable_datetime',
            'live_ended_at' => 'immutable_datetime',
            'full_notified_at' => 'immutable_datetime',
            'loyalty_eligible' => 'boolean',
            'loyalty_terms_version' => 'integer',
            'loyalty_stamps_required' => 'integer',
            'loyalty_discount_percent' => 'decimal:2',
            'loyalty_discount_cap' => 'decimal:2',
        ];
    }
}
