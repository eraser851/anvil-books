# Anvil Books documentation

Status: partly built. Each page starts with its own status; the AI pages are planned.

This is the index of the Anvil Books documentation. Anvil Books is a pre-release: nothing is released, and of the bookkeeping the ledger, invoicing and expenses are built, with their pages (unreleased; tested on SQLite, and on MySQL and MariaDB in CI). Bank import and reconciliation, with deposits and bank rules, are built with their pages too (unreleased; [databases](databases.md#what-only-a-server-shows) says what has run on MySQL and MariaDB). Vendor bills are built with their pages (unreleased), and so are recurring documents: schedules for what comes round, with their pages (unreleased; these pages are tested on SQLite only). The rest is not built. Every page below is a stub, except the Accounting page, which describes the ledger's, invoicing's, expenses' and the bank's pages, the Invoicing, Expenses, Bills, Recurring documents and Sales tax pages, the Databases page, which also describes the database scaffold, the tables of the ledger, invoicing, expenses, the bank, bills and schedules, and the optional guard pack, the Shared hosting and Configuration pages, which also describe the setup wizard skeleton and the data folder, the Branding and themes page, which describes the settings that work today, the Backup and restore page, which describes backups, restores, export and import, the Updates page, which describes the desktop updater and the portable packages, the Windows, Linux and Docker pages, which describe the install paths as built and record the trials, and the Release process page, which describes how a release is built and signed. A stub says what the finished page will cover, and nothing more. When a page says "planned", the feature it describes is not built.

## Installing

- [Windows](install/windows.md): the desktop app for Windows (the per-user installer, built as a preview; the portable ZIP, not yet released), and what the trials have shown.
- [Linux](install/linux.md): the desktop app for Linux (the tarball with its user service and menu entry, built as a preview; the AUR package, the portable ZIP and the Omarchy helper, not yet released), and what the trials have shown.
- [Shared hosting](install/shared-hosting.md): the planned web-host ZIP and setup wizard.
- [Docker](install/docker.md): the optional Docker Compose setup (built, not yet released).
- [macOS](install/macos.md): planned for later, after Windows and Linux.

## Running it

- [Upgrading](upgrade.md): moving to a newer version safely.
- [Updates](updates.md): installing an update in the desktop app (built, and run on real desktop builds on GitHub): the checks, the backup first, the swap, the automatic rollback, and the signed package format.
- [Backup and restore](backup-restore.md): encrypted and scheduled backups (with a catch-up for a missed day), saving a copy of the key, checking and restoring them (also on the setup pages), keeping the right number, and export and import (all built), with both file formats; and checking the ledger and the stored documents after a restore.
- [Accounting](accounting.md): the ledger, the Sales pages and the Expenses pages (built, unreleased): what it does, each page, each rule and refusal in plain words, what the fingerprint chain does and does not prove, and what it does not do.
- [Invoicing](invoicing.md): billing customers (built, unreleased): setup and carried-in items, drafts and issuing, payments, credit, credit notes, voids and write-offs, statements and aging, the stored PDF and its check, every refusal, and what invoicing does not do.
- [Expenses](expenses.md): money paid out (built, unreleased): recording an expense with one line or several, a bill paid later, voids, vendor refunds, transfers and paying the card, receipts, vendors, the list and why it can differ from the income statement, year totals, the CSV files, every refusal, and what it does not do.
- [Bills](bills.md): what vendors ask you to pay (built, unreleased): the start date and what you owed already, recording a bill, paying one vendor or several, vendor credits, voids, bills at the bank, what you owe, the CSV files, every refusal, and what bills do not do.
- [Estimates](estimates.md): built (unreleased): what an estimate is, its pages under Sales, a draft, issuing it, its number, figures and PDF, the answer to it, replacing it, what it reads, copying it to an invoice, what counts as invoiced and what is left, what is refused, and what it does not do.
- [Recurring documents](recurring.md): what comes round (built, unreleased): a schedule for a bill, an expense, an invoice or a journal entry, what is due, making it, "This is the one" and skipping, the 29th to the 31st, what happens after a void, changing and retiring a schedule, every refusal, and what schedules do not do.
- [Searching](searching.md): one box over the books (built, unreleased): what it finds, amounts, accents and dates, where it was found, and what is not searched.
- [History](history.md): Settings › History (built, unreleased): what was recorded and changed, when and by whom, what was there before, and what is never shown.
- [Sales tax](sales-tax.md): how Anvil Books works out sales tax on invoices and credit notes, the summary and its CSV, and what it does not do.
- [Databases](databases.md): SQLite, MySQL 8 and MariaDB 11.8, which to choose, why a SQLite database belongs on the computer's own disk, what the database scaffold does so far, the ledger's tables, and the optional guard pack for MySQL and MariaDB.
- [Configuration](configuration.md): the settings you can change, the data folder and the install's time zone.
- [Branding and themes](branding-theming.md): your business name, logo and accent color; the twelve themes, Terminal and Hearth, Custom, following Omarchy, fonts, the look for everyone and the accent ramp; the app's icon.
- [Accessibility](accessibility.md): what is checked (WCAG 2.2 AA), the keyboard walk through every form, and how to report a problem.

## AI

- [AI providers](ai-providers.md): the optional AI help, which only drafts.
- [Connector](connector.md): the optional connector for an AI assistant.

## How it works

- [Security model](security-model.md): how the app protects your data.
- [Architecture](architecture.md): how the code is organized.
- [The shared platform](shared-platform.md): what Anvil Books shares with Anvil Keep (setup, sign-in, the Settings pages, backups, export, updates, the look and the desktop build), and how an application uses it.
- [Release process](release-process.md): how a release is built (with checksums, a bill of materials and notices), signed offline and uploaded.
- [FAQ](faq.md): short answers to common questions.

## Other project files

- [README](../README.md), [CONTRIBUTING](../CONTRIBUTING.md), [SECURITY](../SECURITY.md), [CODE_OF_CONDUCT](../CODE_OF_CONDUCT.md) and [CHANGELOG](../CHANGELOG.md).
