<?php

namespace App\SalesPartners;

use App\Enums\LeadConflictStatus;
use App\Enums\SalesFollowUpStatus;
use App\Enums\SalesLeadActivityType;
use App\Enums\SalesLeadStatus;
use App\Models\SalesFollowUpTask;
use App\Models\SalesLead;
use App\Models\SalesLeadActivity;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P1A operational records deliberately sit beside the protected P0 lifecycle.
 * They provide an audit trail, never an alternate path for stage changes.
 */
class LeadOperations
{
    /** @param array<string, mixed> $data */
    public function recordActivity(SalesLead $lead, SalesPartnerProfile $partner, User $actor, array $data): SalesLeadActivity
    {
        $this->assertWritableLead($lead, $partner, $actor);

        return SalesLeadActivity::query()->create([
            'sales_lead_id' => $lead->getKey(),
            'actor_user_id' => $actor->getKey(),
            'activity_type' => $data['activity_type'],
            'channel' => $data['channel'] ?? null,
            'outcome' => $data['outcome'] ?? null,
            'objection_category' => $data['objection_category'] ?? null,
            'notes' => $data['notes'] ?? null,
            'occurred_at' => $this->utc($data['occurred_at'] ?? CarbonImmutable::now(config('sales_partners.timezone'))),
            'source' => 'partner_reported',
            'next_action' => $data['next_action'] ?? null,
            'metadata' => ['recorded_by' => 'partner'],
        ]);
    }

    /** @param array<string, mixed> $data */
    public function scheduleFollowUp(SalesLead $lead, SalesPartnerProfile $partner, User $actor, array $data): SalesFollowUpTask
    {
        $this->assertWritableLead($lead, $partner, $actor);

        return DB::transaction(function () use ($lead, $partner, $actor, $data): SalesFollowUpTask {
            $lead = SalesLead::query()->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();
            $this->assertWritableLead($lead, $partner, $actor);
            $scheduledAt = $this->utc($data['scheduled_at']);

            $duplicateExists = SalesFollowUpTask::query()
                ->where('sales_lead_id', $lead->getKey())
                ->where('sales_partner_profile_id', $partner->getKey())
                ->where('status', SalesFollowUpStatus::Pending)
                ->where('scheduled_at', $scheduledAt)
                ->where('next_action', $data['next_action'])
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'follow_up' => 'An identical pending follow-up is already scheduled for this lead.',
                ]);
            }

            $task = SalesFollowUpTask::query()->create([
                'sales_lead_id' => $lead->getKey(),
                'sales_partner_profile_id' => $partner->getKey(),
                'created_by_user_id' => $actor->getKey(),
                'scheduled_at' => $scheduledAt,
                'next_action' => $data['next_action'],
                'priority' => $data['priority'] ?? 'normal',
                'status' => SalesFollowUpStatus::Pending,
            ]);
            $this->event($task, $actor, 'scheduled', null, $scheduledAt, $data['notes'] ?? null);
            $this->systemActivity($lead, $task, $actor, SalesLeadActivityType::FollowUp, 'Follow-up scheduled: '.$task->next_action, $scheduledAt);

            return $task->refresh();
        }, 5);
    }

    public function complete(SalesFollowUpTask $task, SalesPartnerProfile $partner, User $actor, ?string $notes): SalesFollowUpTask
    {
        return DB::transaction(function () use ($task, $partner, $actor, $notes): SalesFollowUpTask {
            $task = $this->lockedWritableTask($task, $partner, $actor);
            $completedAt = CarbonImmutable::now('UTC');
            $task->update(['status' => SalesFollowUpStatus::Completed, 'completed_at' => $completedAt, 'completion_notes' => $notes]);
            $this->event($task, $actor, 'completed', $task->scheduled_at, null, $notes);
            $this->systemActivity($task->lead, $task, $actor, SalesLeadActivityType::FollowUp, 'Follow-up completed: '.$task->next_action, $completedAt);

            return $task->refresh();
        }, 5);
    }

    public function reschedule(SalesFollowUpTask $task, SalesPartnerProfile $partner, User $actor, string $scheduledAt, ?string $notes): SalesFollowUpTask
    {
        return DB::transaction(function () use ($task, $partner, $actor, $scheduledAt, $notes): SalesFollowUpTask {
            $task = $this->lockedWritableTask($task, $partner, $actor);
            $from = $task->scheduled_at;
            $to = $this->utc($scheduledAt);
            $task->update(['scheduled_at' => $to]);
            $this->event($task, $actor, 'rescheduled', $from, $to, $notes);
            $this->systemActivity($task->lead, $task, $actor, SalesLeadActivityType::FollowUp, 'Follow-up rescheduled: '.$task->next_action, $to);

            return $task->refresh();
        }, 5);
    }

    public function cancel(SalesFollowUpTask $task, SalesPartnerProfile $partner, User $actor, string $reason): SalesFollowUpTask
    {
        return DB::transaction(function () use ($task, $partner, $actor, $reason): SalesFollowUpTask {
            $task = $this->lockedWritableTask($task, $partner, $actor);
            $cancelledAt = CarbonImmutable::now('UTC');
            $task->update(['status' => SalesFollowUpStatus::Cancelled, 'cancelled_at' => $cancelledAt, 'cancellation_reason' => $reason]);
            $this->event($task, $actor, 'cancelled', $task->scheduled_at, null, $reason);
            $this->systemActivity($task->lead, $task, $actor, SalesLeadActivityType::FollowUp, 'Follow-up cancelled: '.$task->next_action, $cancelledAt);

            return $task->refresh();
        }, 5);
    }

    private function lockedWritableTask(SalesFollowUpTask $task, SalesPartnerProfile $partner, User $actor): SalesFollowUpTask
    {
        $task = SalesFollowUpTask::query()->with('lead.partner')->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
        abort_unless($task->sales_partner_profile_id === $partner->getKey(), 404);
        $this->assertWritableLead($task->lead, $partner, $actor);
        if ($task->status !== SalesFollowUpStatus::Pending) {
            throw ValidationException::withMessages(['follow_up' => 'This follow-up has already been '.$task->status->label().'.']);
        }

        return $task;
    }

    private function assertWritableLead(SalesLead $lead, SalesPartnerProfile $partner, User $actor): void
    {
        $currentPartner = SalesPartnerProfile::query()->findOrFail($partner->getKey());

        abort_unless($lead->sales_partner_profile_id === $currentPartner->getKey() && $currentPartner->user_id === $actor->getKey(), 404);
        if (! $currentPartner->isActive()) {
            throw ValidationException::withMessages(['partner' => 'Suspended partners cannot record sales operations.']);
        }
        if ($lead->conflict_status === LeadConflictStatus::Disputed) {
            throw ValidationException::withMessages(['lead' => 'A disputed lead cannot receive sales activities or follow-ups.']);
        }
        if (in_array($lead->status, [SalesLeadStatus::Won, SalesLeadStatus::Lost, SalesLeadStatus::Expired], true)) {
            throw ValidationException::withMessages(['lead' => 'Terminal leads cannot receive new sales operations.']);
        }
    }

    private function systemActivity(SalesLead $lead, SalesFollowUpTask $task, User $actor, SalesLeadActivityType $type, string $notes, CarbonImmutable $occurredAt): void
    {
        SalesLeadActivity::query()->create([
            'sales_lead_id' => $lead->getKey(),
            'actor_user_id' => $actor->getKey(),
            'activity_type' => $type,
            'notes' => $notes,
            'occurred_at' => $occurredAt,
            'source' => 'system_recorded',
            'next_action' => $task->next_action,
            'follow_up_task_id' => $task->getKey(),
            'metadata' => ['task_event' => true],
        ]);
    }

    private function event(SalesFollowUpTask $task, User $actor, string $event, ?CarbonImmutable $from, ?CarbonImmutable $to, ?string $notes): void
    {
        $task->events()->create(['actor_user_id' => $actor->getKey(), 'event' => $event, 'from_scheduled_at' => $from, 'to_scheduled_at' => $to, 'notes' => $notes]);
    }

    private function utc(CarbonImmutable|string $value): CarbonImmutable
    {
        return $value instanceof CarbonImmutable
            ? $value->utc()
            : CarbonImmutable::parse($value, config('sales_partners.timezone'))->utc();
    }
}
