# Desktop build templates

Status: built. The portable packages, the updater and the desktop trial have run on GitHub (Books 0.3), and so have the 0.4 install paths: the Linux tarball with its user service and menu entry, the AUR package (built by `makepkg`), the per-user Windows installer (unsigned, compiled by Inno Setup) and the image, in the install trials (October 28, 2026) and the release workflow (October 27, 2026, `0.4.0-preview.1`, build only); see [The install paths (0.4)](#the-install-paths-04). Not done yet: a signing with a real release key, a person's own desktop (the menu, the Start menu, Omarchy itself), and the checks 0.5 adds to the trials (the icons, the menu words, the uninstall log), which have not run on GitHub yet. The single Linux program with the app embedded is still a trial job only. A release offers the Windows installer and the Linux tarball; the AUR package, the Omarchy helper, Docker, the portable ZIP as a way to install and the embedded program are **not yet released** (see [The install paths (0.4)](#the-install-paths-04)).

This folder holds templates and notes for the planned desktop app, the desktop trial, and the build of the portable packages, for every application on the shared platform (Anvil Books today; see the shared platform (`docs/shared-platform.md` in the application)). It is part of `packages/platform`, so an application gets it with the packages (which is why its links stay inside `packages/`, and the application's own files are named by their paths), and it takes every name from the application's `product.json` (see [The product's names](#the-products-names)). There is no binary here, and nothing downloads by itself: the package build (see [The portable packages](#the-portable-packages)) is given the FrankenPHP program by its caller, the manually started workflow `.github/workflows/desktop-package.yml`. Nothing in this folder claims that a platform works beyond what the trials recorded below have shown (see [Open verification items](#open-verification-items)). The updater's launcher half is described in [Updates](#updates).

## The product's names

Nothing here names a product. `product.php` reads the application's `product.json` with the application's own class (`Anvil\Core\ProductDefinition`) and prints it as shell variables; `product.sh` is the library that `package/package.sh`, `trial/run-trial.sh` and `trial/smoke.sh` source to get them (`product_load REPO`, with `php` on the PATH). From it come:

- `{{APP_NAME}}`, `{{APP_ID}}`, `{{APP_SUMMARY}}` and `{{DATA_NOUN}}`: the name (Anvil Books), the id (`anvil-books`), the summary and what a person keeps in the app ("books", in sentences such as "your books were not changed");
- the default data folder name (`desktop.data_folder`, `anvil-books`) and port (`desktop.port`, 48080; Anvil Keep uses 48081, so both can run on one computer);
- the package's top folder and file names (`anvil-books-<version>-linux-x86_64.zip`), the runner's name (`anvil-books-run`) and the embedded program's name in the trial;
- the answers the smoke test gives the product's own setup steps after the business (`desktop.trial_setup`; for Books, the currency `USD`, the fiscal year from January (`1`) and the chart of accounts `template`, in setup's order);
- the Linux menu entry's generic name, categories and keywords (`desktop.menu`; for Books, "Bookkeeping", `Office;Finance;` and three keywords), as `{{MENU_GENERIC_NAME}}`, `{{MENU_CATEGORIES}}` and `{{MENU_KEYWORDS}}`;
- the app's icons (`icons.folder`): the Windows package's `<id>.ico` (the installer's, its shortcuts' and the Installed apps entry's icon), and the tarball's `icons/hicolor`, which `install.sh` and the AUR package put in the hicolor icon theme for the menu entry's `Icon=<id>`.

## The plan in plain English

The desktop app is meant to be "click an icon and it loads".

- **Windows: a folder. Linux: one program.** On Windows the server is the official FrankenPHP release, which comes as a folder (the program, PHP's own DLLs, a folder of extensions, a `php.ini`), so the app ships as a folder too, in an installer or a portable ZIP. The single embedded file, with PHP and the app inside one program, applies to Linux only. See [The Windows folder](#the-windows-folder).
- **Private to your computer.** It listens only on the loopback address, 127.0.0.1, on a port you can change. Other computers on your network cannot reach it.
- **SQLite.** The database is one SQLite file in your own data folder (see [Data folder rules](#data-folder-rules)).
- **No admin rights, no telemetry.** Nothing is written outside your user profile, and the app sends nothing anywhere on its own.

### Windows

- An installer made with Inno Setup, and a portable ZIP that needs no installation. Both hold the same folder.
- A Start-menu shortcut that runs a small launcher script (and a second one, for [a forgotten password](#a-forgotten-password)). The launcher does the [first-run steps](#first-run), starts the server if it is not running, waits for it to answer, then opens Microsoft Edge in app mode (`msedge --app=http://127.0.0.1:{{PORT}}`). If Edge cannot be found it opens your default browser.
- An optional scheduled task that starts the app in the background when you sign in to Windows.
- Code signing comes later, through a free open-source signing service. Until releases are signed, Windows SmartScreen is expected to warn when the program is first run. The installer template has a commented placeholder and nothing else: there are no credentials, and none belong in this repository.

### Linux, including Omarchy

- The folder layout: the official FrankenPHP program with the app in a folder beside it (the portable ZIP's folder). One program with PHP and the app embedded in it, built with FrankenPHP's static builder, is tried by the desktop trial but not packaged.
- A plain tarball whose `install.sh` installs that folder for one person without root, in `~/.local/opt/{{APP_ID}}`, with a `.desktop` entry (the menu icon), a second one for [a forgotten password](#a-forgotten-password), and a systemd `--user` service (a per-user background service that needs no administrator rights). The service runs a small runner script that does the [first-run steps](#first-run) and then starts the server. `uninstall.sh` removes it and keeps the data unless asked.
- A `PKGBUILD` for the Arch User Repository (AUR), built from the tarball, built and tried in CI only and not uploaded.
- An Omarchy helper (Omarchy is an Arch Linux based desktop): on top of the generic install, an optional keybinding that opens the app. It writes only inside your home folder and never changes system files.

### Docker Compose

Optional and never required. One service, one named volume for data, the port published on the loopback address only, a health check, and an optional MariaDB service left commented out. See the Docker files (`build/docker/README.md` in the application).

### macOS

Later. It follows Windows and Linux, and there are no macOS templates yet.

## The Windows folder

The install folder (and the folder inside the portable ZIP) is laid out like this. The launcher works out every path from where `launcher.ps1` sits, so the folder can be anywhere.

```
<install folder>\
    {{BINARY_NAME}}.exe     the server (FrankenPHP)
    php.exe                 PHP for command-line work: the launcher runs artisan with it
    *.dll                   PHP's and the server's libraries
    ext\                    PHP extension DLLs
    php.ini                 from windows\php.ini.template
    Caddyfile               from Caddyfile.template
    launcher.ps1            from windows\launcher.ps1.template
    start.cmd               from windows\start.cmd.template (the portable ZIP's double-click file)
    README.txt              from windows\README.txt.template (the portable package)
    LICENSE                 the license text
    licenses\               FrankenPHP's own license file, when its release has one (the portable package)
    anvil-update.json       the signed list of every file (the portable package; see Updates)
    anvil-update.sig        its signature
    app\                    the Anvil Books application: artisan, public\, vendor\, and the rest
```

- `{{BINARY_NAME}}` is the program's file name **without `.exe`**. The launcher adds the `.exe` itself, so the placeholder and the launcher's setting must never include it.
- The server serves `app\public`, and its working directory is `app`. `PHPRC` is set to the install folder so that the server and `php.exe` both read `php.ini` there.
- `php.exe` runs artisan, not `{{BINARY_NAME}}.exe php-cli`: the trial found that `php-cli` on Windows needs a newer PHP than the release has.
- `php.ini` loads exactly these extensions: curl, fileinfo, gd, intl, mbstring, openssl, pdo_sqlite, sqlite3, sodium and zip, with `extension_dir = "ext"`, plus OPcache, `date.timezone = UTC` and a 256 MB memory limit. That a `php.ini` like this one loads the ten extensions was verified in the October 16 Windows trial; the other settings were not part of it.
- The installer puts this folder under the user's profile and never in a system folder. The app folder is never written to except for `app\bootstrap\cache`, which Laravel fills the first time the app runs (the uninstaller removes it).

## How the server is started

Both platforms start the server from a Caddyfile ([Caddyfile.template](Caddyfile.template)), so that Caddy (the web server inside FrankenPHP) is configured in one place and keeps its own files in the data folder.

- **Windows:** at every start the launcher copies the `Caddyfile` from the install folder into the data folder and runs `{{BINARY_NAME}}.exe run --config <data folder>\Caddyfile`, with the app folder as its working directory.
- **Linux, single binary:** the rendered `Caddyfile` goes into the root of the app before the app is embedded. The runner starts the program with `php-server`, which loads a Caddyfile found in the root of the embedded app. (FrankenPHP's own source loads it and then ignores the command-line flags, so the runner also passes a loopback listen flag as a safety net.)
- **Linux, an app folder instead of an embedded app:** set `ANVIL_APP_DIR` for the runner. It copies the `Caddyfile` next to it into the data folder and runs `run --config`. The desktop trial workflow uses this to try the official release program with the app outside it.

The file turns off the admin endpoint and automatic HTTPS, binds to 127.0.0.1 only, puts Caddy's storage and its log in the data folder, sets PHP's two upload limits in the global `frankenphp` block (see [Upload limits](#upload-limits-and-restoring-a-backup-on-the-setup-pages)), and serves `public` with `php_server`. A site address alone does not limit Caddy to the loopback address, so the file also says `bind 127.0.0.1`. The trial ran the server with `php-server --listen 127.0.0.1:<port> --root <app>\public`, which listened only on 127.0.0.1 with no admin port open (verified in the October 16 Windows trial); running it from a Caddyfile with `run --config` has not been tried.

Nothing in the Caddyfile is specific to one computer. Caddy fills in `{$ANVIL_DATA_DIR}`, `{$ANVIL_APP_DIR}` and `{$ANVIL_PORT}` from the environment when it reads the file, so the launcher does no text substitution. The launcher and the runner also set `XDG_DATA_HOME` and `XDG_CONFIG_HOME` to folders inside the data folder, because Caddy keeps some files (such as an instance identifier) in its own data and config folders, which the `storage` setting does not move. The trial found Caddy writing to the Caddy folder inside the roaming application data on Windows; whether these settings stop all of that is still to be checked.

## First run

The app needs a few things in place before the server starts. The trial found that without the storage folders Laravel stops with "Please provide a valid cache path". The launcher (Windows) and the runner (Linux) do these steps at **every** start, and each is safe to repeat. They log each step to `logs/launcher.log` in the data folder.

1. **Storage folders** in the data folder: `storage/app/private`, `storage/framework/cache/data`, `storage/framework/sessions`, `storage/framework/views` and `storage/logs`, plus the log folder and the folders Caddy is told to use.
2. **The SQLite file** (`database.sqlite`), created empty if it is missing. Laravel will not create it.
3. **The application key**, made once: `base64:` followed by 32 random bytes, kept in `app.key` in the data folder and readable only by you (an access list on Windows, mode 0600 on Linux). If `app.key` exists but does not hold a valid key, the launcher stops and does not replace it, because a new key could not read data the old one protected.
4. **Cached configuration removed.** A cached configuration holds the paths of the machine that made it. The build ships none (see [Building the app](#building-the-app)); the launcher removes one if it finds it.
5. **Migrations**, run with `php.exe artisan migrate --force` on Windows and `{{BINARY_NAME}} php-cli artisan.php migrate --force` on Linux (see [php-cli on Linux](#php-cli-on-linux)), with the same environment as the server. They run on the first run, when the SQLite file was just created, and when the app version differs from the version recorded in `migrated-version.txt` in the data folder. The version is recorded only after the migrations succeed, so a failed migration is tried again at the next start.
   - **Windows** reads the app version from `app\RELEASE.json` (written by the build step: `{"version": "..."}`), and if that file has none, from the `version` in `app\composer.json`. `composer.json` has no `version` field today, so the build has to write `RELEASE.json`. If neither has a version, the version is unknown and the migrations run at every start.
   - **Linux** has the app inside the program, so it uses the `{{VERSION}}` filled into the runner when the template was rendered.
6. **The setup code**, until setup has finished (there is no `install.json` in the data folder): `artisan anvil:setup-code --raw` makes sure `setup-code.txt` holds one. The setup wizard asks for this code, so that only someone who can read the data folder can set the app up. Its output is thrown away, so the code never reaches the launcher log.

Then the server starts **detached**. On Windows the launcher starts it with `Start-Process` and no `-Redirect` option, so the server inherits no handles from the launcher; the trial found that a caller waiting on the launcher stayed attached until the server exited, about 248 seconds in the trial. The server's own log comes from the Caddyfile (`logs/server.log`). On Linux the runner `exec`s the server and the service is `Type=simple`, and the launcher asks systemd to start it with `--no-block`, so starting never waits for the first-run steps or the server. Neither has been checked from a real shortcut.

**The scheduler.** A desktop has no cron, so something has to run Laravel's scheduler (the daily backup at 02:30, the hourly catch-up check). Both launchers start `artisan anvil:scheduler --port=<port>` **in the background** beside the server, and do not wait for it. It is a PHP command (`Anvil\Platform\Console\Commands\SchedulerCommand`, with its loop in `packages/platform/src/Scheduler`), and it keeps the lifecycle out of the launchers:
- **Never two at once.** It takes a file lock, `scheduler.lock` in the data folder, which the system lets go of when the process ends however it ends. A second scheduler finds the lock held, says so in `logs/scheduler.log`, and ends with success. So both launchers start one at every start without looking first.
- **Output to the data folder.** It writes `logs/scheduler.log` itself (one line when it starts and stops and why, and what `schedule:run` printed when it printed anything or failed; a quiet minute writes nothing; moved aside at 1 MB). PHP warnings and fatal errors from the process go to the same file (`error_log`), because a detached process on Windows has no console. `scheduler.json` holds its process number, its start and its last run; it is removed when the scheduler ends cleanly.
- **Started and stopped with the server.** It is given the server's port, waits up to three minutes for the server to answer for the first time (the Linux runner starts it before the server), and ends after three looks, five seconds apart, with nothing answering. That covers every way the server can end: a close from the launcher, the task manager, a crash, a signal. The Windows launcher's `-Stop` stops it first and by asking: it makes `scheduler.stop` in the data folder, which the scheduler sees within a second, waits up to 30 seconds, and ends the process only if it does not stop, after checking the process is this install's `php.exe` running `anvil:scheduler` (a stale process number in `scheduler.json` is never acted on blindly). A run in progress (a backup) is given 20 seconds to finish after a stop is asked for. Under systemd the scheduler is also in the service's control group, so stopping the service stops it.
- **It runs from the start,** before setup has finished (the scheduled commands do nothing until setup has, and no key is not a failure for the catch-up check), so there is no gap when setup finishes while the app stays open.
- **Windows:** `Start-Process php.exe artisan anvil:scheduler --port=<port>`, hidden, with no output redirection (the lesson of the detached start above: redirecting would hand the scheduler the launcher's handles). `schedule:run` starts the scheduled commands with `php.exe`, found by Laravel because the scheduler is itself running under `php.exe`.
- **Linux:** the runner starts `<program> php-cli artisan.php anvil:scheduler --port=<port>` in the background just before it `exec`s the server, only when the folder can hold the script described next. The single program has no `php` for Laravel to find, so `schedule:run` could not start `<php> artisan <command>`: the runner writes a one-line script, `bin/php` in the data folder (`exec <program> php-cli "$@"`, with the program's path quoted by `printf %q`), and sets `PHP_BINARY` to it for the scheduler only (Symfony's `PhpExecutableFinder`, which Laravel's `php_binary()` uses, reads that variable first). `artisan.php` defines `ARTISAN_BINARY` as `artisan.php`, so the commands are started under the only name that works with an embedded app. If the script cannot be made, the runner logs it and starts the server without a scheduler.
- **If the scheduler dies and the server does not,** nothing restarts it until the app is started again (the launchers start one whenever they start the server). The fallback below covers the daily backup.

**The check for a missed backup (kept as a fallback).** Once the server is up and setup has finished (there is an `install.json` in the data folder): `artisan anvil:backup:catch-up --scheduled`, started **in the background** and not waited for. This is not one of the first-run steps, because it is not needed to start the app. Before the scheduler existed it was the only thing that gave a desktop its daily backup; now it is the safety net for a scheduler that is not running: a computer that was switched off at the daily backup time gets its backup from this check, each time the app starts. The command does nothing unless the daily backup time has passed today and there is no backup from the last 24 hours, tries once a day at most, never runs beside another backup, and records what it did in `backup-runs.json` (see backup and restore (`docs/backup-restore.md` in the application)). On Windows the launcher starts it after the server answers, and only when it started the server (not when the server was already running); on Linux the runner starts it just before it starts the server (so it does not wait for the server), and not with `--prepare-only`. A failure to start it is logged and never stops the app from opening. Neither has been tried in a trial.

**Running a command by hand.** A command such as `anvil:backup:restore` needs the same environment the server has (the data folder, the SQLite file, the application key), which the launchers set up themselves. So both have a mode that does the first-run steps and then runs an artisan command with that environment and exits with its status: the Linux runner's `--artisan` (`{{APP_ID}}-run --artisan anvil:backup:restore FILE --key-file=KEY`) and the Windows launcher's `-Artisan` (`launcher.ps1 -Artisan anvil:backup:restore FILE --key-file=KEY`; give options with two dashes). The trial uses them for the commands of the drill, and they are how a backup too big for the setup page's upload is restored.

When it opens the window, the launcher (Windows) or `launch.sh` (Linux) checks whether setup has finished. If it has not, it copies `setup-code.txt` to a one-time file beside it, `setup-open.txt`, readable only by you (mode 600 on Linux, an access list on Windows), and opens `/install`. The setup page reads that file once, for a request from the same computer, deletes it, and goes straight to the first step, so a desktop user never has to type the code. The code is never part of the address the window opens (a browser keeps addresses in its history) and never on a command line (which other programs on the computer can read): the Linux launcher copies it file to file with `cat`, and the Windows launcher copies the bytes. If the copy cannot be made, the setup page asks for the code. Once setup has finished, the launcher opens the home page. Setup deletes the code, and any one-time file, when it finishes. The tarball trial checks the address, what the browser was started with, the process list and the one-time file; that check, and the Windows half of this step, have not run on GitHub yet. The smoke test enters the code from the data folder as a form field.

<a id="a-forgotten-password"></a>**A forgotten password.** A second menu item runs the same launcher with a switch: `launcher.ps1 -ResetPassword` on Windows, `{{APP_ID}}-launch --reset-password` on Linux. The launcher starts the app if it is not running, as always; then runs `artisan anvil:password:reset --launcher` with the server's environment (on Linux through the runner's `--artisan`); then opens the file the command left. The command writes a small page with a one-time pass in it to `password-reset.html` in the data folder (mode 600 on Linux; on Windows the launcher makes the empty file and its access list first, and the command writes into it). The launcher opens it by its `file:` address, with every part of the path escaped, in the same browser as the app. The page sends the pass to the app in the body of a form; the app deletes the file and goes on to `/password/reset`. The server never reads the file, so nobody who cannot read it gets in. A file that was never opened is removed at the first start more than 15 minutes later, and when the command fails or nothing could be opened. What the command prints is thrown away; the launcher looks only at how it ended: 0, the pass is there; 3, there is no password yet (setup has not finished, or there is no account), and the app opens as usual; anything else, nothing was changed, and the launcher says so. It refuses while an update is being installed. Right before the pass is made, the launcher looks at who listens on the app's port, because the page sends the pass there: on Linux every listener in `/proc/net/tcp` and `tcp6` must have this user's number, on Windows every listening process must be this install's server program, by its full path. If not, or if it cannot be told, no pass is made and nothing opens. Only a reset looks; starting the app as usual does not.

On Windows the page opens in Edge's app mode, or else in the program set as the default browser (not in whatever `.html` files open with, which can be an editor; only where Windows does not name the browser's program is the file handed to Windows). On Linux a browser from a snap or Flatpak cannot open a file in a hidden folder, and the data folder is in one. The launcher looks at where the browser's command (or the entry `xdg-mime` names for HTML files) is and, for a script or a menu entry, at what it starts. When it is a snap or a Flatpak, no pass is made, and the launcher says to run `{{APP_ID}}-run --artisan anvil:password:reset` in a terminal. It cannot see a snap or Flatpak started by a compiled program or by a script behind a script, nor a security profile or a browser policy that keeps local files closed; the window then shows the browser's own error, and the terminal command still works. The item is called "{{APP_NAME}}: reset my password" on Linux and "{{APP_NAME}} - reset my password" on Windows, where a shortcut is a file and a file's name cannot hold a colon. See the security model (`docs/security-model.md` in the application).

The environment both platforms set for the server and for artisan: `ANVIL_DATA_DIR`, `ANVIL_APP_DIR`, `ANVIL_INSTALL_DIR` (the program folder, which the updater needs), `ANVIL_PORT`, `LARAVEL_STORAGE_PATH`, `DB_CONNECTION`, `DB_DATABASE`, `APP_ENV` (production), `APP_DEBUG` (false), `APP_URL` and `APP_KEY`, plus `PHPRC` on Windows and `XDG_DATA_HOME` and `XDG_CONFIG_HOME` on both. Anything else already in the environment is inherited by all of them, which is how the trial sets `ANVIL_BACKUP_TIME` and `ANVIL_BACKUP_TIMEZONE` (the backup settings in `packages/platform/config/anvil.php`).

**The data folder's place.** Before anything is started, both launchers look at where the data folder is (Windows: `Get-DataFolderRisk` in the launcher; Linux: step 2d of the runner). On a network share or a network drive (on Windows also one with a drive letter), on a network file system (Linux: `findmnt`, or else `stat`), or in a folder with a sync program's own name on the way (OneDrive, Dropbox, Google Drive, iCloud Drive, Nextcloud and others; on Windows also the folders OneDrive names in the environment), they set `ANVIL_SQLITE_WAL=false` for everything they start, so the app keeps SQLite's write-ahead log off, and they warn: in `logs/launcher.log` at every start, and once to the person (a box on Windows; on Linux a desktop notification from the launcher, which reads the reason the runner leaves in `location-warning.txt`; what was shown is remembered, so it is shown again only if the reason changes). They cannot see a sync or backup program that watches an ordinary folder. Not run for real yet: the Windows check was run by itself on one Windows computer (the tests run it where Windows PowerShell is there), the Linux one only read; neither launcher has run with it in the desktop trial.

## The portable packages

`package/package.sh <windows|linux> <version> <program> <out-dir>` builds one portable package: `anvil-books-<version>-windows-x86_64.zip` or `anvil-books-<version>-linux-x86_64.zip`, signed, with a line in `SHA256SUMS`. The manually started workflow `.github/workflows/desktop-package.yml` builds both on Linux, with FrankenPHP downloaded and checked the way the desktop trial checks it (the digest GitHub publishes, the pinned digests, and `gh attestation verify` against FrankenPHP's own release workflows), and keeps them as a workflow artifact for 7 days. It publishes nothing. The desktop trial's update step builds several versions with the same script.

- **One file, two uses.** The portable ZIP a person unpacks and the update package the updater installs are the same file (see `docs/updates.md`). It holds one top folder, the product's id (`anvil-books`), which is the program folder.
- **Windows** (the folder app): the FrankenPHP release folder as it comes (its own license file moved into `licenses\`), plus `php.ini`, the `Caddyfile`, `launcher.ps1`, `start.cmd` and `README.txt` rendered from the templates here (with Windows line endings), `LICENSE`, and `app\`. Double-click `start.cmd`.
- **Linux** (the folder layout, with the official FrankenPHP program, not the single program with the app embedded): `frankenphp`, the `Caddyfile`, the runner `anvil-books-run`, `anvil-books-launch` and the menu entries `anvil-books.desktop` and `anvil-books-reset-password.desktop` (all for when the systemd user service is installed, which the 0.4 packages do), `README.txt`, `LICENSE` and `app/`. Run `./anvil-books-run`. The runner finds `app/` beside itself.
- **The app** is staged by `package/stage-app.sh`, the same steps the trial has always used (now shared): links resolved, no development files, no cached configuration, `RELEASE.json` written with the version.
- **The signature.** `package/make-package.php` writes the manifest (every file with its size, SHA-256 and mode) and its Ed25519 signature with the application's own classes, writes the ZIP (files in byte order, a fixed date, Unix modes stored so `unzip` keeps the programs runnable), then opens the result the way the updater does and unpacks it into a temporary folder, so a package the build writes is one the updater accepts. The public half of the signing key is written into the package's `app/resources/update/trusted-keys.txt`: an install of a package trusts the key it was signed with, and no other. **No real key exists**: CI makes a throwaway key for each run. Who holds the real key is a decision for the maintainer (see `docs/updates.md`).
- **Rendered values:** from `product.json` (see [The product's names](#the-products-names)): the name ("Anvil Books"), the id (`anvil-books`), the summary, what a person keeps in the app ("books"), the data folder name (`anvil-books`; `PACKAGE_APP_DIR_NAME` changes it, and the trial uses its own) and the default port (48080; `PACKAGE_PORT`); and `frankenphp` as the program name, and `chromium` as the Linux browser command.
- **Not signed as programs.** Windows SmartScreen will warn on the first start until the 0.4 code signing; the README in the package says what to check first.

## Updates

The app checks a package and unpacks it beside the program folder (`php artisan anvil:update FILE`, or Settings › Updates); the launchers do the rest, because it has to happen with the app stopped, and on Windows a running program and its DLLs cannot be overwritten. The whole sequence, the refusals and the recovery steps are in `docs/updates.md`. The launchers' part:

| | Windows (`launcher.ps1`) | Linux (`anvil-books-run`) |
|---|---|---|
| Prepare and install from the command line | `-Update FILE` | `--update FILE` |
| Install a prepared update | `-ApplyUpdate` | `--apply-update` |
| Start it on its own (what the app does) | `-ApplyUpdate -Detach`: a new process through Windows Management Instrumentation (`Win32_Process.Create`), not the server's child, holding none of its handles, with the person's own environment and the port passed as `-Port` | `--apply-update --detach`: under systemd, `systemd-run --user` as a unit of its own (a helper in the unit the server belongs to would be stopped with it), with `KillMode=process` so the new version it starts outlives it; otherwise `setsid` |
| Stop the app | the scheduler's stop file, then the program of this folder by its path | `systemctl --user stop` when the service is active; otherwise the process in `server.pid` (written by the runner just before it becomes the server), checked to be this folder's program, and the scheduler's stop file |
| Swap | rename the folder to `<folder>.previous`, then `<folder>.next` to `<folder>`, trying again for ten seconds (a virus scanner may hold a file for a moment; a command prompt whose working folder is inside it holds it for good, and the update then stops with nothing changed) | the same, with `mv -T` |
| Start the new version | its own `launcher.ps1 -NoOpen -Port N` as a child process | its own runner in a session of its own (or `systemctl --user start`), watching that it does not end |

In order: check the prepared update is still ready (`anvil:update:status --ready`); stop; make the backup with the old version (`anvil:update:backup --path-only`); swap; start the new version, whose first-run steps run its migrations, and check that it answers and that `migrated-version.txt` holds the new version; record the outcome (`anvil:update:finish`). If the new version does not work: stop it, rename it to `<folder>.failed`, put `<folder>.previous` back, move `database.sqlite` (and its journal files) into `update/failed-<version>-<time>/` in the data folder, let the old launcher make a new database and restore the backup into it (`-Artisan` / `--artisan anvil:backup:restore`), record "rolled back", and start the old version. While the helper works it keeps `update/applying` in the data folder (its process number), and a launcher started from a shortcut says an update is being installed instead of starting a server; the helper's own starts set `ANVIL_UPDATE_HELPER` to get past it. Every step is in `logs/launcher.log`.

Only a program folder that came from a package (it holds `anvil-update.json`, and on Linux `app/` beside the runner) is ever swapped, so a shared folder such as `~/.local/bin` (the single-program layout) is never renamed: updating the single Linux program is not built. The folders that are swapped are always the program folder's own: both helpers work `<folder>.next`, `<folder>.previous` and `<folder>.failed` out from the folder they run from, and a record of a prepared update (`update/update.json` in the data folder) that names any other folder is refused before anything is stopped, moved or deleted (the Windows helper compares the paths itself; the Linux helper asks the app, with `anvil:update:status --ready`).

On Linux the runner now also: uses the data folder `ANVIL_DATA_DIR` names when it is set (it sets it for everything it starts, so a runner started by the app finds the same folder), and uses the `app` folder beside it when `ANVIL_APP_DIR` is not set (the portable package).

## The install paths (0.4)

Each one is built and tried by a workflow on GitHub, and all of them have run there (the install trials passed on October 28, 2026, and the release workflow built them all on October 27). Before that, on a Windows PC, only this was tried: the syntax of every script, the template check, the Linux ZIP and tarball and the Windows ZIP built with a stand-in program (the tarball's layout and modes, and its program folder checked against the signed list), the installer script rendered (not compiled: Inno Setup is not installed here), `install.sh` and `uninstall.sh` in a scratch home folder without systemd (a new install, a repair, the refusals, `--replace`, the uninstall keeping the data and `--delete-data`), the AUR recipe rendered, the release scripts in the test suite, and `scripts/sign-release.php` on a package built that way with throwaway keys (signed, verified, and a package that does not trust the key refused). Nothing is published.

| Path | Built by | What it installs | Tried by |
|---|---|---|---|
| Linux tarball | `package/package.sh linux` with `PACKAGE_TARBALL=1` | `~/.local/opt/{{APP_ID}}` (the ZIP's folder, exactly), the user service in `~/.config/systemd/user`, the two menu entries in `~/.local/share/applications`, their icons in `~/.local/share/icons/hicolor`, and `~/.local/opt/{{APP_ID}}-uninstall.sh` | the desktop trial's `tarball` job (`trial/tarball-trial.sh`) |
| AUR package | `package/aur.sh` (the recipe), then `makepkg` | `/opt/{{APP_ID}}`, the commands `{{APP_ID}}-run` and `{{APP_ID}}-launch`, the user service in `/usr/lib/systemd/user`, the two menu entries and their icons (in `/usr/share/icons/hicolor`), the license and the Omarchy helper | the `aur` job (`trial/aur-trial.sh`, in an Arch Linux container) |
| Omarchy | `linux/install-omarchy.sh.template`, in the tarball and the AUR package | on top of either: an optional Hyprland keybinding that opens the app | the `tarball` job, against a stand-in for Omarchy's folders |
| Windows installer | `package/installer.sh` (Inno Setup 6.3 or newer) | `%LOCALAPPDATA%\Programs\{{APP_NAME}}` (the ZIP's folder, exactly), its uninstaller beside it, two Start-menu shortcuts (the app, and its forgotten password), the Installed apps entry and, if asked, the sign-in task | the `installer` job (`trial/installer-trial.sh`) |
| Docker Compose | `build/docker/build-image.sh` | the image `{{APP_ID}}:<version>` and its `compose.yml` | the `docker` job (`build/docker/compose-trial.sh`) |

A release offers two of them: the Windows installer and the Linux tarball. One run of `.github/workflows/release.yml` builds those two and the update packages, with `SHA256SUMS`, the bill of materials and the notices (see the release process (`docs/release-process.md` in the application)). The update package stays the portable ZIP on both platforms. **Not yet released:** the AUR package, the Omarchy helper, Docker Compose, the portable ZIP as a way to install, and the single embedded Linux program. They stay here and in the desktop trial, which builds and tries each, so they keep working; the release workflow does not build them.

### The tarball, the user service and the menu entry

- **The tarball** holds one folder, `{{APP_ID}}-<version>-linux-x86_64`, with the program folder `{{APP_ID}}/` exactly as the updater unpacks the ZIP (`make-package.php extract`, so the modes are the manifest's), and beside it `install.sh`, `uninstall.sh`, `install-omarchy.sh`, the user service `{{APP_ID}}.service` and `INSTALL.txt`. It is written with fixed dates, owners and order, so the same folder gives the same tarball.
- **`install.sh`** runs without root and refuses root. It copies the folder to `~/.local/opt/{{APP_ID}}` (through a `.installing` copy, then a rename), writes the service with the folder's real path in `ExecStart` and the menu entry with the launcher's real path in `Exec` (quoted, so a home folder with a space works; a path with a character either format would need escaped differently is refused), keeps a copy of the uninstaller, and reloads systemd. **"Start when I sign in" is off by default**: it asks in a terminal (no unless you type y), keeps the earlier choice without one, and `--start-at-sign-in` / `--no-start-at-sign-in` decide it (`systemctl --user enable` or `disable`). It starts nothing unless the start at sign-in is turned on, or the app was running before.
- **Versions.** The same version again is a repair (the folder put back as it came). A newer tarball over an older install is refused, pointing at Settings › Updates or `--update` (which make a backup first and roll back by themselves), unless `--replace` is given (then the old folder is kept as `.previous`, and no backup is made). An older version over a newer install, or over data a newer version last migrated, is always refused.
- **The menu entry's icon and words.** Its `Icon={{APP_ID}}` names the app's icons, which `install.sh` puts in the hicolor icon theme in `~/.local/share/icons/hicolor` (a PNG at 16, 24, 32, 48, 64, 128, 192, 256 and 512 px, and the SVG as `scalable`, all named by the app id, from the tarball's `icons/hicolor`); a changed folder tells the desktop to look again, and an icon cache is refreshed only where one is there and its tool (`gtk-update-icon-cache`) is installed, because a cache made in a folder without one would hide icons other programs add later. Its generic name, categories and keywords come from `product.json` (`desktop.menu`).
- **The menu entry** runs `{{APP_ID}}-launch`, which starts the service without waiting, waits for `/up`, and opens the app (Chromium in app mode, or the default browser), with setup already unlocked until setup has finished (by a one-time file in the data folder, never by a code in the address).
- **The second menu entry**, "{{APP_NAME}}: reset my password" (`{{APP_ID}}-reset-password.desktop`), runs the same launcher with `--reset-password` (see [a forgotten password](#a-forgotten-password)). `install.sh` writes its `Exec` the same way. An update from Settings › Updates swaps the program folder only, so an install from before this entry gets it from the next `install.sh` or installer; until then the switch works by hand.
- **Updates under the service.** The app's update helper, started from the server, runs as a systemd unit of its own (`systemd-run --user`, `KillMode=process`), stops the service, swaps the program folder, and starts the service again; the service's path does not change. The 0.3 trial proved the helper's own unit; the `tarball` job tries it under the real service.
- **`uninstall.sh`** (also kept as `~/.local/opt/{{APP_ID}}-uninstall.sh`) stops the service or a server started by hand from the folder, and the scheduler; removes the service (and its start at sign-in), the menu entries and their icons, the Omarchy keybinding, the program folder with its `.previous`, `.failed` and `.next`, and its own copy; and **keeps the data folder unless `--delete-data` is given** (which also removes `~/.config/{{APP_DIR_NAME}}`). Without a terminal it needs `--yes`.
- The service no longer asks for `PrivateTmp`: in a user service that needs unprivileged user namespaces, which Ubuntu 24.04 restricts by default.

### The AUR package

- `package/aur.sh` renders `PKGBUILD` and `{{APP_ID}}.install` for a tarball, with its SHA-256. Without `PACKAGE_RELEASE_URL` the recipe names the tarball as a file beside it, which is how CI builds it; the recipe for the AUR itself is rendered again with the release's download address once there is one. `pkgver` is the version without its hyphen (`0.4.0-preview.1` becomes `0.4.0preview.1`), which pacman sorts before `0.4.0`.
- The program folder goes in `/opt/{{APP_ID}}`, owned by root; `/usr/bin/{{APP_ID}}-run` and `{{APP_ID}}-launch` are one-line scripts that run the folder's own (the runner finds its program beside itself, so it cannot be a link). The user service runs `/opt/{{APP_ID}}/{{APP_ID}}-run`.
- Nothing writes into `/opt` at run time: every data path is in the person's own data folder, and the cache files Laravel keeps in `app/bootstrap/cache` are made by the build (`composer install` runs `package:discover`), so they are only read. The `aur` job checks it with `pacman -Qkk` after the app has run.
- The app's own updater does not replace `/opt/{{APP_ID}}`: the folder beside it cannot be written to by the person, and the updater says so and changes nothing (the `aur` job checks this). Updates come from a new recipe.
- The package never enables the service and never touches a home folder; its `.install` file only prints what to do next.

### The Omarchy helper

`install-omarchy.sh` makes sure the generic install is there (the tarball's: it runs `./install.sh` first if needed; or the AUR package's, found on the PATH), which already puts the app in Omarchy's launcher through the menu entry. Then it offers a keybinding (no unless asked): one `bindd` line in `~/.config/hypr/bindings.conf`, Omarchy's own bindings file, between two marker comments; the default keys are `SUPER ALT, A`, `--keys` chooses others, and keys another binding in the Hyprland files already uses are refused. `--uninstall` (and the uninstaller) removes the block and nothing else. Following Omarchy's theme is built: the app's Settings › Appearance offers it on a Linux desktop install that has an Omarchy theme, and CI checks the reader against every theme of Omarchy's pinned release (`scripts/check-omarchy-themes.php` in the application). It has not been tried on Omarchy itself.

### The Windows installer

- Per user and **without administrator rights** (`PrivilegesRequired=lowest`): the program folder in `%LOCALAPPDATA%\Programs\{{APP_NAME}}`, exactly the ZIP's folder (`package/installer.sh` unpacks the ZIP the way the updater does, checking the signature and every file, and renders `windows/installer.iss.template` beside it). **Not code-signed**: signing waits for the public repository and the open-source signing program, and SmartScreen warns until then.
- A Start-menu shortcut that runs the launcher, a second one that runs it with `-ResetPassword` ("{{APP_NAME}} - reset my password"), a desktop shortcut only if ticked (all with the app's icon, `{{APP_ID}}.ico` in the program folder, which the installer, the uninstaller and the Installed apps entry use too), and the sign-in task only if ticked (**off by default**). Running the installer again with the box unticked removes a task an earlier install made.
- **Its uninstaller lives beside the program folder**, in `{{APP_NAME}}.uninstall` (`UninstallFilesDir`), because the app's own update swaps the program folder whole and would otherwise carry the uninstaller away into `.previous`. The app's own update keeps working on an installed copy.
- **A newer installer over an installed copy** stops the app first (`launcher.ps1 -Stop`, from the copy that is there), empties the program folder (so nothing of the old version, such as an old migration, is left) and puts the new one in place; the next start runs the migrations. There is no backup first: the app's own update is the way that makes one.
- **Uninstall keeps the data unless the box is ticked.** It stops the app and its scheduler, removes the sign-in task, the shortcuts, the Installed apps entry, the program folder and its `.previous`, `.failed` and `.next`. A small window of the uninstaller's own then has the box "Also delete my data" (not ticked); if that window cannot be shown it asks a plain yes-or-no question whose answer is no unless the person says yes. A silent uninstall keeps the data unless `/DELETEDATA` is given.
- Silent install: `<setup>.exe /VERYSILENT /SUPPRESSMSGBOXES /NORESTART` (`/TASKS=signin` for the sign-in task). Silent uninstall: `"%LOCALAPPDATA%\Programs\{{APP_NAME}}.uninstall\unins000.exe" /VERYSILENT` (with `/DELETEDATA` to delete the data too).
- What only a person can check: the uninstall window and its box, SmartScreen on the unsigned installer, and the shortcut on a real desktop (the `installer` job runs the shortcut's command, without opening a window).

## What is in this folder

| File | What it is |
|---|---|
| [Caddyfile.template](Caddyfile.template) | The server configuration, used by both platforms (see [How the server is started](#how-the-server-is-started)). |
| [notices/](notices/README.md) | The license texts of what the FrankenPHP program holds (PHP, Caddy, Go's runtime and the Linux program's libraries and PHP extensions), gathered once per pinned FrankenPHP version, for each release's notices and bill of materials. |
| [product.php](product.php), [product.sh](product.sh) | The application's `product.json` as shell variables, for the scripts below (see [The product's names](#the-products-names)). |
| [frankenphp/build.sh](frankenphp/build.sh) | Build entry point. It stops with exit code 3 until the toolchain has been verified. After that gate it holds commented steps only. |
| [trial/smoke.sh](trial/smoke.sh) | The smoke test: a bash and curl script that checks the health page, the redirect, the headers, the markup, a full setup wizard walk (with the setup code read from the data folder), and signing in and out. It is the check the toolchain trial runs. It can keep its throwaway owner password in a private file for the drill (`SMOKE_OWNER_PASSWORD_FILE`). |
| [trial/run-trial.sh](trial/run-trial.sh) | The steps of the trial (prepare, extensions, first-run, validate, serve, drill, update, summary), for Linux and for Windows under Git Bash, called by the manually started workflow `.github/workflows/desktop-trial.yml`. Every check prints a `PASS:` or `FAIL:` line. See [What the next desktop trial checks](#what-the-next-desktop-trial-checks). |
| [package/package.sh](package/package.sh) | Builds a portable package (see [The portable packages](#the-portable-packages)), and with `PACKAGE_TARBALL=1` the Linux tarball. `PACKAGE_TRUSTED_KEYS` gives the keys a release's packages trust. |
| [package/make-package.php](package/make-package.php) | The package's signed manifest, its ZIP, its check and `SHA256SUMS`, with the application's own classes; also makes a throwaway key pair, unpacks a package as the updater does (`extract`), checks an unpacked or installed folder against its signed list (`verify-folder`) and checks a list of trusted keys (`trusted-keys`). |
| [package/stage-app.sh](package/stage-app.sh) | The staged copy of the app every desktop build ships, shared by the trial, the package build and the container image. |
| [package/aur.sh](package/aur.sh) | The AUR recipe (`PKGBUILD` and `<id>.install`) for a tarball. |
| [package/installer.sh](package/installer.sh) | The Windows installer from a Windows portable package (Inno Setup). |
| [package/fetch-frankenphp.sh](package/fetch-frankenphp.sh) | Downloads a FrankenPHP release asset and checks its digest, its pin and its provenance, for the 0.4 workflows. |
| [windows/README.txt.template](windows/README.txt.template) | The README of the Windows portable package. |
| [linux/README.txt.template](linux/README.txt.template) | The README of the Linux portable package. |
| [windows/installer.iss.template](windows/installer.iss.template) | Inno Setup script: per-user install of the whole folder, Start-menu shortcuts (the app, and its forgotten password), optional sign-in task, uninstaller beside the folder, uninstall that keeps the data unless a box is ticked. |
| [windows/launcher.ps1.template](windows/launcher.ps1.template) | The launcher (PowerShell 5.1 compatible): first-run steps, then the server, then the window. |
| [windows/php.ini.template](windows/php.ini.template) | The `php.ini` that sits next to the program. |
| [windows/start.cmd.template](windows/start.cmd.template) | A double-clickable start file for the portable ZIP, because a `.ps1` file opens in an editor when double-clicked. |
| [linux/app.desktop.template](linux/app.desktop.template) | The menu entry. |
| [linux/app-reset.desktop.template](linux/app-reset.desktop.template) | The menu entry for a forgotten password: the launcher with `--reset-password`. |
| [linux/app.service.template](linux/app.service.template) | The systemd `--user` service. It runs the runner. |
| [linux/run.sh.template](linux/run.sh.template) | The Linux runner: first-run steps, then the server. |
| [linux/launch.sh.template](linux/launch.sh.template) | The Linux launcher: starts the service without waiting, waits for the app, opens the app window. |
| [linux/install.sh.template](linux/install.sh.template) | The tarball's per-user installer. |
| [linux/uninstall.sh.template](linux/uninstall.sh.template) | The tarball's uninstaller, which keeps the data unless asked. |
| [linux/INSTALL.txt.template](linux/INSTALL.txt.template) | The tarball's instructions. |
| [linux/PKGBUILD.template](linux/PKGBUILD.template) | The AUR package recipe, for the prebuilt tarball. |
| [linux/app.install.template](linux/app.install.template) | The AUR package's install script (messages only). |
| [linux/install-omarchy.sh.template](linux/install-omarchy.sh.template) | The Omarchy helper: the generic install, plus an optional keybinding. |
| [trial/install-lib.sh](trial/install-lib.sh) | What the install trials share: the checks, the summary, requests with a cookie jar. |
| [trial/tarball-trial.sh](trial/tarball-trial.sh) | The Linux tarball trial (and the AUR trial's recipe). |
| [trial/aur-trial.sh](trial/aur-trial.sh) | The AUR package trial, in an Arch Linux container. |
| [trial/installer-trial.sh](trial/installer-trial.sh) | The Windows installer trial. |
| `build/docker/compose.yml.template` | The optional Compose file, with the image's files, in the application's own `build/docker/`. |

### Naming rule

A rendered file keeps its template name without the `.template` ending. `Caddyfile.template` becomes `Caddyfile` and `php.ini.template` becomes `php.ini`. The Linux menu entry, user service and AUR install script are `app.desktop.template`, `app.service.template` and `app.install.template`, where `app` stands in for `{{APP_ID}}`: they become `{{APP_ID}}.desktop`, `{{APP_ID}}.service` and `{{APP_ID}}.install`. `app-reset.desktop.template` becomes `{{APP_ID}}-reset-password.desktop`. `launch.sh.template` becomes `{{APP_ID}}-launch` and `run.sh.template` becomes `{{APP_ID}}-run`, with no extension. `installer.iss.template` becomes `installer.iss`, and `PKGBUILD.template` becomes `PKGBUILD`.

### What the packages contain

- **Windows staging folder (the installer's source, and the portable ZIP):** the folder shown in [The Windows folder](#the-windows-folder): `{{BINARY_NAME}}.exe`, the DLLs, `php.exe`, `ext\`, `php.ini`, `Caddyfile`, `launcher.ps1`, `start.cmd`, `README.txt`, the license text and `app\`, with the signed list (`anvil-update.json`, `anvil-update.sig`). The portable ZIP is built (see [The portable packages](#the-portable-packages)); the installer holds the same folder (see [The Windows installer](#the-windows-installer)).
- **Linux portable ZIP (0.3):** the folder layout described in [The portable packages](#the-portable-packages), built. A ZIP rather than a tarball, so the updater reads one format on both platforms; `unzip` and `bsdtar` keep the programs runnable, because the ZIP records their modes.
- **Linux tarball (0.4):** one folder, `{{APP_ID}}-<version>-linux-x86_64`, holding the ZIP's program folder `{{APP_ID}}/`, `install.sh`, `uninstall.sh`, `install-omarchy.sh`, `{{APP_ID}}.service`, `INSTALL.txt` and the app's icons in `icons/hicolor` (see [The tarball, the user service and the menu entry](#the-tarball-the-user-service-and-the-menu-entry)).

## Building the app

The notes below apply to both platforms. The steps are written as comments in [frankenphp/build.sh](frankenphp/build.sh), which builds nothing yet.

- **Install and build:** `composer install --no-dev --optimize-autoloader`, then `npm ci` and `npm run build`.
- **Do not run `config:cache`, and never ship `bootstrap/cache/config.php`.** A cached configuration records absolute paths. In the trial it captured the trial machine's paths, and the launcher's environment then had no effect until `config:clear`. The launcher also removes one if it finds it.
- **Route and view caching are optional.** If they are used, make them on the person's own computer, not in the build: compiled views go into the data folder under names made from the view's full path, so views compiled elsewhere would not be found.
- **Resolve the symbolic links.** Composer links `packages/*` into `vendor/anvil` as symbolic links (`composer.json` asks for that), sometimes with absolute targets. Copy the finished app with the links resolved into real folders, or the copy points back at the build machine.
- **Write `RELEASE.json`** into the app folder, with the release version (see [First run](#first-run), step 5).
- **Leave out** tests, `node_modules`, development files, local `.env` files, local databases, the `storage` folder and this desktop folder (`packages/platform/desktop`, also reached through `vendor/anvil/platform`).
- **Linux extension list.** The single binary is built with the extensions named explicitly, not guessed from `composer.json`: ctype, curl, dom, fileinfo, filter, gd, iconv, intl, mbstring, opcache, openssl, pdo, pdo_sqlite, phar, session, simplexml, sodium, sqlite3, tokenizer, xml, xmlreader, xmlwriter, zip and zlib. The workflow checks that the program reports the ones Anvil needs.
- **Linux, embedding.** Use FrankenPHP's static builder as its embedding documentation describes; the `embedded` job of the trial workflow is the working draft.

## Data folder rules

The program files and the data are kept apart. The program files are read-only and can be replaced by an update. The data belongs to the user.

| Platform | Data folder |
|---|---|
| Windows | `%LOCALAPPDATA%\{{APP_DIR_NAME}}` |
| Linux | `$XDG_DATA_HOME/{{APP_DIR_NAME}}`, and if `XDG_DATA_HOME` is unset or empty, `~/.local/share/{{APP_DIR_NAME}}` |
| Docker | a named volume (see the Docker templates) |

- The data folder holds the SQLite database file (`database.sqlite`), the application key (`app.key`), the migration marker (`migrated-version.txt`), the setup wizard's `install.json` and `settings.json` (and `setup-code.txt` until setup finishes), the app's `storage` folder, a copy of the `Caddyfile`, Caddy's own files (`caddy`, `xdg`) and the logs (`logs/launcher.log`, `logs/server.log`, `logs/scheduler.log`; the app's own log is in `storage/logs`). The backup files are there too (`backups/`, `backup.key` when a key file is used, `backup-runs.json`, `backup-key.json`; see backup and restore (`docs/backup-restore.md` in the application)), and so are the scheduler's `scheduler.lock`, `scheduler.json` (while it runs) and `scheduler.stop` (only while a stop is asked for), and on Linux `bin/php`, the one-line script that lets the scheduler's commands find a PHP, and `server.pid`, the server's process number. The updater keeps `update/` there: `update.json` (the latest update and how it ended), `applying` (only while the update helper works), and `failed-<version>-<time>/` (the database a failed version touched, never deleted). The program folder's siblings `<folder>.next`, `<folder>.previous` and `<folder>.failed` are beside the program folder, not in the data folder.
- Back up the whole folder, and treat `app.key` and `settings.json` like passwords: without the key, encrypted data cannot be read.
- The installer and the portable ZIP use the same Windows data folder, so changing between them keeps your data.
- On Windows the installer puts the program files in a different folder, still inside the user profile and never a system folder. Uninstalling, or removing the Linux package, leaves the data folder alone. Deleting it is something you do yourself.
- On Linux the one setting a person may want to change, the port, lives in a small settings file at `$XDG_CONFIG_HOME/{{APP_DIR_NAME}}/settings.env` (default `~/.config/{{APP_DIR_NAME}}/settings.env`). That is configuration, not data. It holds one line, `ANVIL_PORT=` followed by the number.
- On Windows the port can be set with the user environment variable `ANVIL_PORT` or with the launcher's `-Port` option.
- Environment variable names in the templates (`ANVIL_DATA_DIR`, `ANVIL_APP_DIR`, `ANVIL_PORT`, `DB_CONNECTION`, `DB_DATABASE`, `LARAVEL_STORAGE_PATH`, `APP_ENV`, `APP_DEBUG`, `APP_URL`, `APP_KEY`, `PHPRC`) follow the platform's configuration (`packages/platform/config/anvil.php`) and `.env.example` as they are today, plus the storage override, the server's folders and the application key. They are not placeholders.

## Placeholders

Every changeable value in a template is a `{{PLACEHOLDER}}`: two opening braces, a name in capital letters, digits and underscores, two closing braces. The loopback address `127.0.0.1` is the only literal address allowed. `php scripts/check-templates.php` fails if a template uses a name that is not in this table.

| Placeholder | Meaning |
|---|---|
| `{{APP_NAME}}` | The name shown to people, such as in the Start menu and the installer. |
| `{{APP_ID}}` | A short lowercase name for file names, the service, the package and the desktop entry. Letters, digits and hyphens only. |
| `{{APP_DIR_NAME}}` | The folder name used for the install folder and under the user's data folder. |
| `{{APP_SUMMARY}}` | A one-line description of the app. |
| `{{DATA_NOUN}}` | What a person keeps in the app, in a sentence such as "your books were not changed" (`words.data` in `product.json`; "books" for Anvil Books). |
| `{{BINARY_NAME}}` | The file name of the server program, **without `.exe`**: the Windows launcher adds `.exe` itself. On Linux it is the name of the single program. |
| `{{VERSION}}` | The release version, with no leading `v`. The Linux runner also records it after the migrations. |
| `{{PKGVER}}` | The version as the PKGBUILD's `pkgver`: without its hyphen (`0.4.0-preview.1` becomes `0.4.0preview.1`), because pacman takes no hyphen there and sorts letters straight after the numbers before the release itself. |
| `{{PORT}}` | The default loopback port on the host. The user can change it; the Caddyfile and the launchers take the port from `ANVIL_PORT` and fall back to this one. |
| `{{PUBLISHER}}` | The publisher's name, shown by Windows in the installer and in Installed apps. |
| `{{PROJECT_URL}}` | The project's home page address. |
| `{{SUPPORT_URL}}` | Where people get help. |
| `{{LICENSE_ID}}` | The license's SPDX identifier, for the PKGBUILD. |
| `{{LICENSE_FILE}}` | The path to the license text shown by the Windows installer. |
| `{{ICON_FILE}}` | The path to the Windows icon file used by the installer: the program folder's `{{APP_ID}}.ico`, which `package/package.sh` copies from the product's icons. |
| `{{MENU_GENERIC_NAME}}` | The Linux menu entry's generic name (`desktop.menu.generic_name` in `product.json`, "Bookkeeping"); the line is left out when it is empty. |
| `{{MENU_CATEGORIES}}` | The menu entry's categories, each ending with a semicolon (`desktop.menu.categories`, `Office;Finance;`); left out when empty. |
| `{{MENU_KEYWORDS}}` | The menu entry's keywords, each ending with a semicolon (`desktop.menu.keywords`); left out when empty. |
| `{{TASK_NAME}}` | The name of the Windows scheduled task that starts the app at sign-in. |
| `{{STAGING_DIR}}` | The folder holding the whole Windows folder app that the installer packs. |
| `{{OUTPUT_DIR}}` | The folder where the compiler writes the installer. |
| `{{SIGN_TOOL_NAME}}` | The name of a signing tool defined on the compiler's command line. A placeholder only; no credentials. |
| `{{BROWSER_COMMAND}}` | The command that starts a Chromium-based browser on Linux. |
| `{{BROWSER_PACKAGE}}` | The package that provides that browser, listed as an optional dependency in the PKGBUILD. |
| `{{MAINTAINER}}` | The package maintainer's name and contact line, for the PKGBUILD header. |
| `{{RELEASE_URL_X86_64}}` | Where the PKGBUILD gets the Linux tarball for x86_64: its full download address, or (for a build beside the recipe, as in CI) its file name. |
| `{{SHA256_X86_64}}` | The SHA-256 checksum of that x86_64 tarball. |
| `{{IMAGE}}` | The container image name for Docker Compose. |
| `{{CONTAINER_PORT}}` | The port the app listens on inside the container. |
| `{{CONTAINER_DATA_DIR}}` | The data folder inside the container. |
| `{{VOLUME_NAME}}` | The name of the Docker volume that keeps the data. |
| `{{MARIADB_IMAGE}}` | The MariaDB image the Compose file's optional database service uses. |

## How the templates are filled in

The build scripts replace each `{{NAME}}` with its value and write the result under the naming rule above: `package/package.sh` (the Caddyfile, the launchers and runner, `php.ini`, `start.cmd`, the READMEs, and for the tarball `install.sh`, `uninstall.sh`, `install-omarchy.sh`, the service and `INSTALL.txt`), `package/aur.sh` (the PKGBUILD and its install script), `package/installer.sh` (the Inno Setup script) and `build/docker/build-image.sh` (the Dockerfile, the entry point, the container's Caddyfile and the Compose file); the desktop trial renders its own copies. Each refuses to leave a placeholder unfilled. Keep this table and the templates in step: the checker reads this table. Every placeholder is filled at build time. Values that change on each computer (the data folder, the app folder, the port) are not placeholders: they come from the environment at run time.

## Checking the templates

From the repository root:

```
php scripts/check-templates.php
```

It fails if a template contains a user path, a hard-coded port, a literal host name or address, a version number, an email address, a placeholder that is not in the table above, or an unclosed `{{`. It reads every file under `build/` and under this folder whose name contains `.template`, so the Caddyfile, `php.ini`, runner, installer and Docker templates are covered. See the scripts page (`scripts/README.md` in the application). The templates are also covered by the forbidden-content scan.

## Open verification items

Treat every template as a guess until the item that concerns it is checked. The trials answer these: the Windows trials of October 16 and 18, 2026, which were done by hand and have been reported, and the manually started workflow `.github/workflows/desktop-trial.yml`, which passed for Linux on October 20 and now also holds a Windows job and a backup and restore drill that have not run (see [What the next desktop trial checks](#what-the-next-desktop-trial-checks)).

### What the October 16 Windows trial showed

These were verified in the October 16 Windows trial, using the official FrankenPHP release for Windows from its public releases page:

- The Windows release is a folder (the program, PHP's DLLs, a folder of extension DLLs, `php.exe`), not a single file.
- With a `php.ini` beside the program and `extension_dir = "ext"`, the ten extensions Anvil needs loaded, with OPcache.
- Laravel ran on it in production mode, and the migrations ran on SQLite through the bundled `php.exe`.
- `php-server --listen 127.0.0.1:<port> --root <app>\public` served the app, listened only on 127.0.0.1, and had no admin port open.
- Every page carried the strict Content Security Policy and the other headers, and the setup wizard ran from the welcome page to the sign-in page.
- A rendered launcher started the server, and `-Stop` stopped it.

It found the problems this folder was changed for: no single file on Windows, the paths and the working directory, the `{{BINARY_NAME}}` name, the missing first-run steps, the launcher staying attached to a waiting caller, Caddy writing to the roaming application data, cached configuration, `php-cli` needing a newer PHP on Windows, and the unsigned program. It did not cover opening the Edge app window, the sign-in task, or a per-user install under the user's local programs folder.

### Windows re-trial (October 18, 2026)

The same FrankenPHP 1.13.0 release (digest checked) was assembled into an install folder from these templates. The folder name had a space in it, the data folder was redirected to a scratch location, and the launcher was run with `-NoOpen`. Verified:

- **`run --config` with the Caddyfile:** it starts and serves the app.
  - It listens on 127.0.0.1 only, and the admin port is closed.
  - Caddy's files stay in the data folder (`caddy\`, `xdg\`); nothing is written under the roaming application data.
  - Caddy's own log fills `logs\server.log`. Laravel's errors go to `storage\logs\laravel.log` in the data folder.
- **The first-run step:**
  - it created the storage skeleton, the SQLite file and `app.key`, whose access list is the current user only;
  - it ran the migrations and recorded the version from `RELEASE.json`.
  - A second start skipped the migrations and kept the same key.
- **The detached start:** the launcher returned while the server kept running, even though its caller captured the launcher's output.
  - It took about 20 s on the first run, including migrations, and about 4 s afterwards.
  - `-Stop` left no server process behind.
- **The smoke test** (`trial/smoke.sh`): 26 of 26 checks passed against the launcher-started server, including the full setup wizard, the strict security headers on every response and no inline code.
- **The relative `extension_dir`** works from `php.exe` (the migrations need `pdo_sqlite`) and from the server.
- **OPcache is built into PHP 8.5.** The `zend_extension` line was removed from `php.ini.template`; it only caused a warning.
- **Memory:** about 122 MB once serving.

**A build lesson from the re-trial:** when assembling the app folder, exclude only the repository's top-level `build\` folder. `app\public\build`, the compiled styles and scripts, must ship; without it every page fails with "Vite manifest not found".

### php-cli on Linux

The Linux program has no separate `php`, so the runner runs artisan with the program's own `php-cli`. The first Linux trial run (October 20, 2026, FrankenPHP v1.13.0 with PHP 8.5.11) stopped at its first check, and FrankenPHP's source explains why. Three limits apply to `php-cli` on PHP 8.5, the PHP inside the official binaries:

- **It runs only a script or `-r` code.** Options without a script, such as `-m`, `-v` and `-i`, print "this functionality is not available in frankenphp php-cli with a php version lower than 8.6" and stop. Options before the script, such as `-d`, are not read. The trial asks for the PHP version and the extension list with `-r` code instead; the list matches what `php -m` prints.
- **v1.13.0 passes its own name first**, before the script's, so Laravel's `artisan` reads the command line one place to the right and fails ("Command ... is not defined"). FrankenPHP fixed this in v1.13.1 (its issue 2690). The trial now uses v1.13.1, with its digest pinned.
- **With the app embedded, a script is found in the app only if its name ends in `.php`.** Any other name, `artisan` included, is looked for in the current folder.

So the runner calls `artisan.php`, a copy of `artisan`'s few lines kept in the app's root folder under a name that ends in `.php`. It also drops the extra first item when FrankenPHP v1.13.0 passes one, so it works with both releases. Its app check is `php-cli artisan.php env`, a real command, so a garbled command line fails there and not halfway through the migrations. Windows is not affected: it runs artisan with the bundled `php.exe`.

### Linux trial, second run (October 20, 2026)

With FrankenPHP v1.13.1 (digest pinned) and the changes above, the **folder job** got through every step except the smoke test:
- the extensions: all 24 present, with OPcache;
- the first run, and its repeat changing nothing;
- `/up` in 0.67 s, listening on 127.0.0.1 only;
- page loads averaging 6 ms, at 130 MB.

The smoke test failed only because the trial had first loaded a setup page 50 times to time it, and the smoke test's walk through setup then went past the limit of 60 setup requests a minute ("Too many requests" at the review step). The trial now runs the smoke test first, then times 50 loads of the sign-in page, which has no such limit.

The **embedded job** failed when linking the program: 567 undefined references, all from the image's prebuilt curl (HTTP/2, HTTP/3, SSH, LDAP) and libzip (zstd, xz, bzip2). The builder image ships libraries already built for its own, much longer list of extensions, and the trial's shorter list leaves out what those two need.

A third run (folder job: passed) tried emptying the image's whole build folder, which also removed tools the builder needs: it stopped at "re2c not installed". The trial's Dockerfile now deletes only `libcurl.a` and `libzip.a`. static-php-cli's source shows that a missing library file makes it build that library again, and that it then passes an explicit "off" for every optional library not in the build (for curl: nghttp2, nghttp3, ngtcp2, libssh2, LDAP, zstd; for libzip: zstd, xz, bzip2), even when leftover files for them are in the build folder.

### Linux trial passed (October 20, 2026)

The fourth run passed **both jobs** on GitHub's Ubuntu runner. The job summaries' figures (program size, build time, timings, memory) were not copied here. Passing means every check in `trial/run-trial.sh` passed for each way of holding the app:

- **Folder** (the official FrankenPHP v1.13.1 program, digest pinned, with the app beside it), and **embedded** (one program built with FrankenPHP's static builder, the app inside it, the image's curl and libzip rebuilt for Anvil's extension list).
- In both: every extension Anvil needs is present; the runner's first-run steps (storage folders, SQLite file, application key with mode 600, migrations and the setup code, all through `php-cli artisan.php`) work, and a repeat changes nothing; the server answers on 127.0.0.1 only, with no admin port; the smoke test passes: setup with the code read from the data folder, then signing in and out; and Caddy writes nothing into the home folder.

What this does not cover yet: a real desktop session (the menu entry, the user service under systemd, the app-mode window, Omarchy), arm64, musl systems other than the official program's, and the AUR package.

### Upload limits and restoring a backup on the setup pages

The setup pages can restore an encrypted backup from a file the person chooses (`/install/restore`), for a computer with no terminal, and that makes PHP's upload limits matter: PHP's defaults are 2 MB for a file and 8 MB for a whole request, far less than a real backup.

- **Windows:** `windows/php.ini.template` sets `upload_max_filesize` to 1024M and `post_max_size` to 1030M. This is a plain `php.ini` setting, and it is not tried. The Caddyfile has the same two lines (below), which is harmless beside it.
- **Linux:** the program has no `php.ini`, so PHP's defaults would apply (2 MB for a file, 8 MB for a request), and the restore page would refuse a bigger backup with a message that names the limit. `Caddyfile.template` therefore carries the two settings in the global `frankenphp` block, which is where FrankenPHP reads PHP settings from a Caddyfile:
  ```
  frankenphp {
      php_ini upload_max_filesize 1024M
      php_ini post_max_size 1030M
  }
  ```
  **This has not been tried, and the risk is real:** FrankenPHP stops with an error on a setting it does not know, so a wrong line would stop the server from starting. That is why the trial now has a step, "Check the Caddyfile" (`run-trial.sh validate`, which runs `<program> validate --config <Caddyfile>`, through the runner's `--validate` on Linux), that runs before any server is started with the file, and prints FAIL with the program's own message if the file is not accepted. A file that is accepted is still not proof that the setting took effect, so the drill also reads the limit off the restore page ("This server accepts files up to 1 GB.") and uploads a 10 MB file, which PHP's default 8 MB request limit would turn away. If `validate` rejects the lines, the fallback is a `php.ini` beside the program (the Windows template, without the extension lines) and `PHPRC` set to its folder in the runner, which is the mechanism Windows already uses. Until the trial has passed, a bigger backup can be restored with the runner's `--artisan` mode (see [Running a command by hand](#first-run)).

### What the next desktop trial checks

The workflow `.github/workflows/desktop-trial.yml` is started by hand, and it has three jobs. Every check prints a `PASS:` or `FAIL:` line, and a step with a failed check ends in an error, so a run is green or clearly failing; the summary page of the run lists the rows. The steps before the update step passed in the folder and Windows jobs on October 23, 2026; the update step (step 5 below) passed on Windows then, and on Linux once its fix was in (October 28, 2026, the forced failure rolled back with the books restored).

| Job | What it holds | Status |
|---|---|---|
| `folder` | Linux: the official FrankenPHP v1.13.1 program (digest pinned) with the app beside it | Passed on October 20, 2026, with the drill on October 23, 2026, and with the update step on October 28, 2026 |
| `embedded` | Linux: one program with the app embedded (built with the static builder) | Passed on October 20, 2026; the October 23 result is not recorded here. It has no update step: the packages hold the folder layout |
| `windows` | Windows: the official `frankenphp-windows-x86_64.zip` (digest pinned since October 23, 2026), the app beside it, started by the Windows launcher run through `powershell.exe`, the steps run in Git Bash | Passed on its first run, October 23, 2026, the update step included |

The steps, in order, for each job:

1. **Prepare, extensions, first run** (existing). Now also on Windows: the first-run steps are run through the launcher's `-Artisan` mode (twice, the second must change nothing).
2. **Check the Caddyfile** (new). `validate` on the rendered Caddyfile, which now holds the two `php_ini` lines. If FrankenPHP does not know the setting, this step names it, before any server is started with the file.
3. **Start, measure and smoke test** (existing, extended). Also: the scheduler is running beside the server (its process is alive and written in `scheduler.json`), and after the server is stopped the scheduler is gone within 60 seconds: on Linux the server is ended with a plain signal, so the scheduler has to notice by itself; on Windows the launcher's `-Stop` asks it.
4. **Backup and restore drill** (new). The second server is a second install of the same program, with its own empty data folder and port, started after the first has stopped:
   - install 1 starts again with its data; a backup key is made (not printed, mode 600 on Linux); a backup is made and verified with the key, and its checksum without it; install 1 stops and its scheduler with it;
   - install 2 starts (empty: `/` goes to `/install`) and has a scheduler before setup has finished; the setup code opens setup (read from the data folder, never printed) and the database step is done;
   - the restore page says the server accepts files up to 1 GB (the raised limit is in effect), offers to keep the key file, and the box is off; a 10 MB file reaches the restore and is refused as not a backup (with PHP's default limits it would be thrown away as too big);
   - the real backup is restored with the saved key file and "keep this key" ticked: the sign-in page says the books were restored and the key kept; the owner signs in with the password they had; the home page shows the business name;
   - the key was kept (`backup.key` holds the same key, mode 600 on Linux, `kept_at` recorded); the restored install backs up with it and the original key file opens that backup;
   - **the scheduler makes the daily backup.** The drill sets `ANVIL_BACKUP_TIME` to six minutes ahead (UTC), and waits for the restored install's scheduler to make the backup: a `scheduled` run, checked, in `backup-runs.json`. That only happens if the scheduler really starts `schedule:run`, which starts `anvil:backup --scheduled` with a PHP it can find; on Linux that is the `bin/php` script and `PHP_BINARY`, and this is the first time it is tried. This wait is why the drill step takes several minutes;
   - install 2 stops and its scheduler with it; neither the key nor the owner's password is in any log (the logs are searched before they are kept, and removed if either is found).
5. **Update trial** (new, 0.3; `folder` and `windows` jobs; `run-trial.sh update`). The 0.3 gate's "an update keeps the data", with the portable packages themselves, its own data folder (`anvil-books-update-trial`) and port (the trial port + 2), so it runs whether the drill passed or not:
   - a signing key for the run only, and four packages built by `package/package.sh` from this job's program: A (`0.3.0-trial.1`), B (`0.3.0-trial.2`, the same code relabelled), C (`0.3.0-trial.3`, B plus a migration that adds a table and one that fails) and D (`0.3.0-trial.4`, signed with another key); `SHA256SUMS` matches them;
   - A is unpacked the way a person would (`unzip` on Linux, which must keep the programs runnable; `Expand-Archive` on Windows, into a folder renamed to one with a space) and started from its own launcher or runner with nothing else set; it is set up by `smoke.sh` (an owner and a business name) and gets a backup key and a backup;
   - D is refused (another key) and A is refused (the same version), and nothing changes;
   - **B is installed through Settings › Updates**, signed in as the owner: the package uploaded and checked, then "Install now", which starts the launcher's helper on its own and is stopped by it. Then: the record says installed; `app/RELEASE.json` is B; the old program folder is kept as `<folder>.previous` and holds A; `app.key` and `backup.key` are unchanged; the migrations were recorded for B; the owner signs in with the same password and the business name is there; the page says "Updated from A to B"; the backup made just before the update is in the run log and opens with the key; the scheduler runs beside the new version;
   - **C is installed from the command line** (`-Update` / `--update`) and fails at its migration: the exit code says so and the output says plainly that the old version was put back; the record says rolled back because the new version did not start; the program folder holds B again and C is kept as `<folder>.failed`; B answers; the owner signs in and the business name is there (the books were restored); the database in use does not hold C's table and the database kept aside does; the keys are unchanged;
   - the app stops with its scheduler, and neither key nor the owner's password is in any of the update trial's logs.
6. **Summary** (existing), and the logs (only log files; they are kept for 3 days).

What a green run would show: the Windows folder app starts from its launcher with a scheduler beside it and stops cleanly; a backup restores into a second empty data folder of the same program, in the browser, with the upload limit raised on both platforms; the restored install has the owner and the business name; the daily backup is made by the scheduler on both. What it would not show: a real desktop session (the Start-menu shortcut, the Edge or Chromium app window, the systemd user service, Omarchy), arm64, a signed program, a clean machine (a GitHub runner is not one), or how `php_ini` behaves in a FrankenPHP other than v1.13.1.

Known weak points in the new steps, which a failure is most likely to be about:
- The `php_ini` lines in the Caddyfile (step 2); the Windows trial of October 18 ran this Caddyfile without them.
- The assumed layout of the Windows zip (the job looks for `frankenphp.exe` wherever it is in the zip and copies that folder), and `bash` in Git Bash calling `powershell.exe` with Windows paths.
- Two installs of one program at the same time are never run (the drill stops install 1 first), but the embedded program unpacks its app on each start, and whether the second start reuses the first's unpacked copy is unknown.
- The `bin/php` script and `PHP_BINARY` on the single Linux program (step 4, the scheduled backup).
- Timing: the scheduled backup is expected within about a minute of the set time; the wait is up to eight minutes.

### Still open

1. **The Caddyfile on Windows:** verified on October 18 (above). Still open: whether PHP warnings and errors from the server process reach a log the user can find.
2. **The Windows folder details:** OPcache, the relative `extension_dir` and a folder name with a space were verified on October 18. Still open: can the program be renamed from its release file name? The folder works from `%LOCALAPPDATA%\Programs`: the `installer` job installed, started, updated and removed it there (October 28, 2026).
3. **The launcher from a real shortcut:** the detached start and the key file's access list were verified on October 18, from a PowerShell caller. Still open: a real Start-menu shortcut, the lock that stops two launchers colliding, and the message after a failed migration.
4. **SQLite inside the user's data folder.** Does a database file there work, including locking and write-ahead mode, next to a virus scanner?
5. **Edge app mode.** Does `msedge --app=<address>` open a window without browser chrome? What happens when Edge is already running? Is Edge present on every Windows version we target, and does the fallback to the default browser work? How does the window appear in the taskbar?
6. **Signing.** Does the app qualify for a free open-source signing service, what does that service need (a public repository and public builds), and what does an unsigned build show to users in the meantime? The installer template only has a commented placeholder.
7. **Start at sign-in without admin rights.** The launcher's `-RegisterSignInTask` option creates the scheduled task with the PowerShell task commands; the installer runs it when its box is ticked, and the `installer` job turns it on and off (as the runner's user, an administrator, so it does not answer this). Can a standard user create a sign-in task for themselves that way? The task is created with no time limit because a task made with `schtasks.exe` gets a 72-hour limit by default, and the app is started by the task so it would be stopped with it. Is that enough to keep the app running? If a standard user cannot create the task, use a shortcut in the Startup folder instead.
8. **Quiet.** Does a packet capture of the idle app show no outbound traffic at all? The "no telemetry" statement stays a plan until it does.
9. **Background work.** Built, not yet tried on a desktop: the scheduler runs beside the server as `artisan anvil:scheduler` (see [First run](#first-run)), so the 02:30 daily backup and the hourly catch-up check run on the desktop, and the start-up check for a missed backup is the fallback. The PHP side is tested, and was run live on a Windows PC beside PHP's built-in server: it made the scheduled backup at the set time and ended 13 seconds after the server was ended. Still open: the launchers' part of it on a real desktop (Windows `Start-Process` and `-Stop`, the Linux runner's background start, the `bin/php` script and `PHP_BINARY` for the single program, and `php-cli` running the scheduled commands), which the next trial checks. The queue workers are not needed yet (nothing queues work). Whether the scheduler should also be restarted by something if it dies while the server lives is not decided.
10. **Stopping.** The app keeps running after its window is closed. Windows has `launcher.ps1 -Stop`; Linux has `systemctl --user stop`. Is that acceptable, or does the app need an in-app Quit?
11. **Windows console flash.** Starting the launcher through PowerShell may flash a console window. A small compiled launcher would avoid it.
12. **Linux: the single binary.** Partly answered by the trial that passed on October 20 (above): the static builder makes a working program with the extensions the app needs, `php-cli artisan.php` works against the embedded app from the install folder, and the program stays on 127.0.0.1 with no admin port. Still open: how big is the program (the summary has the figure; it is not recorded here)? Does `php-server` use the Caddyfile embedded in the app, or only its own `--listen` flag (both keep it on 127.0.0.1)? Where does the embedded app get unpacked on each start, and how long does that take? Does the program run on musl systems and on arm64 (the trial builds the glibc single program, and uses the official release as the app-folder program, on x86_64 only)?
13. **Linux: the service and Omarchy.** Built (see [The install paths (0.4)](#the-install-paths-04)); the `tarball` job is the first run of the service under systemd. Still open after it: a real desktop session (the menu entry in a real menu, the app-mode window, Omarchy itself), a session whose `XDG_DATA_HOME` differs from the user manager's (the launcher and the service would then disagree about the data folder), and the exit code 78 that stops restarts. Would Omarchy's own web-app helpers be a better fit than a plain menu entry? The PKGBUILD keeps `!strip`.
14. **Docker.** Built: the image (`build/docker/Dockerfile.template`), its entry point, which does the first-run steps (the application key and the migrations), a health check, and the Compose file (see the Docker files (`build/docker/README.md` in the application)). The release workflow built the image on GitHub (October 27, 2026, on the base image by its digest); the `docker` job's results are not recorded here yet. Still open: the base image's digest is not pinned yet (pin it after the first green run), and whether `install-php-extensions` builds the same extensions on every run of the same base image.
15. **Updates.** Built: see [Updates](#updates) and `docs/updates.md`. Rehearsed on a Windows PC with stand-ins; the trial's update step checks it on real FrankenPHP for the first time. Still open: the WMI start of the helper from a real FrankenPHP server, `systemd-run` under a real user service, the folder swap on a machine with a real virus scanner and a person's windows open, updating the single Linux program, and in-app updates for web hosting.

## Toolchain not verified

`frankenphp/build.sh` exits with code 3 and the message "toolchain not verified; see packages/platform/desktop/README.md" unless the flag file `packages/platform/desktop/frankenphp/.toolchain-verified` exists. Create that file by hand, and only after the trial above has passed. Git ignores it. Even with the flag present, the script has no live build steps yet: it exits with code 4 and says so.
