# Docker Compose Reference Templates

To run a published release, use [`../production/compose.yaml`](../production/compose.yaml) and the [installation guide](https://docs.churchcrm.io/installation/docker). The files here are **unsupported illustrations** of alternate architectures, not working release-image recipes: they build from local Dockerfiles rather than the published tags, the nginx example's build context is wrong for the directory it lives in, and no image or workflow exists for FrankenPHP, so its base image can break unnoticed. The automated test suite does not use them. See [`../DOCKER_RELEASE.md`](../DOCKER_RELEASE.md).

## Included Templates

### docker-compose.nginx.yaml
Reference example of **nginx + PHP-FPM** (two containers) instead of Apache.

**When to use:**
- Self-hosted deployments preferring nginx + PHP-FPM
- Environments requiring separate web server and application process

**Quick start:**
```bash
docker compose -f examples/docker-compose.nginx.yaml up -d
```

Serves on `http://127.0.0.1` (loopback only). Edit `examples/nginx/default.conf` to customize.

### docker-compose.frankenphp.yaml
Reference example of **FrankenPHP** (single container bundling Caddy + PHP).

**When to use:**
- Minimal deployment footprint (one web service)
- Modern PHP deployment with automatic HTTPS support (Caddy)

**Quick start:**
```bash
docker compose -f examples/docker-compose.frankenphp.yaml up -d
```

Serves on `http://127.0.0.1` (loopback only). Edit `examples/frankenphp/Caddyfile` to customize.

## Common Setup for Both

1. Set `MYSQL_ROOT_PASSWORD` and `MYSQL_PASSWORD` to strong secrets
2. Open the site and finish the setup wizard, which writes `Include/Config.php` for you. Do not copy `docker/Config.php`: it is the development config, with the dev database host and password
3. Both examples publish the web port on loopback only. Put a TLS reverse proxy in front for remote access

## For Development / Testing

- **Local dev with live reload:** Use `docker/docker-compose.dev.yaml`
- **CI/test builds:** Use `docker/docker-compose.yaml` with `--profile test` or `--profile ci`
- **Parallel CI testing:** Use `docker/docker-compose.yaml` + `docker/docker-compose.parallel.yaml`

## Behind a TLS-terminating reverse proxy

ChurchCRM trusts `X-Forwarded-Proto` only from peers listed in the `CHURCHCRM_TRUSTED_PROXIES` environment variable (comma-separated IPs or CIDRs, for example `172.18.0.0/16`). Set it on the PHP container, or the session cookie loses its `Secure` flag and HSTS is not sent. Sign-in throttling counts each visitor by the address those proxies add to `X-Forwarded-For`; without the setting, every visitor is counted as the proxy's address and shares its limit. List only your proxies: every listed address is believed, so a visitor inside a listed range could choose the address it is counted by.

The setup wizard pre-fills `https://` when that check says the request arrived over HTTPS. To correct a site address already saved in `Include/Config.php`, set `CHURCHCRM_URL` (for example `https://crm.example.org/`) and restart. The next start writes that address into the file. The database variables are not required, and the file is not edited by hand. A value the app would reject stops the container and names `CHURCHCRM_URL`. This image serves ChurchCRM at `/`, so the address has no path after the host.
