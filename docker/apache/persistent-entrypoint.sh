#!/bin/sh
set -eu

app=/var/www/html
data=/var/lib/churchcrm

# Import a record left by an older image when the persistent copy is absent.
milestones="$app/Include/TelemetryMilestones.php"
state=${CHURCHCRM_TELEMETRY_STATE_DIR:-}
if [ -n "$state" ] && [ ! -w "$state" ]; then
    echo "ChurchCRM: $state is not writable, so first-run telemetry milestones are not recorded." >&2
fi
if [ -n "$state" ] && [ -w "$state" ] && [ -f "$milestones" ] && [ ! -e "$state/TelemetryMilestones.php" ]; then
    # Copy, then rename: an interrupted start must not leave a partial record that blocks the next import.
    if ! { cp -p "$milestones" "$state/.TelemetryMilestones.import" && mv -f "$state/.TelemetryMilestones.import" "$state/TelemetryMilestones.php"; }; then
        rm -f "$state/.TelemetryMilestones.import"
        echo 'ChurchCRM: could not copy the existing telemetry milestone record.' >&2
    fi
fi

# The church logo and letterhead are single files, so a volume cannot hold
# them in place: they live on the data disk behind a link.
link_church_file() {
    live="$app/Images/$1"
    if [ ! -L "$live" ]; then
        # A regular file here is newer than the copy on the disk.
        if [ -e "$live" ]; then
            mv -f "$live" "$data/$1"
        fi
        ln -s "$data/$1" "$live"
    fi
}

if [ "${CHURCHCRM_PERSISTENT_DATA:-0}" = 1 ]; then
    umask 077
    if [ ! -d "$data" ] || [ ! -w "$data" ]; then
        echo 'ChurchCRM: /var/lib/churchcrm must be writable by UID 33.' >&2
        exit 1
    fi
    mkdir -p "$data/Person" "$data/Family" "$data/TaxSignatures" "$data/plugins" "$data/themes"
    # Railway mounts volumes as root and supports a root bootstrap via RUN_UID.
    if [ "$(id -u)" = 0 ]; then
        chown 33:33 "$data" "$data/Person" "$data/Family" "$data/TaxSignatures" "$data/plugins" "$data/themes"
    fi

    # Refuse migration in place: existing installations need a backup and restore.
    if [ -f "$app/Include/Config.php" ] && [ ! -L "$app/Include/Config.php" ]; then
        echo 'ChurchCRM: move the existing Config.php to the persistent disk first.' >&2
        exit 1
    fi
    ln -sfn "$data/Config.php" "$app/Include/Config.php"
    # Config.php resolves its bootstrap relative to its real location on disk.
    ln -sfn "$app/Include/LoadConfigs.php" "$data/LoadConfigs.php"
    # The Render adapter can run this entrypoint on an older published image.
    if [ -z "$state" ] && [ ! -L "$milestones" ]; then
        if [ -f "$milestones" ] && [ ! -e "$data/TelemetryMilestones.php" ]; then
            mv -f "$milestones" "$data/TelemetryMilestones.php"
        fi
        ln -sfn "$data/TelemetryMilestones.php" "$milestones"
    fi
    for dir in Images/Person:Person Images/Family:Family Images/TaxSignatures:TaxSignatures plugins/community:plugins; do
        source="$app/${dir%%:*}"
        kind=${dir#*:}
        if [ ! -L "$source" ]; then
            # A release from before Images/TaxSignatures shipped has no directory to move.
            mkdir -p "$source"
            if find "$source" -mindepth 1 ! -name .htaccess ! -name .gitkeep ! -name README.md ! -name index.html | grep -q .; then
                echo "ChurchCRM: move existing $kind files to the persistent disk first." >&2
                exit 1
            fi
            # Refresh access rules from each image rather than freezing them on disk.
            if [ -f "$source/.htaccess" ]; then
                cp "$source/.htaccess" "$data/$kind/.htaccess"
            else
                printf 'Require all denied\n' > "$data/$kind/.htaccess"
            fi
            chmod 644 "$data/$kind/.htaccess"
            rm -f "$source/.htaccess" "$source/.gitkeep" "$source/README.md" "$source/index.html"
            rmdir "$source"
            ln -s "$data/$kind" "$source"
        fi
    done
    link_church_file church-logo.png
    link_church_file church-letterhead.png
elif [ -d "$data" ] && [ -w "$data" ] && [ -w "$app/Images" ]; then
    # The production Compose stack mounts a volume on /var/lib/churchcrm, so
    # the logo and letterhead survive container replacement there too.
    link_church_file church-logo.png || true
    link_church_file church-letterhead.png || true
fi

# Custom Member Portal themes live on the data disk; the shipped ones stay in the image.
# A theme a restore removed from the disk leaves no link behind.
for link in "$app"/Include/themes/*; do
    if [ -L "$link" ] && [ ! -e "$link" ]; then
        case $(readlink "$link") in
            "$data"/themes/*) rm -f "$link" ;;
        esac
    fi
done
for theme in "$data"/themes/*/; do
    [ -d "$theme" ] || continue
    name=$(basename "$theme")
    if [ -d "$app/Include/themes/$name" ] && [ ! -L "$app/Include/themes/$name" ]; then
        echo "ChurchCRM: custom theme $name collides with a shipped theme; rename it." >&2
        exit 1
    fi
    ln -sfn "${theme%/}" "$app/Include/themes/$name"
done

# ConfigLoader requires a trailing slash, and this image serves ChurchCRM at /.
# A value the app would reject stops the container here, naming the variable.
normalize_churchcrm_url() {
    case $CHURCHCRM_URL in
        */) ;;
        *) CHURCHCRM_URL="$CHURCHCRM_URL/" ;;
    esac
    export CHURCHCRM_URL
    case $CHURCHCRM_URL in
        [Hh][Tt][Tt][Pp]://?*|[Hh][Tt][Tt][Pp][Ss]://?*) ;;
        *)
            echo "ChurchCRM: CHURCHCRM_URL must start with http:// or https:// (got '$CHURCHCRM_URL')." >&2
            exit 1
            ;;
    esac
    if printf '%s\n' "$CHURCHCRM_URL" | grep -Eq '[[:space:]]'; then
        echo "ChurchCRM: CHURCHCRM_URL must not contain spaces (got '$CHURCHCRM_URL')." >&2
        exit 1
    fi
    url_host=${CHURCHCRM_URL#*://}
    url_host=${url_host%%/*}
    if [ -z "$url_host" ]; then
        echo "ChurchCRM: CHURCHCRM_URL must include a host name (got '$CHURCHCRM_URL')." >&2
        exit 1
    fi
    url_path=${CHURCHCRM_URL#*://}
    url_path=${url_path#*/}
    if [ -n "$url_path" ]; then
        echo "ChurchCRM: CHURCHCRM_URL must be the site root with no path after the host (got '$CHURCHCRM_URL'). This image serves ChurchCRM at /, so give it its own host name such as https://crm.example.org/." >&2
        exit 1
    fi
    # ConfigLoader checks the whole value with FILTER_VALIDATE_URL, so a bad
    # port such as https://crm.example.org:bad/ would pass the checks above and
    # then send every request to the configuration-error page.
    if ! php -r 'exit(filter_var((string) getenv("CHURCHCRM_URL"), FILTER_VALIDATE_URL) ? 0 : 1);'; then
        echo "ChurchCRM: CHURCHCRM_URL is not a valid URL (got '$CHURCHCRM_URL')." >&2
        exit 1
    fi
}

# Hosting platforms can supply the configuration instead of using the setup wizard.
# It is rewritten on every start, so the environment stays the source of truth.
# CHURCHCRM_URL on its own updates the site address in an existing Config.php
# and leaves the database settings. A missing file waits for the setup wizard,
# which pre-fills the same value.
if [ -n "${CHURCHCRM_DB_HOST:-}" ]; then
    : "${CHURCHCRM_DB_NAME:?must be set with CHURCHCRM_DB_HOST}"
    : "${CHURCHCRM_DB_USER:?must be set with CHURCHCRM_DB_HOST}"
    : "${CHURCHCRM_DB_PASSWORD:?must be set with CHURCHCRM_DB_HOST}"
    : "${CHURCHCRM_URL:?must be set with CHURCHCRM_DB_HOST}"

    # Fail at start, naming the variable, instead of on the first request.
    # These checks mirror ChurchCRM\Config\ConfigLoader.
    case $CHURCHCRM_DB_HOST in
        *[!A-Za-z0-9.-]*)
            echo "ChurchCRM: CHURCHCRM_DB_HOST must be a hostname, not a host:port or URL (got '$CHURCHCRM_DB_HOST'). Put the port in CHURCHCRM_DB_PORT." >&2
            exit 1
            ;;
    esac
    if [ "${#CHURCHCRM_DB_HOST}" -gt 253 ] || ! printf '%s\n' "$CHURCHCRM_DB_HOST" | grep -Eq '^([A-Za-z0-9-]{1,63}\.)*[A-Za-z0-9-]{1,63}$'; then
        echo "ChurchCRM: CHURCHCRM_DB_HOST is not a valid hostname (got '$CHURCHCRM_DB_HOST')." >&2
        exit 1
    fi

    if [ -n "${CHURCHCRM_DB_PORT:-}" ]; then
        case $CHURCHCRM_DB_PORT in
            tcp://*)
                # Kubernetes injects this form for a linked Service named churchcrm-db.
                echo "ChurchCRM: CHURCHCRM_DB_PORT is '$CHURCHCRM_DB_PORT', which Kubernetes sets for a linked Service. Set CHURCHCRM_DB_PORT to the port number instead, usually 3306." >&2
                exit 1
                ;;
        esac
        if ! printf '%s\n' "$CHURCHCRM_DB_PORT" | grep -Eq '^[0-9]{1,5}$' || [ "$CHURCHCRM_DB_PORT" -lt 1 ] || [ "$CHURCHCRM_DB_PORT" -gt 65535 ]; then
            echo "ChurchCRM: CHURCHCRM_DB_PORT must be a number between 1 and 65535 (got '$CHURCHCRM_DB_PORT')." >&2
            exit 1
        fi
    fi

    case $CHURCHCRM_DB_NAME in
        *[!A-Za-z0-9_.-]*)
            echo "ChurchCRM: CHURCHCRM_DB_NAME may only contain letters, digits, '_', '-' and '.' (got '$CHURCHCRM_DB_NAME')." >&2
            exit 1
            ;;
    esac
    case $CHURCHCRM_DB_USER in
        *[!A-Za-z0-9_.@-]*)
            echo "ChurchCRM: CHURCHCRM_DB_USER may only contain letters, digits, '_', '-', '.' and '@' (got '$CHURCHCRM_DB_USER')." >&2
            exit 1
            ;;
    esac

    normalize_churchcrm_url

    # Same substitution and escaping as the setup wizard (src/setup/routes/setup.php).
    php -r '
        $values = [];
        foreach (["DB_SERVER_NAME" => "CHURCHCRM_DB_HOST", "DB_SERVER_PORT" => "CHURCHCRM_DB_PORT",
            "DB_NAME" => "CHURCHCRM_DB_NAME", "DB_USER" => "CHURCHCRM_DB_USER", "DB_PASSWORD" => "CHURCHCRM_DB_PASSWORD",
            "URL" => "CHURCHCRM_URL"] as $placeholder => $name) {
            $values["||$placeholder||"] = addcslashes((string) getenv($name), "\x27\\");
        }
        $values["||ROOT_PATH||"] = "";
        $config = $argv[1] . "/Include/Config.php";
        $template = file_get_contents($config . ".example");
        if ($template === false || file_put_contents($config, strtr($template, $values), LOCK_EX) === false || !chmod($config, 0600)) {
            fwrite(STDERR, "ChurchCRM: could not write Include/Config.php from the environment.\n");
            exit(1);
        }
    ' "$app"
    if [ "$(id -u)" = 0 ]; then
        chown 33:33 "$app/Include/Config.php"
    fi
elif [ -n "${CHURCHCRM_URL:-}" ]; then
    normalize_churchcrm_url
    # Follows the persistent-disk symlink. Only the $URL[0] assignment changes.
    php -r '
        $path = $argv[1] . "/Include/Config.php";
        if (!is_file($path)) {
            fwrite(STDERR, "ChurchCRM: CHURCHCRM_URL is set. Include/Config.php does not exist yet, so the setup wizard will use this address.\n");
            exit(0);
        }
        $config = file_get_contents($path);
        $q = "\x27";
        $escaped = addcslashes((string) getenv("CHURCHCRM_URL"), "\x27\\");
        // Accept the assignment formats PHP accepts: leading whitespace, single
        // or double quotes (including escaped characters), a trailing comment,
        // and CRLF line endings.
        $pattern = "/^([ \\t]*)\\\$URL\\[0\\]\\s*=\\s*(?:\x27(?:[^\x27\\\\\r\n]|\\\\[^\r\n])*\x27|\"(?:[^\"\\\\\r\n]|\\\\[^\r\n])*\")\\s*;([^\r\n]*?)(\r?)$/m";
        if ($config === false || preg_match($pattern, $config, $match, PREG_OFFSET_CAPTURE) !== 1) {
            fwrite(STDERR, "ChurchCRM: CHURCHCRM_URL is set but Include/Config.php has no \$URL[0] assignment to update.\n");
            exit(1);
        }
        $line = $match[0][0];
        $indent = $match[1][0];
        $comment = $match[2][0];
        $ending = $match[3][0];
        $replacement = $indent . "\$URL[0] = " . $q . $escaped . $q . ";" . $comment . $ending;
        $updated = substr_replace($config, $replacement, $match[0][1], strlen($line));
        if ($updated === $config) {
            exit(0);
        }
        // Write beside the real file and rename over it, so a failed write
        // leaves the saved configuration intact and the persistent-disk
        // symlink keeps pointing at it.
        $real = realpath($path);
        $realDir = $real === false ? false : dirname($real);
        $tmp = $realDir === false ? false : tempnam($realDir, ".Config.php.");
        $sameDir = $tmp !== false && realpath(dirname($tmp)) === $realDir;
        $written = $sameDir
            && file_put_contents($tmp, $updated) === strlen($updated)
            && chmod($tmp, 0600)
            && rename($tmp, $real);
        if (!$written) {
            if (is_string($tmp) && file_exists($tmp)) {
                unlink($tmp);
            }
            fwrite(STDERR, "ChurchCRM: could not update the site URL in Include/Config.php. The saved configuration was left unchanged.\n");
            exit(1);
        }
    ' "$app"
    if [ "$(id -u)" = 0 ] && [ -f "$app/Include/Config.php" ]; then
        chown 33:33 "$app/Include/Config.php"
    fi
fi

exec docker-php-entrypoint "$@"
