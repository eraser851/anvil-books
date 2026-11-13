# Release process

Status: written for the first public release. The release workflow has run on GitHub (October 27, 2026: `0.4.0-preview.1`, build only, every job green); it builds everything and **publishes nothing**; no release has been made, the repository is private, and **no real signing key exists**. Version numbers start at 0.1.0, follow Semantic Versioning, and everything before 1.0 is pre-release; while the 0.4 groundwork lands the versions are `0.4.0-preview.N` (plan decision P9), and 0.4.0 itself needs the signed installer and a public release.

This page says how a version of Anvil Books is built, checked, signed offline and uploaded. The building and the checking can be done today; the signing and the upload wait for the first public release.

## The checklist

A release is made only when its checklist is complete:

1. the tests pass on SQLite, MySQL 8 and MariaDB 11.8, and the style, forbidden-content, link and template checks pass. `php scripts/check-actions.php` (without `--report`) passes too: every third-party action the workflows use is named by a full commit hash, so a moved tag cannot change what the build runs. **Not yet true:** `shivammathur/setup-php` is still named by tag in 12 places, and CI only lists them (see [the workflow actions check](../scripts/README.md#the-workflow-actions-check));
2. the desktop trial passes on GitHub, every job: the folder, embedded and Windows jobs of 0.3, and the install trials of 0.4 (the `tarball`, `aur`, `installer` and `docker` jobs);
3. the release workflow builds the version (below), and its artifact checks out;
4. the maintainer approves, and signs (below). Nothing is published without a tag the maintainer creates by hand.

## What a release holds

One run of `.github/workflows/release.yml` builds every file a release holds, and keeps them as one workflow artifact, `anvil-books-<version>-release`, for 7 days:

| File | What it is |
|---|---|
| `anvil-books-<version>-windows-x86_64.zip` | The Windows portable package. It is also the update package: Settings › Updates installs exactly this file (see [updates](updates.md#the-package)). |
| `anvil-books-<version>-linux-x86_64.zip` | The Linux portable package, and the Linux update package. |
| `anvil-books-<version>-linux-x86_64.tar.gz` | The Linux tarball: the same program folder, with `install.sh` and `uninstall.sh` (see [Install on Linux](install/linux.md)). |
| `anvil-books-<version>-windows-x86_64-setup.exe` | The Windows installer: Inno Setup, per user, with no administrator rights. **Not code-signed** until the open-source signing program is set up, which needs the public repository (see [Install on Windows](install/windows.md)). |
| `anvil-books-bin-<pkgver>-1-x86_64.pkg.tar.zst` | The AUR package, built with `makepkg` in an Arch Linux container. |
| `anvil-books-<version>-aur-recipe.tar.gz` | Its recipe: `PKGBUILD`, `anvil-books.install` and `.SRCINFO`. **It is not uploaded to the AUR**; that waits for the public repository (P5). |
| `anvil-books-<version>-docker-image.tar.gz` | The container image (`docker load -i` reads it), built on FrankenPHP's official image (see [Install with Docker Compose](install/docker.md)). |
| `anvil-books-<version>-compose.yml` | The Compose file for it. |
| `anvil-books-<version>-sbom.cdx.json` | The software bill of materials: CycloneDX 1.6 JSON, from the Composer and npm lock files, the FrankenPHP release (with its assets' checksums) and the container's base image (with its digest). Made by `scripts/bill-of-materials.php`, which needs no dependency (P6). |
| `anvil-books-<version>-THIRD-PARTY-NOTICES.txt` | The third-party notices: every shipped package with its license, the license texts the installed packages carry, FrankenPHP's own license, and the license texts of everything built into FrankenPHP (PHP, Caddy, Go's runtime, and the Linux program's libraries and PHP extensions), gathered once per pinned FrankenPHP version in `packages/platform/desktop/notices` (CI checks that the pinned version has its folder). |
| `SHA256SUMS` | The SHA-256 of every file above. |
| `ci-public-key.txt` | The public half of the run's throwaway signing key, for the signing step only. **Not for publishing.** |

The workflow runs only when someone starts it by hand (Actions → **Release (build only, publishes nothing)** → Run workflow). It can only read the repository, uses no secret, creates no release or tag, and uploads to no registry and not to the AUR. Its inputs:

- **version**, such as `0.4.0-preview.1`;
- **frankenphp_version**, `v1.13.1` today: the program is fetched and checked as the desktop workflows fetch it (the digest GitHub publishes, the pinned digest, and the provenance FrankenPHP's own release workflows sign);
- **docker_base_image**, `dunglas/frankenphp:1.13.1-php8.5` today; pin it to a digest (`...@sha256:...`) once a run has recorded one;
- **trusted_public_keys**: the public keys the update packages trust (below). Left empty, the packages trust the run's throwaway key only, as the Desktop packages workflow's do: fine for trying a build, never for a release.

## Building a release

1. Check the [checklist](#the-checklist)'s first two items.
2. Start the release workflow with the version and, for a real release, the release key's and the backup key's public halves in **trusted_public_keys** (two `anvil-update-public-key:1:...` lines, separated by a space). The packages then trust those two keys and not the throwaway key the run signs them with.
3. When it is green, download the artifact and unpack it into a folder of its own, on the computer that holds the release key.
4. Check it: `sha256sum --check SHA256SUMS` (Linux; on Windows, `Get-FileHash` for each file). Read the run's summary page: the FrankenPHP digests and whether they were pinned, the container's base image, and the throwaway key's id.

## Signing it offline

**Decided October 24, 2026: an offline release key held by the maintainer** (see [updates](updates.md#signing)), with a second, backup key in the trusted list from the first release. No real key exists yet; it is made before the first release, on the maintainer's own computer, and never goes into the repository or CI:

```bash
php packages/platform/desktop/package/make-package.php key release-signing.key release-public.txt
```

Keep the secret file in a password manager or on a hardware token, and the public line where the release workflow can be given it. Make the backup key the same way and keep it somewhere else.

To sign a downloaded release, from a checkout of the same version (after `composer install`):

```bash
php scripts/sign-release.php sign <the release folder> <path to release-signing.key> --also-trust <path to the backup key's public file>
```

`--also-trust` names the public key file of one more key the packages are meant to trust: the backup key. Give it once for each such key, and leave it out if there is none.

It changes nothing until every check has passed:

1. every file `SHA256SUMS` lists is there and matches it;
2. each update package opens the way the updater opens it, signed by the run's throwaway key (`ci-public-key.txt`), and its own list of trusted keys is printed, every key in it, on a line that starts with `KEY:`. The list must be exactly the keys you expect: the key you are signing with, and each key you named with `--also-trust`. A package built without your key in **trusted_public_keys** is refused, because an install of it could never take the next release. A package whose list holds any other key is refused too: the list was written by the build, on a computer that is not yours, and whoever holds an extra key could sign an update that every install of this release would accept. Read the printed keys yourself as well, and compare them with the ones you keep;
3. each package is written again, with the same files and the same manifest, signed with your key, and opened again trusting only that key;
4. `SHA256SUMS` is written again with the new checksums and signed: `SHA256SUMS.sig` (an Ed25519 signature, in the same key format as the update packages'), and `release-public-key.txt` gets your key's public half.

Then check the result as anyone could:

```bash
php scripts/sign-release.php verify <the release folder> release-public-key.txt
```

The copies of the program folder inside the tarball, the installer, the AUR package and the image keep the signature the run made. Nothing checks that copy (the updater checks only the package it is given), and `SHA256SUMS.sig` covers those files. The installer is not code-signed: that is the separate open-source signing program, applied for once the repository is public.

## Uploading it (at the first public release)

Not done yet, and not automated. Once the repository is public:

1. The maintainer creates the tag (`v<version>`) by hand and a GitHub Release for it.
2. They upload, by hand, every file of the signed folder except `ci-public-key.txt`: the packages, the installer, the AUR package and its recipe, the image and the Compose file, the bill of materials, the notices, `SHA256SUMS`, `SHA256SUMS.sig` and `release-public-key.txt`. The public key is also published in the repository and the docs, so it does not rest on the release page alone.
3. The AUR recipe is rendered again with the tarball's download address (`PACKAGE_RELEASE_URL=<address> bash packages/platform/desktop/package/aur.sh <the tarball> <folder>`), checked with `makepkg`, and pushed to the AUR by the maintainer (P5).
4. The changelog's "Unreleased" section becomes the version's.

## What has been checked

- The scripts on their own: the bill of materials and the signing (`tests/Feature/Release`, with throwaway keys made in a temporary folder), the packages built with a stand-in program on a Windows PC (the ZIPs, the tarball, the rendered installer script).
- **On GitHub (October 27, 2026):** the release workflow built `0.4.0-preview.1` on `main` and published nothing: both portable packages and the tarball, the installer compiled by Inno Setup, the AUR package built by `makepkg`, the image built by Docker on FrankenPHP's official image by its digest, the bill of materials and the notices, with the update packages signed by a throwaway key made and deleted in the run. The desktop trial's install jobs installed, updated and removed the installer, the tarball and the AUR package (October 28).
- **Not done yet:** a signing with a real key (none exists), and the first public release.

See also: [CHANGELOG](../CHANGELOG.md), [updates](updates.md), [upgrading](upgrade.md), [SECURITY](../SECURITY.md), [the desktop build](../packages/platform/desktop/README.md#the-install-paths-04).
