#!/usr/bin/env bash
#
# smoke.sh - a smoke test for a running app on the shared platform (Anvil Books),
# used by the desktop toolchain
# trial (see packages/platform/desktop/README.md and .github/workflows/desktop-trial.yml).
#
# Status: built; the desktop trial and the install trials run it on GitHub against
# the desktop builds (October 2026), and it runs against a local development server
# (php artisan serve) too.
#
# Usage:    bash packages/platform/desktop/trial/smoke.sh <base-url> <data-dir>
#   base-url  where the app answers, such as the loopback address and its port,
#             with no slash at the end
#   data-dir  the app's data folder (ANVIL_DATA_DIR), where setup writes its files
#
# Needs bash and curl, and the usual small tools (grep, sed, tr, head, mktemp), and
# php to read the product's own setup steps from product.json (see ../product.sh);
# a caller that has already read them (run-trial.sh) passes them on in
# product_setup_steps and product_setup_<step>.
# It installs nothing and writes only to a temporary folder, which it removes.
#
# It checks:
#   - /up answers 200 with the body OK;
#   - / redirects to /install;
#   - every response carries the exact Content-Security-Policy and the other
#     security headers;
#   - the pages it fetches have no inline <script> or <style>, no style
#     attribute, no on... event attribute and no javascript: link;
#   - a full walk through the setup wizard with a cookie jar and the page tokens:
#     the setup code (read from setup-code.txt in the data folder, never
#     printed), database (whatever the environment names; if it names none,
#     SQLite in anvil.sqlite), owner (name, email and a throwaway password made
#     here and never printed), business (name and address), then each of the
#     product's own steps with the answers in product.json (desktop.trial_setup;
#     for Books, the currency USD, the fiscal year from January and the chart of
#     accounts: template), and finish;
#   - finishing redirects to /login, install.json and settings.json exist in the
#     data folder, settings.json does not hold the password, the setup code is
#     gone, and /install now redirects to /login;
#   - signing in with the owner's email and password goes to the home page,
#     which loads, and signing out goes back to the sign-in page.
#
# Run it ONCE against an app that has not been set up. It finishes setup, so a
# second run against the same data folder fails at the first wizard step.
#
# Environment (optional): SMOKE_OWNER_PASSWORD_FILE names a file to keep the owner's
# throwaway password in, once the wizard walk has worked, so that the backup and
# restore drill (run-trial.sh) can sign in as the owner later. The copy is private
# to the user (mode 600) and is never printed; it is the caller's to delete. The
# owner's email is smoke-test@example.com and the business is Smoke Test Studio.
#
# Output:   one PASS: or FAIL: line per check, then a summary line.
# Exit:     0 every check passed, 1 at least one failed, 2 a usage error.

set -u

usage() {
    echo "Usage: bash packages/platform/desktop/trial/smoke.sh <base-url> <data-dir>" >&2
    echo "  Run it once, against an app that has not been set up." >&2
}

if [ "$#" -ne 2 ]; then
    usage
    exit 2
fi

base="${1%/}"

# The product's own setup steps after the business, and the answers to post, unless the caller gave them.
if [ -z "${product_setup_steps+set}" ]; then
    # shellcheck source=../product.sh
    . "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/../product.sh"
    product_load "$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)" || exit 2
fi
data="${2%/}"

case "$base" in
    http://* | https://*) ;;
    *)
        echo "ERROR: the base URL must start with http:// or https://" >&2
        usage
        exit 2
        ;;
esac

for tool in curl grep sed tr head mktemp base64; do
    if ! command -v "$tool" > /dev/null 2>&1; then
        echo "ERROR: $tool is needed and was not found." >&2
        exit 2
    fi
done

work="$(mktemp -d)" || exit 2
# The setup code, which curl reads straight from its file.
code_file="$data/setup-code.txt"
# Git Bash on Windows: give curl paths in the form Windows programs understand.
if command -v cygpath > /dev/null 2>&1; then
    work="$(cygpath -m "$work")"
    code_file="$(cygpath -m "$code_file")"
fi
trap 'rm -rf "$work"' EXIT

jar="$work/cookies"
password_file="$work/owner-password"
passed=0
failed=0
requests=0

# What the application sends. These are the values in SecureResponseHeaders.
expected_csp="default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'"
expected_headers=(
    "X-Content-Type-Options: nosniff"
    "X-Frame-Options: DENY"
    "Referrer-Policy: strict-origin-when-cross-origin"
    "Permissions-Policy: camera=(), microphone=(), geolocation=()"
    "Cross-Origin-Opener-Policy: same-origin"
)

csp_bad=()
headers_bad=()
inline_script_pages=()
inline_style_pages=()
style_attribute_pages=()
event_attribute_pages=()
javascript_link_pages=()
pages_checked=0

pass() {
    echo "PASS: $1"
    passed=$((passed + 1))
}

fail() {
    echo "FAIL: $1"
    failed=$((failed + 1))
}

# Up to three of the given items, then how many more there were.
list_some() {
    local shown=0 total="$#" text='' item
    for item in "$@"; do
        [ "$shown" -lt 3 ] || break
        text="${text:+$text; }$item"
        shown=$((shown + 1))
    done
    [ "$total" -le 3 ] || text="$text (and $((total - 3)) more)"
    printf '%s' "$text"
}

# The summary, and the exit code.
finish() {
    echo ""
    echo "Summary: $passed passed, $failed failed."
    if [ "$failed" -eq 0 ]; then
        echo "Result: PASS"
        exit 0
    fi
    echo "Result: FAIL"
    exit 1
}

# The value of a response header (case does not matter in the name) from the last response.
header_value() {
    grep -i "^$1:" "$headers_file" | head -n 1 | sed 's/^[^:]*:[[:space:]]*//' | tr -d '\r'
}

# Sends one request, without following redirects, keeping the cookie jar.
# Sets: status, location, headers_file, body_file. Extra arguments go to curl.
request() {
    local method="$1" path="$2"
    shift 2
    requests=$((requests + 1))
    headers_file="$work/headers-$requests"
    body_file="$work/body-$requests"
    status="$(curl --silent --show-error --max-time 30 --request "$method" \
        --cookie "$jar" --cookie-jar "$jar" \
        --dump-header "$headers_file" --output "$body_file" --write-out '%{http_code}' \
        "$@" "$base$path" 2> /dev/null)" || status=000
    [ -f "$headers_file" ] || : > "$headers_file"
    [ -f "$body_file" ] || : > "$body_file"
    location="$(header_value location)"

    if [ "$(header_value content-security-policy)" != "$expected_csp" ]; then
        csp_bad+=("$method $path")
    fi
    local line
    for line in "${expected_headers[@]}"; do
        if [ "$(header_value "${line%%:*}")" != "${line#*: }" ]; then
            headers_bad+=("$method $path: ${line%%:*}")
        fi
    done
}

# Checks the status, and optionally where a redirect goes (a path, with or
# without the scheme and host in front). $1 is the name of the check.
expect() {
    local name="$1" want="$2" target="${3:-}"
    # "/" and "" both mean the home page, so the pattern drops the last slash.
    local pattern="${target%/}"
    if [ "$status" != "$want" ]; then
        fail "$name (expected HTTP $want, got $status)"
        return 1
    fi
    if [ -n "$target" ] && ! printf '%s' "$location" | grep -Eq "^(https?://[^/]+)?${pattern}/?\$"; then
        fail "$name (expected a redirect to $target, got '${location:-none}')"
        return 1
    fi
    pass "$name"
}

# Looks for the markup the strict Content Security Policy forbids, in the last
# response. Tags are read whole, even when their attributes run over several lines.
check_markup() {
    local label="$1" tags
    pages_checked=$((pages_checked + 1))
    tags="$(tr '\r\n' '  ' < "$body_file" | grep -oiE '<[a-z][^>]*>' || true)"
    if printf '%s\n' "$tags" | grep -iE '^<script' | grep -ivqE '[[:space:]]src[[:space:]]*='; then
        inline_script_pages+=("$label")
    fi
    if printf '%s\n' "$tags" | grep -iqE '^<style'; then
        inline_style_pages+=("$label")
    fi
    if printf '%s\n' "$tags" | grep -iqE '[[:space:]]style[[:space:]]*='; then
        style_attribute_pages+=("$label")
    fi
    if printf '%s\n' "$tags" | grep -iqE '[[:space:]]on[a-z]+[[:space:]]*='; then
        event_attribute_pages+=("$label")
    fi
    if printf '%s\n' "$tags" | grep -iqE 'javascript:'; then
        javascript_link_pages+=("$label")
    fi
}

# The hidden page token from the form in the last response.
page_token() {
    sed -n 's/.*name="_token"[[:space:]]*value="\([^"]*\)".*/\1/p' "$body_file" | head -n 1
}

# Fetches a page, checks it loads and its markup, and leaves its form token in
# $token. A page with a form is opened with "form" as the third argument, and
# fails if it has no token.
open_page() {
    local path="$1" name="$2" kind="${3:-}"
    request GET "$path"
    expect "$name loads" 200 || return 1
    check_markup "$path"
    token="$(page_token)"
    if [ "$kind" = form ] && [ -z "$token" ]; then
        fail "$name has a form token"
        return 1
    fi
    return 0
}

# A throwaway owner password, made here and never printed. It goes to the server
# from a private file, so it is not on a command line either.
make_password() {
    local attempt candidate=''
    for attempt in 1 2 3 4 5; do
        candidate="$(head -c 96 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)"
        [ "${#candidate}" -ge 20 ] && break
        candidate=''
    done
    [ -n "$candidate" ] || return 1
    printf '%s' "$candidate" > "$password_file"
    candidate=''
}

wizard_walk() {
    # A desktop launcher that just opened a window may have left its one-time file
    # (setup-open.txt), which would let the first request from this computer into setup
    # without the code. This walk enters the code itself, as a person would, so the file
    # is put out of the way first.
    rm -f "$data/setup-open.txt"

    open_page /install "welcome page" form || return 1

    # Opening the welcome page makes the setup code. It goes to the server
    # straight from its file, so it is not printed or on a command line.
    if [ ! -s "$data/setup-code.txt" ]; then
        fail "the welcome page made setup-code.txt in the data folder"
        return 1
    fi
    pass "the welcome page made setup-code.txt in the data folder"
    request POST /install/unlock --data-urlencode "_token=$token" --data-urlencode "code@$code_file"
    expect "the setup code opens setup" 302 /install/database || return 1

    # When the environment names the database (the desktop app does), the step
    # ignores these fields; otherwise they choose SQLite in anvil.sqlite.
    open_page /install/database "database step" form || return 1
    request POST /install/database \
        --data-urlencode "_token=$token" --data-urlencode "driver=sqlite" --data-urlencode "file=anvil.sqlite"
    expect "database step continues" 302 /install/owner || return 1

    open_page /install/owner "owner step" form || return 1
    request POST /install/owner \
        --data-urlencode "_token=$token" \
        --data-urlencode "name=Smoke Test Owner" \
        --data-urlencode "email=smoke-test@example.com" \
        --data-urlencode "password@$password_file" \
        --data-urlencode "password_confirmation@$password_file"
    expect "owner step accepts a name, an email and a password" 302 /install/business || return 1

    open_page /install/business "business step" form || return 1
    request POST /install/business \
        --data-urlencode "_token=$token" \
        --data-urlencode "name=Smoke Test Studio" \
        --data-urlencode "address=1 Test Street"
    local steps=($product_setup_steps) step next answers i
    next=/install/done
    [ "${#steps[@]}" -eq 0 ] || next="/install/${steps[0]}"
    expect "business step accepts a name and an address" 302 "$next" || return 1

    # The product's own steps, each with its answers from product.json, already form-encoded.
    for i in "${!steps[@]}"; do
        step="${steps[$i]}"
        answers="product_setup_${step//-/_}"
        next=/install/done
        [ "$((i + 1))" -ge "${#steps[@]}" ] || next="/install/${steps[$((i + 1))]}"
        open_page "/install/$step" "$step step" form || return 1
        request POST "/install/$step" --data-urlencode "_token=$token" --data "${!answers}"
        expect "$step step accepts the trial's answers (${!answers})" 302 "$next" || return 1
    done

    open_page /install/done "review step" form || return 1
    request POST /install/done --data-urlencode "_token=$token"
    expect "finishing setup redirects to /login" 302 /login || return 1
    return 0
}

# ---- run ------------------------------------------------------------------

if ! make_password; then
    echo "ERROR: could not make a throwaway password (is /dev/urandom readable?)." >&2
    exit 2
fi

request GET /up
if [ "$status" = 200 ] && [ "$(tr -d '\r\n' < "$body_file")" = "OK" ]; then
    pass "/up answers 200 with the body OK"
else
    fail "/up answers 200 with the body OK (got HTTP $status)"
fi
if [ "$status" = 000 ]; then
    fail "the app answers at $base (no answer; is it running?)"
    finish
fi

request GET /
expect "/ redirects to /install" 302 /install

if wizard_walk; then
    pass "the whole setup wizard walk worked"
    if [ -n "${SMOKE_OWNER_PASSWORD_FILE:-}" ]; then
        ( umask 077; cp "$password_file" "$SMOKE_OWNER_PASSWORD_FILE" ) 2> /dev/null && chmod 600 "$SMOKE_OWNER_PASSWORD_FILE" 2> /dev/null || true
    fi
else
    fail "the setup wizard walk stopped at the step above"
fi

# What setup left behind.
if [ -s "$data/install.json" ]; then
    pass "install.json exists in the data folder"
else
    fail "install.json exists in the data folder ($data/install.json)"
fi

if [ -s "$data/settings.json" ]; then
    pass "settings.json exists in the data folder"
    if grep -qF -f "$password_file" "$data/settings.json"; then
        fail "settings.json does not hold the owner password"
    else
        pass "settings.json does not hold the owner password"
    fi
else
    fail "settings.json exists in the data folder ($data/settings.json)"
fi

if [ -e "$data/setup-code.txt" ]; then
    fail "finishing setup removed setup-code.txt"
else
    pass "finishing setup removed setup-code.txt"
fi

# After setup the wizard is closed, and the sign-in page is a page like the rest.
request GET /install
expect "/install redirects to /login once setup is finished" 302 /login
if open_page /login "the sign-in page" form; then
    request POST /login \
        --data-urlencode "_token=$token" \
        --data-urlencode "email=smoke-test@example.com" \
        --data-urlencode "password@$password_file"
    if expect "signing in as the owner goes to the home page" 302 /; then
        if open_page / "the home page" form; then
            request POST /logout --data-urlencode "_token=$token"
            expect "signing out goes to the sign-in page" 302 /login
        fi
    fi
fi

# Totals that cover every response and page above.
if [ "${#csp_bad[@]}" -eq 0 ]; then
    pass "every response carried the exact Content-Security-Policy ($requests responses)"
else
    fail "every response carried the exact Content-Security-Policy; missing or different on: $(list_some "${csp_bad[@]}")"
fi

if [ "${#headers_bad[@]}" -eq 0 ]; then
    pass "every response carried the other security headers"
else
    fail "every response carried the other security headers; missing or different: $(list_some "${headers_bad[@]}")"
fi

if [ "$pages_checked" -eq 0 ]; then
    fail "no pages were fetched, so the markup could not be checked"
else
    if [ "${#inline_script_pages[@]}" -eq 0 ]; then
        pass "no inline <script> in the pages ($pages_checked pages)"
    else
        fail "no inline <script> in the pages; found in: $(list_some "${inline_script_pages[@]}")"
    fi
    if [ "${#inline_style_pages[@]}" -eq 0 ]; then
        pass "no <style> element in the pages"
    else
        fail "no <style> element in the pages; found in: $(list_some "${inline_style_pages[@]}")"
    fi
    if [ "${#style_attribute_pages[@]}" -eq 0 ]; then
        pass "no style= attribute in the pages"
    else
        fail "no style= attribute in the pages; found in: $(list_some "${style_attribute_pages[@]}")"
    fi
    if [ "${#event_attribute_pages[@]}" -eq 0 ]; then
        pass "no on...= event attribute in the pages"
    else
        fail "no on...= event attribute in the pages; found in: $(list_some "${event_attribute_pages[@]}")"
    fi
    if [ "${#javascript_link_pages[@]}" -eq 0 ]; then
        pass "no javascript: link in the pages"
    else
        fail "no javascript: link in the pages; found in: $(list_some "${javascript_link_pages[@]}")"
    fi
fi

finish
