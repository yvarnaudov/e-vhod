# Two targets from one build, so they always match:
#   app   one image, three roles (web, queue, scheduler): the command decides. Secrets are NOT baked in; only the public VITE_* values are.
#   nginx the public entry: the same built static files, served directly.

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

FROM nginx:stable-alpine AS nginx
COPY --chmod=644 deploy/nginx/default.conf /etc/nginx/conf.d/default.conf
# Everything in public/ a browser may fetch as it is. Not index.php.
COPY --from=node /app/public/ /srv/public/
RUN rm -rf /srv/public/index.php /srv/public/storage /srv/public/hot && chmod -R a+rX /srv/public

FROM php:8.5-cli-alpine AS app

COPY --from=ghcr.io/mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
# pdo_mysql: MySQL · redis: cache, sessions, queue · pcntl: the queue worker stops cleanly · bcmath: Web Push (VAPID) · gd: PDF pictures
# intl: dates and names. The check fails the build if an extension did not make it in.
RUN install-php-extensions pdo_mysql redis opcache pcntl bcmath intl gd \
    && php -r 'foreach (["pdo_mysql", "redis", "pcntl", "bcmath", "intl", "gd", "mbstring"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing: $e\n"); exit(1); } }'

COPY --chmod=644 deploy/app/php.ini /usr/local/etc/php/conf.d/zz-evhod.ini

COPY --from=composer /app /app
COPY --from=node /app/public/build /app/public/build
WORKDIR /app

# Files can arrive with owner-only permissions (depends on the checkout); the app runs as www-data.
# storage/app is a volume (documents, expense invoices), so it is made here once and the volume starts out owned by www-data.
RUN chmod -R a+rX /app \
    && mkdir -p storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

COPY --chmod=755 deploy/app/entrypoint.sh /entrypoint.sh

USER www-data

ENTRYPOINT ["/entrypoint.sh"]

# --no-reload: without it `artisan serve` ignores PHP_CLI_SERVER_WORKERS and runs ONE worker (it only warns in the log), so the site
# served one request at a time and a request to the app's own address (the ePay connection check) waited for itself.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=80", "--no-reload"]
