# Sales Partner P0 Git isolation report

Date: 2026-12-11
Candidate branch: `release/sales-partner-p0`
Baseline: `522ea4f97a7a38c0104897ba4c613518191cbd90`

## Preservation record

The original working tree at `/home/farid/mahkama` remains on
`feature/sales-partner-p0-hardening` at the baseline SHA. Before creating the
candidate worktree, every P0-related modified, untracked, and release-document
file was captured in:

`/home/farid/mahkama-sales-partner-p0-snapshots/20261211T000000-sales-partner-isolation-preflight/source-snapshot.tar.gz`

SHA-256: `7e51d21912b23114705f3b8c3261424b76b800533e5fcb6df26e557bd30cb6d4`

No reset, clean, broad staging operation, stash, merge, push, or deployment
was performed. The candidate is a separate worktree at
`/home/farid/mahkama-sales-partner-p0`.

Final preservation verification ran `sha256sum -c` against the recorded
manifest: all 57 captured original files still match. The original branch and
HEAD remain `feature/sales-partner-p0-hardening` and
`522ea4f97a7a38c0104897ba4c613518191cbd90`.

## Scope classification

| Classification | Included content | Decision |
| --- | --- | --- |
| Direct P0 | Sales Partner controllers, models, services, configuration, platform UI, migration, reporting commands, feature/integration/browser tests, and P0 documentation | Included |
| Required shared surface | One activation-resolution route, one test-only disposable database allow-list, and an E2E container-name override | Included as minimal hunks only |
| Unrelated work | Open Play, player booking/payment, QR Ph, map, public marketplace views, PWA/navigation, CSS, and unrelated feature tests | Excluded |

The selected source paths are listed in
[sales-partner-p0-proposed-commit.md](sales-partner-p0-proposed-commit.md).

## Financial scope confirmation

Sales Partner P0 uses `CommissionCalculation::Fixed` only. Rule management
requires `fixed_amount`, and the ledger records the configured fixed PHP
activation amount. Percentage values elsewhere are unrelated promotion,
loyalty, or platform-service-fee mechanisms. This candidate does not add,
enable, or calculate a percentage partner commission and does not deduct any
partner commission from court-owner earnings.

## Validation performed from this candidate

| Check | Actual result |
| --- | --- |
| Fresh frontend assets | `npm ci && npm run build` passed; Vite 8.2.2 built 3,079 modules in 5.72s. |
| Combined requested feature suites | 88 passing tests, 1,015 assertions, 53.93s, on disposable MySQL. |
| Fresh-asset Sales Partner browser suite | 3 Playwright scenarios passed in 28.6s with `E2E_SKIP_ASSET_BUILD=1` after the fresh build. |
| Historical migration compatibility | Previously verified; the unchanged P0 migration also completed during the fresh disposable database runs above. |
| Final isolated MySQL contention suite | 18 scenarios, 192 assertions, 173.18s, exit code 0, on the isolated candidate. |

The earlier repeat run was externally terminated at approximately 166 seconds
while its first high-contention case was active. The original cleanup trap could
therefore drop its invocation-owned disposable schema while the compose-run
process still contained forked PHP workers. The resulting missing-schema errors
were cascading cleanup failures, not product failures.

The concurrency runner now records the compose-run PID, forwards an interrupt
to that process, and waits for it before dropping the schema. It still accepts
only `court_marketplace_sales_partner_concurrency_test`, refuses an existing
schema it did not create, and preserves the original command exit status. The
full rerun above completed successfully; it is the final isolated-candidate
evidence, not a substitute from the mixed development tree.

## Test-environment note

Fresh disposable MySQL initialization required a temporary, local test image
because the upstream MySQL entrypoint in the available image dereferenced an
unset positional parameter under `set -u`. The image only changes that
entrypoint guard to `${1:-}`. It is outside the repository and was used solely
for isolated test-database initialization; no application or deployment image
was changed.

## Next gate

Founder authorization has been supplied for the reviewed local commit once
final diff checks pass. Controlled staging validation and production approval
remain separate gates and have not been performed.
