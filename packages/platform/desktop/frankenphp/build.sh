#!/usr/bin/env bash
#
# build.sh - entry point for building the desktop app.
#
# Status: a gate and notes only; it builds nothing. The packages it was planned for
# are built by package/package.sh (the portable ZIPs and the Linux tarball),
# package/installer.sh (the Windows installer) and package/aur.sh (the AUR recipe),
# which the release workflow runs. What is left here is the single Linux program
# with the app embedded (Step 3, Linux), which is still a desktop trial job only.
#
# What it was meant to build:
#   Windows  a folder (an installer or a portable ZIP of it), assembled from the
#            official FrankenPHP release ZIP. Windows has no single embedded file:
#            the Windows build uses PHP's own DLLs.
#   Linux    one program with the app embedded in it, built with FrankenPHP's
#            static builder.
#
# It stops with exit code 3 unless the flag file ".toolchain-verified" sits next
# to it. Create that file by hand, and only after the toolchain trial described
# in packages/platform/desktop/README.md has passed. Git ignores the flag file.
#
# After the gate, every step below is a comment. Nothing here downloads a tool,
# runs a package manager, or builds anything.
#
# Exit codes:
#   3  the toolchain has not been verified (the flag file is missing)
#   4  the flag file exists, but no build steps are enabled yet

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
flag="$here/.toolchain-verified"

if [ ! -f "$flag" ]; then
    echo "toolchain not verified; see packages/platform/desktop/README.md" >&2
    exit 3
fi

# ---------------------------------------------------------------------------
# Planned steps. All commented out until the trial shows what really works.
# Variable names stand for the placeholders listed in packages/platform/desktop/README.md.
# ---------------------------------------------------------------------------

# Step 1. Inputs.
#   Read the target (windows or linux), the CPU (x86_64 or aarch64), the
#   version, the FrankenPHP release to use, and the output folder from the
#   environment, and stop if one is missing:
#     : "${TARGET_OS:?}" "${TARGET_CPU:?}" "${VERSION:?}" "${FRANKENPHP_TAG:?}" "${OUTPUT_DIR:?}"

# Step 2. Prepare a clean copy of the app (the same for both targets).
#   Work in a folder outside the source tree, from a copy of the repository:
#     composer install --no-dev --optimize-autoloader
#     npm ci
#     npm run build
#   Do NOT run "php artisan config:cache" (or any other cache command) here. A
#   cached configuration records the absolute paths of the machine that built it,
#   and then the app ignores the environment the launcher sets (found in the
#   October 16 Windows trial). Never ship bootstrap/cache/config.php. Route and
#   view caching are optional, and when used they must be made on the person's
#   own computer, not in this build: compiled views are stored in the data
#   folder under names made from the view's full path.
#   Composer links the packages/* folders into vendor/anvil as symbolic links
#   (composer.json asks for that), sometimes with absolute targets. Copy the
#   result with links resolved into real folders, for example with "tar -h" or
#   "cp -rL", or the copy will point back at the build machine.
#   Remove everything the running app does not need: tests, the node_modules
#   folder, development files, local .env files, any local database, the
#   storage folder (the data folder holds storage at run time), and
#   bootstrap/cache/config.php if it exists.
#   Write RELEASE.json into the app folder, with the release version, as
#   {"version": "<VERSION>"}. The Windows launcher reads it to decide when to run
#   the migrations (composer.json has no version field).

# Step 3, Windows. Assemble the folder from the official release ZIP.
#   Download the release ZIP for the chosen FrankenPHP release and check its
#   SHA-256 against the digest GitHub publishes for that release, and against the
#   digest pinned in this repository, before unpacking anything. A mismatch stops
#   the build. The same check is written out in .github/workflows/desktop-trial.yml.
#   Unpack it into the staging folder, so that the staging folder holds:
#     {{BINARY_NAME}}.exe and the DLLs next to it, php.exe, the ext folder
#     php.ini         (rendered from windows/php.ini.template)
#     Caddyfile       (rendered from Caddyfile.template)
#     launcher.ps1    (rendered from windows/launcher.ps1.template)
#     start.cmd       (rendered from windows/start.cmd.template)
#     LICENSE         (the app's license text; the release's own license files go in licenses\)
#     <id>.ico        (the app's icon, from product.json's icons folder)
#     app/            (the prepared copy from step 2)
#   package/package.sh does exactly this now (the portable ZIP, which the installer holds).
#   Keep the release's own file names for the program and its DLLs; whether the
#   program can be renamed has not been tried.

# Step 3, Linux. Build one program with the app embedded.
#   Use FrankenPHP's static builder, as its embedding documentation describes: a
#   Dockerfile that starts from the static-builder image (the glibc one, or the
#   musl one for programs that must run on musl systems), copies the prepared app
#   to dist/app, and runs
#     EMBED=dist/app/ PHP_EXTENSIONS=<the list in the README> ./build-static.sh
#   then copy the finished program out of the image (docker create, docker cp).
#   Render Caddyfile.template into the root of the prepared app first, so that the
#   embedded server loads it. List the PHP extensions explicitly; do not rely on
#   the builder to guess them from composer.json. The desktop trial workflow
#   (.github/workflows/desktop-trial.yml, job "embedded") is the working draft of
#   this step.

# Step 4. Smoke test by hand, in a throwaway user account.
#   Start the result and run packages/platform/desktop/trial/smoke.sh against it, with a fresh
#   data folder. Confirm that the server listens on the loopback address only,
#   that no admin port is open, and that the data folder is the only place it
#   writes to (on Windows, that nothing appears in the Caddy folder inside the
#   roaming application data).

# Step 5. Render the templates.
#   Replace each double-brace placeholder in the templates with its value and
#   write the result without the ".template" ending (see "Naming rule" in the
#   README). A small sed or PHP loop is enough. Run
#   "php scripts/check-templates.php" first. The Caddyfile has no run-time text to
#   fill in; Caddy reads the data folder, the app folder and the port from the
#   environment.

# Step 6. Package.
#   Windows: zip the staging folder for the portable download; compile the
#   installer script with Inno Setup, with the staging folder as its source.
#   Linux: make a flat tarball with the files listed in the README, then fill
#   in the PKGBUILD checksums from it.

# Step 7. Checksums and signing.
#   Write SHA-256 checksums for every artifact. Windows signing is a
#   placeholder until the signing service is set up. No credentials are ever
#   kept in this repository.

echo "build steps are not enabled yet; edit packages/platform/desktop/frankenphp/build.sh after the toolchain trial" >&2
exit 4
