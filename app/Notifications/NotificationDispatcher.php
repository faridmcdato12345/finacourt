<?php

namespace App\Notifications;

use App\Jobs\DeliverNotification;
use App\Models\Booking;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Database\QueryException;

class NotificationDispatcher
{
    /** @param array<string, mixed> $payload */
    public function dispatch(User $recipient, string $event, array $payload, ?Booking $booking = null, ?Venue $venue = null, ?string $occurrence = null, ?array $channels = null): void
    {
        $definition = NotificationCatalog::definition($event);
        $payload = [
            'kind' => str($event)->replace('.', '_')->toString(),
            'title' => (string) $payload['title'],
            'message' => (string) $payload['message'],
            'url' => (string) $payload['url'],
            'action_label' => (string) ($payload['action_label'] ?? 'View update'),
            'event_type' => $event,
            'category' => $definition['category'],
            ...$payload,
        ];
        $preference = $recipient->notificationPreference;
        $base = hash('sha256', implode('|', [$event, $booking?->getKey() ?? '', $venue?->getKey() ?? '', $occurrence ?? 'current']));

        foreach ($channels ?? $definition['channels'] as $channel) {
            if (! $this->allows($recipient, $preference, $channel, $definition['category'], $definition['transactional'])) {
                continue;
            }
            if ($channel === 'web_push' && ! config('notifications.web_push.enabled')) {
                continue;
            }
            if ($channel === 'in_app' && ! config('notifications.in_app_enabled')) {
                continue;
            }

            try {
                $delivery = NotificationDelivery::query()->create([
                    'recipient_user_id' => $recipient->getKey(),
                    'booking_id' => $booking?->getKey(),
                    'venue_id' => $venue?->getKey() ?? $booking?->venue_id,
                    'event_type' => $event,
                    'category' => $definition['category'],
                    'channel' => $channel,
                    'idempotency_key' => $base,
                    'status' => 'pending',
                    'payload' => $payload,
                    'queued_at' => now('UTC'),
                ]);
            } catch (QueryException $exception) {
                // The unique key is the concurrency boundary for repeated
                // webhooks, owner actions, and scheduler overlap. Do not hide
                // unrelated database failures as if they were duplicates.
                if ((string) $exception->getCode() === '23000') {
                    continue;
                }

                throw $exception;
            }

            DeliverNotification::dispatch($delivery->getKey())->afterCommit();
        }
    }

    private function allows(User $recipient, mixed $preference, string $channel, string $category, bool $transactional): bool
    {
        if ($transactional) {
            return $preference?->allows($channel, $category, true) ?? true;
        }

        return match ($channel) {
            'email' => $recipient->marketingPreference?->canReceiveEmailMarketing() ?? false,
            'in_app' => $recipient->marketingPreference?->canReceiveInAppMarketing() ?? false,
            default => false,
        } && ($preference?->allows($channel, $category, false) ?? false);
    }
}
