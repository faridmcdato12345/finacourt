<?php

namespace App\SalesPartners;

use App\Enums\LeadConflictStatus;
use App\Enums\MembershipRole;
use App\Enums\SalesLeadStatus;
use App\Models\Organization;
use App\Models\SalesLead;
use App\Models\SalesLeadClaim;
use App\Models\SalesPartnerAttribution;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeadManager
{
    public function __construct(private readonly PartnerAudit $audit, private readonly CommissionLedger $ledger) {}

    /** @param array<string, mixed> $data */
    public function create(SalesPartnerProfile $partner, User $actor, array $data): SalesLead
    {
        $this->assertCanRepresent($partner, $actor);
        $this->assertNotSelfReferral($partner, $data['contact_method'], $data['contact_value']);
        $hash = $this->dedupeHash($data['business_name'], $data['city'], $data['contact_value']);

        return $this->withLeadLock($hash, function () use ($partner, $actor, $data, $hash): SalesLead {
            return DB::transaction(function () use ($partner, $actor, $data, $hash): SalesLead {
            $partner = SalesPartnerProfile::query()->whereKey($partner->getKey())->lockForUpdate()->firstOrFail();
            if (! $partner->isActive()) {
                throw ValidationException::withMessages(['partner' => 'Suspended partners cannot create new leads.']);
            }
            $claim = $this->lockClaim($hash);
            $existing = $this->claimedLead($claim, $hash);

            if ($existing !== null && ($existing->isProtected() || $existing->organization_id !== null)) {
                // Historical leads created before P0 do not have a claim row yet.
                // Point the durable claim at the winner before returning a dispute so a
                // later request cannot accidentally bypass the protected record.
                if ($claim->sales_lead_id !== $existing->getKey()) {
                    $claim->update([
                        'sales_lead_id' => $existing->getKey(),
                        'sales_partner_profile_id' => $existing->sales_partner_profile_id,
                        'protection_expires_at' => $existing->protection_expires_at,
                    ]);
                }
                if ($existing->sales_partner_profile_id === $partner->getKey()) {
                    throw ValidationException::withMessages(['contact_value' => 'This lead is already registered to your account.']);
                }

                $duplicate = $this->makeLead($partner, $actor, $data, $hash, LeadConflictStatus::Disputed, $existing->getKey());
                $this->audit->record('lead.duplicate_disputed', $actor, $partner, $duplicate, metadata: ['duplicate_of_lead_id' => $existing->getKey()]);

                return $duplicate;
            }

            // A lapsed lead is historical evidence, not an active ownership
            // claim. Close its clear state before creating the one fresh claim.
            if ($existing !== null && $existing->conflict_status === LeadConflictStatus::Clear) {
                $existing->update([
                    'status' => SalesLeadStatus::Expired,
                    'conflict_status' => LeadConflictStatus::Resolved,
                    'expired_at' => $existing->expired_at ?? now('UTC'),
                    'status_changed_at' => now('UTC'),
                ]);
            }

            $lead = $this->makeLead($partner, $actor, $data, $hash);
            $claim->update(['sales_lead_id' => $lead->getKey(), 'sales_partner_profile_id' => $partner->getKey(), 'protection_expires_at' => $lead->protection_expires_at]);
            $this->audit->record('lead.created', $actor, $partner, $lead);

            return $lead;
            }, 10);
        });
    }

    /**
     * Reserves a transaction-safe lead claim for trusted owner registration.
     * The caller must be inside the same transaction that creates the attribution.
     */
    public function reserveReferralLead(SalesPartnerProfile $partner, User $owner, Organization $organization): ?SalesLead
    {
        $hash = $this->dedupeHash($organization->name, '', $owner->email);

        // Registration attribution shares the exact same protected-lead space
        // as a manually submitted lead. A row lock alone cannot serialize the
        // first absent claim across both paths, so use the same connection-owned
        // advisory lock as create(). It is always released in withLeadLock().
        return $this->withLeadLock($hash, function () use ($partner, $owner, $organization, $hash): ?SalesLead {
            $partner = SalesPartnerProfile::query()->whereKey($partner->getKey())->lockForUpdate()->firstOrFail();
            if (! $partner->isActive()) {
                return null;
            }
            $claim = $this->lockClaim($hash);
            $existing = $this->claimedLead($claim, $hash);

            if ($existing !== null && ($existing->organization_id !== null || $existing->status === SalesLeadStatus::Won)) {
                return null;
            }

            if ($existing?->isProtected()) {
                // First eligible, active partner retains the protected referral ownership.
                if ($claim->sales_lead_id !== $existing->getKey()) {
                    $claim->update([
                        'sales_lead_id' => $existing->getKey(),
                        'sales_partner_profile_id' => $existing->sales_partner_profile_id,
                        'protection_expires_at' => $existing->protection_expires_at,
                    ]);
                }

                return $existing;
            }

            $now = now('UTC');
            $lead = SalesLead::query()->create([
                'sales_partner_profile_id' => $partner->getKey(),
                'business_name' => $organization->name,
                'contact_person' => $owner->name,
                'contact_method' => 'email',
                'contact_value' => $owner->email,
                'dedupe_hash' => $hash,
                'city' => 'Not provided',
                'lead_source' => 'referral_link',
                'status' => SalesLeadStatus::Onboarding,
                'conflict_status' => LeadConflictStatus::Clear,
                'protection_started_at' => $now,
                'protection_expires_at' => $now->copy()->addDays((int) config('sales_partners.lead_protection_days')),
                'status_changed_at' => $now,
            ]);
            $claim->update(['sales_lead_id' => $lead->getKey(), 'sales_partner_profile_id' => $partner->getKey(), 'protection_expires_at' => $lead->protection_expires_at]);

            return $lead;
        });
    }

    /** @param array<string, mixed> $data */
    public function updateOnboarding(SalesLead $lead, User $actor, array $data): SalesLead
    {
        $this->assertCanRepresent($lead->partner, $actor);
        if ($lead->conflict_status === LeadConflictStatus::Disputed) {
            throw ValidationException::withMessages(['lead' => 'A disputed lead must be resolved by a platform administrator first.']);
        }
        $lead->update(['notes' => $data['notes'] ?? $lead->notes, 'onboarding_data' => array_filter($data['onboarding_data'] ?? [], fn ($value) => $value !== null && $value !== '')]);
        $this->audit->record('lead.onboarding_updated', $actor, lead: $lead);

        return $lead->refresh();
    }

    public function transition(SalesLead $lead, SalesLeadStatus $target, User $actor): SalesLead
    {
        $isAdmin = $actor->is_platform_admin;
        if (! $isAdmin) {
            $this->assertCanRepresent($lead->partner, $actor);
        }
        if ($lead->conflict_status === LeadConflictStatus::Disputed) {
            throw ValidationException::withMessages(['status' => 'Resolve the lead dispute before changing its lifecycle.']);
        }
        if (in_array($target, [SalesLeadStatus::Activated, SalesLeadStatus::Won], true) && ! $isAdmin) {
            abort(403);
        }
        if (! in_array($target, $lead->status->next(), true)) {
            throw ValidationException::withMessages(['status' => "Lead cannot move from {$lead->status->label()} to {$target->label()}."]);
        }
        if ($target === SalesLeadStatus::Activated) {
            throw ValidationException::withMessages(['status' => 'Use verified activation to link a real owner, organization, and venue.']);
        }

        return DB::transaction(function () use ($lead, $target, $actor): SalesLead {
            $lead = SalesLead::query()->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();
            $from = $lead->status;
            $lead->update(['status' => $target, 'status_changed_at' => now('UTC'), 'won_at' => $target === SalesLeadStatus::Won ? now('UTC') : $lead->won_at, 'lost_at' => $target === SalesLeadStatus::Lost ? now('UTC') : $lead->lost_at, 'expired_at' => $target === SalesLeadStatus::Expired ? now('UTC') : $lead->expired_at]);
            $this->audit->record('lead.status_changed', $actor, lead: $lead, metadata: ['from' => $from->value, 'to' => $target->value]);

            return $lead->refresh();
        }, 5);
    }

    public function activate(SalesLead $lead, Organization $organization, Venue $venue, User $owner, User $admin): SalesLead
    {
        if (! $admin->is_platform_admin) {
            abort(403);
        }
        if ($venue->organization_id !== $organization->getKey() || ! $organization->memberships()->where('user_id', $owner->getKey())->where('role', MembershipRole::Owner)->exists()) {
            throw ValidationException::withMessages(['organization_id' => 'Venue, organization, and verified owner must belong together.']);
        }

        return DB::transaction(function () use ($lead, $organization, $venue, $owner, $admin): SalesLead {
            $lead = SalesLead::query()->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();
            if ($lead->conflict_status === LeadConflictStatus::Disputed) {
                throw ValidationException::withMessages(['status' => 'Resolve the lead dispute before activation.']);
            }
            if (! in_array($lead->status, [SalesLeadStatus::Onboarding, SalesLeadStatus::Activated], true)) {
                throw ValidationException::withMessages(['status' => 'Only a clear onboarding lead can be verified as activated.']);
            }

            $existing = SalesPartnerAttribution::query()->where(fn ($query) => $query->where('organization_id', $organization->getKey())->orWhere('venue_id', $venue->getKey()))->lockForUpdate()->first();
            if ($existing !== null && ($existing->sales_partner_profile_id !== $lead->sales_partner_profile_id || ($existing->sales_lead_id !== null && $existing->sales_lead_id !== $lead->getKey()))) {
                throw ValidationException::withMessages(['organization_id' => 'This organization or venue already has a different immutable attribution.']);
            }

            $verifiedAt = $lead->activated_at ?? now('UTC');
            $attribution = $existing ?? SalesPartnerAttribution::query()->create([
                'sales_partner_profile_id' => $lead->sales_partner_profile_id,
                'sales_lead_id' => $lead->getKey(),
                'organization_id' => $organization->getKey(),
                'venue_id' => $venue->getKey(),
                'owner_user_id' => $owner->getKey(),
                'referral_code_snapshot' => $lead->partner->referral_code,
                'source' => 'assisted_onboarding',
                'attributed_at' => $verifiedAt,
                'activated_at' => $verifiedAt,
                'created_by_user_id' => $admin->getKey(),
            ]);
            if ($existing !== null) {
                $attribution->update(['sales_lead_id' => $lead->getKey(), 'venue_id' => $venue->getKey(), 'activated_at' => $attribution->activated_at ?? $verifiedAt]);
            }
            $lead->update(['organization_id' => $organization->getKey(), 'venue_id' => $venue->getKey(), 'owner_user_id' => $owner->getKey(), 'status' => SalesLeadStatus::Activated, 'activated_at' => $verifiedAt, 'status_changed_at' => now('UTC')]);
            $this->audit->record('lead.verified_activated', $admin, lead: $lead, metadata: ['organization_id' => $organization->getKey(), 'venue_id' => $venue->getKey(), 'owner_user_id' => $owner->getKey(), 'attribution_id' => $attribution->getKey()]);
            $this->ledger->awardActivation($lead, $admin);

            return $lead->refresh();
        }, 5);
    }

    public function overrideProtection(SalesLead $lead, SalesPartnerProfile $partner, User $admin, string $reason): SalesLead
    {
        if (! $admin->is_platform_admin) {
            abort(403);
        }
        return DB::transaction(function () use ($lead, $partner, $admin, $reason): SalesLead {
            $lead = SalesLead::query()->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();
            $partner = SalesPartnerProfile::query()->whereKey($partner->getKey())->lockForUpdate()->firstOrFail();
            if ($lead->organization_id !== null || $lead->attribution()->exists()) {
                throw ValidationException::withMessages(['partner_id' => 'An activated attribution cannot be silently reassigned. Use a commission adjustment and audit note.']);
            }
            if (! $partner->isActive()) {
                throw ValidationException::withMessages(['partner_id' => 'Lead protection can only be assigned to an active partner.']);
            }
            $from = $lead->sales_partner_profile_id;
            $lead->update(['sales_partner_profile_id' => $partner->getKey(), 'conflict_status' => LeadConflictStatus::Resolved, 'protection_started_at' => now('UTC'), 'protection_expires_at' => now('UTC')->addDays((int) config('sales_partners.lead_protection_days'))]);
            $this->audit->record('lead.protection_overridden', $admin, $partner, $lead, metadata: ['from_partner_id' => $from, 'to_partner_id' => $partner->getKey(), 'reason' => $reason]);

            return $lead->refresh();
        }, 5);
    }

    public function dedupeHash(string $business, string $city, string $contact): string
    {
        return hash('sha256', implode('|', [Str::lower(Str::squish($business)), Str::lower(Str::squish($contact))]));
    }

    private function lockClaim(string $hash): SalesLeadClaim
    {
        SalesLeadClaim::query()->insertOrIgnore(['dedupe_hash' => $hash, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);

        return SalesLeadClaim::query()->where('dedupe_hash', $hash)->lockForUpdate()->firstOrFail();
    }

    /** @template T @param \Closure():T $callback @return T */
    private function withLeadLock(string $hash, \Closure $callback): mixed
    {
        $name = 'fc:lead:'.substr($hash, 0, 48);
        $acquired = (int) (DB::selectOne('SELECT GET_LOCK(?, 15) AS acquired', [$name])->acquired ?? 0);
        if ($acquired !== 1) {
            throw ValidationException::withMessages(['lead' => 'Another submission for this venue is being processed. Please try again.']);
        }

        try {
            return $callback();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }

    private function claimedLead(SalesLeadClaim $claim, string $hash): ?SalesLead
    {
        if ($claim->sales_lead_id !== null) {
            return SalesLead::query()->whereKey($claim->sales_lead_id)->lockForUpdate()->first();
        }

        return SalesLead::query()->where('dedupe_hash', $hash)->latest('id')->lockForUpdate()->first();
    }

    /** @param array<string, mixed> $data */
    private function makeLead(SalesPartnerProfile $partner, User $actor, array $data, string $hash, LeadConflictStatus $conflict = LeadConflictStatus::Clear, ?int $duplicateOf = null): SalesLead
    {
        $now = now('UTC');
        return SalesLead::query()->create(['sales_partner_profile_id' => $partner->getKey(), 'assigned_by_user_id' => $actor->getKey(), 'business_name' => $data['business_name'], 'contact_person' => $data['contact_person'], 'contact_method' => $data['contact_method'], 'contact_value' => $data['contact_value'], 'dedupe_hash' => $hash, 'city' => $data['city'], 'notes' => $data['notes'] ?? null, 'lead_source' => $data['lead_source'] ?? null, 'status' => SalesLeadStatus::New, 'conflict_status' => $conflict, 'duplicate_of_lead_id' => $duplicateOf, 'protection_started_at' => $conflict === LeadConflictStatus::Disputed ? null : $now, 'protection_expires_at' => $conflict === LeadConflictStatus::Disputed ? null : $now->copy()->addDays((int) config('sales_partners.lead_protection_days')), 'onboarding_data' => $data['onboarding_data'] ?? null, 'status_changed_at' => $now]);
    }

    private function assertCanRepresent(SalesPartnerProfile $partner, User $actor): void
    {
        if ($actor->getKey() !== $partner->user_id || ! $partner->isActive()) {
            abort(403);
        }
    }

    private function assertNotSelfReferral(SalesPartnerProfile $partner, string $method, string $contact): void
    {
        if ($method === 'email' && hash_equals(Str::lower($partner->user->email), Str::lower(Str::squish($contact)))) {
            throw ValidationException::withMessages(['contact_value' => 'A sales partner cannot register themselves as a lead.']);
        }
    }
}
