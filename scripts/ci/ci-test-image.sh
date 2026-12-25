#!/usr/bin/env bash
# CI test image: the Dockerfile "ci" target. Application code is bind-mounted
# over it, so the image is only the PHP runtime plus xdebug: CI builds the app
# outside the container and nothing runs Node, Composer, python3 or make in it.
#
# PHP 8.4 (every tier) stays digest-pinned, while the Dockerfile default is 8.5.
# PHP 8.5 passes no PHP_IMAGE build-arg, so it is that default.
#
# Consumers pull ghcr.io/churchcrm/ci-test-image:<version>-<hash>. The hash
# covers this pin, the Dockerfile, and docker/apache/default.conf. A miss
# builds with the same command the publish job uses.
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
registry=${CI_TEST_IMAGE_REGISTRY:-ghcr.io/churchcrm/ci-test-image}

php_image() {
  case "$1" in
    8.4) printf '%s' 'php:8.4.27-apache-trixie@sha256:a0b75cee7023ba2c127138dcad2ecc6ec7e09435534645e70450f29f24ea2a5a' ;;
    8.5) printf '' ;;
    *) echo "unsupported PHP version: $1" >&2; return 1 ;;
  esac
}

hash_stdin() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum | awk '{ print substr($1, 1, 12) }'
  else
    shasum -a 256 | awk '{ print substr($1, 1, 12) }'
  fi
}

content_hash() {
  local version=$1 image
  image=$(php_image "$version")
  {
    printf 'version=%s\nphp_image=%s\n' "$version" "$image"
    cat "$root/docker/Dockerfile.churchcrm-apache-php8" "$root/docker/apache/default.conf"
  } | hash_stdin
}

remote_ref() {
  printf '%s:%s-%s' "$registry" "$1" "$(content_hash "$1")"
}

local_tag() {
  printf 'churchcrm/crm:php%s-test' "$1"
}

# Empty client config: the hosted runner's Docker Hub login is rejected, and
# the PHP base-image pull must not send it. ghcr.io credentials stay in the
# default config.
with_anonymous_docker_config() {
  local dir status=0
  dir=$(mktemp -d)
  printf '%s\n' '{"auths":{}}' > "$dir/config.json"
  DOCKER_CONFIG="$dir" "$@" || status=$?
  rm -rf "$dir"
  return "$status"
}

build() {
  local version=$1 php_image_arg
  php_image_arg=$(php_image "$version")
  if [[ -n "$php_image_arg" ]]; then
    with_anonymous_docker_config docker build --target ci --build-arg "PHP_IMAGE=$php_image_arg" \
      -t "$(local_tag "$version")" \
      -f "$root/docker/Dockerfile.churchcrm-apache-php8" \
      "$root/docker"
    return
  fi
  with_anonymous_docker_config docker build --target ci \
    -t "$(local_tag "$version")" \
    -f "$root/docker/Dockerfile.churchcrm-apache-php8" \
    "$root/docker"
}

pull() {
  local ref
  ref=$(remote_ref "$1")
  if [[ -n "${GHCR_TOKEN:-}" ]]; then
    echo "$GHCR_TOKEN" | docker login ghcr.io -u "${GHCR_USER:-churchcrm}" --password-stdin || true
  fi
  if docker pull "$ref"; then
    docker tag "$ref" "$(local_tag "$1")"
    return 0
  fi
  return 1
}

ensure() {
  local version=$1
  if pull "$version"; then
    echo "Using prebuilt CI test image $(remote_ref "$version")"
    return 0
  fi
  echo "Prebuilt CI test image unavailable; building PHP $version"
  build "$version"
}

pull_compose() {
  ensure "$1"
  docker tag "$(local_tag "$1")" churchcrm/crm:php8-debian
}

publish() {
  local version=$1 ref
  ref=$(remote_ref "$version")
  build "$version"
  docker tag "$(local_tag "$version")" "$ref"
  docker tag "$(local_tag "$version")" "${registry}:${version}"
  if [[ -z "${GHCR_TOKEN:-}" ]]; then
    echo "GHCR_TOKEN is required to publish" >&2
    return 1
  fi
  echo "$GHCR_TOKEN" | docker login ghcr.io -u "${GHCR_USER:-churchcrm}" --password-stdin
  docker push "$ref"
  docker push "${registry}:${version}"
  docker run --rm --entrypoint php "$(local_tag "$version")" -v
}

version=${2:-}
case "${1:-}" in
  php-image) php_image "$version" ;;
  hash) content_hash "$version" ;;
  ref) remote_ref "$version" ;;
  build) build "$version" ;;
  pull) pull "$version" ;;
  ensure) ensure "$version" ;;
  pull-compose) pull_compose "$version" ;;
  publish) publish "$version" ;;
  *)
    echo "usage: ci-test-image.sh {php-image|hash|ref|build|pull|ensure|pull-compose|publish} {8.4|8.5}" >&2
    exit 2
    ;;
esac
