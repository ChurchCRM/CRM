#!/bin/sh
# Backs up this stack's database, person and family photos, and Canadian receipt
# archive into one folder with a SHA256SUMS file. restore.sh restores it.
#
# Usage, from the folder that holds compose.yaml and .env:
#   ./backup.sh [FOLDER]        default: backups/<date>-<time>
set -eu
umask 077

fail() {
    echo "$*" >&2
    exit 1
}

if [ ! -f compose.yaml ] || [ ! -f .env ]; then
    fail 'Run this from the folder that holds compose.yaml and .env.'
fi
set -a
. ./.env
set +a

target=${1:-backups/$(date +%Y%m%d-%H%M%S)}
if [ -e "$target" ] && [ -n "$(ls -A "$target")" ]; then
    fail "$target already exists and is not empty."
fi
mkdir -p "$target"

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$@"
    else
        shasum -a 256 "$@"
    fi
}

# A running container also holds files outside its volumes, which a new one would not.
in_web() {
    if docker compose ps --status running --services 2>/dev/null | grep -qx web; then
        docker compose exec -T web "$@"
    else
        command=$1
        shift
        docker compose run --rm --no-deps -T --entrypoint "$command" web "$@"
    fi
}

# The password goes in a file the database container reads, never on a command line.
cnf=$(mktemp)
cleanup() {
    rm -f "$cnf"
    docker compose exec -T db rm -f /tmp/churchcrm-backup.cnf >/dev/null 2>&1 || true
}
trap cleanup EXIT
trap 'exit 1' INT TERM
printf '[client]\nuser=%s\npassword=%s\n' "$CHURCHCRM_DB_USER" "$CHURCHCRM_DB_PASSWORD" > "$cnf"
docker compose cp "$cnf" db:/tmp/churchcrm-backup.cnf
docker compose exec -u root -T db chmod 600 /tmp/churchcrm-backup.cnf
docker compose exec -u root -T db chown mysql:mysql /tmp/churchcrm-backup.cnf

docker compose exec -T db \
    mariadb-dump --defaults-extra-file=/tmp/churchcrm-backup.cnf \
    --single-transaction --routines --events --triggers \
    "$CHURCHCRM_DB_NAME" > "$target/database.sql"

archive='if [ -d "$1" ]; then tar czf - -C "$1" .; else tar czf - -T /dev/null; fi'
in_web sh -c "$archive" archive /var/www/html/Images/Person > "$target/person-photos.tar.gz"
in_web sh -c "$archive" archive /var/www/html/Images/Family > "$target/family-photos.tar.gz"
in_web sh -c "$archive" archive /var/lib/churchcrm/receipts > "$target/receipts.tar.gz"

if tar -tzf "$target/receipts.tar.gz" | grep -qv '^\./$' \
    && ! in_web sh -c 'grep -q " /var/lib/churchcrm " /proc/self/mountinfo'; then
    echo 'Warning: the receipt archive is not on a volume, so replacing the web container loses it.' >&2
    echo 'Add the churchcrm-data volume from the current compose.yaml, run docker compose up -d,' >&2
    echo "then ./restore.sh $target to put the receipts on it." >&2
fi

(cd "$target" && sha256 database.sql person-photos.tar.gz family-photos.tar.gz receipts.tar.gz > SHA256SUMS)

echo "Backup written to $target."
echo 'It holds every member'"'"'s personal data: keep it private and copy it off this machine.'
