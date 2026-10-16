#!/usr/bin/env bash
#
# build.sh - entry point for building the single-binary desktop app.
#
# Status: planned; not built or tested. This script builds nothing yet.
#
# It stops with exit code 3 unless the flag file ".toolchain-verified" sits next
# to it. Create that file by hand, and only after the toolchain trial described
# in build/desktop/README.md has passed. Git ignores the flag file.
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
    echo "toolchain not verified; see build/desktop/README.md" >&2
    exit 3
fi

# ---------------------------------------------------------------------------
# Planned steps. All commented out until the trial shows what really works.
# Variable names stand for the placeholders listed in build/desktop/README.md.
# ---------------------------------------------------------------------------

# Step 1. Inputs.
#   Read the target (windows or linux), the CPU (x86_64 or aarch64), the
#   version, and the output folder from the environment, and stop if one is
#   missing:
#     : "${TARGET_OS:?}" "${TARGET_CPU:?}" "${VERSION:?}" "${OUTPUT_DIR:?}"

# Step 2. Prepare a clean copy of the app.
#   Copy the repository into a work folder outside the source tree, then:
#     composer install --no-dev --optimize-autoloader
#     npm ci
#     npm run build
#   Remove everything the running app does not need: tests, the node_modules
#   folder, development files, local .env files, and any local database.

# Step 3. Build the single binary with the app embedded.
#   Use FrankenPHP's static build, with the work folder as the app to embed and
#   the PHP extensions the app needs. The exact tool, the way to embed the app,
#   the extension list and the Windows route are all unverified (see item 1 in
#   build/desktop/README.md). Do not write the commands until they have been
#   run once by hand and the result recorded.

# Step 4. Smoke test the binary by hand, in a throwaway user account.
#   Start it, ask the health route for an answer, and stop it. Confirm that it
#   listens on the loopback address only and that the data folder is the only
#   place it writes to.

# Step 5. Render the templates.
#   Replace each double-brace placeholder in the templates with its value and
#   write the result without the ".template" ending (see "Naming rule" in the
#   README). A small sed or PHP loop is enough. Run
#   "php scripts/check-templates.php" first.

# Step 6. Package.
#   Windows: put the binary, launcher, start file, license and icon into the
#   staging folder; zip it for the portable download; compile the installer
#   script with Inno Setup.
#   Linux: make a flat tarball with the files listed in the README, then fill
#   in the PKGBUILD checksums from it.

# Step 7. Checksums and signing.
#   Write SHA-256 checksums for every artifact. Windows signing is a
#   placeholder until the signing service is set up. No credentials are ever
#   kept in this repository.

echo "build steps are not enabled yet; edit build/desktop/frankenphp/build.sh after the toolchain trial" >&2
exit 4
