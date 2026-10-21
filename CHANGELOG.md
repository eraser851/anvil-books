# Changelog

All notable changes to Anvil Books are recorded in this file.

The format follows [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/). Version numbers will follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html), starting at 0.1.0. Everything before 1.0 is pre-release.

No version has been released yet. This file lists only what exists in the repository now.

## [Unreleased]

### Added

- A Laravel application skeleton for PHP 8.3 or newer, set up as "Anvil Books". It has no accounting features yet.
- Product settings in `config/anvil.php` (name, logo, accent color, default palette and data folder), with `ANVIL_` environment variable names in `.env.example`.
- Three internal packages, `packages/core`, `packages/ui` and `packages/platform`, as the starting places for shared code.
- A starter set of feature tests, and a test configuration meant to choose the database (SQLite, MySQL or MariaDB) with `ANVIL_TEST_DB`.
- The forbidden-content scan, as `scripts/scan-forbidden.ps1` and `scripts/scan-forbidden.sh`, described in `scripts/README.md`.
- A link checker for Markdown files, `scripts/check-links.php`.
- Editor and Git settings: `.editorconfig`, `.gitattributes` and `.gitignore`.
- The AGPL-3.0-or-later license text in `LICENSE`.
- Community files: `CONTRIBUTING.md`, `DCO`, `CODE_OF_CONDUCT.md` and `SECURITY.md`.
- GitHub issue forms (bug, feature, install problem), a link for private security reports, and a pull request template.
- Documentation stubs under `docs/`. Each one is marked "Status: planned", except `docs/databases.md`, which describes the database scaffold below.
- A schema fingerprint: a hash of the database layout (`Anvil\Core\SchemaFingerprint`), an expected copy in `database/schema-fingerprint.json`, the command `php artisan anvil:schema:fingerprint` with `--write` and `--check`, and the table `anvil_schema_fingerprint`, which records the fingerprint after each migration run. The same migrations give the same fingerprint on SQLite, MySQL 8.0 and MariaDB 11.8 (checked on a developer machine).
- Folders for optional MySQL-only and MariaDB-only SQL (`database/guards/`), both empty, and the command `php artisan anvil:guards:apply`, which applies only the folder that matches the connection and does nothing on SQLite.
- A test switch for the database engine (`ANVIL_TEST_DB`), a test trait for tests that need a migrated database on any engine, and tests of the above. The MySQL and MariaDB legs skip unless a server is configured; on a developer machine the whole suite passed on all three engines.
- Local check scripts, `scripts/ci-local.ps1` and `scripts/ci-local.sh`, that run the project's checks in order.
- The first-run setup wizard at `/install` (welcome, database, owner, business, chart of accounts, review). Until setup has finished every page goes to `/install`, and afterwards `/install` goes to the sign-in page. Finishing writes `settings.json` and `install.json` in the data folder and creates the owner in the `users` table. It builds no accounting tables and no chart of accounts yet. See `docs/install/shared-hosting.md` and `docs/configuration.md`.
- Tests for the wizard, and a test base class that gives every test its own temporary data folder and starts it as an installed application.
- GitHub Actions workflows: `ci.yml` (the checks, plus the tests on PHP 8.3 and 8.4 against SQLite, MySQL 8.0 and MariaDB 11.8) and a placeholder `release.yml` that builds and publishes nothing. Dependabot settings for Composer, npm and the workflows. None of these has run on GitHub yet.
- Dependencies are resolved for PHP 8.3 (`config.platform.php` in `composer.json`), so the lowest supported PHP version can install them.
- Templates for the planned desktop app under `build/desktop/` (nothing built or tested): a Windows folder app (launcher, `php.ini`, installer script) and a Linux single program (runner, service, launcher, package recipe), both started from a Caddyfile template with first-run steps for the storage folders, the SQLite file, the application key and the migrations. They follow the October 16, 2026 Windows trial of the official FrankenPHP release; the changes made after the trial have not been tried.
- A smoke test, `build/desktop/trial/smoke.sh`, and the trial steps in `build/desktop/trial/run-trial.sh`, with a manually started workflow, `.github/workflows/desktop-trial.yml`, for the Linux half of the desktop trial. The workflow has not run on GitHub.

- A setup code that locks first-run setup: no step of the wizard opens until the code has been entered. It is kept in `setup-code.txt` in the data folder, shown by `php artisan anvil:setup-code`, and deleted when setup finishes. The desktop templates read it and open setup with it already entered (`/install/unlock?code=...`).
- Rate limits per network address on the setup pages (60 a minute), on entering the setup code (5 a minute), on "Test connection" (6 a minute) and on the sign-in form (20 a minute), plus five wrong passwords a minute per account.
- Signing in and out with the owner's email address and password. Every page except signing in, the health check, the built assets and the custom-theme stylesheet now needs a signed-in person. The home page shows the business name from setup.
- An application key kept in `app.key` in the data folder for installs whose environment does not set `APP_KEY`, made on the first page visit.
- Tests for all of the above. On a developer machine the whole suite (894 tests) passed on SQLite, MySQL 8.0.36 and MariaDB 11.8.9.
- `artisan.php`, the artisan command line for the Linux desktop runner. FrankenPHP's `php-cli` finds the embedded app's own copy of a script only when the name ends in `.php`, and FrankenPHP 1.13.0 passes its own name before the script's; `artisan.php` handles both. See "php-cli on Linux" in `build/desktop/README.md`.
- Settings > Branding (`/settings/branding`, in the sidebar next to Appearance and linked from the home page) for the signed-in person, with three forms that save separately:
  - **Business name and address**, the answers from setup, now editable. `SettingsStore::updateBusiness()` replaces only the `business` part of `settings.json` and writes every other field, the database section and its password included, back exactly as it was. A settings file that cannot be read is never overwritten.
  - **Logo.** A PNG, JPEG or WebP picture of 1 MB or less. What it is comes from its contents, not its name or the browser's type. It is redrawn with PHP's gd extension as a new PNG of at most 1024 pixels on its longest side, which drops all metadata and anything hidden after the picture, and checked for its size in pixels before it is decoded. It is saved as `branding/logo.png` in the data folder (never in `public/`) and served at `/branding/logo` as `image/png` with `X-Content-Type-Options: nosniff`, an `ETag` and `Last-Modified`, with no session and no cookie. It needs no sign-in, because the sign-in page shows it, and it only works once setup has finished. "Remove logo" deletes it.
  - **Accent color.** A hex color that passes the same contrast rules as the Custom theme (`Anvil\Ui\AccentCheck`); a color that is too light to read as links and buttons on a white page is refused, and the message names the closest one that works. It is saved in `branding.json` in the data folder, and an empty box goes back to the default.
- `Anvil\Platform\Branding` (the branding file and the logo file, with only known fields, written in one step and private to their owner), `Anvil\Platform\LogoImage` and `Anvil\Platform\InvalidLogoException` for the logo, and `resources/js/branding.js`, which keeps the color picker and the hex box in step.
- Tests for all of the above, with test pictures made on the spot with gd instead of committed files. On a developer machine the whole suite (1087 tests, 897 before) passed on SQLite; the MySQL and MariaDB legs have not been run for this change.

### Changed

- Finishing setup now gets the database ready by itself: it creates the SQLite file if needed and runs the migrations, then makes the owner. When the environment does not name a database, the database chosen in the wizard is saved in `settings.json` and used by the application from then on. When the environment names one (`DB_CONNECTION`, as the desktop app and a development `.env` do), the database step only says which one it is. See `docs/configuration.md`.
- Until setup has finished, the debug error page is off whatever `APP_DEBUG` says, and a site with no application key shows a page that explains it.
- "Test connection" and the database step refuse ports below 1024.
- Email addresses are kept in lower case, so signing in does not depend on how the address was typed.
- The smoke test enters the setup code from the data folder and signs in and out after setup.
- The Linux desktop trial asks for the PHP version and the extension list with `php-cli -r` code, because `php-cli` on PHP 8.5 cannot run `-v` or `-m` (the first trial run on GitHub stopped there). It now uses FrankenPHP v1.13.1, with its digest pinned, and the Linux runner calls `artisan.php`.
- The Linux desktop trial runs the smoke test before its 50 timing requests, which now load the sign-in page, so the setup pages' rate limit is not used up first. Its single-program build rebuilds the builder image's curl and libzip for the listed extensions, because the image's own copies could not be linked with a shorter list.
- The sidebar brand and the pages without a sidebar (sign-in, setup and error pages) show the uploaded logo when there is one. The logo named by `ANVIL_LOGO` still works as a fallback; **the uploaded logo wins**, and removing it brings the other back. A person's first Custom theme starts from the accent saved in Settings > Branding; **it wins over `ANVIL_ACCENT`**, which is used when none is saved. See `docs/configuration.md` and `docs/branding-theming.md`.
- `docs/branding-theming.md` now says what is built (Settings > Branding, and Settings > Appearance with its themes, Custom theme and fonts) and what is still planned. `docs/configuration.md` names `branding.json` and `branding/logo.png` in its table of data-folder files, and `docs/security-model.md` describes how the logo upload and the business-name change are protected. `.gitignore` also ignores `branding.json`.
- `docs/install/windows.md` and `docs/install/linux.md` now record the desktop trials as `build/desktop/README.md` does: the Windows folder-app trial of October 16 and its re-trial of October 18, and the Linux trial of October 20 that passed for both the folder program and the single program. Both pages still say that nothing is installable yet and that there is no download.
- `README.md` now describes the pre-release scaffold and its planned install paths, and states that nothing is installable yet.
- Release archives made with `git archive` will now include `CHANGELOG.md`.
