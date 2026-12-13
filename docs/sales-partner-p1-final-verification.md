# Sales Partner P1 final verification

## Candidate and scope

- Base staging revision: `c4a32ba7e41ca2ece9484e7e6f8d61197fd27927`
- Candidate branch: `feature/sales-partner-p1-operations`
- Candidate revision: the single local release commit created after the checks
  documented here; its exact SHA is reported with the release handoff.
- Verification date: December 13, 2026 (Asia/Singapore)
- Environment: isolated disposable Docker/MySQL/Playwright resources only.

This closes the P1A/P1B/P1C implementation scope. No push, merge, deployment,
staging/prod access, real mail, payment, partner compensation, or customer data
was used.

## Delivered capability matrix

| Area | Delivered behaviour | Financial / lifecycle boundary |
| --- | --- | --- |
| P1A — partner operations | Partner lead timeline, typed contact/outcome/objection records, priority follow-ups, task reschedule/cancel/complete history, Manila-aware due queues and dashboard operations metrics. | Activities are append-only operational records; they cannot change protected P0 lead stages, attribution, activation, commissions, payouts, or owner earnings. |
| P1B — platform operations | Read-only **Platform → Sales → Operations** reporting with date, partner, city, stage, activity, outcome and objection filters, pipeline, partner performance, contact intelligence, and attention lists. | Filters first establish the Manila-date lead cohort. Partner active/suspended counts are intentionally global program status counts; the report does not write business or financial state. |
| P1C — statements/evidence | **Partner → Statements** presents P0 commission/payout records. Platform administrators attach PDF/JPEG/PNG evidence (maximum 10 MB); platform and the owning partner can download it. | Evidence is private, append-only, audit logged, and does not change payout/commission status or amount. Available commission excludes reserved payout entries, which are reported separately. |

Partner writes are blocked for a suspended partner, a disputed lead, terminal
lead states, and records assigned to another partner. Follow-up state changes
use transactions and row locks; an identical pending follow-up is rejected and
a completed/cancelled task cannot be completed again.

## Changed implementation inventory

### Application and UI

- Partner activity, task, statement, and evidence controllers; platform
  operations and evidence controllers.
- `LeadOperations` domain service with transaction/lock-protected follow-up
  transitions.
- Sales lead/task/activity/evidence models and typed operation enums.
- Partner lead, dashboard, task, statement, and platform Sales/Operations
  Inertia pages and navigation.
- Authorised partner/platform routes for operations, statements, and evidence.

### Persistence

- `2026_12_12_000001_create_sales_partner_operations_tables.php`
  - `sales_follow_up_tasks`
  - `sales_lead_activities`
  - `sales_follow_up_task_events`
- `2026_12_13_000002_create_partner_payout_evidence_table.php`
  - `partner_payout_evidence` (singular is intentional: Laravel treats
    “evidence” as uncountable)

Both migrations are additive. No deployed P0 migration was changed.

### Test/build harness hardening

- P1 feature and browser coverage.
- E2E runner isolation uses an explicit non-production test app key.
- Docker MySQL test configuration explicitly sets `MYSQL_ONETIME_PASSWORD=false`
  to remain compatible with the current MySQL image while shell strict mode is
  enabled. This is test-environment configuration, not business functionality.

The local `.env.p1` contains environment-specific configuration and is excluded
from the candidate commit.

## Financial scope confirmation

P1 does **not** add, enable, or expand percentage, recurring, activity-based,
or automated compensation. The P0 fixed-PHP activation commission policy,
court-owner earnings, attribution, payout approval, and manual payout controls
remain authoritative and unchanged. P1 reporting merely reads existing P0
financial records. Uploading evidence is intentionally separate from recording
or executing a payout.

## Automated acceptance evidence

| Gate | Command / scope | Actual result |
| --- | --- | --- |
| Combined P0 + P1 PHP regression | P0 Sales Partner/attribution/directory/owner-payout suites plus both P1 feature suites, isolated MySQL | **103 passed, 1,187 assertions** in **71.03 s** |
| Production frontend build | `npm ci && npm run build` in the project Docker Node service | Passed; Vite built 3,083 modules |
| P1 browser regression | Freshly built assets from this candidate revision; isolated E2E server and MySQL | **3 passed** in **14.1 s**: P1A partner workflow, P1B/P1C platform reporting/evidence, and mobile statement/authorisation scenario |
| P0-to-P1 migration compatibility | Apply exact P0 baseline, insert representative P0 commission ledger row, then apply both P1 migrations | Passed; P0 row preserved and all P1 tables present |
| Syntax / static sanity | PHP syntax checks, shell syntax check, Node spec syntax check, whitespace check | Passed |

The P0 booking/payment/webhook concurrency suites were not rerun because P1
does not modify booking, payment, webhook, hold, or locking code. P1-specific
task lifecycle protection is directly covered by its feature tests and uses
database transactions/row locks.

The frontend dependency audit reported 7 upstream dependency advisories (5 high,
2 critical). They were not auto-upgraded during a release closeout because that
would broaden the approved scope. They remain a dependency-maintenance risk,
not a known P1 behaviour failure.

## Historical migration compatibility

Compatibility was verified from the exact baseline revision
`c4a32ba7e41ca2ece9484e7e6f8d61197fd27927` in a disposable MySQL database.
The baseline migrated successfully; a representative available fixed-PHP P0
commission entry was retained after applying the two P1 migrations. The
operations and payout-evidence tables and their indexes/constraints then existed
as expected. No historical record was edited, deleted, or reinterpreted.

## Manual acceptance and release requirements

Follow [the P1 manual checklist](sales-partner-p1-manual-testing-checklist.md)
using five synthetic personas: platform administrator, Partner A, Partner B,
prospective venue owner, and ordinary player. Verify the complete controlled
lifecycle before any production discussion:

1. Partner activation and lead registration.
2. Duplicate-lead dispute and trusted referral handling.
3. Controlled secure-link email and venue onboarding.
4. Verified activation creating the existing fixed-PHP pending commission.
5. Commission approval, synthetic payout reservation/manual payout, evidence
   upload, and duplicate payment-reference rejection.
6. Partner statement/evidence access boundaries, suspension/reactivation, and
   cross-role denial.

Prerequisites: database backup, migration conflict preflight, private local disk
writability for evidence, queue/scheduler health, an approved synthetic email
mailbox, and no real payment transfer. Migration failure must be treated
cautiously because MySQL DDL can implicitly commit; do not blindly roll back or
restore financial records.

## Deferred scope and residual risks

- Forecasting, CSV/PDF exports, bulk imports, automatic reminders, automated
  transfers, and new compensation models are not part of P1.
- Activity data is partner-reported; system-recorded lifecycle events and P0
  financial/activation records must remain visually and operationally distinct.
- The program currently uses the configured Sales Partner timezone for reporting
  periods and due labels; a multi-timezone policy needs separate approval.
- Evidence corrections require a new appended evidence record and audit
  explanation; records are not replaced or deleted.

## Readiness decision

**P1 RELEASE CANDIDATE READY FOR CONTROLLED STAGING.**

Automated acceptance and baseline-to-P1 migration compatibility are complete.
Founder manual acceptance remains pending; this verdict is not production
approval and does not authorise real partner compensation.
