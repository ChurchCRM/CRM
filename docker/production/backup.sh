#!/bin/sh
# Backs up this stack's database, person and family photos, giving-statement
# signature, Canadian receipt archive, custom Member Portal themes, community
# plugins, church logo and letterhead into one folder with a SHA256SUMS file.
# restore.sh restores it.
#
# Usage, from the folder that holds compose.yaml and .env:
#   ./backup.sh [FOLDER]                       default: backups/<date>-<time>
#   ./backup.sh --missing-schema [FOLDER]
#
# restore.sh passes --missing-schema when the destination has no config_cfg
# table. That run saves the database if it exists and the stack's volumes, and
# it refuses to run when config_cfg is present. Without the flag, a backup
# stops when the schema cannot be read.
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

lock=.restore.lock
owns_lock=0
restart_web=0
restart_scheduler=0
cnf=
cleanup() {
    status=$?
    if [ -n "$cnf" ]; then
        rm -f "$cnf"
        docker compose exec -T -u mysql db rm -f /tmp/churchcrm-backup.cnf >/dev/null 2>&1 || true
    fi
    if [ "$restart_web" = 1 ]; then
        docker compose start web || {
            echo 'Could not restart the web service. Run docker compose start web.' >&2
            status=1
        }
    fi
    if [ "$restart_scheduler" = 1 ]; then
        docker compose start scheduler || {
            echo 'Could not restart the scheduler service. Run docker compose start scheduler.' >&2
            status=1
        }
    fi
    if [ "$owns_lock" = 1 ]; then
        rmdir "$lock"
    fi
    exit "$status"
}
trap cleanup EXIT
# dash does not run the EXIT trap for an untrapped HUP, so a closed
# terminal would leave web stopped and the lock held.
trap 'exit 1' INT TERM HUP

missing_schema=0
half_restored=0
if [ "${1:-}" = --missing-schema ]; then
    missing_schema=1
    shift
fi

# restore.sh already owns the lock during its safety copy.
if [ "${1:-}" = --pre-restore ]; then
    shift
    [ -d "$lock" ] || fail 'The pre-restore backup requires the restore lock.'
    [ ! -f .restore.unfinished ] || half_restored=1
    if [ "${1:-}" = --missing-schema ]; then
        missing_schema=1
        shift
    fi
else
    mkdir "$lock" 2>/dev/null \
        || fail "A backup or restore is running from this folder. If none is, remove the $lock folder and run this again."
    owns_lock=1
fi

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

running=$(docker compose ps --status running --services) \
    || fail 'Could not check whether the web service is running.'
# The scheduler writes data too, so it stops for the copy as web does.
if printf '%s\n' "$running" | grep -qx scheduler; then
    [ "$owns_lock" = 1 ] || fail 'The scheduler service must be stopped before the pre-restore backup.'
    restart_scheduler=1
    docker compose stop scheduler || fail 'Could not stop the scheduler service.'
fi
if printf '%s\n' "$running" | grep -qx web; then
    [ "$owns_lock" = 1 ] || fail 'The web service must be stopped before the pre-restore backup.'
    restart_web=1
    docker compose stop web || fail 'Could not stop the web service.'
fi

in_web() {
    command=$1
    shift
    docker compose run --rm --no-deps -T --entrypoint "$command" web "$@"
}

# A new container can read only the mounted data, not the stopped container's
# writable layer. Require the current production volume before reading files.
in_web sh -c 'grep -q " /var/lib/churchcrm " /proc/self/mountinfo' \
    || fail 'The stack has no churchcrm-data volume, or it could not be checked. Add the volume from the current compose.yaml before running the backup again.'

# The password goes in a file the database container reads, never on a command line.
cnf=$(mktemp)
quote_cnf() {
    printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'
}
# A destination with no schema is read as root. restore.sh creates the empty
# database as root, and a dropped database can be invisible to the application
# user: saving as that user would record nothing and call it a copy.
if [ "$missing_schema" = 1 ]; then
    printf '[client]\nuser=root\npassword="%s"\n' "$(quote_cnf "$CHURCHCRM_DB_ROOT_PASSWORD")" > "$cnf"
else
    printf '[client]\nuser="%s"\npassword="%s"\n' "$(quote_cnf "$CHURCHCRM_DB_USER")" "$(quote_cnf "$CHURCHCRM_DB_PASSWORD")" > "$cnf"
fi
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
database_present=1
if [ "$missing_schema" = 1 ]; then
    schema_table=$(docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-backup.cnf -N -B \
        -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$CHURCHCRM_DB_NAME' AND table_name = 'config_cfg'") \
        || fail 'The database could not be checked for a ChurchCRM schema, so the backup stopped.'
    schema_table=$(printf '%s' "$schema_table" | tr -d '\r')
    case $schema_table in
        0) ;;
        1) fail 'The database has the config_cfg table, so this is a normal ChurchCRM database. Run ./backup.sh without --missing-schema so the backup checks the folders its settings name.' ;;
        *) fail 'The database could not be checked for a ChurchCRM schema, so the backup stopped.' ;;
    esac
    present=$(docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-backup.cnf -N -B \
        -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$CHURCHCRM_DB_NAME'") \
        || fail 'The database server could not be checked, so the backup stopped.'
    present=$(printf '%s' "$present" | tr -d '\r')
    case $present in
        0) database_present=0 ;;
        1) ;;
        *) fail 'The database server could not be checked, so the backup stopped.' ;;
    esac
fi

if [ "$database_present" = 1 ]; then
pending=$(docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-backup.cnf -N -B \
    -e "SHOW TABLES LIKE 'crmrb\\_\\_state'" "$CHURCHCRM_DB_NAME") \
    || fail 'The database could not be checked for an unfinished restore, so the backup stopped.'
if [ -n "$(printf '%s' "$pending" | tr -d '\r')" ]; then
    fail "$unfinished_restore"
fi

if [ "$missing_schema" = 0 ]; then
receipts_dir=$(folder_setting sCanadianReceiptArchivePath) || exit 1
if [ -n "$receipts_dir" ] && [ "$receipts_dir" != /var/lib/churchcrm/receipts ]; then
    fail "Report Settings sets the receipt archive folder to $receipts_dir, which this backup does not cover. Move the receipts to /var/lib/churchcrm/receipts (the churchcrm-data volume), set that folder in Report Settings, and run the backup again."
fi
signature_dir=$(folder_setting sTaxSignatureStoragePath) || exit 1
if [ -n "$signature_dir" ] && [ "$signature_dir" != /var/www/html/Images/TaxSignatures ]; then
    fail "Report Settings sets the signature storage folder to $signature_dir, which this backup does not cover. Clear that setting to use the built-in folder (the tax-signatures volume), upload the signature again, and run the backup again."
fi
# An interrupted restore can load the database before the theme it selects.
# Refusing that state would block putting the safety copy back.
if [ "$half_restored" = 0 ]; then
theme=$(folder_setting sMemberPortalTheme) || exit 1
case $theme in
    '' | default) ;;
    *[!A-Za-z0-9._-]*) fail "The Member Portal theme setting \"$theme\" is not a folder name this backup can check." ;;
    *)
        in_web test -d "/var/lib/churchcrm/themes/$theme" \
            || fail "The Member Portal theme $theme is not in /var/lib/churchcrm/themes (the churchcrm-data volume), so this backup would lose it. Move the theme folder there, restart the web service, and run the backup again."
        ;;
esac
fi
fi

    docker compose exec -T db \
    mariadb-dump --defaults-extra-file=/tmp/churchcrm-backup.cnf \
    --single-transaction --routines --events --triggers \
    "$CHURCHCRM_DB_NAME" > "$target/database.sql"
# A restore started in ChurchCRM during the dump leaves its record in it.
if grep -q '^CREATE TABLE `crmrb__state`' "$target/database.sql"; then
    fail "$unfinished_restore"
fi
else
    # No completion line: restore.sh then refuses this copy as a truncated dump
    # and leaves a working site alone. The volume archives in the folder remain.
    printf '%s\n' "-- The destination had no database named ${CHURCHCRM_DB_NAME}, so there was nothing to dump." > "$target/database.sql"
fi

# A theme copied into Include/themes is a directory in the web container's
# writable layer, which neither the volume archive nor a fresh container sees.
# docker cp reads that layer, running or stopped.
web_container=$(docker compose ps --all --quiet web) \
    || fail 'The web container could not be found, so the backup cannot check for custom themes outside the data volume.'
if [ -n "$web_container" ]; then
    theme_listing=$(mktemp)
    theme_path=/var/www/html/Include/themes/.
    listing=
    if copy_error=$(docker cp "$web_container:$theme_path" - 2>&1 > "$theme_listing"); then
        listing=$(tar -tvf - < "$theme_listing") \
            || { rm -f "$theme_listing"; fail 'The themes folder in the web container could not be listed, so the backup stopped.'; }
    # Images from before the Member Portal shipped do not have this folder.
    elif [ "$copy_error" != "Error response from daemon: Could not find the file $theme_path in container $web_container" ]; then
        rm -f "$theme_listing"
        printf '%s\n' "$copy_error" >&2
        fail 'The themes folder in the web container could not be read, so the backup stopped.'
    fi
    rm -f "$theme_listing"
    misplaced=$(printf '%s\n' "$listing" | awk '$1 ~ /^d/ && $NF ~ /^\.\/[^\/]+\/?$/ { sub(/^\.\//, "", $NF); sub(/\/$/, "", $NF); if ($NF != "default") print $NF }')
    if [ -n "$misplaced" ]; then
        fail "Custom theme folders in Include/themes are not on the churchcrm-data volume, so this backup would lose them: $(printf '%s' "$misplaced" | tr '\n' ' '). Move each folder to /var/lib/churchcrm/themes/<name>, restart the web service, and run the backup again."
    fi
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

mkdir "$target/church-images"
for file in church-logo.png church-letterhead.png; do
    image=/var/lib/churchcrm/$file
    present=$(in_web sh -c 'if test -f "$1"; then echo present; elif test ! -e "$1"; then echo absent; else exit 1; fi' probe "$image") \
        || fail "The church image $file could not be checked, so the backup would be incomplete."
    case "$present" in
        absent) ;;
        present)
            in_web cat "$image" > "$target/church-images/$file" \
                || fail "The church image $file exists in the web container but could not be copied out, so the backup would be incomplete."
            files="$files church-images/$file"
            ;;
        *) fail "The church image $file could not be checked, so the backup would be incomplete." ;;
    esac
done

if [ "$restart_web" = 1 ]; then
    docker compose start web || fail 'Could not restart the web service.'
    restart_web=0
fi
if [ "$restart_scheduler" = 1 ]; then
    docker compose start scheduler || fail 'Could not restart the scheduler service.'
    restart_scheduler=0
fi

(cd "$target" && sha256 $files > SHA256SUMS)
rm -f "$target/BACKUP-INCOMPLETE"

echo "Backup written to $target."
echo 'It holds every member'"'"'s personal data: keep it private and copy it off this machine.'
if [ "$missing_schema" = 1 ]; then
    echo "The copy in $target is what the destination had. It had no ChurchCRM schema, so do not restore this copy onto a working site."
fi
