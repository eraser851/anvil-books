# Configuration

Status: planned, except [the data folder](#the-data-folder), [the database](#the-database), [branding](#branding) and [backups](#backups), which describe what works today.

This page will list the settings you can change and where to change them. The plan has two kinds. Most settings will live inside the app, in Settings, and be changed with a click. A few low-level settings will live in a settings file, using names that start with `ANVIL_`: the product name, the logo, the accent color, the default theme and the data folder. The page will say what each one does, what it defaults to, and which are safe to change. It will never ask you to put a password anywhere except where the app says to. The scaffold already has a few of these names, but none are supported yet, except the `ANVIL_BACKUP_` ones below, which work. Apart from the four sections below, nothing on this page is built yet.

## The data folder

Anvil keeps the files that belong to one installation, and not to the program, in one folder: the data folder. It is set with `ANVIL_DATA_DIR` in the environment file. If that is not set, it is the `storage/app` folder inside the application. It must be outside `public/`, so the web server never hands its files out. If the app has to create the folder, it makes it private to its owner (mode 0700, on systems that support file modes).

These files can be in it. Each is written in one step, so a file is either the old one or the whole new one, and each is private to its owner (mode 0600) on systems that support file modes. Windows has no such modes, so there the folder's own permissions protect them. See [shared hosting](install/shared-hosting.md#the-setup-wizard) for what the wizard asks and does.

| File | What it holds |
|---|---|
| `setup-code.txt` | The setup code the setup wizard asks for, such as `7KQ2-M9XD-4TBW-HC3F`. It is made on the first visit to the wizard (or by `php artisan anvil:setup-code`, which also shows it) and deleted when setup finishes. Only someone who can read this folder, or run commands on the server, can see it. It is entered in the form on the setup page; no web address takes it. |
| `setup-open.txt` | Desktop app only, and only for a moment: a copy of the setup code that the launcher writes just before it opens the app's window, readable only by you. The setup page reads it once, for a request from the same computer, deletes it, and opens setup without the code being typed. It is ignored when it is more than two minutes old, and removed when setup finishes. |
| `password-reset.html` | Desktop app only, and only for a moment: a small page with the one-time pass for resetting a forgotten password, written when you choose "Anvil Books: reset my password" from the menu, readable only by you (on Windows, where the drive has access lists). The app's window opens it, it sends the pass to the app, and the app deletes it. It is worth nothing once it was opened, 15 minutes after it was made, or once the password was changed; one that was never opened is removed when the app is started from its menu more than 15 minutes after it was made. See [the security model](security-model.md#when-it-is-forgotten). |
| `password-reset-notice-1.json` | After a password was reset, until that person's next look at Home: when and how it was done. The number is the account's. It holds no password and no secret, and it is in no backup and no export. |
| `app.key` | The application key, for installs whose environment does not set `APP_KEY`. The first page visit makes it: `base64:` followed by 32 random bytes. It is never replaced; a damaged one is left as it is, because a new key could not read what the old one protected. Back it up with the rest of the folder. The desktop app keeps its key here too. |
| `install.json` | When setup finished and for which product: `installed_at` (UTC, like `2026-10-16T12:00:00Z`) and `product` (`books`). The site counts as installed only if this file exists, can be read as JSON, has both fields and names this product. Until then, every page goes to `/install`. |
| `settings.json` | The answers from the wizard, and nothing else (see below). Settings > Branding can change the business name, address, phone and email in it later, and Settings > General the time zone. |
| `branding.json` | The install's accent color, set in Settings > Branding (see [branding](#branding)). It holds only the fields it knows, today just `accent`, and is deleted when the accent goes back to the default. Not there until an accent has been saved. |
| `branding/logo.png` | The logo uploaded in Settings > Branding, already checked and redrawn as a PNG of at most 1024 pixels on its longest side. It is served by the app and is never in `public/`. Not there until a logo has been uploaded. |
| `exports/` | Exports made by `php artisan anvil:export` when you do not name a file, and the hidden temporary files (names start with `.anvil-export-`) of an export in progress, which the next export deletes once they are an hour old. An export holds the password hashes of the accounts and all of your business data, so treat the folder like a backup. Not there until an export has been made. See [backup and restore](backup-restore.md). |
| `backups/` | Encrypted backups, named like `anvil-books-backup-20261022-023000.anvilbak` (the time is UTC), made by `php artisan anvil:backup`, the daily schedule and Settings > Backups; the hidden lock file `.anvil-backup.lock`; and the hidden temporary file (name starts with `.anvil-backup-`) of a backup being sealed. Only sealed bytes are ever put here. A backup is encrypted, but it is still everything you have, so keep this folder private and copy it somewhere else too. `ANVIL_BACKUP_DIR` can name another folder instead. Not there until a backup has been made. See [backup and restore](backup-restore.md). |
| `tmp/` | The hidden, private scratch files of a backup, check or restore in progress: the export's archive and table files, the decrypted archive, and a backup uploaded on the setup pages' restore page. They are the whole install in the clear (or, for the upload, sealed but complete), so they are deleted when the step ends, even when it fails, and the next backup, check or restore deletes any that are an hour old. Not there until a backup has been made. |
| `bank-import/` | Bank statement files between being read and being imported. Each is one file, encrypted with the application key, under a random name; only the person who gave it can open it. It is deleted when it is imported, cancelled or refused, and after 24 hours at the latest: with the next file given, or by the hourly schedule where one runs. No export and no backup holds this folder. If you copy the whole data folder yourself, a waiting file is in the copy with the key that opens it. Not there until a file has been given. |
| `backup.key` | The default backup key file: a short text file with a random 256-bit key. Made by `php artisan anvil:backup:key` or the "Create a key file" button on the Backups page, never replaced, never shown on a page or printed. **Anyone who has it can open your backups, and without it nobody can.** Keep a copy somewhere other than this computer. Not there if the key comes from the environment instead (see [backups](#backups)). |
| `backup-runs.json` | The record of the last 60 backup runs: when, how they were started (the schedule, "Back up now", a command, or the catch-up check), the file and its size, whether they were checked, and the reason for a failure. No keys, no database errors. It is a file and not a table so that a restore does not bring back an old install's history. |
| `scheduler.lock`, `scheduler.json`, `scheduler.stop`, `logs/scheduler.log`, and on Linux `bin/php` | The desktop app's own scheduler (not used on a web host): the lock it holds so only one runs, its process number and last run (while it runs), the empty file that asks it to stop (only while a stop is asked for), its log, and the one-line script that lets the single Linux program start the scheduled commands. No secrets. See [the desktop app's own scheduler](backup-restore.md#the-desktop-apps-own-scheduler). |
| `backup-key.json` | What this install knows about copies of its key file: when the key file was made (or, with `kept_at`, kept from a restore), when the owner said a copy is saved, and how many copies were downloaded and when last. Never the key. Like the run log, a file and not a table, so that a restore does not claim a copy of a key file it does not have. Not there until a key file has been made. |
| The SQLite file | If you chose SQLite in the wizard, the database file you named, such as `anvil.sqlite`. |

`settings.json` has these fields and no others:

| Field | Values |
|---|---|
| `database.driver` | `sqlite`, `mysql` or `mariadb`. Only there when the wizard asked for the database (see [the database](#the-database)). |
| `database.file` | SQLite only: a file name in the data folder, such as `anvil.sqlite` |
| `database.host`, `database.port`, `database.database`, `database.username`, `database.password` | MySQL and MariaDB only |
| `business.name` | The business name |
| `business.address` | The address, or `null` if none was given |
| `business.phone`, `business.email` | The phone (one line of at most 40 characters) and the email (one address of at most 255 characters) printed on documents. Each is there only when it was given. A version of Anvil Books from before they existed does not know them: it reads the business as not set and refuses to save its other settings, so go back to one by restoring the backup made with it. |
| `timezone` | The install's time zone, as PHP names it, such as `America/Chicago` (see [the time zone](#the-time-zone)). `UTC` when none was chosen. |
| `lock_minutes` | The app lock: `5`, `15` or `60` minutes without use (see [the app lock](security-model.md#the-app-lock)). Not there when the lock is off, which is the default. |
| `currency` | The books' currency, chosen at setup and never changed: `USD`, `CAD`, `EUR`, `GBP`, `AUD`, `NZD`, `MXN`, `INR` or `JPY`. Not there on an install set up before setup asked; it reads as `USD`. |
| `fiscal_year_start_month` | The month the fiscal year starts in, `1` (January) to `12`. Settings › General changes it until the first entry is posted, and refuses after. Not there on an install set up before setup asked; it reads as `1`. |
| `chart_of_accounts` | `template`, `empty` or `import-later`: how setup started the chart of accounts (the 40-account template, only the two accounts the books need, or none) |

**The database password is stored in `settings.json` in plain text,** because the application needs it to connect. Treat the file, and any backup of it, like a password. It is never shown on a page or written to a log. The owner's name, email address and password are not in this file: the owner is a row in the `users` table, with the password stored only as a hash.

**Starting setup again.** Deleting `install.json` makes the site open the setup wizard again, with a new setup code. Setup will not finish while the database already holds an account, so it cannot add a second owner to a database that has one. Importing an export (see [backup and restore](backup-restore.md)) has the same rule: it only goes into a database that holds no data.

**Exports do not carry `settings.json` whole.** An export holds its `business`, `timezone`, `lock_minutes`, `currency`, `fiscal_year_start_month` and `chart_of_accounts` fields (each only if the install has it) and never its `database` section, so the database password is never in an export. An import writes the importing install's own `database` section back into the new `settings.json`.

The repository's `.gitignore` ignores `settings.json`, `install.json` and `branding.json` wherever they are, and everything in `storage/app` (which is where `branding/logo.png` is by default). They must never be committed.

## The time zone

An install has one time zone, for everyone who uses it. It decides three things and nothing else: which date is "today" (the date a new entry starts with, what is due today), which month is "this month", and the clock the times on a page are read on. Without it those follow UTC, so in a United States evening "today" is already tomorrow.

- **Setup asks for it** on the "Your business" step. The list starts at your browser's own time zone, and the hint says so; with JavaScript off it starts at UTC and asks you to choose.
- **Settings > General** (owner only) changes it later. The list is every time zone the server's PHP knows, as cities grouped by region, and under it the page shows the time it is there now, so a wrong choice is seen at once.
- **Nothing that is saved changes.** A date is stored as a plain date and a moment as a UTC timestamp, as before, and backup file names stay in UTC. Only "today", "this month" and the times shown follow the setting.
- **It travels with your data:** an export and a backup carry it, and an import or a restore keeps it.
- **The daily backup follows it** unless `ANVIL_BACKUP_TIMEZONE` names another clock (see [backups](#backups)): 02:30 is half past two at night where you are.

For developers: the one place that knows the time zone is `Anvil\Core\Clock`, and `php scripts/check-clock.php` fails on product or package code that asks the system clock instead (see [scripts](../scripts/README.md#the-clock-check)).

## Branding

Settings > Branding (open it from Settings, as the owner) changes how this install looks to everyone who uses it, so only the owner may use it: anyone else who is signed in does not see it in the settings list and gets a 403. It has three parts:

- **Business details.** The name and, each optional, the address, the phone and the email (setup asks for the first two). Saved in the `business` part of `settings.json`, with one line in the history that holds only what changed. Only that part changes; every other field in the file, the database section and its password included, is written back exactly as it was. A settings file that cannot be read is never overwritten.
- **Logo.** A PNG, JPEG or WebP picture of 1 MB or less, checked from its contents, redrawn as a PNG of at most 1024 pixels on its longest side (which removes everything but the picture), and saved as `branding/logo.png`. It needs PHP's gd extension. Served at `/branding/logo` without a sign-in, once setup has finished. A logo that arrives in an export or a backup is checked and redrawn the same way before it is saved; where PHP has no gd extension it is left out, and the import says so.
- **Accent color.** A hex color that passes the same contrast rules as the Custom theme, saved in `branding.json`. It is the color a person's first Custom theme starts from.

Where an environment setting and a choice made in the app both exist, **the choice made in the app wins**, and removing it brings the environment's value back:

| | In the app | Environment | Built in |
|---|---|---|---|
| Logo | the uploaded logo | `ANVIL_LOGO`, a path to a file inside `public/` (a web address is ignored) | the product name on its own |
| Accent color | the accent in `branding.json` | `ANVIL_ACCENT` | `#1d5fbf` |

The product name (`ANVIL_PRODUCT_NAME`) is not changed from the app: the rail and the browser tab show it, and the business name is at the top of every page. See [branding and themes](branding-theming.md) for the details of each part.

## Backups

Encrypted backups are described in [backup and restore](backup-restore.md). Their settings are read from the environment (the `.env` file, or the real environment of the process). All are optional; the defaults are in `packages/platform/config/anvil.php` (the shared platform's configuration; see [the shared platform](shared-platform.md)).

| Setting | What it does | Default |
|---|---|---|
| `ANVIL_BACKUP_DIR` | The folder backups are kept in. It must be outside `public/`. | `backups` in the data folder |
| `ANVIL_BACKUP_SCHEDULE` | Whether the scheduler makes a backup every day. `false` switches it off. | `true` |
| `ANVIL_BACKUP_TIME` | When, as `HH:MM` on a 24-hour clock. A value that is not a time falls back to the default. | `02:30` |
| `ANVIL_BACKUP_TIMEZONE` | The time zone of that time, like `America/Chicago`. Leave it unset unless the backups must run on another clock than the install's. | The install's own time zone ([Settings > General](#the-time-zone); `UTC` until one is chosen) |
| `ANVIL_BACKUP_CATCH_UP` | Whether the catch-up check makes a daily backup that a switched-off computer missed (see [a missed backup](backup-restore.md#a-missed-backup-the-catch-up-check)). `false` switches the check off and leaves the daily backup alone. It also needs `ANVIL_BACKUP_SCHEDULE`. | `true` |
| `ANVIL_BACKUP_CATCH_UP_HOURS` | How old the newest backup may be, in whole hours from 1 to 8760, before the check makes one (after the daily time has passed). A value that is not one is 24. Below 24 on a server means more than one backup a day. | `24` |
| `ANVIL_BACKUP_KEEP_DAILY`, `ANVIL_BACKUP_KEEP_WEEKLY`, `ANVIL_BACKUP_KEEP_MONTHLY` | How many days, weeks and months of backups are kept (the newest backup of each). The newest backup is always kept, whatever these say. | `7`, `4`, `12` |
| `ANVIL_BACKUP_PASSPHRASE` | A passphrase to seal backups with (at least 12 characters). | not set |
| `ANVIL_BACKUP_PASSPHRASE_FILE` | A file that holds the passphrase. | not set |
| `ANVIL_BACKUP_KEY_FILE` | A key file somewhere other than the data folder. | not set |
| `ANVIL_BACKUP_KDF` | How hard a passphrase is made to guess: `low-memory` (16 MiB), `interactive` (64 MiB), `moderate` (256 MiB) or `sensitive` (1 GiB). Only a passphrase uses it, and a restore needs the memory the backup was made with. | `moderate` |
| `ANVIL_BACKUP_VERIFY` | Open each new backup again and check every checksum before keeping it. Leave it on. | `true` |
| `ANVIL_BACKUP_PRUNE` | Delete old backups by the `KEEP` numbers after a good backup made by the schedule, the catch-up check or the command. "Back up now" on the page never deletes. | `true` |

**Where the secret comes from.** The first of these that is set is used: `ANVIL_BACKUP_PASSPHRASE`, `ANVIL_BACKUP_PASSPHRASE_FILE`, `ANVIL_BACKUP_KEY_FILE`, then `backup.key` in the data folder if it exists. With none of them, no backup is made, and the Backups page and the run log say why. Settings > Backups shows which one is in use and whether it works, **never its value**.

**A passphrase in the environment is as private as the environment.** `ANVIL_BACKUP_PASSPHRASE` in `.env` can be read by anyone who can read that file, and, if you run `php artisan config:cache`, it is copied into the cached configuration file. For a key that must not sit in `.env`, use a key file or a passphrase file with mode 0600, outside the web root.

The schedule needs something to run Laravel's scheduler: see [scheduling](backup-restore.md#scheduling). The catch-up check runs every hour in the same scheduler, and once each time the desktop app starts.

**Restoring on the setup pages and PHP's upload limits.** The restore page takes the backup as a file upload, so PHP's own limits apply: `upload_max_filesize` for the file and `post_max_size` for the whole request (PHP's defaults are 2 MB and 8 MB), and `file_uploads` must be on. The page shows the largest file the server accepts, and a file over it gets a message that names the limit. A web server in front of PHP can have a limit of its own (for nginx, `client_max_body_size`, 1 MB unless set), which the page cannot see and which answers with its own "413" page. These are PHP settings, not `ANVIL_` ones: change them in `php.ini` (or in the host's control panel). The Windows desktop app's `php.ini` template sets them to 1024 MB and 1030 MB; the Linux program has no `php.ini`, so its Caddyfile template sets the same two numbers with `php_ini` lines in the global `frankenphp` block (not yet tried on a running program; the desktop trial checks the file with `validate` first, see the desktop build notes). Where you cannot raise them, restore with `php artisan anvil:backup:restore`.

**Keeping the key after a restore.** The restore page has a box, and the restore command an option (`--keep-key`), that keep the key file used to open the backup as this install's own `backup.key`. Neither is a setting: it is a choice made at the moment of the restore, off unless asked for (see [keeping the key file after a restore](backup-restore.md#keeping-the-key-file-after-a-restore)).

**The desktop app's scheduler** (`php artisan anvil:scheduler`) has no settings of its own. The launchers start it with the server's port, and it keeps `scheduler.lock`, `scheduler.json` (while it runs), `scheduler.stop` (only while a stop is asked for) and `logs/scheduler.log` in the data folder (see [the desktop app's own scheduler](backup-restore.md#the-desktop-apps-own-scheduler)). The daily time it runs is the one set above; `ANVIL_BACKUP_TIME` and `ANVIL_BACKUP_TIMEZONE` are also how the desktop trial makes a backup due a few minutes ahead.

## Reached from other computers

These two settings are empty for the desktop app and for ordinary web hosting. They matter when the app sits behind a reverse proxy (a web server that passes requests on to it), as a container may: see [Docker](install/docker.md#letting-other-computers-in).

| Setting | What it does | Default |
|---|---|---|
| `ANVIL_HOST` | The host names this install answers to, separated by spaces or commas, such as `books.example.test`. A request that asks for any other name is refused with "421". `127.0.0.1` and `localhost` are always answered. A name is letters, digits, dots and dashes; anything else is left out, and a value with nothing usable in it means "this computer's names only". | not set: every name is answered |
| `ANVIL_TRUSTED_PROXIES` | The addresses, or ranges of addresses, of the reverse proxies in front of the app, such as `172.18.0.1` or `172.16.0.0/12`. Only they are believed about the address a request really came from, which is what the sign-in limit and the other limits count by. `*` and the ranges that hold every address are left out: there is no "trust everyone". | not set: no one is believed |

**How big a request may be.** 10 MB, on every install, except at the three addresses that take a large file: the restore page and the import page of setup, and Settings > Updates. A bigger request anywhere else is refused with "413", like one over PHP's own `post_max_size`. This is not a setting.

## A forgotten password

`php artisan anvil:password:reset`, in a terminal, says whose password it is and asks for a new one twice; what you type is not shown. When there are several accounts it asks for `--account=NAME` (a sign-in name or an email address). There is no option for the password itself, and without a terminal the command refuses. It works before anyone can sign in, and it has no settings. (`--launcher` is for the desktop app's own launcher.) See [the security model](security-model.md#when-it-is-forgotten).

## The database

Where the database comes from depends on whether the environment names one:

- **The environment names a database** (`DB_CONNECTION` is set, as the desktop app and a developer's `.env` file do). Setup uses that database and does not ask for one: its database step only says which kind it is. `settings.json` gets no `database` section, and the application keeps using the environment's database.
- **The environment names none** (an install made from the plain files, with no environment file). The wizard asks: SQLite, MySQL or MariaDB. When setup finishes, it saves the answer in `settings.json`, and from then on the application connects to that database. The options the wizard does not ask about (character set, collation, strict mode) come from `config/database.php`.

Either way, finishing setup gets the database ready by itself: it creates the SQLite file if needed, runs the migrations, and then makes the owner account. No command line is needed. If the database cannot be reached, or the tables cannot be made, setup says so in plain words and changes nothing.

Before setup has finished, the app keeps its sessions and its rate-limit counts in files, because the database may have no tables yet.

**SQLite's safety settings.** Every SQLite connection waits up to five seconds for another writer instead of failing at once, a save takes the write lock when it begins so that the wait can happen (Laravel does this on PHP 8.4 and later, and the app's own SQLite connection on PHP 8.3, which has yet to be shown on a real PHP 8.3; see [databases](databases.md#sqlites-two-extra-files)), and on this computer's own disk it uses write-ahead logging (see [SQLite's two extra files](databases.md#sqlites-two-extra-files)). One setting decides the second by hand:

| Setting | What it does | Default |
|---|---|---|
| `ANVIL_SQLITE_WAL` | `false` keeps write-ahead logging off; `true` switches it on regardless. Set `false` when the data folder is somewhere the app cannot see is unsafe, such as a network drive that has a drive letter on a server. The desktop launchers and the container image set it themselves. | not set: the app decides (on, unless it runs in a container or finds the database on a network drive or in a synced folder) |

See also: [branding and themes](branding-theming.md), [databases](databases.md), [security model](security-model.md).
