# Frequently asked questions

Status: planned

This page will collect short answers to common questions. For now it answers only the questions that the project has already decided. Anything about features or install paths is a plan, not something you can use today.

## Can I install Anvil Books now?

No. It is a pre-release scaffold, and nothing is installable yet.

## Will it cost money?

No. It is free and open source, under the AGPL-3.0-or-later license, with no paywall. No feature will sit behind a payment.

## Does it send my data anywhere?

The plan is that it does not. There is no telemetry and there are no ads. Any update check will be something you start yourself.

## Who owns my data?

You do. An export of everything in an install, in plain files (a ZIP of JSON Lines files and a manifest), is built, so you can keep a copy or move to another install of the same version. See [backup and restore](backup-restore.md).

## Can I keep my books in OneDrive or Dropbox, or on a network drive?

Not the data folder itself: a sync program or a network drive can damage the database. Keep the data folder on the computer's own disk, and copy the **backups** to the cloud or the other drive instead; they are encrypted, and each one is a finished file. See [databases](databases.md#keep-a-sqlite-database-on-the-computers-own-disk).

## Are my backups encrypted?

Yes. A backup is sealed with authenticated encryption (libsodium, XChaCha20-Poly1305) under a key that only you hold: a key file the app makes for you, or a passphrase you choose. Without the key a backup cannot be read or changed. The same key is the only way to restore it, so keep a copy somewhere other than the computer it protects. There is no recovery if it is lost. See [backup and restore](backup-restore.md) and [how backups are protected](security-model.md#how-backups-are-protected).

## Are backups made automatically?

Every day at a time you choose (02:30 unless you change it), as long as something runs Laravel's scheduler (a cron line on a server) and a backup key is set. If the computer was switched off at that time, a catch-up check makes the missed backup when it is next on (every hour while the scheduler runs, which on the desktop app is its own, and each time the desktop app starts), but only if there is no backup from the last 24 hours; so a server still gets one a day. Each run is recorded, and a failed one shows on Settings > Backups. The app does not copy backups off the computer; do that yourself. See [scheduling](backup-restore.md#scheduling) and [copying backups away](backup-restore.md#copying-backups-away-from-this-computer).

## Does it send invoices by email?

No. An issued invoice has a PDF to download or print, and a message to copy into your own email; you attach the PDF yourself. See [invoicing](invoicing.md#copy-message).

## Can I change an invoice after it is issued?

No. An issued invoice, its entry and its stored PDF never change. A mistake is corrected by voiding it (and, if you like, copying it to a new draft); a change after the fact is a credit note. See [invoicing](invoicing.md#an-issued-invoice-never-changes).

## Does it work out sales tax for me?

It works out sales tax at the rate you enter, on the lines you mark taxable, for customers you have not marked exempt, and shows a summary. It does not choose rates, file returns or give tax advice. See [sales tax](sales-tax.md).

## Does it use AI?

Only if you turn it on. AI is optional and hidden until you set it up, and it only makes drafts. It never posts, finalizes, sends, pays, voids or deletes anything.

## Which databases will it support?

SQLite (the default), MySQL 8 and MariaDB 11.8. See [databases](databases.md).

## How do I report a security problem?

Privately. Follow [SECURITY.md](../SECURITY.md).

## How can I help?

Read [CONTRIBUTING.md](../CONTRIBUTING.md). Contributions are signed off under the Developer Certificate of Origin.
