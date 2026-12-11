# Sales Partner P0 final verification

Date: 2026-12-12

## Candidate identity

- Candidate branch: `release/sales-partner-p0`
- Baseline: `522ea4f97a7a38c0104897ba4c613518191cbd90` (`staging` at isolation time)
- Reviewed P0 commit: `4eeea542ae49622d8ce7587a473035b3c7eeebda` (`feat(sales-partners): harden activation, attribution and payout integrity`).
- Local staging-integration head: `891f1ab` (`chore(staging): gate sales partner migration deployment`), a fast-forward-only continuation of the reviewed P0 commit.
- Candidate form: committed P0-only source plus a staging workflow safeguard. Neither revision has been pushed to `origin/staging`, deployed, or approved for staging.
- Source snapshot: `/home/farid/mahkama-sales-partner-p0-snapshots/20261211T000000-sales-partner-isolation-preflight/source-snapshot.tar.gz` (SHA-256 `7e51d21912b23114705f3b8c3261424b76b800533e5fcb6df26e557bd30cb6d4`).

This document records verification only. No merge, push, deployment, production-data access, real payout, charge, or external marketing message was performed.

## Automated acceptance — PASS

| Evidence | Actual result | Status |
| --- | --- | --- |
| Combined Sales Partner feature/regression suite | 88 tests, 1,015 assertions, 53.93s | Passed |
| Independent disposable-MySQL concurrency suite | 18 tests, 192 assertions, 173.18s, exit 0 | Passed |
| Fresh production frontend build | `npm ci && npm run build`; Vite 8.2.2, 3,079 modules, 5.72s | Passed |
| Fresh-asset Sales Partner browser suite | 3 Playwright Chromium scenarios, 28.6s | Passed |
| Trusted/manual attribution contention | Shared lead lock and race proof | Passed |
| Activation-resolution idempotency | Exact retry accepted; conflicting amount/reason rejected | Passed |
| Payout-reference isolation | Same-payout retry accepted; cross-payout reuse rejected | Passed |
| Suspension and authorization safeguards | Feature and browser coverage | Passed |

The prior focused result of 61 tests and 585 assertions excluded `UnclaimedVenueDirectoryTest.php`. The final requested combined run added that suite's 27 tests and 430 assertions, producing 88 tests and 1,015 assertions.

`E2E_SKIP_ASSET_BUILD=1` was used only after `npm run build` completed against this same working tree. No frontend source changed between that build and the passing browser run.

## Percentage commission scope review

Sales Partner commission rules support **fixed PHP activation commissions only**:

- `App\\Enums\\CommissionCalculation` has only `Fixed`.
- Rule creation and lookup force `fixed` calculation and require `fixed_amount`.
- `CommissionLedger` records the rule's fixed amount for a verified activation.
- The P0 migration seeds/locks the `venue_activation` rule context in PHP; it does not add a percentage partner calculation.

Percentage references found in the application are pre-existing and separate mechanisms: public/customer promotions, venue loyalty discounts, and platform booking-service fees. They are not Sales Partner compensation, do not calculate partner ledger entries, and do not alter the approved fixed-PHP activation commission policy. Partner commissions are platform obligations; the P0 implementation does not deduct them from court-owner earnings.

## Release candidate readiness — READY FOR CONTROLLED STAGING INTEGRATION

The P0 scope is isolated in `release/sales-partner-p0` and committed as
`4eeea542ae49622d8ce7587a473035b3c7eeebda`. Open Play, player
booking/payment, QR Ph, venue-map, marketplace, PWA/navigation, and general
styling changes were intentionally excluded. Required P0 additions, including
the migration, models, commands, concurrency harness, browser test, and
release documentation, are staged explicitly for review.

The only non-domain shared changes retained are narrowly limited to the
activation-resolution route, the test-only disposable database allow-list, and
an E2E container-name override that prevents collisions between isolated
worktrees. See [sales-partner-p0-git-isolation-report.md](sales-partner-p0-git-isolation-report.md).

The first isolated concurrency attempt was externally terminated at about 166
seconds. Its runner cleanup could remove its disposable database while active
forked workers were still unwinding. The runner now waits for the compose-run
process after forwarding interruption, before removing only the schema that it
created. The repaired runner completed the full 18-scenario, 192-assertion
suite with exit code 0 in 173.18 seconds.

The isolated integration workspace is based on `origin/staging` and fast-forwarded
through the candidate. It adds only a deployment safety gate which, before the
P0 migration is recorded, creates and validates a staging backup, detects
duplicate payout references, and runs the commission-rule conflict command.
This remains a source-control checkpoint, not staging or production approval.

## Controlled staging integration — BLOCKED BEFORE PUSH

`origin/staging` remains at `522ea4f97a7a38c0104897ba4c613518191cbd90`.
The authorized non-force push was attempted from the clean integration
workspace but this execution environment has neither a GitHub HTTPS credential
nor an accepted GitHub SSH identity. Direct SSH access to the staging host is
also unavailable to this environment. Therefore no remote branch, database,
container, queue, scheduler, or application asset has changed.

See [sales-partner-p0-staging-deployment-report.md](sales-partner-p0-staging-deployment-report.md)
for the exact prepared revision, safeguards, and staging commands that remain
to be run after authorized GitHub access is available.

## Controlled staging approval — NOT YET PERFORMED

The controlled staging workflow in [sales-partner-p0-manual-validation.md](sales-partner-p0-manual-validation.md) has been prepared but not executed. Staging cannot be marked approved until the named synthetic accounts complete it and the resulting email, audit, commission, and payout evidence is retained.

## Production approval — NOT GRANTED

Production remains prohibited until all of the following are true:

- A clean, immutable P0-only candidate commit is reviewed.
- Controlled staging validation is completed with recorded evidence.
- Backup, migration preflight, and partial-DDL recovery checks pass for the target environment.
- Queue/environment requirements are verified.
- An authorized release owner explicitly approves the production change and any future real partner compensation operation.

## Final readiness decision

**P0 STAGING INTEGRATION BLOCKED**

Automated P0 acceptance is passed and a clean, fast-forward-compatible staging
revision is prepared locally. The exact blocker is missing authorized GitHub
write authentication from this environment; no staging deployment may be
claimed until that push succeeds and the target-environment checks and founder
validation are completed.
