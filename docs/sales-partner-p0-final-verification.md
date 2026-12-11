# Sales Partner P0 final verification

Date: 2026-12-11

## Candidate identity

- Candidate branch: `release/sales-partner-p0`
- Baseline: `522ea4f97a7a38c0104897ba4c613518191cbd90` (`staging` at isolation time)
- Candidate form: a P0-only, review-staged working-tree delta on top of that baseline. It has not yet been committed, merged, pushed, deployed, or approved for staging.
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

## Release candidate readiness — READY FOR AUTHORIZED LOCAL COMMIT

The P0 scope is isolated in `release/sales-partner-p0`. Open Play, player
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

Founder authorization has now been supplied for the reviewed local commit. An
immutable SHA will be created only after final staged-diff and original-tree
preservation checks. That commit remains a source-control checkpoint, not a
staging or production approval.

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

**P0 RELEASE CANDIDATE READY FOR AUTHORIZED LOCAL COMMIT**

Automated P0 acceptance is passed. No controlled staging or production approval
is implied by the local commit; the documented staging workflow must be
completed and signed off before either approval can be claimed.
