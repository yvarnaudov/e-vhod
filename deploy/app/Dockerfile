# One image, three roles (web, queue, scheduler): the command decides. Secrets are NOT baked in; only the public VITE_* values are.
# The web role is FrankenPHP (Caddy + PHP): it serves the built static files and the app on port 8080.

FROM composer:2 AS composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-ansi --no-interaction --no-scripts --no-progress --no-autoloader --ignore-platform-reqs
COPY . /app
RUN composer dump-autoload --no-dev --optimize --no-ansi --no-interaction --ignore-platform-reqs

FROM node:22-alpine AS node
WORKDIR /app
COPY --from=composer /app /app

# Vite reads VITE_* from the environment, and bakes them into the bundle.
ARG VITE_APP_NAME
ENV VITE_APP_NAME=$VITE_APP_NAME
RUN npm ci --no-audit --no-fund
RUN npm run build

FROM dunglas/frankenphp:1-php8.5-alpine AS app

# pdo_mysql: MySQL · redis: cache, sessions, queue · pcntl: the queue worker stops cleanly · bcmath: Web Push (VAPID) · gd: PDF pictures
# intl: dates and names. The check fails the build if an extension did not make it in.
RUN install-php-extensions pdo_mysql redis opcache pcntl bcmath intl gd \
    && php -r 'foreach (["pdo_mysql", "redis", "pcntl", "bcmath", "intl", "gd", "mbstring"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing: $e\n"); exit(1); } }'

COPY --chmod=644 deploy/app/php.ini /usr/local/etc/php/conf.d/zz-evhod.ini
COPY --chmod=644 deploy/app/Caddyfile /etc/caddy/Caddyfile

COPY --from=composer /app /app
COPY --from=node /app/public/build /app/public/build
WORKDIR /app

# Files can arrive with owner-only permissions (depends on the checkout); the app runs as www-data.
# storage/app is a volume (documents, expense invoices), so it is made here once and the volume starts out owned by www-data.
RUN chmod -R a+rX /app \
    && mkdir -p storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy

COPY --chmod=755 deploy/app/entrypoint.sh /entrypoint.sh

# Defaults for the docker-compose.yml stack, where Laravel's own (config/*.php) do not fit. Anything set in .env wins.
# APP_URL and MAIL_FROM_ADDRESS follow from APP_DOMAIN (entrypoint.sh).
ENV APP_NAME=еВход \
    APP_LOCALE=bg \
    APP_FALLBACK_LOCALE=bg \
    APP_FAKER_LOCALE=bg_BG \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=info \
    DB_CONNECTION=mysql \
    DB_HOST=mysql \
    DB_DATABASE=evhod \
    DB_USERNAME=evhod \
    REDIS_HOST=redis \
    SESSION_DRIVER=redis \
    SESSION_SECURE_COOKIE=true \
    CACHE_STORE=redis \
    QUEUE_CONNECTION=redis \
    TRUSTED_PROXIES=* \
    MAIL_LOG_CHANNEL=mail \
    MAIL_PORT=587

USER www-data

ENTRYPOINT ["/entrypoint.sh"]

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--adapter", "caddyfile"]
