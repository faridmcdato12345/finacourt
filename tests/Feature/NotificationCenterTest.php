<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\NotificationCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_and_history_are_scoped_to_the_authenticated_user(): void
    {
        $player = User::factory()->create();
        $other = User::factory()->create();
        $own = $this->notification($player, 'Your booking is confirmed.');
        $this->notification($other, 'This must not leak.');

        $this->actingAs($player)->getJson(route('notifications.summary'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.id', $own->id)
            ->assertJsonMissing(['title' => 'This must not leak.']);

        $this->actingAs($player)->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Your booking is confirmed.')
            ->assertDontSee('This must not leak.');
    }

    public function test_open_marks_only_the_owned_notification_as_read_and_rejects_external_destinations(): void
    {
        $player = User::factory()->create();
        $other = User::factory()->create();
        $safe = $this->notification($player, 'Payment confirmed', '/player/bookings/BOOKING-1');
        $unsafe = $this->notification($player, 'Unsafe destination', 'https://attacker.example/');
        $otherNotification = $this->notification($other, 'Other account', '/player/bookings/BOOKING-2');

        $this->actingAs($player)->get(route('notifications.open', $safe))
            ->assertRedirect('/player/bookings/BOOKING-1');
        $this->assertNotNull($safe->fresh()->read_at);

        $this->actingAs($player)->get(route('notifications.open', $unsafe))
            ->assertRedirect(route('player.bookings.index'));

        $this->actingAs($player)->get(route('notifications.open', $otherNotification))->assertNotFound();
        $this->assertNull($otherNotification->fresh()->read_at);
    }

    public function test_individual_and_bulk_read_endpoints_only_update_the_current_users_notifications(): void
    {
        $player = User::factory()->create();
        $other = User::factory()->create();
        $first = $this->notification($player, 'First');
        $second = $this->notification($player, 'Second');
        $otherNotification = $this->notification($other, 'Other');

        $this->actingAs($player)->patchJson(route('notifications.read', $first))
            ->assertOk()
            ->assertJsonPath('unread_count', 1);
        $this->assertNotNull($first->fresh()->read_at);
        $this->assertNull($second->fresh()->read_at);

        $this->actingAs($player)->patchJson(route('notifications.read-all'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
        $this->assertNotNull($second->fresh()->read_at);
        $this->assertNull($otherNotification->fresh()->read_at);
    }

    public function test_history_is_paginated(): void
    {
        $player = User::factory()->create();
        foreach (range(1, 23) as $number) {
            $notification = $this->notification($player, "Update {$number}");
            DB::table('notifications')->where('id', $notification->id)->update([
                'created_at' => now()->subMinutes(24 - $number),
                'updated_at' => now()->subMinutes(24 - $number),
            ]);
        }

        Paginator::currentPageResolver(fn (): int => 2);

        $page = app(NotificationCenter::class)->paginate($player);
        $this->assertSame(3, $page->count());
        $this->assertSame(['Update 3', 'Update 2', 'Update 1'], collect($page->items())->pluck('title')->all());

        $this->actingAs($player)->get(route('notifications.index', ['page' => 2]))->assertOk();
    }

    public function test_owner_and_authorized_staff_can_open_their_workspace_notification_history(): void
    {
        $organization = Organization::factory()->create();
        $owner = User::factory()->create();
        $staff = User::factory()->create();
        Membership::factory()->owner()->for($owner)->for($organization)->create();
        Membership::factory()->for($staff)->for($organization)->create();
        $this->notification($owner, 'A new booking needs attention.');
        $this->notification($staff, 'A booking was changed.');

        $this->actingAs($owner)->withSession(['tenant.organization_id' => $organization->id])
            ->get(route('owner.notifications.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Owner/Notifications/Index')
                ->has('notifications.data', 1)
                ->where('notifications.data.0.title', 'A new booking needs attention.')
                ->missing('notifications.data.1'));

        $this->actingAs($staff)->withSession(['tenant.organization_id' => $organization->id])
            ->get(route('owner.notifications.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Owner/Notifications/Index')
                ->has('notifications.data', 1)
                ->where('notifications.data.0.title', 'A booking was changed.'));
    }

    public function test_unauthenticated_notification_endpoints_require_sign_in(): void
    {
        $this->getJson(route('notifications.summary'))->assertUnauthorized();
        $this->get(route('notifications.index'))->assertRedirect(route('login'));
    }

    private function notification(User $user, string $title, string $url = '/player/bookings'): object
    {
        return $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\DatabaseDeliveryNotification',
            'data' => [
                'title' => $title,
                'message' => 'A private FinACourt update.',
                'url' => $url,
                'kind' => 'booking_confirmed',
                'category' => 'booking',
                'action_label' => 'Open booking',
            ],
        ]);
    }
}
