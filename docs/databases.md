# Databases

Status: partly built. The database scaffold, the ledger's tables and invoicing's tables exist. The suite as it stood before the ledger passed on SQLite, MySQL 8.0 and MariaDB 11.8, on a developer machine (October 16, 2026) and in CI's nightly run on GitHub. The ledger's and invoicing's tests, and the guard pack, have been run on SQLite only: never on a MySQL or MariaDB server.

Anvil Books runs on three databases. **SQLite** is the default: it is a single file on your computer and needs no server, and it suits one person on one machine. **MySQL 8** and **MariaDB 11.8** are database servers, and they are the recommended choice for web hosting and for several people using one install. Other databases are not part of the plan for the first full release.

This page describes what exists today in the repository, and what has and has not been checked. The ledger's tables exist (see [the ledger's tables](#the-ledgers-tables)); services post to them and report from them, and the ledger's pages (December 2026, unreleased) post through those services: see [accounting](accounting.md). The pages have been tested on SQLite only, not on MySQL or MariaDB. Anvil's other table records the schema fingerprint, described below.

## What exists, and what has been checked

| Part | What it is | Checked on SQLite | Checked on MySQL or MariaDB |
|---|---|---|---|
| Portable migrations | Laravel schema-builder migrations only, with a test that rejects raw SQL | Yes | No |
| Schema fingerprint | A hash of the live database layout, an expected copy committed in the repository, and a command to compare them | Yes | No |
| Ledger tables | The tables of the ledger, its chart and contacts, journal drafts, the lock and the history, with a test that the whole sample year fits them and travels through a backup and an export | Yes | No: those tests are written for CI's nightly server legs and have never been run on a server |
| Invoicing tables | The tables of invoicing (items, sales tax rates, invoices, drafts, credit notes, payments, refunds, write-offs, applications, voids, applied credit, refund draws, and the invoicing settings), with tests of their keys, of quantities read exactly, and of a backup and an export carrying them and the stored PDFs | Yes | No: those tests are written for CI's nightly server legs and have never been run on a server |
| Guard packs | Folders for optional MySQL-only and MariaDB-only SQL, and a command to apply them. Each holds the ledger's and invoicing's triggers and CHECK constraints. | The command does nothing, as designed | No: the pack has never been applied to a server; its tests skip until one is configured |
| Three-engine test switch | `ANVIL_TEST_DB` chooses SQLite, MySQL or MariaDB for the test suite | Yes | No: those legs skip until a server is configured |
| Local CI script | `scripts/ci-local.ps1` and `scripts/ci-local.sh` run every check in order | Yes | The MySQL and MariaDB legs skip until a server is configured |
| Export and import | A ZIP of every table, found from the live schema, that an install of the same version imports in foreign-key order | Yes | No: those legs have not been run for this change |

"No" means that no one has run it yet, not that it fails. The first run on a server may show differences that the unit tests, which use hand-written samples, could not.

## Choosing a database

- **SQLite** is for one person on one computer. It is the default, and the desktop app uses it. **Keep its file on that computer's own disk** (see below).
- **MySQL 8 or MariaDB 11.8** is for web hosting and for several people using the same install. Use the `mariadb` connection (`DB_CONNECTION=mariadb`) for a MariaDB server and `mysql` for a MySQL server. Using the `mysql` driver against a MariaDB server is refused by the guard pack command, so that the right pack is chosen.

## Keep a SQLite database on the computer's own disk

**Do not keep the data folder on a network drive, or in a folder that a sync program copies** (OneDrive, Dropbox, Google Drive, iCloud Drive, Nextcloud, Syncthing and the like). SQLite relies on the disk to lock the file while it is written. A network drive often does not keep those locks, and a sync program copies the file while it is half written, or puts an older copy back over a newer one. Either can damage the database, and the damage may only show later.

- To have your books on another computer or in the cloud, copy the **backups** there (they are encrypted, and each is one finished file): see [copying backups away from this computer](backup-restore.md#copying-backups-away-from-this-computer). To use the app from several computers, run one install on a server with MySQL or MariaDB.
- **What the app checks, and what it cannot.** When it starts, the desktop launcher looks at the data folder: on Windows, whether it is a network share or a network drive (also one with a drive letter), a folder OneDrive names as its own, or a folder with a sync program's own name on the way (OneDrive, Dropbox, Google Drive, iCloud Drive, Nextcloud and others); on Linux, the same folder names and the kind of file system (NFS, a Windows share, a folder over SSH, a Windows disk seen from WSL). If it finds one, it warns (a box on Windows, the first time; a desktop notification on Linux; the launcher's log every time) and tells the app to keep write-ahead logging off. The app itself makes the same checks, except that it cannot tell a network drive with a drive letter from a disk. **Nothing can see** a sync or backup program that watches an ordinary folder under a name of its own, so no warning does not mean the folder is safe.
- Settings > About shows the owner where the data folder is.

### SQLite's two extra files

On a local disk the app uses SQLite's write-ahead logging: a page that reads and a job that writes (the daily backup, say) no longer wait for each other. SQLite then keeps two more files beside the database, with the same name and `-wal` and `-shm` at the end (`database.sqlite-wal`, `database.sqlite-shm`). They are part of the database while it is open:

- **Move or copy the three together,** with the app stopped. A database moved without its `-wal` file can lose the last changes.
- Backups and exports do not copy the file: they read the database through queries, so they are whole whatever the files look like. That is the way to copy your books.
- Write-ahead logging stays off, and the two files are not there, in the container image and where the app finds the database on a network drive or in a synced folder (`ANVIL_SQLITE_WAL`, in [configuration](configuration.md#the-database), decides it by hand).
- Every SQLite connection also waits up to five seconds for another writer before it gives up, so two things writing at the same moment take turns instead of one of them failing.

## Migrations

The database layout is described by Laravel migrations in `database/migrations/`. These rules keep one set of files working on all three databases:

- Migrations use Laravel's schema builder only. They contain no raw SQL statements and do not branch on the database engine. A test (`tests/Feature/MigrationsArePortableTest.php`) fails if one does.
- SQL that only one database accepts, such as a trigger, does not go in a migration. It goes in a guard pack (below).
- Rules about the data, such as "a finalized invoice cannot change", belong in the application code. A guard pack can repeat them as a second line of defense on MySQL and MariaDB, but the application does not depend on it.
- The migrations today are Laravel's defaults (users, cache, jobs, sessions), `anvil_schema_fingerprint`, and the ledger's tables (below).

## Schema fingerprint

The schema fingerprint is a check that the database has the layout the application expects. It makes a half-applied upgrade visible, because a missing table, a missing column or a changed index changes the hash.

### How it works

`Anvil\Core\SchemaFingerprint` (in [`packages/core/src/SchemaFingerprint.php`](../packages/core/src/SchemaFingerprint.php)) reads the live database with Laravel's schema inspection, writes an engine-neutral description of it, and takes the SHA-256 hash of that description written as canonical JSON (fixed key order, sorted lists, no whitespace).

The description holds, for every table except Laravel's `migrations` table and the fingerprint table:

- the columns, sorted by name, each with its name, type family, whether it can be null, and its default;
- the primary key (the list of columns);
- the unique indexes and the plain indexes (lists of columns);
- the foreign keys: columns, the table and columns they point to, and the on-delete rule.

It leaves out names of indexes and constraints, collations, comments, column order, views, triggers and CHECK constraints, because the three engines disagree about them or report nothing.

### The expected fingerprint

[`database/schema-fingerprint.json`](../database/schema-fingerprint.json) is committed. It holds the hash and the full description it was made from, so a mismatch can be compared line by line.

| Command | What it does |
|---|---|
| `php artisan anvil:schema:fingerprint` | Prints the fingerprint of the live database. |
| `php artisan anvil:schema:fingerprint --check` | Compares the live database with the committed file. When they match it says so and exits 0. When they do not, it exits 1 and lists what changed: `-` for something expected but missing, `+` for something in the database that is not expected, `~` for something that changed. |
| `php artisan anvil:schema:fingerprint --write` | Regenerates the committed file. It runs all migrations on a scratch SQLite database held in memory, so the result never depends on the state or the engine of your real database. Run it, and commit the file, whenever you change a migration on purpose. |

`--check` also refuses a file that has been edited by hand, because its hash would no longer match its description.

After every `php artisan migrate` (and every rollback) a listener records the live fingerprint as a new row in `anvil_schema_fingerprint`: an `id`, the `fingerprint` (64 characters), `recorded_at`, and an `app_version` that stays empty until the application has a version setting (`anvil.version`). A run with nothing to migrate, and `migrate --pretend`, record nothing. A problem while recording is written to the log and never makes the migration fail. Showing the comparison in Settings, About is planned and is not built. Export and import use the same fingerprint: an export records it in its manifest, and an import refuses a database whose fingerprint differs (see [backup and restore](backup-restore.md)).

### Normalization rules

SQLite remembers only loose type names, so the type families below exist only where all three engines can tell the difference. Native types are matched in lower case, ignoring length, precision, and the words unsigned, signed and zerofill.

| Family | Native types | Not part of the fingerprint |
|---|---|---|
| integer | tinyint (any width except 1), smallint, mediumint, int, integer, bigint, year | the width and whether it is signed (SQLite declares every width as integer) |
| boolean | tinyint(1), bool, boolean | |
| decimal | decimal, numeric, dec, fixed | the precision and scale (SQLite keeps neither) |
| float | float, double, double precision, real | |
| string | char, varchar, nchar, nvarchar, character varying, enum, set, uuid, inet4, inet6 | the length and the allowed enum values |
| text | tinytext, text, mediumtext, longtext, clob, json, jsonb | the size, and whether it is JSON (SQLite stores JSON as text and MariaDB as longtext) |
| date | date | |
| time | time | |
| datetime | datetime, timestamp | fractional-second precision |
| binary | binary, varbinary, blob, tinyblob, mediumblob, longblob | |
| geometry | geometry, point, linestring, polygon and the multi and collection forms | |
| other:name | anything else, kept under its own name so that it shows up in a comparison | |

Other rules:

- **Defaults.** No default and `DEFAULT NULL` are the same (null). One pair of surrounding single quotes is removed, because SQLite and MariaDB quote values and MySQL does not. Numbers in integer, decimal and float columns are written without a plus sign or trailing zeros (MySQL reports `0.00` for a decimal default of 0). In boolean columns `true` and `false` become `1` and `0`. In date, time and datetime columns `CURRENT_TIMESTAMP`, `now()`, `current_timestamp()` and their precision forms become `CURRENT_TIMESTAMP` (and likewise `CURRENT_DATE` and `CURRENT_TIME`).
- **Indexes.** MySQL and MariaDB add an index for each foreign key that has none, named like the constraint. SQLite does not. That implicit index is left out. An index that you declare yourself is kept.
- **Foreign key rules.** The on-delete rule is lower case, and `no action` and `restrict` count as one rule (`restrict`), because MySQL reports an unspecified rule as NO ACTION and MariaDB as RESTRICT and both behave the same.
- **Table prefix.** A configured table prefix is removed from table names.

These rules are version 1 of the description. Changing a rule changes the format number inside it, so the committed file must then be regenerated on purpose.

### What it cannot see

Because SQLite keeps so little, a change that only SQLite cannot represent goes unnoticed on every engine: a column that moves from `varchar(100)` to `varchar(255)`, from `int` to `bigint`, from `decimal(12,2)` to `decimal(10,2)`, or from `text` to `json`. Review migrations for those. Triggers and CHECK constraints are not part of the fingerprint either.

### Status

The same migrations produce the same fingerprint on SQLite, MySQL 8 and MariaDB 11.8. This was checked on October 16, 2026, on a developer machine running MySQL 8.0.36 and MariaDB 11.8.9: the test `a fresh migrate matches the committed fingerprint` passed on all three engines, together with the rest of the suite. It covers today's tables only. A new kind of column or index may need a new normalization rule; if the fingerprints ever differ between engines, the fix is in the normalization rules, not in the data, and that test is the one to look at first.

## Guard packs

A guard pack is a folder of optional SQL files that only one engine understands, such as triggers (rules the database enforces itself) and CHECK constraints. They are a second line of defense behind the application code. There is one folder for MySQL ([`database/guards/mysql/`](../database/guards/mysql/README.md)) and one for MariaDB ([`database/guards/mariadb/`](../database/guards/mariadb/README.md)). Both hold the same five files: `0001_ledger_insert_only.sql` (triggers that refuse any change or delete of a row of `ledger_entries` and `ledger_lines`), `0002_ledger_checks.sql` (CHECK constraints: a line's amount is never zero, an account's code is 3 to 6 digits), `0003_invoicing_insert_only.sql` (the same triggers on the nine tables of issued documents, listed under [invoicing's tables](#invoicings-tables)) `0004_invoicing_checks.sql` (CHECK constraints: a sales tax rate is from 1 to 999,999 millionths, an issued invoice's or credit note's line is never zero, a customer payment is above zero) and `0005_settlement_records_insert_only.sql` (the same triggers on `credit_applications` and `refund_draws`). Each file can run again without harm. The triggers do not stop `TRUNCATE` or `DROP TABLE`, which only a database user with those rights can run; and creating a trigger can need extra rights on a host that keeps a binary log (see the folder's README).

**The pack is optional.** Anvil Books keeps every one of these rules itself, on every engine, and never depends on the pack: its models refuse a change or delete of a ledger row, and a check in the build refuses code that writes one another way (see [the ledger's tables](#the-ledgers-tables)). The pack adds the same rules inside the database, so a database tool or a stray query cannot change the ledger either. It is recommended for a hosted install on MySQL or MariaDB, where other programs or people may reach the database.

**SQLite has no pack.** SQLite's triggers and constraints work differently, and a SQLite install is one person's file on one computer, where anyone who can open the file can also remove a trigger. On SQLite the ledger relies on the app's own rules and on the ledger check, which finds a changed row afterwards (see [accounting](accounting.md)).

### Installing the pack

1. Make a backup first (see [backup and restore](backup-restore.md)).
2. Make sure the connection names the right engine: `DB_CONNECTION=mysql` for a MySQL server, `DB_CONNECTION=mariadb` for a MariaDB server. The command reads the server's own version and refuses the `mysql` connection on a MariaDB server, so the right pack is chosen.
3. See what it would run: `php artisan anvil:guards:apply --pretend`. It lists the files in the order it would apply them.
4. Apply it: `php artisan anvil:guards:apply`. It prints "Applying" and each file's name, then how many files it applied. It is safe to run again, because each file replaces its triggers and adds a constraint only when it is missing. Run it again after an upgrade, so a pack file that a newer version adds is applied too.

The database user needs the right to create triggers (`TRIGGER`) and to alter the tables. On a MySQL server that keeps a binary log (MySQL 8 does by default), creating a trigger also needs `SUPER`, or the server setting `log_bin_trust_function_creators`; a host that grants neither can run without the pack. Adding a CHECK constraint fails if a row already breaks it: then the data is wrong, and the error names the constraint. Run the ledger check (`php artisan anvil:ledger:check`) to find the row.

How the command works:

- It applies the `*.sql` files of that one folder in name order, and stops at the first file that fails.
- On SQLite it reports that there is nothing to apply and exits 0. If the folder has no SQL files it says so and exits 0.
- It never runs SQL from a folder that does not match the connection's driver: not the MariaDB folder on MySQL, not the MySQL folder on MariaDB, and nothing at all on SQLite.
- `--pretend` lists the files without running them. `--database=` chooses another connection. `--path=` chooses another folder of packs (used by the tests).
- Nothing applies a guard pack automatically. `php artisan migrate` never does. There is no command to remove it; a database administrator drops the triggers and constraints by their names (in the SQL files) if it must go.

### What a refusal looks like

The app itself never changes or deletes a ledger row, so with the pack in place nothing in the app looks different. A backup restore and an import only insert rows, so the triggers do not stop them (tested, on a server only: see below). What the pack refuses is a change from outside the app. A database tool that runs an `UPDATE` or a `DELETE` on `ledger_entries` or `ledger_lines` gets an error with SQLSTATE `45000` and a sentence such as "ledger_entries is insert-only: a posted entry is never changed. Reverse it instead." Writing a line of zero, or an account code that is not 3 to 6 digits, is refused with the constraint's name (`ledger_lines_amount_not_zero`, `ledger_accounts_code_digits`). An issued invoice, credit note, payment, refund, write-off, application or void is refused the same way ("invoices is insert-only: an issued invoice is never changed. Void it instead."), and so are a sales tax rate out of range, an issued line of zero and a payment of zero or less (`sales_tax_rates_rate_range`, `invoice_lines_amount_not_zero`, `credit_note_lines_amount_not_zero`, `customer_payments_amount_above_zero`). The triggers do not stop `TRUNCATE` or `DROP TABLE`.

### What has been checked

The file selection and the refusal to cross engines are tested without a server. Applying the pack to a real MySQL or MariaDB server, the app's own posting, reversal and closing with the pack in place, and a backup restore and an import into a database with the pack applied, are tested (`tests/Feature/Ledger/LedgerGuardPackTest.php`, `LedgerConcurrencyTest.php` and `LedgerTransferTest.php`, and for invoicing's half `tests/Feature/Invoicing/InvoicingGuardPackTest.php` and `InvoicingTransferTest.php`), but those tests skip until a server is configured and have never been run on one. Until they pass on both engines, treat the pack as untested.

## The ledger's tables

These tables hold the books. They exist and are migrated on all three engines, and the posting engine writes them (see [What posts](#what-posts)) and the report services read them (see [The chart, contacts, opening balances and reports](#the-chart-contacts-opening-balances-and-reports)); the ledger's pages use those services (see [accounting](accounting.md)). Amounts are whole cents (minor units) in signed 64-bit integers: a positive amount is a debit, a negative one a credit, and the code reads them with `Anvil\Core\Money` (brick/math), never as floating point.

| Table | What it holds | Rule |
|---|---|---|
| `ledger_accounts` | The chart of accounts: a code of 3 to 6 digits, a name, a type and a subtype from fixed lists, whether it is a contra account, an optional role (receivables, payables and the like, one account each) and when it was retired | The code and the role are unique |
| `contacts` | Customers and vendors (one table, with two flags); for a customer, its own payment terms in days (empty for the default), and whether it is tax-exempt, with a note such as where its certificate is | |
| `sequences` | The next number for each kind of number (`J-0001` and the like), per year when the numbers restart yearly | One row per key and year |
| `ledger_entries` | One row per posted entry: its number, date, kind, the source and event that posted it, memo, the entry it reverses, who posted it and when, and its fingerprint | **Insert-only.** The number is unique; a source event posts once; an entry is reversed at most once |
| `ledger_lines` | The lines of each entry: account, signed amount, optional contact and memo, and the entry's date | **Insert-only.** Line numbers are unique within an entry; never zero on MySQL and MariaDB (guard pack) |
| `journal_drafts`, `journal_draft_lines` | A journal entry being written, and its lines; a draft copied from a posted entry names it (`copied_from_entry_id`); a draft made by the new-entry form keeps the form's key (`form_key`, unique), so the same form sent twice makes one draft. Once posted, a draft names its entry and no longer changes | Deleting a draft deletes its lines |
| `lock_changes` | Every change of the date the books are closed through: closing, closing a year, reopening, with the reason and checklist | **Insert-only** |
| `activity_history` | The history of every change that matters, one line per change | **Insert-only** |

Nothing that a line names can be deleted: an account, a contact or an entry with lines is kept by a foreign key on every engine.

**Insert-only** is held in three places. The models (`App\Models\Concerns\InsertOnly`) refuse every change and delete, including bulk queries through the model. `scripts/check-ledger-writes.php` fails the build on a change or delete written another way, such as with `DB::table()` (see [the ledger writes check](../scripts/README.md#the-ledger-writes-check)). On MySQL and MariaDB the guard pack's triggers refuse it in the database itself. A posted entry is corrected by a new entry that reverses it.

The ledger's tables are part of every export and backup like any other table, in foreign-key order, and a restore or an import only inserts, so the triggers do not get in its way.

## Invoicing's tables

These tables hold invoicing: what the business sells, what it has invoiced and credited, what customers paid and were refunded, what was written off, and how each of those was applied. They exist and are migrated on all three engines; the services that write the setup tables, the drafts, the issued invoices, the credit notes, the payments, applied credit, the refunds, the write-offs, the carried-in invoices and credits, and the voids of all of these are below, with the services that read them; no page writes or shows these tables yet. Amounts are whole cents in signed 64-bit integers, read through `Anvil\Core\Money`. A quantity is a decimal of up to 10 digits before the point and exactly 4 after, read as text through brick/math (`App\Invoicing\Quantity`), never as floating point, so `2.2500` comes back as `2.2500` on every engine.

| Table | What it holds | Rule |
|---|---|---|
| `items` | The saved list of what the business sells: a name, an optional description, a unit price (0 for one priced each time), the income account and whether it is taxable, and when it was retired | An item that any line names cannot be deleted; it is retired instead |
| `sales_tax_rates` | The sales tax rate and the date it starts, in millionths (8% is 80000); a change of rate is a new row from its start date | One rate per start date; the rate in force on a date is the latest one starting on or before it. From 1 to 999,999 millionths on MySQL and MariaDB (guard pack) |
| `invoicing_settings` | One row: the default payment terms in days, the note printed on new invoices, and the date invoicing started in Anvil (empty until it is set) | |
| `invoices`, `invoice_lines` | Each issued invoice, and each carried-in invoice entered from before invoicing started (`kind`), with its own copy of everything printed on it: the customer's name and address, the seller's, the tax rate and exemption, the totals, the lines (description, quantity, price, amount, account, taxable), the entry it posted and the SHA-256 of its PDF | **Insert-only.** The number is unique for each kind; an entry is one document's; line numbers are unique within an invoice; a line is never zero on MySQL and MariaDB (guard pack) |
| `invoice_drafts`, `invoice_draft_lines` | An invoice being written, and its lines. A draft made by the new-invoice form keeps the form's key (`form_key`, unique), so the same form sent twice makes one draft. Once issued, a draft names its invoice (unique) and no longer changes | Deleting a draft deletes its lines; the model refuses to change or delete an issued draft |
| `credit_notes`, `credit_note_lines` | Each credit note, with its own copies and lines as an invoice has, the invoice it credits (if one), its reason, and its request key | **Insert-only.** As invoices; the request key is unique, so the same form sent twice issues one credit note |
| `customer_payments` | Each payment received: the customer, date, amount, method, reference, the account it went to and its entry | **Insert-only.** One per entry and per request key; above zero on MySQL and MariaDB (guard pack) |
| `customer_refunds` | Each refund paid to a customer, shaped as a payment | **Insert-only.** One per entry and per request key |
| `write_offs` | Each amount of an invoice written off as a bad debt, with its reason, account and entry | **Insert-only.** One per entry and per request key |
| `applications` | Each amount of a payment, credit note or write-off applied to an invoice. Taking an application back is a new row of the opposite sign that names the one it releases | **Insert-only.** An application is released at most once |
| `voids` | Each void of an issued invoice, credit note, payment, refund or write-off: its date, reason and the entry that reversed it | **Insert-only.** A document is voided once; a reversal entry is one void's |
| `credit_applications` | Each time a customer's credit is applied to invoices: the customer, the date and the form's request key. Its applications carry the same key | **Insert-only.** The request key is unique, so the same form sent twice applies the credit once |
| `refund_draws` | Which credit each refund paid back: the payment or credit note (`from_type`, `from_id`) and the amount drawn from it, oldest credit first | **Insert-only.** One row per refund and credit drawn from |

Nothing that a row names can be deleted: a customer, an account, an item, an entry or an invoice named by any of these rows is kept by a foreign key on every engine. The insert-only tables are on the one list (`App\Ledger\InsertOnlyTables`) and held in the same three places as the ledger's.

**Stored PDFs.** Books keeps a file store named `documents` (`config/anvil.php`, `transfer.file_stores`; up to 10 MB a file) in the data folder: each issued invoice's and credit note's PDF is kept once, named by its SHA-256, which the issued row keeps. Every export and backup carries the store with the tables, and an import or restore checks each file against its name.

**Setup services** (`app/Invoicing`), each write one transaction and one history line, each refusal a named reason that writes nothing:

- **Customers** (`Customers`): a customer's payment terms (0 to 365 days, or empty for the default), and its tax exemption with an optional note (a note without the exemption is refused). The due date of an invoice is its issue date plus the customer's terms, or the default.
- **Items** (`Items`): add, change, retire, restore, and delete one that no line names. The account must be an income account that is not retired; the price is $0.00 or more.
- **Sales tax rates** (`SalesTaxRates`): add, change and remove a rate; no two start on the same date; a change that would alter the rate in force on the date of any issued invoice is refused, so an issued invoice's rate stays history.
- **Invoicing settings** (`InvoicingSettings`): the default terms, the note, and the start date, which is fixed once any document or carried-in item exists and must be on or after the books' start, after the lock date, and after every journal line on receivables other than the opening entry's. Until a start date is set, no invoice, credit note, payment, refund, write-off or carried-in item is made (`no_invoicing_start_date`). A change of the start date holds the ledger's writer lock, so it never crosses a posting.
- **Numbering** (`DocumentNumbers`): `INV-`, `CN-` and `CI-` (carried-in credits), four digits, never restarting, through the ledger's numbering service. The next number can be set forward only, to continue a business's own numbers; the journal's and the opening entry's numbers cannot be set.

**Drafts and issuing** (`app/Invoicing`; services only, no pages yet):

- **Drafts** (`InvoiceDrafts`): create, change and discard, each one history line. A draft keeps the customer, issue date, terms or a due date typed by hand, lines (from an item, which fills in its description, price, account and taxable choice, or typed), the note and a private memo. Saving refuses only what cannot be kept (a contact, item or account that does not exist, a date that is not a date, terms over 365 days, a quantity with more than 4 places, a price of $1,000,000,000.00 or more, more than 200 lines, a field too long); an incomplete draft saves. A draft may carry a date in closed books; only issuing refuses it. Every change names the version it was made from, so a change from a second tab that is out of date is refused (`draft_changed_elsewhere`). The figures are worked on the server (`InvoiceArithmetic`): each line's amount rounded to the cent half away from zero, the tax worked once on the taxable lines' total and rounded the same way, never line by line, no floating point anywhere.
- **Issuing** (`Invoices::issue()`): one database transaction, all or nothing. It refuses, each by name and all at once: no customer, a contact that is not a customer or is retired; no date, a date in closed books, before the books' start or before invoicing's start; a due date before the issue date; no lines, a line with no description, a quantity of zero or less, a line of $0.00, a line not on an income account in the chart and not retired; taxable lines adding up below zero, an amount too large to keep; a total of $0.00 or less; taxable lines with no rate in force on the issue date; no account with the receivables or (when there is tax) the sales tax payable role. Then it takes the next `INV-` number (only now: a refused issue takes none), writes the invoice with its own copies (the customer's billing name, address and email, the exemption and its note, the rate in force on the issue date, the business's name and address, every total), posts its entry (receivables up by the total for the customer, each income account down by its lines added up, none for an account they net to zero, sales tax payable down by the tax when there is any), stores the PDF and keeps its SHA-256, marks the draft issued and adds one history line. Issuing a draft again returns the invoice it became: the draft's row is locked and its `issued_invoice_id` is unique, so two requests at once give one invoice.
- **The PDF** (`InvoicePdfs`, `resources/views/invoicing/pdf`): US Letter, portrait, with a real text layer, a title, the document language, "Page 1 of N", the tax as "Sales tax 8% on $37.35", the exemption note for an exempt customer, and "Amount due". It is made once, at issue, from the issued rows, and stored in `documents`; nothing makes an issued invoice's PDF again. A draft's preview is made on request, says "Draft, not issued" on every page, has no number and is never stored. Reading a stored PDF (`StoredDocuments`) checks it against the SHA-256 the invoice keeps and says when the file is missing or changed, without making it again.

**Voids and credit notes** (`app/Invoicing`; services only, no pages yet). Each is one database transaction, all or nothing, with one history line, and every refusal is named and writes nothing. Each form carries a request key (`RequestKeys`, 32 hex characters), so the same form sent twice does it once.

- **Voiding an invoice** (`DocumentVoids::voidInvoice()`): a date (today unless given) and a reason. The invoice's entry is reversed by the ledger's reversal, dated the void's date, which must be on or after the invoice's date and after the lock date: an invoice in closed books is voided by a reversal in open books. One row of `voids` is written, and everything applied to the invoice is released: for each application not yet released, a row of the opposite sign dated the void's date that names it, so what paid the invoice is the customer's credit again. The invoice keeps its number and its PDF, and owes nothing from the void's date. Refused while a credit note that is not void names the invoice (void the credit note first), while a write-off of it stands, for a carried-in invoice, and when something was applied to it after the void's date. A void invoice is voided once: the same void asked again returns the first one (the invoice's row is locked and `voids` has a unique key on the document and on the request key), and a different one is refused (`already_void`).
- **Void and copy to a new draft** (`DocumentVoids::voidAndCopy()`): the void and a new draft in one transaction. The draft names the void invoice (`copied_from_invoice_id`) and carries its customer, lines, note and memo, dated today with the customer's terms; it takes a new `INV-` number only when it is issued.
- **Credit notes** (`CreditNotes::issue()`): for one issued invoice, written in one form and issued at once (there is no credit note draft). The lines are kept as an invoice's are; the tax is worked once on the credit note's taxable lines at the rate the invoice kept (never today's), half away from zero, and a credit note that takes all of the invoice's taxable amount not yet credited takes exactly the tax not yet credited, so a full credit returns the invoice's tax to the cent. A credit note, with the other credit notes on the invoice that are not void, is never more than the invoice's total; this is checked on its own date and every later date. It refuses, each by name and all at once, a void invoice, a carried-in invoice, one with a write-off standing, a date in closed books or before the invoice, no reason, the line refusals of an invoice, a total of $0.00 or less, and no receivables or sales tax payable account. Then it takes the next `CN-` number (only now), writes the credit note with its own copies, posts its entry (each income account up by its lines, sales tax payable up by the tax, receivables down by the total for the customer, in the credit note's own date and period), stores its PDF and keeps the SHA-256. What the invoice still owes on its date and every later date is applied to it at once; the rest is the customer's credit. Every writer of `credit_notes` takes the `CN-` sequence's lock first, carried-in credits included, so the id chosen under it is the next.
- **Voiding a credit note** (`DocumentVoids::voidCreditNote()`): its entry reversed in open books, one row of `voids`, and what it applied released. Refused for a carried-in credit, while a write-off of its invoice stands, and when taking its credit back would leave the customer's credit below zero on the void's date or any later date (refund or void what used it first).
- **The credit note's PDF** (`InvoicePdfs::creditNote()`, `resources/views/invoicing/pdf/credit-note.blade.php`) shares the invoice's stylesheet: "Credit note" and its number, the invoice it is on and that invoice's date, the reason, the lines, "Sales tax 8% on $23.80", "Total credit", and a sentence that says what was applied to the invoice and what is kept as credit. It is made once, at issue, and stored like an invoice's (`StoredDocuments::creditNotePdf()`).
- **What is open and what is credit** (`Settlements`): an invoice's open balance on a date (its total less what was applied by then, and nothing from its void's date), and a customer's credit on a date (payments and credit notes not void, less what was applied from them and refunds not void). What is left of each credit on a date is its amount less what it applied and less what refunds not void drew from it (`refund_draws`).

**Payments, applied credit and refunds** (`app/Invoicing`; services only, no pages yet). Each is one database transaction, all or nothing, with one history line; every refusal is named, all at once, and writes nothing; each form carries a request key, so sending it twice does it once (the request key is a unique key of the document's table, read after the locks below). Every writer takes its locks in one order: the customer's contact row, then the invoices named in id order, then the document's own row, then a document sequence, then the ledger's writer lock. "On its date or any later date" below means every later date on which something is already recorded: a change that fits on its own date but not on a later one is refused.

- **Recording a payment** (`CustomerPayments::record()`): the customer, date, amount above zero, method (check, cash, card, bank transfer or other: labels only), reference, a bank-type account, a memo, and the amounts applied to chosen open invoices of the customer, a carried-in invoice included. The payment posts "Payment from the customer, check 2231": the bank account up by the amount, receivables down by it for the customer (source `customer_payment`, its id, `received`). Its applications are written in the order the form gives them, dated the payment's date; a row of $0.00 is left out. Refused: a date in closed books or before the books' or invoicing's start; an invoice of another customer, void, with a write-off standing, dated after the payment, or with less open on the payment's date or any later date than is applied to it (`application_over_open_balance`); applications adding up to more than the payment; and a rest that is not ticked to be kept as credit (`leftover_not_kept_as_credit`, which names the amount). The payment's id is chosen under the ledger's lock, so its entry can name it. `CustomerPayments::openInvoices()` and `proposeFill()` list the customer's open invoices oldest due first (due date, then issue date, then number) and fill an amount into them in that order.
- **Applying credit** (`CreditApplications::apply()`): a customer's credit applied to chosen open invoices on a date, after the lock date and on or after each invoice's date. Nothing posts. The credit is drawn oldest first, across the customer's payments, credit notes and carried-in credits: by the credit's date, then the one recorded first (a payment's `recorded_at`, a credit note's `issued_at`), then a credit note before a payment, then the lower id. Each credit drawn from is its own application row naming it. Refused, as a payment's applications are, and when more is applied than the customer's credit on the date or any later date (`application_over_credit`). One row of `credit_applications` keeps the form's key.
- **Refunds** (`CustomerRefunds::pay()`): money paid back out of a customer's credit from a bank-type account. It posts "Refund to the customer, check 1302": receivables up by the amount for the customer, the bank account down (source `customer_refund`, its id, `paid`). It draws on the customer's credits oldest first, by the same rule, and `refund_draws` keeps what it drew from each, so the cash basis can tell money paid back from money applied. Refused when more than the customer's credit on its date or any later date (`refund_over_credit`).
- **Voiding a payment** (`DocumentVoids::voidPayment()`): its entry reversed in open books ("Void of payment 9 from the customer: reason"), one row of `voids` (`customer_payment`), and what it applied released on the void's date, so those invoices are owed again. Refused before the payment's date or before anything applied from it, while a write-off stands on an invoice it paid, and when taking its credit back would leave the customer's credit below zero on the void's date or any later date (`credit_below_zero`: void the refund that drew on it first).
- **Voiding a refund** (`DocumentVoids::voidRefund()`): its entry reversed in open books, one row of `voids` (`customer_refund`). From the void's date the credit it drew from is the customer's again; nothing is released and no row of `refund_draws` is written.

**Write-offs** (`app/Invoicing`; services only, no pages yet), with the same locks, request keys and refusals that write nothing:

- **Writing off an invoice** (`WriteOffs::record()`): the whole open balance of one invoice, issued or carried in, on a date, to an expense account (the account with the `bad_debts` role unless another is chosen; any expense account in the chart and not retired), with a reason. The amount is not typed: it is the invoice's open balance on the date, which must also be its open balance on every later date. It posts "Write-off of INV-1053, the customer": the expense account up, receivables down for the customer (source `write_off`, its id, `written_off`); the sales tax inside it is not taken back. One application, dated the write-off's date, closes the invoice. Refused: a date in closed books or before the books' or invoicing's start, or before the invoice's date or the last thing applied to it (`write_off_date_too_early`); an account that is not an expense account (`account_not_expense`); no reason; a void invoice; a write-off already standing; and nothing to write off on the date or any later date (`nothing_to_write_off`). While a write-off stands the invoice takes no payment, applied credit, credit note or void.
- **Undoing a write-off** (`DocumentVoids::voidWriteOff()`): a void of the write-off, with a date and a reason, once only: its entry reversed in open books, one row of `voids` (`write_off`), and its application released on the undo's date (`write-off undone`), so the invoice is owed again from that date.

**Moving in** (`app/Invoicing`; services only, no pages yet). Invoices and credits from before the invoicing start date are entered one by one; there is no CSV import of open items.

- **Carried-in invoices** (`CarriedIn::invoice()`): the customer, the number in the old books (text, up to 24 characters), the issue and due dates, both before the invoicing start date (`carried_in_not_before_start`; a date in closed books or before the books' start is allowed), and the amount still owed. A row of `invoices` of kind `carried_in`, with the copies an issued invoice keeps, no lines, no tax, no entry and no PDF. It takes payments, applied credit and a write-off, never a credit note or a void (`carried_in_item`). An old number is carried in once: the same number with the same customer, dates and amount returns the first; with anything else it is refused (`old_number_used`).
- **Carried-in credits** (`CarriedIn::credit()`): the customer, the date (before the start date), the amount and an optional note. A row of `credit_notes` of kind `carried_in`, numbered from its own sequence (`CI-0001`; `DocumentNumbers::setNext()` sets it forward like the others), with no invoice, lines, entry or PDF; drawn like any credit, oldest first. Its form's request key makes it once.
- Neither posts: the opening entry or the journal entries before the start date already hold them on receivables. Neither is changed or taken back once entered (the tables are insert-only), and there is no withdrawal: one entered by mistake is cancelled by its opposite, which posts nothing either: a carried-in credit applied to the invoice, or a carried-in invoice the credit is applied to. A write-off is not the answer: it would take from receivables an amount the ledger never held.
- **The check** (`CarriedInCheck`): on the day before the invoicing start date, for every customer, the carried-in invoices less the carried-in credits beside what receivables hold for that customer in the ledger, and the difference (receivables less what was carried in; zero when they agree).
- Every writer of `invoices` takes the `INV-` sequence's lock before it reads a key or chooses an id, and every writer of `credit_notes` the `CN-` sequence's (`Numbering::holdSequence()`), carried-in rows included, so no two writers choose the same id.

**Reading invoicing** (`app/Invoicing`; services only, no pages yet). These only read: they write no row and no file, take no lock, and take the date they report on as a parameter, never today's. Money is whole cents and days are whole numbers. Each reads a fixed number of queries whatever the number of invoices, except the actions on a customer's page (below).

- **Receivables and aging** (`Receivables::agingOn()`, an `AgingReport` with a CSV): every invoice issued or carried in on or before the date, with its open balance on that date, its days past due (the date less the due date, and 0 for one not yet due, never a minus; due today is current) and its bucket: current, 1 to 30, 31 to 60, 61 to 90 (90 days is here) and over 90. Each customer's row adds its credit as a minus in its own column, so its total is what it owes. Beside the totals are the ledger's receivables on the date and the difference, which is zero when every receivables line came through invoicing. `invoicesOn()` gives every invoice's status on a date, the first that applies: void, written off, paid, overdue, part paid, open.
- **Statements** (`Statements::for()`): a customer's balance on the day before the first date, then each document that moved it between the two dates (its line on receivables: an invoice, a credit note, a payment, a refund, a write-off, or the void or undo of one), in date and then entry order, with the balance after each, and the balance on the last date. Applying credit moves no balance, so it is not a line; the applications in the dates are listed apart. Then the invoices open on the last date with their ages, and the credit held.
- **Receipts** (`PaymentReceipts::for()`): "Payment 4", who paid, the date, the method and reference ("bank transfer Transfer 0303"), the amount, each invoice the payment paid on its own date and how much, and what it kept as credit. A void payment's receipt gives the void's date, reason and entry.
- **Statement and receipt PDFs** (`InvoicePdfs::statement()` and `receipt()`, `resources/views/invoicing/pdf/statement.blade.php` and `receipt.blade.php`) share the invoice's stylesheet. Unlike an invoice's or a credit note's, they are made each time they are asked for and never stored: no file in `documents` and no SHA-256. The footer says "Made on" and the date. A long statement runs over as many pages as it needs, with the table's heading on each page and no line split between two. A void payment's receipt says "Void" and the date at the top.
- **A customer's page** (`CustomerPage::on()`): owed (the open balances, not less credit), overdue (the part past due, and how many), credit held, the oldest due date, the open invoices, and the latest twenty invoices, payments, credit notes and refunds. Each row, and the page's New invoice, Record a payment, Apply credit and Refund credit, says whether it is allowed on the date and, when not, the refusals the service that does it would give, asked without writing. Those questions cost a few queries a row, for the rows listed only.
- **Home's sales figures** (`SalesHome::on()`): owed to you (open invoices less credits, which equals receivables), overdue and how many invoices, credits, the five most overdue invoices, longest first, and the lock date.
- **Sales tax summary** (`SalesTaxSummary::between()`, `byMonth()`): taxable, exempt and non-taxable sales and the tax, by rate, as invoices issued in the dates less credit notes dated in them less voids dated in them, and the net. A write-off leaves the tax as charged. A net below zero is kept as a number below zero, with the sentence "Net tax is below zero for these dates: (0.31)." for a page. Beside it, what the sales tax payable account moved by the invoicing documents' entries, what other entries moved it (each named), and the difference from the net tax.
- **Copy message** (`CopyMessage::forInvoice()`): the subject and text to paste into an email with an invoice's PDF: the number, the total, the due date, the invoice's note, the name of whoever issued it and the business name. Anvil sends nothing.

`php artisan anvil:documents:check` reads every issued invoice and credit note and names every fault: a stored PDF missing from `documents`, or one whose bytes no longer match the SHA-256 the document keeps; and an invoice or credit note whose line amounts or totals are not what its lines give. Carried-in invoices and credits have no PDF and are neither counted nor a fault. It prints one line per fault and then `PASS` or `FAIL`, exits 1 on a fault, and only reads. A file it names missing or changed is put back from a backup, never made again.

## What posts

The posting engine is services and one command; the ledger's pages (below, and [accounting](accounting.md)) use them and add no rule of their own. Everything below is in `app/Ledger`, `app/Journal`, `app/Opening` and `app/History`.

- **One way in.** `App\Ledger\Posting::post()` is the only thing that writes an entry. It takes the source (a type, an id and an event), the date, a memo, the kind and the lines (account, signed amount in cents, optional contact and memo). In one database transaction (the caller's, when one is open; it never commits on its own) it takes the next number, writes the entry and its lines, the entry's fingerprint and one history line.
- **What it refuses**, writing nothing, with each reason's name and a plain sentence: fewer than two lines, a line of $0.00, lines that do not add up to zero, an account not in the chart, an account retired on or before the day of posting, a contact that does not exist, a line on receivables or payables with no contact (the opening entry included), a date on or before the lock date, and a date before the books' start date for anything but the opening entry. A later version adds a rule of its own by registering it (`App\Ledger\PostingChecks`).
- **Receivables from the invoicing start date** (`App\Invoicing\ReceivablesOnlyThroughDocuments`, registered by invoicing): an entry dated on or after the invoicing start date with a line on the receivables account is refused (`journal_to_receivables`, "Receivables move only through invoices, credit notes, payments, refunds and write-offs."), unless it is an invoice's, a credit note's, a payment's, a refund's or a write-off's entry, a reversal (every void is one, and so is the reversal of a journal entry dated before the start date), or the opening entry. A journal entry is refused, and so is any other source until it is named there. Before the start date, and while none is set, entries post as before.
- **The same source event posts once.** Posting it again returns the entry already posted and takes no number, also when the unique key is what catches it.
- **Numbers** (`App\Ledger\Numbering`, public for later documents) are gapless per sequence and never reused: `J-0001` for journal entries and reversals, `OB-0001` for the opening entry. A sequence may restart each fiscal year; its numbers then carry the year (`INV-2027-0001`). The journal sequence's row is the ledger's writer lock: every posting and lock change holds it, so they happen one at a time. Never take a number from an entry sequence without posting: that is a gap, and the check names it.
- **Reversal** (`App\Ledger\Reversal`): a new entry with every line turned around, dated on or after the original and in open books, so an entry in closed books is reversed by one dated after the lock date. An entry is reversed once; asking again with the same date and memo returns the reversal already posted, and any other second reversal is refused. The opening entry cannot be reversed once its date is closed. `JournalDrafts::copyFromEntry()` copies a posted entry to a new draft, for "reverse and copy to a new draft".
- **The lock date** (`App\Ledger\Lock`): close through a month end that has passed, later than the current lock; reopen to an earlier month end, or to nothing closed, with a reason. **The year close** (`App\Ledger\YearClose`) locks the fiscal year's last day after its checklist passes: the trial balance balances, no unposted journal draft and no unissued invoice draft is dated in the year, the opening entry exists, and the ledger check passes. A plain close through a year's last day is refused: the year close does that. A plain close past the last day of a fiscal year that has not had its year close is refused too, and a year close is refused while an earlier fiscal year is open, so years close in order and none is locked without its checklist. Each change is a row of `lock_changes` and a history line; a year close's history line also keeps the entries posted, the last number, the trial balance totals and the year's net income. No closing entry is written.
- **Fiscal year:** its first month is asked at setup (January to start) and kept as `fiscal_year_start_month`; an install set up before setup asked it reads as January. The first month may change only until the first entry posts (`App\Ledger\FiscalYear::startMayChange()`).
- **History:** every posting, reversal, draft change and lock change adds one line to `activity_history` (and so does every change to an account or a contact, below); posting a draft adds two in one batch (the entry's and the draft's).
- **Gates:** `view-books`, `post-entries`, `manage-chart`, `close-books`, `manage-contacts` and `manage-sales` (invoicing's settings: customers' terms and exemptions, items, sales tax rates, numbering; invoice drafts and issuing, once their pages exist), owner-only; every page and change of the ledger names one, and anyone else gets a 403.

`php artisan anvil:ledger:check` reads the stored rows and names every fault: an entry that does not balance or has fewer than two lines or a line of zero, a ledger that does not sum to zero, a line whose date differs from its entry's, a gap or repeat in a sequence's numbers, a broken fingerprint chain, an entry dated on or before the lock date that was posted while that lock was in force, and a reversal that does not mirror its original. It prints one line per fault and then `PASS` or `FAIL`, and exits 1 on a fault. It only reads.

The fingerprint is a SHA-256 over the entry and its lines written by field name, with empty fields left out and a format version inside, chained to the previous entry's. A column a later version adds changes no earlier fingerprint. The chain is evidence, not a lock: it finds a row changed outside the app, but someone who changes an entry and then writes every later fingerprint again, in order, is not detected by it.

**The pages** (unreleased): the journal, accounts, contacts, opening balances, reports and close the books, described in [accounting](accounting.md). "Check the ledger now" in Settings › About runs the same check and keeps its result in the activity history (`ledger.checked`); the command itself still only reads. When the chart is empty, the Accounts page offers the standard chart (`App\Ledger\StarterChart`, which setup also uses) or a CSV import.

## The chart, contacts, opening balances and reports

Services, which the ledger's pages use (see [accounting](accounting.md)). Each write is one transaction and one history line, and each refusal writes nothing and names its reason with a plain sentence, in the words of the approved mockups where they give them.

- **Chart of accounts** (`App\Ledger\ChartOfAccounts`): add an account; change its code, name, subtype, role or description; retire and restore it. Codes are 3 to 6 digits and unique. The type, and whether the account counts down, cannot change once any line names the account. A role is held by one account: giving it to another moves it (two history lines in one batch), it is never simply dropped, and receivables or payables move only to an account with no lines. Retiring is refused while the account holds a role or has a balance (on the later of today and its last line's date; income and expense accounts count from that fiscal year's start).
- **Starter charts** (`App\Ledger\StarterChart`): the standard chart of 40 accounts, or only retained earnings and opening balance equity, added once to an empty chart; "import later" adds nothing.
- **Chart CSV** (`App\Ledger\ChartCsv`): the export writes every account (code, name, type, subtype, counts down, role, description, retired on). The import shows a preview first, each row ready, already there or refused with its reasons, writing nothing; then it adds every ready row in one transaction, or nothing at all while any row is refused. It never changes an account that exists, and importing the same file again adds nothing. An exported chart imported into an empty install is the same chart.
- **Contacts** (`App\Contacts\Contacts`): add, change, retire and restore a customer, a vendor or both (neither is refused), with an optional email, phone, address and note.
- **Opening balances** (`App\Opening\OpeningBalances`, `App\Opening\OpeningCsv`): the lines' two totals and their difference, and the line for opening balance equity that would close it, which is added only when asked; one opening entry, corrected (reversed and entered again) only while its date is open; a trial-balance CSV (account by code or name, debit, credit, contact, memo) read with a preview, every row matched or refused before anything posts.
- **Reports** (`App\Ledger\Reports`): the trial balance, the general ledger with running balances, the balance sheet, the income statement, the journal, and receivables and payables by contact, for any date or period, closed years and dates before the books start included. Each returns its figures as `Money`, worked out from the lines every time, and gives a CSV (UTF-8, plain numbers with no currency symbol, text that a spreadsheet would run as a formula started with an apostrophe). Retained earnings are worked out (what is posted to the retained earnings account plus every earlier fiscal year's net income); no closing entry is written.

A test posts the sample year through these services and compares every report the hand-worked figures give (4,177 figures: the trial balance and the balance sheet on 14 dates, 18 income statements, the general ledger of every account for 2026 and for January 2027, receivables and payables by contact, and the accounting equation on each of 396 days) to the cent.

## Running the tests on each database

The test suite runs on SQLite in memory by default. Set `ANVIL_TEST_DB` in the shell (not in `.env`) to choose another engine:

| Variable | Meaning |
|---|---|
| `ANVIL_TEST_DB` | `sqlite` (the default), `mysql` or `mariadb` |
| `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` | Required for `mysql` and `mariadb` |
| `DB_PORT`, `DB_PASSWORD` | Optional |
| `ANVIL_TEST_DB_ALLOW_WIPE` | Set to `1` to allow tests to empty a database whose name does not contain `test` |

If a required value is missing, every test is skipped with a message that names what to set. A skipped run is not a pass.

Tests that need a migrated database use the trait `Tests\Concerns\RunsOnEngines`. It runs `migrate:fresh` before each test, which **drops every table** in `DB_DATABASE` on MySQL and MariaDB. For that reason it refuses to run unless the database name contains `test` or `ANVIL_TEST_DB_ALLOW_WIPE=1` is set. Use a database that exists only for testing. The same trait has helpers that skip a test on SQLite when it needs MySQL or MariaDB.

The ledger's stress test (`tests/Feature/Ledger/LedgerStressTest.php`) makes random books from eight fixed seeds, 160 steps each. Two shell variables make it longer, for a nightly run: `ANVIL_STRESS_SEEDS` (a comma-separated list of seeds that replaces the fixed list) and `ANVIL_STRESS_STEPS` (steps for each seed). A failure prints its seed, so `ANVIL_STRESS_SEEDS=<seed>` runs it again.

`scripts/ci-local.ps1` and `scripts/ci-local.sh` run the suite on SQLite, and on MySQL and MariaDB when you set `ANVIL_CI_MYSQL_*` and `ANVIL_CI_MARIADB_*` variables. See [the local CI scripts](../scripts/README.md#local-ci-scripts).

## See also

[Shared hosting](install/shared-hosting.md), [backup and restore](backup-restore.md), [architecture](architecture.md).
