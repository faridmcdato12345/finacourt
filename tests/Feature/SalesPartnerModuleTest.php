<?php

namespace Tests\Feature;

use App\Enums\CommissionEntryStatus;
use App\Enums\LeadConflictStatus;
use App\Enums\MembershipRole;
use App\Enums\PartnerPayoutStatus;
use App\Enums\SalesLeadStatus;
use App\Enums\SalesPartnerStatus;
use App\Models\CommissionEntry;
use App\Models\CommissionRule;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\SalesLead;
use App\Models\SalesLeadClaim;
use App\Models\SalesPartnerAttribution;
use App\Models\SalesPartnerActivationOutcome;
use App\Models\SalesPartnerActivationResolution;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use App\Models\Venue;
use App\SalesPartners\CommissionLedger;
use App\SalesPartners\CommissionRuleManager;
use App\SalesPartners\LeadManager;
use App\SalesPartners\PartnerPayoutService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SalesPartnerModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_creates_isolated_partner_identity_with_encrypted_payout_details(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $user = User::factory()->create(['email' => 'rep@example.com']);

        $this->actingAs($admin)->post(route('platform.sales.partners.store'), [
            'email' => $user->email,
            'payout_details' => 'GCash 09170000000',
        ])->assertRedirect();

        $partner = $user->salesPartnerProfile()->firstOrFail();
        $this->assertSame(SalesPartnerStatus::Active, $partner->status);
        $this->assertSame(['instructions' => 'GCash 09170000000'], $partner->payout_details);
        $raw = DB::table('sales_partner_profiles')->where('id', $partner->getKey())->value('payout_details');
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('09170000000', $raw);
        CommissionEntry::factory()->for($partner, 'partner')->create(['amount' => '123.00']);

        $this->actingAs($user)->get(route('partner.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Partner/Dashboard')
                ->where('partner.referral_code', $partner->referral_code)
                ->where('metrics.pending', '123.00')
                ->missing('partner.payout_details'));
        $this->actingAs($user)->get(route('owner.dashboard'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('partner.dashboard'))->assertForbidden();
        $this->actingAs($user)->get(route('platform.sales.index'))->assertForbidden();
    }

    public function test_lead_protection_duplicate_dispute_self_referral_and_expiry_rules(): void
    {
        [$userA, $partnerA] = $this->partner();
        [$userB, $partnerB] = $this->partner();
        $payload = $this->leadPayload();

        $this->actingAs($userA)->post(route('partner.leads.store'), $payload)->assertRedirect();
        $first = SalesLead::query()->firstOrFail();
        $this->assertTrue($first->isProtected());

        $this->actingAs($userA)->post(route('partner.leads.store'), $payload)
            ->assertSessionHasErrors('contact_value');

        $this->actingAs($userB)->post(route('partner.leads.store'), $payload)->assertRedirect();
        $disputed = SalesLead::query()->latest('id')->firstOrFail();
        $this->assertSame($partnerB->getKey(), $disputed->sales_partner_profile_id);
        $this->assertSame(LeadConflictStatus::Disputed, $disputed->conflict_status);
        $this->assertSame($first->getKey(), $disputed->duplicate_of_lead_id);
        $this->assertNull($disputed->protection_expires_at);

        $first->update(['protection_expires_at' => now('UTC')->subMinute()]);
        $this->actingAs($userB)->post(route('partner.leads.store'), [
            ...$payload,
            'contact_value' => 'different@example.com',
        ])->assertRedirect();
        $this->assertSame(LeadConflictStatus::Clear, SalesLead::query()->latest('id')->first()->conflict_status);

        $this->actingAs($userA)->post(route('partner.leads.store'), [
            ...$payload,
            'business_name' => 'Self Referral Courts',
            'contact_value' => $userA->email,
        ])->assertSessionHasErrors('contact_value');
    }

    public function test_suspended_partner_cannot_register_leads_or_issue_trusted_referrals(): void
    {
        [$user, $partner] = $this->partner(SalesPartnerStatus::Suspended);

        $this->get(route('partner.referral', $partner->referral_code))->assertNotFound();
        $this->get(route('partner.referral.qr', $partner->referral_code))->assertNotFound();
        $this->actingAs($user)->get(route('partner.dashboard'))->assertOk();
        $this->actingAs($user)->post(route('partner.leads.store'), $this->leadPayload())->assertForbidden();
    }

    public function test_raw_partner_marker_never_creates_commission_grade_referral_but_issued_link_does(): void
    {
        [, $partner] = $this->partner();

        $this->post(route('register', ['partner' => $partner->referral_code]), [
            'name' => 'Raw Owner',
            'email' => 'raw-owner@example.com',
            'organization_name' => 'Raw Marker Courts',
            'password' => 'secure-password',
            'password_confirmation' => 'secure-password',
        ])->assertRedirect(route('verification.notice'));
        $this->assertDatabaseCount('sales_partner_attributions', 0);
        $this->post(route('logout'));

        $this->get(route('partner.referral', $partner->referral_code))->assertRedirect(route('register'));
        $this->post(route('register'), [
            'name' => 'Trusted Owner',
            'email' => 'trusted-owner@example.com',
            'organization_name' => 'Trusted Referral Courts',
            'password' => 'secure-password',
            'password_confirmation' => 'secure-password',
        ])->assertRedirect(route('verification.notice'));

        $attribution = SalesPartnerAttribution::query()->firstOrFail();
        $this->assertSame($partner->getKey(), $attribution->sales_partner_profile_id);
        $this->assertSame($partner->referral_code, $attribution->referral_code_snapshot);
        $this->assertSame('referral_link', $attribution->source);
        $this->assertNotNull($attribution->lead);
    }

    public function test_assisted_onboarding_requires_real_owner_inventory_and_never_grants_rep_tenant_access(): void
    {
        [$rep, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create([
            'status' => SalesLeadStatus::Onboarding,
            'conflict_status' => LeadConflictStatus::Clear,
        ]);

        app(LeadManager::class)->activate($lead, $organization, $venue, $owner, $admin);
        $lead->refresh();
        $this->assertSame(SalesLeadStatus::Activated, $lead->status);
        $this->assertSame($venue->getKey(), $lead->venue_id);
        $this->assertFalse(Membership::query()->where('user_id', $rep->getKey())->exists());
        $this->actingAs($rep)->get(route('owner.venues.index'))->assertForbidden();

        [$otherOwner, $otherOrganization] = $this->ownedVenue();
        $otherLead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);
        $this->expectException(ValidationException::class);
        app(LeadManager::class)->activate($otherLead, $organization, $venue, $otherOwner, $admin);
    }

    public function test_partner_can_view_only_own_lead_and_disputed_lead_requires_admin_override(): void
    {
        [$repA, $partnerA] = $this->partner();
        [$repB, $partnerB] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $lead = SalesLead::factory()->for($partnerA, 'partner')->create();
        $disputed = SalesLead::factory()->for($partnerA, 'partner')->create([
            'conflict_status' => LeadConflictStatus::Disputed,
            'protection_started_at' => null,
            'protection_expires_at' => null,
        ]);

        $this->actingAs($repB)->get(route('partner.leads.show', $lead))->assertNotFound();
        $this->actingAs($repA)->patch(route('partner.leads.transition', $disputed), ['status' => 'contacted'])
            ->assertSessionHasErrors('status');

        app(LeadManager::class)->overrideProtection($disputed, $partnerB, $admin, 'Original record was entered by the wrong regional rep.');
        $this->assertSame($partnerB->getKey(), $disputed->refresh()->sales_partner_profile_id);
        $this->assertSame(LeadConflictStatus::Resolved, $disputed->conflict_status);
        $this->assertDatabaseHas('partner_audit_events', ['action' => 'lead.protection_overridden']);
    }

    public function test_verified_activation_creates_idempotent_configured_commission_before_won(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        CommissionRule::factory()->create([
            'created_by_user_id' => $admin->getKey(),
            'fixed_amount' => '750.00',
        ]);
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);
        $manager = app(LeadManager::class);
        $manager->activate($lead, $organization, $venue, $owner, $admin);
        $manager->transition($lead->refresh(), SalesLeadStatus::Won, $admin);

        $entry = CommissionEntry::query()->firstOrFail();
        $this->assertSame('750.00', $entry->amount);
        $this->assertSame(CommissionEntryStatus::Pending, $entry->status);
        $this->assertSame('750.00', $entry->rule_snapshot['fixed_amount']);
        $this->assertDatabaseHas('sales_partner_activation_outcomes', [
            'sales_lead_id' => $lead->getKey(),
            'commission_entry_id' => $entry->getKey(),
            'status' => 'issued',
        ]);

        app(CommissionLedger::class)->awardActivation($lead->refresh(), $admin);
        $this->assertDatabaseCount('commission_entries', 1);
        CommissionRule::query()->first()->update(['fixed_amount' => '900.00']);
        $this->assertSame('750.00', $entry->refresh()->rule_snapshot['fixed_amount']);
    }

    public function test_activation_without_exactly_one_effective_rule_is_recorded_once_and_not_retroactively_issued(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);
        $manager = app(LeadManager::class);

        $manager->activate($lead, $organization, $venue, $owner, $admin);
        $this->assertDatabaseCount('commission_entries', 0);
        $this->assertDatabaseHas('sales_partner_activation_outcomes', [
            'sales_lead_id' => $lead->getKey(),
            'status' => 'no_rule',
        ]);

        CommissionRule::factory()->create(['created_by_user_id' => $admin->getKey()]);
        $manager->activate($lead->refresh(), $organization, $venue, $owner, $admin);

        $this->assertDatabaseCount('commission_entries', 0);
        $this->assertSame(1, SalesPartnerActivationOutcome::query()->where('sales_lead_id', $lead->getKey())->count());
    }

    public function test_blocked_activation_outcome_can_be_resolved_once_with_an_auditable_append_only_adjustment(): void
    {
        [$rep, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);
        app(LeadManager::class)->activate($lead, $organization, $venue, $owner, $admin);
        $outcome = SalesPartnerActivationOutcome::query()->where('sales_lead_id', $lead->getKey())->firstOrFail();
        $originalDetails = $outcome->details;

        $this->actingAs($rep)->post(route('platform.sales.activation-outcomes.resolve', $outcome), [
            'amount' => '350.00',
            'reason' => 'Approved after reviewing the documented historical exception.',
        ])->assertForbidden();

        $resolution = app(CommissionLedger::class)->resolveActivationOutcome(
            $outcome,
            '350.00',
            'Approved after reviewing the documented historical exception.',
            $admin,
        );
        $again = app(CommissionLedger::class)->resolveActivationOutcome(
            $outcome->refresh(),
            '350.00',
            'Approved after reviewing the documented historical exception.',
            $admin,
        );

        $this->assertSame($resolution->getKey(), $again->getKey());

        try {
            app(CommissionLedger::class)->resolveActivationOutcome(
                $outcome->refresh(),
                '350.00',
                'This conflicting retry must not overwrite the original reason.',
                $admin,
            );
            $this->fail('A conflicting activation-resolution retry must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('outcome', $exception->errors());
        }

        $this->assertSame('no_rule', $outcome->refresh()->status);
        $this->assertSame($originalDetails, $outcome->refresh()->details);
        $this->assertSame(1, SalesPartnerActivationResolution::query()->count());
        $this->assertSame(1, CommissionEntry::query()->where('source_type', 'activation_resolution')->count());
        $this->assertDatabaseHas('partner_audit_events', ['action' => 'commission.activation_outcome_resolved']);
    }

    public function test_blocked_activation_can_be_resolved_without_financial_effect_once(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);
        app(LeadManager::class)->activate($lead, $organization, $venue, $owner, $admin);
        $outcome = SalesPartnerActivationOutcome::query()->where('sales_lead_id', $lead->getKey())->firstOrFail();

        $resolution = app(CommissionLedger::class)->resolveActivationOutcome($outcome, '0.00', 'No commission is warranted after review.', $admin);

        $this->assertNull($resolution->commission_entry_id);
        $this->assertSame('no_financial_adjustment', $resolution->resolution);
        $this->assertDatabaseCount('commission_entries', 0);
    }

    public function test_suspension_at_activation_requires_review_without_automatic_clawback(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        CommissionRule::factory()->create(['created_by_user_id' => $admin->getKey()]);
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);

        $partner->update(['status' => SalesPartnerStatus::Suspended, 'suspended_at' => now('UTC')]);
        app(LeadManager::class)->activate($lead, $organization, $venue, $owner, $admin);

        $this->assertDatabaseCount('commission_entries', 0);
        $this->assertDatabaseHas('sales_partner_activation_outcomes', [
            'sales_lead_id' => $lead->getKey(),
            'status' => 'requires_review',
        ]);
        $this->assertDatabaseHas('partner_audit_events', ['action' => 'commission.activation_requires_review']);
    }

    public function test_legacy_overlapping_rules_fail_closed_and_are_visible_as_one_conflict_outcome(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        CommissionRule::factory()->count(2)->create(['created_by_user_id' => $admin->getKey()]);
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);

        app(LeadManager::class)->activate($lead, $organization, $venue, $owner, $admin);

        $this->assertDatabaseCount('commission_entries', 0);
        $this->assertDatabaseHas('sales_partner_activation_outcomes', [
            'sales_lead_id' => $lead->getKey(),
            'status' => 'rule_conflict',
        ]);
        $this->artisan('sales-partners:commission-rule-conflicts')
            ->expectsOutputToContain('conflicting active commission-rule pair')
            ->assertExitCode(1);
    }

    public function test_active_rule_windows_are_serialized_and_overlaps_are_rejected(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $rules = app(CommissionRuleManager::class);
        $this->travelTo('2026-12-06 09:00:00');
        $rules->create([
            'name' => 'December activation',
            'trigger' => 'venue_activation',
            'fixed_amount' => '500.00',
            'currency' => 'PHP',
            'is_active' => true,
            'effective_from' => '2026-12-01',
            'effective_until' => '2026-12-31',
        ], $admin);

        try {
            $rules->create([
                'name' => 'Overlapping activation',
                'trigger' => 'venue_activation',
                'fixed_amount' => '600.00',
                'currency' => 'PHP',
                'is_active' => true,
                'effective_from' => '2026-12-31',
                'effective_until' => null,
            ], $admin);
            $this->fail('Expected an active overlapping rule to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('effective_from', $exception->errors());
        } finally {
            $this->travelBack();
        }

        $this->assertDatabaseCount('commission_rules', 1);
    }

    public function test_fixed_commission_amount_must_be_positive(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $this->expectException(ValidationException::class);
        app(CommissionRuleManager::class)->create([
            'name' => 'Invalid zero commission',
            'trigger' => 'venue_activation',
            'fixed_amount' => '0.00',
            'currency' => 'PHP',
            'is_active' => true,
        ], $admin);
    }

    public function test_expired_lead_claim_can_be_replaced_without_deleting_history(): void
    {
        [$userA, $partnerA] = $this->partner();
        [$userB, $partnerB] = $this->partner();
        $payload = $this->leadPayload();
        $manager = app(LeadManager::class);
        $first = $manager->create($partnerA, $userA, $payload);
        $first->update(['protection_expires_at' => now('UTC')->subSecond()]);

        $replacement = $manager->create($partnerB, $userB, $payload);

        $this->assertNotSame($first->getKey(), $replacement->getKey());
        $this->assertDatabaseCount('sales_leads', 2);
        $claim = SalesLeadClaim::query()->where('dedupe_hash', $first->dedupe_hash)->firstOrFail();
        $this->assertSame($replacement->getKey(), $claim->sales_lead_id);
        $this->assertSame($partnerB->getKey(), $claim->sales_partner_profile_id);
    }

    public function test_admin_adjustments_reversal_and_ledger_immutability_are_auditable(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        $entry = $ledger->adjust($partner->getKey(), '125.00', 'Approved travel allowance correction.', $admin);
        $ledger->approve($entry, $admin);
        $ledger->reverse($entry->refresh(), 'Allowance entered against wrong period.', $admin);

        $this->assertSame(CommissionEntryStatus::Reversed, $entry->refresh()->status);
        $this->assertDatabaseHas('partner_audit_events', ['action' => 'commission.adjusted']);
        $this->assertDatabaseHas('partner_audit_events', ['action' => 'commission.reversed']);

        $this->expectException(\LogicException::class);
        $entry->refresh()->update(['amount' => '999.00']);
    }

    public function test_manual_payout_lifecycle_reserves_entries_and_paid_reversal_creates_recovery(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        $entry = $ledger->approve($ledger->adjust($partner->getKey(), '500.00', 'Qualified manual activation correction.', $admin), $admin);
        $service = app(PartnerPayoutService::class);
        $today = CarbonImmutable::today('UTC');
        $payout = $service->create($partner, $today, $today, $admin, 'August manual batch');
        $this->assertSame($payout->getKey(), $entry->refresh()->partner_payout_id);
        $this->assertSame(PartnerPayoutStatus::Pending, $payout->status);

        $service->approve($payout, $admin);
        $service->markPaid($payout->refresh(), $admin, 'GCASH-20260824-001');
        $service->markPaid($payout->refresh(), $admin, 'GCASH-20260824-001');
        $this->assertSame(PartnerPayoutStatus::Paid, $payout->refresh()->status);
        $this->assertSame(CommissionEntryStatus::Paid, $entry->refresh()->status);

        try {
            $service->markPaid($payout->refresh(), $admin, 'GCASH-DIFFERENT-REFERENCE');
            $this->fail('A paid payout must reject a different reference.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_reference', $exception->errors());
        }

        $ledger->reverse($entry->refresh(), 'External payout later disputed.', $admin);
        $recovery = CommissionEntry::query()->where('reverses_entry_id', $entry->getKey())->firstOrFail();
        $this->assertSame('-500.00', $recovery->amount);
        $this->assertSame(CommissionEntryStatus::Available, $recovery->status);
        $this->assertSame(CommissionEntryStatus::Reversed, $entry->refresh()->status);
    }

    public function test_cancelled_manual_payout_releases_entries_for_future_batch(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        $entry = $ledger->approve($ledger->adjust($partner->getKey(), '300.00', 'Approved correction.', $admin), $admin);
        $service = app(PartnerPayoutService::class);
        $today = CarbonImmutable::today('UTC');
        $payout = $service->create($partner, $today, $today, $admin);
        $service->approve($payout, $admin);
        $service->cancel($payout->refresh(), $admin, 'Bank reference not available.');

        $this->assertSame(PartnerPayoutStatus::Cancelled, $payout->refresh()->status);
        $this->assertNull($entry->refresh()->partner_payout_id);
        $this->assertSame(CommissionEntryStatus::Available, $entry->status);
    }

    public function test_manual_payout_reference_cannot_be_reused_by_a_different_partner(): void
    {
        [, $firstPartner] = $this->partner();
        [, $secondPartner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        $service = app(PartnerPayoutService::class);
        $today = CarbonImmutable::today('UTC');

        foreach ([$firstPartner, $secondPartner] as $partner) {
            $entry = $ledger->approve($ledger->adjust($partner->getKey(), '100.00', 'Verified manual correction.', $admin), $admin);
            $payout = $service->create($partner, $today, $today, $admin);
            $service->approve($payout, $admin);
            if ($partner->is($firstPartner)) {
                $service->markPaid($payout, $admin, 'MANUAL-REFERENCE-ONE');
                $this->assertSame(CommissionEntryStatus::Paid, $entry->refresh()->status);
            } else {
                try {
                    $service->markPaid($payout, $admin, 'MANUAL-REFERENCE-ONE');
                    $this->fail('The same unscoped manual reference must not be accepted for another partner.');
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey('payment_reference', $exception->errors());
                }
                $this->assertSame(CommissionEntryStatus::Available, $entry->refresh()->status);
            }
        }
    }

    public function test_suspending_a_partner_does_not_cancel_an_already_approved_payout(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        $entry = $ledger->approve($ledger->adjust($partner->getKey(), '200.00', 'Approved earned commission.', $admin), $admin);
        $service = app(PartnerPayoutService::class);
        $today = CarbonImmutable::today('UTC');
        $payout = $service->create($partner, $today, $today, $admin);
        $service->approve($payout, $admin);

        $partner->update(['status' => SalesPartnerStatus::Suspended, 'suspended_at' => now('UTC')]);
        $service->markPaid($payout->refresh(), $admin, 'MANUAL-SUSPENSION-PAID');

        $this->assertSame(PartnerPayoutStatus::Paid, $payout->refresh()->status);
        $this->assertSame(CommissionEntryStatus::Paid, $entry->refresh()->status);
    }

    public function test_platform_sales_dashboard_is_admin_only_and_contains_audit_not_tenant_customer_data(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [$rep, $partner] = $this->partner();
        CommissionEntry::factory()->for($partner, 'partner')->create(['amount' => '42.00']);

        $this->actingAs($rep)->get(route('platform.sales.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('platform.sales.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Platform/Sales/Index')
                ->has('partners')
                ->has('leads')
                ->has('activation_outcomes')
                ->has('commissions')
                ->has('payouts')
                ->has('audit'));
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

    /** @return array<string, string> */
    private function leadPayload(): array
    {
        return [
            'business_name' => 'Davao Pickleball Center',
            'contact_person' => 'Mila Owner',
            'contact_method' => 'email',
            'contact_value' => 'mila@example.com',
            'city' => 'Davao City',
            'lead_source' => 'field_outreach',
            'notes' => 'Requested an onboarding demo.',
        ];
    }

    /** @return array{User, Organization, Venue} */
    private function ownedVenue(): array
    {
        $owner = User::factory()->create();
        $organization = Organization::factory()->create();
        Membership::factory()->for($owner)->for($organization)->create(['role' => MembershipRole::Owner]);
        $venue = Venue::factory()->for($organization)->create();

        return [$owner, $organization, $venue];
    }
}
