# Install on shared web hosting

Status: the setup wizard skeleton exists; nothing is installable yet.

This page will explain how to run Anvil Books on ordinary shared web hosting. The plan is a ZIP file that you upload to your web space. You point the site's document root (the folder the web server shows to visitors) at the `public/` folder, then open the site in your browser and finish setup with a setup wizard. The wizard asks for the owner account, your business details, the database and how to start your chart of accounts. The page will also cover the scheduled jobs your host must run (cron lines), choosing between SQLite, MySQL 8 and MariaDB 11.8, and updating from inside the app. For several people using one install, a MySQL or MariaDB database is the recommended choice. The ZIP, the cron lines and the updater are not built yet.

## The setup wizard skeleton

What exists today is the skeleton of the wizard at `/install`: the pages, the order of the steps, the checks on each answer, and the files it writes. It has no accounting behind it. There is no ZIP to upload, no sign-in, and no way to use the books after setup, so nothing is installable yet.

Until setup has finished, every page of the site goes to `/install`. After it has finished, `/install` and every step go to the sign-in page instead. The health check at `/up` and the built assets work in both states.

### What it asks

The steps run in this order. A step opens only when the ones before it are done, and "Back" keeps what you entered.

1. **Welcome.** Says what setup does and warns if the data folder cannot be written.
2. **Database.** SQLite is the default, and you give a file name that is kept in the data folder (for example `anvil.sqlite`). For MySQL or MariaDB you give the host, port, database name, user name and password, and a "Test connection" button tries to connect with them and says in plain words whether it worked. Nothing is created or changed by the test.
3. **Owner.** Your name, your email address, and a password of at least 12 characters, typed twice.
4. **Business.** The business name, and an address if you want to give one.
5. **Chart of accounts.** One of three choices: start from a standard chart, start empty, or import your own chart later.
6. **Review and finish.** Shows your answers (never a password) and a "Finish setup" button.

It asks for nothing else.

### What finishing does, and what it does not do

Finishing, as one unit that is undone if any part fails:

- creates the owner as the first row of the `users` table, with the password stored only as a hash;
- writes `settings.json` in the data folder;
- writes `install.json` in the data folder, which is what makes the site count as installed;
- forgets the wizard's answers and sends you to the sign-in page. Signing in does not exist yet, so that page says so.

It does not create the chart of accounts. It creates no accounting tables. It does not run the migrations either: the `users` table has to exist already, so run `php artisan migrate` first. If the table is missing, or already holds an account, setup says so and changes nothing.

The database you choose in the wizard is saved, but the application does not use it yet. It keeps connecting with the database named in its own environment file (`.env`). Connecting the saved choice to the running application is future work.

### Where things are kept

- The wizard keeps your answers in your browser session while you go through the steps. Before setup finishes, if the application is set to keep sessions in the database, it keeps them in files under `storage/framework/sessions` instead, because there may be no database tables yet. The database password in the session is encrypted with the application key (`APP_KEY`), and the owner's password is kept only as a hash. The application key has to be set before the wizard can run.
- When you finish, the answers go to two files in the data folder (`ANVIL_DATA_DIR`, which is `storage/app` unless you set it): `settings.json` and `install.json`. [Configuration](../configuration.md#the-data-folder) lists exactly what is in each.
- None of it belongs in version control. The repository's `.gitignore` ignores `settings.json` and `install.json`, and everything in `storage/app`.

**The database password is stored in `settings.json`, in plain text,** because the application needs it to connect. The file is private to its owner (mode 0600) on systems that support file modes, the data folder is outside `public/`, and the password is never shown on a page or written to a log. Protect the data folder like a password.

### Know this before you run it

- **The wizard is open to anyone who can reach the site until it is finished.** There is no install token or password yet. Do not put an unfinished install on the open internet; finish setup straight away, or keep the site private until you have.
- "Test connection" makes the server open a connection to whatever host and port are typed. That is what it is for, but it is another reason not to leave setup open.
- Keep `APP_DEBUG` set to `false` on a real site, so an error never shows what was typed.

See also: [documentation index](../README.md), [configuration](../configuration.md), [databases](../databases.md), [upgrading](../upgrade.md).
