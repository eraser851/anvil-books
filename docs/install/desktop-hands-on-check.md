# The desktop preview by hand, on a clean computer

The last "done when" of Books 0.3: **click-to-run on a clean Windows machine and a clean Linux machine.** The desktop trial on GitHub already proves the rest on its runners: the first run, the setup pages, a backup and a restore, an update that keeps the data, and a failed update that puts everything back. What only a person can check is what the runners don't have:
- a real desktop;
- the browser window the launcher opens;
- SmartScreen and the virus scanner;
- a folder someone is looking at during an update;
- how it all reads.

About 30 minutes per computer. Note what you see at each step (pass, or what happened instead). Nothing here sends anything anywhere: the app listens only on the computer itself.

**A clean computer** means one where Anvil Books has never run under your account: no `%LOCALAPPDATA%\anvil-books` folder on Windows, no `~/.local/share/anvil-books` on Linux. A second user account, Windows Sandbox or a fresh virtual machine all count.

## 0. Get the packages (GitHub, in the browser)

1. In the repository, open **Actions → Desktop packages → Run workflow**, and fill in:
   - **version** `0.3.0-preview.1`;
   - **FrankenPHP** `v1.13.1`, as it is;
   - **next_version** `0.3.0-preview.2`.

   Run it.
2. When it is green, download the artifact **`anvil-books-0.3.0-preview.1-portable`**. It holds four packages, `SHA256SUMS` and `update-public-key.txt`.
   - The two versions are signed with the same throwaway key, made in that run, so preview.1 can update to preview.2.
   - They trust nothing else, and nothing else can update them.
   - The artifact is deleted after 7 days.
3. Unpack the artifact's ZIP and check the packages against `SHA256SUMS`:
   - **Windows PowerShell,** in that folder: `Get-FileHash .\anvil-books-0.3.0-preview.*-windows-x86_64.zip`. Each hash must equal its line in `SHA256SUMS`.
   - **Linux,** in that folder: `sha256sum -c SHA256SUMS`. Each line must say `OK`.

## Windows

### W1. Unpack

Unpack `anvil-books-0.3.0-preview.1-windows-x86_64.zip`, for example into `Documents`. It makes one folder, `anvil-books`, with `start.cmd`, `launcher.ps1`, `README.txt`, `LICENSE` and `app`.

**Pass:** the folder is there.

### W2. The first start

Double-click **`start.cmd`**.

- **SmartScreen:** the programs aren't code-signed yet, so Windows may say "Windows protected your PC". Note its exact wording. Choose "More info", then "Run anyway", only because you checked the hash in step 0.
- **The virus scanner:** note anything it says.
- **Pass:**
  - after a short wait (note how long), a window opens: Microsoft Edge in app mode, or your browser;
  - it shows the setup pages with the setup code already filled in;
  - no console window stays in the way.

### W3. Setup and sign-in

Go through the setup pages:
- welcome;
- the database (keep SQLite);
- your account (a name, an email, a password you note down);
- the business (a name and an address);
- the currency (keep US dollar);
- the fiscal year (keep January);
- the chart of accounts (the standard one);
- review, then finish.

**Pass:** you land on the sign-in page, and signing in shows the home page.

### W4. A backup key and a backup

**Settings → Backups:**
1. **Create a key file.** Then **Download a copy of the key file** (it asks for your password) and save it somewhere other than the data folder.
2. **Back up now.**

**Pass:** the backup appears in the list as checked (verified).

### W5. Close, start again, stop

1. Close the window. Double-click `start.cmd` again. **Pass:** it opens straight to the app (sign-in or home), with no setup this time.
2. In PowerShell, in the `anvil-books` folder: `.\launcher.ps1 -Stop`. **Pass:** it says the app stopped.
3. Start it again with `start.cmd`.

### W6. The update

1. **Settings → Updates:** choose `anvil-books-0.3.0-preview.2-windows-x86_64.zip`, then **Check and prepare**. **Pass:** the page says it is version 0.3.0-preview.1 and offers **Install version 0.3.0-preview.2**.
2. **Install now.** **Pass:** it says it is installing. Within a minute or so, the app answers again; reload the window if it shows a connection error in between.
3. Sign in with the same password.
   - **Pass:**
     - the business name is there;
     - **Settings → Updates** says "Updated from 0.3.0-preview.1 to 0.3.0-preview.2";
     - next to the program folder there is now `anvil-books.previous`.
   - **Also note:**
     - whether the Start-menu or desktop shortcut you may have used still works;
     - whether the virus scanner said anything during the swap;
     - what happened if an Explorer window was open on the folder (try it: open one before step 2).

### W7. The restore drill

A backup can be restored only by the version that made it, into an install with no books yet.

1. **Settings → Backups → Back up now**, so there is a backup made by preview.2.
2. `.\launcher.ps1 -Stop`. Rename `%LOCALAPPDATA%\anvil-books` to `anvil-books-old`.
3. `start.cmd` again. **Pass:** the setup pages open, as on a new computer.
4. Go through welcome and the database. On **Your account**, choose **restore it**. Choose the backup from `%LOCALAPPDATA%\anvil-books-old\backups` (the newest), and the key file copy you saved in W4. Tick **Keep this key file for future backups**.
5. **Pass:** the sign-in page says the books were restored. Signing in with the same account shows the business name.

### W8. Tidy up (when you like)

1. `.\launcher.ps1 -Stop`.
2. Delete the `anvil-books` and `anvil-books.previous` folders, and `%LOCALAPPDATA%\anvil-books` and `anvil-books-old`.

## Linux

The same steps, with the runner in a terminal. The portable folder runs the app in the foreground. The menu entry and the systemd user service belong to the later Linux packages (0.4).

### L1. Unpack and start

```bash
cd ~
unzip ~/Downloads/anvil-books-0.3.0-preview.1-linux-x86_64.zip
cd ~/anvil-books
./anvil-books-run
```

Open <http://127.0.0.1:48080> in a browser. It asks for the setup code. In a second terminal:

```bash
cat ~/.local/share/anvil-books/setup-code.txt
```

**Pass:** the setup pages open with that code. Note how long the first start took.

### L2. Setup and sign-in

As W3.

### L3. A backup key and a backup

As W4.

### L4. Stop and start

Ctrl+C in the runner's terminal, then `./anvil-books-run` again. **Pass:** it opens straight to the app, with no setup.

### L5. The update

As W6, with `anvil-books-0.3.0-preview.2-linux-x86_64.zip`.

During the update, the runner in your terminal ends: the update stops the old version and starts the new one in the background. **Pass:**
- within a minute or so, the browser answers again;
- the same sign-in works;
- the business name is there;
- Settings → Updates says "Updated from 0.3.0-preview.1 to 0.3.0-preview.2";
- `~/anvil-books.previous` is next to the folder.

The portable folder has no stop option yet. To stop the app now:

```bash
kill "$(cat ~/.local/share/anvil-books/server.pid)"
```

### L6. The restore drill

As W7:
1. Make a backup under preview.2, then stop the app (the `kill` line above, or Ctrl+C if it runs in your terminal).
2. Move the data folder aside:

   ```bash
   mv ~/.local/share/anvil-books ~/.local/share/anvil-books-old
   ```

3. Start `./anvil-books-run` again. In setup choose **restore it**, with the newest backup from `~/.local/share/anvil-books-old/backups` and your key file copy.

**Pass:** you can sign in, and the business name is there.

### L7. Tidy up (when you like)

Stop it, then delete `~/anvil-books`, `~/anvil-books.previous`, `~/.local/share/anvil-books` and `~/.local/share/anvil-books-old`.

## The 0.4 install paths by hand (optional)

The Linux tarball (with its menu entry and user service), the AUR package and the Windows installer each have a trial in CI, on GitHub's runners; what only a person can check is the same list as above: a real desktop, the window, the menu, SmartScreen, and how it reads. **Both sections are optional**: do them when you have the computer at hand. About 30 minutes each.

### Get the release build (GitHub, in the browser)

1. **Actions → Release (build only, publishes nothing) → Run workflow**, with **version** `0.4.0-preview.1` and the rest as it is.
2. When it is green, download the artifact **`anvil-books-0.4.0-preview.1-release`** (deleted after 7 days). It holds every package, `SHA256SUMS`, the bill of materials and the notices.
3. Unpack it and check the files: `sha256sum --check SHA256SUMS` on Linux (each line `OK`), `Get-FileHash` on Windows (each hash equal to its line).

The update between two versions is not part of these sections: CI tries it under the user service and on the installed folder, and the 0.3 check above tried it by hand.

## Linux: the tarball (0.4)

Any Linux desktop with systemd, where Anvil Books has never been started under your account (no `~/.local/share/anvil-books`).

### T1. Install

```bash
tar -xzf anvil-books-0.4.0-preview.1-linux-x86_64.tar.gz
cd anvil-books-0.4.0-preview.1-linux-x86_64
./install.sh
```

It asks whether to start the app when you sign in: answer **n** for now.

**Pass:** it says where it installed the program (`~/.local/opt/anvil-books`), the menu entry and the service, and that your data will be kept in `~/.local/share/anvil-books`. Nothing has started.

### T2. Open it from the menu

Open your applications menu and look for **Anvil Books** (Omarchy: Super+Space, then type it).

**Pass:**
- after a short wait (note how long), a window opens: Chromium in app mode, or your browser;
- it shows the setup pages with the setup code already filled in;
- note how the menu entry looks (there is no icon of the app's own yet) and how the window shows in your taskbar or dock.

### T3. Setup, a key and a backup

As W3 and W4 above.

### T4. Close and open again

Close the window, then open Anvil Books from the menu again.

**Pass:** it opens straight to the app (sign-in or home). In a terminal, `systemctl --user status anvil-books` says `active (running)`.

### T5. Start when I sign in

```bash
./install.sh --start-at-sign-in
```

Sign out and back in (or restart). Without opening anything, in a terminal: `curl -s http://127.0.0.1:48080/up`.

**Pass:** it prints `OK`. Then turn it off again: `./install.sh --no-start-at-sign-in`.

### T5b. A forgotten password (0.14)

1. Choose **Anvil Books: reset my password** from the menu. **Pass:** the app's window opens "Choose a new password", with your name and a time 15 minutes from now.
2. Choose a new one. **Pass:** the sign-in page says it was changed; the new one works, the old one does not, and Home says once that it was reset.
3. Do it once more with the app stopped first (`systemctl --user stop anvil-books.service`). **Pass:** the same page opens. Close it without choosing anything.
4. Look in the data folder (`ls ~/.local/share/anvil-books`). **Pass:** there is no `password-reset.html`.
5. Only if your browser is a snap or from Flatpak: choose the menu item. **Pass:** a notification says so and names a command for the terminal; no window opens, and that command asks for a new password twice.

### T6. Remove it, keeping the data

```bash
~/.local/opt/anvil-books-uninstall.sh
```

Answer **y**.

**Pass:** it says it removed Anvil Books and that your data is still in `~/.local/share/anvil-books`; that folder is there; both menu entries are gone (some menus need you to sign out and in to notice).

### T7. Install again over the data

`./install.sh` again, then open Anvil Books from the menu.

**Pass:** it opens the sign-in page, not setup, and your password and the business name are as before.

### T8. The AUR package (only on Arch or Omarchy)

1. First remove the tarball install: `~/.local/opt/anvil-books-uninstall.sh` (your data stays).
2. In a folder with `anvil-books-0.4.0-preview.1-aur-recipe.tar.gz` and the tarball:

   ```bash
   tar -xzf anvil-books-0.4.0-preview.1-aur-recipe.tar.gz
   makepkg --syncdeps --install
   ```

3. Open Anvil Books from the menu. **Pass:** the sign-in page, with your data.
4. **Omarchy only:** `/usr/share/anvil-books/install-omarchy.sh --keybinding`, then press **Super+Alt+A**. **Pass:** the app opens. `/usr/share/anvil-books/install-omarchy.sh --uninstall` removes the keybinding again.
5. `systemctl --user disable --now anvil-books.service`, then `sudo pacman -R anvil-books-bin`. **Pass:** `~/.local/share/anvil-books` is still there.

### T9. Tidy up (when you like)

From the unpacked tarball: `./uninstall.sh --delete-data` (it asks again; this deletes your data folder too).

## Windows: the installer (0.4)

A Windows computer where Anvil Books has never been started under your account (no `%LOCALAPPDATA%\anvil-books`), or a second user account, or Windows Sandbox.

### I1. Install

Run `anvil-books-0.4.0-preview.1-windows-x86_64-setup.exe`.

- **SmartScreen:** the installer is not code-signed, so Windows may say "Windows protected your PC". Note its exact wording; choose "More info", then "Run anyway", only because you checked the hash.
- **Pass:**
  - no administrator prompt appears;
  - the pages show the license text, then two boxes, both not ticked (a desktop shortcut; starting at sign-in);
  - the last page offers "Start Anvil Books now", which opens setup with the code already filled in.

### I2. Setup, a key and a backup

As W3 and W4 above.

### I3. From the Start menu

Close the window, then open **Anvil Books** from the Start menu.

**Pass:** it opens straight to the app; no console window stays in the way.

### I3b. A forgotten password (0.14)

1. Choose **Anvil Books - reset my password** from the Start menu. **Pass:** it has the app's icon, and the app's window opens "Choose a new password", with your name and a time 15 minutes from now.
2. Choose a new one. **Pass:** the sign-in page says it was changed; the new one works, the old one does not, and Home says once that it was reset.
3. Look in the data folder (`%LOCALAPPDATA%\anvil-books`). **Pass:** there is no `password-reset.html`.

### I4. Uninstall, keeping the data

**Settings → Apps → Installed apps → Anvil Books → Uninstall.**

**Pass:**
- a small window explains that your data is kept, with a box "Also delete my data", **not ticked**; leave it so and continue;
- the program folder `%LOCALAPPDATA%\Programs\Anvil Books` and the Start-menu entry are gone;
- `%LOCALAPPDATA%\anvil-books` is still there.

### I5. Install again, then uninstall with the box ticked

Run the installer again and start the app. **Pass:** the sign-in page, with your data. Then uninstall again, and this time tick **Also delete my data**. **Pass:** `%LOCALAPPDATA%\anvil-books` is gone.

## What to send back

- **For each step:** pass, or what you saw instead, with the exact wording of any message.
- **The times:** the first start, a start after that, and the update.
- **If something failed:** the logs folder (`%LOCALAPPDATA%\anvil-books\logs` or `~/.local/share/anvil-books/logs`: `launcher.log`, `server.log`, `scheduler.log`), and `update\update.json` if the update failed.
- **Never send** `app.key`, `backup.key`, `settings.json` or `setup-code.txt`: they are secrets, and they are in the data folder beside the logs.
