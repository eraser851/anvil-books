#!/usr/bin/env bash
#
# build-image.sh - builds the container image for Docker Compose, and renders the
# Compose file for it.
#
# Status: built; run only by CI (the Docker job of the desktop trial, and the release
# workflow, which built the image on GitHub in October 2026). It publishes nothing: the
# image stays on the machine that built it, and DOCKER_SAVE=1 writes it to a file.
#
# Usage:    bash build/docker/build-image.sh <version> <out-dir>
#
# It:
#   1. stages the app the way every desktop build does
#      (packages/platform/desktop/package/stage-app.sh: links resolved, no development
#      files, no cached configuration, RELEASE.json with the version);
#   2. renders Dockerfile.template, entrypoint.sh.template and Caddyfile.template
#      beside it, in <out-dir>/docker-context, and compose.yml.template into
#      <out-dir>/compose.yml;
#   3. builds the image <id>:<version> (the product's id, from product.json) on
#      DOCKER_BASE_IMAGE, and writes the base image's digest to
#      <out-dir>/docker-base-image.txt (for the bill of materials);
#   4. with DOCKER_SAVE=1, writes <out-dir>/<id>-<version>-docker-image.tar.gz
#      (docker save, compressed), which "docker load -i" reads.
#
# Run it from a checkout after "composer install --no-dev --optimize-autoloader" and
# "npm ci && npm run build", with docker and php on the PATH.
#
# Environment:
#   DOCKER_BASE_IMAGE     FrankenPHP's official image to build on (required), such as
#                         dunglas/frankenphp:<version>-php<x.y>, best with its
#                         @sha256: digest
#   DOCKER_MARIADB_IMAGE  the MariaDB image the Compose file's optional service names
#                         (default: mariadb:11.8, the version the tests run on)
#   DOCKER_SAVE=1         also write the image to a file (step 4)
#   PACKAGE_ALLOW_DEV=1   accept a vendor folder with development packages
#
# Exit codes: 0 built, 1 failed (the reason is printed), 2 usage.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
desktop="$repo/packages/platform/desktop"

# shellcheck source=../../packages/platform/desktop/package/stage-app.sh
. "$desktop/package/stage-app.sh"
# shellcheck source=../../packages/platform/desktop/product.sh
. "$desktop/product.sh"

die() {
    echo "ERROR: $*" >&2
    exit 1
}

[ "$#" -eq 2 ] || {
    sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
    exit 2
}

version="$1"
out="$2"
base="${DOCKER_BASE_IMAGE:-}"
mariadb="${DOCKER_MARIADB_IMAGE:-mariadb:11.8}"
[[ $version =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.]+)?$ ]] ||
    die "'$version' is not a version an image tag can carry (MAJOR.MINOR.PATCH, with an optional label of letters, digits and dots)."
[ -n "$base" ] || die "DOCKER_BASE_IMAGE must name FrankenPHP's image to build on."
command -v docker > /dev/null 2>&1 || die "docker is needed."
product_load "$repo" || die "the product's names could not be read from product.json."
[ -f "$repo/vendor/autoload.php" ] || die "vendor/ is missing; run: composer install --no-dev --optimize-autoloader"
[ -f "$repo/public/build/manifest.json" ] || die "public/build is missing; run: npm ci && npm run build"
if [ "${PACKAGE_ALLOW_DEV:-0}" != 1 ] && ! grep -q "'dev' => false" "$repo/vendor/composer/installed.php"; then
    die "vendor/ was installed with development packages; run: composer install --no-dev --optimize-autoloader"
fi
license="$(php -r 'echo implode(" OR ", (array) (json_decode(file_get_contents($argv[1]), true)["license"] ?? []));' "$repo/composer.json")"

image="$product_id"
container_port=8080
container_data="/var/lib/$product_id"
volume="$product_id-data"

mkdir -p "$out"
out="$(cd "$out" && pwd)"
context="$out/docker-context"
rm -rf "$context"
mkdir -p "$context"

# 1. The app.
stage_app "$repo" "$context/app" "$version" || die "the app could not be staged."

# 2. The files around it.
sed_text() {
    printf '%s' "$1" | sed -e 's/[|&\\]/\\&/g'
}
render() {
    sed \
        -e "s|{{APP_NAME}}|$(sed_text "$product_name")|g" \
        -e "s|{{APP_ID}}|$product_id|g" \
        -e "s|{{APP_SUMMARY}}|$(sed_text "$product_summary")|g" \
        -e "s|{{DATA_NOUN}}|$(sed_text "$product_data_noun")|g" \
        -e "s|{{VERSION}}|$version|g" \
        -e "s|{{PORT}}|$product_port|g" \
        -e "s|{{IMAGE}}|$image|g" \
        -e "s|{{CONTAINER_PORT}}|$container_port|g" \
        -e "s|{{CONTAINER_DATA_DIR}}|$container_data|g" \
        -e "s|{{VOLUME_NAME}}|$volume|g" \
        -e "s|{{MARIADB_IMAGE}}|$(sed_text "$mariadb")|g" \
        -e "s|{{LICENSE_ID}}|$(sed_text "$license")|g" \
        "$1" > "$2"
    if grep -q '{{' "$2"; then
        die "placeholders are left in $2"
    fi
}
render "$here/Dockerfile.template" "$context/Dockerfile"
render "$here/entrypoint.sh.template" "$context/entrypoint.sh"
render "$here/Caddyfile.template" "$context/Caddyfile"
render "$here/compose.yml.template" "$out/compose.yml"

# 3. The image.
docker pull "$base"
docker build --pull=false --build-arg "BASE_IMAGE=$base" \
    --label "org.opencontainers.image.base.name=$base" \
    --tag "$image:$version" --file "$context/Dockerfile" "$context"
# The base as name:tag@sha256:digest (RepoDigests gives the name and the digest, without the tag).
digest="$(docker image inspect --format '{{index .RepoDigests 0}}' "$base" 2> /dev/null || true)"
resolved="$base"
if [ -n "$digest" ] && [ "${base#*@}" = "$base" ]; then
    resolved="$base@${digest#*@}"
fi
printf '%s\n' "$resolved" > "$out/docker-base-image.txt"
echo "Built the image $image:$version on $resolved."

# 4. The image as a file.
if [ "${DOCKER_SAVE:-0}" = 1 ]; then
    docker save "$image:$version" | gzip -n -6 > "$out/$product_id-$version-docker-image.tar.gz"
    echo "Wrote $out/$product_id-$version-docker-image.tar.gz ($(wc -c < "$out/$product_id-$version-docker-image.tar.gz" | tr -d ' ') bytes)."
fi
rm -rf "$context"
