#!/usr/bin/env bash
#
# compose-trial.sh - the Docker Compose trial: the Compose file build-image.sh
# rendered, brought up with the image it built, checked, set up through the smoke
# test, restarted with its data kept, and taken down with its volumes.
#
# Status: built; its results on GitHub are not recorded here yet. The manually started
# workflow .github/workflows/desktop-trial.yml runs it (the "docker" job), once with
# SQLite (the default) and once with the optional MariaDB service switched on the way
# the Compose file's own comment says. It publishes nothing.
#
# Usage:    bash build/docker/compose-trial.sh <out-dir> <sqlite|mariadb>
#   <out-dir>  the folder build-image.sh wrote compose.yml into; the image it built must
#              be in docker
#
# It runs only in CI (CI=true) or with TRIAL_ALLOW_INSTALL=1: it uses the product's real
# Compose project, volume and port, and needs sudo to read the volume's files.
#
# The checks (each prints PASS: or FAIL:): the app's health check turns healthy; /up
# answers on the host's port; the port is published on 127.0.0.1 only; a request for a
# host name that is not listed is refused (421) while 127.0.0.1 and localhost are
# answered; a sign-in form of 11 MB is refused as too big (413); the app runs as
# an ordinary user with no capabilities; its data is in the named volume, with the
# application key private (and, with MariaDB, no SQLite file); the "setup-code" command
# prints the code setup asks for; setup and sign-in pass the smoke test through the
# published port; "artisan" makes a backup key and a backup in the volume; after
# "docker compose down" and "up" the data is kept and the owner signs in; nothing
# secret is in the container's output; "down -v" removes the volumes.
#
# Environment: TRIAL_DIR (default: $RUNNER_TEMP/anvil-compose-trial).

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
desktop="$repo/packages/platform/desktop"

# shellcheck source=../../packages/platform/desktop/product.sh
. "$desktop/product.sh"
# shellcheck source=../../packages/platform/desktop/trial/install-lib.sh
. "$desktop/trial/install-lib.sh"

die() {
    echo "ERROR: $*" >&2
    exit 1
}

[ "$#" -eq 2 ] || die "usage: compose-trial.sh <out-dir> <sqlite|mariadb>"
out="$(cd "$1" && pwd)"
database="$2"
case "$database" in
    sqlite | mariadb) ;;
    *) die "the database is sqlite or mariadb, not '$database'." ;;
esac
[ -f "$out/compose.yml" ] || die "there is no compose.yml in $out; run build-image.sh first."

product_load "$repo" || die "the product's names could not be read from product.json."
work="${TRIAL_DIR:-${RUNNER_TEMP:-/tmp}/anvil-compose-trial}/$database"
project_dir="$work/project"
base="http://127.0.0.1:$product_port"
container_data="/var/lib/$product_id"
volume="${product_id}_$product_id-data"

it_ci_only
rm -rf "$work"
mkdir -p "$project_dir" "$work/logs" "$work/secrets"
chmod 700 "$work/secrets"
it_begin "Docker Compose trial ($database)" "$work"

cp "$out/compose.yml" "$project_dir/compose.yml"
if [ "$database" = mariadb ]; then
    # Exactly what the Compose file's comment tells a person to do.
    sed -i 's/^\( *\)#db /\1/' "$project_dir/compose.yml"
    ANVIL_DB_PASSWORD="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
    export ANVIL_DB_PASSWORD
    printf '%s\n' "$ANVIL_DB_PASSWORD" > "$work/secrets/db-password"
fi

compose() {
    (cd "$project_dir" && docker compose "$@")
}

on_finish() {
    compose logs --no-color > "$work/logs/compose.log" 2>&1 || true
    it_secret_free "$work/logs/compose.log"
    compose down -v > /dev/null 2>&1 || true
}
it_on_finish on_finish

health() {
    docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{end}}' "$(compose ps -q "$1")" 2> /dev/null || true
}

wait_healthy() {
    local tries
    for tries in $(seq 1 120); do
        [ "$(health app)" = healthy ] && return 0
        sleep 2
    done
    return 1
}

published_on_loopback_only() {
    local published
    published="$(compose port app 8080 2> /dev/null || true)"
    [ "$published" = "127.0.0.1:$product_port" ]
}

runs_unprivileged() {
    [ "$(compose exec -T app id -u | tr -d '\r')" != 0 ] &&
        compose exec -T app grep -q '^CapEff:[[:space:]]*0*$' /proc/1/status
}

volume_dir() {
    docker volume inspect --format '{{.Mountpoint}}' "$volume"
}

key_private() {
    [ "$(compose exec -T app stat -c '%a' "$container_data/app.key" | tr -d '\r')" = 600 ]
}

sqlite_as_expected() {
    if [ "$database" = sqlite ]; then
        compose exec -T app test -s "$container_data/database.sqlite"
    else
        ! compose exec -T app test -e "$container_data/database.sqlite"
    fi
}

# The status the app gives a request that asks for it by this host name.
status_for_name() {
    curl --silent --max-time 10 --output /dev/null --write-out '%{http_code}' --header "Host: $1" "$base/up" 2> /dev/null || true
}

wrong_name_refused() {
    [ "$(status_for_name wrong.example.test)" = 421 ] && [ "$(status_for_name "wrong.example.test:$product_port")" = 421 ]
}

own_names_answered() {
    [ "$(status_for_name "127.0.0.1:$product_port")" = 200 ] && [ "$(status_for_name localhost)" = 200 ]
}

# A sign-in form of 11 MB, from someone who is not signed in: refused as too big (413),
# and not let through to the sign-in page (which would answer 419 or a redirect).
oversized_sign_in_refused() {
    local body="$work/oversized-body" status
    head -c $((11 * 1024 * 1024)) /dev/zero | tr '\0' 'a' > "$body"
    status="$(curl --silent --max-time 60 --output /dev/null --write-out '%{http_code}' \
        --header 'Content-Type: application/x-www-form-urlencoded' --header 'Expect:' --data-binary "@$body" "$base/login" 2> /dev/null || true)"
    rm -f "$body"
    [ "$status" = 413 ]
}

# The same form at an ordinary size is not refused for its size.
ordinary_sign_in_not_refused_for_size() {
    local status
    status="$(curl --silent --max-time 20 --output /dev/null --write-out '%{http_code}' --data 'email=nobody%40example.test&password=wrong' "$base/login" 2> /dev/null || true)"
    [ -n "$status" ] && [ "$status" != 413 ] && [ "$status" != 000 ]
}

setup_code_matches() {
    local printed file
    printed="$(compose exec -T app "$product_id" setup-code 2> /dev/null | tr -d '\r\n ')"
    file="$(sudo cat "$data/setup-code.txt" 2> /dev/null | tr -d '\r\n ')"
    [ -n "$printed" ] && [ "$printed" = "$file" ]
}

backups_in_volume() {
    sudo sh -c "ls '$data'/backups/* > /dev/null 2>&1"
}

signs_in_with_business() {
    it_sign_in "$base" "$work/secrets/owner-password" || return 1
    it_request GET "$base/"
    it_has 'Smoke Test Studio'
}

# 1. Up, and healthy.
compose down -v > /dev/null 2>&1 || true
if compose up -d > "$work/logs/up.log" 2>&1; then
    it_pass "docker compose up -d starts the app$([ "$database" = mariadb ] && echo ' and MariaDB')"
else
    cat "$work/logs/up.log"
    it_stop_here "docker compose up -d starts it"
fi
started="$(it_now)"
if wait_healthy; then
    it_pass "the app's health check turns healthy ($(awk -v a="$started" -v b="$(it_now)" 'BEGIN { printf "%.0f", b - a }') s)"
else
    compose logs --no-color app | tail -n 40
    it_stop_here "the app's health check turns healthy"
fi
if [ "$database" = mariadb ]; then
    it_check "the MariaDB service is healthy" test "$(health db)" = healthy
fi
it_check "/up answers on the host's port" curl --silent --fail --max-time 5 --output /dev/null "$base/up"
it_check "the port is published on 127.0.0.1 only" published_on_loopback_only
it_check "a request for a host name that is not listed (ANVIL_HOST) is refused with 421" wrong_name_refused
it_check "127.0.0.1 and localhost are answered" own_names_answered
it_check "a sign-in form of 11 MB is refused with 413" oversized_sign_in_refused
it_check "a sign-in form of an ordinary size is not refused for its size" ordinary_sign_in_not_refused_for_size
it_check "/up still answers after the oversized request" curl --silent --fail --max-time 5 --output /dev/null "$base/up"
it_check "the app runs as an ordinary user, with no capabilities" runs_unprivileged
data="$(volume_dir)"
it_check "its data is in the named volume $volume" test -n "$data"
it_check "the application key in the volume is private to the app's user" key_private
if [ "$database" = sqlite ]; then
    it_check "the SQLite database is in the volume" sqlite_as_expected
else
    it_check "there is no SQLite file: the database is MariaDB" sqlite_as_expected
fi
it_check "\"$product_id setup-code\" prints the code the setup pages ask for" setup_code_matches

# 2. Setup through the published port. The volume belongs to the container's user, so the smoke test reads it as root.
if sudo env "PATH=$PATH" SMOKE_OWNER_PASSWORD_FILE="$work/secrets/owner-password" \
    bash "$desktop/trial/smoke.sh" "$base" "$data" > "$work/logs/smoke.log" 2>&1; then
    it_pass "setup and sign-in pass the smoke test through the published port ($(grep -c '^PASS:' "$work/logs/smoke.log") checks)"
else
    grep '^FAIL:' "$work/logs/smoke.log" || tail -n 20 "$work/logs/smoke.log"
    it_fail "setup and sign-in pass the smoke test"
fi
sudo chown "$(id -u):$(id -g)" "$work/secrets/owner-password" 2> /dev/null || true
sudo cat "$data/app.key" > "$work/secrets/app.key" 2> /dev/null || true
it_secrets=("$work/secrets/app.key" "$work/secrets/owner-password")
[ "$database" = sqlite ] || it_secrets+=("$work/secrets/db-password")

# 3. Commands by hand.
if compose exec -T app "$product_id" artisan anvil:backup:key > "$work/logs/backup-key.log" 2>&1 &&
    compose exec -T app "$product_id" artisan anvil:backup > "$work/logs/backup.log" 2>&1 && backups_in_volume; then
    it_pass "\"$product_id artisan\" makes a backup key and a backup, in the volume"
else
    tail -n 10 "$work/logs/backup-key.log" "$work/logs/backup.log" || true
    it_fail "\"$product_id artisan\" makes a backup key and a backup, in the volume"
fi

# 4. Down and up again: the data is kept.
compose down > "$work/logs/down.log" 2>&1 || it_fail "docker compose down"
it_check "docker compose down keeps the volume" docker volume inspect "$volume"
compose up -d > "$work/logs/up-again.log" 2>&1 || it_fail "docker compose up -d again"
if wait_healthy; then
    it_pass "it comes up healthy again"
else
    it_fail "it comes up healthy again"
fi
it_request GET "$base/"
it_check "after the restart the app goes to the sign-in page (setup is kept)" test "$it_status" = 302
it_check "the owner signs in with the same password, and the business name is there" signs_in_with_business

# 5. Down with the volumes.
compose logs --no-color > "$work/logs/compose.log" 2>&1 || true
it_secret_free "$work/logs/compose.log"
compose down -v > "$work/logs/down-v.log" 2>&1 || it_fail "docker compose down -v"
it_check "docker compose down -v removes the data volume" bash -c "! docker volume inspect '$volume' > /dev/null 2>&1"

it_on_finish ''
it_finish
