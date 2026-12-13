# Sales Partner P1 controlled staging release report

## Release scope

- Release branch: `staging-sales-partner-p1-integration`
- P0 staging baseline: `c4a32ba7e41ca2ece9484e7e6f8d61197fd27927`
- Approved P1 source candidate: `7d2a8679c107b2b61659c3c8979985f102fd6fad`
- Integrated P1 source revision: `602a940` (content-equivalent cherry-pick on the
  deployed P0 staging baseline)
- Verification date: December 13, 2026 (Asia/Singapore)

This report is prepared before the authenticated staging push. The final GitHub
Actions run ID, deployed revision, and staging health evidence must be recorded
after the push succeeds. This document does not claim that founder manual
acceptance or production approval has occurred.

## Reviewed change set

The approved P1 application source is content-equivalent to the approved P1
candidate, excluding only the staging deployment safeguards documented below.
It contains P1 partner lead operations, platform operations reporting, partner
financial statements, and private payout evidence. The two additive P1
migrations are:

1. `2026_12_12_000001_create_sales_partner_operations_tables`
2. `2026_12_13_000002_create_partner_payout_evidence_table`

No deployed P0 migration was altered. P1 neither changes the fixed-PHP
activation-commission policy nor enables percentage, automated, or real-world
partner compensation.

## Staging deployment safeguards added

`deploy-staging.yml` now treats all three Sales Partner migrations as one
explicit release gate:

1. `2026_12_06_000001_harden_sales_partner_financial_integrity` (P0)
2. `2026_12_12_000001_create_sales_partner_operations_tables` (P1)
3. `2026_12_13_000002_create_partner_payout_evidence_table` (P1)

If any is missing, the deployment stops web, app, queue, and scheduler services
before taking a restricted, compressed MySQL backup and performing financial
preflights. `set -Eeuo pipefail` ensures a failed `mysqldump` fails the backup
pipeline even when compression succeeds. The script checks for a non-empty
backup, validates the gzip stream, writes a SHA-256 checksum, and limits backup
and checksum permissions to the owner. A failed migration deliberately leaves
application services stopped; MySQL DDL may implicitly commit, so operators
must not perform a blind rollback or restore financial data.

The duplicate payout-reference preflight counts duplicate groups without
printing reference values. A query failure, non-numeric response, or count
above zero exits non-zero and blocks deployment. Historical records are never
automatically changed.

`docker-compose.staging.yml` adds the named `private_uploads` volume for
`storage/app/private` to app, queue, and scheduler services. It is deliberately
absent from the web service. P1 payout evidence therefore survives app-service
recreation and remains outside the public upload volume and web document root.

The existing GitHub Actions concurrency group is retained:

```yaml
group: finacourt-staging
cancel-in-progress: false
```

This serializes staging deployments and does not cancel an active migration.

## Local verification before push

| Check | Actual result |
| --- | --- |
| Workflow YAML parse (`yaml.safe_load`) | Passed |
| Extracted remote deployment shell (`bash -n`) | Passed |
| Staging Compose configuration (`docker compose ... config`) | Passed; private volume is mounted only by app/queue/scheduler |
| Whitespace validation (`git diff --check`) | Passed |
| Fresh production frontend build (`npm ci && npm run build`) | Passed; Vite built 3,083 modules |
| Targeted P1 PHP regression | Passed: 302 assertions, 36 test-run warnings, 0 failures |
| Original P1 full acceptance / migration compatibility | Previously accepted: 103 tests, 1,187 assertions; 3 browser scenarios; P0-to-P1 historical migration compatibility passed |

The targeted regression used a disposable local MySQL Docker database and was
removed after completion. Its legacy database initializer required a temporary
test-only override because the current MySQL image rejects the inherited root
password setup; this is a test harness limitation, not a P1 application or
staging configuration change. No staging or production database was accessed.

The fresh npm dependency audit still reports 7 upstream advisories (5 high,
2 critical). No dependency upgrade was introduced during this controlled
release because it would expand the approved P1 scope.

## Deployment and founder-validation prerequisites

Before pushing, confirm GitHub Actions credentials and the staging deployment
workflow are available. After the automatic staging workflow finishes, record:

- GitHub workflow run ID and successful conclusion;
- deployed commit equal to the pushed integration revision;
- backup, integrity, P0/P1 migration gate, financial preflight, service-start,
  and `/up` health-check evidence;
- `php artisan migrate:status` showing both P1 migrations as applied;
- `php artisan sales-partners:commission-rule-conflicts` returning success;
- queue/scheduler health and the private evidence-volume mount;
- staging-only database/payment/email configuration.

Founder manual acceptance must use five synthetic accounts only: platform
administrator, Sales Partner A, Sales Partner B, prospective venue owner, and
ordinary player. Use sandbox payment references and controlled mailboxes. Do
not execute real transfers, real customer emails, or production actions.

## Current release decision

**P1 STAGING RELEASE PREPARED — AWAITING AUTHENTICATED PUSH AND AUTOMATED
STAGING DEPLOYMENT.**
