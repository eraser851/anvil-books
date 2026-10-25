# Install on Linux

Status: planned. **Nothing is installable yet, and there is no download.** No tarball, no package and no release exists. What exists is a set of build templates and the results of a trial that ran on GitHub, recorded below.

This page will explain how to install the Anvil Books desktop app on Linux. The plan is one program that you start from your application menu: PHP, the web server and the app are all inside that one file. It runs on your own computer, listens only to that computer, and keeps your data in your home folder. Planned ways to get it are a plain tarball (a single compressed archive), a desktop entry (the menu icon), an optional per-user background service (a small program that starts when you log in, using systemd, and needs no administrator rights), and a package for the Arch User Repository (AUR, the community package source for Arch Linux).

What happens when you start it: the service runs a small runner script, which prepares your data folder (it creates the folders the app writes to, an empty SQLite database file and a private application key, and brings the database up to date) and then starts the server. Each step is safe to repeat, so the runner does the same at every start, and it writes what it did to a log file in the data folder. Starting the service never waits for the server. The plan is that the server's settings come from a Caddyfile embedded in the program with the app, so Caddy keeps its own files in your data folder and not in your home folder's Caddy folders.

Only Linux gets the single file. On Windows the server comes as a folder (see [Install on Windows](windows.md)).

## The portable ZIP and updates (built, not released)

For 0.3 there is also a portable ZIP with the folder layout (the official FrankenPHP program with the app beside it, not the single file): it can be built (`packages/platform/desktop/package/package.sh`, or the manually started workflow `desktop-package.yml`), but none has been published. Unpack it with `unzip` anywhere in your home folder and run `./anvil-books-run` in the `anvil-books` folder; it runs in the foreground and serves the app on 127.0.0.1. Its `README.txt` says how to start and update it. The same ZIP is the update package: a newer one is installed from Settings › Updates, or with `./anvil-books-run --update <the package>.zip`. The update checks the package's signature and every file in it, makes a backup of your books first, keeps the old folder beside the new one as `<folder>.previous`, and puts the old version and your books back by itself if the new version does not work. See [updates](../updates.md). On Linux this has only been checked for syntax and in a partial run with stand-ins; the desktop trial's update step is its first real run.

## What the trial has shown

The trial is a workflow that is started by hand on GitHub, `.github/workflows/desktop-trial.yml`. It runs on GitHub's Ubuntu runner (x86_64), uses the official FrankenPHP program for Linux, and runs the checks in `packages/platform/desktop/trial/run-trial.sh` for two ways of holding the app. Several runs stopped on problems that were then fixed (see [php-cli on Linux](../../packages/platform/desktop/README.md#php-cli-on-linux)). On **October 20, 2026** the fourth run passed **both jobs**, as reported by the project owner ([details](../../packages/platform/desktop/README.md#linux-trial-passed-october-20-2026)):

- **The folder layout:** the official FrankenPHP v1.13.1 program (its checksum pinned), with the app in a folder beside it.
- **The single program:** one program built with FrankenPHP's static builder, with the app inside it.

In both layouts, every check passed:

- Every PHP extension Anvil needs is present.
- The runner's first-run steps work, and running them again changes nothing: the storage folders, the SQLite file, the application key (readable by you only), the migrations and the setup code. They run through the program's own `php-cli` and the app's `artisan.php`.
- The server answers on 127.0.0.1 only, and no admin port is open.
- The project's smoke test passes: setup with the code read from the data folder, then signing in and signing out.
- Caddy wrote nothing into the home folder.

The figures from the run's summaries (program size, build time, timings, memory) were not copied into the project's notes.

## Backups on the desktop (planned)

None of this has been tried on a real desktop. The app has the pieces, and the templates are wired to use most of them:

- **The app runs its own scheduler.** A desktop has no cron, so the runner starts a small scheduler in the background just before the server (`artisan.php anvil:scheduler`). Once a minute it runs Laravel's scheduler, which makes the daily backup and runs the hourly catch-up check. It takes a lock so two never run, writes `logs/scheduler.log` in the data folder, and ends by itself when the server it belongs to is gone (under systemd it is also stopped with the service). The single program has no `php` for the scheduled commands to be started with, so the runner makes a one-line script, `bin/php` in the data folder, that runs the program's own `php-cli`. See [the desktop app's own scheduler](../backup-restore.md#the-desktop-apps-own-scheduler). It is tested in PHP and was run on a Windows PC beside PHP's built-in server; the runner's part has not run in a desktop trial, and the next trial is the first time the single program's version of it is tried.
- **A missed backup is still made up.** A computer that is switched off at the daily backup time makes no backup then. The runner also starts a check in the background each time the app starts (once setup has finished), as a fallback: it makes the daily backup when the daily time has passed and there is none from the last 24 hours. See [a missed backup](../backup-restore.md#a-missed-backup-the-catch-up-check).
- **The key.** The home page tells you to make a backup key and, once you have, to save a copy of it somewhere other than the computer, until you say you have.
- **A restore without a terminal.** On a new computer, the setup pages have a "restore it" link that takes the backup file and the key file or passphrase in the browser (see [restoring on the setup pages](../backup-restore.md#restoring-on-the-setup-pages)).
- **The upload limit (not tried).** The Linux program has no `php.ini`, so PHP's defaults would apply to it (2 MB for a file, 8 MB for a request), and a backup bigger than that would be refused by the restore page, with a message that names the limit. The Windows `php.ini` template raises them. For Linux the Caddyfile now raises them with `php_ini` lines in the `frankenphp` block of the global options. That has not been tried: FrankenPHP stops with an error on a setting it does not know, so the next desktop trial checks the file with `validate` before it starts a server with it, and reads the limit off the restore page. Until it has passed, restore a bigger backup with the runner's `--artisan` mode: `anvil-books-run --artisan anvil:backup:restore FILE --key-file=KEY`.
- **Keeping the key.** If you restore with a key file, a box on the restore page offers to **keep that key file** as the new install's backup key, so it goes on making backups with the key you already have (it is off unless you tick it; see [keeping the key file after a restore](../backup-restore.md#keeping-the-key-file-after-a-restore)).

## What has not been tried

These are open, and nothing on this page should be read as saying they work. The list is in [the build notes](../../packages/platform/desktop/README.md#still-open).

- A real desktop session: the menu entry, the user service under systemd, the app window, and Omarchy. The trial did not cover these.
- Other kinds of computer: arm64, and musl-based systems other than the official program's own. The trial is x86_64, and the single program it builds is for glibc systems.
- Packaging: the AUR package recipe and the tarball are plans, and nothing in the repository builds them.
- Whether the single program uses the Caddyfile embedded in it, or only its own listen flag. Either keeps it on 127.0.0.1.
- How large the single program is, where the embedded app is unpacked on each start, and how long that takes.
- The launcher's step that reads the setup code and opens setup already unlocked.
- The runner's scheduler (its background start, the `bin/php` script, and `schedule:run` starting scheduled commands through `php-cli`), its `--artisan` and `--validate` modes, the start-up check for a missed backup, and a restore of a real backup on the setup pages with the program's upload limits. The next desktop trial is built to check these (see [the build notes](../../packages/platform/desktop/README.md#what-the-next-desktop-trial-checks)); it has not run.
- Whether the idle app sends nothing at all over the network. "No telemetry" is a design rule; it is not yet confirmed by a network capture.

Templates: planned; the trial above is the only thing that has run them. The build templates are in [`packages/platform/desktop/`](../../packages/platform/desktop/README.md): the [menu entry](../../packages/platform/desktop/linux/app.desktop.template), the [user service](../../packages/platform/desktop/linux/app.service.template), the [runner](../../packages/platform/desktop/linux/run.sh.template), the [launcher](../../packages/platform/desktop/linux/launch.sh.template), the [server configuration](../../packages/platform/desktop/Caddyfile.template), the [AUR package recipe](../../packages/platform/desktop/linux/PKGBUILD.template) and the [Omarchy install helper](../../packages/platform/desktop/linux/install-omarchy.sh.template).

## Omarchy users

Status: planned

Omarchy is an Arch Linux based desktop setup. Because it is built on Arch, the AUR package is the planned install route for it. A planned option, "follow the Omarchy theme", would let Anvil Books pick up your current Omarchy colors instead of its own themes. Both are only plans for now, and Omarchy has not been tried.

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md).
