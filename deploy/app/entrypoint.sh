#!/bin/sh
# Every role starts here. The caches are built from the environment the container was given.
set -e

: "${APP_KEY:?APP_KEY is required in .env (base64:… from: openssl rand -base64 32)}"
: "${DB_PASSWORD:?DB_PASSWORD is required in .env}"
if [ -z "${APP_URL:-}" ]; then
    : "${APP_DOMAIN:?APP_DOMAIN is required in .env (the site address, without https://)}"
    export APP_URL="https://$APP_DOMAIN"
fi
[ -n "${MAIL_FROM_ADDRESS:-}" ] || [ -z "${APP_DOMAIN:-}" ] || export MAIL_FROM_ADDRESS="no-reply@$APP_DOMAIN"

php artisan config:cache
php artisan event:cache
php artisan route:cache
php artisan view:cache

# The web role brings the database up to date before it serves anything, so nobody has to run `migrate` by hand.
# --isolated: a lock in the cache (Redis), so two containers never migrate at once. A failed migration stops the
# container: it never serves on a half-migrated database, and `up --wait` reports it. queue and scheduler start
# only once this role is healthy (docker-compose.yml), so they never see the old schema.
if [ "$1" = "frankenphp" ]; then
    php artisan migrate --force --isolated
fi

exec "$@"
