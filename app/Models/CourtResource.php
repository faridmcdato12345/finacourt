<?php

namespace App\Models;

use App\Enums\ResourceSetting;
use App\Enums\ResourceType;
use Database\Factories\CourtResourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'venue_id',
    'sport_id',
    'name',
    'resource_type',
    'setting',
    'is_active',
    'base_hourly_rate',
    'currency',
    'booking_increment_minutes',
])]
class CourtResource extends Model
{
    /** @use HasFactory<CourtResourceFactory> */
    use HasFactory;

    protected $table = 'resources';

    /** @param Builder<CourtResource> $query */
    public function scopeMarketplace(Builder $query): void
    {
        $query->where('is_active', true)
            ->whereHas('sport', fn (Builder $query) => $query->where('is_active', true));
    }

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /** @return BelongsTo<Sport, $this> */
    public function sport(): BelongsTo
    {
        return $this->belongsTo(Sport::class);
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'resource_id');
    }

    /** @return HasMany<OpenPlay, $this> */
    public function openPlays(): HasMany
    {
        return $this->hasMany(OpenPlay::class, 'resource_id');
    }

    /** Open Play sessions that reserve this court, including multi-court sessions. */
    public function openPlaySessions(): BelongsToMany
    {
        return $this->belongsToMany(OpenPlay::class, 'open_play_resources', 'resource_id', 'open_play_id')
            ->withPivot('position')
            ->withTimestamps();
    }

    /** @return HasMany<CourtPricingRule, $this> */
    public function pricingRules(): HasMany
    {
        return $this->hasMany(CourtPricingRule::class, 'resource_id')
            ->orderBy('starts_at_time');
    }

    /** @return HasMany<CourtAvailabilityBlock, $this> */
    public function availabilityBlocks(): HasMany
    {
        return $this->hasMany(CourtAvailabilityBlock::class, 'resource_id');
    }

    /** @return BelongsToMany<CourtClosure, $this> */
    public function courtClosures(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(CourtClosure::class, 'court_closure_resources', 'resource_id', 'court_closure_id')
            ->withTimestamps();
    }

    /** @return HasMany<Promotion, $this> */
    public function promotions(): HasMany
    {
        return $this->hasMany(Promotion::class, 'resource_id');
    }

    /** @return HasMany<PromotionSlot, $this> */
    public function promotionSlots(): HasMany
    {
        return $this->hasMany(PromotionSlot::class, 'resource_id');
    }

    protected function casts(): array
    {
        return [
            'resource_type' => ResourceType::class,
            'setting' => ResourceSetting::class,
            'is_active' => 'boolean',
            'base_hourly_rate' => 'decimal:2',
            'booking_increment_minutes' => 'integer',
        ];
    }
}
