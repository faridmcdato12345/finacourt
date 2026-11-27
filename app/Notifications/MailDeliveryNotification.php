<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MailDeliveryNotification extends Notification
{
    /** @param array<string, mixed> $payload */
    public function __construct(private readonly array $payload) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) $this->payload['title'])
            ->view(['html' => 'mail.notification', 'text' => 'mail.notification-text'], [
                'recipientName' => $notifiable->name,
                'title' => $this->payload['title'],
                'notificationMessage' => $this->payload['message'],
                'actionUrl' => $this->payload['url'],
                'actionLabel' => $this->payload['action_label'] ?? 'View update',
                'supportEmail' => config('mail.from.address'),
                'logoUrl' => asset('icons/app-logo.png'),
            ]);
    }
}
