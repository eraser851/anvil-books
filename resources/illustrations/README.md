# Anvil Books' illustrations

Engraved, single-color drawings for the empty states and the error pages, drawn as one set with Anvil Keep's outside this repository; only the finished files are here. Each is shown inline (`anvil-ui::partials.illustration`, which reads the file through `Anvil\Ui\Illustration`), so it takes the theme's quiet ink, `--muted`, through `currentColor`: no inline style and no `<img>`, as the Content Security Policy requires. `components.css` sizes them (`.illustration`: 144 px wide, 112 px on a phone).

They are decorative only: every file has `aria-hidden="true"` and `focusable="false"`, no title and no text, and the words beside each say what it shows. A file is used only when it is a small SVG with no script, style or event attribute.

| File | Where |
|---|---|
| `home.svg` | Home, beside the pre-release note |
| `backups.svg` | Settings › Backups, when there are no backups yet |
| `updates.svg` | Settings › Updates, when nothing is waiting |
| `branding.svg` | Settings › Branding, when there is no logo yet |
| `not-found.svg` | Error page 404 |
| `forbidden.svg` | Error page 403 |
| `expired.svg` | Error page 419 |
| `server-error.svg` | Error page 500 |
| `maintenance.svg` | Error page 503 |
| `setup-done.svg` | Setup's last page, "Review and finish" |
