# Backup and restore

Status: partly built. Export and import work (they are described below). Encrypted backups, scheduled backups and a restore drill are still planned.

This page is about keeping your books safe and moving them. Two different jobs are involved:

- **A copy you can take anywhere, in plain files:** an *export*, and an *import* that brings it into another install. This is built.
- **Backups that run by themselves, are encrypted and can be restored:** planned, not built.

| Part | Status |
|---|---|
| Export, in the app (Settings > Export) and on the command line (`php artisan anvil:export`) | Built |
| Import, on the setup pages (instead of making an owner) and on the command line (`php artisan anvil:import`) | Built |
| Encrypted backups, saved to a folder you choose | Planned |
| Scheduled backups | Planned |
| A step-by-step restore, and a way to practice it | Planned |
| Uploaded documents and attachments in the export | Planned: the app does not store any yet |

Export and import between **the same version** is all that is promised. An import refuses a file made by a different version instead of guessing. Upgrading to a newer version (see [upgrading](upgrade.md)) is a separate job.

## Making an export

- **In the app.** Signed in, open Settings > Export and choose "Download an export". The file is made on the server and sent to your browser. It is limited to six downloads a minute for each signed-in person.
- **On the command line.** `php artisan anvil:export` writes a new file named like `anvil-books-export-20261020-125900.zip` (the time is UTC) into the `exports` folder of the [data folder](configuration.md#the-data-folder) and says where it is. `--output=path/to/file.zip` writes the file you name instead. It never replaces a file that already exists.
- **Rules that always hold.** An export is never written inside `public/`, where the web server hands files out, whatever path you give. The file is private to its owner (mode 0600, on systems that support file modes). It is built under a temporary name and given its real name only when it is whole, so a failed export leaves nothing under its name. The leftovers of an export that died half-way (hidden files starting with `.anvil-export-`) are deleted by the next export once they are an hour old.
- **What it needs.** Setup must have finished, and PHP needs its zip extension. A settings file that cannot be read stops the export, because leaving it out would make a copy that quietly lacks it.

### Treat the file like a backup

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

## The file format (version 1)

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

- The round trip (export, then a wiped database and data folder, then import, then every row of every table compared as text, and the data files compared byte for byte) is tested, including with tables that exist only in the test, a table that points at itself, text that looks like numbers, binary columns, empty text next to null, and failures half-way. The test suite passed on SQLite on a developer machine. The MySQL and MariaDB legs have not been run for this change, so the same round trip on those engines is not yet checked.
- Not checked: very large exports (memory and time on real shared hosting), a web server's upload limits on real hosts, time zone differences between servers for `timestamp` columns on MySQL (values are carried as the text the application wrote), and exporting from one engine and importing into another with real data (the fingerprint rules say it should work).

## Planned

- **Encrypted backups** saved to a folder you choose, with a restore, including how to practice a restore before you need one.
- **Scheduled backups.**
- Uploaded documents and attachments in the export, once the application stores any.

See also: [upgrading](upgrade.md), [databases](databases.md), [configuration](configuration.md), [security model](security-model.md).
