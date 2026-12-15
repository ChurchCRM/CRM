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
    mkdir -p "$data/Person" "$data/Family" "$data/plugins" "$data/themes"
    # Railway mounts volumes as root and supports a root bootstrap via RUN_UID.
    if [ "$(id -u)" = 0 ]; then
        chown 33:33 "$data" "$data/Person" "$data/Family" "$data/plugins" "$data/themes"
    fi

    # Refuse migration in place: existing installations need a backup and restore.
    if [ -f "$app/Include/Config.php" ] && [ ! -L "$app/Include/Config.php" ]; then
        echo 'ChurchCRM: move the existing Config.php to the persistent disk first.' >&2
        exit 1
    fi
    ln -sfn "$data/Config.php" "$app/Include/Config.php"
    # Config.php resolves its bootstrap relative to its real location on disk.
    ln -sfn "$app/Include/LoadConfigs.php" "$data/LoadConfigs.php"
    for dir in Images/Person:Person Images/Family:Family plugins/community:plugins; do
        source="$app/${dir%%:*}"
        kind=${dir#*:}
        if [ ! -L "$source" ]; then
            if find "$source" -mindepth 1 ! -name .htaccess ! -name .gitkeep ! -name README.md | grep -q .; then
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
            rm -f "$source/.htaccess" "$source/.gitkeep" "$source/README.md"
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
fi

# Hosting platforms can supply the configuration instead of using the setup wizard.
# It is rewritten on every start, so the environment stays the source of truth.
if [ -n "${CHURCHCRM_DB_HOST:-}" ]; then
    : "${CHURCHCRM_DB_NAME:?must be set with CHURCHCRM_DB_HOST}"
    : "${CHURCHCRM_DB_USER:?must be set with CHURCHCRM_DB_HOST}"
    : "${CHURCHCRM_DB_PASSWORD:?must be set with CHURCHCRM_DB_HOST}"
    : "${CHURCHCRM_URL:?must be set with CHURCHCRM_DB_HOST}"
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
