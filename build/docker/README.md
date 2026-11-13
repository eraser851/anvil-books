# Docker Compose files

Status: built, **not yet released**; built and tried only in CI, by the desktop trial's `docker` job. A release does not hold the image (the release offers the Windows installer and the Linux tarball). The release workflow built the image on GitHub once (October 27, 2026, `0.4.0-preview.1`, on FrankenPHP's official image by its digest), before Docker left the release; the Compose trial's results are not recorded here yet. No image is published.

Docker is an optional way to run Anvil Books for people who already run containers. It is never required and it is not the recommended path: the desktop app and the web-host ZIP come first. Everything here takes its names from `product.json` (see [the shared platform](../../docs/shared-platform.md)), so another application on the platform can use the same files.

## What is here

| File | What it is |
|---|---|
| [build-image.sh](build-image.sh) | Builds the image `<id>:<version>` and renders `compose.yml` (see below). |
| [Dockerfile.template](Dockerfile.template) | The image: FrankenPHP's official image, the PHP extensions it lacks (gd, intl, zip, pdo_mysql), the app in `/opt/<id>/app` (read-only, owned by root), an ordinary user to run it, the data folder `/var/lib/<id>`, and a health check on `/up`. |
| [entrypoint.sh.template](entrypoint.sh.template) | The entry point, `/usr/local/bin/<id>` in the image: the first-run steps (the data folder, the database, the application key, the migrations, the setup code), then the scheduler and the server. Also `<id> artisan ...` and `<id> setup-code`. |
| [Caddyfile.template](Caddyfile.template) | The server configuration inside the container: the desktop one, listening on the container's port on every address inside the container, logging to the container's output. |
| [compose.yml.template](compose.yml.template) | The Compose file: one service, a named volume, the port on 127.0.0.1, the health check, and an optional MariaDB service left commented out. |
| [compose-trial.sh](compose-trial.sh) | The CI trial (the `docker` job of `.github/workflows/desktop-trial.yml`). |

## Building the image

From a checkout, after `composer install --no-dev --optimize-autoloader` and `npm ci && npm run build`:

```bash
DOCKER_BASE_IMAGE=dunglas/frankenphp:1.13.1-php8.5 bash build/docker/build-image.sh 0.4.0-preview.1 dist
```

It stages the app the way every desktop build does (`packages/platform/desktop/package/stage-app.sh`), renders the three image files beside it, builds the image `anvil-books:0.4.0-preview.1`, writes `dist/compose.yml`, and writes the base image's digest to `dist/docker-base-image.txt` (for the bill of materials). With `DOCKER_SAVE=1` it also writes `dist/anvil-books-0.4.0-preview.1-docker-image.tar.gz`, which `docker load -i` reads: that is the file the release workflow keeps. The base image is not pinned to a digest yet; pin it (`name:tag@sha256:...`) after the first green run.

## What the Compose file does

- **One service.** The app, from the image `anvil-books:<version>`, restarted unless stopped, with a small init process (`init: true`) so the scheduler's processes are reaped.
- **One named volume** for the data (`anvil-books-data`, mounted at `/var/lib/anvil-books`): the SQLite database, settings, keys, backups and logs. Replacing or removing the container keeps it; `docker compose down -v` deletes it.
- **Loopback only by default.** The port is published as `127.0.0.1:48080:8080`, so only this computer can reach the app. Inside the container the app listens on every address, because Docker's port publishing needs that; the limit is applied on the host side. `ANVIL_HOST_PORT` changes the host's port. To let other computers connect you would have to change the left side of the port line yourself, and put a reverse proxy with HTTPS in front; that is not recommended and is not documented here.
- **Locked down.** The app runs as an ordinary user, with every capability dropped (the program's own file capability is removed in the image) and no new privileges.
- **A health check** on `/up` every 30 seconds, with two minutes for the first start (the migrations).
- **MariaDB, optional.** The Compose file holds a MariaDB service and the app's settings for it, commented out with `#db `. Removing those marks (`sed -i 's/^\( *\)#db /\1/' compose.yml`) and setting `ANVIL_DB_PASSWORD` switches the app to MariaDB, in a volume of its own; the app's volume still keeps the settings, keys, backups and logs. Choose before setup: an install does not move between databases by itself.

## What the first start does

The entry point does the desktop runner's first-run steps, for a container: the folders in the data folder, the SQLite file (or waiting for the MariaDB server), the application key (from `APP_KEY`, or made once in `app.key`, private, never replaced), the migrations when the version changes, and the setup code until setup has finished. Read the code with `docker compose exec app anvil-books setup-code`; it is never written to a log. It also checks two optional settings and does not start with a bad one: `ANVIL_HOST` (the host names the server answers to, besides `127.0.0.1` and `localhost`; only names are let through, because the server's settings file takes them as they are) and `ANVIL_TRUSTED_PROXIES` (the reverse proxies in front of it). Then it starts the scheduler (the daily backup and the hourly catch-up check) and the server. The server refuses a request for a host name that is not its own or listed (421), and a request of more than 10 MB anywhere but the three addresses that take a large file (see [Install with Docker Compose](../../docs/install/docker.md#letting-other-computers-in)). A new version is a new image: the app's own updater has no program folder to replace in a container, and says so.

## What only CI has tried

The `docker` job builds the image on GitHub's Ubuntu runner and runs `compose-trial.sh` twice, with SQLite and with the MariaDB service switched on as above: the health check turns healthy, `/up` answers on the host, the port is on 127.0.0.1 only, the app runs as an ordinary user with no capabilities, the data and a private key are in the volume, `setup-code` prints the code, setup and sign-in pass the smoke test through the published port, `artisan` makes a backup key and a backup, the data is kept across `down` and `up`, and `down -v` removes the volume. Its results are not recorded here yet. Two checks were added after its last run and have not run at all: a request for a wrong host name is refused with 421, and a sign-in form of 11 MB with 413. Nothing here has been tried on a person's own Docker.

See also: [the Docker install page](../../docs/install/docker.md), [the desktop build](../../packages/platform/desktop/README.md).
