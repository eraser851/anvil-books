# Install on shared web hosting

Status: planned as a way to install: there is no ZIP for web hosting. The setup wizard, signing in and the app behind them are built, unreleased.

This page will explain how to run Anvil Books on ordinary shared web hosting. The plan is a ZIP file that you upload to your web space. You point the site's document root (the folder the web server shows to visitors) at the `public/` folder, then open the site in your browser and finish setup with a setup wizard. The wizard asks for the database, the owner account, your business details and how to start your chart of accounts. The page will also cover the scheduled jobs your host must run (cron lines: the daily backup, and clearing away statement files that nobody finished importing, which also happens when the next file is given), choosing between SQLite, MySQL 8 and MariaDB 11.8, and updating from inside the app. For several people using one install, a MySQL or MariaDB database is the recommended choice. The ZIP, the cron lines and the updater are not built yet.

## The setup wizard

What exists today is the wizard at `/install` and signing in afterwards. Behind them is the ledger (journal entries, the chart of accounts, contacts, opening balances, reports and closing the books; see [accounting](../accounting.md)), invoicing (see [invoicing](../invoicing.md)), expenses (see [expenses](../expenses.md)) and the bank (statements, deposits and reconciling; see [accounting](../accounting.md#bank)), all unreleased. [Databases](../databases.md) says what of it has been tested on MySQL and MariaDB, which is in CI only: nothing has run on a real web host. There is no ZIP to upload, so nothing is installable yet.

Until setup has finished, every page of the site goes to `/install`. After it has finished, `/install` and every step go to the sign-in page instead. The health check at `/up` and the built assets work in both states.

### The setup code

The first page asks for a **setup code** before any step opens. It proves that you look after the site, so whoever reaches an unfinished site first cannot set it up for themselves.

- The code is made the first time someone opens `/install`. It is kept in `setup-code.txt` in the data folder: with the default data folder, that is `storage/app/setup-code.txt` inside the folder where you uploaded the app. Open the file with your host's file manager or an FTP program.
- If you can run commands on the server, `php artisan anvil:setup-code` shows it too.
- It looks like `7KQ2-M9XD-4TBW-HC3F`. Capitals, spaces and dashes do not matter when you type it.
- It is entered once per browser session. It is deleted when setup finishes. Deleting the file makes a new code, and anyone who entered the old one has to enter the new one.
- Five tries a minute are allowed from one network address.

The desktop app enters the code for you.

### What it asks

The steps run in this order. A step opens only when the ones before it are done, and "Back" keeps what you entered.

1. **Welcome.** Asks for the setup code, and warns if the data folder cannot be written.
2. **Database.** If the site's environment file names a database, this step only says which one, and asks nothing. Otherwise you choose: SQLite (the default), with a file name that is kept in the data folder (for example `anvil.sqlite`), or MySQL or MariaDB, with the host, port, database name, user name and password. The port must be 1024 or higher. A "Test connection" button tries to connect with the details and says in plain words whether it worked; nothing is created or changed by the test.
3. **Owner.** Your name, your email address, and a password of at least 12 characters, typed twice.
4. **Business.** The business name, and an address if you want to give one.
5. **Currency.** The one currency the books are kept in: US dollar (chosen to start), Canadian dollar, euro, British pound, Australian dollar, New Zealand dollar, Mexican peso, Indian rupee or Japanese yen. It can't be changed after setup, and Anvil Books never converts between currencies.
6. **Fiscal year.** The month the fiscal year starts in; January means January 1 to December 31. It can be changed in Settings › General until the first entry is posted.
7. **Chart of accounts.** One of three choices: the standard chart (40 accounts for a small business), start empty (only the two accounts the books need: retained earnings and opening balance equity), or import your own chart from a CSV file right after setup.
8. **Review and finish.** Shows your answers (never a password) and a "Finish setup" button. The pages count these as steps 1 to 7 of 7 after the welcome.

It asks for nothing else.

**Moving from another install instead.** If you have an export from another install of the same version (see [backup and restore](../backup-restore.md)), the owner step has a link, "import it", that opens `/install/import`. Choose the export file there, and the import brings in the accounts, the data, the business details and the logo instead of steps 3 to 7. It is available once the setup code has been entered and the database step is done, and it goes only into a database that holds no data. The tables are made first, as when setup finishes, and then the file is checked against them; if the file is refused, nothing is imported and the empty tables stay, so setup can go on the usual way. A finished import deletes the setup code and sends you to the sign-in page, where you sign in with an account from the old install.

**Restoring a backup instead.** If you have an encrypted backup (a `.anvilbak` file) of the same version and its key file or passphrase, the owner step also has a link, "restore it", that opens `/install/restore` (see [backup and restore](../backup-restore.md#restoring-on-the-setup-pages)). Choose the backup file, and upload the key file or type the passphrase. It is the same restore as `php artisan anvil:backup:restore`, with every check, and it is available only after the setup code and the database step, while setup has not finished. **Mind the upload limit**: PHP's default is 2 MB for a file and 8 MB for a whole request, and the page shows what your host allows. Hosts that run PHP behind nginx may also cut an upload at their own limit (`client_max_body_size`, often 1 MB) before PHP sees it, with a plain "413" page. If a backup is bigger than the host allows and the host will not raise the limit, restore with the command on a computer that can reach the database, or ask the host. A restore does not bring the backup key back: after it, make a key in Settings > Backups, or tick **"Keep this key file for future backups"** on the restore page when you give a key file, to keep that key as the new install's backup key (it is off unless you tick it, and works for a key file only; see [keeping the key file after a restore](../backup-restore.md#keeping-the-key-file-after-a-restore)). Six tries a minute are allowed from one network address.

### What finishing does

Finishing, in this order:

- gets the database ready: creates the SQLite file if you chose one, then creates the application's tables (it runs the migrations, so no command line is needed);
- then creates the owner as the first row of the `users` table, with the password stored only as a hash, starts the chart of accounts you chose (in the same step, so both are kept or neither), and writes `settings.json` in the data folder;
- last, once the owner is safely in the database, writes `install.json`, which is what makes the site count as installed. If any of this fails, what was written is removed again (the owner, `settings.json`, `install.json`), setup stays open, and you can finish it again;
- deletes the setup code, forgets the wizard's answers, and sends you to the sign-in page.

From then on the application uses the database you chose. Sign in with the email address and password you gave. The home page says where the books stand and lists the first steps; the pages for them arrive in the next versions.

If the database cannot be reached, if the tables cannot be made (for example because the database user may not create tables), if the database already holds an account or a chart of accounts, or if it already holds posted entries and you chose a fiscal year that does not start in January, setup says so in plain words and nothing is kept. Finishing again later is safe.

### Where things are kept

- The wizard keeps your answers in your browser session while you go through the steps. Before setup finishes, if the application is set to keep sessions in the database, it keeps them in files under `storage/framework/sessions` instead, because there may be no database tables yet. The database password in the session is encrypted with the application key, and the owner's password is kept only as a hash. The session remembers that the setup code was entered, but not the code itself.
- **The application key** protects cookies and sessions. If the environment file does not set `APP_KEY`, the first visit makes one and keeps it in `app.key` in the data folder. If the data folder cannot be written, no key can be made, and every page says so instead of opening the wizard.
- When you finish, the answers go to `settings.json` and `install.json` in the data folder (`ANVIL_DATA_DIR`, which is `storage/app` unless you set it). [Configuration](../configuration.md#the-data-folder) lists every file and exactly what is in each.
- None of it belongs in version control. The repository's `.gitignore` ignores `settings.json`, `install.json` and `branding.json`, and everything in `storage/app`.

**The database password is stored in `settings.json`, in plain text,** because the application needs it to connect. The file is private to its owner (mode 0600) on systems that support file modes, the data folder is outside `public/`, and the password is never shown on a page or written to a log. Protect the data folder like a password.

### Safeguards while setup is open

- No step opens without the setup code.
- Every setup page is limited to 60 requests a minute from one network address, entering the code to 5 a minute, and "Test connection" to 6 a minute.
- Until setup has finished, the debug error page is switched off whatever `APP_DEBUG` says, so an error never shows what was typed. Keep `APP_DEBUG` set to `false` on a real site afterwards too.
- Signing in allows five wrong passwords a minute for one sign-in name or email address from one network address, and 20 sign-in attempts a minute from one network address.

## A forgotten password

Run `php artisan anvil:password:reset` where you can run commands (a terminal in your host's control panel, or SSH). It says whose password it is and asks for a new one twice; what you type is not shown. No web page can do this, so nobody who only reaches the site can. On a host without a terminal there is no way to reset a password yet.

## Backups on a web host

Backups are built (see [backup and restore](../backup-restore.md)); the ZIP and the installer around them are not. Once setup has finished:

- **Make a key.** Run `php artisan anvil:backup:key` where you can run commands, or use "Create a key file" on Settings > Backups, which makes `backup.key` in the data folder. Then **copy that file somewhere other than the web space** and keep it safe: a backup can be opened only with its key, and a key kept only beside the backups is lost with them. Settings > Backups offers one download of the key file right after it is made, and later with your password; until you say a copy is saved, the home page reminds you.
- **Run the scheduler.** The daily backup happens only if the host runs one cron line every minute: `* * * * * cd /path/to/anvil-books && php artisan schedule:run >> /dev/null 2>&1`. The host's control panel has a place for cron lines. The same line runs an hourly catch-up check that makes the daily backup if the host's cron missed it (it stays quiet while the daily one is less than 24 hours old, so you still get one backup a day).
- **Keep the backups outside the web root.** The default folder, `backups` in the data folder, is outside `public/`. If you set `ANVIL_BACKUP_DIR`, use a full path outside the web root; the app refuses a folder inside `public/`.
- **Copy the backups away** (another host, your own computer) regularly. A backup on the same web space does not protect you from losing the web space.
- **A passphrase needs memory.** If you seal backups with a passphrase, the default cost needs about 256 MiB of free memory; on a small plan set `ANVIL_BACKUP_KDF=interactive` (64 MiB) or `low-memory` (16 MiB).
- "Back up now" on the page runs inside a web request, which some hosts cut short. If it does not finish, make the backup with `php artisan anvil:backup` or let the scheduler do it.

See also: [documentation index](../README.md), [configuration](../configuration.md), [databases](../databases.md), [upgrading](../upgrade.md).
