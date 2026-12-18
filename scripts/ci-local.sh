#!/usr/bin/env bash
# ci-local.sh - runs the project's checks on this computer, one after another,
# the same way the planned CI workflow will (bash: Linux, macOS, Git Bash on Windows).
#
# Usage:   bash scripts/ci-local.sh
# Needs:   php, composer, npm and git on PATH. The MySQL and MariaDB legs also need a
#          database server and the ANVIL_CI_* variables described in scripts/README.md.
# Output:  one PASS:, FAIL: or SKIP: line per step, then a summary. The first failing
#          step prints the end of its output and stops the run.
# Exit codes: 0 every step passed or was skipped, 1 a step failed, 2 a tool is missing.
# Behaves like ci-local.ps1: same steps, same output.
#
# There are no secrets in this file. Database values come only from the ANVIL_CI_*
# environment variables, and are never printed.

set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)" || exit 2
cd "$ROOT" || exit 2

TOTAL_STEPS=13
LOG_TAIL_LINES=60

PASSED=0
FAILED=0
SKIPPED=0
FAILED_STEP=""

LOG="$(mktemp)"
SQLITE_FILE=""
cleanup() {
    rm -f "$LOG"
    if [ -n "$SQLITE_FILE" ]; then rm -f "$SQLITE_FILE"; fi
}
trap cleanup EXIT

# ---- tools --------------------------------------------------------------------

missing=""
for tool in php composer npm git; do
    if ! command -v "$tool" >/dev/null 2>&1; then missing="${missing:+$missing, }$tool"; fi
done
if [ -n "$missing" ]; then
    echo "ERROR: not found on PATH: $missing. Install PHP 8.3 or newer, Composer, Node.js with npm, and Git, and put them on PATH." >&2
    exit 2
fi

# ---- helpers ------------------------------------------------------------------

# Runs one command and adds its output to the step log. Returns its exit status.
# With "quiet" as the first word the output is kept only if the command fails.
run_cmd() {
    local quiet=0
    if [ "$1" = "quiet" ]; then quiet=1; shift; fi
    local out code
    out="$("$@" 2>&1)"
    code=$?
    if [ "$code" -ne 0 ] || [ "$quiet" -eq 0 ]; then
        printf '$ %s\n' "$*" >> "$LOG"
        if [ -n "$out" ]; then printf '%s\n' "$out" >> "$LOG"; fi
        if [ "$code" -ne 0 ]; then printf '(exit code %s)\n' "$code" >> "$LOG"; fi
    fi
    return "$code"
}

# Runs one step (a function). Returns 0 if it passed.
run_step() {
    local name="$1"
    shift
    : > "$LOG"
    if "$@"; then
        echo "PASS: $name"
        PASSED=$((PASSED + 1))
        return 0
    fi
    echo "FAIL: $name"
    FAILED=$((FAILED + 1))
    FAILED_STEP="$name"
    tail -n "$LOG_TAIL_LINES" "$LOG" | sed 's/^/    /'
    return 1
}

write_summary() {
    local not_run=$((TOTAL_STEPS - PASSED - FAILED - SKIPPED))
    echo ""
    echo "Summary: $PASSED passed, $FAILED failed, $SKIPPED skipped, $not_run not run ($TOTAL_STEPS steps)."
    echo "Result: $1"
}

stop_run() {
    write_summary "FAIL (stopped at: $FAILED_STEP)"
    exit 1
}

present() {
    [ -n "$(printf '%s' "${!1:-}" | tr -d '[:space:]')" ]
}

# ---- steps --------------------------------------------------------------------

step_composer_validate() {
    run_cmd composer validate --strict --no-interaction
}

step_php_syntax() {
    local files file status=0
    files="$(find app packages config routes database tests -type f -name '*.php' \
        -not -path '*/vendor/*' -not -path '*/node_modules/*' 2>/dev/null | LC_ALL=C sort)"
    if [ -z "$files" ]; then
        echo "No PHP files found." >> "$LOG"
        return 1
    fi
    while IFS= read -r file; do
        run_cmd quiet php -l "$file" || { status=1; break; }
    done <<< "$files"
    return "$status"
}

step_pint() {
    run_cmd php vendor/bin/pint --test
}

step_views() {
    local status=0
    run_cmd php artisan view:cache || status=1
    run_cmd php artisan view:clear || status=1
    return "$status"
}

step_tests_sqlite() {
    (
        export ANVIL_TEST_DB=sqlite
        unset ANVIL_TEST_DB_ALLOW_WIPE DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD DB_SOCKET DB_URL
        run_cmd php artisan test
    )
}

# The test suite on MySQL or MariaDB: $1 label, $2 engine, $3 prefix of the ANVIL_CI_* variables.
run_server_leg() {
    local label="$1" engine="$2" prefix="$3"
    local host="${prefix}_HOST" database="${prefix}_DATABASE" username="${prefix}_USERNAME"

    if ! present "$host" || ! present "$database" || ! present "$username"; then
        echo "SKIP: $label leg (set $host, $database, $username)"
        SKIPPED=$((SKIPPED + 1))
        return 0
    fi

    run_step "tests on $label" step_tests_server "$engine" "$prefix"
}

# $1 engine (mysql or mariadb), $2 prefix of the ANVIL_CI_* variables. The database
# values come only from those variables, and nothing about them is printed.
step_tests_server() {
    local engine="$1" prefix="$2"
    local host="${prefix}_HOST" database="${prefix}_DATABASE" username="${prefix}_USERNAME"
    local port="${prefix}_PORT" password="${prefix}_PASSWORD"
    (
        unset DB_PORT DB_PASSWORD DB_SOCKET DB_URL
        export ANVIL_TEST_DB="$engine"
        export ANVIL_TEST_DB_ALLOW_WIPE=1
        export DB_HOST="${!host}"
        export DB_DATABASE="${!database}"
        export DB_USERNAME="${!username}"
        if present "$port"; then export DB_PORT="${!port}"; fi
        if present "$password"; then export DB_PASSWORD="${!password}"; fi
        run_cmd php artisan test
    )
}

step_fingerprint() {
    SQLITE_FILE="$(mktemp)"
    # Git Bash on Windows: give PHP a path in the form Windows programs understand.
    if command -v cygpath >/dev/null 2>&1; then SQLITE_FILE="$(cygpath -m "$SQLITE_FILE")"; fi
    (
        export DB_CONNECTION=sqlite
        export DB_DATABASE="$SQLITE_FILE"
        unset DB_HOST DB_PORT DB_USERNAME DB_PASSWORD DB_SOCKET DB_URL
        run_cmd php artisan migrate --force --no-interaction &&
            run_cmd php artisan anvil:schema:fingerprint --check
    )
    local status=$?
    rm -f "$SQLITE_FILE"
    SQLITE_FILE=""
    return "$status"
}

step_build() {
    run_cmd npm run build
}

step_contrast() {
    run_cmd php artisan anvil:contrast
}

step_links_templates() {
    run_cmd php scripts/check-links.php &&
        run_cmd php scripts/check-templates.php &&
        run_cmd php scripts/bill-of-materials.php check-notices &&
        run_cmd php scripts/check-actions.php --report &&
        run_cmd php scripts/check-clock.php &&
        run_cmd php scripts/check-ledger-writes.php &&
        run_cmd php scripts/check-docs.php
}

step_scan() {
    local denylist="${ANVIL_DENYLIST:-}"
    if [ -z "$(printf '%s' "$denylist" | tr -d '[:space:]')" ]; then
        denylist="$(dirname "$ROOT")/.private/denylist.txt"
    fi

    if [ -f "$denylist" ]; then
        run_cmd bash scripts/scan-forbidden.sh --require-denylist
    else
        echo "NOTE: private denylist not found at $denylist; the scan runs without --require-denylist."
        printf 'NOTE: private denylist not found at %s; the scan ran without --require-denylist.\n' "$denylist" >> "$LOG"
        run_cmd bash scripts/scan-forbidden.sh
    fi
}

step_audits() {
    run_cmd composer audit --no-interaction &&
        run_cmd npm audit --audit-level=high
}

# ---- run ----------------------------------------------------------------------

echo "Anvil local CI"
echo ""

run_step "composer validate --strict" step_composer_validate || stop_run
run_step "PHP syntax (php -l)" step_php_syntax || stop_run
run_step "code style (pint --test)" step_pint || stop_run
run_step "compiled views (view:cache, view:clear)" step_views || stop_run
run_step "tests on SQLite" step_tests_sqlite || stop_run
run_server_leg "MySQL" "mysql" "ANVIL_CI_MYSQL" || stop_run
run_server_leg "MariaDB" "mariadb" "ANVIL_CI_MARIADB" || stop_run
run_step "schema fingerprint (fresh SQLite migrate, --check)" step_fingerprint || stop_run
run_step "front-end build (npm run build)" step_build || stop_run
run_step "palette contrast (anvil:contrast)" step_contrast || stop_run
run_step "Markdown links, build templates, notices, workflow actions, the clock, the ledger writes and the docs" step_links_templates || stop_run
run_step "forbidden-content scan" step_scan || stop_run
run_step "dependency audits (composer audit, npm audit)" step_audits || stop_run

write_summary "PASS"
exit 0
