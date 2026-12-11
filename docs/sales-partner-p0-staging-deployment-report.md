# Sales Partner P0 controlled staging deployment report

Date: 2026-12-12

## Status

**STAGING DEPLOYMENT GATE VERIFIED — READY FOR AUTHENTICATED PUSH**

The Sales Partner P0 source candidate has passed its isolated automated
acceptance. A fast-forward-compatible staging integration has been prepared
locally, but no remote staging branch, staging database, containers, queues,
assets, or configuration have changed. This is not a deployment report that
claims target-environment success.

## Revisions

| Item | Revision | State |
| --- | --- | --- |
| Staging baseline | `522ea4f97a7a38c0104897ba4c613518191cbd90` | Current `origin/staging` at the time of this report |
| Reviewed P0 candidate | `4eeea542ae49622d8ce7587a473035b3c7eeebda` | Locally committed, P0-only |
| Deployment safeguard | `891f1ab` | Local only; pre-migration backup/conflict gate |
| Release documentation | Subsequent local commits | Local only; same fast-forward-only integration branch |
| Production | N/A | Not accessed or modified |

The integration is a fast-forward from the staging baseline. No force push,
merge into `main`, production access, real payment, or real partner payout was
performed.

## Candidate scope review

The P0 candidate contains only Sales Partner hardening: lead attribution and
ownership protection, activation idempotency, fixed-PHP commission integrity,
payout-reference locks/uniqueness, platform/partner UI and routes, tests, and
release documentation. The new migration is:

`database/migrations/2026_12_06_000001_harden_sales_partner_financial_integrity.php`

Open Play, booking/payment, QR Ph, maps, PWA/navigation, marketplace, and
general styling work from the original dirty worktree were excluded. Percentage
discounts elsewhere remain promotions or loyalty behavior; Sales Partner P0
does not add or enable percentage partner commissions and does not change court
owner earnings.

## Automated evidence already accepted

| Check | Actual result |
| --- | --- |
| Combined Sales Partner feature/regression suites | 88 passed, 1,015 assertions |
| Independent disposable-MySQL contention suite | 18 passed, 192 assertions |
| Fresh production frontend build | `npm ci && npm run build` completed; Vite 8.2.2, 3,079 modules |
| Fresh-asset Sales Partner Playwright suite | 3 passed |

These results are isolated candidate evidence, not staging smoke-test results.

## Deployment safeguard prepared

The staging workflow now detects whether the P0 migration is recorded. When it
is not, it performs these actions **before** starting the new application
containers and before running `migrate --force`:

1. Creates a restrictive-permission SQL backup outside the Git checkout at
   `$HOME/backups/finacourt-staging/` using `mysqldump --single-transaction
   --routines --events`.
2. Confirms the archive is non-empty, validates it with `gzip -t`, and records
   its SHA-256 checksum.
3. Runs `php artisan sales-partners:commission-rule-conflicts` from the
   candidate image.
4. Queries for duplicate non-null `partner_payouts.payment_reference` values.
5. Only then runs `php artisan migrate --force`; application, queue, and
   scheduler services are started afterwards.

The migration itself detects duplicate payout references before DDL. The
workflow check is a defense-in-depth preflight, not a replacement for it.

## Target-environment checks not executed

The following are pending and must be recorded during the actual staging
deployment. They were not run from this workspace:

- staging backup existence, archive validation, checksum, retention location,
  and a tested restoration procedure;
- duplicate payout-reference query result and commission-rule conflict result;
- pending migration state and migration completion;
- P0 tables/indexes and migration row;
- app, web/proxy/TLS, queue worker, scheduler, and mail-sandbox health;
- target staging smoke tests and founder manual workflow.

## Final deployment-gate verification

The following checks were run locally against the deployment-only diff on
2026-12-12. They used no staging or production connection.

| Check | Result |
| --- | --- |
| Workflow YAML parse | Passed with PyYAML |
| Remote Bash payload syntax | Passed with `bash -n` |
| Workflow/shell linter | `actionlint` and `shellcheck` were not installed; YAML parse, Bash syntax, and static gate assertions were used instead |
| Rendered staging Compose configuration | Passed with disposable environment values and `docker compose config --quiet` |
| Mocked backup success path | Passed: non-empty gzip archive, `gzip -t`, SHA-256 sidecar, and `0600` archive/sidecar permissions |
| Mocked dump failure | Passed: `set -Eeuo pipefail` caused the backup pipeline to fail even though gzip could consume an empty stream |
| Mocked compressor failure | Passed: the backup pipeline failed |
| Disposable MySQL duplicate-reference preflight | Passed: zero groups allowed; one group blocked; database query failure returned non-zero; no references were emitted |
| Migration-state guard | Passed: only exact `0` and `1` counts are accepted; query/invalid/unexpected output blocks deployment |
| Migration failure ordering | Passed: a non-zero migration prevents the service-start step |
| Deployment concurrency/isolation structure | Passed: non-cancelling `finacourt-staging` Actions concurrency group, staging project name, staging runtime environment, separate Compose volumes, private network, and loopback staging port were verified |

`gzip -t` verifies the compressed archive format only. It is not evidence that
the SQL dump can be restored. A staging restore rehearsal remains a required
manual release gate and has not been performed.

## Authentication requirement

The prior authorized non-force push attempt to `origin/staging` could not
authenticate:

- Git HTTPS has no credential helper, token, or configured credential in this
  execution environment.
- The available local SSH identity is not accepted by GitHub.
- Direct SSH access to the staging host is not available from this environment.

No workaround that would expose credentials has been attempted. The deployment
gate itself is verified; connect an authorized GitHub account/credential in the
execution environment, or have an authorized release operator push the reviewed
local revision after independently reviewing it. Do not provide a personal
access token in chat.

## Required staging sequence after the blocker is resolved

1. Confirm `origin/staging` is still an ancestor of the prepared integration;
   if it moved, rebase/merge only after reviewing the delta.
2. Non-force push the prepared integration revision to `staging`.
3. Watch the `Deploy Staging` workflow. Confirm its backup/preflight gate
   completes before the migration step.
4. Record the backup path/checksum and the P0 migration result. If any preflight
   fails, stop: do not force migration, edit the migrations table, or hide the
   failure with `--exit-zero`.
5. Verify app, queue, scheduler, proxy/TLS, mail sandbox, and P0 tables/indexes.
6. Run the founder checklist in
   [sales-partner-p0-manual-validation.md](sales-partner-p0-manual-validation.md)
   using only its synthetic accounts and sandbox payout reference.
7. Record screenshots, mail-catcher message ID, lead/venue/commission/payout
   IDs, duplicate-reference rejection, suspension/reactivation audit records,
   and cross-role authorization results.

## Recovery restrictions

If the migration fails after partial DDL, stop the release and preserve the
error, schema state, and migration row status. Do not blindly retry, delete
financial history, manually insert a migration row, or run a blind rollback.
Use the validated staging backup or a reviewed forward repair only after the
cause and actual schema objects are known. Production remains outside this
authorization.

## Founder validation readiness

The detailed founder guide is ready but not performed. It covers a platform
administrator, Sales Partner A, Sales Partner B, prospective venue owner, and
ordinary player; partner activation, duplicate lead dispute, trusted referral,
secure link, onboarding, verified activation, commission approval, sandbox
manual payout, duplicate payout-reference prevention, suspension/reactivation,
and cross-role authorization. See
[sales-partner-p0-manual-validation.md](sales-partner-p0-manual-validation.md).
