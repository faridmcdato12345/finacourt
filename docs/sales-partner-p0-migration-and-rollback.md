# Sales Partner P0 migration, recovery, and rollback

## Scope and safety boundary

Run this runbook only during a controlled deployment. The P0 migration adds
claim, activation-decision, and resolution records; it does not rewrite
commission amounts, statuses, payout records, or payment records.

The commands below were exercised on 2026-12-06 against an isolated MySQL
database, never a production database. MySQL DDL implicitly commits, so a
failed migration must be treated as a potentially partial schema change.

## Preflight

1. Take and verify a database backup. A backup is not permission to restore it
   over a live system; see [Disaster recovery](#disaster-recovery).
2. Run the rule check **before** P0. It reads only pre-existing
   `commission_rules` data and is compatible with the pre-P0 schema:

   ```bash
   php artisan sales-partners:commission-rule-conflicts
   ```

   It exits non-zero when active rule windows overlap. End-date or deactivate
   the unintended rule; do not guess which rule should win.
3. Find duplicate non-null payout references globally. P0 makes the reference
   globally unique because the current manual-payout model has no provider,
   sender account, or recipient identifier with which to safely scope it:

   ```sql
   SELECT payment_reference, COUNT(*) AS total
   FROM partner_payouts
   WHERE payment_reference IS NOT NULL
   GROUP BY payment_reference
   HAVING COUNT(*) > 1;
   ```

   The migration runs this same preflight before its first DDL statement and
   fails closed if rows exist. Document and reconcile every historical
   duplicate before retrying.
4. Ensure only one deployment worker runs migrations.

## Apply and verify

```bash
php artisan sales-partners:commission-rule-conflicts
php artisan migrate --force
php artisan sales-partners:commission-rule-conflicts
php artisan sales-partners:activation-reconciliation-report --exit-zero
php artisan about --only=environment
```

`activation-reconciliation-report` is read-only. It reports historical
activated attributions without a normal commission or with multiple normal
activation commissions. Use its default non-zero exit status in a pre-release
check if unresolved records should block the release; `--exit-zero` is for
reporting an already-known backlog.

## Partial migration recovery

Do not assume a failed `migrate` rolled back. Inspect the migration row and
the schema first:

```sql
SELECT migration, batch
FROM migrations
WHERE migration = '2026_12_06_000001_harden_sales_partner_financial_integrity';

SHOW TABLES LIKE 'sales_partner_%';
SHOW TABLES LIKE 'commission_rule_locks';
SHOW INDEX FROM partner_payouts
  WHERE Key_name = 'partner_payout_payment_reference_unique';
```

The migration is intentionally resumable when its preflight passes: each P0
table and the unique index is created only if absent, then deterministic
non-financial backfills run with `updateOrInsert`. After fixing the cause of a
failed attempt, rerun `php artisan migrate --force`, then repeat the postflight
commands above. Do not manually insert a migration row to make a partial DDL
attempt disappear.

If duplicate references caused the failure, no P0 tables should have been
created because that check runs first. Confirm that fact before changing
historical payout data.

## Rollback policy

### 1. Before any P0 activity

Only where no P0 claims, outcomes, conflicts, or resolutions have been
created, rollback can be used to undo a failed rollout:

```bash
php artisan migrate:rollback --step=1 --force
```

This was tested on the isolated MySQL database immediately after applying the
P0 migration. Verify the P0 migration is the latest batch before issuing the
command; otherwise it can target an unrelated latest migration.

### 2. After P0 activity exists

Do **not** run a blind rollback. The down migration drops
`sales_partner_activation_resolutions`, activation outcomes, lead claims,
claim-conflict records, and rule locks. Those records provide the decision
trail for both issued and non-issued commissions. Use a forward corrective
migration or application fix, preserving the financial ledger and audit trail.

### 3. Disaster recovery

A full restoration is a coordinated incident-recovery operation, not a normal
feature rollback. Assess and reconcile transactions written after the selected
backup, including court reservations, payments, owner payouts, partner payout
records, claims, activation decisions, and audit events. Do not overwrite a
live database with an older backup without a documented reconciliation and
approved maintenance plan.

## Evidence from the isolated MySQL run

| Check | Result |
| --- | --- |
| Pre-P0 conflict command after rolling back P0 | Passed; command returned no active overlap and did not require P0 tables. |
| Duplicate payout preflight | Passed; duplicate reference stopped migration before P0 schema creation. |
| P0 apply and post-P0 conflict command | Passed. |
| Application boot (`artisan about`) | Passed. |
| Partial DDL recovery | Passed; one P0 table was retained, the migration row and remaining P0 tables were removed, and rerunning the migration recreated all missing tables/index without error. |
