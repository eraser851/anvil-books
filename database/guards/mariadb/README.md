# MariaDB guard pack

Status: empty. No guard files exist yet.

This folder is for optional safeguards that only MariaDB understands: SQL files with triggers (rules the database enforces itself) and CHECK constraints. They are a second line of defense behind the rules in the application code. Ordinary migrations never contain them, because ordinary migrations must work the same on SQLite, MySQL and MariaDB.

How it works:

- A guard pack is never applied by `php artisan migrate`. You apply it on purpose with `php artisan anvil:guards:apply`, on a connection that uses the `mariadb` driver (`DB_CONNECTION=mariadb`).
- The command applies the `*.sql` files in this folder in name order. Number them with leading zeros, such as `0001_name.sql`, because names are compared character by character.
- Each file is sent to the server whole, so it can hold several statements and a trigger body that contains semicolons. Do not use the `DELIMITER` command.
- Write each file so that running it again is safe, for example `DROP TRIGGER IF EXISTS` before `CREATE TRIGGER`.
- On SQLite the command does nothing. It never runs SQL from this folder on any engine except MariaDB, and it never runs SQL from the MySQL folder on MariaDB.
- A file in this folder must be valid for MariaDB 11.8 and for no other engine. Put SQL that only MySQL accepts in `../mysql/`.

More: [Databases](../../../docs/databases.md).
