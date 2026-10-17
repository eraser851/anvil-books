# Install on Linux

Status: planned

This page will explain how to install the Anvil Books desktop app on Linux. The plan is one program that you start from your application menu: PHP, the web server and the app are all inside that one file. It runs on your own computer, listens only to that computer, and keeps your data in your home folder. Planned ways to get it are a plain tarball (a single compressed archive), a desktop entry (the menu icon), an optional per-user background service (a small program that starts when you log in, using systemd, and needs no administrator rights), and a package for the Arch User Repository (AUR, the community package source for Arch Linux). Nothing on this page is built yet.

What happens when you start it: the service runs a small runner script, which prepares your data folder (it creates the folders the app writes to, an empty SQLite database file and a private application key, and brings the database up to date) and then starts the server. Each step is safe to repeat, so the runner does the same at every start, and it writes what it did to a log file in the data folder. Starting the service never waits for the server. The server's settings come from a Caddyfile that is embedded in the program with the app, so Caddy keeps its own files in your data folder and not in your home folder's Caddy folders.

Only Linux gets the single file. On Windows the server comes as a folder (see [Install on Windows](windows.md)).

Nothing here has been tried yet. A workflow that is started by hand on GitHub, `.github/workflows/desktop-trial.yml`, is meant to try the Linux half of the plan; it has not run.

Templates: planned; not built or tested. The build templates are in [`build/desktop/`](../../build/desktop/README.md): the [menu entry](../../build/desktop/linux/anvil-books.desktop.template), the [user service](../../build/desktop/linux/anvil-books.service.template), the [runner](../../build/desktop/linux/run.sh.template), the [launcher](../../build/desktop/linux/launch.sh.template), the [server configuration](../../build/desktop/Caddyfile.template), the [AUR package recipe](../../build/desktop/linux/PKGBUILD.template) and the [Omarchy install helper](../../build/desktop/linux/install-omarchy.sh.template).

## Omarchy users

Status: planned

Omarchy is an Arch Linux based desktop setup. Because it is built on Arch, the AUR package is the planned install route for it. A planned option, "follow the Omarchy theme", would let Anvil Books pick up your current Omarchy colors instead of its own themes. Both are only plans for now.

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md).
