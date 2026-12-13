# Sales Partner P1 manual testing checklist

Run this only in a disposable local or approved staging environment with
synthetic accounts and no real payment, email, or customer data.

## Test accounts

- Active Sales Partner A with one protected lead.
- Active Sales Partner B with a different protected lead.
- Suspended Sales Partner.
- Platform administrator.
- Ordinary player and venue-owner accounts.

## Partner daily workflow

1. Sign in as Partner A and open **Partner → Leads → an assigned lead**.
2. Record a phone call with outcome **Interested**, a note, and an optional next
   action. Confirm the activity appears in chronological order and identifies it
   as partner-reported.
3. Record **Owner objection** without a category. Expect inline validation.
4. Record it again with a category and optional explanation. Confirm it appears
   in the timeline without changing the protected lead stage.
5. Schedule a high-priority follow-up for today, then visit **Partner → Tasks**.
   Confirm it appears in Due today and links to the lead.
6. Reschedule it, confirm the schedule-event history and system-recorded
   timeline entry, then complete it with a note. Re-submit completion and expect
   a validation error rather than a second completion.
7. Create a future follow-up, cancel it with a reason, and confirm the
   cancellation event and timeline record.

## Access and lifecycle safeguards

1. As Partner A, manually visit Partner B's lead and task URLs. Expect 404 or
   authorization denial; no data is disclosed.
2. Mark a test lead disputed or terminal through its existing authorized P0
   workflow, then attempt to add activity or schedule a follow-up. Expect a
   rejection and no new operational records.
3. Suspend Partner A through the existing platform workflow and repeat a write.
   Expect a rejection. Reactivate the partner and confirm normal access resumes.
4. Sign in as an ordinary player or venue owner and try all `/partner/*`
   operations URLs. Expect denial.

## Dashboard and administration

1. As Partner A, open **Partner → Dashboard**. Confirm Total accessible leads,
   awaiting contact, due today, overdue, upcoming, and recent activity agree
   with the test data. Check the zero-conversion empty case displays safely.
2. As platform administrator, open **Platform → Sales → Lead activity** for the
   lead. Confirm activities and follow-up history are visible but have no partner
   write controls.
3. Confirm existing P0 commission, activation outcome, approval, payout, and
   reconciliation screens show the same totals before and after P1 activity use.

## P1B platform operations reporting

1. As a platform administrator, open **Platform → Sales → Operations**.
2. Set a synthetic date range, partner, city, lead stage, activity type,
   outcome, and objection filters. Confirm all metrics, pipeline rows,
   performance rows, and attention lists reflect the same matching lead cohort.
3. Clear filters and verify the report remains read-only: lead ownership,
   activation dates, commissions, payouts, and court-owner earnings must be
   unchanged.
4. As a non-administrator, request `/platform/sales/operations`. Expect an
   authorization denial.

## P1C partner statements and evidence

1. As Partner A, open **Partner → Statements** and select a synthetic date
   range. Confirm pending, available, **reserved**, paid, and reversed ledger
   amounts agree with the P0 ledger, and paid payout batches agree with the P0
   payout ledger. Available must exclude commission entries reserved in a payout
   batch; reserved entries must be shown separately.
2. As a platform administrator, attach a synthetic PDF, PNG, or JPEG under
   10 MB to a test payout. Confirm the existing payout status and amount do not
   change and the audit trail records `payout.evidence_uploaded`.
3. As the owning partner, download the file from **Partner → Statements**.
   As a different partner, manually request the same URL and expect 404.
4. Attempt to modify or delete the evidence through a direct model/API test in
   the disposable environment. Expect append-only protection.

## Release checks

- Confirm `php artisan migrate:status` shows the P1 operations and payout
  evidence migrations as Ran.
- Confirm queue, scheduler, payments, and marketing messages were not triggered.
- Confirm no real personal data was entered in notes.
- Capture only synthetic-account screenshots for acceptance evidence.

## Founder acceptance fixture and expected audit records

Use synthetic accounts only. Create them through the normal local/staging
registration and platform administration workflow; do not reuse production
addresses, transfer references, or customer information.

| Persona | Fixture | Purpose |
| --- | --- | --- |
| Platform administrator | `p1-admin@example.test` | Approves partner operations and records synthetic payout evidence. |
| Sales Partner A | `p1-partner-a@example.test` | Owns the primary synthetic lead and payout. |
| Sales Partner B | `p1-partner-b@example.test` | Proves cross-partner isolation and duplicate/dispute handling. |
| Prospective venue owner | `p1-venue-owner@example.test` | Receives the secure onboarding link and completes the test venue workflow. |
| Ordinary player | `p1-player@example.test` | Proves no access to partner or platform financial operations. |

### Controlled P1 acceptance journey

1. As the platform administrator, activate Partner A and Partner B using the
   existing P0 partner administration screen. Record the activation audit event
   before creating any leads.
2. As Partner A, open **Partner → Leads → Register lead** and create a synthetic
   venue lead. Record a phone activity, a contact outcome, and a categorised
   owner objection; schedule one high-priority follow-up.
3. As Partner B, attempt to register the same venue/contact identity. Expect the
   existing duplicate-lead protection. Resolve the resulting synthetic dispute
   only through the authorised P0/platform path; do not alter database rows by
   hand.
4. As the platform administrator, register a synthetic trusted referral and send
   the normal secure-link email to the prospective venue owner. Use a sandbox or
   controlled mailbox. Confirm the link, onboarding, and verified activation
   create the existing fixed-PHP pending commission only after the P0 verified
   activation condition is satisfied.
5. Approve the synthetic commission and create a payout reservation through the
   existing P0 payout workflow. On **Platform → Sales**, attach a harmless PDF,
   PNG, or JPEG under 10 MB as transfer evidence, then record a synthetic manual
   payout reference. Attempt the same reference again and expect duplicate
   rejection.
6. As Partner A, open **Partner → Statements**. Confirm the payout evidence is
   downloadable and that the available/reserved split matches the ledger.
   Partner B must receive 404 when requesting Partner A's evidence URL.
7. Suspend Partner A, then attempt to record a lead activity, schedule a task,
   and complete a task. Each write must be rejected. Reactivate Partner A and
   confirm permitted writes work again.
8. Sign in as the ordinary player and prospective venue owner. Direct requests
   to `/partner/tasks`, `/partner/statements`, `/platform/sales/operations`, and
   platform payout evidence URLs must be denied without exposing records.

Inspect the following audit/history records during acceptance:

- `sales_lead_activities` for partner-reported and system-recorded entries.
- `sales_follow_up_task_events` for schedule, reschedule, completion, and
  cancellation history.
- Existing P0 partner/commission/payout audit records, including
  `payout.evidence_uploaded`.
- Existing P0 duplicate-lead dispute and partner suspension/reactivation audit
  records.

Manual founder acceptance remains pending until this journey is performed in an
approved isolated staging environment.
