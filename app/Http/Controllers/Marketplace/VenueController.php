<?php

namespace App\Http\Controllers\Marketplace;

use App\Analytics\AnalyticsRecorder;
use App\Bookings\AvailabilityService;
use App\Bookings\BookingPrice;
use App\Http\Controllers\Controller;
use App\InteractiveDemo\InteractiveDemoWorkspaceManager;
use App\Marketplace\MarketplaceQuery;
use App\Marketplace\StructuredData;
use App\Marketplace\VenueMap;
use App\Promotions\PromotionApplicability;
use App\Promotions\PromotionMarketplace;
use App\Promotions\PromotionTracker;
use App\Models\OpenPlay;
use App\Enums\OpenPlayStatus;
use App\Enums\OpenPlayParticipantStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VenueController extends Controller
{
    public function __invoke(
        Request $request,
        string $venueSlug,
        InteractiveDemoWorkspaceManager $demo,
        MarketplaceQuery $marketplace,
        AvailabilityService $availabilityService,
        BookingPrice $prices,
        StructuredData $structuredData,
        PromotionMarketplace $promotionMarketplace,
        PromotionApplicability $promotionApplicability,
        PromotionTracker $tracker,
        AnalyticsRecorder $analytics,
        VenueMap $maps,
    ): View {
        $venue = $marketplace->venue(
            $venueSlug,
            $demo->current($request)?->venue_id,
        );
        $analytics->recordVenueProfileView($request, $venue);
        $validated = $request->validate([
            'resource' => ['nullable', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'duration' => [
                'nullable',
                'integer',
                'between:15,'.config('booking.maximum_player_booking_minutes'),
            ],
            'campaign' => ['nullable', 'string', 'max:40'],
            'slot' => ['nullable', 'string', 'max:40'],
        ]);
        $promotions = $promotionMarketplace->forVenue($venue);
        $tracker->recordImpressions($request, $promotions);
        $campaignPromotion = isset($validated['campaign'])
            ? $promotions->firstWhere('campaign_token', $validated['campaign'])
            : null;

        if ($campaignPromotion !== null) {
            $tracker->recordClick($request, $campaignPromotion);
        }

        $campaignSlot = isset($validated['slot']) && $campaignPromotion !== null
            ? $campaignPromotion->slots->firstWhere('slot_token', $validated['slot'])
            : $campaignPromotion?->nextSlot();
        abort_if(isset($validated['slot']) && $campaignSlot === null, 404);
        $resourceId = $validated['resource']
            ?? $campaignSlot?->resource_id
            ?? $campaignPromotion?->resource_id;
        $resource = $resourceId
            ? $venue->resources->firstWhere('id', (int) $resourceId)
            : $venue->resources->first();
        abort_if(! $resource, 404);
        $resource->setRelation('venue', $venue);
        $date = $validated['date']
            ?? $campaignSlot?->slot_date->toDateString()
            ?? CarbonImmutable::now($venue->organization->timezone)->toDateString();
        // Public availability is rendered in the resource's smallest booking
        // increment. The player may combine consecutive available increments in
        // the UI; the resulting full window is revalidated when the hold is made.
        $duration = $resource->booking_increment_minutes;
        $availability = null;
        $availabilityGrid = collect();
        $gridAvailability = null;
        $availabilityError = null;

        foreach ($venue->resources as $gridResource) {
            $gridResource->setRelation('venue', $venue);

            try {
                $gridDuration = $gridResource->booking_increment_minutes;
                $resourceAvailability = $availabilityService->slots($gridResource, $date, $gridDuration);
                $resourceAvailability['slots'] = $resourceAvailability['slots']->map(function (array $slot) use (
                    $availabilityService,
                    $campaignPromotion,
                    $date,
                    $promotionApplicability,
                    $promotions,
                    $prices,
                    $gridResource,
                ): array {
                    $slotDate = $slot['booking_date'] ?? $date;
                    $window = $availabilityService->window(
                        $gridResource,
                        $slotDate,
                        $slot['start_time'],
                        $slot['end_time'],
                        requireFuture: false,
                    );
                    $promotion = $campaignPromotion;

                    if ($promotion === null) {
                        $promotion = $promotionApplicability->bestDiscount($promotions, $gridResource, $window);
                    } elseif (! $promotion->appliesTo($gridResource, $window->localStart, $window->localEnd)) {
                        $promotion = null;
                    }

                    $slot['campaign'] = $promotion?->campaign_token;
                    $slot['promotion_offer'] = $promotion?->offerLabel();
                    $price = $prices->quote($gridResource, $window->durationMinutes, $promotion, $window);
                    $slot['unit_price'] = $price['unit_price'];
                    $slot['original_total_amount'] = $price['original_total_amount'];
                    $slot['total_amount'] = $price['total_amount'];
                    $slot['discount_amount'] = $price['discount_amount'];
                    $slot['has_time_based_price'] = $price['pricing_rule_snapshot'] !== null;

                    return $slot;
                });
                $availabilityGrid->put($gridResource->getKey(), $resourceAvailability);

                if ($gridResource->is($resource)) {
                    $availability = $resourceAvailability;
                    $analytics->recordAvailabilityView($request, $venue, $resource, $date);
                }
            } catch (ValidationException $exception) {
                if ($gridResource->is($resource)) {
                    $availabilityError = collect($exception->errors())->flatten()->first();
                }
            }
        }

        $gridAvailability = $availabilityGrid->get($resource->getKey())
            ?? $availabilityGrid->first();
        $upcomingOpenPlays = OpenPlay::query()
            ->where('venue_id', $venue->getKey())
            ->where('visibility', 'public')
            ->whereIn('status', [OpenPlayStatus::Published, OpenPlayStatus::Full])
            ->where('starts_at', '>', now('UTC'))
            ->with(['resource:id,name', 'sport:id,name'])
            ->withCount(['participants as confirmed_count' => fn ($query) => $query->whereIn('status', [
                OpenPlayParticipantStatus::Confirmed,
                OpenPlayParticipantStatus::CheckedIn,
                OpenPlayParticipantStatus::NoShow,
            ])])
            ->orderBy('starts_at')
            ->limit(4)
            ->get();

        $canonical = route('marketplace.venues.show', $venue->slug);
        $cityName = $venue->publicCitySeoName();
        $description = Str::limit(
            $venue->description ?: "View active courts, sports, amenities, prices, and availability at {$venue->name} in {$cityName}.",
            155,
            '',
        );

        return view('marketplace.venue', [
            'venue' => $venue,
            'selectedResource' => $resource,
            'availability' => $availability,
            'availabilityGrid' => $availabilityGrid,
            'gridAvailability' => $gridAvailability,
            'availabilityError' => $availabilityError,
            'availabilityDate' => $date,
            'availabilityDuration' => $duration,
            'promotions' => $promotions,
            'campaignPromotion' => $campaignPromotion,
            'upcomingOpenPlays' => $upcomingOpenPlays,
            'map' => $maps->forVenue($venue),
            'seo' => [
                'title' => "{$venue->name} courts in {$cityName}",
                'description' => $description,
                'canonical' => $canonical,
                'robots' => $request->query() ? 'noindex,follow' : 'index,follow',
                'type' => 'business.business',
            ],
            'structuredData' => [
                $structuredData->venue($venue),
                $structuredData->breadcrumbs([
                    ['name' => 'Home', 'url' => route('marketplace.home')],
                    ['name' => 'Courts', 'url' => route('marketplace.courts.index')],
                    ['name' => $cityName, 'url' => route('marketplace.courts.city', $venue->city_slug)],
                    ['name' => $venue->name, 'url' => $canonical],
                ]),
            ],
        ]);
    }
}
