# Install on Linux

Status: built, not released. **There is no download yet.** The tarball with its installer is one of the two formats the first public release offers; the release workflow builds it, and publishes nothing. The AUR package, the portable ZIP (as a way to install) and the Omarchy helper are **not yet released**: they are built and tried by the desktop trial, and a release does not hold them (it holds the Linux ZIP as the update package only). The portable folder has run in the desktop trial on GitHub (Books 0.3). **The tarball's install, its user service and the AUR package have been tried only by CI jobs** (below; they passed on GitHub in October 2026), and nothing on this page has been tried on a person's own Linux desktop.

The desktop app runs on your own computer, listens only to that computer (127.0.0.1), and keeps your data in your home folder, in `~/.local/share/anvil-books`. The program is the official FrankenPHP release program (PHP and its web server in one file) with the app in a folder beside it. It needs no administrator rights for anything but the AUR package, which pacman installs.

## The ways to get it

| Way | For | What it is |
|---|---|---|
| **The tarball** | most Linux desktops with systemd | `anvil-books-<version>-linux-x86_64.tar.gz`: `install.sh` installs it for you alone, with a menu entry and a background service, and `uninstall.sh` removes it again, keeping your data. |
| **The AUR package** (not yet released) | Arch Linux and Omarchy | `anvil-books-bin`, built from the same tarball with `makepkg`. Not on the AUR, and not in a release. |
| **The portable ZIP** (not yet released) | trying it without installing | `anvil-books-<version>-linux-x86_64.zip`: unpack it anywhere and run it in a terminal. The same file is the update package for every way, and a release holds it for that. |

Check a download against the `SHA256SUMS` file beside it first: `sha256sum --check --ignore-missing SHA256SUMS`.

## The tarball

```bash
tar -xzf anvil-books-<version>-linux-x86_64.tar.gz
cd anvil-books-<version>-linux-x86_64
./install.sh
```

Do not use `sudo`: it installs for you alone and refuses to run as root. It puts:

- the program folder in `~/.local/opt/anvil-books` (the same folder as the portable ZIP);
- the user service in `~/.config/systemd/user/anvil-books.service` (a systemd `--user` service: a background service of your own, with no administrator rights);
- the menu entry in `~/.local/share/applications/anvil-books.desktop`, one more for a forgotten password (`anvil-books-reset-password.desktop`), and their icon in `~/.local/share/icons/hicolor` (`anvil-books.png` at each size, and `anvil-books.svg`);
- the uninstaller in `~/.local/opt/anvil-books-uninstall.sh`.

It asks whether the app should **start when you sign in**. The answer is no unless you type `y`; `--start-at-sign-in` or `--no-start-at-sign-in` answer without asking, and running `./install.sh` again changes it. Without it, the app starts when you open it from the menu.

Then open **Anvil Books** from your applications menu. The menu entry starts the service if it is not running, waits for the app to answer, and opens it in its own window (Chromium in app mode, or your default browser). The first time, it opens the setup pages with the setup code already entered. It needs systemd and curl.

**If you forget your password:** choose **Anvil Books: reset my password** from your applications menu. A page opens where you choose a new one; it works once, for 15 minutes, on this computer only. With a browser from a snap or Flatpak (Ubuntu's Firefox and Chromium are snaps) the page cannot open; the app says so, and you run `~/.local/opt/anvil-books/anvil-books-run --artisan anvil:password:reset` in a terminal, which asks for the new password twice. When the menu has no such entry, run `~/.local/opt/anvil-books/anvil-books-launch --reset-password`. An update from Settings > Updates changes the program folder only, so the entry comes when you run `./install.sh` from a newer tarball. In the portable folder, which has no service, run `./anvil-books-run --artisan anvil:password:reset` in a terminal.

### Updating it

Use **Settings › Updates** in the app with the newer **ZIP** package, or `~/.local/opt/anvil-books/anvil-books-run --update <the package>.zip`. Either checks the package's signature, makes a backup of your books first, stops the service, puts the new version in place, starts the service again, and puts the old version and your books back by itself if the new one does not work. The old version is kept as `~/.local/opt/anvil-books.previous`. See [updates](../updates.md).

Running a newer tarball's `install.sh` over an install is refused, and says to update as above; `./install.sh --replace` installs it anyway, keeping the old folder as `.previous`, but makes no backup. An older version is never installed over a newer one, or over books a newer version has opened.

### Removing it

```bash
~/.local/opt/anvil-books-uninstall.sh
```

It stops the app, and removes the service, the menu entries and their icon, the program folder (with the copies an update keeps beside it) and itself. **Your data folder is kept.** Add `--delete-data` to delete it too, with `~/.config/anvil-books`; it asks again first, and cannot be undone. `uninstall.sh` in any unpacked tarball does the same.

## The AUR package (Arch Linux, Omarchy)

**Not yet released.** The package is `anvil-books-bin`. It is not on the AUR, and a release does not hold it; the desktop trial builds and tries it. With a release's recipe (`anvil-books-<version>-aur-recipe.tar.gz`) and its tarball in one folder:

```bash
tar -xzf anvil-books-<version>-aur-recipe.tar.gz
makepkg --syncdeps --install
```

It installs the program folder in `/opt/anvil-books`, the commands `anvil-books-launch` and `anvil-books-run`, the user service, the menu entries with their icon (in `/usr/share/icons/hicolor`) and the Omarchy helper. It never starts or enables anything: open the app from the menu, and to start it when you sign in, run `systemctl --user enable --now anvil-books.service`. Your data is in your own `~/.local/share/anvil-books`, never in `/opt`.

Updates come from a newer package. The app's own Settings › Updates does not replace `/opt/anvil-books` (only root can write there) and says so. Removing the package (`sudo pacman -R anvil-books-bin`) leaves every person's data folder alone; stop the app first with `systemctl --user disable --now anvil-books.service`.

## Omarchy

Omarchy is an Arch Linux based desktop. Both ways above put Anvil Books in Omarchy's app launcher, through the menu entry. After either, `install-omarchy.sh` (in the tarball's folder, or `/usr/share/anvil-books/install-omarchy.sh` from the AUR package) can add a **keybinding** that opens the app: one line in `~/.config/hypr/bindings.conf`, between two marker comments. The keys are `SUPER ALT, A` unless you give `--keys "MODS, KEY"`, and keys another binding already uses are refused. `install-omarchy.sh --uninstall` removes it (and so does the uninstaller). The helper is **not yet released**: it is in the tarball's folder, but the release does not offer it. Following Omarchy's theme, so the app takes your Omarchy colors, is built into the app (Settings › Appearance offers it on a Linux desktop install that has an Omarchy theme). The helper has been tried only against stand-ins for Omarchy's folders, in CI, not on Omarchy itself.

## The user service

- **Port:** 48080, on 127.0.0.1 only. To change it, put one line, `ANVIL_PORT=` and the number, in `~/.config/anvil-books/settings.env`.
- **Start and stop:** `systemctl --user start anvil-books` and `systemctl --user stop anvil-books`. Closing the window leaves the app running.
- **What happened:** `journalctl --user -u anvil-books`, and `logs/launcher.log`, `logs/server.log` and `logs/scheduler.log` in the data folder.
- **Every start** runs the runner's first-run steps (the folders, the SQLite file, a private application key, the migrations when the version changed, the setup code until setup has finished), then the scheduler (the daily backup and the hourly catch-up check) and the server. A step that fails stops the service with a reason in the log, without retrying every few seconds.

## The portable ZIP

**Not yet released** as a way to install: a release holds this ZIP as the update package, and the install pages offer the tarball. Unpack it with `unzip` anywhere in your home folder and run `./anvil-books-run` in the `anvil-books` folder: it runs in the foreground (Ctrl+C stops it) and serves the app on 127.0.0.1. Its `README.txt` says how to start and update it. The same ZIP is the update package for every way above. Built since 0.3; none has been published.

## What has been tried

**On GitHub, the desktop trial (Books 0.3):** the official FrankenPHP v1.13.1 program with the app beside it, on GitHub's Ubuntu runner (x86_64). It passed on October 20, 2026 (the first-run steps and their repeat, the extensions, the server on 127.0.0.1 only with no admin port, the smoke test of setup and sign-in), on October 23 with the backup and restore drill and the scheduled backup, and on October 24 with the update trial: an update through Settings › Updates, and a failed update rolled back with the books restored ([details](../../packages/platform/desktop/README.md#open-verification-items)). A single program with the app embedded in it passed too, but is not packaged.

**On GitHub (0.4, passed in October 2026), in the desktop trial workflow:**
- the **`tarball` job**: the tarball installed by `install.sh` for the runner's user, with systemd's user service manager; the menu entry's command starting the service and opening setup with the code entered (with a stand-in browser); setup; an update to a newer version through Settings › Updates under the service; the start at sign-in turned on and off; the Omarchy keybinding added and removed; the uninstaller keeping the data; installing again over that data; and `--delete-data`;
- the **`aur` job**: the package built with `makepkg` and installed with `pacman` in an Arch Linux container, the app started from it by an ordinary user (the container runs no systemd) and set up, nothing written into `/opt`, the app's own updater leaving `/opt` alone, and `pacman -R` leaving the data.

Added in 0.5, not run on GitHub yet: the app's icons, installed in the hicolor icon theme (`~/.local/share/icons/hicolor`, or `/usr/share/icons/hicolor` from the AUR package) and removed again by the uninstaller and by `pacman -R`, and the menu entry's words from `product.json`; the trials check both.

On a Windows PC, the tarball was built with a stand-in program and its layout checked, and `install.sh` and `uninstall.sh` were run in a scratch home folder without systemd.

## What has not been tried

- **A real desktop:** the menu entry in a real menu, the app-mode window, a sign-in with the start at sign-in on, Omarchy itself. [The hands-on check](desktop-hands-on-check.md#linux-the-tarball-04) covers it, when there is a Linux computer at hand.
- arm64, and Linux systems without systemd (the tarball installs there, but the menu entry cannot start the app).
- A desktop session whose `XDG_DATA_HOME` differs from the one systemd's user manager has: the launcher and the service would look in different data folders.
- Whether the idle app sends nothing at all over the network. "No telemetry" is a design rule; it is not yet confirmed by a network capture.

The build files are in [`packages/platform/desktop/`](../../packages/platform/desktop/README.md#the-install-paths-04): the [installer](../../packages/platform/desktop/linux/install.sh.template), the [uninstaller](../../packages/platform/desktop/linux/uninstall.sh.template), the [menu entry](../../packages/platform/desktop/linux/app.desktop.template), the [user service](../../packages/platform/desktop/linux/app.service.template), the [runner](../../packages/platform/desktop/linux/run.sh.template), the [launcher](../../packages/platform/desktop/linux/launch.sh.template), the [AUR recipe](../../packages/platform/desktop/linux/PKGBUILD.template) and the [Omarchy helper](../../packages/platform/desktop/linux/install-omarchy.sh.template).

**Where the data folder may be.** Keep it (`~/.local/share/anvil-books`) on the computer's own disk. A home folder on NFS or a Windows share, or a folder Dropbox, Nextcloud or another sync program copies, can damage the database. The runner warns in its log and in the journal at every start, and the launcher shows a desktop notification the first time. See [keep a SQLite database on the computer's own disk](../databases.md#keep-a-sqlite-database-on-the-computers-own-disk).

See also: [documentation index](../README.md), [updates](../updates.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md).
