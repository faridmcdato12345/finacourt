import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

const ADMIN_EMAIL = 'e2e.platform.admin@finacourt.test';
const ADMIN_PASSWORD = 'finacourt-e2e-platform-only';

function requireDatabaseChecks() {
    if (process.env.E2E_DB_CHECK !== '1' || process.env.E2E_DB_DATABASE !== 'court_marketplace_test') {
        throw new Error('P1D browser checks require the disposable court_marketplace_test database.');
    }
}

function testDatabase(php) {
    requireDatabaseChecks();

    const command = process.env.E2E_DB_COMPOSE_COMMAND;
    if (!command) throw new Error('E2E_DB_COMPOSE_COMMAND is required for P1D database checks.');

    const encodedPhp = Buffer.from(php).toString('base64');
    const output = execFileSync('sh', ['-lc', `${command} run --rm -T --no-deps test php artisan tinker --execute=${JSON.stringify(`eval(base64_decode('${encodedPhp}'));`)}`], {
        cwd: process.cwd(),
        encoding: 'utf8',
        env: {
            ...process.env,
            APP_ENV: 'testing',
            APP_KEY: process.env.E2E_APP_KEY,
            DB_DATABASE: 'court_marketplace_test',
        },
    });
    const line = output.trim().split('\n').find((value) => value.startsWith('E2E_JSON='));
    if (!line) throw new Error(`Unexpected P1D database-check output:\n${output}`);

    return JSON.parse(line.slice('E2E_JSON='.length));
}

function json(value) {
    return JSON.stringify(value);
}

function enableRecruitment() {
    testDatabase(`
        $settings = App\\Models\\SalesPartnerRecruitmentSetting::query()->lockForUpdate()->findOrFail(1);
        $settings->update([
            'public_recruitment_enabled' => true,
            'auto_close_at_verified_venues' => false,
            'max_active_partners' => 25,
        ]);
        echo 'E2E_JSON='.json_encode(['enabled' => $settings->fresh()->public_recruitment_enabled]);
    `);
}

function applicationForEmail(email) {
    return testDatabase(`
        $application = App\\Models\\SalesPartnerApplication::query()
            ->where('normalized_email', ${json(email.toLowerCase())})
            ->latest('id')
            ->firstOrFail();
        echo 'E2E_JSON='.json_encode([
            'id' => $application->id,
            'status' => $application->status->value,
            'terms_accepted_at' => $application->terms_accepted_at?->toIso8601String(),
            'events' => $application->events()->pluck('action')->all(),
        ]);
    `);
}

function createVerifiedApplication(suffix) {
    return testDatabase(`
        $application = App\\Models\\SalesPartnerApplication::query()->create([
            'public_id' => (string) Illuminate\\Support\\Str::ulid(),
            'first_name' => 'E2E',
            'last_name' => 'Reviewer ${suffix}',
            'email' => 'e2e.p1d.review.${suffix}@finacourt.test',
            'normalized_email' => 'e2e.p1d.review.${suffix}@finacourt.test',
            'active_email_key' => 'e2e.p1d.review.${suffix}@finacourt.test',
            'mobile_number' => '09171234567',
            'province' => 'Metro Manila',
            'city' => 'Makati City',
            'territory' => 'Metro Manila',
            'reason' => 'I work with local sports communities and can make responsible venue introductions.',
            'terms_version' => 'p1d-test',
            'privacy_version' => 'p1d-test',
            'terms_accepted_at' => now('UTC'),
            'status' => App\\Enums\\SalesPartnerApplicationStatus::PendingReview,
            'email_verified_at' => now('UTC'),
        ]);
        App\\Models\\SalesPartnerApplicationEvent::query()->create([
            'sales_partner_application_id' => $application->id,
            'action' => 'email.verified',
            'metadata' => ['source' => 'e2e-fixture'],
        ]);
        echo 'E2E_JSON='.json_encode(['id' => $application->id, 'email' => $application->email]);
    `);
}

function reviewState(id) {
    return testDatabase(`
        $application = App\\Models\\SalesPartnerApplication::query()->findOrFail(${id});
        $underReviewEvent = $application->events()->where('action', 'application.under_review')->latest('id')->first();
        echo 'E2E_JSON='.json_encode([
            'status' => $application->status->value,
            'review_note' => $application->review_note,
            'event_actions' => $application->events()->pluck('action')->all(),
            'under_review_note' => $underReviewEvent?->metadata['note'] ?? null,
            'reviewed_by' => $application->reviewed_by_user_id,
        ]);
    `);
}

async function signIn(page) {
    await page.goto('/login');
    const form = page.locator('form').filter({ has: page.locator('#password') });
    await form.locator('#email').fill(ADMIN_EMAIL);
    await form.locator('#password').fill(ADMIN_PASSWORD);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        form.getByRole('button', { name: 'Sign in' }).click(),
    ]);
}

test.describe.configure({ mode: 'serial' });

test('browser P1D: public application is consented, private by default, and an administrator can review a verified applicant', async ({ page }) => {
    enableRecruitment();
    const suffix = Date.now();
    const publicEmail = `e2e.p1d.public.${suffix}@finacourt.test`;

    await page.goto('/sales-partners');
    await expect(page.getByRole('heading', { name: 'Help local courts grow — with clear, ethical rewards.' })).toBeVisible();
    await page.getByRole('link', { name: 'Apply to become a partner' }).click();

    await page.locator('input[name="first_name"]').fill('Public');
    await page.locator('input[name="last_name"]').fill('Applicant');
    await page.locator('input[name="email"]').fill(publicEmail);
    await page.locator('input[name="mobile_number"]').fill('0917 123 4567');
    await page.locator('input[name="province"]').fill('Metro Manila');
    await page.locator('input[name="city"]').fill('Makati City');
    await page.locator('input[name="territory"]').fill('Metro Manila');
    await page.locator('textarea[name="reason"]').fill('I support local sports communities and can introduce responsible venue operators to FinACourt.');
    await page.locator('input[name="terms"]').check();
    await page.locator('input[name="privacy"]').check();
    await page.getByRole('button', { name: 'Submit application' }).click();
    await expect(page.getByText('If this application can proceed, a verification email has been sent.')).toBeVisible();

    const publicApplication = applicationForEmail(publicEmail);
    expect(publicApplication.status).toBe('pending_verification');
    expect(publicApplication.terms_accepted_at).toBeTruthy();
    expect(publicApplication.events).toContain('application.submitted');

    const reviewFixture = createVerifiedApplication(suffix);
    await signIn(page);
    await page.goto('/platform/sales/applications');
    await expect(page.getByRole('heading', { name: 'Partner applications' })).toBeVisible();
    const applicantRow = page.getByRole('row', { name: new RegExp(reviewFixture.email) });
    await applicantRow.getByRole('link', { name: 'Review' }).click();
    await expect(page.getByRole('heading', { name: `E2E Reviewer ${suffix}` })).toBeVisible();
    await page.getByPlaceholder('Internal note or required rejection reason').fill('Verified identity and territory. Ready for review.');
    await page.getByRole('button', { name: 'Mark under review' }).click();
    await expect(page.getByText('Application marked under review.')).toBeVisible();

    const reviewed = reviewState(reviewFixture.id);
    expect(reviewed.status).toBe('under_review');
    expect(reviewed.reviewed_by).toBeTruthy();
    expect(reviewed.review_note).toBe('Verified identity and territory. Ready for review.');
    expect(reviewed.event_actions).toContain('application.under_review');
    expect(reviewed.under_review_note).toBe('Verified identity and territory. Ready for review.');
});
