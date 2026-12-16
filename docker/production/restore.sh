#!/bin/sh
# Restores a folder written by backup.sh. The whole backup is checked before
# anything live is replaced: the checksums, every archive, a trial load of the
# database into a scratch database, and its ChurchCRM version against the web
# image, so a restore never upgrades the restored database. A failed check
# leaves the live data untouched.
#
# Then it stops the web service so nothing changes, saves the live data with
# backup.sh, replaces the database and the photos, and adds the backup's
# receipts to the receipt archive. Issued receipts are never deleted or
# overwritten. If the live data cannot be saved, the web service is started
# again and nothing has changed.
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

echo 'Checking the backup. Nothing is changed until every check passes.'
for file in database.sql person-photos.tar.gz family-photos.tar.gz; do
    [ -f "$backup/$file" ] || untouched "$backup/$file is missing."
done
if [ -f "$backup/SHA256SUMS" ]; then
    (cd "$backup" && sha256 -c SHA256SUMS >/dev/null) || untouched 'A file in the backup does not match SHA256SUMS.'
else
    echo 'The backup has no SHA256SUMS; checking each file on its own.'
fi
for file in person-photos.tar.gz family-photos.tar.gz tax-signatures.tar.gz receipts.tar.gz; do
    if [ -f "$backup/$file" ]; then
        tar -tzf "$backup/$file" >/dev/null 2>&1 || untouched "$backup/$file is damaged."
    fi
done
tail -n 1 "$backup/database.sql" | grep -q '^-- Dump completed' \
    || untouched "$backup/database.sql is incomplete: it does not end with mariadb-dump's completion line."
if grep -Eiq '^[[:space:]]*(USE[[:space:]]|(CREATE|DROP)[[:space:]]+(DATABASE|SCHEMA)[[:space:]])' "$backup/database.sql"; then
    untouched "$backup/database.sql names a database of its own. Use a dump of one database, made without --databases."
fi
receipts=0
if [ -f "$backup/receipts.tar.gz" ] && tar -tzf "$backup/receipts.tar.gz" | grep -qv '^\./$'; then
    receipts=1
    in_web sh -c 'grep -q " /var/lib/churchcrm " /proc/self/mountinfo' \
        || untouched 'The receipt archive has no volume. Add the churchcrm-data volume from the current compose.yaml and run docker compose up -d first.'
fi

docker compose up -d --wait db

# The password goes in a file the database container reads, never on a command line.
cnf=$(mktemp)
stage=checking
safety=
web_was_running=0
cleanup() {
    status=$?
    rm -f "$cnf"
    if [ "$stage" = saving ] && [ "$web_was_running" = 1 ]; then
        docker compose start web >/dev/null 2>&1 || true
    fi
    sql -e "DROP DATABASE IF EXISTS \`$scratch\`" >/dev/null 2>&1 || true
    docker compose exec -T -u mysql db rm -f /tmp/churchcrm-restore.cnf >/dev/null 2>&1 || true
    if [ "$stage" = replacing ]; then
        echo "The restore stopped part-way and the web service is stopped." >&2
        echo "The data from before the restore is in $safety: ./restore.sh $safety puts it back." >&2
    fi
    exit "$status"
}
sql() {
    docker compose exec -T db mariadb --defaults-extra-file=/tmp/churchcrm-restore.cnf "$@"
}
trap cleanup EXIT
trap 'exit 1' INT TERM
printf '[client]\nuser=root\npassword=%s\n' "$CHURCHCRM_DB_ROOT_PASSWORD" > "$cnf"
# Written as the mysql user: the db service drops the capabilities root would
# need to chmod or remove a file copied in under another owner.
docker compose exec -T -u mysql db sh -c 'umask 077; cat > /tmp/churchcrm-restore.cnf' < "$cnf"

sql -e "DROP DATABASE IF EXISTS \`$scratch\`; CREATE DATABASE \`$scratch\`"
sql "$scratch" < "$backup/database.sql" || untouched 'The database backup does not load.'
schema=$(sql -N -B -e "SELECT ver_version FROM \`$scratch\`.version_ver ORDER BY ver_ID DESC LIMIT 1" 2>/dev/null) || schema=
[ -n "$schema" ] || untouched 'The database backup has no ChurchCRM version: it is not a ChurchCRM database.'
image=$(in_web php -r '$c = json_decode((string) file_get_contents("/var/www/html/composer.json"), true); echo $c["version"] ?? "";')
if [ "$schema" != "$image" ]; then
    untouched "The backup is ChurchCRM $schema and the web image is ChurchCRM $image. Set the web image in compose.yaml to churchcrm/crm:$schema-php8-apache, run docker compose up -d, and run this again. Upgrade after the restore, from a backup you have tested."
fi

safety=backups/pre-restore-$(date +%Y%m%d-%H%M%S)
stamp=$safety
copy=1
while [ -e "$safety" ]; do
    copy=$((copy + 1))
    safety=$stamp-$copy
done
echo "The backup checks out (ChurchCRM $schema). Stopping the web service so nothing changes, then saving the current data to $safety."
if docker compose ps --status running --services 2>/dev/null | grep -qx web; then
    web_was_running=1
fi
stage=saving
docker compose stop web
sh "$(dirname "$0")/backup.sh" "$safety" || untouched 'The current data could not be saved.'

stage=replacing
sql -e "DROP DATABASE \`$db\`; CREATE DATABASE \`$db\`"
sql "$db" < "$backup/database.sql"
replace='set -e; cd "$1"; find . -mindepth 1 ! -path ./.htaccess -delete; tar xzf - --exclude=./.htaccess'
docker compose run --rm --no-deps -T --entrypoint sh web -c "$replace" replace /var/www/html/Images/Person < "$backup/person-photos.tar.gz"
docker compose run --rm --no-deps -T --entrypoint sh web -c "$replace" replace /var/www/html/Images/Family < "$backup/family-photos.tar.gz"
if [ -f "$backup/tax-signatures.tar.gz" ]; then
    docker compose run --rm --no-deps -T --entrypoint sh web -c "$replace" replace /var/www/html/Images/TaxSignatures < "$backup/tax-signatures.tar.gz"
fi
if [ "$receipts" = 1 ]; then
    docker compose run --rm --no-deps -T --entrypoint sh web -c \
        'set -e; mkdir -p -m 700 /var/lib/churchcrm/receipts; tar xzf - -C /var/lib/churchcrm/receipts --skip-old-files' \
        < "$backup/receipts.tar.gz"
fi
docker compose up -d
for file in church-logo.png church-letterhead.png; do
    if [ -f "$backup/church-images/$file" ]; then
        docker compose exec -T web sh -c 'cat > "/var/www/html/Images/$1"' put "$file" < "$backup/church-images/$file"
    fi
done
stage=done
echo "Restored $backup. The data from before the restore is in $safety."
