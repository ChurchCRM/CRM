#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."

integration=false
case "${1:-}" in
  --help|-h)
    echo 'Usage: bash scripts/dev/setup-dev.sh [--docker|--docker-prebuilt|--integration]'
    echo 'Default: native dependencies/build. --docker: provision tools in the existing dev image.'
    echo '--docker-prebuilt: provision tools using the public GHCR dev image.'
    echo '--integration: native build plus Cypress, test images, and running test services.'
    exit 0 ;;
  --docker|--docker-prebuilt)
    [ "$#" -eq 1 ] || { echo 'Use one setup mode.' >&2; exit 2; }
    docker info >/dev/null
    docker compose version
    port="${WEBSERVER_PORT:-80}"
    if [ -z "$(docker compose -f docker/docker-compose.dev.yaml ps -q webserver 2>/dev/null)" ] &&
      (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then
      echo "Port $port is already in use, often by another ChurchCRM stack (docker compose ls)." >&2
      echo "Stop it, or set WEBSERVER_PORT to a free port, then run setup again." >&2
      exit 1
    fi
    if [ "$1" = --docker-prebuilt ]; then
      docker pull ghcr.io/churchcrm/crm-dev:latest
      docker tag ghcr.io/churchcrm/crm-dev:latest churchcrm/crm:php8-debian-dev
      docker compose -f docker/docker-compose.dev.yaml up -d --no-build --wait
    else
      docker compose -f docker/docker-compose.dev.yaml up -d --build --wait
    fi
    # Run as the host user so node_modules, vendor and the build output stay
    # owned by you. The image has node, npm and Composer on PATH; the host needs none.
    # TMPDIR keeps CLI temp files out of /tmp: Apache's fallback log lives there,
    # and a copy owned by this uid locks www-data out of it (fs.protected_regular).
    docker compose -f docker/docker-compose.dev.yaml exec -T \
      --user "$(id -u):$(id -g)" -e HOME=/tmp/host-user -e TMPDIR=/tmp/host-user/tmp webserver bash -c \
      'mkdir -p "$TMPDIR" && cd /home/ChurchCRM && node scripts/ci/docker-config.js docker/Config.php && bash scripts/dev/setup-dev.sh'
    echo "Ready: http://localhost:$port/ (sign in as admin / changeme, seeded demo data)."
    echo "App logs: docker compose -f docker/docker-compose.dev.yaml exec webserver bash -c 'tail -f /tmp/*churchcrm-app.log'"
    echo "Before a PR: bash scripts/dev/pr-check.sh"
    exit 0 ;;
  --integration) integration=true ;;
  '') ;;
  *) echo 'Usage: bash scripts/dev/setup-dev.sh [--docker|--docker-prebuilt|--integration]' >&2; exit 2 ;;
esac
[ "$#" -le 1 ] || { echo 'Use one setup mode.' >&2; exit 2; }

for tool in node npm php composer git; do
  command -v "$tool" >/dev/null || { echo "Missing $tool. Install the native prerequisites in DEVELOPING.md, or use --docker." >&2; exit 1; }
done
node -e 'if (Number(process.versions.node.split(".")[0]) < 24) process.exit(1)' || { echo 'Node 24+ is required.' >&2; exit 1; }
php -r 'exit(version_compare(PHP_VERSION, "8.4", ">=") ? 0 : 1);' || { echo 'PHP 8.4+ is required.' >&2; exit 1; }
if "$integration"; then
  docker info >/dev/null
  docker compose version
fi

# Install the browser explicitly below so its download cannot break a native-only setup.
CYPRESS_INSTALL_BINARY=0 npm ci
npm run build
npm run test:php:install
node scripts/dev/check-environment.js php
npm run lint

if "$integration"; then
  if ! npx --no-install cypress install; then
    # Retry only this Cypress version, leaving unrelated cached versions intact.
    echo 'Cypress installation failed. Retrying with a forced download.' >&2
    npx --no-install cypress install --force
  fi
  npx --no-install cypress verify
  npm run docker:test:start
  base_url=${CYPRESS_BASE_URL:-http://localhost/}
  curl --fail --silent --show-error --connect-timeout 2 --max-time 10 \
    --retry 20 --retry-connrefused --retry-delay 2 --retry-max-time 60 \
    --output /dev/null "${base_url%/}/session/begin"
  node scripts/dev/check-environment.js integration --services
fi
