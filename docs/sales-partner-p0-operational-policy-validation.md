# Sales Partner P0 operational policy validation

Date: 2026-12-06
Branch: `feature/sales-partner-p0-hardening`
Safety boundary: disposable Docker MySQL databases and Laravel testing only;
no production database, real payout, customer message, or external payment was
used.

## Actual validation results

| Area | Test performed | Expected / actual result | Status |
| --- | --- | --- | --- |
| Pre-P0 command | Rolled P0 back from an isolated MySQL DB, then ran `sales-partners:commission-rule-conflicts` | It reads pre-existing commission-rule data only; completed successfully. | Pass |
| Duplicate payouts | Inserted duplicate non-null historical `payment_reference` values, ran P0 migration | Migration failed before P0 schema creation with the expected reconciliation message. | Pass |
| P0 migration | Reconciled the synthetic duplicate and applied `2026_12_06_000001...` | Applied successfully; post-migration conflict command and `artisan about` succeeded. | Pass |
| Partial MySQL DDL | Retained one new P0 table, removed the migration row/other P0 tables, reran migration | Missing P0 tables and global payout-reference index were recreated safely. | Pass |
| Historical ledger | Migrated activated, Won, reversed, paid, adjustment, recovery, and multiple-legacy synthetic cases | Eight records and `₱515.00` aggregate stayed unchanged; no historical automatic award occurred. | Pass |
| Historical activation decisions | Applied migration with activated cases | Four issued and three requires-review outcomes were created; duplicate legacy activation identified by read-only report. | Pass |
| Historical claims | Included protected, ambiguous, expired, disputed, and attributed records | Unambiguous protected/authoritative claims migrated; expired/disputed claims were not claimed; ambiguity recorded with both lead IDs and no winner. | Pass |
| Resolution security | Laravel feature tests and isolated Playwright flow | An unauthenticated visitor was redirected; a platform admin supplied a written reason and amount; the browser showed `manual_commission_adjustment`; database checks proved exactly one resolution and one append-only entry while the original `no_rule` outcome stayed unchanged. | Pass |
| Payout scope | Two partners attempted same manual reference | Second partner was rejected. Current schema lacks provider/account/recipient fields, so global uniqueness is enforced. | Pass |
| Suspension | Feature cases before lead creation/activation and after approved payout | New acquisition blocked, activation requires review, earned approved payout remains payable. | Pass for covered states |

### Historical database assertions

After migration the isolated database reported:

```text
financial_entries=8
financial_total=515.00
activation_outcomes={issued:4, requires_review:3}
claims=8
claim_conflicts=[ambiguous lead IDs 9,10]
expired_claim_created=false
disputed_claim_created=false
partner_payout_payment_reference_unique=true
```

`php artisan sales-partners:activation-reconciliation-report --exit-zero`
reported the deliberately injected multiple-legacy activation as an unresolved
review record. It made no writes.

## Source and test evidence

- Migration: `database/migrations/2026_12_06_000001_harden_sales_partner_financial_integrity.php`
- Conflict preflight: `app/Console/Commands/ReportSalesPartnerCommissionRuleConflicts.php`
- Historical reconciliation: `app/Console/Commands/ReportSalesPartnerActivationReconciliation.php`
- Immutable outcome workflow: `app/SalesPartners/CommissionLedger.php`,
  `app/Http/Controllers/Platform/ActivationOutcomeResolutionController.php`
- Regression suite: `tests/Feature/SalesPartnerModuleTest.php`
- Browser suite: `tests/E2E/sales-partner-p0.spec.js`

## Commands already run

```bash
docker compose run --rm test php artisan test tests/Feature/SalesPartnerModuleTest.php
# 21 passed, 129 assertions

docker compose run --rm -e DB_DATABASE=sales_partner_p0_verify test php artisan migrate --force
docker compose run --rm -e DB_DATABASE=sales_partner_p0_verify test php artisan migrate:rollback --step=1 --force
docker compose run --rm -e DB_DATABASE=sales_partner_p0_verify test php artisan sales-partners:commission-rule-conflicts

E2E_TEST_FILES=tests/E2E/sales-partner-p0.spec.js \
E2E_SKIP_ASSET_BUILD=1 \
scripts/e2e/run-booking-concurrency-ux.sh
# 1 passed (7.5s), on a fresh court_marketplace_test database
```

The browser run saved the full-page resolution screenshot in Playwright test
output. It used seeded test accounts and a disposable database only.

## Remaining operational blockers and unverified work

1. The focused Laravel tests validate serialized/idempotent behavior, but do
   not replace independent-process race testing for every partner operation.
   The existing booking-concurrency browser suite is separate; a Sales Partner
   multi-process race remains a staging/manual operational check.
2. Suspension after lead creation, after owner registration, before verified
   activation, after commission generation/approval, during payout processing,
   and racing activation should be completed in controlled staging review. The
   documented tests cover the implemented blocking and preservation semantics,
   not every possible timing interleaving.
3. Payout provider, sender, recipient, and timestamp data are not modeled.
   The global-reference rule is safe for the current manual flow but external
   payout provider reconciliation remains procedural.

P0 is therefore **not classified as fully verified**: the browser, migration,
and historical-compatibility checks pass, but genuine independent-process
Sales Partner concurrency and the staging lifecycle exercises above are still
required.

See [sales-partner-p0-migration-and-rollback.md](sales-partner-p0-migration-and-rollback.md),
[sales-partner-p0-manual-validation.md](sales-partner-p0-manual-validation.md), and
[sales-partner-operating-policy-v1.md](sales-partner-operating-policy-v1.md).
