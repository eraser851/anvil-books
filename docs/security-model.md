# Security model

Status: planned

This page will explain, in plain words, how Anvil Books is meant to protect your books and what it does not protect against. The main points are planned as follows. The app sends a strict Content Security Policy (a browser rule list) so that scripts and styles come only from the app itself, with no inline code and no CDN or other remote assets. It has no telemetry and no ads. Money is calculated with exact decimal math. Finalized records are never edited, corrections are new records, and important changes go into an audit trail. The desktop app listens only on your own computer. Backups are encrypted. AI is optional and can only make drafts. The page will also say how to report a problem; see [SECURITY.md](../SECURITY.md). Nothing on this page is built yet.

See also: [backup and restore](backup-restore.md), [AI providers](ai-providers.md), [architecture](architecture.md).
