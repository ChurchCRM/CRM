#!/bin/sh
# Backs up this stack's database, person and family photos, giving-statement
# signature, church logo and letterhead, and Canadian receipt archive into one folder with a SHA256SUMS file. restore.sh restores it.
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
    docker compose exec -T -u mysql db rm -f /tmp/churchcrm-backup.cnf >/dev/null 2>&1 || true
}
trap cleanup EXIT
trap 'exit 1' INT TERM
printf '[client]\nuser=%s\npassword=%s\n' "$CHURCHCRM_DB_USER" "$CHURCHCRM_DB_PASSWORD" > "$cnf"
# Written as the mysql user: the db service drops the capabilities root would
# need to chmod or remove a file copied in under another owner.
docker compose exec -T -u mysql db sh -c 'umask 077; cat > /tmp/churchcrm-backup.cnf' < "$cnf"

# Report Settings accepts any absolute folder; this backup covers the one the
# stack mounts. A backup that skipped issued receipts must not report success.
receipts_dir=$(docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-backup.cnf -N -B \
    -e "SELECT cfg_value FROM config_cfg WHERE cfg_name = 'sCanadianReceiptArchivePath'" "$CHURCHCRM_DB_NAME" | tr -d '\r')
receipts_dir=${receipts_dir%/}
if [ -n "$receipts_dir" ] && [ "$receipts_dir" != /var/lib/churchcrm/receipts ]; then
    fail "Report Settings sets the receipt archive folder to $receipts_dir, which this backup does not cover. Move the receipts to /var/lib/churchcrm/receipts (the churchcrm-data volume), set that folder in Report Settings, and run the backup again."
fi

docker compose exec -T db \
    mariadb-dump --defaults-extra-file=/tmp/churchcrm-backup.cnf \
    --single-transaction --routines --events --triggers \
    "$CHURCHCRM_DB_NAME" > "$target/database.sql"

archive='if [ -d "$1" ]; then tar czf - -C "$1" .; else tar czf - -T /dev/null; fi'
in_web sh -c "$archive" archive /var/www/html/Images/Person > "$target/person-photos.tar.gz"
in_web sh -c "$archive" archive /var/www/html/Images/Family > "$target/family-photos.tar.gz"
in_web sh -c "$archive" archive /var/www/html/Images/TaxSignatures > "$target/tax-signatures.tar.gz"
in_web sh -c "$archive" archive /var/lib/churchcrm/receipts > "$target/receipts.tar.gz"

# The church logo and letterhead are single files behind a link, so they are
# copied out of the web container itself, running or stopped.
mkdir "$target/church-images"
for file in church-logo.png church-letterhead.png; do
    # Skip only an image the install does not have. A copy that fails for an
    # image that exists must stop the backup: reporting success without it
    # would leave the restore silently missing the logo or letterhead.
    if in_web sh -c 'test -f "$1"' probe "/var/www/html/Images/$file"; then
        docker compose cp -L "web:/var/www/html/Images/$file" "$target/church-images/$file" >/dev/null 2>&1 \
            || fail "The church image $file exists in the web container but could not be copied out, so the backup would be incomplete."
        [ -f "$target/church-images/$file" ] \
            || fail "The church image $file exists in the web container but did not arrive in the backup, so the backup would be incomplete."
    fi
done

if tar -tzf "$target/receipts.tar.gz" | grep -qv '^\./$' \
    && ! in_web sh -c 'grep -q " /var/lib/churchcrm " /proc/self/mountinfo'; then
    echo 'Warning: the receipt archive is not on a volume, so replacing the web container loses it.' >&2
    echo 'Add the churchcrm-data volume from the current compose.yaml, run docker compose up -d,' >&2
    echo "then ./restore.sh $target to put the receipts on it." >&2
fi

files='database.sql person-photos.tar.gz family-photos.tar.gz tax-signatures.tar.gz receipts.tar.gz'
for file in church-logo.png church-letterhead.png; do
    if [ -f "$target/church-images/$file" ]; then
        files="$files church-images/$file"
    fi
done
(cd "$target" && sha256 $files > SHA256SUMS)

echo "Backup written to $target."
echo 'It holds every member'"'"'s personal data: keep it private and copy it off this machine.'
