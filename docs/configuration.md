# Configuration

Status: planned, except [the data folder](#the-data-folder), which describes what the setup wizard skeleton does today.

This page will list the settings you can change and where to change them. The plan has two kinds. Most settings will live inside the app, in Settings, and be changed with a click. A few low-level settings will live in a settings file, using names that start with `ANVIL_`: the product name, the logo, the accent color, the default theme and the data folder. The page will say what each one does, what it defaults to, and which are safe to change. It will never ask you to put a password anywhere except where the app says to. The scaffold already has a few of these names, but none are supported yet. Apart from the data folder below, nothing on this page is built yet.

## The data folder

Anvil keeps the files that belong to one installation, and not to the program, in one folder: the data folder. It is set with `ANVIL_DATA_DIR` in the environment file. If that is not set, it is the `storage/app` folder inside the application. It must be outside `public/`, so the web server never hands its files out. If setup has to create the folder, it makes it private to its owner (mode 0700, on systems that support file modes).

Today the setup wizard skeleton writes two files there, when you press "Finish setup". Both are written in one step, so a file is either the old one or the whole new one. Both are private to their owner (mode 0600) on systems that support file modes. Windows has no such modes, so there the folder's own permissions protect them. See [shared hosting](install/shared-hosting.md#the-setup-wizard-skeleton) for what the wizard asks and does.

| File | What it holds |
|---|---|
| `install.json` | When setup finished and for which product: `installed_at` (UTC, like `2026-10-16T12:00:00Z`) and `product` (`books`). The site counts as installed only if this file exists, can be read as JSON, has both fields and names this product. Until then, every page goes to `/install`. |
| `settings.json` | The answers from the wizard, and nothing else (see below). |

`settings.json` has these fields and no others:

| Field | Values |
|---|---|
| `database.driver` | `sqlite`, `mysql` or `mariadb` |
| `database.file` | SQLite only: a file name in the data folder, such as `anvil.sqlite` |
| `database.host`, `database.port`, `database.database`, `database.username`, `database.password` | MySQL and MariaDB only |
| `business.name` | The business name |
| `business.address` | The address, or `null` if none was given |
| `chart_of_accounts` | `template`, `empty` or `import-later` |

**The database password is stored in `settings.json` in plain text,** because the application needs it to connect. Treat the file, and any backup of it, like a password. It is never shown on a page or written to a log. The owner's name, email address and password are not in this file: the owner is a row in the `users` table, with the password stored only as a hash.

Two things to know:

- **The application does not read `settings.json` yet.** It is written so that a later version can connect to the database you chose. Until then the application connects with the database named in its environment file.
- **Starting setup again.** Deleting `install.json` makes the site open the setup wizard again. Setup will not finish while the `users` table already holds an account, so it cannot add a second owner to a database that has one.

The repository's `.gitignore` ignores `settings.json` and `install.json` wherever they are, and everything in `storage/app`. They must never be committed.

See also: [branding and themes](branding-theming.md), [databases](databases.md), [security model](security-model.md).
