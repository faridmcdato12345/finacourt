<?php

namespace Tests\Feature;

use App\Enums\LeadConflictStatus;
use App\Enums\SalesFollowUpStatus;
use App\Enums\SalesLeadStatus;
use App\Enums\SalesPartnerStatus;
use App\Models\SalesFollowUpTask;
use App\Models\SalesLead;
use App\Models\SalesLeadActivity;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

class SalesPartnerOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_partner_records_an_append_only_activity_using_the_authenticated_actor(): void
    {
        [$partnerUser, $partner] = $this->partner();
        $lead = $this->lead($partner);
        $otherUser = User::factory()->create();

        $this->actingAs($partnerUser)->post(route('partner.leads.activities.store', $lead), [
            'activity_type' => 'phone_call',
            'channel' => 'phone',
            'outcome' => 'interested',
            'notes' => 'Owner requested a product demonstration next week.',
            'occurred_at' => '2026-12-12T10:15',
            'next_action' => 'Send available demo times.',
            'actor_user_id' => $otherUser->id,
        ])->assertRedirect();

        $activity = SalesLeadActivity::query()->sole();
        $this->assertSame($partnerUser->id, $activity->actor_user_id);
        $this->assertSame('partner_reported', $activity->source);
        $this->assertSame(SalesLeadStatus::New, $lead->fresh()->status);
        $this->assertDatabaseHas('sales_lead_activities', ['sales_lead_id' => $lead->id, 'outcome' => 'interested']);

        $this->expectException(LogicException::class);
        $activity->update(['notes' => 'silently changed']);
    }

    public function test_owner_objection_requires_a_structured_category_without_changing_lifecycle(): void
    {
        [$user, $partner] = $this->partner();
        $lead = $this->lead($partner);

        $payload = ['activity_type' => 'owner_objection', 'occurred_at' => '2026-12-12T10:15'];
        $this->actingAs($user)->post(route('partner.leads.activities.store', $lead), $payload)
            ->assertSessionHasErrors('objection_category');

        $this->actingAs($user)->post(route('partner.leads.activities.store', $lead), [
            ...$payload,
            'objection_category' => 'service_fee',
            'notes' => 'The owner needs a clearer explanation of fees.',
        ])->assertRedirect();

        $this->assertDatabaseHas('sales_lead_activities', ['sales_lead_id' => $lead->id, 'objection_category' => 'service_fee']);
        $this->assertSame(SalesLeadStatus::New, $lead->fresh()->status);
    }

    public function test_partner_cannot_access_or_operate_on_another_partners_lead(): void
    {
        [$owner, $ownerPartner] = $this->partner();
        [$other, ] = $this->partner();
        $lead = $this->lead($ownerPartner);

        $this->actingAs($other)->get(route('partner.leads.show', $lead))->assertNotFound();
        $this->actingAs($other)->post(route('partner.leads.activities.store', $lead), [
            'activity_type' => 'general_note', 'occurred_at' => '2026-12-12T10:15',
        ])->assertNotFound();
        $this->actingAs($other)->post(route('partner.leads.follow-ups.store', $lead), [
            'scheduled_at' => '2026-12-13T10:15', 'next_action' => 'Attempt contact', 'priority' => 'normal',
        ])->assertNotFound();

        $this->assertDatabaseCount('sales_lead_activities', 0);
        $this->assertDatabaseCount('sales_follow_up_tasks', 0);
    }

    public function test_follow_up_lifecycle_preserves_schedule_reschedule_completion_and_timeline_history(): void
    {
        [$user, $partner] = $this->partner();
        $lead = $this->lead($partner);

        $this->actingAs($user)->post(route('partner.leads.follow-ups.store', $lead), [
            'scheduled_at' => '2026-12-14T09:00',
            'next_action' => 'Call owner after their morning court hours.',
            'priority' => 'high',
            'notes' => 'They requested a weekday call.',
        ])->assertRedirect();

        $task = SalesFollowUpTask::query()->sole();
        $this->assertSame(SalesFollowUpStatus::Pending, $task->status);
        $this->assertSame(1, $task->events()->where('event', 'scheduled')->count());

        $this->actingAs($user)->post(route('partner.leads.follow-ups.store', $lead), [
            'scheduled_at' => '2026-12-14T09:00',
            'next_action' => 'Call owner after their morning court hours.',
            'priority' => 'high',
        ])->assertSessionHasErrors('follow_up');
        $this->assertDatabaseCount('sales_follow_up_tasks', 1);

        $this->actingAs($user)->post(route('partner.follow-ups.reschedule', $task), [
            'scheduled_at' => '2026-12-15T11:30', 'notes' => 'Owner asked for Monday.',
        ])->assertRedirect();

        $this->actingAs($user)->post(route('partner.follow-ups.complete', $task), [
            'notes' => 'Product demo completed; owner is interested.',
        ])->assertRedirect();

        $task->refresh();
        $this->assertSame(SalesFollowUpStatus::Completed, $task->status);
        $this->assertNotNull($task->completed_at);
        $this->assertSame(1, $task->events()->where('event', 'rescheduled')->count());
        $this->assertSame(1, $task->events()->where('event', 'completed')->count());
        $this->assertSame(3, $lead->activities()->where('activity_type', 'follow_up')->count());

        $this->actingAs($user)->post(route('partner.follow-ups.complete', $task), ['notes' => 'Repeated submit'])
            ->assertSessionHasErrors('follow_up');
        $this->assertSame(1, $task->events()->where('event', 'completed')->count());
    }

    public function test_follow_up_can_be_cancelled_once_without_erasing_its_audit_history(): void
    {
        [$user, $partner] = $this->partner();
        $lead = $this->lead($partner);

        $this->actingAs($user)->post(route('partner.leads.follow-ups.store', $lead), [
            'scheduled_at' => '2026-12-14T09:00',
            'next_action' => 'Call after the venue opens.',
            'priority' => 'normal',
        ])->assertRedirect();

        $task = SalesFollowUpTask::query()->sole();
        $this->actingAs($user)->post(route('partner.follow-ups.cancel', $task), [
            'reason' => 'The owner asked not to be contacted this week.',
        ])->assertRedirect();

        $task->refresh();
        $this->assertSame(SalesFollowUpStatus::Cancelled, $task->status);
        $this->assertNotNull($task->cancelled_at);
        $this->assertSame(1, $task->events()->where('event', 'scheduled')->count());
        $this->assertSame(1, $task->events()->where('event', 'cancelled')->count());
        $this->assertSame(2, $lead->activities()->where('activity_type', 'follow_up')->count());

        $this->actingAs($user)->post(route('partner.follow-ups.cancel', $task), ['reason' => 'Repeated submit'])
            ->assertSessionHasErrors('follow_up');
        $this->assertSame(1, $task->events()->where('event', 'cancelled')->count());
    }

    public function test_overdue_state_is_derived_at_read_time_and_dashboard_uses_manila_day_boundaries(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 02:00:00', 'UTC'));
        [$user, $partner] = $this->partner();
        $lead = $this->lead($partner);

        SalesFollowUpTask::query()->create([
            'sales_lead_id' => $lead->id, 'sales_partner_profile_id' => $partner->id, 'created_by_user_id' => $user->id,
            'scheduled_at' => CarbonImmutable::parse('2026-12-11 17:59:00', 'UTC'), 'next_action' => 'Late yesterday', 'priority' => 'normal', 'status' => 'pending',
        ]);
        SalesFollowUpTask::query()->create([
            'sales_lead_id' => $lead->id, 'sales_partner_profile_id' => $partner->id, 'created_by_user_id' => $user->id,
            'scheduled_at' => CarbonImmutable::parse('2026-12-12 05:00:00', 'UTC'), 'next_action' => 'Today in Manila', 'priority' => 'normal', 'status' => 'pending',
        ]);

        $this->actingAs($user)->get(route('partner.dashboard', ['from' => '2026-12-12', 'until' => '2026-12-12']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Partner/Dashboard')
                ->where('metrics.follow_ups_due_today', 2)
                ->where('metrics.overdue_follow_ups', 1)
                ->where('metrics.lead_to_activation_rate', 0));
    }

    public function test_disputed_terminal_reassigned_and_suspended_leads_cannot_be_operated(): void
    {
        [$user, $partner] = $this->partner();
        [, $otherPartner] = $this->partner();
        $disputed = $this->lead($partner, ['conflict_status' => LeadConflictStatus::Disputed]);
        $terminal = $this->lead($partner, ['status' => SalesLeadStatus::Lost]);
        $reassigned = $this->lead($partner);
        $reassigned->update(['sales_partner_profile_id' => $otherPartner->id]);

        foreach ([$disputed, $terminal, $reassigned] as $lead) {
            $this->actingAs($user)->post(route('partner.leads.activities.store', $lead), [
                'activity_type' => 'general_note', 'occurred_at' => '2026-12-12T10:15',
            ])->assertStatus($lead->is($reassigned) ? 404 : 302);
        }

        $partner->update(['status' => SalesPartnerStatus::Suspended, 'suspended_at' => now('UTC'), 'suspension_reason' => 'Test suspension']);
        $availableLead = $this->lead($partner);
        $this->actingAs($user)->post(route('partner.leads.follow-ups.store', $availableLead), [
            'scheduled_at' => '2026-12-13T10:15', 'next_action' => 'Attempt contact', 'priority' => 'normal',
        ])->assertSessionHasErrors('partner');
    }

    public function test_platform_admin_can_review_operations_but_other_roles_cannot(): void
    {
        [$partnerUser, $partner] = $this->partner();
        $lead = $this->lead($partner);
        SalesLeadActivity::query()->create([
            'sales_lead_id' => $lead->id, 'actor_user_id' => $partnerUser->id, 'activity_type' => 'personal_visit',
            'occurred_at' => now('UTC'), 'source' => 'partner_reported', 'notes' => 'Visited the venue.',
        ]);
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->get(route('platform.sales.leads.show', $lead))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Platform/Sales/LeadOperations')->has('lead.activities', 1));
        $this->actingAs($partnerUser)->get(route('platform.sales.leads.show', $lead))->assertForbidden();
    }

    /** @return array{User, SalesPartnerProfile} */
    private function partner(SalesPartnerStatus $status = SalesPartnerStatus::Active): array
    {
        $user = User::factory()->create();
        $partner = SalesPartnerProfile::factory()->for($user)->create([
            'status' => $status,
            'suspended_at' => $status === SalesPartnerStatus::Suspended ? now('UTC') : null,
        ]);

        return [$user, $partner];
    }

    /** @param array<string, mixed> $attributes */
    private function lead(SalesPartnerProfile $partner, array $attributes = []): SalesLead
    {
        return SalesLead::factory()->for($partner, 'partner')->create($attributes);
    }
}
