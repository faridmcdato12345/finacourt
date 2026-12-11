<?php

namespace Tests\Integration;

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
use App\Models\PartnerPayout;
use App\Models\SalesLead;
use App\Models\SalesPartnerActivationOutcome;
use App\Models\SalesPartnerActivationResolution;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use App\Models\Venue;
use App\SalesPartners\PartnerRegistrationAttributor;
use App\SalesPartners\CommissionLedger;
use App\SalesPartners\CommissionRuleManager;
use App\SalesPartners\LeadManager;
use App\SalesPartners\PartnerPayoutService;
use App\SalesPartners\ManageSalesPartner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Validation\ValidationException;
use Tests\Support\ConcurrentDatabaseHarness;
use Tests\TestCase;

/**
 * These tests deliberately use pcntl-forked PHP workers and separate MySQL
 * connections. They must be run through the dedicated disposable-db script.
 *
 * @group concurrency
 */
class SalesPartnerConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    public function test_ten_competing_lead_submissions_keep_one_authoritative_claim(): void
    {
        [$actorA, $partnerA] = $this->partner();
        [$actorB, $partnerB] = $this->partner();
        $payload = $this->leadPayload('Concurrent Rally Yard', 'contact@rally.test');

        $race = $this->race(10, function (int $attempt) use ($actorA, $actorB, $partnerA, $partnerB, $payload): string {
            try {
                $partner = SalesPartnerProfile::query()->findOrFail($attempt % 2 ? $partnerA->id : $partnerB->id);
                $actor = User::query()->findOrFail($attempt % 2 ? $actorA->id : $actorB->id);
                $lead = app(LeadManager::class)->create($partner, $actor, $payload);

                return $lead->conflict_status === LeadConflictStatus::Clear ? 'created' : 'rejected';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertRace($race, 10, 1, 9);
        $hash = app(LeadManager::class)->dedupeHash($payload['business_name'], $payload['city'], $payload['contact_value']);
        $clear = SalesLead::query()->where('dedupe_hash', $hash)->where('conflict_status', LeadConflictStatus::Clear)->get();
        $this->assertCount(1, $clear);
        $this->assertSame($clear->sole()->id, (int) \App\Models\SalesLeadClaim::query()->where('dedupe_hash', $hash)->value('sales_lead_id'));
        $this->assertSame(1, $clear->pluck('sales_partner_profile_id')->unique()->count());
    }

    public function test_expired_claim_can_be_reclaimed_once_and_same_partner_retry_never_replaces_it(): void
    {
        [$actorA, $partnerA] = $this->partner();
        [$actorB, $partnerB] = $this->partner();
        $payload = $this->leadPayload('Expired Claim Courts', 'expired@claim.test');
        $old = SalesLead::factory()->for($partnerA, 'partner')->create([
            ...$payload,
            'dedupe_hash' => app(LeadManager::class)->dedupeHash($payload['business_name'], $payload['city'], $payload['contact_value']),
            'protection_expires_at' => now('UTC')->subMinute(),
        ]);

        $race = $this->race(10, function (int $attempt) use ($actorA, $actorB, $partnerA, $partnerB, $payload): string {
            try {
                $partner = SalesPartnerProfile::query()->findOrFail($attempt % 2 ? $partnerA->id : $partnerB->id);
                $actor = User::query()->findOrFail($attempt % 2 ? $actorA->id : $actorB->id);
                $lead = app(LeadManager::class)->create($partner, $actor, $payload);

                return $lead->conflict_status === LeadConflictStatus::Clear ? 'created' : 'rejected';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertRace($race, 10, 1, 9);
        $this->assertDatabaseHas('sales_leads', ['id' => $old->id]);
        // The historical expired row stays intact. Other contenders may be
        // recorded as disputes, but cannot replace the one fresh claim.
        $this->assertGreaterThanOrEqual(2, SalesLead::query()->where('business_name', $payload['business_name'])->count());
        $this->assertSame(1, SalesLead::query()->where('business_name', $payload['business_name'])->where('conflict_status', LeadConflictStatus::Clear)->count());
    }

    public function test_competing_trusted_referrals_for_one_organization_create_one_immutable_attribution(): void
    {
        [, $partnerA] = $this->partner();
        [, $partnerB] = $this->partner();
        [$owner, $organization] = $this->ownedVenue();

        $race = $this->race(10, function (int $attempt) use ($partnerA, $partnerB, $owner, $organization): string {
            $partner = SalesPartnerProfile::query()->findOrFail($attempt % 2 ? $partnerA->id : $partnerB->id);
            $request = $this->trustedReferralRequest($partner, $attempt);
            $attribution = app(PartnerRegistrationAttributor::class)->attribute(
                $request,
                User::query()->findOrFail($owner->id),
                Organization::query()->findOrFail($organization->id),
            );

            return $attribution === null ? 'rejected' : 'created';
        });

        $this->assertRace($race, 10, 1, 9);
        $attribution = \App\Models\SalesPartnerAttribution::query()->where('organization_id', $organization->id)->sole();
        $this->assertContains($attribution->sales_partner_profile_id, [$partnerA->id, $partnerB->id]);
        $this->assertSame(1, SalesLead::query()->where('organization_id', $organization->id)->count());
        $this->assertSame(1, \App\Models\SalesLeadClaim::query()->where('sales_lead_id', $attribution->sales_lead_id)->count());
    }

    public function test_trusted_referral_and_manual_lead_race_share_one_protected_claim(): void
    {
        [$actorA, $partnerA] = $this->partner();
        [$actorB, $partnerB] = $this->partner();
        [$owner, $organization] = $this->ownedVenue();
        $payload = $this->leadPayload($organization->name, $owner->email);

        $race = $this->race(10, function (int $attempt) use ($actorA, $actorB, $partnerA, $partnerB, $owner, $organization, $payload): string {
            try {
                if ($attempt % 2 === 0) {
                    app(LeadManager::class)->create(
                        SalesPartnerProfile::query()->findOrFail($partnerB->id),
                        User::query()->findOrFail($actorB->id),
                        $payload,
                    );

                    return 'created';
                }

                $attribution = app(PartnerRegistrationAttributor::class)->attribute(
                    $this->trustedReferralRequest(SalesPartnerProfile::query()->findOrFail($partnerA->id), $attempt),
                    User::query()->findOrFail($owner->id),
                    Organization::query()->findOrFail($organization->id),
                );

                return $attribution === null ? 'rejected' : 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $hash = app(LeadManager::class)->dedupeHash($organization->name, '', $owner->email);
        $claim = \App\Models\SalesLeadClaim::query()->where('dedupe_hash', $hash)->sole();
        $lead = SalesLead::query()->findOrFail($claim->sales_lead_id);
        $attribution = \App\Models\SalesPartnerAttribution::query()->where('organization_id', $organization->id)->sole();

        $this->assertSame($lead->id, $attribution->sales_lead_id);
        $this->assertSame($organization->id, $lead->organization_id);
        $this->assertContains($attribution->sales_partner_profile_id, [$partnerA->id, $partnerB->id]);
        $this->assertSame(1, \App\Models\SalesLeadClaim::query()->where('dedupe_hash', $hash)->count());
        $this->assertSame(1, \App\Models\SalesPartnerAttribution::query()->where('organization_id', $organization->id)->count());
    }

    public function test_suspension_racing_a_trusted_referral_never_creates_duplicate_or_partial_attribution(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        [$owner, $organization] = $this->ownedVenue();

        $race = $this->race(10, function (int $attempt) use ($partner, $admin, $owner, $organization): string {
            try {
                if ($attempt % 2 === 0) {
                    app(ManageSalesPartner::class)->setStatus(
                        SalesPartnerProfile::query()->findOrFail($partner->id),
                        SalesPartnerStatus::Suspended,
                        User::query()->findOrFail($admin->id),
                        'Concurrent trusted-referral suspension check.',
                    );

                    return 'created';
                }

                $attribution = app(PartnerRegistrationAttributor::class)->attribute(
                    $this->trustedReferralRequest(SalesPartnerProfile::query()->findOrFail($partner->id), $attempt),
                    User::query()->findOrFail($owner->id),
                    Organization::query()->findOrFail($organization->id),
                );

                return $attribution === null ? 'rejected' : 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $this->assertSame(SalesPartnerStatus::Suspended, $partner->refresh()->status);
        $this->assertLessThanOrEqual(1, \App\Models\SalesPartnerAttribution::query()->where('organization_id', $organization->id)->count());
        $this->assertLessThanOrEqual(1, SalesLead::query()->where('organization_id', $organization->id)->count());
    }

    public function test_overlapping_rules_are_serialized_while_non_overlapping_rules_all_succeed(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $data = [
            'trigger' => 'venue_activation', 'fixed_amount' => '500.00', 'currency' => 'PHP', 'is_active' => true,
            'effective_from' => '2026-12-01', 'effective_until' => '2026-12-31',
        ];
        $race = $this->race(10, function (int $attempt) use ($admin, $data): string {
            try {
                app(CommissionRuleManager::class)->create([...$data, 'name' => "Overlap {$attempt}"], User::query()->findOrFail($admin->id));
                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
        $this->assertRace($race, 10, 1, 9);
        $this->assertSame(1, CommissionRule::query()->count());

        CommissionRule::query()->delete();
        $nonOverlap = $this->race(10, function (int $attempt) use ($admin, $data): string {
            $start = CarbonImmutable::parse('2027-01-01')->addDays(($attempt - 1) * 2);
            app(CommissionRuleManager::class)->create([...$data, 'name' => "Window {$attempt}", 'effective_from' => $start->toDateString(), 'effective_until' => $start->addDay()->toDateString()], User::query()->findOrFail($admin->id));
            return 'created';
        });
        $this->assertRace($nonOverlap, 10, 10, 0);
        $this->assertSame(10, CommissionRule::query()->count());
    }

    public function test_concurrent_activation_and_award_create_one_outcome_and_one_commission(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        CommissionRule::factory()->create(['created_by_user_id' => $admin->id, 'fixed_amount' => '750.00']);
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);

        $race = $this->race(10, function () use ($lead, $organization, $venue, $owner, $admin): string {
            try {
                app(LeadManager::class)->activate(
                    SalesLead::query()->findOrFail($lead->id), Organization::query()->findOrFail($organization->id),
                    Venue::query()->findOrFail($venue->id), User::query()->findOrFail($owner->id), User::query()->findOrFail($admin->id),
                );
                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
        $this->assertRace($race, 10, 10, 0);
        $this->assertSame(1, SalesPartnerActivationOutcome::query()->where('sales_lead_id', $lead->id)->count());
        $this->assertSame(1, CommissionEntry::query()->where('sales_lead_id', $lead->id)->where('source_type', 'venue_activation')->count());
        $entry = CommissionEntry::query()->where('sales_lead_id', $lead->id)->sole();
        $this->assertSame('750.00', $entry->amount);
        $this->assertSame(CommissionEntryStatus::Pending, $entry->status);
        $this->assertSame(1, \App\Models\PartnerAuditEvent::query()->where('action', 'commission.created')->count());
    }

    public function test_identical_activation_resolution_retries_are_idempotent_but_conflicting_resolutions_are_rejected(): void
    {
        [$actor, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);
        app(LeadManager::class)->activate($lead, $organization, $venue, $owner, $admin); // no rule -> blocked outcome
        $outcome = SalesPartnerActivationOutcome::query()->where('sales_lead_id', $lead->id)->sole();

        $sameResolutionRace = $this->race(10, function () use ($outcome, $admin): string {
            app(CommissionLedger::class)->resolveActivationOutcome(
                SalesPartnerActivationOutcome::query()->findOrFail($outcome->id), '350.00',
                'Independent workers resolve one documented activation exception.', User::query()->findOrFail($admin->id),
            );

            return 'created';
        });
        $this->assertRace($sameResolutionRace, 10, 10, 0);
        $this->assertSame(1, SalesPartnerActivationResolution::query()->count());
        $this->assertSame(1, CommissionEntry::query()->where('source_type', 'activation_resolution')->count());

        $conflictingRace = $this->race(10, function (int $attempt) use ($outcome, $admin): string {
            try {
                app(CommissionLedger::class)->resolveActivationOutcome(
                    SalesPartnerActivationOutcome::query()->findOrFail($outcome->id),
                    $attempt % 2 ? '0.00' : '351.00',
                    $attempt % 2 ? 'Close without a payment.' : 'Change the commission amount.',
                    User::query()->findOrFail($admin->id),
                );

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
        $this->assertRace($conflictingRace, 10, 0, 10);
        $resolution = SalesPartnerActivationResolution::query()->sole();
        $this->assertSame('350.00', $resolution->resolved_amount);
        $this->assertSame('Independent workers resolve one documented activation exception.', $resolution->reason);
    }

    public function test_same_payout_payment_reference_retries_are_idempotent_and_global_references_conflict_cleanly(): void
    {
        [$actor, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();

        $first = $this->approvedPayout($partner, $admin, '150.00');
        [, $otherPartner] = $this->partner();
        $second = $this->approvedPayout($otherPartner, $admin, '225.00');
        $paymentRace = $this->race(10, function (int $attempt) use ($first, $second, $admin): string {
            try {
                $target = $attempt <= 5 ? $first : $second;
                app(PartnerPayoutService::class)->markPaid(PartnerPayout::query()->findOrFail($target->id), User::query()->findOrFail($admin->id), 'RACE-GLOBAL-REFERENCE');
                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
        $this->assertRace($paymentRace, 10, 5, 5);
        $this->assertSame(1, PartnerPayout::query()->where('payment_reference', 'RACE-GLOBAL-REFERENCE')->count());
        $this->assertSame(1, PartnerPayout::query()->where('status', PartnerPayoutStatus::Paid)->count());
        // Only the payout that won the globally unique provider reference is
        // settled. The competing payout remains approved and available for a
        // later, different reference.
        $this->assertSame(1, CommissionEntry::query()->where('status', CommissionEntryStatus::Paid)->count());
        $this->assertSame(1, \App\Models\PartnerAuditEvent::query()->where('action', 'payout.paid')->count());
        $this->assertNotNull($actor); // documents independent partner actor fixture remains isolated.
    }

    public function test_overlapping_payout_creation_reserves_available_entries_once(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        foreach (['100.00', '150.00', '200.00'] as $amount) {
            $ledger->approve($ledger->adjust($partner->id, $amount, 'Payout fixture.', $admin), $admin);
        }
        $today = CarbonImmutable::today('UTC');

        $race = $this->race(10, function () use ($partner, $admin, $today): string {
            try {
                app(PartnerPayoutService::class)->create(
                    SalesPartnerProfile::query()->findOrFail($partner->id), $today, $today,
                    User::query()->findOrFail($admin->id), 'Concurrent batch.',
                );

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertRace($race, 10, 1, 9);
        $payout = PartnerPayout::query()->sole();
        $this->assertSame('450.00', $payout->amount);
        $this->assertSame(3, CommissionEntry::query()->where('partner_payout_id', $payout->id)->count());
    }

    public function test_competing_approval_and_cancellation_leave_only_a_valid_payout_state(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->pendingPayout($partner, $admin, '175.00');

        $race = $this->race(10, function (int $attempt) use ($payout, $admin): string {
            try {
                $service = app(PartnerPayoutService::class);
                $target = PartnerPayout::query()->findOrFail($payout->id);
                if ($attempt % 2 === 0) {
                    $service->cancel($target, User::query()->findOrFail($admin->id), 'Race cancellation.');
                } else {
                    $service->approve($target, User::query()->findOrFail($admin->id));
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $payout->refresh();
        $this->assertContains($payout->status, [PartnerPayoutStatus::Approved, PartnerPayoutStatus::Cancelled]);
        if ($payout->status === PartnerPayoutStatus::Cancelled) {
            $this->assertSame(0, CommissionEntry::query()->where('partner_payout_id', $payout->id)->count());
        } else {
            $this->assertSame(1, CommissionEntry::query()->where('partner_payout_id', $payout->id)->count());
        }
    }

    public function test_competing_payment_and_cancellation_never_settle_released_entries(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->approvedPayout($partner, $admin, '225.00');

        $race = $this->race(10, function (int $attempt) use ($payout, $admin): string {
            try {
                $service = app(PartnerPayoutService::class);
                $target = PartnerPayout::query()->findOrFail($payout->id);
                if ($attempt % 2 === 0) {
                    $service->cancel($target, User::query()->findOrFail($admin->id), 'Do not pay this batch.');
                } else {
                    $service->markPaid($target, User::query()->findOrFail($admin->id), 'PAY-CANCEL-RACE');
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $payout->refresh();
        $this->assertContains($payout->status, [PartnerPayoutStatus::Paid, PartnerPayoutStatus::Cancelled]);
        if ($payout->status === PartnerPayoutStatus::Paid) {
            $this->assertSame(1, CommissionEntry::query()->where('partner_payout_id', $payout->id)->where('status', CommissionEntryStatus::Paid)->count());
        } else {
            $this->assertSame(0, CommissionEntry::query()->where('partner_payout_id', $payout->id)->count());
            $this->assertSame(1, CommissionEntry::query()->where('status', CommissionEntryStatus::Available)->count());
        }
    }

    public function test_same_payout_conflicting_payment_references_accepts_only_the_first_reference(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->approvedPayout($partner, $admin, '225.00');

        $race = $this->race(10, function (int $attempt) use ($payout, $admin): string {
            try {
                app(PartnerPayoutService::class)->markPaid(
                    PartnerPayout::query()->findOrFail($payout->id),
                    User::query()->findOrFail($admin->id),
                    $attempt % 2 === 0 ? 'SAME-PAYOUT-REF-A' : 'SAME-PAYOUT-REF-B',
                );

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $payout->refresh();
        $this->assertSame(PartnerPayoutStatus::Paid, $payout->status);
        $this->assertContains($payout->payment_reference, ['SAME-PAYOUT-REF-A', 'SAME-PAYOUT-REF-B']);
        $this->assertSame(1, \App\Models\PartnerAuditEvent::query()->where('partner_payout_id', $payout->id)->where('action', 'payout.paid')->count());
        $this->assertSame(1, CommissionEntry::query()->where('partner_payout_id', $payout->id)->where('status', CommissionEntryStatus::Paid)->count());
    }

    public function test_reversal_racing_payout_reservation_preserves_one_consistent_financial_path(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        $entry = $ledger->approve($ledger->adjust($partner->id, '200.00', 'Reservation race fixture.', $admin), $admin);
        $today = CarbonImmutable::today('UTC');

        $race = $this->race(10, function (int $attempt) use ($entry, $partner, $admin, $today): string {
            try {
                if ($attempt % 2 === 0) {
                    app(CommissionLedger::class)->reverse(
                        CommissionEntry::query()->findOrFail($entry->id),
                        'Concurrent reservation reversal.',
                        User::query()->findOrFail($admin->id),
                    );
                } else {
                    app(PartnerPayoutService::class)->create(
                        SalesPartnerProfile::query()->findOrFail($partner->id),
                        $today,
                        $today,
                        User::query()->findOrFail($admin->id),
                    );
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $entry->refresh();
        if ($entry->status === CommissionEntryStatus::Reversed) {
            $this->assertNull($entry->partner_payout_id);
            $this->assertSame(0, PartnerPayout::query()->count());
        } else {
            $this->assertSame(CommissionEntryStatus::Available, $entry->status);
            $this->assertNotNull($entry->partner_payout_id);
            $this->assertSame(PartnerPayoutStatus::Pending, PartnerPayout::query()->findOrFail($entry->partner_payout_id)->status);
        }
        $this->assertSame(0, CommissionEntry::query()->where('source_type', 'reversal_recovery')->count());
    }

    public function test_reversal_racing_paid_payout_creates_at_most_one_recovery_entry(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->approvedPayout($partner, $admin, '275.00');
        $entry = CommissionEntry::query()->where('partner_payout_id', $payout->id)->sole();

        $race = $this->race(10, function (int $attempt) use ($entry, $payout, $admin): string {
            try {
                if ($attempt % 2 === 0) {
                    app(CommissionLedger::class)->reverse(
                        CommissionEntry::query()->findOrFail($entry->id),
                        'Concurrent paid payout reversal.',
                        User::query()->findOrFail($admin->id),
                    );
                } else {
                    app(PartnerPayoutService::class)->markPaid(
                        PartnerPayout::query()->findOrFail($payout->id),
                        User::query()->findOrFail($admin->id),
                        'PAID-REVERSAL-RACE',
                    );
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $payout->refresh();
        $entry->refresh();
        $this->assertSame(PartnerPayoutStatus::Paid, $payout->status);
        $this->assertContains($entry->status, [CommissionEntryStatus::Paid, CommissionEntryStatus::Reversed]);
        $recoveries = CommissionEntry::query()->where('reverses_entry_id', $entry->id)->get();
        $this->assertLessThanOrEqual(1, $recoveries->count());
        if ($entry->status === CommissionEntryStatus::Reversed) {
            $this->assertCount(1, $recoveries);
            $this->assertSame('-275.00', $recoveries->sole()->amount);
            $this->assertSame(CommissionEntryStatus::Available, $recoveries->sole()->status);
        } else {
            $this->assertCount(0, $recoveries);
        }
    }

    public function test_suspension_races_new_lead_submission_without_overriding_the_final_status(): void
    {
        [$actor, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $payload = $this->leadPayload('Suspension Acquisition Yard', 'suspension-acquisition@example.test');

        $race = $this->race(10, function (int $attempt) use ($actor, $partner, $admin, $payload): string {
            try {
                if ($attempt % 2 === 0) {
                    app(ManageSalesPartner::class)->setStatus(
                        SalesPartnerProfile::query()->findOrFail($partner->id),
                        SalesPartnerStatus::Suspended,
                        User::query()->findOrFail($admin->id),
                        'Concurrent lead submission suspension check.',
                    );
                } else {
                    app(LeadManager::class)->create(
                        SalesPartnerProfile::query()->findOrFail($partner->id),
                        User::query()->findOrFail($actor->id),
                        $payload,
                    );
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $this->assertSame(SalesPartnerStatus::Suspended, $partner->refresh()->status);
        $this->assertLessThanOrEqual(1, SalesLead::query()->where('dedupe_hash', app(LeadManager::class)->dedupeHash($payload['business_name'], $payload['city'], $payload['contact_value']))->where('conflict_status', LeadConflictStatus::Clear)->count());
    }

    public function test_suspension_does_not_forfeit_existing_approval_or_approved_payout_payment(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        $ledger = app(CommissionLedger::class);
        $entry = $ledger->adjust($partner->id, '175.00', 'Existing earned commission.', $admin);

        $approvalRace = $this->race(10, function (int $attempt) use ($partner, $admin, $entry): string {
            try {
                if ($attempt % 2 === 0) {
                    app(ManageSalesPartner::class)->setStatus(
                        SalesPartnerProfile::query()->findOrFail($partner->id), SalesPartnerStatus::Suspended,
                        User::query()->findOrFail($admin->id), 'Suspend after earning.',
                    );
                } else {
                    app(CommissionLedger::class)->approve(
                        CommissionEntry::query()->findOrFail($entry->id),
                        User::query()->findOrFail($admin->id),
                    );
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
        $this->assertNoWorkerErrors($approvalRace, 10);
        $this->assertSame(SalesPartnerStatus::Suspended, $partner->refresh()->status);
        $this->assertSame(CommissionEntryStatus::Available, $entry->refresh()->status);

        $today = CarbonImmutable::today('UTC');
        $payout = app(PartnerPayoutService::class)->approve(
            app(PartnerPayoutService::class)->create($partner, $today, $today, $admin),
            $admin,
        );
        $paymentRace = $this->race(10, function (int $attempt) use ($partner, $admin, $payout): string {
            try {
                if ($attempt % 2 === 0) {
                    app(ManageSalesPartner::class)->setStatus(
                        SalesPartnerProfile::query()->findOrFail($partner->id), SalesPartnerStatus::Suspended,
                        User::query()->findOrFail($admin->id), 'Suspend while paying earned commission.',
                    );
                } else {
                    app(PartnerPayoutService::class)->markPaid(
                        PartnerPayout::query()->findOrFail($payout->id), User::query()->findOrFail($admin->id), 'SUSPENDED-PAYOUT-PAID',
                    );
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($paymentRace, 10);
        $this->assertSame(PartnerPayoutStatus::Paid, $payout->refresh()->status);
        $this->assertSame(SalesPartnerStatus::Suspended, $partner->refresh()->status);
        $this->assertSame(CommissionEntryStatus::Paid, $entry->refresh()->status);
    }

    public function test_suspension_races_preserve_earned_commissions_but_block_later_activation(): void
    {
        [, $partner] = $this->partner();
        $admin = User::factory()->platformAdmin()->create();
        CommissionRule::factory()->create(['created_by_user_id' => $admin->id, 'fixed_amount' => '325.00']);
        [$owner, $organization, $venue] = $this->ownedVenue();
        $lead = SalesLead::factory()->for($partner, 'partner')->create(['status' => SalesLeadStatus::Onboarding]);

        $race = $this->race(10, function (int $attempt) use ($partner, $admin, $lead, $organization, $venue, $owner): string {
            try {
                if ($attempt % 2 === 0) {
                    app(ManageSalesPartner::class)->setStatus(
                        SalesPartnerProfile::query()->findOrFail($partner->id), SalesPartnerStatus::Suspended,
                        User::query()->findOrFail($admin->id), 'Concurrent policy check.',
                    );
                } else {
                    app(LeadManager::class)->activate(
                        SalesLead::query()->findOrFail($lead->id), Organization::query()->findOrFail($organization->id),
                        Venue::query()->findOrFail($venue->id), User::query()->findOrFail($owner->id), User::query()->findOrFail($admin->id),
                    );
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $this->assertSame(SalesPartnerStatus::Suspended, $partner->refresh()->status);
        $outcome = SalesPartnerActivationOutcome::query()->where('sales_lead_id', $lead->id)->sole();
        $this->assertContains($outcome->status, ['issued', 'requires_review']);
        if ($outcome->status === 'issued') {
            $this->assertSame(1, CommissionEntry::query()->where('sales_lead_id', $lead->id)->count());
        } else {
            $this->assertSame(0, CommissionEntry::query()->where('sales_lead_id', $lead->id)->count());
        }
    }

    /** @return array{User, SalesPartnerProfile} */
    private function partner(): array
    {
        $user = User::factory()->create();
        return [$user, SalesPartnerProfile::factory()->for($user)->create()];
    }

    /** @return array{User, Organization, Venue} */
    private function ownedVenue(): array
    {
        $owner = User::factory()->create();
        $organization = Organization::factory()->create();
        Membership::factory()->for($owner)->for($organization)->create(['role' => MembershipRole::Owner]);
        return [$owner, $organization, Venue::factory()->for($organization)->create()];
    }

    private function approvedPayout(SalesPartnerProfile $partner, User $admin, string $amount): PartnerPayout
    {
        return app(PartnerPayoutService::class)->approve($this->pendingPayout($partner, $admin, $amount), $admin);
    }

    private function pendingPayout(SalesPartnerProfile $partner, User $admin, string $amount): PartnerPayout
    {
        $ledger = app(CommissionLedger::class);
        $entry = $ledger->approve($ledger->adjust($partner->id, $amount, 'Concurrent payout fixture.', $admin), $admin);
        $service = app(PartnerPayoutService::class);
        $today = CarbonImmutable::today('UTC');
        return $service->create($partner, $today, $today, $admin);
    }

    private function trustedReferralRequest(SalesPartnerProfile $partner, int $attempt): Request
    {
        $request = Request::create('/register', 'POST');
        $session = new Store('concurrency-referral-'.$attempt, new ArraySessionHandler(30));
        $session->start();
        $session->put('sales_partner.trusted_referral', [
            'profile_id' => $partner->id,
            'referral_code' => $partner->referral_code,
            'seen_at' => now('UTC')->toIso8601String(),
        ]);
        $request->setLaravelSession($session);

        return $request;
    }

    /** @return array<string, string> */
    private function leadPayload(string $business, string $email): array
    {
        return ['business_name' => $business, 'contact_person' => 'Fixture Owner', 'contact_method' => 'email', 'contact_value' => $email, 'city' => 'Makati', 'lead_source' => 'concurrency_fixture'];
    }

    /** @return array{results: array<int, array<string, mixed>>, metrics: array<string, int|float>} */
    private function race(int $attempts, \Closure $callback): array
    {
        return ConcurrentDatabaseHarness::run($attempts, $callback, 10);
    }

    /** @param array{results: array<int, array<string, mixed>>, metrics: array<string, int|float>} $race */
    private function assertRace(array $race, int $attempts, int $created, int $rejected): void
    {
        ConcurrentDatabaseHarness::recordMetrics($this->name(), $race['metrics']);
        $this->assertSame($attempts, $race['metrics']['attempts']);
        $this->assertSame($created, $race['metrics']['created'], json_encode($race['results']));
        $this->assertSame(0, $race['metrics']['errors'], json_encode($race['results']));
        $this->assertSame($rejected, $race['metrics']['rejected']);
        $this->assertGreaterThanOrEqual(2, collect($race['results'])->pluck('connection_id')->filter()->unique()->count());
        // The barrier is released only after all worker connections are ready;
        // a maximum latency above zero records real work after that release.
        $this->assertGreaterThan(0, $race['metrics']['max_ms']);
    }

    /** @param array{results: array<int, array<string, mixed>>, metrics: array<string, int|float>} $race */
    private function assertNoWorkerErrors(array $race, int $attempts): void
    {
        ConcurrentDatabaseHarness::recordMetrics($this->name(), $race['metrics']);
        $this->assertSame($attempts, $race['metrics']['attempts']);
        $this->assertSame(0, $race['metrics']['errors'], json_encode($race['results']));
        $this->assertGreaterThanOrEqual(2, collect($race['results'])->pluck('connection_id')->filter()->unique()->count());
        $this->assertGreaterThan(0, $race['metrics']['max_ms']);
    }
}
