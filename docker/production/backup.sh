#!/bin/sh
# Backs up this stack's database, person and family photos, giving-statement
# signature, Canadian receipt archive, custom Member Portal themes, community
# plugins, church logo and letterhead into one folder with a SHA256SUMS file.
# restore.sh restores it.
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
# Removed only once SHA256SUMS is written: restore.sh refuses a folder that still has it.
: > "$target/BACKUP-INCOMPLETE"

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$@"
    else
        shasum -a 256 "$@"
    fi
}

web_running() {
    docker compose ps --status running --services 2>/dev/null | grep -qx web
}

# A running container also holds files outside its volumes, which a new one would not.
in_web() {
    if web_running; then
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
quote_cnf() {
    printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'
}
printf '[client]\nuser="%s"\npassword="%s"\n' "$(quote_cnf "$CHURCHCRM_DB_USER")" "$(quote_cnf "$CHURCHCRM_DB_PASSWORD")" > "$cnf"
# Written as the mysql user: the db service drops the capabilities root would
# need to chmod or remove a file copied in under another owner.
docker compose exec -T -u mysql db sh -c 'umask 077; cat > /tmp/churchcrm-backup.cnf' < "$cnf"

# Prints a folder setting without its trailing slash. A lookup that fails stops
# the backup, so it never reports success without checking what it covers.
folder_setting() {
    value=$(docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-backup.cnf -N -B \
        -e "SELECT cfg_value FROM config_cfg WHERE cfg_name = '$1'" "$CHURCHCRM_DB_NAME") \
        || fail "The $1 setting could not be read from the database, so the backup cannot check the folder it names."
    value=$(printf '%s' "$value" | tr -d '\r')
    printf '%s' "${value%/}"
}

# Report Settings accepts any absolute folder; this backup covers the ones the
# stack mounts. A backup that skipped issued receipts or the signature must not
# report success.
# An in-app restore that stopped part way keeps the previous data under crmrb_
# names until the next page load puts it back. A dump now would save neither copy whole.
unfinished_restore='A restore in ChurchCRM stopped before it finished. Open ChurchCRM in a browser once: that page load puts the data back. Then run the backup again.'
pending=$(docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-backup.cnf -N -B \
    -e "SHOW TABLES LIKE 'crmrb\\_\\_state'" "$CHURCHCRM_DB_NAME") \
    || fail 'The database could not be checked for an unfinished restore, so the backup stopped.'
if [ -n "$(printf '%s' "$pending" | tr -d '\r')" ]; then
    fail "$unfinished_restore"
fi

receipts_dir=$(folder_setting sCanadianReceiptArchivePath) || exit 1
if [ -n "$receipts_dir" ] && [ "$receipts_dir" != /var/lib/churchcrm/receipts ]; then
    fail "Report Settings sets the receipt archive folder to $receipts_dir, which this backup does not cover. Move the receipts to /var/lib/churchcrm/receipts (the churchcrm-data volume), set that folder in Report Settings, and run the backup again."
fi
signature_dir=$(folder_setting sTaxSignatureStoragePath) || exit 1
if [ -n "$signature_dir" ] && [ "$signature_dir" != /var/www/html/Images/TaxSignatures ]; then
    fail "Report Settings sets the signature storage folder to $signature_dir, which this backup does not cover. Clear that setting to use the built-in folder (the tax-signatures volume), upload the signature again, and run the backup again."
fi

docker compose exec -T db \
    mariadb-dump --defaults-extra-file=/tmp/churchcrm-backup.cnf \
    --single-transaction --routines --events --triggers \
    "$CHURCHCRM_DB_NAME" > "$target/database.sql"
# A restore started in ChurchCRM during the dump leaves its record in it.
if grep -q '^CREATE TABLE `crmrb__state`' "$target/database.sql"; then
    fail "$unfinished_restore"
fi

archive='if [ -d "$1" ]; then tar czf - -C "$1" .; else tar czf - -T /dev/null; fi'
archives='person-photos:/var/www/html/Images/Person family-photos:/var/www/html/Images/Family
tax-signatures:/var/www/html/Images/TaxSignatures receipts:/var/lib/churchcrm/receipts
themes:/var/lib/churchcrm/themes community-plugins:/var/www/html/plugins/community'
files=database.sql
for entry in $archives; do
    in_web sh -c "$archive" archive "${entry#*:}" > "$target/${entry%%:*}.tar.gz"
    files="$files ${entry%%:*}.tar.gz"
done

data_mounted=0
if in_web sh -c 'grep -q " /var/lib/churchcrm " /proc/self/mountinfo'; then
    data_mounted=1
fi

# The church logo and letterhead are single files the web container links to
# the data volume. A stopped container is read through that volume.
mkdir "$target/church-images"
if web_running; then
    images=/var/www/html/Images
elif [ "$data_mounted" = 1 ]; then
    images=/var/lib/churchcrm
else
    fail 'The web service is stopped and this stack has no churchcrm-data volume, so the church logo and letterhead cannot be read. Start the web service with docker compose start web, or add the churchcrm-data volume from the current compose.yaml, and run the backup again.'
fi
for file in church-logo.png church-letterhead.png; do
    # Skip only an image the install does not have. A copy that fails for an
    # image that exists must stop the backup: reporting success without it
    # would leave the restore silently missing the logo or letterhead.
    if in_web sh -c 'test -f "$1"' probe "$images/$file"; then
        in_web cat "$images/$file" > "$target/church-images/$file" \
            || fail "The church image $file exists in the web container but could not be copied out, so the backup would be incomplete."
        files="$files church-images/$file"
    fi
done

if [ "$data_mounted" = 0 ] && tar -tzf "$target/receipts.tar.gz" | grep -qv '^\./$'; then
    echo 'Warning: the receipt archive is not on a volume, so replacing the web container loses it.' >&2
    echo 'Add the churchcrm-data volume from the current compose.yaml, run docker compose up -d,' >&2
    echo "then ./restore.sh $target to put the receipts on it." >&2
fi

(cd "$target" && sha256 $files > SHA256SUMS)
rm -f "$target/BACKUP-INCOMPLETE"

echo "Backup written to $target."
echo 'It holds every member'"'"'s personal data: keep it private and copy it off this machine.'
