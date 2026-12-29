# Release process

Status: written for the first public release. The release workflow has run on GitHub (October 27, 2026: `0.4.0-preview.1`, build only, every job green, when it still built every format); it **publishes nothing**; no release has been made, the repository is private, and **no real signing key exists**. Version numbers start at 0.1.0, follow Semantic Versioning, and everything before 1.0 is pre-release; previews are numbered `MAJOR.MINOR.PATCH-preview.N`, such as `0.5.0-preview.1`.

**What a release offers: two formats.** The Windows installer and the Linux tarball, with the update packages those two installs take. The other formats the project can build (the portable ZIP as an install, the AUR package, the Docker image, the single embedded Linux program and the Omarchy integration) stay in the tree and in the desktop trial, and are **not yet released**: the release workflow does not build them and the install pages do not offer them.

This page says how a version of Anvil Books is built, checked, signed offline and uploaded. The building and the checking can be done today; the signing and the upload wait for the first public release.

## The checklist

A release is made only when its checklist is complete:

1. the whole CI passes: the tests on SQLite, MySQL 8 and MariaDB 11.8 on PHP 8.3 and 8.4, the whole browser test, and the style, forbidden-content, link, docs and template checks. The release workflow runs it first and builds nothing unless it passes (see [what CI runs](#what-ci-runs-and-what-it-costs)). `php scripts/check-actions.php` (without `--report`) passes too: every third-party action the workflows use is named by a full commit hash, so a moved tag cannot change what the build runs. **Not yet true:** `shivammathur/setup-php` is still named by tag in 12 places, and CI only lists them (see [the workflow actions check](../scripts/README.md#the-workflow-actions-check));
2. the desktop trial passes on GitHub, every job: the folder, embedded and Windows jobs, and the install trials (the `tarball`, `aur`, `installer` and `docker` jobs; the formats that are not yet released are still tried, so they keep working);
3. for a public release, the project contact address is set: `contact.email` in `product.json` and the address in `CODE_OF_CONDUCT.md`, in place of the placeholder that stands there until then. `php scripts/check-docs.php --public-release` checks it, and the release workflow runs it for a public release (see below);
4. the release workflow builds the version (below), and its artifact checks out;
5. the maintainer approves, and signs (below). Nothing is published without a tag the maintainer creates by hand.

## What a release holds

One run of `.github/workflows/release.yml` builds every file a release holds, and keeps them as one workflow artifact, `anvil-books-<version>-release`, for 7 days:

| File | What it is |
|---|---|
| `anvil-books-<version>-windows-x86_64-setup.exe` | The Windows installer: Inno Setup, per user, with no administrator rights. **Not code-signed** until the open-source signing program is set up, which needs the public repository (see [Install on Windows](install/windows.md)). |
| `anvil-books-<version>-linux-x86_64.tar.gz` | The Linux tarball: the program folder, with `install.sh` and `uninstall.sh` (see [Install on Linux](install/linux.md)). |
| `anvil-books-<version>-windows-x86_64.zip` | The Windows update package: Settings › Updates installs exactly this file on an install made by the installer (see [updates](updates.md#the-package)). It can also be unpacked and run as a portable folder, but a release does not offer it as a way to install. |
| `anvil-books-<version>-linux-x86_64.zip` | The Linux update package, for an install made from the tarball. |
| `anvil-books-<version>-sbom.cdx.json` | The software bill of materials: CycloneDX 1.6 JSON, from the Composer and npm lock files and the FrankenPHP release (with its assets' checksums). Made by `scripts/bill-of-materials.php`, which needs no dependency. |
| `anvil-books-<version>-THIRD-PARTY-NOTICES.txt` | The third-party notices: every shipped package with its license (the PHP packages, and the npm packages, which include the fonts), the license texts the installed packages carry, FrankenPHP's own license, and the license texts of everything built into FrankenPHP (PHP, Caddy, Go's runtime, and the Linux program's libraries and PHP extensions), gathered once per pinned FrankenPHP version in `packages/platform/desktop/notices` (CI checks that the pinned version has its folder). |
| `SHA256SUMS` | The SHA-256 of every file above. |
| `ci-public-key.txt` | The public half of the run's throwaway signing key, for the signing step only. **Not for publishing.** |

The formats that are not yet released are built elsewhere, for trying only: the portable ZIPs by the Desktop packages workflow (`.github/workflows/desktop-package.yml`), and the AUR package, the Docker image and the embedded program by the desktop trial. None of them is part of a release.

The workflow runs only when someone starts it by hand (Actions → **Release (build only, publishes nothing)** → Run workflow). It first runs the whole CI (`ci.yml`, called by the release workflow), and builds nothing unless it passes. It can only read the repository, uses no secret, creates no release or tag, and uploads to no registry. Its inputs:

- **version**, such as `0.4.0-preview.1`;
- **frankenphp_version**, `v1.13.1` today: the program is fetched and checked as the desktop workflows fetch it (the digest GitHub publishes, the pinned digest, and the provenance FrankenPHP's own release workflows sign);
- **trusted_public_keys**: the public keys the update packages trust (below). Left empty, the packages trust the run's throwaway key only, as the Desktop packages workflow's do: fine for trying a build, never for a release;
- **public_release**: tick it for a public release. The build then stops unless the project contact address is set (`php scripts/check-docs.php --public-release`). A version without a label, such as `1.0.0`, is always treated as public; a preview is not, unless this is ticked.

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

The copies of the program folder inside the tarball and the installer keep the signature the run made. Nothing checks that copy (the updater checks only the package it is given), and `SHA256SUMS.sig` covers those files. The installer is not code-signed: that is the separate open-source signing program, applied for once the repository is public.

## Uploading it (at the first public release)

Not done yet, and not automated. Once the repository is public:

1. The maintainer creates the tag (`v<version>`) by hand and a GitHub Release for it.
2. They upload, by hand, every file of the signed folder except `ci-public-key.txt`: the installer, the tarball, the two update packages, the bill of materials, the notices, `SHA256SUMS`, `SHA256SUMS.sig` and `release-public-key.txt`. The public key is also published in the repository and the docs, so it does not rest on the release page alone.
3. The changelog's "Unreleased" section becomes the version's.

The AUR package is not uploaded: it is not yet released. When it is, its recipe is rendered with the tarball's download address (`PACKAGE_RELEASE_URL=<address> bash packages/platform/desktop/package/aur.sh <the tarball> <folder>`), checked with `makepkg`, and pushed to the AUR by the maintainer.

## What has been checked

- The scripts on their own: the bill of materials and the signing (`tests/Feature/Release`, with throwaway keys made in a temporary folder), the packages built with a stand-in program on a Windows PC (the ZIPs, the tarball, the rendered installer script).
- **On GitHub (October 27, 2026), when the release workflow still built every format:** it built `0.4.0-preview.1` on `main` and published nothing: both portable packages and the tarball, the installer compiled by Inno Setup, the AUR package built by `makepkg`, the image built by Docker on FrankenPHP's official image by its digest, the bill of materials and the notices, with the update packages signed by a throwaway key made and deleted in the run. The desktop trial's install jobs installed, updated and removed the installer, the tarball and the AUR package (October 28).
- **Not done yet:** a signing with a real key (none exists), and the first public release. The release workflow in its present shape (the whole CI first, then the two formats and their update packages) has not been run on GitHub.

## What CI runs, and what it costs

GitHub counts Actions minutes for each job, rounded up to the whole minute. The workflow `.github/workflows/ci.yml` is shaped so that an ordinary push costs one job:

| When | What runs |
|---|---|
| A push to `main` | The checks job only. It runs the tests on SQLite with PHP 8.4, and every check. A push to any other branch runs nothing. |
| A pull request | Everything, once: the checks, the other five test legs (PHP 8.3 on SQLite, MySQL and MariaDB; PHP 8.4 on MySQL and MariaDB), the browser test's sample, and the sign-off check. Only the `pull_request` event runs it, so a branch with a pull request is not run twice. |
| By hand (Actions › CI › Run workflow) | The checks, every test leg and the browser test's sample. With the box "whole_browser_matrix" ticked ("Also run the whole browser matrix"), the whole matrix instead of the sample, in six parts side by side with one small job that checks the parts add up to every theme, mode and width and that none has a finding. |
| Nightly (06:17 UTC) | The checks and every test leg (SQLite, MySQL and MariaDB), but only when `main` has a commit from the last 24 hours; otherwise one small job finds that out and nothing else runs. The PHP 8.4 MySQL and MariaDB legs also run the ledger's, invoicing's and expenses' generated books longer (four seeds of 1,000 steps each; see [databases.md](databases.md)). Never the browser job. |
| Before a release | Everything, with the whole browser test in its six parts: the release workflow calls CI first and asks for the whole matrix. |

The whole matrix is run on a developer's computer before each commit that touches the screens (`npm run build`, then `npm run test:browser`, with `ANVIL_PHP` naming PHP if it is not on your PATH; about two and a quarter hours on December 23, 2026, when it had 196 page states; it has 520 now, and has not been timed with them); that, and the sample on pull requests, is what catches a problem now.

A newer run of the same kind for the same branch or pull request cancels the one still running. Dependabot opens at most one pull request a month for each kind of dependency (PHP, JavaScript, GitHub Actions), with every update of that kind in it; security updates still come as soon as they are published.

**Expected minutes per push to `main`**, worked out from the jobs' time limits in the workflow (a job is stopped at its limit, so a run costs at most that) and the durations on record: the whole browser test took 32 minutes on November 13, 2026 and 40.6 minutes in the nightly of November 14, 2026, and on November 17, 2026 the nightly was stopped at the old 45-minute limit. The sample's limit is 90 minutes since December 28, 2026: with the pages of bills in it, that day's run by hand was stopped at 45, and Recurring adds a sixth install to replay. Estimates add a seventh, with 23 page states, and three more in an install that was there. Counted in the test on December 29, 2026, there are 520 page states: 8,320 renders of the sample, which at the speeds on record on GitHub, 108 to 144 renders a minute, take 58 to 77 minutes. The whole matrix was 23,520 renders on December 23, 2026 (196 page states in 120 theme, mode and width cells), which one job would have needed 163 to 218 minutes for, past the limit of 120; it is 62,400 now. So since that day it runs in six parts of 20 cells each (`--shard=1/6` to `6/6`; 10,400 renders each now, expected to take 72 to 96 minutes, with a limit of 120), and `tests/browser/shards.cjs` then checks that the six reports are all there, that no cell was run twice, that together they are every cell, and that none has a finding. A part that fails does not stop the others. Anvil Keep splits its own, larger matrix into eight parts in the same way. The other jobs' real durations are not recorded here, so their figures are upper limits.

| | Jobs | At most |
|---|---|---|
| Before: a push to `main` | checks (20), six test legs (6 × 20), the whole browser test (45; 32 on record) | 185 minutes |
| Before: a push to a branch with a pull request | the same, twice: once for the push, once for the pull request (the browser test as its sample) | about 370 minutes |
| Now: a push to `main` | checks (20) | 20 minutes |
| Now: a pull request | checks (20), the SQLite test leg (20), two MariaDB test legs (2 × 120), two MySQL test legs (2 × 210), the browser test's sample (90), the sign-off check (5) | 795 minutes |
| Now: nightly, when `main` changed that day | the small `changes` job (5), checks (20), the SQLite test leg (20), the two PHP 8.3 database legs (120 on MariaDB, 210 on MySQL), the two PHP 8.4 database legs with the longer generated books (150 and 240) | 765 minutes |
| Now: nightly, when `main` did not change | the small `changes` job (5) | 5 minutes |
| Now: by hand | checks (20), the SQLite test leg (20), two MariaDB test legs (2 × 120), two MySQL test legs (2 × 210), the browser test's sample (90); with the box ticked, the behaviours test alone in that job (90), the whole browser test in six parts (6 × 120) and the job that adds them up (5) | 790 minutes, or 1,515 (about 200 of browser test expected) |
| Now: before a release | checks (20), the SQLite test leg (20), two MariaDB test legs (2 × 120), two MySQL test legs (2 × 210), the behaviours test (90), the whole browser test in six parts (6 × 120) and the job that adds them up (5) | 1,515 minutes (about 200 of browser test expected) |

The MySQL and MariaDB legs' limit went from 20 to 60 minutes on December 20, 2026 (90 for the nightly's two PHP 8.4 legs): with invoicing's tests in the suite, that day's nightly was stopped at 20 minutes on all four, the MariaDB legs within a dozen test classes of the end (about 19 minutes in) and the MySQL legs about two thirds through. These are limits, not what a run costs. The durations on record, from the two runs by hand of December 20 and 21, 2026: a MariaDB leg took 13 to 27 minutes; a MySQL leg took 32, 36 and 37 minutes, and once (PHP 8.4, December 21) was stopped at 60 with no test failing and about nine tenths of the suite done, every test having taken about twice as long as on the other MySQL leg of the same run. So the MySQL legs' limit went to 90 minutes on December 21, 2026 (120 for the nightly's PHP 8.4 leg), and MySQL's data folder is kept in memory in CI, as in Anvil Keep; with that, in the run by hand and the nightly of December 21, 2026 (the first two whole runs to pass), a MySQL leg took 26 to 31 minutes and a MariaDB leg 14 to 20, the nightly's longer generated books included. That is little faster than the 32 minutes before, so the leg stopped at 60 was more likely a slow runner than a slow disk. The MySQL legs' limit went to 150 minutes on December 23, 2026 (180 for the nightly's PHP 8.4 leg): with the bank's tables and the bank start in the suite, that day's run by hand took 85 and 88 minutes on MySQL (59 and 49 in the run before it; 25 and 41 on MariaDB), and the tests of the import and of matching were not in it yet. With the bank's services in the suite, the run by hand of December 24, 2026 took 68 and 110 minutes on MySQL and 56 on MariaDB, and the other MariaDB leg was stopped at its limit of 60. So the limits went to 120 minutes on MariaDB and 210 on MySQL on December 24, 2026 (150 and 240 for the nightly's PHP 8.4 legs). With the bank's pages and the random bank books in the suite, the run by hand of December 25, 2026 took 78 and 92 minutes on MySQL and 38 and 53 on MariaDB, and the behaviours test with the accessibility sample took 38 of its 45.

See also: [CHANGELOG](../CHANGELOG.md), [updates](updates.md), [upgrading](upgrade.md), [SECURITY](../SECURITY.md), [the desktop build](../packages/platform/desktop/README.md#the-install-paths-04).
