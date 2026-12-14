<?php

use App\Auth\OwnerClaimInvitationContext;
use App\Enums\MembershipRole;
use App\Http\Controllers\AccountPasswordResetController;
use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\InteractiveDemoController;
use App\Http\Controllers\NotificationCenterController;
use App\Http\Controllers\NotificationSettingsController;
use App\Http\Middleware\RestrictInteractiveDemoPlayer;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\SocialAuthenticationController;
use App\Http\Controllers\Auth\SocialOwnerSetupController;
use App\Http\Controllers\Marketplace\DealsController;
use App\Http\Controllers\Marketplace\DiscoveryController;
use App\Http\Controllers\Marketplace\HomeController;
use App\Http\Controllers\Marketplace\LegalController;
use App\Http\Controllers\Marketplace\OwnerAcquisitionController;
use App\Http\Controllers\Marketplace\RobotsController;
use App\Http\Controllers\Marketplace\SalesPartnerQrController;
use App\Http\Controllers\Marketplace\SalesPartnerReferralController;
use App\Http\Controllers\Marketplace\SalesPartnerRecruitmentController;
use App\Http\Controllers\Marketplace\SitemapController;
use App\Http\Controllers\Marketplace\VenueController as MarketplaceVenueController;
use App\Http\Controllers\Marketplace\OpenPlayController as MarketplaceOpenPlayController;
use App\Http\Controllers\Marketplace\VenueDirectoryController as MarketplaceVenueDirectoryController;
use App\Http\Controllers\Marketplace\VenueDirectoryReportController;
use App\Http\Controllers\Marketplace\VenueDiscoveryClickController;
use App\Http\Controllers\Marketplace\VenueShareLinkController;
use App\Http\Controllers\Marketplace\VisibilityLinkController as MarketplaceVisibilityLinkController;
use App\Http\Controllers\Marketplace\VisibilityQrController;
use App\Http\Controllers\Owner\AnalyticsController as OwnerAnalyticsController;
use App\Http\Controllers\Owner\BookingAvailabilityController;
use App\Http\Controllers\Owner\BookingController;
use App\Http\Controllers\Owner\BookingLinkController as OwnerBookingLinkController;
use App\Http\Controllers\Owner\CourtAvailabilityBlockController;
use App\Http\Controllers\Owner\CourtClosureController as OwnerCourtClosureController;
use App\Http\Controllers\Owner\CourtPricingRuleController;
use App\Http\Controllers\Owner\CourtResourceController;
use App\Http\Controllers\Owner\DashboardController as OwnerDashboardController;
use App\Http\Controllers\Owner\ExternalBookingDestinationController;
use App\Http\Controllers\Owner\GoogleBusinessProfileController;
use App\Http\Controllers\Owner\GrowthRecommendationController as OwnerGrowthRecommendationController;
use App\Http\Controllers\Owner\GrowthRecommendationStateController as OwnerGrowthRecommendationStateController;
use App\Http\Controllers\Owner\LoyaltyController as OwnerLoyaltyController;
use App\Http\Controllers\Owner\OperatingHoursController;
use App\Http\Controllers\Owner\OpenPlayController as OwnerOpenPlayController;
use App\Http\Controllers\Owner\OrganizationContextController;
use App\Http\Controllers\Owner\PaymentController;
use App\Http\Controllers\Owner\PayoutProfileController as OwnerPayoutProfileController;
use App\Http\Controllers\Owner\PayoutRequestController as OwnerPayoutRequestController;
use App\Http\Controllers\Owner\PayoutStatementController as OwnerPayoutStatementController;
use App\Http\Controllers\Owner\PromotionController;
use App\Http\Controllers\Owner\PsgcLocationController;
use App\Http\Controllers\Owner\ReactivationCampaignController;
use App\Http\Controllers\Owner\RefundRequestController as OwnerRefundRequestController;
use App\Http\Controllers\Owner\SettlementController as OwnerSettlementController;
use App\Http\Controllers\Owner\StaffInvitationController as OwnerStaffInvitationController;
use App\Http\Controllers\Owner\TeamController as OwnerTeamController;
use App\Http\Controllers\Owner\VenueClaimController;
use App\Http\Controllers\Owner\VenueController;
use App\Http\Controllers\Owner\VenueOnboardingController;
use App\Http\Controllers\Owner\VenuePhotoController;
use App\Http\Controllers\Owner\VenuePlaceController;
use App\Http\Controllers\Owner\VisibilityController as OwnerVisibilityController;
use App\Http\Controllers\Owner\VisibilityLinkController as OwnerVisibilityLinkController;
use App\Http\Controllers\Partner\DashboardController as PartnerDashboardController;
use App\Http\Controllers\Partner\LeadController as PartnerLeadController;
use App\Http\Controllers\Partner\LeadActivityController as PartnerLeadActivityController;
use App\Http\Controllers\Partner\FollowUpTaskController as PartnerFollowUpTaskController;
use App\Http\Controllers\Partner\FinancialStatementController as PartnerFinancialStatementController;
use App\Http\Controllers\Partner\PartnerPayoutEvidenceController as PartnerPayoutEvidenceController;
use App\Http\Controllers\Platform\AnalyticsController as PlatformAnalyticsController;
use App\Http\Controllers\Platform\ActivationOutcomeResolutionController as PlatformActivationOutcomeResolutionController;
use App\Http\Controllers\Platform\CommissionEntryController as PlatformCommissionEntryController;
use App\Http\Controllers\Platform\CommissionRuleController as PlatformCommissionRuleController;
use App\Http\Controllers\Platform\CourtClosureController as PlatformCourtClosureController;
use App\Http\Controllers\Platform\DashboardController as PlatformDashboardController;
use App\Http\Controllers\Platform\GrowthRecommendationController as PlatformGrowthRecommendationController;
use App\Http\Controllers\Platform\OwnerPayoutController as PlatformOwnerPayoutController;
use App\Http\Controllers\Platform\OwnerPayoutStatementController as PlatformOwnerPayoutStatementController;
use App\Http\Controllers\Platform\OwnerSettlementController as PlatformOwnerSettlementController;
use App\Http\Controllers\Platform\PartnerPayoutController as PlatformPartnerPayoutController;
use App\Http\Controllers\Platform\PartnerPayoutEvidenceController as PlatformPartnerPayoutEvidenceController;
use App\Http\Controllers\Platform\PaymentRefundController as PlatformPaymentRefundController;
use App\Http\Controllers\Platform\PaymentSettingsController as PlatformPaymentSettingsController;
use App\Http\Controllers\Platform\SalesController as PlatformSalesController;
use App\Http\Controllers\Platform\SalesLeadController as PlatformSalesLeadController;
use App\Http\Controllers\Platform\SalesOperationsController;
use App\Http\Controllers\Platform\SalesPartnerController as PlatformSalesPartnerController;
use App\Http\Controllers\Platform\SalesPartnerApplicationController as PlatformSalesPartnerApplicationController;
use App\Http\Controllers\Platform\SalesPartnerRecruitmentSettingsController;
use App\Http\Controllers\SalesPartnerActivationController;
use App\Http\Controllers\Platform\VenueApplicationController as PlatformVenueApplicationController;
use App\Http\Controllers\Platform\VenueDirectoryController as PlatformVenueDirectoryController;
use App\Http\Controllers\Platform\VenueReviewController as PlatformVenueReviewController;
use App\Http\Controllers\Player\Auth\AuthenticatedSessionController as PlayerAuthenticatedSessionController;
use App\Http\Controllers\Player\Auth\PasswordlessLoginController;
use App\Http\Controllers\Player\Auth\RegisteredUserController as PlayerRegisteredUserController;
use App\Http\Controllers\Player\BookingController as PlayerBookingController;
use App\Http\Controllers\Player\OpenPlayController as PlayerOpenPlayController;
use App\Http\Controllers\Player\MarketingPreferenceController as PlayerMarketingPreferenceController;
use App\Http\Controllers\Player\NotificationController as PlayerNotificationController;
use App\Http\Controllers\Player\ReactivationClickController;
use App\Http\Controllers\Player\RefundRequestController as PlayerRefundRequestController;
use App\Http\Controllers\Player\VenueReviewController as PlayerVenueReviewController;
use App\Http\Controllers\StaffInvitationAcceptanceController;
use App\Http\Controllers\Webhooks\PaymentWebhookController;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware([RestrictInteractiveDemoPlayer::class, 'throttle:marketplace'])->group(function () {
    Route::get('/demo', [InteractiveDemoController::class, 'show'])->name('interactive-demo.show');
    Route::get('/demo/player', [InteractiveDemoController::class, 'player'])->name('interactive-demo.player');
    Route::get('/', HomeController::class)->name('marketplace.home');
    Route::get('/for-court-owners', [OwnerAcquisitionController::class, 'show'])
        ->name('marketplace.for-owners');
    Route::get('/pricing', [OwnerAcquisitionController::class, 'pricing'])
        ->name('marketplace.pricing');
    Route::get('/privacy', [LegalController::class, 'privacy'])
        ->name('marketplace.privacy');
    Route::get('/terms', [LegalController::class, 'terms'])
        ->name('marketplace.terms');
    Route::get('/sales-partners', [SalesPartnerRecruitmentController::class, 'index'])->name('sales-partners.index');
    Route::get('/sales-partners/apply', [SalesPartnerRecruitmentController::class, 'create'])->name('sales-partners.apply');
    Route::post('/sales-partners/apply', [SalesPartnerRecruitmentController::class, 'store'])->middleware('throttle:6,10,sales-partner-apply')->name('sales-partners.apply.store');
    Route::get('/sales-partners/verify/{token}', [SalesPartnerRecruitmentController::class, 'verify'])->middleware('throttle:15,10,sales-partner-verify')->name('sales-partners.verify');
    Route::get('/sales-partners/status', [SalesPartnerRecruitmentController::class, 'statusRequest'])->name('sales-partners.status-request');
    Route::post('/sales-partners/status', [SalesPartnerRecruitmentController::class, 'sendStatusRequest'])->middleware('throttle:5,60,sales-partner-status-request')->name('sales-partners.status-request.send');
    Route::get('/sales-partners/status/{token}', [SalesPartnerRecruitmentController::class, 'status'])->middleware('throttle:30,10,sales-partner-status-view')->name('sales-partners.status');
    Route::post('/sales-partners/status/{token}/withdraw', [SalesPartnerRecruitmentController::class, 'withdraw'])->middleware('throttle:5,60,sales-partner-withdraw')->name('sales-partners.status.withdraw');
    Route::get('/sales-partners/terms', [SalesPartnerRecruitmentController::class, 'terms'])->name('sales-partners.terms');
    Route::get('/sales-partners/activate/{token}', [SalesPartnerActivationController::class, 'show'])->middleware('throttle:20,10,sales-partner-activate-view')->name('sales-partners.activate.show');
    Route::post('/sales-partners/activate/{token}', [SalesPartnerActivationController::class, 'store'])->middleware('throttle:10,10,sales-partner-activate-submit')->name('sales-partners.activate.store');
    Route::get('/courts', [DiscoveryController::class, 'index'])->name('marketplace.courts.index');
    Route::get('/deals', DealsController::class)->name('marketplace.deals');
    Route::get('/open-play', [MarketplaceOpenPlayController::class, 'index'])->name('marketplace.open-plays.index');
    Route::get('/open-play/{reference}', [MarketplaceOpenPlayController::class, 'show'])->name('marketplace.open-plays.show');
    Route::get('/directory', [MarketplaceVenueDirectoryController::class, 'index'])
        ->name('marketplace.directory.index');
    Route::get('/directory/{listingSlug}', [MarketplaceVenueDirectoryController::class, 'show'])
        ->name('marketplace.directory.show');
    Route::get('/courts/{citySlug}', [DiscoveryController::class, 'city'])
        ->name('marketplace.courts.city');
    Route::get('/discover/venues/{venueSlug}', VenueDiscoveryClickController::class)
        ->middleware('signed')
        ->name('marketplace.venues.discover');
    Route::get('/share/venues/{venueSlug}', VenueShareLinkController::class)
        ->middleware('signed')
        ->name('marketplace.venues.share');
    Route::get('/venues/{venueSlug}', MarketplaceVenueController::class)
        ->name('marketplace.venues.show');
});
Route::post('/demo/start', [InteractiveDemoController::class, 'start'])
    ->middleware('throttle:marketplace')
    ->name('interactive-demo.start');
Route::post('/demo/switch/{role}', [InteractiveDemoController::class, 'switch'])
    ->whereIn('role', ['player', 'owner'])
    ->middleware('throttle:marketplace')
    ->name('interactive-demo.switch');
Route::post('/demo/reset', [InteractiveDemoController::class, 'reset'])
    ->middleware('throttle:marketplace')
    ->name('interactive-demo.reset');
Route::post('/demo/exit', [InteractiveDemoController::class, 'exit'])
    ->middleware('throttle:marketplace')
    ->name('interactive-demo.exit');
Route::post('/directory/{directoryListing}/report', VenueDirectoryReportController::class)
    ->middleware('throttle:directory-report')
    ->name('marketplace.directory.report');
Route::get('/sitemap.xml', SitemapController::class)
    ->middleware('throttle:marketplace')
    ->name('marketplace.sitemap');
Route::get('/robots.txt', RobotsController::class)->name('marketplace.robots');
Route::get('/sales-referral/{referralCode}', SalesPartnerReferralController::class)
    ->middleware('throttle:marketplace')
    ->name('partner.referral');
Route::get('/sales-referral/{referralCode}/qr.svg', SalesPartnerQrController::class)
    ->middleware('throttle:marketplace')
    ->name('partner.referral.qr');
Route::get('/go/{visibilityLink:token}/qr.svg', VisibilityQrController::class)
    ->middleware('throttle:marketplace')
    ->name('visibility-links.qr');
Route::get('/go/{visibilityLink:token}', MarketplaceVisibilityLinkController::class)
    ->middleware('throttle:marketplace')
    ->name('visibility-links.visit');
Route::get('/venues/{venueSlug}/reserve', [PlayerBookingController::class, 'create'])
    ->middleware('throttle:marketplace')
    ->name('player.bookings.create');
Route::get('/venues/{venueSlug}/reserve/multi', [PlayerBookingController::class, 'createMulti'])
    ->middleware('throttle:marketplace')
    ->name('player.bookings.create.multi');
Route::post('/venues/{venueSlug}/reserve/multi', [PlayerBookingController::class, 'storeMulti'])
    ->middleware('throttle:marketplace')
    ->name('player.bookings.store.multi');
Route::get('/player/magic-login/{token}', [PasswordlessLoginController::class, 'consume'])
    ->middleware(['signed', 'throttle:passwordless-consume'])
    ->name('player.magic-login.consume');
Route::get('/staff-invitations/{token}', [StaffInvitationAcceptanceController::class, 'show'])
    ->where('token', '[a-f0-9]{64}')
    ->middleware('throttle:30,1')
    ->name('staff-invitations.show');
Route::post('/staff-invitations/{token}/accept', [StaffInvitationAcceptanceController::class, 'accept'])
    ->where('token', '[a-f0-9]{64}')
    ->middleware('throttle:6,1')
    ->name('staff-invitations.accept');
Route::get('/booking/{reference}', [PlayerBookingController::class, 'share'])
    ->middleware(['signed', 'throttle:marketplace'])
    ->name('bookings.share');
Route::post('/webhooks/payments/{provider}', PaymentWebhookController::class)
    ->middleware('throttle:payment-webhook')
    ->name('webhooks.payments');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login');
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:6,1');
    Route::get('/player/login', [PlayerAuthenticatedSessionController::class, 'create'])
        ->name('player.login');
    Route::post('/player/login', [PlayerAuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login');
    Route::post('/player/magic-login', [PasswordlessLoginController::class, 'requestForLogin'])
        ->middleware('throttle:passwordless-login')
        ->name('player.magic-login.request');
    Route::post('/venues/{venueSlug}/guest-access', [PasswordlessLoginController::class, 'requestForReservation'])
        ->middleware('throttle:passwordless-login')
        ->name('player.guest-access.store');
    Route::get('/player/register', [PlayerRegisteredUserController::class, 'create'])
        ->name('player.register');
    Route::post('/player/register', [PlayerRegisteredUserController::class, 'store'])
        ->middleware('throttle:6,1');
    Route::get('/forgot-password', [AccountPasswordResetController::class, 'requestForm'])
        ->name('password.request');
    Route::post('/forgot-password', [AccountPasswordResetController::class, 'email'])
        ->middleware('throttle:3,60')
        ->name('password.email');
    Route::get('/auth/{audience}/{provider}/redirect', [SocialAuthenticationController::class, 'redirect'])
        ->whereIn('audience', ['owner', 'player'])
        ->whereIn('provider', ['google', 'facebook', 'apple'])
        ->middleware('throttle:social-login')
        ->name('social.redirect');
    Route::match(['get', 'post'], '/auth/{provider}/callback', [SocialAuthenticationController::class, 'callback'])
        ->whereIn('provider', ['google', 'facebook', 'apple'])
        ->middleware('throttle:social-login')
        ->name('social.callback');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::get('/reset-password/{token}', [AccountPasswordResetController::class, 'create'])
    ->middleware('throttle:6,1')
    ->name('password.reset');
Route::post('/reset-password', [AccountPasswordResetController::class, 'store'])
    ->middleware('throttle:6,1')
    ->name('password.store');

Route::middleware('auth')->group(function () {
    Route::get('/owner/social/setup', [SocialOwnerSetupController::class, 'create'])
        ->middleware('verified')
        ->name('owner.social-setup.create');
    Route::post('/owner/social/setup', [SocialOwnerSetupController::class, 'store'])
        ->middleware(['verified', 'throttle:6,1'])
        ->name('owner.social-setup.store');
    Route::get('/email/verify', function (Request $request, OwnerClaimInvitationContext $claimInvitation) {
        $isOwner = $request->user()->memberships()->active()->exists();
        $accountRoute = $isOwner
            ? 'owner.account.edit'
            : 'player.account.edit';

        return Inertia::render('Auth/VerifyEmail', [
            'email' => $request->user()->email,
            'accountSettingsUrl' => route($accountRoute, [], false),
            'isOwnerVerification' => $isOwner,
            'claimInvitation' => $claimInvitation->isPending($request),
            'routes' => [
                'resend' => route('verification.send', [], false),
                'logout' => route('logout', [], false),
            ],
        ]);
    })->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
        $request->fulfill();

        $user = $request->user();
        $ownerMembership = $user->memberships()->active()->with('organization')->oldest('id')->first();

        if ($ownerMembership !== null) {
            $request->session()->put('tenant.organization_id', $ownerMembership->organization_id);
        }

        $destination = $user->is_platform_admin
            ? route('platform.dashboard')
            : ($ownerMembership !== null
                ? ($ownerMembership->role === MembershipRole::Owner
                    && ! $ownerMembership->organization->venues()->exists()
                        ? route('owner.onboarding.venue')
                        : route('owner.dashboard'))
                : route('player.bookings.index'));

        return redirect()->intended($destination)
            ->with('status', 'Your account email is verified.');
    })->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('/email/verification-notification', function (Request $request) {
        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', 'verification-link-sent');
    })->middleware('throttle:6,1')->name('verification.send');
});

Route::prefix('player')->name('player.')->middleware(['auth', 'throttle:authenticated'])->group(function () {
    Route::get('/account', [AccountSettingsController::class, 'playerEdit'])->name('account.edit');
    Route::patch('/account/profile', [AccountSettingsController::class, 'updateProfile'])
        ->middleware('throttle:6,1')
        ->name('account.profile.update');
    Route::put('/account/password', [AccountSettingsController::class, 'updatePassword'])
        ->middleware('throttle:6,1')
        ->name('account.password.update');
    Route::post('/account/password-link', [AccountPasswordResetController::class, 'send'])
        ->middleware('throttle:3,60')
        ->name('account.password-link.store');
    Route::get('/bookings', [PlayerBookingController::class, 'index'])->name('bookings.index');
    Route::get('/open-plays', [PlayerOpenPlayController::class, 'index'])->name('open-plays.index');
    Route::get('/open-plays/{reference}', [PlayerOpenPlayController::class, 'show'])->name('open-plays.show');
    Route::get('/open-plays/{reference}/live-state', [PlayerOpenPlayController::class, 'liveState'])->name('open-plays.live-state');
    Route::post('/open-plays/{reference}/join', [PlayerOpenPlayController::class, 'join'])
        ->middleware('throttle:player-booking')->name('open-plays.join');
    Route::post('/open-plays/{reference}/checkout', [PlayerOpenPlayController::class, 'checkout'])
        ->middleware('throttle:player-booking')->name('open-plays.checkout');
    Route::get('/open-plays/{reference}/payment/return', [PlayerOpenPlayController::class, 'paymentReturn'])
        ->middleware('throttle:player-booking')->name('open-plays.payment.return');
    Route::patch('/open-plays/{reference}/cancel', [PlayerOpenPlayController::class, 'cancel'])
        ->middleware('throttle:player-booking')->name('open-plays.cancel');
    Route::get('/bookings/{reference}', [PlayerBookingController::class, 'show'])
        ->name('bookings.show');
    Route::post('/bookings/{reference}/confirm', [PlayerBookingController::class, 'confirm'])
        ->middleware('throttle:player-booking')
        ->name('bookings.confirm');
    Route::post('/bookings/{reference}/checkout', [PlayerBookingController::class, 'checkout'])
        ->middleware('throttle:player-booking')
        ->name('bookings.checkout');
    Route::get('/bookings/{reference}/payment/return', [PlayerBookingController::class, 'paymentReturn'])
        ->middleware('throttle:player-booking')
        ->name('bookings.payment.return');
    Route::patch('/bookings/{reference}/cancel', [PlayerBookingController::class, 'cancel'])
        ->middleware('throttle:player-booking')
        ->name('bookings.cancel');
    Route::post('/bookings/{reference}/refund-request', [PlayerRefundRequestController::class, 'store'])
        ->middleware('throttle:player-booking')
        ->name('bookings.refunds.store');
    Route::post('/bookings/{reference}/review', [PlayerVenueReviewController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('bookings.review.store');
    Route::patch('/notifications/{notification}/read', [PlayerNotificationController::class, 'read'])
        ->name('notifications.read');
    Route::get('/preferences', [PlayerMarketingPreferenceController::class, 'edit'])
        ->name('preferences.edit');
    Route::put('/preferences', [PlayerMarketingPreferenceController::class, 'update'])
        ->name('preferences.update');
    Route::get('/reactivation/{clickToken}', ReactivationClickController::class)
        ->name('reactivation.click');
});

Route::prefix('account/notifications')->name('notifications.')->middleware(['auth', 'throttle:authenticated'])->group(function () {
    Route::get('/', [NotificationSettingsController::class, 'edit'])->name('settings.edit');
    Route::put('/', [NotificationSettingsController::class, 'update'])->middleware('throttle:6,1')->name('settings.update');
    Route::post('/push-subscriptions', [NotificationSettingsController::class, 'storeSubscription'])->middleware('throttle:20,1')->name('push.store');
    Route::delete('/push-subscriptions/current', [NotificationSettingsController::class, 'destroyCurrentBrowserSubscription'])->middleware('throttle:20,1')->name('push.destroy-current');
    Route::delete('/push-subscriptions/{pushSubscription}', [NotificationSettingsController::class, 'destroySubscription'])->middleware('throttle:20,1')->name('push.destroy');
});

Route::middleware(['auth', 'throttle:authenticated'])->prefix('notifications')->name('notifications.')->group(function () {
    Route::get('/', [NotificationCenterController::class, 'index'])->name('index');
    Route::get('/summary', [NotificationCenterController::class, 'summary'])->name('summary');
    Route::patch('/read-all', [NotificationCenterController::class, 'readAll'])->name('read-all');
    Route::patch('/{notification}/read', [NotificationCenterController::class, 'read'])->name('read');
    Route::get('/{notification}/open', [NotificationCenterController::class, 'open'])->name('open');
});

Route::post('/venues/{venueSlug}/holds', [PlayerBookingController::class, 'store'])
    ->middleware(['auth', 'throttle:player-booking'])
    ->name('player.bookings.store');

Route::prefix('owner')->name('owner.')->middleware(['auth', 'tenant', 'owner.claim-workspace', 'throttle:authenticated'])->group(function () {
    Route::get('/onboarding/venue', VenueOnboardingController::class)->name('onboarding.venue');
    Route::get('/account', [AccountSettingsController::class, 'ownerEdit'])->name('account.edit');
    Route::patch('/account/profile', [AccountSettingsController::class, 'updateProfile'])
        ->middleware('throttle:6,1')
        ->name('account.profile.update');
    Route::put('/account/password', [AccountSettingsController::class, 'updatePassword'])
        ->middleware('throttle:6,1')
        ->name('account.password.update');
    Route::post('/account/password-link', [AccountPasswordResetController::class, 'send'])
        ->middleware('throttle:3,60')
        ->name('account.password-link.store');
});

Route::prefix('owner')->name('owner.')->middleware(['auth', 'verified', 'tenant', 'owner.claim-workspace', 'throttle:authenticated'])->group(function () {
    Route::get('/google-business-profile/callback', [GoogleBusinessProfileController::class, 'callback'])
        ->middleware('throttle:google-business-profile')
        ->name('google-business-profile.callback');
    Route::get('/dashboard', OwnerDashboardController::class)->name('dashboard');
    Route::get('/notifications', [NotificationCenterController::class, 'ownerIndex'])->name('notifications.index');
    Route::get('/team', [OwnerTeamController::class, 'index'])->name('team.index');
    Route::patch('/team/{membership}', [OwnerTeamController::class, 'update'])
        ->whereNumber('membership')
        ->name('team.update');
    Route::patch('/team/{membership}/suspend', [OwnerTeamController::class, 'suspend'])
        ->whereNumber('membership')
        ->name('team.suspend');
    Route::patch('/team/{membership}/reactivate', [OwnerTeamController::class, 'reactivate'])
        ->whereNumber('membership')
        ->name('team.reactivate');
    Route::delete('/team/{membership}', [OwnerTeamController::class, 'destroy'])
        ->whereNumber('membership')
        ->name('team.destroy');
    Route::post('/team/invitations', [OwnerStaffInvitationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('team.invitations.store');
    Route::post('/team/invitations/{invitation}/resend', [OwnerStaffInvitationController::class, 'resend'])
        ->whereNumber('invitation')
        ->middleware('throttle:6,1')
        ->name('team.invitations.resend');
    Route::delete('/team/invitations/{invitation}', [OwnerStaffInvitationController::class, 'revoke'])
        ->whereNumber('invitation')
        ->name('team.invitations.revoke');
    Route::get('/analytics', OwnerAnalyticsController::class)->name('analytics');
    Route::resource('open-plays', OwnerOpenPlayController::class);
    Route::post('/open-plays/{openPlay}/publish', [OwnerOpenPlayController::class, 'publish'])->name('open-plays.publish');
    Route::post('/open-plays/{openPlay}/cancel', [OwnerOpenPlayController::class, 'cancel'])->name('open-plays.cancel');
    Route::post('/open-plays/{openPlay}/complete', [OwnerOpenPlayController::class, 'complete'])->name('open-plays.complete');
    Route::patch('/open-plays/{openPlay}/participants/{participant}/attendance', [OwnerOpenPlayController::class, 'attendance'])
        ->name('open-plays.participants.attendance');
    Route::patch('/open-plays/{openPlay}/participants/{participant}/payment', [OwnerOpenPlayController::class, 'payment'])
        ->name('open-plays.participants.payment');
    Route::post('/open-plays/{openPlay}/live/start', [OwnerOpenPlayController::class, 'startLive'])->name('open-plays.live.start');
    Route::patch('/open-plays/{openPlay}/participants/{participant}/queue', [OwnerOpenPlayController::class, 'queue'])->name('open-plays.participants.queue');
    Route::get('/open-plays/{openPlay}/live/recommendation', [OwnerOpenPlayController::class, 'recommendation'])->name('open-plays.live.recommendation');
    Route::post('/open-plays/{openPlay}/live/matches', [OwnerOpenPlayController::class, 'startMatch'])->name('open-plays.live.matches.store');
    Route::post('/open-plays/{openPlay}/live/matches/{match}/finish', [OwnerOpenPlayController::class, 'finishMatch'])->name('open-plays.live.matches.finish');
    Route::get('/loyalty', OwnerLoyaltyController::class)->name('loyalty.index');
    Route::get('/booking-links', [OwnerBookingLinkController::class, 'index'])
        ->name('booking-links.index');
    Route::patch('/booking-links/{visibilityLink}', [OwnerBookingLinkController::class, 'update'])
        ->name('booking-links.update');
    Route::delete('/booking-links/{visibilityLink}', [OwnerBookingLinkController::class, 'destroy'])
        ->name('booking-links.destroy');
    Route::get('/growth', OwnerGrowthRecommendationController::class)->name('growth.index');
    Route::post('/growth/{recommendationKey}/state', [OwnerGrowthRecommendationStateController::class, 'store'])
        ->where('recommendationKey', '[a-f0-9]{64}')
        ->name('growth.state.store');
    Route::delete('/growth/{recommendationKey}/state', [OwnerGrowthRecommendationStateController::class, 'destroy'])
        ->where('recommendationKey', '[a-f0-9]{64}')
        ->name('growth.state.destroy');
    Route::get('/visibility', OwnerVisibilityController::class)->name('visibility.index');
    Route::get('/directory-claims', [VenueClaimController::class, 'index'])->name('directory-claims.index');
    Route::get('/venue-invitations/{invitationToken}', [VenueClaimController::class, 'create'])
        ->where('invitationToken', '[a-f0-9]{64}')
        ->middleware('verified')
        ->name('directory-claims.invitations.create');
    Route::post('/venue-invitations/{invitationToken}', [VenueClaimController::class, 'store'])
        ->where('invitationToken', '[a-f0-9]{64}')
        ->middleware(['verified', 'throttle:directory-claim'])
        ->name('directory-claims.invitations.store');
    Route::post('/venue-invitations/{invitationToken}/accept-platform-assisted', [VenueClaimController::class, 'acceptPlatformAssisted'])
        ->where('invitationToken', '[a-f0-9]{64}')
        ->middleware(['verified', 'throttle:directory-claim'])
        ->name('directory-claims.invitations.accept-platform-assisted');
    Route::post('/platform-assisted-handovers/{invitation}/confirm', [VenueClaimController::class, 'confirmPlatformAssistedHandover'])
        ->whereNumber('invitation')
        ->middleware('verified')
        ->name('platform-assisted-handovers.confirm');
    Route::delete('/directory-claims/{claim}', [VenueClaimController::class, 'cancel'])
        ->name('directory-claims.cancel');
    Route::get('/location-options/cities', PsgcLocationController::class)
        ->name('location-options.cities');
    Route::get('/bookings/availability', BookingAvailabilityController::class)
        ->name('bookings.availability');
    Route::get('/bookings/blocks/create', [CourtAvailabilityBlockController::class, 'create'])
        ->name('booking-blocks.create');
    Route::post('/bookings/blocks', [CourtAvailabilityBlockController::class, 'store'])
        ->name('booking-blocks.store');
    Route::delete('/bookings/blocks/{block}', [CourtAvailabilityBlockController::class, 'destroy'])
        ->whereNumber('block')
        ->name('booking-blocks.destroy');
    Route::get('/court-closures', [OwnerCourtClosureController::class, 'index'])->name('court-closures.index');
    Route::get('/court-closures/create', [OwnerCourtClosureController::class, 'create'])->name('court-closures.create');
    Route::post('/court-closures/preview', [OwnerCourtClosureController::class, 'preview'])->name('court-closures.preview');
    Route::post('/court-closures', [OwnerCourtClosureController::class, 'store'])->name('court-closures.store');
    Route::patch('/court-closures/{closure}/reopen', [OwnerCourtClosureController::class, 'reopen'])
        ->whereNumber('closure')
        ->name('court-closures.reopen');
    Route::get('/bookings', [BookingController::class, 'index'])->name('bookings.index');
    Route::get('/bookings/create', [BookingController::class, 'create'])->name('bookings.create');
    Route::post('/bookings', [BookingController::class, 'store'])->name('bookings.store');
    Route::patch('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])
        ->name('bookings.cancel');
    Route::patch('/bookings/{booking}/payment', [PaymentController::class, 'update'])
        ->name('bookings.payment.update');
    Route::post('/refunds/{refundRequest}/approve', [OwnerRefundRequestController::class, 'approve'])
        ->whereNumber('refundRequest')
        ->name('refunds.approve');
    Route::post('/refunds/{refundRequest}/retry', [OwnerRefundRequestController::class, 'approve'])
        ->whereNumber('refundRequest')
        ->name('refunds.retry');
    Route::post('/refunds/{refundRequest}/reject', [OwnerRefundRequestController::class, 'reject'])
        ->whereNumber('refundRequest')
        ->name('refunds.reject');
    Route::get('/earnings', OwnerSettlementController::class)->name('settlements.index');
    Route::put('/earnings/payment-details', [OwnerPayoutProfileController::class, 'update'])
        ->name('settlements.profile.update');
    Route::post('/earnings/request', OwnerPayoutRequestController::class)
        ->name('settlements.request');
    Route::get('/earnings/payouts/{payout}/statement', OwnerPayoutStatementController::class)
        ->name('settlements.payouts.statement');
    Route::resource('promotions', PromotionController::class);
    Route::get('/reactivation', [ReactivationCampaignController::class, 'index'])
        ->name('reactivation.index');
    Route::get('/reactivation/create', [ReactivationCampaignController::class, 'create'])
        ->name('reactivation.create');
    Route::post('/reactivation', [ReactivationCampaignController::class, 'store'])
        ->name('reactivation.store');
    Route::get('/reactivation/{campaign}/edit', [ReactivationCampaignController::class, 'edit'])
        ->name('reactivation.edit');
    Route::patch('/reactivation/{campaign}', [ReactivationCampaignController::class, 'update'])
        ->name('reactivation.update');
    Route::get('/reactivation/{campaign}', [ReactivationCampaignController::class, 'show'])
        ->name('reactivation.show');
    Route::post('/reactivation/{campaign}/send', [ReactivationCampaignController::class, 'send'])
        ->name('reactivation.send');
    Route::patch('/reactivation/{campaign}/cancel', [ReactivationCampaignController::class, 'cancel'])
        ->name('reactivation.cancel');
    Route::patch('/reactivation/{campaign}/automation', [ReactivationCampaignController::class, 'toggleAutomation'])
        ->name('reactivation.automation.toggle');
    Route::post('/venues/{venue}/photos', [VenuePhotoController::class, 'store'])
        ->name('venues.photos.store');
    Route::post('/venues/{venue}/visibility-links', [OwnerVisibilityLinkController::class, 'store'])
        ->name('venues.visibility-links.store');
    Route::put('/venues/{venue}/external-booking-destination', [ExternalBookingDestinationController::class, 'update'])
        ->name('venues.external-booking-destination.update');
    Route::post('/venues/{venue}/booking-links', [OwnerBookingLinkController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('venues.booking-links.store');
    Route::post('/venues/{venue}/google-place', [VenuePlaceController::class, 'store'])
        ->name('venues.google-place.store');
    Route::post('/venues/{venue}/google-business-profile/connect', [GoogleBusinessProfileController::class, 'connect'])
        ->middleware('throttle:google-business-profile')
        ->name('venues.google-business-profile.connect');
    Route::post('/venues/{venue}/google-business-profile/retry', [GoogleBusinessProfileController::class, 'retry'])
        ->middleware('throttle:google-business-profile')
        ->name('venues.google-business-profile.retry');
    Route::post('/venues/{venue}/google-business-profile/candidates/{candidateKey}', [GoogleBusinessProfileController::class, 'confirm'])
        ->where('candidateKey', '[a-f0-9]{64}')
        ->middleware('throttle:google-business-profile')
        ->name('venues.google-business-profile.confirm');
    Route::delete('/venues/{venue}/google-business-profile', [GoogleBusinessProfileController::class, 'disconnect'])
        ->middleware('throttle:google-business-profile')
        ->name('venues.google-business-profile.disconnect');
    Route::patch('/venues/{venue}/loyalty', [\App\Http\Controllers\Owner\VenueLoyaltyController::class, 'update'])
        ->name('venues.loyalty.update');
    Route::patch('/venues/{venue}/loyalty/terms', [\App\Http\Controllers\Owner\VenueLoyaltyController::class, 'terms'])
        ->name('venues.loyalty.terms');
    Route::patch('/venues/{venue}/open-play-loyalty', [\App\Http\Controllers\Owner\VenueLoyaltyController::class, 'updateOpenPlay'])
        ->name('venues.open-play-loyalty.update');
    Route::patch('/venues/{venue}/open-play-loyalty/terms', [\App\Http\Controllers\Owner\VenueLoyaltyController::class, 'openPlayTerms'])
        ->name('venues.open-play-loyalty.terms');
    Route::patch('/venues/{venue}/photos/{photo}', [VenuePhotoController::class, 'update'])
        ->name('venues.photos.update');
    Route::delete('/venues/{venue}/photos/{photo}', [VenuePhotoController::class, 'destroy'])
        ->name('venues.photos.destroy');
    Route::resource('venues', VenueController::class);
    Route::get('/venues/{venue}/hours', [OperatingHoursController::class, 'edit'])
        ->name('venues.hours.edit');
    Route::put('/venues/{venue}/hours', [OperatingHoursController::class, 'update'])
        ->name('venues.hours.update');
    Route::resource('venues.resources', CourtResourceController::class)
        ->only(['create', 'store', 'edit', 'update', 'destroy']);
    Route::get('/venues/{venue}/resources/{resource}/pricing', [CourtPricingRuleController::class, 'index'])
        ->name('venues.resources.pricing.index');
    Route::post('/venues/{venue}/resources/{resource}/pricing', [CourtPricingRuleController::class, 'store'])
        ->name('venues.resources.pricing.store');
    Route::put('/venues/{venue}/resources/{resource}/pricing/{pricingRule}', [CourtPricingRuleController::class, 'update'])
        ->name('venues.resources.pricing.update');
    Route::delete('/venues/{venue}/resources/{resource}/pricing/{pricingRule}', [CourtPricingRuleController::class, 'destroy'])
        ->name('venues.resources.pricing.destroy');
});

Route::post('/owner/organizations/{organization}/activate', OrganizationContextController::class)
    ->middleware(['auth', 'verified'])
    ->name('owner.organizations.activate');

Route::prefix('partner')->name('partner.')->middleware(['auth', 'sales.partner', 'throttle:authenticated'])->group(function () {
    Route::get('/dashboard', PartnerDashboardController::class)->name('dashboard');
    Route::get('/leads', [PartnerLeadController::class, 'index'])->name('leads.index');
    Route::get('/leads/create', [PartnerLeadController::class, 'create'])->name('leads.create');
    Route::post('/leads', [PartnerLeadController::class, 'store'])->name('leads.store');
    Route::get('/leads/{lead}', [PartnerLeadController::class, 'show'])->name('leads.show');
    Route::put('/leads/{lead}', [PartnerLeadController::class, 'update'])->name('leads.update');
    Route::patch('/leads/{lead}/status', [PartnerLeadController::class, 'transition'])->name('leads.transition');
    Route::post('/leads/{lead}/activities', [PartnerLeadActivityController::class, 'store'])->name('leads.activities.store');
    Route::post('/leads/{lead}/follow-ups', [PartnerFollowUpTaskController::class, 'store'])->name('leads.follow-ups.store');
    Route::get('/tasks', [PartnerFollowUpTaskController::class, 'index'])->name('tasks.index');
    Route::post('/follow-ups/{task}/complete', [PartnerFollowUpTaskController::class, 'complete'])->name('follow-ups.complete');
    Route::post('/follow-ups/{task}/reschedule', [PartnerFollowUpTaskController::class, 'reschedule'])->name('follow-ups.reschedule');
    Route::post('/follow-ups/{task}/cancel', [PartnerFollowUpTaskController::class, 'cancel'])->name('follow-ups.cancel');
    Route::get('/statements', PartnerFinancialStatementController::class)->name('statements.index');
    Route::get('/payouts/{payout}/evidence/{evidence}', [PartnerPayoutEvidenceController::class, 'download'])
        ->name('payouts.evidence.download');
});

Route::prefix('platform')->name('platform.')->middleware(['auth', 'platform.admin', 'throttle:authenticated'])->group(function () {
    Route::get('/dashboard', PlatformDashboardController::class)->name('dashboard');
    Route::get('/analytics', PlatformAnalyticsController::class)->name('analytics');
    Route::get('/growth', PlatformGrowthRecommendationController::class)->name('growth.index');
    Route::get('/payments', [PlatformPaymentSettingsController::class, 'index'])->name('payments.index');
    Route::get('/court-closures', [PlatformCourtClosureController::class, 'index'])->name('court-closures.index');
    Route::post('/court-closures/{closure}/approve', [PlatformCourtClosureController::class, 'approve'])
        ->whereNumber('closure')
        ->name('court-closures.approve');
    Route::post('/court-closures/{closure}/retry', [PlatformCourtClosureController::class, 'retry'])
        ->whereNumber('closure')
        ->name('court-closures.retry');
    Route::post('/payments/service-fees', [PlatformPaymentSettingsController::class, 'store'])->name('payments.service-fees.store');
    Route::patch('/payments/service-fees/{rule}', [PlatformPaymentSettingsController::class, 'update'])->name('payments.service-fees.update');
    Route::post('/payments/{payment}/record-refund', PlatformPaymentRefundController::class)->name('payments.refunds.store');
    Route::get('/owner-payouts', PlatformOwnerSettlementController::class)->name('owner-payouts.index');
    Route::post('/owner-payouts', [PlatformOwnerPayoutController::class, 'store'])->name('owner-payouts.store');
    Route::post('/owner-payouts/adjustments', [PlatformOwnerPayoutController::class, 'adjust'])->name('owner-payouts.adjustments.store');
    Route::post('/owner-payouts/{payout}/approve', [PlatformOwnerPayoutController::class, 'approve'])->name('owner-payouts.approve');
    Route::post('/owner-payouts/{payout}/process', [PlatformOwnerPayoutController::class, 'process'])->name('owner-payouts.process');
    Route::post('/owner-payouts/{payout}/send', [PlatformOwnerPayoutController::class, 'send'])->name('owner-payouts.send');
    Route::post('/owner-payouts/{payout}/fail', [PlatformOwnerPayoutController::class, 'fail'])->name('owner-payouts.fail');
    Route::post('/owner-payouts/{payout}/cancel', [PlatformOwnerPayoutController::class, 'cancel'])->name('owner-payouts.cancel');
    Route::post('/owner-payouts/{payout}/reverse', [PlatformOwnerPayoutController::class, 'reverse'])->name('owner-payouts.reverse');
    Route::get('/owner-payouts/{payout}/statement', PlatformOwnerPayoutStatementController::class)->name('owner-payouts.statement');
    Route::get('/reviews', [PlatformVenueReviewController::class, 'index'])->name('reviews.index');
    Route::patch('/reviews/{review}', [PlatformVenueReviewController::class, 'update'])
        ->name('reviews.update');
    Route::get('/venue-applications', [PlatformVenueApplicationController::class, 'index'])
        ->name('venue-applications.index');
    Route::post('/venue-applications/{application}/approve', [PlatformVenueApplicationController::class, 'approve'])
        ->name('venue-applications.approve');
    Route::post('/venue-applications/{application}/reject', [PlatformVenueApplicationController::class, 'reject'])
        ->name('venue-applications.reject');
    Route::post('/venue-applications/{application}/verify-marketplace', [PlatformVenueApplicationController::class, 'verifyMarketplace'])
        ->name('venue-applications.verify-marketplace');
    Route::get('/location-options/cities', PsgcLocationController::class)
        ->name('location-options.cities');
    Route::get('/directory', [PlatformVenueDirectoryController::class, 'index'])->name('directory.index');
    Route::get('/directory/create', [PlatformVenueDirectoryController::class, 'create'])->name('directory.create');
    Route::post('/directory', [PlatformVenueDirectoryController::class, 'store'])->name('directory.store');
    Route::get('/directory/{directoryListing}/edit', [PlatformVenueDirectoryController::class, 'edit'])->name('directory.edit');
    Route::put('/directory/{directoryListing}', [PlatformVenueDirectoryController::class, 'update'])->name('directory.update');
    Route::post('/directory/{directoryListing}/verify', [PlatformVenueDirectoryController::class, 'verify'])->name('directory.verify');
    Route::post('/directory/{directoryListing}/publish', [PlatformVenueDirectoryController::class, 'publish'])->name('directory.publish');
    Route::post('/directory/{directoryListing}/close', [PlatformVenueDirectoryController::class, 'close'])->name('directory.close');
    Route::post('/directory/{directoryListing}/remove', [PlatformVenueDirectoryController::class, 'remove'])->name('directory.remove');
    Route::post('/directory/{directoryListing}/claim-invitations', [PlatformVenueDirectoryController::class, 'issueClaimInvitation'])->name('directory.claim-invitations.store');
    Route::delete('/directory/{directoryListing}/claim-invitations/{invitation}', [PlatformVenueDirectoryController::class, 'revokeClaimInvitation'])->name('directory.claim-invitations.destroy');
    Route::post('/directory/claims/{claim}/approve', [PlatformVenueDirectoryController::class, 'approveClaim'])->name('directory.claims.approve');
    Route::post('/directory/claims/{claim}/reject', [PlatformVenueDirectoryController::class, 'rejectClaim'])->name('directory.claims.reject');
    Route::post('/directory/claims/{claim}/verify-proof', [PlatformVenueDirectoryController::class, 'verifyClaimProof'])->name('directory.claims.verify-proof');
    Route::post('/directory/{directoryListing}/verify-claimed-venue', [PlatformVenueDirectoryController::class, 'verifyClaimedVenue'])->name('directory.claimed-venue.verify');
    Route::post('/directory/{directoryListing}/revoke-claimed-venue', [PlatformVenueDirectoryController::class, 'revokeClaimedVenue'])->name('directory.claimed-venue.revoke');
    Route::patch('/directory/reports/{report}', [PlatformVenueDirectoryController::class, 'reviewReport'])->name('directory.reports.review');
    Route::get('/sales', PlatformSalesController::class)->name('sales.index');
    Route::get('/sales/operations', SalesOperationsController::class)->name('sales.operations.index');
    Route::get('/sales/applications', [PlatformSalesPartnerApplicationController::class, 'index'])->name('sales.applications.index');
    Route::get('/sales/applications/{application}', [PlatformSalesPartnerApplicationController::class, 'show'])->name('sales.applications.show');
    Route::post('/sales/applications/{application}/review', [PlatformSalesPartnerApplicationController::class, 'review'])->name('sales.applications.review');
    Route::post('/sales/applications/{application}/approve', [PlatformSalesPartnerApplicationController::class, 'approve'])->name('sales.applications.approve');
    Route::post('/sales/applications/{application}/reject', [PlatformSalesPartnerApplicationController::class, 'reject'])->name('sales.applications.reject');
    Route::post('/sales/applications/{application}/resend-verification', [PlatformSalesPartnerApplicationController::class, 'resend'])->name('sales.applications.resend-verification');
    Route::post('/sales/applications/{application}/resend-activation', [PlatformSalesPartnerApplicationController::class, 'resendActivation'])->name('sales.applications.resend-activation');
    Route::get('/sales/recruitment-settings', [SalesPartnerRecruitmentSettingsController::class, 'edit'])->name('sales.recruitment-settings.edit');
    Route::put('/sales/recruitment-settings', [SalesPartnerRecruitmentSettingsController::class, 'update'])->name('sales.recruitment-settings.update');
    Route::get('/sales/leads/{lead}', [PlatformSalesLeadController::class, 'show'])->name('sales.leads.show');
    Route::post('/sales/partners', [PlatformSalesPartnerController::class, 'store'])->name('sales.partners.store');
    Route::patch('/sales/partners/{partner}', [PlatformSalesPartnerController::class, 'update'])->name('sales.partners.update');
    Route::patch('/sales/leads/{lead}/status', [PlatformSalesLeadController::class, 'transition'])->name('sales.leads.transition');
    Route::post('/sales/leads/{lead}/activate', [PlatformSalesLeadController::class, 'activate'])->name('sales.leads.activate');
    Route::post('/sales/leads/{lead}/override', [PlatformSalesLeadController::class, 'override'])->name('sales.leads.override');
    Route::post('/sales/commission-rules', [PlatformCommissionRuleController::class, 'store'])->name('sales.rules.store');
    Route::patch('/sales/commission-rules/{rule}', [PlatformCommissionRuleController::class, 'update'])->name('sales.rules.update');
    Route::post('/sales/commissions/adjust', [PlatformCommissionEntryController::class, 'adjust'])->name('sales.commissions.adjust');
    Route::post('/sales/activation-outcomes/{outcome}/resolve', PlatformActivationOutcomeResolutionController::class)->name('sales.activation-outcomes.resolve');
    Route::post('/sales/commissions/{entry}/approve', [PlatformCommissionEntryController::class, 'approve'])->name('sales.commissions.approve');
    Route::post('/sales/commissions/{entry}/reverse', [PlatformCommissionEntryController::class, 'reverse'])->name('sales.commissions.reverse');
    Route::post('/sales/payouts', [PlatformPartnerPayoutController::class, 'store'])->name('sales.payouts.store');
    Route::post('/sales/payouts/{payout}/approve', [PlatformPartnerPayoutController::class, 'approve'])->name('sales.payouts.approve');
    Route::post('/sales/payouts/{payout}/pay', [PlatformPartnerPayoutController::class, 'pay'])->name('sales.payouts.pay');
    Route::post('/sales/payouts/{payout}/cancel', [PlatformPartnerPayoutController::class, 'cancel'])->name('sales.payouts.cancel');
    Route::post('/sales/payouts/{payout}/evidence', [PlatformPartnerPayoutEvidenceController::class, 'store'])
        ->name('sales.payouts.evidence.store');
    Route::get('/sales/payouts/{payout}/evidence/{evidence}', [PlatformPartnerPayoutEvidenceController::class, 'download'])
        ->name('sales.payouts.evidence.download');
});

Route::get('/{sportSlug}/{citySlug}', [DiscoveryController::class, 'sportCity'])
    ->middleware('throttle:marketplace')
    ->where([
        'sportSlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'citySlug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
    ])
    ->name('marketplace.courts.sport-city');
