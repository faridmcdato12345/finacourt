# Booking concurrency UX browser tests

The browser suites exercise the browser experience only. Booking concurrency
is deliberately separate from the PHP concurrency suite in
`tests/Feature/BookingConcurrencyTest.php`. `sales-partner-p1a.spec.js`
exercises activity recording, follow-up scheduling, dashboard visibility, and
the invariant that these operational records do not change protected lead
lifecycle status. `sales-partner-p1b-p1c.spec.js` exercises filtered platform
reporting, private payout-evidence upload plus audit creation, partner/platform
authorization isolation, and the partner statement at a mobile viewport.
`sales-partner-p1d.spec.js` covers the public recruitment form's mandatory
consents and normalization, plus the platform administrator's review workflow
and resulting immutable audit record.

## Safe execution

The helper below performs a destructive reset of **only**
`court_marketplace_test`, seeds the demo venue, starts a short-lived Laravel
server on `127.0.0.1:8010`, and uses the array mailer. It refuses to run on
another database.

```bash
npm ci
npx playwright install chromium
scripts/e2e/run-booking-concurrency-ux.sh
```

The script starts the normal Docker `db` service because MySQL hosts the test
schema too, but every migration, fixture, browser request, and database
assertion uses `APP_ENV=testing` and `court_marketplace_test`. It never sends
mail or calls PayMongo. The temporary server is removed when the command exits.

Run a single browser target if needed:

```bash
scripts/e2e/run-booking-concurrency-ux.sh --project=mobile-chromium
```

## Database assertions

The suite requires `E2E_DB_CHECK=1`, which the helper sets. Each completed
browser scenario queries the test database through a fresh `docker compose`
test container. A UI-only success message is never treated as a passing
result.

## Scope limits

The suite does not open a real hosted checkout, scan a QRPh code, deliver
email, or contact PayMongo. It creates a hosted-payment *hold* with isolated
dummy test credentials, then uses controlled test records for expiry and late
payment-review display states. Provider signature and duplicate-webhook
processing remain covered by the PHP payment concurrency tests.
