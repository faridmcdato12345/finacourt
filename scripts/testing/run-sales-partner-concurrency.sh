#!/usr/bin/env bash
set -euo pipefail

# Isolated, disposable MySQL execution for Sales Partner P0 race tests.
database="${SALES_PARTNER_CONCURRENCY_DB:-court_marketplace_sales_partner_concurrency_test}"
if [[ "$database" != "court_marketplace_sales_partner_concurrency_test" ]]; then
  echo "Refusing to use non-disposable database: $database" >&2
  exit 64
fi

metrics="/tmp/finacourt-sales-partner-concurrency-$$.jsonl"
created_database=0
test_pid=""

wait_for_test_process() {
  if [[ -n "$test_pid" ]] && kill -0 "$test_pid" 2>/dev/null; then
    # The forked PHP workers live inside this compose-run process.  Do not
    # remove the disposable schema until Docker has reported that it stopped.
    wait "$test_pid" || true
  fi
}

cleanup() {
  local status=$?
  trap - EXIT INT TERM HUP
  wait_for_test_process

  # Never remove a schema unless this invocation created it. The runner is
  # deliberately restricted to one disposable name, but an interrupted or
  # manually-created schema with that name is still not ours to delete.
  if [[ "$created_database" == "1" ]]; then
    docker compose exec -T db sh -lc "mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" -e 'DROP DATABASE IF EXISTS \`$database\`'" >/dev/null 2>&1 || true
  fi
  rm -f "$metrics"

  exit "$status"
}

interrupted() {
  # Let compose stop its one-shot test container before the EXIT handler drops
  # the dedicated database. This prevents late worker queries from seeing a
  # schema removed by their own interrupted parent process.
  if [[ -n "$test_pid" ]] && kill -0 "$test_pid" 2>/dev/null; then
    kill -TERM "$test_pid" 2>/dev/null || true
  fi

  exit 143
}

trap cleanup EXIT
trap interrupted INT TERM HUP

docker compose up -d db >/dev/null
if docker compose exec -T db sh -lc "mysql -N -B -uroot -p\"\$MYSQL_ROOT_PASSWORD\" -e \"SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '$database'\"" | grep -qx "$database"; then
  echo "Refusing to reuse existing disposable database: $database" >&2
  exit 65
fi
docker compose exec -T db sh -lc "mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" -e \"CREATE DATABASE \\\`$database\\\`; GRANT ALL PRIVILEGES ON \\\`$database\\\`.* TO '\$MYSQL_USER'@'%'; FLUSH PRIVILEGES;\"" >/dev/null
created_database=1

docker compose --profile tools run --rm --no-deps -T \
  -e DB_DATABASE="$database" \
  -e FINACOURT_CONCURRENCY_METRICS_FILE="$metrics" \
  test sh -lc "php artisan migrate:fresh --force && php artisan test tests/Integration/SalesPartnerConcurrencyTest.php tests/Integration/SalesPartnerRecruitmentConcurrencyTest.php && cat '$metrics'" &
test_pid=$!

wait "$test_pid"
test_status=$?
test_pid=""

exit "$test_status"
