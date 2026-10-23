#!/usr/bin/env bash
#
# run-trial.sh - the steps of the desktop trial, one subcommand per step. The
# manually started workflow .github/workflows/desktop-trial.yml calls them in
# order; they can also be run by hand. See build/desktop/README.md.
#
# Status: planned; not built or tested on GitHub. It publishes nothing, creates
# no release and holds no secret.
#
# Usage:    bash build/desktop/trial/run-trial.sh <step> [argument]
#
# It runs on Linux (the runner script, {{APP_ID}}-run) and on Windows under Git Bash
# (the launcher, launcher.ps1, run through powershell.exe). The platform is read from
# "uname"; the steps and the checks are the same, and where the two differ the
# functions that start with "inst_" do the difference.
#
#   prepare <folder|embedded>
#       Copies the checked-out app (after "composer install --no-dev
#       --optimize-autoloader" and "npm ci && npm run build") into a clean
#       staging copy with the symbolic links resolved, leaves out everything the
#       running app does not need, writes RELEASE.json, and renders the Caddyfile
#       and the runner (Linux) or the php.ini and the two launchers (Windows) from
#       their templates.
#         folder    the official release program and the app folder side by side
#                   (app in <trial dir>/install/app, program in <trial dir>/install);
#                   the only way on Windows
#         embedded  (Linux only) the app is embedded in one program; the staged app
#                   is in <trial dir>/embed/app, with the Caddyfile in its root
#   extensions    asks the program which PHP extensions it has, and fails unless
#                 every extension Anvil needs is there. On Linux it asks with
#                 "php-cli -r", because php-cli on PHP 8.5 cannot run "-m" or "-v";
#                 on Windows it asks the bundled php.exe
#   first-run     runs the first-run steps twice (the runner with --prepare-only, or the
#                 launcher with -Artisan) and checks what they made, and that the
#                 second run changes nothing
#   validate      checks the rendered Caddyfile with "<program> validate" (the runner's
#                 --validate on Linux), so a setting FrankenPHP does not know (the PHP
#                 upload limits in the global block) is found here and not when the
#                 server fails to start
#   serve         starts the server, times the first answer from /up, checks it listens
#                 on 127.0.0.1 only, checks the scheduler started beside it, runs
#                 smoke.sh (which walks the setup wizard and signs in), makes 50
#                 requests to the sign-in page and reads the memory use, stops the
#                 server and checks the scheduler stopped with it
#   drill         the backup and restore drill, after "serve" (see step_drill below)
#   note <label> <value>   adds a row to the summary
#   summary       prints the summary (and adds it to the GitHub step summary)
#
# Environment (all optional):
#   TRIAL_DIR      where everything goes (default: $RUNNER_TEMP/anvil-trial, or /tmp/anvil-trial)
#   TRIAL_PORT     the loopback port (default: 48201; the drill's second install uses the next one)
#   TRIAL_VERSION  the version recorded for the trial (default: trial- and the short commit)
#   TRIAL_ALLOW_DEV=1  skip the check that the app was installed without development packages
#
# The program is looked for in <trial dir>/install: "frankenphp" for the folder
# mode ("frankenphp.exe" on Windows) and "anvil-books" for the embedded mode. The
# workflow puts it there.
#
# The throwaway data folder of the first install is <trial dir>/xdg/anvil-books-trial
# on Linux and %LOCALAPPDATA%\anvil-books-trial on Windows; the drill's second
# install is the same with "-2" added to the name. Nothing is written outside the
# trial dir (and, on Windows, the data folders), except by the program under test:
# step "serve" checks that it did not write Caddy's own folders into the home folder.
#
# Every check prints a line that starts with PASS: or FAIL:, and a step that has a
# failed check ends with an error, so a trial is green or clearly failing.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"

case "$(uname -s)" in
    MINGW* | MSYS* | CYGWIN*) platform=windows ;;
    *) platform=linux ;;
esac

if [ -n "${TRIAL_DIR:-}" ]; then
    trial_dir="$TRIAL_DIR"
elif [ -n "${RUNNER_TEMP:-}" ]; then
    # On Windows RUNNER_TEMP is a Windows path; bash wants the Unix form of it.
    if [ "$platform" = windows ]; then
        trial_dir="$(cygpath -u "$RUNNER_TEMP")/anvil-trial"
    else
        trial_dir="$RUNNER_TEMP/anvil-trial"
    fi
else
    trial_dir=/tmp/anvil-trial
fi
port="${TRIAL_PORT:-48201}"
app_id='anvil-books'
app_dir_name='anvil-books-trial'
install="$trial_dir/install"
logs="$trial_dir/logs"
state="$trial_dir/state.env"
summary="$trial_dir/summary.md"
owner_password="$trial_dir/owner-password.txt"

# The extensions Anvil needs: the ten that are not built into every PHP, the
# ones Laravel and the PDF library need, and the ones composer lists. Names as
# "php -m" prints them, compared without regard to case.
required_extensions='ctype curl dom fileinfo filter gd hash iconv intl json libxml mbstring openssl pcre pdo pdo_sqlite phar session sodium sqlite3 tokenizer xml xmlwriter zip'

die() {
    echo "ERROR: $*" >&2
    exit 1
}

row() {
    printf '| %s | %s |\n' "$1" "$2" >> "$summary"
}

load() {
    [ -f "$state" ] || die "no trial state at $state; run the prepare step first."
    # shellcheck disable=SC1090
    . "$state"
    if [ "$platform" = windows ]; then
        program="$install/$binary_name.exe"
    else
        program="$install/$binary_name"
    fi
}

# A path in the form the program being run understands: a Windows path on Windows.
wpath() {
    if [ "$platform" = windows ]; then
        cygpath -w "$1"
    else
        printf '%s' "$1"
    fi
}

# A path in the form curl understands (a mixed path, D:/a/..., works for both curl builds on Windows).
cpath() {
    if [ "$platform" = windows ]; then
        cygpath -m "$1"
    else
        printf '%s' "$1"
    fi
}

# ---- the two installs the trial can run ------------------------------------------------

# Install 1 is the one "serve" and the drill start with; install 2 is the drill's empty
# computer. Same program, same files; the data folder and the port differ.
inst_name() {
    if [ "$1" = 1 ]; then
        printf '%s' "$app_dir_name"
    else
        printf '%s-2' "$app_dir_name"
    fi
}

inst_port() {
    if [ "$1" = 1 ]; then
        printf '%s' "$port"
    else
        printf '%s' "$((port + 1))"
    fi
}

inst_base() {
    printf 'http://127.0.0.1:%s' "$(inst_port "$1")"
}

inst_data() {
    if [ "$platform" = windows ]; then
        printf '%s/%s' "$(cygpath -u "$LOCALAPPDATA")" "$(inst_name "$1")"
    else
        printf '%s/xdg/%s' "$trial_dir" "$(inst_name "$1")"
    fi
}

# The runner (Linux) or the launcher script (Windows) of an install.
inst_launcher() {
    if [ "$platform" = windows ]; then
        printf '%s/launcher-%s.ps1' "$install" "$1"
    elif [ "$1" = 1 ]; then
        printf '%s/%s-run' "$install" "$app_id"
    else
        printf '%s/%s-run-2' "$install" "$app_id"
    fi
}

# Sets the environment of an install in the current shell. Call it inside ( ... ).
inst_env() {
    export ANVIL_PORT
    ANVIL_PORT="$(inst_port "$1")"
    if [ "$platform" = linux ]; then
        export XDG_DATA_HOME="$trial_dir/xdg"
        if [ "$mode" = folder ]; then
            export ANVIL_APP_DIR="$install/app"
        else
            unset ANVIL_APP_DIR
        fi
    fi
}

inst_powershell() {
    powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass "$@"
}

# Runs an artisan command in an install, with the environment its server has, after the
# first-run steps (the runner's --artisan, the launcher's -Artisan). Output and exit code
# are the command's.
inst_artisan() {
    local n="$1"
    shift
    if [ "$platform" = windows ]; then
        ( inst_env "$n"; inst_powershell -File "$(wpath "$(inst_launcher "$n")")" -Artisan "$@" )
    else
        ( inst_env "$n"; "$(inst_launcher "$n")" --artisan "$@" )
    fi
}

# Starts the server of an install, detached, as a person's click would. The Windows launcher
# returns when the server answers; the Linux runner is left running in the background.
inst_start() {
    local n="$1" out
    out="$logs/server-$n-stdout.log"
    if [ "$platform" = windows ]; then
        ( inst_env "$n"; inst_powershell -File "$(wpath "$(inst_launcher "$n")")" -NoOpen ) > "$out" 2>&1 || {
            cat "$out" >&2
            return 1
        }
        return 0
    fi

    local runner
    runner="$(inst_launcher "$n")"
    (
        inst_env "$n"
        cd "$install"
        if command -v setsid > /dev/null 2>&1; then
            exec setsid "$runner"
        else
            exec "$runner"
        fi
    ) > "$out" 2>&1 < /dev/null &
    echo $! > "$trial_dir/server-$n.pid"
}

# The process number of the server of an install (Linux): whatever listens on its port.
inst_server_pid() {
    local p pid=''
    p="$(inst_port "$1")"
    if command -v ss > /dev/null 2>&1; then
        pid="$(ss -ltnpH "sport = :$p" 2> /dev/null | sed -n 's/.*pid=\([0-9][0-9]*\).*/\1/p' | head -n 1 || true)"
    fi
    if [ -z "$pid" ] && [ -f "$trial_dir/server-$1.pid" ]; then
        pid="$(cat "$trial_dir/server-$1.pid")"
    fi
    printf '%s' "$pid"
}

# Stops the server of an install the way a person would: the launcher's -Stop on Windows
# (which also stops the scheduler), a plain stop signal to the server on Linux (the
# scheduler has to notice by itself, which is what the trial checks). Windows' -Stop
# ends every server of the program in the install folder, both installs' alike.
inst_stop() {
    local n="$1"
    if [ "$platform" = windows ]; then
        ( inst_env "$n"; inst_powershell -File "$(wpath "$(inst_launcher "$n")")" -Stop ) > "$logs/stop-$n.log" 2>&1 || true
        return 0
    fi

    local pid waited
    pid="$(inst_server_pid "$n")"
    [ -n "$pid" ] || return 0
    kill "$pid" 2> /dev/null || true
    for waited in 1 2 3 4 5 6 7 8 9 10; do
        kill -0 "$pid" 2> /dev/null || return 0
        sleep 0.5
    done
    kill -9 "$pid" 2> /dev/null || true
}

# Whether a process with this number is alive.
pid_alive() {
    local pid="$1"
    [ -n "$pid" ] || return 1
    if [ "$platform" = windows ]; then
        inst_powershell -Command "if (Get-Process -Id $pid -ErrorAction SilentlyContinue) { exit 0 } else { exit 1 }" > /dev/null 2>&1
    else
        kill -0 "$pid" 2> /dev/null
    fi
}

# Waits for the install to answer at /up. Prints the seconds it took.
inst_wait_up() {
    local n="$1" limit="${2:-60}" started tries elapsed
    started="$(now)"
    for tries in $(seq 1 $((limit * 4))); do
        if curl --silent --fail --max-time 2 --output /dev/null "$(inst_base "$n")/up"; then
            awk -v a="$started" -v b="$(now)" 'BEGIN { printf "%.2f", b - a }'
            return 0
        fi
        sleep 0.25
    done
    elapsed="$(awk -v a="$started" -v b="$(now)" 'BEGIN { printf "%.2f", b - a }')"
    printf '%s' "$elapsed"
    return 1
}

# The scheduler of an install ---------------------------------------------------------------------------

# The process number in scheduler.json in the data folder, or nothing.
scheduler_pid() {
    sed -n 's/.*"pid": *\([0-9][0-9]*\).*/\1/p' "$(inst_data "$1")/scheduler.json" 2> /dev/null | head -n 1 || true
}

# Waits until the scheduler of an install has written itself down and its process is alive. Prints its number.
wait_scheduler_up() {
    local n="$1" limit="${2:-30}" tries pid
    for tries in $(seq 1 $((limit * 2))); do
        pid="$(scheduler_pid "$n")"
        if [ -n "$pid" ] && pid_alive "$pid"; then
            printf '%s' "$pid"
            return 0
        fi
        sleep 0.5
    done
    return 1
}

# Waits until the scheduler of an install is gone: its file is removed and its process has ended.
# Prints the seconds it took.
wait_scheduler_gone() {
    local n="$1" pid="$2" limit="${3:-60}" started tries
    started="$(now)"
    for tries in $(seq 1 $((limit * 2))); do
        if [ ! -e "$(inst_data "$n")/scheduler.json" ] && ! pid_alive "$pid"; then
            awk -v a="$started" -v b="$(now)" 'BEGIN { printf "%.1f", b - a }'
            return 0
        fi
        sleep 0.5
    done
    awk -v a="$started" -v b="$(now)" 'BEGIN { printf "%.1f", b - a }'
    return 1
}

# Replaces the placeholders in a template and writes the result. The third argument,
# if given, is the data folder name to use instead of the first install's.
render() {
    local name="${3:-$app_dir_name}"
    sed \
        -e "s|{{APP_NAME}}|Anvil Books (trial)|g" \
        -e "s|{{APP_ID}}|$app_id|g" \
        -e "s|{{APP_DIR_NAME}}|$name|g" \
        -e "s|{{BINARY_NAME}}|$binary_name|g" \
        -e "s|{{TASK_NAME}}|$app_id-trial-task|g" \
        -e "s|{{VERSION}}|$version|g" \
        -e "s|{{PORT}}|$port|g" \
        "$1" > "$2"
    if grep -q '{{' "$2"; then
        die "placeholders are left in $2"
    fi
}

megabytes() {
    awk -v bytes="$1" 'BEGIN { printf "%.1f MB", bytes / 1048576 }'
}

now() {
    date +%s.%N
}

step_prepare() {
    local mode_arg="${1:-}"
    case "$mode_arg" in
        folder | embedded) ;;
        *) die "usage: run-trial.sh prepare <folder|embedded>" ;;
    esac
    if [ "$platform" = windows ] && [ "$mode_arg" = embedded ]; then
        die "the embedded program is a Linux build; on Windows the app is a folder."
    fi

    [ -f "$repo/vendor/autoload.php" ] || die "vendor/ is missing; run: composer install --no-dev --optimize-autoloader"
    [ -f "$repo/public/build/manifest.json" ] || die "public/build is missing; run: npm ci && npm run build"
    if [ "${TRIAL_ALLOW_DEV:-0}" != 1 ] && ! grep -q "'dev' => false" "$repo/vendor/composer/installed.php"; then
        die "vendor/ was installed with development packages; run: composer install --no-dev --optimize-autoloader"
    fi

    mode="$mode_arg"
    if [ "$mode" = folder ]; then
        binary_name='frankenphp'
    else
        binary_name="$app_id"
    fi
    if [ -n "${TRIAL_VERSION:-}" ]; then
        version="$TRIAL_VERSION"
    elif [ -n "${GITHUB_SHA:-}" ]; then
        version="trial-${GITHUB_SHA:0:7}"
    else
        version="trial-local"
    fi

    rm -rf "$trial_dir"
    mkdir -p "$install" "$logs"

    local stage
    if [ "$mode" = folder ]; then
        stage="$install/app"
    else
        stage="$trial_dir/embed/app"
    fi
    mkdir -p "$stage"

    # A copy with the symbolic links resolved: Composer links packages/* into
    # vendor/anvil, and the copy must not point back at the build machine. Left
    # out: what the running app does not need, local environment files and
    # databases, and the storage folder (the data folder holds it at run time).
    tar -ch -C "$repo" \
        --exclude='./.git' --exclude='./.github' --exclude='./node_modules' \
        --exclude='./tests' --exclude='./docs' --exclude='./build' --exclude='./scripts' \
        --exclude='./storage' --exclude='./.env' --exclude='./.env.*' \
        --exclude='./public/hot' --exclude='./.phpunit.cache' --exclude='./.phpunit.result.cache' \
        --exclude='*.sqlite' \
        -f - . | tar -x -C "$stage"

    # A cached configuration, route list or event list must not be shipped.
    rm -f "$stage"/bootstrap/cache/config.php "$stage"/bootstrap/cache/routes*.php "$stage"/bootstrap/cache/events.php
    mkdir -p "$stage/bootstrap/cache"
    [ ! -e "$stage/.env" ] || die "a .env file is in the staged app"

    # Composer links the packages with symbolic links on Linux and with junctions on Windows. Where the copy
    # above did not turn a link into a real folder, copy the package in: the app must not point back at the
    # build machine. (The staged folders are removed here, never the checkout's.)
    local package
    for package in core platform ui; do
        if [ -L "$stage/vendor/anvil/$package" ] || [ ! -f "$stage/vendor/anvil/$package/composer.json" ]; then
            rm -rf "$stage/vendor/anvil/$package"
            mkdir -p "$stage/vendor/anvil"
            cp -R "$repo/packages/$package" "$stage/vendor/anvil/$package"
        fi
    done
    [ ! -L "$stage/vendor/anvil/core" ] || die "vendor/anvil/core is still a symbolic link in the staged app"
    [ -f "$stage/vendor/anvil/core/composer.json" ] || die "vendor/anvil/core is missing from the staged app"

    printf '{ "version": "%s" }\n' "$version" > "$stage/RELEASE.json"

    {
        echo "mode='$mode'"
        echo "binary_name='$binary_name'"
        echo "version='$version'"
    } > "$state"

    if [ "$mode" = folder ]; then
        render "$repo/build/desktop/Caddyfile.template" "$install/Caddyfile"
    else
        render "$repo/build/desktop/Caddyfile.template" "$stage/Caddyfile"
        # The same file beside the program too, for "validate" (the program ignores it when it runs).
        render "$repo/build/desktop/Caddyfile.template" "$install/Caddyfile"
    fi

    if [ "$platform" = windows ]; then
        render "$repo/build/desktop/windows/php.ini.template" "$install/php.ini"
        render "$repo/build/desktop/windows/launcher.ps1.template" "$install/launcher-1.ps1"
        render "$repo/build/desktop/windows/launcher.ps1.template" "$install/launcher-2.ps1" "$(inst_name 2)"
    else
        render "$repo/build/desktop/linux/run.sh.template" "$install/$app_id-run"
        chmod +x "$install/$app_id-run"
        render "$repo/build/desktop/linux/run.sh.template" "$install/$app_id-run-2" "$(inst_name 2)"
        chmod +x "$install/$app_id-run-2"
    fi

    {
        echo "### Desktop trial: $platform, $mode"
        echo ""
        echo "| Item | Result |"
        echo "|---|---|"
    } > "$summary"
    row "App version recorded" "$version"
    row "Staged app size" "$(du -sk "$stage" | awk '{ printf "%.1f MB", $1 / 1024 }')"
    echo "Prepared the $mode trial on $platform in $trial_dir (staged app: $stage)."
}

step_extensions() {
    load
    [ -x "$program" ] || [ -f "$program" ] || die "no program at $program; the workflow puts it there before this step."

    row "Program size" "$(megabytes "$(wc -c < "$program" | tr -d ' ')")"

    local list_code='foreach ([...get_loaded_extensions(), ...get_loaded_extensions(true)] as $name) { echo $name, PHP_EOL; }'

    if [ "$platform" = windows ]; then
        # The bundled php.exe, reading the php.ini next to it (the launcher points PHPRC there).
        local php="$install/php.exe"
        [ -f "$php" ] || die "no php.exe at $php"
        ( export PHPRC; PHPRC="$(wpath "$install")"; "$php" -r 'echo PHP_VERSION, PHP_EOL;' ) > "$logs/php-version.txt" 2>&1 || true
        row "Program version" "$("$program" version 2> /dev/null | head -n 1 | tr -d '|\r' || true)"
        row "PHP" "$(head -n 1 "$logs/php-version.txt" | tr -d '|\r')"

        if ! ( export PHPRC; PHPRC="$(wpath "$install")"; "$php" -r "$list_code" ) 2> "$logs/modules-error.txt" | tr -d '\015' > "$logs/modules.txt" || [ ! -s "$logs/modules.txt" ]; then
            row "Extensions" "FAIL: php.exe did not run"
            cat "$logs/modules-error.txt" >&2 || true
            die "the bundled php.exe did not run."
        fi
        if [ -s "$logs/modules-error.txt" ]; then
            echo "php.exe said, while loading its settings:" >&2
            cat "$logs/modules-error.txt" >&2
        fi
    else
        "$program" version > "$logs/version.txt" 2>&1 || true
        row "Program version" "$(head -n 1 "$logs/version.txt" | tr -d '|')"

        # php-cli on PHP 8.5 runs only a script or "-r" code, so the version and the
        # extension list come from code, not from "-v" and "-m". The list holds the
        # PHP extensions and then the Zend extensions (OPcache is one), as "-m" does.
        "$program" php-cli -r 'echo PHP_VERSION, PHP_EOL;' > "$logs/php-version.txt" 2>&1 || true
        row "PHP" "$(head -n 1 "$logs/php-version.txt" | tr -d '|')"

        if ! "$program" php-cli -r "$list_code" \
            2> "$logs/modules-error.txt" | tr -d '\015' > "$logs/modules.txt" || [ ! -s "$logs/modules.txt" ]; then
            row "Extensions" "FAIL: php-cli -r did not run"
            cat "$logs/modules-error.txt" >&2 || true
            die "the program's php-cli did not run."
        fi
    fi

    local missing='' extension
    for extension in $required_extensions; do
        if ! grep -qix -- "$extension" "$logs/modules.txt"; then
            missing="$missing $extension"
        fi
    done

    if grep -qi '^zend opcache$' "$logs/modules.txt"; then
        row "OPcache" "reported"
    else
        row "OPcache" "not reported"
    fi

    if [ -n "$missing" ]; then
        row "Extensions" "FAIL: missing$missing"
        die "missing PHP extensions:$missing"
    fi
    row "Extensions" "all $(echo "$required_extensions" | wc -w | tr -d ' ') needed ones are present"
    echo "PASS: all the needed PHP extensions are present."
}

step_first_run() {
    load
    [ -f "$program" ] || die "no program at $program."
    local data
    data="$(inst_data 1)"

    # Linux: the runner stops after the first-run steps. Windows: the launcher runs them and then
    # an artisan command ("env", which only prints the environment name).
    local first_run=(prepare)
    if [ "$platform" = windows ]; then
        first_run=(artisan env)
    fi

    run_first_run() {
        if [ "${first_run[0]}" = prepare ]; then
            ( inst_env 1; "$(inst_launcher 1)" --prepare-only )
        else
            inst_artisan 1 env
        fi
    }

    run_first_run > "$logs/first-run-1.txt" 2>&1 || {
        cat "$logs/first-run-1.txt" >&2
        [ ! -f "$data/logs/launcher.log" ] || tail -n 30 "$data/logs/launcher.log" >&2
        row "First run" "FAIL: the first-run steps stopped; see first-run-1.txt"
        die "the first run failed."
    }

    local path
    for path in storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs logs caddy; do
        [ -d "$data/$path" ] || die "the first run did not make $data/$path"
    done
    [ -f "$data/database.sqlite" ] || die "the first run did not make the SQLite file"
    [ -s "$data/app.key" ] || die "the first run did not make the application key"
    grep -Eq '^base64:[A-Za-z0-9+/]{43}=$' "$data/app.key" || die "app.key does not hold a key of the expected form"
    if [ "$platform" = linux ] && [ "$(stat -c %a "$data/app.key")" != 600 ]; then
        die "app.key is readable by others (mode $(stat -c %a "$data/app.key"))"
    fi
    [ "$(head -n 1 "$data/migrated-version.txt" | tr -d '\r')" = "$version" ] || die "migrated-version.txt does not hold $version"
    grep -q 'Migrations: done' "$data/logs/launcher.log" || die "launcher.log does not say the migrations ran"
    if [ "$mode" = folder ]; then
        [ ! -e "$install/app/bootstrap/cache/config.php" ] || die "a cached configuration is in the app"
    fi

    # The second run must change nothing: same key, no new migration.
    local key_before key_after last_lines
    key_before="$(cat "$data/app.key")"
    run_first_run > "$logs/first-run-2.txt" 2>&1 || {
        cat "$logs/first-run-2.txt" >&2
        row "First run, repeated" "FAIL: the first-run steps stopped"
        die "the second run failed."
    }
    key_after="$(cat "$data/app.key")"
    [ "$key_before" = "$key_after" ] || die "the second run changed the application key"
    last_lines="$(tail -n 8 "$data/logs/launcher.log")"
    grep -q 'Migrations: already done' <<< "$last_lines" || die "the second run did not skip the migrations"

    if [ "$platform" = linux ]; then
        row "First run" "storage folders, SQLite file, application key (mode 600) and migrations done"
    else
        row "First run" "storage folders, SQLite file, application key and migrations done"
    fi
    row "First run, repeated" "same key, migrations skipped"
    echo "PASS: the first-run steps worked, and a repeat changed nothing."
}

# Checks the rendered Caddyfile with "validate" before the server is started with it. A setting that
# FrankenPHP does not know (the PHP upload limits in the global block, for one) stops the server from
# starting; here it is found, and named, first.
step_validate() {
    load
    [ -f "$program" ] || die "no program at $program."
    local data out="$logs/validate.txt"
    data="$(inst_data 1)"

    if [ "$platform" = linux ]; then
        if ( inst_env 1; "$(inst_launcher 1)" --validate ) > "$out" 2>&1; then
            row "Caddyfile" "accepted by \"validate\" (it holds the PHP upload limits)"
            echo "PASS: the Caddyfile is accepted by \"validate\"."
            return 0
        fi
    else
        # The same environment the launcher gives the server, so the placeholders in the file have their values.
        if (
            export ANVIL_DATA_DIR ANVIL_APP_DIR ANVIL_PORT PHPRC
            ANVIL_DATA_DIR="$(wpath "$data")"
            ANVIL_APP_DIR="$(wpath "$install/app")"
            ANVIL_PORT="$(inst_port 1)"
            PHPRC="$(wpath "$install")"
            "$program" validate --config "$(wpath "$install/Caddyfile")" --adapter caddyfile
        ) > "$out" 2>&1; then
            row "Caddyfile" "accepted by \"validate\" (it holds the PHP upload limits)"
            echo "PASS: the Caddyfile is accepted by \"validate\"."
            return 0
        fi
    fi

    echo "FAIL: \"validate\" did not accept the Caddyfile. Its output:" >&2
    tail -n 30 "$out" >&2 || true
    [ ! -f "$data/logs/launcher.log" ] || tail -n 10 "$data/logs/launcher.log" >&2
    row "Caddyfile" "FAIL: \"validate\" did not accept it; see validate.txt"
    die "the Caddyfile was not accepted; remove the php_ini lines from build/desktop/Caddyfile.template or fix them."
}

# The listening sockets, one per line, in a form both platforms print alike enough to search:
# "127.0.0.1:48201" and "0.0.0.0:48201" and so on, with the word LISTEN.
listening_sockets() {
    if [ "$platform" = windows ]; then
        netstat.exe -ano -p tcp 2> /dev/null | tr -d '\r' | awk '$1 == "TCP" && $4 == "LISTENING" { print $2 " LISTEN" }'
    elif command -v ss > /dev/null 2>&1; then
        ss -ltnH 2> /dev/null | awk '{ print $4 " LISTEN" }'
    fi
}

step_serve() {
    load
    [ -f "$program" ] || die "no program at $program."
    local failures=0 data base
    data="$(inst_data 1)"
    base="$(inst_base 1)"

    trap 'inst_stop 1' EXIT

    local started
    started="$(now)"
    inst_start 1 || die "the server did not start; see the logs above."

    local elapsed
    if ! elapsed="$(inst_wait_up 1 60)"; then
        echo "FAIL: the server did not answer at $base/up. Its output:" >&2
        tail -n 40 "$logs/server-1-stdout.log" >&2 || true
        [ ! -f "$data/logs/server.log" ] || tail -n 40 "$data/logs/server.log" >&2
        [ ! -f "$data/logs/launcher.log" ] || tail -n 40 "$data/logs/launcher.log" >&2
        row "Time to the first /up" "FAIL: no answer after $elapsed s"
        collect_logs
        die "the server did not start."
    fi
    elapsed="$(awk -v a="$started" -v b="$(now)" 'BEGIN { printf "%.2f", b - a }')"
    row "Time to the first /up" "$elapsed s (from starting the $([ "$platform" = windows ] && echo launcher || echo runner), first-run steps already done)"
    echo "PASS: the server answered after $elapsed s."

    # It must listen on 127.0.0.1 only, and have no admin port.
    listening_sockets > "$logs/listeners.txt"
    if [ -s "$logs/listeners.txt" ]; then
        if ! grep -Eq "^127\.0\.0\.1:$port LISTEN" "$logs/listeners.txt"; then
            row "Listening" "FAIL: not on 127.0.0.1:$port"
            echo "FAIL: the server is not listening on 127.0.0.1:$port"
            failures=$((failures + 1))
        elif grep -Eq "^(0\.0\.0\.0|\*|\[::\]|::):$port LISTEN" "$logs/listeners.txt"; then
            row "Listening" "FAIL: also listening on every address"
            echo "FAIL: the server also listens on every address"
            failures=$((failures + 1))
        elif grep -Eq '[:.]2019 LISTEN' "$logs/listeners.txt"; then
            row "Listening" "FAIL: the admin port (the usual Caddy admin port) is open"
            echo "FAIL: the admin port is open"
            failures=$((failures + 1))
        else
            row "Listening" "127.0.0.1 only; no admin port"
            echo "PASS: the server listens on 127.0.0.1 only, with no admin port."
        fi
    else
        row "Listening" "not checked (no socket list is available here)"
    fi

    # The scheduler starts beside the server.
    local scheduler_pid
    if scheduler_pid="$(wait_scheduler_up 1 30)"; then
        row "Scheduler" "started beside the server (process $scheduler_pid)"
        echo "PASS: the scheduler started beside the server (process $scheduler_pid)."
    else
        row "Scheduler" "FAIL: it did not start beside the server"
        echo "FAIL: the scheduler did not start beside the server (no live process in scheduler.json)." >&2
        [ ! -f "$data/logs/scheduler.log" ] || tail -n 20 "$data/logs/scheduler.log" >&2
        [ ! -f "$data/logs/launcher.log" ] || tail -n 10 "$data/logs/launcher.log" >&2
        failures=$((failures + 1))
        scheduler_pid=''
    fi

    # The smoke test, including the whole setup wizard. It runs before the timing
    # below, because the setup pages allow 60 requests a minute from one address.
    # It keeps its throwaway owner password for the drill (in a private file, never printed).
    local smoke_rc=0
    SMOKE_OWNER_PASSWORD_FILE="$owner_password" bash "$here/smoke.sh" "$base" "$data" > "$logs/smoke.txt" 2>&1 || smoke_rc=$?
    cat "$logs/smoke.txt"
    if [ "$smoke_rc" -eq 0 ]; then
        row "Smoke test" "$(grep -c '^PASS:' "$logs/smoke.txt") checks passed, none failed"
    else
        row "Smoke test" "FAIL: $(grep -c '^FAIL:' "$logs/smoke.txt") failed, $(grep -c '^PASS:' "$logs/smoke.txt") passed"
        failures=$((failures + 1))
    fi

    # 50 loads of the sign-in page (a whole page, and not rate-limited), then the
    # memory use.
    local i times="$logs/request-times.txt"
    : > "$times"
    for i in $(seq 1 50); do
        curl --silent --output /dev/null --max-time 30 --write-out '%{time_total}\n' "$base/login" >> "$times" || true
    done
    row "Average of 50 loads of the sign-in page" "$(awk '{ s += $1; n++ } END { if (n > 0) printf "%.0f ms", s * 1000 / n; else print "n/a" }' "$times")"

    local pid
    pid="$(inst_server_pid 1)"
    if [ "$platform" = linux ] && [ -n "$pid" ] && [ -r "/proc/$pid/status" ]; then
        local rss_kb threads
        rss_kb="$(awk '/^VmRSS:/ { print $2 }' "/proc/$pid/status")"
        threads="$(awk '/^Threads:/ { print $2 }' "/proc/$pid/status")"
        row "Memory (RSS) after 50 page loads" "$(awk -v k="${rss_kb:-0}" 'BEGIN { printf "%.0f MB", k / 1024 }')${threads:+, $threads threads}"
    else
        row "Memory (RSS) after 50 page loads" "not measured"
    fi

    inst_stop 1
    trap - EXIT

    # The scheduler must stop with the server. On Linux the server was stopped with a plain signal, so the
    # scheduler had to see that nothing answers on the server's port; on Windows the launcher's -Stop asked it.
    if [ -n "$scheduler_pid" ]; then
        local gone
        if gone="$(wait_scheduler_gone 1 "$scheduler_pid" 60)"; then
            row "Scheduler stops" "ended $gone s after the server did (its file is gone too)"
            echo "PASS: the scheduler stopped $gone s after the server."
        else
            row "Scheduler stops" "FAIL: still there $gone s after the server stopped"
            echo "FAIL: the scheduler was still there $gone s after the server stopped." >&2
            [ ! -f "$data/logs/scheduler.log" ] || tail -n 20 "$data/logs/scheduler.log" >&2
            failures=$((failures + 1))
            if pid_alive "$scheduler_pid"; then
                if [ "$platform" = windows ]; then
                    taskkill.exe //PID "$scheduler_pid" //F > /dev/null 2>&1 || true
                else
                    kill -9 "$scheduler_pid" 2> /dev/null || true
                fi
            fi
        fi
    fi

    # Caddy must have kept its own files in the data folder.
    if [ "$platform" = windows ]; then
        if [ -e "$(cygpath -u "${APPDATA:-/nonexistent}")/Caddy" ]; then
            row "Caddy's own folders" "FAIL: Caddy wrote into the roaming application data"
            echo "FAIL: Caddy wrote into the roaming application data folder."
            failures=$((failures + 1))
        else
            row "Caddy's own folders" "nothing written to the roaming application data"
        fi
    elif [ -e "${HOME:-/nonexistent}/.local/share/caddy" ] || [ -e "${HOME:-/nonexistent}/.config/caddy" ]; then
        row "Caddy's own folders" "FAIL: Caddy wrote into the home folder"
        echo "FAIL: Caddy wrote into the home folder."
        failures=$((failures + 1))
    else
        row "Caddy's own folders" "nothing written to the home folder's Caddy folders"
    fi

    collect_logs 1
    if [ "$failures" -ne 0 ]; then
        die "$failures check(s) failed; see the summary."
    fi
    echo "The server step passed."
}

# ---- the backup and restore drill --------------------------------------------------------------------------

drill_passed=0
drill_failed=0

drill_pass() {
    echo "PASS: $1"
    drill_passed=$((drill_passed + 1))
}

drill_fail() {
    echo "FAIL: $1"
    drill_failed=$((drill_failed + 1))
}

drill_row() {
    row "Drill: $1" "$2"
}

# One request to an install, without following redirects, with the cookie jar of the drill.
# Sets: dstatus, dlocation, dbody (a file). Extra arguments go to curl.
drill_request() {
    local method="$1" path="$2"
    shift 2
    dreq=$((dreq + 1))
    dbody="$drill_dir/body-$dreq"
    local header="$drill_dir/header-$dreq"
    dstatus="$(curl --silent --show-error --max-time 180 --request "$method" \
        --cookie "$(cpath "$djar")" --cookie-jar "$(cpath "$djar")" \
        --dump-header "$(cpath "$header")" --output "$(cpath "$dbody")" --write-out '%{http_code}' \
        "$@" "$dbase$path" 2> /dev/null)" || dstatus=000
    [ -f "$header" ] || : > "$header"
    [ -f "$dbody" ] || : > "$dbody"
    dlocation="$(grep -i '^location:' "$header" | head -n 1 | sed 's/^[^:]*:[[:space:]]*//' | tr -d '\r' || true)"
}

drill_token() {
    sed -n 's/.*name="_token"[[:space:]]*value="\([^"]*\)".*/\1/p' "$dbody" | head -n 1
}

# Checks the status of the last request and, if given, where it redirects to (a path, with or without the host).
drill_expect() {
    local name="$1" want="$2" target="${3:-}" pattern
    pattern="${target%/}"
    if [ "$dstatus" != "$want" ]; then
        drill_fail "$name (expected HTTP $want, got $dstatus)"
        return 1
    fi
    if [ -n "$target" ] && ! printf '%s' "$dlocation" | grep -Eq "^(https?://[^/]+)?${pattern}/?\$"; then
        drill_fail "$name (expected a redirect to $target, got '${dlocation:-none}')"
        return 1
    fi
    drill_pass "$name"
}

# Whether the last response body holds this text (fixed, case as given).
drill_body_has() {
    grep -qF -- "$1" "$dbody"
}

# Ends the drill early: prints what there is and fails.
drill_stop_here() {
    echo "FAIL: $1"
    drill_failed=$((drill_failed + 1))
    drill_finish
}

# Runs when the script ends for any reason after the drill began, so a stop that was not planned (a command
# that failed, "die") is a failure and the servers are stopped.
drill_on_exit() {
    local code=$?
    trap - EXIT
    if [ "$code" -ne 0 ]; then
        echo "FAIL: the drill stopped unexpectedly (exit code $code)."
        drill_failed=$((drill_failed + 1))
    fi
    drill_finish
}

drill_finish() {
    trap - EXIT
    inst_stop 2 || true
    inst_stop 1 || true
    collect_logs 1 || true
    collect_logs 2 || true
    row "Drill" "$drill_passed checks passed, $drill_failed failed"
    echo ""
    echo "Drill summary: $drill_passed passed, $drill_failed failed."
    if [ "$drill_failed" -eq 0 ]; then
        echo "Drill result: PASS"
        exit 0
    fi
    echo "Drill result: FAIL"
    exit 1
}

# The backup and restore drill. After "serve" has set install 1 up (an owner, a business name), this:
#   1. starts install 1 again, checks its scheduler started, and makes a backup key, a backup, and
#      checks the backup with the key (and its checksum without it); then stops install 1 and checks
#      its scheduler stopped with it;
#   2. starts install 2, an empty install of the same program with its own data folder (the "new
#      computer"), and restores the backup into it on the setup pages, with the key file uploaded and
#      "keep this key" ticked, as a person would; first, an upload bigger than PHP's default limit
#      goes through, which shows the upload limits were raised;
#   3. checks the restored install signs in with the owner's password and has the business name, kept
#      the key (the same key, private), backs up with it, and that the original key opens that backup;
#   4. checks that the scheduler of the restored install makes its daily backup at the time that was set a
#      few minutes ahead (ANVIL_BACKUP_TIME), which only happens if the scheduler really runs scheduled
#      commands, and that it does it with the kept key;
#   5. stops install 2 and checks its scheduler stopped with it.
# The installs run one after the other, not together, so that nothing they share (the program's unpacked
# app, the Windows launcher's habit of ending every server of the program) can be mistaken for a fault.
# Secrets (the owner's password, the key) stay in private files under the trial dir and are never printed; the
# logs are searched for the key before they are kept.
step_drill() {
    load
    [ -f "$program" ] || die "no program at $program."
    [ -s "$owner_password" ] || die "no owner password from the smoke test ($owner_password); run the serve step first."

    local d1 d2 key1 key2
    d1="$(inst_data 1)"
    d2="$(inst_data 2)"
    [ ! -e "$d2" ] || die "the second data folder already exists ($d2); the drill needs an empty one."
    [ -s "$d1/install.json" ] || die "the first install is not set up ($d1/install.json); run the serve step first."

    drill_dir="$trial_dir/drill"
    rm -rf "$drill_dir"
    mkdir -p "$drill_dir"
    chmod 700 "$drill_dir" 2> /dev/null || true
    dreq=0
    djar="$drill_dir/cookies-2"

    # The installs make their daily backup a few minutes from now, in UTC; the scheduler has to do it.
    local due
    due="$(date -u -d '+6 minutes' +%H:%M)"
    export ANVIL_BACKUP_TIMEZONE=UTC ANVIL_BACKUP_TIME="$due"
    drill_row "Daily backup time set to" "$due UTC (about 6 minutes after the drill began)"

    trap 'drill_on_exit' EXIT

    # 1. Install 1 again, with its data -----------------------------------------------------------------------------
    local elapsed
    inst_start 1 || drill_stop_here "install 1 did not start again"
    if elapsed="$(inst_wait_up 1 60)"; then
        drill_pass "install 1 starts again with its data and answers after $elapsed s"
    else
        drill_stop_here "install 1 did not answer after starting again"
    fi

    local sched1
    if sched1="$(wait_scheduler_up 1 30)"; then
        drill_pass "install 1 has its scheduler (process $sched1)"
    else
        drill_fail "install 1 has no scheduler"
        [ ! -f "$d1/logs/scheduler.log" ] || tail -n 20 "$d1/logs/scheduler.log" >&2
    fi

    # 2. A key, a backup, a check ---------------------------------------------------------------------------------------
    key1="$d1/backup.key"
    inst_artisan 1 anvil:backup:key > "$drill_dir/key-command.txt" 2>&1 || {
        cat "$drill_dir/key-command.txt" >&2
        drill_stop_here "anvil:backup:key failed"
    }
    if [ -s "$key1" ] && grep -q '^anvil-backup-key:1:' "$key1"; then
        drill_pass "a backup key file was made in the data folder"
    else
        drill_stop_here "no backup key file was made ($key1)"
    fi
    if [ "$platform" = linux ] && [ "$(stat -c %a "$key1")" != 600 ]; then
        drill_fail "the key file is private to its owner (mode is $(stat -c %a "$key1"))"
    elif [ "$platform" = linux ]; then
        drill_pass "the key file is private to its owner (mode 600)"
    fi
    if grep -q 'anvil-backup-key' "$drill_dir/key-command.txt"; then
        drill_fail "the key command did not print the key"
    else
        drill_pass "the key command did not print the key"
    fi

    inst_artisan 1 anvil:backup > "$drill_dir/backup-command.txt" 2>&1 || {
        cat "$drill_dir/backup-command.txt" >&2
        drill_stop_here "anvil:backup failed"
    }
    local backup1
    backup1="$(ls -1 "$d1"/backups/*.anvilbak 2> /dev/null | head -n 1 || true)"
    if [ -n "$backup1" ] && [ -s "$backup1" ]; then
        drill_pass "a backup was made ($(megabytes "$(wc -c < "$backup1" | tr -d ' ')"))"
    else
        drill_stop_here "no backup file was made in $d1/backups"
    fi

    if inst_artisan 1 anvil:backup:verify "$(wpath "$backup1")" "--key-file=$(wpath "$key1")" > "$drill_dir/verify-command.txt" 2>&1; then
        drill_pass "the backup verifies with the key (every block and checksum)"
    else
        cat "$drill_dir/verify-command.txt" >&2
        drill_stop_here "anvil:backup:verify failed on the new backup"
    fi
    if inst_artisan 1 anvil:backup:verify "$(wpath "$backup1")" --checksum-only > /dev/null 2>&1; then
        drill_pass "the backup's checksum is right without the key"
    else
        drill_fail "the backup's checksum is right without the key"
    fi

    # What a person takes to the other computer: the backup and a saved copy of the key.
    cp "$backup1" "$drill_dir/the.anvilbak"
    cp "$key1" "$drill_dir/saved.key"
    chmod 600 "$drill_dir/saved.key" 2> /dev/null || true

    # Install 1 stops: the "old computer" is gone. Its scheduler has to go with it.
    local gone
    inst_stop 1
    if [ -n "${sched1:-}" ]; then
        if gone="$(wait_scheduler_gone 1 "$sched1" 60)"; then
            drill_pass "install 1: the scheduler stopped $gone s after its server"
        else
            drill_fail "install 1: the scheduler was still there $gone s after its server stopped"
        fi
    fi

    # 3. The new computer: install 2, empty, the same program ------------------------------------------------------------------
    inst_start 2 || drill_stop_here "install 2 did not start"
    if elapsed="$(inst_wait_up 2 90)"; then
        drill_pass "install 2 (an empty data folder, the same program) starts and answers after $elapsed s"
    else
        drill_stop_here "install 2 did not answer"
    fi
    local sched2
    if sched2="$(wait_scheduler_up 2 30)"; then
        drill_pass "install 2 has its scheduler (process $sched2), before setup has finished"
    else
        drill_fail "install 2 has no scheduler"
        [ ! -f "$d2/logs/scheduler.log" ] || tail -n 20 "$d2/logs/scheduler.log" >&2
    fi

    dbase="$(inst_base 2)"

    drill_request GET /
    drill_expect "install 2 starts at setup, so it is empty" 302 /install || drill_finish

    drill_request GET /install
    drill_expect "the setup welcome page opens" 200 || drill_finish
    local token
    token="$(drill_token)"
    [ -n "$token" ] || drill_stop_here "the welcome page has no form token"
    [ -s "$d2/setup-code.txt" ] || drill_stop_here "the welcome page did not make setup-code.txt"
    drill_request POST /install/unlock --data-urlencode "_token=$token" --data-urlencode "code@$(cpath "$d2/setup-code.txt")"
    drill_expect "the setup code opens setup" 302 /install/database || drill_finish

    drill_request GET /install/database
    token="$(drill_token)"
    drill_request POST /install/database --data-urlencode "_token=$token" --data-urlencode "driver=sqlite" --data-urlencode "file=anvil.sqlite"
    drill_expect "the database step continues" 302 /install/owner || drill_finish

    drill_request GET /install/restore
    drill_expect "the restore page opens" 200 || drill_finish
    if drill_body_has 'This server accepts files up to 1 GB.'; then
        drill_pass "the restore page says the server accepts files up to 1 GB (the raised limit is in effect)"
    else
        drill_fail "the restore page says the server accepts files up to 1 GB (the upload limits were not raised)"
        grep -o 'This server[^.]*\.' "$dbody" | head -n 2 >&2 || true
    fi
    if drill_body_has 'Keep this key file for future backups'; then
        drill_pass "the restore page offers to keep the key file"
    else
        drill_fail "the restore page offers to keep the key file"
    fi
    if grep -E 'name="keep_key"' "$dbody" | grep -q 'checked'; then
        drill_fail "the box to keep the key file is off until it is ticked"
    else
        drill_pass "the box to keep the key file is off until it is ticked"
    fi
    token="$(drill_token)"
    [ -n "$token" ] || drill_stop_here "the restore page has no form token"

    # A file bigger than PHP's default request limit (8 MB) must reach the restore, which refuses it as not
    # being a backup. If the limits were not raised, PHP throws the whole request away instead (a 413 that the
    # page turns into "too big").
    head -c 10485760 /dev/urandom > "$drill_dir/big.anvilbak"
    drill_request POST /install/restore \
        --form "_token=$token" \
        --form "backup=@$(cpath "$drill_dir/big.anvilbak");type=application/octet-stream" \
        --form "key_file=@$(cpath "$drill_dir/saved.key");type=text/plain"
    if [ "$dstatus" = 302 ] && printf '%s' "$dlocation" | grep -Eq '/install/restore/?$'; then
        drill_request GET /install/restore
        if drill_body_has 'larger than this server accepts'; then
            drill_fail "a 10 MB upload reaches the restore (it was refused as too big for the server)"
        elif drill_body_has 'This file is not an Anvil backup.'; then
            drill_pass "a 10 MB upload reaches the restore, which refuses it as not being a backup"
        else
            drill_pass "a 10 MB upload reaches the restore, which refuses it"
        fi
    else
        drill_fail "a 10 MB upload reaches the restore (HTTP $dstatus, redirect to '${dlocation:-none}')"
    fi
    # (The refusal's message was shown on the page just fetched; the form token is from the fresh page.)
    drill_request GET /install/restore
    token="$(drill_token)"

    # The real restore: the backup, the key file, "keep this key" ticked.
    drill_request POST /install/restore \
        --form "_token=$token" \
        --form "backup=@$(cpath "$drill_dir/the.anvilbak");type=application/octet-stream" \
        --form "key_file=@$(cpath "$drill_dir/saved.key");type=text/plain" \
        --form "keep_key=1"
    drill_expect "the restore on the setup pages works and goes to the sign-in page" 302 /login || {
        drill_request GET /install/restore
        grep -o 'class="error"[^<]*<' "$dbody" | head -n 3 >&2 || true
        drill_finish
    }

    drill_request GET /login
    if drill_body_has 'Your books were restored from the backup made on'; then
        drill_pass "the sign-in page says the books were restored"
    else
        drill_fail "the sign-in page says the books were restored"
    fi
    if drill_body_has 'was kept as this install'; then
        drill_pass "the sign-in page says the key file was kept"
    else
        drill_fail "the sign-in page says the key file was kept"
    fi
    token="$(drill_token)"

    # 4. The restored install has the data -------------------------------------------------------------------------------
    drill_request POST /login \
        --data-urlencode "_token=$token" \
        --data-urlencode "email=smoke-test@example.com" \
        --data-urlencode "password@$(cpath "$owner_password")"
    drill_expect "the owner signs in to the restored install with the password they had" 302 / || drill_finish
    drill_request GET /
    drill_expect "the restored install's home page opens" 200 || drill_finish
    if drill_body_has 'Smoke Test Studio'; then
        drill_pass "the restored install has the business name"
    else
        drill_fail "the restored install has the business name (Smoke Test Studio)"
    fi
    if [ ! -e "$d2/setup-code.txt" ] && [ -s "$d2/install.json" ]; then
        drill_pass "the restored install is marked as set up, and the setup code is gone"
    else
        drill_fail "the restored install is marked as set up, and the setup code is gone"
    fi

    # 5. The kept key --------------------------------------------------------------------------------------------------------------
    key2="$d2/backup.key"
    if [ -s "$key2" ] && [ "$(grep '^anvil-backup-key:1:' "$key2")" = "$(grep '^anvil-backup-key:1:' "$key1")" ]; then
        drill_pass "the key file was kept in the data folder: the same key"
    else
        drill_fail "the key file was kept in the data folder: the same key"
    fi
    if [ "$platform" = linux ] && [ -s "$key2" ]; then
        if [ "$(stat -c %a "$key2")" = 600 ]; then
            drill_pass "the kept key file is private to its owner (mode 600)"
        else
            drill_fail "the kept key file is private to its owner (mode is $(stat -c %a "$key2"))"
        fi
    fi
    if [ -s "$d2/backup-key.json" ] && grep -q '"kept_at"' "$d2/backup-key.json"; then
        drill_pass "the kept key is recorded (backup-key.json says when)"
    else
        drill_fail "the kept key is recorded (backup-key.json says when)"
    fi

    if inst_artisan 2 anvil:backup > "$drill_dir/backup2-command.txt" 2>&1; then
        local backup2
        backup2="$(ls -1 "$d2"/backups/*.anvilbak 2> /dev/null | head -n 1 || true)"
        if [ -n "$backup2" ] && inst_artisan 2 anvil:backup:verify "$(wpath "$backup2")" "--key-file=$(wpath "$drill_dir/saved.key")" > /dev/null 2>&1; then
            drill_pass "the restored install backs up with the kept key, and the original key file opens that backup"
        else
            drill_fail "the restored install backs up with the kept key, and the original key file opens that backup"
        fi
    else
        cat "$drill_dir/backup2-command.txt" >&2
        drill_fail "the restored install backs up with the kept key"
    fi

    # 6. The scheduler makes the backup at the time that was set -------------------------------------------------------------
    # The restored install's own scheduler has to make the daily backup, with the key that was kept. That only
    # happens if the scheduler runs scheduled commands: a process that starts "schedule:run", which starts
    # "anvil:backup --scheduled" with the program's php.
    local deadline waited ok=no
    echo "Waiting for the scheduled backup at $due UTC (now $(date -u +%H:%M:%S))..."
    for waited in $(seq 1 480); do
        if grep -q '"trigger": "scheduled"' "$d2/backup-runs.json" 2> /dev/null; then
            ok=yes
            break
        fi
        sleep 1
    done
    deadline="$(date -u +%H:%M:%S)"
    if [ "$ok" = yes ]; then
        if grep -A3 '"trigger": "scheduled"' "$d2/backup-runs.json" | grep -q '"status": "failed"'; then
            drill_fail "install 2: the scheduler ran the daily backup at $due UTC, and it failed"
            grep -B1 -A6 '"trigger": "scheduled"' "$d2/backup-runs.json" | sed 's/^/    /' >&2 || true
        else
            drill_pass "install 2: the scheduler made the daily backup at $due UTC with the kept key, and it was checked"
        fi
    else
        drill_fail "install 2: the scheduler made the daily backup at $due UTC (nothing by $deadline)"
        [ ! -f "$d2/backup-runs.json" ] || sed 's/^/    /' "$d2/backup-runs.json" >&2 || true
        [ ! -f "$d2/logs/scheduler.log" ] || tail -n 25 "$d2/logs/scheduler.log" >&2
    fi
    if [ -f "$d2/logs/scheduler.log" ]; then
        # What the scheduler wrote down, for the log of the run (no secrets in it).
        tail -n 8 "$d2/logs/scheduler.log" | sed 's/^/    scheduler.log: /'
    fi

    # 7. Stop install 2, and check its scheduler stops with it ---------------------------------------------------------
    trap - EXIT
    inst_stop 2
    if [ -n "${sched2:-}" ]; then
        if gone="$(wait_scheduler_gone 2 "$sched2" 60)"; then
            drill_pass "install 2: the scheduler stopped $gone s after its server"
        else
            drill_fail "install 2: the scheduler was still there $gone s after its server stopped"
        fi
    fi

    # 8. No secret in any log --------------------------------------------------------------------------------------------------
    local payload leaked=no file
    payload="$(grep '^anvil-backup-key:1:' "$key1" | sed 's/^anvil-backup-key:1://')"
    for file in "$d1"/logs/* "$d1"/storage/logs/* "$d2"/logs/* "$d2"/storage/logs/* "$logs"/*.txt "$logs"/*.log; do
        [ -f "$file" ] || continue
        if [ -n "$payload" ] && grep -qF -- "$payload" "$file"; then
            leaked=yes
            echo "the key was found in $file" >&2
        fi
        if grep -qF -f "$owner_password" "$file"; then
            leaked=yes
            echo "the owner's password was found in $file" >&2
        fi
    done
    if [ "$leaked" = no ]; then
        drill_pass "neither the key nor the owner's password is in any log"
    else
        drill_fail "neither the key nor the owner's password is in any log"
    fi

    drill_finish
}

# Copies only log files, never the data folder, and makes sure the application
# key, the backup key and the owner's password are not in them.
collect_logs() {
    local n="${1:-1}" data destination
    data="$(inst_data "$n")"
    destination="$logs/app-logs"
    [ "$n" = 1 ] || destination="$logs/app-logs-$n"
    mkdir -p "$destination"
    cp -f "$data"/logs/*.log "$destination/" 2> /dev/null || true
    cp -f "$data"/storage/logs/*.log "$destination/" 2> /dev/null || true
    cp -f "$data"/backup-runs.json "$destination/" 2> /dev/null || true
    if [ -s "$data/app.key" ] && grep -rqF -- "$(head -n 1 "$data/app.key" | tr -d '\r')" "$logs"; then
        rm -rf "$logs"
        mkdir -p "$logs"
        echo "ERROR: the application key was found in the logs, so they were removed." >&2
        return 1
    fi
    if [ -s "$owner_password" ] && grep -rqF -f "$owner_password" "$logs"; then
        rm -rf "$logs"
        mkdir -p "$logs"
        echo "ERROR: the owner's password was found in the logs, so they were removed." >&2
        return 1
    fi
}

step_note() {
    [ -n "${1:-}" ] && [ -n "${2:-}" ] || die "usage: run-trial.sh note <label> <value>"
    [ -f "$summary" ] || die "no summary yet; run the prepare step first."
    row "$1" "$2"
}

step_summary() {
    if [ ! -f "$summary" ]; then
        echo "No summary: the trial did not get as far as the prepare step."
        return 0
    fi
    cat "$summary"
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
        cat "$summary" >> "$GITHUB_STEP_SUMMARY"
    fi
}

step="${1:-}"
[ "$#" -eq 0 ] || shift

case "$step" in
    prepare) step_prepare "$@" ;;
    extensions) step_extensions ;;
    first-run) step_first_run ;;
    validate) step_validate ;;
    serve) step_serve ;;
    drill) step_drill ;;
    note) step_note "$@" ;;
    summary) step_summary ;;
    *)
        sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
        exit 2
        ;;
esac
