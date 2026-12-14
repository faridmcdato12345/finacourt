# Sales Partner P1D — Release Checklist

Date: 2026-12-14 (Asia/Singapore)

## Candidate scope

- Public `/sales-partners` recruitment landing, form, draft legal terms, verification, private status tracking, withdrawal, and secure activation (with existing-player `current_password` ownership verification).
- Platform-admin application review queue (with persisted review notes and immutable audit events) and recruitment settings.
- New migration: `2026_12_13_000001_create_sales_partner_recruitment_tables` (filename retained; sorts lexicographically **before** P1C `2026_12_13_000002_create_partner_payout_evidence_table` on fresh installs and applies cleanly in the next batch on upgrades from deployed P0/P1C with no FK dependency on P1C).
- No modification of existing deployed migrations or CI/CD workflows.
- No new payout mechanism, payment provider behavior, percentage commission, or court-owner earnings policy.

## Before any staging deployment

1. [x] Run PHP syntax validation (`php -l`, 15 files) and whitespace checks (`git diff --check` + 28 untracked files): clean, exit code 0.
2. [x] Run the targeted P1D feature suite against disposable MySQL: **16 tests, 136 assertions**, exit code 0.
3. [x] Run the combined P1D + P0/P1 Sales Partner, attribution, and owner-payout regression suite against disposable MySQL: **94 tests, 891 assertions**, exit code 0.
4. [x] Run the full independent-process MySQL concurrency suite (`scripts/testing/run-sales-partner-concurrency.sh`): **25 scenarios, 274 assertions**, exit code 0, 0 worker errors (18 P0 + 7 P1D including live verified-venue threshold transition race).
5. [x] Verify fresh migration and upgrade migration from pre-P1D P0/P1C on uniquely named disposable MySQL schemas while preserving representative users, partners, leads, commissions, payouts, activation outcomes, and payout evidence, with `public_recruitment_enabled = false`.
6. [x] Build fresh local production frontend assets (`vite v8.2.2`, 3,086 modules) and run the focused P1D Playwright browser scenario (`tests/E2E/sales-partner-p1d.spec.js`): **1 passed (10.8s)**, verifying review-note persistence and audit metadata.
7. [ ] Verify the migration on a real staging database backup and inspect tables, foreign keys, unique indexes, and status-token expiry behavior.
8. [ ] Confirm staging configuration isolation (isolated staging DB, PayMongo sandbox, `APP_ENV=staging`, queue & scheduler running, controlled email recipients/safe transport, and staging-domain links).
9. [ ] Confirm recruitment remains disabled by default (`public_recruitment_enabled = 0`) until a platform administrator intentionally enables it for controlled testing.
10. [ ] Review draft Sales Partner terms, privacy/consent/data-retention requirements, and applicant-support ownership.
11. [ ] Verify capacity and verified-venue threshold values with the founder before any public opening.

## Deployment notes

- Create and verify a compressed staging MySQL backup before migration: confirm SQL dump exit code 0, non-empty output, `gzip -t`, SHA-256 checksum, restrictive permissions (`0600`), and backup location. Compression validity is not a restore test.
- Run migrations once under normal deployment locking; do not run competing migrations or workers that may write applications during deployment.
- Do not delete or rewrite application/audit history to resolve duplicate applications.
- Activation, status, and verification tokens are stored hash-only and must never be logged in plaintext.
- Rejecting an application clears obsolete verification/activation token hashes and releases capacity/re-application keys while preserving immutable audit history and private status lookup.
- An expired approval stops consuming capacity, while remaining historical data.
- **CI/CD workflow preflight gap:** `.github/workflows/deploy-staging.yml` explicitly preflights only P0/P1A/P1C Sales Partner migrations and post-deploy verifies only P1 routes/pages. Do **not** assume the workflow ran a P1D maintenance stop or backup. Manually capture staging backup + checksum, `migrate:status`, running Docker image IDs, `/up` + web health checks, queue/scheduler startup, public recruitment routes, protected admin routes, public Vite manifest (including P1D pages), runtime logs, and `public_recruitment_enabled = 0` before enabling recruitment.

## Release gate

**P1D RELEASE CANDIDATE READY FOR CONTROLLED STAGING DEPLOYMENT (pending local commit approval).** All local static checks, fresh production frontend build, focused P1D browser scenario, targeted P1D feature suite (16/136), combined P0/P1/P1D regression suite (94/891), independent-process MySQL concurrency suite (25/274), and disposable fresh + P0/P1C upgrade migration checks passed against the final working tree. Local Git commit authorization, controlled staging deployment/manual VPS verification, controlled-email validation, legal/draft-terms review, founder manual acceptance, and production authorization remain mandatory gates. Recruitment is disabled by default and must not be publicly enabled before those gates are complete.
