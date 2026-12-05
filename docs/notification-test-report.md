# Multi-channel notification test report

Date: 2026-11-25  
Branch: `feature/multi-channel-notifications`

## Scope

This report covers the notification center, user preferences, email and web
push delivery dispatch, recipient ownership, and the booking/payment lifecycle
paths that create transactional updates. All automated checks ran against the
Docker test database and test payment/mail configuration. No customer email,
real push subscription, or live payment provider was used.

## Automated results

| Area | Scenarios checked | Result |
| --- | --- | --- |
| Notification center | Recipient-scoped summary/history, pagination, open/read, mark-all-read, owner/staff authorization, sign-in requirement | Passed |
| Delivery dispatcher | Channel preferences, durable idempotency, queued in-app/email/push dispatch, recipient ownership, logout device cleanup, cancellation notification | Passed |
| PWA and push support | Manifest/assets, service-worker boundaries, cache policy, confirmation/payment/reminder idempotency, transaction rollback behavior | Passed |
| Demo staff fixture | Seed idempotency, test-only account guard, staff owner-workspace sign-in | Passed |
| Browser booking flows | Player/player conflict, stale review, duplicate click, payment hold, expiry, late payment review, duplicate webhook, player/staff contention, grouped reservations, cancellation/refund, tablet/mobile action reachability | Passed across clean and focused runs |

### Feature/integration suite

```bash
docker compose run --no-deps test php artisan test \
  tests/Feature/NotificationCenterTest.php \
  tests/Feature/MultiChannelNotificationTest.php \
  tests/Feature/PwaNotificationTest.php \
  tests/Feature/DemoVideoSeederTest.php
```

Result: **26 passed, 175 assertions**.

### Browser checks

The browser suite was run through a temporary PHP server backed by the
disposable `court_marketplace_test` database, with `MAIL_MAILER=array`,
`QUEUE_CONNECTION=sync`, and test PayMongo credentials.

- Desktop UX-01 through UX-09: passed in a clean run.
- Desktop UX-10 cancellation/refund/replacement: passed after correcting the
  test to open the intentionally collapsed cancellation panel and use the
  current form field name.
- Tablet keyboard/reflow check: passed.
- Mobile keyboard/reachability check: passed.

The browser checks assert both rendered recovery states and database state for
the relevant slot, booking, payment, transition, and reservation group.

### Build and scheduler checks

```bash
docker compose --profile tools run --rm -T --no-deps test php artisan schedule:list
docker compose run --rm --no-deps node npm run build
```

Both passed. The scheduler includes `bookings:send-reminders` hourly; delivery
jobs are handled asynchronously by the `notifications` queue in deployed
environments.

## Defects discovered and fixed

1. The demo staff fixture omitted `dashboard.view`, even though the real staff
   invitation normalizer always grants it. The seeded account could authenticate
   but was denied the owner workspace. The seeder now reflects real staff
   membership permissions and has a sign-in regression test.
2. The player-versus-staff browser race classified an owner booking as created
   immediately after the submit click. It now waits for either the booking-list
   redirect or a visible availability error.
3. The grouped-reservation browser check selected three courts by default while
   asserting a two-court group. It now explicitly uses a shared two-court pair
   for both contenders.
4. A payment-hold assertion could match an old bell notification instead of
   the current booking. It now checks the current booking confirmation card.
5. The cancellation browser check did not open the intentional progressive
   disclosure panel and used a retired textarea field name. It now follows the
   customer flow and uses `cancellation_reason`.
6. Notification runbooks were hidden by the blanket `/docs/*` ignore rule.
   They are now explicitly allowed so they can be reviewed and committed.

## Remaining risks and manual staging work

Automated tests cannot prove third-party inbox placement, spam handling,
provider bounce handling, operating-system notification presentation, or iOS
home-screen push behavior. Complete the controlled staging checklist in
`notification-manual-testing.md`, using only allowlisted team addresses and
test devices. Deploy staging using `notification-staging-deployment.md`.

Do not use the test PayMongo values, array mailer, or demo accounts in a live
environment.
