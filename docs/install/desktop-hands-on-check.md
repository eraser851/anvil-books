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

## What to send back

- **For each step:** pass, or what you saw instead, with the exact wording of any message.
- **The times:** the first start, a start after that, and the update.
- **If something failed:** the logs folder (`%LOCALAPPDATA%\anvil-books\logs` or `~/.local/share/anvil-books/logs`: `launcher.log`, `server.log`, `scheduler.log`), and `update\update.json` if the update failed.
- **Never send** `app.key`, `backup.key`, `settings.json` or `setup-code.txt`: they are secrets, and they are in the data folder beside the logs.
