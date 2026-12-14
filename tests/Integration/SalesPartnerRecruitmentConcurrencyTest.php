<?php

namespace Tests\Integration;

use App\Enums\SalesPartnerApplicationStatus;
use App\Models\CourtResource;
use App\Models\SalesPartnerApplication;
use App\Models\SalesPartnerApplicationEvent;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use App\Models\Venue;
use App\SalesPartners\RecruitmentApplicationManager;
use App\SalesPartners\RecruitmentEligibility;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\ConcurrentDatabaseHarness;
use Tests\TestCase;

/**
 * Deliberately runs pcntl-forked workers against the dedicated disposable
 * MySQL schema. These scenarios prove the P1D recruitment state transitions
 * rather than relying on sequential or SQLite request tests.
 *
 * @group concurrency
 */
class SalesPartnerRecruitmentConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();

        // The production migration owns this default-off singleton. The
        // truncation trait deliberately removes reference data between tests,
        // so restore that migration invariant before forking real connections.
        app(RecruitmentEligibility::class)->settings();
    }

    public function test_competing_submissions_for_one_email_create_exactly_one_active_application(): void
    {
        $this->openRecruitment();
        $payload = $this->submission('race.applicant@example.test');

        $race = $this->race(10, function () use ($payload): string {
            try {
                app(RecruitmentApplicationManager::class)->submit($payload);

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertRace($race, 10, 1, 9);
        $application = SalesPartnerApplication::query()->where('normalized_email', $payload['email'])->sole();
        $this->assertSame(SalesPartnerApplicationStatus::PendingVerification, $application->status);
        $this->assertSame($payload['email'], $application->active_email_key);
        $this->assertSame(1, SalesPartnerApplicationEvent::query()
            ->where('sales_partner_application_id', $application->id)
            ->where('action', 'application.submitted')
            ->count());
    }

    public function test_competing_approval_and_rejection_leave_one_valid_terminal_or_approved_state(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $application = $this->reviewableApplication();

        $race = $this->race(10, function (int $attempt) use ($application, $admin): string {
            try {
                $manager = app(RecruitmentApplicationManager::class);
                $target = SalesPartnerApplication::query()->findOrFail($application->id);
                $actor = User::query()->findOrFail($admin->id);

                if ($attempt % 2 === 0) {
                    $manager->approve($target, $actor, 'Concurrent approval review.');
                } else {
                    $manager->reject($target, $actor, 'Concurrent rejection review.');
                }

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $application->refresh();
        $this->assertContains($application->status, [SalesPartnerApplicationStatus::Approved, SalesPartnerApplicationStatus::Rejected]);
        $this->assertSame(0, \App\Models\CommissionEntry::query()->count());

        if ($application->status === SalesPartnerApplicationStatus::Approved) {
            $this->assertNotNull($application->capacity_reserved_at);
            $this->assertNotNull($application->activation_token_hash);
        } else {
            $this->assertNull($application->capacity_reserved_at);
            $this->assertNull($application->active_email_key);
        }
    }

    public function test_competing_activation_of_one_approved_application_creates_one_profile_only(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $token = 'p1d-activation-race-token';
        $application = $this->reviewableApplication([
            'status' => SalesPartnerApplicationStatus::Approved,
            'reviewed_by_user_id' => $admin->id,
            'approved_at' => now('UTC'),
            'capacity_reserved_at' => now('UTC'),
            'activation_token_hash' => hash('sha256', $token),
            'activation_expires_at' => now('UTC')->addDay(),
        ]);

        $race = $this->race(10, function () use ($token): string {
            try {
                app(RecruitmentApplicationManager::class)->activate($token, ['password' => 'concurrency-password-123']);

                return 'created';
            } catch (ValidationException|ModelNotFoundException) {
                return 'rejected';
            }
        });

        $this->assertRace($race, 10, 1, 9);
        $application->refresh();
        $this->assertSame(SalesPartnerApplicationStatus::Activated, $application->status);
        $this->assertNotNull($application->sales_partner_profile_id);
        $this->assertSame(1, SalesPartnerProfile::query()->count());
        $this->assertSame(1, User::query()->where('email', $application->normalized_email)->count());
        $this->assertSame(0, \App\Models\CommissionEntry::query()->count());
    }

    public function test_competing_approvals_can_reserve_only_the_final_capacity_slot(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $this->openRecruitment(['max_active_partners' => 1]);
        $first = $this->reviewableApplication(['email' => 'capacity-one@example.test']);
        $second = $this->reviewableApplication(['email' => 'capacity-two@example.test']);

        $race = $this->race(10, function (int $attempt) use ($first, $second, $admin): string {
            try {
                app(RecruitmentApplicationManager::class)->approve(
                    SalesPartnerApplication::query()->findOrFail($attempt % 2 === 0 ? $first->id : $second->id),
                    User::query()->findOrFail($admin->id),
                    'Final capacity race.',
                );

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertRace($race, 10, 1, 9);
        $this->assertSame(1, SalesPartnerApplication::query()->where('status', SalesPartnerApplicationStatus::Approved)->count());
        $this->assertSame(1, app(RecruitmentEligibility::class)->usedCapacity());
        $this->assertSame(0, \App\Models\CommissionEntry::query()->count());
    }

    public function test_submissions_racing_a_settings_closure_are_serialized_and_subsequent_requests_are_closed(): void
    {
        $this->openRecruitment();

        $race = $this->race(10, function (int $attempt): string {
            if ($attempt === 1) {
                DB::transaction(function (): void {
                    $settings = app(RecruitmentEligibility::class)->settings(lock: true);
                    $settings->update(['public_recruitment_enabled' => false]);
                }, 5);

                return 'changed';
            }

            try {
                app(RecruitmentApplicationManager::class)->submit($this->submission("settings-race-{$attempt}@example.test"));

                return 'created';
            } catch (ValidationException|HttpExceptionInterface) {
                return 'rejected';
            }
        });

        $this->assertNoWorkerErrors($race, 10);
        $this->assertFalse(app(RecruitmentEligibility::class)->publicState()['open']);

        try {
            app(RecruitmentApplicationManager::class)->submit($this->submission('after-settings-close@example.test'));
            $this->fail('A submission after the authoritative closure must be refused.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_verified_venue_threshold_closure_refuses_all_competing_submissions(): void
    {
        $this->openRecruitment([
            'auto_close_at_verified_venues' => true,
            'verified_venue_threshold' => 1,
        ]);
        $venue = Venue::factory()->published()->verified()->create();
        CourtResource::factory()->for($venue)->create();
        $this->assertSame(1, app(RecruitmentEligibility::class)->verifiedVenueCount());

        $race = $this->race(10, function (int $attempt): string {
            try {
                app(RecruitmentApplicationManager::class)->submit($this->submission("threshold-race-{$attempt}@example.test"));

                return 'created';
            } catch (ValidationException|HttpExceptionInterface) {
                return 'rejected';
            }
        });

        $this->assertRace($race, 10, 0, 10);
        $this->assertSame(0, SalesPartnerApplication::query()->count());
        $this->assertFalse(app(RecruitmentEligibility::class)->publicState()['open']);
    }

    public function test_submissions_racing_live_verified_venue_threshold_transition_never_succeed_after_closure(): void
    {
        $this->openRecruitment([
            'auto_close_at_verified_venues' => true,
            'verified_venue_threshold' => 1,
        ]);

        // Start below the threshold with an unpublished, unverified venue that has active court inventory.
        $venue = Venue::factory()->create([
            'is_published' => false,
            'verified_at' => null,
        ]);
        CourtResource::factory()->for($venue)->create();
        $this->assertSame(0, app(RecruitmentEligibility::class)->verifiedVenueCount());
        $this->assertTrue(app(RecruitmentEligibility::class)->publicState()['open']);

        $committedMarker = sys_get_temp_dir().'/finacourt-p1d-threshold-'.Str::uuid();

        try {
            // Worker 1 commits the threshold-crossing venue verification.
            // Workers 2..5 race concurrently while the transition is in flight (may legitimately commit before closure or be rejected after).
            // Workers 6..10 synchronize deterministically on Worker 1's commit barrier and must all be rejected with 404.
            $race = $this->race(10, function (int $attempt) use ($venue, $committedMarker): string {
                if ($attempt === 1) {
                    DB::transaction(function () use ($venue): void {
                        Venue::query()
                            ->whereKey($venue->id)
                            ->lockForUpdate()
                            ->firstOrFail()
                            ->update([
                                'is_published' => true,
                                'verified_at' => now('UTC'),
                            ]);
                    }, 5);
                    file_put_contents($committedMarker, (string) hrtime(true));

                    return 'transitioned';
                }

                if ($attempt >= 6) {
                    $deadline = hrtime(true) + (15_000 * 1_000_000);
                    while (! is_file($committedMarker)) {
                        if (hrtime(true) >= $deadline) {
                            throw new \RuntimeException('Timed out waiting for venue threshold transition commit.');
                        }
                        usleep(1_000);
                    }
                    $email = "post-boundary-{$attempt}@example.test";
                } else {
                    $email = "in-flight-{$attempt}@example.test";
                }

                try {
                    app(RecruitmentApplicationManager::class)->submit($this->submission($email));

                    return 'created';
                } catch (HttpExceptionInterface $exception) {
                    if ($exception->getStatusCode() !== 404) {
                        throw $exception;
                    }

                    return 'rejected';
                }
            });

            $this->assertNoWorkerErrors($race, 10);
            $this->assertSame(1, app(RecruitmentEligibility::class)->verifiedVenueCount());
            $this->assertFalse(app(RecruitmentEligibility::class)->publicState()['open']);

            $resultsByAttempt = collect($race['results'])->keyBy('attempt');
            $this->assertSame('transitioned', $resultsByAttempt[1]['outcome']);

            // Zero post-boundary applications may succeed once the verified venue threshold transition commits.
            for ($attempt = 6; $attempt <= 10; $attempt++) {
                $this->assertSame(
                    'rejected',
                    $resultsByAttempt[$attempt]['outcome'],
                    "Post-boundary worker {$attempt} should have been refused after threshold closure: ".json_encode($resultsByAttempt[$attempt]),
                );
            }
            $this->assertSame(0, SalesPartnerApplication::query()->where('normalized_email', 'like', 'post-boundary-%')->count());

            // In-flight workers (2..5) may only create valid applications if they executed before closure;
            // persisted records and audit events must match created outcomes exactly, with zero commissions.
            $createdCount = (int) $race['metrics']['created'];
            $this->assertGreaterThanOrEqual(0, $createdCount);
            $this->assertLessThanOrEqual(4, $createdCount);
            $this->assertSame($createdCount, SalesPartnerApplication::query()->count());
            $this->assertSame($createdCount, SalesPartnerApplicationEvent::query()->where('action', 'application.submitted')->count());
            $this->assertSame(0, \App\Models\CommissionEntry::query()->count());

            try {
                app(RecruitmentApplicationManager::class)->submit($this->submission('after-threshold-transition@example.test'));
                $this->fail('A submission after the verified-venue threshold transition must be refused.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
        } finally {
            @unlink($committedMarker);
        }
    }

    /** @param array<string, mixed> $overrides */
    private function openRecruitment(array $overrides = []): void
    {
        app(RecruitmentEligibility::class)->settings()->update([
            'public_recruitment_enabled' => true,
            'auto_close_at_verified_venues' => false,
            'max_active_partners' => null,
            ...$overrides,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function reviewableApplication(array $overrides = []): SalesPartnerApplication
    {
        $email = $overrides['email'] ?? 'recruitment-race-'.Str::lower(Str::random(12)).'@example.test';

        return SalesPartnerApplication::query()->create([
            'public_id' => (string) Str::ulid(),
            'first_name' => 'Rae',
            'last_name' => 'Racer',
            'email' => $email,
            'normalized_email' => $email,
            'active_email_key' => $email,
            'mobile_number' => '+639171234567',
            'province' => 'Metro Manila',
            'city' => 'Makati',
            'territory' => 'Metro Manila',
            'reason' => 'I have longstanding relationships with local venue operators and can introduce FinACourt responsibly.',
            'terms_version' => 'sales-partner-v1',
            'privacy_version' => '2026-01-01',
            'terms_accepted_at' => now('UTC'),
            'status' => SalesPartnerApplicationStatus::PendingReview,
            'email_verified_at' => now('UTC'),
            ...$overrides,
        ]);
    }

    /** @return array<string, string> */
    private function submission(string $email): array
    {
        return [
            'first_name' => 'Rae',
            'last_name' => 'Applicant',
            'email' => $email,
            'mobile_number' => '09171234567',
            'province' => 'Metro Manila',
            'city' => 'Makati',
            'territory' => 'Metro Manila',
            'reason' => 'I have longstanding relationships with local venue operators and can introduce FinACourt responsibly.',
        ];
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
        $this->assertSame($rejected, $race['metrics']['rejected'], json_encode($race['results']));
        $this->assertSame(0, $race['metrics']['errors'], json_encode($race['results']));
        $this->assertGreaterThanOrEqual(2, collect($race['results'])->pluck('connection_id')->filter()->unique()->count());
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
