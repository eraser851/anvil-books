# Updates

Status: built for the desktop app, and run on real FrankenPHP on GitHub by the desktop trial, on Windows and Linux, including a failed update rolled back (see [what has been checked](#what-has-been-checked)). Not yet run on a person's own desktop. There are no public releases yet, so there is nothing to update to.

This page explains how the desktop app of Anvil Books moves to a newer version without losing your books: installing an update, what happens while it runs, what it refuses, what happens when the new version does not work, and the package format and its signature. Web hosting gets an in-app update later (see [web installs](#web-installs)); [upgrading](upgrade.md) has the overview.

## In short

- **You start it, always.** The app never checks for updates and never downloads anything by itself. You download the package for your computer from the project's releases page, and install it from **Settings › Updates** or from the launcher.
- **The package is checked before anything changes.** It must be signed with a key your copy of the app trusts, every file in it must match the signed list, it must be for your computer, and it must be newer than what you have.
- **A backup comes first.** The update makes an encrypted backup of your books with your backup key, after the app has stopped and before anything is replaced. Without a backup key, no update starts.
- **Your data folder is never touched.** The program folder is swapped; your books, settings, keys, uploads and backups live in the data folder, which is never inside the program folder.
- **The old version is kept**, beside the new one, as `<program folder>.previous`.
- **If the new version does not work**, the old one is put back and your books are restored from the backup made just before, by themselves, and the app tells you plainly what happened.

## Installing an update

You need: the package for your computer (a file such as `anvil-books-0.3.1-windows-x86_64.zip` or `anvil-books-0.3.1-linux-x86_64.zip`), and a backup key (Settings › Backups › "Create a key file", with a copy saved somewhere else).

**From the app.** Open Settings › Updates (the owner only). Choose the package and "Check and prepare". The page then says which version is ready, which key it was signed with, and what "Install now" will do. "Install now" stops the app, so its window stops answering for a minute or two; reload it afterwards, and the page says how the update went. "Discard" throws a prepared update away; nothing else was changed by preparing it.

**From the command line.**

- Windows, in the program folder: `.\launcher.ps1 -Update path\to\anvil-books-0.3.1-windows-x86_64.zip`
- Linux, in the program folder: `./anvil-books-run --update path/to/anvil-books-0.3.1-linux-x86_64.zip`

Both print how it went, and exit with 0 only when the new version is installed and answers. To check a package without installing it: `.\launcher.ps1 -Artisan anvil:update FILE --check` or `./anvil-books-run --artisan anvil:update FILE --check`.

`php artisan anvil:update:status` shows the latest update; `anvil:update:discard` throws a prepared one away.

**Which installs it updates (0.4).** The same package updates every desktop install made from it:

- the portable folder, wherever it was unpacked;
- the Linux tarball's install in `~/.local/opt/anvil-books`, under its user service: the helper stops the service, swaps the folder and starts the service again;
- the Windows installer's install in `%LOCALAPPDATA%\Programs\Anvil Books`: its uninstaller lives beside the folder, so the swap does not take it away. A newer installer run over it is the other way to update, without a backup first.

Two kinds of install are not updated this way, and the app says so instead of changing anything: the AUR package (in `/opt`, which only root can write; a newer package updates it) and the container image (a new version is a new image; see [Install with Docker Compose](install/docker.md)).

## What happens, step by step

Preparing (the app does this while it runs, from the page or from `anvil:update`):

1. **Checks of your install.** It knows its own version (from `app/RELEASE.json`), setup has finished, a backup key is set and can be used, no other update is at work, and the program folder is the one this version runs from, came from a package (it holds `anvil-update.json`), is not inside the data folder or around it, and sits in a folder you may write to.
2. **Checks of the package** (see [the package](#the-package)): the signature, every file, the platform and processor, the product, and that it is newer. Going back to an older version, or installing the same one again, is refused.
3. **Unpacking** beside the program folder, as `<program folder>.next`, checking every byte against the signed list as it is written. A file that does not match stops the whole unpacking and removes what was unpacked.
4. **A record**, `update/update.json` in the data folder, says the update is prepared. It also names the two folders, but nothing trusts that: the app and the update helper work both folders out for themselves from the program folder (`<program folder>.next` and `<program folder>.previous`), and a record that names any other folder is refused before anything is moved or deleted. Prepare the update again if that happens.

Nothing in use has changed at this point. Then the launcher's update helper (Windows `launcher.ps1 -ApplyUpdate`, Linux `anvil-books-run --apply-update`) does the rest, because it has to happen with the app stopped:

5. **Stop** the scheduler and the server, and wait until the port is free.
6. **Back up** with the old version (`anvil:update:backup`): a normal encrypted backup, checked, recorded as "Before an update". Now it holds the books exactly as the new version will find them. If it cannot be made (no key, a backup already running, a full disk), the update stops here, the old version starts again, and nothing has changed.
7. **Swap**: the program folder is renamed to `<program folder>.previous` (an older `.previous` is removed first: one generation is kept), and `.next` is renamed into its place. Your shortcuts keep working, because the folder's name does not change.
8. **Start the new version** with its own launcher. Its first-run steps run its migrations (the database changes the new version needs) and record its version in `migrated-version.txt`; then it must answer its health check (`/up`), and the recorded version must be the new one.
9. **Record** the outcome. Settings › Updates shows it.

On Windows a running program and its libraries cannot be overwritten, which is why the swap happens from the launcher after the server and the scheduler have stopped, and why the folder is renamed rather than its files replaced. When the update is started from the app, the helper is started through Windows Management Instrumentation, so it is not a child of the server it stops; on Linux under systemd it is started with `systemd-run --user` as a unit of its own, so stopping the server's unit does not stop the helper, and the helper's unit is set to stop only the helper when it ends, so the new version it started keeps running. While the helper works, starting the app from its shortcut says an update is being installed.

## If the new version does not work

If the new version does not start, cannot finish its migrations, does not answer, or did not record its own version, the helper:

1. stops it;
2. renames its folder to `<program folder>.failed` (kept, for finding out what went wrong) and puts the old program folder back;
3. moves the database the new version touched into `update/failed-<version>-<time>/` in the data folder (kept, never deleted);
4. lets the old version make a new, empty database and restores your books into it from the backup made in step 6, with your backup key;
5. starts the old version, and records "did not work; put back" with the reason.

The page and the command line say it in plain words: which version failed and why, that the old version was put back and the books restored from which backup, and where the failed version's files and database were kept.

### If an update cannot be undone

Very rarely, putting the old version back can fail too (a folder in use, a full disk, a backup that cannot be restored). The record then says "did not work; needs you", and nothing more is changed automatically. Your books are safe in the backup made just before the update (the message names it). To finish by hand:

1. Stop the app (Windows `.\launcher.ps1 -Stop`; Linux stop the runner or `systemctl --user stop anvil-books`).
2. If the program folder holds the new version, rename it away, and rename `<program folder>.previous` back to the program folder's name.
3. Move `database.sqlite` out of the data folder (keep it), together with `database.sqlite-wal` and `database.sqlite-shm` if they are there (the three belong together; see [the database's extra files](databases.md#sqlites-two-extra-files)), then restore: `.\launcher.ps1 -Artisan anvil:backup:restore "<the backup>"` or `./anvil-books-run --artisan anvil:backup:restore "<the backup>"`. The launcher makes a new, empty database first.
4. Start the app as usual.

## Going back to the version before

An update is never undone by installing an older package: that is refused, because the older version cannot read a database the newer one has changed. To go back after an update that worked:

1. Stop the app.
2. Rename the program folder away and `<program folder>.previous` back (or unpack the older version's package).
3. Move `database.sqlite` out of the data folder, with `database.sqlite-wal` and `database.sqlite-shm` if they are there, and restore the backup made just before the update with the older version (a backup can only be restored by the version that made it).

That backup is kept by the [retention rules](backup-restore.md#keeping-the-right-number-retention) until the run log no longer remembers it (its last 60 runs, about two months of daily backups). Copy it somewhere else if you may want it longer.

## The package

The portable ZIP and the update package are the same file, built by `packages/platform/desktop/package/package.sh` (see [building the packages](#building-the-packages)). Its format is "anvil-update", version 1.

- **One top folder**, `anvil-books/`, so unpacking it by hand gives one folder: the program folder.
- **The program files.** Windows: FrankenPHP's release folder (the server `frankenphp.exe`, `php.exe`, PHP's DLLs, `ext\`), with `php.ini`, the `Caddyfile`, `launcher.ps1`, `start.cmd`, `README.txt`, `LICENSE` and `app\`. Linux: the server `frankenphp`, the `Caddyfile`, the runner `anvil-books-run`, `anvil-books-launch`, the menu entry `anvil-books.desktop`, `README.txt`, `LICENSE` and `app/`.
- **`anvil-update.json`, the manifest**: the format and its version, the product, the version (Semantic Versioning: `0.3.1`, `0.3.1-beta.2`), the platform (`windows` or `linux`) and processor (`x86_64`), when it was made, and for every other file its path, size, SHA-256 and mode (`0755` for a program, `0644` for the rest).
- **`anvil-update.sig`, the signature**: one line, `anvil-update-signature:1:<key id>:<signature>`, an Ed25519 signature (libsodium, which PHP already has for backups) of the text `anvil-update/1/manifest`, a line break and the manifest's exact bytes. The key id is the first 8 bytes of the SHA-256 of the public key, in hex: a label that says which key signed it, never a reason to trust it.

The updater checks, before anything is unpacked: that it is a ZIP, not encrypted, every entry inside the top folder with a name both Windows and Linux can hold (no `..`, no absolute path, no backslash or colon, no reserved device name such as `CON`, nothing that ends in a dot or a space, nothing longer than 180 characters), nothing twice even when letter case is ignored, and no links; then the signature, by one of the trusted keys, **before the manifest is even read**; then the manifest itself (strictly: every field, every limit); then that the files in the ZIP are exactly the files the manifest lists, with the listed sizes; then that the app inside says it is the version the manifest says. While unpacking, every file is counted and hashed as it is written, and a file longer than the manifest says is stopped at once.

The program files also carry `app/RELEASE.json` (`{"version": "0.3.1"}`), which is how the app and the launchers know the version.

### The trusted keys

The public keys an install trusts are in `resources/update/trusted-keys.txt` inside the app: one `anvil-update-public-key:1:<key>` line per key, with an optional label, and `#` comments. A line that is not a key makes the whole list trust nothing, so a mistake can only ever stop updates. **The file in the repository holds no key**: a copy built straight from the repository cannot install any update. The package build writes the key it signs with into its own copy. Because the list ships with the program, a new release can bring a new key, signed with a key the install already trusts; that is how a key is replaced.

### Signing

**No package has been signed with a real key, and no real key exists.** The package workflow and the desktop trial make a throwaway key for each run, and its packages trust only that key: they can update to each other, nothing else can update to them, and the secret half is deleted at the end of the run. **Decided (October 24, 2026): an offline release key held by the maintainer.** No real key exists yet; it is made before the first release, on the maintainer's own computer. How a release is signed:

- an **offline release key held by the maintainer**, kept in a password manager or on a hardware token, never in the repository or in CI;
- CI builds the packages from a tag, unsigned or with a throwaway key; the maintainer downloads them, checks them, signs the manifest on their own computer, and uploads the signed packages and `SHA256SUMS` to the release by hand;
- a **second, backup key** in the trusted list from the first release, kept somewhere else, so losing one key does not strand every install.

The alternative that was turned down, a signing key in a GitHub Actions secret behind a protected environment that needs the maintainer's approval, is easier but puts the key where a compromised workflow could use it.

**Built for it (0.4 groundwork; run only with throwaway keys):** the release workflow (`.github/workflows/release.yml`) takes the release key's and the backup key's public halves (its `trusted_public_keys` input, through `PACKAGE_TRUSTED_KEYS` in `package.sh`) and writes them into every package's trusted keys, while the run signs the packages with a throwaway key of its own; then `scripts/sign-release.php` signs the packages again, and `SHA256SUMS`, with the release key on the maintainer's computer. The steps are on the [release process](release-process.md#signing-it-offline) page.

`SHA256SUMS`, published beside the packages, lets a person check a download by hand. The signature inside the package is what the updater checks.

### Checking for updates

Not built. There are no public releases (the repository is private), and an app that looks for updates by itself is an app that talks to someone on its own, which this one does not do. The platform's configuration (`packages/platform/config/anvil.php`) has `update.check_url`, which is null; the recommendation is a "Check now" button, only ever pressed by a person, that reads the public list of GitHub Releases and says whether a newer version exists, never downloading anything without asking.

## Web installs

Not yet. The checks of the package, the backup first and the record are in the app and work anywhere; what is desktop-only is the swap, which needs a launcher outside the app. Shared hosting will need its own way (unpack beside the site, switch the document root or a symbolic link, run the migrations, check), which is Books 0.2's "an in-app update on a test host". Until then, on a web host: back up, upload the new version into a new folder, point the site at it, run `php artisan migrate --force`, and keep the old folder.

## Building the packages

`packages/platform/desktop/package/package.sh <windows|linux> <version> <program> <out-dir>` stages the app the way every desktop build does (`packages/platform/desktop/package/stage-app.sh`: links resolved, no development files, no cached configuration, `RELEASE.json` written), writes the signing key's public half into the app's trusted keys, renders the templates (the Caddyfile, the launcher or runner, `php.ini`, `start.cmd`, `README.txt`), adds the FrankenPHP program, and then `packages/platform/desktop/package/make-package.php` writes the signed manifest and the ZIP with the application's own classes, opens the result the way the updater does, and writes `SHA256SUMS`. The manually started workflow `.github/workflows/desktop-package.yml` runs it for both platforms with a throwaway key and keeps the packages as a workflow artifact for 7 days; it publishes nothing. `make-package.php key` makes a key pair, `public-key` prints a key's public half, and `check` opens a package as the updater would.

## What has been checked

- The PHP side is covered by the test suite: the version order, the signature and the trusted keys, the manifest and every path rule, the package (every refusal, the unpacking, the modes), preparing (every refusal leaves the program folder and the data folder exactly as they were), the backup before an update, the record, discarding, the page and the commands.
- The launchers' update modes and the packages were run on a Windows PC with stand-ins (a stand-in for FrankenPHP that runs PHP's built-in server, and the development PHP as the release's `php.exe`), through the same trial step the workflow runs. See the outline for what passed.
- **On GitHub (October 23, 2026), the desktop trial's update step on real FrankenPHP:** the Windows job passed all of it (the WMI start of the helper from the server, the update through Settings > Updates, the backup before it, and the failed update rolled back with the books restored). The Linux folder job installed the update, and then systemd stopped the new server as the helper's unit ended; fixed with `KillMode=process` on that unit, not yet run again.
- **On GitHub (October 27 and 28, 2026), after that fix:** the tarball trial's update installs under the real systemd user service, and the Linux folder job's forced failure is rolled back with the books restored.
- **Not run yet:** a clean machine, and a person's own desktop.
