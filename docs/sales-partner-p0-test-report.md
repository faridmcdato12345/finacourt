# Sales Partner P0 automated test report

Date: 2026-12-11

Branch: `feature/sales-partner-p0-hardening`
Environment: Docker Compose, Laravel testing environment, disposable MySQL databases only.

## Final result

**Automated P0 acceptance: passed.** No real charges, emails, payout transfers, or production data were used.

| Test layer | Result | Evidence |
| --- | --- | --- |
| Feature and integration regressions | Passed | 61 tests, 585 assertions |
| Independent MySQL contention tests | Passed | 18 tests, 192 assertions |
| Real browser lifecycle / authorization | Passed | 3 Playwright scenarios |

## Commands and actual results

```bash
docker compose --profile tools run --rm -T \
  -e APP_ENV=testing -e DB_DATABASE=court_marketplace_test \
  test php artisan test \
  tests/Feature/SalesPartnerModuleTest.php \
  tests/Feature/AcquisitionAttributionTest.php \
  tests/Feature/OwnerAcquisitionLandingTest.php \
  tests/Feature/OwnerPayoutPolicyTest.php
# PASS: 61 passed (585 assertions), 69.52s

scripts/testing/run-sales-partner-concurrency.sh
# PASS: 18 passed (192 assertions), 155.62s

E2E_TEST_FILES=tests/E2E/sales-partner-p0.spec.js \
E2E_SKIP_ASSET_BUILD=1 \
scripts/e2e/run-booking-concurrency-ux.sh
# PASS: 3 passed, 30.8s
```

The browser runner starts from an isolated test database, uses `MAIL_MAILER=array` and dummy PayMongo configuration. It cannot deliver a real email or initiate a live payment.

## Coverage and outcomes

| Scenario | Expected result | Actual result |
| --- | --- | --- |
| Inactive and duplicate lead eligibility | One authoritative claim; a duplicate becomes a readable dispute | Passed |
| Referral attribution | Raw partner markers do not attribute; issued links create protected attribution | Passed |
| Partner suspension | New leads/referrals/awards are blocked without corrupting earlier records | Passed |
| Marketing/contact protections | Opt-out, cooldown, private account ownership, and visibility boundaries remain enforced | Passed by existing module regressions |
| Rule selection | One effective rule applies; legacy overlapping rules fail closed | Passed |
| Fixed and percentage values | Invalid or ambiguous commission values are rejected; valid values calculate once | Passed |
| Activation lifecycle | One immutable initial outcome; repeat activation remains idempotent | Passed |
| Manual activation resolution | Same decision is idempotent; a conflicting later decision is rejected | Passed |
| Payout lifecycle | Reserve, approve, pay, retry, cancel, and reversal follow the state policy | Passed |
| Provider reference integrity | A reference may settle only one payout; same-payout retry is harmless | Passed |
| Browser onboarding to payout | Partner lead, owner handoff, activation, commission, and payout appear in their correct UIs | Passed |
| Authorization | Anonymous, ordinary owner, and partner users cannot use platform sales controls | Passed |
| Mobile and keyboard UX | Sales Partner P0 browser surfaces remain operable in covered Playwright paths | Passed |

The focused regression suite also retains coverage for existing acquisition, assisted-owner landing, and owner payout-policy behavior.

## Defects found and fixed during this acceptance run

1. **Trusted referral/manual claim race:** trusted referrals and manually added leads did not share the same dedupe lock. Both paths now use the same lead lock, preventing double attribution.
2. **Activation-resolution mutation risk:** a later conflicting resolution could be treated as a repeat. Exact repeats are now idempotent, but a different amount or reason produces a validation error and does not rewrite financial history.
3. **Partner-status race:** suspension/reactivation was not serialized with related policy checks. Status changes now reload the profile under a row lock.
4. **Unsafe concurrency test cleanup:** the independent test script could be too broad when cleaning up. It now creates and drops only the disposable database that it owns and refuses unsafe targets.
5. **Browser lifecycle gaps:** the E2E suite now covers the real partner, owner, and platform-admin screens through lead registration, activation, commission, payout, and verification boundaries.

## Remaining risks

- Automated tests intentionally do not prove third-party payout delivery, email deliverability, or real payment-provider callbacks.
- Production/staging operator permissions and audit practice still require the controlled checklist below.
- Existing historical commission-rule conflicts are intentionally blocked for manual remediation; FinACourt does not guess which rule should win.

## Controlled staging checklist

See [sales-partner-p0-manual-validation.md](sales-partner-p0-manual-validation.md).
