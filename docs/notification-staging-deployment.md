# Staging notification deployment checklist

Target: `staging.finacourt.asia`. These are staging instructions only; do not
reuse staging keys, recipients, or database commands in production.

## Before deployment

1. Confirm the expected commit is checked out and review the diff. Keep
   production data and production VAPID keys untouched.
2. Configure staging-only environment values in `.env.staging` (kept outside
   Git):

   ```dotenv
   MAIL_MAILER=smtp
   MAIL_HOST=...
   MAIL_PORT=587
   MAIL_USERNAME=...
   MAIL_PASSWORD=...
   MAIL_ENCRYPTION=tls
   MAIL_FROM_ADDRESS=notifications@staging.finacourt.asia
   MAIL_FROM_NAME="FinACourt Staging"

   WEB_PUSH_ENABLED=true
   VAPID_PUBLIC_KEY=...
   VAPID_PRIVATE_KEY=...
   VAPID_SUBJECT="mailto:notifications@staging.finacourt.asia"
   ```

3. Generate a VAPID pair once, in a disposable local/staging shell, then copy
   the values into the staging secret store. Do not generate it on every deploy:

   ```bash
   docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml \
     exec app php artisan notifications:generate-vapid
   ```

4. Use a mail-provider staging allowlist that contains only team-controlled
   inboxes. Verify sender-domain SPF/DKIM/DMARC through the provider console;
   do not change DNS automatically from this application.

## Deploy

```bash
docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml \
  up -d --build

docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml \
  exec app php artisan migrate --force

docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml \
  exec app php artisan optimize:clear

docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml \
  up -d --force-recreate queue scheduler app web
```

`composer install` and the frontend build are included in the production image
build. If the deployment process uses a prebuilt image instead, verify the
image was built after `composer.lock` and frontend asset changes.

## Verify services

```bash
docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml ps
docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml logs --tail=200 queue scheduler app
docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml exec app php artisan schedule:list
docker compose --env-file .env.staging -p finacourt-staging -f docker-compose.staging.yml exec app php artisan queue:failed
```

The queue command must include `emails,notifications,default`. The scheduler
must be running because `bookings:send-reminders` is hourly and protected by
`withoutOverlapping()`.

## Smoke test

1. Open the staging site in a new browser context and confirm the service
   worker updates. In DevTools, verify the active worker is `/sw.js`.
2. Sign in using the staging allowlisted player account, enable browser push,
   and confirm the subscription appears in notification settings.
3. Complete a dummy-payment booking and verify player/owner bell, notification
   history, mail-catcher/inbox, and browser push behavior.
4. Replay the test webhook. Confirm no duplicate delivery records are created.
5. Cancel the booking, test a refund update, and run the single-court and
   multi-court booking smoke flows.

## Rollback

1. Redeploy the last known-good image/commit with the same Compose project and
   environment file.
2. Restart `app`, `queue`, `scheduler`, and `web` together.
3. Do **not** roll back notification database migrations by deleting rows or
   restoring a database casually. The tables are additive and can safely remain
   while an application rollback is investigated.
4. If a VAPID configuration is wrong, disable push with
   `WEB_PUSH_ENABLED=false`, recreate `app` and `queue`, and keep email/in-app
   service updates operating while it is corrected.
