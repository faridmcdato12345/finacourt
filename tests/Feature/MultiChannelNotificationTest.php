<?php

namespace Tests\Feature;

use App\Bookings\CancelBooking;
use App\Enums\BookingStatus;
use App\Jobs\DeliverNotification;
use App\Models\Booking;
use App\Models\CourtResource;
use App\Models\Membership;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\Venue;
use App\Notifications\BookingNotifier;
use App\Notifications\Contracts\WebPushGateway;
use App\Notifications\MailDeliveryNotification;
use App\Notifications\NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MultiChannelNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dispatcher_records_one_idempotent_delivery_per_enabled_channel(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        app(NotificationDispatcher::class)->dispatch($user, 'booking.confirmed', $this->payload(), occurrence: 'confirmed-v1');
        app(NotificationDispatcher::class)->dispatch($user, 'booking.confirmed', $this->payload(), occurrence: 'confirmed-v1');

        $this->assertDatabaseCount('notification_deliveries', 2);
        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $user->id, 'channel' => 'email', 'status' => 'pending']);
        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $user->id, 'channel' => 'in_app', 'status' => 'pending']);
        Queue::assertPushed(DeliverNotification::class, 2);
    }

    public function test_transactional_preferences_can_disable_one_channel_without_affecting_another(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $user->notificationPreference()->create(['channels' => ['email' => ['booking' => false], 'in_app' => ['booking' => true]]]);

        app(NotificationDispatcher::class)->dispatch($user, 'booking.confirmed', $this->payload(), occurrence: 'preference-v1');

        $this->assertDatabaseCount('notification_deliveries', 1);
        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $user->id, 'channel' => 'in_app']);
    }

    public function test_in_app_delivery_is_created_when_the_queued_job_runs(): void
    {
        Mail::fake();
        config()->set('queue.default', 'sync');
        $user = User::factory()->create();

        app(NotificationDispatcher::class)->dispatch($user, 'booking.reminder', $this->payload(), occurrence: 'reminder-v1');

        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $user->id, 'channel' => 'in_app', 'status' => 'accepted']);
        $this->assertSame('Reminder', $user->fresh()->notifications()->firstOrFail()->data['title']);
    }

    public function test_queued_email_delivery_is_accepted_without_blocking_the_business_event(): void
    {
        Notification::fake();
        config()->set('queue.default', 'sync');
        $user = User::factory()->create();

        app(NotificationDispatcher::class)->dispatch($user, 'payment.confirmed', $this->payload(), occurrence: 'mail-v1');

        Notification::assertSentTo($user, MailDeliveryNotification::class);
        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $user->id, 'channel' => 'email', 'status' => 'accepted']);
    }

    public function test_push_delivery_uses_one_idempotent_logical_channel_job(): void
    {
        config()->set('queue.default', 'sync');
        config()->set('notifications.web_push.enabled', true);
        $sent = 0;
        $this->app->instance(WebPushGateway::class, new class($sent) implements WebPushGateway
        {
            public function __construct(private int &$sent) {}

            public function send(User $user, array $payload): int
            {
                return ++$this->sent;
            }
        });
        $user = User::factory()->create();

        app(NotificationDispatcher::class)->dispatch($user, 'booking.reminder', $this->payload(), occurrence: 'push-v1');
        app(NotificationDispatcher::class)->dispatch($user, 'booking.reminder', $this->payload(), occurrence: 'push-v1');

        $this->assertSame(1, $sent);
        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $user->id, 'channel' => 'web_push', 'status' => 'accepted']);
    }

    public function test_push_subscription_is_owned_by_its_authenticated_user_and_endpoint_must_be_trusted(): void
    {
        config()->set('notifications.web_push.enabled', true);
        config()->set('notifications.web_push.public_key', 'test-public-key');
        config()->set('notifications.web_push.private_key', 'test-private-key');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $payload = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/test-subscription', 'keys' => ['p256dh' => 'public-key', 'auth' => 'auth-key']];

        $this->actingAs($owner)->postJson(route('notifications.push.store'), $payload)->assertOk();
        $subscription = PushSubscription::firstOrFail();
        $this->assertSame($owner->id, $subscription->user_id);
        $this->assertSame($payload['endpoint'], $subscription->endpoint);

        $this->actingAs($other)->deleteJson(route('notifications.push.destroy', $subscription))->assertNotFound();
        $this->actingAs($owner)->postJson(route('notifications.push.store'), [...$payload, 'endpoint' => 'https://127.0.0.1/private'])->assertUnprocessable();
        $this->assertDatabaseCount('push_subscriptions', 1);
    }

    public function test_logout_can_only_remove_the_current_accounts_browser_push_subscription(): void
    {
        config()->set('notifications.web_push.enabled', true);
        config()->set('notifications.web_push.public_key', 'test-public-key');
        config()->set('notifications.web_push.private_key', 'test-private-key');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $endpoint = 'https://fcm.googleapis.com/fcm/send/logout-device';
        $payload = ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'public-key', 'auth' => 'auth-key']];

        $this->actingAs($owner)->postJson(route('notifications.push.store'), $payload)->assertOk();
        $this->actingAs($other)->deleteJson(route('notifications.push.destroy-current'), ['endpoint' => $endpoint])->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 1);

        $this->actingAs($owner)->deleteJson(route('notifications.push.destroy-current'), ['endpoint' => $endpoint])->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_delivery_keys_are_scoped_to_the_recipient_and_booking_occurrence(): void
    {
        Queue::fake();
        $player = User::factory()->create();
        $otherPlayer = User::factory()->create();
        $organization = Organization::factory()->create();
        $venue = Venue::factory()->for($organization)->create();
        $booking = Booking::factory()->for($venue)->for($organization)->create(['player_user_id' => $player->id]);

        app(NotificationDispatcher::class)->dispatch($player, 'payment.confirmed', $this->payload(), $booking, $venue, 'provider-event-1');
        app(NotificationDispatcher::class)->dispatch($player, 'payment.confirmed', $this->payload(), $booking, $venue, 'provider-event-1');
        app(NotificationDispatcher::class)->dispatch($otherPlayer, 'payment.confirmed', $this->payload(), $booking, $venue, 'provider-event-1');

        $this->assertSame(4, NotificationDelivery::count());
    }

    public function test_cancelling_a_booking_dispatches_one_transactional_update_to_the_player_and_booking_manager(): void
    {
        Mail::fake();
        config()->set('queue.default', 'sync');
        $organization = Organization::factory()->create();
        $owner = User::factory()->create();
        $player = User::factory()->create();
        Membership::factory()->owner()->for($owner)->for($organization)->create();
        $venue = Venue::factory()->for($organization)->create();
        $resource = CourtResource::factory()->for($venue)->create();
        $booking = Booking::factory()->for($organization)->for($venue)->for($resource, 'resource')->for($player, 'player')->create([
            'status' => BookingStatus::Confirmed,
            'start_at' => now()->addDay(),
            'end_at' => now()->addDay()->addHour(),
        ]);

        app(CancelBooking::class)->handle($booking->id, $organization->id, $player, 'Could not attend', requireFuture: true);
        app(BookingNotifier::class)->cancelled($booking->fresh());

        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $player->id, 'event_type' => 'booking.cancelled', 'channel' => 'in_app', 'status' => 'accepted']);
        $this->assertDatabaseHas('notification_deliveries', ['recipient_user_id' => $owner->id, 'event_type' => 'booking.cancelled', 'channel' => 'in_app', 'status' => 'accepted']);
        $this->assertSame(4, NotificationDelivery::count());
    }

    /** @return array<string, string> */
    private function payload(): array
    {
        return ['title' => 'Reminder', 'message' => 'Your court starts soon.', 'url' => '/player/bookings', 'action_label' => 'View booking'];
    }
}
