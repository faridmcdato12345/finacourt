<?php

namespace App\Providers;

use App\Google\BusinessProfile\Contracts\GoogleBusinessProfileClient;
use App\Google\BusinessProfile\GoogleBusinessProfileHttpClient;
use App\Google\BusinessProfile\NullGoogleBusinessProfileClient;
use App\Models\Booking;
use App\Listeners\RecordReactivationDelivery;
use App\Models\CourtResource;
use App\Models\Organization;
use App\Models\OpenPlay;
use App\Models\Promotion;
use App\Models\ReactivationCampaign;
use App\Models\Venue;
use App\Models\VenueReview;
use App\Notifications\Contracts\WebPushGateway;
use App\Notifications\ConfiguredWebPushGateway;
use App\Notifications\NullWebPushGateway;
use App\Outreach\Contracts\GoogleSheetReader;
use App\Outreach\GoogleSheetsLeadSource;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\PaymentProviderRegistry;
use App\Payments\Providers\ManualPaymentProvider;
use App\Payments\Providers\PayMongoPaymentProvider;
use App\Payments\Providers\SimulatedDemoPaymentProvider;
use App\Payouts\Contracts\PayoutProvider;
use App\Payouts\Providers\ManualPayoutProvider;
use App\Policies\BookingPolicy;
use App\Policies\CourtResourcePolicy;
use App\Policies\OrganizationPolicy;
use App\Policies\OpenPlayPolicy;
use App\Policies\PromotionPolicy;
use App\Policies\ReactivationCampaignPolicy;
use App\Policies\VenuePolicy;
use App\Policies\VenueReviewPolicy;
use App\Tenancy\TenantContext;
use App\Visibility\Contracts\BusinessProfileGateway;
use App\Visibility\Contracts\PlacesProvider;
use App\Visibility\NullPlacesProvider;
use App\Visibility\StoredBusinessProfileGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Apple\Provider as AppleProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, fn () => new TenantContext);
        $this->app->singleton(WebPushGateway::class, function () {
            $configured = (bool) config('notifications.web_push.enabled')
                && filled(config('notifications.web_push.public_key'))
                && filled(config('notifications.web_push.private_key'));

            return $configured ? new ConfiguredWebPushGateway : new NullWebPushGateway;
        });
        $this->app->bind(GoogleSheetReader::class, GoogleSheetsLeadSource::class);
        // Google remains optional. Venue onboarding and booking never depend
        // on either provider boundary being configured or reachable.
        $this->app->singleton(PlacesProvider::class, NullPlacesProvider::class);
        $this->app->singleton(GoogleBusinessProfileClient::class, function () {
            $configured = (bool) config('google.business_profile.enabled')
                && filled(config('google.business_profile.client_id'))
                && filled(config('google.business_profile.client_secret'))
                && filled(config('google.business_profile.redirect_uri'));

            return $configured
                ? new GoogleBusinessProfileHttpClient
                : new NullGoogleBusinessProfileClient;
        });
        $this->app->singleton(BusinessProfileGateway::class, StoredBusinessProfileGateway::class);
        $this->app->singleton(ManualPaymentProvider::class);
        $this->app->singleton(PayMongoPaymentProvider::class);
        $this->app->singleton(SimulatedDemoPaymentProvider::class);
        // Owner payouts stay manual until this deployment has an activated
        // provider wallet and a tested transfer/callback integration.
        $this->app->singleton(ManualPayoutProvider::class);
        $this->app->bind(PayoutProvider::class, function ($app) {
            $provider = (string) config('settlements.provider', 'manual');

            if ($provider !== 'manual') {
                throw new \LogicException("Unsupported owner payout provider [{$provider}]. Configure OWNER_PAYOUT_PROVIDER=manual until a tested transfer integration is installed.");
            }

            return $app->make(ManualPayoutProvider::class);
        });
        $this->app->singleton(PaymentProviderRegistry::class, function ($app) {
            $providers = [$app->make(ManualPaymentProvider::class), $app->make(SimulatedDemoPaymentProvider::class)];
            $defaultProvider = (string) config('payments.default', 'manual');
            $payMongoEnabled = (bool) config('payments.providers.paymongo.enabled', false);

            if ($payMongoEnabled || $defaultProvider === 'paymongo') {
                $providers[] = $app->make(PayMongoPaymentProvider::class);
            }

            return new PaymentProviderRegistry($providers);
        });
        $this->app->bind(PaymentProvider::class, fn ($app) => $app->make(PaymentProviderRegistry::class)->default());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(NotificationSent::class, RecordReactivationDelivery::class);
        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('apple', AppleProvider::class);
        });

        Gate::policy(Organization::class, OrganizationPolicy::class);
        Gate::policy(OpenPlay::class, OpenPlayPolicy::class);
        Gate::policy(Promotion::class, PromotionPolicy::class);
        Gate::policy(ReactivationCampaign::class, ReactivationCampaignPolicy::class);
        Gate::policy(Venue::class, VenuePolicy::class);
        Gate::policy(CourtResource::class, CourtResourcePolicy::class);
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(VenueReview::class, VenueReviewPolicy::class);
        Gate::define('access-platform', fn ($user) => $user->is_platform_admin);

        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });
        RateLimiter::for('passwordless-login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(10)->by('passwordless-ip|'.$request->ip()),
                Limit::perMinute(3)->by('passwordless-email|'.$email.'|'.$request->ip()),
            ];
        });
        RateLimiter::for('passwordless-consume', fn (Request $request) => Limit::perMinute(10)
            ->by($request->ip()));
        RateLimiter::for('social-login', fn (Request $request) => Limit::perMinute(20)
            ->by($request->ip()));
        RateLimiter::for('google-business-profile', fn (Request $request) => Limit::perHour(12)
            ->by(($request->user()?->getKey() ?? 'guest').'|'.$request->ip()));
        RateLimiter::for('outreach-delivery', fn () => [
            Limit::perMinutes(
                max(1, (int) config('outreach.sending.interval_minutes', 15)),
                1,
            )->by('outreach-global'),
            Limit::perDay(max(1, (int) config('outreach.daily_limit', 5)))
                ->by('outreach-daily|'.now((string) config('outreach.timezone', 'Asia/Manila'))->toDateString()),
        ]);

        RateLimiter::for('player-booking', fn (Request $request) => Limit::perMinute(10)
            ->by(($request->user()?->getKey() ?? 'guest').'|'.$request->ip()));
        RateLimiter::for('open-play', fn (Request $request) => Limit::perMinute(10)
            ->by(($request->user()?->getKey() ?? 'guest').'|'.$request->ip()));
        RateLimiter::for('payment-webhook', fn (Request $request) => Limit::perMinute(120)
            ->by($request->route('provider').'|'.$request->ip()));
        RateLimiter::for('marketplace', fn (Request $request) => Limit::perMinute(180)
            ->by($request->ip()));
        RateLimiter::for('directory-report', fn (Request $request) => Limit::perMinute(5)
            ->by($request->ip()));
        RateLimiter::for('directory-claim', fn (Request $request) => Limit::perHour(3)
            ->by(($request->user()?->getKey() ?? 'guest').'|'.$request->ip()));
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)
            ->by($request->ip()));
        RateLimiter::for('authenticated', fn (Request $request) => Limit::perMinute(240)
            ->by(($request->user()?->getKey() ?? 'guest').'|'.$request->ip()));
    }
}
