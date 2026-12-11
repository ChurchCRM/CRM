# Sourced by pre-commit and pre-push. Sets LINT to the command that runs
# `npm run lint` for this checkout: on the host when it has npm, otherwise in
# the dev container (bash scripts/dev/setup-dev.sh --docker) when that
# container mounts this checkout. Leaves LINT empty when neither can run it.

LINT=()

lint_dev_container() {
    command -v docker >/dev/null 2>&1 || return 1
    local cid src
    cid=$(docker compose -f docker/docker-compose.dev.yaml ps -q webserver 2>/dev/null) || return 1
    [ -n "$cid" ] || return 1
    src=$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/home/ChurchCRM"}}{{.Source}}{{end}}{{end}}' "$cid" 2>/dev/null) || return 1
    # Another worktree's stack would lint the wrong tree.
    [ "$src" = "$(pwd -P)" ] || return 1
    printf '%s' "$cid"
}

if command -v npm >/dev/null 2>&1; then
    LINT=(npm run --silent lint)
elif cid=$(lint_dev_container); then
    LINT=(docker exec -u "$(id -u):$(id -g)" -e HOME=/tmp/host-user -e TMPDIR=/tmp/host-user/tmp "$cid"
        bash -c 'mkdir -p "$TMPDIR" && cd /home/ChurchCRM && npm run --silent lint')
fi
