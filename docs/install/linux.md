# Install on Linux

Status: planned. **Nothing is installable yet, and there is no download.** No tarball, no package and no release exists. What exists is a set of build templates and the results of a trial that ran on GitHub, recorded below.

This page will explain how to install the Anvil Books desktop app on Linux. The plan is one program that you start from your application menu: PHP, the web server and the app are all inside that one file. It runs on your own computer, listens only to that computer, and keeps your data in your home folder. Planned ways to get it are a plain tarball (a single compressed archive), a desktop entry (the menu icon), an optional per-user background service (a small program that starts when you log in, using systemd, and needs no administrator rights), and a package for the Arch User Repository (AUR, the community package source for Arch Linux).

What happens when you start it: the service runs a small runner script, which prepares your data folder (it creates the folders the app writes to, an empty SQLite database file and a private application key, and brings the database up to date) and then starts the server. Each step is safe to repeat, so the runner does the same at every start, and it writes what it did to a log file in the data folder. Starting the service never waits for the server. The plan is that the server's settings come from a Caddyfile embedded in the program with the app, so Caddy keeps its own files in your data folder and not in your home folder's Caddy folders.

Only Linux gets the single file. On Windows the server comes as a folder (see [Install on Windows](windows.md)).

## What the trial has shown

The trial is a workflow that is started by hand on GitHub, `.github/workflows/desktop-trial.yml`. It runs on GitHub's Ubuntu runner (x86_64), uses the official FrankenPHP program for Linux, and runs the checks in `build/desktop/trial/run-trial.sh` for two ways of holding the app. Several runs stopped on problems that were then fixed (see [php-cli on Linux](../../build/desktop/README.md#php-cli-on-linux)). On **October 20, 2026** the fourth run passed **both jobs**, as reported by the project owner ([details](../../build/desktop/README.md#linux-trial-passed-october-20-2026)):

- **The folder layout:** the official FrankenPHP v1.13.1 program (its checksum pinned), with the app in a folder beside it.
- **The single program:** one program built with FrankenPHP's static builder, with the app inside it.

In both layouts, every check passed:

- Every PHP extension Anvil needs is present.
- The runner's first-run steps work, and running them again changes nothing: the storage folders, the SQLite file, the application key (readable by you only), the migrations and the setup code. They run through the program's own `php-cli` and the app's `artisan.php`.
- The server answers on 127.0.0.1 only, and no admin port is open.
- The project's smoke test passes: setup with the code read from the data folder, then signing in and signing out.
- Caddy wrote nothing into the home folder.

The figures from the run's summaries (program size, build time, timings, memory) were not copied into the project's notes.

## What has not been tried

These are open, and nothing on this page should be read as saying they work. The list is in [the build notes](../../build/desktop/README.md#still-open).

- A real desktop session: the menu entry, the user service under systemd, the app window, and Omarchy. The trial did not cover these.
- Other kinds of computer: arm64, and musl-based systems other than the official program's own. The trial is x86_64, and the single program it builds is for glibc systems.
- Packaging: the AUR package recipe and the tarball are plans, and nothing in the repository builds them.
- Whether the single program uses the Caddyfile embedded in it, or only its own listen flag. Either keeps it on 127.0.0.1.
- How large the single program is, where the embedded app is unpacked on each start, and how long that takes.
- The launcher's step that reads the setup code and opens setup already unlocked.
- Whether the idle app sends nothing at all over the network. "No telemetry" is a design rule; it is not yet confirmed by a network capture.

Templates: planned; the trial above is the only thing that has run them. The build templates are in [`build/desktop/`](../../build/desktop/README.md): the [menu entry](../../build/desktop/linux/anvil-books.desktop.template), the [user service](../../build/desktop/linux/anvil-books.service.template), the [runner](../../build/desktop/linux/run.sh.template), the [launcher](../../build/desktop/linux/launch.sh.template), the [server configuration](../../build/desktop/Caddyfile.template), the [AUR package recipe](../../build/desktop/linux/PKGBUILD.template) and the [Omarchy install helper](../../build/desktop/linux/install-omarchy.sh.template).

## Omarchy users

Status: planned

Omarchy is an Arch Linux based desktop setup. Because it is built on Arch, the AUR package is the planned install route for it. A planned option, "follow the Omarchy theme", would let Anvil Books pick up your current Omarchy colors instead of its own themes. Both are only plans for now, and Omarchy has not been tried.

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md).
