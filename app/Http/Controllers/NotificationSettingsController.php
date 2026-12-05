<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class NotificationSettingsController extends Controller
{
    public function edit(Request $request): View
    {
        return view('account.notifications.edit', [
            'preference' => $request->user()->notificationPreference,
            'subscriptions' => $request->user()->pushSubscriptions()->whereNull('expired_at')->latest()->get(),
            'pushConfigured' => $this->pushConfigured(),
            'vapidPublicKey' => config('notifications.web_push.public_key'),
            ...$this->seo(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'email_booking' => ['nullable', 'boolean'], 'email_payment' => ['nullable', 'boolean'], 'email_reminder' => ['nullable', 'boolean'],
            'in_app_booking' => ['nullable', 'boolean'], 'in_app_payment' => ['nullable', 'boolean'], 'in_app_reminder' => ['nullable', 'boolean'],
            'web_push_booking' => ['nullable', 'boolean'], 'web_push_payment' => ['nullable', 'boolean'], 'web_push_reminder' => ['nullable', 'boolean'],
        ]);

        $channels = [];
        foreach (['email', 'in_app', 'web_push'] as $channel) {
            foreach (['booking', 'payment', 'reminder', 'loyalty'] as $category) {
                $channels[$channel][$category] = $category === 'loyalty' ? true : $request->boolean("{$channel}_{$category}");
            }
        }
        $request->user()->notificationPreference()->updateOrCreate([], ['channels' => $channels]);

        return back()->with('status', 'Your service notification preferences were saved.');
    }

    public function storeSubscription(Request $request): JsonResponse
    {
        abort_unless($this->pushConfigured(), 404);
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:1000'],
            'keys.auth' => ['required', 'string', 'max:1000'],
            'contentEncoding' => ['nullable', 'in:aesgcm,aes128gcm'],
            'deviceLabel' => ['nullable', 'string', 'max:120'],
        ]);
        $this->assertTrustedPushEndpoint($data['endpoint']);
        $hash = hash('sha256', $data['endpoint']);
        $subscription = PushSubscription::query()->where('endpoint_hash', $hash)->first();
        if ($subscription !== null && $subscription->user_id !== $request->user()->getKey()) {
            abort(409, 'This browser subscription is already associated with another FinACourt account.');
        }

        $request->user()->pushSubscriptions()->updateOrCreate(['endpoint_hash' => $hash], [
            'endpoint' => $data['endpoint'],
            'public_key' => $data['keys']['p256dh'],
            'auth_token' => $data['keys']['auth'],
            'content_encoding' => $data['contentEncoding'] ?? 'aes128gcm',
            'device_label' => $data['deviceLabel'] ?? Str::limit((string) $request->userAgent(), 120, ''),
            'expired_at' => null,
        ]);

        return response()->json(['ok' => true]);
    }

    public function destroySubscription(Request $request, PushSubscription $pushSubscription): JsonResponse
    {
        abort_unless($pushSubscription->user_id === $request->user()->getKey(), 404);
        $pushSubscription->delete();

        return response()->json(['ok' => true]);
    }

    public function destroyCurrentBrowserSubscription(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);
        $request->user()->pushSubscriptions()
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))
            ->delete();

        return response()->json(['ok' => true]);
    }

    private function pushConfigured(): bool
    {
        return (bool) config('notifications.web_push.enabled')
            && filled(config('notifications.web_push.public_key'))
            && filled(config('notifications.web_push.private_key'));
    }

    private function assertTrustedPushEndpoint(string $endpoint): void
    {
        $parts = parse_url($endpoint);
        $host = strtolower((string) ($parts['host'] ?? ''));
        abort_unless(($parts['scheme'] ?? null) === 'https' && $host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false, 422, 'The push endpoint is invalid.');
        $isAllowed = collect((array) config('notifications.web_push.allowed_hosts', []))
            ->contains(fn (string $allowedHost): bool => $host === $allowedHost || str_ends_with($host, '.'.$allowedHost));
        abort_unless($isAllowed, 422, 'The push service is not supported.');
    }

    /** @return array{seo: array<string, string>, structuredData: array<never>} */
    private function seo(): array
    {
        return ['seo' => [
            'title' => 'Service notification settings',
            'description' => 'Manage FinACourt service notification channels and devices.',
            'canonical' => route('notifications.settings.edit'),
            'robots' => 'noindex,nofollow',
            'type' => 'website',
        ], 'structuredData' => []];
    }
}
