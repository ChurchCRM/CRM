# Docker Compose Reference Templates

These **unsupported reference examples** build local images for nginx + PHP-FPM or FrankenPHP. For a supported deployment, use the [published deployment recipe](../production/compose.yaml) and the [Docker installation guide](https://docs.churchcrm.io/installation/docker).

## Quick start

From the root of a clean ChurchCRM checkout, use Docker Compose, Node.js and the GitHub CLI to prepare the compiled release files. Both builds read the extracted application from `temp/docker-reference/`.

```bash
mkdir -p temp
gh release download --repo ChurchCRM/CRM --pattern 'ChurchCRM-*.zip' --output temp/reference-release.zip
node docker/prepare-release-context.js temp/reference-release.zip temp/docker-reference
```

Export `MYSQL_ROOT_PASSWORD` and `MYSQL_PASSWORD` with your own strong secrets, then choose one example.

### nginx + PHP-FPM

```bash
docker compose -p "${COMPOSE_PROJECT_NAME:-churchcrm-nginx}" -f docker/examples/docker-compose.nginx.yaml up -d --build
```

nginx mounts `docker/examples/nginx/default.conf` and reads the same application files as PHP-FPM.

### FrankenPHP

```bash
docker compose -p "${COMPOSE_PROJECT_NAME:-churchcrm-frankenphp}" -f docker/examples/docker-compose.frankenphp.yaml up -d --build
```

The build copies `docker/examples/frankenphp/Caddyfile` into the FrankenPHP image.

### Finish setup

Open `http://127.0.0.1/` to reach the setup wizard. If port 80 is in use, set `WEBSERVER_PORT` before starting Compose and include that port in the URL. In the wizard, use database host `database`, database and user `churchcrm`, and the `MYSQL_PASSWORD` you supplied. The wizard writes `Include/Config.php` into the application volume.

Each example publishes its port on loopback. Use a TLS reverse proxy for remote access. The application volume is populated on the first start and keeps those files across rebuilds. Use a fresh project for a fresh-install preview.

## For Development / Testing

- **Local dev with live reload:** Use `docker/docker-compose.dev.yaml`
- **CI/test builds:** Use `docker/docker-compose.yaml` with `--profile test` or `--profile ci`
- **Parallel CI testing:** Use `docker/docker-compose.yaml` + `docker/docker-compose.parallel.yaml`

## Behind a TLS-terminating reverse proxy

ChurchCRM trusts `X-Forwarded-Proto` only from peers listed in the `CHURCHCRM_TRUSTED_PROXIES` environment variable (comma-separated IPs or CIDRs, for example `172.18.0.0/16`). Set it on the PHP container, or the session cookie loses its `Secure` flag and HSTS is not sent. Sign-in throttling counts each visitor by the address those proxies add to `X-Forwarded-For`; without the setting, every visitor is counted as the proxy's address and shares its limit. List only your proxies: every listed address is believed, so a visitor inside a listed range could choose the address it is counted by.

The setup wizard pre-fills `https://` when that check says the request arrived over HTTPS. To correct a site address already saved in `Include/Config.php`, set `CHURCHCRM_URL` (for example `https://crm.example.org/`) and restart. The next start writes that address into the file. The database variables are not required, and the file is not edited by hand. A value the app would reject stops the container and names `CHURCHCRM_URL`. This image serves ChurchCRM at `/`, so the address has no path after the host.
