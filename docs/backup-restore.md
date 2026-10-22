# Backup and restore

Status: built, except for what the tables below and [What has and has not been checked](#what-has-and-has-not-been-checked) say is not.

This page is about keeping your books safe and moving them. Two different jobs are involved:

- **Backups:** encrypted files that the app makes by itself, every day if you want, that you can check and restore. If the computer is lost, a backup and its key bring the books back.
- **Export and import:** a copy in plain files that you can take anywhere, and an import that brings it into another install of the same version. It is how you move between a desktop and a web host.

| Part | Status |
|---|---|
| Encrypted backups, in the app (Settings > Backups) and on the command line (`php artisan anvil:backup`) | Built |
| The backup key: a key file (the default) or a passphrase | Built |
| Checking a backup without restoring it (`php artisan anvil:backup:verify`) | Built |
| Restoring a backup (`php artisan anvil:backup:restore`) | Built |
| A daily backup in Laravel's scheduler, and a record of every run | Built. Something has to run the scheduler: see [scheduling](#scheduling) |
| Deleting old backups: keep so many days, weeks and months (`php artisan anvil:backup:prune`) | Built |
| Export, in the app (Settings > Export) and on the command line (`php artisan anvil:export`) | Built |
| Import, on the setup pages (instead of making an owner) and on the command line (`php artisan anvil:import`) | Built |
| Restoring from the browser | Never on an install you can sign in to, by design: a restore goes into an install that holds no data. On the setup pages, where an export can already be imported: planned |
| Copying backups to another place by itself | Not built: see [copying backups away](#copying-backups-away-from-this-computer) |
| A practice restore on the desktop app | Planned with the desktop app |
| Uploaded documents and attachments in a backup or export | Planned: the app does not store any yet |

A backup and an export hold the same things (see [what an export holds](#what-an-export-holds)); a backup is that export sealed with encryption. Both go between **the same version** only. A restore, like an import, refuses a file made by a different version instead of guessing. Upgrading to a newer version (see [upgrading](upgrade.md)) is a separate job.

## Backups

### Making a backup

- **In the app.** Signed in as the owner (the first account), open Settings > Backups and choose "Back up now". It is limited to three a minute for each signed-in person. Making a backup can take a moment on a big install; leave the page open. If the web host cuts long requests short, make backups with the command or the scheduler instead.
- **On the command line.** `php artisan anvil:backup`. It says what it made and where. `--no-prune` leaves old backups alone this time.
- **Every day.** The scheduler makes one at the time you choose: see [scheduling](#scheduling).

A backup is made in this order, and a failure at any step leaves nothing under a real name:

1. The install is exported to an archive, by the same code as "Export" (one database transaction, so the tables agree with each other). The archive is the whole install in the clear, so it is made in the private `tmp` folder of the [data folder](configuration.md#the-data-folder), never in the backups folder.
2. The archive is sealed into a backup file, which has a temporary name in the backups folder and holds only sealed bytes. See [how it is protected](#the-backup-file-format-version-1).
3. The backup is opened again with the key and **every checksum in it is checked**, exactly as `anvil:backup:verify` does. A backup that could not be restored is never kept.
4. It is renamed to its real name, `anvil-books-backup-20261022-023000.anvilbak` (the time is UTC; a second backup in the same second gets `-2`), and the run is recorded.
5. Only after a good backup that the schedule or the command made, old backups are deleted by the [retention](#keeping-the-right-number-retention) rules. **"Back up now" on the page never deletes anything itself**, so a backup you make before a risky change is still there right afterwards. The next scheduled or command backup applies the rules to it like any other, and they keep only the newest backup of each day, so copy a backup you want to keep for good somewhere else.

Two backups (or a backup and a restore) never run at once. The second one is refused with a message and does not start; it is not recorded as a failure, because the run that holds the lock records itself. A scheduled run that finds another running says so and ends normally.

### Where backups are kept

In the `backups` folder of the [data folder](configuration.md#the-data-folder), or the folder named by `ANVIL_BACKUP_DIR`. The folder is made private to its owner (mode 0700, on systems that support file modes), and each backup is private to its owner (mode 0600). A backup is never written inside `public/`, where the web server hands files out, whatever folder is named.

The hidden leftovers of a backup that died half-way (names that start with `.anvil-backup-` or `.anvil-export-`) are deleted by the next backup, check or restore once they are an hour old. Only files named exactly like this product's backups are ever listed, downloaded or deleted; anything else in the folder is left alone.

**Only sealed files go in the backups folder.** The folder is the one people copy, sync and upload, so nothing in the clear is ever put in it. The export's archive and table files while a backup is made, and the decrypted archive while one is checked or restored, are the whole install readable. They are made in the `tmp` folder of the data folder instead, hidden, private to their owner (mode 0700 for the folder and 0600 for the files, on systems that support file modes), and deleted when the step ends, also when it fails, and also when PHP is stopped by a fatal error or its time limit. If the computer loses power at that moment, the leftover is deleted by the next backup, check or restore once it is an hour old. The data folder should be on a disk you trust.

### The key

A backup can be opened only with its key. There are two kinds:

- **A key file** (the default). A short text file with a random 256-bit key, such as `backup.key` in the data folder. Make it with `php artisan anvil:backup:key`, or with the "Create a key file" button on the Backups page. The command never replaces a file and never prints the key.
- **A passphrase**, set in the environment or in a file (save the file as plain text, UTF-8; a byte order mark at its start is ignored, and a UTF-16 file is refused). Use a few ordinary words strung together; the app asks for at least 12 characters. It is turned into a key with Argon2id, which takes a lot of memory as well as time, so guessing it is expensive: `ANVIL_BACKUP_KDF` chooses `low-memory` (16 MiB), `interactive` (64 MiB), `moderate` (256 MiB, the default) or `sensitive` (1 GiB). A restore needs as much memory as the backup was made with, and the backup's header says how much.

Where the app looks, in this order; the first that is set is used, and the Backups page names the others as not used:

1. `ANVIL_BACKUP_PASSPHRASE`: the passphrase itself.
2. `ANVIL_BACKUP_PASSPHRASE_FILE`: a file that holds the passphrase (one line break at the end is not part of it).
3. `ANVIL_BACKUP_KEY_FILE`: a key file somewhere else.
4. `backup.key` in the data folder, if it exists.

With none of these, **no backup is made**, and the daily run is recorded as failed, with the reason, where the Backups page shows it. The app never makes a key for you and leaves it next to the backups: a key in the same place as the backups would look like protection and give none, because a backup is for the day the computer is gone, and the key with it.

**Keep a copy of the key somewhere else.** Copy the key file (it is plain text, so it can go into a password manager) or write the passphrase down, and keep that in a place other than the computer it protects. Without the key, no one can open a backup, including you and including the project. There is no recovery.

**Changing the key.** A new key seals new backups only. Old backups still need the key they were made with, so keep the old key as long as you keep the old backups. Every backup's header says which kind of key it needs and carries a short identifier of that key.

**Giving the key to a command.** `anvil:backup:verify` and `anvil:backup:restore` use the key this install is set up with when it is of the kind the backup needs. On a new computer, give it with `--key-file=PATH` or `--passphrase-file=PATH`. If the backup needs a passphrase and none is given, the command asks for it without showing what you type. There is deliberately **no option that takes the passphrase itself**: it would stay in the shell's history and show in the list of running programs.

### Checking a backup

```
php artisan anvil:backup:verify path/to/anvil-books-backup-20261022-023000.anvilbak --key-file=path/to/backup.key
```

It opens the backup with the key and checks everything, and changes nothing:

1. the header: every field, and the size of the file, which must be exactly what the header says (a copy that was cut short or has bytes added is found here);
2. the SHA-256 of the sealed bytes against the header (damage in storage or on the way is found here, even before the key is used);
3. the key against the header's identifier, and the wrapped data key (a wrong key and a changed header are found here);
4. every sealed block, in order, and that the last one is marked final;
5. then the archive inside, exactly as an import checks it: the manifest, every file's SHA-256 and every table's row count.

It says how many rows and tables the backup holds and when it was made. It also checks a backup made by a different version, and says that only the version that made it can restore it. Do this to a copy that you moved to another place, to be sure it arrived whole.

**Without the key.** `php artisan anvil:backup:verify path/to/backup.anvilbak --checksum-only` does steps 1 and 2 only: the header, the file's size and the SHA-256 of the sealed bytes. It needs no key, so it can run where the backups are copied to (a server that never has the key, which is the right place for a copy), and it finds a copy that was damaged or cut short on the way. It does not open anything, so it proves the file arrived as it left, not that the backup can be restored; run the full check where you have the key, sometimes.

### Restoring a backup

A restore brings a backup into **an install of the same version that holds no data**. It never merges into data and never replaces it.

1. Install the same version of Anvil Books where you want the books, and run its setup as far as choosing the database. If you can run commands there, `php artisan migrate` makes the tables.
2. Put the backup file and your key file on that computer (or have your passphrase).
3. Check it first, if you like: `php artisan anvil:backup:verify path/to/backup.anvilbak --key-file=path/to/backup.key`
4. Restore it: `php artisan anvil:backup:restore path/to/backup.anvilbak --key-file=path/to/backup.key`. For a passphrase, use `--passphrase-file=path/to/file`, or leave the option out and type it when asked.
5. Sign in with an account from the install the backup came from. The password hashes came with the rows.

The backup is opened and checked completely first. Then it is imported by the same code as `anvil:import`, so **every refusal of an import applies** (see [what an import refuses](#what-an-import-refuses)), and so does everything it does and how it behaves afterwards (see [what an import does](#what-an-import-does)). A restore also refuses, and changes nothing:

- a file that is not a backup, or is cut short, or has bytes added, or whose checksum does not match;
- a backup whose header was changed in any way, even a change that leaves it looking right;
- a passphrase or key file that is not the one that sealed it (the message does not say which of the two is wrong, and never repeats what you gave);
- a backup made by **another product**, or by **a different version** (which is read from the header, so it is refused before the key is tried);
- a backup whose header and archive disagree about where they came from;
- an install whose database does not have the same layout, or that already holds a row in any table the backup carries ("never into a database with rows");
- a settings file in the data folder that cannot be read, because it may hold the only copy of the database password.

A refused or failed restore changes no row, no file, and not the "installed" marker, and leaves no decrypted archive behind.

**A restore does not bring back** the application key (`app.key`), the setup code, the sessions (everyone signs in again), the key itself, the old backups or the run log. The database settings stay those of the install you restore into.

**Practice a restore before you need one.** On a spare computer, or a spare folder and database: install the same version, run `anvil:backup:verify` on a recent backup, then `anvil:backup:restore`, sign in, and look at the books. You are checking three things: that you have the key, that you know the steps, and that the backup holds what you expect. Do it once now, and again after you change the key or move to a new version.

### Keeping the right number (retention)

Backups pile up. After each good backup made by the schedule or by `php artisan anvil:backup` (not by "Back up now" on the page), the app deletes old ones by three rules, each "keep the newest backup of each of the last N periods that have a backup":

| Rule | Setting | Default |
|---|---|---|
| Days | `ANVIL_BACKUP_KEEP_DAILY` | 7 |
| Weeks (ISO weeks, Monday first) | `ANVIL_BACKUP_KEEP_WEEKLY` | 4 |
| Months | `ANVIL_BACKUP_KEEP_MONTHLY` | 12 |

A backup kept by any rule is kept. Days, weeks and months are counted in UTC from the time in the file's name. A period with no backup does not count, so a week away from the computer does not push older backups out. Two or more backups in one day leave only the newest of that day, once the next scheduled or command backup has cleaned up.

**The newest backup is always kept, whatever the numbers say** (all three can be 0), and so is the newest one the run log records as made. A failed backup deletes nothing. Only files named exactly like this product's backups are looked at.

`php artisan anvil:backup:prune --dry-run` lists every backup with "keep" and the reasons, or "delete", and changes nothing. Without `--dry-run` it deletes. `ANVIL_BACKUP_PRUNE=false` stops the automatic clean-up after a backup.

### Scheduling

The backup is in Laravel's scheduler: `php artisan anvil:backup --scheduled`, every day at `ANVIL_BACKUP_TIME` (`HH:MM` on a 24-hour clock, default `02:30`) in `ANVIL_BACKUP_TIMEZONE` (default: the application's time zone, UTC unless changed). A time that is not valid falls back to 02:30, so a typo never switches backups off. `ANVIL_BACKUP_SCHEDULE=false` switches the daily backup off.

The scheduler only decides *when*. Something has to run it:

- **On a server or web host:** one cron line that runs every minute (the host's control panel has a place for it):

  ```
  * * * * * cd /path/to/anvil-books && php artisan schedule:run >> /dev/null 2>&1
  ```

- **On the desktop app:** the app runs the scheduler for you while it is open. **A computer that is switched off at the chosen time makes no backup that day.** Choose a time when it is on, or make one with "Back up now" before you shut down for a long time.

Every run, scheduled or not, is recorded in `backup-runs.json` in the data folder: when, how it was started, the file and its size, whether it was checked, and for a failure the reason in plain words. The record is a file and not a database table on purpose: a table would be backed up and restored with the books, and the record would be lost together with a database that is the very thing being recovered. It keeps the last 60 runs and never holds a key or the text of a database error. The Backups page shows the last run and the latest runs; a scheduled run that failed shows there as failed, and `anvil:backup --scheduled` exits with an error when the backup fails, so anything that watches the scheduler for failures sees it.

A run that is killed (a web request cut short by the host) records nothing; its temporary files are deleted by the next backup.

### The Backups page

Settings > Backups is for **the owner only**: the first account, which is the one setup makes. Everyone else is told they may not use it (403). When roles arrive, this is the one place that changes. It shows:

- the last backup and how it went, the schedule and what is kept;
- **where the key comes from and whether it can be used** (a key file at this path, a passphrase in this setting), never the key itself, with a button to make a key file when there is none;
- "Back up now";
- the backups in the folder, with their size and date, and **Download** for each. A download is a form post, is limited to six a minute for each signed-in person, sends the file as it is (it is encrypted already), and serves only a name that the folder lists. A name that climbs out of the folder, or names any other file, is refused;
- how to restore, and the latest runs and failures.

### Copying backups away from this computer

A backup on the same computer does not protect you from losing the computer. The app does not copy backups anywhere. Do it yourself, regularly:

- **The backups folder** to another drive, a network share or storage you keep elsewhere (pointing `ANVIL_BACKUP_DIR` at a folder that a sync or backup program already watches does this for you). The files are encrypted, so a copy in cloud storage shows the provider only the header, the file's size and its time.
- **The key** to a different place from the backups: a password manager is ideal. A key stored with the backups defeats the encryption; a key stored only on the lost computer defeats the backup.
- **Check the copy:** run `anvil:backup:verify --checksum-only` on the copy that arrived. It needs no key, so it can run where the copy is kept, and it finds a copy that was damaged or cut short. Run the full `anvil:backup:verify`, with the key, sometimes.
- Only sealed files are ever put in the backups folder, so syncing it does not upload anything readable. Keep **more than one generation** off the computer. A copy that is synced as soon as it changes will faithfully copy a deletion too.
- Do the practice restore above.

### The backup file format (version 1)

A backup is one file with the extension `.anvilbak`. It starts with a header that anyone can read, then the sealed archive.

```
offset         size    what
0              8       the magic bytes "ANVILBKP"
8              4       H, the length of the header, a 32-bit big-endian number (1024 in version 1)
12             H       the header: a JSON object, padded with spaces
12 + H         72      the wrapped data key: a 24-byte nonce, then the 32-byte data key sealed under the key, with a 16-byte tag
12 + H + 72    ...     the payload: the export archive, sealed
```

**The header** is a JSON object with these fields, in this order. It holds no secret:

| Field | Meaning |
|---|---|
| `format` | Always `anvil-backup`. |
| `format_version` | The layout version, a whole number. It is `1`. A reader reads only the version it knows. |
| `product` | The product key of the install that made the file, such as `books`. |
| `app_version` | That install's version, or `null` while the application has no version setting. |
| `created_at` | When it was made, in UTC, like `2026-10-22T02:30:00Z`. |
| `cipher` | `xchacha20poly1305-secretstream`. |
| `chunk_bytes` | `65536`: how many bytes of the archive go into each sealed block. |
| `key` | An object with `type` (`passphrase` or `keyfile`) and `id` (see below). For a passphrase it also has `kdf` (`argon2id13`), `salt` (16 random bytes in base64) and `opslimit` and `memlimit` (the cost, in passes and bytes). |
| `payload_bytes` | How many bytes follow the wrapped key. The file's size must be exactly the start of the payload plus this. |
| `payload_sha256` | The SHA-256 of those bytes, 64 lower-case hexadecimal digits. It is of the *sealed* bytes, not of the archive, so the header tells nothing about what is inside. |

An example (shortened):

```json
{"format":"anvil-backup","format_version":1,"product":"books","app_version":null,"created_at":"2026-10-22T02:30:00Z","cipher":"xchacha20poly1305-secretstream","chunk_bytes":65536,"key":{"type":"keyfile","id":"1f0c9a7e5b3d2a46"},"payload_bytes":48217,"payload_sha256":"5d41...c3b2"}
```

**The key identifier** is a keyed BLAKE2b hash of the text `anvil-backup/1/key-id`, cut to 8 bytes (16 hexadecimal digits), with the wrapping key as the BLAKE2b key. It lets a restore say "this is not the key" before it tries anything else, and it cannot be turned back into the key. For a key file it is the same in every backup made with that file, so it names the file. For a passphrase it is different in every backup, because every backup has its own salt: it is a check and not a name.

**The wrapping key** is 32 bytes. For a passphrase it is `crypto_pwhash` (Argon2id, version 1.3) of the passphrase with the backup's salt and the header's cost. For a key file it is `crypto_kdf_derive_from_key` (32 bytes, subkey 1, context `ANVLBKUP`) of the 32 key bytes, so the key in the file is never used as it is.

**The data key** is 32 random bytes made for each backup and never reused. It is sealed under the wrapping key with `crypto_aead_xchacha20poly1305_ietf`, a random nonce, and as associated data the text `anvil-backup/1/key-wrap` followed by the whole header block (the magic, the length and the header). So **changing any byte of the header makes the wrapped key impossible to open**, even a change that leaves the header looking valid.

**The payload** is the export archive (a ZIP; see [the export file format](#the-export-file-format-version-1)) sealed with `crypto_secretstream_xchacha20poly1305` under the data key. It starts with the stream's 24-byte header. Then come blocks of 65536 bytes of the archive, each 17 bytes longer when sealed, except the last, which is shorter or equal and is tagged FINAL; every block before it is tagged MESSAGE. The first block carries the text `anvil-backup/1/payload` as associated data. Each block is authenticated, their order is authenticated, and the last one is marked, so a changed, swapped, repeated, dropped or cut-short block, and bytes after the end, are all refused. An empty archive is one 17-byte block.

**How a file is trusted.** Nothing in a backup is trusted until the key has opened it. A reader checks, in order: the magic; the length; every header field (kind, limits, no fields it does not know; a memory cost above 1 GiB or a time cost above 16 passes is refused so a file cannot be made to exhaust a computer); the file's size against the header; the product and the version, against this install; the SHA-256 of the sealed bytes; the key against the identifier; the wrapped key; every sealed block; and last the archive inside, with all the checks an import makes. The messages name what was checked and never repeat what the file said, apart from a plain label of at most 64 letters, digits and `. + _ -`.

**What the checksum does and does not do.** The SHA-256 in the header is not a signature: someone who can edit the file can edit it. It finds damage without the key. What stops someone who can edit the file is the encryption: they cannot change the header or a block without the key, because the wrapped key and every block are authenticated. They *can* delete a backup, or put back an older genuine backup in place of a newer one; a backup of the old books is a valid backup. Keep the backups where only you can write.

## Exports and imports

An export is a copy in plain files that you can open and read, and an import brings it into another install. Unlike a backup, **an export is not encrypted**.

## Making an export

- **In the app.** Signed in, open Settings > Export and choose "Download an export". The file is made on the server and sent to your browser. It is limited to six downloads a minute for each signed-in person.
- **On the command line.** `php artisan anvil:export` writes a new file named like `anvil-books-export-20261020-125900.zip` (the time is UTC) into the `exports` folder of the [data folder](configuration.md#the-data-folder) and says where it is. `--output=path/to/file.zip` writes the file you name instead. It never replaces a file that already exists.
- **Rules that always hold.** An export is never written inside `public/`, where the web server hands files out, whatever path you give. The file is private to its owner (mode 0600, on systems that support file modes). It is built under a temporary name and given its real name only when it is whole, so a failed export leaves nothing under its name. The leftovers of an export that died half-way (hidden files starting with `.anvil-export-`) are deleted by the next export once they are an hour old.
- **What it needs.** Setup must have finished, and PHP needs its zip extension. A settings file that cannot be read stops the export, because leaving it out would make a copy that quietly lacks it.

### Treat the file like a secret

**An export holds the password hashes of every account, and all of your business data.** A password hash is not the password, but anyone who has the file can try to guess the passwords on their own computer, and the business data is readable as it is. Keep the file private. Do not send it by email or leave it in a shared or public folder, and delete the copies you no longer need. The page in the app says the same.

### What an export holds

- **Every table the migrations create.** They are found by looking at the live database, not from a list, so a table that a later version adds travels with no change to the export. Rows are in primary key order. All the tables are read inside one database transaction, so they agree with each other even while people are working.
- **The accounts, password hashes included.** This is deliberate: you move your own install and must be able to sign in afterwards.
- **From the data folder:** `settings.json` *without its database section*, `branding.json` (the accent color) and the logo, when they exist.
- **Never the database password** or any other database setting. The install that imports keeps its own.

Some tables are left out on purpose, because they hold the state of one running install and moving them would do harm or nothing:

| Table | Why it is left out |
|---|---|
| `sessions` | A browser session belongs to one browser on one server. Moved, it would only sign people out of a place they are no longer using. |
| `cache`, `cache_locks` | A cache holds copies that the application rebuilds by itself. Locks protect work that is running right now on one server. |
| `jobs`, `job_batches`, `failed_jobs` | Queued work belongs to the install that queued it. Moved, the same job could run twice. |
| `password_reset_tokens` | A reset link is a short-lived secret for one site. |
| `migrations` | Laravel's log of which migrations ran. The manifest records their names, and the install that imports keeps its own log. |
| `anvil_schema_fingerprint` | The history of one database's layout. Each database keeps its own. |

A column the database works out by itself (a generated column) is left out too, because the database refuses a value written into it and computes it again.

## The export file format (version 1)

An export is one ZIP file. Inside it:

```
manifest.json            what this export is, and a SHA-256 of every other file
tables/<table>.jsonl     the rows of one table, one JSON object per line
data/settings.json       settings, without the database section (when there are any)
data/branding.json       the accent color (when one is set)
data/branding/logo.png   the logo (when one is uploaded)
```

### The manifest

`manifest.json` is a JSON object with these fields:

| Field | Meaning |
|---|---|
| `format` | Always `anvil-export`. |
| `format_version` | The layout version, a whole number. It is `1`. It changes only when this page's layout changes, and an import reads only the version it knows. |
| `product` | The product key of the install that made the file, such as `books`. |
| `app_version` | That install's version, or `null` while the application has no version setting. |
| `schema_fingerprint` | The [schema fingerprint](databases.md#schema-fingerprint) of the database the rows were read from: 64 hexadecimal digits. |
| `schema_format` | The version of the fingerprint's rules. For the record. |
| `database_driver` | `sqlite`, `mysql` or `mariadb`: the engine the file came from. For the record; an export can be imported into any of the three. |
| `created_at` | When it was made, in UTC, like `2026-10-20T12:00:00Z`. |
| `migrations` | The names of the migrations that had run, sorted. |
| `tables` | One entry per table, in the order an import fills them (a table comes after every table its foreign keys point to; tables that do not depend on each other are in name order). Each entry has `name`, `rows` (how many rows its file holds), `columns` (the order of the values in each row), `binary_columns` (see below) and `file`. |
| `files` | The SHA-256 of every file in the ZIP except the manifest, by its path in the ZIP: 64 lower-case hexadecimal digits each. |

An abbreviated example:

```json
{
    "format": "anvil-export",
    "format_version": 1,
    "product": "books",
    "app_version": null,
    "schema_fingerprint": "9f2c...e41a",
    "schema_format": 1,
    "database_driver": "sqlite",
    "created_at": "2026-10-20T12:00:00Z",
    "migrations": ["0001_01_01_000000_create_users_table", "..."],
    "tables": [
        {
            "name": "users",
            "rows": 2,
            "columns": ["id", "name", "email", "email_verified_at", "password", "remember_token", "created_at", "updated_at"],
            "binary_columns": [],
            "file": "tables/users.jsonl"
        }
    ],
    "files": {
        "tables/users.jsonl": "5d41...c3b2",
        "data/settings.json": "a1b2...90ef"
    }
}
```

### The table files

`tables/<table>.jsonl` is in [JSON Lines](https://jsonlines.org/) form: one row per line, and each line is a JSON object whose keys are the table's columns in the order the manifest lists them. The file is UTF-8, every line ends in a line break, and a table with no rows is an empty file.

- **Every value is a string, or `null`.** A decimal such as `1.50`, a code such as `0012`, a date and a whole number are all written as the text the database returned, so nothing passes through a floating-point number and nothing is rounded, trimmed or re-formatted. Empty text (`""`) and `null` stay different. Line breaks, quotes, slashes, accents and emoji are escaped or kept as JSON requires, so a row is always exactly one line.
- **The one exception is a value the database driver itself hands over as a floating-point number** (SQLite does this for a decimal column, and every engine does it for float and double columns). It is written with enough digits to read back as the same number. The application keeps money in exact decimals and has no float columns for it.
- **Bytes** (a blob column) are written as base64 and the column is named in `binary_columns`, because bytes that are not valid text cannot be put into JSON as they are. Text that is not valid UTF-8 is refused, never changed.
- **Rows are in primary key order.** A table with no primary key is in order by all its columns.

```
{"id":"1","name":"Pat Owner","email":"pat@example.test","email_verified_at":null,"password":"$2y$12$...","remember_token":null,"created_at":"2026-10-20 12:00:00","updated_at":"2026-10-20 12:00:00"}
```

### The data files

- `data/settings.json` has the same fields as the install's own `settings.json` (see [configuration](configuration.md#the-data-folder)) except `database`, which is never exported: the business name and address, and the chart-of-accounts choice.
- `data/branding.json` holds only `accent`, written the way the app writes it.
- `data/branding/logo.png` is the logo exactly as the app keeps it: a PNG of at most 1024 pixels on its longest side.

### How a file is trusted

The manifest is read first, and nothing in it is trusted: every field is checked for its kind and limits before it is used. The ZIP must hold exactly the files the manifest lists, and no others; the names of the entries are checked against the few names an export may have, and nothing is ever unpacked to a path the ZIP names. Each file is read as a stream, so a big export is never held in memory, and its SHA-256 must match the manifest. The checksums catch damage and accidental changes. They are not a signature: someone who can rebuild a ZIP can rebuild its manifest too, so only import files that came from you.

## Importing an export

An import brings an export into **an install of the same version that has no data yet**. It never merges into data and never replaces it.

### Where you can import

- **On the setup pages.** On the "Your account" step of the [setup wizard](install/shared-hosting.md#the-setup-wizard) there is a link, "import it", for people moving from another install. It opens `/install/import`, where you choose the export file. It is a side road of the wizard, open only once the setup code has been entered and the database step is done, limited to six uploads a minute from one network address, and closed for good once setup has finished, so a finished install can never be overwritten from the browser. The accounts come with the export, so no owner is made; afterwards you sign in with an account from the install the file came from.
- **On the command line.** `php artisan anvil:import path/to/export.zip`. It imports into the database this install is set up to use (the one the environment names, or the one in `settings.json`). That database must already have its tables (setup makes them, or run `php artisan migrate`). It works while setup has not finished, and also on an install whose setup finished but whose database holds no rows.

The setup page is there because the move people most often make, from the desktop app to web hosting, is made where there may be no command line. The command line is there for everyone who has one, and for large files that a web server's upload limit would stop. On the setup page, the database is prepared first (its tables are made, exactly as when setup finishes), and only then is the export checked against it; a refused import therefore leaves an empty database with its tables made, and setup can go on in the usual way.

### What an import refuses

Every refusal says what is wrong in plain words and **changes nothing**: no row, no file, not the "installed" marker. It refuses:

1. a file that is not a ZIP, or is damaged, or holds an entry an export never holds;
2. a ZIP with no manifest, or whose manifest is not valid or is damaged;
3. a format version this application does not know ("This export uses format version N ...");
4. an export made by another product (a Books install does not take a Keep export);
5. a ZIP whose files are not exactly the files the manifest lists;
6. any file whose SHA-256 differs from the manifest, and any table file that does not hold the number of rows the manifest says;
7. a database that is not **the same version**: its schema fingerprint, the migrations that have run, its tables or the columns of its tables differ from the export's. The message ends "Export and import between the same version.";
8. a database that already holds rows in any table the export carries ("An export can only be imported into an empty database");
9. settings, an accent or a logo that this version would not have written, including a `settings.json` that carries a `database` section;
10. on the command line, a settings file in the data folder that cannot be read, because it may hold the only copy of the database password.

### What an import does

After every check has passed, in this order, as one unit that is undone if any part fails:

1. It inserts the rows of every table in an order that satisfies the foreign keys, found from the database's own foreign keys, inside one database transaction. A table that points at itself (a parent account, say) is filled parent rows first. Tables that point at each other in a circle have no such order and are refused with a message that names them.
2. It writes the data-folder files, each in one step: `settings.json` (with the database section of **this** install and the business and chart-of-accounts answers from the export), `branding.json` and the logo.
3. It marks the install as installed (`install.json`), unless it already is.
4. When the transaction has committed, it deletes the setup code.

If anything fails, the transaction is rolled back and every file written is put back as it was, or removed if it was new, so nothing is half-imported. The database's own error text is never shown, because it can name the host and the user; the application log gets the kind of error.

### After an import

- Sign in with an account from the old install. The password hashes came with the rows.
- The install keeps its own database settings. The export never carried any.
- Files the export did not have are left alone. An import adds what it brings and removes nothing it did not write.
- The next automatic number of a table continues after the highest number imported. A number that was used and then deleted in the old install may be used again.

### Moving from one install to another

For example, from the desktop app to web hosting:

1. In the old install, make an export (Settings > Export) and keep the file.
2. Put the **same version** on the new place and open its setup (`/install`). On the web host, find the setup code as described on the [shared hosting](install/shared-hosting.md#the-setup-code) page.
3. Choose the database, then use "import it" on the next step, and choose the file.
4. Sign in with an account from the old install.

Moving between SQLite, MySQL and MariaDB is meant to work, because the schema fingerprint is the same on all three for the same migrations (see "What has and has not been checked" below). Moving to a different version does not work, by design: install the same version, import, then upgrade.

## What has and has not been checked

Checked, by the test suite, which passed on SQLite, MySQL 8.0 and MariaDB 11.8 on a developer machine (not yet on GitHub):

- **Backup and restore:** a full round trip (an install with data, settings, an accent color and a logo, backed up, the database and the data folder wiped, restored, then every row of every table compared as text and the data files compared byte for byte), with a key file and with a passphrase, with the key given in the environment, in a file, and typed when asked; accounts from the backup signing in afterwards; tables that exist only in the tests, text that looks like numbers, bytes that are not text, and more rows than one page.
- **Refusals that change nothing** (checked row by row and file by file): another key file; a wrong passphrase, and one with a small slip; the wrong kind of key; no key; a damaged key file; a changed byte in every part of the header, including changes that leave the header valid and changes with the header's checksum made to match; a changed byte in the sealed data; a file cut short or with bytes added; blocks swapped, repeated or dropped, and a stream cut exactly at a block boundary; something that is not a backup; another product; another version; a header and an archive that disagree; an archive damaged before it was sealed; a database whose layout differs; a database that already holds a row; a settings file that cannot be read.
- **Making:** the file's name and mode, the temporary files, that nothing in the clear is put in the backups folder while a backup is made (the export is watched at work), a failure half-way, two backups at once, a folder inside `public/`, retention (which files are kept and that the newest never goes, with a dry run), the run log, the daily schedule entry and its time and time zone, that a setup that has not finished is not a failure.
- **The Backups page:** the owner only (anyone else gets a 403, a signed-out visitor is sent to sign in), what it says, "Back up now", making the key file, the download and its limits, a name that tries to leave the folder, strict markup (no inline script or style).
- **Secrets:** a day of backups, restores and failures with a key file and again with a passphrase, then a search of everything produced (what the commands print, the application log, the run log, the header and the whole of every backup, the data folder, the database, the pages) for the key in every form and for the passphrase. Neither is there.
- **Export and import:** the round trip (export, then a wiped database and data folder, then import, then every row of every table compared as text, and the data files compared byte for byte), including with tables that exist only in the test, a table that points at itself, text that looks like numbers, binary columns, empty text next to null, and failures half-way.

**Not checked:**

- Backups and restores of large installs: memory and time on real shared hosting, and the time limit of a web request there. The test installs hold a few rows.
- The `moderate` and `sensitive` passphrase costs on a small server (the tests use `low-memory`). A computer with too little memory for the cost in a header refuses with a message that says so, but that was not tried on one.
- A backup made on one database engine and restored into another with real data (the schema fingerprint rules say it should work, as for an import).
- The daily backup run by a real cron line or by the desktop app's scheduler: the schedule entry is tested, and the command it runs is tested, but not the two together under a real scheduler.
- A restore drill on the desktop app, which does not exist yet.
- Time zone differences between servers for `timestamp` columns on MySQL (values are carried as the text the application wrote).
- Windows file modes: Windows has no modes, so the data folder's own permissions protect the files there; the checks of Unix modes are skipped on Windows.

## Planned

- Uploaded documents and attachments in a backup and an export, once the application stores any.
- Restoring with the setup wizard's import page, so someone with no command line can restore a backup at setup (today: an export can be imported there, a backup needs the command).
- Making up a missed daily backup when a computer that was switched off starts again.

See also: [upgrading](upgrade.md), [databases](databases.md), [configuration](configuration.md), [security model](security-model.md).
