// The browser test of what the page script and the stylesheet do, which the PHP
// tests cannot see and the accessibility test (accessibility.cjs) does not ask:
//
//   - the setup wizard starts the time zone list at the browser's own zone, and
//     without JavaScript leaves it at UTC with a hint that asks for a choice;
//   - the wizard's first screen folds the server help under a disclosure that
//     opens without JavaScript;
//   - Settings > Appearance stays in step with the sidebar's Theme list and Mode
//     button, so Save never posts an older choice back;
//   - choosing Custom after a dark-only theme gives the mode choice back;
//   - Settings > Branding refuses an email that is no address in the app's own words, keeps
//     what was typed, and saves and clears the phone and the email;
//   - "Use the look for everyone" is a posted form, not a link;
//   - Follow Omarchy asks the server at most once a minute;
//   - a page printed from a dark theme is dark ink on white, without the
//     navigation and the buttons, with table rows kept whole;
//   - on a phone the header is one row, the search box under it and the links, with Theme, Mode
//     and Sign out in a menu that opens without JavaScript; a backup that failed stays in
//     sight under the links;
//   - the password: changing it signs the other browser out and not this one; a forgotten
//     one is reset from a page that opens once, for one browser, after the menu's pass
//     was made, and the first sign-in afterwards says so once;
//   - the app lock: with JavaScript a page moves to the lock page when its time is
//     up (the browser's clock moved on), focus starts in the password field; without
//     JavaScript the next click finds the lock, and the right password goes back to
//     the page asked for.
//   - the ledger's entry form adds and removes lines and keeps the totals in the
//     page, and without JavaScript does the same through the server, saving nothing;
//     a double click on Post posts once; the reopen button names the date chosen;
//     and at 320 px no ledger page scrolls sideways.
//   - the search box of the top line: typed in and sent with Enter, without JavaScript; and at
//     320 and 390 px, with the longest business name and "Lock now", nothing in it is cut.
//   - the history without JavaScript: narrowed with its button, a change opened to what was there
//     before and after, and at 320 px neither page scrolls sideways.
//   - expenses with the keyboard and no JavaScript: an expense with a receipt chosen on
//     its last step, a refund of it, and a card's balance filled in by the server; its split
//     lines added, moved between, filled from the account list and removed, with the focus on
//     the line that is there now after each.
//   - the bank with the keyboard and no JavaScript: an account started, a statement file read
//     and brought in, a suggestion confirmed, that match taken off and made again by hand, a
//     line matched to two in the books, one recorded and matched in one step, and the
//     statement finished.
//
//   npm run test:behaviours
//   options: --port=48190   the server's port (the next one is used too)
//            --keep         keep the temporary data folder for a look afterwards
//   environment: ANVIL_PHP, ANVIL_CHROME, ANVIL_BROWSER_DATA_DIR (see app.cjs).
//
// The app runs from this working tree: PHP's built-in server, SQLite and a new data
// folder under the system's temporary folder (see app.cjs). It needs the front-end
// build (npm run build), PHP with pdo_sqlite, and Chrome. Nothing is downloaded.
// It prints one PASS or FAIL line per check and exits with 1 when a check failed.

'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { fileURLToPath } = require('node:url');
const { chromium } = require('playwright');
const App = require('./app.cjs');

const argv = process.argv.slice(2);
const opt = (name) => { const a = argv.find((x) => x.startsWith(`--${name}=`)); return a ? a.slice(name.length + 3) : null; };
const PORT = Number(opt('port') || 48190);
const KEEP = argv.includes('--keep');

const OWNER = { name: 'Robin Okafor', email: 'owner@example.test', password: App.password() };

const results = [];
function check(name, ok, detail = '') {
  results.push({ name, ok: Boolean(ok), detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}: ${name}${detail ? ` (${detail})` : ''}`);
}

async function group(name, run) {
  try {
    await run();
  } catch (error) {
    check(`${name}: the steps of this check ran`, false, String(error.message).split('\n')[0]);
  }
}

async function go(page, url) {
  const res = await page.goto(url, { waitUntil: 'load' });
  return res ? res.status() : 0;
}

async function submit(page, label, fields = {}) {
  for (const [name, value] of Object.entries(fields)) await page.locator(`main [name="${name}"]`).first().fill(value);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.locator('main button[type="submit"]', { hasText: label }).first().click(),
  ]);
}

const pathOf = (page) => new URL(page.url()).pathname;
const look = (page) => page.evaluate(() => ({ ...document.documentElement.dataset }));

/** Walk setup as far as the business step (the same forms with or without JavaScript). */
async function toTheBusinessStep(page, app) {
  await go(page, '/install');
  const code = fs.readFileSync(path.join(app.data, 'setup-code.txt'), 'utf8').trim();
  await submit(page, 'Continue', { code });
  await submit(page, 'Continue');
  await submit(page, 'Continue', { name: OWNER.name, email: OWNER.email, password: OWNER.password, password_confirmation: OWNER.password });
  if (pathOf(page) !== '/install/business') throw new Error(`expected the business step, got ${pathOf(page)}`);
}

async function signIn(page) {
  await go(page, '/login');
  await submit(page, 'Sign in', { email: OWNER.email, password: OWNER.password });
  if (pathOf(page) !== '/') throw new Error(`signing in ended at ${pathOf(page)}`);
}

/** What a printed page looks like to a reader: run in the page, with print rules on. */
function printedPage() {
  const lum = (rgb) => {
    const [r, g, b] = rgb.map((v) => { const c = v / 255; return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4; });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
  };
  const parse = (text) => { const m = /rgba?\(([^)]+)\)/.exec(text); return m ? m[1].split(',').map((v) => parseFloat(v)) : null; };
  const shown = (el) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const below = [];
  let texts = 0;
  let lowest = 21;
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const el = node.parentElement;
    if (!node.nodeValue.trim() || !el || !shown(el) || el.closest('.visually-hidden')) continue;
    const color = parse(getComputedStyle(el).color);
    if (!color) continue;
    // On paper the background is white: a browser leaves background colors out.
    const ratio = (1 + 0.05) / (lum(color) + 0.05);
    texts++;
    lowest = Math.min(lowest, ratio);
    if (ratio < 4.5) below.push(`${el.tagName.toLowerCase()} "${node.nodeValue.trim().slice(0, 24)}" ${ratio.toFixed(2)}`);
  }
  const row = document.querySelector('main tbody tr');
  const head = document.querySelector('main thead');
  const sidebar = document.querySelector('.sidebar');
  const line = document.querySelector('.print-line');
  return {
    texts,
    below,
    lowest,
    sidebar: sidebar ? getComputedStyle(sidebar).display : 'missing',
    skip: getComputedStyle(document.querySelector('.skip-link')).display,
    buttons: [...document.querySelectorAll('main button, main .button')].filter(shown).length,
    rowBreak: row ? getComputedStyle(row).breakInside : 'no row',
    head: head ? getComputedStyle(head).display : 'no head',
    line: line && shown(line) ? line.textContent.trim() : '',
    wrap: document.querySelector('main .table-wrap') ? getComputedStyle(document.querySelector('main .table-wrap')).overflowX : 'no table',
  };
}

(async () => {
  const app = await App.start({ count: 1, port: PORT });
  const base = app.servers[0].base;
  let browser;
  let exitCode = 1;

  try {
    browser = await chromium.launch(process.env.ANVIL_CHROME ? { executablePath: process.env.ANVIL_CHROME } : { channel: 'chrome' });

    // A browser in Chicago, with the page script; and one with JavaScript switched off.
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, timezoneId: 'America/Chicago', reducedMotion: 'reduce' });
    const page = await context.newPage();
    page.setDefaultTimeout(30000);
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push(m.text()); });

    const plainContext = await browser.newContext({ baseURL: base, viewport: { width: 390, height: 800 }, javaScriptEnabled: false, reducedMotion: 'reduce' });
    const plain = await plainContext.newPage();
    plain.setDefaultTimeout(30000);

    // ---------- The wizard's first screen (item 16) ----------
    await group('first screen', async () => {
      await go(plain, '/install');
      const help = plain.locator('main details.disclosure');
      check('first screen: the server help is one closed disclosure, after the code field', (await help.count()) === 1 && !(await help.evaluate((d) => d.open)) && (await plain.locator('main details.disclosure code').first().isHidden()));
      const order = await plain.evaluate(() => {
        const field = document.querySelector('main input[name="code"]');
        const details = document.querySelector('main details.disclosure');
        return field && details ? Boolean(field.compareDocumentPosition(details) & Node.DOCUMENT_POSITION_FOLLOWING) : false;
      });
      check('first screen: the code field comes before the help', order);
      await plain.locator('main details.disclosure > summary').click();
      check('first screen: the help opens without JavaScript', (await help.evaluate((d) => d.open)) && (await plain.locator('main details.disclosure', { hasText: 'php artisan anvil:setup-code' }).isVisible()));
    });

    // ---------- The time zone in setup (item 8) ----------
    await group('time zone', async () => {
      await toTheBusinessStep(plain, app);
      const value = await plain.locator('#field-timezone').inputValue();
      const hint = (await plain.locator('#field-timezone-help').textContent()).trim();
      check('time zone: without JavaScript the list starts at UTC', value === 'UTC', value);
      check('time zone: without JavaScript the hint asks for a choice', /^Choose the time zone the business keeps\./.test(hint), hint.slice(0, 60));

      await toTheBusinessStep(page, app);
      const proposed = await page.locator('#field-timezone').inputValue();
      const said = (await page.locator('#field-timezone-help').textContent()).trim();
      check('time zone: the list starts at the browser\'s own zone', proposed === 'America/Chicago', proposed);
      check('time zone: the hint says where it came from', said.startsWith('Taken from this browser: Chicago (Central Time).'), said.slice(0, 70));

      await submit(page, 'Continue', { name: 'Juniper Lane Studio' });
      // The currency and the fiscal year as they start (US dollar, January), then the chart.
      await submit(page, 'Continue');
      await submit(page, 'Continue');
      await page.locator('main input[name="chart"][value="template"]').check({ force: true });
      await submit(page, 'Continue');
      const review = (await page.locator('main table').textContent()).replace(/\s+/g, ' ');
      check('time zone: the review page shows the zone that was proposed', review.includes('Time zone Chicago (Central Time)'), review.slice(-80));

      // Back on the step, the choice is shown and the script leaves it alone.
      await go(page, '/install/business');
      await page.locator('#field-timezone').selectOption('America/Denver');
      await submit(page, 'Continue', { name: 'Juniper Lane Studio' });
      await go(page, '/install/business');
      check('time zone: a zone that was chosen is not replaced by the browser\'s', (await page.locator('#field-timezone').inputValue()) === 'America/Denver', await page.locator('#field-timezone').inputValue());
      await page.locator('#field-timezone').selectOption('America/Chicago');
      await submit(page, 'Continue', { name: 'Juniper Lane Studio' });

      await go(page, '/install/done');
      await submit(page, 'Finish setup');
      const saved = JSON.parse(fs.readFileSync(path.join(app.data, 'settings.json'), 'utf8'));
      check('time zone: finishing setup saves it in settings.json', saved.timezone === 'America/Chicago', String(saved.timezone));
    });

    await signIn(page);

    // ---------- Settings > General shows the zone and the time there ----------
    await group('general', async () => {
      await go(page, '/settings/general');
      const chosen = await page.locator('#field-timezone').inputValue();
      const now = (await page.locator('.now-line').textContent()).trim();
      check('general: the saved zone is chosen, with the time there now', chosen === 'America/Chicago' && /^There it is now \d{1,2}:\d{2} [AP]M on \w+, \w+ \d{1,2}, \d{4}\.$/.test(now), `${chosen}; ${now}`);
    });

    // ---------- The top line's buttons and the Appearance form stay in step (item 9) ----------
    await group('in step', async () => {
      await go(page, '/settings/appearance');
      await page.locator('.utilities .util-menu > summary').click();
      await page.locator('#palette-select').selectOption('fern');
      await page.waitForFunction(() => document.documentElement.dataset.palette === 'fern');
      check('in step: choosing a theme in the top line chooses its card in the form', await page.locator('#palette-fern').isChecked());
      check('in step: the preview follows', (await page.locator('[data-preview-title]').textContent()).trim() === 'How Fern looks');

      await page.locator('.utilities [data-theme-toggle]').click();
      const mode = (await look(page)).themeMode;
      check('in step: the top line\'s Mode button sets the form\'s mode', await page.locator(`#theme-${mode}`).isChecked(), mode);

      await submit(page, 'Save appearance');
      const cookies = Object.fromEntries((await context.cookies()).map((c) => [c.name, c.value]));
      check('in step: Save keeps the top line\'s newer choice, not the form\'s older one', cookies.anvil_palette === 'fern' && cookies.anvil_theme === mode && (await look(page)).palette === 'fern', `palette ${cookies.anvil_palette}, mode ${cookies.anvil_theme}`);

      // A choice made in the form is not undone by the sidebar's other control.
      await page.locator('label.palette-card', { has: page.locator('#palette-custom') }).click();
      await page.locator('.utilities [data-theme-toggle]').click();
      check('in step: the Mode button does not take a theme chosen in the form away', await page.locator('#palette-custom').isChecked());

      // Back to Harbor and "follow the device" for the checks that follow.
      await go(page, '/settings/appearance');
      await page.locator('label.palette-card', { has: page.locator('#palette-harbor') }).click();
      await page.locator('label.choice', { has: page.locator('#theme-system') }).click();
      await submit(page, 'Save appearance');
    });

    // ---------- Leaving a dark-only theme gives the mode choice back (item 10) ----------
    await group('business details', async () => {
      await go(page, '/settings/branding');
      const name = await page.locator('main [name="name"]').inputValue();
      await submit(page, 'Save business details', { phone: '+44 20 5550 0142 ext. 7', email: 'office at example' });
      const typed = await page.evaluate(() => ['phone', 'email'].map((n) => document.querySelector(`main [name="${n}"]`).value));
      check('business details: an email that is no address is refused by the app in its own words, and what was typed is kept', typed[0] === '+44 20 5550 0142 ext. 7' && typed[1] === 'office at example' && await page.locator('#field-email-error').innerText() === 'Type the email as one address, such as office@example.com, or leave it empty.', typed.join(' | '));
      await page.locator('a[href="#field-email"]').first().click();
      check('business details: the list of problems leads to the field', await page.evaluate(() => document.activeElement?.id) === 'field-email');
      await submit(page, 'Save business details', { email: 'office@example.com' });
      const kept = await page.evaluate(() => ['name', 'phone', 'email'].map((n) => document.querySelector(`main [name="${n}"]`).value));
      check('business details: put right, they are saved and shown', await page.getByText('The business details were saved.').isVisible() && kept.join('|') === `${name}|+44 20 5550 0142 ext. 7|office@example.com`, kept.join(' | '));
      await submit(page, 'Save business details', { phone: '', email: '' });
      check('business details: both can be cleared again', await page.evaluate(() => ['phone', 'email'].every((n) => document.querySelector(`main [name="${n}"]`).value === '')));
    });

    await group('dark only', async () => {
      await go(page, '/settings/appearance');
      await page.locator('label.palette-card', { has: page.locator('#palette-terminal') }).click();
      const locked = await look(page);
      check('dark only: Terminal fixes the mode and switches the choice off', locked.modeLocked === 'dark' && locked.theme === 'dark' && (await page.locator('[data-mode-fieldset]').evaluate((f) => f.disabled)), `locked ${locked.modeLocked || 'no'}, drawn ${locked.theme}`);

      await page.locator('label.palette-card', { has: page.locator('#palette-custom') }).click();
      await page.waitForFunction(() => !document.documentElement.dataset.modeLocked, null, { timeout: 5000 }).catch(() => {});
      const after = await look(page);
      check('dark only: choosing Custom afterwards lets go of the dark mode', !after.modeLocked && after.palette !== 'terminal', `locked ${after.modeLocked || 'no'}, page theme ${after.palette}`);
      check('dark only: the mode choice and the top line\'s Mode button work again', !(await page.locator('[data-mode-fieldset]').evaluate((f) => f.disabled)) && (await page.locator('.utilities [data-theme-toggle]').isEnabled()));

      await page.locator('label.choice', { has: page.locator('#theme-light') }).click();
      const light = await look(page);
      const paper = await page.evaluate(() => getComputedStyle(document.body).backgroundColor);
      const bright = /rgb\((\d+), (\d+), (\d+)\)/.exec(paper);
      check('dark only: choosing Light now draws the page light', light.theme === 'light' && bright && Number(bright[1]) + Number(bright[2]) + Number(bright[3]) > 600, `data-theme ${light.theme}, page ${paper}`);

      await page.locator('label.palette-card', { has: page.locator('#palette-hearth') }).click();
      await page.locator('label.palette-card', { has: page.locator('#palette-harbor') }).click();
      const back = await look(page);
      check('dark only: another theme after Hearth comes back in the person\'s own mode', !back.modeLocked && back.palette === 'harbor' && back.theme === 'light');
    });

    // ---------- "Use the look for everyone" is posted (item 11) ----------
    await group('use everyone', async () => {
      await context.addCookies([{ name: 'anvil_palette', value: 'glacier', url: base }]);
      await go(page, '/settings/appearance');
      check('use everyone: the address itself changes nothing', (await go(page, '/settings/appearance/use-everyone')) === 404 && (await context.cookies()).some((c) => c.name === 'anvil_palette' && c.value === 'glacier'));
      await go(page, '/settings/appearance');
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        page.locator('main button.link-button', { hasText: 'Use the look for everyone' }).first().click(),
      ]);
      const left = (await context.cookies()).filter((c) => ['anvil_palette', 'anvil_theme'].includes(c.name));
      check('use everyone: the button posts the form and clears the person\'s own choices', pathOf(page) === '/settings/appearance' && left.length === 0 && (await look(page)).palette === 'harbor', `${left.length} cookies left`);
    });

    // ---------- Follow Omarchy asks at most once a minute (item 12) ----------
    await group('omarchy', async () => {
      await page.clock.install();
      await go(page, '/');
      let asked = 0;
      await page.route('**/appearance/omarchy.json', async (route) => {
        asked++;
        await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ available: true, hash: 'same', href: '/appearance/omarchy.css?v=same', mode: 'dark' }) });
      });
      const focus = async (times) => {
        for (let i = 0; i < times; i++) {
          await page.evaluate(() => window.dispatchEvent(new Event('focus')));
          await page.waitForTimeout(60);
        }
      };

      await focus(3);
      check('omarchy: a page that does not follow Omarchy never asks', asked === 0, `${asked} requests`);

      // The page as it is while Follow Omarchy is the theme (it is offered on a Linux desktop only).
      await page.evaluate(() => {
        const link = document.createElement('link');
        link.setAttribute('data-omarchy-theme', '');
        link.dataset.status = '/appearance/omarchy.json';
        link.dataset.omarchyHash = 'same';
        document.head.append(link);
        document.documentElement.dataset.palette = 'omarchy';
      });
      await focus(5);
      check('omarchy: five returns to the window within a minute ask once', asked === 1, `${asked} requests`);
      await page.clock.fastForward(61000);
      await focus(3);
      check('omarchy: after a minute it asks once more', asked === 2, `${asked} requests`);
      await page.unroute('**/appearance/omarchy.json');
    });

    // ---------- A printed page (item 13) ----------
    await group('print', async () => {
      await go(page, '/settings/backups');
      await submit(page, 'Create a key file');
      await go(page, '/settings/backups');
      await submit(page, 'Back up now');

      for (const [theme, mode] of [['hearth', 'dark'], ['harbor', 'dark'], ['harbor', 'light']]) {
        await context.addCookies([{ name: 'anvil_palette', value: theme, url: base }, { name: 'anvil_theme', value: mode, url: base }]);
        await go(page, '/settings/backups');
        await page.emulateMedia({ media: 'print', colorScheme: mode });
        const p = await page.evaluate(printedPage);
        await page.emulateMedia({ media: 'screen' });
        const from = `print from ${theme} ${mode}`;
        check(`${from}: every piece of text is dark ink on the white paper`, p.texts > 20 && p.below.length === 0, `${p.below.length} of ${p.texts} below 4.5:1, lowest ${p.lowest.toFixed(2)}:1${p.below.length ? `, first: ${p.below[0]}` : ''}`);
        check(`${from}: the navigation, the skip link and the buttons are left out`, p.sidebar === 'none' && p.skip === 'none' && p.buttons === 0, `sidebar ${p.sidebar}, skip link ${p.skip}, ${p.buttons} buttons`);
        check(`${from}: table rows are kept whole and the head repeats`, p.rowBreak === 'avoid' && p.head === 'table-header-group' && p.wrap === 'visible', `row ${p.rowBreak}, head ${p.head}, box ${p.wrap}`);
        check(`${from}: the line at the top says whose page it is and when`, /^Juniper Lane Studio · Anvil Books · Printed \w+ \d{1,2}, \d{4}$/.test(p.line), p.line);
      }

      await go(page, '/settings/backups');
      check('print: on a screen the line at the top is not shown', await page.locator('.print-line').isHidden());
      await context.addCookies([{ name: 'anvil_palette', value: 'harbor', url: base }, { name: 'anvil_theme', value: 'light', url: base }]);
    });

    // ---------- The phone header (item 14; the 0.6 top line) ----------
    await group('phone header', async () => {
      await page.setViewportSize({ width: 390, height: 800 });
      await go(page, '/');
      const closed = await page.evaluate(() => Math.round(document.querySelector('.top-line').getBoundingClientRect().height));
      check('phone header: closed, it is the menu and the buttons in one line, and the rail is not shown', (await page.locator('.phone-menu > summary').isVisible()) && (await page.locator('.app-shell > .sidebar').isHidden()) && (await page.locator('.phone-menu-panel').isHidden()) && (await page.locator('.utilities [data-theme-toggle]').isVisible()) && (await page.locator('.utilities form.sign-out button').isVisible()), `${closed} px tall`);
      check('phone header: it is one line of 44 px buttons and the search box under it', closed <= 110, `${closed} px`);
      const box = await page.evaluate(() => { const of = (el) => el.getBoundingClientRect(); const line = of(document.querySelector('.top-line')); const form = of(document.querySelector('.top-search')); return { under: form.top >= of(document.querySelector('.utilities')).bottom, whole: Math.abs(form.width - line.width) < 2, tall: Math.round(Math.min(of(document.querySelector('.top-search button')).width, of(document.querySelector('.top-search button')).height)) }; });
      check('phone header: the search box has the whole width, and its button is 44 px', box.under && box.whole && box.tall >= 44, JSON.stringify(box));
      const sizes = await page.evaluate(() => [...document.querySelectorAll('.utilities .icon-button')].map((b) => Math.round(Math.min(b.getBoundingClientRect().width, b.getBoundingClientRect().height))));
      check('phone header: every button is at least 44 px', sizes.length >= 3 && sizes.every((s) => s >= 44), sizes.join(', '));

      await page.locator('.phone-menu > summary').click();
      check('phone header: open, it shows the links, who is signed in and the backup line, in place', (await page.locator('.phone-menu-panel .main-nav a').first().isVisible()) && (await page.locator('.phone-menu-panel .user-card').isVisible()) && (await page.locator('.phone-menu-panel .sidebar-status').isVisible()));

      await page.locator('.utilities .util-menu > summary').click();
      await page.locator('#palette-select').selectOption('glacier');
      await page.waitForFunction(() => document.documentElement.dataset.palette === 'glacier');
      check('phone header: the Theme list changes the theme', (await look(page)).palette === 'glacier');
      await page.locator('.utilities [data-theme-toggle]').click();
      const label = (await page.locator('.utilities [data-theme-label]').textContent()).trim();
      check('phone header: the Mode button changes the mode', label !== 'System', label);
      await page.locator('#palette-select').selectOption('harbor');

      await page.setViewportSize({ width: 1280, height: 900 });
      await go(page, '/');
      check('phone header: above 760 px the menu is not shown and the rail is', (await page.locator('.phone-menu').isHidden()) && (await page.locator('.sidebar-footer').isVisible()) && (await page.locator('.app-shell > .sidebar .main-nav a').first().isVisible()));

      // A backup that failed stays in sight on a phone, and only once on a wide screen.
      App.helper(app.env, ['failed-backup']);
      await go(page, '/');
      check('phone header: on a wide screen a failed backup is in the rail only', (await page.locator('.page-wrap > .phone-alert').isHidden()) && (await page.locator('.sidebar-footer .sidebar-status a.is-danger').isVisible()));
      await page.setViewportSize({ width: 390, height: 800 });
      await go(page, '/');
      check('phone header: a backup that failed stays in sight under the top line, with the menu closed', (await page.locator('.page-wrap > .phone-alert a.is-danger').isVisible()) && /^Backup failed /.test((await page.locator('.page-wrap > .phone-alert').textContent()).trim()));
      check('phone header: that line is inside a landmark of its own, named', await page.locator('.page-wrap > .phone-alert').evaluate((el) => el.matches('aside[aria-label]') && el.parentElement.closest('main, header, nav, aside, footer') === null));
      await page.setViewportSize({ width: 1280, height: 900 });

      // Without JavaScript: the menu still opens, and Sign out still signs out.
      await signIn(plain);
      check('phone header: without JavaScript the menu starts closed', await plain.locator('.phone-menu-panel').isHidden());
      await plain.locator('.phone-menu > summary').click();
      check('phone header: without JavaScript the menu opens', await plain.locator('.phone-menu-panel .main-nav a').first().isVisible());
      await Promise.all([
        plain.waitForNavigation({ waitUntil: 'load' }),
        plain.locator('.utilities form.sign-out button[type="submit"]').click(),
      ]);
      check('phone header: without JavaScript Sign out signs out', pathOf(plain) === '/login', pathOf(plain));
    });
    // ---------- The password: changed, and forgotten ----------
    await group('password', async () => {
      const desktop = await App.startDesktop(app, PORT + 1);
      await page.setViewportSize({ width: 1280, height: 900 });
      await signIn(plain);

      await go(page, '/settings/security');
      await submit(page, 'Change password', { current_password: OWNER.password, password: 'a new one for the test', password_confirmation: 'a new one for the test' });
      check('password: changing it says so, and this browser stays signed in', pathOf(page) === '/settings/security' && await page.getByText('Your password was changed.').isVisible());
      check('password: its boxes are empty afterwards', (await page.locator('main input[type="password"]').evaluateAll((boxes) => boxes.every((b) => b.value === ''))));
      await go(plain, '/');
      check('password: the other browser is at the sign-in page', pathOf(plain) === '/login', pathOf(plain));

      // Forgotten, without JavaScript: the sign-in page says where to go, and the page there needs the menu's pass.
      await go(plain, `${desktop.base}/login`);
      await plain.locator('main details.disclosure > summary').click();
      check('password: "Forgot your password?" opens without JavaScript', await plain.locator('main details.disclosure', { hasText: 'reset my password' }).isVisible());
      check('password: the page to reset it refuses a visit of its own', (await go(plain, `${desktop.base}/password/reset`)) === 403);
      const local = App.makeResetPass(desktop);
      check('password: asking for the page takes nothing, whoever asks first', (await go(page, `${desktop.base}/password/reset`)) === 403 && fs.existsSync(fileURLToPath(local)));
      await plain.goto(local, { waitUntil: 'load' });
      check('password: without JavaScript the local page waits, with a button', await plain.getByRole('button', { name: 'Choose a new password' }).isVisible());
      const secret = await plain.locator('input[name="pass"]').getAttribute('value');
      await submit(plain, 'Choose a new password');
      check('password: opened from the menu, it opens', plain.url() === `${desktop.base}/password/reset` && await plain.getByRole('button', { name: 'Set the new password' }).isVisible(), plain.url());
      check('password: the local page is gone', !fs.existsSync(fileURLToPath(local)));
      const again = (context) => context.request.post(`${desktop.base}/password/reset/open`, { form: { pass: secret }, maxRedirects: 0 });
      check('password: another browser cannot use the same pass', (await again(page.context())).status() === 403 && (await go(page, `${desktop.base}/password/reset`)) === 403);
      check('password: nor the same one twice', (await again(plain.context())).status() === 403);
      check('password: loaded again, it is still open', (await go(plain, `${desktop.base}/password/reset`)) === 200);
      await submit(plain, 'Set the new password', { password: OWNER.password, password_confirmation: OWNER.password });
      check('password: a reset goes to the sign-in page, not in', pathOf(plain) === '/login' && await plain.getByText('Your password was changed.').isVisible(), pathOf(plain));
      check('password: it works once', (await go(plain, `${desktop.base}/password/reset`)) === 403);
      await go(page, '/');
      check('password: a reset signs every browser out', pathOf(page) === '/login', pathOf(page));
      await signIn(page);
      check('password: the first sign-in afterwards says so', await page.getByText('Your password was reset').isVisible());
      await go(page, '/');
      check('password: and only once', (await page.getByText('Your password was reset').count()) === 0);

      // The window as it is, with its script: from the local file straight to the page, in a browser that was signed in.
      await App.openResetPass(page, App.makeResetPass(desktop));
      check('password: the local page goes on by itself', page.url() === `${desktop.base}/password/reset` && await page.getByRole('button', { name: 'Set the new password' }).isVisible(), page.url());
      await page.goBack({ waitUntil: 'load' }).catch(() => {});
      check('password: going back and loading it again keeps it open', (await go(page, `${desktop.base}/password/reset`)) === 200);
      await submit(page, 'Set the new password', { password: OWNER.password, password_confirmation: OWNER.password });
      await signIn(page);
    });
    // ---------- The app lock ----------
    await group('app lock', async () => {
      await page.setViewportSize({ width: 1280, height: 900 });
      await go(page, '/settings/security');
      await page.locator('main input[name="lock"][value="60"]').check();
      await submit(page, 'Save');
      check('app lock: Settings > Security saves 60 minutes', (await page.locator('main input[name="lock"][value="60"]').isChecked()));

      // The page's own clock is the browser's: moved on here. The server's is not, so the
      // session is locked by "Lock now" in another tab, as another tab's use would.
      await page.clock.install();
      await go(page, '/');
      check('app lock: "Lock now" is in the top line while the lock is on', await page.locator('.utilities form[action$="/lock/now"] button').isVisible());
      const other = await context.newPage();
      await go(other, '/');
      await Promise.all([other.waitForNavigation({ waitUntil: 'load' }), other.locator('.utilities form[action$="/lock/now"] button').click()]);
      check('app lock: "Lock now" goes to the lock page', pathOf(other) === '/lock', pathOf(other));
      await other.close();
      check('app lock: before its time is up the page stays', pathOf(page) === '/');
      await Promise.all([page.waitForURL('**/lock', { timeout: 15000 }), page.clock.fastForward('01:00:30')]);
      await page.waitForLoadState('load');
      check('app lock: with JavaScript the page moves to the lock page when its time is up', pathOf(page) === '/lock', pathOf(page));
      // The browser gives an autofocus field its focus when it next draws the page, which can be after "load":
      // wait for the focus itself, and say where it is if it never comes.
      await page.locator('input[name="password"]:focus').waitFor({ state: 'attached', timeout: 15000 }).catch(() => {});
      const focus = await page.evaluate(() => (document.activeElement ? document.activeElement.getAttribute('name') : null));
      check('app lock: the lock page puts focus in the password field', focus === 'password', String(focus));
      await submit(page, 'Unlock', { password: OWNER.password });
      check('app lock: the right password goes back to the page', pathOf(page) === '/', pathOf(page));

      // Without JavaScript: the page on screen stays until the next click, which finds the lock.
      await signIn(plain);
      await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), plain.locator('.utilities form[action$="/lock/now"] button').click()]);
      await go(plain, '/settings/about');
      check('app lock: without JavaScript the next click finds the lock', pathOf(plain) === '/lock', pathOf(plain));
      await submit(plain, 'Unlock', { password: OWNER.password });
      check('app lock: without JavaScript the right password goes to the page asked for', pathOf(plain) === '/settings/about', pathOf(plain));

      await go(page, '/settings/security');
      await page.locator('main input[name="lock"][value="off"]').check();
      await submit(page, 'Save');
      await go(page, '/');
      check('app lock: off again, "Lock now" is gone', (await page.locator('form[action$="/lock/now"]').count()) === 0);
    });

    // ---------- The search box of the top line ----------
    await group('search', async () => {
      await go(plain, '/');
      const box = plain.locator('.top-line form[role="search"] input[name="q"]');
      await box.focus();
      await plain.keyboard.type('no such thing');
      await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), plain.keyboard.press('Enter')]);
      check('search: Enter in the box opens the search, without JavaScript', new URL(plain.url()).pathname + new URL(plain.url()).search === '/search?q=no+such+thing', plain.url());
      check('search: its page says what was looked for, and has the one box', (await plain.locator('main').textContent()).includes('Nothing matches “no such thing”.') && (await plain.locator('input[type="search"]').count()) === 1 && (await plain.locator('#s-q').inputValue()) === 'no such thing');

      // The fullest top line there is: a long name and "Lock now".
      await go(page, '/settings/branding');
      const was = await page.locator('main [name="name"]').inputValue();
      await submit(page, 'Save business details', { name: 'Larkspur and Daughters Piano Tuning, Repair and Restoration Service of Upper Oxbrindle and District' });
      await go(page, '/settings/security');
      await page.locator('main input[name="lock"][value="60"]').check();
      await submit(page, 'Save');
      for (const width of [320, 390, 768, 1024, 1280]) {
        await page.setViewportSize({ width, height: 800 });
        await go(page, '/');
        const fits = await page.evaluate(() => {
          const line = document.querySelector('.top-line');
          const parts = [...line.querySelectorAll('.phone-menu > summary, .organization, .top-search input, .icon-button')].filter((el) => el.offsetParent !== null).map((el) => [el, el.getBoundingClientRect()]);
          const over = (a, b) => a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5;
          return {
            inside: parts.every(([, r]) => r.left >= 0 && r.right <= innerWidth + 0.5), apart: parts.every(([, r], i) => parts.every(([, o], j) => i === j || !over(r, o))),
            box: Math.round(line.querySelector('.top-search input').getBoundingClientRect().width), lock: line.querySelectorAll('.lock-now').length, tall: Math.round(line.getBoundingClientRect().height), scroll: document.documentElement.scrollWidth <= innerWidth,
          };
        });
        check(`search: at ${width} px the box fits beside a long name and "Lock now"`, fits.inside && fits.apart && fits.scroll && fits.lock === 1 && fits.box >= 150 && (width > 760 || fits.tall <= 110), JSON.stringify(fits));
      }
      await page.setViewportSize({ width: 1280, height: 900 });
      await go(page, '/settings/security');
      await page.locator('main input[name="lock"][value="off"]').check();
      await submit(page, 'Save');
      await go(page, '/settings/branding');
      await submit(page, 'Save business details', { name: was });
    });

    // ---------- The history ----------
    await group('history', async () => {
      // The business's name, changed and put back by the group before this one.
      await go(plain, '/settings/history');
      await plain.locator('main select[name="what"]').selectOption('settings');
      await submit(plain, 'Show');
      const lines = plain.locator('.history-table td.lead a');
      check('history: the filter is sent with its button, without JavaScript', new URL(plain.url()).searchParams.get('what') === 'settings' && (await lines.count()) > 1 && /changes to settings and security/.test(await plain.locator('#h-changes').textContent()), plain.url());
      const line = lines.filter({ hasText: /business/i }).first();
      const said = (await line.textContent()).trim();
      await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), line.click()]);
      const row = plain.locator('.history-changes tbody tr', { hasText: 'of Upper Oxbrindle and District' });
      check('history: a line opens to what was there before and after', (await plain.locator('h1').textContent()).trim() === said && (await row.count()) === 1, `${said} | ${await plain.locator('main').textContent()}`.replace(/\s+/g, ' ').slice(0, 300));
      await plain.setViewportSize({ width: 320, height: 800 });
      for (const [what, url] of [['a change', plain.url()], ['the list', '/settings/history']]) {
        await go(plain, url);
        check(`history: at 320 px ${what} does not scroll sideways`, await plain.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
      }
      await plain.setViewportSize({ width: 1280, height: 900 });
    });

    // ---------- The ledger's entry form, the reopen button, and phones ----------
    await group('ledger', async () => {
      await page.setViewportSize({ width: 1280, height: 900 });
      const rows = (pg) => pg.locator('main [data-entry-lines] [data-line]').count();
      const say = (pg) => pg.locator('main [data-balance-bar]').textContent().then((t) => t.replace(/\s+/g, ' ').trim());
      const pick = async (pg, n, k) => {
        const account = pg.locator(`main select[name="lines[${n}][account]"]`);
        await account.selectOption(await account.evaluate((el, i) => [...el.options].filter((o) => o.value !== '')[i].value, k));
      };

      await go(page, '/journal/new');
      const before = await rows(page);
      check('ledger: with JavaScript "Update totals" is hidden', await page.locator('main [data-update-totals]').isHidden());
      await page.locator('main [data-add-line]').click();
      check('ledger: "Add a line" adds a line in the page, with no trip to the server', (await rows(page)) === before + 1 && pathOf(page) === '/journal/new', `${before} then ${await rows(page)}`);
      const third = await page.locator('main [data-entry-lines] [data-line]').nth(2).locator('[data-line-name]').textContent();
      check('ledger: the new line is numbered', third.trim() === 'Line 3', third.trim());

      await pick(page, 1, 0);
      await pick(page, 2, 1);
      await page.locator('main [name="lines[1][debit]"]').fill('25.00');
      await page.locator('main [name="lines[2][credit]"]').fill('24.00');
      const off = await say(page);
      check('ledger: the totals follow the typing, and say by how much and which side', off.includes('Out of balance by $1.00: debits are more than credits.'), off.slice(0, 120));
      await page.locator('main [name="lines[2][credit]"]').fill('25.00');
      const even = await say(page);
      check('ledger: balanced lines say so', even.includes('Balanced: debits equal credits.'), even.slice(0, 120));

      await page.locator('main [data-entry-lines] [data-line]').nth(2).locator('[data-remove-line]').click();
      check('ledger: "Remove line" takes the line away in the page', (await rows(page)) === before && pathOf(page) === '/journal/new');
      const lastRemove = await page.locator('main [data-entry-lines] [data-line]').last().locator('[data-remove-name]').textContent();
      check('ledger: the lines are numbered again', lastRemove.trim() === `Remove line ${before}`, lastRemove.trim());

      // Pressed twice in a row, Post posts once.
      await page.locator('main [name="memo"]').fill('Paper, posted twice');
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        page.locator('main button[name="action"][value="post"]').dblclick(),
      ]);
      await go(page, '/journal?from=2000-01-01&to=2099-12-31');
      const posted = await page.locator('main a[href*="/journal/entries/"]', { hasText: 'J-' }).count();
      check('ledger: a double click on Post posts one entry', posted === 1, `${posted} entries`);

      // Without JavaScript the same buttons send the form back, and nothing is saved.
      await go(plain, '/journal/new');
      const plainBefore = await plain.locator('main [data-entry-lines] [data-line]').count();
      check('ledger: without JavaScript "Update totals" is shown', await plain.locator('main [data-update-totals]').isVisible());
      await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), plain.locator('main [data-add-line]').click()]);
      check('ledger: without JavaScript "Add a line" draws the form again with one more line', (await plain.locator('main [data-entry-lines] [data-line]').count()) === plainBefore + 1);
      await go(plain, '/journal/drafts');
      check('ledger: without JavaScript adding a line saves nothing', (await plain.locator('main a[href*="/journal/drafts/"]').count()) === 0);

      // Reopen: the button names the date chosen. The books start with an opening entry,
      // and a month end that has passed is closed first. They start a year before this one:
      // from January 1 of this year no month end has passed until February, and on January 1
      // yesterday, when the bank's account starts below, is before the books.
      await go(page, '/accounts/opening/form');
      await page.locator('main [name="date"]').fill(`${new Date().getFullYear() - 1}-01-01`);
      await pick(page, 1, 0);
      await pick(page, 2, 1);
      await page.locator('main [name="lines[1][debit]"]').fill('100.00');
      await page.locator('main [name="lines[2][credit]"]').fill('100.00');
      await submit(page, 'Post the opening entry');
      check('ledger: the opening entry posts from its form', pathOf(page) === '/accounts/opening', pathOf(page));
      await go(page, '/close');
      if ((await page.locator('main select[name="through"]').count()) === 1) await submit(page, 'Close');
      await go(page, '/close/reopen');
      const select = page.locator('main select[data-reopen-to]');
      await select.selectOption('nothing');
      check('ledger: choosing "Nothing closed" names the button "Reopen every date"', (await page.locator('main [data-reopen-button]').textContent()).trim() === 'Reopen every date');
      const options = await select.evaluate((el) => [...el.options].filter((o) => o.value !== 'nothing').map((o) => [o.value, o.text]));
      if (options.length) {
        await select.selectOption(options[0][0]);
        const label = (await page.locator('main [data-reopen-button]').textContent()).trim();
        check('ledger: choosing a date names it on the button', label === `Reopen to ${options[0][1]}`, label);
      } else {
        check('ledger: choosing a date names it on the button', false, 'no earlier month end was offered');
      }

      // At 320 px no ledger page scrolls sideways.
      await page.setViewportSize({ width: 320, height: 800 });
      const wide = [];
      for (const url of ['/journal', '/journal/new', '/accounts', '/contacts', '/accounts/opening', '/reports', '/reports/general-ledger', '/reports/balance-sheet', '/reports/income-statement', '/reports/by-contact', '/close', '/close/reopen']) {
        await go(page, url);
        const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (over > 0) wide.push(`${url} ${over} px`);
      }
      check('ledger: at 320 px no ledger page scrolls sideways', wide.length === 0, wide.join(', '));
      await page.setViewportSize({ width: 1280, height: 900 });
    });

    // ---------- The keyboard alone, for the groups below ----------
    // Tab to the control, as a person without a mouse would; then type, or press it.
    const tabTo = async (selector) => {
      for (let i = 0; i < 80; i++) {
        await plain.keyboard.press('Tab');
        if (await plain.evaluate((s) => document.activeElement !== null && document.activeElement.matches(s), selector)) return;
      }
      throw new Error(`Tab never reached ${selector}`);
    };
    const type = async (selector, text) => { await tabTo(selector); await plain.keyboard.type(text); };
    const press = async (selector) => { await tabTo(selector); await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), plain.keyboard.press('Enter')]); };
    // A file field: reached by Tab alone, named, in view and not covered where the focus leaves it; then given its file.
    // The chooser that Enter or Space opens is the browser's own, not the app's, and it is not waited for: Chrome on
    // Linux under test does not raise its event on Enter, and Chrome on Windows does not always.
    const choose = async (selector, what, file) => {
      await tabTo(selector);
      const field = await plain.evaluate(() => {
        const el = document.activeElement;
        const box = el.getBoundingClientRect();
        const at = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
        const style = getComputedStyle(el);
        return {
          file: el.matches('input[type="file"]') && !el.disabled,
          name: (el.getAttribute('aria-label') || [...(el.labels || [])].map((l) => l.textContent).join(' ')).trim(),
          shown: box.width >= 24 && box.height >= 24 && style.visibility === 'visible' && Number(style.opacity) > 0,
          uncovered: at === el,
        };
      });
      check(`${what}: the file field is reached by Tab, named, in view and not covered`, field.file && field.name !== '' && field.shown && field.uncovered, JSON.stringify(field));
      await plain.locator('input[type="file"]:focus').setInputFiles({ mimeType: 'application/pdf', ...file });
    };
    const says = async () => (await plain.locator('main').textContent()).replace(/\s+/g, ' ');

    // ---------- Expenses, with the keyboard and no JavaScript ----------
    await group('expenses', async () => {
      if (pathOf(plain) === '/login') await signIn(plain);
      // A vendor to pay, who can give money back.
      await go(plain, '/contacts/new');
      await type('#ct-name', 'Birch Lane Felts');
      await tabTo('#ct-vendor');
      await plain.keyboard.press('Space');
      await press('main form button[type="submit"]');
      const accounts = await (async () => {
        await go(plain, '/expenses/new');
        return plain.evaluate(() => ({
          money: [...document.querySelectorAll('#x-money optgroup')].pop().querySelector('option').textContent.trim().split(' ')[0],
          lines: [...document.querySelectorAll('#l1-account optgroup[label="Expense"] option')].slice(0, 2).map((o) => o.textContent.trim().split(' ')[0]),
        }));
      })();
      const lines = () => plain.locator('main .exp-lines tbody tr').count();

      // The vendor's default account: chosen by keyboard on its contact page, then on line 1 of a new expense to it.
      await go(plain, '/expenses/vendors');
      const birch = await plain.locator('main a[href*="/expenses/vendors/"]', { hasText: 'Birch Lane Felts' }).getAttribute('href');
      await press(`main a[href="${birch}"]`);
      const vendorPage = pathOf(plain);
      await press('main a[href*="/contacts/"]');
      check('expenses: a vendor\'s page leads to its contact form, with the default account', (await plain.locator('#ct-default').inputValue()) === '', pathOf(plain));
      await type('#ct-default', accounts.lines[0]);
      await press('main form button[type="submit"]');
      const chosen = await plain.locator('#ct-default').inputValue();
      check('expenses: the default account chosen by keyboard is kept', chosen !== '' && (await says()).includes('Saved.'), chosen);
      await go(plain, vendorPage);
      await press('main a[href*="/expenses/new"]');
      check('expenses: a new expense to the vendor starts with its default account', (await plain.locator('#l1-account').inputValue()) === chosen);

      // The split lines and the account picker, by keyboard alone. Adding or removing a line draws the page again,
      // so the focus must start on the line that is there now, in view, and not back at the top of the page.
      const at = () => plain.evaluate(() => (document.activeElement ? document.activeElement.id || document.activeElement.textContent.replace(/\s+/g, ' ').trim().slice(0, 60) : ''));
      const startsOn = async (id) => {
        // The browser gives an autofocus field its focus when it next draws the page, which can be after "load".
        await plain.locator(`#${id}:focus`).waitFor({ state: 'attached', timeout: 5000 }).catch(() => {});
        return plain.evaluate((wanted) => {
          const el = document.activeElement;
          const box = el.getBoundingClientRect();
          return el.id === wanted && box.top >= 0 && box.bottom <= window.innerHeight;
        }, id);
      };
      const picked = (n) => plain.locator(`#l${n}-account`).evaluate((el) => el.options[el.selectedIndex].text.trim().split(' ')[0]);
      await go(plain, '/expenses/new');
      await type('#x-money', accounts.money);
      await type('#x-amount', '9.00');
      await type('#l1-account', accounts.lines[0]);
      check('expenses: an account is chosen in the picker by typing its number', (await picked(1)) === accounts.lines[0], await picked(1));
      await plain.keyboard.press('ArrowDown');
      const below = await picked(1);
      await plain.keyboard.press('ArrowUp');
      check('expenses: and with the arrow keys', below !== accounts.lines[0] && (await picked(1)) === accounts.lines[0], `${accounts.lines[0]}, then ${below}, then ${await picked(1)}`);
      await plain.keyboard.press('Tab');
      await plain.keyboard.type('4.00');
      await press('button[value="add"]');
      check('expenses: after "Add a line" the focus is on the new line\'s account, in view', (await lines()) === 2 && (await startsOn('l2-account')), await at());
      await plain.keyboard.type(accounts.lines[1]);
      await plain.keyboard.press('Tab');
      await plain.keyboard.type('5.00');
      check('expenses: the new line is filled from there, with no way to find first', (await picked(2)) === accounts.lines[1] && (await plain.locator('#l2-amount').inputValue()) === '5.00');
      await press('button[value="add"]');
      await startsOn('l3-account');
      const walk = [await at()];
      for (let i = 0; i < 4; i++) { await plain.keyboard.press('Shift+Tab'); walk.push(await at()); }
      for (let i = 0; i < 4; i++) { await plain.keyboard.press('Tab'); walk.push(await at()); }
      const there = ['l3-account', 'Remove line 2', 'l2-memo', 'l2-amount', 'l2-account'];
      check('expenses: Tab and Shift+Tab move between the lines, field by field', JSON.stringify(walk) === JSON.stringify([...there, ...there.slice(0, -1).reverse()]), walk.join(', '));
      await press('button[name="remove"][value="1"]');
      check('expenses: after "Remove line" the focus is on the line that took its place', (await lines()) === 2 && (await startsOn('l1-account')) && (await picked(1)) === accounts.lines[1] && (await plain.locator('#l1-amount').inputValue()) === '5.00', await at());
      await press('button[name="remove"][value="2"]');
      check('expenses: after the last line is removed the focus is on the line before it', (await lines()) === 1 && (await startsOn('l1-account')), await at());
      await press('button[name="remove"][value="1"]');
      check('expenses: removing the only line empties it and keeps the focus on it', (await lines()) === 1 && (await startsOn('l1-account')) && (await plain.locator('#l1-amount').inputValue()) === '', await at());
      await plain.keyboard.type(accounts.lines[1]);
      await plain.keyboard.press('Tab');
      await plain.keyboard.type('9.00');
      await tabTo('button[value="record"]');
      await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), plain.keyboard.press('Space')]);
      check('expenses: the form is sent by keyboard, and its question asks before anything is recorded', (await says()).includes('Record this expense?'), pathOf(plain));

      await go(plain, '/expenses/new');
      await type('#x-money', accounts.money);
      await type('#x-vendor', 'Birch Lane Felts');
      await type('#x-amount', '10.00');
      await type('#l1-account', accounts.lines[0]);
      await type('#l1-amount', '7.50');
      await press('button[value="add"]');
      check('expenses: without JavaScript or a mouse "Add a line" draws the form again with one more line', (await lines()) === 2 && pathOf(plain) === '/expenses/new', `${await lines()} lines at ${pathOf(plain)}`);
      check('expenses: what was typed is kept', (await plain.locator('#x-amount').inputValue()) === '10.00' && (await plain.locator('#l1-amount').inputValue()) === '7.50');
      const left = (await plain.locator('main .balance-bar').textContent()).replace(/\s+/g, ' ');
      check('expenses: the server says what is left to place', left.includes('$2.50 left to place'), left.trim());
      await press('button[name="remove"][value="2"]');
      check('expenses: "Remove line" takes it away', (await lines()) === 1);
      await press('button[value="add"]');
      await type('#l2-account', accounts.lines[1]);
      await type('#l2-amount', '2.50');
      // Enter in a field works the totals out; it records nothing and asks nothing.
      await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), plain.keyboard.press('Enter')]);
      const even = (await plain.locator('main .balance-bar').textContent()).replace(/\s+/g, ' ');
      check('expenses: Enter in a field only updates the totals', even.includes('nothing left to place') && (await plain.locator('h1').textContent()).trim() === 'New expense', even.trim());
      await press('button[value="record"]');
      check('expenses: the question comes before anything is recorded', (await plain.locator('main').textContent()).includes('Record this expense?'));
      // A receipt is chosen on this last step.
      await choose('#x-files', 'expenses: the last step', { name: 'felts.pdf', buffer: Buffer.from(App.helper(app.env, ['receipt-pdf']), 'base64') });
      await press('main button[name="step"][value="confirm"]');
      check('expenses: yes records it, and its page says so', /^\/expenses\/\d+$/.test(pathOf(plain)) && (await plain.locator('main').textContent()).includes('was recorded'), pathOf(plain));
      const expense = pathOf(plain);
      check('expenses: the receipt chosen on the last step is kept with it', (await plain.locator('#receipts .receipt-list').textContent()).includes('felts.pdf'));

      // A refund of it, from its own page.
      await press('main a[href*="/expenses/refunds/new"]');
      check('expenses: "Record a refund" opens filled from the expense', (await plain.locator('h1').textContent()).trim() === 'Record a refund' && (await plain.locator('#x-refunds').inputValue()) === expense.split('/').pop());
      await type('#x-amount', '4.00');
      await type('#l1-account', accounts.lines[0]);
      await type('#l1-amount', '4.00');
      await press('button[value="record"]');
      await press('main button[name="step"][value="confirm"]');
      const refunded = pathOf(plain);
      await go(plain, expense);
      check('expenses: the refund is recorded and named on the expense', refunded !== expense && (await plain.locator(`main a[href$="${refunded}"]`).count()) > 0, refunded);
      check('expenses: the expense says void the refund first', (await plain.locator('main').textContent()).replace(/\s+/g, ' ').includes('void the refund first'));

      // Pay the card: the balance on another date, filled in by the server.
      await go(plain, '/expenses/transfers');
      const cards = await plain.locator('main a[href*="card="]').count();
      if (cards > 0) {
        await press('main a[href*="card="]');
        const before = await plain.locator('#t-amount').inputValue();
        await tabTo('#t-on');
        await plain.locator('#t-on').fill('2020-01-01');
        await press('main button[value="totals"]:not([tabindex="-1"])');
        check('expenses: "Pay this card" fills in the balance of the date picked', before === '6.00' && (await plain.locator('#t-amount').inputValue()) === '' && (await plain.locator('main').textContent()).includes('Nothing was owed'), `from "${before}"`);
      } else check('expenses: "Pay this card" is offered on Transfers', false);

      // The forms left: a receipt added and taken off, a transfer and its void, a sales tax payment, and "Void and copy".
      await go(plain, expense);
      await choose('#receipts input[type="file"]', 'expenses: the expense\'s page', { name: 'second.pdf', buffer: Buffer.concat([Buffer.from(App.helper(app.env, ['receipt-pdf']), 'base64'), Buffer.from('\n')]) });
      await press('#receipts form button[type="submit"]');
      check('expenses: a receipt is added on the expense\'s page by keyboard', (await plain.locator('#receipts .receipt-list').textContent()).includes('second.pdf'));
      await press('#receipts a[href$="/2/remove"]');
      await press('main button[value="confirm"]');
      check('expenses: and taken off after its question', !((await plain.locator('#receipts .receipt-list').textContent()).includes('second.pdf')) && (await says()).includes('second.pdf'));

      await go(plain, '/expenses/transfers/new');
      const options = await plain.evaluate(() => [...document.querySelectorAll('#t-from option')].map((o) => o.textContent.trim()).filter((text) => /^\d/.test(text)));
      const [from, to] = [options[0], options[options.length - 1]].map((text) => text.split(' ')[0]);
      await type('#t-from', from);
      await type('#t-to', to);
      await type('#t-amount', '3.00');
      await press('main button[value="record"]');
      await press('main button[value="confirm"]');
      const transfer = pathOf(plain);
      check('expenses: a transfer is recorded by keyboard', /^\/expenses\/transfers\/\d+$/.test(transfer), transfer);
      await press('main a[href$="/void"]');
      await type('#v-reason', 'Entered twice');
      await press('main button[type="submit"]:not([tabindex="-1"])');
      await press('main button[value="confirm"]');
      check('expenses: and voided by keyboard', pathOf(plain) === transfer && (await says()).includes('Voided on'), pathOf(plain));

      await go(plain, '/sales/tax/payments/new');
      await type('#x-vendor', 'Birch Lane Felts');
      await type('#x-money', accounts.money);
      await type('#l1-account', accounts.lines[0]);
      await type('#l1-amount', '1.25');
      await press('main button[value="record"]');
      const asked = (await says()).includes('Record this payment?');
      await press('main button[name="step"][value="confirm"]');
      check('expenses: a sales tax payment is asked about, then recorded, by keyboard', asked && /^\/expenses\/\d+$/.test(pathOf(plain)) && (await says()).includes('was recorded'), pathOf(plain));

      // The check of stored documents and files, by keyboard: its message, and the result kept on the page.
      await go(plain, '/settings/about');
      await press('main form[action$="/documents-check"] button');
      check('checks: "Check stored documents and files" by keyboard says the result at once', pathOf(plain) === '/settings/about' && (await plain.locator('main [role="status"]').textContent()).includes('Nothing is wrong.'), pathOf(plain));
      await go(plain, '/settings/about');
      check('checks: the result stays on the page, and the message does not', (await says()).includes('Attached files') && !(await says()).includes('Nothing is wrong.'), await says());

      await go(plain, `${refunded}/void`);
      await type('#v-reason', 'Not given back');
      await press('main button[type="submit"]:not([tabindex="-1"])');
      await press('main button[value="confirm"]');
      await go(plain, `${expense}/void?copy=1`);
      await type('#v-reason', 'Wrong account');
      await press('main button[type="submit"]:not([tabindex="-1"])');
      await press('main button[value="confirm"]');
      check('expenses: "Void and copy" by keyboard opens the form filled from the voided one', pathOf(plain) === '/expenses/new' && (await plain.locator('#x-amount').inputValue()) === '10.00', pathOf(plain));

      // A plain void: the expense recorded from that copy, voided with no copy after it.
      await press('main button[value="record"]');
      await press('main button[name="step"][value="confirm"]');
      const again = pathOf(plain);
      await press('main a[href$="/void"]');
      check('expenses: the void form opens from the expense by keyboard', pathOf(plain) === `${again}/void` && (await plain.locator('h1').textContent()).includes('Void'), pathOf(plain));
      await type('#v-reason', 'Never paid');
      await press('main button[type="submit"][name="copy"][value="0"]:not([tabindex="-1"])');
      check('expenses: a void is asked about first', (await plain.locator('main button[value="confirm"]').count()) === 1 && !(await says()).includes('Voided on'), pathOf(plain));
      await press('main button[value="confirm"]');
      check('expenses: a plain void is recorded by keyboard and opens no copy', pathOf(plain) === again && (await says()).includes('Voided on') && (await says()).includes('Never paid'), pathOf(plain));

      // The list's filters, by keyboard: each field sent as chosen, the list they give, and dates that can't be read.
      const label = (path) => `Expense ${path.split('/').pop()}`;
      const listed = async (path) => (await plain.locator(`main a[href$="${path}"]`).count()) > 0;
      await go(plain, '/expenses');
      check('expenses: the list hides voids until they are asked for', !(await listed(again)), label(again));
      await type('#x-vendor', 'Birch Lane Felts');
      await type('#x-kind', 'Expenses');
      await tabTo('main form[aria-label="Which expenses"] input[name="void"]');
      await plain.keyboard.press('Space');
      await press('main form[aria-label="Which expenses"] button[type="submit"]');
      const asks = new URL(plain.url()).searchParams;
      check('expenses: the list\'s filters are chosen and sent by keyboard', asks.get('kind') === 'expense' && asks.get('void') === '1' && /^\d+$/.test(asks.get('vendor') || '') && (await listed(again)) && !(await listed(refunded)), plain.url());
      await tabTo('main form[aria-label="Which expenses"] input[name="no_receipt"]');
      await plain.keyboard.press('Space');
      await press('main form[aria-label="Which expenses"] button[type="submit"]');
      check('expenses: "No receipt" leaves out an expense that has one', !(await listed(expense)) && new URL(plain.url()).searchParams.get('vendor') === asks.get('vendor'), plain.url());

      // On a phone a row is a block of labelled values: they start at one left edge, and a void's line is through its amount only.
      await plain.setViewportSize({ width: 390, height: 800 });
      await go(plain, '/expenses?void=1');
      const stacked = await plain.locator('main tr.is-void').first().evaluate((tr) => {
        const lefts = [...tr.children].filter((td) => !td.classList.contains('num')).map((td) => Math.round(td.getBoundingClientRect().left));
        const num = tr.querySelector('td.num');
        const amount = document.createRange();
        amount.selectNodeContents(num);
        // The label is positioned, so the line is not drawn through it, and it has its own room under the amount.
        const figure = amount.getBoundingClientRect();
        const cell = num.getBoundingClientRect();
        const name = tr.querySelector('td.lead').getBoundingClientRect();
        return { lefts, label: getComputedStyle(num, '::before').position, under: Math.round(cell.bottom - figure.bottom), struck: getComputedStyle(num).textDecorationLine, beside: Math.round(Math.abs(cell.top - name.top)), clear: name.right <= cell.left, right: Math.round(tr.getBoundingClientRect().right - figure.right) };
      });
      check('expenses: on a phone a void row\'s first value starts where the others do', stacked.lefts.length >= 3 && stacked.lefts[0] === Math.min(...stacked.lefts) && stacked.lefts[0] === stacked.lefts[1], JSON.stringify(stacked.lefts));
      check('expenses: on a phone the line through a void\'s amount is not through its label', stacked.struck === 'line-through' && stacked.label === 'absolute' && stacked.under >= 12, JSON.stringify(stacked));
      check('expenses: on a phone the amount stands at the top right, beside the row\'s name', stacked.beside <= 2 && stacked.clear && stacked.right <= 14, JSON.stringify(stacked));
      await plain.setViewportSize({ width: 1280, height: 900 });

      // The year picker asks for a year by keyboard.
      await go(plain, '/expenses/totals');
      await tabTo('#py-year');
      await plain.keyboard.press('ArrowDown');
      await press('main form[aria-label="Which year"] button[type="submit"]');
      check('expenses: the year picker shows another year', /year=\d{4}/.test(plain.url()) && /Paid to vendors in \d{4}/.test(await says()), plain.url());

      // At 320 px no expense page scrolls sideways.
      await plain.setViewportSize({ width: 320, height: 800 });
      const wide = [];
      for (const url of ['/expenses', '/expenses/new', expense, `${refunded}/void`, `${expense}/receipts/1/remove`, '/expenses/refunds/new', '/expenses/transfers', '/expenses/transfers/new', '/sales/tax/payments/new', '/', '/expenses/vendors', vendorPage, '/expenses/totals', '/expenses/bills', '/expenses/owed', '/expenses/bills/new', '/expenses/bills/payments/new', '/expenses/bills/payments/run', '/expenses/bills/credits/new', '/expenses/bills/credits/use', '/expenses/bills/credit-refunds/new', '/settings/bills', '/settings/bills/carried-in']) {
        await go(plain, url);
        const over = await plain.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (over > 0) wide.push(`${url} ${over} px`);
      }
      check('expenses: at 320 px no expense page scrolls sideways', wide.length === 0, wide.join(', '));
      await plain.setViewportSize({ width: 390, height: 800 });
    });

    // ---------- Matching at the bank, with the keyboard and no JavaScript ----------
    await group('bank', async () => {
      if (pathOf(plain) === '/login') await signIn(plain);
      const heading = async () => (await plain.locator('h1').textContent()).trim();
      // Tab to a box and tick it, or untick it.
      const tick = async (selector) => { await tabTo(selector); await plain.keyboard.press('Space'); };

      await go(plain, '/bank');
      await press('main a[href$="/start"]');
      const account = /accounts\/(\d+)\/start$/.exec(pathOf(plain))[1];
      const page = `/bank/accounts/${account}`;
      const code = /\d+/.exec(await heading())[0];

      // What is in the books: three expenses of today, paid from that account.
      let today = '';
      for (const amount of ['12.34', '5.66', '7.05']) {
        await go(plain, '/expenses/new');
        today = await plain.locator('#x-date').inputValue();
        await type('#x-money', code);
        await type('#x-amount', amount);
        await type('#l1-account', '6');
        await type('#l1-amount', amount);
        await press('main button[value="record"]');
        await press('main button[name="step"][value="confirm"]');
        if (!/^\/expenses\/\d+$/.test(pathOf(plain))) throw new Error(`the expense of ${amount} was not recorded: ${pathOf(plain)}`);
      }

      const day = new Date(`${today}T12:00:00Z`);
      const before = new Date(day.getTime() - 86400000).toISOString().slice(0, 10);
      await go(plain, `${page}/start`);
      await tabTo('#s-date');
      await plain.locator('#s-date').fill(before);
      await type('#s-bank', '0.00');
      await press('main button[value="start"]:not([tabindex="-1"])');
      check('bank: a start that does not agree is refused, and says by how much', pathOf(plain) === `${page}/start` && (await says()).includes('$100.00 less than'), pathOf(plain));
      // Tab into a field chooses what is in it, so typing replaces it.
      await type('#s-bank', '100.00');
      await press('main button[value="start"]:not([tabindex="-1"])');
      check('bank: an account is started by keyboard', pathOf(plain) !== `${page}/start` && !(await says()).includes('wasn\'t started'), pathOf(plain));

      // A statement file: chosen, its columns agreed to, looked at and brought in.
      const [year, month, date] = today.split('-');
      const csv = ['Date,Description,Check No.,Amount', ...[['SHOP ONE', '-12.34'], ['SHOP TWO', '-12.71'], ['MONTHLY FEE', '-3.21']].map(([words, amount]) => `${month}/${date}/${year},${words},,${amount}`), ''].join('\n');
      await go(plain, page);
      await press('main a[href*="/bank/import"]');
      await choose('#i-file', 'bank', { name: 'statement.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
      await press('main form button[type="submit"]');
      // Written with two numbers up to 12, as on the first 12 days of a month, a date can be read two ways,
      // and the page asks which, choosing neither; from the 13th it does not ask. When the two are the
      // same number both ways are one day, and nothing hangs on whether it asks.
      const asked = (await heading()) === 'How are the dates written?';
      check('bank: how the dates are written is asked when they can be read two ways, and only then', month === date || asked === (Number(date) <= 12), `${month}/${date}/${year}: ${asked ? 'asked' : 'not asked'}`);
      if (asked) {
        if ((await plain.locator('main input[name="order"]:checked').count()) !== 0) throw new Error('an order of the dates was chosen for the person');
        // Tab goes to the first of the choices; the arrow keys go on from there.
        await tick('main input[name="order"]');
        for (let i = 0; i < 3 && (await plain.locator('main input[name="order"]:checked').getAttribute('value')) !== 'MM/DD/YYYY'; i++) await plain.keyboard.press('ArrowDown');
        const read = await plain.locator('main label.choice', { has: plain.locator('input[name="order"]:checked') }).locator('time').getAttribute('datetime');
        if (read !== today) throw new Error(`the month first reads the file's date as ${read}, not ${today}`);
        await press('main button[value="dates"]');
      }
      check('bank: the file is read, and its columns are asked about', (await heading()) === 'Which column is which?', await heading());
      if ((await plain.locator('#c-format').inputValue()) === '') await type('#c-format', 'M');
      await press('main button[value="columns"]');
      check('bank: every line is shown before any comes in', (await says()).includes('SHOP TWO') && (await plain.locator('main button[value="import"]').count()) > 0, await heading());
      await press('main button[value="import"]:not([tabindex="-1"])');
      await go(plain, page);
      const waiting = async () => plain.evaluate(() => [...document.querySelectorAll('main .match-list > li')].map((li) => li.textContent.replace(/\s+/g, ' ')));
      const line = async (words) => plain.evaluate((w) => ([...document.querySelectorAll('main .match-list > li')].find((li) => li.textContent.includes(w)) || {}).id || '', words);
      check('bank: the three lines wait to be matched', (await waiting()).length === 3, `${(await waiting()).length} waiting`);

      // A suggestion confirmed; then that match taken off again.
      await press(`#${await line('SHOP ONE')} form button[value="match"]`);
      check('bank: a suggestion is confirmed by keyboard, and the page says so', pathOf(plain) === page && (await says()).includes('Matched.') && (await line('SHOP ONE')) === '', pathOf(plain));
      await press('main a[href*="/bank/matches/"]');
      const match = pathOf(plain);
      await press('main a[href$="/take-off"]');
      check('bank: taking a match off is asked about first', (await heading()) === 'Take this match off' && (await says()).includes('Nothing is posted.'), pathOf(plain));
      await press('main form button[type="submit"]');
      await go(plain, page);
      check('bank: the match is taken off by keyboard, and its line waits again', (await line('SHOP ONE')) !== '', match);

      // By hand: both sides ticked, the sums asked for, and the wrong pair refused before the right one.
      await press(`#${await line('SHOP ONE')} a[href*="/match?line="]`);
      check('bank: "Choose by hand" opens with the line ticked', (await plain.locator('main input[name="bank[]"]:checked').count()) === 1, await heading());
      const inBooks = async (amount) => plain.evaluate((a) => ([...document.querySelectorAll('main input[name="books[]"]')].find((box) => box.closest('label').querySelector('.m-amt').textContent.includes(a)) || {}).value, amount);
      await tick(`main input[name="books[]"][value="${await inBooks('5.66')}"]`);
      await press('main button[value="match"]');
      check('bank: sides that differ are not matched, and the page says by how much', (await says()).includes('These weren\'t matched.') && (await says()).includes('$6.68 apart'), pathOf(plain));
      await tick(`main input[name="books[]"][value="${await inBooks('5.66')}"]`);
      await tick(`main input[name="books[]"][value="${await inBooks('12.34')}"]`);
      await press('main button[value="sums"]:not([tabindex="-1"])');
      check('bank: "Update the sums" says the sides are equal and matches nothing', (await says()).includes('the sides are equal') && (await plain.locator('main button[value="match"]').count()) === 1, pathOf(plain));
      await press('main button[value="match"]');
      check('bank: chosen lines are matched by keyboard', pathOf(plain) === page && (await says()).includes('Matched.') && (await line('SHOP ONE')) === '', pathOf(plain));

      // One line of the bank's that is two in the books.
      await press(`#${await line('SHOP TWO')} a[href*="/match?line="]`);
      await tick(`main input[name="books[]"][value="${await inBooks('5.66')}"]`);
      await tick(`main input[name="books[]"][value="${await inBooks('7.05')}"]`);
      await press('main button[value="match"]');
      check('bank: one line is matched to two in the books by keyboard', pathOf(plain) === page && (await says()).includes('Matched.') && (await waiting()).length === 1, `${(await waiting()).length} waiting`);

      // What is not in the books yet: "Record as" opened, an expense filled in, recorded and matched in one step.
      const fee = await line('MONTHLY FEE');
      await tabTo(`#${fee} details.record-as > summary`);
      await plain.keyboard.press('Enter');
      await press(`#${fee} details.record-as a[href$="/record/expense"]`);
      check('bank: "Record as" opens the form with the bank\'s amount and day', /\/bank\/lines\/\d+\/record\/expense$/.test(pathOf(plain)) && (await says()).includes('3.21'), pathOf(plain));
      await type('#l1-account', '6');
      await plain.keyboard.press('Tab');
      if ((await plain.locator('#l1-amount').inputValue()) === '') await plain.keyboard.type('3.21');
      await press('main button[value="record"]');
      if ((await plain.locator('main button[value="confirm"]').count()) > 0) await press('main button[value="confirm"]');
      await go(plain, page);
      check('bank: it is recorded and matched, and nothing is left to match', (await says()).includes('Nothing to match'), `${(await waiting()).length} waiting`);

      // The statement, now that every line is matched.
      await press('main a[href$="/reconcile"]');
      await tabTo('#q-end');
      await plain.locator('#q-end').fill(today);
      await type('#q-close', '71.74');
      await press('main form button[type="submit"]:not([tabindex="-1"])');
      await press('main button[value="finish"]');
      if ((await plain.locator('main button[value="confirm"]').count()) > 0) await press('main button[value="confirm"]');
      check('bank: the statement is finished by keyboard', /^\/bank\/statements\/\d+$/.test(pathOf(plain)) && (await says()).includes('71.74'), pathOf(plain));
    });

    check('no script errors on the way', errors.length === 0, errors.slice(0, 3).join(' | '));

    const failed = results.filter((r) => !r.ok);
    console.log(`\n${failed.length ? 'FAIL' : 'PASS'}: ${results.length - failed.length} of ${results.length} checks passed.`);
    exitCode = failed.length ? 1 : 0;
  } finally {
    if (browser) await browser.close();
    await App.stop({ ...app, keep: KEEP });
    if (KEEP) console.log(`Data folder kept: ${app.data}`);
  }
  process.exit(exitCode);
})().catch((error) => { console.error(error); process.exit(2); });
