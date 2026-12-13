import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

const PASSWORD = 'Finacourt-e2e-p1a-operations-only';

function requireDatabaseChecks() {
    if (process.env.E2E_DB_CHECK !== '1' || process.env.E2E_DB_DATABASE !== 'court_marketplace_test') {
        throw new Error('Sales Partner P1A browser checks require the disposable court_marketplace_test database.');
    }
}

function testDatabase(php) {
    requireDatabaseChecks();

    const command = process.env.E2E_DB_COMPOSE_COMMAND;
    if (!command) throw new Error('E2E_DB_COMPOSE_COMMAND is required for P1A database checks.');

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
        $password = Illuminate\\Support\\Facades\\Hash::make(${json(PASSWORD)});
        $user = App\\Models\\User::factory()->create([
            'name' => 'E2E P1A Partner',
            'email' => 'e2e.p1a.partner.${suffix}@finacourt.test',
            'password' => $password,
        ]);
        $partner = App\\Models\\SalesPartnerProfile::factory()->for($user, 'user')->create([
            'status' => App\\Enums\\SalesPartnerStatus::Active,
        ]);
        echo 'E2E_JSON='.json_encode([
            'email' => $user->email,
            'business_name' => 'E2E P1A Operations Venue ${suffix}',
        ]);
    `);
}

function state(leadId) {
    return testDatabase(`
        $lead = App\\Models\\SalesLead::query()->findOrFail(${leadId});
        echo 'E2E_JSON='.json_encode([
            'status' => $lead->status->value,
            'activity_count' => $lead->activities()->count(),
            'pending_task_count' => $lead->followUpTasks()
                ->where('status', App\\Enums\\SalesFollowUpStatus::Pending->value)
                ->count(),
        ]);
    `);
}

async function signIn(page, email) {
    await page.goto('/login');
    const form = page.locator('form').filter({ has: page.locator('#password') });
    await form.locator('#email').fill(email);
    await form.locator('#password').fill(PASSWORD);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        form.getByRole('button', { name: 'Sign in' }).click(),
    ]);
}

async function chooseOption(page, form, index, text) {
    await form.locator('[data-slot="app-select"] input').nth(index).click();
    const option = page.locator('[data-slot="app-select-option"]').filter({ hasText: text }).last();
    await expect(option).toBeVisible();
    await option.click();
}

test('browser P1A operations: record activity, schedule follow-up, and surface it on the dashboard', async ({ page }, testInfo) => {
    const fixture = createFixture();

    await signIn(page, fixture.email);
    await page.goto('/partner/leads/create');
    const registrationForm = page.locator('form');
    await registrationForm.locator('label', { hasText: 'Venue or business name' }).locator('input').fill(fixture.business_name);
    await registrationForm.locator('label', { hasText: 'Contact person' }).locator('input').fill('E2E venue contact');
    await registrationForm.locator('label', { hasText: 'City / area' }).locator('input').fill('Makati City');
    await registrationForm.locator('label', { hasText: 'Contact value' }).locator('input').fill(`ops.${Date.now()}@finacourt.test`);
    await registrationForm.getByRole('button', { name: 'Register lead' }).click();
    await expect(page).toHaveURL(/\/partner\/leads\/\d+$/);
    const leadId = Number(page.url().split('/').pop());
    await expect(page.getByRole('heading', { name: fixture.business_name })).toBeVisible();

    const activityForm = page.locator('form').filter({ has: page.getByRole('heading', { name: 'Record an activity' }) });
    await chooseOption(page, activityForm, 0, 'Phone call');
    // Activity, channel, then outcome are the three selects in this form.
    await chooseOption(page, activityForm, 2, 'Interested');
    await activityForm.getByLabel('Notes').fill('Owner requested a concise product demonstration.');
    await activityForm.getByLabel('Suggested next action').fill('Send P1A demo schedule.');
    await activityForm.getByRole('button', { name: 'Add activity' }).click();
    await expect(page.getByRole('status')).toContainText('Activity added');

    const taskForm = page.locator('form').filter({ has: page.getByRole('heading', { name: 'Schedule a follow-up' }) });
    await taskForm.getByLabel('When').fill('2099-12-20T10:00');
    await taskForm.getByLabel('Next action').fill('Call for P1 browser workflow');
    await chooseOption(page, taskForm, 0, 'High');
    await taskForm.getByRole('button', { name: 'Schedule follow-up' }).click();
    await expect(page.getByRole('status')).toContainText('Follow-up scheduled');
    await expect(page.getByText('Call for P1 browser workflow', { exact: true }).first()).toBeVisible();

    await page.goto('/partner/dashboard');
    await expect(page.getByRole('heading', { name: 'Today, overdue, and upcoming' })).toBeVisible();
    const dashboardTask = page.locator(`a[href="/partner/leads/${leadId}"]`).filter({ hasText: 'Call for P1 browser workflow' }).first();
    await dashboardTask.scrollIntoViewIfNeeded();
    await expect(dashboardTask).toContainText('Call for P1 browser workflow');

    if (process.env.E2E_DB_CHECK === '1') {
        const finalState = state(leadId);
        expect(finalState.status).toBe('new');
        expect(finalState.activity_count).toBe(2); // partner activity plus append-only scheduling event
        expect(finalState.pending_task_count).toBe(1);
    }

    await page.screenshot({ path: testInfo.outputPath('sales-partner-p1a-operations.png'), fullPage: true });
});
