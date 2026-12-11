<?php

namespace App\SalesPartners;

use App\Enums\CommissionEntryStatus;
use App\Enums\CommissionRuleTrigger;
use App\Enums\SalesLeadStatus;
use App\Models\CommissionEntry;
use App\Models\PartnerPayout;
use App\Models\SalesLead;
use App\Models\SalesPartnerActivationOutcome;
use App\Models\SalesPartnerActivationResolution;
use App\Models\SalesPartnerAttribution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommissionLedger
{
    public function __construct(
        private readonly PartnerAudit $audit,
        private readonly CommissionRuleManager $rules,
    ) {}

    /** @return list<CommissionEntry> */
    public function awardActivation(SalesLead $lead, User $actor): array
    {
        return DB::transaction(function () use ($lead, $actor): array {
            $lead = SalesLead::query()->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($lead->status, [SalesLeadStatus::Activated, SalesLeadStatus::Won], true)) {
                throw ValidationException::withMessages(['commission' => 'A verified activation is required before commission can be considered.']);
            }

            $attribution = SalesPartnerAttribution::query()->where('sales_lead_id', $lead->getKey())->lockForUpdate()->first();
            if ($attribution === null || $attribution->venue_id === null || $attribution->activated_at === null) {
                throw ValidationException::withMessages(['commission' => 'A verified venue attribution is required before commission can be awarded.']);
            }

            $outcome = SalesPartnerActivationOutcome::query()->where('sales_lead_id', $lead->getKey())->lockForUpdate()->first();
            if ($outcome !== null) {
                return $outcome->commission_entry_id === null ? [] : [CommissionEntry::query()->findOrFail($outcome->commission_entry_id)];
            }

            // A legacy entry is already a historical decision and must never be replaced.
            $legacyEntries = CommissionEntry::query()->where('sales_lead_id', $lead->getKey())->where('source_type', 'venue_activation')->lockForUpdate()->get();
            if ($legacyEntries->count() === 1) {
                $legacyEntry = $legacyEntries->sole();
                $this->recordOutcome($lead, $attribution, 'issued', $legacyEntry, ['legacy_entry' => true]);

                return [$legacyEntry];
            }
            if ($legacyEntries->isNotEmpty()) {
                $this->recordOutcome($lead, $attribution, 'requires_review', null, [
                    'reason' => 'multiple_legacy_activation_commissions',
                    'commission_entry_ids' => $legacyEntries->modelKeys(),
                ]);

                return [];
            }

            $partner = $lead->partner()->lockForUpdate()->firstOrFail();
            if (! $partner->isActive()) {
                $this->recordOutcome($lead, $attribution, 'requires_review', null, ['reason' => 'partner_not_active_at_verification']);
                $this->audit->record('commission.activation_requires_review', $actor, $partner, $lead);

                return [];
            }

            $rules = $this->rules->effectiveRulesAtLocked(
                CommissionRuleTrigger::VenueActivation,
                config('sales_partners.currency'),
                $attribution->activated_at,
            );
            if ($rules->count() !== 1) {
                $status = $rules->isEmpty() ? 'no_rule' : 'rule_conflict';
                $this->recordOutcome($lead, $attribution, $status, null, ['rule_ids' => $rules->modelKeys()]);
                $this->audit->record("commission.activation_{$status}", $actor, $partner, $lead, metadata: ['rule_ids' => $rules->modelKeys()]);

                return [];
            }

            $rule = $rules->sole();
            $entry = CommissionEntry::query()->create([
                'sales_partner_profile_id' => $partner->getKey(),
                'commission_rule_id' => $rule->getKey(),
                'sales_lead_id' => $lead->getKey(),
                'sales_partner_attribution_id' => $attribution->getKey(),
                'source_type' => 'venue_activation',
                'source_reference' => (string) $attribution->venue_id,
                'idempotency_key' => "activation:attribution:{$attribution->getKey()}",
                'amount' => $rule->fixed_amount,
                'currency' => $rule->currency,
                'status' => CommissionEntryStatus::Pending,
                'reason' => "Verified activation: {$lead->business_name}",
                'rule_snapshot' => [
                    'rule_id' => $rule->getKey(),
                    'name' => $rule->name,
                    'trigger' => $rule->trigger->value,
                    'calculation' => $rule->calculation->value,
                    'fixed_amount' => $rule->fixed_amount,
                    'currency' => $rule->currency,
                    'effective_at' => $attribution->activated_at->toIso8601String(),
                ],
            ]);
            $this->recordOutcome($lead, $attribution, 'issued', $entry, ['rule_id' => $rule->getKey()]);
            $this->audit->record('commission.created', $actor, $partner, $lead, $entry);

            return [$entry];
        }, 5);
    }

    public function approve(CommissionEntry $entry, User $admin): CommissionEntry
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($entry, $admin): CommissionEntry {
            $entry = CommissionEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            if ($entry->status !== CommissionEntryStatus::Pending || $entry->partner_payout_id !== null) {
                throw ValidationException::withMessages(['commission' => 'Only an unreserved pending commission can be approved.']);
            }
            $entry->update(['status' => CommissionEntryStatus::Available, 'available_at' => now('UTC'), 'approved_by_user_id' => $admin->getKey()]);
            $this->audit->record('commission.approved', $admin, entry: $entry);

            return $entry->refresh();
        }, 5);
    }

    public function adjust(int $partnerId, string $amount, string $reason, User $admin): CommissionEntry
    {
        $this->assertAdmin($admin);
        if ((float) $amount === 0.0) {
            throw ValidationException::withMessages(['amount' => 'An adjustment cannot be zero.']);
        }

        return DB::transaction(function () use ($partnerId, $amount, $reason, $admin): CommissionEntry {
            $entry = CommissionEntry::query()->create([
                'sales_partner_profile_id' => $partnerId,
                'source_type' => 'admin_adjustment',
                'idempotency_key' => 'adjustment:'.Str::uuid(),
                'amount' => $amount,
                'currency' => config('sales_partners.currency'),
                'status' => CommissionEntryStatus::Pending,
                'reason' => $reason,
                'rule_snapshot' => ['created_by_user_id' => $admin->getKey()],
            ]);
            $this->audit->record('commission.adjusted', $admin, entry: $entry, metadata: ['reason' => $reason]);

            return $entry;
        }, 5);
    }

    /**
     * Resolves one blocked decision by appending a distinct resolution entry.
     * The original outcome and attribution are intentionally never edited.
     */
    public function resolveActivationOutcome(SalesPartnerActivationOutcome $outcome, string $amount, string $reason, User $admin): SalesPartnerActivationResolution
    {
        $this->assertAdmin($admin);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A written resolution reason is required.']);
        }
        if (! in_array($outcome->status, ['no_rule', 'rule_conflict', 'requires_review'], true)) {
            throw ValidationException::withMessages(['outcome' => 'Only a blocked activation decision can be resolved manually.']);
        }
        $amount = number_format((float) $amount, 2, '.', '');

        return DB::transaction(function () use ($outcome, $amount, $reason, $admin): SalesPartnerActivationResolution {
            $outcome = SalesPartnerActivationOutcome::query()->whereKey($outcome->getKey())->lockForUpdate()->firstOrFail();
            $existing = SalesPartnerActivationResolution::query()
                ->where('sales_partner_activation_outcome_id', $outcome->getKey())
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                $existingAmount = $existing->resolved_amount === null
                    ? '0.00'
                    : number_format((float) $existing->resolved_amount, 2, '.', '');
                if ($existingAmount !== $amount || ! hash_equals($existing->reason, $reason)) {
                    throw ValidationException::withMessages([
                        'outcome' => 'This activation decision has already been resolved differently. The original amount and reason cannot be overwritten.',
                    ]);
                }

                return $existing;
            }

            $lead = SalesLead::query()->whereKey($outcome->sales_lead_id)->lockForUpdate()->firstOrFail();
            $attribution = SalesPartnerAttribution::query()->whereKey($outcome->sales_partner_attribution_id)->lockForUpdate()->firstOrFail();
            $partner = $lead->partner()->lockForUpdate()->firstOrFail();
            $entry = null;
            if ((float) $amount !== 0.0) {
                $entry = CommissionEntry::query()->create([
                    'sales_partner_profile_id' => $partner->getKey(),
                    'sales_lead_id' => $lead->getKey(),
                    'sales_partner_attribution_id' => $attribution->getKey(),
                    'source_type' => 'activation_resolution',
                    'source_reference' => (string) $outcome->getKey(),
                    'idempotency_key' => "activation-resolution:{$outcome->getKey()}",
                    'amount' => $amount,
                    'currency' => config('sales_partners.currency'),
                    'status' => CommissionEntryStatus::Pending,
                    'reason' => $reason,
                    'rule_snapshot' => [
                        'activation_outcome_id' => $outcome->getKey(),
                        'original_status' => $outcome->status,
                        'resolved_by_user_id' => $admin->getKey(),
                    ],
                ]);
            }

            $resolution = SalesPartnerActivationResolution::query()->create([
                'sales_partner_activation_outcome_id' => $outcome->getKey(),
                'commission_entry_id' => $entry?->getKey(),
                'resolved_by_user_id' => $admin->getKey(),
                'resolution' => $entry === null ? 'no_financial_adjustment' : 'manual_commission_adjustment',
                'resolved_amount' => $entry?->amount,
                'reason' => $reason,
                'resolved_at' => now('UTC'),
            ]);
            $this->audit->record('commission.activation_outcome_resolved', $admin, $partner, $lead, $entry, metadata: [
                'outcome_id' => $outcome->getKey(),
                'resolution_id' => $resolution->getKey(),
                'amount' => $entry?->amount ?? '0.00',
                'reason' => $reason,
            ]);

            return $resolution;
        }, 5);
    }

    public function reverse(CommissionEntry $entry, string $reason, User $admin): CommissionEntry
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($entry, $reason, $admin): CommissionEntry {
            $payoutId = CommissionEntry::query()->whereKey($entry->getKey())->value('partner_payout_id');
            if ($payoutId !== null) {
                PartnerPayout::query()->whereKey($payoutId)->lockForUpdate()->firstOrFail();
            }
            $entry = CommissionEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            if ($entry->status === CommissionEntryStatus::Reversed) {
                throw ValidationException::withMessages(['commission' => 'This commission is already reversed.']);
            }
            if ($entry->partner_payout_id !== null && $entry->status !== CommissionEntryStatus::Paid) {
                throw ValidationException::withMessages(['commission' => 'Cancel the pending payout before reversing this reserved commission.']);
            }
            $wasPaid = $entry->status === CommissionEntryStatus::Paid;
            $entry->update(['status' => CommissionEntryStatus::Reversed, 'reversed_at' => now('UTC'), 'reversed_by_user_id' => $admin->getKey()]);

            if ($wasPaid) {
                $recovery = CommissionEntry::query()->firstOrCreate(
                    ['idempotency_key' => "reversal:{$entry->getKey()}"],
                    ['sales_partner_profile_id' => $entry->sales_partner_profile_id, 'sales_lead_id' => $entry->sales_lead_id, 'sales_partner_attribution_id' => $entry->sales_partner_attribution_id, 'payment_id' => $entry->payment_id, 'reverses_entry_id' => $entry->getKey(), 'source_type' => 'reversal_recovery', 'source_reference' => (string) $entry->getKey(), 'amount' => str_starts_with($entry->amount, '-') ? substr($entry->amount, 1) : '-'.$entry->amount, 'currency' => $entry->currency, 'status' => CommissionEntryStatus::Available, 'reason' => $reason, 'available_at' => now('UTC'), 'approved_by_user_id' => $admin->getKey()],
                );
                if ($recovery->wasRecentlyCreated) {
                    $this->audit->record('commission.recovery_created', $admin, entry: $recovery, metadata: ['reversed_entry_id' => $entry->getKey()]);
                }
            }
            $this->audit->record('commission.reversed', $admin, entry: $entry, metadata: ['reason' => $reason, 'was_paid' => $wasPaid]);

            return $entry->refresh();
        }, 5);
    }

    private function recordOutcome(SalesLead $lead, SalesPartnerAttribution $attribution, string $status, ?CommissionEntry $entry, array $details = []): void
    {
        SalesPartnerActivationOutcome::query()->create(['sales_lead_id' => $lead->getKey(), 'sales_partner_attribution_id' => $attribution->getKey(), 'commission_entry_id' => $entry?->getKey(), 'status' => $status, 'details' => $details, 'recorded_at' => now('UTC')]);
    }

    private function assertAdmin(User $user): void
    {
        if (! $user->is_platform_admin) {
            abort(403);
        }
    }
}
