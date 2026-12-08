#!/bin/sh
# Starts the app for the E2E tests without PHP on the host (Composer image, SQLite). Then:
#   E2E_BASE_URL=http://127.0.0.1:8099 npx playwright test
# Stop it with: docker rm -f condo-e2e
set -e
cd "$(dirname "$0")/.."
PORT=${E2E_PORT:-8099}
DB="$(mktemp -d)"
touch "$DB/e2e.sqlite"
ENV="-e DB_CONNECTION=sqlite -e DB_DATABASE=/scratch/e2e.sqlite -e DB_URL= -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=sync -e MAIL_MAILER=log -e SCOUT_DRIVER=database -e APP_ENV=local -e APP_DEBUG=true"
docker rm -f condo-e2e >/dev/null 2>&1 || true
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -v "$DB":/scratch -w /app $ENV composer:latest php artisan migrate:fresh --seed --force >/dev/null
docker run -d --name condo-e2e -p "$PORT:$PORT" -u "$(id -u):$(id -g)" -v "$PWD":/app -v "$DB":/scratch -w /app/public $ENV -e PHP_CLI_SERVER_WORKERS=4 \
  composer:latest php -S "0.0.0.0:$PORT" /app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/dev/null
# `docker run -d` returns before PHP listens: wait until the app answers, or the first test meets "connection refused".
i=0
until curl -fsS -o /dev/null "http://127.0.0.1:$PORT/app/login" 2>/dev/null; do
  i=$((i + 1))
  [ "$i" -gt 60 ] && { echo "E2E server did not start" >&2; docker logs condo-e2e >&2; exit 1; }
  sleep 1
done
echo "E2E server on http://127.0.0.1:$PORT (database in $DB)"
