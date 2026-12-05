<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class NotificationCenter
{
    /** @return array{unread_count: int, notifications: array<int, array<string, mixed>>} */
    public function summary(User $user, int $limit = 6): array
    {
        return [
            'unread_count' => $user->unreadNotifications()->count(),
            'notifications' => $user->notifications()
                ->latest()
                ->limit($limit)
                ->get()
                ->map(fn (DatabaseNotification $notification): array => $this->present($notification))
                ->all(),
        ];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function paginate(User $user, int $perPage = 20): LengthAwarePaginator
    {
        return $user->notifications()
            ->latest()
            ->paginate($perPage)
            ->through(fn (DatabaseNotification $notification): array => $this->present($notification));
    }

    /** @return array<string, mixed> */
    public function present(DatabaseNotification $notification): array
    {
        $data = $notification->data ?? [];

        return [
            'id' => $notification->getKey(),
            'title' => (string) data_get($data, 'title', 'FinACourt update'),
            'message' => (string) data_get($data, 'message', ''),
            'kind' => (string) data_get($data, 'kind', class_basename($notification->type)),
            'category' => $this->category($data),
            'action_label' => (string) data_get($data, 'action_label', 'View update'),
            'read_at' => $notification->read_at?->toISOString(),
            'created_at' => $notification->created_at?->toISOString(),
            'created_human' => $notification->created_at?->diffForHumans(),
            'open_url' => route('notifications.open', $notification),
        ];
    }

    public function destination(DatabaseNotification $notification): string
    {
        $url = (string) data_get($notification->data ?? [], 'url', '');

        return Str::startsWith($url, '/') && ! Str::startsWith($url, '//')
            ? $url
            : route('player.bookings.index');
    }

    /** @param array<string, mixed> $data */
    private function category(array $data): string
    {
        $category = (string) data_get($data, 'category', '');
        if ($category !== '') {
            return $category;
        }

        $kind = (string) data_get($data, 'kind', '');

        return match (true) {
            Str::contains($kind, ['payment', 'refund']) => 'payment',
            Str::contains($kind, 'reminder') => 'reminder',
            Str::contains($kind, ['loyalty', 'reward']) => 'loyalty',
            Str::contains($kind, ['promotion', 'reactivation']) => 'marketing',
            default => 'booking',
        };
    }
}
