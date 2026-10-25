# Release process

Status: planned; the desktop packages can be built, nothing is published

This page explains how a version of Anvil Books is made and published. Version numbers start at 0.1.0, follow Semantic Versioning, and everything before 1.0 is pre-release. No release has been made yet.

## The checklist

A release is made only when its checklist is complete: the tests pass on SQLite, MySQL 8 and MariaDB 11.8, the style and forbidden-content checks pass, the desktop trial passes on Windows and Linux, and the maintainer approves. Nothing is published without a tag that the maintainer creates by hand.

## What a release holds

- **The desktop packages**, one portable ZIP per platform: `anvil-books-<version>-windows-x86_64.zip` and `anvil-books-<version>-linux-x86_64.zip`. Each is both the portable app (unpack it and start it) and the update package the app installs (see [updates](updates.md#the-package)). They are built by `packages/platform/desktop/package/package.sh`, and by the manually started workflow `.github/workflows/desktop-package.yml`, which keeps them as a workflow artifact for 7 days and publishes nothing.
- **`SHA256SUMS`**, the SHA-256 of every package, so a download can be checked by hand.
- **The update signature** inside every package: an Ed25519 signature of its list of files, by a key the app trusts. No real key exists yet: the workflow signs with a throwaway key made for the run. Who holds the release key, and how a release is signed, is a decision for the maintainer; the recommendation (an offline key held by the maintainer, signing on their own computer, and a second backup key) is on the [updates](updates.md#signing) page.
- Planned: a software bill of materials (a list of every library inside), the web-hosting ZIP, and, from 0.4, a code-signed Windows installer (until then Windows SmartScreen warns on first start).

## Publishing (planned)

`.github/workflows/release.yml` is still a placeholder that only prints the stages: build, software bill of materials, signing, GitHub Release. When the process is approved, the build stage uses `package.sh`, the signing stage follows the signing decision, and the last stage attaches the packages, `SHA256SUMS` and the bill of materials to a GitHub Release for a tag the maintainer created. The page will also describe how the changelog is kept and how security fixes are released.

See also: [CHANGELOG](../CHANGELOG.md), [updates](updates.md), [upgrading](upgrade.md), [SECURITY](../SECURITY.md).
