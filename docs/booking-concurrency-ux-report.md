# Booking concurrency UX regression report

**Scope:** local, disposable `court_marketplace_test` only.  
**Run date:** 2026-11-23.  
**Browser:** Playwright Chromium, with separate browser contexts for competing players.  
**Safety:** mail uses Laravel's `array` mailer; queues run synchronously; payment configuration uses dummy test keys only; the suite never opens hosted checkout or contacts PayMongo.

## Test architecture

`scripts/e2e/run-booking-concurrency-ux.sh` prepares a fresh test schema, seeds `DemoVideoSeeder`, builds frontend assets, and starts a localhost-only PHP test server. `tests/E2E/booking-concurrency.spec.js` performs player-visible checks and asks a separate test-only Laravel process for authoritative booking counts and controlled expiry/review state.

For payment lifecycle UI coverage, the runner invokes the CLI-only `testing:apply-payment-event` fixture. It refuses to run unless `APP_ENV=testing` and the active database is exactly `court_marketplace_test`; it has no HTTP route, no provider credentials, and calls the normal `ApplyVerifiedPaymentEvent` transition service under its production locks.

The browser runner intentionally refuses to run unless `E2E_DB_DATABASE=court_marketplace_test`. It does not use development or production data.

## Results

Final Playwright execution: **12 passed** (desktop Chromium for UX-01–UX-10
and tablet, plus iPhone-sized Chromium for the mobile keyboard regression).

| ID | User action and expected UX | Actual browser result / database result | Status | Evidence / severity |
| --- | --- | --- | --- | --- |
| UX-01 | Two independent players submit one slot. One should hold it; the other should see a clear conflict and recovery link. | One browser reached the held booking page; the other remained on the review page with the availability error and **Choose another time**. Database count for the resource/start was exactly one. No 500 or console error. | PASS | Automated Playwright; P2 follow-up only: add a stable conflict test id. |
| UX-02 | A stale review must not proceed to a false confirmation after another player reserves the slot. | The fresh player created the only booking. The stale player was returned to the review page with an availability conflict; database count was one. | PASS | Automated Playwright. |
| UX-03 | Repeated submit must show a submitting state and create one hold. | The button synchronously reported `disabled` and `aria-busy=true`; a repeated activation could not create another booking. The final page was one held booking and the database count was one. | PASS | Automated Playwright. |
| UX-04 | A pending online-payment hold must block a competing booking but not claim confirmation. | Player A saw **Pending payment** and **Finish before the hold runs out**, not confirmation. Player B received a conflict; database count was one. | PASS | Automated Playwright; dummy payment configuration only. |
| UX-05 | An expired hold must display expiry, release the slot, and allow a replacement hold. | Test-controlled expiry produced **This hold expired** and **Find another time**. A second player successfully held the released slot. | PASS | Automated Playwright with test-database state fixture. |
| UX-06 | A paid callback after hold expiry must be review-required, not a confirmed game. | Test-controlled late-paid state displayed **Let's double-check your payment** plus the expired state, with no confirmation message. | PASS | Automated Playwright with test-database state fixture. |
| UX-07 | Two concurrent duplicate verified-payment events should create one customer-facing success state. | One test-only CLI process returned `processed`; the duplicate returned `duplicate`. The player saw one confirmed game. Database assertions found one external-event transition, one settlement entry, one completed-booking analytics event, and the durable player/owner notification handoff markers. | PASS | Automated Playwright plus two independent Laravel CLI processes; no external provider request. |
| UX-08 | Player and staff manually contend for a slot; exactly one visible flow wins and the loser remains recoverable. | The player hold and staff Inertia manual-booking form were submitted in parallel. Exactly one booking existed. The player loser received an announced, focused conflict plus **Choose another time**; the staff loser remained on an editable form with conflict feedback. | PASS | Automated Playwright; stable selectors on the owner form and player conflict state. |
| UX-09 | Two overlapping two-court reservations must not show a partial group success. | The browser selected two courts through the live schedule, reviewed two line items and a grand total, then submitted competing group holds. Only one group with exactly two bookings was persisted; the shared court had one booking and the loser received the editable group conflict/recovery path. | PASS | Automated Playwright plus authoritative group/database assertion. |
| UX-10 | Paid cancellation, provider refund, and replacement availability must agree. | A payment was confirmed through the testing-only lifecycle fixture, cancelled through the player UI, transitioned to refunded through the same guarded fixture, and then replaced by a second player at the original time. The original game stayed cancelled/refunded. | PASS | Automated Playwright; no refund provider or real payment call. |
| Mobile / keyboard | The hold action must be reachable and operable from the mobile viewport. | iPhone-sized Chromium viewport reached and focused the labelled hold button. | PASS | Automated Playwright Chromium. |
| Tablet / keyboard | The booking review must keep its primary action focusable and free of page-width overflow. | A 768px viewport focused and displayed the labelled hold action; the document had no horizontal page overflow. | PASS | Automated Playwright Chromium. |

## Companion server-side evidence

`docker compose --profile tools run ... php artisan test tests/Feature/BookingConcurrencyTest.php`

- **16 passed, 106 assertions, 75.01 seconds.**
- Includes two-player and ten-player contention, worker-pool contention, adjacent versus overlapping time windows, player/staff contention, multi-court atomicity, failed/expired payment recovery, cancellation/refund release, double-submit safety, and duplicate PayMongo webhook idempotency.

## Defects found and fixed

### Frontend: missing carousel initializer — fixed

The browser suite uncovered an uncaught `bindCourtCarousels is not defined` error on ordinary marketplace pages. `resources/js/pwa.js` invoked the function on every `DOMContentLoaded` event but did not define it. The function is now implemented with accessible previous/next buttons and scroll-state updates. This was a frontend defect; it did not alter booking or payment business rules.

### Test-environment defects — fixed

- The password form and hold form selectors assumed obsolete route actions. Tests now identify the actual password form and `/holds` endpoint.
- Rejected booking holds return to the same review URL. Tests now wait for navigation rather than assuming a changed URL.
- The dedicated runner now compiles assets, temporarily disables the stale local Vite hot file, and uses a test-only PHP router that serves static assets correctly.
- The test-database reader now uses Compose `--no-deps`, preventing a diagnostic query from recreating the shared test database.
- The mobile project now explicitly uses Chromium instead of the WebKit browser embedded in the iPhone device preset.

## Screenshots, traces, and network evidence

Playwright is configured to retain a screenshot, video, and trace on failure under the ignored local `test-results/` directory. The final passing scenarios have no failure artifact. Earlier setup/debug artifacts remain locally only and are not source-controlled. Each passing browser scenario also checks the authoritative MySQL state through the test-only Laravel process; a visible success message alone is never treated as proof.

## Remaining risks and recommendations

### P0

None found in the executed player concurrency, payment-hold, expiry, or late-callback flows.

### P1

- Keep the companion backend webhook race suite mandatory in CI even though the browser suite now covers duplicate-event presentation. The backend suite remains the higher-volume deadlock/worker-pool proof.
- Review Playwright artifacts on every failed CI run before changing any booking, payment, or recovery assertion.

### P2

- Add a visual accessibility pass at small-phone and tablet widths after any schedule/checkout layout change.
- Consider a compact test result reporter that links failed Playwright trace paths from CI artifacts.

## Manual staging checklist

Use a staging-only venue, sandbox payment configuration, and test addresses. Never reuse real customer emails or provider keys.

1. Open one available court/time in two independent browser sessions. Submit both; confirm one held booking, one readable conflict, no 500, and a route back to availability.
2. Leave a booking review page open. Complete the same slot from another session, then submit the stale page. Confirm it cannot enter checkout or show confirmation.
3. Rapidly press the hold action. Confirm it immediately shows a submitting/disabled state and only one booking/payment record is created.
4. Choose online payment but do not complete sandbox checkout. Confirm the booking shows pending payment and blocks a second player.
5. Let a sandbox hold expire (or use a staging-only operator tool). Confirm the original page says expired and another player can reserve it.
6. Deliver a sandbox paid callback after expiry. Confirm the player sees review-required status, never a confirmed game or promised refund.
7. From a staff account, create a manual booking while a player is attempting the same slot. Confirm exactly one success and that the owner calendar/player schedule converge.
8. Select two courts as one group in two sessions. Confirm a losing group does not present partial or full success and can return to editable selection.
9. Complete a sandbox payment, then exercise supported cancellation/refund handling. Confirm the cancelled/refunded game stays visibly non-active and a replacement booking is possible.
10. Repeat the player checks on a small mobile viewport with keyboard navigation. Confirm status text, recovery actions, and checkout/hold controls remain reachable.
