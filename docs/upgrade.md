# Upgrading

Status: built for the desktop app (run on real desktop builds by the desktop trial on GitHub, not yet on a person's own desktop); planned for web hosting

This page is the overview of moving to a newer version of Anvil Books without losing data. Checking for updates is always something you start yourself: the app never contacts anyone on its own.

- **The desktop app** installs an update from a package you downloaded, from Settings › Updates or from its launcher. It checks the package's signature and every file in it, makes a backup first, swaps the program folder (your data folder is never touched), runs the database changes, and checks that the new version answers; if it does not, it puts the old version and your books back by itself. The whole sequence, what it refuses and what to do if it cannot be undone are on the [updates](updates.md) page.
- **Web hosting** gets an in-app update later. Until then: make a backup, upload the new version into a new folder, point the site at it, run `php artisan migrate --force`, and keep the old folder. See [updates](updates.md#web-installs).

Which versions you can upgrade from: any older version to any newer one, as long as the package is for your computer and signed with a key your copy trusts. Going back to an older version is not done by an update: it means restoring a backup made by that version (see [going back](updates.md#going-back-to-the-version-before)).

## From 0.5 or before to the ledger

An install set up before setup asked for the currency, the fiscal year and the chart is not sent through setup again, and nothing is written to it by the upgrade. It reads as US dollars, with a fiscal year that starts in January, and it has no chart of accounts. Before you post:

- If the fiscal year should start in another month, change it in Settings › General. It is fixed once anything is posted.
- The currency cannot be changed. An install that should keep its books in another currency is set up again from the start.
- Start the chart on the Accounts page: the standard chart, or an import from a CSV file.

The ledger is unreleased, so no released version makes this move yet. See [accounting](accounting.md).

See also: [updates](updates.md), [backup and restore](backup-restore.md), [databases](databases.md), [release process](release-process.md).
