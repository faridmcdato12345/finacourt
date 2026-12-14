# Sales Partner P1D — Testing Report

Date: 2026-12-14 (Asia/Singapore)

## Candidate

- Worktree: `/home/farid/mahkama-sales-partner-p1d`
- Branch: `feature/sales-partner-p1d-recruitment`
- Baseline: `59a54e5b388063a29952d66add1feedae3428c79`
- Status: local release candidate verified; no Git commit, push, merge, deployment, or production action has been performed.

## Implemented coverage

`tests/Feature/SalesPartnerRecruitmentTest.php` covers the P1D lifecycle and safeguards against disposable MySQL (16 tests, 136 assertions):

- public recruitment disabled by default and form unavailable when closed;
- verified-email submission, normalization, duplicate identity privacy, and queued verification mail;
- one-time verification links moving applications to `pending_review`;
- private, expiring status links and applicant withdrawal;
- non-enumerating status-link requests;
- capacity reservation on approval and capacity release when activation expires;
- activation into exactly one Sales Partner profile without commission creation, plus `SalesPartnerApplication::partnerProfile()` relationship resolution (`sales_partner_profile_id`) and activation replay rejection;
- existing-player activation requiring `current_password` verification without password overwrite (blocking activation-token-only login bypass), while venue-owner and platform-admin accounts are refused;
- platform authorization (unauthenticated redirect + non-admin 403 across applications and recruitment settings) and immutable `application.under_review` audit events persisting administrator review notes;
- capacity conflict prevention during approval;
- pending and rejected applicants denied access to `/partner/*` routes;
- rejected applications clearing obsolete verification/activation token hashes and expiries while retaining private status lookup and blocking activation of previously issued tokens;
- expired activation tokens refused via HTTP (`410`) and service (`ValidationException`);
- suspended Sales Partners blocked from re-application, approval, and activation;
- existing active Sales Partners remaining operational while public recruitment is closed; and
- visible validation error feedback on both public application and activation forms without disclosing sensitive account state.

## Final release-gate defect corrections

Five defects identified during recovery audit were corrected before final verification:

1. **Eloquent relationship foreign key:** `SalesPartnerApplication::partnerProfile()` now explicitly specifies `'sales_partner_profile_id'` instead of relying on Laravel's default `partner_profile_id` inference.
2. **Admin review-note submission:** `resources/js/Pages/Platform/Sales/ApplicationShow.vue` now submits `{ note: note.value }` for the `review` (`Mark under review`) action as well as `approve` and `reject`.
3. **Rejected-application token cleanup:** `RecruitmentApplicationManager::reject()` now nulls `email_verification_token_hash`, `email_verification_expires_at`, `activation_token_hash`, and `activation_expires_at` alongside `active_email_key` and `capacity_reserved_at`, while keeping `status_token_hash` readable and audit events immutable.
4. **Public form validation feedback:** `resources/views/marketplace/sales-partners/apply.blade.php` and `resources/views/marketplace/sales-partners/activate.blade.php` now display visible top-level and field-level validation feedback without exposing existing-account status.
5. **Existing-player activation authentication & UX:** `SalesPartnerActivationController`, `RecruitmentApplicationManager`, and `activate.blade.php` now detect an existing account after validating the secret one-time token, prompt for `current_password` (not a discarded new password), and verify `Hash::check($currentPassword, $user->password)` inside the locked transaction before activating or logging in — preventing activation tokens alone from bypassing existing-account authentication.

## Verification performed (final working tree)

All commands ran against the isolated P1D Compose environment (`COMPOSE_PROJECT_NAME=finacourt-p1d`, `DB_PORT_FORWARD=33306`, `APP_PORT=8001`, `VITE_PORT=5174`, `MYSQL_ONETIME_PASSWORD=false`).

| Check | Result | Evidence |
| --- | --- | --- |
| PHP syntax validation | Passed (exit 0) | `php -l` passed across all 15 modified/new PHP files (`routes/web.php`, enums, controllers, mail, models, domain services, migration, feature & integration tests). |
| Patch & untracked whitespace check | Passed (exit 0) | `git diff --check` returned clean; all 28 untracked files checked with 0 trailing-whitespace or conflict-marker issues. |
| Fresh disposable MySQL migration | Passed (exit 0) | Uniquely named schema (`court_marketplace_p1d_fresh_*`, dropped on cleanup) ran all 72 migrations cleanly. Confirmed `sales_partner_recruitment_settings` (`id = 1`) seeded with `public_recruitment_enabled = false`, `auto_close_at_verified_venues = true`, `verified_venue_threshold = 50`, `max_active_partners = null`; unique index on `active_email_key` (`Non_unique = 0`) and foreign key `sp_app_event_application_fk` verified. |
| Upgrade migration from P0/P1C | Passed (exit 0) | Uniquely named schema (`court_marketplace_p1d_upgrade_*`, dropped on cleanup) migrated all 71 pre-P1D migrations in batch 1, seeded 4 users, 1 partner profile, 1 lead, 1 commission entry, 1 paid payout (`UPG-REF-20261214`), 1 activation outcome, and 1 payout-evidence record (`sha256` recorded), then applied `2026_12_13_000001_create_sales_partner_recruitment_tables` in batch 2. All pre-existing counts, payout reference, and evidence SHA-256 matched 100%, P1D tables were created, and `public_recruitment_enabled` remained `false`. |
| Targeted P1D feature suite | Passed (exit 0) | `tests/Feature/SalesPartnerRecruitmentTest.php`: **16 tests, 136 assertions** (71.38s) on disposable MySQL. |
| Combined P1D + P0/P1 regression | Passed (exit 0) | 7 suites (`SalesPartnerRecruitmentTest`, `SalesPartnerModuleTest`, `AcquisitionAttributionTest`, `AnalyticsAttributionTest`, `OwnerPayoutPolicyTest`, `SalesPartnerOperationsTest`, `SalesPartnerReportingAndStatementsTest`): **94 tests, 891 assertions** (144.58s) on disposable MySQL. |
| Independent-process MySQL concurrency | Passed (exit 0) | `scripts/testing/run-sales-partner-concurrency.sh`: **25 scenarios, 274 assertions** (170.79s), 0 worker errors — 18 P0 scenarios plus 7 P1D scenarios (10 forked processes each, distinct MySQL connection IDs), including a live verified-venue threshold transition race (`created: 1` in-flight before closure, `rejected: 8` including all 5 commit-barrier post-boundary workers, `errors: 0`). |
| Frontend production build | Passed (exit 0) | `docker compose run --rm --no-deps -T node sh -lc 'npm ci && npm run build'`; Vite v8.2.2 transformed 3,086 modules in 3.92s; verified `Applications.vue`, `ApplicationShow.vue`, and `RecruitmentSettings.vue` in `public/build/manifest.json`. |
| Focused P1D Playwright browser test | Passed (exit 0) | `E2E_PORT=8011 E2E_CONTAINER=finacourt-p1d-e2e E2E_TEST_FILES=tests/E2E/sales-partner-p1d.spec.js E2E_SKIP_ASSET_BUILD=1 scripts/e2e/run-booking-concurrency-ux.sh`: **1 passed (10.8s)** using the fresh build, verifying public submission, consent, normalization, admin review, `review_note` persistence, and `application.under_review` audit-event note metadata. |

## Migration filename and ordering

- Filename retained: `database/migrations/2026_12_13_000001_create_sales_partner_recruitment_tables.php`.
- **Fresh installation order:** Laravel orders migrations lexicographically, so `2026_12_13_000001_create_sales_partner_recruitment_tables` runs immediately after `2026_12_12_000001_create_sales_partner_operations_tables` and **before** P1C `2026_12_13_000002_create_partner_payout_evidence_table` (there is no foreign-key dependency between P1D and P1C).
- **Upgrade order from deployed P0/P1C:** `2026_12_13_000002_create_partner_payout_evidence_table` is already recorded in batch 1; Laravel detects `2026_12_13_000001_create_sales_partner_recruitment_tables` as pending and applies it cleanly in the next batch without modifying any existing tables or records.

## Test-environment notes

- `docker/mysql/init-test-database.sh` changed from `set -eu` to `set -e` with an explanatory comment so MySQL's entrypoint sourcing works reliably on fresh disposable databases. This is a test-bootstrap correction only.
- PHPUnit reports non-fatal warnings (`16` / `94` / `25`) because `tests/TestCase.php` reads an intentionally absent ignored `.env` file in this clean worktree while Docker supplies test environment variables; all assertions and exit codes are unaffected.
- Prior browser defects (`middle_name`/`occupation` optionality and `application.under_review` audit event name) remain resolved alongside the newly fixed review-note persistence check.

## Financial-scope verification

P1D does not add, enable, or calculate percentage commissions. Submission, email verification, approval, and account activation create **0** `commission_entries` and **0** `partner_payouts`. Activation delegates to `ManageSalesPartner::create()`, which creates an active partner profile and audit event only. All P0/P1A–P1C guarantees (verified venue activation as qualifying event, immutable activation outcomes, explicit admin commission approval, global payout-reference uniqueness, lead ownership protection, accurate statements, private authorized payout evidence, and court-owner earnings isolation) passed in the 94-test regression suite and 25-scenario concurrency suite.

## Safeguard evidence

| Safeguard | Implementation & verification evidence |
| --- | --- |
| Closed by default & server enforced | Migration seeds `public_recruitment_enabled = false`; verified in fresh/upgrade migration checks, feature tests, and concurrent settings-closure race. |
| Verification before review | Hash-only 24h single-use verification token; replay and expiry enforced and tested. |
| Private status & withdrawal | Hash-only 30-day status link; non-enumerating status-link request; safe withdrawal releases capacity and `active_email_key`. |
| Mandatory admin approval & activation token safety | Activation requires `status === Approved`; 7-day single-use hash-only token; expired (`410`/exception), replayed (`404`/exception), and rejected-application tokens (cleared on rejection, `404`) all verified. |
| Duplicate prevention | Unique `active_email_key` for active applications; unique `sales_partner_profiles.user_id`; verified in feature + independent-process MySQL concurrency tests. |
| Capacity & verified-venue threshold | `RecruitmentEligibility` locks singleton settings row (`id = 1`) and performs materialized locking reads in `usedCapacity(lock: true)`. Final-slot approval race, settings-closure race, already-at-threshold race, and live venue-threshold transition race all passed under 10 independent MySQL processes. |
| Existing-account & suspended-partner safety | Existing players must verify `current_password` inside the locked activation transaction without overwriting their password; venue owners, platform admins, and suspended partners are blocked; pending/rejected applicants receive `403` on `/partner/*`; existing active partners remain operational while recruitment is closed. |
| Unauthorized access protection | Unauthenticated requests redirect to login; non-admin users receive `403` on all application review/mutation endpoints and recruitment settings `GET`/`PUT`. |
| Financial isolation | Zero commission or payout entries created across submission, verification, approval, and activation; 94-test financial/attribution regression suite and 25-scenario concurrency suite passed. |

## Remaining risks

1. Controlled staging validation remains mandatory (real staging-domain email delivery to controlled test recipients, public form, verification/status links, admin review/approval, new & existing-player activation, and cross-role checks using synthetic accounts only).
2. Production recruitment must remain disabled until draft Sales Partner terms, privacy/data-retention policy, capacity/threshold targets, and operational staffing are approved by the founder.
3. `npm ci` reports 7 pre-existing dependency-audit findings (5 high, 2 critical), untouched in this scoped P1D release candidate.
4. `.github/workflows/deploy-staging.yml` explicitly preflights Sales Partner migrations only through P1C (`2026_12_13_000002_create_partner_payout_evidence_table`) and verifies only P1 routes/pages. Although `php artisan migrate --force` will still execute the P1D migration, the P1D migration does not trigger the workflow's automatic stop/backup/preflight branch. Manual backup and runtime verification in `docs/sales-partner-p1d-staging-checklist.md` are mandatory before enabling recruitment. CI/CD workflow changes remain out of scope for this release candidate.
