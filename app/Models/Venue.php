<?php

namespace App\Models;

use App\Locations\HasPublicLocationPresentation;
use Database\Factories\VenueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'organization_id',
    'name',
    'slug',
    'description',
    'address',
    'city',
    'city_slug',
    'province',
    'province_slug',
    'psgc_region_code',
    'psgc_province_code',
    'psgc_city_municipality_code',
    'latitude',
    'longitude',
    'coordinates_source',
    'coordinates_verified_at',
    'phone',
    'email',
    'website',
    'is_published',
    'claimed_at',
    'verified_at',
    'marketplace_review_requested_at',
    'loyalty_active',
    'loyalty_terms_version',
    'loyalty_stamps_required',
    'loyalty_discount_percent',
    'loyalty_discount_cap',
    'open_play_loyalty_active',
    'open_play_loyalty_terms_version',
    'open_play_loyalty_stamps_required',
    'open_play_loyalty_discount_percent',
    'open_play_loyalty_discount_cap',
])]
class Venue extends Model
{
    /** @use HasFactory<VenueFactory> */
    use HasFactory, HasPublicLocationPresentation;

    /** @param Builder<Venue> $query */
    public function scopeMarketplace(Builder $query): void
    {
        $query->where('is_published', true)
            // Interactive-demo workspaces use the same database to exercise
            // real booking logic. They are intentionally never catalogue,
            // search, sitemap, or public-deal inventory.
            ->whereDoesntHave('interactiveDemoWorkspace')
            ->whereNotNull('city_slug')
            ->where('city_slug', '!=', '')
            // A directory claim never becomes bookable merely because an
            // owner configures inventory. Platform verification is a separate
            // gate that owners cannot set through venue forms.
            ->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->whereDoesntHave('claimedDirectoryListings')
                        ->whereDoesntHave('application');
                })->orWhereNotNull('verified_at');
            })
            ->whereHas('resources', fn (Builder $query) => $query->marketplace());
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsToMany<Sport, $this> */
    public function sports(): BelongsToMany
    {
        return $this->belongsToMany(Sport::class)->withTimestamps();
    }

    /** @return BelongsToMany<Amenity, $this> */
    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(Amenity::class)->withTimestamps();
    }

    /** @return HasMany<OperatingHour, $this> */
    public function operatingHours(): HasMany
    {
        return $this->hasMany(OperatingHour::class)->orderBy('day_of_week');
    }

    /** @return HasMany<CourtResource, $this> */
    public function resources(): HasMany
    {
        return $this->hasMany(CourtResource::class);
    }

    /** @return HasMany<VenuePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(VenuePhoto::class)
            ->orderByDesc('is_primary')
            ->orderBy('sort_order');
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /** @return HasMany<OpenPlay, $this> */
    public function openPlays(): HasMany
    {
        return $this->hasMany(OpenPlay::class);
    }

    /** @return HasMany<CourtAvailabilityBlock, $this> */
    public function availabilityBlocks(): HasMany
    {
        return $this->hasMany(CourtAvailabilityBlock::class);
    }

    /** @return HasMany<CourtClosure, $this> */
    public function courtClosures(): HasMany
    {
        return $this->hasMany(CourtClosure::class);
    }

    /** @return HasMany<Promotion, $this> */
    public function promotions(): HasMany
    {
        return $this->hasMany(Promotion::class);
    }

    /** @return HasMany<VenueReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(VenueReview::class);
    }

    /** @return HasMany<AnalyticsEvent, $this> */
    public function analyticsEvents(): HasMany
    {
        return $this->hasMany(AnalyticsEvent::class);
    }

    /** @return HasMany<VisibilityLink, $this> */
    public function visibilityLinks(): HasMany
    {
        return $this->hasMany(VisibilityLink::class);
    }

    /** @return HasOne<ExternalBookingDestination, $this> */
    public function externalBookingDestination(): HasOne
    {
        return $this->hasOne(ExternalBookingDestination::class);
    }

    /** @return HasOne<GoogleBusinessProfileConnection, $this> */
    public function googleBusinessProfileConnection(): HasOne
    {
        return $this->hasOne(GoogleBusinessProfileConnection::class);
    }

    /** @return HasMany<GoogleBusinessProfileAudit, $this> */
    public function googleBusinessProfileAudits(): HasMany
    {
        return $this->hasMany(GoogleBusinessProfileAudit::class);
    }

    /** @return HasMany<SalesLead, $this> */
    public function salesLeads(): HasMany
    {
        return $this->hasMany(SalesLead::class);
    }

    /** @return HasMany<GrowthRecommendationState, $this> */
    public function growthRecommendationStates(): HasMany
    {
        return $this->hasMany(GrowthRecommendationState::class);
    }

    /** @return HasMany<VenueDirectoryListing, $this> */
    public function claimedDirectoryListings(): HasMany
    {
        return $this->hasMany(VenueDirectoryListing::class, 'claimed_venue_id');
    }

    /** @return HasOne<VenueApplication, $this> */
    public function application(): HasOne
    {
        return $this->hasOne(VenueApplication::class);
    }

    /** @return HasOne<InteractiveDemoWorkspace, $this> */
    public function interactiveDemoWorkspace(): HasOne
    {
        return $this->hasOne(InteractiveDemoWorkspace::class);
    }

    public function requiresPlatformReview(): bool
    {
        if (array_key_exists('requires_platform_review', $this->attributes)) {
            return (bool) $this->getAttribute('requires_platform_review');
        }

        if ((bool) ($this->attributes['requires_claim_review'] ?? false)
            || (bool) ($this->attributes['requires_application_review'] ?? false)) {
            return true;
        }

        if ($this->relationLoaded('application') && $this->getRelation('application') !== null) {
            return true;
        }

        if ($this->relationLoaded('claimedDirectoryListings')) {
            return $this->getRelation('claimedDirectoryListings')->isNotEmpty();
        }

        return $this->application()->exists() || $this->claimedDirectoryListings()->exists();
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'coordinates_verified_at' => 'immutable_datetime',
            'google_place_id_verified_at' => 'immutable_datetime',
            'is_published' => 'boolean',
            'loyalty_active' => 'boolean',
            'loyalty_terms_version' => 'integer',
            'loyalty_stamps_required' => 'integer',
            'loyalty_discount_percent' => 'decimal:2',
            'loyalty_discount_cap' => 'decimal:2',
            'open_play_loyalty_active' => 'boolean',
            'open_play_loyalty_terms_version' => 'integer',
            'open_play_loyalty_stamps_required' => 'integer',
            'open_play_loyalty_discount_percent' => 'decimal:2',
            'open_play_loyalty_discount_cap' => 'decimal:2',
            'claimed_at' => 'datetime',
            'verified_at' => 'datetime',
            'marketplace_review_requested_at' => 'datetime',
        ];
    }
}
