import { test, expect } from '@playwright/test';
import { execFile, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';

const VENUE_SLUG = 'finacourt-video-demo-makati';
const PLAYER_EMAIL = 'demo.video.player@finacourt.test';
const PASSWORD = 'finacourt-demo-only';
const STAFF_EMAIL = 'demo.video.staff@finacourt.test';
const execute = promisify(execFile);

test.describe.configure({ mode: 'serial' });

function requireDatabaseChecks() {
    if (process.env.E2E_DB_CHECK !== '1' || process.env.E2E_DB_DATABASE !== 'court_marketplace_test') {
        throw new Error(
            'Refusing E2E UI assertions without the isolated court_marketplace_test checker. '
            + 'Use scripts/e2e/run-booking-concurrency-ux.sh.',
        );
    }
}

function testDatabase(php) {
    requireDatabaseChecks();

    const command = process.env.E2E_DB_COMPOSE_COMMAND;
    if (!command) {
        throw new Error('E2E_DB_COMPOSE_COMMAND is required for authoritative test-database checks.');
    }

    const encodedPhp = Buffer.from(php).toString('base64');
    const commandLine = `${command} run --rm -T --no-deps test php artisan tinker --execute=${JSON.stringify(`eval(base64_decode('${encodedPhp}'));`)}`;
    const output = execFileSync('sh', ['-lc', commandLine], {
        cwd: process.cwd(),
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', DB_DATABASE: 'court_marketplace_test' },
    });

    const line = output.trim().split('\n').find((value) => value.startsWith('E2E_JSON='));
    if (!line) {
        throw new Error(`Unexpected database-check output:\n${output}`);
    }

    return JSON.parse(line.slice('E2E_JSON='.length));
}

async function applyTestingPaymentEvent(reference, event, status = 'paid') {
    requireDatabaseChecks();
    const command = process.env.E2E_DB_COMPOSE_COMMAND;
    if (!command) throw new Error('E2E_DB_COMPOSE_COMMAND is required for payment-event fixtures.');

    const commandLine = `${command} run --rm -T --no-deps test php artisan testing:apply-payment-event ${JSON.stringify(reference)} ${JSON.stringify(event)} --status=${JSON.stringify(status)}`;
    const { stdout, stderr } = await execute('sh', ['-lc', commandLine], {
        cwd: process.cwd(),
        env: { ...process.env, APP_ENV: 'testing', DB_DATABASE: 'court_marketplace_test' },
    });
    const output = `${stdout}\n${stderr}`.trim();
    const line = output.split('\n').find((value) => value.startsWith('E2E_JSON='));
    if (!line) throw new Error(`Unexpected payment-fixture output:\n${output}`);

    return JSON.parse(line.slice('E2E_JSON='.length));
}

function json(value) {
    return JSON.stringify(value);
}

async function trackBrowserErrors(page) {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => {
        if (message.type() === 'error') errors.push(message.text());
    });

    return errors;
}

async function signIn(page, email = PLAYER_EMAIL, password = PASSWORD) {
    await page.goto('/player/login');
    const form = page.locator('form').filter({ has: page.locator('#player-password') });
    await form.locator('input[name="email"]').fill(email);
    await form.locator('input[name="password"]').fill(password);
    await Promise.all([
        page.waitForURL(/\/player\/bookings/),
        form.getByRole('button', { name: 'Sign in' }).click(),
    ]);
}

async function signInOwner(page, email = STAFF_EMAIL, password = PASSWORD) {
    await page.goto('/login');
    const form = page.locator('form').filter({ has: page.locator('#password') });
    await expect(form).toBeVisible();
    await form.locator('#email').fill(email);
    await form.locator('#password').fill(password);
    await Promise.all([
        page.waitForURL(/\/owner\//, { waitUntil: 'domcontentloaded' }),
        form.getByRole('button', { name: 'Sign in' }).click(),
    ]);
}

async function registerPlayer(page, suffix) {
    const email = `e2e.concurrent.${suffix}.${Date.now()}@finacourt.test`;
    await page.goto('/player/register');
    const form = page.locator('form').filter({ has: page.locator('input[name="password_confirmation"]') });
    await form.locator('input[name="name"]').fill(`E2E ${suffix}`);
    await form.locator('input[name="email"]').fill(email);
    await form.locator('input[name="password"]').fill(PASSWORD);
    await form.locator('input[name="password_confirmation"]').fill(PASSWORD);
    await Promise.all([
        page.waitForURL(/\/player\/bookings/),
        form.getByRole('button', { name: 'Create account' }).click(),
    ]);

    return email;
}

function dateAfter(days) {
    const date = new Date();
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
}

async function availableSlotUrl(page, daysAhead) {
    await page.goto(`/venues/${VENUE_SLUG}?date=${dateAfter(daysAhead)}#availability`);
    const slot = page.locator('a[data-slot][href*="/reserve?"]').first();
    await expect(slot).toHaveAttribute('href', /\/reserve\?/);
    return await slot.getAttribute('href');
}

function slotDetails(relativeUrl) {
    const url = new URL(relativeUrl, 'http://finacourt.test');
    return {
        resourceId: Number(url.searchParams.get('resource')),
        bookingDate: url.searchParams.get('date'),
        startTime: url.searchParams.get('start'),
    };
}

async function submitHold(page, relativeUrl, { online = false, name = 'E2E player' } = {}) {
    await page.goto(relativeUrl);
    const form = page.locator('form[action*="/holds"]');
    await expect(form).toBeVisible();
    await form.locator('input[name="customer_name"]').fill(name);
    await form.locator(`input[name="payment_option"][value="${online ? 'online' : 'pay_at_venue'}"]`).check({ force: true });
    await form.locator('input[name="terms"]').check();
    const submit = form.getByRole('button', { name: /Hold this time/i });
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        submit.click(),
    ]);

    if (!/\/player\/bookings\/BK-/.test(page.url())) {
        throw new Error(`Hold was not created. The review page remained at ${page.url()}.`);
    }

    return page.url();
}

function bookingCountFor(slot) {
    return testDatabase(`
        $start = Carbon\\CarbonImmutable::parse(
            ${json(`${slot.bookingDate} ${slot.startTime}`)},
            'Asia/Manila',
        )->utc();
        $count = App\\Models\\Booking::query()
            ->where('resource_id', ${slot.resourceId})
            ->where('start_at', $start)
            ->count();
        echo 'E2E_JSON='.json_encode(['count' => $count]);
    `);
}

function resourceLabelFor(resourceId) {
    return testDatabase(`
        $resource = App\\Models\\CourtResource::query()
            ->with(['venue:id,name', 'sport:id,name'])
            ->findOrFail(${resourceId});
        echo 'E2E_JSON='.json_encode([
            'label' => $resource->venue->name.' — '.$resource->name.' ('.$resource->sport->name.')',
        ]);
    `).label;
}

function expireBooking(reference) {
    return testDatabase(`
        $booking = App\\Models\\Booking::query()->where('reference', ${json(reference)})->firstOrFail();
        $booking->update(['expires_at' => now()->subMinute()]);
        echo 'E2E_JSON='.json_encode(['status' => $booking->fresh()->effectiveStatus()->value]);
    `);
}

function makeLatePaidReview(reference) {
    return testDatabase(`
        $booking = App\\Models\\Booking::query()->where('reference', ${json(reference)})->firstOrFail();
        $booking->update(['expires_at' => now()->subMinute()]);
        $payment = $booking->payment()->firstOrFail();
        $payment->update([
            'status' => App\\Enums\\PaymentStatus::Paid,
            'requires_review' => true,
            'review_reason' => 'late_payment_after_hold_expiry',
            'paid_at' => now(),
        ]);
        echo 'E2E_JSON='.json_encode([
            'booking_status' => $booking->fresh()->effectiveStatus()->value,
            'payment_requires_review' => (bool) $payment->fresh()->requires_review,
        ]);
    `);
}

function bookingPaymentState(reference, externalEventId = null) {
    return testDatabase(`
        $booking = App\\Models\\Booking::query()->where('reference', ${json(reference)})->firstOrFail();
        $payment = $booking->payment()->firstOrFail();
        echo 'E2E_JSON='.json_encode([
            'booking_status' => $booking->fresh()->effectiveStatus()->value,
            'payment_status' => $payment->fresh()->status->value,
            'event_transitions' => ${externalEventId ? `App\\Models\\PaymentTransition::query()->where('external_event_id', ${json(externalEventId)})->count()` : 'null'},
            'settlement_entries' => App\\Models\\OwnerSettlementEntry::query()->where('payment_id', $payment->id)->where('type', 'booking_payment')->count(),
            'completed_analytics' => App\\Models\\AnalyticsEvent::query()->where('booking_id', $booking->id)->where('event_type', 'completed_booking')->count(),
            'confirmation_notified' => $booking->fresh()->confirmation_notified_at !== null,
            'payment_notified' => $booking->fresh()->payment_notified_at !== null,
            'owner_confirmation_notified' => $booking->fresh()->owner_confirmation_notified_at !== null,
        ]);
    `);
}

function groupedBookingState(emails, slot) {
    return testDatabase(`
        $start = Carbon\\CarbonImmutable::parse(${json(`${slot.bookingDate} ${slot.startTime}`)}, 'Asia/Manila')->utc();
        $bookings = App\\Models\\Booking::query()
            ->whereIn('customer_email', ${json(emails)})
            ->where('start_at', $start)
            ->with('reservationGroup')
            ->get();
        $groups = $bookings->pluck('reservation_group_id')->filter()->unique()->values();
        echo 'E2E_JSON='.json_encode([
            'booking_count' => $bookings->count(),
            'group_count' => $groups->count(),
            'group_sizes' => $groups->map(fn ($id) => App\\Models\\Booking::query()->where('reservation_group_id', $id)->count())->all(),
            'shared_resource_count' => App\\Models\\Booking::query()->where('resource_id', ${slot.resourceId})->where('start_at', $start)->count(),
        ]);
    `);
}

async function prepareMultiReview(page, daysAhead, resourceIds = null) {
    await page.goto(`/venues/${VENUE_SLUG}?date=${dateAfter(daysAhead)}#availability`);
    const picker = page.locator('[data-slot-picker]:not([data-mobile-court-picker])');
    await expect(picker).toBeVisible();
    // Keep the baseline grouped-reservation race to two courts. Both players
    // select the same pair below, so a losing request must create no partial
    // reservation group.
    const selectedResourceIds = resourceIds || await picker.locator('a[data-slot][data-slot-index="0"]').evaluateAll((slots) => [...new Set(slots.map((slot) => slot.dataset.resource))].slice(0, 2));
    if (selectedResourceIds.length < 2) throw new Error('Demo venue must expose at least two courts for a grouped reservation test.');

    let firstSlot = null;
    for (const resourceId of selectedResourceIds) {
        const slot = picker.locator(`a[data-slot][data-resource="${resourceId}"][data-slot-index="0"]`);
        if (!firstSlot) {
            firstSlot = {
                resourceId: Number(await slot.getAttribute('data-resource')),
                bookingDate: await slot.getAttribute('data-date'),
                startTime: await slot.getAttribute('data-start'),
            };
        }
        await slot.click();
    }
    await expect(picker.getByTestId('slot-selection-summary')).toBeVisible();
    const continueLink = picker.getByTestId('slot-selection-continue');
    await expect(continueLink).not.toHaveAttribute('aria-disabled', 'true');
    const href = await continueLink.getAttribute('href');
    if (!href?.includes('/reserve/multi')) throw new Error(`Expected a multi-court review URL, received ${href}.`);

    return { href, resourceIds: selectedResourceIds.map(Number), slot: firstSlot };
}

async function submitMultiHold(page, reviewUrl, name) {
    await page.goto(reviewUrl);
    const form = page.getByTestId('multi-court-booking-form');
    await expect(form).toBeVisible();
    await form.locator('input[name="customer_name"]').fill(name);
    await form.locator('input[value="pay_at_venue"]').check({ force: true });
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        form.getByTestId('multi-court-submit').click(),
    ]);

    if (!/\/player\/bookings\/BK-/.test(page.url())) {
        throw new Error(`Grouped hold was not created. The review page remained at ${page.url()}.`);
    }

    return page.url();
}

async function submitOwnerManualBooking(page, slot, name) {
    await page.goto('/owner/bookings/create');
    const form = page.getByTestId('owner-manual-booking-form');
    await expect(form).toBeVisible();
    const court = form.getByTestId('owner-booking-resource');
    const resourceLabel = resourceLabelFor(slot.resourceId);
    await court.fill(resourceLabel);
    const resourceOption = page.locator('[data-slot="app-select-content"] [data-slot="app-select-option"]')
        .filter({ hasText: resourceLabel });
    await expect(resourceOption).toHaveCount(1);
    await resourceOption.click();
    await form.getByTestId('owner-booking-date').fill(slot.bookingDate);
    await form.getByTestId('owner-booking-start').fill(slot.startTime);
    const end = new Date(`2000-01-01T${slot.startTime}:00`);
    end.setHours(end.getHours() + 1);
    await form.getByTestId('owner-booking-end').fill(end.toTimeString().slice(0, 5));
    await form.getByTestId('owner-booking-customer').fill(name);
    await form.getByTestId('owner-booking-submit').click();

    // A click only starts Inertia's request. Wait for either the completed
    // booking redirect or the recoverable availability error before declaring
    // this concurrent attempt successful.
    const outcome = await Promise.race([
        page.waitForURL(/\/owner\/bookings\?date=/, { timeout: 30_000 }).then(() => 'created'),
        form.getByText(/overlaps an active reservation|not available/i)
            .waitFor({ state: 'visible', timeout: 30_000 })
            .then(() => 'conflict'),
    ]);

    if (outcome === 'conflict') {
        throw new Error('The selected court time is no longer available.');
    }
}

test.beforeEach(async ({ page }) => {
    requireDatabaseChecks();
    await signIn(page);
});

test('UX-01 two independent players see one hold and one recoverable conflict', async ({ browser, page }) => {
    const primaryErrors = await trackBrowserErrors(page);
    const opponentContext = await browser.newContext();
    const opponent = await opponentContext.newPage();
    const opponentErrors = await trackBrowserErrors(opponent);
    await registerPlayer(opponent, 'opponent');
    const slotUrl = await availableSlotUrl(page, 27);
    const slot = slotDetails(slotUrl);

    const results = await Promise.all([
        submitHold(page, slotUrl, { name: 'Primary player' })
            .then(() => ({ player: 'primary', outcome: 'held' }))
            .catch((error) => ({ player: 'primary', outcome: 'conflict', error: error.message })),
        submitHold(opponent, slotUrl, { name: 'Opponent player' })
            .then(() => ({ player: 'opponent', outcome: 'held' }))
            .catch((error) => ({ player: 'opponent', outcome: 'conflict', error: error.message })),
    ]);

    await opponent.waitForLoadState('networkidle');
    const opponentHasConflict = await opponent.getByText(/overlaps an active reservation|no longer available/i).count() > 0;
    const opponentHasHold = /\/player\/bookings\/BK-/.test(opponent.url());
    expect(results, JSON.stringify(results, null, 2)).toContainEqual(expect.objectContaining({ outcome: 'held' }));
    expect(results.filter((result) => result.outcome === 'held')).toHaveLength(1);
    expect(results.filter((result) => result.outcome === 'conflict')).toHaveLength(1);
    expect(await opponent.getByText('Internal Server Error').count()).toBe(0);

    const count = bookingCountFor(slot);
    expect(count.count).toBe(1);
    expect(primaryErrors).toEqual([]);
    expect(opponentErrors).toEqual([]);

    if (opponentHasConflict && !opponentHasHold) {
        await expect(opponent.getByRole('link', { name: /Choose another time/i })).toBeVisible();
    }
    await opponentContext.close();
});

test('UX-02 a stale booking review cannot continue to a false confirmation', async ({ browser, page }) => {
    const competitorContext = await browser.newContext();
    const competitor = await competitorContext.newPage();
    await registerPlayer(competitor, 'stale');
    const slotUrl = await availableSlotUrl(page, 15);
    const slot = slotDetails(slotUrl);

    await page.goto(slotUrl);
    await submitHold(competitor, slotUrl, { name: 'Fresh player' });

    const staleForm = page.locator('form[action*="/holds"]');
    await staleForm.locator('input[name="customer_name"]').fill('Stale player');
    await staleForm.locator('input[value="pay_at_venue"]').check({ force: true });
    await staleForm.locator('input[name="terms"]').check();
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        staleForm.getByRole('button', { name: /Hold this time/i }).click(),
    ]);
    await expect(page.getByText(/overlaps an active reservation|no longer available/i)).toBeVisible();
    expect(page.url()).not.toMatch(/\/player\/bookings\/BK-/);
    expect(bookingCountFor(slot).count).toBe(1);
    await competitorContext.close();
});

test('UX-03 repeated submit disables the hold action and produces one booking', async ({ page }) => {
    const errors = await trackBrowserErrors(page);
    const slotUrl = await availableSlotUrl(page, 32);
    const slot = slotDetails(slotUrl);
    await page.goto(slotUrl);
    const form = page.locator('form[action*="/holds"]');
    await form.locator('input[name="customer_name"]').fill('Double submit player');
    await form.locator('input[value="pay_at_venue"]').check({ force: true });
    await form.locator('input[name="terms"]').check();
    const submit = form.getByRole('button', { name: /Hold this time/i });

    const navigation = page.waitForNavigation({ waitUntil: 'domcontentloaded' });
    const submittingState = await submit.evaluate((button) => {
        button.click();

        return {
            ariaBusy: button.getAttribute('aria-busy'),
            disabled: button.disabled,
        };
    });
    expect(submittingState).toEqual({ ariaBusy: 'true', disabled: true });
    await navigation;
    await expect(page).toHaveURL(/\/player\/bookings\/BK-/);
    expect(bookingCountFor(slot).count).toBe(1);
    expect(errors).toEqual([]);
});

test('UX-04 a pending online-payment hold blocks another player without claiming confirmation', async ({ browser, page }) => {
    const competitorContext = await browser.newContext();
    const competitor = await competitorContext.newPage();
    await registerPlayer(competitor, 'payment-hold');
    const slotUrl = await availableSlotUrl(page, 34);
    const slot = slotDetails(slotUrl);
    const bookingUrl = await submitHold(page, slotUrl, { online: true, name: 'Online pending player' });

    await expect(page.getByText(/Finish before the hold runs out/i)).toBeVisible();
    // Notification history can legitimately contain a prior confirmation. The
    // current booking must be checked through its dedicated confirmation card.
    await expect(page.getByTestId('player-booking-confirmed')).toHaveCount(0);
    const blocked = await submitHold(competitor, slotUrl, { name: 'Blocked competitor' })
        .then(() => false)
        .catch(() => true);
    expect(blocked).toBe(true);
    await expect(competitor.getByText(/overlaps an active reservation|no longer available/i)).toBeVisible();
    expect(bookingCountFor(slot).count).toBe(1);
    expect(bookingUrl).toMatch(/\/player\/bookings\/BK-/);
    await competitorContext.close();
});

test('UX-05 expiry releases the slot and shows an accurate recovery state', async ({ browser, page }) => {
    const competitorContext = await browser.newContext();
    const competitor = await competitorContext.newPage();
    await registerPlayer(competitor, 'expiry');
    const slotUrl = await availableSlotUrl(page, 18);
    const previousBookingUrl = await submitHold(page, slotUrl, { online: true, name: 'Expiring player' });
    const reference = previousBookingUrl.match(/BK-[A-Z0-9]+/)?.[0];
    expect(reference).toBeTruthy();
    expect(expireBooking(reference).status).toBe('expired');

    await page.reload();
    await expect(page.getByText('This hold expired')).toBeVisible();
    await expect(page.getByRole('link', { name: /Find another time/i })).toBeVisible();
    await submitHold(competitor, slotUrl, { name: 'Replacement player' });
    await expect(competitor.getByText(/Finish before the hold runs out/i)).toBeVisible();
    await competitorContext.close();
});

test('UX-06 a late paid event is presented as review-required, never as a confirmed game', async ({ page }) => {
    const slotUrl = await availableSlotUrl(page, 19);
    const bookingUrl = await submitHold(page, slotUrl, { online: true, name: 'Late payment player' });
    const reference = bookingUrl.match(/BK-[A-Z0-9]+/)?.[0];
    expect(reference).toBeTruthy();
    const state = makeLatePaidReview(reference);
    expect(state).toEqual({ booking_status: 'expired', payment_requires_review: true });

    await page.reload();
    await expect(page.getByText(/Let’s double-check your payment/i)).toBeVisible();
    await expect(page.getByText('This hold expired')).toBeVisible();
    await expect(page.getByText(/Reservation confirmed/i)).toHaveCount(0);
});

test('UX-07 concurrent duplicate payment events produce one confirmed customer state', async ({ page }) => {
    const slotUrl = await availableSlotUrl(page, 36);
    const bookingUrl = await submitHold(page, slotUrl, { online: true, name: 'Webhook race player' });
    const reference = bookingUrl.match(/BK-[A-Z0-9]+/)?.[0];
    expect(reference).toBeTruthy();
    const event = `e2e-duplicate-${reference}`;

    const results = await Promise.all([
        applyTestingPaymentEvent(reference, event),
        applyTestingPaymentEvent(reference, event),
    ]);
    expect(results.map((result) => result.result).sort()).toEqual(['duplicate', 'processed']);

    await page.reload();
    await expect(page.getByTestId('player-booking-status')).toHaveAttribute('data-status', 'confirmed');
    await expect(page.getByTestId('player-booking-confirmed')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Reservation confirmed 🎉' })).toBeVisible();
    const state = bookingPaymentState(reference, `paymongo:${event}`);
    expect(state).toMatchObject({
        booking_status: 'confirmed', payment_status: 'paid', event_transitions: 1,
        settlement_entries: 1, completed_analytics: 1,
        confirmation_notified: true, payment_notified: true, owner_confirmation_notified: true,
    });
});

test('UX-08 player and staff manual booking contention has one visible winner', async ({ browser, page }) => {
    const staffContext = await browser.newContext();
    const staff = await staffContext.newPage();
    await signInOwner(staff);
    const slotUrl = await availableSlotUrl(page, 38);
    const slot = slotDetails(slotUrl);

    const playerAttempt = submitHold(page, slotUrl, { name: 'Player against staff' })
        .then(() => 'held').catch(() => 'conflict');
    const staffAttempt = submitOwnerManualBooking(staff, slot, 'Staff manual booking')
        .then(() => 'created').catch(() => 'conflict');
    const outcomes = await Promise.all([playerAttempt, staffAttempt]);

    expect(outcomes.filter((outcome) => ['held', 'created'].includes(outcome))).toHaveLength(1);
    expect(bookingCountFor(slot).count).toBe(1);

    if (outcomes[0] === 'conflict') {
        const conflict = page.getByTestId('booking-conflict-feedback');
        await expect(conflict).toBeVisible();
        await expect(conflict).toBeFocused();
        await expect(page.getByRole('link', { name: /Choose another time/i })).toBeVisible();
    } else {
        await expect(page.getByTestId('player-booking-pending')).toBeVisible();
    }

    if (outcomes[1] === 'conflict') {
        await expect(staff.getByText(/overlaps an active reservation|not available/i)).toBeVisible();
        await expect(staff.getByTestId('owner-booking-submit')).toBeEnabled();
    } else {
        await expect(staff).toHaveURL(/\/owner\/bookings\?date=/);
        await expect(staff.getByText('Staff manual booking')).toBeVisible();
    }
    await staffContext.close();
});

test('UX-09 competing multi-court reservations are atomic with no partial group success', async ({ browser, page }) => {
    const opponentContext = await browser.newContext();
    const opponent = await opponentContext.newPage();
    const opponentEmail = await registerPlayer(opponent, 'multi');
    const selection = await prepareMultiReview(page, 41);
    const playerEmail = PLAYER_EMAIL;
    const competingSelection = await prepareMultiReview(opponent, 41, [
        String(selection.resourceIds[0]), String(selection.resourceIds[1]),
    ]);

    await page.goto(selection.href);
    await expect(page.getByTestId('multi-court-summary-item')).toHaveCount(2);
    await expect(page.getByTestId('multi-court-total')).toContainText('Grand total');

    const outcomes = await Promise.all([
        submitMultiHold(page, selection.href, 'Primary grouped player').then(() => 'held').catch(() => 'conflict'),
        submitMultiHold(opponent, competingSelection.href, 'Opponent grouped player').then(() => 'held').catch(() => 'conflict'),
    ]);
    expect(outcomes.filter((outcome) => outcome === 'held')).toHaveLength(1);

    const state = groupedBookingState([playerEmail, opponentEmail], selection.slot);
    expect(state).toMatchObject({ booking_count: 2, group_count: 1, group_sizes: [2], shared_resource_count: 1 });

    const losingPage = outcomes[0] === 'conflict' ? page : opponent;
    await expect(losingPage.getByTestId('multi-court-conflict-feedback')).toBeVisible();
    await expect(losingPage.getByRole('link', { name: /Change courts/i })).toBeVisible();
    await opponentContext.close();
});

test('UX-10 paid cancellation, refunded payment, and replacement availability agree', async ({ browser, page }) => {
    const replacementContext = await browser.newContext();
    const replacement = await replacementContext.newPage();
    await registerPlayer(replacement, 'refund-replacement');
    const slotUrl = await availableSlotUrl(page, 44);
    const slot = slotDetails(slotUrl);
    const bookingUrl = await submitHold(page, slotUrl, { online: true, name: 'Refund lifecycle player' });
    const reference = bookingUrl.match(/BK-[A-Z0-9]+/)?.[0];
    expect(reference).toBeTruthy();
    await applyTestingPaymentEvent(reference, `e2e-paid-${reference}`);
    await page.reload();
    await expect(page.getByTestId('player-booking-status')).toHaveAttribute('data-status', 'confirmed');

    // Cancellation is deliberately progressive disclosure in the game-pass
    // sidebar; open it as a player would before interacting with its form.
    await page.getByText(/Can.t make this game\?/i).click();
    const cancellation = page.getByTestId('player-booking-cancel-form');
    await expect(cancellation).toBeVisible();
    await cancellation.locator('textarea[name="cancellation_reason"]').fill('Browser regression cancellation');
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        cancellation.getByRole('button', { name: /Cancel this booking/i }).click(),
    ]);
    await applyTestingPaymentEvent(reference, `e2e-refund-${reference}`, 'refunded');
    await page.reload();
    await expect(page.getByTestId('player-booking-status')).toHaveAttribute('data-status', 'cancelled');
    expect(bookingPaymentState(reference)).toMatchObject({ booking_status: 'cancelled', payment_status: 'refunded' });

    await submitHold(replacement, slotUrl, { name: 'Replacement after refund' });
    await expect(replacement.getByTestId('player-booking-pending')).toBeVisible();
    expect(bookingCountFor(slot).count).toBe(2);
    await replacementContext.close();
});

test('mobile and keyboard regression: the booking action is reachable and labelled', async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Mobile-specific viewport check.');
    const slotUrl = await availableSlotUrl(page, 25);
    await page.goto(slotUrl);
    const submit = page.getByRole('button', { name: /Hold this time/i });
    await submit.focus();
    await expect(submit).toBeFocused();
    await expect(submit).toBeVisible();
});

test('tablet regression: the booking review keeps its keyboard action in view', async ({ page, isMobile }) => {
    test.skip(isMobile, 'The dedicated mobile project covers the phone viewport.');
    await page.setViewportSize({ width: 768, height: 1024 });
    const slotUrl = await availableSlotUrl(page, 47);
    await page.goto(slotUrl);
    const submit = page.getByRole('button', { name: /Hold this time/i });
    await submit.focus();
    await expect(submit).toBeFocused();
    await expect(submit).toBeInViewport();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBe(true);
});
