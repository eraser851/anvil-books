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
| Keeping the key file that opened the backup as the restored install's own backup key (`--keep-key`, and a box on the restore page) | Built, off unless asked for, a key file only. See [keeping the key after a restore](#keeping-the-key-file-after-a-restore) |
| A daily backup in Laravel's scheduler, and a record of every run | Built. Something has to run the scheduler: see [scheduling](#scheduling) |
| The desktop app's own scheduler (`php artisan anvil:scheduler`), started beside its server | Built, in PHP and tested; the launcher templates that start it have not run in a desktop trial. See [the desktop app's own scheduler](#the-desktop-apps-own-scheduler) |
| Making up a daily backup that a switched-off computer missed (`php artisan anvil:backup:catch-up`) | Built: an hourly check in the scheduler, and, as a fallback, a check each time the desktop app starts (in its templates, which are untried). See [a missed backup](#a-missed-backup-the-catch-up-check) |
| Deleting old backups: keep so many days, weeks and months (`php artisan anvil:backup:prune`) | Built |
| Saving a copy of the key file: a one-time download right after it is made, or with your password, and a reminder until you say a copy is saved | Built. See [saving a copy of the key](#saving-a-copy-of-the-key) |
| Export, in the app (Settings > Export) and on the command line (`php artisan anvil:export`) | Built |
| Import, on the setup pages (instead of making an owner) and on the command line (`php artisan anvil:import`) | Built |
| Restoring on the setup pages (instead of making an owner), for a computer with no command line | Built. See [restoring on the setup pages](#restoring-on-the-setup-pages) |
| Restoring from the browser on an install you can sign in to | Never, by design: a restore goes into an install that holds no data |
| Copying backups to another place by itself | Not built: see [copying backups away](#copying-backups-away-from-this-computer) |
| A practice restore on the desktop app | Planned with the desktop app. The setup pages' restore is what it will use |
| Issued invoices' and credit notes' PDFs in a backup or export (the `documents` store) | Built. See [checking the documents after a restore](#checking-the-documents-after-a-restore) |
| Receipts in a backup or export (the `receipts` store) | Built. See [checking the documents after a restore](#checking-the-documents-after-a-restore). They are added on New expense's last step and on a document's own page: see [receipts](expenses.md#receipts) |
| Secrets an application keeps, carried sealed inside its backups and never in an export | Built in the shared platform. Books keeps none. See [application secrets in a backup](#application-secrets-in-a-backup) |

A backup and an export hold the same things (see [what an export holds](#what-an-export-holds)); a backup is that export sealed with encryption. Both go between **the same version** only. A restore, like an import, refuses a file made by a different version instead of guessing. Upgrading to a newer version (see [upgrading](upgrade.md)) is a separate job.

## Backups

### Making a backup

- **In the app.** Signed in as the owner (the first account), open Settings > Backups and choose "Back up now". It is limited to three a minute for each signed-in person. Making a backup can take a moment on a big install; leave the page open. If the web host cuts long requests short, make backups with the command or the scheduler instead.
- **On the command line.** `php artisan anvil:backup`. It says what it made and where. `--no-prune` leaves old backups alone this time.
- **Every day.** The scheduler makes one at the time you choose: see [scheduling](#scheduling). If the computer was switched off then, the [catch-up check](#a-missed-backup-the-catch-up-check) makes it up later.

A backup is made in this order, and a failure at any step leaves nothing under a real name:

1. The install is exported to an archive, by the same code as "Export" (one database transaction, so the tables agree with each other). The archive is the whole install in the clear, so it is made in the private `tmp` folder of the [data folder](configuration.md#the-data-folder), never in the backups folder.
2. The archive is sealed into a backup file, which has a temporary name in the backups folder and holds only sealed bytes. See [how it is protected](#the-backup-file-format-version-1).
3. The backup is opened again with the key and **every checksum in it is checked**, exactly as `anvil:backup:verify` does. A backup that could not be restored is never kept.
4. It is renamed to its real name, `anvil-books-backup-20261022-023000.anvilbak` (the time is UTC; a second backup in the same second gets `-2`), and the run is recorded.
5. Only after a good backup that the schedule, the catch-up check or the command made, old backups are deleted by the [retention](#keeping-the-right-number-retention) rules. **"Back up now" on the page never deletes anything itself**, so a backup you make before a risky change is still there right afterwards. The next scheduled or command backup applies the rules to it like any other, and they keep only the newest backup of each day, so copy a backup you want to keep for good somewhere else.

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

**Keep a copy of the key somewhere else.** Copy the key file (it is plain text, so it can go into a password manager) or write the passphrase down, and keep that in a place other than the computer it protects. Without the key, no one can open a backup, including you and including the project. There is no recovery. A key that is kept only on this computer, beside the backups, protects the backups only from someone who gets the backups alone (a copy in cloud storage, say); it does nothing for the day the computer is lost, and anyone who copies the whole folder or the whole disk gets both. The app helps you keep the copy: see the next section.

#### Saving a copy of the key

When the key file is made (by "Create a key file" on Settings > Backups, or by `php artisan anvil:backup:key`), the app asks you to save a copy and says plainly what is at stake: **backups cannot be opened without the key, and a key kept only beside the backups protects them only from someone who has the backups alone.**

- **Where.** On Settings > Backups, in the key section: "Download a copy of the key file". The copy is the key file itself, a few lines of text, sent to your browser as a download (`anvil-books-backup.key`). **It is never shown on a page.**
- **When it is allowed.** Only for the owner, and only for the key file the app made (`backup.key` in the data folder). A passphrase, or a key file that the environment names, is yours: the app never reads it back to you. A copy is sent only
  - **once, right after the key file was made on the page**, to the same signed-in session, within a quarter of an hour (a key made by the command gives no free copy, because there is no browser session to give it to), or
  - **when you type your account password** with the request. A wrong password sends nothing, and five wrong passwords in 15 minutes lock further tries for up to 15 minutes.
- **Limits.** Five requests a minute for each signed-in person, on top of the wrong-password lock. Everyone but the owner gets a 403.
- **Written down, without the key.** Each copy sent, and each refusal for a wrong password, is noted in the application log (`storage/logs/laravel.log` in the app's storage folder, which on the desktop is inside the data folder; unless you changed logging) with the account number and how it was allowed, never the key and never a password. The app has no audit trail yet; when it does, this is one of the events that goes into it. The data folder's `backup-key.json` counts the copies and says when the last was sent.
- **The reminder.** Until you say a copy is saved, the home page shows the owner "Save a copy of your backup key", and the Backups page shows "I have saved a copy". On a new install that has **no key at all**, the home page says "Backups are not set up yet", because without a key no backup is made (and the desktop app has no terminal to tell you that). Choosing "I have saved a copy" ends the reminder; making a new key file starts it again. That is the first-run reminder the desktop app shows. It is a notice, not a block: nothing stops working while it is there.
- **What it cannot know.** The app cannot tell whether the copy went somewhere safe, so it asks you. Do not keep the copy on the same computer, beside the backups, or in the folder that is synced with them.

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
4. Restore it: `php artisan anvil:backup:restore path/to/backup.anvilbak --key-file=path/to/backup.key`. For a passphrase, use `--passphrase-file=path/to/file`, or leave the option out and type it when asked. To go on making backups with the same key file, add `--keep-key` (see [keeping the key file after a restore](#keeping-the-key-file-after-a-restore)).
5. Sign in with an account from the install the backup came from. The password hashes came with the rows.

<a id="after-a-restore-the-password-is-the-old-one"></a>**After a restore the password is the old one:** the one the account had when the backup was made. If nobody remembers it, reset it as any forgotten password: on the desktop app from the menu ("Anvil Books: reset my password"), on a server with `php artisan anvil:password:reset` (see [passwords](security-model.md#when-it-is-forgotten)). A backup carries no right to reset a password and no notice about one.

The backup is opened and checked completely first. Then it is imported by the same code as `anvil:import`, so **every refusal of an import applies** (see [what an import refuses](#what-an-import-refuses)), and so does everything it does and how it behaves afterwards (see [what an import does](#what-an-import-does)). A restore also refuses, and changes nothing:

- a file that is not a backup, or is cut short, or has bytes added, or whose checksum does not match;
- a backup whose header was changed in any way, even a change that leaves it looking right;
- a passphrase or key file that is not the one that sealed it (the message does not say which of the two is wrong, and never repeats what you gave);
- a backup made by **another product**, or by **a different version** (which is read from the header, so it is refused before the key is tried);
- a backup whose header and archive disagree about where they came from;
- an install whose database does not have the same layout, or that already holds a row in any table the backup carries ("never into a database with rows");
- a settings file in the data folder that cannot be read, because it may hold the only copy of the database password.

A refused or failed restore changes no row, no file, and not the "installed" marker, and leaves no decrypted archive behind.

#### Checking the ledger after a restore

A restore checks the backup file, not the books inside it. After a restore (or an import), check the ledger before you post anything:

- **On the command line:** `php artisan anvil:ledger:check`. It reads every posted entry and line and changes nothing.
- **In the app:** sign in as the owner and choose **Check the ledger now** in Settings › About. The page keeps the result, and the reports show it; Home puts it under To do when it found a problem.

The check works out every entry's fingerprint again and compares the chain, checks that every entry balances and has at least two lines and no line of zero, that the whole ledger adds up to zero, that each line carries its entry's date, that the numbers have no gap and no repeat, that nothing was posted into closed books, and that every reversal mirrors its original.

- **A pass** on the command line is one line that starts with `PASS:` and gives the entries and lines it checked; it exits 0. In the app, About says "The ledger check passed." and shows the entries checked and the whole ledger's debits and credits, which are equal.
- **A fault** is one line for each problem, `FAULT (chain_broken): J-0042 does not match its fingerprint: the entry, its lines or the entry before it changed after it was posted.` for example, then a line that starts with `FAIL:`; it exits 1. In the app, About says "The ledger check found a problem." and lists each fault, and every report names it at the top.

**On a fault, stop and post nothing.** A fault means the rows in the database are not the rows the app wrote. A backup file cannot be changed without the restore refusing it, so the change was made before the backup was: something outside the app (a database tool, a stray query) changed the books it was made from. Then:

1. Keep the restored install as it is, and keep the backup file. Do not reverse or correct entries to make the check pass: that would hide the change.
2. Restore an earlier backup into another new install of the same version and check its ledger. The newest backup whose check passes is the one to use.
3. If no backup passes, compare the faulted entries with your own records (statements, receipts, printed reports), and ask your accountant how to correct the books. A corrected ledger is made by new entries, never by editing rows.

The ledger's own tables are in every backup and export like any other table. A test backs up and restores, and exports and imports, a whole sample year and compares every ledger row; it has passed on SQLite, and on MySQL and MariaDB in CI.

#### Checking the documents after a restore

Every issued invoice and credit note has its PDF stored once, when it is issued, in the `documents` store of the data folder, and keeps that file's SHA-256 (see [the stored PDF](invoicing.md#the-stored-pdf)). The PDFs are part of every backup and every export, like the tables: a backup restored, or an export imported, puts back the same files under the same names, each checked against its SHA-256 as it is written. Nothing is made again on the way.

After a restore (or an import), run **both** checks before you issue, receive or void anything:

```
php artisan anvil:ledger:check
php artisan anvil:documents:check
```

**In the app**, sign in as the owner and open Settings › About. "Checks of your books" has a button for each: **Check the ledger now**, and **Check stored documents and files**, which checks what the second command does. It changes nothing but the activity history, which keeps the result. The page names each problem in plain words, such as "INV-1062: its stored PDF has changed since it was issued.", and links to the document. When there are more than 50 problems it lists 50, with at least one of every kind, and says how many more there are. The command lists them all.

**Use the command when there are many files.** The button reads every stored file while the page waits. On a made-up set of 10,000 invoices and 3,000 receipts (1.8 GB, on one Windows computer with SQLite) it took 69 seconds the first time and about 9 seconds when the computer still had the files in memory, and used less than 80 MB of memory. Many web servers stop waiting after 30 to 60 seconds and show an error of their own. The check is not meant to stop then: open About again a few minutes later to see its result. If the date there has not changed, the server stopped it, and the command is the way to run it.

Receipts kept with expenses and transfers are stored the same way in the `receipts` store and travel the same way.

The check reads every issued invoice and credit note and every receipt, and changes nothing. It checks that each invoice's and credit note's stored PDF is in the store and matches the SHA-256 the document keeps, and that its totals are what its lines add up to; and that each receipt's stored file is there and matches the SHA-256 the receipt keeps. It has a part for vendor bills too: that what each is worth, what was applied to it and its entry agree. It says nothing while there is no payables start date and no bill (see [bills' tables](databases.md#bills-tables)). And it has a part for schedules: that each answer of a due date names a document that is there, and that no date is answered twice. It says nothing while there is no schedule (see [schedules' tables](databases.md#schedules-tables)). And it has a part for estimates, with their figures, their numbers, their stored PDFs, the answers and replacements, and the lines copied to invoices, which says nothing while there is none (see [estimates' tables](databases.md#estimates-tables)).

- **A pass** is one line, starting with `PASS:` and naming how many invoices and credit notes it checked; when there are receipts, a second line starting with `PASS:` names how many. It exits 0.
- **A fault** is one line for each problem, then a line starting with `FAIL:`; it exits 1. Invoices and receipts each have their own `PASS:` or `FAIL:` line, so read both, or the exit code. The faults are:
  - `FAULT (pdf_missing): INV-1045: its stored PDF is missing from the documents store.`
  - `FAULT (pdf_changed): INV-1045: its stored PDF no longer matches the SHA-256 the document keeps.`
  - `FAULT (totals_differ): INV-1045: its totals are not what its lines add up to.`
  - `FAULT (line_amount_differs): INV-1045: line 2's amount is not its quantity times its unit price.`
  - `FAULT (receipt_missing): Receipt 3, parts.pdf, of Expense 14: its stored file is missing from the receipts store.`
  - `FAULT (receipt_changed): Receipt 3, parts.pdf, of Expense 14: its stored file no longer matches the SHA-256 the receipt keeps.`
- **A note,** `NOTE (unused_file)`, names a stored file that no document or receipt uses. It is not a fault: nothing is missing, and the file is left where it is.

The document's own page says the same: "The stored PDF of INV-1045 is missing or has changed.", and Download and Print are off for it. Anvil Books never makes an issued document's PDF again, because a new file would not be the one you sent.

**On a fault, stop.** A restore refuses a backup whose files do not match, so a fault after a restore means the files or rows were changed before the backup was made (or the data folder was changed since). Then:

1. Keep the install and the backup as they are. Do not void or reissue documents to make the check pass.
2. Restore an earlier backup into another new install of the same version and run both checks there. The newest backup on which both pass is the one to use.
3. A PDF alone that is missing or changed can be put back from an export: in the ZIP it is `files/documents/<sha256>`, the same name it has in the store. Copy that file, as it is, into the `documents` folder of the data folder, and run the check again. To take it from a backup, see [below](#putting-back-one-file-from-a-backup).
4. A `totals_differ` or `line_amount_differs` fault means rows were changed outside the app, as a ledger fault does: use an earlier backup, and ask your accountant if no backup passes.

A test backs up the invented sample business's three months of invoicing, restores it into a new install, and checks that every PDF is there byte for byte under the same name, that the rows are the same, and that both checks pass; another does the same with an export and an import. They pass on SQLite, and on MySQL 8.0 and MariaDB 11.8 in CI on GitHub (first on December 21, 2026).

#### Putting back one file from a backup

Anvil Books has no command or button that takes one file out of a backup, and a backup can't be opened with a ZIP program: it is encrypted. There is a longer way, which puts back the files and leaves the books as they are:

1. Keep the damaged install as it is, and choose a backup made before the file changed or went missing.
2. Make another, empty install of **the same version as the backup**, with a data folder and a database of its own, and restore the backup into it (see [restoring](#restoring-a-backup)). Never restore into the install you use: that is refused while it has books.
3. Run both checks there. If they find a problem, this backup holds the damage too: try an earlier one.
4. Copy the files in the `documents` folder of that install's data folder into the `documents` folder of your own data folder, and replace those of the same name. For a file attached to an expense, a bill or a transfer, do the same with the `receipts` folder. This is safe: a file's name is the checksum of what is in it, so a good file of that name can only be the right one. Files that are in your folder only are left alone.
5. Run **Check stored documents and files** again in your own install.
6. Delete the other install with its data folder. It holds all your books.

The desktop app keeps one install for each person who signs in to the computer, so there this needs another computer or another user account.

A test does this with a made-up backup on SQLite: an invoice's PDF is damaged, the backup is restored into an empty install, the one file is copied back, and the check passes with the books unchanged.

#### Restoring on the setup pages

A computer with no command line (the desktop app, a web host without a terminal) restores in the browser, on the setup pages, **instead of making an owner**:

1. Install the same version, open the setup (`/install`), enter the setup code, and choose the database.
2. On the "Your account" step, choose **"restore it"** (next to "import it"). That opens `/install/restore`.
3. Choose the backup file (`.anvilbak`), and either the **key file** (upload it) or the **passphrase** (type it): one of the two, whichever the backup was sealed with. If you gave a key file and want this install to go on making backups with it, tick **"Keep this key file for future backups"** (it is off until you tick it; see [keeping the key file after a restore](#keeping-the-key-file-after-a-restore)). Choose "Restore".
4. You are sent to the sign-in page, which says the books were restored. Sign in with an account from the install the backup came from. This install has **no backup key** yet (the key never travels with the backups): sign in and make one in Settings > Backups, and save a copy of it. Keep the old key as long as you keep the old backups.

It is the same restore as `php artisan anvil:backup:restore`, with every check and every refusal listed above (a backup only goes into an install of the same version whose database holds no data; a refused restore changes nothing). What is different is only the door:

- **When it opens.** Only after the setup code has been entered and the database step is done, like the import page. **It is closed for good once setup has finished**, so a finished install can never be overwritten from the browser.
- **Limits.** Six tries a minute from one network address, successful or not: every try opens and decrypts a whole backup, and a passphrase costs memory and time to turn into a key.
- **Order.** The backup is opened and every checksum checked before the database is touched. Only then is the database made ready (its tables, as when setup finishes) and the rows put in. A backup that is refused for anything wrong with the backup or the key has therefore not touched the database at all; one that is refused because of the database (a different layout, or data already there) leaves an empty database with its tables made, as a refused import does, and setup can go on the usual way.
- **Upload size.** The page shows the largest file the server accepts. That is the smaller of PHP's `upload_max_filesize` and `post_max_size` (PHP's own defaults are 2 MB and 8 MB, and a web server in front of PHP can have a limit of its own, such as nginx's `client_max_body_size`, which the page cannot see; the Windows desktop app's `php.ini` sets both much higher). A file over PHP's limit is refused with a message that names the limit, never "page expired". If you cannot raise the limit, restore with the command.
- **What is kept.** The uploaded backup is moved at once into the private `tmp` folder of the [data folder](configuration.md#the-data-folder) (never the backups folder), and **deleted when the request ends however it ends**, and at shutdown even after a fatal error. The decrypted archive is made, checked and deleted by the restore itself. The key file is read once and not kept; the passphrase is held in a value that cannot be printed or logged, is used exactly as typed (no trimming), is never put back into the page or the session, and is never written anywhere.

**A restore does not bring back** the application key (`app.key`), the setup code, the sessions (everyone signs in again), the key itself (unless you [ask for it to be kept](#keeping-the-key-file-after-a-restore)), the old backups, the run log, or a bank file that was waiting to be imported. Because the application key is another one, each bank account's next OFX or QFX file asks once more which account it is. The database settings stay those of the install you restore into.

#### Keeping the key file after a restore

A restore does not bring a key back: the key never travels with the backups, so a restored install has no backup key, makes no backups until it has one, and the owner is told so on the home page. The usual way on is to make a new key in Settings > Backups and keep the old key for the old backups. If you restored with a **key file** and want to go on with the same one, you can ask for it to be kept as this install's own backup key. Then new backups are sealed with the key you already have, and one key opens all your backups.

- **Where to ask.** On the restore page, the box **"Keep this key file for future backups"**; on the command line, `--keep-key` together with `--key-file=PATH`.
- **It is off unless asked for.** This is on purpose. A key file put on a disk is a decision for the person to make, as the app never makes a key silently (see [the key](#the-key)); someone who restores from a key kept on a USB stick may not want a copy on this disk. The cost of leaving it off is that the restored install makes no backups until its owner makes a key, which the home page says plainly.
- **A key file only, never a passphrase.** Keeping a passphrase would mean writing it out as a file in the clear, a new place for a secret that is otherwise held only for the moment it is used. The page and the command refuse the combination before anything is restored, and say how to set `ANVIL_BACKUP_PASSPHRASE` or `ANVIL_BACKUP_PASSPHRASE_FILE` yourself if you want to go on with a passphrase.
- **How it is kept.** As `backup.key` in the [data folder](configuration.md#the-data-folder), with the protections of a key the app made itself: private to its owner (mode 0600 where the platform has modes), written whole in one step, and never replacing a file. It is not a copy of the file you uploaded: the key is read, and written out again as the lines this app writes for its own keys, so a comment or a byte order mark in your file is not carried over.
- **When it cannot be done.** If this install already has a backup key (named by the environment, or a `backup.key` already in the data folder), the page leaves the box out and the command refuses `--keep-key`, before anything is restored; the key that is set stays, and nothing is changed. A request for it with a passphrase, or with no `--key-file`, is refused the same way. Nothing is restored in those cases, so you can run the restore again without the option.
- **If it fails after the restore.** The restore is done by then and stays. The sign-in page (or the command, which exits with an error) says the books were restored but the key file could not be kept, and why, and that a key can be made in Settings > Backups (or with `php artisan anvil:backup:key`).
- **It is recorded.** `backup-key.json` in the data folder notes when the key was kept (`kept_at`), and the application log notes that a key file was kept (the event `backup.key.kept`), never the key. Like a key made here, a kept key starts with no confirmed copy, so the owner is reminded to save one until they say they have: the app cannot tell whether the file you uploaded came from somewhere other than this computer.

#### Application secrets in a backup

An application on the shared platform can keep a few secrets of its own that must come back with a restore but must never be in an export: a key that its stored files are encrypted with, say. They travel in the backup, **inside its encryption**, as one more entry of the sealed archive (`data/secrets.json`), and nowhere else. **Books keeps none**, so its backups carry none and nothing on this page changes for it.

- **Making a backup.** Each secret the application registers is asked for (see [the shared platform](shared-platform.md#secrets-in-a-backup)). Those it gives go into the archive with their names, each with its checksum in the manifest, and the archive is sealed and checked like any other. An application with nothing to carry yet gives none, and its backup is the same as one without the entry.
- **Never in an export.** "Download an export" and `anvil:export` never ask for a secret, and an import refuses an archive that carries one, with the message for a format it does not know. A backup that holds secrets cannot be passed off as an export.
- **Restoring.** The entry is read only after the backup has been opened with its key and every check of the archive has passed, its checksum included. Then it must be exactly what a backup writes, and each secret must have a keeper in this install; a backup with a secret this version does not keep is refused ("This backup holds a secret of a kind ... that this version ... does not keep"), before anything changes. The secrets are handed to the application inside the restore's transaction, after every row and file is in place and before the install is marked installed. If the application cannot take one, the whole restore is undone. A restore into a new, empty install (on the command line or on the setup pages) delivers them; that is what they are for.
- **Limits.** A secret's name is a lower-case word of at most 32 letters, digits and underscores, starting with a letter. A backup carries at most 16 secrets, each of 1 to 4096 bytes, and the entry is at most 128 KiB.
- **What the check of a backup says.** `anvil:backup:verify` names no secret and shows none; the platform's verify result lists the names.
- **In the clear for a moment.** While a backup is made, checked or restored, the archive in the private `tmp` folder of the data folder holds the secrets in the clear, as it holds every row, and is deleted when the step ends (see [where backups are kept](#where-backups-are-kept)).

The archive inside such a backup is [export format version 3](#the-export-file-format-version-2). A backup without secrets is version 2, as before; a backup that holds secrets is refused by an older version of the application, by that number, instead of being restored without them.

**Practice a restore before you need one.** On a spare computer, or a spare folder and database: install the same version, run `anvil:backup:verify` on a recent backup, then `anvil:backup:restore`, sign in, and look at the books. You are checking three things: that you have the key, that you know the steps, and that the backup holds what you expect. Do it once now, and again after you change the key or move to a new version.

### Keeping the right number (retention)

Backups pile up. After each good backup made by the schedule, the catch-up check or `php artisan anvil:backup` (not by "Back up now" on the page), the app deletes old ones by three rules, each "keep the newest backup of each of the last N periods that have a backup":

| Rule | Setting | Default |
|---|---|---|
| Days | `ANVIL_BACKUP_KEEP_DAILY` | 7 |
| Weeks (ISO weeks, Monday first) | `ANVIL_BACKUP_KEEP_WEEKLY` | 4 |
| Months | `ANVIL_BACKUP_KEEP_MONTHLY` | 12 |

A backup kept by any rule is kept. Days, weeks and months are counted in UTC from the time in the file's name. A period with no backup does not count, so a week away from the computer does not push older backups out. Two or more backups in one day leave only the newest of that day, once the next scheduled or command backup has cleaned up.

**The newest backup is always kept, whatever the numbers say** (all three can be 0), and so is the newest one the run log records as made. **So is the backup made just before the last update** (run log trigger "update"; the Backups page shows it as "Before an update"), for as long as the run log remembers it (its last 60 runs): a backup can be restored only by the version that made it, so that one is the way back to the version you had before (see [updates](updates.md#going-back-to-the-version-before)). An update never deletes old backups itself. A failed backup deletes nothing. Only files named exactly like this product's backups are looked at.

`php artisan anvil:backup:prune --dry-run` lists every backup with "keep" and the reasons, or "delete", and changes nothing. Without `--dry-run` it deletes. `ANVIL_BACKUP_PRUNE=false` stops the automatic clean-up after a backup.

### Scheduling

The backup is in Laravel's scheduler: `php artisan anvil:backup --scheduled`, every day at `ANVIL_BACKUP_TIME` (`HH:MM` on a 24-hour clock, default `02:30`) in `ANVIL_BACKUP_TIMEZONE` (default: the install's own time zone, set at setup and in Settings > General; UTC until one is chosen). So 02:30 is half past two at night where you are, unless you name another clock for the backups. The sidebar's backup line and the times on the Backups page are always on the install's own clock. A time that is not valid falls back to 02:30, so a typo never switches backups off. `ANVIL_BACKUP_SCHEDULE=false` switches the daily backup off.

The scheduler only decides *when*. Something has to run it:

- **On a server or web host:** one cron line that runs every minute (the host's control panel has a place for it):

  ```
  * * * * * cd /path/to/anvil-books && php artisan schedule:run >> /dev/null 2>&1
  ```

- **On the desktop app:** the app runs the scheduler for you while it is open: see [the desktop app's own scheduler](#the-desktop-apps-own-scheduler). It is built and tested in PHP, and the desktop trial on GitHub has seen it make the daily backup on Windows and Linux.

#### The desktop app's own scheduler

A computer with a desktop app has no cron, so the app starts its own: `php artisan anvil:scheduler`, which the Windows launcher and the Linux runner start beside the server (detached, in the background) as soon as the server answers. Once a minute, on the minute, it runs Laravel's scheduler (`schedule:run`, a separate process each time, as `schedule:work` does), which makes the daily backup and runs the hourly catch-up check. In more detail:

- **Never two at once.** It takes a file lock (`scheduler.lock` in the data folder), which the system lets go of when the process ends however it ends. A second one finds the lock held, says so in its log, and ends; a launcher can therefore start one at every start without looking first.
- **It stops with the app.** It is given the server's port and watches for the server to answer: it waits for it to come up (the Linux runner starts it before the server), and ends after three looks in a row, five seconds apart, with no answer. So a server that is closed, ended in the task manager or crashed does not leave a scheduler running behind it. The Windows launcher's `-Stop` also asks it to stop: it makes `scheduler.stop` in the data folder, which the scheduler sees within a second, waits up to 30 seconds, and ends the process only if it does not stop (after checking it is the scheduler of this install). Under systemd the scheduler is in the service's control group, so stopping the service stops it too.
- **A run in progress is given time.** If a stop is asked for while a run is going on (a backup), the run is given 20 seconds to finish and is then ended. An ended backup is safe: nothing is put under a real name until it is complete, and the next backup sweeps up what was left.
- **It does not run the minute it starts in**, as `schedule:work` does not, so starting it twice in a minute never runs a task twice. A computer that was asleep for an hour runs the schedule once when it wakes, not sixty times; what the sleep made it miss is the [catch-up check](#a-missed-backup-the-catch-up-check)'s job.
- **It says what it does,** in `logs/scheduler.log` in the data folder (one line when it starts and when it stops and why, and what the schedule printed when it printed anything or failed; a quiet minute writes nothing; moved aside at 1 MB, one old file kept; a problem that repeats every minute is written once an hour). `scheduler.json` holds its process number, when it started, when it last ran the schedule and the exit code; it is removed when the scheduler ends cleanly. Neither holds a secret.
- **It runs from the start,** before setup has finished: a scheduled backup before setup is not a failure, it makes nothing, and the first backup is made once setup has finished and a key is set.
- **The scheduled commands need a PHP to run.** `schedule:run` starts each scheduled command as `<php> artisan <command>`. On Windows that is the folder's own `php.exe`. The single Linux program has no `php` to find, so the runner makes a one-line script, `bin/php` in the data folder, that runs the program's `php-cli`, and points `PHP_BINARY` (which Laravel reads to find PHP) at it for the scheduler; `artisan.php` tells Laravel its own name, so the commands are started as `artisan.php`. This has been run on a PC with PHP's own binary only; the desktop trial is where the Linux program's version of it is first tried.
- **The start-up check stays** as a fallback (see below): if the scheduler is not running for any reason, a desktop still gets a backup each time it starts after the daily time.
- **Not for a web host.** There, one cron line runs `schedule:run`, as above.

#### A missed backup: the catch-up check

A computer that is switched off at the daily time makes no backup then. So there is a second, cheap check, `php artisan anvil:backup:catch-up`, that makes the missed backup when the computer is on again. It is run **every hour by the scheduler** (half an hour away from the daily time, so the two never start together) and **once each time the desktop app starts**. It can be run as often as you like, because it does nothing unless all of these are true, checked in this order:

1. the daily backup and the catch-up are both switched on (`ANVIL_BACKUP_SCHEDULE` and `ANVIL_BACKUP_CATCH_UP`);
2. a backup key is set (without one the daily run already records the failure, and the check stays quiet instead of filling the run log every hour);
3. **today's backup time has passed** (in `ANVIL_BACKUP_TIMEZONE`, or else the install's own time zone);
4. **there is no backup from the last 24 hours** in the backups folder (`ANVIL_BACKUP_CATCH_UP_HOURS`), whoever made it: the schedule, "Back up now" or a command;
5. no catch-up has been tried since today's backup time. **A failed catch-up counts as tried**, so a broken setup (an unplugged drive, say) is not retried every hour and does not fill the run log; the next day's time starts a new day of trying. A failed *daily* run does not count, so it gets one catch-up retry.

When it makes a backup it is a real one: exported, sealed, opened again and checked, then the old ones are cleaned up by [retention](#keeping-the-right-number-retention) like after a scheduled one. It is recorded in the run log with the trigger **"Catch-up"** (the Backups page shows it as started by the catch-up check). **Two backups never run at once**: the check takes the same lock as every backup and decides again once it holds it, so two checks that start together make one backup, and a check that finds a backup or restore running ends quietly and records nothing.

- **A server keeps one backup a day.** With cron running the scheduler, the daily backup at 02:30 is always less than 24 hours old when the hourly check looks, so the check never makes a second one. If the host's cron stops for a day, the check makes the missed backup the first hour it runs again.
- **A desktop that is off at night** gets its backup when it is switched on and the app starts: a few seconds after start, in the background, if it is after the daily time and there is no backup from the last 24 hours (that is the start-up check, which the launchers keep as a fallback; the desktop's own scheduler, once it is running, would also catch it at the next hourly check). If it is before the daily time, nothing is made yet.
- **Before the daily time, nothing is made up**, even if the last backup is old: the daily backup is still to come. A computer that is switched on at 01:00 after a week off gets its backup at 02:30 if the scheduler is running, and otherwise at the next start or hourly check after 02:30.
- **The daily time that never happened.** On the day a clock change skips the daily time (02:30 in a time zone that jumps from 02:00 to 03:00), the scheduler makes no backup, and the check treats the time as 03:30 and makes it.
- **Setting.** `ANVIL_BACKUP_CATCH_UP_HOURS` is how old the newest backup may be, in whole hours from 1 to 8760 (a value that is not one is 24, so a typo cannot switch the check off or make a backup every hour). **Below 24 on a server means more than one backup a day**; that is what you asked for. `php artisan anvil:backup:catch-up --check` says whether a backup is due, and why, and makes nothing.

Every run, scheduled or not, is recorded in `backup-runs.json` in the data folder: when, how it was started (the schedule, "Back up now", a command, the catch-up check, or an update just before it put a new version in place), the file and its size, whether it was checked, and for a failure the reason in plain words. The record is a file and not a database table on purpose: a table would be backed up and restored with the books, and the record would be lost together with a database that is the very thing being recovered. It keeps the last 60 runs and never holds a key or the text of a database error. The Backups page shows the last run and the latest runs; a scheduled run that failed shows there as failed, and `anvil:backup --scheduled` exits with an error when the backup fails, so anything that watches the scheduler for failures sees it.

A run that is killed (a web request cut short by the host) records nothing; its temporary files are deleted by the next backup.

### The Backups page

Settings > Backups is for **the owner only**: the first account, which is the one setup makes. Everyone else is told they may not use it (403). When roles arrive, this is the one place that changes. It shows:

- the last backup and how it went, the schedule and what is kept;
- **where the key comes from and whether it can be used** (a key file at this path, or "set in the environment"), never the key itself, with a button to make a key file when there is none;
- "Back up now";
- **a copy of the key file** (see [saving a copy of the key](#saving-a-copy-of-the-key)): a download that asks for your password, or is free once right after the key file is made, with "I have saved a copy" to end the reminder;
- the backups in the folder, with their size and date, and **Download** for each. A download is a form post, is limited to six a minute for each signed-in person, sends the file as it is (it is encrypted already), and serves only a name that the folder lists. A name that climbs out of the folder, or names any other file, is refused;
- how to restore (on a new install, from its setup pages), and the latest runs and failures;
- folded at the end under "On a server": which setting holds the passphrase or names the key, the settings that switch the daily backup and the catch-up check, and the commands that back up and restore.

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

**The payload** is the export archive (a ZIP; see [the export file format](#the-export-file-format-version-2)) sealed with `crypto_secretstream_xchacha20poly1305` under the data key. It starts with the stream's 24-byte header. Then come blocks of 65536 bytes of the archive, each 17 bytes longer when sealed, except the last, which is shorter or equal and is tagged FINAL; every block before it is tagged MESSAGE. The first block carries the text `anvil-backup/1/payload` as associated data. Each block is authenticated, their order is authenticated, and the last one is marked, so a changed, swapped, repeated, dropped or cut-short block, and bytes after the end, are all refused. An empty archive is one 17-byte block.

**How a file is trusted.** Nothing in a backup is trusted until the key has opened it. A reader checks, in order: the magic; the length; every header field (kind, limits, no fields it does not know; a memory cost above 1 GiB or a time cost above 16 passes is refused so a file cannot be made to exhaust a computer); the file's size against the header; the product and the version, against this install; the SHA-256 of the sealed bytes; the key against the identifier; the wrapped key; every sealed block; and last the archive inside, with all the checks an import makes. The messages name what was checked and never repeat what the file said, apart from a plain label of at most 64 letters, digits and `. + _ -`.

**What the checksum does and does not do.** The SHA-256 in the header is not a signature: someone who can edit the file can edit it. It finds damage without the key. What stops someone who can edit the file is the encryption: they cannot change the header or a block without the key, because the wrapped key and every block are authenticated. They *can* delete a backup, or put back an older genuine backup in place of a newer one; a backup of the old books is a valid backup. Keep the backups where only you can write.

## Exports and imports

An export is a copy in plain files that you can open and read, and an import brings it into another install. Unlike a backup, **an export is not encrypted**.

## Making an export

- **In the app.** Signed in as the owner, open Settings > Export and choose "Download an export". The file is made on the server and sent to your browser. Only the owner may use this page (an export holds every account's password hash): anyone else who is signed in does not see it in the sidebar and gets a 403. It is limited to six downloads a minute.
- **On the command line.** `php artisan anvil:export` writes a new file named like `anvil-books-export-20261020-125900.zip` (the time is UTC) into the `exports` folder of the [data folder](configuration.md#the-data-folder) and says where it is. `--output=path/to/file.zip` writes the file you name instead. It never replaces a file that already exists.
- **Rules that always hold.** An export is never written inside `public/`, where the web server hands files out, whatever path you give. The file is private to its owner (mode 0600, on systems that support file modes). It is built under a temporary name and given its real name only when it is whole, so a failed export leaves nothing under its name. The leftovers of an export that died half-way (hidden files starting with `.anvil-export-`) are deleted by the next export once they are an hour old.
- **What it needs.** Setup must have finished, and PHP needs its zip extension. A settings file that cannot be read stops the export, because leaving it out would make a copy that quietly lacks it.

### Treat the file like a secret

**An export holds the password hashes of every account, and all of your business data.** A password hash is not the password, but anyone who has the file can try to guess the passwords on their own computer, and the business data is readable as it is. Keep the file private. Do not send it by email or leave it in a shared or public folder, and delete the copies you no longer need. The page in the app says the same.

### What an export holds

- **Every table the migrations create.** They are found by looking at the live database, not from a list, so a table that a later version adds travels with no change to the export. Rows are in primary key order. All the tables are read inside one database transaction, so they agree with each other even while people are working.
- **The accounts, password hashes included.** This is deliberate: you move your own install and must be able to sign in afterwards.
- **From the data folder:** `settings.json` *without its database section*, `branding.json` (the accent color) and the logo, when they exist.
- **Stored files,** when the product keeps any (see [stored files](#stored-files)). Books keeps two stores: `documents`, the PDF of every issued invoice and credit note, and `receipts`, the files kept with expenses, refunds, sales tax payments and transfers.
- **Never the database password** or any other database setting. The install that imports keeps its own.

Some tables are left out on purpose, because they hold the state of one running install and moving them would do harm or nothing:

| Table | Why it is left out |
|---|---|
| `sessions` | A browser session belongs to one browser on one server. Moved, it would only sign people out of a place they are no longer using. |
| `cache`, `cache_locks` | A cache holds copies that the application rebuilds by itself. Locks protect work that is running right now on one server. |
| `jobs`, `job_batches`, `failed_jobs` | Queued work belongs to the install that queued it. Moved, the same job could run twice. |
| `password_reset_tokens` | The right to reset a forgotten password is a short-lived secret for one install. |
| `migrations` | Laravel's log of which migrations ran. The manifest records their names, and the install that imports keeps its own log. |
| `anvil_schema_fingerprint` | The history of one database's layout. Each database keeps its own. |

A column the database works out by itself (a generated column) is left out too, because the database refuses a value written into it and computes it again.

## The export file format (version 2)

An export is one ZIP file. Inside it:

```
manifest.json            what this export is, and a SHA-256 of every other file
tables/<table>.jsonl     the rows of one table, one JSON object per line
data/settings.json       settings, without the database section (when there are any)
data/branding.json       the accent color (when one is set)
data/branding/logo.png   the logo (when one is uploaded)
files/<store>/<sha256>   a stored file, named by the SHA-256 of its bytes (when the product keeps any)
data/secrets.json        only inside a backup, and only when the application keeps secrets (version 3)
```

**Version 2** added the stored files. An import reads version 1 and version 2, so an export or a backup made before the change still imports and restores. An install that keeps no stored files writes exactly what version 1 wrote, apart from the number. An older install refuses a version 2 export, as it refuses any version it does not know.

**Version 3** is version 2 with `data/secrets.json`, the application's [secrets](#application-secrets-in-a-backup), and is only ever found sealed inside a backup. The entry is one line of JSON: each secret's name and its bytes in base64, names in byte order, and a line break (`{"vault_key":"q2Fb...="}`). A version 3 archive always holds the entry and a version 1 or 2 archive never does; anything else is damaged. A restore reads versions 1, 2 and 3; an import reads 1 and 2 only. Every export, and every backup with no secret in it, is still version 2.

### The manifest

`manifest.json` is a JSON object with these fields:

| Field | Meaning |
|---|---|
| `format` | Always `anvil-export`. |
| `format_version` | The layout version, a whole number. It is `2` (`3` inside a backup that holds [secrets](#application-secrets-in-a-backup)). It changes only when this page's layout changes, and an import reads only the versions it knows (`1` and `2`). |
| `product` | The product key of the install that made the file, such as `books`. |
| `app_version` | That install's version, or `null` while the application has no version setting. |
| `schema_fingerprint` | The [schema fingerprint](databases.md#schema-fingerprint) of the database the rows were read from: 64 hexadecimal digits. |
| `schema_format` | The version of the fingerprint's rules. For the record. |
| `database_driver` | `sqlite`, `mysql` or `mariadb`: the engine the file came from. For the record; an export can be imported into any of the three. |
| `created_at` | When it was made, in UTC, like `2026-10-20T12:00:00Z`. |
| `migrations` | The names of the migrations that had run, sorted. |
| `tables` | One entry per table, in the order an import fills them (a table comes after every table its foreign keys point to; tables that do not depend on each other are in name order). Each entry has `name`, `rows` (how many rows its file holds), `columns` (the order of the values in each row), `binary_columns` (see below) and `file`. |
| `files` | The SHA-256 of every file in the ZIP except the manifest and the stored files, by its path in the ZIP: 64 lower-case hexadecimal digits each. |
| `stored_files` | Only when the product keeps stored files (version 2): for each store, by its name, the SHA-256 of each of its files, sorted, each once. A store with no files has an empty list. Each file is in the ZIP at `files/<store>/<sha256>`, so its name is its checksum. |

An abbreviated example:

```json
{
    "format": "anvil-export",
    "format_version": 2,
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

- `data/settings.json` has the same fields as the install's own `settings.json` (see [configuration](configuration.md#the-data-folder)) except `database`, which is never exported: the business name, address, phone and email, and the chart-of-accounts choice.
- `data/branding.json` holds only `accent`, written the way the app writes it.
- `data/branding/logo.png` is the logo exactly as the app keeps it: a PNG of at most 1024 pixels on its longest side.

### Stored files

A product can keep files besides its tables: receipts attached to a transaction, say. The shared platform keeps them in **stores**: a store is a folder of the [data folder](configuration.md#the-data-folder) with the store's name (`attachments/`, for example), and each file in it is named by the SHA-256 of its bytes, so the same bytes are stored once and a file's name is its own checksum. The product registers its stores (see [the shared platform](shared-platform.md#stored-files)), each with the largest new file it takes. **That limit is for new files only:** a file already in a store always goes into a backup, and a backup or an export always puts back the files it holds, so lowering a limit later never refuses an older backup.

- **An export and a backup carry every file of every store** (only names that are a checksum; anything else in the folder stays behind), as `files/<store>/<sha256>`, stored in the ZIP as they are (they are mostly compressed already). The rows are read first, so every row read has its file.
- **Each file is checked before it goes in:** a file whose bytes no longer match its name (damaged on disk) stops the export or the backup with a message that names the store and the file. A backup that quietly carried a damaged file, or left it out, would be found out only when it was needed.
- **An import or a restore checks each file twice:** when the ZIP is opened, every file's SHA-256 must be its name (the same check as every other file), and when it is written back into its store, it is read from the ZIP again and its checksum worked out as it is written; a file that does not match is refused and nothing is imported.
- **It refuses,** before anything changes: files of a store this install does not keep ("stored files of a kind ... that this version ... does not keep"); a file whose place in the store already holds different bytes (a damaged copy). A good copy already there is left as it is.
- **If anything fails** after files were written, they are removed again with the rows.
- An export holds at most 100,000 stored files, and at most 2,000 other files; its manifest at most 16 MB.
- **Stored files are not encrypted in the data folder,** like the database file next to them. In a backup they are sealed with everything else.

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
6. any file whose SHA-256 differs from the manifest, any stored file whose SHA-256 is not its name, and any table file that does not hold the number of rows the manifest says;
7. a database that is not **the same version**: its schema fingerprint, the migrations that have run, its tables or the columns of its tables differ from the export's. The message ends "Export and import between the same version.";
8. a database that already holds rows in any table the export carries ("An export can only be imported into an empty database");
9. settings, an accent or a logo that this version would not have written, including a `settings.json` that carries a `database` section;
10. stored files of a store this install does not keep, or whose place in the data folder already holds different bytes (see [stored files](#stored-files));
11. on the command line, a settings file in the data folder that cannot be read, because it may hold the only copy of the database password.

### What an import does

After every check has passed, in this order, as one unit that is undone if any part fails:

1. It inserts the rows of every table in an order that satisfies the foreign keys, found from the database's own foreign keys, inside one database transaction. A table that points at itself (a parent account, say) is filled parent rows first. Tables that point at each other in a circle have no such order and are refused with a message that names them.
2. It writes the data-folder files, each in one step: `settings.json` (with the database section of **this** install and the business and chart-of-accounts answers from the export), `branding.json` and the logo. The logo is not written as it arrives: it is checked and redrawn as a new PNG, exactly as an uploaded logo is, so a file that only looks like a picture is refused (and nothing is imported), and anything hidden in or after a real picture is gone. A logo the app itself stored comes through unchanged. On a server whose PHP has no gd extension the logo cannot be redrawn, so it is left out, everything else is brought in, and the import and restore commands say so.
3. It puts the stored files back in their stores, each checked against its SHA-256 as it is written.
4. It marks the install as installed (`install.json`), unless it already is.
5. When the transaction has committed, it deletes the setup code.

If anything fails, the transaction is rolled back and every file written is put back as it was, or removed if it was new, so nothing is half-imported. The database's own error text is never shown, because it can name the host and the user; the application log gets the kind of error.

### After an import

- Sign in with an account from the old install. The password hashes came with the rows. A forgotten password is reset as on any install (see [passwords](security-model.md#when-it-is-forgotten)).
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

Checked, by the test suite, which passes on SQLite, MySQL 8.0 and MariaDB 11.8, on a developer machine and in CI on GitHub:

- **Backup and restore:** a full round trip (an install with data, settings, an accent color and a logo, backed up, the database and the data folder wiped, restored, then every row of every table compared as text and the data files compared byte for byte), with a key file and with a passphrase, with the key given in the environment, in a file, and typed when asked; accounts from the backup signing in afterwards; tables that exist only in the tests, text that looks like numbers, bytes that are not text, and more rows than one page.
- **Refusals that change nothing** (checked row by row and file by file): another key file; a wrong passphrase, and one with a small slip; the wrong kind of key; no key; a damaged key file; a changed byte in every part of the header, including changes that leave the header valid and changes with the header's checksum made to match; a changed byte in the sealed data; a file cut short or with bytes added; blocks swapped, repeated or dropped, and a stream cut exactly at a block boundary; something that is not a backup; another product; another version; a header and an archive that disagree; an archive damaged before it was sealed; a database whose layout differs; a database that already holds a row; a settings file that cannot be read.
- **Making:** the file's name and mode, the temporary files, that nothing in the clear is put in the backups folder while a backup is made (the export is watched at work), a failure half-way, two backups at once, a folder inside `public/`, retention (which files are kept and that the newest never goes, with a dry run), the run log, the daily schedule entry and its time and time zone, that a setup that has not finished is not a failure.
- **The Backups page:** the owner only (anyone else gets a 403, a signed-out visitor is sent to sign in), what it says, "Back up now", making the key file, the download and its limits, a name that tries to leave the folder, strict markup (no inline script or style).
- **Secrets:** a day of backups, restores and failures with a key file and again with a passphrase, then a search of everything produced (what the commands print, the application log, the run log, the header and the whole of every backup, the data folder, the database, the pages) for the key in every form and for the passphrase. Neither is there.
- **Restoring on the setup pages:** a full round trip with an uploaded key file and with a typed passphrase (spaces at the ends kept), against the database chosen in the wizard and against one the environment names; the page when PHP cannot open backups or take uploads; every refusal listed above, with the proof that the install, the database (not even prepared, for a backup that is refused before it) and the setup code are unchanged and that no uploaded file or decrypted archive is left; a database that already holds data or has another layout; a restore that finds another backup running; that it is closed until the setup code and the database step, and for good once setup has finished; six tries a minute for each network address (refused tries count); a file over the upload limit, in both ways PHP reports it; and a search of everything produced (the application log, the session, the data folder, the pages, the database) for the key in every form and for the passphrase, with a successful restore and with refused ones.
- **Saving a copy of the key:** the one-time offer right after the key is made (and that it ends after one copy, after a quarter of an hour, and when the key file is replaced); the password path (right, wrong, empty, an array); the lock after five wrong passwords and that a right one clears the count; the limit of five a minute for each person; the owner only; that a passphrase, an environment-named key file, no key and a damaged key file give nothing; that the copy is the key file byte for byte, with `no-store` and `private`; the log lines and the state file (no key, no password); the key on no page; the reminder on the home page for the owner only, "I have saved a copy", and a new key file bringing it back.
- **The catch-up check:** the rules alone with any clock (the daily time, the edge of the 24 hours, a backup dated in the future, a failed catch-up counted as tried and a failed daily run not, a time zone, the clock-change day that skips the daily time, every kind of bad setting); then the command: a missed day made up as a real checked backup recorded as a catch-up, nothing made when a backup from this morning exists or before the daily time, two checks in a row making one, a check that finds another backup running ending quietly, the second look under the lock, one try a day even when it fails, no key staying quiet, the hourly entry in the schedule, retention afterwards; and four days of an hourly scheduler (a computer that stays on keeps one backup a day and no catch-up; one that is off at night gets a backup every day).
- **Keeping the key after a restore:** on the setup pages and on the command line: the box off by default and gone when a key is already set; a ticked box keeping the same key as `backup.key` (written as this app writes its own, with nothing carried over from an untidy uploaded file, private where the platform has modes, recorded in `backup-key.json`), and the restored install then backing up with it and the original key opening that backup, with the reminder to save a copy; nothing kept without the box, or with the box sent as 0; the refusals before anything is restored (a passphrase, no `--key-file`, a key already set by the environment or already in the data folder, a wrong key, a box that is not a yes or a no) with the proof that nothing changed and no file was replaced; a key that cannot be kept after the restore (something in the way of `backup.key`) leaving the restore in place and saying so; and a search of everything produced for the key, which is found only in `backup.key`.
- **The desktop scheduler:** the loop alone against a fast clock (a run on each minute and never in the minute it starts in; no minute twice; a run longer than a minute and a computer that slept an hour not making runs pile up; the stop request seen within a tick, a stale one ignored, the run in progress told; a second scheduler refused while the lock is held and the lock let go however the loop ends; waiting for a slow server, ending when it never comes up, ending after three looks in a row without an answer and not after one; the status file; a quiet minute writing nothing; output and failures written down, a repeating problem once an hour); the files, the lock, the log (rotation, one line, nothing runaway) and the look at the port; and the real command run as its own process: it starts and writes itself down, stops when the stop file appears, a second one for the same data folder ends and the first goes on, it ends by itself when the server it watches is ended, and the process that runs `schedule:run` (its exit code and output, and the grace time after a stop).
- **Live, on PHP's built-in server with a scratch install:** the setup wizard to the sign-in page; a key made on the page, the one free copy (headers, bytes identical to the key file), none for a second request, a wrong and a right password, the log lines, the reminder and its confirmation; "Back up now"; then on a second, new install the restore page with real uploads: the limit shown (2 MB, PHP's default), a file over `upload_max_filesize` and a request over `post_max_size` (both answered with the message and the limit), the wrong key (refused, database file still empty, nothing in `tmp`), no key, the right key (restored, signed in as the old owner, no key in the new install, nothing left in `tmp` or in PHP's upload folder), and the page closed afterwards; and the same with a passphrase that ends in a space (refused without the space, restored with it, and found nowhere in the data folder or the logs).
- **Export and import:** the round trip (export, then a wiped database and data folder, then import, then every row of every table compared as text, and the data files compared byte for byte), including with tables that exist only in the test, a table that points at itself, text that looks like numbers, binary columns, empty text next to null, and failures half-way.
- **Stored files** (with a store that exists only in the tests): an export and a backup with three files (one bigger than a 64 KiB block) imported and restored byte for byte, and the backup's own check counting them; the same bytes stored once; refused, with nothing changed: a file whose bytes are not its name, two files swapped, a file the manifest does not list or one it lists that is missing, a store this install does not keep, a damaged copy already in the data folder, a version 1 manifest that names stored files; a failure while the files are written undoing the rows and the files; an export and a backup refused while a file in the data folder is damaged; names in a store that are not a checksum left behind; a file over its store's limit of today (stored under a higher one) still backed up and restored, and imported; and an export and a backup in version 1 still imported and restored.
- **Invoicing's stored PDFs** (on SQLite): the sample business's three months of invoicing backed up and restored into a new install, and exported and imported, with every invoicing row the same and every PDF the same bytes under the same name; the documents check and the ledger check passing afterwards.
- **Receipts** (on SQLite): the sample business's three months of expenses backed up and restored into a new install, and exported and imported, with every row the same and every receipt opening; a receipt's file changed on the way refused, with nothing written; and no backup made while a receipt's file is damaged.
- **Application secrets** (with a keeper that exists only in the tests, because Books keeps none; on SQLite): a secret of every byte value backed up (found nowhere in the sealed file, in the clear or in base64), restored into a wiped install on the command line and on the setup pages, and handed over byte for byte, once, inside the transaction with every row in place; a file the keeper writes kept; a backup with no secret (with no keeper, and with a keeper that has nothing) the same archive as before, version 2, and restored with the keeper told "none"; the check of a backup naming the secret; refused, with nothing changed and the keeper never called: a secret this install has no keeper for, sixteen kinds of damaged entry (not JSON, a list, empty, bad names, not base64, too large, too many, out of order, spaces, a name twice, too large an entry), an entry swapped with the manifest left as it was, the entry missing from a version 3 archive, the entry in a version 2 archive, and a changed byte in the sealed data; a keeper that fails undoing the rows and the file it wrote; an import refusing an archive that carries secrets; an export (the command and the page) holding none, with a keeper that has one, and never asking it.

**Not checked:**

- Backups and restores of large installs: memory and time on real shared hosting, and the time limit of a web request there. The test installs hold a few rows.
- The `moderate` and `sensitive` passphrase costs on a small server (the tests use `low-memory`). A computer with too little memory for the cost in a header refuses with a message that says so, but that was not tried on one.
- A backup made on one database engine and restored into another with real data (the schema fingerprint rules say it should work, as for an import).
- The daily backup and the catch-up check run by a real cron line: the schedule entries are tested, and the commands they run are tested, but not the two together under a real scheduler. (The tests step a clock through four days and run the commands as the scheduler would.)
- The desktop app on a real desktop: the scheduler command, its lock, its stop file and its watch on the server are tested in PHP, and the scheduler was run live on a Windows PC beside PHP's built-in server (it ran the daily backup at the set time and ended 13 seconds after the server was ended), but the launchers that start it, the Linux runner's `bin/php` script that lets `schedule:run` start scheduled commands from the single program, the start-up check for a missed backup, and the raised upload limits (the Windows `php.ini`, and the `php_ini` lines in the Caddyfile for Linux) have not run in a desktop trial. The next run of the desktop trial is built to check them (see [the desktop build notes](../packages/platform/desktop/README.md#what-the-next-desktop-trial-checks)).
- The restore page behind a real web server: nginx's or Apache's own limit on the size of a request is not visible to the page, and the "413" it answers with is not turned into a message. PHP's two limits were tried live on PHP's built-in server only.
- A backup of real size uploaded through the page (the live run used a backup of a few kilobytes and junk files of 3 and 9 MB), and the time a passphrase takes at the default cost on a small host.
- Time zone differences between servers for `timestamp` columns on MySQL (values are carried as the text the application wrote).
- Stored files in large numbers or sizes: the tests store three small files. Memory stays flat (every file is copied as a stream), but the time an export with thousands of files takes was not measured.
- Application secrets on MySQL and MariaDB: their tests were run on SQLite only so far. They use the same restore as every other backup test.
- The ledger and invoicing on MySQL and MariaDB: the backup and export round trips of the sample year and of its invoicing, and a restore into a database with the guard pack applied, are tested on SQLite (the round trips) and on a server (the round trips and the guard pack). The server tests run only in CI on GitHub, where they first passed on both engines on December 21, 2026; no restore of the ledger or of invoicing has been done on a real host's MySQL or MariaDB.
- Windows file modes: Windows has no modes, so the data folder's own permissions protect the files there; the checks of Unix modes are skipped on Windows.

## Planned

- Books' own attachments. The platform carries stored files (above); Books keeps only its issued PDFs so far.
- Keeping a passphrase for new backups after a restore (today only a key file can be kept; a passphrase is set in the environment by the person).
- Putting "a copy of the key was sent" into the audit trail, once the application has one.

See also: [upgrading](upgrade.md), [databases](databases.md), [configuration](configuration.md), [security model](security-model.md).
