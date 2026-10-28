#!/usr/bin/env bash
#
# aur.sh - writes the Arch User Repository (AUR) package recipe for a Linux tarball:
# PKGBUILD and <id>.install, rendered from linux/PKGBUILD.template and
# linux/app.install.template, with the tarball's SHA-256 in it.
#
# Status: built. The recipe is built with makepkg in an Arch Linux container by the
# release workflow and the AUR trial (.github/workflows/release.yml, desktop-trial.yml),
# both run in October 2026. NOTHING IS UPLOADED TO THE AUR: the AUR is
# public, and uploading waits for the public repository (plan decision P5).
#
# Usage:    bash packages/platform/desktop/package/aur.sh <tarball> <out-dir>
#
#   <tarball>  <id>-<version>-linux-x86_64.tar.gz, built by package.sh with
#              PACKAGE_TARBALL=1
#   <out-dir>  where PKGBUILD and <id>.install go. Unless PACKAGE_RELEASE_URL is set,
#              the tarball is copied there too: the recipe then names it as a local
#              file, and "makepkg" in that folder builds the package without a download.
#
# Environment:
#   PACKAGE_RELEASE_URL  the address the tarball will be downloaded from (the release's
#                        own), for a recipe to publish; the default is the tarball's
#                        file name, a file beside the recipe
#   PACKAGE_PROJECT_URL  the project's home page (url= in the recipe; empty until there
#                        is a public one)
#   PACKAGE_MAINTAINER   the "# Maintainer:" line (default: "<name> maintainers")
#
# The names come from the checkout's product.json (see docs/shared-platform.md), the
# license from composer.json. The recipe's pkgver is the version without its hyphen
# (0.4.0-preview.1 becomes 0.4.0preview.1), because pacman takes no hyphen there and
# sorts a version with letters straight after the numbers before the version itself.
#
# Exit codes: 0 written, 1 failed (the reason is printed), 2 usage.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../../../.." && pwd)"
desktop="$(cd "$here/.." && pwd)"

# shellcheck source=../product.sh
. "$desktop/product.sh"

die() {
    echo "ERROR: $*" >&2
    exit 1
}

[ "$#" -eq 2 ] || {
    sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
    exit 2
}

tarball="$1"
out="$2"
[ -f "$tarball" ] || die "there is no tarball at $tarball."
product_load "$repo" || die "the product's names could not be read from product.json."

name="$(basename "$tarball")"
[[ $name =~ ^$product_id-(.+)-linux-x86_64\.tar\.gz$ ]] || die "$name is not named $product_id-<version>-linux-x86_64.tar.gz."
version="${BASH_REMATCH[1]}"
[[ $version =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.]+)?$ ]] ||
    die "'$version' is not a version the recipe can carry (MAJOR.MINOR.PATCH, with an optional label of letters, digits and dots)."
pkgver="${version//-/}"
license="$(php -r 'echo implode(" OR ", (array) (json_decode(file_get_contents($argv[1]), true)["license"] ?? []));' "$repo/composer.json")"
[ -n "$license" ] || die "composer.json names no license."
sum="$(sha256sum "$tarball" | awk '{ print $1 }')"
url="${PACKAGE_RELEASE_URL:-$name}"
# The architecture in the address is written as $CARCH, which makepkg sets (namcap asks for it).
source_url="${url//x86_64/\$CARCH}"
project="${PACKAGE_PROJECT_URL:-}"
maintainer="${PACKAGE_MAINTAINER:-$product_name maintainers}"
browser_package=chromium

mkdir -p "$out"

sed_text() {
    printf '%s' "$1" | sed -e 's/[|&\\]/\\&/g'
}

render() {
    sed \
        -e "s|{{APP_NAME}}|$(sed_text "$product_name")|g" \
        -e "s|{{APP_ID}}|$product_id|g" \
        -e "s|{{APP_DIR_NAME}}|$product_data_folder|g" \
        -e "s|{{APP_SUMMARY}}|$(sed_text "$product_summary")|g" \
        -e "s|{{DATA_NOUN}}|$(sed_text "$product_data_noun")|g" \
        -e "s|{{VERSION}}|$version|g" \
        -e "s|{{PKGVER}}|$pkgver|g" \
        -e "s|{{PROJECT_URL}}|$(sed_text "$project")|g" \
        -e "s|{{LICENSE_ID}}|$(sed_text "$license")|g" \
        -e "s|{{MAINTAINER}}|$(sed_text "$maintainer")|g" \
        -e "s|{{BROWSER_PACKAGE}}|$browser_package|g" \
        -e "s|{{RELEASE_URL_X86_64}}|$(sed_text "$source_url")|g" \
        -e "s|{{SHA256_X86_64}}|$sum|g" \
        "$1" > "$2"
    if grep -q '{{' "$2"; then
        die "placeholders are left in $2"
    fi
}

render "$desktop/linux/PKGBUILD.template" "$out/PKGBUILD"
render "$desktop/linux/app.install.template" "$out/$product_id.install"
if [ -z "${PACKAGE_RELEASE_URL:-}" ] && [ "$(cd "$(dirname "$tarball")" && pwd)" != "$(cd "$out" && pwd)" ]; then
    cp -f "$tarball" "$out/$name"
fi
echo "Wrote $out/PKGBUILD and $out/$product_id.install for $name (pkgver $pkgver, SHA-256 $sum)."
