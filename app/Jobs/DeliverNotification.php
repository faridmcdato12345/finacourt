<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Notifications\Contracts\WebPushGateway;
use App\Notifications\DatabaseDeliveryNotification;
use App\Notifications\MailDeliveryNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeliverNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [15, 60, 300];

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue((string) config('notifications.queue', 'notifications'));
    }

    public function handle(WebPushGateway $push): void
    {
        $delivery = DB::transaction(function (): ?NotificationDelivery {
            $locked = NotificationDelivery::query()->with('recipient')->lockForUpdate()->find($this->deliveryId);
            if ($locked === null || in_array($locked->status, ['accepted', 'delivered', 'skipped', 'suppressed'], true)) {
                return null;
            }

            $locked->update([
                'status' => 'processing',
                'attempt_count' => $locked->attempt_count + 1,
                'processing_at' => now('UTC'),
            ]);

            return $locked->fresh(['recipient']);
        });

        if ($delivery === null || $delivery->recipient === null) {
            return;
        }

        $payload = [...$delivery->payload, 'notification_id' => $delivery->getKey()];
        try {
            if ($delivery->channel === 'in_app') {
                $notification = $delivery->recipient->notifications()->create([
                    'id' => (string) Str::uuid(),
                    'type' => DatabaseDeliveryNotification::class,
                    'data' => $payload,
                ]);
                $delivery->forceFill(['database_notification_id' => $notification->getKey()])->save();
            } elseif ($delivery->channel === 'email') {
                if (! config('notifications.email_enabled') || blank($delivery->recipient->email)) {
                    $this->skip($delivery, 'Email notifications are disabled or this account has no email address.');

                    return;
                }
                $delivery->recipient->notifyNow(new MailDeliveryNotification($payload));
            } elseif ($delivery->channel === 'web_push') {
                if ($push->send($delivery->recipient, $payload) === 0) {
                    $this->skip($delivery, 'No active compatible device subscription is available.');

                    return;
                }
            } else {
                $this->skip($delivery, 'Unsupported notification channel.');

                return;
            }

            $delivery->forceFill([
                'status' => 'accepted',
                'accepted_at' => now('UTC'),
                'failure_reason' => null,
            ])->save();
        } catch (\Throwable $exception) {
            $delivery->forceFill(['failure_reason' => str($exception->getMessage())->limit(500, '')->toString()])->save();
            throw $exception;
        }
    }

    public function failed(\Throwable $exception): void
    {
        NotificationDelivery::query()->whereKey($this->deliveryId)->update([
            'status' => 'failed',
            'failed_at' => now('UTC'),
            'failure_reason' => str($exception->getMessage())->limit(500, '')->toString(),
            'updated_at' => now('UTC'),
        ]);
    }

    private function skip(NotificationDelivery $delivery, string $reason): void
    {
        $delivery->forceFill(['status' => 'skipped', 'skipped_at' => now('UTC'), 'failure_reason' => $reason])->save();
    }
}
