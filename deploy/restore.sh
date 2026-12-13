#!/bin/sh
# Puts a backup back. It REPLACES the current database and files, so it asks first.
#   sh deploy/restore.sh /var/backups/evhod/db-20261110-030000.sql.gz /var/backups/evhod/files-20261110-030000.tar.gz
# An encrypted backup (names end in .age) needs the private key:
#   BACKUP_AGE_IDENTITY=/safe/place/evhod-backup.key sh deploy/restore.sh db-….sql.gz.age files-….tar.gz.age
set -eu

[ "$#" -eq 2 ] || { echo "usage: sh deploy/restore.sh <db-….sql.gz> <files-….tar.gz>" >&2; exit 2; }
DB_FILE="$1"
FILES="$2"
[ -r "$DB_FILE" ] && [ -r "$FILES" ] || { echo "cannot read the backup files" >&2; exit 2; }

# plain <file>: the readable content of a backup file, decrypted when it is an .age file.
plain() {
    case "$1" in
        *.age) age -d -i "${BACKUP_AGE_IDENTITY:?BACKUP_AGE_IDENTITY (the private key file) is needed for an encrypted backup}" "$1" ;;
        *) cat "$1" ;;
    esac
}

# Before anything is stopped or replaced: an encrypted file must open with this key, all the way to its end (age checks it as it reads).
for f in "$DB_FILE" "$FILES"; do
    plain "$f" > /dev/null || { echo "cannot read $f (wrong key, or a damaged file). Nothing changed." >&2; exit 2; }
done

HERE="$(cd "$(dirname "$0")" && pwd)"
COMPOSE="docker compose -f $HERE/docker-compose.yml"
set -a
. "$HERE/.env"
set +a
DB_DATABASE=${DB_DATABASE:-evhod} DB_USERNAME=${DB_USERNAME:-evhod}

printf 'This replaces the database and the uploaded files on this server. Type "restore" to go on: '
read -r answer
[ "$answer" = "restore" ] || { echo "Nothing changed."; exit 1; }

# Nothing may write while the data is swapped. The database stays up.
$COMPOSE stop app queue scheduler

# The dump drops and recreates every table it holds.
plain "$DB_FILE" | $COMPOSE exec -T -e "MYSQL_PWD=$DB_PASSWORD" mysql sh -c "gunzip | mysql -u '$DB_USERNAME' --default-character-set=utf8mb4 '$DB_DATABASE'"

# A one-off container on the same volume: the app container is stopped.
plain "$FILES" | $COMPOSE run --rm --no-deps -T -u root --entrypoint sh app -c 'find /app/storage/app -mindepth 1 -delete && tar -C /app/storage/app -xzf - && chown -R www-data:www-data /app/storage/app'

$COMPOSE up -d --wait
$COMPOSE exec -T app php artisan migrate --force
echo "Restored. Check the site, then look at the log: docker compose -f $HERE/docker-compose.yml logs --tail=50 app queue"
