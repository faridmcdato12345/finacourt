<?php

namespace App\Notifications;

use InvalidArgumentException;

class NotificationCatalog
{
    /** @return array{category: string, transactional: bool, channels: array<int, string>} */
    public static function definition(string $event): array
    {
        return match ($event) {
            'booking.confirmed', 'booking.cancelled', 'booking.rescheduled' => ['category' => 'booking', 'transactional' => true, 'channels' => ['email', 'in_app', 'web_push']],
            'booking.reminder' => ['category' => 'reminder', 'transactional' => true, 'channels' => ['email', 'in_app', 'web_push']],
            'payment.confirmed', 'payment.failed', 'payment.refunded', 'payment.manual.submitted', 'payment.manual.reminder', 'payment.manual.approved', 'payment.manual.rejected',
            'refund.requested', 'refund.processing', 'refund.completed', 'refund.rejected', 'refund.failed', 'refund.review_required' => ['category' => 'payment', 'transactional' => true, 'channels' => ['email', 'in_app', 'web_push']],
            'loyalty.reward.earned', 'loyalty.reward.expiring' => ['category' => 'loyalty', 'transactional' => true, 'channels' => ['email', 'in_app', 'web_push']],
            'promotion.available', 'customer.reengagement' => ['category' => 'marketing', 'transactional' => false, 'channels' => ['email', 'in_app', 'web_push']],
            default => throw new InvalidArgumentException("Unknown notification event [{$event}]."),
        };
    }
}
