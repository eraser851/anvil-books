# Desktop build templates

Status: planned; not built or tested. Toolchain not verified.

This folder holds templates and notes for the planned Anvil Books desktop app. There is no binary here, nothing downloads, and nothing builds. Nothing in this folder claims that any platform works. Every file is a plan written down so the toolchain trial (see [Open verification items](#open-verification-items)) has somewhere to start.

## The plan in plain English

The desktop app is meant to be "click an icon and it loads".

- **One program.** A single FrankenPHP static binary with PHP and the app embedded in it. There is nothing else to install.
- **Private to your computer.** It listens only on the loopback address, 127.0.0.1, on a port you can change. Other computers on your network cannot reach it.
- **SQLite.** The database is one SQLite file in your own data folder (see [Data folder rules](#data-folder-rules)).
- **No admin rights, no telemetry.** Nothing is written outside your user profile, and the app sends nothing anywhere on its own.

### Windows

- An installer made with Inno Setup, and a portable ZIP that needs no installation.
- A Start-menu shortcut that runs a small launcher script. The launcher starts the binary if it is not running, waits for it to answer, then opens Microsoft Edge in app mode (`msedge --app=http://127.0.0.1:{{PORT}}`). If Edge cannot be found it opens your default browser.
- An optional scheduled task that starts the app in the background when you sign in to Windows.
- Code signing comes later, through a free open-source signing service. The installer template has a commented placeholder and nothing else: there are no credentials, and none belong in this repository.

### Linux, including Omarchy

- A `.desktop` entry (the menu icon) and a systemd `--user` service (a per-user background service that needs no administrator rights).
- A `PKGBUILD` for the Arch User Repository (AUR), and a plain tarball.
- An install helper for Omarchy (an Arch Linux based desktop). It installs the menu entry, which opens the app in a Chromium app-mode window, and offers to enable the user service. It writes only inside your home folder and never changes system files.

### Docker Compose

Optional and never required. One service, one named volume for data, and the port published on the loopback address only. See [the Docker templates](../docker/README.md).

### macOS

Later. It follows Windows and Linux, and there are no macOS templates yet.

## What is in this folder

| File | What it is |
|---|---|
| [frankenphp/build.sh](frankenphp/build.sh) | Build entry point. It stops with exit code 3 until the toolchain has been verified. After that gate it holds commented steps only. |
| [windows/installer.iss.template](windows/installer.iss.template) | Inno Setup script: per-user install, Start-menu shortcut, optional sign-in task. |
| [windows/launcher.ps1.template](windows/launcher.ps1.template) | The launcher (PowerShell 5.1 compatible). |
| [windows/start.cmd.template](windows/start.cmd.template) | A double-clickable start file for the portable ZIP, because a `.ps1` file opens in an editor when double-clicked. |
| [linux/anvil-books.desktop.template](linux/anvil-books.desktop.template) | The menu entry. |
| [linux/anvil-books.service.template](linux/anvil-books.service.template) | The systemd `--user` service. |
| [linux/launch.sh.template](linux/launch.sh.template) | The Linux launcher: starts the service, waits for it, opens the app window. |
| [linux/PKGBUILD.template](linux/PKGBUILD.template) | An AUR package recipe for the prebuilt tarball. |
| [linux/install-omarchy.sh.template](linux/install-omarchy.sh.template) | The per-user install helper. |
| [../docker/compose.yml.template](../docker/compose.yml.template) | The optional Compose file. |

### Naming rule

A rendered file keeps its template name without the `.template` ending. The Linux file names that start with `anvil-books` stand in for `{{APP_ID}}`, so `anvil-books.desktop.template` becomes `{{APP_ID}}.desktop`. `launch.sh.template` becomes `{{APP_ID}}-launch`, with no extension.

### What the packages contain

- **Windows staging folder:** `{{BINARY_NAME}}.exe`, `launcher.ps1`, `start.cmd`, the license text and the icon.
- **Linux tarball (flat, no parent folder):** the binary `{{BINARY_NAME}}`, `{{APP_ID}}-launch`, `{{APP_ID}}.desktop`, `{{APP_ID}}.service`, `install-omarchy.sh`, `LICENSE` and, if there is one, `{{APP_ID}}.svg`.

## Data folder rules

The program files and the data are kept apart. The program files are read-only and can be replaced by an update. The data belongs to the user.

| Platform | Data folder |
|---|---|
| Windows | `%LOCALAPPDATA%\{{APP_DIR_NAME}}` |
| Linux | `$XDG_DATA_HOME/{{APP_DIR_NAME}}`, and if `XDG_DATA_HOME` is unset or empty, `~/.local/share/{{APP_DIR_NAME}}` |
| Docker | a named volume (see the Docker templates) |

- The data folder holds the SQLite database file, uploaded files, the app's storage folder and the logs.
- The installer and the portable ZIP use the same Windows folder, so changing between them keeps your data.
- On Windows the installer puts the program files in a different folder, still inside the user profile and never a system folder. Uninstalling, or removing the Linux package, leaves the data folder alone. Deleting it is something you do yourself.
- On Linux the one setting a person may want to change, the port, lives in a small settings file at `$XDG_CONFIG_HOME/{{APP_DIR_NAME}}/settings.env` (default `~/.config/{{APP_DIR_NAME}}/settings.env`). That is configuration, not data. It holds one line, `ANVIL_PORT=` followed by the number.
- On Windows the port can be set with the user environment variable `ANVIL_PORT` or with the launcher's `-Port` option.
- Environment variable names in the templates (`ANVIL_DATA_DIR`, `ANVIL_PORT`, `DB_CONNECTION`, `DB_DATABASE`, `LARAVEL_STORAGE_PATH`, `APP_ENV`, `APP_DEBUG`, `APP_URL`) follow `config/anvil.php` and `.env.example` as they are today, plus the storage override. They are not placeholders. Confirm them in the toolchain trial.

## Placeholders

Every changeable value in a template is a `{{PLACEHOLDER}}`: two opening braces, a name in capital letters, digits and underscores, two closing braces. The loopback address `127.0.0.1` is the only literal address allowed. `php scripts/check-templates.php` fails if a template uses a name that is not in this table.

| Placeholder | Meaning |
|---|---|
| `{{APP_NAME}}` | The name shown to people, such as in the Start menu and the installer. |
| `{{APP_ID}}` | A short lowercase name for file names, the service, the package and the desktop entry. Letters, digits and hyphens only. |
| `{{APP_DIR_NAME}}` | The folder name used for the install folder and under the user's data folder. |
| `{{APP_SUMMARY}}` | A one-line description of the app. |
| `{{BINARY_NAME}}` | The file name of the single program, without `.exe`. |
| `{{VERSION}}` | The release version, with no leading `v`. For the PKGBUILD it must not contain a hyphen. |
| `{{PORT}}` | The default loopback port on the host. The user can change it. |
| `{{PUBLISHER}}` | The publisher's name, shown by Windows in the installer and in Installed apps. |
| `{{PROJECT_URL}}` | The project's home page address. |
| `{{SUPPORT_URL}}` | Where people get help. |
| `{{LICENSE_ID}}` | The license's SPDX identifier, for the PKGBUILD. |
| `{{LICENSE_FILE}}` | The path to the license text shown by the Windows installer. |
| `{{ICON_FILE}}` | The path to the Windows icon file used by the installer. |
| `{{TASK_NAME}}` | The name of the Windows scheduled task that starts the app at sign-in. |
| `{{STAGING_DIR}}` | The folder holding the files the Windows installer packs. |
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

A later build step replaces each `{{NAME}}` with its value and writes the result under the naming rule above. That step does not exist yet, and nothing in this repository is rendered. The commented steps in `frankenphp/build.sh` sketch where it fits. Keep this table and the templates in step: the checker reads this table.

## Checking the templates

From the repository root:

```
php scripts/check-templates.php
```

It fails if a template contains a user path, a hard-coded port, a literal host name or address, a version number, an email address, a placeholder that is not in the table above, or an unclosed `{{`. See [the scripts page](../../scripts/README.md). The templates are also covered by the forbidden-content scan.

## Open verification items

None of this has been checked. These are the questions the toolchain trial has to answer. Until it does, treat every template as a guess.

1. **FrankenPHP's Windows static build with the embedded app.** Is there a Windows build that embeds a Laravel app in one file? Which PHP extensions does it include (everything the app needs, such as the SQLite driver, the PDF library's needs, and the encryption and string extensions)? What is the exact command line that serves the embedded app on the loopback address and a chosen port (the templates assume `php-server --listen 127.0.0.1:{{PORT}}`)? Does it run as a standard user with no extra runtime install? If not, the fallbacks are a binary plus an app folder, or a native wrapper.
2. **SQLite inside the binary.** Is the SQLite driver compiled in, at a version the framework accepts? Does a database file in the user's data folder work, including locking and write-ahead mode, next to a virus scanner?
3. **Edge app mode.** Does `msedge --app=<address>` open a window without browser chrome? What happens when Edge is already running? Is Edge present on every Windows version we target, and does the fallback to the default browser work? How does the window appear in the taskbar?
4. **Signing.** Does the app qualify for a free open-source signing service, what does that service need (a public repository and public builds), and what does an unsigned build show to users in the meantime? The installer template only has a commented placeholder.
5. **Start at sign-in without admin rights.** The launcher's `-RegisterSignInTask` option creates the scheduled task with the PowerShell task commands. Can a standard user create a sign-in task for themselves that way? The task is created with no time limit because a task made with `schtasks.exe` gets a 72-hour limit by default, and the app is started by the task so it would be stopped with it. Is that enough to keep the app running? If a standard user cannot create the task, use a shortcut in the Startup folder instead.
6. **Loopback only, and quiet.** Are the web server's admin endpoint and automatic certificates off? Does a packet capture of the idle app show no outbound traffic at all? The "no telemetry" statement stays a plan until it does.
7. **First run.** Who creates the application key, the SQLite file and the storage folders on first start, and who runs the migrations? The templates deliberately do none of this. They only point the app at the data folder (and assume the storage-path override works in an embedded build).
8. **Background work.** Can the scheduler and the queue workers run inside the one process?
9. **Stopping.** The app keeps running after its window is closed. Windows has `launcher.ps1 -Stop`; Linux has `systemctl --user stop`. Is that acceptable, or does the app need an in-app Quit?
10. **Windows console flash.** Starting the launcher through PowerShell may flash a console window. A small compiled launcher would avoid it.
11. **Linux.** Does the static binary run on both glibc and musl systems and on arm64? Does the user service work as written, including the `$XDG_DATA_HOME` fallback? Does the app-mode window group correctly under Omarchy? Would Omarchy's own web-app helpers be a better fit than a plain menu entry? Does the PKGBUILD need `!strip`? Are `%E` and `%h` available in the systemd version Omarchy ships?
12. **Docker.** There is no image and no Dockerfile yet. The Compose file assumes the image listens on all addresses inside the container and that a stock health check is possible.
13. **Updates.** The in-app updater is a separate work package and is not in these templates.

## Toolchain not verified

`frankenphp/build.sh` exits with code 3 and the message "toolchain not verified; see build/desktop/README.md" unless the flag file `build/desktop/frankenphp/.toolchain-verified` exists. Create that file by hand, and only after the trial above has passed. Git ignores it. Even with the flag present, the script has no live build steps yet: it exits with code 4 and says so.
