# Notification manual testing

This checklist complements the automated tests. It must be run only against a
local mail catcher or approved staging test inboxes. Never use a customer email
address, real payment credentials, or a production VAPID key for these checks.

## Test accounts and safety

1. Use a dedicated player, owner, and staff test account. Ensure the staff
   account has **Bookings and schedules** permission.
2. Set `MAIL_MAILER=array` for automated local tests, or point local SMTP to a
   mail catcher such as Mailpit. For staging, use a recipient allowlist at the
   mail provider and addresses controlled by the test team.
3. Set a test payment provider configuration. Do not visit a live PayMongo
   hosted checkout while testing notifications.

## Booking and payment messages

1. Make a future booking as the player and complete the test payment flow.
2. Confirm the player receives exactly one booking confirmation in the bell,
   notification history, and enabled email/push channels.
3. Confirm the owner and a booking-authorized staff account receive exactly
   one new-booking update. A staff member without that permission must not.
4. Repeat the same payment webhook/event. Verify no additional rows are added
   for the same recipient, channel, and event occurrence.
5. Mark the payment as failed in the test flow. Confirm the booking/payment
   state changes correctly and a failed-payment notification does not alter it.

## Cancellations, refunds, and reminders

1. Cancel a future confirmed booking. Confirm the player, owner, and eligible
   staff receive a cancellation update with a working, authenticated link.
2. Submit then approve/reject a test refund request. Confirm the correct party
   receives each update and the link opens only their authorized view.
3. Create three confirmed bookings: one due inside the configured reminder
   window, one cancelled, and one outside the window. Run:

   ```bash
   docker compose exec app php artisan bookings:send-reminders
   ```

   Verify only the due confirmed booking receives one reminder. Run it again;
   no duplicate reminder should appear.

## Notification center and preferences

1. Sign in as each test account on desktop and mobile widths.
2. Confirm the bell is visible, its unread count matches the history page, and
   its dropdown shows category, timestamp, empty state, and recent updates.
3. Open a notification. It must mark itself read and navigate only to an
   authorized FinACourt destination. Use a second account to confirm it cannot
   open or mark the first account's notification.
4. Use **Mark all read**, refresh the page, and confirm the count remains zero.
5. Open **My bookings → Game alerts**. Disable one service channel, trigger a
   new test event, and confirm only that channel is suppressed.

## Browser push

### Android Chrome and desktop browsers

1. Open notification settings over HTTPS and press **Enable browser
   notifications**. Permission must be requested only after that tap.
2. Press **Send a device test**. Confirm the operating-system notification is
   displayed, then test a server-generated event.
3. Click the notification. It must return to a same-origin, authenticated
   FinACourt page.
4. Register a second browser/device with the same account. Trigger one event;
   both active subscriptions should receive it, while delivery tracking remains
   one logical web-push delivery per recipient/event.

### iPhone/iPad

1. In Safari, use **Share → Add to Home Screen**, then open the installed
   FinACourt web app and sign in.
2. Open notification settings in the installed app and enable browser
   notifications. Safari in a normal tab should show the installation guidance
   instead of silently requesting permission.
3. Test foreground and background delivery and tap behavior on a physical
   device. This cannot be proven by browser automation alone.

## Queue failure and recovery

1. Stop the queue worker:

   ```bash
   docker compose stop queue
   ```

2. Trigger a test booking event. Confirm the booking succeeds and a pending
   `notification_deliveries` record exists; it must not block payment or booking
   state transitions.
3. Start the worker and inspect logs:

   ```bash
   docker compose up -d queue
   docker compose logs -f queue
   docker compose exec app php artisan queue:failed
   ```

4. Confirm the delivery becomes `accepted` or `skipped` as appropriate. A
   permanently failed job records its error without changing the booking.

## What requires human verification

Automated tests cover preference enforcement, durable idempotency, queue job
behavior, notification ownership, and service-worker source behavior. Actual
mail inbox placement, Android/iOS browser permission prompts, background push,
and provider delivery/bounce events require the device and provider checks
above.
