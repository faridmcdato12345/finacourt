# Sales Partner operating policy v1

This document separates rules enforced by FinACourt from procedures that still
need operator judgment. It does not create new commercial policy.

## Technically enforced

### Commission and activation

1. A verified venue activation is the automatic decision point.
2. Exactly one active fixed-PHP `venue_activation` rule may issue one pending
   commission. Rule overlaps fail closed as `rule_conflict`.
3. An activation with no active rule is durably recorded as `no_rule`; adding a
   rule later does not automatically award history.
4. A suspended partner at activation receives `requires_review`, not an
   automatic award or clawback.
5. Repeated activation and later `Won` transitions cannot create another
   normal `venue_activation` commission.
6. Commission entries are append-only. Approved corrections and reversals
   create auditable entries rather than editing original financial facts.
7. A blocked activation decision may be resolved once by a platform admin with
   a written reason. A zero-amount resolution records no financial entry; a
   non-zero decision appends one `activation_resolution` entry. The original
   attribution and activation outcome remain unchanged.

### Claims, referrals, and suspension

1. A submitted lead is protected for 60 days by default.
2. A conflicting live lead is stored as a disputed record; it is not silently
   reassigned.
3. Expired claims may be replaced while historic lead records remain intact.
4. Only the issued trusted referral flow creates attribution. Query parameters
   and copied codes do not establish commission eligibility.
5. Suspension blocks new lead registration and trusted-referral attribution.
   It does not rewrite historical financial data or cancel an approved payout.
6. A platform admin can set a suspended partner back to `active`; this is an
   explicit status transition and must be performed through the platform sales
   controls, not direct SQL.

### Payouts

1. A payout is manually verified before it is marked paid.
2. The same external reference is an idempotent retry only for the same paid
   payout. It is globally unique across the present manual-payout model.
3. A paid payout cannot be cancelled. A recovery/reversal is the required
   corrective path.

## Operator procedure, not fully automated

- Confirm that a real owner, organization, and venue are being activated.
- Decide disputed lead ownership and document the reason.
- Review `requires_review`, `no_rule`, and legacy-conflict outcomes before
  appending a zero or financial resolution.
- Verify the external payout provider, recipient, amount, date, and reference
  before marking a payout paid.
- Reconcile historical duplicate external references before the P0 migration.
- Run the preflight conflict/reconciliation commands during deployment.

## Known model limitation / founder decision required

The manual payout model does **not** persist a payment-provider name, sender
wallet/account identifier, recipient identity, or provider timestamp. Global
reference uniqueness is therefore the minimum safe P0 rule. Supporting several
payout providers later requires a deliberate data-model expansion and a new
reconciliation policy; do not weaken the current global unique index first.

## Policies without a supporting workflow

- No automatic historical commission catch-up is implemented or permitted.
- No automatic financial award is made for a suspended partner’s in-flight
  activation. A platform-admin decision is required.
- No automatic payout provider integration or payment execution is implemented.
