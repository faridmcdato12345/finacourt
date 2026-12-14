#!/usr/bin/env bash

# Runs browser UX checks against the disposable Laravel testing database only.
set -euo pipefail

e2e_port="${E2E_PORT:-8010}"
# A caller can override the name when an isolated worktree is tested beside a
# developer environment. The default remains stable for existing local/CI use.
e2e_container="${E2E_CONTAINER:-finacourt-booking-concurrency-e2e}"
e2e_database="court_marketplace_test"
# This is an intentionally non-production key that keeps the browser server
# and the disposable Artisan containers able to read the same encrypted test
# fixtures. It must never be used outside this local E2E harness.
e2e_app_key="${E2E_APP_KEY:-base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=}"
hot_file="public/hot"
hot_backup=""

if ! command -v docker >/dev/null 2>&1; then
    echo "Docker is required for the isolated E2E test environment." >&2
    exit 1
fi

if docker ps --format '{{.Names}}' | grep -Fxq "$e2e_container"; then
    echo "Refusing to reuse an existing E2E server container: $e2e_container" >&2
    exit 1
fi

cleanup() {
    docker rm -f "$e2e_container" >/dev/null 2>&1 || true

    if [ -n "$hot_backup" ] && [ -f "$hot_backup" ]; then
        # A local Vite server can have created public/hot as root through a
        # Docker container. Moving that root-owned backup out of /tmp fails
        # under the sticky-bit rules, which used to turn an otherwise passing
        # browser suite into a failed CI command. Copying restores the file
        # without requiring ownership of the temporary source; failure here
        # must never hide the test result.
        if ! cp "$hot_backup" "$hot_file"; then
            echo "Warning: could not restore $hot_file from $hot_backup." >&2
        fi

        rm -f "$hot_backup" >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT INT TERM

APP_KEY="$e2e_app_key" docker compose up -d db

# TestCase also validates this at application boot. Keep this explicit so the
# destructive reset is obvious in shell history and review.
APP_KEY="$e2e_app_key" docker compose --profile tools run --rm -T \
    -e APP_ENV=testing \
    -e DB_DATABASE="$e2e_database" \
    -e PLATFORM_ADMIN_NAME='E2E Platform Admin' \
    -e PLATFORM_ADMIN_EMAIL='e2e.platform.admin@finacourt.test' \
    -e PLATFORM_ADMIN_PASSWORD='finacourt-e2e-platform-only' \
    test php artisan migrate:fresh --seed --force
APP_KEY="$e2e_app_key" docker compose --profile tools run --rm -T \
    -e APP_ENV=testing \
    -e APP_KEY="$e2e_app_key" \
    -e DB_DATABASE="$e2e_database" \
    test php artisan db:seed --class=Database\\Seeders\\DemoVideoSeeder --force

# Browser assertions must use the compiled application assets, not a stale
# local Vite hot-file that points at a development server which is not part of
# this isolated runner. Restore the developer's hot file during cleanup.
if [ "${E2E_SKIP_ASSET_BUILD:-0}" != "1" ]; then
    npm run build
fi
if [ -f "$hot_file" ]; then
    hot_backup="$(mktemp -t finacourt-e2e-hot.XXXXXX)"
    mv "$hot_file" "$hot_backup"
fi

# The dummy values only make the online option visible. The suite never posts
# to checkout; no request can reach PayMongo from this runner.
# `artisan serve` spawns a child process and may lose Docker's testing
# overrides. Run PHP's server directly so each request inherits them.
docker compose --profile tools run -d --rm --name "$e2e_container" \
    -p "127.0.0.1:${e2e_port}:8000" \
    -e APP_ENV=testing \
    -e APP_URL="http://127.0.0.1:${e2e_port}" \
    -e DB_DATABASE="$e2e_database" \
    -e SESSION_DRIVER=file \
    -e CACHE_STORE=array \
    -e QUEUE_CONNECTION=sync \
    -e MAIL_MAILER=array \
    -e PAYMONGO_ENABLED=true \
    -e PAYMONGO_MODE=test \
    -e PAYMONGO_SECRET_KEY=sk_test_e2e_not_a_real_key \
    -e PAYMONGO_WEBHOOK_SECRET=whsec_e2e_not_a_real_secret \
    -e PAYMONGO_SEND_EMAIL_RECEIPT=false \
    test php -S 0.0.0.0:8000 -t public scripts/e2e/laravel-router.php >/dev/null

for attempt in $(seq 1 30); do
    if curl --silent --fail "http://127.0.0.1:${e2e_port}/" >/dev/null; then
        break
    fi

    if [ "$attempt" = 30 ]; then
        docker logs "$e2e_container" >&2 || true
        echo "Timed out waiting for the isolated E2E server." >&2
        exit 1
    fi

    sleep 1
done

e2e_test_files="${E2E_TEST_FILES:-tests/E2E/booking-concurrency.spec.js tests/E2E/sales-partner-p0.spec.js tests/E2E/sales-partner-p1a.spec.js tests/E2E/sales-partner-p1b-p1c.spec.js tests/E2E/sales-partner-p1d.spec.js}"

# The default executes the booking and Sales Partner browser regressions. A
# specific disposable-suite file may be supplied for focused local debugging.
# These paths are repository-controlled, not user input in the application.
# shellcheck disable=SC2086
E2E_BASE_URL="http://127.0.0.1:${e2e_port}" \
E2E_DB_CHECK=1 \
E2E_DB_DATABASE="$e2e_database" \
E2E_APP_KEY="$e2e_app_key" \
E2E_DB_COMPOSE_COMMAND='docker compose --profile tools' \
npx playwright test $e2e_test_files "$@"
