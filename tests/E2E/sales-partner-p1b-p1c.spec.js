import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

const ADMIN_EMAIL = 'e2e.platform.admin@finacourt.test';
const ADMIN_PASSWORD = 'finacourt-e2e-platform-only';
const PARTNER_PASSWORD = 'Finacourt-e2e-p1-reporting-only';

function requireDatabaseChecks() {
    if (process.env.E2E_DB_CHECK !== '1' || process.env.E2E_DB_DATABASE !== 'court_marketplace_test') {
        throw new Error('P1B/P1C browser checks require the disposable court_marketplace_test database.');
    }
}

function testDatabase(php) {
    requireDatabaseChecks();
    const command = process.env.E2E_DB_COMPOSE_COMMAND;
    if (!command) throw new Error('E2E_DB_COMPOSE_COMMAND is required for P1B/P1C database checks.');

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
    if (!line) throw new Error(`Unexpected database-check output:\n${output}`);

    return JSON.parse(line.slice('E2E_JSON='.length));
}

function json(value) {
    return JSON.stringify(value);
}

function createFixture() {
    const suffix = Date.now();

    return testDatabase(`
        $user = App\\Models\\User::factory()->create([
            'name' => 'E2E P1 Reporting Partner',
            'email' => 'e2e.p1.reporting.${suffix}@finacourt.test',
            'password' => Illuminate\\Support\\Facades\\Hash::make(${json(PARTNER_PASSWORD)}),
        ]);
        $partner = App\\Models\\SalesPartnerProfile::factory()->for($user, 'user')->create([
            'status' => App\\Enums\\SalesPartnerStatus::Active,
        ]);
        $lead = App\\Models\\SalesLead::factory()->for($partner, 'partner')->create([
            'business_name' => 'E2E P1 Reporting Venue ${suffix}',
            'city' => 'Makati City',
            'status' => App\\Enums\\SalesLeadStatus::Contacted,
        ]);
        App\\Models\\SalesLeadActivity::query()->create([
            'sales_lead_id' => $lead->id,
            'actor_user_id' => $user->id,
            'activity_type' => App\\Enums\\SalesLeadActivityType::PhoneCall,
            'outcome' => App\\Enums\\SalesLeadContactOutcome::Interested,
            'occurred_at' => now('UTC'),
            'source' => 'partner_reported',
        ]);
        $payout = App\\Models\\PartnerPayout::query()->create([
            'sales_partner_profile_id' => $partner->id,
            'period_started_at' => now('UTC')->subDays(7)->toDateString(),
            'period_ended_at' => now('UTC')->toDateString(),
            'amount' => '350.00',
            'currency' => 'PHP',
            'status' => App\\Enums\\PartnerPayoutStatus::Approved,
        ]);
        echo 'E2E_JSON='.json_encode([
            'partner_id' => $partner->id,
            'partner_email' => $user->email,
            'payout_id' => $payout->id,
        ]);
    `);
}

function state(fixture) {
    return testDatabase(`
        echo 'E2E_JSON='.json_encode([
            'evidence_count' => App\\Models\\PartnerPayoutEvidence::query()
                ->where('partner_payout_id', ${fixture.payout_id})->count(),
            'audit_count' => App\\Models\\PartnerAuditEvent::query()
                ->where('partner_payout_id', ${fixture.payout_id})
                ->where('action', 'payout.evidence_uploaded')->count(),
        ]);
    `);
}

async function signIn(page, email, password) {
    await page.goto('/login');
    const form = page.locator('form').filter({ has: page.locator('#password') });
    await form.locator('#email').fill(email);
    await form.locator('#password').fill(password);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        form.getByRole('button', { name: 'Sign in' }).click(),
    ]);
}

test.describe.configure({ mode: 'serial' });

test('browser P1B/P1C: platform reporting filters the lead cohort and records private payout evidence', async ({ page }, testInfo) => {
    const fixture = createFixture();
    await signIn(page, ADMIN_EMAIL, ADMIN_PASSWORD);

    await page.goto(`/platform/sales/operations?partner_id=${fixture.partner_id}&city=Makati%20City&status=contacted&activity_type=phone_call&outcome=interested`);
    await expect(page.getByRole('heading', { name: 'Pipeline health and partner performance' })).toBeVisible();
    await expect(page.getByText('Registered leads').locator('..')).toContainText('1');
    await expect(page.getByRole('row', { name: new RegExp('E2E P1 Reporting Partner') })).toContainText('1');

    await page.goto('/platform/sales');
    const payoutRecord = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Payout records' }) });
    await expect(payoutRecord.getByText('E2E P1 Reporting Partner')).toBeVisible();
    await payoutRecord.locator('input[type="file"]').setInputFiles({
        name: 'sandbox-transfer-receipt.pdf',
        mimeType: 'application/pdf',
        buffer: Buffer.from('%PDF-1.4 sandbox evidence'),
    });
    await expect(page.getByText('Private payout evidence attached. It does not change payout or commission status.')).toBeVisible();
    await expect(payoutRecord.getByText('sandbox-transfer-receipt.pdf')).toBeVisible();

    const finalState = state(fixture);
    expect(finalState.evidence_count).toBe(1);
    expect(finalState.audit_count).toBe(1);
    await page.screenshot({ path: testInfo.outputPath('sales-partner-p1b-p1c.png'), fullPage: true });
});

test('mobile and keyboard regression: a partner cannot open platform reporting but can open their private statement', async ({ page }) => {
    const fixture = createFixture();
    await signIn(page, fixture.partner_email, PARTNER_PASSWORD);
    const forbidden = await page.goto('/platform/sales/operations');
    expect(forbidden?.status()).toBe(403);

    await page.goto('/partner/statements');
    await expect(page.getByRole('heading', { name: 'Your statements' })).toBeVisible();
    await expect(page.getByText('Payout batches and private evidence')).toBeVisible();
});
