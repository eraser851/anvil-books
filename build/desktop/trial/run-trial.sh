#!/usr/bin/env bash
#
# run-trial.sh - the steps of the Linux desktop trial, one subcommand per step.
# The manually started workflow .github/workflows/desktop-trial.yml calls them in
# order; they can also be run by hand. See build/desktop/README.md.
#
# Status: planned; not built or tested on GitHub. It publishes nothing, creates
# no release and holds no secret.
#
# Usage:    bash build/desktop/trial/run-trial.sh <step> [argument]
#
#   prepare <folder|embedded>
#       Copies the checked-out app (after "composer install --no-dev
#       --optimize-autoloader" and "npm ci && npm run build") into a clean
#       staging copy with the symbolic links resolved, leaves out everything the
#       running app does not need, writes RELEASE.json, and renders the Caddyfile
#       and the Linux runner from their templates.
#         folder    the official release program and the app folder side by side
#                   (app in <trial dir>/install/app, program in <trial dir>/install)
#         embedded  the app is embedded in one program; the staged app is in
#                   <trial dir>/embed/app, with the Caddyfile in its root
#   extensions    asks the program which PHP extensions it has, and fails unless
#                 every extension Anvil needs is there. It asks with "php-cli -r",
#                 because php-cli on PHP 8.5 cannot run "-m" or "-v"
#   first-run     runs the rendered Linux runner with --prepare-only twice and
#                 checks what the first-run steps made, and that the second run
#                 changes nothing
#   serve         starts the rendered runner in the background, times the first
#                 answer from /up, checks it listens on 127.0.0.1 only, runs
#                 smoke.sh, makes 50 requests to the sign-in page and reads the
#                 memory use, and stops it
#   note <label> <value>   adds a row to the summary
#   summary       prints the summary (and adds it to the GitHub step summary)
#
# Environment (all optional):
#   TRIAL_DIR      where everything goes (default: $RUNNER_TEMP/anvil-trial, or /tmp/anvil-trial)
#   TRIAL_PORT     the loopback port (default: 48201)
#   TRIAL_VERSION  the version recorded for the trial (default: trial- and the short commit)
#   TRIAL_ALLOW_DEV=1  skip the check that the app was installed without development packages
#
# The program is looked for in <trial dir>/install: "frankenphp" for the folder
# mode and "anvil-books" for the embedded mode. The workflow puts it there.
#
# The throwaway data folder is <trial dir>/xdg/anvil-books-trial. Nothing is
# written outside the trial dir, except by the program under test: step "serve"
# checks that it did not write Caddy's own folders into the home folder.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"

trial_dir="${TRIAL_DIR:-${RUNNER_TEMP:-/tmp}/anvil-trial}"
port="${TRIAL_PORT:-48201}"
app_id='anvil-books'
app_dir_name='anvil-books-trial'
install="$trial_dir/install"
logs="$trial_dir/logs"
state="$trial_dir/state.env"
summary="$trial_dir/summary.md"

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
    runner="$install/$app_id-run"
    program="$install/$binary_name"
    data="$trial_dir/xdg/$app_dir_name"
}

# The environment the runner needs. The runner sets the rest itself.
runner_environment() {
    export XDG_DATA_HOME="$trial_dir/xdg"
    export ANVIL_PORT="$port"
    if [ "$mode" = folder ]; then
        export ANVIL_APP_DIR="$install/app"
    else
        unset ANVIL_APP_DIR
    fi
}

# Replaces the placeholders in a template and writes the result.
render() {
    sed \
        -e "s|{{APP_NAME}}|Anvil Books (trial)|g" \
        -e "s|{{APP_ID}}|$app_id|g" \
        -e "s|{{APP_DIR_NAME}}|$app_dir_name|g" \
        -e "s|{{BINARY_NAME}}|$binary_name|g" \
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

step_prepare() {
    local mode_arg="${1:-}"
    case "$mode_arg" in
        folder | embedded) ;;
        *) die "usage: run-trial.sh prepare <folder|embedded>" ;;
    esac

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
    fi
    render "$repo/build/desktop/linux/run.sh.template" "$install/$app_id-run"
    chmod +x "$install/$app_id-run"

    {
        echo "### Desktop trial: $mode"
        echo ""
        echo "| Item | Result |"
        echo "|---|---|"
    } > "$summary"
    row "App version recorded" "$version"
    row "Staged app size" "$(du -sk "$stage" | awk '{ printf "%.1f MB", $1 / 1024 }')"
    echo "Prepared the $mode trial in $trial_dir (staged app: $stage)."
}

step_extensions() {
    load
    [ -x "$program" ] || die "no program at $program; the workflow puts it there before this step."

    row "Program size" "$(megabytes "$(wc -c < "$program" | tr -d ' ')")"

    "$program" version > "$logs/version.txt" 2>&1 || true
    row "Program version" "$(head -n 1 "$logs/version.txt" | tr -d '|')"

    # php-cli on PHP 8.5 runs only a script or "-r" code, so the version and the
    # extension list come from code, not from "-v" and "-m". The list holds the
    # PHP extensions and then the Zend extensions (OPcache is one), as "-m" does.
    "$program" php-cli -r 'echo PHP_VERSION, PHP_EOL;' > "$logs/php-version.txt" 2>&1 || true
    row "PHP" "$(head -n 1 "$logs/php-version.txt" | tr -d '|')"

    if ! "$program" php-cli -r 'foreach ([...get_loaded_extensions(), ...get_loaded_extensions(true)] as $name) { echo $name, PHP_EOL; }' \
        2> "$logs/modules-error.txt" | tr -d '\015' > "$logs/modules.txt" || [ ! -s "$logs/modules.txt" ]; then
        row "Extensions" "FAIL: php-cli -r did not run"
        cat "$logs/modules-error.txt" >&2 || true
        die "the program's php-cli did not run."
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
    echo "All needed PHP extensions are present."
}

step_first_run() {
    load
    runner_environment
    [ -x "$runner" ] || die "no runner at $runner; run the prepare step first."
    [ -x "$program" ] || die "no program at $program."

    "$runner" --prepare-only > "$logs/first-run-1.txt" 2>&1 || {
        cat "$logs/first-run-1.txt" >&2
        [ ! -f "$data/logs/launcher.log" ] || tail -n 30 "$data/logs/launcher.log" >&2
        row "First run" "FAIL: the runner stopped; see first-run-1.txt"
        die "the first run failed."
    }

    local path
    for path in storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs logs caddy; do
        [ -d "$data/$path" ] || die "the first run did not make $data/$path"
    done
    [ -f "$data/database.sqlite" ] || die "the first run did not make the SQLite file"
    [ -s "$data/app.key" ] || die "the first run did not make the application key"
    grep -Eq '^base64:[A-Za-z0-9+/]{43}=$' "$data/app.key" || die "app.key does not hold a key of the expected form"
    if [ "$(uname -s)" = Linux ] && [ "$(stat -c %a "$data/app.key")" != 600 ]; then
        die "app.key is readable by others (mode $(stat -c %a "$data/app.key"))"
    fi
    [ "$(head -n 1 "$data/migrated-version.txt")" = "$version" ] || die "migrated-version.txt does not hold $version"
    grep -q 'Migrations: done' "$data/logs/launcher.log" || die "launcher.log does not say the migrations ran"
    if [ "$mode" = folder ]; then
        [ ! -e "$install/app/bootstrap/cache/config.php" ] || die "a cached configuration is in the app"
    fi

    # The second run must change nothing: same key, no new migration.
    local key_before key_after last_lines
    key_before="$(cat "$data/app.key")"
    "$runner" --prepare-only > "$logs/first-run-2.txt" 2>&1 || {
        cat "$logs/first-run-2.txt" >&2
        row "First run, repeated" "FAIL: the runner stopped"
        die "the second run failed."
    }
    key_after="$(cat "$data/app.key")"
    [ "$key_before" = "$key_after" ] || die "the second run changed the application key"
    last_lines="$(tail -n 5 "$data/logs/launcher.log")"
    grep -q 'Migrations: already done' <<< "$last_lines" || die "the second run did not skip the migrations"

    row "First run" "storage folders, SQLite file, application key (mode 600) and migrations done"
    row "First run, repeated" "same key, migrations skipped"
    echo "The first-run steps worked, and a repeat changed nothing."
}

now() {
    date +%s.%N
}

server_pid_now() {
    local pid=''
    if command -v pgrep > /dev/null 2>&1; then
        pid="$(pgrep -x "$binary_name" | head -n 1 || true)"
    fi
    if [ -z "$pid" ] && [ -f "$trial_dir/server.pid" ]; then
        pid="$(cat "$trial_dir/server.pid")"
    fi
    printf '%s' "$pid"
}

stop_server() {
    local pid
    pid="$(server_pid_now)"
    [ -n "$pid" ] || return 0
    kill "$pid" 2> /dev/null || true
    local waited
    for waited in 1 2 3 4 5 6 7 8 9 10; do
        kill -0 "$pid" 2> /dev/null || return 0
        sleep 0.5
    done
    kill -9 "$pid" 2> /dev/null || true
}

step_serve() {
    load
    runner_environment
    [ -x "$runner" ] || die "no runner at $runner; run the prepare step first."
    local failures=0
    local base="http://127.0.0.1:$port"

    trap stop_server EXIT

    local started
    started="$(now)"
    cd "$install"
    if command -v setsid > /dev/null 2>&1; then
        setsid "$runner" > "$logs/server-stdout.log" 2>&1 < /dev/null &
    else
        nohup "$runner" > "$logs/server-stdout.log" 2>&1 < /dev/null &
    fi
    echo $! > "$trial_dir/server.pid"
    cd "$here"

    local up=no tries
    for tries in $(seq 1 240); do
        if curl --silent --fail --max-time 2 --output /dev/null "$base/up"; then
            up=yes
            break
        fi
        sleep 0.25
    done
    local elapsed
    elapsed="$(awk -v a="$started" -v b="$(now)" 'BEGIN { printf "%.2f", b - a }')"
    if [ "$up" != yes ]; then
        echo "The server did not answer at $base/up. Its output:" >&2
        tail -n 40 "$logs/server-stdout.log" >&2 || true
        [ ! -f "$data/logs/server.log" ] || tail -n 40 "$data/logs/server.log" >&2
        [ ! -f "$data/logs/launcher.log" ] || tail -n 40 "$data/logs/launcher.log" >&2
        row "Time to the first /up" "FAIL: no answer after $elapsed s"
        collect_logs
        die "the server did not start."
    fi
    row "Time to the first /up" "$elapsed s (from starting the runner, first-run steps already done)"
    echo "The server answered after $elapsed s."

    local pid
    pid="$(server_pid_now)"

    # It must listen on 127.0.0.1 only, and have no admin port.
    if command -v ss > /dev/null 2>&1; then
        ss -ltnH > "$logs/listeners.txt" 2>&1 || true
        if ! grep -Eq "[[:space:]]127\.0\.0\.1:$port[[:space:]]" "$logs/listeners.txt"; then
            row "Listening" "FAIL: not on 127.0.0.1:$port"
            failures=$((failures + 1))
        elif grep -Eq "[[:space:]](0\.0\.0\.0|\*|\[::\]):$port[[:space:]]" "$logs/listeners.txt"; then
            row "Listening" "FAIL: also listening on every address"
            failures=$((failures + 1))
        elif grep -Eq '[:.]2019[[:space:]]' "$logs/listeners.txt"; then
            row "Listening" "FAIL: the admin port (the usual Caddy admin port) is open"
            failures=$((failures + 1))
        else
            row "Listening" "127.0.0.1 only; no admin port"
        fi
    else
        row "Listening" "not checked (ss is not available here)"
    fi

    # The smoke test, including the whole setup wizard. It runs before the timing
    # below, because the setup pages allow 60 requests a minute from one address.
    local smoke_rc=0
    bash "$here/smoke.sh" "$base" "$data" > "$logs/smoke.txt" 2>&1 || smoke_rc=$?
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
    if [ -n "$pid" ] && [ -r "/proc/$pid/status" ]; then
        local rss_kb threads
        rss_kb="$(awk '/^VmRSS:/ { print $2 }' "/proc/$pid/status")"
        threads="$(awk '/^Threads:/ { print $2 }' "/proc/$pid/status")"
        row "Memory (RSS) after 50 page loads" "$(awk -v k="${rss_kb:-0}" 'BEGIN { printf "%.0f MB", k / 1024 }')${threads:+, $threads threads}"
    else
        row "Memory (RSS) after 50 page loads" "not measured (no /proc for the server process)"
    fi

    stop_server
    trap - EXIT

    # Caddy must have kept its own files in the data folder.
    if [ -e "${HOME:-/nonexistent}/.local/share/caddy" ] || [ -e "${HOME:-/nonexistent}/.config/caddy" ]; then
        row "Caddy's own folders" "FAIL: Caddy wrote into the home folder"
        failures=$((failures + 1))
    else
        row "Caddy's own folders" "nothing written to the home folder's Caddy folders"
    fi

    collect_logs
    if [ "$failures" -ne 0 ]; then
        die "$failures check(s) failed; see the summary."
    fi
    echo "The server step passed."
}

# Copies only log files, never the data folder, and makes sure the application
# key is not in them.
collect_logs() {
    local destination="$logs/app-logs"
    mkdir -p "$destination"
    cp -f "$data"/logs/*.log "$destination/" 2> /dev/null || true
    cp -f "$data"/storage/logs/*.log "$destination/" 2> /dev/null || true
    if [ -s "$data/app.key" ] && grep -rqF -- "$(head -n 1 "$data/app.key")" "$logs"; then
        rm -rf "$logs"
        mkdir -p "$logs"
        echo "ERROR: the application key was found in the logs, so they were removed." >&2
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
    serve) step_serve ;;
    note) step_note "$@" ;;
    summary) step_summary ;;
    *)
        sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
        exit 2
        ;;
esac
