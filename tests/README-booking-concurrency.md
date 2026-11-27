# Booking concurrency tests

This suite checks FinACourt's real MySQL booking contention behavior. It is
not a browser load test and it never contacts a payment provider or mail
service.

## Safety

Run it only through the Docker `test` service. `tests/TestCase.php` refuses to
boot unless `APP_ENV=testing` and the database is exactly
`court_marketplace_test`.

The tests use Laravel's `DatabaseTruncation` trait: the disposable schema is
migrated once, then truncated between tests. Do not run two test containers at
the same time because both would mutate that same disposable schema.

## Run

```bash
docker compose run --rm --no-deps test \
  php artisan test tests/Feature/BookingConcurrencyTest.php --testdox
```

To retain per-race timing measurements in a local ignored log while the suite
runs:

```bash
docker compose run --rm --no-deps \
  -e FINACOURT_CONCURRENCY_METRICS_FILE=/var/www/html/storage/logs/booking-concurrency.ndjson \
  test php artisan test tests/Feature/BookingConcurrencyTest.php --testdox
```

The one-hundred-attempt scenario uses a bounded pool of 20 simultaneous workers
by default. Override it for a smaller local machine only:

```bash
docker compose run --rm --no-deps \
  -e FINACOURT_CONCURRENCY_WORKERS=10 \
  test php artisan test tests/Feature/BookingConcurrencyTest.php
```

## How it proves real contention

`ConcurrentDatabaseHarness` forks independent PHP workers. Each worker purges
the inherited PDO connection, opens its own MySQL connection, records its
`CONNECTION_ID()`, and waits at a filesystem barrier. The parent releases all
ready workers at once. Database assertions after every race, not response text,
determine whether capacity stayed correct.

Forked workers are force-terminated only after they synchronously write their
result. This avoids inherited PHPUnit database-migration teardown callbacks
from rolling back the shared test schema.

## Scope

The suite covers same-slot races, 10 and 100 attempts, independent courts,
overlapping and adjacent windows, public-vs-staff booking, grouped reservations,
payment holds and expiration, failed payments, cancellation/refund lifecycle,
forced transaction rollback, duplicate clicks, and duplicate webhook delivery.

The duplicate-webhook case is intentionally a regression test. If it fails,
leave it failing until the production payment path is fixed; do not weaken it.
