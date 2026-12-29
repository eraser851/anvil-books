# Accessibility

Status: built for the pages that exist today (setup, sign-in, the home page, the ledger's pages, the Sales pages, the Expenses pages, the Bank pages, the Recurring pages, the design page, every Settings page, and the error pages). The aim is WCAG 2.2 level AA. The Sales pages are new: the PHP tests check their markup, and the browser test's Sales pages (every Sales page, the pages about issued documents and the reading pages on the invoicing fixture) were run in every theme, both modes and all four widths on December 19, 2026, with no finding. The Expenses pages and Home were run the same way on December 22, 2026: 5,191 renders, with no finding of accessibility or layout (one page did not load in time, and passed when it was run again). The Bank pages, with deposits and reconciling, were run on December 24, 2026 on the sample (four themes, both modes, 320 and 1280 px), together with Home and the ledger's, Sales and Expenses pages: 4,752 renders, with no finding; not yet in every theme and width. The first pages for bills, with the other Expenses pages, were run on the same sample on December 27, 2026: 1,280 renders, with no finding. All the pages of bills, with those that pay and credit them, were then run on it the same day: 1,104 renders, with no finding; and once more, with What you owe and the other pages that show bills: 1,552 renders, with no finding. The Recurring pages, with the journal's question for "Reverse on" and the other pages that show recurring dates, were run on the sample on December 28, 2026: 896 renders, with no finding. The Estimates pages, with the invoice drafts copied from an estimate, a customer's page and the contacts beside them, were run on the sample on December 29, 2026: 480 renders, with no finding. The whole matrix, every page in one run, has not been done since the Sales pages were added.

## What every page does

- **A visible focus outline on every control,** text fields included: a 2 px outline 2 px from the control, in the theme's own focus color (the accent ramp's 800 step; 3 px in High contrast). It reaches at least 3:1 against what is behind it in every theme, light and dark, Custom, Terminal, Hearth and High contrast.
- **"Skip to the page"** is the first stop on every page, and every page has its landmarks: a header, the navigation where there is a rail, and one main region.
- **Errors are tied to their fields.** Each field with a problem says so under it, and is announced as invalid with the message. The summary at the top of the form lists the problems, and each one is a link to its field.
- **Text contrast** of at least 4.5:1 (body text at least 7:1) in every theme, both modes, checked by `php artisan anvil:contrast`. A Custom theme, and a theme worked out from Omarchy, cannot fail it.
- **Tags in the words as written.** Every tag (a status such as "Paid" or "Due soon", and a pill such as "Default") is one style: sentence case at 0.8rem (12.8 px), weight 600, with no capitals and no letter-spacing added by the stylesheet, so what is read aloud and what is seen are the same words. Their colors are the ones `php artisan anvil:contrast` checks, at 4.5:1 or more.
- **Targets of at least 24 px.** Checkboxes and radio buttons are clicked through their labels.
- **Windows contrast themes** (forced colors): borders, the focus outline, the chosen theme and the current page stay visible.
- **Phones and zoom:** every page works at 320 px wide (what a 1280 px window shows at 400% zoom) without scrolling sideways. Tables become short labelled lists on narrow screens, and a region that still scrolls sideways can be reached and scrolled with the keyboard. Up to 760 px the rail folds into a menu at the top of the page (the product's name, then the page links and who is signed in), a disclosure that works without JavaScript; the theme, the mode, Lock now and Sign out stay in sight as buttons of at least 44 px. Amounts stay at the right of their row when a table becomes a list, and the entry form's lines and an invoice draft's lines become one card each up to 1100 px, so no column is squeezed.
- **Printing:** dark ink on white paper from every theme, light or dark, at 7:1 or more, without the navigation and the buttons, with table rows kept whole. Receivables and a customer's statement print as reports: without their date form, tabs and page links, the figures right-aligned in their columns and the totals ruled.
- **Status in words.** An invoice's status (open, part paid, overdue, paid, written off, void, draft) is always written, never shown by color alone; a void invoice's figures are also struck through. So is every other mark: "Carried in", "Kept as credit", "Void", a month "Below zero" on the sales tax summary (whose figure is also in brackets, with a sentence), and whether receivables equal the ledger (a sentence with a check, or a warning that names the difference).
- **Tables of figures** have a caption (read by a screen reader, saying what the rows are and their order), column headers, and figures in tabular numbers, right-aligned. The aging, the sales tax summary by month and other wide tables scroll sideways inside their own named region, which the keyboard can reach, and never move the page; up to 900 px their rows become labelled lists. A long list (a customer's open invoices, the aging's invoices) is in pages of 50, in a navigation region of its own that says which ones are shown ("Open invoices 1 to 50 of 61."), with links to the earlier and later ones.
- **Dates that can't be read** on Receivables, a statement or the sales tax summary give the form back with the date as typed and a sentence tied to its field, never an error page.
- **Forms without a script.** An invoice draft's lines, and an expense's, are added, removed and totalled by sending the form; "Copy message" shows the text in a read-only box to select and copy, with no clipboard script.
- **Motion** only plays when the computer has not asked for reduced motion.

## How it is checked

- **The browser test** (`npm run test:browser`, in `tests/browser`) opens every page in every theme, light and dark, at 320, 390, 768 and 1280 px, in a real browser. On each it runs axe-core's WCAG 2.0, 2.1 and 2.2 A and AA rules and tabs through every control to check its focus outline. It also checks the points above that axe cannot see (errors tied to their fields, the landmarks and skip link, target sizes, forced colors), and that nothing is cut, no word of a button is broken across two lines, and nothing scrolls sideways. A request that fails (a stylesheet, a font, a picture) is asked for once more before it counts: if the second try works it is listed in the report as retried and is not a problem; a second failure is. CI runs a sample of it on every pull request and when CI is started by hand, and all of it instead, in six parts side by side whose reports are then added up, when the box `whole_browser_matrix` is ticked and before a release build; it never runs for a push or at night. The whole matrix is run on a developer's computer before each commit that touches the screens (`npm run build`, then `npm run test:browser`; 62,400 renders on December 29, 2026; on December 23 it was 23,520 and took about two and a quarter hours, and it has not been timed since). It found 101 problems on the pages as they were before 0.5; it finds none now.
- **The behaviours test** (`npm run test:behaviours`, also in `tests/browser`) checks, in the same real browser, what a page does rather than how it reads: the phone menu (also with JavaScript off), the printed page from dark themes, the Appearance form staying in step with the theme and mode buttons, the mode choice coming back after a dark-only theme, the setup wizard's time zone list, and the app lock's page. It also works expenses by keyboard alone with JavaScript off: recording an expense with its lines and a receipt; choosing an account from the list, adding lines, moving between them and removing them, with the focus on the line that is there now after each; a refund, a transfer, paying the card and a sales tax payment; a void, and Void and copy; the list's filters; and a vendor's default account. And it works the bank the same way: an account started, a statement file brought in, a suggested match confirmed and taken off, lines matched by hand, one recorded from the bank's line, and the statement finished.
- **The PHP tests** check the markup of every page on the server: labels, `aria-invalid` and `aria-describedby` on fields with errors, and no inline scripts or styles.
- **A keyboard walk** (below) through every form, done with Tab, Shift+Tab, typing, the arrow keys, Space and Enter only.

## The keyboard walk (October 27, 2026)

Done on a fresh install at 1280 px, with nothing but the keyboard: setup was completed from the setup code to "Finish setup", then signing in, then every Settings page. Every stop showed its focus outline. A group of radio buttons is one stop (the arrow keys move within it, Space chooses).

**Changed since the walk, and not walked again by hand** (the browser test tabs through each of these pages and checks every stop's outline): the welcome page's "On a server" and the same fold at the end of some Settings pages, the time zone on the business step, the currency and fiscal-year steps, General and About and their pages, the 0.6 look (the rail, the top line's buttons, the settings list, Home) and the phone menu. The tables below list the stops of the setup and Settings pages as they are now, from the markup; a walk by hand is still owed, and so is one of the ledger's, the Sales and the Expenses pages, which are in no table here.

| Page | The stops, in order |
|---|---|
| Setup: welcome | Skip to the page · Anvil Books · Setup code · On a server · Continue |
| Setup: database | Skip to the page · Anvil Books · Back · Continue |
| Setup: owner | Skip to the page · Anvil Books · "import it" · "restore it" · Your name · Email address · Password · Type the password again · Back · Continue |
| Setup: business | Skip to the page · Anvil Books · Business name · Address · Time zone · Back · Continue |
| Setup: currency | Skip to the page · Anvil Books · Currency · Back · Continue |
| Setup: fiscal year | Skip to the page · Anvil Books · The fiscal year starts on the first day of · Back · Continue |
| Setup: chart of accounts | Skip to the page · Anvil Books · the chart choices (one group) · Back · Continue |
| Setup: review and finish | Skip to the page · Anvil Books · Back · Finish setup |
| Sign in | Skip to the page · Anvil Books · Sign-in name or email address · Password · Sign in |

Every page with the rail starts the same way: Skip to the page · Anvil Books · Home · the books' pages (such as Sales, Expenses and Journal, for someone who may read them) · Settings · the backup line's link (in the rail's foot, when there is one) · Theme (a menu with the theme list) · Color mode · Lock now (when the app lock is on) · Sign out. Up to 760 px wide: Skip to the page · the menu (which opens the links and who is signed in) · Theme · Color mode · Lock now · Sign out. On a Settings page the settings list comes next: General · Security · Appearance · Branding · Export · Backups · Updates · Design system · About (each only for someone who may use it). Then:

| Page | The stops after those |
|---|---|
| Home | the links and buttons of its panels, which depend on what is in the books |
| Settings: General | The fiscal year starts on the first day of · Save the fiscal year (until the first entry is posted) · Time zone · Save |
| Settings: About | Check the ledger now · On a server · Settings › Updates · Read the license · The source code of this version |
| Settings: Appearance | Just for you · Preview · Fonts · For everyone · Use the look for everyone (a button) · Light or dark (one group) · Theme (one group) · Headings · Body text · Save appearance · Cancel · then, for the owner: Theme · Light or dark (one group) · Headings · Body text · Save for everyone · On a server |
| Settings: Branding | Business name · Address · Save business details · Choose a picture · Upload logo · Pick the accent color · Accent color · Save accent color |
| Settings: Export | Download an export · On a server |
| Settings: Backups (no key yet) | Create a key file · On a server |
| Settings: Updates | Settings > Backups · From a command line |

## Reporting a problem

If something can't be reached or used with the keyboard, a screen reader, zoom or a contrast theme, please open an issue and say which page, which browser and which assistive technology. A problem that exposes someone's data goes to [SECURITY.md](../SECURITY.md) instead.

See also: [branding and themes](branding-theming.md).
