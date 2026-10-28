# stage-app.sh - the copy of the app that every desktop build ships. A library:
# trial/run-trial.sh and package/package.sh source it and call stage_app.
#
# Status: built; every desktop build on GitHub stages its app with it (the trial, the
# Desktop packages workflow, the install trials and the release workflow).
#
#   stage_app REPO STAGE VERSION
#
# Copies the checked-out app in REPO (after "composer install --no-dev
# --optimize-autoloader" and "npm ci && npm run build") into the empty folder
# STAGE, the way packages/platform/desktop/README.md ("Building the app") says:
#   - with the symbolic links resolved: Composer links packages/* into vendor/anvil,
#     and the copy must not point back at the build machine (on Windows Composer
#     makes junctions, which are copied in as real folders here);
#   - leaving out what the running app does not need, local environment files and
#     databases, the storage folder (the data folder holds it at run time), the
#     repository's top-level build/ folder (never public/build, the compiled
#     front end: without it every page fails) and this desktop build itself
#     (packages/platform/desktop, also reached through vendor/anvil/platform);
#   - with no cached configuration, route list or event list (they hold absolute
#     paths of the machine that made them);
#   - with RELEASE.json saying VERSION, which config/anvil.php and the launchers read.
#
# It returns non-zero with a message on standard error if the copy is not right.

stage_app() {
    local repo="$1" stage="$2" version="$3" package inside=''

    mkdir -p "$stage" || return 1

    # A STAGE built inside REPO (the package workflow writes to ./dist in its checkout) is left out of the copy,
    # with the top-level folder it is in, or the copy reads its own output as it is written: the Desktop
    # packages workflow's first run (October 25, 2026) stopped with "file changed as we read it", and its
    # Windows package had already taken in the half-built folder. ./dist is left out in any case.
    stage="$(cd "$stage" && pwd)" || return 1
    case "$stage/" in
        "$repo/"?*) inside="${stage#"$repo/"}"; inside="./${inside%%/*}" ;;
    esac

    tar -ch -C "$repo" \
        --exclude='./.git' --exclude='./.github' --exclude='./node_modules' \
        --exclude='./tests' --exclude='./docs' --exclude='./build' --exclude='./scripts' \
        --exclude='./storage' --exclude='./.env' --exclude='./.env.*' \
        --exclude='./public/hot' --exclude='./.phpunit.cache' --exclude='./.phpunit.result.cache' \
        --exclude='./RELEASE.json' --exclude='*.sqlite' --exclude='./dist' \
        --exclude='./packages/platform/desktop' --exclude='./vendor/anvil/platform/desktop' \
        ${inside:+--exclude="$inside"} \
        -f - . | tar -x -C "$stage" || return 1

    # A cached configuration, route list or event list must not be shipped.
    rm -f "$stage"/bootstrap/cache/config.php "$stage"/bootstrap/cache/routes*.php "$stage"/bootstrap/cache/events.php
    mkdir -p "$stage/bootstrap/cache"
    if [ -e "$stage/.env" ]; then
        echo "ERROR: a .env file is in the staged app" >&2
        return 1
    fi

    # Where the copy above did not turn a link into a real folder, copy the package in. (The staged
    # folders are removed here, never the checkout's.)
    for package in core platform ui; do
        if [ -L "$stage/vendor/anvil/$package" ] || [ ! -f "$stage/vendor/anvil/$package/composer.json" ]; then
            rm -rf "$stage/vendor/anvil/$package"
            mkdir -p "$stage/vendor/anvil"
            cp -R "$repo/packages/$package" "$stage/vendor/anvil/$package" || return 1
        fi
    done
    rm -rf "$stage/vendor/anvil/platform/desktop"
    if [ -L "$stage/vendor/anvil/core" ] || [ ! -f "$stage/vendor/anvil/core/composer.json" ]; then
        echo "ERROR: vendor/anvil/core is missing or still a symbolic link in the staged app" >&2
        return 1
    fi

    printf '{ "version": "%s" }\n' "$version" > "$stage/RELEASE.json"
}
