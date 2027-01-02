# ChurchCRM

[ChurchCRM](https://churchcrm.io) is free, open-source church management software: people and families, groups, events and attendance, giving and financial tracking, volunteers, and reports. It runs in 49 languages.

ChurchCRM publishes this image from [ChurchCRM/CRM](https://github.com/ChurchCRM/CRM) on every stable release. The Apache image and production Compose stack are the official Docker installation path for VPS and managed container hosting.

## Tags

| Tag | Contents |
| --- | --- |
| `latest`, `latest-php8-apache` | Current release, PHP 8 + Apache |
| `latest-php8-fpm` | Current release, PHP 8 + PHP-FPM. Published, not supported |
| `<version>-php8-apache`, `<version>-php8-fpm` | A pinned release (e.g. `7.9.0-php8-apache`) |

Pin a version tag (`churchcrm/crm:<version>-php8-apache`) in production, as the compose stack does with `CHURCHCRM_VERSION`; `latest` would turn a routine `docker compose pull` into a full upgrade. ChurchCRM supports the latest stable Apache build. Your church or hosting provider maintains the host OS, reverse proxy, and TLS.

## Quick start

The supported way to run it is the compose stack in the CRM repo:

1. Copy `docker/production/` from [ChurchCRM/CRM](https://github.com/ChurchCRM/CRM) somewhere of your own.
2. Copy `.env.example` to `.env` and fill it in. `CHURCHCRM_VERSION` pins the release.
3. `docker compose up -d`, then open `http://127.0.0.1:8080` and sign in as `Admin` with `CHURCHCRM_ADMIN_PASSWORD`.

That stack runs MariaDB 11.4 in its own container (reachable only on the compose network, never from the host) and ChurchCRM on Apache, which listens on port **8080** inside the image — not 80.

To upgrade, back up with `backup.sh`, change `CHURCHCRM_VERSION`, then `docker compose up -d`. To roll back, set the previous version, restore the backup with `restore.sh`, then `docker compose up -d`.

Full instructions, backup and upgrade procedure: https://docs.churchcrm.io/installation/docker

## Updating the database image

The stack uses `mariadb:11.4`, which follows MariaDB's 11.4 patch releases. Database security and bug fixes arrive when you pull a newer image; they do not arrive on their own while the container keeps running. CI tests the upgrade path on MariaDB 11.4.

1. Back up first, from the folder that holds `compose.yaml` and `.env`: `./backup.sh`. Then note the running version: `docker compose exec db mariadb --version`.
2. If the `db` service in your `compose.yaml` names a patch release, such as `image: mariadb:11.4.5` in the 7.9.x files, change it to `image: mariadb:11.4`. `docker compose pull` never changes `compose.yaml`.
3. Pull and restart only the database: `docker compose pull db && docker compose up -d db`.
4. Check the data:
   - `docker compose ps` shows `db` as `healthy`, and `docker compose logs db --tail 50` shows no errors.
   - Sign in, open People and a recent giving or deposit record, and confirm the numbers match what you expect.
5. If `db` does not become healthy, set `image:` back to the version you noted, for example `mariadb:11.4.5`, and run `docker compose up -d db`. If the data looks wrong, restore the backup with `./restore.sh <backup folder>`.

MariaDB says going back to an earlier release in the same series is generally possible, but it does not guarantee it. If the earlier image does not start either, stop the stack with `docker compose down` and keep a copy of the database volume: `docker run --rm -v churchcrm_db-data:/d:ro -v "$PWD":/b alpine tar czf /b/db-data.tar.gz -C /d .`. Then remove the volume with `docker volume rm churchcrm_db-data`, start only the database with `docker compose up -d db`, and restore the backup with `./restore.sh <backup folder>`.

Moving to a new MariaDB major version is a separate change and is announced in the release notes.

## Notes

- The image ships no database — bring MariaDB/MySQL, as the compose stack does.
- `GET /api/public/health` reports whether the install can serve requests. It answers `{"status":"ok"}` (HTTP 200) when `Include/Config.php` is readable, the database answers and its schema matches the image. It also answers HTTP 200 with `install` on a brand-new empty database and with `upgrade` on a database older than the image, because page requests install or upgrade it. An empty database answers HTTP 503 with `admin_password` when nothing will install it: the setup wizard did not write `Include/Config.php` and `CHURCHCRM_ADMIN_PASSWORD` is not set. Otherwise it answers HTTP 503 with `config`, `database` or `schema`; `schema` includes a database newer than the image. It only reads: it never starts a session or a database upgrade, so a monitor can call it. After an update, sign in and look at your data; the route answers `ok` once the upgrade has finished.
- The compose stack writes `Include/Config.php` from `.env` on every start, so replacing or upgrading the container keeps the install and the setup wizard stays closed. This needs a 7.9.0 or later image; older tags ignore these variables. Keep `Include/Config.php` unmounted.
- Hosting platforms get the same with the Apache image: set `CHURCHCRM_DB_HOST`, `CHURCHCRM_DB_NAME`, `CHURCHCRM_DB_USER`, `CHURCHCRM_DB_PASSWORD` and `CHURCHCRM_URL` (optional `CHURCHCRM_DB_PORT`), and it writes `Include/Config.php` from them on every start, for an install at the site root. A `CHURCHCRM_URL` without a trailing slash gets one added. A value the app would reject stops the container at start and names the variable: `CHURCHCRM_DB_HOST=db:3306` (keep the port in `CHURCHCRM_DB_PORT`), a non-numeric port, or the `tcp://…` value Kubernetes injects when a Service named `churchcrm-db` is linked — set `CHURCHCRM_DB_PORT` to the port number, usually `3306`.
- Set `CHURCHCRM_URL` on its own when an install already has `Include/Config.php` and only the site address is wrong. The next start updates that address in the file and leaves the database settings. The setup wizard pre-fills the same value. With no variable set, the wizard uses `https://` when the request is HTTPS, including a proxy listed in `CHURCHCRM_TRUSTED_PROXIES`.
- `CHURCHCRM_INSTALL_SOURCE` names the install channel shown under Admin → System → Debug. The images set `docker`; a hosting provider can set its own name before the first start. The first recorded value is kept.
- Application logs (app, sign-in, Slim and CSP) go to the container's stderr as well as to the files behind Admin → System → Logs, so `docker compose logs web` shows them. Files inside the container are lost when it is replaced; the stream is not, if your platform keeps container logs. Failed sign-in lines include the username that was typed, so redact them or restrict who can read the logs before sending them to a third party.
- The Compose stack binds to loopback by default. For remote access, put a TLS reverse proxy in front of it.
- `CHURCHCRM_ADMIN_PASSWORD` becomes the password of the `Admin` account when the first start installs the schema, replacing the public default `changeme`. After a database reset, the Owner who ran it signs in with their own account instead. A stack that writes `Include/Config.php` from the environment installs nothing until it is set to another value; the first request shows what to set instead.

## Links

- Website: https://churchcrm.io
- Documentation: https://docs.churchcrm.io
- Source & issues: https://github.com/ChurchCRM/CRM
- Docker install guide: https://docs.churchcrm.io/installation/docker
