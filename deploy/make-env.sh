#!/bin/sh
# Writes deploy/.env, the one file the production stack reads. Secrets come from the environment (the workflow gives
# them from GitHub secrets); nothing here is committed. Run by hand the same way:
#   APP_DOMAIN=example.com sh deploy/make-env.sh
# APP_KEY and DB_PASSWORD, when not given, are kept from the existing deploy/.env, or generated the first time.
set -eu

: "${APP_DOMAIN:?APP_DOMAIN is required (the address the site is served on, without https://)}"

DOMAIN="$APP_DOMAIN"
OUT="$(dirname "$0")/.env"

old() { [ -f "$OUT" ] && sed -n "s/^$1=//p" "$OUT" | head -n 1 || true; }
APP_KEY="${APP_KEY:-$(old APP_KEY)}"
DB_PASSWORD="${DB_PASSWORD:-$(old DB_PASSWORD)}"
VAPID_PUBLIC_KEY="${VAPID_PUBLIC_KEY:-$(old VAPID_PUBLIC_KEY)}"
VAPID_PRIVATE_KEY="${VAPID_PRIVATE_KEY:-$(old VAPID_PRIVATE_KEY)}"
EVHOD_VERSION="${EVHOD_VERSION:-$(old EVHOD_VERSION)}"
[ -n "$APP_KEY" ] || APP_KEY="base64:$(openssl rand -base64 32)"
[ -n "$DB_PASSWORD" ] || DB_PASSWORD="$(openssl rand -hex 16)"

# Values with no quotes: docker compose reads this file as it is.
cat > "$OUT" <<EOT
APP_NAME=еВход
APP_ENV=production
APP_KEY=${APP_KEY}
APP_DEBUG=false
APP_URL=https://${DOMAIN}
# Read by docker compose (extra_hosts of the app), not by Laravel.
APP_DOMAIN=${DOMAIN}
APP_LOCALE=bg
APP_FALLBACK_LOCALE=bg
APP_FAKER_LOCALE=bg_BG
APP_MAINTENANCE_DRIVER=file

LOG_CHANNEL=stderr
LOG_LEVEL=info
BCRYPT_ROUNDS=12

DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=evhod
DB_USERNAME=evhod
DB_PASSWORD=${DB_PASSWORD}

REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PASSWORD=null
REDIS_PORT=6379

SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=true
CACHE_STORE=redis
QUEUE_CONNECTION=redis
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local

# Behind the TLS proxy. Narrow this to their addresses if you know them.
TRUSTED_PROXIES=*

# Global search in the database; Meilisearch is not part of this stack.
SCOUT_DRIVER=database
SCOUT_QUEUE=false

# Mail is only written to the log until a mail provider is set (MAIL_MAILER=smtp and the MAIL_* values).
MAIL_MAILER=${MAIL_MAILER:-log}
MAIL_LOG_CHANNEL=mail
MAIL_SCHEME=null
MAIL_HOST=${MAIL_HOST:-localhost}
MAIL_PORT=${MAIL_PORT:-587}
MAIL_USERNAME=${MAIL_USERNAME:-null}
MAIL_PASSWORD=${MAIL_PASSWORD:-null}
MAIL_FROM_ADDRESS=${MAIL_FROM_ADDRESS:-no-reply@${DOMAIN}}
MAIL_FROM_NAME=еВход

# Web Push (php artisan webpush:vapid). Empty: the app still works, phones are just not notified. Keep the pair: a new one disconnects every device.
VAPID_SUBJECT=mailto:${VAPID_SUBJECT_EMAIL:-admin@${DOMAIN}}
VAPID_PUBLIC_KEY=${VAPID_PUBLIC_KEY:-}
VAPID_PRIVATE_KEY=${VAPID_PRIVATE_KEY:-}

# Read by docker compose, not by the app.
APP_PORT=${APP_PORT:-8087}
# Which published image to run (a version such as 0.1.4, or latest). Ignored when APP_IMAGE is set.
EVHOD_VERSION=${EVHOD_VERSION:-latest}
EOT
chmod 600 "$OUT"
echo "Wrote $OUT (APP_KEY and DB_PASSWORD are in it: back it up, without APP_KEY the encrypted data cannot be read)"
