# Sourced by pre-commit and pre-push. Sets LINT to the command that runs
# `npm run lint` for this checkout: on the host when it has npm, otherwise in
# the dev container (bash scripts/dev/setup-dev.sh --docker) when that
# container mounts this checkout. Leaves LINT empty when neither can run it.

LINT=()

lint_dev_container() {
    command -v docker >/dev/null 2>&1 || return 1
    local cid nonce seen probe=.dev-container-probe
    cid=$(docker compose -f docker/docker-compose.dev.yaml ps -q webserver 2>/dev/null) || return 1
    [ -n "$cid" ] || return 1
    # A marker file proves the container sees this tree, on any OS: Docker
    # Desktop reports host mount paths in its own format. Another worktree's
    # stack would lint the wrong tree.
    nonce="$$-$RANDOM-$RANDOM"
    printf '%s' "$nonce" > "$probe" || return 1
    seen=$(docker exec "$cid" cat "/home/ChurchCRM/$probe" 2>/dev/null) || true
    rm -f "$probe"
    [ "$seen" = "$nonce" ] || return 1
    printf '%s' "$cid"
}

# WSL appends the Windows PATH, so a Windows npm shadows the dev container and
# then fails on a \\wsl.localhost checkout. Only a POSIX npm can lint this tree.
npm_ok=false
if command -v npm >/dev/null 2>&1; then
    case "$(command -v npm)" in
        /mnt/*) ;;   # Windows npm seen from WSL
        *) npm_ok=true ;;
    esac
fi

if "$npm_ok"; then
    LINT=(npm run --silent lint)
elif cid=$(lint_dev_container); then
    LINT=(docker exec -u "$(id -u):$(id -g)" -e HOME=/tmp/host-user -e TMPDIR=/tmp/host-user/tmp "$cid"
        bash -c 'mkdir -p "$TMPDIR" && cd /home/ChurchCRM && npm run --silent lint')
fi
