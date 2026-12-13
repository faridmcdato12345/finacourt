<?php

namespace App\Http\Controllers\Platform;

use App\Enums\SalesLeadStatus;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\SalesLead;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use App\Models\Venue;
use App\SalesPartners\LeadManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SalesLeadController extends Controller
{
    /**
     * Read-only P1A oversight. Administrative lifecycle and financial actions
     * remain on the existing sales administration page.
     */
    public function show(SalesLead $lead): Response
    {
        $lead->load([
            'partner.user:id,name,email',
            'activities.actor:id,name',
            'followUpTasks.events.actor:id,name',
        ]);

        return Inertia::render('Platform/Sales/LeadOperations', [
            'lead' => [
                'id' => $lead->getKey(),
                'business_name' => $lead->business_name,
                'city' => $lead->city,
                'status_label' => $lead->status->label(),
                'conflict_status' => $lead->conflict_status->value,
                'partner' => [
                    'name' => $lead->partner->user->name,
                    'email' => $lead->partner->user->email,
                ],
                'activities' => $lead->activities->sortByDesc('occurred_at')->values()->map(fn ($activity) => [
                    'id' => $activity->getKey(),
                    'type' => $activity->activity_type->label(),
                    'outcome' => $activity->outcome?->label(),
                    'objection' => $activity->objection_category?->label(),
                    'notes' => $activity->notes,
                    'next_action' => $activity->next_action,
                    'source' => $activity->source,
                    'actor' => $activity->actor?->name ?? 'System',
                    'occurred_at' => $activity->occurred_at->setTimezone(config('sales_partners.timezone'))->format('M j, Y g:i A'),
                ]),
                'follow_ups' => $lead->followUpTasks->sortByDesc('scheduled_at')->values()->map(fn ($task) => [
                    'id' => $task->getKey(),
                    'next_action' => $task->next_action,
                    'priority' => $task->priority->value,
                    'status' => $task->status->value,
                    'scheduled_at' => $task->scheduled_at->setTimezone(config('sales_partners.timezone'))->format('M j, Y g:i A'),
                    'events' => $task->events->sortByDesc('created_at')->values()->map(fn ($event) => [
                        'event' => $event->event,
                        'actor' => $event->actor?->name ?? 'System',
                        'notes' => $event->notes,
                        'created_at' => $event->created_at->setTimezone(config('sales_partners.timezone'))->format('M j, Y g:i A'),
                    ]),
                ]),
            ],
        ]);
    }

    public function transition(Request $request, SalesLead $lead, LeadManager $manager): RedirectResponse
    {
        $validated = $request->validate(['status' => ['required', Rule::enum(SalesLeadStatus::class)]]);
        $manager->transition($lead, SalesLeadStatus::from($validated['status']), $request->user());

        return back()->with('status', 'Lead lifecycle updated and audited.');
    }

    public function activate(Request $request, SalesLead $lead, LeadManager $manager): RedirectResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'venue_id' => ['required', 'integer', 'exists:venues,id'],
            'owner_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);
        $manager->activate(
            $lead,
            Organization::query()->findOrFail($validated['organization_id']),
            Venue::query()->findOrFail($validated['venue_id']),
            User::query()->findOrFail($validated['owner_user_id']),
            $request->user(),
        );

        return back()->with('status', 'Real owner, organization, and venue verified. The lead is activated.');
    }

    public function override(Request $request, SalesLead $lead, LeadManager $manager): RedirectResponse
    {
        $validated = $request->validate([
            'partner_id' => ['required', 'integer', 'exists:sales_partner_profiles,id'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $manager->overrideProtection(
            $lead,
            SalesPartnerProfile::query()->findOrFail($validated['partner_id']),
            $request->user(),
            $validated['reason'],
        );

        return back()->with('status', 'Lead protection override recorded in the audit history.');
    }
}
