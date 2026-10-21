# Branding and themes

Status: partly built. [Settings > Branding](#settings--branding) (business name and address, logo, accent color) and [Settings > Appearance](#settings--appearance) (themes, Custom, light and dark, fonts) work in the app today and are covered by the project's automated tests. Everything under [Planned](#planned) is not built. Anvil Books is a pre-release and nothing is installable yet, so none of this has been used by anyone outside the project.

## Settings > Branding

Open it from "Branding" in the sidebar, next to Appearance. You need to be signed in. It has three parts, each with its own form and its own save button, so a mistake in one never holds back another. Nothing here leaves your computer or your server: there are no remote images and nothing is fetched from another site.

### Business name and address

This is the name (and the optional address) you gave in the setup wizard. You can change both here. The name is shown as the heading of the home page.

Saving changes only the `business` part of `settings.json` in the data folder. Every other field in that file, including the database section and its password, is written back exactly as it was, and the file is replaced in one step. If the settings file is damaged, or holds something unexpected, the page says so and leaves the file as it is, because it may hold the only copy of the database password. The product name that shows in the sidebar and in browser tabs is a different thing: it is set with `ANVIL_PRODUCT_NAME` in the environment file.

### Logo

Upload a PNG, JPEG or WebP picture of 1 MB or less. What the file really is gets decided from its contents, never from its name or from the type the browser reports. A web page, a script, an SVG or a GIF with a `.png` name is refused.

The picture is not kept as it was uploaded. It is checked, then redrawn as a new PNG with PHP's gd extension:

- If its longest side is more than 1024 pixels, it is scaled down to fit, keeping its shape. A smaller picture is never scaled up. Transparency is kept.
- Only the pixels are copied. Anything else the file carried is gone: camera details, a location, comments, color profiles, and data hidden after the picture. The stored file holds nothing but the picture. (A JPEG's rotation flag is one of the details that go, so turn a photo upright before you upload it.)
- A small file can hold an enormous picture. The size in pixels is read from the file's header and checked (16 million pixels at most, and only if PHP has the memory for it) before anything is decoded.
- Uploading a new logo replaces the old one. "Remove logo" deletes it.

The logo needs the PHP gd extension. Without it the page says so and the upload is switched off. The extension lists for the planned desktop apps include it.

Where it is kept and how it is served:

- The stored logo is `branding/logo.png` in the data folder, written in one step and private to its owner (mode 0600, on systems that support file modes). It is never inside `public/`.
- It is served by the address `/branding/logo`, with `Content-Type: image/png`, `X-Content-Type-Options: nosniff`, and an `ETag` and `Last-Modified`, so a browser that already has it is told "not modified". The pages ask for `/branding/logo?v=<fingerprint>`, and a browser may keep a copy of an address that names the current logo for a year. A new logo has a new fingerprint.
- It starts no session and sets no cookie, and it needs no sign-in, because the sign-in page shows it. It only works once setup has finished. Before that, like every other page, it goes to the start of setup, and the setup pages do not point at it.

Where it shows: beside the product name in the sidebar, and on the pages without a sidebar (sign-in, setup and error pages).

### Accent color

A color picker, with the hex value beside it. This is the install's own accent: the color a person's first Custom theme starts from in Settings > Appearance. It does not change the eight ready-made themes, and a Custom theme someone has already saved keeps its own colors.

- It must be a hex color such as `#1d5fbf`. Three digits are accepted and written out in full.
- It is checked with the same contrast rules as the Custom theme (see below). A color that is too light to read as links and buttons on a white page is refused, and the message names the closest color that works, for example "The closest color that does is #776d04." Needing a lighter color in dark mode is normal for any brand color and does not count against it.
- Leave the box empty and save to go back to the default.

### Where the settings are kept

| What | Where |
|---|---|
| Business name and address | `business` in `settings.json` (the data folder) |
| Accent color | `branding.json` in the data folder |
| Logo | `branding/logo.png` in the data folder |

`branding.json` holds only the fields it knows (today just `accent`), is written in one step and is private to its owner. A field it does not know is ignored and dropped the next time the file is written. See [configuration](configuration.md#the-data-folder) for the files in the data folder.

### Which setting wins

| | The app's own setting (Settings > Branding) | Else the environment | Else |
|---|---|---|---|
| Logo | The uploaded logo | `ANVIL_LOGO`: a path to a file inside `public/`, with no web address and no `//` | The product name on its own |
| Accent color | The accent saved in `branding.json` | `ANVIL_ACCENT` | `#1d5fbf` |

A choice made in the app is more specific than a default in the environment file, so it wins. Removing the uploaded logo, or clearing the accent, brings the environment's value back. `ANVIL_LOGO` stays supported as a fallback, for people who set up a branded install from the environment file.

## Settings > Appearance

Open it from "Appearance" in the sidebar. These choices are each person's own and are kept in cookies in that person's browser, not in the install. High contrast and the other choices can differ from person to person.

- **Light, dark or follow the device.**
- **Eight ready-made themes,** each in a light and a dark version: Harbor, Fern, Clay, Glacier, Orchid, Volt, Saffron and Lagoon. **High contrast** is a separate accessibility choice and is not one of the eight.
- **Custom,** a ninth choice. You pick an accent color, an optional sidebar color, a page tone (cool, neutral or warm), a heading font and the corners (square, soft or round), and the app works out every other color, light and dark, from those. "Start from" copies the choices of one of the ready-made themes. A live preview shows both modes.
- **Contrast.** If a color you pick would be hard to read, the app keeps its hue and moves its lightness until the text passes the accessibility contrast checks (WCAG 2.2 level AA), and the page tells you what it changed ("Adjusted so text stays readable"). A Custom theme cannot fail those checks. The project's tests feed the derivation a wide range of colors, and `php artisan anvil:contrast` checks every shipped theme.
- **Fonts,** chosen separately from the theme: for headings the theme's own font, Inter, Montserrat, Source Serif 4 or JetBrains Mono; for body text Inter, Source Serif 4, the system font or Atkinson Hyperlegible. The fonts are bundled with the app, so nothing is loaded from the internet.
- **Custom colors are served as a normal stylesheet** (`/appearance/custom.css`), so the strict Content Security Policy needs no exception. There are no inline styles or scripts anywhere.

## Planned

- Choosing the install's default theme and mode in Settings. Today only the environment file sets them (`ANVIL_PALETTE` and `ANVIL_THEME`).
- Theme presets in Settings and an accent-color ramp (several shades worked out from one accent).
- The business name and address on invoices and other documents, once those exist.
- An option to follow your Omarchy theme on Linux.

See also: [configuration](configuration.md), [security model](security-model.md).
