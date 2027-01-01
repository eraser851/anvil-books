# The shared platform

Status: built in this repository. Anvil Books runs on it. Anvil Keep runs on a pinned, checksummed copy of `packages/`, taken by its sync script and checked in its CI.

Anvil Books and Anvil Keep are two applications on one platform. The platform is what a person meets in both: the setup wizard, signing in, Settings › Appearance, Branding, Export, Backups and Updates, encrypted backups, export and import, the updater, the desktop scheduler, the health check, the secure headers, the look (themes, fonts, the shell) and the desktop builds for Windows and Linux. It lives in three Composer path packages inside this repository, and it takes every name it shows from the product that uses it. This page says where the line between the platform and an application runs, so that a change lands once.

See also: [architecture](architecture.md), [configuration](configuration.md), [the desktop build](../packages/platform/desktop/README.md).

## The product definition

Each application describes itself once, in `product.json` at the root of its repository. Nothing in the packages names a product.

| Field | Books | What reads it |
|---|---|---|
| `key` | `books` | The short id written into `install.json`, export manifests, backup headers and update manifests. An install refuses an export, a backup or an update made by another product. |
| `name` | `Anvil Books` | Page titles and headings, messages, the desktop menu entry, shortcut and README. `ANVIL_PRODUCT_NAME` can change it for one install. |
| `id` | `anvil-books` | File names (`anvil-books-backup-…`, `anvil-books-export-…`, `anvil-books-0.3.0-windows-x86_64.zip`), the top folder of a package, the Linux runner (`anvil-books-run`), the menu entry and the user service. |
| `summary` | `Free, open-source bookkeeping that runs on your own computer.` | The Linux menu entry, the packages' README, the web manifest and the line on the sign-in and setup pages' panel. |
| `palette`, `theme`, `accent` | `harbor`, `system`, `#1d5fbf` | The look a new browser starts with, and the starting color of the Custom theme. `ANVIL_PALETTE`, `ANVIL_THEME` and `ANVIL_ACCENT` override them, and the owner's look for everyone (Settings › Appearance, `appearance.json` in the data folder) overrides those. The palette may not be `terminal`, `hearth`, `custom` or `omarchy`. |
| `desktop.data_folder` | `anvil-books` | The desktop app's data folder (`%LOCALAPPDATA%\anvil-books`, `~/.local/share/anvil-books`). |
| `desktop.port` | `48080` | The desktop app's loopback port. Keep uses 48081, so both can run on one computer. |
| `desktop.trial_setup` | `{"currency": {"currency": "USD"}, "fiscal-year": {"fiscal_year_start_month": "1"}, "chart": {"chart": "template"}}` | The answers the desktop trial's smoke test gives the product's own setup steps. |
| `words.data` | `books` | What a person keeps in the app, in sentences such as "your books were restored". |
| `words.organization` | `business` | What setup and Settings › Branding ask the name of ("Your business", "Business name"). Keep: `household`. |
| `words.organization_help` | `As you want it to appear on your documents later.` | The hint under that name. Optional. |
| `words.prerelease` | `The ledger, invoicing, expenses, bills, bank import, recurring documents and estimates are built; the rest is not built yet.` | A sentence the setup page adds while the product is a pre-release. Optional. |
| `words.summary_accent` | `own` | The word of `summary` the sign-in and setup panel sets in the sidebar's accent. Optional. |
| `source.url`, `source.version_url` | the project's address, and the address of one version's source with `{version}` where the version goes | Optional. Settings › About links to the source code of the running version (the license gives everyone who uses the app the right to it), so no page and no class names the address. Both must be `https` addresses. |
| `transfer.excluded_tables` | none | Tables of the product's own that an export and a backup leave out, each with the reason. Every other table travels; Laravel's runtime tables never do. |
| `icons.folder`, `icons.tile` | `resources/icons`, `#0b2a4f` | Optional. The product's icons and its tile color: `/favicon.ico`, `/icons/<file>` and the web manifest (`/manifest.webmanifest`), the small icon in the sidebar, the mark and the tiled icon on the sign-in, setup and error pages. `ProductDefinition` checks that the folder holds every file of `ICON_FILES` (`<id>.svg`, `<id>-small.svg`, `<id>-mark.svg`, the PNGs from 16 to 1024 px, `<id>.ico` and `favicon.ico`) and that each PNG is the size its name says. A product without the block has no icons. |

`config/anvil.php` reads the file with `Anvil\Core\ProductDefinition`, which refuses a missing or wrong field and names it, so `config('anvil.*')` is the one place the running code asks; `Anvil\Core\Product` reads it back (`Product::name()`, `id()`, `key()`, `version()`, `word()`). The version is not in `product.json`: every build writes it into `RELEASE.json` in the app (`Anvil\Core\ReleaseFile`, `config('anvil.version')`; a checkout has none).

The desktop build reads the same file (`packages/platform/desktop/product.php`, through `product.sh`), so the launcher, the runner, the menu entry, the packages and the desktop trial are all rendered from it.

## The packages

| Package | Namespace and views | Holds |
|---|---|---|
| `packages/core` | `Anvil\Core` | The product definition and the version file, the shared clock (below), the schema fingerprint, the guard packs, and money (`Money`, `Currency` and `AmountParser`: whole minor units, exact arithmetic with brick/math). The ledger itself is Books' own, in its `app/`. |
| `packages/ui` | `Anvil\Ui`, views `anvil-ui::…` | The design system: the tokens, shell and component stylesheets (`resources/css`), the fonts, the twelve palettes and the Custom theme, contrast checks, the theme scripts (`resources/js`), the page layouts (`anvil-ui::layouts.base`, `.app`, `.plain`), the `<x-anvil-ui::field>` component, Settings › Appearance, the Custom theme's stylesheet and `anvil:contrast`. |
| `packages/platform` | `Anvil\Platform`, views `anvil-platform::…` | The setup wizard (with import and restore instead of an owner), signing in and out, Settings › Branding, Export, Backups and Updates, encrypted backups with key files (and the application's secrets, sealed inside them), retention, the schedule and the catch-up, export and import, PDF documents (with dompdf), the readers of bank statement files, the updater, the desktop scheduler (`anvil:scheduler`), the health check at `/up`, the secure headers, the data folder and its settings, the other `anvil:` commands (setup code, schema fingerprint, guard packs), the branding script, and the desktop build (`desktop/`: the launcher, the runner, the portable packages and the desktop trial). |

Each package has a service provider (`Anvil\Ui\UiServiceProvider`, `Anvil\Platform\PlatformServiceProvider`) that registers its configuration defaults (`config/anvil.php` of the package, merged under `anvil`), its views, its routes (`routes/web.php` of the package, in the `web` group), its commands, its rate limits, its gates and its schedule entries. An application can replace any view by putting a file of the same name under `resources/views/vendor/anvil-ui/` or `resources/views/vendor/anvil-platform/` (Laravel's own rule). There are no translation files yet: the text is English, in the views and classes.

The platform uses the design system and the core; the design system uses only the core. The design system learns the install's accent color through `Anvil\Ui\InstallAccent`, which the platform binds to its Settings › Branding.

The `anvil:` command names, every address (`/install/…`, `/login`, `/logout`, `/settings/…`, `/up`, `/branding/logo`, `/appearance/custom.css`) and every route name are the platform's, and the same in every application.

## The clock

An install has one time zone (Settings › General, asked at setup; `timezone` in `settings.json`). What is stored does not follow it: a date is a plain date, a moment a UTC timestamp, and `config('app.timezone')` stays `UTC`. Three things do follow it, and `Anvil\Core\Clock` is the one place a product asks for them:

| Ask | For |
|---|---|
| `Clock::today()`, `Clock::date()`, `Clock::isToday($date)` | which date is today (the date a new entry starts with, what is due today) |
| `Clock::month()`, `Clock::monthStart()`, `Clock::monthEnd()`, `Clock::isThisMonth($date)` | which month this is (this month's budget, this month's report) |
| `Clock::now()`, `Clock::local($stored)`, `Clock::shown($stored)` | this moment, and a stored moment, on the install's clock, for showing |
| `Clock::utc()` | a timestamp that is stored. It never decides what today is. |
| `Clock::zone()` | the time zone's name, or `UTC` when none is set |

A direct `now()`, `today()`, `Carbon::now()`, `date()` and the like in `app/`, `routes/`, the views, the migrations or a package is refused by `php scripts/check-clock.php`, which CI runs: at 11 p.m. in Chicago those say it is already tomorrow. A line that only stamps a moment for storage can ask `Clock::utc()`, or be allowed with a `clock-ok:` comment and its reason (see [scripts](../scripts/README.md#the-clock-check)). The platform tells the clock where the time zone is (`Clock::zoneFrom()`, in `PlatformServiceProvider`), and its own pages use it: the sidebar's backup line, the Backups and Updates pages' times, the printed page's top line, and the daily backup's time when `ANVIL_BACKUP_TIMEZONE` names no other clock.

## Stored files

A product that keeps files besides its tables (Keep's receipts) registers a **store** for them in its `config/anvil.php`:

```php
'transfer' => [
    'excluded_tables' => $product->excludedTables,
    'file_stores' => [
        'attachments' => ['max_bytes' => 10485760],
    ],
],
```

- A store is the folder of the data folder with its name. Its name is a lower-case word (a letter, then letters, digits and underscores, at most 32 characters), never one the data folder already uses (`backups`, `branding`, `exports`, `tmp`, `update` and a few more; see `Anvil\Platform\Files\FileStores::RESERVED`). `max_bytes` is the largest new file it takes, from 1 byte to 1 GiB. It applies only when a file is stored for the first time: a file already in the store always goes into a backup, and a restore or an import puts back every file it holds, so lowering the limit never refuses an older backup.
- `Anvil\Platform\Files\FileStore` keeps the bytes: `put()`, `putFile()` and `putStream()` store a file under the SHA-256 of its bytes and return it (the same bytes are stored once), `read()`, `has()`, `matches()` (still the bytes its name says), `delete()` and `hashes()`. Files are written whole under a temporary name and renamed, private to the owner. `FileStores::find('attachments')` gives a registered store.
- **What a file is, which rows use it, when it may be deleted** (a file no row uses), the types it accepts and any re-encoding are the product's own. The platform only keeps bytes and carries them.
- An export and a backup carry every file of every registered store, and an import or a restore puts each back and checks it against its name (see [stored files](backup-restore.md#stored-files)). An install refuses an archive with files of a store it does not register.
- Books registers two: `documents`, for issued invoices' and credit notes' PDFs (see [databases](databases.md#invoicings-tables)), and `receipts`, for the files kept with expenses and transfers (see [databases](databases.md#expenses-tables)); the platform's own tests register one that exists only in the tests.

## Statement files

`Anvil\Platform\Statements` reads the statement files banks give: OFX and QFX, in the tag form (OFX 1.x) and the XML form (OFX 2.x), and CSV. It only reads. It takes the file's bytes and gives back what the bank wrote, or the reason it cannot be read; it asks nothing of the database, the clock, the session or the disk, and stores nothing. In Books, `App\Banking\StatementIntake` uses it to read a file for an account (see [databases](databases.md#bank-tables)), and its page is Bank's Import a file.

```php
$result = (new StatementReader)->read($bytes, new ReadLimits(maxBytes: 5242880, maxLines: 20000), 'USD', $answers);
```

The third argument is the currency for a file that names none. The fourth is a person's answers about a CSV file's columns, or null. The result is one of two:

- A **`StatementRefusal`**: `reason` (one of its constants, all in `StatementRefusal::REASONS`), and, where they apply, `fileLine` (the file's own line, from 1, the column names counted), `number` (which transaction, in an OFX file), `text` (what could not be read, at most 60 bytes), `limit` and `csv` (how the columns were taken). `sentence()` says it in plain words that name no product and never repeat `text`. A caller that shows `text` escapes it: it comes from the file.
- A **`StatementFile`**: `format` (`csv`, `ofx` or `qfx`), `encoding`, the bank's name and id where given, `statements`, `leftOut` and, for a CSV file, `csv`. Each `AccountStatement` has its `kind` (`bank` or `card`; null for CSV), its `account` (bank id, account number and type as written), `currency`, the stated period, the bank's balance and its date, `signsLookReversed`, and its `lines`. A `StatementLine` has its number, its line in the file, its date, its signed amount in the currency's smallest unit, description, memo, check number, the bank's own id, its type and, for CSV, the balance beside it.

What it promises:

- **The content decides what a file is**, never its name.
- **Encodings.** UTF-8 with or without its mark, UTF-16 with its mark, and Windows-1252. The encoding an OFX header or XML declaration names is taken at its word, but for one case banks produce: a header that says Windows-1252 over text that is valid UTF-8 is read as UTF-8. Any other is refused, by name where the file gives one.
- **Every line or none.** A date or an amount that cannot be read refuses the file and names the line. So does an OFX file that stops before its end, or whose tags are broken where a line could be lost.
- **As the bank wrote it.** A date is the day in the file: the first eight digits of an OFX posted date, with no time zone applied. Signs are not turned. An empty description stays empty, and an id used twice comes back twice.
- **No guess where a file reads two ways.** Dates that fit both month first and day first, a decimal mark that could be either, or two columns that could be the amount are named in `csv->asks`; `needsAnswers()` is then true and there are no lines. With a point as the decimal mark, `12.345` is refused in a currency with cents, never read as thousands.
- **A CSV balance** is only from a balance column, on the line with the latest date. Where the file does not show which line of that day is the last, there is none.
- **Bad files are safe.** No file makes it throw, warn or run on. The largest file it is meant for (5 MB, 20,000 lines) is read in about a second, within PHP's usual 128 MB of memory.

What the caller must do:

- Set the limits, and refuse a currency that is not its own: the reader returns the currency, on the statement and on a line that has another.
- Hash the account number and keep only `lastFour()` in the clear. The reader returns the whole number and keeps nothing.
- Set the kind and the account against the account the person chose. An OFX file can hold several statements, more than one of the same account included.
- Ask when `needsAnswers()` is true: show `csv->firstRows` and `csv->columns` (the guess), and read the same bytes again with a complete `CsvAnswers`. `CsvAnswers::toArray()` and `fromArray()` are for keeping them; kept answers are used only under the same headings in the same order, and `csv->answered` says whether they were.
- Ask when `signsLookReversed` is true (every line the bank calls a debit is above zero).
- Say what `leftOut` counts: investment accounts, statements the bank marked as failed, pending lines, and balances that could not be read.
- Decide about a line of zero, a repeated or missing bank id, a line that takes back or replaces an earlier one (`correction` and `correctsId`), and long texts: the reader sets no length.

A CSV file whose amounts have no sign, with the words "debit" and "credit" in a column of their own, is not understood: the amounts come back as written, all above zero.

## Secrets in a backup

A product that keeps a secret which must come back with a restore, and must never be in an export (Keep's wrapped vault key), registers a **keeper** for it, by name, in its `config/anvil.php`:

```php
'backup_secrets' => [
    'vault_key' => App\Vault\VaultKeyKeeper::class,
],
```

`backup_secrets` is a key of its own at the top of `anvil`, so an application that sets `backup` does not lose it. The keeper is made by the container and implements `Anvil\Platform\Backup\SealedSecretKeeper`:

```php
public function secretForBackup(): ?string;
public function restoreSecret(?string $secret, Illuminate\Database\Connection $database, Anvil\Platform\Transfer\FileChanges $files): void;
```

- **A backup** calls `secretForBackup()` on every keeper and carries what each gives (1 to 4096 bytes; `null` for nothing yet) inside its encryption, as `data/secrets.json`. An export never asks.
- **A restore** calls `restoreSecret()` on every keeper, once: with its bytes, or with `null` when the backup carries none for it (an older backup, or one made before there was anything to keep). It is called only after the backup was opened with its key and every check passed, **inside the restore's transaction**, after every row and stored file is in place and before the install is marked installed.
- **Use the connection it is given** for any row, not `DB::` (on the setup pages that is not the default connection), and write any file with `$files->write($path, $bytes)` (or call `$files->remember($path)` before you write it yourself), so it is put back if the restore is undone.
- **To refuse,** throw. The whole restore is undone and nothing is kept; the message of an `Anvil\Platform\Transfer\TransferException` is shown to the person as it is, and any other error as "The import failed and was undone", with its kind in the log. A backup with a secret the install has no keeper for is refused before anything changes.
- **Names:** a lower-case word (a letter, then letters, digits and underscores, at most 32 characters). At most 16 keepers.
- Books registers none; its tests register one that exists only in the tests. See [application secrets in a backup](backup-restore.md#application-secrets-in-a-backup) for the format and what a restore refuses.

## PDF documents

`Anvil\Platform\Pdf\PdfRenderer` turns an HTML document the application made into the bytes of a PDF, on the server, with [dompdf](https://github.com/dompdf/dompdf) (LGPL-2.1, a dependency of `anvil/platform`):

```php
$pdf = app(PdfRenderer::class)->render($html, $printCss);                        // US Letter, portrait
$pdf = app(PdfRenderer::class)->render($html, $printCss, paper: 'a4', orientation: 'landscape');
$pdf = app(PdfRenderer::class)->render($html, $printCss, at: $issuedAt);         // the same bytes every time
```

`render(string $html, string $css = '', string $paper = 'letter', string $orientation = 'portrait', ?CarbonInterface $at = null): string` returns the PDF, or throws `Anvil\Platform\Pdf\PdfException` with a plain message (dompdf's own message, which can quote the document, goes nowhere; the log gets its kind). `PdfRenderer::paperSizes()` lists the paper names, and `PdfRenderer::isAvailable()` says whether dompdf is installed.

- **Nothing is fetched and no file is read.** Remote resources are off, and the only address dompdf may open is a `data:` URI. An `http:`, `https:` or `file:` stylesheet, `@import`, image or font is refused before any request is made: an image is drawn as dompdf's "broken image" box, the rest is left out. Put a logo in as a `data:` URI.
- **No script runs:** embedded PHP (`<script type="text/php">`) and the PDF's own JavaScript are both off.
- **One font that ships with dompdf, DejaVu Sans,** is the default (Unicode, embedded as a subset). A font family dompdf does not have falls back to it.
- **The CSS** passed in is read as author CSS before the document's own `<style>`, with the `print` media type, so `@media print` rules and `page-break-*` apply.
- **Working files** (font metrics, font subsets, image copies, a font the document brings in from a `data:` URI) go into a private folder made for each render in the data folder's `tmp`, and the folder is deleted afterwards. Nothing is written next to dompdf's own files, and no render sees a font another one brought.
- **The same every time.** A PDF has two things that usually differ on each run: its dates and its file identifier. The dates are `$at` (now, in UTC, when it is not given), and the identifier is worked out from the inputs and `$at`. So the same HTML, CSS, paper and `$at` give the same bytes; give a document's issue time as `$at` to make it again exactly as issued.
- **Escape what people typed** in the HTML, as for a page (Blade's `{{ }}`). The PDF is a file that is downloaded; the page's Content-Security-Policy does not apply to it and is not changed for it, because the HTML is never served to a browser.
- **Not made:** tagged (accessible) PDF, a document language, PDF/A.

Books makes no PDF yet.

## How an application uses it

1. `composer.json` requires `anvil/core`, `anvil/platform` and `anvil/ui` from the `packages/*` path repository.
2. `bootstrap/providers.php` lists `Anvil\Ui\UiServiceProvider`, then `Anvil\Platform\PlatformServiceProvider`, after the application's own provider.
3. `bootstrap/app.php` hands the middleware and the exception handling to the platform: `Anvil\Platform\Wiring::middleware($middleware)` and `Anvil\Platform\Wiring::exceptions($exceptions)`. That puts the secure headers first on every response, then the refusal of a host name the install is not served under (`ANVIL_HOST`) and of a request over 10 MB anywhere but the three upload addresses, the setup guard first in the `web` group, the sign-in redirects, the cookie and trimming exceptions, and the friendly answer to an upload that is too big. The provider also reads the trusted proxies (`ANVIL_TRUSTED_PROXIES`).
   - **The owner's pages.** General, Branding, Export, Backups and Updates are for the owner only, each behind a gate of its own (`manage-general`, `manage-branding`, `manage-export`, `manage-backups`, `manage-updates`), and so is the look for everyone (`manage-appearance`). The application's navigation shows each link only to someone who may use it (`@can('manage-export')` and so on).
4. `product.json` and `config/anvil.php` describe the product (above). The platform's own settings (the data folder, backups, updates, payments, the logo, the setup steps) have their defaults in `packages/platform/config/anvil.php`, and the design system's (the palettes, the navigation) in `packages/ui/config/anvil.php`; a key the application sets wins.
5. `resources/css/app.css` imports the fonts and the stylesheets of `packages/ui`: the tokens, the base, the shell, the components, the look (`look.css`, the cards, fields, buttons and tables as the 0.6 mockups draw them), the ledger's components (`figures.css`: chips, the amount table, statements, the entry form, the balance bar, checklists, figure rows, phone tables and the rest, each shown on the design page) and the print rules last; `resources/js/app.js` imports the theme scripts of `packages/ui` and the branding and time zone scripts of `packages/platform`; `vite.config.js` also builds `packages/ui/resources/js/theme-init.js`, which the layout loads first, before anything is drawn.
6. The application provides:
   - a route named `home` (the first page after signing in), whose view extends `anvil-ui::layouts.app`;
   - its navigation, the view named by `config('anvil.views.navigation')` (without one, the layout lists the home page and Settings › Appearance). Optionally `config('anvil.views.settings_navigation')`, a view the layout puts at the top of the page (Books lists the settings pages there, as a row of links), `config('anvil.views.about')`, a view Settings › About includes at its top (Books shows the ledger check there), and `config('anvil.views.general')`, a view Settings › General includes before its time zone (Books shows the currency and the fiscal year there). Optionally, too, the page that searches: `config('anvil.search')` names its `route` (which takes what was typed as `?q=`), a `label` and a `gate`, and the top line of every page then has a box that opens it, for whoever the gate lets in (Books searches the books); without it the top line is as it is. The layout's icons are `Anvil\Ui\Icon::svg(name)`, inline SVG with no remote load. The platform's pages it can link to: `general.edit` (owner only), `appearance.edit`, `branding.edit`, `export.show`, `backups.show`, `updates.show` and `about.show` (everyone who is signed in);
   - its own setup steps, if it has any, in `config('anvil.install.steps')` (below);
   - its error pages (`resources/views/errors/`, extending `anvil-ui::layouts.plain`), because Laravel looks for those in the application;
   - the user model that `auth.providers.users.model` names, with `name`, `email` and `password` (`email` is what a person signs in with: an email address, or a plain sign-in name in lower case, up to 190 characters).

## Tables on a phone

A table with the class `rtable` (`figures.css`, up to 900 pixels wide) or `table-stack` (`components.css`, up to 700) stacks each row into a block, every cell under its column's name (`data-label`). Where one amount is plainly what the row is about, name its cell:

```html
<td class="num main-amount" data-label="Amount">25.00</td>
```

That cell then stands at the top right of the block, beside the row's first line, with its column's name in small under it. The first line is the cell marked `lead` in an `rtable` (in a total row, the one marked `full`), and the first cell in a `table-stack`.

- **Opt in.** A table that names none is laid out as before. Mark one cell a row, and the same column in the whole list. A row with two amounts of equal weight (a debit and a credit, charged and paid) names none.
- **Nothing moves for a screen reader or the keyboard.** Only the place on the screen changes: the cell is read where it stands in the row, its column's name first.
- **Something above the name,** such as a tick box on a line of its own: set `--main-row: 2` on the row.
- An empty cell is left out, as before.

The design page shows both kinds (Settings › Design system).

## The app lock

The platform has the app lock (Settings > Security; see [the security model](security-model.md#the-app-lock)): `Anvil\Platform\Lock\AppLock`, the `LockWhenIdle` middleware (added to the web group by `Wiring`), the lock page and its routes (`lock.show`, `lock.unlock`, `lock.now`, `lock.status`), Settings > Security (`security.edit`, for everyone signed in; the lock's part of it and its form, `security.update`, are behind the `manage-security` gate), "Lock now" (the lock button in the shared layout's top line), and the page script `packages/platform/resources/js/lock.js`. An application does two things of its own: imports the script in its `resources/js/app.js`, and links Settings > Security in its navigation, for everyone signed in.

The platform also changes and resets passwords (`Anvil\Platform\Password`; see [passwords](security-model.md#passwords)): the form in Settings > Security (`security.password.update`), the desktop app's page for a forgotten one (`password.reset`, `password.reset.store`, and `password.reset.open`, which takes the one-time pass from the launcher's local page and has neither a session nor a forgery token), `php artisan anvil:password:reset`, and the `EndOldSessions` middleware (added to the web group by `Wiring`), which ends every session whose password has changed since. An application does two things of its own:

- It shows the notice after a reset on its first page: its controller passes `ResetNotice::take($request)` (null when there is none; taking it uses it up), and its view includes `anvil-platform::partials.password-reset-notice` with it as `reset`.
- If it keeps a history, it listens for `PasswordWasChanged` and `PasswordWasReset`. Both are sent inside the database transaction that sets the password, so a listener that writes to the same database is saved with it or not at all, and a listener that throws stops the change. They hold the account's id and name, and for a reset how it was done (`menu`, `server` or `computer`); never a password or a hash.

**The business's details.** Settings › Branding saves the name and the address of the business or household. A product that prints documents says where in `config('anvil.documents.printed_on')` (`null` in the platform's own config: none), as words that end the sentence "Printed under the address on …"; then the page also has a phone and an email, `settings.json` may hold them (`SettingsStore`, by the rules in `Anvil\Platform\BusinessContact`), and the product reads them from `SettingsStore::business()`. In a product that prints none, the page has neither, looks at neither, and a settings file with one is refused. If a product keeps a history, it listens for `BusinessDetailsWereChanged`, which holds only what changed, before and after. It is sent inside a database transaction that the file is saved in, so a listener that writes to the same database is saved with it or not at all.

## The setup steps

The wizard is welcome (with the setup code), database, owner, then the product's own steps, then the review. `config('anvil.install.steps')` lists the product's steps in order; each is a class that implements `Anvil\Platform\Install\SetupStep`: its name (its routes are `install.<name>` and `install.<name>.store`, behind `install.step:<name>`), the words the welcome page uses for it, the field of `settings.json` it saves (and how that field is checked when it is written, imported or restored), its row on the review page, and an optional sentence for "What finishing does".

- The platform has one: `Anvil\Platform\Install\OrganizationStep` (`business`), the name and address of the business or household, worded from `words.organization`. Its page also asks for the install's time zone, which is saved as a field of its own (`timezone`), not as part of `business`.
- Books adds three, so its setup has seven numbered steps after the welcome page (database, owner, business, currency, fiscal year, chart of accounts, review): `App\Install\CurrencyStep` (`currency`, saved as `currency`, one of nine ISO codes), `App\Install\FiscalYearStep` (`fiscal-year`, saved as `fiscal_year_start_month`, 1 to 12) and `App\Install\ChartStep` (`chart`, saved as `chart_of_accounts`). Their pages, form requests and views are Books' own.

**Doing something as setup finishes.** A step may also implement `Anvil\Platform\Install\FinishesSetup`: `finishSetup(mixed $value)` is called with the step's saved value inside the same transaction that creates the owner, after the owner is written, with the default connection switched to the database setup chose. It throws `Anvil\Platform\Install\InstallException` to stop setup; then nothing is kept (no owner, no `settings.json`, no `install.json`) and the review page shows its message. Books' chart step starts the chart there (`App\Ledger\StarterChart::start()`: the 40-account template, the two required accounts, or nothing for `import-later`), and refuses a database that already has a chart; the fiscal-year step refuses a month other than January when the database already holds posted entries. A step that does not implement it is unchanged.

**An install set up before a step existed** has no field for it in `settings.json`. Books reads a missing `currency` as `USD` and a missing `fiscal_year_start_month` as `1` (`App\Support\BooksSettings`), writes nothing, does not send anyone through setup again and does not start a chart. `Anvil\Platform\SettingsStore::updateProductField()` saves one product field later (Books' Settings › General uses it for the fiscal year), checked by its step like any other write.

Import and restore stay where they were: links on the owner step, open once the database is chosen, closed for good when setup has finished. A step that the product does not list never opens, even if its route exists.

## What stays in an application

Its own features (for Books: the ledger, its setup steps and Settings › General's books panel, and its pages: the journal, accounts, contacts, opening balances, reports and close the books), its home page and navigation, its design page, its error pages, its migrations, `database/schema-fingerprint.json` and its guard packs, `product.json`, `config/anvil.php`, its workflows (`.github/workflows`, which run the desktop build from `packages/platform/desktop`), its Docker files (`build/docker`) and its release scripts (`scripts/bill-of-materials.php`, `scripts/sign-release.php`). The Docker files and the release scripts name no product either: they read `product.json`, so another application copies them as they are.

## The tests

Books' suite is the proof of the shared code: every change to `packages/` passes it on SQLite, MySQL and MariaDB, with the forbidden-content scan and the desktop trial, before Keep takes a copy. The tests stay in `tests/` because they exercise the platform through Books (its routes, its user model, its product definition). `tests/Unit/ProductDefinitionTest.php` and `tests/Feature/Install/SetupStepsTest.php` also run the platform as another product would: with only the platform's setup step and its own words. The statement readers have plain tests in `tests/Unit/Statements`, which need no application, with sample files in `tests/Support/Statements/files` (invented banks and shops, kept byte for byte by `.gitattributes`). They also read every file of the bank fixture, `tests/Support/LarkspurBank`. One test damages the samples 2,000 times from a fixed seed; `ANVIL_STATEMENTS_SEED` and `ANVIL_STATEMENTS_TRIES` run other damage or more of it (50,000 take about 20 seconds), with `php artisan test --filter DamagedStatementFilesTest`. No workflow sets them yet.

## Taking the platform into another application

What another application (Anvil Keep) copies, and what it writes itself:

- **Copied as they are** (and locked by checksums): `packages/core`, `packages/platform` (with `desktop/`) and `packages/ui`.
- **Written for the application,** following Books' files of the same name: `product.json`; `config/anvil.php` (the product's keys, `views.navigation` (and optionally `views.settings_navigation`, `views.general`, `views.about` and `search`) and `install.steps`); `bootstrap/providers.php` and `bootstrap/app.php` (steps 2 and 3 above); `resources/css/app.css`, `resources/js/app.js` and `vite.config.js` (step 5); its home route and view, its navigation view and its error pages; and, for the desktop, its own copies of the workflows `desktop-trial.yml`, `desktop-package.yml` and `release.yml`.
- **Copied as they are, outside `packages/`:** `build/docker/` and `scripts/bill-of-materials.php` and `scripts/sign-release.php`, which take every name from `product.json` and `composer.json`.
