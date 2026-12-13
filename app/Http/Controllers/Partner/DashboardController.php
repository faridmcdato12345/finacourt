<?php

namespace App\Http\Controllers\Partner;

use App\Enums\CommissionEntryStatus;
use App\Enums\SalesFollowUpStatus;
use App\Enums\SalesLeadActivityType;
use App\Enums\SalesLeadStatus;
use App\Http\Controllers\Controller;
use App\Models\SalesPartnerProfile;
use App\Models\SalesLeadActivity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var SalesPartnerProfile $partner */
        $partner = $request->attributes->get('salesPartnerProfile');
        $totals = $partner->commissionEntries()
            ->selectRaw('status, COALESCE(SUM(amount), 0) as total')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->getRawOriginal('status') => $row->total]);
        [$from, $until] = $this->range($request);
        $todayStart = now(config('sales_partners.timezone'))->startOfDay()->utc();
        $todayEnd = now(config('sales_partners.timezone'))->endOfDay()->utc();
        $now = now('UTC');
        $cohortLeads = $partner->leads()->whereBetween('created_at', [$from, $until]);
        $cohortCount = (clone $cohortLeads)->count();
        $cohortActivated = (clone $cohortLeads)->whereNotNull('activated_at')->count();
        $pendingTasks = $partner->followUpTasks()->where('status', SalesFollowUpStatus::Pending->value);
        $activitiesInRange = SalesLeadActivity::query()
            ->whereHas('lead', fn ($query) => $query->where('sales_partner_profile_id', $partner->getKey()))
            ->whereBetween('occurred_at', [$from, $until]);

        return Inertia::render('Partner/Dashboard', [
            'partner' => [
                'public_id' => $partner->public_id,
                'status' => $partner->status->value,
                'status_label' => $partner->status->label(),
                'referral_code' => $partner->referral_code,
                'referral_url' => route('partner.referral', $partner->referral_code),
                'qr_url' => route('partner.referral.qr', $partner->referral_code),
                'suspension_reason' => $partner->suspension_reason,
            ],
            'metrics' => [
                'leads' => $partner->leads()->count(),
                'awaiting_contact' => $partner->leads()->where('status', SalesLeadStatus::New)->count(),
                'recorded_activities' => (clone $activitiesInRange)->count(),
                'interested' => $partner->leads()->where('status', SalesLeadStatus::Interested)->count(),
                'demonstrations' => (clone $activitiesInRange)->where('activity_type', SalesLeadActivityType::ProductDemonstration->value)->count(),
                'follow_ups_due_today' => (clone $pendingTasks)->whereBetween('scheduled_at', [$todayStart, $todayEnd])->count(),
                'overdue_follow_ups' => (clone $pendingTasks)->where('scheduled_at', '<', $now)->count(),
                'onboarding' => $partner->leads()->where('status', SalesLeadStatus::Onboarding)->count(),
                'verified_attributed_activations' => $partner->attributions()->whereNotNull('activated_at')->whereBetween('activated_at', [$from, $until])->count(),
                'cohort_leads' => $cohortCount,
                'lead_to_activation_rate' => $cohortCount === 0 ? null : round(($cohortActivated / $cohortCount) * 100, 1),
                'activated_venues' => $partner->attributions()->whereNotNull('activated_at')->count(),
                'pending' => $totals[CommissionEntryStatus::Pending->value] ?? '0.00',
                'available' => $totals[CommissionEntryStatus::Available->value] ?? '0.00',
                'paid' => $partner->payouts()->where('status', 'paid')->sum('amount'),
            ],
            'leads' => $partner->leads()->latest()->limit(8)->get()->map(fn ($lead) => [
                'id' => $lead->getKey(),
                'business_name' => $lead->business_name,
                'city' => $lead->city,
                'status' => $lead->status->label(),
                'conflict' => $lead->conflict_status->value,
                'protection_expires_at' => $lead->protection_expires_at?->toDateString(),
            ]),
            'payouts' => $partner->payouts()->latest()->limit(8)->get()->map(fn ($payout) => [
                'id' => $payout->getKey(),
                'period' => $payout->period_started_at->toDateString().' – '.$payout->period_ended_at->toDateString(),
                'amount' => $payout->amount,
                'currency' => $payout->currency,
                'status' => $payout->status->value,
                'paid_at' => $payout->paid_at?->toDateString(),
                'reference' => $payout->payment_reference,
            ]),
            'operations' => [
                'from' => $from->setTimezone(config('sales_partners.timezone'))->toDateString(),
                'until' => $until->setTimezone(config('sales_partners.timezone'))->toDateString(),
                'today' => $this->tasks((clone $pendingTasks)->with('lead:id,business_name')->whereBetween('scheduled_at', [$todayStart, $todayEnd])->orderBy('scheduled_at')->get()),
                'overdue' => $this->tasks((clone $pendingTasks)->with('lead:id,business_name')->where('scheduled_at', '<', $now)->orderBy('scheduled_at')->get()),
                'upcoming' => $this->tasks((clone $pendingTasks)->with('lead:id,business_name')->where('scheduled_at', '>', $todayEnd)->orderBy('scheduled_at')->limit(8)->get()),
                'recent_activities' => (clone $activitiesInRange)->with('lead:id,business_name')->latest('occurred_at')->limit(8)->get()->map(fn ($activity) => [
                    'lead_id' => $activity->sales_lead_id, 'lead' => $activity->lead->business_name, 'type' => $activity->activity_type->label(),
                    'occurred_at' => $activity->occurred_at->setTimezone(config('sales_partners.timezone'))->format('M j, g:i A'),
                ]),
                'needs_attention' => $partner->leads()->where('status', SalesLeadStatus::New)->whereDoesntHave('activities')->oldest()->limit(8)->get()->map(fn ($lead) => [
                    'id' => $lead->getKey(), 'business_name' => $lead->business_name, 'city' => $lead->city,
                ]),
            ],
        ]);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(Request $request): array
    {
        $timezone = config('sales_partners.timezone');
        $validated = $request->validate(['from' => ['nullable', 'date'], 'until' => ['nullable', 'date', 'after_or_equal:from']]);
        $until = isset($validated['until'])
            ? CarbonImmutable::parse($validated['until'], $timezone)->endOfDay()
            : CarbonImmutable::now($timezone)->endOfDay();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'], $timezone)->startOfDay() : $until->subDays(29)->startOfDay();

        return [$from->utc(), $until->utc()];
    }

    /** @param \Illuminate\Support\Collection<int, \App\Models\SalesFollowUpTask> $tasks */
    private function tasks($tasks): \Illuminate\Support\Collection
    {
        return $tasks->map(fn ($task) => [
            'id' => $task->getKey(), 'lead_id' => $task->sales_lead_id, 'lead' => $task->lead?->business_name,
            'next_action' => $task->next_action, 'priority' => $task->priority->value,
            'scheduled_at' => $task->scheduled_at->setTimezone(config('sales_partners.timezone'))->format('M j, g:i A'),
        ])->values();
    }
}
