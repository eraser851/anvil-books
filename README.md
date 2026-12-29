# Anvil Books

Anvil Books is a free, open-source app for bookkeeping, invoicing and proposals. It is for freelancers, consultants, creative studios and small service businesses: one person, or a small team, who want to own their books and their software, run it on their own computer or their own web space, and never pay a subscription.

Anvil Books is not affiliated with any other product or company named Anvil.

> **Pre-release. Nothing is installable yet.**
>
> This repository holds the starting structure of the project and its documentation. There is no download and no release. The first public release will offer two formats: the Windows installer and the Linux tarball. Those two, and the formats that are not yet released (a portable ZIP for Windows and Linux, an AUR package and a Docker image), can be built by the project's own workflows as previews, and nothing has been published. What works so far is first-run setup (locked by a setup code) and signing in, on SQLite, MySQL and MariaDB; settings for how the app looks (themes and fonts, your business name, logo and accent color); and export and import, which together move an install's data to another install of the same version; and encrypted backups, which can be made by hand or every day, checked, and restored. The ledger and its pages are built for version 0.6, which is unreleased: journal entries with drafts and reversals, a chart of accounts, contacts, opening balances, the trial balance, general ledger, balance sheet, income statement and receivables and payables by contact, and closing the books (see [accounting](docs/accounting.md)). Invoicing is built for the same version, with its pages: invoices from draft to issued with their PDFs, customers, items and sales tax rates, payments, credit, refunds, credit notes, write-offs and voids, a customer's own page, receivables and aging, statements and the sales tax summary (see [invoicing](docs/invoicing.md), [sales tax](docs/sales-tax.md) and [accounting](docs/accounting.md#sales)). Expenses are built too, with their pages: expenses with their receipts, vendor refunds, transfers and card payments, sales tax payments, vendors and what each was paid in a year (see [expenses](docs/expenses.md)). All of it is unreleased, and tested on SQLite, MySQL and MariaDB (see [databases](docs/databases.md)). Bank statements are built for version 0.9, with their pages: an account's bank start, bringing in a statement file or a typed line, matching those lines, recording from them, bank rules, deposits and reconciling a statement (see [accounting](docs/accounting.md#bank)). They are unreleased too ([databases](docs/databases.md#what-only-a-server-shows) says what has run on MySQL and MariaDB). Vendor bills are built for version 0.11, with their pages: recording a bill, paying one or several, vendor credits, voids, and what you owe by vendor and by age (see [bills](docs/bills.md)). Recurring documents are built for version 0.12, with their pages: a schedule reminds you of a bill, an expense, an invoice or a journal entry that comes round and fills it in, and a journal entry can be posted together with its later reversal (see [recurring documents](docs/recurring.md)). Bills and recurring documents are unreleased, and the pages of schedules are tested on SQLite only. The rest is not built. Everything on this page marked "planned" is a plan, not a feature. Do not use it to keep real books.
>
> Version numbers will start at 0.1.0, and everything before 1.0 is pre-release: it may change without notice.

These pictures are of Larkspur Piano Service, the made-up business of the project's tests, in the Harbor theme, with the clock held at July 31, 2027. They were taken on December 22, 2026. Every customer, vendor and amount in them is invented.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/books-home-dark-desktop.png">
  <img src="docs/images/books-home-light-desktop.png" width="820" alt="Home on July 31, 2027: $1,113.36 owed to the business, $1,263.36 overdue and $150.00 of credits; $2,042.19 out this month and $1,450.45 last month; the books closed through June 30, 2027, nine entries dated July, $4,897.65 in checking and $125.00 owed on the credit card, above a list of the most overdue invoices.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/books-invoice-dark-desktop.png">
  <img src="docs/images/books-invoice-light-desktop.png" width="820" alt="Invoice INV-1046 to Hollis Academy of Music, issued February 10, 2027 and overdue: six piano tunings at $165.00 and four hammer felts at $18.75, no sales tax because the customer is tax-exempt, a total of $1,065.00, and $415.00 still open.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/books-expenses-dark-desktop.png">
  <img src="docs/images/books-expenses-light-desktop.png" width="820" alt="Expenses for May 2027, ten documents with one void: each with its date, vendor, the account it was paid from, the account it was for, its receipt and its amount, from $12.00 of bank fees to an owner's draw of $2,000.00. A void of $48.00 is crossed out and a vendor's refund is minus $69.60.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/books-expenses-dark-phone.png">
  <img src="docs/images/books-expenses-light-phone.png" width="300" alt="The same expenses on a phone: each document is a short labelled list of its date, vendor, accounts, receipt and amount, with the void of $48.00 crossed out.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/books-sales-tax-dark-desktop.png">
  <img src="docs/images/books-sales-tax-light-desktop.png" width="820" alt="Sales tax for April to June 2027 at 8.25%: $61.00 of taxable sales, $20.00 of exempt sales and $1,485.00 of non-taxable sales, $5.04 of sales tax charged, and the same figures month by month.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/books-income-statement-dark-desktop.png">
  <img src="docs/images/books-income-statement-light-desktop.png" width="820" alt="The income statement for January to March 2027: $3,285.60 of income from tuning, repairs and parts, $850.00 of workshop rent, and a net income of $2,435.60.">
</picture>

That is one theme of twelve: [branding and themes](docs/branding-theming.md#four-of-the-themes) shows the same page in four others.

## What it is meant to do

All of this is planned. The ledger (the double-entry accounting below), invoicing and expenses are built and unreleased. So are bank statements (bringing in the bank's lines, matching them, bank rules, deposits and reconciling), vendor bills, and recurring documents (schedules that remind you and fill in the form), with their pages. The rest is not built or verified.

- Invoices, estimates and proposals, with PDFs on US Letter paper. (Invoices, credit notes, receivables and aging, customer statements and a sales tax summary are built and unreleased: see [invoicing](docs/invoicing.md) and [sales tax](docs/sales-tax.md). Estimates, the answers to them and their way to an invoice are too, and have been tested on SQLite only: see [estimates](docs/estimates.md). Proposals are not built.)
- Payments, credits, expenses and vendor bills. (Customer payments, credit and refunds are built with invoicing. Expenses are built and unreleased: recording, listing and voiding them, their receipts, vendor refunds, transfers and card payments, sales tax payments, vendors and what each was paid in a year, with CSV files: see [expenses](docs/expenses.md). Vendor bills are built and unreleased too: see [bills](docs/bills.md).)
- Importing bank statements and matching them to your records (reconciliation). (Built and unreleased, from files you choose and lines you type; there is no connection to a bank: see [accounting](docs/accounting.md#bank).)
- Double-entry accounting: a chart of accounts, journal entries and the standard financial reports. (The ledger is built and unreleased: see [accounting](docs/accounting.md).)
- Recurring invoices and payment reminders. (Schedules that remind you of a bill, an expense, an invoice or a journal entry that comes round, and fill it in, are built and unreleased: see [recurring documents](docs/recurring.md). Payment reminders are not built.)
- Time tracking, loans, equipment and year-end preparation.
- Backups of your whole install. (Encrypted backups, a daily schedule with a catch-up for a missed day, saving a copy of the key, checking a backup and restoring one, on the command line or on the setup pages, already work, as do a full export and an import of it into another install of the same version: see [backup and restore](docs/backup-restore.md).)

## Principles

These are settled. They guide every decision, and the project's review rules enforce them.

- **Free and open source, with no paywall.** No feature sits behind a payment.
- **You own your data.** You can export everything in plain formats and move it between installs.
- **No telemetry and no ads.** The app does not phone home. Any check for updates is something you start, and it is documented.
- **Money is exact.** Amounts use exact decimal math, never floating point, so totals always add up to the cent.
- **AI is optional, and it only drafts.** It stays hidden until you turn it on. It never posts, finalizes, sends, pays, voids or deletes anything. A person always does that.
- **A strict Content Security Policy.** This is a browser rule that lets the app load code and styles only from itself. There are no inline scripts or styles, and nothing comes from a CDN or any other outside website.
- **Records are permanent.** Issued invoices and posted entries are not edited. A correction is a new record, and every important change is written to an audit trail.

## Install paths

You cannot download Anvil Books today: nothing has been released. These are the paths, in priority order.

| Path | What it will be | Status |
|---|---|---|
| Desktop app | An app you click to start: a per-user installer on Windows; a tarball that installs for one person (with a menu entry and a background service) on Linux. macOS later. Your data stays in a folder on your own computer. | Built as previews, not released. The installer and the tarball have passed their CI trials on GitHub (October 2026). Not yet released, and not in a release: the portable ZIP (it has run on GitHub and by hand) and the AUR package (it has passed its CI trial) |
| Web-host ZIP | A ZIP file for ordinary web hosting. You upload it, then finish setup in your browser with a setup wizard. | Planned |
| Docker Compose | An optional file for people who already run containers, with the data in a volume and the port on this computer only. It will never be required. | Built, not yet released, and not in a release; its image was built on GitHub by the release workflow (October 2026) |

Databases: SQLite (the default, for one person on one computer), MySQL 8 and MariaDB 11.8 (for web hosting and for several users). The tests run on all three, on a developer machine and in CI on GitHub. The ledger's and invoicing's tests first passed on MySQL 8.0 and MariaDB 11.8 on December 21, 2026, in a CI run on GitHub; on those two engines they run only there.

## Documentation

Start with the [documentation index](docs/README.md). Most pages are stubs for now and say so at the top.

- Installing: [Windows](docs/install/windows.md), [Linux](docs/install/linux.md), [shared hosting](docs/install/shared-hosting.md), [Docker](docs/install/docker.md), [macOS](docs/install/macos.md); trying the desktop preview by hand: [the hands-on check](docs/install/desktop-hands-on-check.md)
- Running it: [upgrading](docs/upgrade.md), [backup and restore](docs/backup-restore.md), [databases](docs/databases.md), [configuration](docs/configuration.md), [branding and themes](docs/branding-theming.md)
- AI: [AI providers](docs/ai-providers.md), [the connector](docs/connector.md)
- How it works: [security model](docs/security-model.md), [architecture](docs/architecture.md), [release process](docs/release-process.md), [FAQ](docs/faq.md)

## License

Anvil Books is licensed under the GNU Affero General Public License, version 3 or any later version (AGPL-3.0-or-later). The full text is in [LICENSE](LICENSE).

In plain words: you may use, study, change and share it for free. If you share a changed copy, or run a changed copy for other people over a network, you must offer them your source code under the same license. This summary is not legal advice. The license text is what counts.

## Contributing

Contributions are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) first. Contributors sign off each commit under the [Developer Certificate of Origin](DCO). There is no contributor agreement. Everyone taking part is expected to follow the [Code of Conduct](CODE_OF_CONDUCT.md).

To report a security problem, follow [SECURITY.md](SECURITY.md). Please do not open a public issue for it.

## Related project

Anvil Keep is a planned personal finance companion. It is a separate project and is not part of this repository.
