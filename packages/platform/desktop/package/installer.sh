#!/usr/bin/env bash
#
# installer.sh - builds the Windows installer (Inno Setup, per user, unsigned) from a
# Windows portable package: the ZIP is unpacked the way the updater unpacks it, so the
# installer holds exactly the folder the ZIP holds, and windows/installer.iss.template
# is rendered beside it and compiled.
#
# Status: built; compiled on GitHub's Windows runner by the Windows installer trial
# and the release workflow, both of which have run (October 2026). It publishes
# nothing and signs nothing: the installer is not code-signed (signing waits for the
# public repository and the open-source signing program).
#
# Usage:    bash packages/platform/desktop/package/installer.sh [--render-only] <windows-zip> <public-key-file> <out-dir>
#
#   <windows-zip>      <id>-<version>-windows-x86_64.zip, built by package.sh
#   <public-key-file>  the public key the ZIP is signed with (it is checked first)
#   <out-dir>          where <id>-<version>-windows-x86_64-setup.exe goes
#   --render-only      unpack and render installer.iss into <out-dir>/installer-source,
#                      and stop there (no Inno Setup needed; any platform)
#
# Run it from a checkout after "composer install" (make-package.php needs the
# autoloader), with a PHP that has the zip and sodium extensions. On Windows it runs
# under Git Bash and compiles with Inno Setup 6.3 or newer: the compiler is ISCC.exe,
# from the ISCC environment variable, the PATH, or Inno Setup 6's own folder.
#
# Environment (optional):
#   PACKAGE_PUBLISHER    the publisher Installed apps shows (default: "<name> contributors")
#   PACKAGE_PROJECT_URL  the project's home page (left out until there is a public one)
#   PACKAGE_SUPPORT_URL  where people get help (left out until there is a public one)
#
# The names come from the checkout's product.json; the data folder the uninstaller may
# delete (only when asked) is the one the package's own launcher uses.
#
# Exit codes: 0 built, 1 failed (the reason is printed), 2 usage.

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

render_only=no
if [ "${1:-}" = --render-only ]; then
    render_only=yes
    shift
fi
[ "$#" -eq 3 ] || {
    sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
    exit 2
}

zip="$1"
public_key="$2"
out="$3"
[ -f "$zip" ] || die "there is no package at $zip."
[ -f "$public_key" ] || die "there is no public key at $public_key."
product_load "$repo" || die "the product's names could not be read from product.json."

name="$(basename "$zip")"
[[ $name =~ ^$product_id-(.+)-windows-x86_64\.zip$ ]] || die "$name is not named $product_id-<version>-windows-x86_64.zip."
version="${BASH_REMATCH[1]}"

# A path in the form Windows programs read (Git Bash), or as it is.
winpath() {
    if command -v cygpath > /dev/null 2>&1; then
        cygpath -w "$1"
    else
        printf '%s' "$1"
    fi
}

mkdir -p "$out"
out="$(cd "$out" && pwd)"
source_dir="$out/installer-source"
rm -rf "$source_dir"
mkdir -p "$source_dir"

# 1. The folder, exactly as the updater would install it (signature and every file checked).
php "$here/make-package.php" extract "$(winpath "$zip")" "$(winpath "$public_key")" "$(winpath "$source_dir/staging")" > /dev/null ||
    die "the package could not be unpacked; it is not a package signed with that key."
launcher="$source_dir/staging/launcher.ps1"
[ -f "$launcher" ] || die "the package holds no launcher.ps1; it is not a Windows package."
data_folder="$(sed -n "s/^\$AppDirName = '\([^']*\)'.*/\1/p" "$launcher" | head -n 1)"
[[ $data_folder =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || die "the package's launcher names no data folder."

# 2. installer.iss, beside the folder. Its paths are relative to it, so it compiles wherever it is.
sed_text() {
    printf '%s' "$1" | sed -e 's/[|&\\]/\\&/g'
}
iss="$source_dir/installer.iss"
sed \
    -e "s|{{APP_NAME}}|$(sed_text "$product_name")|g" \
    -e "s|{{APP_ID}}|$product_id|g" \
    -e "s|{{APP_DIR_NAME}}|$data_folder|g" \
    -e "s|{{APP_SUMMARY}}|$(sed_text "$product_summary")|g" \
    -e "s|{{DATA_NOUN}}|$(sed_text "$product_data_noun")|g" \
    -e "s|{{BINARY_NAME}}|frankenphp|g" \
    -e "s|{{VERSION}}|$version|g" \
    -e "s|{{PUBLISHER}}|$(sed_text "${PACKAGE_PUBLISHER:-$product_name contributors}")|g" \
    -e "s|{{PROJECT_URL}}|$(sed_text "${PACKAGE_PROJECT_URL:-}")|g" \
    -e "s|{{SUPPORT_URL}}|$(sed_text "${PACKAGE_SUPPORT_URL:-}")|g" \
    -e "s|{{STAGING_DIR}}|staging|g" \
    -e "s|{{OUTPUT_DIR}}|..|g" \
    -e 's|{{LICENSE_FILE}}|staging\\LICENSE|g' \
    -e "s|{{ICON_FILE}}|staging\\\\$product_id.ico|g" \
    -e "s|{{SIGN_TOOL_NAME}}|signtool|g" \
    "$desktop/windows/installer.iss.template" |
    sed -e '/^AppPublisherURL=$/d' -e '/^AppSupportURL=$/d' -e 's/\r$//' -e 's/$/\r/' > "$iss"
if grep -q '{{' "$iss"; then
    die "placeholders are left in $iss"
fi
# The app's icon is in the program folder (package.sh copies it there from the product's icons). A product
# without icons gets Inno Setup's own icon for the installer, and the program's for the shortcuts.
icon="app's own icon"
if [ ! -f "$source_dir/staging/$product_id.ico" ]; then
    sed -i -e '/^SetupIconFile=/d' -e "s/{app}\\\\$product_id\\.ico/{app}\\\\frankenphp.exe/g" "$iss"
    icon="no icon of the product's own"
fi
echo "Rendered $iss (version $version, data folder $data_folder, $icon)."

if [ "$render_only" = yes ]; then
    exit 0
fi

# 3. Compile.
iscc="${ISCC:-}"
if [ -n "$iscc" ] && command -v cygpath > /dev/null 2>&1; then
    iscc="$(cygpath -u "$iscc")"
fi
if [ -z "$iscc" ]; then
    iscc="$(command -v iscc 2> /dev/null || command -v ISCC.exe 2> /dev/null || true)"
fi
if [ -z "$iscc" ] && [ -n "${ProgramFiles:-}" ]; then
    for candidate in "$(cygpath -u "${ProgramFiles} (x86)" 2> /dev/null)/Inno Setup 6/ISCC.exe" "$(cygpath -u "$ProgramFiles" 2> /dev/null)/Inno Setup 6/ISCC.exe"; do
        [ ! -f "$candidate" ] || { iscc="$candidate"; break; }
    done
fi
[ -n "$iscc" ] && [ -f "$iscc" ] || die "Inno Setup's compiler (ISCC.exe) was not found; set ISCC to its path."
setup="$out/$product_id-$version-windows-x86_64-setup.exe"
rm -f "$setup"
# Git Bash would turn "/Q" into a path; MSYS_NO_PATHCONV keeps it as it is.
MSYS_NO_PATHCONV=1 "$iscc" /Q "$(winpath "$iss")" || die "Inno Setup did not compile $iss."
[ -f "$setup" ] || die "Inno Setup did not write $setup."
rm -rf "$source_dir"
echo "Built $setup ($(wc -c < "$setup" | tr -d ' ') bytes; not signed)."
