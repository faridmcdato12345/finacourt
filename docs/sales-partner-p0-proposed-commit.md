# Proposed Sales Partner P0 release commit

## Candidate

- Branch: `release/sales-partner-p0`
- Base: `522ea4f97a7a38c0104897ba4c613518191cbd90`
- Candidate revision: base SHA plus the explicitly staged P0-only delta
- Proposed title: `feat(sales-partners): harden activation, attribution and payout integrity`

Founder authorization has been supplied for this reviewed P0-only local commit
after the final diff and source-preservation checks pass. No merge, push,
deployment, or production compensation enablement is authorized.

## Staged source scope

### Modified existing files

```text
app/Http/Controllers/Platform/CommissionRuleController.php
app/Http/Controllers/Platform/SalesController.php
app/Models/SalesLead.php
app/SalesPartners/CommissionLedger.php
app/SalesPartners/LeadManager.php
app/SalesPartners/ManageSalesPartner.php
app/SalesPartners/PartnerPayoutService.php
app/SalesPartners/PartnerRegistrationAttributor.php
config/sales_partners.php
resources/js/Pages/Platform/Sales/Index.vue
routes/web.php
scripts/e2e/run-booking-concurrency-ux.sh
tests/Feature/SalesPartnerModuleTest.php
tests/TestCase.php
```

### New P0 files

```text
app/Console/Commands/ReportSalesPartnerActivationReconciliation.php
app/Console/Commands/ReportSalesPartnerCommissionRuleConflicts.php
app/Http/Controllers/Platform/ActivationOutcomeResolutionController.php
app/Models/CommissionRuleLock.php
app/Models/PartnerPayoutReferenceLock.php
app/Models/SalesLeadClaim.php
app/Models/SalesPartnerActivationOutcome.php
app/Models/SalesPartnerActivationResolution.php
app/SalesPartners/CommissionRuleManager.php
database/migrations/2026_12_06_000001_harden_sales_partner_financial_integrity.php
scripts/testing/run-sales-partner-concurrency.sh
tests/E2E/sales-partner-p0.spec.js
tests/Integration/SalesPartnerConcurrencyTest.php
```

### Documentation

All `docs/sales-partner*.md` P0 policy, audit, test, migration, checklist,
verification, and isolation documents are intentionally included. The
repository ignores `/docs/*`, so each must be force-added explicitly; that is
intentional and reviewed, not a broad add.

## Explicit exclusions

Do not add any Open Play, player-booking/payment, QR Ph, map, marketplace,
PWA/navigation, CSS, or unrelated test changes present in the original developer
worktree.

## Before commit

```bash
git diff --cached --check
git diff --cached --name-only
git diff --cached --stat
```

After final verification only:

```bash
git commit -m "feat(sales-partners): harden activation, attribution and payout integrity"
```

Then record the resulting SHA in the release checklist and rerun candidate
validation from that immutable commit. Do not merge, push, deploy, or enable
real compensation as part of the commit.
