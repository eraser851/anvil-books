#!/usr/bin/env bash
#
# tarball-trial.sh - the Linux tarball trial: the tarball installed for one user
# with its systemd user service and menu entry, started as the menu entry starts
# it, set up, updated under the service, uninstalled with the data kept, installed
# again over that data, and uninstalled with the data deleted. Also the Omarchy
# keybinding helper, against a stand-in for Omarchy's folders, and the AUR recipe
# for the AUR trial (aur-trial.sh), which runs in an Arch Linux container.
#
# Status: built; run on GitHub (October 2026). The manually started workflow
# .github/workflows/desktop-trial.yml runs it (the "tarball" job). It
# publishes nothing, and signs only with a throwaway key made for the run.
#
# Usage:    bash packages/platform/desktop/trial/tarball-trial.sh <step>
#
#   build PROGRAM  builds the packages the trial installs, with PROGRAM (the official
#                  FrankenPHP program for Linux) and a throwaway key: version A's ZIP
#                  and tarball, version B's ZIP and tarball, SHA256SUMS, and the AUR
#                  recipe for A's tarball (package/aur.sh) with the product's names
#                  (product.env), for the AUR trial. Run it from a checkout after
#                  "composer install --no-dev --optimize-autoloader" and "npm ci &&
#                  npm run build".
#   run            the trial itself (below). It installs the REAL product for the
#                  user it runs as, in that user's home folder, so it runs only in CI
#                  (CI=true) or with TRIAL_ALLOW_INSTALL=1, and only for a user who has
#                  no install of it and no data folder of it.
#
# The run, in order (each check prints PASS: or FAIL:):
#   1. A's tarball unpacks into one folder, with the scripts runnable, and its
#      program folder is exactly the ZIP's (the signed list, the same manifest); its
#      icons are in icons/hicolor, named by the app id;
#   2. install.sh, run without a terminal: the program folder in ~/.local/opt, the
#      user service with the folder's real path, the menu entry (with product.json's
#      menu words, and Icon=<id>), the icons in ~/.local/share/icons/hicolor, the
#      uninstaller; "start when I sign in" is off and nothing is running;
#   3. the menu entry's command, with a stand-in browser: it starts the service, waits
#      for the app and opens /install; the setup code is not in the address, not in
#      what the browser was started with and on no process's command line; the
#      launcher's one-time file (setup-open.txt, mode 600) lets the first browser on
#      this computer into setup and is used up, and the next one is asked for the
#      code; the server runs as the service, listens on 127.0.0.1 only, and its
#      scheduler runs in the service's control group;
#   4. setup through smoke.sh, then the menu entry opens the home page, and the one for a
#      forgotten password the page that resets it, once, with the app stopped and with it
#      running, and not while another account's program holds the app's port;
#   5. a backup key and a backup, and the update to B through Settings > Updates,
#      under the service: the helper runs as a systemd unit of its own, the service
#      comes back with B, the data, the keys and the sign-in are kept;
#   6. A's install.sh over B is refused; B's install.sh repairs B, and turns "start
#      when I sign in" on and off again;
#   7. install-omarchy.sh: refuses keys already bound, adds one marked keybinding (once,
#      however often it runs), and removes it again;
#   8. the uninstaller, without --delete-data: the service, the menu entry, its icons,
#      the keybinding, the program and its copies are gone, the app is stopped, and the
#      data folder is kept whole;
#   9. B installed again over the kept data: the app opens straight to the sign-in,
#      and the owner signs in;
#  10. the uninstaller with --delete-data: the data folder is gone too.
# The logs (never the data folder) are kept in <trial dir>/logs, searched for the
# keys and the owner's password first.
#
# Environment: TRIAL_DIR (default: $RUNNER_TEMP/anvil-tarball-trial, or
# /tmp/anvil-tarball-trial), TRIAL_ALLOW_DEV=1 (build with development packages).

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../../../.." && pwd)"
desktop="$(cd "$here/.." && pwd)"

# shellcheck source=../product.sh
. "$desktop/product.sh"
# shellcheck source=install-lib.sh
. "$here/install-lib.sh"

work="${TRIAL_DIR:-${RUNNER_TEMP:-/tmp}/anvil-tarball-trial}"
packages="$work/packages"
version_a='0.4.0-trial.1'
version_b='0.4.0-trial.2'

die() {
    echo "ERROR: $*" >&2
    exit 1
}

product_load "$repo" || die "the product's names could not be read from product.json."
app_id="$product_id"
service="$app_id.service"
port="$product_port"
base="http://127.0.0.1:$port"
public_key="$packages/trial-public.key"

step_build() {
    local program="${1:-}"
    [ -f "$program" ] || die "usage: tarball-trial.sh build <the FrankenPHP program for Linux>"
    rm -rf "$work"
    mkdir -p "$packages" "$work/keys" "$work/aur"
    chmod 700 "$work/keys"
    php "$desktop/package/make-package.php" key "$work/keys/trial-signing.key" "$public_key" > /dev/null
    local v
    for v in "$version_a" "$version_b"; do
        PACKAGE_SIGNING_KEY="$work/keys/trial-signing.key" PACKAGE_TARBALL=1 PACKAGE_ALLOW_DEV="${TRIAL_ALLOW_DEV:-0}" \
            bash "$desktop/package/package.sh" linux "$v" "$program" "$packages"
    done
    rm -rf "$work/keys"
    bash "$desktop/package/aur.sh" "$packages/$app_id-$version_a-linux-x86_64.tar.gz" "$work/aur"
    php "$desktop/product.php" "$repo/product.json" > "$work/aur/product.env"
    # The AUR trial also tries the app's own updater on the package, with the newer version's ZIP.
    cp "$here/smoke.sh" "$here/install-lib.sh" "$here/aur-trial.sh" "$packages/$app_id-$version_b-linux-x86_64.zip" "$work/aur/"
    (cd "$packages" && sha256sum --check --strict SHA256SUMS)
    echo "Built the packages for the tarball trial in $packages, and the AUR recipe in $work/aur."
}

# ---- the run -------------------------------------------------------------------------------

record_state() {
    sed -n 's/.*"state": *"\([^"]*\)".*/\1/p' "$data/update/update.json" 2> /dev/null | head -n 1
}

release_of() {
    sed -n 's/.*"version" *: *"\([^"]*\)".*/\1/p' "$1" 2> /dev/null | head -n 1 | tr -d '\r'
}

# Every address something listens on at the app's port is the loopback address.
loopback_only() {
    local addresses
    addresses="$(ss -ltnH "sport = :$port" 2> /dev/null | awk '{ print $4 }')"
    [ -n "$addresses" ] && ! printf '%s\n' "$addresses" | grep -vq '^127\.0\.0\.1:'
}

port_free() {
    local tries
    for tries in $(seq 1 60); do
        [ -n "$(ss -ltnH "sport = :$port" 2> /dev/null)" ] || return 0
        sleep 0.5
    done
    return 1
}

unit_known() {
    systemctl --user cat "$service" > /dev/null 2>&1
}

# The checks below read step_run's own variables (opt, unit, bindings and the rest).
nothing_started() {
    ! systemctl --user is-enabled --quiet "$service" && ! systemctl --user is-active --quiet "$service" && [ ! -e "$data" ]
}

service_runs_version() {
    systemctl --user is-active --quiet "$service" && [ "$(release_of "$opt/app/RELEASE.json")" = "$1" ]
}

refused_and_kept() {
    [ "$1" = 1 ] && [ "$(release_of "$opt/app/RELEASE.json")" = "$2" ]
}

bindings_unchanged() {
    cmp -s "$bindings" "$work/bindings-before"
}

refused_binding() {
    [ "$1" = 1 ] && bindings_unchanged
}

one_binding_added() {
    [ "$(grep -c "^# >>> $app_id keybinding" "$bindings")" = 1 ] &&
        grep -qF "\"$opt/$app_id-launch\"" "$bindings" &&
        grep -qF 'bindd = SUPER, RETURN' "$bindings"
}

service_gone() {
    ! systemctl --user is-active --quiet "$service" && [ ! -e "$unit" ] && ! unit_known
}

data_kept() {
    [ -s "$data/database.sqlite" ] && [ -s "$data/install.json" ] && ls "$data"/backups/* > /dev/null 2>&1
}

process_gone() {
    ! kill -0 "$1" 2> /dev/null
}

# Every icon in an unpacked tarball's icons/hicolor is in the user's icon theme, as the tarball holds it.
icons_installed() {
    local tree="$1" icon
    it_icons_in "$XDG_DATA_HOME/icons/hicolor" "$app_id" || return 1
    while IFS= read -r icon; do
        cmp -s "$tree/icons/hicolor/$icon" "$XDG_DATA_HOME/icons/hicolor/$icon" || {
            echo "not installed as the tarball holds it: $icon" >&2
            return 1
        }
    done < <(cd "$tree/icons/hicolor" && find . -type f | sed 's|^\./||')
}

# The menu entry's GenericName, Categories and Keywords are product.json's desktop.menu (a line left out
# when its words are).
menu_words() {
    local key value
    for key in GenericName Categories Keywords; do
        case "$key" in
            GenericName) value="$product_menu_generic_name" ;;
            Categories) value="$product_menu_categories" ;;
            Keywords) value="$product_menu_keywords" ;;
        esac
        if [ -n "$value" ]; then
            grep -qxF "$key=$value" "$1" || return 1
        else
            ! grep -q "^$key=" "$1" || return 1
        fi
    done
}

# Runs the menu entry's command as the desktop would (its Exec line, a quoted path), with a stand-in
# browser that records what it was asked to open.
open_from_menu() {
    local entry="$1" exec_line
    exec_line="$(sed -n 's/^Exec=//p' "$entry" | head -n 1)"
    [ -n "$exec_line" ] || return 1
    rm -f "$work/browser-args"
    eval "set -- $exec_line"
    # (Counted here: a counter in the redirection would count in the child process only.)
    launches=$((launches + 1))
    ANVIL_BROWSER="$work/browser-stub" timeout 300 "$@" > "$work/logs/launch-$launches.log" 2>&1
}

opened() {
    head -n 1 "$work/browser-args" 2> /dev/null || true
}

# The setup code does not appear in a file. The code is read by grep from its own file
# (-f), so it is not on grep's command line either.
code_not_in() {
    [ -s "$data/setup-code.txt" ] && [ -f "$1" ] && ! grep -qF -f "$data/setup-code.txt" "$1"
}

one_time_file_is_private() {
    [ -f "$data/setup-open.txt" ] && [ ! -L "$data/setup-open.txt" ] && [ "$(stat -c %a "$data/setup-open.txt")" = 600 ]
}

# The local page the menu entry "reset my password" leaves, with a one-time pass in it: for its owner only. The pass
# goes into a file of the trial's own, as the form the page sends, so it is on no command line.
reset_pass_is_private() {
    [ -s "$data/password-reset.html" ] && [ ! -L "$data/password-reset.html" ] && [ "$(stat -c %a "$data/password-reset.html")" = 600 ] &&
        (
            umask 077
            sed -n 's/.*name="pass" value="\([0-9a-f]\{64\}\)".*/\1/p' "$data/password-reset.html" > "$work/secrets/reset-pass"
            printf 'pass=%s' "$(cat "$work/secrets/reset-pass")" > "$work/secrets/reset-form"
        ) && [ -s "$work/secrets/reset-pass" ]
}

# It is in no file named here (grep reads it from its own file, so it is on no command line).
reset_pass_not_in() {
    local file
    for file in "$@"; do
        [ ! -f "$file" ] || ! grep -qF -f "$work/secrets/reset-pass" "$file" || return 1
    done
}

# One request for the reset page, as "<status>": reset_page COOKIES OUTPUT [more for curl].
reset_page() {
    curl --silent --max-time 20 --cookie "$1" --cookie-jar "$1" --output "$2" --write-out '%{http_code}' "${@:3}"
}

# Asking for the page gives nobody anything, before or after: only who has read the file can open it, once.
# (No password is set here: the trial goes on with the owner's.)
reset_page_opens_once() {
    [ "$(reset_page "$work/secrets/jar-other" "$work/reset-0.html" "$base/password/reset")" = 403 ] && [ -s "$data/password-reset.html" ] &&
        [ "$(reset_page "$work/secrets/jar-window" "$work/reset-1.html" --location --data "@$work/secrets/reset-form" "$base/password/reset/open")" = 200 ] &&
        grep -q 'Set the new password' "$work/reset-1.html" && [ ! -e "$data/password-reset.html" ] &&
        [ "$(reset_page "$work/secrets/jar-other" "$work/reset-2.html" --data "@$work/secrets/reset-form" "$base/password/reset/open")" = 403 ] &&
        [ "$(reset_page "$work/secrets/jar-other" "$work/reset-3.html" "$base/password/reset")" = 403 ] &&
        ! grep -q 'Set the new password' "$work/reset-0.html" "$work/reset-2.html" "$work/reset-3.html"
}

# A browser that is a snap: the launcher opens nothing, leaves no pass and says what to run.
reset_refuses_a_boxed_browser() {
    mkdir -p "$work/snap-browser" &&
        printf '#!/bin/sh\nexec /snap/bin/some-browser "$@"\n' > "$work/snap-browser/boxed" && chmod 700 "$work/snap-browser/boxed" || return 1
    ! ANVIL_BROWSER="$work/snap-browser/boxed" "$opt/$app_id-launch" --reset-password > "$work/logs/reset-boxed.log" 2>&1 &&
        grep -qF -- '--artisan anvil:password:reset' "$work/logs/reset-boxed.log" && [ ! -e "$data/password-reset.html" ]
}

# Nor while an update is at work.
reset_refuses_during_an_update() {
    local answer=0
    mkdir -p "$data/update" && : > "$data/update/applying" || return 1
    "$opt/$app_id-launch" --reset-password > "$work/logs/reset-update.log" 2>&1 && answer=1
    rm -f "$data/update/applying"
    [ "$answer" = 0 ] && grep -qF 'an update is being installed right now' "$work/logs/reset-update.log" && [ ! -e "$data/password-reset.html" ]
}

# The app's port held by a program of another account, which answers as the app's health page does: no pass, and
# nothing opens. (Another account is what sudo gives; the program is python3's small web server.)
reset_refuses_a_foreign_listener() {
    local answer=0 other folder
    # In /tmp: the trial's own folder may be in a home folder that no other account can enter.
    folder="$(mktemp -d /tmp/port-trial.XXXXXX)" && printf 'ok\n' > "$folder/up" && chmod 755 "$folder" && chmod 644 "$folder/up" || return 1
    systemctl --user stop "$service" && port_free || return 1
    sudo -n -u nobody python3 -m http.server "$port" --bind 127.0.0.1 --directory "$folder" > "$work/logs/squat.log" 2>&1 &
    other=$!
    it_wait_up "$base" 20 > /dev/null || { answer=1; echo "the other account's program did not start"; }
    rm -f "$work/browser-args"
    if ANVIL_BROWSER="$work/browser-stub" timeout 300 "$opt/$app_id-launch" --reset-password > "$work/logs/reset-squat.log" 2>&1; then
        answer=1
    fi
    sudo -n pkill -u nobody -f "http.server $port" || true
    wait "$other" 2> /dev/null || true
    rm -rf "$folder"
    systemctl --user stop "$service" || true
    port_free || answer=1
    [ "$answer" = 0 ] && grep -qF "another program is using the app's port" "$work/logs/reset-squat.log" &&
        [ ! -e "$data/password-reset.html" ] && [ ! -e "$work/browser-args" ]
}

# A browser with no cookies asks for /install: where it is sent, as "<status> <address>".
install_answer() {
    curl --silent --max-time 10 --output /dev/null --write-out '%{http_code} %{redirect_url}' "$base/install" 2> /dev/null || true
}

opens_setup_once() {
    [ "$(install_answer)" = "302 $base/install/database" ] && [ ! -e "$data/setup-open.txt" ]
}

asks_for_the_code() {
    [ "$(install_answer)" = "200 " ]
}

scheduler_pid() {
    sed -n 's/.*"pid": *\([0-9][0-9]*\).*/\1/p' "$data/scheduler.json" 2> /dev/null | head -n 1 || true
}

wait_scheduler() {
    local tries pid
    for tries in $(seq 1 120); do
        pid="$(scheduler_pid)"
        if [ -n "$pid" ] && kill -0 "$pid" 2> /dev/null; then
            printf '%s' "$pid"
            return 0
        fi
        sleep 0.5
    done
    return 1
}

keep_secrets() {
    mkdir -p "$work/secrets"
    chmod 700 "$work/secrets"
    local name
    for name in app.key backup.key; do
        [ ! -f "$data/$name" ] || cp -f "$data/$name" "$work/secrets/$name"
    done
    chmod 600 "$work/secrets"/* 2> /dev/null || true
    it_secrets=("$work/secrets/app.key" "$work/secrets/backup.key" "$work/secrets/owner-password")
}

collect_logs() {
    mkdir -p "$work/logs/app"
    cp -f "$data"/logs/*.log "$work/logs/app/" 2> /dev/null || true
    cp -f "$data"/storage/logs/*.log "$work/logs/app/" 2> /dev/null || true
    cp -f "$data"/update/update.json "$work/logs/app/" 2> /dev/null || true
    journalctl --user --no-pager -u "$service" > "$work/logs/journal-service.log" 2> /dev/null || true
    journalctl --user --no-pager -u "$app_id-update-*" > "$work/logs/journal-update-helper.log" 2> /dev/null || true
    it_secret_free "$work"/logs/*.log "$work"/logs/app/*
}

on_finish() {
    collect_logs
    systemctl --user disable --now "$service" > /dev/null 2>&1 || true
}

step_run() {
    it_ci_only
    mkdir -p "$work/logs"
    it_begin "Linux tarball trial" "$work"
    it_on_finish on_finish
    launches=0

    local tarball_a="$packages/$app_id-$version_a-linux-x86_64.tar.gz" tarball_b="$packages/$app_id-$version_b-linux-x86_64.tar.gz"
    local zip_b="$packages/$app_id-$version_b-linux-x86_64.zip"
    [ -f "$tarball_a" ] && [ -f "$tarball_b" ] && [ -f "$zip_b" ] || it_stop_here "the packages were built (run the build step first)"

    # 0. systemd's user service manager, as a desktop session has it. A runner has no session, so lingering
    # starts the manager for the user; XDG_RUNTIME_DIR is where systemctl finds it.
    export XDG_RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"
    if ! systemctl --user show-environment > /dev/null 2>&1 && sudo -n true 2> /dev/null; then
        sudo -n loginctl enable-linger "$(id -un)" || true
        for _ in $(seq 1 30); do
            systemctl --user show-environment > /dev/null 2>&1 && break
            sleep 1
        done
    fi
    systemctl --user show-environment > /dev/null 2>&1 || it_stop_here "systemd's user service manager answers (systemctl --user)"
    it_pass "systemd's user service manager answers ($(systemctl --version | head -n 1))"

    # The folders as the service sees them: the manager's own XDG folders, or the defaults.
    local manager_data manager_config
    manager_data="$(systemctl --user show-environment | sed -n 's/^XDG_DATA_HOME=//p')"
    manager_config="$(systemctl --user show-environment | sed -n 's/^XDG_CONFIG_HOME=//p')"
    export XDG_DATA_HOME="${manager_data:-$HOME/.local/share}"
    export XDG_CONFIG_HOME="${manager_config:-$HOME/.config}"
    data="$XDG_DATA_HOME/$product_data_folder"
    local opt="$HOME/.local/opt/$app_id" unit="$XDG_CONFIG_HOME/systemd/user/$service"
    local reset_menu="$XDG_DATA_HOME/applications/$app_id-reset-password.desktop"
    local menu="$XDG_DATA_HOME/applications/$app_id.desktop" uninstaller="$HOME/.local/opt/$app_id-uninstall.sh"
    [ ! -e "$opt" ] && [ ! -e "$data" ] && ! unit_known || it_stop_here "the account has no install of $product_name and no data folder of it"

    printf '#!/bin/sh\nprintf "%%s\\n" "$@" > "%s"\n' "$work/browser-args" > "$work/browser-stub"
    chmod 755 "$work/browser-stub"

    # 1. A's tarball, unpacked as a person would.
    local unpacked_a="$work/unpacked-a" top
    rm -rf "$unpacked_a"
    mkdir -p "$unpacked_a"
    tar -xzf "$tarball_a" -C "$unpacked_a" || it_stop_here "A's tarball unpacks with tar"
    top="$(ls -A "$unpacked_a")"
    it_check "A's tarball holds one folder, $app_id-$version_a-linux-x86_64" test "$top" = "$app_id-$version_a-linux-x86_64"
    local tree_a="$unpacked_a/$top"
    it_check "its install.sh, uninstall.sh and install-omarchy.sh are runnable, beside the service and INSTALL.txt" \
        test -x "$tree_a/install.sh" -a -x "$tree_a/uninstall.sh" -a -x "$tree_a/install-omarchy.sh" -a -f "$tree_a/$service" -a -f "$tree_a/INSTALL.txt"
    if [ -n "$product_icon_folder" ]; then
        it_check "its icons are in icons/hicolor, named $app_id: a PNG at each of the theme's sizes, and the SVG" \
            it_icons_in "$tree_a/icons/hicolor" "$app_id"
    fi
    if php "$desktop/package/make-package.php" verify-folder "$tree_a/$app_id" "$public_key" > "$work/logs/verify-tarball.log" 2>&1 &&
        unzip -p "$packages/$app_id-$version_a-linux-x86_64.zip" "$app_id/anvil-update.json" | cmp -s - "$tree_a/$app_id/anvil-update.json"; then
        it_pass "its program folder is exactly the ZIP's: every file as the signed list says, runnable where it should be"
    else
        cat "$work/logs/verify-tarball.log"
        it_fail "its program folder is exactly the ZIP's"
    fi

    # 2. install.sh, without a terminal: nothing is asked, and nothing starts.
    if (cd "$tree_a" && ./install.sh < /dev/null > "$work/logs/install-a.log" 2>&1); then
        it_pass "install.sh installs version $version_a without root and without a terminal"
    else
        cat "$work/logs/install-a.log"
        it_stop_here "install.sh installs version $version_a"
    fi
    it_check "the program folder in ~/.local/opt is exactly the package's" \
        php "$desktop/package/make-package.php" verify-folder "$opt" "$public_key"
    it_check "the user service is in ~/.config/systemd/user and runs the program folder's runner by its real path" \
        grep -qxF "ExecStart=\"$opt/$app_id-run\"" "$unit"
    it_check "systemd knows the service" unit_known
    if command -v systemd-analyze > /dev/null 2>&1; then
        if systemd-analyze --user verify "$unit" > "$work/logs/systemd-analyze.log" 2>&1; then
            it_pass "systemd-analyze --user verify accepts the service"
        else
            cat "$work/logs/systemd-analyze.log"
            it_fail "systemd-analyze --user verify accepts the service"
        fi
    fi
    it_check "the menu entry is in ~/.local/share/applications and runs the launcher by its real path" \
        grep -qxF "Exec=\"$opt/$app_id-launch\"" "$menu"
    it_check "the menu entry \"reset my password\" is beside it, and runs the same launcher with --reset-password" \
        grep -qxF "Exec=\"$opt/$app_id-launch\" --reset-password" "$reset_menu"
    it_check "it is called \"$product_name: reset my password\"" grep -qxF "Name=$product_name: reset my password" "$reset_menu"
    if command -v desktop-file-validate > /dev/null 2>&1; then
        it_check "desktop-file-validate accepts the menu entry" desktop-file-validate "$menu"
        it_check "desktop-file-validate accepts the menu entry for a forgotten password" desktop-file-validate "$reset_menu"
    fi
    it_check "the menu entry's generic name, categories and keywords are product.json's (desktop.menu)" menu_words "$menu"
    if [ -n "$product_icon_folder" ]; then
        it_check "the menu entry's icon is Icon=$app_id" grep -qx "Icon=$app_id" "$menu"
        it_check "install.sh put the icons in ~/.local/share/icons/hicolor, named $app_id, as the tarball holds them" \
            icons_installed "$tree_a"
    fi
    it_check "the uninstaller is kept as ~/.local/opt/$app_id-uninstall.sh" test -x "$uninstaller"
    it_check "\"start when I sign in\" is off, and nothing is running" nothing_started

    # 3. The menu entry, as the desktop runs it.
    local started took code_ok=no
    started="$(it_now)"
    if open_from_menu "$menu"; then
        took="$(awk -v a="$started" -v b="$(it_now)" 'BEGIN { printf "%.1f", b - a }')"
        it_pass "the menu entry's command starts the app and opens it ($took s)"
        it_row "First start from the menu entry" "$took s"
    else
        tail -n 20 "$work/logs/launch-$launches.log" || true
        [ ! -f "$data/logs/launcher.log" ] || tail -n 30 "$data/logs/launcher.log"
        it_stop_here "the menu entry's command starts the app"
    fi
    it_check "the app runs as the user service" systemctl --user is-active --quiet "$service"
    it_check "/up answers" curl --silent --fail --max-time 5 --output /dev/null "$base/up"
    it_check "it listens on 127.0.0.1 only" loopback_only
    local main_pid
    main_pid="$(systemctl --user show -p MainPID --value "$service")"
    it_check "the service's main process is the program folder's frankenphp" \
        test "$(readlink -f "/proc/$main_pid/exe" 2> /dev/null)" = "$(readlink -f "$opt/frankenphp")"
    # The setup code is in no address and on no command line: the launcher left a one-time
    # file instead, which the setup pages read once for a request from this computer.
    # (The code is only ever handed to grep and cmp as a file, never as an argument.)
    it_check "the window opened is /install, with nothing after it" test "$(opened)" = "--app=$base/install"
    it_check "the setup code is not in what the browser was started with" code_not_in "$work/browser-args"
    ps -eo args > "$work/logs/processes.txt" 2> /dev/null || true
    it_check "the setup code is on no command line of any running process" code_not_in "$work/logs/processes.txt"
    rm -f "$work/logs/processes.txt"
    it_check "the launcher left the one-time file setup-open.txt, readable by its owner only" one_time_file_is_private
    if cmp -s "$data/setup-code.txt" "$data/setup-open.txt"; then
        code_ok=yes
    fi
    it_check "the one-time file holds the setup code" test "$code_ok" = yes
    it_check "a first browser on this computer is let into setup, and the one-time file is used up" opens_setup_once
    it_check "the next browser is asked for the setup code" asks_for_the_code
    local scheduler
    if scheduler="$(wait_scheduler)"; then
        it_check "the scheduler runs, in the service's control group" grep -qF "$service" "/proc/$scheduler/cgroup"
    else
        it_fail "the scheduler runs, in the service's control group"
    fi

    # 4. Setup, then the menu entry opens the home page.
    mkdir -p "$work/secrets"
    chmod 700 "$work/secrets"
    if SMOKE_OWNER_PASSWORD_FILE="$work/secrets/owner-password" bash "$here/smoke.sh" "$base" "$data" > "$work/logs/smoke.log" 2>&1; then
        it_pass "setup and sign-in pass the smoke test ($(grep -c '^PASS:' "$work/logs/smoke.log") checks)"
    else
        grep '^FAIL:' "$work/logs/smoke.log" || tail -n 20 "$work/logs/smoke.log"
        it_stop_here "setup and sign-in pass the smoke test"
    fi
    open_from_menu "$menu" || true
    it_check "the menu entry now opens the app itself, not setup" test "$(opened)" = "--app=$base"

    # A forgotten password: the second entry leaves a one-time pass in a local page, and opens that.
    it_check "\"reset my password\" does nothing while an update is at work" reset_refuses_during_an_update
    it_check "with a browser that cannot open the local page it says what to run in a terminal" reset_refuses_a_boxed_browser
    if sudo -n -u nobody true 2> /dev/null && command -v python3 > /dev/null 2>&1; then
        it_check "another account's program on the app's port gets no pass, and nothing opens" reset_refuses_a_foreign_listener
    else
        echo "SKIP: a program of another account on the app's port (this needs sudo without a password, and python3)"
    fi
    # Once with the app stopped, so the launcher starts it, and once with the app running.
    systemctl --user stop "$service" && port_free || true
    open_from_menu "$reset_menu" || tail -n 5 "$work/logs/launch-$launches.log"
    it_check "\"reset my password\" starts the app when it is not running, and then opens the local page" \
        test "$(opened)" = "--app=file://$data/password-reset.html" -a -s "$data/password-reset.html"
    open_from_menu "$reset_menu" || true
    it_check "\"reset my password\" opens the local page, with nothing after it, when the app is running" test "$(opened)" = "--app=file://$data/password-reset.html"
    it_check "its one-time pass is readable by its owner only" reset_pass_is_private
    it_check "the pass is in no log and not in what the browser was started with" \
        reset_pass_not_in "$work/browser-args" "$work/logs/launch-$launches.log" "$data"/logs/*.log "$data"/storage/logs/*.log
    it_check "the page opens once, and only for who has the local page" reset_page_opens_once
    rm -f "$work/secrets/reset-pass" "$work/secrets/reset-form"

    # 5. A backup key and a backup, then the update to B through Settings > Updates, under the service.
    "$opt/$app_id-run" --artisan anvil:backup:key > "$work/logs/backup-key.log" 2>&1 &&
        "$opt/$app_id-run" --artisan anvil:backup > "$work/logs/backup.log" 2>&1 ||
        it_stop_here "a backup key and a backup are made with the runner's --artisan"
    it_pass "a backup key and a backup are made with the runner's --artisan, beside the running service"
    keep_secrets
    local app_key_sum backup_key_sum
    app_key_sum="$(sha256sum < "$data/app.key")"
    backup_key_sum="$(sha256sum < "$data/backup.key")"

    it_sign_in "$base" "$work/secrets/owner-password" || it_stop_here "the owner signs in"
    it_request GET "$base/settings/updates"
    it_check "Settings > Updates says version $version_a" it_has "This is version $version_a"
    it_request POST "$base/settings/updates" --form "_token=$(it_token)" --form "package=@$zip_b;type=application/zip"
    it_request GET "$base/settings/updates"
    it_has "Install version $version_b" || it_stop_here "the uploaded package of version $version_b is checked and ready to install"
    it_pass "the uploaded package of version $version_b is checked and ready to install"
    it_request POST "$base/settings/updates/install" --data-urlencode "_token=$(it_token)"
    it_check "\"Install now\" starts the update" it_has "Installing version $version_b"
    local waited state=''
    for waited in $(seq 1 600); do
        state="$(record_state)"
        case "$state" in
            installed | rolled-back | rollback-failed | not-installed) break ;;
        esac
        sleep 1
    done
    if [ "$state" = installed ] && it_wait_up "$base" 120 > /dev/null; then
        it_pass "the update helper put version $version_b in place under the service, and it answers ($waited s)"
        it_row "Update under the service" "$waited s"
    else
        [ ! -f "$data/logs/launcher.log" ] || tail -n 40 "$data/logs/launcher.log"
        it_stop_here "the update helper put version $version_b in place (the record says '${state:-nothing}' after $waited s)"
    fi
    it_check "the helper ran as a systemd unit of its own" grep -q "systemd unit $app_id-update-" "$data/logs/launcher.log"
    it_check "the service is active again, with version $version_b" service_runs_version "$version_b"
    it_check "the program folder is exactly version $version_b's package" \
        php "$desktop/package/make-package.php" verify-folder "$opt" "$public_key"
    it_check "version $version_a is kept beside it as .previous" test "$(release_of "$opt.previous/app/RELEASE.json")" = "$version_a"
    it_check "the migrations ran for version $version_b" test "$(head -n 1 "$data/migrated-version.txt")" = "$version_b"
    it_check "the application key and the backup key are unchanged" \
        test "$(sha256sum < "$data/app.key") $(sha256sum < "$data/backup.key")" = "$app_key_sum $backup_key_sum"
    if it_sign_in "$base" "$work/secrets/owner-password"; then
        it_request GET "$base/"
        it_check "the owner signs in with the same password, and the business name is there" it_has 'Smoke Test Studio'
        it_request GET "$base/settings/updates"
        it_check "Settings > Updates says it was updated from $version_a to $version_b" it_has "Updated from $version_a to $version_b"
    else
        it_fail "the owner signs in after the update"
    fi

    # 6. The installers of two versions over the installed one.
    local code=0
    (cd "$tree_a" && ./install.sh < /dev/null > "$work/logs/install-a-over-b.log" 2>&1) || code=$?
    it_check "A's install.sh over B is refused (an older version), and B stays" refused_and_kept "$code" "$version_b"
    local unpacked_b="$work/unpacked-b"
    rm -rf "$unpacked_b"
    mkdir -p "$unpacked_b"
    tar -xzf "$tarball_b" -C "$unpacked_b"
    local tree_b="$unpacked_b/$app_id-$version_b-linux-x86_64"
    if (cd "$tree_b" && ./install.sh --start-at-sign-in < /dev/null > "$work/logs/install-b-sign-in.log" 2>&1) &&
        systemctl --user is-enabled --quiet "$service" && it_wait_up "$base" 120 > /dev/null; then
        it_pass "B's install.sh --start-at-sign-in installs B again, turns the start at sign-in on, and the app answers"
    else
        cat "$work/logs/install-b-sign-in.log"
        it_fail "B's install.sh --start-at-sign-in installs B again and turns the start at sign-in on"
    fi
    if (cd "$tree_b" && ./install.sh --no-start-at-sign-in < /dev/null > "$work/logs/install-b-no-sign-in.log" 2>&1) &&
        ! systemctl --user is-enabled --quiet "$service" && it_wait_up "$base" 120 > /dev/null; then
        it_pass "--no-start-at-sign-in turns it off again; the running app is started again after the repair"
    else
        cat "$work/logs/install-b-no-sign-in.log"
        it_fail "--no-start-at-sign-in turns the start at sign-in off again"
    fi
    it_check "the repairs kept the program folder exact" php "$desktop/package/make-package.php" verify-folder "$opt" "$public_key"

    # 7. The Omarchy helper, against stand-ins for Omarchy's folders.
    bindings="$XDG_CONFIG_HOME/hypr/bindings.conf"
    mkdir -p "$XDG_DATA_HOME/omarchy" "$XDG_CONFIG_HOME/hypr"
    printf '# Stand-in for Omarchy'\''s own bindings file.\nbindd = SUPER, RETURN, Terminal, exec, alacritty\n' > "$bindings"
    cp "$bindings" "$work/bindings-before"
    code=0
    (cd "$tree_b" && ./install-omarchy.sh --keybinding --keys "SUPER, RETURN" < /dev/null > "$work/logs/omarchy-taken.log" 2>&1) || code=$?
    it_check "install-omarchy.sh refuses keys that are already bound, and changes nothing" refused_binding "$code"
    (cd "$tree_b" && ./install-omarchy.sh --keybinding < /dev/null > "$work/logs/omarchy.log" 2>&1 &&
        ./install-omarchy.sh --keybinding < /dev/null >> "$work/logs/omarchy.log" 2>&1) || true
    it_check "install-omarchy.sh --keybinding adds one marked keybinding for the launcher, however often it runs" one_binding_added
    (cd "$tree_b" && ./install-omarchy.sh --uninstall < /dev/null >> "$work/logs/omarchy.log" 2>&1) || true
    it_check "install-omarchy.sh --uninstall removes it and leaves the rest of the file" bindings_unchanged
    (cd "$tree_b" && ./install-omarchy.sh --keybinding < /dev/null >> "$work/logs/omarchy.log" 2>&1) || true

    # 8. The uninstaller, keeping the data.
    if "$uninstaller" --yes < /dev/null > "$work/logs/uninstall.log" 2>&1; then
        it_pass "the uninstaller runs"
    else
        cat "$work/logs/uninstall.log"
        it_fail "the uninstaller runs"
    fi
    it_check "the service is stopped, gone, and systemd no longer knows it" service_gone
    it_check "the menu entries, the program folder, its .previous and the uninstaller are gone" \
        test ! -e "$menu" -a ! -e "$reset_menu" -a ! -e "$opt" -a ! -e "$opt.previous" -a ! -e "$uninstaller"
    it_check "the Omarchy keybinding is gone, and the rest of the file kept" bindings_unchanged
    if [ -n "$product_icon_folder" ]; then
        it_check "the icons are gone from ~/.local/share/icons/hicolor" it_no_icons_in "$XDG_DATA_HOME/icons/hicolor" "$app_id"
    fi
    it_check "nothing listens on the port any more" port_free
    if [ -n "${scheduler:-}" ]; then
        it_check "the scheduler has stopped" process_gone "$scheduler"
    fi
    it_check "the data folder is kept: the database, install.json and the backups" data_kept
    it_check "the application key and the backup key are unchanged" \
        test "$(sha256sum < "$data/app.key") $(sha256sum < "$data/backup.key")" = "$app_key_sum $backup_key_sum"

    # 9. B again, over the kept data.
    if (cd "$tree_b" && ./install.sh < /dev/null > "$work/logs/install-b-again.log" 2>&1) && open_from_menu "$menu"; then
        it_pass "B installs again over the kept data, and the menu entry starts it"
    else
        cat "$work/logs/install-b-again.log"
        it_fail "B installs again over the kept data, and the menu entry starts it"
    fi
    it_check "the menu entry opens the app itself, not setup (the data was kept)" test "$(opened)" = "--app=$base"
    if it_sign_in "$base" "$work/secrets/owner-password"; then
        it_request GET "$base/"
        it_check "the owner signs in with the same password, and the business name is there" it_has 'Smoke Test Studio'
    else
        it_fail "the owner signs in after installing again"
    fi

    # 10. The uninstaller, deleting the data.
    collect_logs
    if (cd "$tree_b" && ./uninstall.sh --yes --delete-data < /dev/null > "$work/logs/uninstall-delete.log" 2>&1); then
        it_pass "uninstall.sh --delete-data runs"
    else
        cat "$work/logs/uninstall-delete.log"
        it_fail "uninstall.sh --delete-data runs"
    fi
    it_check "the program, the service and the menu entries are gone" test ! -e "$opt" -a ! -e "$unit" -a ! -e "$menu" -a ! -e "$reset_menu"
    if [ -n "$product_icon_folder" ]; then
        it_check "the icons are gone too" it_no_icons_in "$XDG_DATA_HOME/icons/hicolor" "$app_id"
    fi
    it_check "the data folder and the settings folder are gone" test ! -e "$data" -a ! -e "$XDG_CONFIG_HOME/$product_data_folder"
    it_check "nothing listens on the port" port_free

    it_on_finish ''
    it_secret_free "$work"/logs/*.log "$work"/logs/app/*
    it_finish
}

case "${1:-}" in
    build)
        shift
        step_build "$@"
        ;;
    run) step_run ;;
    *)
        sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
        exit 2
        ;;
esac
