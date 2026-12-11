# Sales Partner Program — implementation audit

Audit date: 2026-12-06
Branch inspected: `staging` (`522ea4f`)
Scope: source review and isolated Docker tests only. No production data, external messages, live payment providers, or application code were changed.

## Executive assessment

The repository contains a credible **V1 assisted-sales partner program**: an administrator can create and suspend a separate partner identity, partners can create protected leads, trusted referral links can attribute an owner registration, a platform administrator can verify a real owner/organization/venue, and an auditable manual commission and payout ledger exists.

It is **not ready to be described as a complete sales-operations system**. The most important blocker is that the normal verified-activation action stops at `Activated`; it does not produce the activation commission unless an administrator subsequently performs a second `Activated → Won` lifecycle action. The platform UI/API path contains that generic transition route, but it is not represented as an explicit, tested “approve commission after activation” workflow. This makes missed commissions likely.

The program should be released only as a closely supervised V1 after the P0 items in the gap analysis are addressed and regression tests are added.

## Architecture and data model

| Area | Evidence | Assessment |
| --- | --- | --- |
| Partner profile | `sales_partner_profiles` has one profile per user, unique public/referral identifiers, status, encrypted payout field, creator and suspension data. Migration lines 11–23; `SalesPartnerProfile.php:14–66`. | Fully implemented for admin-created V1 partners. |
| Partner eligibility | Platform creation rejects platform admins and tenant members; profile starts Active. `ManageSalesPartner.php:17–46`. | Partially implemented: no invitation, acceptance, review/approval, reactivation, or self-service partner onboarding. |
| Leads | Encrypted contact value, business/contact/city/source/notes, lifecycle, protection windows, onboarding JSON, linked owner/org/venue. Migration lines 25–56; `LeadManager.php:26–62`. | Partially implemented. Core fields exist; no structured activity, follow-up, next-action, owner-assignment queue, or explicit existing-venue check. |
| Attribution | Unique lead/org/venue attribution, partner/referral snapshot, activation date. Migration lines 58–73; immutable model `SalesPartnerAttribution.php:17–26`. | Fully implemented for one organization/venue attribution per partner workflow. |
| Rules | Fixed PHP venue-activation rules with effective dates and active status. Migration lines 75–87; `CommissionLedger.php:35–41`. | Partially implemented: one trigger and fixed calculation only; no overlap prevention in the database or ledger selection. |
| Ledger | Immutable source facts, idempotency key, snapshots, approval/reversal/recovery entries. `CommissionEntry.php:25–38`; `CommissionLedger.php:22–170`. | Mostly implemented, with concurrency and lifecycle gaps below. |
| Payouts | Manual batch based on available entries, approval, mark paid/cancel, references and audit. `PartnerPayoutService.php:19–122`. | Partially implemented: no immutable payout model, evidence attachment, payment integration, minimum thresholds, partner request flow, or strong transition concurrency controls. |
| Audit | Partner audit rows relate actor, partner, lead, commission and payout. Migration lines 136–149; `PartnerAudit.php`. | Implemented for covered service transitions. There is no actor IP/device/request evidence or immutable WORM storage. |
| Analytics | Partner dashboard has lead, activated venue and money totals; platform page lists partners/leads/rules/entries/payouts/audit. `Partner/DashboardController.php:18–58`; `Platform/SalesController.php:22–120`. | Partially implemented: no conversion funnel, stage aging, region/source breakdown, activity metrics, CSV/export, or payout reconciliation report. |

## Workflow traceability

### Partner identity and access

1. A platform administrator submits a user email to `POST /platform/sales/partners` (`routes/web.php:642`).
2. `ManageSalesPartner::create()` creates the profile, unique referral code and audit event (`app/SalesPartners/ManageSalesPartner.php:17–46`).
3. `/partner/*` routes require authentication and `EnsureSalesPartner` (`routes/web.php:576–584`; `EnsureSalesPartner.php`).
4. Suspended partners cannot create leads or issue referral links; their dashboard remains viewable. This is tested in `SalesPartnerModuleTest.php:98–106`.

Security positive: a partner is prevented from simultaneously being a platform admin or an organization member when created. Partner lead routes scope lookups to the current partner (`Partner/LeadController.php:116–119`). Payout instructions are encrypted and hidden from serialized responses (`SalesPartnerProfile.php:18, 59–66`).

### Lead ownership and protection

- Lead creation checks partner status, email self-referral, and a normalized business/contact hash (`LeadManager.php:26–57`). Existing protected leads from another partner become a disputed record rather than silently changing ownership (`lines 33–37`).
- A platform administrator can override a non-attributed dispute with a reason, and an audit event is recorded (`lines 200–231`).
- The configured protection window is 60 days (`config/sales_partners.php:4`).

Limitations: the hash intentionally ignores `city` (`LeadManager.php:234–240`), but there is no database uniqueness constraint/transaction around initial hash lookup and creation. Concurrent submissions can therefore create two clear protected leads. Existing registered venues/organizations are only rejected when activation is attempted; a partner can create a lead that corresponds to an existing venue under a differing business/contact record.

### Referral attribution and registration

- `/sales-referral/{code}` verifies an active partner, records a server-trusted session referral, then redirects to registration (`routes/web.php:155–160`; `SalesPartnerReferralController.php`).
- `TrafficAttribution` stores partner profile/code/seen time in server session and enforces a 30-day lookback plus current active status (`app/Analytics/TrafficAttribution.php:192–252`; `config/sales_partners.php:5`).
- A raw `?partner=` marker is analytics-only and cannot create commission-grade attribution. The trusted route is tested in `SalesPartnerModuleTest.php:108–136`.
- Owner registration creates an onboarding lead and organization-level attribution (`PartnerRegistrationAttributor.php:37–88`).

Limitations: no referral invitation record, expiry/revocation per invitation, one-time token, recipient binding, or consent/disclosure workflow. `PartnerRegistrationAttributor` has no transaction/row locks; duplicate concurrent registrations can surface a database uniqueness exception rather than a stable business response.

### Verification, commissions, and payouts

1. The partner can progress the lead through New → Contacted → Demo scheduled/Interested → Onboarding; terminal options include Lost and Expired. `SalesLeadStatus.php`; partner UI removes Activated/Won from partner actions (`Partner/LeadController.php:58–61`).
2. A platform admin verifies the actual owner, organization membership and venue, then creates/updates attribution and marks the lead Activated (`LeadManager.php:129–197`; `Platform/SalesLeadController.php:27–43`).
3. **Separate action required:** only transition to Won calls `CommissionLedger::awardActivation()` (`LeadManager.php:122–124`), and the ledger explicitly rejects a merely Activated lead (`CommissionLedger.php:22–32`).
4. The platform can approve Pending ledger entries, create a manual payout batch of Available entries, approve it, then record its external payment reference (`CommissionLedger.php:80–96`; `PartnerPayoutService.php:19–104`).

The code uses ledger idempotency keys for repeat commission award requests (`CommissionLedger.php:44–75`) and locks entry selection when making a payout (`PartnerPayoutService.php:32–60`). Those are good foundations, but the state-transition rechecks are insufficient (see P0/P1 below).

## Capability matrix

Legend: **Full** = implemented and covered by the inspected suite; **Partial** = implemented with material limitation; **Unverified** = code exists but no targeted test/E2E evidence; **Missing** = not found in scope; **N/A** = outside this V1’s declared design.

| Required capability | Status | Evidence / qualification |
| --- | --- | --- |
| Create distinct partner account | Partial | Admin creates profile for an existing user; no invite, approval, acceptance or reactivation workflow. |
| Separate partner/owner/platform access | Full | Creation excludes tenant/admin identities; routes and tests enforce role isolation. |
| Suspend partner and stop new referrals/leads | Full | Profile status plus tests at `SalesPartnerModuleTest.php:98–106`. |
| Partner profile management / payout details change | Missing | No partner update route or safe payout-details update service found. |
| Register lead | Full | Partner lead create route/controller/service and validation. |
| Structured lead details | Partial | Business/contact/city/source/notes/onboarding fields exist; activity/follow-up history is absent. |
| Duplicate/conflict prevention | Partial | Deterministic hash and disputes exist, but no DB uniqueness or transaction; concurrency is untested. |
| Lead protection expiry | Partial | Timestamp and `isProtected()` semantics are tested; no scheduled expiry job/notification/archive. |
| Existing customer/venue prevention | Partial | Referral registration rejects some existing linked leads; no comprehensive venue/org identity search at lead entry. |
| Platform dispute resolution | Full | Override with audit and attribution lockout is implemented/tested. |
| Partner lead lifecycle | Partial | Stages and valid transitions exist; missing follow-up scheduling, activity log and stale-lead automation. |
| Partner referral link / QR | Full | Trusted route and QR endpoints are active-only and tested. |
| Referral attribution integrity | Partial | Trusted server session, code snapshot and lookback exist; no per-invite token controls or concurrency protection. |
| Manual platform verified activation | Full | Verifies ownership/venue relationship and creates attribution. |
| Activation commission automatically issued | Broken | Verified activation stops at Activated; a second explicit Won transition is necessary. |
| Fixed activation commissions | Partial | Implemented, configurable, dated; only fixed/PHP/one trigger and multi-active rules may stack. |
| Commission idempotency | Partial | Unique idempotency key prevents normal duplicate row; concurrent first-or-create failure behavior is not handled/tested. |
| Commission approval/reversal/adjustment | Partial | Implemented/audited; no rejection state, approval locking or dual control. |
| Manual payout batching | Partial | Available entries lock/reserve correctly in normal path; no min thresholds or partial-selection UI. |
| Payout approval/payment/cancel audit | Partial | Events and reference recorded; state transition locking/rechecks are incomplete; no payout evidence upload. |
| Partner reporting | Partial | Basic counts/totals and recent leads/payouts only. |
| Platform operations reporting | Partial | Lists/summary present, no funnel, cohort, export, aging, or reconciliation. |
| Automated follow-up / reminders | Missing | No sales-partner scheduled command in `routes/console.php:11–35`; no related job found. |
| Notifications/email for partner workflow | Missing | No sales-partner notification job/mail flow found. |
| E2E browser regression coverage | Missing | Only booking-concurrency E2E infrastructure was found; no Sales Partner browser spec. |

## Security and authorization assessment

### Confirmed strengths

- Sensitive payout details and lead contact values use encrypted casts (`SalesPartnerProfile.php:64`; `SalesLead.php` casts) and payout details are hidden.
- Partner lead access is owner-scoped (`Partner/LeadController.php:116–119`), and tests verify other partners receive 404 (`SalesPartnerModuleTest.php:161–180`).
- Public referral route only accepts active partner codes; browser query markers do not establish commission-grade evidence.
- Attribution and commission ledger identity/facts are protected from direct model update/delete (`SalesPartnerAttribution.php:17–26`; `CommissionEntry.php:25–38`).
- Platform actions remain behind platform-admin routes.

### Residual security/financial integrity concerns

1. `PartnerPayoutService::markPaid()` checks `Approved` **before** entering its transaction but does not recheck after `lockForUpdate()` (`lines 81–103`). Two concurrent requests that began while Approved can both record the payout as paid, overwrite the reference, and create duplicated audit events. `approve()` and `cancel()` also lack a transactional compare-and-set state transition.
2. Lead hash lookup/create is not atomic (`LeadManager.php:30–57`) and the column only has an index, not a uniqueness guarantee (migration line 33). This permits race-created duplicate protected lead claims.
3. Referral registration performs multiple writes without a transaction (`PartnerRegistrationAttributor.php:37–88`). A unique attribution collision is likely to return a 500 unless handled.
4. Commission award iterates every active rule (`CommissionLedger.php:35–75`); the system has no rule overlap validator or DB constraint. Two active effective rules can create multiple activation payments.
5. Partner suspension prevents new activity but there is no explicit policy for Pending/Available commissions, unpaid payouts, or existing protected leads following suspension.

## V1 versus later phases

### Present V1

- Platform-provisioned partner account, referral code and QR link.
- Protected partner lead register with manual lifecycle handling and platform dispute override.
- Assisted onboarding and verified organization/venue attribution.
- Fixed PHP activation commission ledger, manual approval, manual external payout recording, reversal/recovery and audit records.
- Basic partner and platform dashboards.

### Later phase recommendations (not verified as present)

- Partner application/invitation, acceptance, payout-profile self-service and consent.
- Lead activity timeline, reminders, follow-up tasks, stale-lead alerts and SLA reporting.
- Strong identity matching with privacy-preserving existing-customer/venue matching.
- Flexible commission rules (percentage, recurring/revenue-based, caps, tiering), rule priority/overlap validation and explicit earning event.
- Payout export, evidence upload, dual approval, reconciliation, minimum thresholds and provider integration.
- Consent-managed marketing/referral disclosures, invitation expiration/revocation, recipient-bound links, rate limits and abuse monitoring.
- Funnel/region/source analytics, downloadable reports and immutable operations audit exports.

## Audit conclusion

Core V1 workflow and basic access isolation are real and passing their existing tests. Do not claim fully automated commissions, scheduled lead follow-ups, or production-grade payout controls. Address the P0 items in `sales-partner-gap-analysis.md` before relying on this program for real partner compensation.
