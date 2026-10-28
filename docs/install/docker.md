# Install with Docker Compose

Status: built (0.4 groundwork), not released. **There is no download yet**, and no image on any registry. The image and the Compose file are built by the release workflow and tried in CI, and **neither has run on GitHub yet**; nothing here has been tried on a person's own Docker.

Docker Compose is an optional way to run Anvil Books for people who already run containers (a container is a packaged program that runs in isolation). Docker is never required, and it is not the recommended path: the desktop app and the web-host ZIP come first.

## What you get

- **One container**, built on FrankenPHP's official image, with the app inside it.
- **Your data in a named volume** (`anvil-books-data`): the SQLite database, settings, keys, backups and logs. Removing or replacing the container keeps it.
- **Only this computer can reach it.** The port is published on 127.0.0.1 (48080 unless you set `ANVIL_HOST_PORT`).
- **A health check**, and a locked-down container: an ordinary user, no capabilities, no new privileges.
- **MariaDB, if you want it**: a database service in the same file, switched off until you remove its comment marks.

## Starting it

A release (once there is one) holds the image as a file, `anvil-books-<version>-docker-image.tar.gz`, and the Compose file, `anvil-books-<version>-compose.yml`. In a folder of its own:

```bash
docker load -i anvil-books-<version>-docker-image.tar.gz
cp anvil-books-<version>-compose.yml compose.yml
docker compose up -d
```

Open <http://127.0.0.1:48080>. The setup pages ask for a setup code, which only someone who can run commands in the container can read:

```bash
docker compose exec app anvil-books setup-code
```

Then go through setup as on any install (the database step says the database is already chosen). To build the image yourself from a checkout instead, see [the Docker files](../../build/docker/README.md#building-the-image).

## MariaDB instead of SQLite

SQLite in the volume is the default and suits one person. To use MariaDB, **before you go through setup**:

1. Remove the `#db ` in front of every line in `compose.yml` that has it, for example with `sed -i 's/^\( *\)#db /\1/' compose.yml`.
2. Set a password for the app's database user in `ANVIL_DB_PASSWORD`, in the environment or in a file called `.env` beside `compose.yml`.
3. `docker compose up -d`.

MariaDB keeps your books in a volume of its own; the app's volume keeps the settings, keys, backups and logs. An install does not move from one database to the other by itself: to change later, export it and import it into a new install (see [backup and restore](../backup-restore.md)).

## Day to day

- **Stop and start:** `docker compose down` and `docker compose up -d`. `down` keeps the volume; **`down -v` deletes it, and your data with it.**
- **Backups:** Settings › Backups, as on any install. The backups are in the volume (`/var/lib/anvil-books/backups`); copy them out with `docker compose cp app:/var/lib/anvil-books/backups ./backups`, and keep a copy of your backup key somewhere else.
- **A command by hand:** `docker compose exec app anvil-books artisan <command>`, for example `anvil:backup:key`, with the same settings the server has.
- **Logs:** `docker compose logs app`, and `logs/` in the volume.
- **Updating:** a new version is a new image. Make a backup, load the new image, change the version in `compose.yml`'s `image:` line, and `docker compose up -d`: the first start runs the migrations. The app's own Settings › Updates does not apply to a container, and says so.

## What has been tried

Only in CI, in the `docker` job of the desktop trial workflow (its results are not recorded here yet; the release workflow has built the image on GitHub): the image built on GitHub's Ubuntu runner; the Compose file brought up with SQLite and, separately, with the MariaDB service switched on as above; the health check turning healthy; `/up` on the host's port; the port on 127.0.0.1 only; the app as an ordinary user with no capabilities; the data and a private key in the volume; the setup code; setup and sign-in through the published port; a backup key and a backup made by hand; the data kept across `down` and `up`; and `down -v` removing the volume. Not tried: a person's own Docker or Docker Desktop, Podman, arm64, and running it for days.

See also: [documentation index](../README.md), [databases](../databases.md), [backup and restore](../backup-restore.md), [the Docker files](../../build/docker/README.md).
