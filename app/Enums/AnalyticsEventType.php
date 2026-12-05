<?php

namespace App\Enums;

enum AnalyticsEventType: string
{
    case MarketplaceSearch = 'marketplace_search';
    case VenueImpression = 'venue_impression';
    case VenueProfileView = 'venue_profile_view';
    case PromotionImpression = 'promotion_impression';
    case PromotionClick = 'promotion_click';
    case AvailabilityView = 'availability_view';
    case BookingStart = 'booking_start';
    case CompletedBooking = 'completed_booking';
    case ExternalBookingLinkClick = 'external_booking_link_click';
    case OpenPlayViewed = 'open_play_viewed';
    case OpenPlayJoinStarted = 'open_play_join_started';
    case OpenPlayJoinPaid = 'open_play_join_paid';
    case OpenPlayJoinFailed = 'open_play_join_failed';
    case OpenPlayFull = 'open_play_full';
    case OpenPlayCancelled = 'open_play_cancelled';
    case OpenPlayNoShow = 'open_play_no_show';
}
