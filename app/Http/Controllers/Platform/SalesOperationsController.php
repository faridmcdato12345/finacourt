<?php

namespace App\Http\Controllers\Platform;

use App\Enums\SalesFollowUpStatus;
use App\Enums\SalesLeadActivityType;
use App\Enums\SalesLeadContactOutcome;
use App\Enums\SalesLeadObjectionCategory;
use App\Enums\SalesLeadStatus;
use App\Enums\SalesPartnerStatus;
use App\Http\Controllers\Controller;
use App\Models\SalesFollowUpTask;
use App\Models\SalesLead;
use App\Models\SalesLeadActivity;
use App\Models\SalesPartnerProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SalesOperationsController extends Controller
{
    public function __invoke(Request $request): Response
    {
        [$from, $until, $filters] = $this->filters($request);
        $leads = SalesLead::query()->whereBetween('created_at', [$from, $until]);
        if ($filters['partner_id']) $leads->where('sales_partner_profile_id', $filters['partner_id']);
        if ($filters['city']) $leads->where('city', $filters['city']);
        if ($filters['status']) $leads->where('status', $filters['status']);

        $activityLeadIds = SalesLeadActivity::query();
        if ($filters['activity_type']) $activityLeadIds->where('activity_type', $filters['activity_type']);
        if ($filters['outcome']) $activityLeadIds->where('outcome', $filters['outcome']);
        if ($filters['objection']) $activityLeadIds->where('objection_category', $filters['objection']);
        if ($filters['activity_type'] || $filters['outcome'] || $filters['objection']) {
            $leads->whereIn('id', $activityLeadIds->select('sales_lead_id'));
        }

        $leadIds = (clone $leads)->pluck('id');
        $activities = SalesLeadActivity::query()->whereIn('sales_lead_id', $leadIds);
        if ($filters['activity_type']) $activities->where('activity_type', $filters['activity_type']);
        if ($filters['outcome']) $activities->where('outcome', $filters['outcome']);
        if ($filters['objection']) $activities->where('objection_category', $filters['objection']);
        $activityIds = (clone $activities)->pluck('id');

        $tasks = SalesFollowUpTask::query()->whereIn('sales_lead_id', $leadIds);
        $now = now('UTC');
        $pipeline = (clone $leads)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $partnerRows = SalesPartnerProfile::query()->with('user:id,name,email')->orderBy('id')->get();
        $byPartner = (clone $leads)->selectRaw('sales_partner_profile_id, COUNT(*) as leads, SUM(activated_at IS NOT NULL) as activations')
            ->groupBy('sales_partner_profile_id')->get()->keyBy('sales_partner_profile_id');
        $activityByPartner = SalesLeadActivity::query()->whereIn('sales_lead_id', $leadIds)
            ->selectRaw('sales_leads.sales_partner_profile_id as partner_id, COUNT(*) as total')
            ->join('sales_leads', 'sales_lead_activities.sales_lead_id', '=', 'sales_leads.id')
            ->groupBy('sales_leads.sales_partner_profile_id')->pluck('total', 'partner_id');

        return Inertia::render('Platform/Sales/Operations', [
            'filters' => [
                ...$filters,
                'from' => $from->setTimezone(config('sales_partners.timezone'))->toDateString(),
                'until' => $until->setTimezone(config('sales_partners.timezone'))->toDateString(),
            ],
            'options' => [
                'partners' => $partnerRows->map(fn ($partner) => ['value' => $partner->id, 'label' => $partner->user->name.' · '.$partner->referral_code]),
                'cities' => SalesLead::query()->whereNotNull('city')->distinct()->orderBy('city')->pluck('city')->values(),
                'stages' => collect(SalesLeadStatus::cases())->map(fn ($item) => ['value' => $item->value, 'label' => $item->label()]),
                'activity_types' => collect(SalesLeadActivityType::cases())->map(fn ($item) => ['value' => $item->value, 'label' => $item->label()]),
                'outcomes' => collect(SalesLeadContactOutcome::cases())->map(fn ($item) => ['value' => $item->value, 'label' => $item->label()]),
                'objections' => collect(SalesLeadObjectionCategory::cases())->map(fn ($item) => ['value' => $item->value, 'label' => $item->label()]),
            ],
            'metrics' => [
                'active_partners' => SalesPartnerProfile::query()->where('status', SalesPartnerStatus::Active->value)->count(),
                'suspended_partners' => SalesPartnerProfile::query()->where('status', SalesPartnerStatus::Suspended->value)->count(),
                'registered_leads' => $leadIds->count(),
                'activities_recorded' => $activityIds->count(),
                'pending_follow_ups' => (clone $tasks)->where('status', SalesFollowUpStatus::Pending->value)->count(),
                'overdue_follow_ups' => (clone $tasks)->where('status', SalesFollowUpStatus::Pending->value)->where('scheduled_at', '<', $now)->count(),
                'activated_venues' => (clone $leads)->whereNotNull('activated_at')->count(),
                'conversion_rate' => $leadIds->isEmpty() ? null : round(((clone $leads)->whereNotNull('activated_at')->count() / $leadIds->count()) * 100, 1),
            ],
            'pipeline' => collect(SalesLeadStatus::cases())->map(fn ($stage) => [
                'stage' => $stage->label(), 'value' => $stage->value, 'total' => (int) ($pipeline[$stage->value] ?? 0),
            ]),
            'partner_performance' => $partnerRows->map(function ($partner) use ($byPartner, $activityByPartner) {
                $row = $byPartner->get($partner->id);
                $leadCount = (int) ($row->leads ?? 0);
                $activated = (int) ($row->activations ?? 0);

                return [
                    'id' => $partner->id, 'name' => $partner->user->name, 'status' => $partner->status->value,
                    'leads' => $leadCount, 'activities' => (int) ($activityByPartner[$partner->id] ?? 0),
                    'activated' => $activated, 'conversion_rate' => $leadCount === 0 ? null : round(($activated / $leadCount) * 100, 1),
                ];
            }),
            'needs_attention' => [
                'no_activity' => (clone $leads)->whereDoesntHave('activities')->oldest()->limit(20)->get(['id', 'business_name', 'city'])->map(fn ($lead) => [
                    'id' => $lead->id, 'business_name' => $lead->business_name, 'city' => $lead->city,
                ]),
                'overdue_follow_ups' => (clone $tasks)->where('status', SalesFollowUpStatus::Pending->value)->where('scheduled_at', '<', $now)
                    ->with('lead:id,business_name,city')->orderBy('scheduled_at')->limit(20)->get()->map(fn ($task) => [
                        'lead_id' => $task->sales_lead_id, 'lead' => $task->lead?->business_name, 'city' => $task->lead?->city,
                        'next_action' => $task->next_action, 'scheduled_at' => $task->scheduled_at->setTimezone(config('sales_partners.timezone'))->format('M j, Y g:i A'),
                    ]),
            ],
            'breakdowns' => [
                'outcomes' => (clone $activities)->whereNotNull('outcome')->selectRaw('outcome, COUNT(*) as total')->groupBy('outcome')->orderByDesc('total')->limit(10)->get()->map(fn ($row) => [
                    'label' => ($row->outcome instanceof SalesLeadContactOutcome ? $row->outcome : SalesLeadContactOutcome::from($row->outcome))->label(), 'total' => (int) $row->total,
                ]),
                'objections' => (clone $activities)->whereNotNull('objection_category')->selectRaw('objection_category, COUNT(*) as total')->groupBy('objection_category')->orderByDesc('total')->limit(10)->get()->map(fn ($row) => [
                    'label' => ($row->objection_category instanceof SalesLeadObjectionCategory ? $row->objection_category : SalesLeadObjectionCategory::from($row->objection_category))->label(), 'total' => (int) $row->total,
                ]),
            ],
        ]);
    }

    /** @return array{0: CarbonImmutable,1: CarbonImmutable,2:array{partner_id:?int,city:?string,status:?string,activity_type:?string,outcome:?string,objection:?string}} */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'], 'until' => ['nullable', 'date', 'after_or_equal:from'],
            'partner_id' => ['nullable', 'integer', 'exists:sales_partner_profiles,id'], 'city' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::enum(SalesLeadStatus::class)],
            'activity_type' => ['nullable', Rule::enum(SalesLeadActivityType::class)],
            'outcome' => ['nullable', Rule::enum(SalesLeadContactOutcome::class)],
            'objection' => ['nullable', Rule::enum(SalesLeadObjectionCategory::class)],
        ]);
        $timezone = config('sales_partners.timezone');
        $until = isset($validated['until']) ? CarbonImmutable::parse($validated['until'], $timezone)->endOfDay() : CarbonImmutable::now($timezone)->endOfDay();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'], $timezone)->startOfDay() : $until->subDays(29)->startOfDay();
        return [$from->utc(), $until->utc(), [
            'partner_id' => isset($validated['partner_id']) ? (int) $validated['partner_id'] : null,
            'city' => $validated['city'] ?? null, 'status' => $validated['status'] ?? null,
            'activity_type' => $validated['activity_type'] ?? null, 'outcome' => $validated['outcome'] ?? null,
            'objection' => $validated['objection'] ?? null,
        ]];
    }
}
