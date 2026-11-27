<?php

return [
    'booking_reminder_hours' => (int) env('BOOKING_REMINDER_HOURS', 1),
    'queue' => env('NOTIFICATION_QUEUE', 'notifications'),
    'email_enabled' => (bool) env('NOTIFICATIONS_EMAIL_ENABLED', true),
    'in_app_enabled' => (bool) env('NOTIFICATIONS_IN_APP_ENABLED', true),
    'web_push' => [
        'enabled' => (bool) env('WEB_PUSH_ENABLED', false),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:notifications@finacourt.asia'),
        'allowed_hosts' => array_filter(array_map('trim', explode(',', (string) env('WEB_PUSH_ALLOWED_HOSTS', 'fcm.googleapis.com,updates.push.services.mozilla.com,web.push.apple.com,wns.windows.com')))),
    ],
];
