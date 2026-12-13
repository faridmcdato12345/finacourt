<?php

namespace Tests\Feature;

use App\Enums\CommissionEntryStatus;
use App\Enums\PartnerPayoutStatus;
use App\Models\CommissionEntry;
use App\Models\PartnerPayout;
use App\Models\PartnerPayoutEvidence;
use App\Models\SalesLead;
use App\Models\SalesLeadActivity;
use App\Models\SalesPartnerProfile;
use App\SalesPartners\PartnerAudit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class SalesPartnerReportingAndStatementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_operations_filters_reporting_by_partner_city_stage_and_activity_facts(): void
    {
        [$firstUser, $firstPartner] = $this->partner('A');
        [, $secondPartner] = $this->partner('B');
        $matching = SalesLead::factory()->for($firstPartner, 'partner')->create([
            'city' => 'Makati City', 'status' => 'contacted', 'activated_at' => now('UTC'),
        ]);
        $other = SalesLead::factory()->for($secondPartner, 'partner')->create(['city' => 'Quezon City']);
        SalesLeadActivity::query()->create([
            'sales_lead_id' => $matching->id, 'actor_user_id' => $firstUser->id,
            'activity_type' => 'phone_call', 'outcome' => 'interested', 'occurred_at' => now('UTC'), 'source' => 'partner_reported',
        ]);
        SalesLeadActivity::query()->create([
            'sales_lead_id' => $other->id, 'actor_user_id' => $firstUser->id,
            'activity_type' => 'email_conversation', 'outcome' => 'no_response', 'occurred_at' => now('UTC'), 'source' => 'partner_reported',
        ]);
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->get(route('platform.sales.operations.index', [
            'partner_id' => $firstPartner->id, 'city' => 'Makati City', 'status' => 'contacted', 'activity_type' => 'phone_call', 'outcome' => 'interested',
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Sales/Operations')
            ->where('metrics.registered_leads', 1)
            ->where('metrics.activities_recorded', 1)
            ->where('metrics.activated_venues', 1)
            ->where('partner_performance.0.id', $firstPartner->id));

        $this->actingAs($firstUser)->get(route('platform.sales.operations.index'))->assertForbidden();
    }

    public function test_private_payout_evidence_is_append_only_and_only_visible_to_the_correct_partner(): void
    {
        Storage::fake('local');
        [$partnerUser, $partner] = $this->partner('A');
        [$otherUser, ] = $this->partner('B');
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->payout($partner);

        $this->actingAs($admin)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('transfer-proof.pdf', 42, 'application/pdf'),
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('transfer-proof.jpg', 42, 'image/jpeg'),
        ])->assertRedirect();

        $evidence = PartnerPayoutEvidence::query()->firstOrFail();
        Storage::disk('local')->assertExists($evidence->path);
        $this->assertStringStartsWith('sales-partner-payout-evidence/'.$payout->id.'/', $evidence->path);
        $this->assertStringNotContainsString('transfer-proof', $evidence->path);
        $this->assertDatabaseCount('partner_payout_evidence', 2);
        $this->assertDatabaseCount('partner_audit_events', 2);
        $this->expectException(LogicException::class);
        $evidence->update(['original_name' => 'changed.pdf']);
    }

    public function test_evidence_rejects_invalid_files_and_non_administrators_cannot_upload_or_download(): void
    {
        Storage::fake('local');
        [$partnerUser, $partner] = $this->partner('A');
        $ordinaryUser = User::factory()->create();
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->payout($partner);

        $this->actingAs($admin)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('not-a-receipt.txt', 8, 'text/plain'),
        ])->assertSessionHasErrors('evidence');
        $this->actingAs($admin)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('too-large.pdf', 10_241, 'application/pdf'),
        ])->assertSessionHasErrors('evidence');
        $this->assertDatabaseCount('partner_payout_evidence', 0);

        $this->actingAs($partnerUser)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('receipt.pdf', 8, 'application/pdf'),
        ])->assertForbidden();

        $this->actingAs($admin)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('receipt.pdf', 8, 'application/pdf'),
        ])->assertRedirect();
        $evidence = PartnerPayoutEvidence::query()->sole();

        $this->actingAs($ordinaryUser)->get(route('platform.sales.payouts.evidence.download', [$payout, $evidence]))->assertForbidden();
        $this->actingAs($partnerUser)->get(route('partner.payouts.evidence.download', [$payout, $evidence]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_evidence_storage_is_removed_when_database_or_audit_persistence_fails(): void
    {
        Storage::fake('local');
        [, $partner] = $this->partner('A');
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->payout($partner);
        $this->mock(PartnerAudit::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Simulated audit write failure.'));
        });

        $this->actingAs($admin)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('receipt.pdf', 8, 'application/pdf'),
        ])->assertStatus(500);

        $this->assertDatabaseCount('partner_payout_evidence', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_partner_statement_and_private_evidence_download_do_not_expose_another_partners_payout(): void
    {
        Storage::fake('local');
        [$partnerUser, $partner] = $this->partner('A');
        [$otherUser, ] = $this->partner('B');
        $admin = User::factory()->platformAdmin()->create();
        $payout = $this->payout($partner, PartnerPayoutStatus::Paid);
        $entry = CommissionEntry::factory()->for($partner, 'partner')->create([
            'partner_payout_id' => $payout->id, 'amount' => '250.00', 'status' => CommissionEntryStatus::Paid,
        ]);
        $this->actingAs($admin)->post(route('platform.sales.payouts.evidence.store', $payout), [
            'evidence' => UploadedFile::fake()->create('receipt.png', 10, 'image/png'),
        ])->assertRedirect();
        $evidence = PartnerPayoutEvidence::query()->sole();

        $this->actingAs($partnerUser)->get(route('partner.statements.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Partner/Statements/Index')
                ->where('summary.paid_entries', '250.00')
                ->where('summary.paid_payouts', '250.00')
                ->has('payouts.0.evidence', 1));
        $this->actingAs($partnerUser)->get(route('partner.payouts.evidence.download', [$payout, $evidence]))->assertOk();
        $this->actingAs($otherUser)->get(route('partner.payouts.evidence.download', [$payout, $evidence]))->assertNotFound();
        $this->assertSame('paid', $payout->fresh()->status->value);
        $this->assertSame('250.00', $entry->fresh()->amount);
    }

    public function test_statement_separates_pending_available_reserved_paid_and_reversed_ledger_amounts(): void
    {
        [$partnerUser, $partner] = $this->partner('A');
        $reservedPayout = $this->payout($partner, PartnerPayoutStatus::Approved);
        $paidPayout = $this->payout($partner, PartnerPayoutStatus::Paid);
        $this->entry($partner, CommissionEntryStatus::Pending, '50.00');
        $this->entry($partner, CommissionEntryStatus::Available, '75.00');
        $this->entry($partner, CommissionEntryStatus::Available, '90.00', $reservedPayout);
        $this->entry($partner, CommissionEntryStatus::Paid, '250.00', $paidPayout);
        $this->entry($partner, CommissionEntryStatus::Reversed, '25.00');

        $this->actingAs($partnerUser)->get(route('partner.statements.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary.pending', '50.00')
                ->where('summary.available', '75.00')
                ->where('summary.reserved', '90.00')
                ->where('summary.paid_entries', '250.00')
                ->where('summary.reversed', '25.00')
                ->where('summary.paid_payouts', '250.00'));
    }

    public function test_operations_reporting_uses_manila_day_boundaries_and_handles_an_empty_cohort(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Asia/Manila'));
        [, $partner] = $this->partner('A');
        $inside = SalesLead::factory()->for($partner, 'partner')->create(['city' => 'Makati City']);
        $outside = SalesLead::factory()->for($partner, 'partner')->create(['city' => 'Makati City']);
        $inside->forceFill(['created_at' => CarbonImmutable::parse('2026-12-12 16:00:00', 'UTC')])->saveQuietly();
        $outside->forceFill(['created_at' => CarbonImmutable::parse('2026-12-12 15:59:59', 'UTC')])->saveQuietly();
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->get(route('platform.sales.operations.index', ['from' => '2026-12-13', 'until' => '2026-12-13']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('metrics.registered_leads', 1)
                ->where('metrics.conversion_rate', 0));
        $this->actingAs($admin)->get(route('platform.sales.operations.index', ['from' => '2026-12-14', 'until' => '2026-12-14']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('metrics.registered_leads', 0)
                ->where('metrics.conversion_rate', null));
    }

    /** @return array{User, SalesPartnerProfile} */
    private function partner(string $suffix): array
    {
        $user = User::factory()->create(['email' => "p1-reporting-{$suffix}@finacourt.test"]);
        $partner = SalesPartnerProfile::factory()->for($user)->create();

        return [$user, $partner];
    }

    private function payout(SalesPartnerProfile $partner, PartnerPayoutStatus $status = PartnerPayoutStatus::Approved): PartnerPayout
    {
        return PartnerPayout::query()->create([
            'sales_partner_profile_id' => $partner->id,
            'period_started_at' => now('UTC')->subDays(7)->toDateString(),
            'period_ended_at' => now('UTC')->toDateString(),
            'amount' => '250.00', 'currency' => 'PHP', 'status' => $status,
            'paid_at' => $status === PartnerPayoutStatus::Paid ? now('UTC') : null,
            'payment_reference' => $status === PartnerPayoutStatus::Paid ? 'P1-TEST-PAID-'.uniqid() : null,
        ]);
    }

    private function entry(
        SalesPartnerProfile $partner,
        CommissionEntryStatus $status,
        string $amount,
        ?PartnerPayout $payout = null,
    ): CommissionEntry {
        return CommissionEntry::factory()->for($partner, 'partner')->create([
            'amount' => $amount,
            'status' => $status,
            'partner_payout_id' => $payout?->id,
        ]);
    }
}
