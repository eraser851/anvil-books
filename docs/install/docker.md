# Install with Docker Compose

Status: built, **not yet released**. **There is no download**, and no image on any registry; a release does not hold the image or the Compose file. They are built and tried by the desktop trial's `docker` job (the release workflow also built the image on GitHub on October 27, 2026, before Docker left the release), and **neither has run on GitHub yet**; nothing here has been tried on a person's own Docker.

Docker Compose is an optional way to run Anvil Books for people who already run containers (a container is a packaged program that runs in isolation). Docker is never required, and it is not the recommended path: the desktop app and the web-host ZIP come first.

## What you get

- **One container**, built on FrankenPHP's official image, with the app inside it.
- **Your data in a named volume** (`anvil-books-data`): the SQLite database, settings, keys, backups and logs. Removing or replacing the container keeps it. In a container SQLite keeps its ordinary journal: the image sets `ANVIL_SQLITE_WAL=false`, because a volume can be a folder on another computer, where the write-ahead log cannot be trusted (see [databases](../databases.md#sqlites-two-extra-files)). Keep the volume on the Docker host's own disk, not on a network share.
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
- **A forgotten password:** `docker compose exec app anvil-books artisan anvil:password:reset`. It asks for the new one twice; what you type is not shown.
- **Logs:** `docker compose logs app`, and `logs/` in the volume.
- **Updating:** a new version is a new image. Make a backup, load the new image, change the version in `compose.yml`'s `image:` line, and `docker compose up -d`: the first start runs the migrations. The app's own Settings › Updates does not apply to a container, and says so.

## Letting other computers in

Status: the settings below are built, and nothing else is. No reverse proxy is set up or tried, and the two checks marked below have not run on GitHub yet.

As it comes, only the computer that runs Docker can reach the app: the port is published on `127.0.0.1`, and the app answers only when it is asked for as `127.0.0.1` or `localhost`. To let other computers in you put a reverse proxy in front (a web server that passes requests on to the app and adds HTTPS). That part is yours to set up. The app needs two settings, in the environment or in the `.env` file beside `compose.yml`:

- **`ANVIL_HOST`**: the host names people will type to reach the app, separated by spaces, for example `ANVIL_HOST=books.example.test`. A name is letters, digits, dots and dashes; the container does not start with anything else in it. A request that asks for any other name is refused with "421" and never reaches the app. `127.0.0.1` and `localhost` always work, so the health check does not depend on this.
- **`ANVIL_TRUSTED_PROXIES`**: the address the proxy's requests come from, as the container sees it, or a range of addresses, for example `ANVIL_TRUSTED_PROXIES=172.16.0.0/12` (the range Docker usually takes its networks from). Without it, every visitor seems to come from the proxy's address, so they all share one sign-in limit, and one person's wrong passwords can lock everyone out for a minute. With it, the app believes the proxy, and only the proxy, about each visitor's real address. There is no "trust everyone" value, because then anyone could claim any address and never be limited.

Set `APP_URL` in `compose.yml` to the address people use (for example `https://books.example.test`), so links the app writes are right.

**How big a request may be.** 10 MB, except in the three places where the app asks for a large file: a backup or an export on the setup pages, and an update package. Anything bigger anywhere else, the sign-in form included, is refused with "413".

**The setup code.** Behind a proxy, enter it by hand (`docker compose exec app anvil-books setup-code`). Nothing opens setup for you.

## What has been tried

Only in CI, in the `docker` job of the desktop trial workflow (its results are not recorded here yet; the release workflow has built the image on GitHub): the image built on GitHub's Ubuntu runner; the Compose file brought up with SQLite and, separately, with the MariaDB service switched on as above; the health check turning healthy; `/up` on the host's port; the port on 127.0.0.1 only; the app as an ordinary user with no capabilities; the data and a private key in the volume; the setup code; setup and sign-in through the published port; a backup key and a backup made by hand; the data kept across `down` and `up`; and `down -v` removing the volume. Not tried: a person's own Docker or Docker Desktop, Podman, arm64, and running it for days.

Not tried yet: the host-name rule and the 10 MB rule in the container's server settings. The Docker job has two new checks for them (a request for a wrong host name gets 421; a sign-in form of 11 MB gets 413), which have not run on GitHub. The app's own half of both rules, and the trusted-proxies setting, pass the test suite. No reverse proxy has been tried at all.

See also: [documentation index](../README.md), [databases](../databases.md), [backup and restore](../backup-restore.md), [the Docker files](../../build/docker/README.md).
