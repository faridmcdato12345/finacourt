<?php

namespace App\Http\Controllers\Marketplace;

use App\Analytics\AnalyticsRecorder;
use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlaySkillLevel;
use App\Enums\OpenPlayStatus;
use App\Http\Controllers\Controller;
use App\Models\OpenPlay;
use App\Models\Sport;
use App\OpenPlays\OpenPlayLoyalty;
use App\Payments\PlatformServiceFeeCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OpenPlayController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'sport' => ['nullable', 'string', 'max:120', 'alpha_dash:ascii'],
            'city' => ['nullable', 'string', 'max:120', 'alpha_dash:ascii'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'skill' => ['nullable', Rule::enum(OpenPlaySkillLevel::class)],
        ]);
        $sessions = $this->counts(OpenPlay::query())
            ->publicUpcoming()
            ->with(['venue:id,organization_id,name,slug,city,city_slug,province,is_published,verified_at', 'resource:id,name', 'resources:id,name', 'sport:id,name,slug'])
            ->when($validated['sport'] ?? null, fn (Builder $query, string $sport) => $query->whereHas('sport', fn (Builder $query) => $query->where('slug', $sport)))
            ->when($validated['city'] ?? null, fn (Builder $query, string $city) => $query->whereHas('venue', fn (Builder $query) => $query->where('city_slug', $city)))
            ->when($validated['date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('starts_at', $date))
            ->when($validated['skill'] ?? null, fn (Builder $query, string $skill) => $query->where('skill_level', $skill))
            ->orderBy('starts_at')
            ->paginate(18)
            ->withQueryString();

        return view('marketplace.open-plays.index', [
            'sessions' => $sessions,
            'sports' => Sport::query()->where('is_active', true)->orderBy('name')->get(['name', 'slug']),
            'cities' => OpenPlay::query()->publicUpcoming()->join('venues', 'venues.id', '=', 'open_plays.venue_id')
                ->select(['venues.city', 'venues.city_slug', 'venues.province'])->distinct()->orderBy('venues.city')->get(),
            'skills' => OpenPlaySkillLevel::cases(),
            'filters' => $validated,
            'seo' => [
                'title' => 'Open Play sessions near you',
                'description' => 'Join upcoming sports sessions one spot at a time. See real schedules, skill levels, prices, and remaining capacity.',
                'canonical' => route('marketplace.open-plays.index'),
                'robots' => $request->query() ? 'noindex,follow' : 'index,follow',
                'type' => 'website',
            ],
            'structuredData' => [],
        ]);
    }

    public function show(
        Request $request,
        string $reference,
        PlatformServiceFeeCalculator $fees,
        AnalyticsRecorder $analytics,
        OpenPlayLoyalty $loyalty,
    ): View {
        $session = $this->counts(OpenPlay::query())
            ->where('reference', $reference)
            ->whereIn('status', [OpenPlayStatus::Published, OpenPlayStatus::Full])
            ->whereHas('venue', fn (Builder $query) => $query->marketplace())
            ->with(['venue.organization:id,name', 'venue.photos', 'resource:id,name', 'resources:id,name', 'sport:id,name,slug'])
            ->firstOrFail();
        $analytics->recordOpenPlayViewed($request, $session);
        $participant = $request->user()?->openPlayParticipations()
            ->where('open_play_id', $session->getKey())
            ->whereNull('group_root_participant_id')
            ->with(['payment', 'payments'])
            ->first();

        return view('marketplace.open-plays.show', [
            'session' => $session,
            'participant' => $participant,
            'loyaltyBalance' => $request->user() && $session->loyalty_eligible
                ? $loyalty->balance($session->venue, $request->user()->getKey())
                : null,
            'price' => $fees->quote($session->price_per_player, 'PHP'),
            'maxGroupSeats' => min(4, max(1, $session->capacity - $session->confirmed_count - $session->active_hold_count)),
            'seo' => [
                'title' => $session->title.' at '.$session->venue->name,
                'description' => str($session->description ?: "Join {$session->sport->name} Open Play at {$session->venue->name}.")->limit(155)->toString(),
                'canonical' => route('marketplace.open-plays.show', $session->reference),
                'robots' => $session->visibility->value === 'public' && $session->starts_at->isFuture() ? 'index,follow' : 'noindex,follow',
                'type' => 'event',
            ],
            'structuredData' => $session->visibility->value === 'public' ? [[
                '@context' => 'https://schema.org',
                '@type' => 'SportsEvent',
                'name' => $session->title,
                'startDate' => $session->starts_at->setTimezone($session->timezone)->toIso8601String(),
                'endDate' => $session->ends_at->setTimezone($session->timezone)->toIso8601String(),
                'eventStatus' => 'https://schema.org/EventScheduled',
                'location' => ['@type' => 'Place', 'name' => $session->venue->name, 'address' => $session->venue->address],
                'offers' => ['@type' => 'Offer', 'price' => $session->price_per_player, 'priceCurrency' => 'PHP', 'availability' => $session->status === OpenPlayStatus::Full ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock'],
            ]] : [],
        ]);
    }

    private function counts(Builder $query): Builder
    {
        return $query->withCount([
            'participants as confirmed_count' => fn (Builder $query) => $query->whereIn('status', [
                OpenPlayParticipantStatus::Confirmed,
                OpenPlayParticipantStatus::CheckedIn,
                OpenPlayParticipantStatus::NoShow,
            ]),
            'participants as active_hold_count' => fn (Builder $query) => $query
                ->where('status', OpenPlayParticipantStatus::PendingPayment)
                ->where('slot_hold_expires_at', '>', now('UTC')),
        ]);
    }
}
