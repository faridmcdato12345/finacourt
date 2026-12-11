import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

const PLATFORM_ADMIN_EMAIL = 'e2e.platform.admin@finacourt.test';
const PLATFORM_ADMIN_PASSWORD = 'finacourt-e2e-platform-only';
const LIFECYCLE_PASSWORD = 'Finacourt-e2e-partner-owner-2026';

function requireDatabaseChecks() {
    if (process.env.E2E_DB_CHECK !== '1' || process.env.E2E_DB_DATABASE !== 'court_marketplace_test') {
        throw new Error(
            'Refusing Sales Partner browser checks without the isolated court_marketplace_test checker. '
            + 'Use scripts/e2e/run-booking-concurrency-ux.sh.',
        );
    }
}

function testDatabase(php) {
    requireDatabaseChecks();

    const command = process.env.E2E_DB_COMPOSE_COMMAND;
    if (!command) throw new Error('E2E_DB_COMPOSE_COMMAND is required for authoritative database checks.');

    const encodedPhp = Buffer.from(php).toString('base64');
    const commandLine = `${command} run --rm -T --no-deps test php artisan tinker --execute=${JSON.stringify(`eval(base64_decode('${encodedPhp}'));`)}`;
    const output = execFileSync('sh', ['-lc', commandLine], {
        cwd: process.cwd(),
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', DB_DATABASE: 'court_marketplace_test' },
    });
    const line = output.trim().split('\n').find((value) => value.startsWith('E2E_JSON='));

    if (!line) throw new Error(`Unexpected database-check output:\n${output}`);

    return JSON.parse(line.slice('E2E_JSON='.length));
}

function json(value) {
    return JSON.stringify(value);
}

function createBlockedActivationFixture() {
    return testDatabase(`
        $admin = App\\Models\\User::query()->where('email', ${json(PLATFORM_ADMIN_EMAIL)})->firstOrFail();
        $partnerUser = App\\Models\\User::factory()->create();
        $partner = App\\Models\\SalesPartnerProfile::factory()->for($partnerUser, 'user')->create();
        $owner = App\\Models\\User::factory()->create();
        $organization = App\\Models\\Organization::factory()->create();
        App\\Models\\Membership::factory()->for($owner)->for($organization)->create([
            'role' => App\\Enums\\MembershipRole::Owner,
        ]);
        $venue = App\\Models\\Venue::factory()->for($organization)->create();
        $lead = App\\Models\\SalesLead::factory()->for($partner, 'partner')->create([
            'business_name' => 'E2E blocked activation venue',
            'status' => App\\Enums\\SalesLeadStatus::Onboarding,
        ]);
        app(App\\SalesPartners\\LeadManager::class)->activate($lead, $organization, $venue, $owner, $admin);
        $outcome = App\\Models\\SalesPartnerActivationOutcome::query()
            ->where('sales_lead_id', $lead->id)
            ->firstOrFail();
        echo 'E2E_JSON='.json_encode([
            'outcome_id' => $outcome->id,
            'partner_id' => $partner->id,
            'lead_id' => $lead->id,
        ]);
    `);
}

function resolutionState(outcomeId) {
    return testDatabase(`
        $outcome = App\\Models\\SalesPartnerActivationOutcome::query()->findOrFail(${outcomeId});
        echo 'E2E_JSON='.json_encode([
            'status' => $outcome->status,
            'resolution_count' => App\\Models\\SalesPartnerActivationResolution::query()
                ->where('sales_partner_activation_outcome_id', $outcome->id)
                ->count(),
            'resolution_entries' => App\\Models\\CommissionEntry::query()
                ->where('source_type', 'activation_resolution')
                ->where('sales_lead_id', $outcome->sales_lead_id)
                ->count(),
        ]);
    `);
}

async function signInAsPlatformAdmin(page) {
    await page.goto('/login');
    const form = page.locator('form').filter({ has: page.locator('#password') });
    await expect(form).toBeVisible();
    await form.locator('#email').fill(PLATFORM_ADMIN_EMAIL);
    await form.locator('#password').fill(PLATFORM_ADMIN_PASSWORD);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        form.getByRole('button', { name: 'Sign in' }).click(),
    ]);
}

async function signIn(page, email, password = LIFECYCLE_PASSWORD) {
    await page.goto('/login');
    const form = page.locator('form').filter({ has: page.locator('#password') });
    await expect(form).toBeVisible();
    await form.locator('#email').fill(email);
    await form.locator('#password').fill(password);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        form.getByRole('button', { name: 'Sign in' }).click(),
    ]);
}

function createLifecycleActors() {
    return testDatabase(`
        $password = Illuminate\\Support\\Facades\\Hash::make(${json(LIFECYCLE_PASSWORD)});
        $partnerA = App\\Models\\User::query()->firstOrCreate(['email' => 'e2e.partner.alpha@finacourt.test'], [
            'name' => 'E2E Partner Alpha',
            'password' => $password,
        ]);
        $partnerB = App\\Models\\User::query()->firstOrCreate(['email' => 'e2e.partner.bravo@finacourt.test'], [
            'name' => 'E2E Partner Bravo',
            'password' => $password,
        ]);
        $player = App\\Models\\User::query()->firstOrCreate(['email' => 'e2e.ordinary.player@finacourt.test'], [
            'name' => 'E2E Ordinary Player',
            'password' => $password,
        ]);
        echo 'E2E_JSON='.json_encode([
            'partner_a_email' => $partnerA->email,
            'partner_b_email' => $partnerB->email,
            'player_email' => $player->email,
        ]);
    `);
}

function verifyOwnerForBrowserOnboarding(email) {
    return testDatabase(`
        $owner = App\\Models\\User::query()->where('email', ${json(email)})->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $organization = $owner->memberships()->with('organization')->firstOrFail()->organization;
        echo 'E2E_JSON='.json_encode([
            'owner_id' => $owner->id,
            'organization_id' => $organization->id,
        ]);
    `);
}

function readActivationTargets(email) {
    return testDatabase(`
        $owner = App\\Models\\User::query()->where('email', ${json(email)})->firstOrFail();
        $organization = $owner->memberships()->with('organization')->firstOrFail()->organization;
        $venue = $organization->venues()->latest('id')->firstOrFail();
        $lead = App\\Models\\SalesLead::query()
            ->where('organization_id', $organization->id)
            ->latest('id')
            ->firstOrFail();
        echo 'E2E_JSON='.json_encode([
            'owner_id' => $owner->id,
            'organization_id' => $organization->id,
            'venue_id' => $venue->id,
            'lead_id' => $lead->id,
        ]);
    `);
}

function lifecycleState(partnerEmail, ownerEmail) {
    return testDatabase(`
        $partner = App\\Models\\SalesPartnerProfile::query()
            ->whereHas('user', fn ($query) => $query->where('email', ${json(partnerEmail)}))
            ->firstOrFail();
        $owner = App\\Models\\User::query()->where('email', ${json(ownerEmail)})->firstOrFail();
        $organization = $owner->memberships()->firstOrFail()->organization;
        $lead = App\\Models\\SalesLead::query()->where('organization_id', $organization->id)->firstOrFail();
        $entry = App\\Models\\CommissionEntry::query()->where('sales_lead_id', $lead->id)->firstOrFail();
        $payout = App\\Models\\PartnerPayout::query()->where('sales_partner_profile_id', $partner->id)->latest('id')->first();
        echo 'E2E_JSON='.json_encode([
            'partner_id' => $partner->id,
            'lead_status' => $lead->status->value,
            'entry_status' => $entry->status->value,
            'entry_amount' => (string) $entry->amount,
            'payout_status' => $payout?->status?->value,
            'payout_reference' => $payout?->payment_reference,
            'attribution_count' => App\\Models\\SalesPartnerAttribution::query()
                ->where('organization_id', $organization->id)->count(),
        ]);
    `);
}

async function chooseFirstOption(page, input) {
    await input.click();
    const option = page.locator('[data-slot="app-select-option"]').first();
    await expect(option).toBeVisible();
    await option.click();
}

test.describe.configure({ mode: 'serial' });

test('platform sales decisions stay platform-only and resolve once through the browser', async ({ page }, testInfo) => {
    const fixture = createBlockedActivationFixture();

    await page.goto('/platform/sales');
    await expect(page).toHaveURL(/\/login/);

    await signInAsPlatformAdmin(page);
    await page.goto('/platform/sales');
    await expect(page.getByRole('heading', { name: 'Sales partners, leads, and commissions' })).toBeVisible();
    const activationDecisionRow = page
        .locator('section')
        .filter({ has: page.getByRole('heading', { name: 'Activation commission decisions' }) })
        .locator('tbody tr')
        .filter({ hasText: 'E2E blocked activation venue' });

    await expect(activationDecisionRow).toBeVisible();

    const initial = resolutionState(fixture.outcome_id);
    expect(initial.status).toBe('no_rule');
    expect(initial.resolution_count).toBe(0);
    expect(initial.resolution_entries).toBe(0);

    const reasonPrompt = page.waitForEvent('dialog');
    const decisionClick = activationDecisionRow.getByRole('button', { name: 'Resolve decision' }).click();
    const reasonDialog = await reasonPrompt;
    const amountPrompt = page.waitForEvent('dialog');
    await reasonDialog.accept('Reviewed against the signed onboarding exception.');
    await (await amountPrompt).accept('350.00');
    await decisionClick;
    await expect(activationDecisionRow.getByText('manual_commission_adjustment')).toBeVisible();

    const resolved = resolutionState(fixture.outcome_id);
    expect(resolved.status).toBe('no_rule');
    expect(resolved.resolution_count).toBe(1);
    expect(resolved.resolution_entries).toBe(1);

    await page.screenshot({
        path: testInfo.outputPath('sales-partner-activation-resolution.png'),
        fullPage: true,
    });
});

test('browser lifecycle: partner acquisition, owner onboarding, activation, approval, and payout', async ({ browser }, testInfo) => {
    test.setTimeout(120_000);
    const actors = createLifecycleActors();
    const partnerAPage = await (await browser.newContext()).newPage();
    const partnerBPage = await (await browser.newContext()).newPage();
    const adminPage = await (await browser.newContext()).newPage();
    const ownerContext = await browser.newContext();
    const ownerPage = await ownerContext.newPage();
    const ownerEmail = 'e2e.referred.owner@finacourt.test';

    try {
        await signInAsPlatformAdmin(adminPage);
        await adminPage.goto('/platform/sales');

        for (const email of [actors.partner_a_email, actors.partner_b_email]) {
            const partnerForm = adminPage.locator('form').filter({ hasText: 'Activate an existing user as partner' });
            await partnerForm.getByLabel('User email').fill(email);
            await partnerForm.getByRole('button', { name: 'Activate partner' }).click();
            await expect(adminPage.getByText(email)).toBeVisible();
        }

        const ruleForm = adminPage.locator('form').filter({ hasText: 'Commission rule' });
        await ruleForm.getByLabel('Rule name').fill('E2E fixed activation PHP');
        await ruleForm.getByLabel('Fixed amount (PHP)').fill('420.00');
        await ruleForm.getByRole('button', { name: 'Save rule' }).click();
        await expect(adminPage.getByText('E2E fixed activation PHP')).toBeVisible();

        await signIn(partnerAPage, actors.partner_a_email);
        await partnerAPage.goto('/partner/leads/create');
        await partnerAPage.getByLabel('Venue or business name').fill('E2E duplicate-protection venue');
        await partnerAPage.getByLabel('Contact person').fill('A venue manager');
        await partnerAPage.getByLabel('City / area').fill('Makati City');
        await partnerAPage.getByLabel('Contact value').fill('e2e.duplicate.manager@finacourt.test');
        await partnerAPage.getByRole('button', { name: 'Register lead' }).click();
        await expect(partnerAPage.getByText('E2E duplicate-protection venue')).toBeVisible();

        await signIn(partnerBPage, actors.partner_b_email);
        await partnerBPage.goto('/partner/leads/create');
        await partnerBPage.getByLabel('Venue or business name').fill('E2E duplicate-protection venue');
        await partnerBPage.getByLabel('Contact person').fill('Another venue manager');
        await partnerBPage.getByLabel('City / area').fill('Different city cannot bypass contact protection');
        await partnerBPage.getByLabel('Contact value').fill('e2e.duplicate.manager@finacourt.test');
        await partnerBPage.getByRole('button', { name: 'Register lead' }).click();
        await expect(partnerBPage.getByText('disputed')).toBeVisible();

        await partnerAPage.goto('/partner/dashboard');
        const referralHref = await partnerAPage.getByRole('link', { name: 'Open referral page' }).getAttribute('href');
        expect(referralHref).toMatch(/\/sales-referral\//);

        await ownerPage.goto(referralHref);
        await expect(ownerPage).toHaveURL(/\/register/);
        await ownerPage.locator('#name').fill('E2E Referred Court Owner');
        await ownerPage.locator('#email').fill(ownerEmail);
        await ownerPage.locator('#organization_name').fill('E2E Referred Venue Organization');
        await ownerPage.locator('#password').fill(LIFECYCLE_PASSWORD);
        await ownerPage.locator('#password_confirmation').fill(LIFECYCLE_PASSWORD);
        await ownerPage.getByRole('button', { name: 'Create owner workspace' }).click();
        await expect(ownerPage).toHaveURL(/\/email\/verify/);

        // The mailer is deliberately `array` in this isolated runner. The next
        // line represents a successful click on Laravel's signed verification
        // link; delivery and the signed URL itself remain staging-manual checks.
        await ownerPage.waitForTimeout(100);
        await ownerPage.goto('/owner/onboarding/venue');
        verifyOwnerForBrowserOnboarding(ownerEmail);
        await ownerPage.reload();
        await expect(ownerPage.getByRole('link', { name: 'Start venue application' })).toBeVisible();
        await ownerPage.getByRole('link', { name: 'Start venue application' }).click();
        await expect(ownerPage).toHaveURL(/\/owner\/venues\/create\?onboarding=1/);
        await ownerPage.locator('#name').fill('E2E Referred Venue');
        await ownerPage.locator('#description').fill('A controlled browser acceptance venue application.');
        await ownerPage.locator('#address').fill('1 E2E Avenue');
        await chooseFirstOption(ownerPage, ownerPage.locator('#psgc_parent_code'));
        await expect(ownerPage.locator('#psgc_city_municipality_code')).toBeEnabled();
        await chooseFirstOption(ownerPage, ownerPage.locator('#psgc_city_municipality_code'));
        await ownerPage.getByLabel('Contact email').fill(ownerEmail);
        await ownerPage.getByLabel('Badminton', { exact: true }).check();
        // The venue request deliberately requires an amenities array. Select a
        // genuine facility so this browser path matches a complete owner
        // submission rather than relying on an empty FormData edge case.
        await ownerPage.getByLabel('Restrooms', { exact: true }).check();
        await ownerPage.getByRole('button', { name: 'Submit venue application' }).click();
        await expect(ownerPage).toHaveURL(/\/owner\/onboarding\/venue/);

        const target = readActivationTargets(ownerEmail);
        await adminPage.goto('/platform/sales');
        const activationRow = adminPage
            .locator('section')
            .filter({ has: adminPage.getByRole('heading', { name: 'Lead lifecycle and disputes' }) })
            .locator('tbody tr')
            .filter({ hasText: 'E2E Referred Venue Organization' });
        await expect(activationRow).toBeVisible();
        // The current admin screen uses three synchronous browser prompts.
        // Register one listener before clicking so a fast successive prompt
        // cannot be missed between individual waitForEvent calls.
        const activationAnswers = [
            String(target.organization_id),
            String(target.venue_id),
            String(target.owner_id),
        ];
        const acceptActivationPrompt = async (dialog) => {
            const answer = activationAnswers.shift();
            await (answer === undefined ? dialog.dismiss() : dialog.accept(answer));
        };
        adminPage.on('dialog', acceptActivationPrompt);
        try {
            await activationRow.getByRole('button', { name: 'Verify activation' }).click();
            await expect(adminPage.getByText('E2E Referred Venue')).toBeVisible();
        } finally {
            adminPage.off('dialog', acceptActivationPrompt);
        }

        const pendingRow = adminPage
            .locator('section')
            .filter({ has: adminPage.getByRole('heading', { name: 'Commission ledger' }) })
            .locator('tbody tr')
            .filter({ hasText: 'E2E Referred Venue Organization' });
        await expect(pendingRow).toBeVisible();
        await pendingRow.getByRole('button', { name: 'Approve' }).click();
        await expect(pendingRow.getByText('available')).toBeVisible();

        const payoutForm = adminPage.locator('form').filter({ hasText: 'Create manual payout batch' });
        await payoutForm.locator('[data-slot="app-select"]').click();
        await adminPage.locator('[data-slot="app-select-option"]').filter({ hasText: 'E2E Partner Alpha' }).click();
        await payoutForm.locator('input[type="date"]').nth(0).fill('2026-01-01');
        await payoutForm.locator('input[type="date"]').nth(1).fill('2026-12-31');
        await payoutForm.getByRole('button', { name: 'Create payout' }).click();
        const payoutRecord = adminPage
            .locator('div.divide-y.divide-slate-100 > div')
            .filter({ hasText: 'E2E Partner Alpha' });
        await expect(payoutRecord).toBeVisible();
        await payoutRecord.getByRole('button', { name: 'Approve' }).click();
        const referencePrompt = adminPage.waitForEvent('dialog');
        const paidClick = payoutRecord.getByRole('button', { name: 'Mark paid' }).click();
        await (await referencePrompt).accept('E2E-PAYOUT-REFERENCE-001');
        await paidClick;
        await expect(payoutRecord.getByText('paid')).toBeVisible();

        await partnerAPage.goto('/partner/dashboard');
        await expect(partnerAPage.getByText('E2E-PAYOUT-REFERENCE-001')).toBeVisible();
        const finalState = lifecycleState(actors.partner_a_email, ownerEmail);
        expect(finalState.lead_status).toBe('activated');
        expect(finalState.entry_status).toBe('paid');
        expect(finalState.entry_amount).toBe('420.00');
        expect(finalState.payout_status).toBe('paid');
        expect(finalState.payout_reference).toBe('E2E-PAYOUT-REFERENCE-001');
        expect(finalState.attribution_count).toBe(1);

        await adminPage.screenshot({ path: testInfo.outputPath('sales-partner-lifecycle-admin.png'), fullPage: true });
        await ownerPage.screenshot({ path: testInfo.outputPath('sales-partner-lifecycle-owner-onboarding.png'), fullPage: true });
    } finally {
        // Playwright may already have disposed a context after a timeout. Do
        // not replace the original test failure with a teardown-only protocol
        // error; contexts are isolated and have no cleanup dependencies.
        await Promise.allSettled([
            partnerAPage.context().close(),
            partnerBPage.context().close(),
            adminPage.context().close(),
            ownerContext.close(),
        ]);
    }
});

test('mobile and keyboard regression: partner lead screens remain role-isolated', async ({ page }, testInfo) => {
    const actors = createLifecycleActors();
    await signIn(page, actors.partner_a_email);
    await page.goto('/partner/dashboard');
    await expect(page.getByRole('heading', { name: 'Leads, activations, and auditable earnings' })).toBeVisible();
    await page.getByRole('link', { name: 'Register lead' }).focus();
    await expect(page.getByRole('link', { name: 'Register lead' })).toBeFocused();
    await page.getByRole('link', { name: 'Register lead' }).press('Enter');
    await expect(page.getByRole('heading', { name: 'Register a legitimate venue lead' })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('sales-partner-mobile-lead-entry.png'), fullPage: true });
});
