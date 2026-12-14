<?php

namespace Tests\Feature;

use App\Enums\SalesPartnerApplicationStatus;
use App\Enums\SalesPartnerStatus;
use App\Mail\SalesPartnerApplicationMail;
use App\Models\CommissionEntry;
use App\Models\Membership;
use App\Models\SalesPartnerApplication;
use App\Models\SalesPartnerApplicationEvent;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use App\SalesPartners\RecruitmentApplicationManager;
use App\SalesPartners\RecruitmentEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SalesPartnerRecruitmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_recruitment_is_closed_by_default_and_does_not_expose_the_form(): void
    {
        $this->get(route('sales-partners.index'))->assertOk()->assertSee('Applications are not open');
        $this->get(route('sales-partners.apply'))->assertNotFound();
    }

    public function test_submission_normalizes_contact_details_queues_verification_and_hides_duplicate_identity(): void
    {
        Mail::fake();
        $this->openRecruitment();
        $payload = $this->payload(['email' => '  REP@Example.COM ', 'mobile_number' => '0917-123-4567']);

        $this->post(route('sales-partners.apply.store'), $payload)
            ->assertRedirect(route('sales-partners.apply'))
            ->assertSessionHas('status');

        $application = SalesPartnerApplication::query()->sole();
        $this->assertSame('rep@example.com', $application->email);
        $this->assertSame('+639171234567', $application->mobile_number);
        $this->assertSame(SalesPartnerApplicationStatus::PendingVerification, $application->status);
        $this->assertDatabaseHas('sales_partner_application_events', ['sales_partner_application_id' => $application->id, 'action' => 'application.submitted']);
        Mail::assertQueued(SalesPartnerApplicationMail::class, fn ($mail) => $mail->hasTo('rep@example.com'));

        $this->post(route('sales-partners.apply.store'), $payload)
            ->assertRedirect(route('sales-partners.apply'))
            ->assertSessionHas('status', 'If this application can proceed, a verification email has been sent.');
        $this->assertDatabaseCount('sales_partner_applications', 1);
    }

    public function test_verification_is_single_use_and_moves_an_application_to_review(): void
    {
        Mail::fake();
        $application = $this->application(['status' => SalesPartnerApplicationStatus::PendingVerification]);
        $token = 'verify-token';
        $application->update([
            'email_verification_token_hash' => hash('sha256', $token),
            'email_verification_expires_at' => now('UTC')->addHour(),
        ]);

        $response = $this->get(route('sales-partners.verify', $token));
        $response->assertRedirect();
        $this->assertSame(SalesPartnerApplicationStatus::PendingReview, $application->refresh()->status);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Pending review');
        $this->get(route('sales-partners.verify', $token))->assertNotFound();
        $this->assertDatabaseHas('sales_partner_application_events', ['sales_partner_application_id' => $application->id, 'action' => 'application.email_verified']);
    }

    public function test_status_links_are_private_expire_and_can_safely_withdraw_a_pending_application(): void
    {
        Mail::fake();
        $application = $this->application(['status' => SalesPartnerApplicationStatus::PendingVerification]);
        $verify = 'verify-status-token';
        $application->update(['email_verification_token_hash' => hash('sha256', $verify), 'email_verification_expires_at' => now('UTC')->addHour()]);

        $result = app(RecruitmentApplicationManager::class)->verify($verify);
        $this->get(route('sales-partners.status', $result['statusToken']))->assertOk()->assertSee('Pending review');
        $this->post(route('sales-partners.status.withdraw', $result['statusToken']))->assertRedirect();
        $this->assertSame(SalesPartnerApplicationStatus::Withdrawn, $application->refresh()->status);
        $this->assertNull($application->active_email_key);
        $this->assertDatabaseHas('sales_partner_application_events', ['sales_partner_application_id' => $application->id, 'action' => 'application.withdrawn']);

        $expired = $this->application(['status' => SalesPartnerApplicationStatus::PendingReview, 'status_token_hash' => hash('sha256', 'expired-status'), 'status_expires_at' => now('UTC')->subSecond()]);
        $this->get(route('sales-partners.status', 'expired-status'))->assertGone();
    }

    public function test_status_link_request_never_discloses_whether_an_application_exists(): void
    {
        Mail::fake();
        $this->post(route('sales-partners.status-request.send'), ['email' => 'missing@example.com'])
            ->assertRedirect()
            ->assertSessionHas('status', 'If an eligible application exists, we sent a private status link to that email address.');

        $application = $this->application(['status' => SalesPartnerApplicationStatus::PendingReview, 'email_verified_at' => now('UTC')]);
        $this->post(route('sales-partners.status-request.send'), ['email' => $application->email])->assertRedirect();
        $this->assertNotNull($application->refresh()->status_token_hash);
        Mail::assertQueued(SalesPartnerApplicationMail::class, fn ($mail) => $mail->hasTo($application->email));
    }

    public function test_approval_reserves_capacity_and_expired_approval_no_longer_consumes_it(): void
    {
        Mail::fake();
        $admin = User::factory()->platformAdmin()->create();
        $this->openRecruitment(['max_active_partners' => 1]);
        $application = $this->application(['status' => SalesPartnerApplicationStatus::PendingReview, 'email_verified_at' => now('UTC')]);

        app(RecruitmentApplicationManager::class)->approve($application, $admin, 'Approved after reference check.');
        $application->refresh();
        $this->assertSame(SalesPartnerApplicationStatus::Approved, $application->status);
        $this->assertNotNull($application->activation_token_hash);
        $this->assertSame(1, app(RecruitmentEligibility::class)->usedCapacity());
        Mail::assertQueued(SalesPartnerApplicationMail::class, fn ($mail) => $mail->hasTo($application->email));

        $application->update(['activation_expires_at' => now('UTC')->subMinute()]);
        $this->assertSame(0, app(RecruitmentEligibility::class)->usedCapacity());
    }

    public function test_activation_creates_exactly_one_partner_profile_and_never_creates_commissions(): void
    {
        Mail::fake();
        $admin = User::factory()->platformAdmin()->create();
        $token = 'activate-token';
        $application = $this->application([
            'status' => SalesPartnerApplicationStatus::Approved,
            'email_verified_at' => now('UTC'),
            'reviewed_by_user_id' => $admin->id,
            'activation_token_hash' => hash('sha256', $token),
            'activation_expires_at' => now('UTC')->addDay(),
        ]);

        $profile = app(RecruitmentApplicationManager::class)->activate($token, ['password' => 'a-secure-password']);
        $application->refresh();
        $this->assertSame(SalesPartnerApplicationStatus::Activated, $application->status);
        $this->assertSame($profile->id, $application->sales_partner_profile_id);
        $this->assertNotNull($application->partnerProfile);
        $this->assertTrue($application->partnerProfile->is($profile));
        $this->assertDatabaseCount('sales_partner_profiles', 1);
        $this->assertDatabaseCount('commission_entries', 0);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(RecruitmentApplicationManager::class)->activate($token, ['password' => 'another-secure-password']);
    }

    public function test_existing_player_can_become_partner_only_with_current_password_without_overwrite_while_owner_and_admin_are_refused(): void
    {
        Mail::fake();
        $admin = User::factory()->platformAdmin()->create();
        $player = User::factory()->create(['email' => 'player@example.com', 'password' => 'old-password-123']);
        $token = 'player-token';
        $application = $this->application([
            'email' => $player->email, 'normalized_email' => $player->email, 'active_email_key' => $player->email,
            'status' => SalesPartnerApplicationStatus::Approved, 'email_verified_at' => now('UTC'), 'reviewed_by_user_id' => $admin->id,
            'activation_token_hash' => hash('sha256', $token), 'activation_expires_at' => now('UTC')->addDay(),
        ]);

        // Existing-player activation page must prompt for current password, not a new password.
        $this->get(route('sales-partners.activate.show', $token))
            ->assertOk()
            ->assertSee('Current account password')
            ->assertDontSee('Set a password');

        // Activation token alone or with wrong password must never activate or authenticate the existing player.
        $this->from(route('sales-partners.activate.show', $token))
            ->post(route('sales-partners.activate.store', $token), ['current_password' => 'wrong-password'])
            ->assertRedirect(route('sales-partners.activate.show', $token))
            ->assertSessionHasErrors('current_password');
        $this->assertGuest();
        $this->assertFalse($player->refresh()->salesPartnerProfile()->exists());
        $this->assertTrue(Hash::check('old-password-123', $player->password));

        // Service call without valid current_password is also refused.
        try {
            app(RecruitmentApplicationManager::class)->activate($token, ['password' => 'new-password-that-must-not-replace']);
            $this->fail('Existing-player activation must require current_password verification.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('current_password', $exception->errors());
        }

        // Valid current password activates without overwriting existing password and creates no commission.
        $this->post(route('sales-partners.activate.store', $token), ['current_password' => 'old-password-123'])
            ->assertRedirect(route('partner.dashboard'));
        $this->assertAuthenticatedAs($player);
        $this->assertTrue($player->refresh()->salesPartnerProfile()->exists());
        $this->assertTrue(Hash::check('old-password-123', $player->password));
        $this->assertTrue($application->refresh()->partnerProfile->is($player->salesPartnerProfile));
        $this->assertSame(0, CommissionEntry::query()->count());

        // Replay of the used activation link is refused.
        $this->get(route('sales-partners.activate.show', $token))->assertNotFound();

        // Owner and platform-admin accounts cannot be approved or activated as sales partners.
        $owner = User::factory()->create(['email' => 'owner@example.com', 'password' => 'owner-password-123']);
        Membership::factory()->owner()->for($owner)->create();
        $blockedOwner = $this->application(['email' => $owner->email, 'normalized_email' => $owner->email, 'active_email_key' => $owner->email, 'email_verified_at' => now('UTC'), 'status' => SalesPartnerApplicationStatus::PendingReview]);
        try {
            app(RecruitmentApplicationManager::class)->approve($blockedOwner, $admin);
            $this->fail('Owner account must not be approved as a sales partner.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application', $exception->errors());
        }

        $blockedAdmin = $this->application(['email' => $admin->email, 'normalized_email' => $admin->email, 'active_email_key' => $admin->email, 'email_verified_at' => now('UTC'), 'status' => SalesPartnerApplicationStatus::PendingReview]);
        try {
            app(RecruitmentApplicationManager::class)->approve($blockedAdmin, $admin);
            $this->fail('Platform admin account must not be approved as a sales partner.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application', $exception->errors());
        }
    }

    public function test_platform_application_pages_are_authorized_and_write_auditable_review_events(): void
    {
        $application = $this->application(['status' => SalesPartnerApplicationStatus::PendingReview, 'email_verified_at' => now('UTC')]);
        $regularUser = User::factory()->create();

        // Unauthenticated visitors are redirected from protected admin routes.
        $this->get(route('platform.sales.applications.index'))->assertRedirect(route('login'));
        $this->get(route('platform.sales.recruitment-settings.edit'))->assertRedirect(route('login'));

        // Authenticated non-admin users receive 403 across applications and recruitment settings.
        $this->actingAs($regularUser)->get(route('platform.sales.applications.index'))->assertForbidden();
        $this->actingAs($regularUser)->get(route('platform.sales.applications.show', $application))->assertForbidden();
        $this->actingAs($regularUser)->post(route('platform.sales.applications.review', $application), ['note' => 'Unauthorized'])->assertForbidden();
        $this->actingAs($regularUser)->post(route('platform.sales.applications.approve', $application))->assertForbidden();
        $this->actingAs($regularUser)->post(route('platform.sales.applications.reject', $application), ['note' => 'Unauthorized reject'])->assertForbidden();
        $this->actingAs($regularUser)->post(route('platform.sales.applications.resend-verification', $application))->assertForbidden();
        $this->actingAs($regularUser)->post(route('platform.sales.applications.resend-activation', $application))->assertForbidden();
        $this->actingAs($regularUser)->get(route('platform.sales.recruitment-settings.edit'))->assertForbidden();
        $this->actingAs($regularUser)->put(route('platform.sales.recruitment-settings.update'), [
            'public_recruitment_enabled' => true,
            'auto_close_at_verified_venues' => false,
            'verified_venue_threshold' => 50,
        ])->assertForbidden();

        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->get(route('platform.sales.applications.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Platform/Sales/Applications'));
        $this->actingAs($admin)->post(route('platform.sales.applications.review', $application), ['note' => 'Checking territory coverage.'])->assertRedirect();
        $this->assertSame(SalesPartnerApplicationStatus::UnderReview, $application->refresh()->status);
        $this->assertSame('Checking territory coverage.', $application->review_note);
        $event = SalesPartnerApplicationEvent::query()
            ->where('sales_partner_application_id', $application->id)
            ->where('action', 'application.under_review')
            ->sole();
        $this->assertSame(['note' => 'Checking territory coverage.'], $event->metadata);
    }

    public function test_capacity_prevents_another_admin_approval(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $this->openRecruitment(['max_active_partners' => 1]);
        SalesPartnerProfile::factory()->create();
        $application = $this->application(['status' => SalesPartnerApplicationStatus::PendingReview, 'email_verified_at' => now('UTC')]);

        $this->expectException(ValidationException::class);
        app(RecruitmentApplicationManager::class)->approve($application, $admin);
    }

    public function test_pending_and_rejected_applicants_cannot_access_partner_routes(): void
    {
        $pendingPlayer = User::factory()->create(['email' => 'pending.applicant@example.com']);
        $this->application([
            'email' => $pendingPlayer->email,
            'normalized_email' => $pendingPlayer->email,
            'active_email_key' => $pendingPlayer->email,
            'status' => SalesPartnerApplicationStatus::PendingReview,
            'email_verified_at' => now('UTC'),
        ]);

        $this->actingAs($pendingPlayer)->get(route('partner.dashboard'))->assertForbidden();
        $this->actingAs($pendingPlayer)->get(route('partner.tasks.index'))->assertForbidden();
        $this->actingAs($pendingPlayer)->get(route('partner.statements.index'))->assertForbidden();

        $rejectedPlayer = User::factory()->create(['email' => 'rejected.applicant@example.com']);
        $this->application([
            'email' => $rejectedPlayer->email,
            'normalized_email' => $rejectedPlayer->email,
            'active_email_key' => null,
            'status' => SalesPartnerApplicationStatus::Rejected,
            'rejected_at' => now('UTC'),
        ]);

        $this->actingAs($rejectedPlayer)->get(route('partner.dashboard'))->assertForbidden();
        $this->actingAs($rejectedPlayer)->get(route('partner.tasks.index'))->assertForbidden();
        $this->actingAs($rejectedPlayer)->get(route('partner.statements.index'))->assertForbidden();
    }

    public function test_rejected_application_clears_obsolete_tokens_and_cannot_activate_previously_issued_token(): void
    {
        Mail::fake();
        $admin = User::factory()->platformAdmin()->create();
        $activationToken = 'issued-before-rejection-token';
        $statusToken = 'status-still-readable-token';
        $application = $this->application([
            'status' => SalesPartnerApplicationStatus::Approved,
            'email_verified_at' => now('UTC'),
            'approved_at' => now('UTC'),
            'capacity_reserved_at' => now('UTC'),
            'email_verification_token_hash' => hash('sha256', 'stale-verify-token'),
            'email_verification_expires_at' => now('UTC')->addHours(12),
            'activation_token_hash' => hash('sha256', $activationToken),
            'activation_expires_at' => now('UTC')->addDays(7),
            'status_token_hash' => hash('sha256', $statusToken),
            'status_expires_at' => now('UTC')->addDays(30),
        ]);

        app(RecruitmentApplicationManager::class)->reject($application, $admin, 'Territory reference check failed.');
        $application->refresh();

        $this->assertSame(SalesPartnerApplicationStatus::Rejected, $application->status);
        $this->assertNull($application->active_email_key);
        $this->assertNull($application->capacity_reserved_at);
        $this->assertNull($application->activation_token_hash);
        $this->assertNull($application->activation_expires_at);
        $this->assertNull($application->email_verification_token_hash);
        $this->assertNull($application->email_verification_expires_at);
        $this->assertNotNull($application->status_token_hash);

        // Private status link still shows rejected status, while previously issued activation token is dead.
        $this->get(route('sales-partners.status', $statusToken))->assertOk()->assertSee('Not approved');
        $this->get(route('sales-partners.activate.show', $activationToken))->assertNotFound();
        $this->post(route('sales-partners.activate.store', $activationToken), [
            'password' => 'a-strong-password-123',
            'password_confirmation' => 'a-strong-password-123',
        ])->assertNotFound();
        $this->assertDatabaseCount('sales_partner_profiles', 0);
        $this->assertDatabaseHas('sales_partner_application_events', [
            'sales_partner_application_id' => $application->id,
            'action' => 'application.rejected',
        ]);
    }

    public function test_expired_activation_token_is_refused_via_http_and_service(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $expiredToken = 'expired-activation-token';
        $this->application([
            'status' => SalesPartnerApplicationStatus::Approved,
            'email_verified_at' => now('UTC'),
            'reviewed_by_user_id' => $admin->id,
            'activation_token_hash' => hash('sha256', $expiredToken),
            'activation_expires_at' => now('UTC')->subMinute(),
        ]);

        $this->get(route('sales-partners.activate.show', $expiredToken))->assertGone();
        $this->post(route('sales-partners.activate.store', $expiredToken), [
            'password' => 'a-strong-password-123',
            'password_confirmation' => 'a-strong-password-123',
        ])->assertGone();

        try {
            app(RecruitmentApplicationManager::class)->activate($expiredToken, ['password' => 'a-strong-password-123']);
            $this->fail('Expired activation token must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('token', $exception->errors());
        }

        $this->assertDatabaseCount('sales_partner_profiles', 0);
        $this->assertDatabaseCount('commission_entries', 0);
    }

    public function test_suspended_sales_partner_cannot_bypass_suspension_through_recruitment_or_activation(): void
    {
        Mail::fake();
        $this->openRecruitment();
        $admin = User::factory()->platformAdmin()->create();
        $suspendedUser = User::factory()->create(['email' => 'suspended@example.com', 'password' => 'suspended-pass-123']);
        SalesPartnerProfile::factory()->for($suspendedUser)->create([
            'status' => SalesPartnerStatus::Suspended,
            'suspended_at' => now('UTC'),
            'suspension_reason' => 'Policy breach',
        ]);

        // Public submission returns non-enumerating status and creates no application.
        $this->post(route('sales-partners.apply.store'), $this->payload(['email' => $suspendedUser->email]))
            ->assertRedirect(route('sales-partners.apply'))
            ->assertSessionHas('status', 'If this application can proceed, a verification email has been sent.');
        $this->assertDatabaseCount('sales_partner_applications', 0);

        // Even if an application record existed before suspension, approve and activate both block it.
        $staleToken = 'suspended-partner-stale-token';
        $existingApp = $this->application([
            'email' => $suspendedUser->email,
            'normalized_email' => $suspendedUser->email,
            'active_email_key' => $suspendedUser->email,
            'status' => SalesPartnerApplicationStatus::PendingReview,
            'email_verified_at' => now('UTC'),
        ]);
        try {
            app(RecruitmentApplicationManager::class)->approve($existingApp, $admin);
            $this->fail('Suspended partner must not be approved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application', $exception->errors());
        }

        $existingApp->update([
            'status' => SalesPartnerApplicationStatus::Approved,
            'reviewed_by_user_id' => $admin->id,
            'activation_token_hash' => hash('sha256', $staleToken),
            'activation_expires_at' => now('UTC')->addDay(),
        ]);
        try {
            app(RecruitmentApplicationManager::class)->activate($staleToken, ['current_password' => 'suspended-pass-123']);
            $this->fail('Suspended partner must not activate a duplicate profile.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
        $this->assertDatabaseCount('sales_partner_profiles', 1);
    }

    public function test_existing_partners_remain_operational_when_public_recruitment_is_closed(): void
    {
        // Recruitment is closed by default.
        $this->assertFalse(app(RecruitmentEligibility::class)->publicState()['open']);

        $partnerUser = User::factory()->create();
        SalesPartnerProfile::factory()->for($partnerUser)->create(['status' => SalesPartnerStatus::Active]);

        $this->actingAs($partnerUser)->get(route('partner.dashboard'))->assertOk();
        $this->actingAs($partnerUser)->get(route('partner.tasks.index'))->assertOk();
        $this->actingAs($partnerUser)->get(route('partner.statements.index'))->assertOk();
    }

    public function test_public_application_and_activation_forms_render_visible_validation_feedback(): void
    {
        $this->openRecruitment();

        // Submitting too-short reason and missing consents shows visible errors on public form.
        $response = $this->followingRedirects()
            ->from(route('sales-partners.apply'))
            ->post(route('sales-partners.apply.store'), $this->payload([
                'reason' => 'Too short',
                'terms' => '',
                'privacy' => '',
            ]));
        $response->assertOk()
            ->assertSee('Please review the highlighted fields before submitting.')
            ->assertSee('The reason field must be at least 30 characters.');

        // New-user activation form renders visible validation feedback on weak/mismatched password.
        $admin = User::factory()->platformAdmin()->create();
        $token = 'new-user-validation-token';
        $this->application([
            'status' => SalesPartnerApplicationStatus::Approved,
            'email_verified_at' => now('UTC'),
            'reviewed_by_user_id' => $admin->id,
            'activation_token_hash' => hash('sha256', $token),
            'activation_expires_at' => now('UTC')->addDay(),
        ]);

        $activationResponse = $this->followingRedirects()
            ->from(route('sales-partners.activate.show', $token))
            ->post(route('sales-partners.activate.store', $token), [
                'password' => 'short',
                'password_confirmation' => 'mismatch',
            ]);
        $activationResponse->assertOk()
            ->assertSee('Unable to complete activation')
            ->assertSee('The password field must be at least 12 characters.');
    }

    public function test_submission_notifies_platform_administrators_by_email_without_leaking_tokens_or_duplicating(): void
    {
        Mail::fake();
        $this->openRecruitment();
        $platformOwner = User::factory()->platformAdmin()->create(['email' => 'owner.admin@example.com']);
        $regularUser = User::factory()->create(['email' => 'regular.player@example.com']);
        $payload = $this->payload(['email' => 'new.applicant@example.com']);

        $this->post(route('sales-partners.apply.store'), $payload)
            ->assertRedirect(route('sales-partners.apply'))
            ->assertSessionHas('status');

        $application = SalesPartnerApplication::query()->sole();

        Mail::assertQueued(SalesPartnerApplicationMail::class, fn (SalesPartnerApplicationMail $mail) => $mail->hasTo($platformOwner->email)
            && str_contains($mail->mailContent['subject'], 'Ava Applicant')
            && $mail->mailContent['action_url'] === route('platform.sales.applications.show', $application)
            && ! str_contains((string) $mail->mailContent['action_url'], 'verify'));

        Mail::assertNotQueued(SalesPartnerApplicationMail::class, fn (SalesPartnerApplicationMail $mail) => $mail->hasTo($regularUser->email));

        // Duplicate submission must not notify platform administrators a second time.
        $this->post(route('sales-partners.apply.store'), $payload)
            ->assertRedirect(route('sales-partners.apply'));

        $adminMailCount = Mail::queued(SalesPartnerApplicationMail::class, fn (SalesPartnerApplicationMail $mail) => $mail->hasTo($platformOwner->email))->count();
        $this->assertSame(1, $adminMailCount);
    }

    /** @param array<string, mixed> $overrides */
    private function openRecruitment(array $overrides = []): void
    {
        app(RecruitmentEligibility::class)->settings()->update([
            'public_recruitment_enabled' => true,
            'auto_close_at_verified_venues' => false,
            ...$overrides,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function application(array $overrides = []): SalesPartnerApplication
    {
        $email = $overrides['email'] ?? 'applicant'.fake()->unique()->numberBetween(1000, 9999).'@example.com';
        return SalesPartnerApplication::query()->create([
            'public_id' => (string) \Illuminate\Support\Str::ulid(),
            'first_name' => 'Ava', 'last_name' => 'Applicant', 'email' => $email, 'normalized_email' => $overrides['normalized_email'] ?? $email,
            'active_email_key' => $overrides['active_email_key'] ?? $email, 'mobile_number' => '+639171234567',
            'province' => 'Metro Manila', 'city' => 'Makati', 'territory' => 'Metro Manila',
            'reason' => 'I have longstanding relationships with local venue operators and can introduce FinACourt responsibly.',
            'terms_version' => 'sales-partner-v1', 'privacy_version' => '2026-01-01', 'terms_accepted_at' => now('UTC'),
            'status' => SalesPartnerApplicationStatus::PendingVerification,
            ...$overrides,
        ]);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return [
            'first_name' => 'Ava', 'last_name' => 'Applicant', 'email' => 'ava@example.com', 'mobile_number' => '09171234567',
            'province' => 'Metro Manila', 'city' => 'Makati', 'territory' => 'Metro Manila',
            'reason' => 'I have longstanding relationships with local venue operators and can introduce FinACourt responsibly.',
            'terms' => '1', 'privacy' => '1',
            ...$overrides,
        ];
    }
}
