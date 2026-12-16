#!/bin/sh
set -eu

app=/var/www/html
data=/var/lib/churchcrm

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
    for dir in Images/Person:Person Images/Family:Family Images/TaxSignatures:TaxSignatures plugins/community:plugins; do
        source="$app/${dir%%:*}"
        kind=${dir#*:}
        if [ ! -L "$source" ]; then
            # A directory the image does not ship (Images/TaxSignatures) starts empty.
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
    # Custom Member Portal themes live on the disk; the shipped ones stay in the image.
    for theme in "$data"/themes/*/; do
        [ -d "$theme" ] || continue
        name=$(basename "$theme")
        if [ -d "$app/Include/themes/$name" ] && [ ! -L "$app/Include/themes/$name" ]; then
            echo "ChurchCRM: custom theme $name collides with a shipped theme; rename it." >&2
            exit 1
        fi
        ln -sfn "${theme%/}" "$app/Include/themes/$name"
    done
    logo="$app/Images/church-logo.png"
    if [ ! -L "$logo" ]; then
        # A regular file here is newer than the copy on the disk.
        if [ -e "$logo" ]; then
            mv -f "$logo" "$data/church-logo.png"
        fi
        ln -s "$data/church-logo.png" "$logo"
    fi
    letterhead="$app/Images/church-letterhead.png"
    if [ ! -L "$letterhead" ]; then
        if [ -e "$letterhead" ]; then
            mv -f "$letterhead" "$data/church-letterhead.png"
        fi
        ln -s "$data/church-letterhead.png" "$letterhead"
    fi
fi

# Hosting platforms can supply the configuration instead of using the setup wizard.
# It is rewritten on every start, so the environment stays the source of truth.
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

    # ConfigLoader requires a trailing slash, so add one rather than rejecting
    # an origin a hosting platform supplied without it.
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
fi

exec docker-php-entrypoint "$@"
