# Configuration

Status: planned, except [the data folder](#the-data-folder) and [the database](#the-database), which describe what setup does today.

This page will list the settings you can change and where to change them. The plan has two kinds. Most settings will live inside the app, in Settings, and be changed with a click. A few low-level settings will live in a settings file, using names that start with `ANVIL_`: the product name, the logo, the accent color, the default theme and the data folder. The page will say what each one does, what it defaults to, and which are safe to change. It will never ask you to put a password anywhere except where the app says to. The scaffold already has a few of these names, but none are supported yet. Apart from the two sections below, nothing on this page is built yet.

## The data folder

Anvil keeps the files that belong to one installation, and not to the program, in one folder: the data folder. It is set with `ANVIL_DATA_DIR` in the environment file. If that is not set, it is the `storage/app` folder inside the application. It must be outside `public/`, so the web server never hands its files out. If the app has to create the folder, it makes it private to its owner (mode 0700, on systems that support file modes).

These files can be in it. Each is written in one step, so a file is either the old one or the whole new one, and each is private to its owner (mode 0600) on systems that support file modes. Windows has no such modes, so there the folder's own permissions protect them. See [shared hosting](install/shared-hosting.md#the-setup-wizard) for what the wizard asks and does.

| File | What it holds |
|---|---|
| `setup-code.txt` | The setup code the setup wizard asks for, such as `7KQ2-M9XD-4TBW-HC3F`. It is made on the first visit to the wizard (or by `php artisan anvil:setup-code`, which also shows it) and deleted when setup finishes. Only someone who can read this folder, or run commands on the server, can see it. |
| `app.key` | The application key, for installs whose environment does not set `APP_KEY`. The first page visit makes it: `base64:` followed by 32 random bytes. It is never replaced; a damaged one is left as it is, because a new key could not read what the old one protected. Back it up with the rest of the folder. The desktop app keeps its key here too. |
| `install.json` | When setup finished and for which product: `installed_at` (UTC, like `2026-10-16T12:00:00Z`) and `product` (`books`). The site counts as installed only if this file exists, can be read as JSON, has both fields and names this product. Until then, every page goes to `/install`. |
| `settings.json` | The answers from the wizard, and nothing else (see below). |
| The SQLite file | If you chose SQLite in the wizard, the database file you named, such as `anvil.sqlite`. |

`settings.json` has these fields and no others:

| Field | Values |
|---|---|
| `database.driver` | `sqlite`, `mysql` or `mariadb`. Only there when the wizard asked for the database (see [the database](#the-database)). |
| `database.file` | SQLite only: a file name in the data folder, such as `anvil.sqlite` |
| `database.host`, `database.port`, `database.database`, `database.username`, `database.password` | MySQL and MariaDB only |
| `business.name` | The business name |
| `business.address` | The address, or `null` if none was given |
| `chart_of_accounts` | `template`, `empty` or `import-later` |

**The database password is stored in `settings.json` in plain text,** because the application needs it to connect. Treat the file, and any backup of it, like a password. It is never shown on a page or written to a log. The owner's name, email address and password are not in this file: the owner is a row in the `users` table, with the password stored only as a hash.

**Starting setup again.** Deleting `install.json` makes the site open the setup wizard again, with a new setup code. Setup will not finish while the database already holds an account, so it cannot add a second owner to a database that has one.

The repository's `.gitignore` ignores `settings.json` and `install.json` wherever they are, and everything in `storage/app`. They must never be committed.

## The database

Where the database comes from depends on whether the environment names one:

- **The environment names a database** (`DB_CONNECTION` is set, as the desktop app and a developer's `.env` file do). Setup uses that database and does not ask for one: its database step only says which kind it is. `settings.json` gets no `database` section, and the application keeps using the environment's database.
- **The environment names none** (an install made from the plain files, with no environment file). The wizard asks: SQLite, MySQL or MariaDB. When setup finishes, it saves the answer in `settings.json`, and from then on the application connects to that database. The options the wizard does not ask about (character set, collation, strict mode) come from `config/database.php`.

Either way, finishing setup gets the database ready by itself: it creates the SQLite file if needed, runs the migrations, and then makes the owner account. No command line is needed. If the database cannot be reached, or the tables cannot be made, setup says so in plain words and changes nothing.

Before setup has finished, the app keeps its sessions and its rate-limit counts in files, because the database may have no tables yet.

See also: [branding and themes](branding-theming.md), [databases](databases.md), [security model](security-model.md).
