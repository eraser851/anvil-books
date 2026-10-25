# Docker Compose templates

Status: planned; not built or tested.

Docker is an optional way to run Anvil Books for people who already run containers. It is never required and it is not the recommended path: the desktop app and the web-host ZIP come first. There is no container image yet, and nothing here has been run.

## What the template does

[compose.yml.template](compose.yml.template) describes:

- **One service.** The app, from the image named by `{{IMAGE}}` and `{{VERSION}}`.
- **One named volume.** All of the app's data (the SQLite file and uploads) is kept in the volume named `{{VOLUME_NAME}}`, so replacing or removing the container keeps your data.
- **Loopback only by default.** The port is published as `127.0.0.1:{{PORT}}:{{CONTAINER_PORT}}`, so only this computer can reach the app. Inside the container the app listens on all addresses, because Docker's port publishing needs that; the limit is applied on the host side.

To let other computers connect, you would have to change the left side of the port line yourself. If you do, put a reverse proxy with HTTPS in front of it. That setup is not recommended and is not documented here.

## Using it

A later build step fills in the `{{PLACEHOLDER}}` values and writes `compose.yml`. The meaning of each placeholder is in the [placeholder table](../../packages/platform/desktop/README.md#placeholders). Nothing is rendered in this repository yet, and `php scripts/check-templates.php` checks the Compose template along with the desktop templates.

## What is not verified

- There is no image and no Dockerfile. The template assumes an image that serves the app on all addresses inside the container.
- The serve command in the template is the same unverified guess as the desktop one; see the [open verification items](../../packages/platform/desktop/README.md#open-verification-items).
- The template does not do the first-run steps the desktop app does (the storage folders, the SQLite file, the application key and the migrations; see [First run](../../packages/platform/desktop/README.md#first-run)). An image would have to do them, or the Compose file would need an `APP_KEY` and a one-off migration step. Neither exists yet.
- Only SQLite is covered. Using MySQL or MariaDB would need a second service, which is not templated.
- A container health check is not included.

See also: [the Docker install page](../../docs/install/docker.md).
