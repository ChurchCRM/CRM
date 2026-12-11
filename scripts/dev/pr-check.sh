#!/usr/bin/env bash
# Bootstrap for scripts/dev/pr-check.js. With Node on the host it runs the
# script directly. With only Docker (Linux), it runs it in the dev image, which
# has Node and git, driving the host's Docker through its socket and CLI.
set -euo pipefail
cd "$(dirname "$0")/../.."
if command -v node >/dev/null 2>&1; then
    exec node scripts/dev/pr-check.js "$@"
fi
[ "$(uname -s)" = Linux ] || { echo 'Install Node 24 to run: node scripts/dev/pr-check.js' >&2; exit 1; }
sock=/var/run/docker.sock
case "${DOCKER_HOST:-}" in unix://*) sock=${DOCKER_HOST#unix://} ;; esac
compose=$(docker info --format '{{range .ClientInfo.Plugins}}{{if eq .Name "compose"}}{{.Path}}{{end}}{{end}}')
tty=()
[ -t 1 ] && tty=(-t)
# A worktree's .git points outside it; mount the shared git dir at its own path.
gitdir=$(git rev-parse --path-format=absolute --git-common-dir)
exec docker run --rm "${tty[@]}" --network host --entrypoint node \
    -u "$(id -u):$(id -g)" --group-add "$(stat -c %g "$sock")" -e HOME=/tmp -e CYPRESS_BASE_URL \
    -v "$sock:/var/run/docker.sock" \
    -v "$(command -v docker):/usr/local/bin/docker:ro" \
    -v "$compose:/usr/libexec/docker/cli-plugins/docker-compose:ro" \
    -v "$PWD:$PWD" -v "$gitdir:$gitdir" -w "$PWD" \
    churchcrm/crm:php8-debian-dev scripts/dev/pr-check.js "$@"
