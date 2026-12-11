# Sales Partner P0 controlled staging validation

Use only synthetic staging identities, sandbox mail/payment settings, and non-financial references. This guide prepares validation; it does not claim it has been run.

## Test identities and fixtures

Create five separate accounts before beginning. Do not reuse production identities.

| Role | Suggested synthetic account | Required role/fixture |
| --- | --- | --- |
| Platform administrator | `p0-admin@example.test` | Platform sales, commission rule, activation, and payout access |
| Sales Partner A | `p0-partner-a@example.test` | Active partner; issued referral link |
| Sales Partner B | `p0-partner-b@example.test` | Active partner; separate referral link |
| Prospective venue owner | `p0-owner@example.test` | No existing organization or venue; receives sandbox secure link |
| Ordinary player | `p0-player@example.test` | No platform/partner/owner privileges |

Prepare one synthetic venue name, for example `P0 Harbor Courts`, and one sandbox/manual payout reference, for example `STG-P0-PAYOUT-001`. Record tester, timestamp, IDs, browser screenshots, mail-catcher message ID, and audit IDs throughout.

## Preflight

1. Confirm the deployed revision is the approved immutable P0-only candidate; record its commit SHA.
2. In the staging app/container, run `php artisan sales-partners:commission-rule-conflicts`. It must report no blocking conflict.
3. Confirm queue workers are running and the staging mail transport is a mail catcher or approved sandbox.
4. Confirm the payment provider is sandbox-only. Do not make real transfers.
5. In the platform database, confirm there is one effective `venue_activation` commission rule using fixed PHP amount and no overlapping rule for the same scope.

## 1. Partner activation and lead registration

1. Sign in as Platform administrator. Navigate to **Platform → Sales partners**.
2. Create or activate Partner A and Partner B. Record partner IDs and status-change audit entries.
3. Sign in as Partner A. Navigate to **Partner portal → Leads → Register lead** and register `p0-owner@example.test` with `P0 Harbor Courts`.
4. Expected: the lead is registered/protected, belongs to Partner A only, and its audit trail identifies the actor/time.

## 2. Duplicate lead dispute and trusted referral

1. Sign in as Partner B and submit the same normalized owner/venue identity.
2. Expected: readable duplicate/protection response, no 500 error, no replacement of Partner A attribution, and an auditable claim/conflict record.
3. Use Partner A's generated referral URL in a clean browser session. Complete the prospective-owner landing flow.
4. Expected: attribution is accepted only from the issued trusted referral; modifying or manually adding a raw partner query value must not create attribution.

## 3. Secure link, onboarding, and verified activation

1. As the prospective owner, request/receive the secure onboarding link through the staging mail catcher.
2. Inspect the message recipient, link, expiry, and sender. Open it once and complete the synthetic venue onboarding for `P0 Harbor Courts`.
3. As Platform administrator, navigate to **Platform → Sales → Leads / Activation review** and mark the venue/owner activation verified using the intended administrative flow.
4. Expected: one immutable activation outcome and one pending fixed-PHP partner commission are created; a duplicate normal retry creates no second commission.
5. Record the lead ID, organization ID, venue ID, commission ID, activation outcome ID, and relevant audit IDs.

## 4. Commission approval and manual payout record

1. As Platform administrator, navigate to **Platform → Sales → Commissions** and approve the pending Partner A commission.
2. Create a payout containing that commission. Before marking paid, verify recipient, source commissions, PHP amount, and currency.
3. Record payment reference `STG-P0-PAYOUT-001` through the manual/sandbox payout workflow. Do not send money.
4. Expected: payout is marked paid once and records actor, time, reason/reference, and source commissions.
5. Retry the same action/reference against the same payout.
6. Expected: idempotent result, no duplicate financial entry.
7. Attempt to use `STG-P0-PAYOUT-001` on a different payout.
8. Expected: rejection due to duplicate payout reference, with the original payout unchanged.

## 5. Suspension and reactivation

1. As Platform administrator, navigate to **Platform → Sales partners → Partner A** and suspend Partner A with a test reason.
2. Expected: new referral/automatic commission activity is blocked; historical lead, commission, and payout records remain visible and auditable.
3. Reactivate Partner A with a reason.
4. Expected: status transition is serialized/audited; no historical commission is silently regenerated.

## 6. Cross-role authorization

For each prohibited combination below, sign in with the named role and attempt the URL/action. Expected result is an authorization failure or safe redirect, never data disclosure.

| Role | Must not access |
| --- | --- |
| Partner A | Partner B's lead/commission/payout details; platform sales controls; owner operations |
| Partner B | Partner A's records and referral-protected lead control |
| Prospective owner | Platform sales/commission/payout screens; partner records |
| Ordinary player | All partner, platform sales, payout, and activation controls |
| Anonymous browser | All non-public partner/platform controls |

## Evidence and completion rule

Capture the secure-link email, partner/lead screens, duplicate dispute response, activation outcome, commission/payout records, duplicate-reference rejection, suspension/reactivation audits, and authorization responses. Keep IDs and screenshots with the staging release record.

Do not mark controlled staging validation complete until every expected result above is observed and signed off by the founder/release owner.
