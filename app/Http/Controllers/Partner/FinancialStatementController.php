<?php

namespace App\Http\Controllers\Partner;

use App\Enums\CommissionEntryStatus;
use App\Http\Controllers\Controller;
use App\Models\SalesPartnerProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FinancialStatementController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var SalesPartnerProfile $partner */
        $partner = $request->attributes->get('salesPartnerProfile');
        [$from, $until] = $this->range($request);
        $entries = $partner->commissionEntries()
            ->whereBetween('created_at', [$from, $until])
            ->orderByDesc('id')
            ->get();
        $payouts = $partner->payouts()
            ->where(function ($query) use ($from, $until) {
                $query->whereBetween('created_at', [$from, $until])
                    ->orWhereBetween('paid_at', [$from, $until]);
            })
            ->with('evidence.uploader:id,name')
            ->latest('id')
            ->get();
        $format = fn ($items) => number_format($items->sum(fn ($entry) => (float) $entry->amount), 2, '.', '');
        $pendingEntries = $entries->where('status', CommissionEntryStatus::Pending);
        $availableEntries = $entries->where('status', CommissionEntryStatus::Available);
        $reservedEntries = $availableEntries->filter(fn ($entry) => $entry->partner_payout_id !== null);
        $unreservedAvailableEntries = $availableEntries->filter(fn ($entry) => $entry->partner_payout_id === null);

        return Inertia::render('Partner/Statements/Index', [
            'period' => [
                'from' => $from->setTimezone(config('sales_partners.timezone'))->toDateString(),
                'until' => $until->setTimezone(config('sales_partners.timezone'))->toDateString(),
            ],
            'summary' => [
                'pending' => $format($pendingEntries),
                'available' => $format($unreservedAvailableEntries),
                'reserved' => $format($reservedEntries),
                'paid_entries' => $format($entries->where('status', CommissionEntryStatus::Paid)),
                'reversed' => $format($entries->where('status', CommissionEntryStatus::Reversed)),
                'paid_payouts' => number_format($payouts->filter(fn ($payout) => $payout->status->value === 'paid')->sum(fn ($payout) => (float) $payout->amount), 2, '.', ''),
            ],
            'entries' => $entries->map(fn ($entry) => [
                'id' => $entry->getKey(), 'source' => $entry->source_type, 'reason' => $entry->reason,
                'amount' => $entry->amount, 'currency' => $entry->currency, 'status' => $entry->status->value,
                'created_at' => $entry->created_at->setTimezone(config('sales_partners.timezone'))->toDateString(),
            ]),
            'payouts' => $payouts->map(fn ($payout) => [
                'id' => $payout->getKey(), 'amount' => $payout->amount, 'currency' => $payout->currency,
                'status' => $payout->status->value, 'period' => $payout->period_started_at->toDateString().' – '.$payout->period_ended_at->toDateString(),
                'paid_at' => $payout->paid_at?->setTimezone(config('sales_partners.timezone'))->format('M j, Y g:i A'),
                'reference' => $payout->payment_reference,
                'evidence' => $payout->evidence->map(fn ($evidence) => [
                    'id' => $evidence->getKey(), 'name' => $evidence->original_name,
                    'uploaded_at' => $evidence->created_at->setTimezone(config('sales_partners.timezone'))->format('M j, Y g:i A'),
                    'download_url' => route('partner.payouts.evidence.download', [$payout, $evidence]),
                ]),
            ]),
        ]);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(Request $request): array
    {
        $timezone = config('sales_partners.timezone');
        $validated = $request->validate(['from' => ['nullable', 'date'], 'until' => ['nullable', 'date', 'after_or_equal:from']]);
        $until = isset($validated['until']) ? CarbonImmutable::parse($validated['until'], $timezone)->endOfDay() : CarbonImmutable::now($timezone)->endOfDay();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'], $timezone)->startOfDay() : $until->subDays(29)->startOfDay();

        return [$from->utc(), $until->utc()];
    }
}
