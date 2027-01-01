#!/usr/bin/env bash
#
# aur-trial.sh - the AUR package trial, in an Arch Linux container: the recipe
# (PKGBUILD) built with makepkg, the package installed with pacman, the app started
# from it by an ordinary user, set up, and the package removed with that user's data
# kept. NOTHING IS UPLOADED TO THE AUR.
#
# Status: built; run on GitHub (October 2026). The manually started workflow
# .github/workflows/desktop-trial.yml runs it (the "aur" job, in the archlinux
# container), with the folder tarball-trial.sh's build step makes: the PKGBUILD, the
# .install file, the tarball, the newer version's ZIP, product.env (the product's
# names), smoke.sh, install-lib.sh and this script. It needs no checkout and no PHP.
#
# Usage (as root, in a throwaway container):
#     bash aur-trial.sh <recipe folder>
#
# In order (each check prints PASS: or FAIL:):
#   1. makepkg builds the package as an ordinary user, and writes .SRCINFO; namcap's
#      notes on the recipe and the package are printed (not judged);
#   2. pacman installs it: the program folder in /opt, the two commands, the user
#      service pointed at /opt, the menu entry and its icons (in /usr/share/icons/hicolor,
#      named by the app id), the license and the Omarchy helper, and pacman's own check
#      of the installed files passes;
#   3. an ordinary user starts the app with the command on the PATH, as the user
#      service would (the container has no systemd to run it): it answers on
#      127.0.0.1 only, its data folder is in that user's home and private, setup and
#      sign-in pass the smoke test, and nothing was written into /opt (pacman's check
#      again);
#   4. the app's own updater refuses to replace /opt (only root can write there) and
#      changes nothing;
#   5. pacman removes the package: everything under /opt and /usr (the icons too) is gone, and the
#      user's data folder is kept.

set -euo pipefail

recipe="$(cd "${1:-.}" && pwd)"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

[ "$(id -u)" = 0 ] || { echo "ERROR: run it as root, in a throwaway container." >&2; exit 2; }
[ -f "$recipe/PKGBUILD" ] && [ -f "$recipe/product.env" ] || { echo "ERROR: $recipe holds no PKGBUILD and product.env." >&2; exit 2; }

# shellcheck source=/dev/null
. "$recipe/product.env"
# shellcheck source=install-lib.sh
. "$here/install-lib.sh"

app_id="$product_id"
package="$app_id-bin"
port="$product_port"
base="http://127.0.0.1:$port"
person=trialperson
work="$recipe/trial"
mkdir -p "$work/logs"

it_ci_only
it_begin "AUR package trial (Arch Linux container)" "$work"

person_home="/home/$person"
data="$person_home/.local/share/$product_data_folder"

as_person() {
    runuser -u "$person" -- env HOME="$person_home" "$@"
}

stop_app() {
    local pid
    pid="$(head -n 1 "$data/server.pid" 2> /dev/null | tr -cd '0-9' || true)"
    [ -n "$pid" ] || return 0
    kill "$pid" 2> /dev/null || true
    for _ in $(seq 1 30); do
        kill -0 "$pid" 2> /dev/null || return 0
        sleep 0.5
    done
    kill -9 "$pid" 2> /dev/null || true
}

on_finish() {
    stop_app
    cp -f "$data"/logs/*.log "$data"/storage/logs/*.log "$work/logs/" 2> /dev/null || true
    it_secret_free "$work"/logs/*.log
}
it_on_finish on_finish

loopback_only() {
    local addresses
    addresses="$(ss -ltnH "sport = :$port" 2> /dev/null | awk '{ print $4 }')"
    [ -n "$addresses" ] && ! printf '%s\n' "$addresses" | grep -vq '^127\.0\.0\.1:'
}

package_files_intact() {
    pacman -Qkk "$package" > "$work/logs/pacman-check.log" 2>&1
}

nothing_left() {
    [ ! -e "/opt/$app_id" ] && [ ! -e "/usr/bin/$app_id-run" ] && [ ! -e "/usr/bin/$app_id-launch" ] &&
        [ ! -e "/usr/lib/systemd/user/$app_id.service" ] && [ ! -e "/usr/share/applications/$app_id.desktop" ] &&
        [ ! -e "/usr/share/applications/$app_id-reset-password.desktop" ] &&
        it_no_icons_in /usr/share/icons/hicolor "$app_id" && ! pacman -Q "$package" > /dev/null 2>&1
}

# Every icon of the app in /usr/share/icons/hicolor belongs to the package.
icons_owned() {
    local icon
    for icon in /usr/share/icons/hicolor/*/apps/"$app_id".png /usr/share/icons/hicolor/scalable/apps/"$app_id".svg; do
        [ "$(pacman -Qqo "$icon" 2> /dev/null)" = "$package" ] || return 1
    done
}

# 1. makepkg, as an ordinary user (it refuses to run as root).
id builder > /dev/null 2>&1 || useradd --create-home builder
id "$person" > /dev/null 2>&1 || useradd --create-home "$person"
printf 'builder ALL=(ALL) NOPASSWD: /usr/bin/pacman\n' > /etc/sudoers.d/builder
chmod 440 /etc/sudoers.d/builder
chown -R builder: "$recipe"
if (cd "$recipe" && runuser -u builder -- makepkg --syncdeps --noconfirm --cleanbuild) > "$work/logs/makepkg.log" 2>&1; then
    it_pass "makepkg builds the package from the recipe and the tarball"
else
    tail -n 40 "$work/logs/makepkg.log"
    it_stop_here "makepkg builds the package"
fi
built="$(find "$recipe" -maxdepth 1 -name "$package-*.pkg.tar.zst" -print -quit)"
it_check "the package file is there ($(basename "${built:-none}"))" test -n "$built"
(cd "$recipe" && runuser -u builder -- makepkg --printsrcinfo > .SRCINFO) && it_pass "makepkg --printsrcinfo writes .SRCINFO (kept for the AUR, not uploaded)" ||
    it_fail "makepkg --printsrcinfo writes .SRCINFO"
it_row "Package" "$(basename "${built:-none}"), $(du -h "${built:-/dev/null}" 2> /dev/null | cut -f1)"
if pacman -Sy --noconfirm --needed namcap > "$work/logs/namcap-install.log" 2>&1; then
    { namcap "$recipe/PKGBUILD"; namcap "$built"; } > "$work/logs/namcap.log" 2>&1 || true
    echo "namcap's notes (not judged):"
    cat "$work/logs/namcap.log"
    it_row "namcap" "$(grep -c . "$work/logs/namcap.log" || true) notes, in namcap.log (not judged)"
fi

# 2. pacman installs it.
if pacman -U --noconfirm "$built" > "$work/logs/pacman-install.log" 2>&1; then
    it_pass "pacman installs the package"
    cat "$work/logs/pacman-install.log"
else
    cat "$work/logs/pacman-install.log"
    it_stop_here "pacman installs the package"
fi
it_check "the program folder is in /opt/$app_id, with its runner, launcher and signed list" \
    test -x "/opt/$app_id/$app_id-run" -a -x "/opt/$app_id/$app_id-launch" -a -x "/opt/$app_id/frankenphp" -a -f "/opt/$app_id/anvil-update.json"
it_check "the commands $app_id-run and $app_id-launch are on the PATH" test -x "/usr/bin/$app_id-run" -a -x "/usr/bin/$app_id-launch"
it_check "the user service runs /opt/$app_id/$app_id-run" grep -qx "ExecStart=/opt/$app_id/$app_id-run" "/usr/lib/systemd/user/$app_id.service"
it_check "the menu entry runs $app_id-launch" grep -qx "Exec=$app_id-launch" "/usr/share/applications/$app_id.desktop"
it_check "the menu entry \"reset my password\" runs $app_id-launch with --reset-password" \
    grep -qx "Exec=$app_id-launch --reset-password" "/usr/share/applications/$app_id-reset-password.desktop"
if [ -n "${product_icon_folder:-}" ]; then
    it_check "the menu entry's icon is Icon=$app_id" grep -qx "Icon=$app_id" "/usr/share/applications/$app_id.desktop"
    it_check "the icons are in /usr/share/icons/hicolor, named $app_id: a PNG at each of the theme's sizes, and the SVG" \
        it_icons_in /usr/share/icons/hicolor "$app_id"
    it_check "pacman knows the icons as the package's own" icons_owned
fi
it_check "the license and the Omarchy helper are installed" \
    test -f "/usr/share/licenses/$package/LICENSE" -a -x "/usr/share/$app_id/install-omarchy.sh"
it_check "the program folder belongs to root and cannot be written by others" \
    test "$(stat -c '%U %a' "/opt/$app_id")" = "root 755"
it_check "pacman's check of every installed file passes" package_files_intact
if command -v systemd-analyze > /dev/null 2>&1; then
    if systemd-analyze verify "/usr/lib/systemd/user/$app_id.service" > "$work/logs/systemd-analyze.log" 2>&1; then
        it_row "systemd-analyze verify (the container runs no systemd; not judged)" "accepted"
    else
        it_row "systemd-analyze verify (the container runs no systemd; not judged)" "$(tail -n 1 "$work/logs/systemd-analyze.log")"
    fi
fi

# 3. An ordinary user starts it with the command on the PATH, as the user service would.
(as_person setsid "/usr/bin/$app_id-run" < /dev/null > "$work/logs/runner.log" 2>&1 &)
if took="$(it_wait_up "$base" 180)"; then
    it_pass "the app started by an ordinary user from /opt answers ($took s)"
    it_row "First start" "$took s"
else
    tail -n 30 "$work/logs/runner.log" || true
    [ ! -f "$data/logs/launcher.log" ] || tail -n 30 "$data/logs/launcher.log"
    it_stop_here "the app started by an ordinary user from /opt answers"
fi
it_check "it listens on 127.0.0.1 only" loopback_only
it_check "its data folder is in that user's home, private to them" test "$(stat -c '%U %a' "$data")" = "$person 700"
mkdir -p "$work/secrets"
chown "$person" "$work/secrets"
chmod 700 "$work/secrets"
if as_person bash -c 'set -a; . "$1"; set +a; SMOKE_OWNER_PASSWORD_FILE="$2" exec bash "$3" "$4" "$5"' _ \
    "$recipe/product.env" "$work/secrets/owner-password" "$here/smoke.sh" "$base" "$data" > "$work/logs/smoke.log" 2>&1; then
    it_pass "setup and sign-in pass the smoke test ($(grep -c '^PASS:' "$work/logs/smoke.log") checks)"
else
    grep '^FAIL:' "$work/logs/smoke.log" || tail -n 20 "$work/logs/smoke.log"
    it_fail "setup and sign-in pass the smoke test"
fi
cp -f "$data/app.key" "$work/secrets/app.key" 2> /dev/null || true
it_secrets=("$work/secrets/app.key" "$work/secrets/owner-password")
it_check "running the app wrote nothing into /opt (pacman's check again)" package_files_intact

# 4. The app's own updater leaves /opt alone.
newer="$(find "$recipe" -maxdepth 1 -name "$app_id-*-linux-x86_64.zip" -print -quit)"
if [ -n "$newer" ]; then
    as_person "/usr/bin/$app_id-run" --artisan anvil:backup:key > "$work/logs/backup-key.log" 2>&1 || true
    cp -f "$data/backup.key" "$work/secrets/backup.key" 2> /dev/null || true
    it_secrets+=("$work/secrets/backup.key")
    chmod 644 "$newer"
    code=0
    as_person "/usr/bin/$app_id-run" --update "$newer" > "$work/logs/update-refused.log" 2>&1 || code=$?
    if [ "$code" -ne 0 ] && grep -q 'cannot be written to' "$work/logs/update-refused.log" && package_files_intact &&
        [ ! -e "/opt/$app_id.next" ]; then
        it_pass "the app's own updater refuses to replace /opt (only root can write there), and changes nothing"
    else
        tail -n 10 "$work/logs/update-refused.log"
        it_fail "the app's own updater refuses to replace /opt, and changes nothing (exit code $code)"
    fi
fi

# 5. pacman removes it; the user's data stays.
stop_app
if pacman -R --noconfirm "$package" > "$work/logs/pacman-remove.log" 2>&1; then
    it_pass "pacman removes the package"
    cat "$work/logs/pacman-remove.log"
else
    cat "$work/logs/pacman-remove.log"
    it_fail "pacman removes the package"
fi
it_check "nothing of it is left under /opt and /usr" nothing_left
it_check "the user's data folder is kept: the database, install.json and the key" \
    test -s "$data/database.sqlite" -a -s "$data/install.json" -a -s "$data/app.key"

it_finish
