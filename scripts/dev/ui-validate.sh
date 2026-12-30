#!/usr/bin/env bash
set -euo pipefail

if [[ -n "${CI:-}${GITHUB_ACTIONS:-}" || "${UI_VALIDATION_HOST:-}" != "$(hostname)" ]]; then
    echo "UI validation runs only on the designated review machine. Set UI_VALIDATION_HOST in its local environment." >&2
    exit 2
fi

if [[ $# -eq 0 ]]; then
    echo "Usage: npm run ui:validate -- /page [/another-page ...]" >&2
    exit 2
fi
for page in "$@"; do
    if [[ "$page" != /* || "$page" == //* || "$page" == *\\* || "$page" == *[[:space:][:cntrl:]]* ]]; then
        echo "Expected a local page path beginning with /: $page" >&2
        exit 2
    fi
done

cd "$(dirname "$0")/../.."
mkdir -p playwright/.ui-validation
export UI_VALIDATION_SCRATCH
UI_VALIDATION_SCRATCH="$(mktemp -d "$PWD/playwright/.ui-validation/run.XXXXXXXX")"
printf -v UI_VALIDATION_PAGES '%s\n' "$@"
export UI_VALIDATION_PAGES
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-aq-review-ui-$(date +%s)-$$}"
export DOCKER_BIND_ADDRESS=127.0.0.1
export CHURCHCRM_BASE_URL="http://127.0.0.1:${WEBSERVER_PORT:-80}/"
stack_acquired=false

finish() {
    local status=$?
    if $stack_acquired; then
        bash "$STACK_SH" down >&2 || status=1
    fi
    if [[ -f "$UI_VALIDATION_SCRATCH/verdict.txt" ]]; then
        if (( status == 0 )); then
            cat "$UI_VALIDATION_SCRATCH/verdict.txt"
        else
            sed 's/^- Verdict: PASS$/- Verdict: FAIL/' "$UI_VALIDATION_SCRATCH/verdict.txt"
        fi
    else
        local separator='' paths='' page
        for page in "$@"; do
            paths+="${separator}$page"
            separator=', '
        done
        printf '## UI validation\n- Verdict: FAIL\n- Pages checked: %s\n' "$paths"
        printf '%s\n' '- Widths: 1280, 820, 375' '- Themes: light, dark' \
            '- Console errors: unavailable' '- Horizontal scroll: unavailable'
        status=1
    fi
    rm -rf -- "$UI_VALIDATION_SCRATCH"
    exit "$status"
}
trap 'finish "$@"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

if [[ ! -f "${STACK_SH:-}" ]]; then
    echo "Set STACK_SH to the path of ai-tooling/agent-queue/stack.sh." >&2
    exit 2
fi
bash "$STACK_SH" up >&2
stack_acquired=true
npm run --silent docker:test:start >&2
echo "UI validation scratch captures: $UI_VALIDATION_SCRATCH" >&2
./node_modules/.bin/playwright test --config playwright/ui-validation.config.ts >&2
