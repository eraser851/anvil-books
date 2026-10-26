#!/usr/bin/env bash
#
# fetch-frankenphp.sh - downloads one official FrankenPHP release asset for a build and
# checks it before anything uses it, the way the desktop workflows always have:
#   1. the SHA-256 digest GitHub publishes for the release asset;
#   2. the download against that digest;
#   3. the build provenance FrankenPHP's own release workflow signed for it
#      (gh attestation verify, against php/frankenphp, the workflow and the tag);
#   4. for the pinned version, the pinned digest as well: a different one stops here,
#      even with its provenance verified, so a person reviews the change and moves the
#      pin.
#
# Status: built (0.4 groundwork), for the 0.4 workflows (the install trials in
# desktop-trial.yml and release.yml), which have not run yet. The older jobs of
# desktop-trial.yml and desktop-package.yml do the same steps inline.
#
# Usage:    bash packages/platform/desktop/package/fetch-frankenphp.sh <linux|windows> <tag> <dest-dir>
#
#   linux    frankenphp-linux-x86_64, written as <dest-dir>/frankenphp (runnable);
#            prints that path
#   windows  frankenphp-windows-x86_64.zip, unpacked into <dest-dir>; prints the
#            folder in it that holds frankenphp.exe and php.exe
#
# Environment: GH_TOKEN (for the GitHub API and gh), PINNED_VERSION, PINNED_DIGEST
# (Linux) and PINNED_WINDOWS_DIGEST (Windows), as the workflows set them. A line for
# the run's summary goes to GITHUB_STEP_SUMMARY when it is set.
#
# Exit codes: 0 fetched and checked, 1 a check failed (the reason is printed), 2 usage.

set -euo pipefail

die() {
    echo "ERROR: $*" >&2
    exit 1
}

[ "$#" -eq 3 ] || {
    sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//' >&2
    exit 2
}

platform="$1"
tag="$2"
dest="$3"
[[ $tag =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "the version must be a release tag such as v1.13.1, not '$tag'."
case "$platform" in
    linux)
        asset=frankenphp-linux-x86_64
        workflow=static.yaml
        pinned="${PINNED_DIGEST:-}"
        ;;
    windows)
        asset=frankenphp-windows-x86_64.zip
        workflow=windows.yaml
        pinned="${PINNED_WINDOWS_DIGEST:-}"
        ;;
    *) die "the platform is linux or windows, not '$platform'." ;;
esac
for tool in curl php gh sha256sum; do
    command -v "$tool" > /dev/null 2>&1 || die "$tool is needed."
done

mkdir -p "$dest"
dest="$(cd "$dest" && pwd)"
release="$dest/release.json"

# 1. The digest GitHub publishes for the asset.
curl --fail --silent --show-error --location \
    ${GH_TOKEN:+--header "Authorization: Bearer $GH_TOKEN"} \
    --header 'Accept: application/vnd.github+json' \
    --output "$release" \
    "https://api.github.com/repos/php/frankenphp/releases/tags/$tag"
# (PHP reads the JSON: every job that fetches has it, and jq is not on every runner.)
expected="$(php -r '$r = json_decode((string) file_get_contents($argv[1]), true); foreach ($r["assets"] ?? [] as $a) { if (($a["name"] ?? "") === $argv[2]) { echo $a["digest"] ?? ""; } }' "$release" "$asset" | tr -d '\r')"
expected="${expected#sha256:}"
[[ $expected =~ ^[0-9a-f]{64}$ ]] || die "GitHub's release data has no SHA-256 digest for $asset in $tag."

# 2. The download, against it. 3. Its provenance.
download="$dest/$asset"
curl --fail --silent --show-error --location --output "$download" \
    "https://github.com/php/frankenphp/releases/download/$tag/$asset"
echo "$expected  $download" | sha256sum --check --strict - > /dev/null || die "the download of $asset does not match the digest GitHub publishes."
gh attestation verify "$download" --repo php/frankenphp \
    --signer-workflow "php/frankenphp/.github/workflows/$workflow" --source-ref "refs/tags/$tag" > /dev/null ||
    die "the provenance of $asset could not be verified."

# 4. The pin.
how='not pinned'
if [ "$tag" = "${PINNED_VERSION:-}" ]; then
    [ "$expected" = "$pinned" ] ||
        die "the digest GitHub publishes for $tag ($expected) differs from the pinned digest ($pinned). Its provenance was verified: review the release, then move the pin."
    how='pinned'
fi
[ -z "${GITHUB_STEP_SUMMARY:-}" ] ||
    echo "FrankenPHP $tag $asset, SHA-256 $expected ($how), provenance verified" >> "$GITHUB_STEP_SUMMARY"

if [ "$platform" = linux ]; then
    mv -f "$download" "$dest/frankenphp"
    chmod 755 "$dest/frankenphp"
    printf '%s\n' "$dest/frankenphp"
    exit 0
fi

unpacked="$dest/unpacked"
rm -rf "$unpacked"
mkdir -p "$unpacked"
if command -v unzip > /dev/null 2>&1; then
    unzip -q "$download" -d "$unpacked"
else
    powershell.exe -NoProfile -NonInteractive -Command "Expand-Archive -LiteralPath '$(cygpath -w "$download")' -DestinationPath '$(cygpath -w "$unpacked")'"
fi
program="$(find "$unpacked" -name frankenphp.exe -print -quit)"
[ -n "$program" ] && [ -f "$(dirname "$program")/php.exe" ] || die "frankenphp.exe and php.exe are not in one folder of the zip."
printf '%s\n' "$(dirname "$program")"
