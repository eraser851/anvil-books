#!/usr/bin/env bash
#
# installer-trial.sh - the Windows installer trial: the per-user installer (Inno
# Setup, unsigned) installed silently, the app started the way its Start-menu
# shortcut starts it, set up, updated twice (by the app's own update with the portable
# ZIP, then by a newer installer over it), the sign-in task turned on and off,
# uninstalled silently with the data kept, installed again over that data, and
# uninstalled with /DELETEDATA.
#
# Status: built; run on GitHub (October 2026). The manually started
# workflow .github/workflows/desktop-trial.yml runs it (the "installer" job, on
# GitHub's Windows runner, under Git Bash). It publishes nothing, and signs only with
# a throwaway key made for the run.
#
# Usage:    bash packages/platform/desktop/trial/installer-trial.sh <step>
#
#   build RELEASE_DIR  builds what the trial installs, from RELEASE_DIR (the unpacked
#                      FrankenPHP release folder for Windows) and a throwaway key: the
#                      portable ZIPs of versions A, B and C, and the installers of A and
#                      C (package/installer.sh; Inno Setup must be installed). Run it
#                      from a checkout after "composer install --no-dev
#                      --optimize-autoloader" and "npm ci && npm run build".
#   run                the trial itself (below). It installs the REAL product for the
#                      user it runs as, so it runs only in CI (CI=true) or with
#                      TRIAL_ALLOW_INSTALL=1, and only for a user who has no install of
#                      it and no data folder of it.
#
# The run, in order (each check prints PASS: or FAIL:):
#   1. A's installer, silently: the program folder in %LOCALAPPDATA%\Programs, exactly
#      the ZIP's, with the app's icon <id>.ico; the uninstaller beside it; the entry in
#      Installed apps, with that icon; the Start-menu shortcut runs the launcher and
#      has that icon, and the one for a forgotten password is beside it; no desktop shortcut and no sign-in task unless asked; no data
#      folder yet;
#   2. the shortcut's command starts the app; it answers on 127.0.0.1 only, with its
#      scheduler; setup and sign-in pass the smoke test; the page for a
#      forgotten password opens once, with the app stopped and with it running, and not
#      while another program holds the app's port; a backup key and a backup;
#   3. the update to B with the portable ZIP (launcher.ps1 -Update): B is in place, A is
#      kept as .previous, the uninstaller and the Installed apps entry still work,
#      the data, the keys and the sign-in are kept;
#   4. C's installer over the running B: the app is stopped first, the program folder
#      is C's exactly (nothing of B left in it), Installed apps says C, and C starts,
#      runs its migrations and keeps the data;
#   5. the sign-in task: on with /TASKS=signin, off again with /MERGETASKS=!signin;
#   6. the uninstaller, silently: the app is stopped; the program folder, its copies,
#      the uninstaller, the shortcuts, the Installed apps entry and the sign-in task
#      are gone; the data folder is kept whole, and its log says so;
#   7. C installed again over the kept data: the owner signs in;
#   8. the uninstaller with /DELETEDATA: the data folder is gone too, and its log says so.
#
# Environment: TRIAL_DIR (default: $RUNNER_TEMP/anvil-installer-trial),
# TRIAL_ALLOW_DEV=1 (build with development packages).

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../../../.." && pwd)"
desktop="$(cd "$here/.." && pwd)"

# shellcheck source=../product.sh
. "$desktop/product.sh"
# shellcheck source=install-lib.sh
. "$here/install-lib.sh"

die() {
    echo "ERROR: $*" >&2
    exit 1
}

case "$(uname -s)" in
    MINGW* | MSYS* | CYGWIN*) ;;
    *) die "the installer trial runs on Windows, under Git Bash." ;;
esac

if [ -n "${TRIAL_DIR:-}" ]; then
    work="$TRIAL_DIR"
elif [ -n "${RUNNER_TEMP:-}" ]; then
    work="$(cygpath -u "$RUNNER_TEMP")/anvil-installer-trial"
else
    work="$(cygpath -u "$TEMP")/anvil-installer-trial"
fi
packages="$work/packages"
version_a='0.4.0-trial.1'
version_b='0.4.0-trial.2'
version_c='0.4.0-trial.3'

product_load "$repo" || die "the product's names could not be read from product.json."
app_id="$product_id"
port="$product_port"
base="http://127.0.0.1:$port"
public_key="$packages/trial-public.key"

step_build() {
    local release="${1:-}"
    [ -f "$release/frankenphp.exe" ] && [ -f "$release/php.exe" ] || die "usage: installer-trial.sh build <the unpacked FrankenPHP release folder for Windows>"
    rm -rf "$work"
    # The logs folder exists from the start, so the workflow's upload has something to show when
    # the build itself fails.
    mkdir -p "$packages" "$work/keys" "$work/logs"
    php "$desktop/package/make-package.php" key "$(cygpath -w "$work/keys/trial-signing.key")" "$(cygpath -w "$public_key")" > /dev/null
    local v
    for v in "$version_a" "$version_b" "$version_c"; do
        PACKAGE_SIGNING_KEY="$work/keys/trial-signing.key" PACKAGE_ALLOW_DEV="${TRIAL_ALLOW_DEV:-0}" \
            bash "$desktop/package/package.sh" windows "$v" "$release" "$packages"
    done
    rm -rf "$work/keys"
    for v in "$version_a" "$version_c"; do
        if ! bash "$desktop/package/installer.sh" "$packages/$app_id-$v-windows-x86_64.zip" "$public_key" "$packages" 2>&1 |
            tee -a "$work/logs/build-installers.log"; then
            cp -f "$packages/installer-source/installer.iss" "$work/logs/" 2> /dev/null || true
            die "the installer for $v did not build (logs: build-installers.log, and the script it compiled: installer.iss)."
        fi
    done
    ls -l "$packages"
}

# ---- the run -------------------------------------------------------------------------------

ps() {
    powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "$1"
}

w() {
    cygpath -w "$1"
}

release_of() {
    sed -n 's/.*"version" *: *"\([^"]*\)".*/\1/p' "$1" 2> /dev/null | head -n 1 | tr -d '\r'
}

# Runs an installer silently and waits for it. Extra arguments go to the installer. Git Bash would
# turn an argument that starts with a slash into a path; MSYS_NO_PATHCONV keeps "/VERYSILENT" as it is.
run_setup() {
    local setup="$1" log="$2"
    shift 2
    MSYS_NO_PATHCONV=1 "$setup" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART /SP- "/LOG=$(w "$log")" "$@"
}

# The same text, ignoring letter case (Windows paths).
same_path() {
    [ "${1,,}" = "${2,,}" ]
}

uninstall_command_beside() {
    same_path "$(entry UninstallString)" "\"$(w "$inst.uninstall/unins000.exe")\""
}

# The shortcut runs Windows PowerShell's own powershell.exe, hidden, with the installed launcher.
shortcut_runs_launcher() {
    local target arguments
    target="$(printf '%s\n' "$link" | sed -n 1p)"
    arguments="$(printf '%s\n' "$link" | sed -n 2p)"
    case "${target,,}" in
        *'\windowspowershell\v1.0\powershell.exe') ;;
        *) return 1 ;;
    esac
    same_path "$arguments" "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File \"$(w "$inst/launcher.ps1")\""
}

program_and_entry_gone() {
    [ ! -e "$inst" ] && entry_gone
}

# The Installed apps entry's value (DisplayName, DisplayVersion, UninstallString), or nothing.
entry() {
    T_KEY="HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\Uninstall\\${app_id}_is1" T_NAME="$1" \
        ps '$item = Get-ItemProperty -LiteralPath $env:T_KEY -ErrorAction SilentlyContinue; if ($item) { [string]$item.($env:T_NAME) }' 2> /dev/null | tr -d '\r'
}

entry_gone() {
    [ -z "$(entry DisplayName)" ]
}

# The Start-menu (or desktop) shortcut's target, arguments and icon ("path,index"), one per line, or nothing.
# With a second argument, the shortcut of that name instead of the app's own.
shortcut() {
    T_FOLDER="$1" T_NAME="${2:-$product_name}" ps '
        $path = Join-Path ([Environment]::GetFolderPath($env:T_FOLDER)) ($env:T_NAME + ".lnk")
        if (Test-Path -LiteralPath $path) {
            $link = (New-Object -ComObject WScript.Shell).CreateShortcut($path)
            $link.TargetPath
            $link.Arguments
            $link.IconLocation
        }' 2> /dev/null | tr -d '\r'
}

# The shortcut for a forgotten password runs the same launcher with its switch.
reset_shortcut_runs_launcher() {
    same_path "$(printf '%s\n' "$reset_link" | sed -n 2p)" "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File \"$(w "$inst/launcher.ps1")\" -ResetPassword"
}

# The app's port held by a program that is not this install's server, which answers as the app's health page does
# (the install's own php.exe with its small web server): no pass.
reset_refuses_another_program() {
    local answer=0 other
    stop_app
    port_free || return 1
    mkdir -p "$work/port" && printf '<?php echo "ok";\n' > "$work/port/answer.php" || return 1
    "$inst/php.exe" -S "127.0.0.1:$port" "$(w "$work/port/answer.php")" > "$work/logs/port.log" 2>&1 &
    other=$!
    it_wait_up "$base" 20 > /dev/null || { answer=1; echo "the other program did not start"; }
    if powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$(w "$inst/launcher.ps1")" -ResetPassword -NoOpen > "$work/logs/reset-port.log" 2>&1; then
        answer=1
    fi
    kill "$other" 2> /dev/null || true
    wait "$other" 2> /dev/null || true
    port_free || answer=1
    [ "$answer" = 0 ] && grep -qF 'which is not this app' "$data/logs/launcher.log" && [ ! -e "$data/password-reset.html" ]
}

# With the app stopped, the launcher starts it first, and the port it then looks at is the app's own.
reset_starts_the_app() {
    stop_app
    port_free || return 1
    powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$(w "$inst/launcher.ps1")" -ResetPassword -NoOpen > "$work/logs/reset-start.log" 2>&1 &&
        [ -s "$data/password-reset.html" ] && it_wait_up "$base" 20 > /dev/null
}

# What that shortcut does, without opening a window: the launcher leaves a one-time pass in a local page, and the
# page for the new password opens once, for who has read that file. (No password is set: the trial goes on with
# the owner's.) The pass goes into files of the trial's own, so it is on no command line.
reset_page_opens_once() {
    powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$(w "$inst/launcher.ps1")" -ResetPassword -NoOpen > "$work/logs/reset-password.log" 2>&1 &&
        sed -n 's/.*name="pass" value="\([0-9a-f]\{64\}\)".*/\1/p' "$data/password-reset.html" | tr -d '\r\n' > "$work/reset-pass" && [ -s "$work/reset-pass" ] &&
        { printf 'pass=' && cat "$work/reset-pass"; } > "$work/reset-form" &&
        ! grep -qF -f "$work/reset-pass" "$work/logs/reset-password.log" "$data/logs/launcher.log" &&
        [ "$(curl --silent --max-time 20 --output "$work/reset-0.html" --write-out '%{http_code}' "$base/password/reset")" = 403 ] &&
        [ "$(curl --silent --max-time 20 --location --cookie "$work/reset-jar" --cookie-jar "$work/reset-jar" --data "@$work/reset-form" --output "$work/reset-1.html" --write-out '%{http_code}' "$base/password/reset/open")" = 200 ] &&
        grep -q 'Set the new password' "$work/reset-1.html" && [ ! -e "$data/password-reset.html" ] &&
        [ "$(curl --silent --max-time 20 --data "@$work/reset-form" --output "$work/reset-2.html" --write-out '%{http_code}' "$base/password/reset/open")" = 403 ]
    local answer=$?
    rm -f "$work/reset-pass" "$work/reset-form" "$work/reset-jar"
    return "$answer"
}

# The app's icon, <id>.ico in the program folder (package.sh puts it there from the product's icons).
app_icon() {
    w "$inst/$app_id.ico"
}

shortcut_has_app_icon() {
    same_path "$(printf '%s\n' "$link" | sed -n 3p)" "$(app_icon),0"
}

# What the uninstaller's own log says about the data folder (the [Code] section writes it; Inno Setup does
# not log DelTree). The log may be written as UTF-16, so its zero bytes are dropped before the search.
uninstall_log_says() {
    tr -d '\000' < "$1" | grep -qF "$2"
}

task_exists() {
    T_TASK="$product_name (start at sign-in)" ps 'if (Get-ScheduledTask -TaskName $env:T_TASK -ErrorAction SilentlyContinue) { exit 0 } else { exit 1 }' > /dev/null 2>&1
}

no_task() {
    ! task_exists
}

loopback_only() {
    local addresses
    addresses="$(T_PORT="$port" ps 'Get-NetTCPConnection -LocalPort ([int]$env:T_PORT) -State Listen -ErrorAction SilentlyContinue | ForEach-Object { $_.LocalAddress }' | tr -d '\r')"
    [ -n "$addresses" ] && ! printf '%s\n' "$addresses" | grep -vqx '127\.0\.0\.1'
}

port_free() {
    local tries
    for tries in $(seq 1 60); do
        curl --silent --max-time 2 --output /dev/null "$base/up" || return 0
        sleep 0.5
    done
    return 1
}

# Starts the app the way the Start-menu shortcut does (its own command), without opening a window.
start_like_shortcut() {
    # (Counted here: a counter in the redirection would count in the child process only.)
    starts=$((starts + 1))
    powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File "$(w "$inst/launcher.ps1")" -NoOpen \
        > "$work/logs/start-$starts.log" 2>&1
}

stop_app() {
    [ ! -f "$inst/launcher.ps1" ] || powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$(w "$inst/launcher.ps1")" -Stop > /dev/null 2>&1 || true
}

folder_exact() {
    verifies=$((verifies + 1))
    php "$desktop/package/make-package.php" verify-folder "$(w "$inst")" "$(w "$public_key")" > "$work/logs/verify-$verifies.log" 2>&1 ||
        { cat "$work/logs/verify-$verifies.log"; return 1; }
}

uninstall_now() {
    local uninstaller="$inst.uninstall/unins000.exe" log="$1" tries
    shift
    [ -f "$uninstaller" ] || return 1
    T_EXE="$(w "$uninstaller")" T_ARGS="/VERYSILENT /SUPPRESSMSGBOXES /NORESTART /LOG=\"$(w "$log")\" $*" \
        ps 'Start-Process -FilePath $env:T_EXE -ArgumentList $env:T_ARGS -Wait' || return 1
    # The uninstaller hands over to a copy of itself; wait until it has finished.
    for tries in $(seq 1 240); do
        if entry_gone && [ ! -e "$inst.uninstall" ] && [ ! -e "$inst" ]; then
            return 0
        fi
        sleep 0.5
    done
    return 1
}

data_kept() {
    [ -s "$data/database.sqlite" ] && [ -s "$data/install.json" ] && ls "$data"/backups/* > /dev/null 2>&1
}

keys_unchanged() {
    [ "$(sha256sum < "$data/app.key") $(sha256sum < "$data/backup.key")" = "$app_key_sum $backup_key_sum" ]
}

signs_in_with_business() {
    it_sign_in "$base" "$work/secrets/owner-password" || return 1
    it_request GET "$base/"
    it_has 'Smoke Test Studio'
}

collect_logs() {
    mkdir -p "$work/logs/app"
    cp -f "$data"/logs/*.log "$work/logs/app/" 2> /dev/null || true
    cp -f "$data"/storage/logs/*.log "$work/logs/app/" 2> /dev/null || true
    cp -f "$data"/update/update.json "$work/logs/app/" 2> /dev/null || true
    it_secret_free "$work"/logs/*.log "$work"/logs/app/*
}

on_finish() {
    stop_app
    collect_logs
}

step_run() {
    it_ci_only
    mkdir -p "$work/logs" "$work/secrets"
    chmod 700 "$work/secrets" 2> /dev/null || true
    it_begin "Windows installer trial" "$work"
    it_on_finish on_finish
    starts=0
    verifies=0

    local setup_a="$packages/$app_id-$version_a-windows-x86_64-setup.exe" setup_c="$packages/$app_id-$version_c-windows-x86_64-setup.exe"
    local zip_b="$packages/$app_id-$version_b-windows-x86_64.zip"
    [ -f "$setup_a" ] && [ -f "$setup_c" ] && [ -f "$zip_b" ] || it_stop_here "the installers and packages were built (run the build step first)"
    it_row "Installer size" "$(wc -c < "$setup_a" | tr -d ' ') bytes (not signed)"

    inst="$(cygpath -u "$LOCALAPPDATA")/Programs/$product_name"
    data="$(cygpath -u "$LOCALAPPDATA")/$product_data_folder"
    [ ! -e "$inst" ] && [ ! -e "$data" ] && entry_gone || it_stop_here "the account has no install of $product_name and no data folder of it"

    # 1. A's installer, silently.
    if run_setup "$setup_a" "$work/logs/setup-a.log"; then
        it_pass "A's installer runs silently, without administrator rights"
    else
        it_stop_here "A's installer runs silently"
    fi
    it_check "the program folder is %LOCALAPPDATA%\\Programs\\$product_name, exactly the package's" folder_exact
    it_check "the uninstaller is beside it, in \"$product_name.uninstall\"" test -f "$inst.uninstall/unins000.exe"
    it_check "Installed apps lists $product_name $version_a" test "$(entry DisplayName)|$(entry DisplayVersion)" = "$product_name|$version_a"
    it_check "its uninstall command is the uninstaller beside the program folder" uninstall_command_beside
    link="$(shortcut Programs)"
    it_check "the Start-menu shortcut runs the launcher through Windows PowerShell, hidden" shortcut_runs_launcher
    reset_link="$(shortcut Programs "$product_name - reset my password")"
    it_check "beside it, \"$product_name - reset my password\" runs the launcher with -ResetPassword" reset_shortcut_runs_launcher
    if [ -n "$product_icon_folder" ]; then
        it_check "the program folder holds the app's icon, $app_id.ico" test -s "$inst/$app_id.ico"
        it_check "the Start-menu shortcut's icon is the program folder's $app_id.ico" shortcut_has_app_icon
        it_check "the Installed apps entry's icon is the program folder's $app_id.ico" same_path "$(entry DisplayIcon)" "$(app_icon)"
    fi
    it_check "there is no desktop shortcut (not asked for)" test -z "$(shortcut DesktopDirectory)"
    it_check "there is no sign-in task (not asked for)" no_task
    it_check "the installer made no data folder" test ! -e "$data"

    # 2. The shortcut's command, setup, a key and a backup.
    local started took
    started="$(it_now)"
    if start_like_shortcut && it_wait_up "$base" 120 > /dev/null; then
        took="$(awk -v a="$started" -v b="$(it_now)" 'BEGIN { printf "%.1f", b - a }')"
        it_pass "the shortcut's command starts the installed app, and it answers ($took s)"
        it_row "First start of the installed app" "$took s"
    else
        cat "$work/logs/start-$starts.log" || true
        [ ! -f "$data/logs/launcher.log" ] || tail -n 30 "$data/logs/launcher.log"
        it_stop_here "the shortcut's command starts the installed app"
    fi
    it_check "it listens on 127.0.0.1 only" loopback_only
    if SMOKE_OWNER_PASSWORD_FILE="$work/secrets/owner-password" bash "$here/smoke.sh" "$base" "$data" > "$work/logs/smoke.log" 2>&1; then
        it_pass "setup and sign-in pass the smoke test ($(grep -c '^PASS:' "$work/logs/smoke.log") checks)"
    else
        grep '^FAIL:' "$work/logs/smoke.log" || tail -n 20 "$work/logs/smoke.log"
        it_stop_here "setup and sign-in pass the smoke test"
    fi
    it_check "a forgotten password: with another program on the app's port the launcher makes no pass" reset_refuses_another_program
    it_check "with the app stopped, the launcher starts it and leaves a one-time pass" reset_starts_the_app
    it_check "with the app running, the launcher leaves a one-time pass, in no log, and the page opens once" reset_page_opens_once
    powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$(w "$inst/launcher.ps1")" -Artisan anvil:backup:key > "$work/logs/backup-key.log" 2>&1 &&
        powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$(w "$inst/launcher.ps1")" -Artisan anvil:backup > "$work/logs/backup.log" 2>&1 ||
        it_stop_here "a backup key and a backup are made with the launcher's -Artisan"
    it_pass "a backup key and a backup are made with the launcher's -Artisan"
    cp -f "$data/app.key" "$data/backup.key" "$work/secrets/"
    it_secrets=("$work/secrets/app.key" "$work/secrets/backup.key" "$work/secrets/owner-password")
    app_key_sum="$(sha256sum < "$data/app.key")"
    backup_key_sum="$(sha256sum < "$data/backup.key")"

    # 3. The app's own update, with B's portable ZIP.
    local code=0
    powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$(w "$inst/launcher.ps1")" -Update "$(w "$zip_b")" \
        > "$work/logs/update-b.log" 2>&1 || code=$?
    if [ "$code" = 0 ] && [ "$(release_of "$inst/app/RELEASE.json")" = "$version_b" ]; then
        it_pass "the app's own update (launcher.ps1 -Update) puts version $version_b in place in the installed folder"
    else
        tail -n 20 "$work/logs/update-b.log"
        it_fail "the app's own update puts version $version_b in place (exit code $code)"
    fi
    it_check "the program folder is exactly B's package" folder_exact
    it_check "version $version_a is kept beside it as .previous" test "$(release_of "$inst.previous/app/RELEASE.json")" = "$version_a"
    it_check "the uninstaller and the Installed apps entry are still there" \
        test -f "$inst.uninstall/unins000.exe" -a "$(entry DisplayName)" = "$product_name"
    it_check "the keys are unchanged" keys_unchanged
    it_check "the owner signs in with the same password, and the business name is there" signs_in_with_business

    # 4. C's installer over the running B.
    printf 'left by the trial\n' > "$inst/app/left-by-the-trial.txt"
    if run_setup "$setup_c" "$work/logs/setup-c.log"; then
        it_pass "C's installer runs over the running version $version_b"
    else
        it_fail "C's installer runs over the running version $version_b"
    fi
    it_check "it stopped the app first (nothing answers)" port_free
    it_check "the program folder is exactly C's package (nothing of B left in it)" folder_exact
    it_check "Installed apps says $version_c" test "$(entry DisplayVersion)" = "$version_c"
    if start_like_shortcut && it_wait_up "$base" 120 > /dev/null; then
        it_pass "version $version_c starts from the shortcut's command"
    else
        [ ! -f "$data/logs/launcher.log" ] || tail -n 30 "$data/logs/launcher.log"
        it_fail "version $version_c starts from the shortcut's command"
    fi
    it_check "the migrations ran for version $version_c" test "$(head -n 1 "$data/migrated-version.txt" | tr -d '\r')" = "$version_c"
    it_check "the keys are unchanged" keys_unchanged
    it_check "the owner signs in with the same password, and the business name is there" signs_in_with_business

    # 5. The sign-in task, on and off.
    run_setup "$setup_c" "$work/logs/setup-c-signin.log" "/TASKS=signin" || true
    it_check "the installer with the sign-in box ticked (/TASKS=signin) makes the sign-in task" task_exists
    run_setup "$setup_c" "$work/logs/setup-c-no-signin.log" "/MERGETASKS=!signin" || true
    it_check "the installer with the box unticked removes it again" no_task
    start_like_shortcut || true
    it_wait_up "$base" 120 > /dev/null || true

    # 6. The uninstaller, keeping the data.
    if uninstall_now "$work/logs/uninstall.log"; then
        it_pass "the uninstaller runs silently and finishes"
    else
        it_fail "the uninstaller runs silently and finishes"
    fi
    it_check "the app was stopped (nothing answers)" port_free
    it_check "the program folder, its .previous and the uninstaller are gone" test ! -e "$inst" -a ! -e "$inst.previous" -a ! -e "$inst.uninstall"
    it_check "the Installed apps entry is gone" entry_gone
    it_check "the Start-menu shortcuts are gone" test -z "$(shortcut Programs)$(shortcut Programs "$product_name - reset my password")"
    it_check "there is no sign-in task" no_task
    it_check "the data folder is kept: the database, install.json and the backups" data_kept
    it_check "the keys are unchanged" keys_unchanged
    it_check "the uninstall log says the data folder was kept" uninstall_log_says "$work/logs/uninstall.log" 'Data folder kept (not asked to delete it)'

    # 7. C again, over the kept data.
    if run_setup "$setup_c" "$work/logs/setup-c-again.log" && start_like_shortcut && it_wait_up "$base" 120 > /dev/null; then
        it_pass "C installs again over the kept data, and starts"
    else
        it_fail "C installs again over the kept data, and starts"
    fi
    it_check "the owner signs in with the same password, and the business name is there" signs_in_with_business
    collect_logs

    # 8. The uninstaller with /DELETEDATA.
    if uninstall_now "$work/logs/uninstall-delete.log" /DELETEDATA; then
        it_pass "the uninstaller with /DELETEDATA runs silently and finishes"
    else
        it_fail "the uninstaller with /DELETEDATA runs silently and finishes"
    fi
    it_check "the program folder and the Installed apps entry are gone" program_and_entry_gone
    it_check "the data folder is gone too" test ! -e "$data"
    it_check "the uninstall log says the data folder was deleted, as asked" uninstall_log_says "$work/logs/uninstall-delete.log" 'Data folder deleted, as asked'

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
