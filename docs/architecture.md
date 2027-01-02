# Architecture

Status: partly built. The shared platform is built and Anvil Books runs on it. Money is in the shared core; the ledger, invoicing, expenses, their history and their pages are built in Books' own `app/` (unreleased; tested on SQLite, MySQL and MariaDB, except the newest expense pages: see [databases](databases.md)).

This page describes how the code of Anvil Books is organized, for people who want to read or change it. The project is a Laravel application (Laravel is a popular PHP framework) with pages built from Blade templates, assets built with Vite, and hand-written CSS.

## The shared platform and the application

Most of what exists is shared with Anvil Keep, and lives in three Composer path packages inside this repository. [The shared platform](shared-platform.md) describes them in full: the product definition (`product.json`), what each package holds, and how an application registers them.

| Folder | What is in it |
|---|---|
| `packages/core` | `Anvil\Core`: the product definition, the version file, the shared clock (today, this month and shown times in the install's time zone), the schema fingerprint, the guard packs, and money (`Money`, `Currency` and `AmountParser`: whole minor units, exact arithmetic with brick/math). |
| `packages/ui` | `Anvil\Ui`: the design system (the stylesheets, the palettes and the Custom theme, the fonts, the theme scripts), the page layouts and Settings › Appearance. |
| `packages/platform` | `Anvil\Platform`: setup, sign-in, Settings › Branding, Export, Backups and Updates, encrypted backups, export and import, the updater, the desktop scheduler, the health check, the secure headers, the data folder, and the desktop build (`packages/platform/desktop`). |
| `app/` | Books' own code: the ledger (`app/Ledger`: posting, numbering, reversal, the lock and the year close, the fingerprint chain and the ledger check, the chart and the reports), the check of stored documents and files that Settings › About and the command share, with the owner's words for every fault (`app/Checks`), journal drafts, contacts, opening balances, the [search](searching.md) (`app/Search`), the activity history and the words of its [page](history.md) (`app/History`; an action gets its words, its group and its list in `app/History/Kinds`), the ledger's pages (`app/Http`), the setup steps for currency, fiscal year and chart (`app/Install`), the home page, the design page, the user model. |
| `resources/views` | Books' own views: the ledger's pages (`books/`), the home page, the navigation, the setup steps, Books' parts of Settings, the design page and the error pages. |
| `routes/web.php` | Books' own pages. The shared pages' routes are in the packages. |
| `config/anvil.php`, `product.json` | What this product is, and the settings it changes from the platform's defaults. |
| `database/` | The migrations, the expected schema fingerprint and the guard packs. |
| `tests/` | The suite. It proves the shared packages through Books, on SQLite, MySQL and MariaDB. |

The rules in [CONTRIBUTING](../CONTRIBUTING.md) apply to the packages as to the application: no inline script or style, nothing from another site, plain-English names and comments, and every change to `packages/` checked by the whole suite.

See also: [the shared platform](shared-platform.md), [databases](databases.md), [security model](security-model.md), [CONTRIBUTING](../CONTRIBUTING.md).
