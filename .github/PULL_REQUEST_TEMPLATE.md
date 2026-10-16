## What changed

<!-- Describe the change in plain words. Link the issue it relates to, if there is one. -->

## Tests

Tick the databases you ran the tests on. Tests must pass on all three before review. If you could not run one, say so and a maintainer will run it.

- [ ] SQLite
- [ ] MySQL 8
- [ ] MariaDB 11.8

## Migration note

- [ ] This change has no migration.
- [ ] This change has a migration. It is written with the schema builder, works on all three databases, and I describe below what it does and whether it can lose data.

<!-- Migration details, if any. -->

## Documentation

- [ ] I updated the pages in `docs/` that this change affects, or none are affected.
- [ ] I added a line to the "Unreleased" section of `CHANGELOG.md`, or this change is not user-visible.
- [ ] If I changed any Markdown file, `php scripts/check-links.php` passes.

## Checks

- [ ] `vendor/bin/pint --test` passes.
- [ ] The forbidden-content scan passes (`scripts/scan-forbidden.sh` or `scripts/scan-forbidden.ps1`).
- [ ] AI drafts only: nothing in this change lets AI post, finalize, send, pay, void or delete.
- [ ] Strict Content Security Policy: no inline scripts or styles, and no remote assets.
- [ ] Money is exact: no floating-point numbers for amounts.
- [ ] No telemetry or tracking was added.

## Secrets and private data

- [ ] This change contains no secrets, passwords, keys, tokens, `.env` files, real financial data or private names.

## Sign-off

- [ ] Every commit is signed off with `git commit -s` (see `CONTRIBUTING.md` and `DCO`).
