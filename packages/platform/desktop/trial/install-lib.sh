# install-lib.sh - what the install trials share: the Linux tarball trial
# (tarball-trial.sh), the Windows installer trial (installer-trial.sh), the AUR
# package trial (aur-trial.sh) and the Docker Compose trial
# (build/docker/compose-trial.sh). A library: they source it.
#
# Status: built; the trials that use it have run on GitHub (October 2026).
#
# Every check prints a line that starts with PASS: or FAIL:, and it_finish ends the
# script with an error when one failed, so a trial step is green or clearly failing.
# The summary rows go to the GitHub step summary when there is one.
#
#   it_begin TITLE LOG_DIR      start: counters, the folder for logs and requests
#   it_pass / it_fail TEXT      one check's result
#   it_check TEXT COMMAND...    PASS when the command succeeds, FAIL otherwise
#   it_stop_here TEXT           a failed check that the rest depends on: finish now
#   it_row LABEL VALUE          a row of the summary table
#   it_finish                   print the totals and the summary, and exit 0 or 1
#   it_on_finish COMMAND        a command it_finish runs first (stop the app, keep logs)
#   it_request METHOD URL [curl arguments...]
#                               one request with the trial's cookie jar, no redirects
#                               followed; sets it_status, it_location and it_body (a file)
#   it_token                    the page's form token, from the last response
#   it_has TEXT                 whether the last response's body holds TEXT
#   it_wait_up URL SECONDS      waits for URL/up to answer; prints the seconds it took
#   it_sign_in BASE PASSWORD_FILE
#                               signs the smoke test's owner in (smoke-test@example.com)
#   it_secret_free FILE...      FAIL for (and removes) any file that holds a secret named
#                               in it_secrets (files whose first line is the secret)
#   it_ci_only                  stops unless this is CI (CI=true) or TRIAL_ALLOW_INSTALL=1:
#                               the install trials install the real product for the user
#                               they run as, which is meant for a throwaway runner only
#   it_icons_in FOLDER ID       whether a hicolor icon folder holds the app's icons, named
#                               by its id: a PNG at each of it_icon_sizes, and the SVG
#   it_no_icons_in FOLDER ID    whether no icon named by the id is left in it
#
# Paths given to curl go through it_path, which on Git Bash (Windows) gives the form
# curl understands.

it_passed=0
it_failed=0
it_title=''
it_dir=''
it_requests=0
it_jar=''
it_status=000
it_location=''
it_body=''
it_finish_hook=''
it_secrets=()
# The hicolor sizes the packages install the icons at (package/package.sh's list).
it_icon_sizes='16 24 32 48 64 128 192 256 512'

it_begin() {
    it_title="$1"
    it_dir="$2"
    mkdir -p "$it_dir/requests"
    it_jar="$it_dir/requests/cookies"
    it_summary="$it_dir/summary.md"
    if [ ! -f "$it_summary" ]; then
        {
            echo "### $it_title"
            echo ""
            echo "| Item | Result |"
            echo "|---|---|"
        } > "$it_summary"
    fi
    trap 'it_on_exit' EXIT
}

it_path() {
    if command -v cygpath > /dev/null 2>&1; then
        cygpath -m "$1"
    else
        printf '%s' "$1"
    fi
}

it_pass() {
    echo "PASS: $1"
    it_passed=$((it_passed + 1))
}

it_fail() {
    echo "FAIL: $1"
    it_failed=$((it_failed + 1))
}

it_check() {
    local name="$1"
    shift
    if "$@"; then
        it_pass "$name"
    else
        it_fail "$name"
    fi
}

it_row() {
    printf '| %s | %s |\n' "$1" "$(printf '%s' "$2" | tr '|\n' '/ ')" >> "$it_summary"
}

it_on_finish() {
    it_finish_hook="$1"
}

it_stop_here() {
    it_fail "$1"
    it_finish
}

it_on_exit() {
    local code=$?
    trap - EXIT
    if [ "$code" -ne 0 ]; then
        it_fail "the trial stopped unexpectedly (exit code $code)"
    fi
    it_finish
}

it_finish() {
    trap - EXIT
    if [ -n "$it_finish_hook" ]; then
        local hook="$it_finish_hook"
        it_finish_hook=''
        "$hook" || true
    fi
    it_row "$it_title" "$it_passed checks passed, $it_failed failed"
    echo ""
    echo "$it_title: $it_passed passed, $it_failed failed."
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
        cat "$it_summary" >> "$GITHUB_STEP_SUMMARY"
        echo "" >> "$GITHUB_STEP_SUMMARY"
    fi
    if [ "$it_failed" -eq 0 ]; then
        echo "Result: PASS"
        exit 0
    fi
    echo "Result: FAIL"
    exit 1
}

it_request() {
    local method="$1" url="$2" header
    shift 2
    it_requests=$((it_requests + 1))
    it_body="$it_dir/requests/body-$it_requests"
    header="$it_dir/requests/header-$it_requests"
    it_status="$(curl --silent --show-error --max-time 180 --request "$method" \
        --cookie "$(it_path "$it_jar")" --cookie-jar "$(it_path "$it_jar")" \
        --dump-header "$(it_path "$header")" --output "$(it_path "$it_body")" --write-out '%{http_code}' \
        "$@" "$url" 2> /dev/null)" || it_status=000
    [ -f "$header" ] || : > "$header"
    [ -f "$it_body" ] || : > "$it_body"
    it_location="$(grep -i '^location:' "$header" | head -n 1 | sed 's/^[^:]*:[[:space:]]*//' | tr -d '\r' || true)"
}

it_token() {
    sed -n 's/.*name="_token"[[:space:]]*value="\([^"]*\)".*/\1/p' "$it_body" | head -n 1
}

it_has() {
    grep -qF -- "$1" "$it_body"
}

it_now() {
    date +%s.%N
}

it_wait_up() {
    local base="$1" limit="${2:-60}" started tries
    started="$(it_now)"
    for tries in $(seq 1 $((limit * 4))); do
        if curl --silent --fail --max-time 2 --output /dev/null "$base/up"; then
            awk -v a="$started" -v b="$(it_now)" 'BEGIN { printf "%.1f", b - a }'
            return 0
        fi
        sleep 0.25
    done
    return 1
}

it_sign_in() {
    local base="$1" password="$2" token
    rm -f "$it_jar"
    it_request GET "$base/login"
    token="$(it_token)"
    [ -n "$token" ] || return 1
    it_request POST "$base/login" \
        --data-urlencode "_token=$token" \
        --data-urlencode "email=smoke-test@example.com" \
        --data-urlencode "password@$(it_path "$password")"
    [ "$it_status" = 302 ] && printf '%s' "$it_location" | grep -Eq '^(https?://[^/]+)?/?$'
}

it_secret_free() {
    local file secret value
    for file in "$@"; do
        [ -f "$file" ] || continue
        for secret in ${it_secrets[@]+"${it_secrets[@]}"}; do
            [ -s "$secret" ] || continue
            # The first line that is not a comment, without a backup key's "anvil-backup-key:1:" in front.
            value="$(tr -d '\r' < "$secret" | grep -v '^#' | grep -v '^$' | head -n 1 | sed 's/^anvil-backup-key:1://' || true)"
            [ -n "$value" ] || continue
            if grep -qF -- "$value" "$file"; then
                rm -f "$file"
                it_fail "no secret in the kept logs ($(basename "$file") held one and was removed)"
                break
            fi
        done
    done
}

it_ci_only() {
    if [ "${CI:-}" != true ] && [ "${GITHUB_ACTIONS:-}" != true ] && [ "${TRIAL_ALLOW_INSTALL:-0}" != 1 ]; then
        echo "ERROR: this trial installs the real product for the user it runs as, and is meant for a throwaway CI runner." >&2
        echo "       Set TRIAL_ALLOW_INSTALL=1 to run it anyway." >&2
        exit 2
    fi
}

it_icons_in() {
    local folder="$1" id="$2" size file
    for size in $it_icon_sizes; do
        file="$folder/${size}x$size/apps/$id.png"
        if [ ! -s "$file" ] || [ "$(head -c 4 "$file" | tail -c 3)" != PNG ]; then
            echo "missing, or not a PNG picture: $file" >&2
            return 1
        fi
    done
    file="$folder/scalable/apps/$id.svg"
    if [ ! -s "$file" ] || ! grep -q '<svg' "$file"; then
        echo "missing, or not an SVG drawing: $file" >&2
        return 1
    fi
}

it_no_icons_in() {
    [ -z "$(find "$1" -type f \( -name "$2.png" -o -name "$2.svg" \) 2> /dev/null | head -n 1)" ]
}
