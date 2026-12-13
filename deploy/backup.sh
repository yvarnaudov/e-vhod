#!/bin/sh
# Backs up the two things that cannot be rebuilt: the database and the uploaded files (documents, expense invoices).
# Run it on the server, from anywhere:  sh deploy/backup.sh   (cron example: docs/OPERATIONS.md)
#   BACKUP_DIR              where the files go (default /var/backups/evhod)
#   KEEP_DAYS               how long to keep them (default 14)
#   BACKUP_AGE_RECIPIENT    an age public key (age1...): the backup is encrypted to it, and only its private key opens it
#   BACKUP_AGE_RECIPIENTS_FILE   the same, as a file with one key per line (a spare key is a good idea)
# Without a recipient the backup is written readable (the files are still only readable by their owner) and the script says so.
set -eu

HERE="$(cd "$(dirname "$0")" && pwd)"
COMPOSE="docker compose -f $HERE/docker-compose.yml"
DIR="${BACKUP_DIR:-/var/backups/evhod}"
KEEP="${KEEP_DAYS:-14}"
STAMP="$(date +%Y%m%d-%H%M%S)"

# The database password comes from the same file the stack uses.
set -a
. "$HERE/.env"
set +a
DB_DATABASE=${DB_DATABASE:-evhod} DB_USERNAME=${DB_USERNAME:-evhod}

umask 077
mkdir -p "$DIR"

# What reads the stream: age when a key is given, else cat. The data is encrypted while it is written, never kept readable on disk.
if [ -n "${BACKUP_AGE_RECIPIENT:-}" ] || [ -n "${BACKUP_AGE_RECIPIENTS_FILE:-}" ]; then
    command -v age >/dev/null 2>&1 || { echo "BACKUP_AGE_RECIPIENT is set but age is not installed (apt install age)" >&2; exit 1; }
    EXT=".age"
    encrypt() {
        if [ -n "${BACKUP_AGE_RECIPIENT:-}" ]; then age -r "$BACKUP_AGE_RECIPIENT"; else age -R "$BACKUP_AGE_RECIPIENTS_FILE"; fi
    }
else
    echo "WARNING: BACKUP_AGE_RECIPIENT is not set, so this backup is NOT encrypted (see docs/OPERATIONS.md)." >&2
    EXT=""
    encrypt() { cat; }
fi

# save <name> <command...>: runs the command, passes what it prints through encrypt() into <name> (written under a temporary
# name and renamed at the end, so a half-written file is never taken for a good one). A failing command fails the backup
# even though it is on the left of a pipe (sh has no pipefail, so its status goes through a file).
save() {
    out="$1"
    shift
    status="$(mktemp)"
    { "$@"; echo $? > "$status"; } | encrypt > "$out.part"
    if [ "$(cat "$status")" != 0 ]; then
        rm -f "$out.part" "$status"
        echo "backup failed: $*" >&2
        exit 1
    fi
    rm -f "$status"
    mv "$out.part" "$out"
}

# The dump is compressed inside the container (gzip is a stage of its own, so the dump's own status is still the one checked).
# The password goes by environment, not by the command line, where `ps` would show it.
save "$DIR/db-$STAMP.sql.gz$EXT" $COMPOSE exec -T -e "MYSQL_PWD=$DB_PASSWORD" mysql sh -c "mysqldump -u '$DB_USERNAME' --single-transaction --no-tablespaces --routines --default-character-set=utf8mb4 '$DB_DATABASE' | gzip"
save "$DIR/files-$STAMP.tar.gz$EXT" $COMPOSE exec -T app tar -C /app/storage/app -czf - .

find "$DIR" -maxdepth 1 -type f \( -name 'db-*.sql.gz' -o -name 'db-*.sql.gz.age' -o -name 'files-*.tar.gz' -o -name 'files-*.tar.gz.age' -o -name '*.part' \) -mtime +"$KEEP" -delete

echo "Backed up to $DIR: db-$STAMP.sql.gz$EXT, files-$STAMP.tar.gz$EXT"
