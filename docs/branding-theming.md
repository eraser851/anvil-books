# Branding and themes

Status: built. [Settings > Branding](#settings--branding) (business details, logo, accent color) and [Settings > Appearance](#settings--appearance) (themes, Custom, the dark-only presets, following Omarchy, light and dark, fonts, the look for everyone, the accent ramp) work in the app today and are covered by the project's automated tests and its browser test. Anvil Books is a pre-release and nothing is installable yet, so none of this has been used by anyone outside the project.

## Settings > Branding

Open it from Settings, then "Branding" in the settings list. You need to be signed in as the owner: what is set here is what everyone sees, so anyone else does not see the page in the list and gets a 403. It has three parts, each with its own form and its own save button, so a mistake in one never holds back another. Nothing here leaves your computer or your server: there are no remote images and nothing is fetched from another site.

### Business details

This is the name (and the optional address) you gave in the setup wizard, and a phone and an email, each optional, which are asked for only here. You can change them all. The name is shown at the top of each page on a wide screen, and at the top of a printed page.

The name, the address, the phone and the email are printed at the top of invoices, credit notes, [estimates](estimates.md) and statements, the phone and the email under the address. A document that was issued keeps what it was issued with, so a change reaches only those issued from now on, and statements, which are made when you ask. An empty one prints nothing. A receipt for a payment has the name and the address only.

- **Phone:** one line of at most 40 characters, written as you like, with a country code or an extension.
- **Email:** one address of at most 255 characters, such as `office@example.com`. Anvil Books sends nothing to it.

Each save that changes something is one line in the history, with what changed, before and after.

Saving changes only the `business` part of `settings.json` in the data folder. Every other field in that file, including the database section and its password, is written back exactly as it was, and the file is replaced in one step. If the settings file is damaged, or holds something unexpected, the page says so and leaves the file as it is, because it may hold the only copy of the database password. The product name that shows in the sidebar and in browser tabs is a different thing: it is set with `ANVIL_PRODUCT_NAME` in the environment file.

### Logo

Upload a PNG, JPEG or WebP picture of 1 MB or less. What the file really is gets decided from its contents, never from its name or from the type the browser reports. A web page, a script, an SVG or a GIF with a `.png` name is refused.

The picture is not kept as it was uploaded. It is checked, then redrawn as a new PNG with PHP's gd extension:

- If its longest side is more than 1024 pixels, it is scaled down to fit, keeping its shape. A smaller picture is never scaled up. Transparency is kept.
- Only the pixels are copied. Anything else the file carried is gone: camera details, a location, comments, color profiles, and data hidden after the picture. The stored file holds nothing but the picture. (A JPEG's rotation flag is one of the details that go, so turn a photo upright before you upload it.)
- A small file can hold an enormous picture. The size in pixels is read from the file's header and checked (16 million pixels at most, and only if PHP has the memory for it) before anything is decoded.
- Uploading a new logo replaces the old one. "Remove logo" deletes it.

The logo needs the PHP gd extension. Without it the page says so and the upload is switched off. The desktop apps' extension lists include it.

Where it is kept and how it is served:

- The stored logo is `branding/logo.png` in the data folder, written in one step and private to its owner (mode 0600, on systems that support file modes). It is never inside `public/`.
- It is served by the address `/branding/logo`, with `Content-Type: image/png`, `X-Content-Type-Options: nosniff`, and an `ETag` and `Last-Modified`, so a browser that already has it is told "not modified". The pages ask for `/branding/logo?v=<fingerprint>`, and a browser may keep a copy of an address that names the current logo for a year. A new logo has a new fingerprint.
- It starts no session and sets no cookie, and it needs no sign-in, because the sign-in page shows it. It only works once setup has finished. Before that, like every other page, it goes to the start of setup, and the setup pages do not point at it.

Where it shows: beside the product name at the top of the rail, and on the pages without a rail (sign-in, setup and error pages).

### Accent color

A color picker, with the hex value beside it. This is the install's own accent: the color a person's first Custom theme starts from in Settings > Appearance. It does not change the twelve ready-made themes, and a Custom theme someone has already saved keeps its own colors.

- It must be a hex color such as `#1d5fbf`. Three digits are accepted and written out in full.
- It is checked with the same contrast rules as the Custom theme (see below). A color that is too light to read as links and buttons on a white page is refused, and the message names the closest color that works, for example "The closest color that does is #776d04." Needing a lighter color in dark mode is normal for any brand color and does not count against it.
- Leave the box empty and save to go back to the default.

### Where the settings are kept

| What | Where |
|---|---|
| Business name, address, phone and email | `business` in `settings.json` (the data folder) |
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

Open it from Settings, then "Appearance". It has two parts: **Just for you**, kept in cookies in your own browser, and **For everyone**, which only the owner can change. A person's own choices win in the browser where they made them; anyone who has not made any sees the look for everyone, and so do the sign-in and setup pages.

- **Light, dark or follow the device.**
- **Twelve ready-made themes,** each in a light and a dark version: Harbor, Fern, Clay, Glacier, Orchid, Volt, Saffron, Lagoon, Claret, Pewter, Lichen and Linen. **High contrast** is a separate accessibility choice and is not one of the twelve.
- **An accent never looks like a warning.** Each theme's accent (links, the main button, the current marker) is kept clearly apart from that theme's danger, warning and success colors: at least 30 degrees of hue from each, checked by `php artisan anvil:contrast`. Five themes changed their accent for this in November 2026, and kept everything else: Lagoon's is sea blue (it was coral, beside its red), Saffron's indigo (it was gold, beside its amber), Clay's deep teal (it was terracotta, beside its red), Fern's spruce, a blue-green (it was a forest green, beside its green; Fern keeps its green sidebar, cream paper and headings), and Volt's, in light mode, black with lime words on it (it was a green, beside its green). One theme is allowed to be nearer, and the command says so each time it runs: Volt in dark mode keeps its electric lime.
- **Two dark-only presets: Terminal** (deep blue-black with a periwinkle accent; numbers, table headings, labels and tags in a monospaced font; the tags without the labels' extra letter-spacing) **and Hearth** (warm charcoal with an amber accent). Choosing one switches the mode off, and says why; your own mode comes back when you choose another theme, Custom included. No product opens in either by default.
- **One tag style in every theme.** A status (such as "Paid", "Due soon" or "Failed") and a pill (such as "Default") share one look: the words as written, in sentence case, at 0.8rem and weight 600, with 2 px by 8 px of padding. Only their colors come from the theme.
- **Custom,** a choice of its own. You pick an accent color, an optional sidebar color, a page tone (cool, neutral or warm), a heading font and the corners (square, soft or round), and the app works out every other color, light and dark, from those. "Start from" copies the choices of one of the ready-made themes, Terminal or Hearth. A live preview shows both modes.
- **Follow Omarchy,** on a Linux desktop install where an Omarchy theme is found: the app reads the current Omarchy theme's colors (`colors.toml`, or else `alacritty.toml`; Omarchy 4's named colors in `~/.local/state/omarchy`, and Omarchy 3's numbered ones in `~/.config/omarchy`), checked in CI against every theme of Omarchy's pinned release, and works out a theme from them with Custom's rules, so it always passes the contrast checks. It follows a change of Omarchy theme the next time a page loads or the window comes back into focus. If the theme cannot be read, the look for everyone is used.
- **The accent ramp.** Every theme has nine shades of its accent, from the one nearest the page (100) to the farthest (900), worked out from the one accent color and checked like everything else: selected rows use 100, a row under the pointer 200, and the keyboard's focus outline 800. The Preview section shows any theme with its ramp. `php artisan anvil:ramp --check` confirms the shipped stylesheet's ramps are up to date.
- **Contrast.** If a color you pick would be hard to read, the app keeps its hue and moves its lightness until the text passes the accessibility contrast checks (WCAG 2.2 level AA), and the page tells you what it changed ("Adjusted so text stays readable"). A Custom theme cannot fail those checks. The project's tests feed the derivation a wide range of colors, and `php artisan anvil:contrast` checks every shipped theme: the sixteen text pairs, the focus outline, the ramp and the sidebar's own colors.
- **Fonts,** chosen separately from the theme: for headings the theme's own font, Inter, Montserrat, Source Serif 4 or JetBrains Mono; for body text Inter, Source Serif 4, the system font or Atkinson Hyperlegible. The fonts are bundled with the app, so nothing is loaded from the internet.
- **For everyone** (owner only): the install's theme, mode and fonts, or a copy of the owner's Custom colors as they are when saved. It is kept in `appearance.json` in the data folder; with no file, the environment's `ANVIL_PALETTE` and `ANVIL_THEME` apply, and else the product's own default.
- **The top line's buttons and this page stay in step.** Changing the theme or the mode with the buttons at the top of the page while this page is open changes the form too, so Save never puts an older choice back.
- **"Use the look for everyone"** clears your own choices in this browser. It is a button that posts a form, with the page's token; opening its address does nothing.
- **Custom colors are served as a normal stylesheet** (`/appearance/custom.css`, and `/appearance/everyone.css` for the look for everyone), so the strict Content Security Policy needs no exception. There are no inline styles or scripts anywhere.

### Four of the themes

The same page, Home, of the made-up business of the project's tests, in light mode, in the four themes added in December 2026. Each has a dark version too.

**Claret.** Burgundy on a blush page, with a wine-dark sidebar and serif headings. Its danger color is an orange-red, so a burgundy button is never read as a warning.

<img src="images/books-theme-claret-light-desktop.png" width="820" alt="Home in Claret, light: a blush page with white-pink cards, a wine-dark sidebar, a burgundy New expense button, burgundy links and serif headings.">

**Pewter.** Silver, graphite and near-black, with sharp corners. Only the state colors (such as paid, due and overdue) have any color, so they stand out; links are told from other text by their underline.

<img src="images/books-theme-pewter-light-desktop.png" width="820" alt="Home in Pewter, light: a pale silver page with white cards, a near-black sidebar, a graphite New expense button and grey underlined links.">

**Lichen.** Olive green on warm ivory, with a pale sage sidebar and rounded corners.

<img src="images/books-theme-lichen-light-desktop.png" width="820" alt="Home in Lichen, light: an ivory page with cream cards, a pale sage sidebar with dark text, an olive New expense button and olive links.">

**Linen.** Undyed cloth and warm brown ink, with a flax sidebar and serif headings. Denim blue is the one accent.

<img src="images/books-theme-linen-light-desktop.png" width="820" alt="Home in Linen, light: a linen-colored page with cream cards, a flax sidebar with dark text, a denim blue New expense button, denim links and serif headings.">

## On a phone

Up to 760 pixels wide, the rail folds into a menu at the top of the page: its button shows the product's name, and opens, in place, the page links and who is signed in; it is a plain disclosure, so it opens and closes without JavaScript. The theme, the mode, Lock now and Sign out stay beside it as buttons of 44 px, with the search box under them. A backup that is fine is said inside the menu; one that failed or is overdue stays in sight under the top line. On a wider screen the rail stays at the left with who is signed in at its foot.

In a list whose rows stack into blocks, the row's main amount stands at the top right beside its name, when the table names that cell: see [tables on a phone](shared-platform.md#tables-on-a-phone).

## The look (0.6)

The screens follow the approved 0.6 mockups in every theme: a flat rail (Home, then each part of the books once its page exists, then Settings at its foot), a top line with the business's name and the theme, mode, lock and sign-out buttons, quiet cards with a soft table head, tinted notices, and the settings pages as a row of links. Each theme keeps its own corners, colors and fonts: the look sets spacing, lines and weights, and takes every color from the theme's tokens (`packages/ui/resources/css/look.css`). The ledger's components (chips, the amount table, statements, the entry form and its balance bar, checklists, figure rows, phone tables and the CSV preview) are in `packages/ui/resources/css/figures.css`, and every one is shown with its states on the design page (Settings › Design system). The icons are drawn inline by `Anvil\Ui\Icon` (no icon font, nothing loaded from elsewhere).

## Printing

A page printed from any theme, light or dark, is dark ink on white paper, in the theme's own fonts. The navigation, the buttons and the skip link are left out; a table is never cut through a row, and its head is repeated on each sheet; a status keeps its word and an outline, without its color. One small line at the top gives the business, the product and the day it was printed (on the install's own clock). The rules are in `packages/ui/resources/css/print.css`, the one stylesheet that names colors itself.

## The app's icon

Each product carries its icon in `resources/icons` (the icon, a small variant for 16 to 32 px and the mark without its tile, as SVG; PNGs from 16 to 512 px; a Windows `.ico` and the favicon), named in `product.json`'s `icons` and checked when the app starts. The app serves them at `/favicon.ico`, `/icons/<file>` and `/manifest.webmanifest`, also before setup, so a browser tab and an app window show the icon. The mark sits beside the product name on the sign-in, setup and error pages, and the small icon beside the name at the top of the rail; a business's uploaded logo takes the rail's place. The desktop installs show it too: the Windows installer, its Start-menu and desktop shortcuts and the Installed apps entry use the program folder's `.ico`, and on Linux the tarball's `install.sh` and the AUR package put the PNGs and the SVG in the hicolor icon theme, named by the app id, which is the icon the menu entry names. (The desktop trials check the files are installed and named; that check waits for the desktop trial's next run on GitHub.)

See also: [accessibility](accessibility.md), [configuration](configuration.md), [security model](security-model.md).
