# FinACourt booking concurrency test report

**Scope:** test-first audit of reservation capacity handling.  
**Environment:** Docker `test` service, PHP 8.3, MySQL 8.4, `APP_ENV=testing`,
database `court_marketplace_test`. No staging/production data, real payment
provider, email, or queue was used.

## Architecture findings

| Area | Finding |
| --- | --- |
| Single-court creation | `App\\Bookings\\CreateBooking` is the centralized writer used by player and owner controllers. |
| Capacity lock | It starts a database transaction and locks the `resources` row with `lockForUpdate()` before checking interval conflicts and inserting a booking. |
| Conflict rule | `AvailabilityService` rejects any confirmed booking or unexpired hold where `start_at < requested_end` and `end_at > requested_start`; adjacent windows are allowed. |
| Multi-court creation | `CreateReservationGroup` opens an outer transaction, sorts selections by resource/time, creates child holds through `CreateBooking`, then makes one grouped payment. |
| Payment lifecycle | `ApplyVerifiedPaymentEvent` locks the resource, booking, and payment. Holds block capacity until expiry; failed payment cancels the hold; late paid events require review. |
| Database guardrail | The bookings table has supporting resource/time indexes, but no database exclusion/unique interval constraint. The application lock protocol is therefore the primary double-booking protection. |
| Redis / Open Play | No Redis booking lock or Open Play booking flow was found in the inspected codebase. |

## Test method

`tests/Support/ConcurrentDatabaseHarness.php` forks independent workers. Every
worker replaces its inherited PDO connection, records `SELECT CONNECTION_ID()`,
waits at a barrier, and is released together. The tests use committed fixtures,
not `DatabaseTransactions`, and query MySQL directly after each race for active
interval overlap, orphaned group records, and payment consistency.

The stress test makes 100 attempts in five waves of 20 real simultaneous
workers. This bounded pool protects local Docker/MySQL resources while still
creating actual contention.

## Automated scenarios

| Scenario | Expected | Latest execution |
| --- | --- | --- |
| 2 customers, same court and slot | 1 active hold/payment; 1 rejection | **PASSED** |
| 10 customers, same court and slot | 1 active booking; 9 rejections | **PASSED** |
| 100 customers, same court and slot | 1 active booking; 99 rejections; peak pool 20 | **PASSED** |
| Different courts, same window | Every independent court succeeds | **PASSED** |
| Overlap vs adjacent windows | Overlap rejects one; adjacent both succeed | **PASSED** |
| Online player vs authorized staff | One winner, no duplicate | **PASSED** |
| Overlapping multi-court groups | One complete group only; no partial child records | **PASSED** |
| Pending, expired, and late payment | Hold blocks; expiry releases; late paid is review-only | **PASSED** |
| Failed payment | Cancels hold and releases capacity | **PASSED** |
| Cancellation and refund | Cancelled/refunded booking stays released | **PASSED** |
| Forced failure after lock | Transaction rolls back; next booking succeeds | **PASSED** |
| Same-player double click | One hold and one payment only | **PASSED** |
| 2 identical payment webhooks concurrently | One confirmation and clean duplicate result | **PASSED (fixed run)** |
| 10 identical payment webhooks concurrently | One confirmation; 9 clean duplicate results | **PASSED (fixed run)** |
| 2 identical payment webhooks for a multi-court group | One group confirmation and clean duplicate result | **PASSED (focused run)** |
| 2 distinct paid-event IDs for one payment | One confirmation; second event is audit-only | **PASSED** |

## Latest measured execution

Fresh full regression run on **2026-11-23**:

- **16 passed, 106 assertions, 70.72 seconds**
- Run against the disposable Docker `test` service and `court_marketplace_test`.
- No production/staging database, real payment provider, email delivery, or
  queue adapter was used.

Command:

```bash
docker compose run --no-deps \
  -e FINACOURT_CONCURRENCY_METRICS_FILE=/var/www/html/storage/logs/booking-concurrency-metrics.ndjson \
  test php artisan test tests/Feature/BookingConcurrencyTest.php --testdox
```

The historical metrics below describe worker operation times only, so they do
not include fixture creation or schema work. The fresh full run above passed
every listed scenario. No successful booking race reported a deadlock,
lock-wait timeout, unexpected worker error, or duplicate active interval.

| Capacity scenario | Attempts | Actual peak workers | Created | Rejected | Errors | Avg ms | P95 ms | Max ms | Deadlocks / timeouts / duplicate active bookings |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| Same court, same slot | 2 | 2 | 1 | 1 | 0 | 71.584 | 80.855 | 80.855 | 0 / 0 / 0 |
| Same court, same slot | 10 | 10 | 1 | 9 | 0 | 112.937 | 185.703 | 185.703 | 0 / 0 / 0 |
| Same court, same slot (bounded stress) | 100 | 20 | 1 | 99 | 0 | 179.114 | 334.551 | 431.687 | 0 / 0 / 0 |
| Different courts, same slot | 10 | 10 | 10 | 0 | 0 | 156.372 | 256.989 | 256.989 | 0 / 0 / 0 |
| Overlapping windows | 2 | 2 | 1 | 1 | 0 | 60.667 | 69.430 | 69.430 | 0 / 0 / 0 |
| Adjacent windows | 2 | 2 | 2 | 0 | 0 | 56.898 | 70.772 | 70.772 | 0 / 0 / 0 |
| Public online vs staff manual | 2 | 2 | 1 | 1 | 0 | 48.598 | 55.765 | 55.765 | 0 / 0 / 0 |
| Overlapping multi-court groups | 2 | 2 | 1 | 1 | 0 | 73.607 | 83.792 | 83.792 | 0 / 0 / 0 |
| Same-player double click | 2 | 2 | 1 | 1 | 0 | 37.537 | 43.461 | 43.461 | 0 / 0 / 0 |

The historical duplicate-webhook race recorded one processed event and one
unexpected unique-key exception; it is intentionally retained below as the
defect that the follow-up fix targets.

## Historical defect: duplicate webhook race

**Severity: high for payment processing reliability; no double-booking was
observed.**

Two concurrent identical `paid` events can both pass the initial
`PaymentTransition::where('external_event_id')->exists()` check. The first
event commits the transition. The second worker then sees the payment already
paid and attempts to record an audit transition with the same external event
ID. MySQL correctly rejects it with:

```text
Duplicate entry 'paymongo:<event-id>' for key
'payment_transitions.payment_transitions_external_event_id_unique'
```

The unique index protects audit data, but the caller receives an unexpected
database exception instead of the intended `duplicate` outcome. The failing
test is deliberately retained as evidence.

## Fixed implementation and transaction safety

`App\Payments\ApplyVerifiedPaymentEvent` now makes its **second**, in-
transaction external-event lookup a `lockForUpdate()` query. It occurs only
after the existing, stable lock order is acquired:

1. court resource;
2. booking; and
3. payment.

MySQL performs this locking query as a current read. A duplicate delivery that
waited for the first worker's locks therefore sees the committed
`payment_transitions.external_event_id` row and returns `duplicate` before it
can create a second transition. The inexpensive pre-transaction existence check
is retained as a fast path. The unique `external_event_id` index remains in
place as the database guardrail; no broad database-exception handling was
added.

The gate is evaluated before the single-booking and grouped-payment branches,
so the existing resource/booking/payment serialization continues to govern
both flows. Signature verification, provider validation, late-payment review,
pricing, and booking-capacity rules are unchanged.

Only the worker that does not find the event after these locks can call the
single-booking confirmation transition. Consequently, its confirmation,
settlement, analytics, offer-redemption, and notification code execute once for
an identical provider event. Existing safeguards remain effective as defense in
depth: settlement entries use a stable payment source key, analytics lifecycle
records are deduplicated, notification timestamps suppress repeats, and remote
push is registered with `DB::afterCommit()`. Grouped payment confirmation uses
its existing dedicated update path; this fix prevents a duplicate provider
event from entering that path twice.

### Fixed-run regression results

Run on 2026-11-19 using the Docker `test` service and the isolated
`court_marketplace_test` database:

```bash
docker compose run --no-deps \
  -e FINACOURT_CONCURRENCY_METRICS_FILE=/var/www/html/storage/logs/booking-concurrency-metrics.ndjson \
  test php artisan test tests/Feature/BookingConcurrencyTest.php --testdox
```

Result: **14 passed, 91 assertions, 80.99 seconds**. This includes the original
two-delivery regression and the new ten-delivery barrier race. Both produce
exactly one `processed` result, one payment transition for the external event
ID, a confirmed booking/payment, and zero worker errors.

| Webhook race | Attempts | Processed | Duplicate | Worker errors | Avg ms | P95 ms | Max ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Identical `paid` event | 2 | 1 | 1 | 0 | 67.884 | 74.337 | 74.337 |
| Identical `paid` event | 10 | 1 | 9 | 0 | 88.271 | 107.760 | 107.760 |

The focused grouped-payment regression then passed independently: **1 passed,
8 assertions, 73.07 seconds**. It confirms two concurrent identical events
produce exactly one paid grouped transition and confirm both child bookings.

The fresh 2026-11-23 combined run completed successfully with the distinct
event and grouped-event regressions included.

Focused normal payment lifecycle coverage also passed:

```bash
docker compose run --no-deps test php artisan test tests/Feature/PaymentFlowTest.php \
  --filter='test_duplicate_webhook_is_idempotent|test_current_paymongo_v2_webhook_shape_is_verified_and_idempotent|test_paymongo_checkout_return_securely_reconciles_a_paid_session_and_confirms_the_hold' \
  --testdox
```

Result: **3 passed, 33 assertions**. This covers sequential duplicate events,
the checkout-return/webhook overlap with different provider event IDs, and
single delivery confirmation behavior. The full concurrency suite also retains
the late-paid review-only scenario.

## Remaining risks and limits

- This is action-level concurrency against the real MySQL database, not a
  browser-session HTTP stress test. Player and owner HTTP routes delegate to
  these centralized actions; route validation is separately covered by the
  existing feature tests.
- No database-level interval exclusion constraint exists. Any future booking
  writer that skips `CreateBooking` and its resource-row lock could reintroduce
  double booking; new writers must follow that protocol.
- The 100-attempt test is a bounded worker pool, not 100 OS processes at once.
- Test timing can vary materially with Docker/MySQL startup and local CPU
  contention; assertions and outcomes, rather than the historical timings,
  are the regression contract.

## Manual staging checklist

1. Use a disposable staging venue/courts and two test player accounts.
2. Open the same court/time in two separate browsers; submit both and verify
   only one hold/payment appears.
3. Repeat with an owner/staff manual booking competing with player checkout.
4. Create two overlapping multi-court selections from separate player sessions;
   verify one grouped hold, one payment, and no orphan group/child booking.
5. Let a hosted-payment hold expire; verify the slot is selectable, then send a
   sandbox late-payment callback and verify it requires review rather than
   confirming the old hold.
6. Send one sandbox failed payment and verify the held slot returns to the grid.
7. Send the same sandbox provider event twice concurrently; confirm the final
   fix returns a duplicate acknowledgement without replaying confirmation email,
   analytics, settlement, or booking confirmation.
8. Cancel and refund a paid booking, then create a replacement booking in that
   slot; confirm the cancelled booking remains cancelled and the replacement is
   the sole active booking.
