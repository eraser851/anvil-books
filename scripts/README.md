# Scripts

## The forbidden-content scan

`scan-forbidden.ps1` (Windows PowerShell) and `scan-forbidden.sh` (bash) are two copies of the same safety check. Run one of them before every commit and before any push. It stops secrets, private files and private names from entering the repository.

### What it checks

It looks at every file git would commit or could add: the files git already tracks, plus new files that are not ignored. (Files that `.gitignore` hides, such as your local `.env`, are not checked, because git will not commit them. See `-IncludeIgnored` below.)

1. **File names.** It reports a file called `.env` or `.env.something` (but `.env.example` is fine), `*.pem`, `*.key`, `*.p12`, `*.pfx`, `id_rsa*`, `id_ed25519*`, `*.sqlite` and `*.bak`.
2. **File contents.** It reports private key blocks and the usual token formats: AWS access key IDs, live payment keys, Anthropic and other `sk-` API keys, GitHub tokens and Slack tokens.
3. **Private terms.** It reports any name or phrase from your private denylist (next section), in file contents and in file paths.

Skipped: the contents of binary files (a zero byte in the first 8 KB) and of files over 5 MB. Each skip is printed as a `NOTE:` line. File names and paths are still checked. The two scan scripts themselves are not checked for the secret patterns in item 2 (their own source spells the patterns out); they are still checked for names and for the denylist.

### How to run it

Run it from anywhere inside the repository. It finds the repository root itself.

- **Windows:** `powershell -NoProfile -File scripts\scan-forbidden.ps1`
  (If PowerShell refuses to run the file because of its execution policy, add `-ExecutionPolicy Bypass` to that one command.)
- **Linux, or Git Bash on Windows:** `bash scripts/scan-forbidden.sh`

You need git. The bash version also needs bash 4.4 or newer and GNU grep. Add `-RequireDenylist` (PowerShell) or `--require-denylist` (bash) when you want a missing denylist to be an error instead of a note; use it on your own machine. Add `-IncludeIgnored` or `--include-ignored` to also check the names of files that `.gitignore` hides (for example a stray `.env` or a `.sqlite` file). Folders that are ignored as a whole, such as `vendor/`, are not entered.

### What you see

One line per finding, then one summary line:

```
docs/notes.md:14: forbidden content (GitHub token)
config/server.pem:0: forbidden file name
FAIL: 2 findings.
```

A clean tree prints `PASS: no forbidden files or content in N files.` The number after the file name is the line; `0` means the problem is the file's name or path. The scan never prints the text it matched, so a log can be shared safely.

### The private denylist

The denylist is a plain text file of names and phrases that must never appear in this repository. It lives outside the repository, so the words never enter it, and **it is never committed**. By default the scan reads `.private/denylist.txt` in the folder that contains the repository (`<repository>/../.private/denylist.txt`). To use a different file, set the environment variable `ANVIL_DENYLIST` to its path.

Format, one entry per line:

- `# text` is a comment. Blank lines are ignored.
- A plain line is matched as literal text, ignoring upper and lower case.
- A line starting with `re:` is a regular expression (also ignoring case). Use it for patterns, such as a word followed by a changing number. Regular expressions are checked one line at a time.
- Entries are numbered from 1 in the order they appear, not counting comments and blank lines. A match is reported as `path:line: denylist entry #N`, so open the file and count down to entry N. If a term appears in a file path, that part of the path is shown as `***` in the output.

If the denylist is missing, the scan prints `NOTE: private denylist not found at <path>; private-term check skipped.` and carries on. Keep a backup of the denylist somewhere private; it is not in the repository.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Clean: no findings. |
| 1 | One or more findings. |
| 2 | Setup or usage error: unknown option, not a git repository, git missing, unreadable file, bad denylist, or a missing denylist when it is required. |

## The Markdown link checker

`check-links.php` finds broken links in the project's Markdown files. Run it after you change any `.md` file, and before a pull request.

### What it checks

It reads every `.md` file in the repository, except inside `vendor`, `node_modules` and `.git`. For each relative link and image, such as `[Install](docs/install/windows.md)` or `![Logo](docs/logo.png)`, and for each `href`, `src` and `srcset` of an HTML tag (every picture a `srcset` names, without its width or density), it checks that:

1. the file or folder exists, with exactly the same upper and lower case as on disk (GitHub's servers care about case even when Windows does not);
2. if the link ends with an anchor, such as `docs/databases.md#schema-fingerprint` or `#license`, a heading or anchor with that name exists in the target Markdown file.

Skipped: web addresses (`https:`, `mailto:`, `data:` and other schemes), code blocks, code spans and HTML comments. A Markdown link split across two lines is not seen; an HTML tag over several lines is. Anchors in files that are not Markdown (for example a line number in a PHP file) are not checked.

### How to run it

From the repository root, with PHP 8.3 or newer on your PATH:

```
php scripts/check-links.php
```

It works the same on Windows, Linux and macOS. To check a different folder, add `--root DIR`.

### What you see

One line per broken link, then one summary line:

```
docs/faq.md:12: broken link "install/nope.md": no such file or folder
FAIL: 1 broken links (97 relative links checked in 24 Markdown files).
```

When all links work it prints `PASS: N relative links and images checked in M Markdown files; none broken.`

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every relative link works. |
| 1 | One or more broken links. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no Markdown files were found. |

## The template checker

`check-templates.php` lints the desktop build templates under `packages/platform/desktop/` (the shared platform's desktop build) and the container templates under `build/`. Run it after you change any of them. It keeps fixed values out of the templates, so that every value that can change is a `{{PLACEHOLDER}}`.

### What it checks

It reads every file under `build/` and `packages/platform/desktop/` whose name contains `.template` (the Caddyfile, `php.ini`, launcher, runner and service templates are among them), plus every file called `build.sh`. The smoke test and trial scripts under `packages/platform/desktop/trial/` are not templates and are not checked. A file fails if it contains:

1. an absolute user path (`C:\Users\`, `/home/` or `/Users/`), or any other Windows drive path;
2. a hard-coded port number, in an address such as `localhost:3000`, a `--port 3000` style flag, a `PORT=3000` setting, a `:3000` listen address or a `3000:80` mapping (a port inside a placeholder is fine);
3. a URL with a literal host name or address, or an IP address other than `127.0.0.1`, which is the one address that may be written out;
4. a hard-coded version number such as `1.2.3`;
5. an email address;
6. a placeholder that is not in the table under "Placeholders" in `packages/platform/desktop/README.md`;
7. an unclosed or malformed `{{`.

A placeholder that is in the table but that no template uses is printed as a `NOTE:` and does not fail the check. Add a new placeholder to the table first, then use it.

### How to run it

From the repository root, with PHP 8.3 or newer on your PATH:

```
php scripts/check-templates.php
```

It works the same on Windows, Linux and macOS. To check a different folder, add `--root DIR`; the folder needs its own `build/` or `packages/platform/desktop/` folder.

### What you see

One line per problem, then one summary line. The text that matched is shown in quotes.

```
packages/platform/desktop/linux/launch.sh.template:21: hard-coded port number; use a {{PLACEHOLDER}} "127.0.0.1:8080"
FAIL: 1 problems in 10 template files checked (870 lines).
```

When everything is clean it prints `PASS: N template files checked (M lines); ...`.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every template passes. |
| 1 | One or more problems. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, no placeholder table in the README, or no template files found. |

## The workflow actions check

`check-actions.php` checks that the GitHub workflows name every third-party action by a full commit hash. Run it after you change a file in `.github/workflows`.

A workflow names the actions it runs on `uses:` lines. A name that ends in a tag, such as `someone/thing@v2`, is whatever that tag points at on the day of the run: whoever controls the action can move the tag, and the next release build would run their new code before anything is signed. A commit hash cannot be moved.

### What it checks

It reads every `.yml` and `.yaml` file in `.github/workflows`, and every `action.yml` under `.github/actions`. For each `uses:` line:

1. an action under `actions/` (GitHub's own) may be named by tag;
2. an action in this repository (`./...`) is fine as it is;
3. every other action, and every reusable workflow from another repository, must be named by a full 40-character commit hash, with its version in a comment on the same line, so a person can see what the hash is: `uses: someone/thing@0123456789abcdef0123456789abcdef01234567 # v2.1.0`;
4. a container image (`docker://...`) must be named by its `sha256` digest.

It reads one line at a time, so a `uses:` split over two lines is not seen. It never looks anything up: it cannot tell whether a hash is the right one, only that the line names a hash and not a tag. Find the hash on the action's own releases page, and check it there.

### How to run it

```
php scripts/check-actions.php
```

Add `--report` to list the same lines but exit with 0, and `--root DIR` to check another folder's `.github`.

**Today it runs with `--report`, in CI and in the local CI scripts**, because the workflows still name one third-party action (`shivammathur/setup-php`) by tag in 12 places. The step lists those lines and passes. Once each of them names a commit hash, take `--report` away in `.github/workflows/ci.yml`, `scripts/ci-local.sh` and `scripts/ci-local.ps1`, and the step fails on any unpinned action from then on.

### What you see

```
.github/workflows/release.yml:96: third-party action is named by a tag or branch, not by a full commit hash "shivammathur/setup-php@v2"
FAIL: 1 lines need a full commit hash (54 "uses:" lines in 4 workflow files, 12 of them third-party).
```

With `--report` the last line starts with `REPORT:`. When everything is pinned it prints `PASS: ...`.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every third-party action is pinned, or `--report` was given. |
| 1 | At least one is not. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no workflow files found. |

## The clock check

`check-clock.php` checks that no product or package code asks the system clock what "today" is. An install has one time zone (Settings > General) and what is stored stays in UTC, so at 11 p.m. in Chicago the system clock says it is already tomorrow. The one place that knows the install's time zone is `Anvil\Core\Clock` (see [the clock](../docs/shared-platform.md#the-clock)). Run it after you change PHP or Blade code.

### What it checks

It reads the PHP and Blade files under `app/`, `routes/`, `resources/views/`, `database/migrations/` and, for each package, `packages/NAME/src/`, `routes/` and `resources/views/`. Tests, factories, seeders, build scripts and `vendor/` are not read, and neither is the clock itself (`packages/core/src/Clock.php`). Comments are left out first. A line fails if it has:

1. the helpers `now()` or `today()`;
2. `Carbon::now()`, `CarbonImmutable::now()` or `Date::now()`, or the same with `today()`, `tomorrow()` or `yesterday()`;
3. `date()`, `idate()`, `getdate()`, `localtime()`, `date_create()` or `date_create_immutable()`;
4. `new DateTime()` or `new DateTimeImmutable()` with nothing in it, or with the word `now`, `today`, `tomorrow`, `yesterday` or `midnight`;
5. `::parse('today')` or `::create('today')` (and `now`, `tomorrow`, `yesterday`);
6. `->isToday()`, `->isTomorrow()`, `->isYesterday()`, `->isCurrentMonth()` or `->isCurrentYear()`, which compare with the system clock.

Not flagged: a method of that name on another class (`$this->now()`, `UpdateState::now()`), `time()`, `gmdate()`, and a `DateTime` made from a stored value. Those are moments, and a moment is the same everywhere. It reads one line at a time and does not run the code, so a call it cannot see (a function name held in a variable) is not found; and it does not read JavaScript.

### Allowing one line

A line that only stamps a moment for storage, and never decides "today", can ask `Clock::utc()`. Where that does not fit, put a comment with `clock-ok:` and the reason on the line, or on the line above it:

```
// clock-ok: the time a row was written, kept in UTC
'recorded_at' => now(),
```

In a Blade file: `{{-- clock-ok: the reason --}}`. Each allowed line is printed as a `NOTE:`. An allowance with no reason fails, and so does one that allows nothing, so the list cannot outlive its reasons. Today no line in this repository needs one.

### How to run it

```
php scripts/check-clock.php
```

Add `--root DIR` to check another folder (it needs its own `app/`, `routes/`, `resources/views/` or `packages/`).

### What you see

```
app/Http/Controllers/HomeController.php:21: asks the system clock directly; ask Anvil\Core\Clock "now()"
FAIL: 1 direct clock call or allowance problem in 232 files checked. Ask Anvil\Core\Clock instead (see scripts/README.md).
```

When it is clean it prints `PASS: N files checked; no direct clock call outside Anvil\Core\Clock (M allowed with a reason).`

### Exit codes

| Code | Meaning |
|---|---|
| 0 | No direct clock call. |
| 1 | At least one, or a problem with an allowance. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no code found to check. |

## The ledger writes check

`check-ledger-writes.php` checks that no product or package code changes or deletes a row of an insert-only table: `ledger_entries` and `ledger_lines` (a posted entry is corrected by a new entry that reverses it, never changed), `lock_changes` and `activity_history`, and invoicing's issued documents (`invoices`, `invoice_lines`, `credit_notes`, `credit_note_lines`, `customer_payments`, `customer_refunds`, `write_offs`, `applications` and `voids`: an issued document is voided by a new row; and `credit_applications` and `refund_draws`), expenses (`expenses`, `expense_lines`, `transfers`, `receipts` and `receipt_removals`), and the bank's side (`bank_starts`, `bank_start_items`, `bank_start_removals`, `bank_imports`, `bank_import_removals`, `bank_lines`, `bank_matches`, `bank_match_lines`, `bank_match_removals`, `reconciliations`, `reconciliation_undos`, `deposits` and `deposit_lines`; its settings, `bank_accounts` and `bank_rules`, may change), and vendor bills (`vendor_bills`, `vendor_bill_lines`, `vendor_credits`, `vendor_credit_lines`, `bill_payments`, `bill_applications`, `vendor_credit_refunds` and `vendor_credit_draws`; its setting, `payables_settings`, may change), the answers to schedules' dates (`schedule_occurrences`; the schedules, `schedules` and `schedule_lines`, may change), and issued estimates with the answers to them and their lines copied to invoice drafts (`estimates`, `estimate_lines`, `estimate_answers` and `estimate_invoicings`; their drafts may change). The tables and their models come from one list, `App\Ledger\InsertOnlyTables`, which the models' rule and the guard pack's test read too: a later table is added there, not here. The models of those tables refuse it themselves (`App\Models\Concerns\InsertOnly`), but a query written with `DB::table()` does not go through a model; this check covers those. On MySQL and MariaDB the guard pack's triggers refuse it a third time (see [Databases](../docs/databases.md#guard-packs)). Run it after you change PHP code that touches the ledger.

### What it checks

It reads the PHP files under `app/`, `routes/`, `resources/views/`, `database/migrations/`, `database/seeders/` and, for each package, `packages/NAME/src/`, `routes/` and `resources/views/`. Tests are not read: they write to these tables on purpose, to prove the rules hold. Comments are left out. It reads one statement at a time, however many lines it takes, and fails on:

1. a statement that names one of the tables as a quoted name (`DB::table('ledger_lines')`, `->from('ledger_entries')`) and calls `update()`, `updateOrInsert()`, `upsert()`, `increment()`, `decrement()`, `incrementEach()`, `decrementEach()`, `delete()`, `forceDelete()`, `truncate()` or `touch()`;
2. the same calls in a statement that names one of their models (`LedgerEntry`, `LedgerLine`, `LockChange`, `HistoryEntry`), and `destroy()`, `updateQuietly()`, `deleteQuietly()` and `forceDeleteQuietly()` there;
3. SQL in a string that updates, deletes from, truncates or replaces into one of the tables (`"UPDATE ledger_entries ..."`, `"delete from ledger_lines ..."`).

Creating a table, dropping it in a migration's `down()`, reading and inserting are not flagged. It does not run the code, so a table name or a model held in a variable (`$entry->update()`) is not found here; the models refuse those when they run.

### Allowing one statement

Put a comment with `ledger-write-ok:` and the reason on the line where the statement starts, or on the line above it. Each allowed statement is printed as a `NOTE:`. An allowance with no reason fails, and so does one that allows nothing. Today nothing in this repository needs one.

### How to run it

```
php scripts/check-ledger-writes.php
```

Add `--root DIR` to check another folder.

### What you see

```
app/Ledger/Example.php:12: delete() on ledger_lines, which is insert-only
FAIL: 1 change or delete of an insert-only table, or allowance problem, in 280 files checked. Correct a posted entry by reversing it (see scripts/README.md).
```

When it is clean it prints `PASS: N files checked; no change or delete of ledger_entries, ledger_lines, lock_changes, activity_history, invoices, invoice_lines, credit_notes, credit_note_lines, customer_payments, customer_refunds, write_offs, applications, voids, credit_applications, refund_draws, expenses, expense_lines, transfers, receipts, receipt_removals, bank_starts, bank_start_items, bank_start_removals, bank_imports, bank_import_removals, bank_lines, bank_matches, bank_match_lines, bank_match_removals, reconciliations, reconciliation_undos, deposits, deposit_lines, vendor_bills, vendor_bill_lines, vendor_credits, vendor_credit_lines, bill_payments, bill_applications, vendor_credit_refunds, vendor_credit_draws, schedule_occurrences, estimates, estimate_lines, estimate_answers, estimate_invoicings (M allowed with a reason).`

### Exit codes

| Code | Meaning |
|---|---|
| 0 | No change or delete of an insert-only table. |
| 1 | At least one, or a problem with an allowance. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no code found to check. |

## The Omarchy theme check

`check-omarchy-themes.php` checks that Follow Omarchy (the Linux desktop's theme that follows the Omarchy desktop's own) can read every theme an Omarchy release ships. Omarchy keeps the current theme as a copy of one of its theme folders, so the app's reader (`Anvil\Ui\Omarchy`) is run on each theme folder as it is: the six colors must be read (from `colors.toml`, or else `alacritty.toml`), and the theme worked out from them must pass every contrast check. A theme it cannot read fails, because a person who picks it would see the app fall back to the look for everyone.

```
php scripts/check-omarchy-themes.php THEMES_DIR
```

`THEMES_DIR` is a release's own `themes/` folder. It needs `composer install` first (it uses the autoloader). CI fetches the pinned release (`OMARCHY_VERSION` and `OMARCHY_COMMIT` in `.github/workflows/ci.yml`: only each theme's `colors.toml` and `alacritty.toml`, nothing that runs) and runs it. It prints one `PASS:` or `FAIL:` line per theme and a summary. Exit codes: 0 every theme passes, 1 a theme fails or there is none, 2 usage. When Omarchy changes its files, this is where it shows: Omarchy 4 named its colors in `colors.toml` and moved the current theme to `~/.local/state/omarchy`, and the reader learned both before it was pinned.

## The desktop trial scripts

These belong to the desktop toolchain trial described in [`packages/platform/desktop/README.md`](../packages/platform/desktop/README.md). Nothing here builds, downloads or publishes anything by itself.

### The smoke test

`packages/platform/desktop/trial/smoke.sh` checks a running Anvil Books (or another application on the shared platform) with bash and curl, and php to read the product's `product.json`:

```
bash packages/platform/desktop/trial/smoke.sh <base-url> <data-dir>
```

`base-url` is where the app answers (for example the loopback address and its port, with no slash at the end), and `data-dir` is the app's data folder (`ANVIL_DATA_DIR`). It checks that `/up` answers 200 with the body `OK`; that `/` redirects to `/install`; that every response carries the exact Content-Security-Policy and the other security headers; that the pages it fetches have no inline `<script>`, no `<style>`, no `style=` or `on...=` attribute and no `javascript:` link; and a whole walk through the setup wizard with a cookie jar and the page tokens (SQLite with `anvil.sqlite`, an owner with a throwaway password made at run time and never printed, a business name and address, then the product's own steps with the answers in `product.json` (`desktop.trial_setup`; for Books, US dollars, a fiscal year from January and the standard chart), and finish). It then checks that finishing redirects to `/login`, that `install.json` and `settings.json` exist in the data folder, that `settings.json` does not hold the password, and that `/install` now redirects to `/login`.

Run it once, against an app that has not been set up: it finishes setup, so a second run against the same data folder fails at the first wizard step. If `SMOKE_OWNER_PASSWORD_FILE` names a file, it keeps its throwaway owner password there (private to the user, never printed) once the wizard walk has worked, so the backup and restore drill can sign in as the owner afterwards.

It prints one `PASS:` or `FAIL:` line per check, then a summary. Exit codes:

| Code | Meaning |
|---|---|
| 0 | Every check passed. |
| 1 | At least one check failed (or the app did not answer). |
| 2 | Setup or usage error: wrong arguments, or `curl` or another tool is missing. |

### The trial steps

`packages/platform/desktop/trial/run-trial.sh` holds the steps of the desktop trial, one subcommand each: `prepare`, `extensions`, `first-run`, `validate`, `serve`, `drill`, `note` and `summary`. The manually started workflow `.github/workflows/desktop-trial.yml` calls them; the header of the script says what each does. It runs on Linux and, under Git Bash, on Windows (the platform is read from `uname`): on Linux it drives the runner script, on Windows the launcher through `powershell.exe`.

- `validate` checks the rendered Caddyfile with the program's `validate`, before any server is started with it (the PHP upload limits in it are a setting FrankenPHP stops on if it does not know it).
- `serve` starts the server, times `/up`, checks it listens on 127.0.0.1 only, checks the scheduler started beside it, runs the smoke test above, loads the sign-in page 50 times, stops the server and checks the scheduler stopped with it.
- `drill` is the backup and restore drill: a backup key, a backup, a check; the backup restored on the setup pages into a second, empty install of the same program (after a 10 MB upload that shows the raised upload limit), with "keep this key" ticked; the restored install must sign the owner in, have the business name, have kept the key and back up with it; and its scheduler must make the daily backup at a time set six minutes ahead. It takes several minutes because it waits for that.

Every check prints a line that starts with `PASS:` or `FAIL:`, and a step that has a failed check ends with an error. Everything goes into one trial folder (by default `$RUNNER_TEMP/anvil-trial`, or `/tmp/anvil-trial`), and the program it tries is put there by the workflow. The throwaway owner password and the backup key stay in private files under that folder and are never printed; the log files that are kept are searched for them first. It never uploads anything but log files.

### The install trials (0.4)

`packages/platform/desktop/trial/tarball-trial.sh` (the Linux tarball and its user service), `aur-trial.sh` (the AUR package, in an Arch Linux container), `installer-trial.sh` (the Windows installer) and `build/docker/compose-trial.sh` (Docker Compose) share `trial/install-lib.sh`, and print `PASS:` and `FAIL:` lines the same way. Each one's header says what it checks; [the desktop build](../packages/platform/desktop/README.md#the-install-paths-04) has the overview. They install the real product for the user they run as, so **they refuse to run outside CI** (`CI=true`) unless `TRIAL_ALLOW_INSTALL=1` is set; they are meant for a throwaway runner. The tarball, AUR and installer trials have run on GitHub (October 2026); the Compose trial's results are not recorded here yet.

## The release scripts

`scripts/bill-of-materials.php` and `scripts/sign-release.php` belong to the release process ([docs/release-process.md](../docs/release-process.md)). Neither needs a dependency of its own.

- **`php scripts/bill-of-materials.php sbom --version VERSION [...]`** writes the software bill of materials, CycloneDX 1.6 JSON: the application, every PHP package in `composer.lock`'s `packages` (what a build without development packages ships; the platform's own `packages/*` marked first-party), every npm package in `package-lock.json` that is not marked dev, optional or devOptional, and, when given, the FrankenPHP release with its assets' checksums (`--frankenphp TAG --asset NAME=SHA256`) and the container's base image (`--docker-base IMAGE@DIGEST`). The same lock files and options give the same file (`--timestamp` or `SOURCE_DATE_EPOCH` fixes the time). **`notices`** writes the third-party notices from the same list, with the license texts the installed packages carry (`vendor/`, `node_modules/`) and FrankenPHP's. With `--frankenphp TAG`, both also take in what is built into that FrankenPHP (PHP, Caddy, Go's runtime and the Linux program's libraries and PHP extensions) from the license texts gathered for that version in `packages/platform/desktop/notices/frankenphp-TAG` (see [its README](../packages/platform/desktop/notices/README.md)): the bill of materials lists each, and the notices hold each text. A version without that folder is refused, so a release's notices are never incomplete without saying so. **`check-notices`** is CI's check of that folder: the FrankenPHP version the workflows pin (`PINNED_VERSION`, the same in `release.yml`, `desktop-trial.yml` and `desktop-package.yml`) has its folder, and every text its `sources.json` lists is there with the SHA-256 it records. `--out FILE` writes to a file. Exit codes: 0 written (or checked), 1 a file is missing or wrong, 2 usage.
- **`php scripts/sign-release.php sign FOLDER SECRET_KEY_FILE [--also-trust PUBLIC_KEY_FILE]`** signs a downloaded release with the release key, offline: it checks every file against `SHA256SUMS`, opens each update package as the updater does (signed by the run's throwaway key in `ci-public-key.txt`, `--ci-key` for another file), prints every key in the package's own list of trusted keys (lines that start with `KEY:`), and refuses the package unless that list is exactly the expected keys: the key being used, and each key named with `--also-trust PUBLIC_KEY_FILE` (the backup key). A list that lacks one of them, holds any other key, or has a line that is not a key is refused; then it writes each package again signed with the release key, rewrites `SHA256SUMS` and signs it (`SHA256SUMS.sig`), and writes `release-public-key.txt`. Nothing changes until every check has passed. **`verify FOLDER PUBLIC_KEY_FILE`** checks the signature, every checksum and every package. Exit codes: 0 done, 1 refused (the reason is printed after `REFUSED:`), 2 usage. It has only been run with throwaway keys (its tests); no real key exists.

## Local CI scripts

`ci-local.ps1` (Windows PowerShell) and `ci-local.sh` (bash) are two copies of the same script. They run, on your own computer, the checks that the continuous-integration workflow in `.github/workflows/ci.yml` runs after a push, one after another. Run one before you ask for a commit. A green result here is a good sign, not a green run on GitHub (see "GitHub Actions" at the end of this page).

### How to run it

From anywhere inside the repository:

- **Windows:** `powershell -NoProfile -File scripts\ci-local.ps1`
  (If PowerShell refuses to run the file because of its execution policy, add `-ExecutionPolicy Bypass` to that one command.)
- **Linux, macOS, or Git Bash on Windows:** `bash scripts/ci-local.sh`

You need `php` (8.3 or newer), `composer`, `npm` and `git` on your PATH. If one is missing, the script says which and stops with exit code 2. Composer and npm must be able to reach their package registries for the last step. Nothing is installed. The front-end build writes `public/build/`, which git ignores, and the schema step uses a temporary SQLite file that is removed afterwards.

### The steps

It stops at the first step that fails.

| # | Step | What it runs |
|---|---|---|
| 1 | composer validate --strict | `composer validate --strict` |
| 2 | PHP syntax (php -l) | `php -l` on every `.php` file under `app/`, `packages/`, `config/`, `routes/`, `database/` and `tests/` |
| 3 | code style (pint --test) | `vendor/bin/pint --test` |
| 4 | compiled views (view:cache, view:clear) | `php artisan view:cache`, then `php artisan view:clear` |
| 5 | tests on SQLite | `php artisan test` with `ANVIL_TEST_DB=sqlite`, whatever else is set in your shell |
| 6 | tests on MySQL | the same on MySQL, only if configured (below); otherwise skipped |
| 7 | tests on MariaDB | the same on MariaDB, only if configured (below); otherwise skipped |
| 8 | schema fingerprint (fresh SQLite migrate, --check) | `php artisan migrate --force` on a new temporary SQLite file, then `php artisan anvil:schema:fingerprint --check` |
| 9 | front-end build (npm run build) | `npm run build` |
| 10 | palette contrast (anvil:contrast) | `php artisan anvil:contrast`: every theme's contrast pairs, and each accent kept apart from its theme's danger, warning and success colors |
| 11 | Markdown links, build templates, notices, workflow actions, the clock, the ledger writes and the docs | `php scripts/check-links.php`, `php scripts/check-templates.php`, `php scripts/bill-of-materials.php check-notices`, `php scripts/check-actions.php --report` (report only for now: see [the workflow actions check](#the-workflow-actions-check)), `php scripts/check-clock.php` ([the clock check](#the-clock-check)), `php scripts/check-ledger-writes.php` ([the ledger writes check](#the-ledger-writes-check)) and `php scripts/check-docs.php` ([the docs check](#the-docs-check)) |
| 12 | forbidden-content scan | the scan described above, with `-RequireDenylist` (`--require-denylist` in bash) only if the denylist file exists; otherwise it runs without that flag and prints a `NOTE:` line |
| 13 | dependency audits (composer audit, npm audit) | `composer audit` and `npm audit --audit-level=high` |

### The MySQL and MariaDB legs

Set these environment variables to run steps 6 and 7. Without the three required ones, the step prints a `SKIP:` line and the run carries on. A skipped step is not a pass: it means that engine was not checked.

| MySQL | MariaDB | Meaning |
|---|---|---|
| `ANVIL_CI_MYSQL_HOST` | `ANVIL_CI_MARIADB_HOST` | Required: the server's host name or address |
| `ANVIL_CI_MYSQL_DATABASE` | `ANVIL_CI_MARIADB_DATABASE` | Required: a database used only for CI |
| `ANVIL_CI_MYSQL_USERNAME` | `ANVIL_CI_MARIADB_USERNAME` | Required: the user name |
| `ANVIL_CI_MYSQL_PORT` | `ANVIL_CI_MARIADB_PORT` | Optional: the port |
| `ANVIL_CI_MYSQL_PASSWORD` | `ANVIL_CI_MARIADB_PASSWORD` | Optional: the password |

The script copies them onto `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PORT` and `DB_PASSWORD`, sets `ANVIL_TEST_DB` to `mysql` or `mariadb`, and sets `ANVIL_TEST_DB_ALLOW_WIPE=1` for that one run. It also clears `DB_SOCKET` and `DB_URL`, so nothing else in your shell changes where the tests connect. It never prints a value.

**The tests empty the CI database.** They run `migrate:fresh`, which drops every table in it. Point these variables at a database that exists only for CI, never at real data. The values are read from your environment only; there is no secret in either script.

### What you see

One line per step, then a summary:

```
PASS: composer validate --strict
PASS: PHP syntax (php -l)
...
SKIP: MySQL leg (set ANVIL_CI_MYSQL_HOST, ANVIL_CI_MYSQL_DATABASE, ANVIL_CI_MYSQL_USERNAME)
...
Summary: 11 passed, 0 failed, 2 skipped, 0 not run (13 steps).
Result: PASS
```

A failing step prints `FAIL:` with its name, then the last 60 lines of that step's output, then the summary and `Result: FAIL (stopped at: ...)`. A passing step prints only its `PASS:` line.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every step passed or was skipped. |
| 1 | A step failed. |
| 2 | A required tool (`php`, `composer`, `npm` or `git`) is not on PATH. |

## GitHub Actions

`.github/workflows/ci.yml` runs the same checks as the local CI scripts, on GitHub. Actions minutes are counted per job, so it is shaped to spend few of them:

| When | What runs |
|---|---|
| A push to `main` | `checks` only (it runs the tests on SQLite with PHP 8.4). A push to another branch runs nothing. |
| A pull request | every job, once (the `pull_request` event only), with the browser test's sample and the sign-off check |
| By hand (Run workflow) | `checks`, `tests` and `browser` with the sample; with the box `whole_browser_matrix` ticked, `browser` runs the behaviours test only, and `browser-whole` (six parts) and `browser-whole-result` run the whole matrix instead of the sample |
| Nightly | `checks` and `tests` (SQLite, MySQL and MariaDB), only when `main` has a commit from the last 24 hours (the small `changes` job finds out); never `browser` |
| Before a release | every job, with the whole browser test: `release.yml` calls `ci.yml` with `whole_browser_matrix: true` and builds nothing unless it passes |

A newer run of the same kind for the same branch or pull request cancels the one still running. The `browser` job's time limit is 90 minutes. The whole matrix (62,400 renders on December 29, 2026) does not fit one job of 120 minutes, so `browser-whole` runs it in six parts (`npm run test:browser -- --shard=1/6` to `6/6`, 120 minutes each at most, 72 to 96 expected), and `browser-whole-result` runs `node tests/browser/shards.cjs <folder> --of=6` on the six reports: every part there, no cell twice, every cell once, no finding (exit 0; 1 for a part missing, doubled or with findings; 2 for no reports). Anvil Keep does the same in eight parts. The minutes this saves are worked out in [the release process](../docs/release-process.md#what-ci-runs-and-what-it-costs).

- **`checks`** runs on PHP 8.4. It is steps 1 to 5 and 8 to 13 of the table above: composer validate, PHP syntax, code style, compiled views, the tests on SQLite, the schema fingerprint check on a fresh SQLite migrate, the front-end build, the palette contrast check, the Markdown link check, the docs check, the build-template check, the workflow actions check (report only for now), the clock check and the notices check (separate steps there), the check of Omarchy's themes (below; CI only, because it fetches Omarchy's pinned release), the forbidden-content scan, and the composer and npm audits.
- **`tests`** runs the other five test legs: PHP 8.3 against SQLite, MySQL 8.0 and MariaDB 11.8, and PHP 8.4 against MySQL and MariaDB (PHP 8.4 on SQLite is the `checks` job's). MySQL and MariaDB run as service containers that exist only for the job, with passwords that are marked in the file as CI-only. Their database is named `anvil_books_test`. The runs set `ANVIL_TEST_DB`, the `DB_*` variables and `ANVIL_TEST_DB_ALLOW_WIPE=1`, the same values the local scripts copy from the `ANVIL_CI_*` variables.
- **`browser`** builds the front end and runs the two browser tests in `tests/browser` with the runner's own Chrome: the behaviours test (`npm run test:behaviours`: what the page script and the stylesheet do, such as the phone menu, the printed page and the Appearance form staying in step with the sidebar), then the accessibility test (`npm run test:browser`: a sample on pull requests and by hand; every theme, mode and width, in the six parts of `browser-whole`, when the box is ticked and before a release). Neither is in the local CI scripts; run them yourself after `npm run build`, with `ANVIL_PHP` naming PHP if it is not on your PATH. The whole matrix is run on a developer's computer before each commit that touches the screens (`npm run build`, then `npm run test:browser`, with `ANVIL_PHP` naming PHP if it is not on your PATH; about two and a quarter hours on December 23, 2026); that, and the sample on pull requests, is what catches a problem now.
- **`signoff`**, on pull requests only, runs [the sign-off check](#the-sign-off-check) on the commits the pull request adds.

Other files belong with it, and are all started by hand only:

- `.github/workflows/desktop-trial.yml` is the desktop trial. The Linux `folder` job downloads the official FrankenPHP release program (checking its digests and provenance); the Linux `embedded` job builds a second program with the app embedded; the `windows` job downloads the official Windows release and runs the Windows launcher. Each runs the first-run steps, the Caddyfile check, the smoke test, the backup and restore drill and (folder and windows) the update trial; these passed on GitHub in October 2026. The 0.4 install trials are four more jobs: `tarball`, `aur`, `installer` and `docker` (above); the trial passed with them on GitHub on October 28, 2026. Inputs switch jobs off (`run_embedded`, `run_windows`, `run_tarball`, `run_installer`, `run_docker`). It uploads only log files, kept for 3 days.
- `.github/workflows/desktop-package.yml` builds the portable packages with a throwaway key, as a 7-day artifact.
- `.github/workflows/release.yml` runs the whole CI first, then builds a release (the Windows installer, the Linux tarball, the two update packages, `SHA256SUMS`, the bill of materials and the notices) as one 7-day artifact, and publishes nothing; see [docs/release-process.md](../docs/release-process.md). It ran on GitHub on October 27, 2026 (`0.4.0-preview.1`, build only, every job green), when it still built every format; it has not been run in its present shape.

`.github/dependabot.yml` asks for one grouped update pull request a month for each of Composer, npm and the GitHub Actions the workflows use, at most one open at a time for each; Dependabot's security updates, a repository setting, stay on and are not grouped. None of the workflows holds a secret, a token of its own or a signing credential, and all of them can only read the repository (the desktop trial passes the job's automatic read-only token to read the data of a public release).

### The private denylist is not in CI

The denylist lives outside the repository and is never committed, so GitHub cannot read it. The scan there checks file names and secret patterns only; the names and phrases on your private list are not checked. Run the full scan on your own computer before every push, which `ci-local` does when the denylist file is present.

### What a green run means

Every workflow here has run on GitHub (October and November 2026): CI, the desktop trial with its install trials, the Desktop packages workflow and the release workflow. CI's present triggers (a push to `main`, pull requests, nightly, by hand and from the release workflow), its sign-off job and the release workflow's present shape have not been run on GitHub. A green result from the local scripts still shows only that the commands work on one computer: the service containers, the PHP 8.3 runs, the browser job, the Omarchy themes step (which fetches its pinned release) and the action versions are checked on GitHub only. The actions are each at a major version that runs on Node.js 24 (checkout v7, setup-node v7, upload-artifact v7, download-artifact v8, setup-php v2).

## The docs check

`check-docs.php` checks that the docs say what is true today, for a reader who was not there while the project was built. Run it after you change any Markdown file or workflow. CI and the local CI scripts run it.

From the repository root:

```
php scripts/check-docs.php
php scripts/check-docs.php --public-release
```

It reads the Markdown files and the files under `.github/` for:

- **stale statements**: phrases that were true once and are not any more. The list is `STALE_PHRASES` at the top of the script:

  ```
  not yet on GitHub
  Pre-release 0.1
  not run yet
  has not run
  planned; not built or tested
  ```

  Say instead what is true now: what has been tried, and where, or what is still to try.
- **build-diary words**: the codes of decisions in the project's plans, and commits named by their hash. These fail:

  ```
  plan decision, plan decisions, plan scope
  plan R8             the word "plan" and a code (one or two capital letters and a number)
  (P5), (P1 to P10)   such codes alone in brackets
  commit 380773c      the word "commit" and a hash
  ```

  Say what is true now. The history of how it was built belongs in `CHANGELOG.md`, which is not checked.

It reads every text file (not `vendor/`, `node_modules/`, `storage/`, `tests/`, the lock files or the third-party license texts) for:

- **the source address**: `github.com/OWNER`, as `product.json`'s `source.url` names it, may be written in `product.json` only. Pages and classes read it from there (Settings › About does).
- **the contact address**: `product.json`'s `contact.email` is the project's contact address, which `CODE_OF_CONDUCT.md` gives and `SECURITY.md` points to. Until the first public release it is a placeholder, written the same way in those three files. Without `--public-release` the placeholder is a `NOTE:` line and passes. With `--public-release` the check fails while `contact.email` is missing, is not an email address or is still the placeholder, while the placeholder is left in any file, or while `CODE_OF_CONDUCT.md` does not give the address. The release workflow runs it that way for a public release. To set the address: put it in `contact.email`, and in place of the placeholder in `CODE_OF_CONDUCT.md` and `SECURITY.md`.

Fenced code blocks in Markdown are skipped for the first two checks. Output: one line per problem (`file:line: ...`), `NOTE:` lines, then `PASS: ...` or `FAIL: ...`. Exit codes: 0 no problem, 1 at least one, 2 a setup or usage error.

## The sign-off check

`check-signoff.php` checks that every commit of a pull request has a `Signed-off-by:` line, which [CONTRIBUTING.md](../CONTRIBUTING.md#sign-off-your-commits-dco) asks for (the Developer Certificate of Origin). CI runs it on pull requests, with the pull request's base and head commits. To run it yourself before you open one:

```
php scripts/check-signoff.php origin/main HEAD
```

It reads each commit after the first one up to and including the second (`git log BASE..HEAD`), leaving out merge commits. A commit passes when one of its lines starts with `Signed-off-by:` and holds a name and an address in angle brackets, as `git commit -s` writes it. The line is not compared with the commit's author. For each commit that fails it prints its hash and subject, then how to add the line (`git commit --amend -s --no-edit` for the last commit, `git rebase --signoff <the branch you started from>` for several) and `FAIL: ...`. Exit codes: 0 every commit signed off (or none to check), 1 at least one is not, 2 a setup or usage error (not two commits, or a name git does not know).
