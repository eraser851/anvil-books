# Contributing to Anvil Books

Thank you for wanting to help. Anvil Books is a pre-release scaffold, so this is a good time to shape it. Please read this page before you open a pull request. It is short, and it explains the rules that every change must follow.

By taking part you agree to follow the [Code of Conduct](CODE_OF_CONDUCT.md). To report a security problem, use [SECURITY.md](SECURITY.md), not a public issue.

## Before you start

- For anything bigger than a small fix, open an issue first and describe what you want to change. This saves you from building something that does not fit the plan.
- Keep each pull request small and about one thing.
- Do not add a new runtime dependency (a library the app needs in order to run) without an issue that explains why.

## Quick start (planned)

Status: planned. The project is a standard Laravel application, so the steps below are the expected developer setup. They are not yet verified or supported, and they may change. If a step fails, please say so in an issue.

You will need PHP 8.3 or newer, Composer, Node.js with npm, and Git.

```
git clone <repository-url>
cd anvil-books
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
php artisan test
```

On Windows PowerShell, use `Copy-Item .env.example .env` instead of `cp`.

The default database is SQLite, so you do not need to install a database server to start. The `.env.example` file lists the settings. It never holds real secrets, and you must never commit your own `.env` file.

## Tests run on three databases

Anvil Books must work on SQLite, MySQL 8 and MariaDB 11.8. The rule for every change is:

- **The tests must pass on all three databases.** A change is not ready for review until they do.
- SQLite is the default and runs in memory. Choose another database with the `ANVIL_TEST_DB` environment variable (`sqlite`, `mysql` or `mariadb`), and point the usual `DB_` settings at a test database.
- Never run the tests against a database that holds real data. Use an empty database made for testing.
- Continuous integration (checks that run on GitHub, set up in `.github/workflows/ci.yml`) runs all three, on PHP 8.3 and 8.4, once for each pull request. A push to `main` runs the checks and the tests on SQLite only; the other databases run on pull requests, nightly when `main` changed, by hand, and before every release. Run the same checks yourself first with `scripts/ci-local.ps1` (Windows) or `scripts/ci-local.sh` (Linux): see `scripts/README.md`.

If you cannot run MySQL or MariaDB, say so in your pull request, and a maintainer will run those two for you.

## Migrations

A migration is a script that changes the layout of the database.

- Write migrations with Laravel's schema builder, so one migration works on all three databases.
- Do not write SQL that only one database accepts. If a rule truly needs one database's own features, it belongs in a separate, optional "guard pack" folder for that database, not in a normal migration. Ask in an issue first.
- Add a new migration for each change. Never edit a migration that has been released.
- Keep invariants (rules that must always hold, such as "a finalized invoice does not change") in application code, and test them.
- In your pull request, say what the migration does and whether it can lose data.

## Documentation

- Update the pages in [docs](docs/README.md) and the "Unreleased" section of [CHANGELOG.md](CHANGELOG.md) in the same pull request as the change.
- Write in plain English for people who are not programmers. Use short sentences, and explain any technical term the first time it appears.
- Be honest about status. Do not describe something as built, installable, tested or released until it is. Mark plans as "planned". Do not promise dates.
- Write for a reader who was not there: say what is true now, not how it came about (no commit hashes, and no codes of decisions in the project's plans). The history belongs in the changelog. `php scripts/check-docs.php` catches the usual stale phrases and those codes, in CI too.
- Do not mention private names: no real businesses, clients, people, hosts or database names. Use made-up examples.

## Sign off your commits (DCO)

We use the [Developer Certificate of Origin](DCO) (DCO) instead of a contributor agreement. It is a short statement that you wrote your contribution, or that you have the right to submit it, under this project's license. You keep your own copyright.

You agree to the DCO by adding a `Signed-off-by` line to every commit. Git does it for you:

```
git commit -s -m "Describe the change"
```

That adds a line such as `Signed-off-by: Your Name <you@example.com>`, using the name and email set in your Git settings. Use your real name.

If you forgot, fix the last commit with `git commit --amend -s --no-edit`. To fix several commits, use `git rebase --signoff` against the branch you started from. A pull request with unsigned commits will not be merged: CI checks every commit of a pull request for the line (`php scripts/check-signoff.php`; run it yourself with `php scripts/check-signoff.php origin/main HEAD`).

By contributing, you agree that your work is licensed under AGPL-3.0-or-later, the same as the project (see [LICENSE](LICENSE)).

## Code style

PHP code follows the Laravel style, checked with [Laravel Pint](https://laravel.com/docs/pint). Before you push:

```
vendor/bin/pint --test
```

To fix style problems automatically, run `vendor/bin/pint`. The [.editorconfig](.editorconfig) file sets indentation and line endings, and most editors read it.

## Non-negotiable review rules

These come from the project's principles. A pull request that breaks one will not be merged, however good the rest is.

1. **AI drafts only.** Any AI feature is optional, hidden until it is configured, and limited to drafts and suggestions. Code must never let AI post, finalize, send, pay, void or delete anything. A person does those steps, every time.
2. **A strict Content Security Policy.** The app tells the browser to load code and styles only from itself. So: no inline scripts, no inline `style` attributes, no inline event handlers, and no remote assets of any kind (no CDN, no remote fonts, no outside images or scripts). Fonts and libraries are bundled with the app. Live changes to colors must use the browser's style API from the app's own script.
3. **Deterministic money.** Amounts use exact decimal math (the `brick/math` library). Never use floating-point numbers for money, not even for a quick calculation or a test. Rounding rules must be explicit and tested.
4. **No telemetry.** No analytics, no tracking, no ads, and nothing that sends data anywhere without the user clearly asking for it. An update check must be started by the user and must be documented.

## Today comes from the shared clock

An install has a time zone of its own, and what is stored stays in UTC. So code never asks the system clock what "today" or "this month" is: `now()`, `today()`, `Carbon::now()` and `date()` say it is already tomorrow during a United States evening. Ask `Anvil\Core\Clock` instead (`Clock::today()`, `Clock::date()`, `Clock::month()`, `Clock::shown($stored)`; `Clock::utc()` for a timestamp that is stored). `php scripts/check-clock.php` checks this, in CI too; [docs/shared-platform.md](docs/shared-platform.md#the-clock) has the list. A test of anything that depends on the date should try 11 p.m. in `America/Chicago`.

## Check for forbidden content before you commit

Two copies of the same check, `scripts/scan-forbidden.ps1` (Windows PowerShell) and `scripts/scan-forbidden.sh` (bash), look for secrets, private files and private names. Run one before every commit:

```
bash scripts/scan-forbidden.sh
```

On Windows: `powershell -NoProfile -File scripts\scan-forbidden.ps1`. It must print `PASS`. Details, including how the private names list works, are in [scripts/README.md](scripts/README.md). The maintainer also runs it with the private list required, so a clean result on your computer is the first step, not the last.

## Check your links

If you changed any Markdown file, run `php scripts/check-links.php`. It checks that every relative link and image points at something that exists. It is described in [scripts/README.md](scripts/README.md).

## Pull requests

Fill in the pull request template. It asks what changed, which databases you ran the tests on, whether there is a migration, whether the docs are updated, and whether your commits are signed off.
