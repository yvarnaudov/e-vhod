#!/bin/sh
# Every role starts here. The caches are built from the environment the container was given.
php artisan config:cache
php artisan event:cache
php artisan route:cache
php artisan view:cache

exec "$@"
