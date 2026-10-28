# The desktop program's license texts

The desktop packages hold FrankenPHP's official release program, and that program holds PHP, Caddy, Go's runtime and, in the Linux program, a set of C libraries and PHP extensions, each under its own license. Their texts go into every release's third-party notices (`scripts/bill-of-materials.php notices`), and the components into its bill of materials (`sbom`).

The texts are gathered **once per pinned FrankenPHP version** (plan decision R10), into a folder named after the release tag:

| Folder | FrankenPHP | Gathered |
|---|---|---|
| [frankenphp-v1.13.1](frankenphp-v1.13.1/sources.json) | v1.13.1 | October 28, 2026: 67 components |

## What a folder holds

- `texts/<name>.txt`: each component's license text, exactly as its project's own repository has it at that version (several files of one project are joined, each after a `==> path <==` line).
- `sources.json`: where each text came from. For every component: its name, kind, project, version, SPDX license, the repository, the tag or branch, the commit, the paths and addresses fetched, the text's SHA-256, how the version was decided, and a note for anything uncertain. It also names the static-php-cli commit the Linux build used, and what is not covered yet.

## How the versions were decided

- **FrankenPHP, PHP and Caddy:** the pinned release, and the PHP and Caddy it reports (the desktop trial prints them).
- **Go:** the Go image FrankenPHP's build uses (its `docker-bake.hcl`), at the newest patch release on the release's build day.
- **The libraries and the bundled PHP extensions:** FrankenPHP's static build fetches static-php-cli's `main` branch when it builds, and static-php-cli takes most libraries at their newest release then. So the list comes from static-php-cli's configuration as it was on the build day, and each version is the newest release on that day (or the fixed version where static-php-cli pins one). The program does not record its libraries' versions, so a few may differ by a patch release; `sources.json` says which are uncertain.

## Not covered yet

Listed in `sources.json` (`not_covered`): the other Go modules the program is built with, the Windows release folder's own libraries (the Windows package keeps the license files that folder carries, in `licenses\`), and a few sources bundled inside other sources.

## When the pinned version changes

CI checks that the version pinned in the workflows (`PINNED_VERSION`) has its folder here, with every text its `sources.json` lists and the same SHA-256 (`php scripts/bill-of-materials.php check-notices`). So a new pin needs a new folder: the texts gathered again, the same way, from the projects' own repositories, with `sources.json` written for them. The release workflow then reads the folder of the version it builds, and stops if there is none.
