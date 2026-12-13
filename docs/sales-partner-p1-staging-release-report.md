# Sales Partner P1 controlled staging release report

## Release scope

- Release branch: `staging-sales-partner-p1-integration`
- P0 staging baseline: `c4a32ba7e41ca2ece9484e7e6f8d61197fd27927`
- Approved P1 source candidate: `7d2a8679c107b2b61659c3c8979985f102fd6fad`
- Integrated P1 source revision: `602a940` (content-equivalent cherry-pick on the
  deployed P0 staging baseline)
- Final staging integration revision: `3626a4f0d790b5b565ef24a2a73bcd4215456b81`
- Verification date: December 13, 2026 (Asia/Singapore)

This report records the controlled staging push and automated deployment. It
does not claim that founder manual acceptance or production approval has
occurred.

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

## Deployment evidence

| Item | Verified evidence |
| --- | --- |
| Remote staging history | Fast-forwarded from `c4a32ba7e41ca2ece9484e7e6f8d61197fd27927` to `3626a4f0d790b5b565ef24a2a73bcd4215456b81` |
| Automated deployment | GitHub Actions **Deploy Staging** run [`49097721102`](https://github.com/faridmcdato12345/finacourt/actions/runs/49097721102), conclusion **success** |
| Workflow target | Workflow metadata reports `headSha` `3626a4f0d790b5b565ef24a2a73bcd4215456b81` |
| Staging health | `https://staging.finacourt.asia/up` returned HTTP 200 on December 13, 2026 |
| Fresh deployed frontend | Workflow rebuilt app and web images; build log includes the P1 Sales Operations asset |
| Migration/preflight gate | The successful deployment executed the three explicit migration-state queries. The remote script is fail-closed for any query error, duplicate payout-reference group, backup failure, preflight failure, migration failure, service-start failure, or health-check failure. |

The workflow’s remote shell output does not print successful backup paths,
migration status rows, queue/scheduler status, or environment values. Direct
staging SSH access was not available from this isolated release worktree, so
the following checks are **not independently verified here** and must be
performed by the founder before manual acceptance:

- `php artisan migrate:status` shows both P1 migrations as **Ran**;
- `php artisan sales-partners:commission-rule-conflicts` exits zero;
- app, queue, scheduler, database, Redis, and `private_uploads` volume are
  healthy after the release;
- staging uses isolated database, sandbox payment credentials, and restricted
  controlled-recipient mail configuration.

No staging or production database was accessed directly in this verification.
No real payment, partner compensation, customer email, or private evidence was
created.

## Founder-validation prerequisites

Before performing the manual journey, confirm GitHub Actions credentials and
the staging deployment workflow are available. Verify the following through
authorised staging access:

- `php artisan migrate:status` showing both P1 migrations as applied;
- `php artisan sales-partners:commission-rule-conflicts` returning success;
- queue/scheduler health and the private evidence-volume mount;
- staging-only database/payment/email configuration.

Founder manual acceptance must use five synthetic accounts only: platform
administrator, Sales Partner A, Sales Partner B, prospective venue owner, and
ordinary player. Use sandbox payment references and controlled mailboxes. Do
not execute real transfers, real customer emails, or production actions.

## Post-deployment runtime discrepancy and correction

The first automated deployment completed successfully, but external read-only
smoke checks found the public staging runtime was still serving the P0 route
and asset map. Newly added P1 routes returned `404` and the public Vite
manifest did not include P1 operations pages, even though the workflow build
log showed the corresponding P1 assets were built. This indicates the
long-running code-serving services were not reliably recreated after their
`latest` image tags changed.

The first correction explicitly recreated only `app`, `web`, `queue`, and
`scheduler` after a successful migration, but the external checks still found
the P0 route and asset map. The second workflow-log review identified the
cause: Compose built `app` and `web` in parallel, and the `web` target reused
an older cached `COPY --from=app` layer even while the P1 Vite build itself
succeeded.

The deployment workflow now builds `app` first and rebuilds the asset-serving
`web` image without cache before recreating the services:

```sh
docker compose ... build app
docker compose ... build --no-cache web
docker compose ... up -d --no-deps --remove-orphans --force-recreate \
  app queue scheduler web
```

`--no-deps` deliberately keeps the already-running staging database intact.
Migrations still run before service recreation, so the corrected runtime cannot
serve P1 code before its P1 schema is present. A fresh workflow run plus
external route and manifest smoke checks are required before founder acceptance
can begin. The workflow now fails closed unless the three protected P1 routes
return the expected unauthenticated `302` response and the served manifest
contains the three P1 page entries. These checks reveal no credentials,
financial records, or private evidence.

## Current release decision

**P1 STAGING RELEASE BLOCKED.**

Blocker: two successful workflow runs served stale P0 runtime artifacts. The
focused build-order/cache correction is pending validation through a new
staging workflow run. Founder manual acceptance, server-side operational
checks listed above, and production approval remain pending.
