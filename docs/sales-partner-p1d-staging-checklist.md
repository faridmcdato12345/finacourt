# Sales Partner P1D — Controlled Staging Checklist

Date: 2026-12-14 (Asia/Singapore). This checklist is preparation only; it does not claim staging validation has occurred.

## Preconditions and staging configuration safety

1. Confirm `APP_ENV=staging` and `APP_DEBUG=false` with an isolated staging database (`finacourt-staging`), PayMongo sandbox/test credentials only, and controlled email recipients or a safe staging mail transport. Never use production credentials, databases, or real external recipients.
2. Confirm the deployment contains migration `2026_12_13_000001_create_sales_partner_recruitment_tables` (note: sorts before P1C `2026_12_13_000002_create_partner_payout_evidence_table` lexicographically and runs cleanly as a new pending batch on upgrade from P0/P1C).
3. Confirm the platform-admin account can access **Platform → Sales → Partner applications** (`/platform/sales/applications`) and **Recruitment settings** (`/platform/sales/recruitment-settings`).
4. Keep **Enable public applications** off until the reviewer is ready. Recruitment is disabled by default (`public_recruitment_enabled = 0`).
5. Confirm `app`, `web`, `queue`, `scheduler`, and `db` containers belong to `finacourt-staging`; record their running Docker image IDs and health status.
6. Confirm `php artisan migrate:status` includes `2026_12_13_000001_create_sales_partner_recruitment_tables` as `Ran`, then inspect `sales_partner_recruitment_settings` for `public_recruitment_enabled = 0` before enabling any test.
7. Use synthetic applicant identities and an approved controlled test mailbox (for example `p1d.partner.test+<date>@example.test` routed only to an authorized test inbox).

## Required manual VPS deployment evidence

Because `.github/workflows/deploy-staging.yml` explicitly preflights Sales Partner migrations only through P1C (`2026_12_13_000002_create_partner_payout_evidence_table`) and verifies only P1 routes/pages (and was not modified in this task), capture all of the following evidence manually on the staging VPS during controlled deployment:

1. **Pre-migration backup & checksum:** Stop `web`, `app`, `queue`, and `scheduler` before migrating; create a compressed `mysqldump --single-transaction --routines --events` backup (`0600` permissions); verify non-empty size, `gzip -t`, and `sha256sum` file.
2. **Applied P1D migration & schema:** Confirm `php artisan migrate:status` reports `2026_12_13_000001_create_sales_partner_recruitment_tables` as applied; verify `sales_partner_recruitment_settings`, `sales_partner_applications`, and `sales_partner_application_events` exist along with the `active_email_key` unique index and `sp_app_event_application_fk` foreign key.
3. **Running Docker image IDs:** Record the exact running image IDs of `finacourt-staging-app-1`, `finacourt-staging-web-1`, `finacourt-staging-queue-1`, and `finacourt-staging-scheduler-1` and verify they match the newly built images (not stale pre-deploy containers).
4. **App and web health checks:** Verify `/up` returns HTTP 200 and the web container health check (`nginx-health`) is healthy.
5. **Queue and scheduler startup:** Verify `finacourt-staging-queue-1` and `finacourt-staging-scheduler-1` are `Up` without crash loops and that queued verification mail processes only to the approved test mailbox.
6. **Public recruitment routes:** Verify `/sales-partners` returns HTTP 200 in the intentionally closed state, `/sales-partners/apply` returns HTTP 404 while closed, `/sales-partners/terms` returns HTTP 200, and `/sales-partners/status` returns HTTP 200.
7. **Protected administrator routes:** Verify `/platform/sales/applications` and `/platform/sales/recruitment-settings` redirect unauthenticated visitors (`302` to `/login`), return `403` for non-admin users, and load `200` for a platform administrator.
8. **Public Vite manifest:** Fetch `https://staging.finacourt.asia/build/manifest.json` with `Cache-Control: no-cache` and confirm entries exist for:
   - `resources/js/Pages/Platform/Sales/Applications.vue`
   - `resources/js/Pages/Platform/Sales/ApplicationShow.vue`
   - `resources/js/Pages/Platform/Sales/RecruitmentSettings.vue`
9. **Runtime logs:** Inspect recent `app`, `web`, `queue`, and `scheduler` logs for PHP/SQL/queue exceptions and confirm zero plaintext verification, status, or activation tokens appear in logs.
10. **Disabled-by-default state:** Confirm `sales_partner_recruitment_settings.public_recruitment_enabled = 0` immediately after deployment and again after completing controlled testing.
11. **Isolation guarantee:** Confirm no production service, database, payment credential, payout action, or real customer recipient was touched.

## Founder controlled validation workflow

### 1. Configure recruitment

1. Sign in as a platform administrator.
2. Navigate to `/platform/sales/recruitment-settings`.
3. Set a safe verified-venue threshold and optional active-partner capacity; enable public applications only for this controlled test.
4. Expected: the settings page displays the verified marketplace venue count and used partner capacity. Saving creates no commission, payout, or financial record.

### 2. Submit and verify an application

1. In a separate logged-out browser profile, open `/sales-partners`, then **Apply** (`/sales-partners/apply`).
2. Submit invalid input first (e.g., short reason or unchecked consent) to confirm visible validation feedback; then submit valid synthetic contact details, territory, a reason of at least 30 characters, and both policy acknowledgements.
3. Expected: generic success response, queued verification email delivered to the controlled mailbox with a staging-domain link, no disclosure of duplicate identity state.
4. Open the secure verification link once.
5. Expected: application moves to **Pending review**, the first verification link no longer works (`404`), and a private status link is delivered.
6. Open `/sales-partners/status` and request a status link using both the real synthetic address and an unknown address.
7. Expected: identical generic success message in both cases.

### 3. Review and approval

1. As platform administrator, navigate to `/platform/sales/applications`.
2. Filter by applicant, open **Review**, confirm submitted details and audit entries.
3. Enter an internal note and click **Mark under review**, then approve with a synthetic internal note.
4. Expected: `review_note` and immutable audit events (`application.under_review`, `application.approved`) persist with reviewer identity and note metadata, an activation email is queued to the controlled mailbox, and one partner-capacity position is reserved.
5. Test duplicate protection by submitting the same email again.
6. Expected: public response stays generic and no duplicate active application is created.

### 4. Activation and authorization

1. Follow the activation link from the controlled mailbox.
2. For a **new applicant** (no existing user account), set and confirm a 12+ character password; for an **existing player account**, verify the form prompts for `current_password` only (confirming wrong password fails without authenticating, and valid current password activates without overwriting their existing password).
3. Expected: exactly one Sales Partner profile is created; existing player passwords are never overwritten; owner, platform-admin, and suspended-partner identities cannot activate; replaying the used activation link returns `404`.
4. Sign in as the activated partner and check `/partner/dashboard`, `/partner/tasks`, and `/partner/statements`.
5. Expected: existing partner workspace is available with no commission created by activation, no percentage commission policy, and no automatic payout.

### 5. Capacity, rejection, withdrawal, and post-test closure

1. With a capacity of one, attempt to approve a second synthetic application.
2. Expected: approval is blocked while the first unexpired approval or active profile consumes the slot.
3. Reject or withdraw an unactivated synthetic application.
4. Expected: obsolete activation/verification tokens are cleared (previously issued links return `404`), historical application/audit records remain immutable, capacity is released, and the address can re-apply later when recruitment is open.
5. Disable **Enable public applications** at `/platform/sales/recruitment-settings` once validation finishes and confirm `/sales-partners/apply` returns `404` while the existing active partner workspace stays operational.

## Records to inspect

- `sales_partner_recruitment_settings`
- `sales_partner_applications`
- `sales_partner_application_events`
- existing `sales_partner_profiles`
- existing `partner_audit_events`

Do not initiate a real payout, payment, commission approval, or production email during this checklist.
