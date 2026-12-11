# Sales Partner Program — gap analysis and prioritised roadmap

## P0 — correct before real partner compensation

### 1. Make earning event explicit and atomic

**Problem:** platform verified activation (`LeadManager::activate`) sets `Activated` but does not award the configured activation commission. Commission is issued only after another transition to `Won`.

**Risk:** partner underpayment, manual workarounds and inconsistent operational records.

**Recommendation:** choose one documented policy:

1. award the commission inside verified activation, or
2. introduce a separate platform-only `Approve commission` action with a clear UI state and required reason/dual review.

Implement it in one transaction with the attribution lock and idempotency key. Add feature tests for activation alone, duplicate request, reversal, inactive/suspended partner policy, rule effective dates and no-rule behavior.

### 2. Use atomic payout state transitions

**Problem:** payout status is checked before row locking; `markPaid`, approve and cancel do not use a locked compare-and-set transition.

**Risk:** duplicate processing/audits, overwritten payment reference, inconsistent financial records.

**Recommendation:** lock payout row then re-read and validate status inside the transaction, or issue a conditional update (`where status = ...`) and require exactly one affected row. Lock/recheck assigned entries too. Make repeated request idempotently return the existing record only if the same stable external reference is supplied; otherwise reject. Add true parallel integration tests against MySQL.

### 3. Atomically enforce lead ownership

**Problem:** lead dedupe is query-then-insert, with only a non-unique hash index.

**Risk:** two partners can race to create unflagged protected claims.

**Recommendation:** define the precise identity policy and enforce it transactionally. Options include a dedicated active-lead-claim table with a unique normalized identity/claim key, advisory/row lock by hash, or a catch-and-convert unique collision to a dispute. Add parallel test workers and test same/different partner outcomes.

### 4. Define commission rule precedence

**Problem:** every effective active fixed activation rule creates an entry.

**Risk:** accidental multiple commission awards for one venue.

**Recommendation:** disallow overlapping rules for the same trigger/currency or add explicit priority/stackability with an operator-visible preview. Validate on create/update and test date-boundary cases.

## P1 — operations and trust

### 5. Complete lead operations

Add typed activity records (call/email/demo/note), next follow-up time, outcome/reason taxonomy, owner/admin assignment, stage aging, overdue queue, reminders and an hourly scheduler. Keep contact information encrypted and restrict it to the assigned partner/platform roles. Add calendar/timezone tests and notification fakes.

### 6. Improve referral lifecycle and abuse controls

Keep generic trusted links for V1 discovery, but add optionally issued invitation records with expiration, recipient/organization binding, revocation, terms/disclosure capture, rate limits and immutable redemption records. Wrap registration attribution in a transaction and gracefully resolve unique conflicts.

### 7. Build financial controls

Add partner payout profile verification, payout minimums, batch selection/preview, dual approval above threshold, receipt/evidence metadata or encrypted file link, immutable payout transition/event history, reconciled external payout ID uniqueness, and a recovery/debt policy. Add partner-visible statement/export and finance reconciliation report.

### 8. Improve reporting

Partner: lead funnel, stage aging, active protection calendar, earned/available/paid/reversed timeline, source and region breakdown.
Platform: partner performance, conversion, time to activation, payouts/reversals, exceptions, exports and audit filters.
Every metric should state the date/timezone, inclusion rules and currency.

## P2 — expansion after controls are proven

- Commission types: percentage, recurring revenue share, tiers, caps, clawbacks and bonus campaigns.
- Partner application/approval, onboarding checklist and payout detail self-service with review.
- Integrations with CRM, accounting/payout providers, webhooks and provider reconciliation.
- Automated partner communications and recipient preference/consent management.
- More robust entity matching for existing venues/customers using normalized address/phone/domain with privacy review.

## Suggested acceptance gates

1. P0 fixes merged with migration rollback plan and repeatable MySQL concurrency tests.
2. Feature, integration and browser tests cover all financial state transitions and authorization paths.
3. Staging checklist completed by platform operations and finance with safe data.
4. Monitoring exists for failed jobs, referral/attribution conflicts, payout exceptions and unexpected duplicate attempts.
5. Written operating policy defines activation, win, commission eligibility, suspension, disputes, reversals, payout evidence and support escalation.
