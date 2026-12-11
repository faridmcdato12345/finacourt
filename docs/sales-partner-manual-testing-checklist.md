# Sales Partner Program — manual staging checklist

Use staging-only accounts, a sandbox database, and no real partner payouts. Record the tester, timestamp, expected result, actual result and screenshot/reference for every step.

## Preconditions

- [ ] Confirm staging is on the intended build and migrations have completed.
- [ ] Confirm the test account is a normal user before platform creates its partner profile.
- [ ] Create separate accounts for platform admin, Partner A, Partner B, a prospective owner, and an existing venue owner.
- [ ] Ensure mail/notifications are routed to a sandbox, not real recipients.
- [ ] Create one safe test organization, owner membership, and venue for platform verification.
- [ ] Create exactly one active fixed activation commission rule for the test date. Do not test overlapping rules until an explicit overlap policy is implemented.

## Platform: partner management

- [ ] As platform admin, create a partner using an existing normal user email and payout instructions.
- [ ] Verify partner profile becomes Active and referral code/QR are generated.
- [ ] Verify raw database/authorized admin view protects payout details; verify partner dashboard does not expose the payout instructions.
- [ ] Confirm the partner cannot access owner routes or platform sales routes.
- [ ] Suspend Partner A with a reason. Confirm new lead creation, referral URL and QR route are blocked; record the behavior for existing leads/payouts.
- [ ] Reactivate Partner A and verify only expected new actions resume.

## Partner: leads and referral

- [ ] Create a lead with email contact, source and notes; confirm protection expiry is shown.
- [ ] Re-submit it as Partner A; confirm duplicate warning.
- [ ] Submit the same lead as Partner B; confirm it becomes a dispute and cannot be advanced by Partner B until an admin resolves it.
- [ ] Try Partner A’s own email as an email lead; confirm rejection.
- [ ] Attempt to create a lead matching an existing venue/customer. Document whether the system flags it; current implementation may only detect this later.
- [ ] Progress a clear lead through Contacted, Demo Scheduled/Interested, and Onboarding; verify activity/audit information is adequate for operators.
- [ ] Open Partner A’s referral URL in a clean browser profile, complete an owner registration, and confirm the resulting lead/attribution point to Partner A.
- [ ] Repeat registration using only `?partner=...`; confirm it does not create an attribution.
- [ ] Wait/advance beyond configured referral lookback in a safe staging test and confirm attribution is not accepted after expiry.

## Platform: verification and commission

- [ ] As platform admin, select the referred onboarding lead and verify the real owner, organization and venue relationship.
- [ ] Confirm the partner never gains membership/access to the owner organization.
- [ ] Immediately inspect the commission list. **Current expected behavior:** activation alone does not create a commission; a platform admin must explicitly move the lead from Activated to Won. Treat this as a known defect, not an accepted business flow.
- [ ] Perform the explicit Won transition and confirm exactly one Pending commission at the rule amount appears.
- [ ] Repeat the transition/action without changing state where possible; confirm no second normal activation commission is created.
- [ ] Change the commission rule after issuance and confirm existing entry’s snapshot amount remains unchanged.
- [ ] Approve the commission; confirm it becomes Available and audit records the actor/time.
- [ ] Create an adjustment with clear reason and verify it appears as a separate immutable ledger entry.
- [ ] Reverse an unpaid and then a paid commission in separate safe scenarios; confirm status/audit and recovery entry behavior.

## Platform: payout operations

- [ ] Create a payout batch for a bounded date range; confirm only Available, unassigned, positive entries are reserved.
- [ ] Try to create a second overlapping batch; confirm it cannot include the reserved entries.
- [ ] Approve the payout and record a fake/sandbox external transfer reference.
- [ ] Mark it paid once; verify all included entries become Paid, the reference is retained, and audit events are present.
- [ ] Double-click/retry the paid action in a controlled staging window. Do not rely on the current behavior as safe; document whether multiple audit events or reference changes occur.
- [ ] Test cancellation of Pending and Approved payouts; confirm entries return to Available. Confirm paid payout cannot be cancelled.
- [ ] Confirm payout evidence/receipt handling meets the operating policy. Current V1 stores only reference and note.

## Partner and platform reporting

- [ ] Partner dashboard: verify lead count, activated venues, pending/available/paid values, referral URL/QR and recent payout status.
- [ ] Verify Partner A cannot inspect Partner B’s lead by direct URL.
- [ ] Platform dashboard: verify only platform admins can view sales partners, leads, rules, ledger, payouts and audit rows.
- [ ] Verify reporting totals reconcile to the underlying commission entries and payout rows.
- [ ] Check whether required operator views exist for stage aging, follow-up due dates, source/region conversion and exports; record gaps.

## Operational readiness checks

- [ ] Run `php artisan schedule:list` and confirm there is no expectation of a Sales Partner follow-up scheduler in this V1.
- [ ] Verify queue/mail configuration cannot send real messages during testing.
- [ ] Confirm encryption keys are stable across staging deploys before saving payout details/contact data.
- [ ] Ensure support staff have a documented dispute, payout correction and partner suspension procedure.
- [ ] Do not enable real compensation until activation-to-commission behavior and payout concurrency controls are fixed and regression-tested.
