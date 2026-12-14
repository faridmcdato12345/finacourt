<?php

namespace App\SalesPartners;

use App\Enums\SalesPartnerApplicationStatus;
use App\Enums\SalesPartnerStatus;
use App\Mail\SalesPartnerApplicationMail;
use App\Models\SalesPartnerApplication;
use App\Models\SalesPartnerApplicationEvent;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RecruitmentApplicationManager
{
    public function __construct(private readonly RecruitmentEligibility $eligibility, private readonly ManageSalesPartner $partners) {}

    /** @param array<string, mixed> $input */
    public function submit(array $input): SalesPartnerApplication
    {
        $this->eligibility->assertPubliclyOpen();
        $email = $this->normalizeEmail((string) $input['email']);
        $mobile = $this->normalizeMobile((string) $input['mobile_number']);

        return DB::transaction(function () use ($input, $email, $mobile): SalesPartnerApplication {
            // A lockable settings row serializes submissions against an admin
            // approval that may consume the final partner-capacity reservation.
            $settings = $this->eligibility->settings(lock: true);
            abort_unless($this->eligibility->publicState($settings)['open'], 404);

            if (SalesPartnerProfile::query()->whereHas('user', fn ($query) => $query->where('email', $email))->exists()) {
                throw ValidationException::withMessages(['email' => 'We cannot accept another application for this email right now.']);
            }
            if (SalesPartnerApplication::query()->where('active_email_key', $email)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['email' => 'We cannot accept another application for this email right now.']);
            }

            $token = Str::random(64);
            $application = SalesPartnerApplication::query()->create([
                ...$input,
                'public_id' => (string) Str::ulid(),
                'email' => $email,
                'normalized_email' => $email,
                'active_email_key' => $email,
                'mobile_number' => $mobile,
                'status' => SalesPartnerApplicationStatus::PendingVerification,
                'terms_version' => 'sales-partner-v1',
                'privacy_version' => (string) config('legal.effective_date'),
                'terms_accepted_at' => now('UTC'),
                'email_verification_token_hash' => hash('sha256', $token),
                'email_verification_expires_at' => now('UTC')->addHours(24),
                'email_verification_sent_at' => now('UTC'),
            ]);
            $this->event($application, 'application.submitted');
            $this->queueVerification($application, $token);
            $this->notifyPlatformAdministratorsOfSubmission($application);

            return $application;
        }, 5);
    }

    /** @return array{application: SalesPartnerApplication, statusToken: string} */
    public function verify(string $token): array
    {
        return DB::transaction(function () use ($token): array {
            $application = $this->byEmailToken($token, true);
            if ($application->status !== SalesPartnerApplicationStatus::PendingVerification || $application->email_verification_expires_at?->isPast()) {
                throw ValidationException::withMessages(['token' => 'This verification link is no longer valid.']);
            }
            $statusToken = Str::random(64);
            $application->update([
                'status' => SalesPartnerApplicationStatus::PendingReview,
                'email_verified_at' => now('UTC'),
                'email_verification_token_hash' => null,
                'email_verification_expires_at' => null,
                'status_token_hash' => hash('sha256', $statusToken),
                'status_expires_at' => now('UTC')->addDays(30),
                'status_sent_at' => now('UTC'),
            ]);
            $this->event($application, 'application.email_verified');
            $this->queue($application, 'Application received', 'Your email is verified. FinACourt will review your application before any partner account is created.', $this->statusUrl($statusToken), 'Check application status');

            return ['application' => $application->refresh(), 'statusToken' => $statusToken];
        }, 5);
    }

    public function status(string $token): SalesPartnerApplication
    {
        $application = SalesPartnerApplication::query()
            ->where('status_token_hash', hash('sha256', $token))
            ->firstOrFail();

        if ($application->status_expires_at?->isPast()) {
            abort(410, 'This application status link has expired. Request a new link by email.');
        }

        return $application;
    }

    public function resendStatusLink(string $email): void
    {
        DB::transaction(function () use ($email): void {
            $application = SalesPartnerApplication::query()
                ->where('normalized_email', $this->normalizeEmail($email))
                ->latest('id')
                ->lockForUpdate()
                ->first();
            if ($application === null || $application->status === SalesPartnerApplicationStatus::PendingVerification) {
                return;
            }
            if ($application->status_sent_at?->gt(now('UTC')->subMinutes(10))) {
                return;
            }
            $token = Str::random(64);
            $application->update([
                'status_token_hash' => hash('sha256', $token),
                'status_expires_at' => now('UTC')->addDays(30),
                'status_sent_at' => now('UTC'),
            ]);
            $this->event($application, 'application.status_link_resent');
            $this->queue($application, 'Your FinACourt Sales Partner application status', 'Use this private link to check the current state of your application.', $this->statusUrl($token), 'Check application status');
        }, 5);
    }

    public function withdraw(string $token): SalesPartnerApplication
    {
        return DB::transaction(function () use ($token): SalesPartnerApplication {
            $application = SalesPartnerApplication::query()
                ->where('status_token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->firstOrFail();
            if ($application->status_expires_at?->isPast()) {
                abort(410, 'This application status link has expired.');
            }
            if (in_array($application->status, [SalesPartnerApplicationStatus::Activated, SalesPartnerApplicationStatus::Rejected, SalesPartnerApplicationStatus::Withdrawn], true)) {
                throw ValidationException::withMessages(['application' => 'This application can no longer be withdrawn.']);
            }
            $application->update([
                'status' => SalesPartnerApplicationStatus::Withdrawn,
                'withdrawn_at' => now('UTC'),
                'active_email_key' => null,
                'capacity_reserved_at' => null,
                'activation_token_hash' => null,
                'activation_expires_at' => null,
            ]);
            $this->event($application, 'application.withdrawn');

            return $application->refresh();
        }, 5);
    }

    public function resendVerification(SalesPartnerApplication $application): void
    {
        DB::transaction(function () use ($application): void {
            $application = SalesPartnerApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            if ($application->status !== SalesPartnerApplicationStatus::PendingVerification) { return; }
            if ($application->email_verification_sent_at?->gt(now('UTC')->subMinutes(10))) {
                throw ValidationException::withMessages(['email' => 'Please wait before requesting another verification email.']);
            }
            $token = Str::random(64);
            $application->update([
                'email_verification_token_hash' => hash('sha256', $token),
                'email_verification_expires_at' => now('UTC')->addHours(24),
                'email_verification_sent_at' => now('UTC'),
            ]);
            $this->event($application, 'application.email_verification_resent');
            $this->queueVerification($application, $token);
        }, 5);
    }

    public function markUnderReview(SalesPartnerApplication $application, User $admin, ?string $note = null): SalesPartnerApplication
    {
        return DB::transaction(function () use ($application, $admin, $note): SalesPartnerApplication {
            $application = SalesPartnerApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            if (! in_array($application->status, [SalesPartnerApplicationStatus::PendingReview, SalesPartnerApplicationStatus::UnderReview], true)) {
                throw ValidationException::withMessages(['application' => 'This application cannot be reviewed from its current status.']);
            }

            $application->update([
                'status' => SalesPartnerApplicationStatus::UnderReview,
                'reviewed_by_user_id' => $admin->getKey(),
                'review_note' => $note ?: $application->review_note,
            ]);
            $this->event($application, 'application.under_review', $admin, ['note' => $note]);

            return $application->refresh();
        }, 5);
    }

    public function approve(SalesPartnerApplication $application, User $admin, ?string $note = null): SalesPartnerApplication
    {
        return DB::transaction(function () use ($application, $admin, $note): SalesPartnerApplication {
            $settings = $this->eligibility->settings(lock: true);
            $application = SalesPartnerApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            if ($application->status !== SalesPartnerApplicationStatus::PendingReview && $application->status !== SalesPartnerApplicationStatus::UnderReview) {
                throw ValidationException::withMessages(['application' => 'This application cannot be approved from its current status.']);
            }
            if ($application->email_verified_at === null) {
                throw ValidationException::withMessages(['application' => 'The applicant must verify their email address before this application can be approved.']);
            }
            if (($ineligibilityReason = $this->accountIneligibilityReason($application)) !== null) {
                throw ValidationException::withMessages(['application' => $ineligibilityReason]);
            }
            if (! $this->eligibility->canReserveCapacity($settings)) {
                throw ValidationException::withMessages(['application' => 'Partner capacity has been reached.']);
            }
            $token = Str::random(64);
            $application->update([
                'status' => SalesPartnerApplicationStatus::Approved,
                'approved_at' => now('UTC'),
                'reviewed_by_user_id' => $admin->getKey(),
                'review_note' => $note,
                'capacity_reserved_at' => now('UTC'),
                'activation_token_hash' => hash('sha256', $token),
                'activation_expires_at' => now('UTC')->addDays(7),
                'activation_sent_at' => now('UTC'),
            ]);
            $this->event($application, 'application.approved', $admin, ['note' => $note]);
            $this->queueActivation($application, $token);
            return $application->refresh();
        }, 5);
    }

    public function reject(SalesPartnerApplication $application, User $admin, string $note): SalesPartnerApplication
    {
        return DB::transaction(function () use ($application, $admin, $note): SalesPartnerApplication {
            $application = SalesPartnerApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            if (in_array($application->status, [SalesPartnerApplicationStatus::Activated, SalesPartnerApplicationStatus::Rejected, SalesPartnerApplicationStatus::Withdrawn], true)) {
                throw ValidationException::withMessages(['application' => 'This application cannot be rejected from its current status.']);
            }
            $application->update([
                'status' => SalesPartnerApplicationStatus::Rejected,
                'rejected_at' => now('UTC'),
                'reviewed_by_user_id' => $admin->getKey(),
                'review_note' => $note,
                'active_email_key' => null,
                'capacity_reserved_at' => null,
                'email_verification_token_hash' => null,
                'email_verification_expires_at' => null,
                'activation_token_hash' => null,
                'activation_expires_at' => null,
            ]);
            $this->event($application, 'application.rejected', $admin, ['note' => $note]);
            $this->queueMessage($application, 'Sales Partner application update', 'Thank you for applying. We are unable to approve this application at this time.');
            return $application->refresh();
        }, 5);
    }

    public function resendActivation(SalesPartnerApplication $application, User $admin): void
    {
        DB::transaction(function () use ($application, $admin): void {
            $application = SalesPartnerApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            if ($application->status !== SalesPartnerApplicationStatus::Approved) {
                throw ValidationException::withMessages(['application' => 'An activation link is not available for this application.']);
            }
            if ($application->activation_sent_at?->gt(now('UTC')->subMinutes(10))) {
                throw ValidationException::withMessages(['application' => 'Please wait before sending another activation link.']);
            }

            $token = Str::random(64);
            $application->update([
                'activation_token_hash' => hash('sha256', $token),
                'activation_expires_at' => now('UTC')->addDays(7),
                'activation_sent_at' => now('UTC'),
            ]);
            $this->event($application, 'application.activation_resent', $admin);
            $this->queueActivation($application, $token);
        }, 5);
    }

    public function findPendingActivation(string $token): SalesPartnerApplication
    {
        $application = SalesPartnerApplication::query()
            ->where('activation_token_hash', hash('sha256', $token))
            ->firstOrFail();

        if ($application->status !== SalesPartnerApplicationStatus::Approved) {
            abort(404);
        }

        if ($application->activation_expires_at?->isPast()) {
            abort(410, 'This activation link has expired.');
        }

        return $application;
    }

    public function hasExistingUser(SalesPartnerApplication $application): bool
    {
        return User::query()->where('email', $application->normalized_email)->exists();
    }

    /** @param array{name?: string, password?: string, current_password?: string} $input */
    public function activate(string $token, array $input): SalesPartnerProfile
    {
        return DB::transaction(function () use ($token, $input): SalesPartnerProfile {
            $application = $this->byActivationToken($token, true);
            if ($application->status !== SalesPartnerApplicationStatus::Approved || $application->activation_expires_at?->isPast()) {
                throw ValidationException::withMessages(['token' => 'This activation link is no longer valid.']);
            }
            $user = User::query()->where('email', $application->normalized_email)->lockForUpdate()->first();
            if ($user !== null && ($user->is_platform_admin || $user->memberships()->exists() || $user->salesPartnerProfile()->exists())) {
                throw ValidationException::withMessages(['email' => 'This existing account cannot be activated as a sales partner.']);
            }
            if ($user !== null) {
                $currentPassword = $input['current_password'] ?? null;
                if (! is_string($currentPassword) || ! Hash::check($currentPassword, $user->password)) {
                    throw ValidationException::withMessages([
                        'current_password' => 'Enter your current FinACourt account password to activate your Sales Partner workspace.',
                    ]);
                }
            }
            if ($user === null) {
                $password = $input['password'] ?? null;
                if (! is_string($password) || $password === '') {
                    throw ValidationException::withMessages([
                        'password' => 'A password is required to create your Sales Partner account.',
                    ]);
                }
                $user = User::query()->create([
                    'name' => $input['name'] ?? $application->fullName(),
                    'email' => $application->normalized_email,
                    'email_verified_at' => $application->email_verified_at,
                    'password' => $password,
                ]);
            }
            $admin = $application->reviewedBy ?? User::query()->where('is_platform_admin', true)->firstOrFail();
            $profile = $this->partners->create($user, $admin);
            $application->update([
                'status' => SalesPartnerApplicationStatus::Activated,
                'user_id' => $user->getKey(), 'sales_partner_profile_id' => $profile->getKey(),
                'activated_at' => now('UTC'), 'active_email_key' => null,
                'activation_token_hash' => null, 'activation_expires_at' => null,
            ]);
            $this->event($application, 'application.activated', $user, ['partner_id' => $profile->getKey()]);
            $this->queueMessage($application, 'Welcome to FinACourt Sales Partners', 'Your account is active. You can now sign in to your partner dashboard.');
            return $profile;
        }, 5);
    }

    public function normalizeEmail(string $email): string { return Str::lower(trim($email)); }
    public function normalizeMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';
        if (str_starts_with($digits, '63')) { $digits = substr($digits, 2); }
        if (str_starts_with($digits, '0')) { $digits = substr($digits, 1); }
        return '+63'.$digits;
    }

    private function accountIneligibilityReason(SalesPartnerApplication $application): ?string
    {
        $user = User::query()->where('email', $application->normalized_email)->first();
        if ($user === null) {
            return null;
        }
        if ($user->is_platform_admin) {
            return 'This email belongs to a platform administrator account and cannot be approved as a Sales Partner.';
        }
        if ($user->memberships()->exists()) {
            return 'This email belongs to an existing court owner or tenant account and cannot be approved as a Sales Partner.';
        }
        if ($user->salesPartnerProfile()->exists()) {
            return 'This email already has a Sales Partner profile and cannot be approved again.';
        }

        return null;
    }
    private function byEmailToken(string $token, bool $lock): SalesPartnerApplication
    {
        $query = SalesPartnerApplication::query()->where('email_verification_token_hash', hash('sha256', $token));
        if ($lock) { $query->lockForUpdate(); }
        return $query->firstOrFail();
    }
    private function byActivationToken(string $token, bool $lock): SalesPartnerApplication
    {
        $query = SalesPartnerApplication::query()->where('activation_token_hash', hash('sha256', $token));
        if ($lock) { $query->lockForUpdate(); }
        return $query->firstOrFail();
    }
    private function event(SalesPartnerApplication $application, string $action, ?User $actor = null, array $metadata = []): void
    {
        SalesPartnerApplicationEvent::query()->create(['sales_partner_application_id' => $application->getKey(), 'actor_user_id' => $actor?->getKey(), 'action' => $action, 'metadata' => $metadata ?: null]);
    }
    private function notifyPlatformAdministratorsOfSubmission(SalesPartnerApplication $application): void
    {
        $administrators = User::query()
            ->where('is_platform_admin', true)
            ->whereNotNull('email')
            ->get(['id', 'name', 'email']);

        if ($administrators->isEmpty()) {
            return;
        }

        $location = collect([$application->city, $application->province])->filter()->join(', ');
        $mailContent = [
            'subject' => "New Sales Partner application: {$application->fullName()}",
            'heading' => 'New Sales Partner application received',
            'body' => "{$application->fullName()} ({$application->email}) from {$location} (territory: {$application->territory}) submitted a Sales Partner application. Email verification is still required before review and approval.",
            'action_url' => route('platform.sales.applications.show', $application),
            'action_label' => 'Review application',
        ];

        foreach ($administrators as $administrator) {
            try {
                Mail::to($administrator->email)->queue(new SalesPartnerApplicationMail($mailContent));
            } catch (\Throwable $exception) {
                Log::error('Sales partner application admin notification could not be queued.', [
                    'application_id' => $application->getKey(),
                    'admin_user_id' => $administrator->getKey(),
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    private function queueVerification(SalesPartnerApplication $application, string $token): void
    {
        $this->queue($application, 'Verify your Sales Partner application', 'Verify your email to send your application to the FinACourt review team.', route('sales-partners.verify', ['token' => $token]), 'Verify email');
    }
    private function queueActivation(SalesPartnerApplication $application, string $token): void
    {
        $this->queue($application, 'Your FinACourt Sales Partner application was approved', 'Use this one-time link to verify your account and activate your Sales Partner workspace.', route('sales-partners.activate.show', ['token' => $token]), 'Activate account');
    }
    private function queueMessage(SalesPartnerApplication $application, string $subject, string $body): void { $this->queue($application, $subject, $body); }
    private function queue(SalesPartnerApplication $application, string $subject, string $body, ?string $url = null, ?string $label = null): void
    {
        Mail::to($application->email)->queue(new SalesPartnerApplicationMail(['subject' => $subject, 'heading' => $subject, 'body' => $body, 'action_url' => $url, 'action_label' => $label]));
    }

    private function statusUrl(string $token): string
    {
        return route('sales-partners.status', ['token' => $token]);
    }
}
