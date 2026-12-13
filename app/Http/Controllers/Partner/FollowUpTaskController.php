<?php

namespace App\Http\Controllers\Partner;

use App\Enums\SalesFollowUpPriority;
use App\Enums\SalesFollowUpStatus;
use App\Http\Controllers\Controller;
use App\Models\SalesFollowUpTask;
use App\Models\SalesLead;
use App\Models\SalesPartnerProfile;
use App\SalesPartners\LeadOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FollowUpTaskController extends Controller
{
    public function index(Request $request): Response
    {
        $partner = $this->partner($request);
        $tasks = $partner->followUpTasks()->with('lead:id,business_name,city')->orderBy('scheduled_at')->get();

        return Inertia::render('Partner/Tasks/Index', [
            'tasks' => $tasks->map(fn (SalesFollowUpTask $task) => $this->payload($task))->values(),
        ]);
    }

    public function store(Request $request, SalesLead $lead, LeadOperations $operations): RedirectResponse
    {
        $partner = $this->partner($request);
        abort_unless($lead->sales_partner_profile_id === $partner->getKey(), 404);
        $validated = $request->validate([
            'scheduled_at' => ['required', 'date'],
            'next_action' => ['required', 'string', 'max:500'],
            'priority' => ['required', Rule::enum(SalesFollowUpPriority::class)],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);
        $operations->scheduleFollowUp($lead, $partner, $request->user(), $validated);

        return back()->with('status', 'Follow-up scheduled and added to the timeline.');
    }

    public function complete(Request $request, SalesFollowUpTask $task, LeadOperations $operations): RedirectResponse
    {
        $validated = $request->validate(['notes' => ['nullable', 'string', 'max:3000']]);
        $operations->complete($task, $this->partner($request), $request->user(), $validated['notes'] ?? null);

        return back()->with('status', 'Follow-up completed.');
    }

    public function reschedule(Request $request, SalesFollowUpTask $task, LeadOperations $operations): RedirectResponse
    {
        $validated = $request->validate(['scheduled_at' => ['required', 'date'], 'notes' => ['nullable', 'string', 'max:3000']]);
        $operations->reschedule($task, $this->partner($request), $request->user(), $validated['scheduled_at'], $validated['notes'] ?? null);

        return back()->with('status', 'Follow-up rescheduled; its history remains visible.');
    }

    public function cancel(Request $request, SalesFollowUpTask $task, LeadOperations $operations): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $operations->cancel($task, $this->partner($request), $request->user(), $validated['reason']);

        return back()->with('status', 'Follow-up cancelled.');
    }

    /** @return array<string, mixed> */
    private function payload(SalesFollowUpTask $task): array
    {
        return [
            'id' => $task->getKey(),
            'lead' => ['id' => $task->lead->getKey(), 'business_name' => $task->lead->business_name, 'city' => $task->lead->city],
            'scheduled_at' => $task->scheduled_at->setTimezone(config('sales_partners.timezone'))->format('Y-m-d H:i'),
            'next_action' => $task->next_action,
            'priority' => $task->priority->value,
            'status' => $task->status->value,
            'is_overdue' => $task->isOverdue(),
            'completed_at' => $task->completed_at?->toIso8601String(),
            'cancelled_at' => $task->cancelled_at?->toIso8601String(),
        ];
    }

    private function partner(Request $request): SalesPartnerProfile
    {
        return $request->attributes->get('salesPartnerProfile');
    }
}
