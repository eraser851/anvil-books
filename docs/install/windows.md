# Install on Windows

Status: planned. **Nothing is installable yet, and there is no download.** No installer, no portable ZIP and no release exists. What exists is a set of build templates and the results of two hand trials, recorded below.

This page will explain how to install the Anvil Books desktop app on Windows. The plan is a folder that you start with a click: it runs on your own computer, listens only to that computer (so nobody else on your network can reach it), and keeps your data in a folder inside your user profile. The folder holds the program that serves the app (the official FrankenPHP release), the PHP files it needs, a `php.ini`, and an `app` folder with Anvil Books itself. Windows does not get a single file, because the Windows build of that program comes with PHP's own library files. Two ways to get the folder are planned: a signed installer, and a portable ZIP that needs no installation and no administrator rights. The page will also cover starting at sign-in, updating, and removing the app while keeping your data.

What happens when you start it: a small launcher script prepares your data folder (it creates the folders the app writes to, an empty SQLite database file and a private application key, and brings the database up to date), starts the server in the background, waits for it to answer, and opens the app in its own window. Each step is safe to repeat, so the launcher does the same at every start, and it writes what it did to a log file in the data folder. In the launcher and the build notes, the program's name is written without `.exe`; the launcher adds that itself.

Until the releases are signed (planned for a later version), Windows SmartScreen is expected to warn the first time you run the program.

## The portable ZIP and updates (built, not released)

The portable ZIP can now be built (`packages/platform/desktop/package/package.sh`, or the manually started workflow `desktop-package.yml`), but none has been published. It is one folder, `anvil-books`: unpack it anywhere in your profile and double-click `start.cmd`. Its `README.txt` says how to start, stop and update it. The same ZIP is the update package: a newer one is installed from Settings › Updates, or with `.\launcher.ps1 -Update <the package>.zip` in the folder. The update checks the package's signature and every file in it, makes a backup of your books first, keeps the old folder beside the new one as `<folder>.previous`, and puts the old version and your books back by itself if the new version does not work. See [updates](../updates.md). This has been rehearsed with stand-ins on one PC, not with a real build.

## Backups on the desktop (planned)

None of this has been tried on a real desktop. The app has the pieces, and the templates are wired to use them:

- **The app runs its own scheduler.** A desktop has no cron, so the launcher starts a small scheduler beside the server (`php artisan anvil:scheduler`, hidden, in the background). Once a minute it runs Laravel's scheduler, which makes the daily backup and runs the hourly catch-up check. It takes a lock so two never run, writes `logs\scheduler.log` in the data folder, ends by itself when the server it belongs to is gone, and is stopped cleanly by the launcher's `-Stop` option. See [the desktop app's own scheduler](../backup-restore.md#the-desktop-apps-own-scheduler). It is tested in PHP and was run on a Windows PC beside PHP's built-in server; the launcher that starts it has not run in a desktop trial.
- **A missed backup is still made up.** A computer that is switched off at the daily backup time makes no backup then. The launcher also starts a check in the background each time the app starts (once setup has finished), as a fallback: it makes the daily backup when the daily time has passed and there is none from the last 24 hours. See [a missed backup](../backup-restore.md#a-missed-backup-the-catch-up-check).
- **The key.** The home page tells you to make a backup key and, once you have, to save a copy of it somewhere other than the computer, until you say you have. There is no terminal on the desktop, so this is where you are told.
- **A restore without a terminal.** On a new computer, the setup pages have a "restore it" link that takes the backup file and the key file or passphrase in the browser (see [restoring on the setup pages](../backup-restore.md#restoring-on-the-setup-pages)). The `php.ini` template raises PHP's upload limits, which would otherwise stop a backup bigger than 2 MB. If you restore with a key file, a box offers to **keep that key file** as the new install's backup key, so it goes on making backups with the key you already have (it is off unless you tick it; see [keeping the key file after a restore](../backup-restore.md#keeping-the-key-file-after-a-restore)). A restore drill is part of the next desktop trial, which also tries a Windows job for the first time.
- **A command with the app's settings.** `launcher.ps1 -Artisan <command>` runs an artisan command (for example `anvil:backup:restore` for a backup too big for the page) with the same data folder, database and key the app uses.

## What the trials have shown

The two trials were done by hand on a developer's Windows computer, with the official FrankenPHP release for Windows (FrankenPHP 1.13.0, with PHP 8.5) from its public releases page. A trial is not an install: the pieces were put together in a folder and run. The full records are in [the desktop build notes](../../packages/platform/desktop/README.md#open-verification-items).

**October 16, 2026** ([details](../../packages/platform/desktop/README.md#what-the-october-16-windows-trial-showed)):

- The Windows release is a folder (the program, PHP's library files, a folder of extension files and `php.exe`), not a single file.
- With a `php.ini` beside the program, the ten PHP extensions Anvil needs loaded: curl, fileinfo, gd, intl, mbstring, openssl, pdo_sqlite, sqlite3, sodium and zip.
- Laravel ran on it in production mode, and the database migrations ran on SQLite.
- The server listened only on 127.0.0.1, with no admin port open. Every page carried the strict Content Security Policy and the other security headers, and the setup wizard ran from the welcome page to the sign-in page.
- A launcher started the server, and its stop option stopped it.

**October 18, 2026, re-trial** ([details](../../packages/platform/desktop/README.md#windows-re-trial-october-18-2026)), with the folder put together from the build templates, a folder name with a space in it, and the data folder in a scratch location:

- The server started from the Caddyfile (`run --config`) and listened on 127.0.0.1 only, with the admin port closed. Its own files and logs stayed in the data folder, and nothing was written under the roaming application data.
- The launcher's first-run steps worked: the storage folders, the SQLite file, the application key (readable by the current user only) and the migrations. A second start skipped the migrations and kept the same key.
- The detached start worked: the launcher returned while the server kept running, even when its caller captured the launcher's output. It took about 20 seconds the first time, with the migrations, and about 4 seconds after that. Stopping left no server process behind.
- The project's smoke test passed 26 of 26 checks against the launcher-started server, including the whole setup wizard, the security headers on every response and no inline code.
- The app used about 122 MB of memory once serving.

## What has not been tried

These are open, and nothing on this page should be read as saying they work. The list is in [the build notes](../../packages/platform/desktop/README.md#still-open).

- The installer and the portable ZIP. They are templates only, and nothing in the repository builds them.
- A real Start-menu shortcut, and opening the app in its own Edge window (the trials ran the launcher without opening a window).
- Renaming the program, and running the folder from `%LOCALAPPDATA%\Programs`.
- The launcher's step that reads the setup code and opens setup already unlocked.
- The launcher's scheduler (its start, and its stop with `-Stop`), the start-up check for a missed backup, the `-Artisan` mode, and the raised upload limits in `php.ini`: a restore of a real backup on the setup pages, on Windows, has not been tried. The desktop trial workflow now has a Windows job and a backup and restore drill for these, which has not run.
- Starting the app when you sign in to Windows (the optional scheduled task) without administrator rights.
- Whether PHP warnings and errors from the server reach a log you can find, and how SQLite behaves in your data folder next to a virus scanner.
- Whether the idle app sends nothing at all over the network. "No telemetry" is a design rule; it is not yet confirmed by a network capture.
- Code signing. Until it is done, SmartScreen is expected to warn.

Templates: planned; not built or tested as an installer. The build templates are in [`packages/platform/desktop/`](../../packages/platform/desktop/README.md): the [Inno Setup script](../../packages/platform/desktop/windows/installer.iss.template), the [launcher](../../packages/platform/desktop/windows/launcher.ps1.template), the [`php.ini`](../../packages/platform/desktop/windows/php.ini.template), the [server configuration](../../packages/platform/desktop/Caddyfile.template) and the [start file for the portable ZIP](../../packages/platform/desktop/windows/start.cmd.template). The folder layout is described under [The Windows folder](../../packages/platform/desktop/README.md#the-windows-folder).

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md).
