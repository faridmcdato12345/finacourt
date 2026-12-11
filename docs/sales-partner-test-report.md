# Sales Partner Program — test report

Audit date: 2026-12-06
Environment: Docker Compose `test` service, Laravel `RefreshDatabase`; no production database, real mail, notification, payment, or external provider call used.

## Executed command

```bash
docker compose run --rm test php artisan test \
  tests/Feature/SalesPartnerModuleTest.php \
  tests/Feature/AcquisitionAttributionTest.php
```

Result: **27 passed, 266 assertions, 56.97 seconds.** Docker reported pre-existing orphan containers; none were removed or used by this audit.

## Results by scenario

| Scenario | Expected | Actual | Result |
| --- | --- | --- | --- |
| Platform creates isolated partner identity | Existing non-tenant user becomes active partner; payout instructions encrypted; partner cannot use owner/platform dashboards | Passed | Pass |
| Duplicate lead / protection / self-referral / expiry | Same partner blocked; other partner gets a dispute; email self-referral blocked; expired protection no longer blocks | Passed | Pass |
| Suspension | Suspended partner cannot create lead or public trusted referral; dashboard remains available | Passed | Pass |
| Trusted referral | Raw browser marker cannot attribute; issued referral can attribute an owner registration | Passed | Pass |
| Assisted onboarding | Platform verifies actual owner/org/venue relationship; partner receives no tenant membership | Passed | Pass |
| Partner lead authorization | Partner cannot view another partner’s lead; admin override resolves dispute | Passed | Pass |
| Commission creation/idempotency | Configured fixed commission is created after explicit Won transition and repeat award does not make a second normal entry | Passed | Pass |
| Ledger correction | Adjustment, approval, reversal and ledger immutability are audited | Passed | Pass |
| Payout normal lifecycle | Batch reserves entries; approve/mark paid works; paid reversal creates available recovery | Passed | Pass |
| Payout cancellation | Cancelled batch releases available entries | Passed | Pass |
| Platform reporting authorization | Platform-only sales page contains scoped sales data/audit | Passed | Pass |
| Attribution context | Source taxonomy, first/last touch, trusted referral/QR parsing and booking snapshots behave as asserted | Passed | Pass |

## Requested coverage: status and gaps

| Requested audit test | Status in current suite | Notes |
| --- | --- | --- |
| Partner eligibility / separate identity | Covered | Core create/isolation/suspension tests pass. |
| Partner profile updates and payout-details edits | Not covered / feature absent | No tested update path found. |
| Lead registration and field validation | Partially covered | Basic validation and core fields covered; activity/follow-up data model absent. |
| Protection expiry | Covered at model/workflow level | Timestamp moved manually in test; no scheduler exists to test. |
| Duplicate and conflict prevention | Partially covered | Sequential duplicate/dispute is covered; concurrent creation is not. |
| Referral link / QR attribution | Covered | Trusted link vs raw marker covered. |
| Referral persistence/expiry/revocation | Partially covered | Lookback expiry code exists; token revocation/single-use recipient binding are absent. |
| Registration → attribution → activation → commission | Partially covered | Test explicitly calls `Activated → Won`; it does not show a commission after the normal activation endpoint alone. |
| Commission rules and effective dates | Partially covered | Rule snapshot/idempotency covered; overlap and concurrent award behavior not covered. |
| Commission approval/rejection/reversal | Partial | Approve/reverse/adjust covered. No reject state exists. |
| Payout generation/approval/paid/cancel | Partial | Sequential normal paths covered. No concurrent transitions/evidence/financial provider test. |
| Payout reconciliation / evidence | Missing | No implementation or tests found. |
| Audit trail verification | Partial | Action records tested in selected flows; completeness/tamper/security exports are not. |
| Partner dashboard | Partial | Basic response properties covered; no browser/UI end-to-end test. |
| Platform analytics/filter/export | Partial | Admin response/arrays covered; advanced analytics absent. |
| Notifications / email / queue | Missing | No sales partner delivery implementation found. |
| Scheduler / automation | Missing | No sales-partner scheduled command found. |
| Browser E2E journey | Missing | No Sales Partner Playwright/browser spec found. |

## Defects discovered during audit

1. **High — activation does not automatically earn the activation commission.** `LeadManager::activate()` ends with status `Activated` and audit only (`app/SalesPartners/LeadManager.php:181–196`). `CommissionLedger::awardActivation()` requires status `Won` (`app/SalesPartners/CommissionLedger.php:22–25`) and it is called only in `transition(... Won ...)` (`LeadManager.php:122–124`). Existing test demonstrates the second action is needed (`SalesPartnerModuleTest.php:192–203`).
2. **High — payout state transition race.** `markPaid()` checks status before acquiring its lock and does not verify it again under that lock (`PartnerPayoutService.php:81–103`). Similar non-atomic transitions exist in `approve()` and `cancel()`.
3. **Medium — duplicate lead race.** Lead dedupe is query-then-create without a transaction/unique constraint (`LeadManager.php:30–57`; migration line 33).
4. **Medium — referral attribution registration race/error handling.** Registration attribution performs lead update and attribution create without a transaction/unique-conflict recovery (`PartnerRegistrationAttributor.php:37–88`).
5. **Medium — multiple active commission rules may stack.** Ledger creates an entry for every effective active rule and no overlap control was found (`CommissionLedger.php:35–75`).

## Fixes applied

None. This was an audit-only task. No application code, migrations, configuration, tests, database data, branches, commits, or external systems were changed.

## Remaining test risks

- MySQL concurrent transaction behavior has not been exercised for lead claims, attribution, commission issuance, or payout state changes.
- No actual sandbox mail/queue notification lifecycle exists for sales partners to validate.
- No browser coverage validates partner/platform UI forms, CSRF/validation feedback, or deep-link/QR journeys.
- No performance/load testing covers dashboard/report queries or large lead/ledger datasets.
- The existing suite uses a test database and test fakes; it does not establish production scheduler health, storage encryption key continuity, or backup/audit retention behavior.
