# Install on Windows

Status: built, not released. **There is no download yet.** The installer is one of the two formats the first public release offers; the release workflow builds it, and publishes nothing. The portable ZIP is **not yet released** as a way to install: a release holds the same ZIP as the update package only. The portable ZIP has run in the desktop trial on GitHub and in the maintainer's hands-on check (Books 0.3). **The installer has been tried only by a CI job** (below; it passed on GitHub on October 28, 2026), and it is **not code-signed**.

The desktop app is a folder that you start with a click. It runs on your own computer, listens only to that computer (so nobody else on your network can reach it), and keeps your data in your own profile, in `%LOCALAPPDATA%\anvil-books`. The folder holds the program that serves the app (the official FrankenPHP release), the PHP files it needs, a `php.ini`, a small launcher script and an `app` folder with Anvil Books itself. Windows does not get a single file, because the Windows build of that program comes with PHP's own library files. Neither way needs administrator rights.

## The ways to get it

| Way | What it is |
|---|---|
| **The installer** | `anvil-books-<version>-windows-x86_64-setup.exe`: installs the folder for you alone, with a Start-menu shortcut and an entry in Installed apps, and uninstalls it again keeping your data. |
| **The portable ZIP** (not yet released) | `anvil-books-<version>-windows-x86_64.zip`: unpack it anywhere in your profile and double-click `start.cmd`. The same file is the update package for both ways, and a release holds it for that. |

Both hold the same folder and use the same data folder, so you can change from one to the other and keep your data.

**Not signed yet.** Code signing waits for the public repository and the free open-source signing program. Until then Windows SmartScreen is expected to say "Windows protected your PC" the first time. Choose "More info" and "Run anyway" only if the file came from the project's own releases and its SHA-256 matches the `SHA256SUMS` file beside it (in PowerShell: `Get-FileHash .\<the file>`).

## The installer

Run `anvil-books-<version>-windows-x86_64-setup.exe`. It asks for no administrator rights and shows no folder choice: the program goes in `%LOCALAPPDATA%\Programs\Anvil Books`. On the way you can tick:

- **Create a desktop shortcut** (off unless you tick it);
- **Start Anvil Books in the background when I sign in to Windows** (off unless you tick it): a scheduled task of your own that starts the app without a window.

Then start **Anvil Books** from the Start menu. The shortcut runs the launcher, which does the first-run steps, starts the server in the background, waits for it, and opens the app in its own window (Microsoft Edge in app mode, or your default browser). The first time, it opens the setup pages with the setup code already entered.

Silent install, for scripts: `anvil-books-<version>-windows-x86_64-setup.exe /VERYSILENT /SUPPRESSMSGBOXES /NORESTART` (add `/TASKS=signin` for the start at sign-in).

**If you forget your password:** choose **Anvil Books - reset my password** from the Start menu. A page opens where you choose a new one; it works once, for 15 minutes, on this computer only. With the portable ZIP, or when the menu has no such entry, run `.\launcher.ps1 -ResetPassword` in PowerShell in the program folder. An update from Settings > Updates changes the program folder only, so the entry comes with the next installer you run.

### Updating it

Two ways, both keeping your data:

- **Settings › Updates** in the app, with the newer **ZIP** package (or `launcher.ps1 -Update <the package>.zip` in the program folder). It checks the package's signature, makes a backup of your books first, puts the new version in place, keeps the old one as `Anvil Books.previous`, and puts the old version and your books back by itself if the new one does not work. See [updates](../updates.md).
- **A newer installer**, run over the installed one. It stops the app first, replaces the whole program folder, and the next start brings the database up to date. It makes no backup first: make one in Settings › Backups, or use the first way.

### Uninstalling it

From **Settings › Apps › Installed apps** (or Add or remove programs), choose Anvil Books, then Uninstall. It stops the app and removes the program folder (with the copies an update keeps beside it), the shortcuts, the sign-in task and the entry. **Your data is kept**: a box, not ticked, offers to delete it too. Tick it only if you want your books, settings, keys and backups gone; it cannot be undone.

Silent uninstall: `"%LOCALAPPDATA%\Programs\Anvil Books.uninstall\unins000.exe" /VERYSILENT` keeps the data; add `/DELETEDATA` to delete it too. The uninstaller lives beside the program folder, in `Anvil Books.uninstall`, so that the app's own updates, which replace the program folder whole, never take it away.

## The portable ZIP

**Not yet released** as a way to install: a release holds this ZIP as the update package, and the install pages offer the installer. Unpack it anywhere in your profile and double-click `start.cmd`. Its `README.txt` says how to start, stop (`.\launcher.ps1 -Stop`) and update it. It needs no installation and leaves nothing behind but the data folder. Built since 0.3; none has been published.

## Running it

- **The port:** 48080, on 127.0.0.1 only. The user environment variable `ANVIL_PORT`, or the launcher's `-Port`, changes it.
- **Stopping:** the app keeps running when its window is closed. In PowerShell, in the program folder: `.\launcher.ps1 -Stop`.
- **A command with the app's settings:** `.\launcher.ps1 -Artisan <command>` (for example `anvil:backup:restore` for a backup too big for the setup page).
- **Backups** happen by themselves once a day while the app runs (its own scheduler), and a missed one is made up at the next start; see [backup and restore](../backup-restore.md).
- **What happened:** `logs\launcher.log`, `logs\server.log` and `logs\scheduler.log` in the data folder.

## What has been tried

**By hand, on a developer's Windows computer (October 16 and 18, 2026):** the official FrankenPHP 1.13.0 release assembled into a folder from the build templates: the server on 127.0.0.1 only, the first-run steps and their repeat, the detached start, the smoke test of the setup wizard and sign-in (26 of 26 checks), about 122 MB of memory ([details](../../packages/platform/desktop/README.md#windows-re-trial-october-18-2026)).

**On GitHub, the desktop trial's Windows job (Books 0.3):** the launcher started through PowerShell, the scheduler, the backup and restore drill, and the update trial: an update through Settings › Updates with the helper started through Windows Management Instrumentation, and a failed update rolled back with the books restored (passed October 23 and 24, 2026).

**The maintainer's hands-on check (Books 0.3):** the portable ZIP on a clean Windows computer, from `start.cmd` to setup, backups, an update and a restore ([the check](desktop-hands-on-check.md)).

**On GitHub (0.4, passed on October 28, 2026, 42 checks): the `installer` job** of the desktop trial workflow, on GitHub's Windows runner: the installer run silently; the program folder in `%LOCALAPPDATA%\Programs` exactly the package's; the uninstaller beside it and the Installed apps entry; the Start-menu shortcut; no desktop shortcut and no sign-in task unless asked; the app started with the shortcut's command, set up, given a backup key and a backup; the app's own update with the portable ZIP; a newer installer over the running app; the sign-in task turned on and off; the silent uninstall keeping the data whole; installing again over that data; and `/DELETEDATA`. Added in 0.5, not run on GitHub yet: the app's own icon on the installer, the shortcuts and the Installed apps entry, and the uninstall log saying whether the data folder was kept or deleted.

## Where the data folder may be

Keep the data folder (`%LOCALAPPDATA%\anvil-books`) on the computer's own disk. On a network drive, or in a folder OneDrive, Dropbox or another sync program copies, the database can be damaged. The launcher warns the first time it finds the folder on one, and writes it in its log at every start. To have your books elsewhere, copy the backups there instead. See [keep a SQLite database on the computer's own disk](../databases.md#keep-a-sqlite-database-on-the-computers-own-disk).

## What has not been tried

- **The installer on a real desktop:** its pages, SmartScreen on an unsigned installer, the Start-menu shortcut clicked, and the uninstaller's window with its box (the `installer` job uninstalls silently). [The hands-on check](desktop-hands-on-check.md#windows-the-installer-04) covers these.
- Starting at sign-in as a standard user: the job's runner user is an administrator.
- Code signing. Until it is done, SmartScreen is expected to warn.
- Whether PHP warnings and errors from the server reach a log you can find, and how SQLite behaves in your data folder next to a virus scanner.
- Whether the idle app sends nothing at all over the network. "No telemetry" is a design rule; it is not yet confirmed by a network capture.

The build files are in [`packages/platform/desktop/`](../../packages/platform/desktop/README.md#the-windows-installer): the [Inno Setup script](../../packages/platform/desktop/windows/installer.iss.template), the [launcher](../../packages/platform/desktop/windows/launcher.ps1.template), the [`php.ini`](../../packages/platform/desktop/windows/php.ini.template), the [server configuration](../../packages/platform/desktop/Caddyfile.template) and the [start file for the portable ZIP](../../packages/platform/desktop/windows/start.cmd.template). The folder layout is described under [The Windows folder](../../packages/platform/desktop/README.md#the-windows-folder).

See also: [documentation index](../README.md), [updates](../updates.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md).
