# Security model

Status: planned, except [what exists today](#what-exists-today).

This page will explain, in plain words, how Anvil Books is meant to protect your books and what it does not protect against. The main points are planned as follows. The app sends a strict Content Security Policy (a browser rule list) so that scripts and styles come only from the app itself, with no inline code and no CDN or other remote assets. It has no telemetry and no ads. Money is calculated with exact decimal math. Finalized records are never edited, corrections are new records, and important changes go into an audit trail. The desktop app listens only on your own computer. Backups are encrypted. AI is optional and can only make drafts. The page will also say how to report a problem; see [SECURITY.md](../SECURITY.md).

## What exists today

- **The Content Security Policy and other security headers** are sent with every response, error pages and redirects included. No page has inline script or style.
- **First-run setup is locked by a setup code.** No step opens until the code from `setup-code.txt` in the data folder has been entered, so whoever reaches an unfinished site first cannot set it up. The session keeps a one-way fingerprint of the code, never the code, and the code is never logged. It is deleted when setup finishes. See [shared hosting](install/shared-hosting.md#the-setup-code).
- **Rate limits during setup,** per network address: 60 requests a minute to the setup pages, 5 tries a minute at the code, and 6 connection tests a minute. A connection test also refuses ports below 1024, so it cannot be pointed at mail, web or remote-login services.
- **No debug page during setup,** whatever `APP_DEBUG` says, so an error during setup never shows what was typed.
- **Secrets in setup:** the owner's password is hashed as soon as it is typed; the database password is encrypted in the session and stored only in `settings.json` in the data folder, which is private to its owner. Neither is shown on a page or logged. Errors from the database driver, which can name the host and the user, are never shown.
- **Signing in:** a wrong email address and a wrong password get the same answer. Five wrong passwords a minute lock one email address from one network address for a minute, and the form takes 20 attempts a minute from one network address. Signing in gives the session a new identity, and signing out ends it. Every page except signing in, the health check, the built assets and the custom-theme stylesheet (which only repeats the colors in the visitor's own cookie) needs a signed-in person.

Not built yet: authenticator codes (two-step sign-in), roles and permissions, password reset, the audit trail and everything about your books.

See also: [backup and restore](backup-restore.md), [AI providers](ai-providers.md), [architecture](architecture.md).
