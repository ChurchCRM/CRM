#!/usr/bin/env bash
# Bootstrap for scripts/dev/pr-check.js. With Node on the host it runs the
# script directly. With only Docker (Linux, macOS), it runs it in the dev image,
# which has Node, git and the docker CLI, driving the host's Docker through its
# socket.
set -euo pipefail
cd "$(dirname "$0")/../.."
if command -v node >/dev/null 2>&1; then
    exec node scripts/dev/pr-check.js "$@"
fi
image=churchcrm/crm:php8-debian-dev
sock=/var/run/docker.sock
case "$(uname -s)" in
    Linux)
        case "${DOCKER_HOST:-}" in unix://*) sock=${DOCKER_HOST#unix://} ;; esac
        user=(-u "$(id -u):$(id -g)" --group-add "$(stat -c %g "$sock")")
        ;;
    # Docker Desktop serves /var/run/docker.sock to containers and maps
    # bind-mount ownership to the host user.
    Darwin) user=() ;;
    *)
        echo 'On Windows, run this from WSL 2, or install Node 24 and run: node scripts/dev/pr-check.js' >&2
        exit 1
        ;;
esac
if ! docker run --rm --entrypoint sh "$image" -c 'command -v docker' >/dev/null 2>&1; then
    echo "The dev image has no docker CLI yet. Rebuild it: bash scripts/dev/setup-dev.sh --docker" >&2
    exit 1
fi
tty=()
[ -t 1 ] && tty=(-t)
# A worktree's .git points outside it; mount the shared git dir at its own path.
gitdir=$(git rev-parse --path-format=absolute --git-common-dir)
exec docker run --rm ${tty[@]+"${tty[@]}"} --network host --entrypoint node \
    ${user[@]+"${user[@]}"} -e HOME=/tmp -e CYPRESS_BASE_URL \
    -e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0='*' \
    -v "$sock:/var/run/docker.sock" \
    -v "$PWD:$PWD" -v "$gitdir:$gitdir" -w "$PWD" \
    "$image" scripts/dev/pr-check.js "$@"
