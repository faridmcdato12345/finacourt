<?php

namespace App\SalesPartners;

use App\Analytics\TrafficAttribution;
use App\Enums\SalesLeadStatus;
use App\Models\Organization;
use App\Models\SalesPartnerAttribution;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PartnerRegistrationAttributor
{
    public function __construct(
        private readonly TrafficAttribution $traffic,
        private readonly LeadManager $leads,
        private readonly PartnerAudit $audit,
    ) {}

    public function attribute(Request $request, User $owner, Organization $organization): ?SalesPartnerAttribution
    {
        $partner = $this->traffic->trustedSalesPartner($request);
        if ($partner === null || $partner->user_id === $owner->getKey()) {
            if ($partner?->user_id === $owner->getKey()) {
                $this->audit->record('referral.self_rejected', partner: $partner, metadata: ['owner_user_id' => $owner->getKey()]);
            }

            return null;
        }

        return DB::transaction(function () use ($partner, $owner, $organization): ?SalesPartnerAttribution {
            // Lock the organization first: one registration can only receive one immutable attribution.
            Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $existingAttribution = SalesPartnerAttribution::query()->where('organization_id', $organization->getKey())->lockForUpdate()->first();
            if ($existingAttribution !== null) {
                $this->audit->record('referral.existing_customer_rejected', partner: $partner, metadata: ['organization_id' => $organization->getKey(), 'attribution_id' => $existingAttribution->getKey()]);

                return null;
            }

            $lead = $this->leads->reserveReferralLead($partner, $owner, $organization);
            if ($lead === null || $lead->organization_id !== null || $lead->status === SalesLeadStatus::Won) {
                $this->audit->record('referral.existing_customer_rejected', partner: $partner, lead: $lead, metadata: ['organization_id' => $organization->getKey()]);

                return null;
            }

            $effectivePartner = $lead->partner()->lockForUpdate()->firstOrFail();
            if (! $effectivePartner->isActive()) {
                $this->audit->record('referral.partner_suspended_rejected', partner: $effectivePartner, lead: $lead, metadata: ['organization_id' => $organization->getKey()]);

                return null;
            }
            $lead->update(['organization_id' => $organization->getKey(), 'owner_user_id' => $owner->getKey(), 'status' => SalesLeadStatus::Onboarding, 'status_changed_at' => now('UTC')]);
            $attribution = SalesPartnerAttribution::query()->create([
                'sales_partner_profile_id' => $effectivePartner->getKey(),
                'sales_lead_id' => $lead->getKey(),
                'organization_id' => $organization->getKey(),
                'owner_user_id' => $owner->getKey(),
                'referral_code_snapshot' => $effectivePartner->referral_code,
                'source' => 'referral_link',
                'attributed_at' => now('UTC'),
            ]);
            $this->audit->record('referral.owner_registered', partner: $effectivePartner, lead: $lead, metadata: ['organization_id' => $organization->getKey(), 'attribution_id' => $attribution->getKey()]);

            return $attribution;
        }, 5);
    }
}
