#!/bin/sh
# Restores a folder written by backup.sh. The whole backup is checked before
# anything live is replaced: the checksums, every archive, a trial load of the
# database into a scratch database, the folders its settings name, and its
# ChurchCRM version against the web image Compose will start, so a restore
# never upgrades the restored database. A failed check leaves the live data
# untouched.
#
# Then it stops the web service so nothing changes, saves the live data with
# backup.sh, and replaces the database, photos, signature, custom themes,
# community plugins, logo and letterhead. A destination with no config_cfg
# table — an empty database, or one that was dropped — is saved with
# backup.sh --missing-schema, which does not read settings, and the restore
# continues. backup.sh on its own still stops when that table cannot be read.
# The backup's receipts are added to the receipt archive: issued receipts are
# never deleted or overwritten. A receipt register must retain every live
# serial and cancellation. An archived PDF missing from the backup's register
# reopens its year until reconciled. The web service starts last and must
# answer with the sign-in page; otherwise it is stopped again. If the live
# data cannot be saved, the web service is started again and nothing has changed.
#
# Usage, from the folder that holds compose.yaml and .env:
#   ./restore.sh FOLDER
set -eu
umask 077

fail() {
    echo "$*" >&2
    exit 1
}
untouched() {
    fail "$* Nothing was changed."
}

if [ ! -f compose.yaml ] || [ ! -f .env ]; then
    fail 'Run this from the folder that holds compose.yaml and .env.'
fi
if [ $# -ne 1 ] || [ ! -d "$1" ]; then
    fail 'Usage: ./restore.sh BACKUP_FOLDER'
fi
backup=$1
set -a
. ./.env
set +a
db=$CHURCHCRM_DB_NAME
scratch=${db}_restore_check

# Two restores would interleave their database and volume writes.
lock=.restore.lock
# Present from the first live change until a restore succeeds. It lets backup.sh
# save a half-restored site, so the safety copy can be put back.
unfinished=.restore.unfinished
mkdir "$lock" 2>/dev/null \
    || fail "A backup or another restore is running from this folder. If none is, remove the $lock folder and run this again."

# The password goes in a file the database container reads, never on a command line.
work=$(mktemp -d)
stage=checking
safety=
web_was_running=0
scheduler_was_running=0
db_ready=0
version_probe=
cleanup() {
    status=$?
    if [ "$stage" = saving ] && [ "$web_was_running" = 1 ]; then
        docker compose start web >/dev/null 2>&1 || true
    fi
    if [ "$stage" = saving ] && [ "$scheduler_was_running" = 1 ]; then
        docker compose start scheduler >/dev/null 2>&1 || true
    fi
    if [ "$stage" = replacing ]; then
        docker compose stop web >/dev/null 2>&1 || true
    fi
    if [ -n "$version_probe" ]; then
        docker rm -f "$version_probe" >/dev/null 2>&1 || true
    fi
    if [ "$db_ready" = 1 ]; then
        drop="DROP DATABASE IF EXISTS \`$scratch\`"
        if ! sql -e "$drop" >/dev/null 2>&1; then
            # A database server that stopped during the trial load comes back with the scratch database in it.
            docker compose up -d --wait db >/dev/null 2>&1 || true
            sql -e "$drop" >/dev/null 2>&1 || true
        fi
        docker compose exec -T -u mysql db rm -f /tmp/churchcrm-restore.cnf >/dev/null 2>&1 || true
    fi
    rm -rf "$work" "$lock"
    if [ "$stage" = replacing ]; then
        echo "The restore stopped part-way and the web service is stopped." >&2
        echo "The data from before the restore is in $safety: ./restore.sh $safety puts it back." >&2
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$@"
    else
        shasum -a 256 "$@"
    fi
}

in_web() {
    if docker compose ps --status running --services 2>/dev/null | grep -qx web; then
        docker compose exec -T web "$@"
    else
        command=$1
        shift
        docker compose run --rm --no-deps -T --entrypoint "$command" web "$@"
    fi
}

# Runs in a new container from the image Compose starts, with the stack's volumes.
in_image() {
    command=$1
    shift
    docker compose run --rm --no-deps -T --entrypoint "$command" web "$@"
}

sql() {
    docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-restore.cnf --skip-print-query-on-error "$@"
}

db_uptime() {
    sql -N -B -e "SHOW GLOBAL STATUS LIKE 'Uptime'" 2>/dev/null | awk '{ print $2 }' | tr -d '\r'
}

# The mariadb client's error text can quote members' records, so only the error
# code, the line number and a disk-full marker ever reach a file or the terminal.
safe_errors() {
    awk '
        !seen && match($0, /^ERROR [0-9]+( \([0-9A-Z]+\))?( at line [0-9]+)?/) { print substr($0, RSTART, RLENGTH); seen = 1 }
        /No space left/ { full = 1 }
        END { if (full) print "No space left" }'
}

# Loads the dump into database $1. The pipeline reports the filter's status, so
# the client's own status goes through a file.
load_database() {
    rm -f "$work/load.status" || return 1
    {
        rc=0
        sql "$1" < "$backup/database.sql" 2>&1 >/dev/null || rc=$?
        # A successful client writes a single byte, so a partial write cannot record success.
        printf '%s' "$rc" > "$work/load.status"
    } | safe_errors > "$work/load.err" || return 1
    load_status=$(cat "$work/load.status") || return 1
    [ "$load_status" = 0 ]
}

# The first error's code and line, with fixed guidance for that code.
load_reason() {
    reason=$(grep -m1 '^ERROR' "$work/load.err") || return 0
    code=$(printf '%s\n' "$reason" | awk '{ print $2 }')
    case $code in
        1062) hint='A record has a duplicate unique key.' ;;
        1064) hint='The dump may be damaged or edited.' ;;
        1292 | 1366 | 1406) hint='A value does not fit its column.' ;;
        1452) hint='A record refers to a missing record.' ;;
        1115 | 1273) hint="The database server does not support the dump's character set or collation." ;;
        1153) hint='Increase max_allowed_packet on the database server.' ;;
        *) hint='Make a new backup, or look up the error code.' ;;
    esac
    printf '%s' "$reason. $hint"
}

trial_load_failed() {
    before=$1
    after=$(db_uptime) || after=
    if [ -z "$after" ] || { [ -n "$before" ] && [ "$after" -lt "$before" ]; }; then
        untouched 'The database server stopped during the trial load, so the backup may be fine. This is often a memory limit: see docker compose logs db and the host kernel log, give the server more memory, and run this again.'
    fi
    if grep -Eq '^ERROR (1114|1021|3)( |$)|No space left' "$work/load.err"; then
        untouched 'The database disk ran out of space during the trial load, so the backup may be fine. A restore needs room for a second copy of the database: free disk space and run this again.'
    fi
    reason=$(load_reason)
    untouched "The database backup does not load.${reason:+ $reason}"
}

before_790() {
    printf '%s\n' "$1" | awk -F. '{ exit !($1 < 7 || ($1 == 7 && $2 < 9)) }'
}

archives='person-photos family-photos tax-signatures receipts themes community-plugins'

echo 'Checking the backup. Nothing is changed until every check passes.'
[ ! -e "$backup/BACKUP-INCOMPLETE" ] || untouched "$backup is from a backup that did not finish."
for file in database.sql person-photos.tar.gz family-photos.tar.gz; do
    [ -f "$backup/$file" ] || untouched "$backup/$file is missing."
done
if [ -f "$backup/SHA256SUMS" ]; then
    (cd "$backup" && sha256 -c SHA256SUMS >/dev/null) || untouched 'A file in the backup does not match SHA256SUMS.'
    # Every file the restore uses must be one the checksums cover.
    for file in database.sql church-images/church-logo.png church-images/church-letterhead.png $(printf '%s.tar.gz ' $archives); do
        if [ -f "$backup/$file" ] && ! awk -v f="$file" '{ n = $2; sub(/^\*/, "", n); if (n == f) found = 1 } END { exit !found }' "$backup/SHA256SUMS"; then
            untouched "$backup/$file is not in SHA256SUMS."
        fi
    done
else
    # backup.sh writes SHA256SUMS last, so a folder of its own without one did not finish.
    [ ! -d "$backup/church-images" ] || untouched "$backup has church images but no SHA256SUMS: it is from a backup that did not finish."
    echo 'The backup has no SHA256SUMS; checking each file on its own.'
fi
for name in $archives; do
    if [ -f "$backup/$name.tar.gz" ]; then
        tar -tzf "$backup/$name.tar.gz" >/dev/null 2>&1 || untouched "$backup/$name.tar.gz is damaged."
    fi
done
tail -n 1 "$backup/database.sql" | grep -q '^-- Dump completed' \
    || untouched "$backup/database.sql is incomplete: it does not end with mariadb-dump's completion line."
if grep -Eiq '^[[:space:]]*(USE[[:space:]]|(CREATE|DROP)[[:space:]]+(DATABASE|SCHEMA)[[:space:]])' "$backup/database.sql"; then
    untouched "$backup/database.sql names a database of its own. Use a dump of one database, made without --databases."
fi
if grep -q '^CREATE TABLE `crmrb__state`' "$backup/database.sql"; then
    untouched "$backup/database.sql was made while a restore in ChurchCRM was unfinished, so its tables are not one consistent copy. Use another backup."
fi
receipts=0
if [ -f "$backup/receipts.tar.gz" ] && tar -tzf "$backup/receipts.tar.gz" | grep -qv '^\./$'; then
    receipts=1
fi
in_web sh -c 'grep -q " /var/lib/churchcrm " /proc/self/mountinfo' \
    || untouched 'This stack has no churchcrm-data volume, which holds the receipt archive, custom themes, logo and letterhead. Add it from the current compose.yaml and run docker compose up -d first.'

docker compose up -d --wait db

quote_cnf() {
    printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'
}
printf '[client]\nuser=root\npassword="%s"\n' "$(quote_cnf "$CHURCHCRM_DB_ROOT_PASSWORD")" > "$work/cnf"
# Written as the mysql user: the db service drops the capabilities root would
# need to chmod or remove a file copied in under another owner.
docker compose exec -T -u mysql db sh -c 'umask 077; cat > /tmp/churchcrm-restore.cnf' < "$work/cnf"
db_ready=1

sql -e "DROP DATABASE IF EXISTS \`$scratch\`; CREATE DATABASE \`$scratch\`"
uptime_before=$(db_uptime) || uptime_before=
load_database "$scratch" || trial_load_failed "$uptime_before"
schema=$(sql -N -B -e "SELECT ver_version FROM \`$scratch\`.version_ver ORDER BY ver_ID DESC LIMIT 1" 2>/dev/null) || schema=
[ -n "$schema" ] || untouched 'The database backup has no ChurchCRM version: it is not a ChurchCRM database.'

# The probe's image ID survives a pull that moves the configured tag.
version_probe=churchcrm-restore-${work##*/}
image=$(docker compose run --name "$version_probe" --no-deps -T --entrypoint php web -r '$c = json_decode((string) file_get_contents("/var/www/html/composer.json"), true); echo $c["version"] ?? "";') || image=
if [ "$schema" != "$image" ]; then
    config=
    if before_790 "$schema"; then
        config=" Images before 7.9.0 do not write Include/Config.php from .env, so first mount the Config.php from the installation the backup came from at /var/www/html/Include/Config.php in the web service's volumes; without it that image opens the setup wizard."
    fi
    untouched "The backup is ChurchCRM $schema and the web image is ChurchCRM $image.$config Set the web image in compose.yaml to churchcrm/crm:$schema-php8-apache, run docker compose up -d, and run this again. Upgrade after the restore, from a backup you have tested."
fi
checked_image_id=$(docker inspect --type container --format '{{.Image}}' "$version_probe") \
    && [ -n "$checked_image_id" ] || untouched 'The image ID of the version check could not be read.'
docker rm "$version_probe" >/dev/null || untouched 'The version check container could not be removed.'
version_probe=
if before_790 "$image"; then
    in_image sh -c 'test -s /var/www/html/Include/Config.php' \
        || untouched "ChurchCRM $image does not write Include/Config.php from .env and none is mounted, so it would open the setup wizard. Mount the Config.php from the installation the backup came from at /var/www/html/Include/Config.php in the web service's volumes, run docker compose up -d, and run this again."
fi

# This stack backs up and restores only the folders its volumes hold.
backup_folder_setting() {
    value=$(sql -N -B -e "SELECT cfg_value FROM \`$scratch\`.config_cfg WHERE cfg_name = '$1'") \
        || untouched "The $1 setting could not be read from the backup's database."
    value=$(printf '%s' "$value" | tr -d '\r')
    printf '%s' "${value%/}"
}
value=$(backup_folder_setting sCanadianReceiptArchivePath) || exit 1
if [ -n "$value" ] && [ "$value" != /var/lib/churchcrm/receipts ]; then
    untouched "The backup's Report Settings set the receipt archive folder to $value, and this stack restores receipts only to /var/lib/churchcrm/receipts. On the installation the backup came from, move the receipts there, set that folder in Report Settings, and make a new backup with backup.sh."
fi
value=$(backup_folder_setting sTaxSignatureStoragePath) || exit 1
if [ -n "$value" ] && [ "$value" != /var/www/html/Images/TaxSignatures ]; then
    untouched "The backup's Report Settings set the signature storage folder to $value, and this stack restores the signature only to the built-in folder. On the installation the backup came from, clear that setting, upload the signature again, and make a new backup with backup.sh."
fi

live_schema=$(sql -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db' AND table_name = 'config_cfg'") \
    || untouched 'The live database could not be checked, so nothing was changed.'
live_schema=$(printf '%s' "$live_schema" | tr -d '\r')
case $live_schema in
    0|1) ;;
    *) untouched 'The live database could not be checked, so nothing was changed.' ;;
esac

safety=backups/pre-restore-$(date +%Y%m%d-%H%M%S)
stamp=$safety
copy=1
while [ -e "$safety" ]; do
    copy=$((copy + 1))
    safety=$stamp-$copy
done
if [ "$live_schema" = 1 ]; then
    echo "The backup checks out (ChurchCRM $schema). Stopping the web service so nothing changes, then saving the current data to $safety."
else
    echo "The backup checks out (ChurchCRM $schema). The destination database has no ChurchCRM schema, so its settings cannot be read. Stopping the web service, saving whatever is there to $safety, then continuing."
fi
if docker compose ps --status running --services 2>/dev/null | grep -qx web; then
    web_was_running=1
fi
# The scheduler also writes data and sends mail. A stack copied from an older compose.yaml has none.
has_scheduler=0
if docker compose config --services 2>/dev/null | grep -qx scheduler; then
    has_scheduler=1
fi
if docker compose ps --status running --services 2>/dev/null | grep -qx scheduler; then
    scheduler_was_running=1
fi
stage=saving
if [ "$has_scheduler" = 1 ]; then
    docker compose stop scheduler
fi
docker compose stop web
if [ "$live_schema" = 1 ]; then
    sh "$(dirname "$0")/backup.sh" --pre-restore "$safety" || untouched 'The current data could not be saved.'
else
    sh "$(dirname "$0")/backup.sh" --pre-restore --missing-schema "$safety" || untouched 'The current data could not be saved.'
fi

registered=$(sql -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratch' AND table_name = 'canadian_receipt_cdr'") \
    || untouched "The backup's receipt register could not be read."
registered=$(printf '%s' "$registered" | tr -d '\r')
live_registered=$(sql -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db' AND table_name = 'canadian_receipt_cdr'") \
    || untouched 'The live receipt register could not be read.'
if [ "$(printf '%s' "$live_registered" | tr -d '\r')" = 1 ]; then
    # A closed issuing year alone cannot prevent delivery of a cancelled receipt.
    conflict_query="SELECT live.cdr_Year, live.cdr_Serial, live.cdr_State FROM \`$db\`.canadian_receipt_cdr live"
    if [ "$registered" = 1 ]; then
        conflict_query="$conflict_query WHERE NOT EXISTS (
            SELECT 1 FROM \`$scratch\`.canadian_receipt_cdr saved
            WHERE saved.cdr_Serial = live.cdr_Serial AND saved.cdr_Year = live.cdr_Year
            AND (live.cdr_State <> 'cancelled' OR saved.cdr_State = 'cancelled'))"
    fi
    sql -N -B -e "$conflict_query" > "$work/register-conflicts" \
        || untouched 'The live and backup receipt registers could not be compared.'
    if [ -s "$work/register-conflicts" ]; then
        cp "$work/register-conflicts" "$safety/receipt-register-conflicts.txt"
        untouched "The backup would lose live receipt serials or cancellations. See $safety/receipt-register-conflicts.txt (year, serial, live state). Restore a backup that includes those register entries and cancellations. The current data is saved in $safety."
    fi
fi

# Originals without register entries still require reconciliation before issuing.
years=
if [ "$registered" = 1 ]; then
    sql -N -B -e "SELECT cdr_PdfRef FROM \`$scratch\`.canadian_receipt_cdr WHERE cdr_PdfRef IS NOT NULL" > "$work/registered.raw" \
        || untouched "The backup's receipt register could not be read."
    in_image sh -c 'cd /var/lib/churchcrm/receipts 2>/dev/null || exit 0; find . -type f -name "*.pdf"' > "$work/archived.raw" \
        || untouched 'The receipt archive could not be listed.'
    tr -d '\r' < "$work/registered.raw" | LC_ALL=C sort -u > "$work/registered"
    tr -d '\r' < "$work/archived.raw" | sed 's#^\./##' | LC_ALL=C sort -u > "$work/archived"
    LC_ALL=C comm -23 "$work/archived" "$work/registered" > "$work/later"
    years=$(cut -c1-4 "$work/later" | grep -E '^[0-9]{4}$' | sort -u | tr '\n' ',' | sed 's/,$//') || years=
fi

printf '%s\n' "$safety" > "$unfinished"
stage=replacing
# IF EXISTS: a database someone already dropped is recreated and loaded.
sql -e "DROP DATABASE IF EXISTS \`$db\`; CREATE DATABASE \`$db\`"
load_database "$db" || fail "The database did not load. $(load_reason)"
replace='set -e; mkdir -p "$1"; cd "$1"; find . -mindepth 1 ! -path ./.htaccess -delete; tar xzf - --exclude=./.htaccess'
for entry in person-photos:/var/www/html/Images/Person family-photos:/var/www/html/Images/Family \
    tax-signatures:/var/www/html/Images/TaxSignatures themes:/var/lib/churchcrm/themes \
    community-plugins:/var/www/html/plugins/community; do
    if [ -f "$backup/${entry%%:*}.tar.gz" ]; then
        in_image sh -c "$replace" replace "${entry#*:}" < "$backup/${entry%%:*}.tar.gz"
    fi
done
if [ "$receipts" = 1 ]; then
    in_image sh -c 'set -e; mkdir -p -m 700 /var/lib/churchcrm/receipts; tar xzf - -C /var/lib/churchcrm/receipts --skip-old-files' \
        < "$backup/receipts.tar.gz"
fi
# The web container links the logo and letterhead to these files on the data volume.
for file in church-logo.png church-letterhead.png; do
    if [ -f "$backup/church-images/$file" ]; then
        in_image sh -c 'cat > "/var/lib/churchcrm/$1"' put "$file" < "$backup/church-images/$file"
    fi
done
if [ -n "$years" ]; then
    sql "$db" -e "DELETE FROM canadian_receipt_year_cdry WHERE cdry_Year IN ($years)"
    cp "$work/later" "$safety/receipts-after-backup.txt"
fi

# Health checks can trigger migrations as soon as the container starts.
docker compose up --no-start --no-deps web
web_container=$(docker compose ps --all --quiet web)
web_image_id=$(docker inspect --type container --format '{{.Image}}' "$web_container") \
    || fail 'The image ID of the stopped web container could not be read.'
[ "$web_image_id" = "$checked_image_id" ] \
    || fail "The web image changed during the restore. Set the web image in compose.yaml to churchcrm/crm:$schema-php8-apache and run the restore again before starting web."
docker compose start --wait web
root=$(docker compose exec -T web curl -s -o /dev/null -w '%{http_code} %{redirect_url}' http://127.0.0.1:8080/) || root=
sign_in=$(docker compose exec -T web curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/session/begin) || sign_in=
case $root in
    '' | 5* | */setup*) fail "ChurchCRM did not answer with its sign-in page after the restore (GET / answered '$root'), so the web service was stopped." ;;
esac
[ "$sign_in" = 200 ] || fail "The sign-in page answered '$sign_in' after the restore, so the web service was stopped."
stage=done
rm -f "$unfinished"
echo "Restored $backup. The data from before the restore is in $safety."
if [ "$has_scheduler" = 1 ]; then
    # Its bootstrap can migrate the database too, so it needs the checked image.
    scheduler_image_id=
    if docker compose up --no-start --no-deps scheduler; then
        scheduler_image_id=$(docker inspect --type container --format '{{.Image}}' "$(docker compose ps --all --quiet scheduler)") || scheduler_image_id=
    fi
    if [ "$scheduler_image_id" != "$checked_image_id" ]; then
        echo "The scheduler service was left stopped: its image is not the web image this restore checked. Set both to churchcrm/crm:$schema-php8-apache in compose.yaml, then run docker compose up -d." >&2
    elif ! docker compose start scheduler; then
        echo 'The scheduler service did not start. Run docker compose up -d.' >&2
    fi
fi
if [ -n "$years" ]; then
    echo "$(wc -l < "$work/later" | tr -d ' ') receipt(s) were issued after this backup. Their originals stay in the receipt archive, listed in $safety/receipts-after-backup.txt, and the restored register does not record them." >&2
    echo "Receipt issuing for $years is closed until you reconcile it: in the receipt register, import each of those receipts (the register in $safety has their details), then reconcile the year." >&2
fi
