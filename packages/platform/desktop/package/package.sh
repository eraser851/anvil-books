#!/usr/bin/env bash
#
# package.sh - builds a portable package of the desktop app: one ZIP for Windows
# x86_64 or Linux x86_64, signed, with a SHA256SUMS line. The portable ZIP is also
# the update package: Settings > Updates and the launchers' update option install
# exactly this file (see docs/updates.md). The manually started workflow
# .github/workflows/desktop-package.yml runs it, and so does the desktop trial's
# update step (trial/run-trial.sh update), which builds several versions of it.
# With PACKAGE_TARBALL=1 the Linux build also writes the tarball (below), which the
# release workflow (.github/workflows/release.yml) and the install trials use.
#
# Status: built. The portable packages are built by the Desktop packages workflow on
# GitHub (October 25, 2026); the tarball by the release workflow and the tarball and
# AUR trials (all run, October 2026). It publishes nothing, creates no release, and
# signs only with the key file it is given (in CI, a throwaway key made for the run).
#
# Usage:    bash packages/platform/desktop/package/package.sh <windows|linux> <version> <program> <out-dir>
#
#   windows   <program> is the unpacked FrankenPHP release folder for Windows (the
#             folder that holds frankenphp.exe, php.exe, PHP's DLLs and ext\). The
#             package holds that folder's files, and beside them php.ini, the
#             Caddyfile, launcher.ps1, start.cmd, README.txt, LICENSE, app\ and
#             the app's icon <id>.ico (from product.json's icons folder) for the
#             installer and its shortcuts.
#   linux     <program> is the FrankenPHP program for Linux (the official release
#             file, not the single program with the app embedded). The package
#             holds it as "frankenphp", and beside it the Caddyfile, the runner
#             (<id>-run, anvil-books-run for Books), the launcher and the menu
#             entries, README.txt, LICENSE and app/.
#   <version> the release version, MAJOR.MINOR.PATCH with an optional label (0.3.0,
#             0.3.1-beta.1); it goes into app/RELEASE.json, the runner, the manifest
#             and the file name.
#   <out-dir> where <id>-<version>-<platform>-x86_64.zip and SHA256SUMS go (and the
#             tarball, <id>-<version>-linux-x86_64.tar.gz, with PACKAGE_TARBALL=1).
#
# The tarball holds one folder, <id>-<version>-linux-x86_64, with the program folder
# <id>/ exactly as the ZIP unpacks it (the updater's own unpacking, so the modes are
# the manifest's), and beside it install.sh, uninstall.sh, install-omarchy.sh, the
# user service <id>.service and INSTALL.txt, rendered from linux/*.template, and the
# icons in icons/hicolor (<size>x<size>/apps/<id>.png at the theme's sizes, and
# scalable/apps/<id>.svg), which install.sh and the AUR package put in place. The
# update package stays the ZIP: an install made from the tarball is updated with it.
#
# The names in the package come from the checkout's product.json (see
# docs/shared-platform.md): its name, its id (anvil-books), its summary, the
# desktop data folder and port, and what a person keeps in it ("books").
#
# Run it from a checkout after "composer install --no-dev --optimize-autoloader"
# and "npm ci && npm run build" (the app is staged from the checkout the way
# packages/platform/desktop/README.md, "Building the app", says), with a PHP that has the zip
# and sodium extensions (it runs make-package.php with the checkout's autoloader).
#
# Environment:
#   PACKAGE_SIGNING_KEY       the signing key file (required). Its public key is
#                             written into the package's app as the one key it
#                             trusts (app/resources/update/trusted-keys.txt), so an
#                             install of this package accepts updates signed with
#                             the same key and no other.
#   PACKAGE_APP_DIR_NAME      the data folder's name (default: desktop.data_folder in
#                             product.json). The trial uses its own, so it never
#                             touches a real one.
#   PACKAGE_PORT              the default port (default: desktop.port in product.json).
#   PACKAGE_APP_OVERLAY       a folder whose files are copied over the staged app
#                             (the trial's forced failure adds a migration this way).
#   PACKAGE_ALLOW_DEV=1       accept a vendor folder with development packages.
#   PACKAGE_TRUSTED_KEYS      a file of public keys (one "anvil-update-public-key:1:..."
#                             line each) to write into the package's trusted keys
#                             instead of the signing key's own: a release built in CI
#                             with a throwaway key, to be signed offline later with the
#                             release key (scripts/sign-release.php), trusts the release
#                             key and its backup key, and never the throwaway one.
#   PACKAGE_TARBALL=1         with linux: also write the tarball.
#
# Exit codes: 0 built, 1 failed (the reason is printed), 2 usage.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../../../.." && pwd)"
desktop="$(cd "$here/.." && pwd)"

# shellcheck source=stage-app.sh
. "$here/stage-app.sh"
# shellcheck source=../product.sh
. "$desktop/product.sh"

die() {
    echo "ERROR: $*" >&2
    exit 1
}

[ "$#" -eq 4 ] || {
    sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
    exit 2
}

platform="$1"
version="$2"
program="$3"
out="$4"
arch=x86_64
product_load "$repo" || die "the product's names could not be read from product.json."
app_id="$product_id"
app_dir_name="${PACKAGE_APP_DIR_NAME:-$product_data_folder}"
# The same rule as product.json's desktop.data_folder: the uninstaller deletes this folder by name when asked.
printf '%s' "$app_dir_name" | grep -Eqx '[A-Za-z0-9][A-Za-z0-9._-]{0,63}' || die "the data folder name '$app_dir_name' is not letters, digits, dots, dashes and underscores."
port="${PACKAGE_PORT:-$product_port}"
key="${PACKAGE_SIGNING_KEY:-}"
trusted="${PACKAGE_TRUSTED_KEYS:-}"
tarball="${PACKAGE_TARBALL:-0}"

case "$platform" in
    windows | linux) ;;
    *) die "the platform is windows or linux, not '$platform'." ;;
esac
[ -z "$trusted" ] || [ -f "$trusted" ] || die "PACKAGE_TRUSTED_KEYS must name a file of public keys."
case "$tarball" in
    0) ;;
    1) [ "$platform" = linux ] || die "PACKAGE_TARBALL=1 goes with the linux package only." ;;
    *) die "PACKAGE_TARBALL is 1 or 0." ;;
esac
[[ $version =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?$ ]] || die "'$version' is not a version number such as 0.3.0."
[[ $app_dir_name =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || die "PACKAGE_APP_DIR_NAME may hold letters, digits, dots, dashes and underscores only."
[[ $port =~ ^[0-9]+$ ]] && [ "$port" -ge 1024 ] && [ "$port" -le 65535 ] || die "PACKAGE_PORT must be a port number from 1024 to 65535."
[ -n "$key" ] && [ -f "$key" ] || die "PACKAGE_SIGNING_KEY must name the signing key file."
command -v php > /dev/null 2>&1 || die "php is needed (with the zip and sodium extensions)."

[ -f "$repo/vendor/autoload.php" ] || die "vendor/ is missing; run: composer install --no-dev --optimize-autoloader"
[ -f "$repo/public/build/manifest.json" ] || die "public/build is missing; run: npm ci && npm run build"
if [ "${PACKAGE_ALLOW_DEV:-0}" != 1 ] && ! grep -q "'dev' => false" "$repo/vendor/composer/installed.php"; then
    die "vendor/ was installed with development packages; run: composer install --no-dev --optimize-autoloader"
fi

if [ "$platform" = windows ]; then
    [ -d "$program" ] && [ -f "$program/frankenphp.exe" ] && [ -f "$program/php.exe" ] || die "$program is not the FrankenPHP release folder for Windows (no frankenphp.exe and php.exe in it)."
else
    [ -f "$program" ] || die "there is no FrankenPHP program at $program."
fi

mkdir -p "$out"
out="$(cd "$out" && pwd)"
work="$out/.work-$platform-$version"
folder="$work/$app_id"
rm -rf "$work"
mkdir -p "$folder"

# A value as sed's replacement text: "|", "&" and "\" are taken literally.
sed_text() {
    printf '%s' "$1" | sed -e 's/[|&\\]/\\&/g'
}

# Replaces the placeholders in a template and writes the result, refusing to leave one unfilled.
render() {
    sed \
        -e "s|{{APP_NAME}}|$(sed_text "$product_name")|g" \
        -e "s|{{APP_ID}}|$app_id|g" \
        -e "s|{{APP_DIR_NAME}}|$app_dir_name|g" \
        -e "s|{{APP_SUMMARY}}|$(sed_text "$product_summary")|g" \
        -e "s|{{DATA_NOUN}}|$(sed_text "$product_data_noun")|g" \
        -e "s|{{BINARY_NAME}}|frankenphp|g" \
        -e "s|{{TASK_NAME}}|$(sed_text "$product_name") (start at sign-in)|g" \
        -e "s|{{BROWSER_COMMAND}}|chromium|g" \
        -e "s|{{MENU_GENERIC_NAME}}|$(sed_text "$product_menu_generic_name")|g" \
        -e "s|{{MENU_CATEGORIES}}|$(sed_text "$product_menu_categories")|g" \
        -e "s|{{MENU_KEYWORDS}}|$(sed_text "$product_menu_keywords")|g" \
        -e "s|{{VERSION}}|$version|g" \
        -e "s|{{PORT}}|$port|g" \
        "$1" > "$2"
    if grep -q '{{' "$2"; then
        die "placeholders are left in $2"
    fi
}

# A menu entry: a line whose words product.json leaves out (desktop.menu) is left out.
render_menu_entry() {
    render "$1" "$2"
    sed -i -e '/^GenericName=$/d' -e '/^Categories=$/d' -e '/^Keywords=$/d' "$2"
}

# The sizes of the hicolor icon theme that the product's PNGs come in (the theme's index lists them;
# 180 and 1024 are not among its sizes), and the folder of the product's icons, if it has one.
hicolor_sizes='16 24 32 48 64 128 192 256 512'
icons="${product_icon_folder:+$repo/$product_icon_folder}"

# Windows text files get Windows line endings, so Notepad and cmd.exe read them as meant.
crlf() {
    sed -e 's/\r$//' -e 's/$/\r/' "$1" > "$1.crlf" && mv -f "$1.crlf" "$1"
}

# 1. The app, staged as every desktop build stages it, plus the trial's overlay if any.
stage_app "$repo" "$folder/app" "$version" || die "the app could not be staged."
if [ -n "${PACKAGE_APP_OVERLAY:-}" ]; then
    [ -d "$PACKAGE_APP_OVERLAY" ] || die "PACKAGE_APP_OVERLAY is not a folder."
    cp -R "$PACKAGE_APP_OVERLAY"/. "$folder/app/"
fi

# 2. The keys this package trusts for updates: the one it is signed with, or the release's keys.
php "$here/make-package.php" public-key "$key" > "$work/public.key" || die "the public key could not be worked out from PACKAGE_SIGNING_KEY."
if [ -n "$trusted" ]; then
    php "$here/make-package.php" trusted-keys "$trusted" > "$work/trusted.keys" || die "PACKAGE_TRUSTED_KEYS does not hold one public key per line."
    {
        echo "# The release's keys (see docs/updates.md). Written by packages/platform/desktop/package/package.sh from PACKAGE_TRUSTED_KEYS."
        cat "$work/trusted.keys"
    } > "$folder/app/resources/update/trusted-keys.txt"
else
    {
        echo "# The key this build was signed with (see docs/updates.md). Written by packages/platform/desktop/package/package.sh."
        cat "$work/public.key"
    } > "$folder/app/resources/update/trusted-keys.txt"
fi

# 3. The program and the files around it.
executables=()
if [ "$platform" = windows ]; then
    cp -R "$program"/. "$folder/"
    # The release's own license files are kept, under licenses\, so ours can be LICENSE.
    mkdir -p "$folder/licenses"
    for name in LICENSE LICENSE.txt LICENSE.md COPYING; do
        [ ! -f "$folder/$name" ] || mv -f "$folder/$name" "$folder/licenses/frankenphp-$name"
    done
    rmdir "$folder/licenses" 2> /dev/null || true
    rm -f "$folder/php.ini"
    render "$desktop/windows/php.ini.template" "$folder/php.ini"
    render "$desktop/Caddyfile.template" "$folder/Caddyfile"
    render "$desktop/windows/launcher.ps1.template" "$folder/launcher.ps1"
    render "$desktop/windows/start.cmd.template" "$folder/start.cmd"
    render "$desktop/windows/README.txt.template" "$folder/README.txt"
    for name in php.ini Caddyfile launcher.ps1 start.cmd README.txt; do
        crlf "$folder/$name"
    done
    # The app's icon, for the installer, its shortcuts and its Installed apps entry (installer.iss).
    if [ -n "$icons" ]; then
        cp "$icons/$app_id.ico" "$folder/$app_id.ico" || die "the product's icon $product_icon_folder/$app_id.ico is missing."
    fi
else
    cp "$program" "$folder/frankenphp"
    render "$desktop/Caddyfile.template" "$folder/Caddyfile"
    render "$desktop/linux/run.sh.template" "$folder/$app_id-run"
    render "$desktop/linux/launch.sh.template" "$folder/$app_id-launch"
    render_menu_entry "$desktop/linux/app.desktop.template" "$folder/$app_id.desktop"
    render_menu_entry "$desktop/linux/app-reset.desktop.template" "$folder/$app_id-reset-password.desktop"
    render "$desktop/linux/README.txt.template" "$folder/README.txt"
    chmod 755 "$folder/frankenphp" "$folder/$app_id-run" "$folder/$app_id-launch"
    executables=(frankenphp "$app_id-run" "$app_id-launch")
fi
cp "$repo/LICENSE" "$folder/LICENSE"

# 4. The signed manifest and the ZIP, then a check that the updater accepts it, then the sums.
rm -f "$out/$app_id-$version-$platform-$arch.zip"
php "$here/make-package.php" build "$folder" "$version" "$platform" "$arch" "$key" "$out" ${executables[@]+"${executables[@]}"}
php "$here/make-package.php" check "$out/$app_id-$version-$platform-$arch.zip" "$work/public.key"

# 5. The Linux tarball: the program folder as the updater unpacks the ZIP, and the scripts that install it.
if [ "$tarball" = 1 ]; then
    name="$app_id-$version-linux-$arch"
    tree="$work/tarball/$name"
    mkdir -p "$tree"
    php "$here/make-package.php" extract "$out/$name.zip" "$work/public.key" "$tree/$app_id" > /dev/null ||
        die "the ZIP could not be unpacked for the tarball."
    render "$desktop/linux/install.sh.template" "$tree/install.sh"
    render "$desktop/linux/uninstall.sh.template" "$tree/uninstall.sh"
    render "$desktop/linux/install-omarchy.sh.template" "$tree/install-omarchy.sh"
    render "$desktop/linux/app.service.template" "$tree/$app_id.service"
    render "$desktop/linux/INSTALL.txt.template" "$tree/INSTALL.txt"
    chmod 755 "$tree/install.sh" "$tree/uninstall.sh" "$tree/install-omarchy.sh"
    chmod 644 "$tree/$app_id.service" "$tree/INSTALL.txt"
    # The icons, laid out as the hicolor icon theme keeps them and named by the app id, so the menu entry's
    # Icon=<id> finds them once install.sh (or the AUR package) has put them in place.
    if [ -n "$icons" ]; then
        for size in $hicolor_sizes; do
            mkdir -p "$tree/icons/hicolor/${size}x$size/apps"
            cp "$icons/$app_id-$size.png" "$tree/icons/hicolor/${size}x$size/apps/$app_id.png" ||
                die "the product's icon $product_icon_folder/$app_id-$size.png is missing."
        done
        mkdir -p "$tree/icons/hicolor/scalable/apps"
        cp "$icons/$app_id.svg" "$tree/icons/hicolor/scalable/apps/$app_id.svg" || die "the product's icon $product_icon_folder/$app_id.svg is missing."
        find "$tree/icons" -type f -exec chmod 644 {} +
    fi
    find "$tree" -type d -exec chmod 755 {} +
    # The same folder gives the same tarball: names in order, one date, no owner names, no gzip time stamp.
    rm -f "$out/$name.tar.gz"
    tar --sort=name --format=gnu --owner=0 --group=0 --numeric-owner --mtime=@1767225600 \
        -C "$work/tarball" -cf - "$name" | gzip -n -9 > "$out/$name.tar.gz" || die "the tarball could not be written."
fi
php "$here/make-package.php" sums "$out" > /dev/null

rm -rf "$work"
echo "Built $out/$app_id-$version-$platform-$arch.zip ($(wc -c < "$out/$app_id-$version-$platform-$arch.zip" | tr -d ' ') bytes); SHA256SUMS updated."
if [ "$tarball" = 1 ]; then
    echo "Built $out/$app_id-$version-linux-$arch.tar.gz ($(wc -c < "$out/$app_id-$version-linux-$arch.tar.gz" | tr -d ' ') bytes)."
fi
