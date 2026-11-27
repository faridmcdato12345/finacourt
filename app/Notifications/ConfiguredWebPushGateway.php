<?php

namespace App\Notifications;

use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\Contracts\WebPushGateway;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use RuntimeException;

class ConfiguredWebPushGateway implements WebPushGateway
{
    /** @param array<string, mixed> $payload */
    public function send(User $user, array $payload): int
    {
        $subscriptions = $user->pushSubscriptions()->whereNull('expired_at')->get();

        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $webPush = new WebPush([
            'VAPID' => [
                'subject' => (string) config('notifications.web_push.subject'),
                'publicKey' => (string) config('notifications.web_push.public_key'),
                'privateKey' => (string) config('notifications.web_push.private_key'),
            ],
        ], ['TTL' => 3600, 'urgency' => 'normal'], 15);

        $message = json_encode([
            'id' => $payload['notification_id'] ?? null,
            'event_type' => $payload['event_type'] ?? null,
            'title' => $payload['title'] ?? 'FinACourt update',
            'body' => $payload['message'] ?? '',
            'url' => $payload['url'] ?? '/player/bookings',
            'tag' => $payload['event_type'] ?? 'finacourt-update',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        /** @var array<string, PushSubscription> $byEndpoint */
        $byEndpoint = [];
        foreach ($subscriptions as $subscription) {
            $byEndpoint[$subscription->endpoint] = $subscription;
            $webPush->queueNotification(Subscription::create([
                'endpoint' => $subscription->endpoint,
                'publicKey' => $subscription->public_key,
                'authToken' => $subscription->auth_token,
                'contentEncoding' => $subscription->content_encoding,
            ]), $message);
        }

        $accepted = 0;
        $failures = [];
        foreach ($webPush->flush() as $report) {
            $subscription = $byEndpoint[$report->getEndpoint()] ?? null;
            if ($report->isSuccess()) {
                $accepted++;
                $subscription?->forceFill(['last_successful_at' => now('UTC')])->save();
            } elseif ($report->isSubscriptionExpired()) {
                $subscription?->forceFill(['expired_at' => now('UTC')])->save();
            } else {
                $failures[] = $report->getReason();
            }
        }

        if ($accepted === 0 && $failures !== []) {
            throw new RuntimeException('No web push provider accepted this notification.');
        }

        return $accepted;
    }
}
