# ChurchCRM Docker release images

This file is the release engineering reference. For running the images, see
the [Docker installation guide](https://docs.churchcrm.io/installation/docker)
and `docker/production/compose.yaml`.

Stable releases publish `churchcrm/crm:<version>-php8-apache` and
`churchcrm/crm:<version>-php8-fpm`. Only the release currently marked latest on
GitHub updates `latest-php8-apache` / `latest-php8-fpm`, and `latest`, which is
the Apache image. The latest stable Apache build and
[docker/production/compose.yaml](production/compose.yaml) are the standard
ChurchCRM install for VPS and managed container hosting. Production Compose
pins `<version>-php8-apache` through `CHURCHCRM_VERSION` in `.env`, so a routine
`docker compose pull` never upgrades ChurchCRM. ChurchCRM support covers the latest stable Apache
build. The church or hosting provider maintains the host OS, reverse proxy,
and TLS. See [decision #11753](https://github.com/ChurchCRM/CRM/issues/11753).

Apache is the supported variant. The FPM tags are published, but they require a
web server in front and ChurchCRM's routing depends on Apache's rewrite rules,
so reproducing it elsewhere is the operator's responsibility. CI builds the FPM
image but only smoke-tests it — no HTTP request ever reaches PHP-FPM — and no
browser suite runs against it.

## Runtime and ports

- Apache serves HTTP on **8080** and runs as `www-data` (UID/GID 33). The
  test/dev stages retain 80. `EXPOSE 80` in the prod image is inherited from the
  PHP base image and is not served.
- FPM runs as UID/GID 33 and speaks **FastCGI on 9000**, not HTTP. Never publish
  9000 to an untrusted network. A separate web server must serve the matching
  static assets and forward PHP requests to FPM on the private container network.
- Both images contain the compiled release, PHP extensions, and locales. They
  omit Xdebug and purge the inherited PHP compiler toolchain from the final
  filesystem. The upstream base layers still contain the original toolchain;
  purging does not reclaim bytes in those layers.

To preview the Apache setup page locally:

```bash
docker run --rm --cap-drop ALL --security-opt no-new-privileges \
  -p 127.0.0.1:8080:8080 churchcrm/crm:7.8.0-php8-apache
```

Replace the version with the one you are checking. This preview does not
configure a database or persist application data — it only confirms the image
boots and serves the setup page. For a real installation use
`docker/production/compose.yaml`, which pairs the image with MariaDB, persistent
photo volumes and health checks. Place a TLS reverse proxy in front for remote
access.

The [unsupported reference examples](examples/README.md) build local images
from an extracted release archive. `docker/examples/nginx/default.conf` routes each
Slim front controller to its own `index.php`. A new directory with its own
`index.php` has to be added there. The image allowlist uses `allow all` so it
does not inherit the parent `deny all`, and each bare front-controller URL
redirects to the trailing-slash form so `/setup` does not land on a JSON 404.
An empty named volume normally receives image contents on first mount; a bind
mount obscures the contents, and a reused named volume keeps stale application
code across image upgrades. Do not persist the whole document root as an upgrade
strategy. Keep nginx and FPM on the same application version.

The FrankenPHP Dockerfile and example are unsupported: no image is published and
no workflow builds them, so their base image can break without anything noticing.

## Writable files and upgrades

Application files currently remain writable by UID 33 to support ChurchCRM's
installer, updater and plugin operations. Non-root execution therefore does not
prevent a compromised PHP process from changing application code. A read-only
root filesystem needs an explicit writable-path design and application-level
setup, upload, plugin and upgrade testing before it can become the default.
The production Compose stack writes `Include/Config.php` from its environment on
every start. Keep credentials out of images, and provision volume ownership for UID/GID 33.
Use image replacement for container upgrades; back up the database, configuration
and uploaded data first.

The persistence and restore behaviour has now been exercised against
`7.8.0-php8-apache`, and `docker/production/compose.yaml` is the result. What was
verified: the database and photo volumes survive `--force-recreate` and `down`
followed by `up`; a `mariadb-dump --single-transaction` round trip restores into
a fresh volume (every table is InnoDB); and re-running the setup wizard
against a populated database is non-destructive, because the wizard route only
writes the config file and the schema installer is gated on an empty database —
a before/after fingerprint of the table list, row counts, person rows, admin
password hash and schema version came back byte-identical.

The web service writes `Include/Config.php` from `.env` on every start, so a
replaced or upgraded container serves the app and the setup wizard stays closed.
`tests/docker/test-production-compose.js` checks this on every Docker change.
The setup wizard is unauthenticated: an install that has lost its configuration
is an incident, recovered with the site unreachable from untrusted networks,
never a routine upgrade step. The root filesystem stays writable because the
entrypoint writes the configuration.

The production `compose.yaml` shipped with 7.9.0 and 7.8.8 does not pass
`CHURCHCRM_DB_HOST` or `CHURCHCRM_URL`, and `docker compose pull` never updates
`compose.yaml`. On a stack created from one of those files, the upgraded
container opens the setup wizard instead of the site. Those files also keep the
church logo, letterhead, tax signature images and community plugins only inside
the web container, so replacing the container loses them. The database and
photos are on volumes and stay intact. To upgrade such a stack:

1. Copy those files out of the running container:

   ```bash
   docker compose exec -T web tar -C /var/www/html -cf - --ignore-failed-read \
     Images/church-logo.png Images/church-letterhead.png \
     Images/TaxSignatures plugins/community > churchcrm-files.tar
   ```

2. Replace `compose.yaml` with the production file of the release you are moving
   to, and add the settings it requires to `.env`: `CHURCHCRM_URL` from 7.9.1,
   and `CHURCHCRM_VERSION` once the file pins it. The 7.9.1 to 7.9.3 files run
   `churchcrm/crm:latest-php8-apache`: change `latest` to the release, for
   example `7.9.3-php8-apache`, or the pull takes the newest release instead.
   In the 7.9.3 file the scheduler uses the same `image:` line as `web`.
3. Upgrade with `docker compose pull && docker compose up -d`.
4. Put the files back and restart `web`, which moves the logo and letterhead
   onto the `churchcrm-data` volume:

   ```bash
   docker compose exec -T web tar -C /var/www/html -xf - < churchcrm-files.tar
   docker compose restart web
   ```

A custom Member Portal theme in `Include/themes/` is lost the same way. In
step 1, also save each one, here `mytheme`:

```bash
docker compose exec -T web tar -C /var/www/html/Include/themes -cf - mytheme > theme.tar
```

In step 4, before the restart, put it where 7.9.1 and later keep custom themes:

```bash
docker compose exec -T web sh -c 'mkdir -p /var/lib/churchcrm/themes && tar -C /var/lib/churchcrm/themes -xf -' < theme.tar
```

A receipt archive inside the container needs the same care; see
[Compose files from before the backup scripts](https://docs.churchcrm.io/installation/docker#compose-files-from-before-the-backup-scripts).

One caveat remains: `read_only: true` silently breaks the setup wizard. The
route returns HTTP 200 without checking whether `file_put_contents` succeeded,
so the operator loops back to `/setup` with no error shown. Cross-version
upgrades are covered by the upgrade check below.

### Upgrade check

`node tests/docker/test-upgrade.js OLD_IMAGE NEW_IMAGE` installs the old image on
MariaDB, adds a person, photos and an edited `Config.php`, replaces the web
container with the new image on the same volumes, and checks that the database
migrated and nothing was lost. Images without persistent-data mode use the
legacy layout (photo volumes and a read-only `Config.php` bind mount);
when both images support `CHURCHCRM_PERSISTENT_DATA=1` the check also covers the
church logo and a community plugin on the data disk. The Docker release check
runs it from the previous published release to the newest one. Before announcing
a release to Docker churches, run it against the release's own image and record
the result here.

| Upgrade | Mode | Result |
|---------|------|--------|
| 7.8.7 → 7.8.8 | production Compose volumes | Passed: schema migrated, person row, admin hash, photos and `Config.php` unchanged |
| 7.8.8 → 7.9.0 | production Compose volumes | Passed: schema reached 7.9.0, person row, admin hash, photos and `Config.php` unchanged |
| 7.9.0 → 7.9.1 | persistent data disk | Passed: schema reached 7.9.1, person row, admin hash, photos, church logo, community plugin and `Config.php` unchanged |
| 7.9.1 → 7.9.2 | persistent data disk | Passed: schema reached 7.9.2, person row, admin hash, photos, church logo, community plugin and `Config.php` unchanged |
| 7.9.0 → 7.9.2 | persistent data disk | Passed: two releases in one step; same checks as above |
| 7.9.2 → 7.9.3 | persistent data disk | Passed: schema reached 7.9.3, person row, admin hash, photos, church logo, community plugin and `Config.php` unchanged |
| 7.9.0 → 7.9.3 | persistent data disk | Passed: three releases in one step; same checks as above |

The production Compose file mounts volumes for photos, community plugins, the
giving-statement signature and `/var/lib/churchcrm`, where the entrypoint keeps
the church logo and letterhead. Exports waiting to be downloaded are in its
`exports-<id>` folder, which the web and scheduler containers share; they expire after 24 hours and are not backed up. Anything else written into the image layer is
replaced with the image. Published images through 7.8.8 predate these mounts.

## Release gate

`docker-release.yml` builds the Apache image from the release archive and pushes
nothing until that image passes, in order: the image check, the app serving
across container replacement, `tests/docker/test-lifecycle.js` (install, sign-in,
the updater refused, backup, replacement, a damaged backup refused, restore), the
upgrade from the previous release image, and a Docker Scout scan that fails on a
critical or high vulnerability with a fix. The Docker release check runs the same
lifecycle and upgrade checks on every pull request that touches `docker/`,
against the newest published release.

## Publishing

Configure `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN` in GitHub Actions secrets.
Use a dedicated publishing identity with the narrowest repository write access
available for the DockerHub account/plan. Do not grant delete or organization
administration access. A personal token's Read/Write scope alone is not a claim
of per-repository restriction.

The workflow:

1. Rejects drafts, prereleases and unsupported version tags.
2. Downloads `ChurchCRM-<version>.zip` from the exact triggering release.
3. Checks its GitHub asset SHA-256 digest, then validates and extracts the
   `churchcrm/` wrapper while preserving `.htaccess`. This verifies transport and
   asset consistency, not independent producer authenticity.
4. Builds the explicit `prod` target for amd64 and arm64, with SBOM and provenance.
5. Publishes version tags and conditionally the stable latest tags.
6. After the images are pushed, publishes `docker/DOCKERHUB-README.md` as the
   Docker Hub description when the release is the latest one. Edit that file, not
   the Docker Hub page.

A release published by a workflow using `GITHUB_TOKEN` does not trigger another
release workflow. For that path, or a retry, use **Build & Push Docker Images →
Run workflow** with the existing stable `release_tag`. Run a ref containing these
Dockerfiles and workflow helpers. Human publication of a draft triggers the
normal release event. Workflow runs are serialized; GitHub concurrency retains
only one pending run, so rerun any displaced release explicitly.

PHP image references pin PHP 8.5.13, Debian Trixie and the multi-platform digest.
Update both the tag and digest together, keep builder and runtime references
identical, and rerun production image tests. The `PHP_IMAGE` build argument must
remain a compatible PHP 8.5 image of the same server flavor and Debian suite.
Pinning does not replace regular security updates. Debian packages are still
resolved from live repositories, so builds are not bit-for-bit reproducible.

## Apache persistent storage

Set `CHURCHCRM_PERSISTENT_DATA=1` and mount a disk at `/var/lib/churchcrm` for
platforms that provide a single persistent disk per service. The image runs as
UID 33; the disk must be writable by that user. Docker named volumes inherit the
mount point's ownership. Platforms that bootstrap as root initialize ownership
in the entrypoint before Apache starts its workers as `www-data`.

This mode links `Include/Config.php`, `Images/Person` and `Images/Family` to the
disk. The configuration's bootstrap link points back into the current image.
Application code stays in the image, and photo access rules refresh on container
replacement. The entrypoint sets a private umask for configuration writes.

Use a fresh installation, or restore a backup into `Config.php`, `Person/` and
`Family/` on the disk with UID 33 ownership. Existing local configuration or
photos cause startup to stop so migration cannot silently discard them. Follow
the [migration steps](paas/README.md#image-prerequisite) to restore the database
separately, update connection settings, and remove legacy mounts. Back up
this disk together with the database; it contains credentials and personal data.
The production Compose mounts work independently of this opt-in.

## Validation

```bash
node --test tests/docker/test-release-context.test.js
node docker/prepare-release-context.js ChurchCRM-<version>.zip build-context
mkdir -p build-context/apache
cp docker/apache/* build-context/apache/
docker build --target prod -f docker/Dockerfile.churchcrm-apache-php8 -t churchcrm-check:apache build-context
docker build --target prod -f docker/Dockerfile.churchcrm-fpm-php8 -t churchcrm-check:fpm build-context
node tests/docker/test-production-image.js churchcrm-check:apache apache
node tests/docker/test-production-image.js churchcrm-check:fpm fpm
docker build --pull -f docker/paas/render/Dockerfile -t churchcrm-check:render .
node tests/docker/test-production-image.js churchcrm-check:render apache --root-bootstrap
```

The PR validation workflow repeats these builds on amd64 without registry
credentials. Smoke tests check non-root startup under dropped capabilities,
extensions, compiler absence and Apache's first HTTP response. They do not cover
FPM request routing, uploads or restoration. The upgrade job covers a
version-to-version upgrade of a populated Apache stack.
