# Sales Partner P1 implementation plan

## Delivered scope

P1 adds operations, reporting, and read-only partner financial visibility around
the existing protected Sales Partner lifecycle. It does not introduce a second
pipeline or any compensation policy. The work is based on staging revision
`c4a32ba7e41ca2ece9484e7e6f8d61197fd27927`.

## Delivery plan

1. Add three additive, historically safe tables for lead activities, follow-up
   tasks, and append-only task events.
2. Reuse the authoritative P0 `SalesLead` ownership, conflict, suspension, and
   terminal-status safeguards before every P1 write.
3. Add a partner lead timeline and activity form. The server derives actor
   identity from the authenticated session; the browser cannot supply it.
4. Add follow-up scheduling, completion, rescheduling, cancellation, and a
   partner task queue. Derive overdue state from the current time rather than
   persisting a stale overdue flag.
5. Extend the partner dashboard with operational counts and actionable today,
   overdue, upcoming, and recent-activity sections while retaining P0 financial
   summaries as authoritative.
6. Give platform administrators read-only per-lead operational oversight.
7. Add focused feature and browser coverage, then run the existing Sales
   Partner P0 regression suite against an isolated MySQL database.
8. Add platform-wide, filterable pipeline and partner-performance reporting
   that reads P0/P1 records without changing attribution or financial data.
9. Add partner statements from the immutable commission/payout ledger, plus
   private, append-only payout evidence uploaded by platform administrators.

## P1B and P1C data boundaries

- Operations reporting filters the existing lead, activity, and follow-up
  records by date, partner, city, lead stage, activity, outcome, and objection.
  It is read-only.
- Partner statements present existing commission entries and payout batches.
  They do not calculate, approve, reserve, pay, reverse, or alter commissions.
- Payout evidence uses the private local storage disk; files are accessible only
  to platform administrators and the partner who owns the payout batch.
- Evidence rows are append-only and are recorded in the existing partner audit
  trail. An evidence attachment never changes a payout status.

## Explicit boundaries

- No new lead status, direct lifecycle transition, commission, payout, payment,
  email, SMS, or automated-reminder behavior.
- No percentage, recurring, or activity-based commission.
- No statement export or bulk evidence import.
- No staging, production, merge, push, or deploy activity.

## Data integrity approach

Historical activity and task-event rows are immutable at the model layer. Task
mutations run in database transactions and lock the task row; follow-up creation
locks the lead row and rejects duplicate pending tasks with identical lead,
partner, scheduled time, and action. P1 records never alter the P0 lead stage.

## Rollout and recovery

The migration is additive only. A forward deployment runs the new migration
after the P0 schema. If a rollout is stopped after MySQL DDL, do not attempt a
blind rollback: retain the new empty tables or take an approved, verified backup
and follow the deployment recovery runbook. Existing P0 financial and lead
records are not changed by this migration.
