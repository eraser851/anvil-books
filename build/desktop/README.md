# Desktop build templates

Status: planned; not built or tested. Toolchain not verified.

This folder holds templates and notes for the planned Anvil Books desktop app. There is no binary here, nothing downloads, and nothing builds. Nothing in this folder claims that any platform works. Every file is a plan written down so the toolchain trial (see [Open verification items](#open-verification-items)) has somewhere to start. A first trial on Windows was done on October 16, 2026; this folder was changed to follow what it found, and the changes themselves have not been tried.

## The plan in plain English

The desktop app is meant to be "click an icon and it loads".

- **Windows: a folder. Linux: one program.** On Windows the server is the official FrankenPHP release, which comes as a folder (the program, PHP's own DLLs, a folder of extensions, a `php.ini`), so the app ships as a folder too, in an installer or a portable ZIP. The single embedded file, with PHP and the app inside one program, applies to Linux only. See [The Windows folder](#the-windows-folder).
- **Private to your computer.** It listens only on the loopback address, 127.0.0.1, on a port you can change. Other computers on your network cannot reach it.
- **SQLite.** The database is one SQLite file in your own data folder (see [Data folder rules](#data-folder-rules)).
- **No admin rights, no telemetry.** Nothing is written outside your user profile, and the app sends nothing anywhere on its own.

### Windows

- An installer made with Inno Setup, and a portable ZIP that needs no installation. Both hold the same folder.
- A Start-menu shortcut that runs a small launcher script. The launcher does the [first-run steps](#first-run), starts the server if it is not running, waits for it to answer, then opens Microsoft Edge in app mode (`msedge --app=http://127.0.0.1:{{PORT}}`). If Edge cannot be found it opens your default browser.
- An optional scheduled task that starts the app in the background when you sign in to Windows.
- Code signing comes later, through a free open-source signing service. Until releases are signed, Windows SmartScreen is expected to warn when the program is first run. The installer template has a commented placeholder and nothing else: there are no credentials, and none belong in this repository.

### Linux, including Omarchy

- One program with PHP and the app embedded in it, built with FrankenPHP's static builder.
- A `.desktop` entry (the menu icon) and a systemd `--user` service (a per-user background service that needs no administrator rights). The service runs a small runner script that does the [first-run steps](#first-run) and then starts the server.
- A `PKGBUILD` for the Arch User Repository (AUR), and a plain tarball.
- An install helper for Omarchy (an Arch Linux based desktop). It installs the menu entry, which opens the app in a Chromium app-mode window, and offers to enable the user service. It writes only inside your home folder and never changes system files.

### Docker Compose

Optional and never required. One service, one named volume for data, and the port published on the loopback address only. See [the Docker templates](../docker/README.md).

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
    LICENSE                 the license text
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

The file turns off the admin endpoint and automatic HTTPS, binds to 127.0.0.1 only, puts Caddy's storage and its log in the data folder, and serves `public` with `php_server`. A site address alone does not limit Caddy to the loopback address, so the file also says `bind 127.0.0.1`. The trial ran the server with `php-server --listen 127.0.0.1:<port> --root <app>\public`, which listened only on 127.0.0.1 with no admin port open (verified in the October 16 Windows trial); running it from a Caddyfile with `run --config` has not been tried.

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

**The check for a missed backup.** Once the server is up and setup has finished (there is an `install.json` in the data folder): `artisan anvil:backup:catch-up --scheduled`, started **in the background** and not waited for. This is not one of the first-run steps, because it is not needed to start the app. The app has no scheduler of its own yet (see the open item "Background work" below), so a computer that was switched off at the daily backup time gets its backup from this check, each time the app starts. The command does nothing unless the daily backup time has passed today and there is no backup from the last 24 hours, tries once a day at most, never runs beside another backup, and records what it did in `backup-runs.json` (see [backup and restore](../../docs/backup-restore.md#a-missed-backup-the-catch-up-check)). On Windows the launcher starts it after the server answers, and only when it started the server (not when the server was already running); on Linux the runner starts it just before it starts the server (so it does not wait for the server), and not with `--prepare-only`. A failure to start it is logged and never stops the app from opening. Neither has been tried in a trial.

When it opens the window, the launcher (Windows) or `launch.sh` (Linux) checks whether setup has finished. If it has not, it reads the code from `setup-code.txt` and opens `/install/unlock?code=<code>`, which enters the code and goes straight to the first step, so a desktop user never has to type it. Once setup has finished, it opens the home page. Setup deletes the code when it finishes. This step has not been tried in a desktop trial yet; the smoke test does enter the code from the data folder.

The environment both platforms set for the server and for artisan: `ANVIL_DATA_DIR`, `ANVIL_APP_DIR`, `ANVIL_PORT`, `LARAVEL_STORAGE_PATH`, `DB_CONNECTION`, `DB_DATABASE`, `APP_ENV` (production), `APP_DEBUG` (false), `APP_URL` and `APP_KEY`, plus `PHPRC` on Windows and `XDG_DATA_HOME` and `XDG_CONFIG_HOME` on both.

## What is in this folder

| File | What it is |
|---|---|
| [Caddyfile.template](Caddyfile.template) | The server configuration, used by both platforms (see [How the server is started](#how-the-server-is-started)). |
| [frankenphp/build.sh](frankenphp/build.sh) | Build entry point. It stops with exit code 3 until the toolchain has been verified. After that gate it holds commented steps only. |
| [trial/smoke.sh](trial/smoke.sh) | The smoke test: a bash and curl script that checks the health page, the redirect, the headers, the markup, a full setup wizard walk (with the setup code read from the data folder), and signing in and out. It is the check the toolchain trial runs. |
| [trial/run-trial.sh](trial/run-trial.sh) | The steps of the Linux trial, called by the manually started workflow `.github/workflows/desktop-trial.yml`. |
| [windows/installer.iss.template](windows/installer.iss.template) | Inno Setup script: per-user install of the whole folder, Start-menu shortcut, optional sign-in task. |
| [windows/launcher.ps1.template](windows/launcher.ps1.template) | The launcher (PowerShell 5.1 compatible): first-run steps, then the server, then the window. |
| [windows/php.ini.template](windows/php.ini.template) | The `php.ini` that sits next to the program. |
| [windows/start.cmd.template](windows/start.cmd.template) | A double-clickable start file for the portable ZIP, because a `.ps1` file opens in an editor when double-clicked. |
| [linux/anvil-books.desktop.template](linux/anvil-books.desktop.template) | The menu entry. |
| [linux/anvil-books.service.template](linux/anvil-books.service.template) | The systemd `--user` service. It runs the runner. |
| [linux/run.sh.template](linux/run.sh.template) | The Linux runner: first-run steps, then the server. |
| [linux/launch.sh.template](linux/launch.sh.template) | The Linux launcher: starts the service without waiting, waits for the app, opens the app window. |
| [linux/PKGBUILD.template](linux/PKGBUILD.template) | An AUR package recipe for the prebuilt tarball. |
| [linux/install-omarchy.sh.template](linux/install-omarchy.sh.template) | The per-user install helper. |
| [../docker/compose.yml.template](../docker/compose.yml.template) | The optional Compose file. |

### Naming rule

A rendered file keeps its template name without the `.template` ending. `Caddyfile.template` becomes `Caddyfile` and `php.ini.template` becomes `php.ini`. The Linux file names that start with `anvil-books` stand in for `{{APP_ID}}`, so `anvil-books.desktop.template` becomes `{{APP_ID}}.desktop`. `launch.sh.template` becomes `{{APP_ID}}-launch` and `run.sh.template` becomes `{{APP_ID}}-run`, with no extension.

### What the packages contain

- **Windows staging folder (the installer's source, and the portable ZIP):** the folder shown in [The Windows folder](#the-windows-folder): `{{BINARY_NAME}}.exe`, the DLLs, `php.exe`, `ext\`, `php.ini`, `Caddyfile`, `launcher.ps1`, `start.cmd`, the license text, the icon and `app\`.
- **Linux tarball (flat, no parent folder):** the program `{{BINARY_NAME}}` (with the app and the `Caddyfile` inside it), `{{APP_ID}}-run`, `{{APP_ID}}-launch`, `{{APP_ID}}.desktop`, `{{APP_ID}}.service`, `install-omarchy.sh`, `LICENSE` and, if there is one, `{{APP_ID}}.svg`.

## Building the app

The notes below apply to both platforms. The steps are written as comments in [frankenphp/build.sh](frankenphp/build.sh), which builds nothing yet.

- **Install and build:** `composer install --no-dev --optimize-autoloader`, then `npm ci` and `npm run build`.
- **Do not run `config:cache`, and never ship `bootstrap/cache/config.php`.** A cached configuration records absolute paths. In the trial it captured the trial machine's paths, and the launcher's environment then had no effect until `config:clear`. The launcher also removes one if it finds it.
- **Route and view caching are optional.** If they are used, make them on the person's own computer, not in the build: compiled views go into the data folder under names made from the view's full path, so views compiled elsewhere would not be found.
- **Resolve the symbolic links.** Composer links `packages/*` into `vendor/anvil` as symbolic links (`composer.json` asks for that), sometimes with absolute targets. Copy the finished app with the links resolved into real folders, or the copy points back at the build machine.
- **Write `RELEASE.json`** into the app folder, with the release version (see [First run](#first-run), step 5).
- **Leave out** tests, `node_modules`, development files, local `.env` files, local databases and the `storage` folder.
- **Linux extension list.** The single binary is built with the extensions named explicitly, not guessed from `composer.json`: ctype, curl, dom, fileinfo, filter, gd, iconv, intl, mbstring, opcache, openssl, pdo, pdo_sqlite, phar, session, simplexml, sodium, sqlite3, tokenizer, xml, xmlreader, xmlwriter, zip and zlib. The workflow checks that the program reports the ones Anvil needs.
- **Linux, embedding.** Use FrankenPHP's static builder as its embedding documentation describes; the `embedded` job of the trial workflow is the working draft.

## Data folder rules

The program files and the data are kept apart. The program files are read-only and can be replaced by an update. The data belongs to the user.

| Platform | Data folder |
|---|---|
| Windows | `%LOCALAPPDATA%\{{APP_DIR_NAME}}` |
| Linux | `$XDG_DATA_HOME/{{APP_DIR_NAME}}`, and if `XDG_DATA_HOME` is unset or empty, `~/.local/share/{{APP_DIR_NAME}}` |
| Docker | a named volume (see the Docker templates) |

- The data folder holds the SQLite database file (`database.sqlite`), the application key (`app.key`), the migration marker (`migrated-version.txt`), the setup wizard's `install.json` and `settings.json` (and `setup-code.txt` until setup finishes), the app's `storage` folder, a copy of the `Caddyfile`, Caddy's own files (`caddy`, `xdg`) and the logs (`logs/launcher.log`, `logs/server.log`; the app's own log is in `storage/logs`).
- Back up the whole folder, and treat `app.key` and `settings.json` like passwords: without the key, encrypted data cannot be read.
- The installer and the portable ZIP use the same Windows data folder, so changing between them keeps your data.
- On Windows the installer puts the program files in a different folder, still inside the user profile and never a system folder. Uninstalling, or removing the Linux package, leaves the data folder alone. Deleting it is something you do yourself.
- On Linux the one setting a person may want to change, the port, lives in a small settings file at `$XDG_CONFIG_HOME/{{APP_DIR_NAME}}/settings.env` (default `~/.config/{{APP_DIR_NAME}}/settings.env`). That is configuration, not data. It holds one line, `ANVIL_PORT=` followed by the number.
- On Windows the port can be set with the user environment variable `ANVIL_PORT` or with the launcher's `-Port` option.
- Environment variable names in the templates (`ANVIL_DATA_DIR`, `ANVIL_APP_DIR`, `ANVIL_PORT`, `DB_CONNECTION`, `DB_DATABASE`, `LARAVEL_STORAGE_PATH`, `APP_ENV`, `APP_DEBUG`, `APP_URL`, `APP_KEY`, `PHPRC`) follow `config/anvil.php` and `.env.example` as they are today, plus the storage override, the server's folders and the application key. They are not placeholders.

## Placeholders

Every changeable value in a template is a `{{PLACEHOLDER}}`: two opening braces, a name in capital letters, digits and underscores, two closing braces. The loopback address `127.0.0.1` is the only literal address allowed. `php scripts/check-templates.php` fails if a template uses a name that is not in this table.

| Placeholder | Meaning |
|---|---|
| `{{APP_NAME}}` | The name shown to people, such as in the Start menu and the installer. |
| `{{APP_ID}}` | A short lowercase name for file names, the service, the package and the desktop entry. Letters, digits and hyphens only. |
| `{{APP_DIR_NAME}}` | The folder name used for the install folder and under the user's data folder. |
| `{{APP_SUMMARY}}` | A one-line description of the app. |
| `{{BINARY_NAME}}` | The file name of the server program, **without `.exe`**: the Windows launcher adds `.exe` itself. On Linux it is the name of the single program. |
| `{{VERSION}}` | The release version, with no leading `v`. For the PKGBUILD it must not contain a hyphen. The Linux runner also records it after the migrations. |
| `{{PORT}}` | The default loopback port on the host. The user can change it; the Caddyfile and the launchers take the port from `ANVIL_PORT` and fall back to this one. |
| `{{PUBLISHER}}` | The publisher's name, shown by Windows in the installer and in Installed apps. |
| `{{PROJECT_URL}}` | The project's home page address. |
| `{{SUPPORT_URL}}` | Where people get help. |
| `{{LICENSE_ID}}` | The license's SPDX identifier, for the PKGBUILD. |
| `{{LICENSE_FILE}}` | The path to the license text shown by the Windows installer. |
| `{{ICON_FILE}}` | The path to the Windows icon file used by the installer. |
| `{{TASK_NAME}}` | The name of the Windows scheduled task that starts the app at sign-in. |
| `{{STAGING_DIR}}` | The folder holding the whole Windows folder app that the installer packs. |
| `{{OUTPUT_DIR}}` | The folder where the compiler writes the installer. |
| `{{SIGN_TOOL_NAME}}` | The name of a signing tool defined on the compiler's command line. A placeholder only; no credentials. |
| `{{BROWSER_COMMAND}}` | The command that starts a Chromium-based browser on Linux. |
| `{{BROWSER_PACKAGE}}` | The package that provides that browser, listed as an optional dependency in the PKGBUILD. |
| `{{MAINTAINER}}` | The package maintainer's name and contact line, for the PKGBUILD header. |
| `{{RELEASE_URL_X86_64}}` | The full download address of the Linux tarball for x86_64. |
| `{{RELEASE_URL_AARCH64}}` | The full download address of the Linux tarball for arm64. |
| `{{SHA256_X86_64}}` | The SHA-256 checksum of that x86_64 tarball. |
| `{{SHA256_AARCH64}}` | The SHA-256 checksum of that arm64 tarball. |
| `{{IMAGE}}` | The container image name for Docker Compose. |
| `{{CONTAINER_PORT}}` | The port the app listens on inside the container. |
| `{{CONTAINER_DATA_DIR}}` | The data folder inside the container. |
| `{{VOLUME_NAME}}` | The name of the Docker volume that keeps the data. |

## How the templates are filled in

A later build step replaces each `{{NAME}}` with its value and writes the result under the naming rule above. That step does not exist yet, and nothing in this repository is rendered by a build. The commented steps in `frankenphp/build.sh` sketch where it fits. Keep this table and the templates in step: the checker reads this table. Every placeholder is filled at build time. Values that change on each computer (the data folder, the app folder, the port) are not placeholders: they come from the environment at run time.

## Checking the templates

From the repository root:

```
php scripts/check-templates.php
```

It fails if a template contains a user path, a hard-coded port, a literal host name or address, a version number, an email address, a placeholder that is not in the table above, or an unclosed `{{`. It reads every file under `build/` whose name contains `.template`, so the Caddyfile, `php.ini` and runner templates are covered. See [the scripts page](../../scripts/README.md). The templates are also covered by the forbidden-content scan.

## Open verification items

Treat every template as a guess until the item that concerns it is checked. Two trials answer these: the Windows trial of October 16, 2026, which was done by hand and has been reported, and the Linux trial, which is the manually started workflow `.github/workflows/desktop-trial.yml` and has not run yet.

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

The fourth run, after commit 5d5f823, passed **both jobs** on GitHub's Ubuntu runner (reported by Tony). The job summaries' figures (program size, build time, timings, memory) were not copied here. Passing means every check in `trial/run-trial.sh` passed for each way of holding the app:

- **Folder** (the official FrankenPHP v1.13.1 program, digest pinned, with the app beside it), and **embedded** (one program built with FrankenPHP's static builder, the app inside it, the image's curl and libzip rebuilt for Anvil's extension list).
- In both: every extension Anvil needs is present; the runner's first-run steps (storage folders, SQLite file, application key with mode 600, migrations and the setup code, all through `php-cli artisan.php`) work, and a repeat changes nothing; the server answers on 127.0.0.1 only, with no admin port; the smoke test passes: setup with the code read from the data folder, then signing in and out; and Caddy writes nothing into the home folder.

What this does not cover yet: a real desktop session (the menu entry, the user service under systemd, the app-mode window, Omarchy), arm64, musl systems other than the official program's, and the AUR package.

### Upload limits and restoring a backup on the setup pages

The setup pages can restore an encrypted backup from a file the person chooses (`/install/restore`), for a computer with no terminal, and that makes PHP's upload limits matter: PHP's defaults are 2 MB for a file and 8 MB for a whole request, far less than a real backup.

- **Windows:** `windows/php.ini.template` sets `upload_max_filesize` to 1024M and `post_max_size` to 1030M. This is a plain `php.ini` setting, and it is not tried.
- **Linux:** the program has no `php.ini`, so the defaults apply, and the restore page shows 2 MB and refuses a bigger backup with a message that names the limit. The plan is the `php_ini` setting that FrankenPHP reads in the global `frankenphp` block of the Caddyfile (`php_ini upload_max_filesize 1024M` and `php_ini post_max_size 1030M`). It is not in `Caddyfile.template`, because a Caddyfile that FrankenPHP does not accept would stop the server from starting, and the next Linux trial is where that should be found out. Until then, a bigger backup is restored with `<program> php-cli artisan.php anvil:backup:restore <file> --key-file=<file>`.

### Still open

1. **The Caddyfile on Windows:** verified on October 18 (above). Still open: whether PHP warnings and errors from the server process reach a log the user can find.
2. **The Windows folder details:** OPcache, the relative `extension_dir` and a folder name with a space were verified on October 18. Still open: can the program be renamed from its release file name, and does the folder work from `%LOCALAPPDATA%\Programs`?
3. **The launcher from a real shortcut:** the detached start and the key file's access list were verified on October 18, from a PowerShell caller. Still open: a real Start-menu shortcut, the lock that stops two launchers colliding, and the message after a failed migration.
4. **SQLite inside the user's data folder.** Does a database file there work, including locking and write-ahead mode, next to a virus scanner?
5. **Edge app mode.** Does `msedge --app=<address>` open a window without browser chrome? What happens when Edge is already running? Is Edge present on every Windows version we target, and does the fallback to the default browser work? How does the window appear in the taskbar?
6. **Signing.** Does the app qualify for a free open-source signing service, what does that service need (a public repository and public builds), and what does an unsigned build show to users in the meantime? The installer template only has a commented placeholder.
7. **Start at sign-in without admin rights.** The launcher's `-RegisterSignInTask` option creates the scheduled task with the PowerShell task commands. Can a standard user create a sign-in task for themselves that way? The task is created with no time limit because a task made with `schtasks.exe` gets a 72-hour limit by default, and the app is started by the task so it would be stopped with it. Is that enough to keep the app running? If a standard user cannot create the task, use a shortcut in the Startup folder instead.
8. **Quiet.** Does a packet capture of the idle app show no outbound traffic at all? The "no telemetry" statement stays a plan until it does.
9. **Background work.** Can the scheduler and the queue workers run inside the one process? **Still open, and it matters for backups:** nothing runs Laravel's scheduler on the desktop, so the 02:30 daily backup never fires there. The stopgap is the start-up check for a missed backup (see [First run](#first-run)), which gives a desktop one backup each time the app is started after the daily time; an app that stays open for days gets none in between. Running `artisan schedule:work` beside the server (a second detached process on Windows, a second user service or a background job on Linux) would give the daily and hourly entries; it has not been written or tried.
10. **Stopping.** The app keeps running after its window is closed. Windows has `launcher.ps1 -Stop`; Linux has `systemctl --user stop`. Is that acceptable, or does the app need an in-app Quit?
11. **Windows console flash.** Starting the launcher through PowerShell may flash a console window. A small compiled launcher would avoid it.
12. **Linux: the single binary.** Partly answered by the trial that passed on October 20 (above): the static builder makes a working program with the extensions the app needs, `php-cli artisan.php` works against the embedded app from the install folder, and the program stays on 127.0.0.1 with no admin port. Still open: how big is the program (the summary has the figure; it is not recorded here)? Does `php-server` use the Caddyfile embedded in the app, or only its own `--listen` flag (both keep it on 127.0.0.1)? Where does the embedded app get unpacked on each start, and how long does that take? Does the program run on musl systems and on arm64 (the trial builds the glibc single program, and uses the official release as the app-folder program, on x86_64 only)?
13. **Linux: the service and Omarchy.** Does the user service work as written, including the `$XDG_DATA_HOME` fallback and the exit code 78 that stops restarts? Does the app-mode window group correctly under Omarchy? Would Omarchy's own web-app helpers be a better fit than a plain menu entry? Does the PKGBUILD need `!strip`? Are `%E` and `%h` available in the systemd version Omarchy ships?
14. **Docker.** There is no image and no Dockerfile yet. The Compose file assumes the image listens on all addresses inside the container and that a stock health check is possible. It also does not do the first-run steps (the application key and the migrations).
15. **Updates.** The in-app updater is a separate work package and is not in these templates.

## Toolchain not verified

`frankenphp/build.sh` exits with code 3 and the message "toolchain not verified; see build/desktop/README.md" unless the flag file `build/desktop/frankenphp/.toolchain-verified` exists. Create that file by hand, and only after the trial above has passed. Git ignores it. Even with the flag present, the script has no live build steps yet: it exits with code 4 and says so.
