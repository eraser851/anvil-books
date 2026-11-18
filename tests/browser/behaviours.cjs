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
//   - "Use the look for everyone" is a posted form, not a link;
//   - Follow Omarchy asks the server at most once a minute;
//   - a page printed from a dark theme is dark ink on white, without the
//     navigation and the buttons, with table rows kept whole;
//   - on a phone the header is one row and the links, with Theme, Mode and Sign
//     out in a menu that opens without JavaScript; a backup that failed stays in
//     sight under the links;
//   - the app lock: with JavaScript a page moves to the lock page when its time is
//     up (the browser's clock moved on), focus starts in the password field; without
//     JavaScript the next click finds the lock, and the right password goes back to
//     the page asked for.
//
//   npm run test:behaviours
//   options: --port=48190   the server's port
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

    // ---------- The sidebar and the Appearance form stay in step (item 9) ----------
    await group('in step', async () => {
      await go(page, '/settings/appearance');
      await page.locator('#palette-select').selectOption('fern');
      await page.waitForFunction(() => document.documentElement.dataset.palette === 'fern');
      check('in step: choosing a theme in the sidebar chooses its card in the form', await page.locator('#palette-fern').isChecked());
      check('in step: the preview follows', (await page.locator('[data-preview-title]').textContent()).trim() === 'How Fern looks');

      await page.locator('.sidebar-footer [data-theme-toggle]').click();
      const mode = (await look(page)).themeMode;
      check('in step: the sidebar\'s Mode button sets the form\'s mode', await page.locator(`#theme-${mode}`).isChecked(), mode);

      await submit(page, 'Save appearance');
      const cookies = Object.fromEntries((await context.cookies()).map((c) => [c.name, c.value]));
      check('in step: Save keeps the sidebar\'s newer choice, not the form\'s older one', cookies.anvil_palette === 'fern' && cookies.anvil_theme === mode && (await look(page)).palette === 'fern', `palette ${cookies.anvil_palette}, mode ${cookies.anvil_theme}`);

      // A choice made in the form is not undone by the sidebar's other control.
      await page.locator('label.palette-card', { has: page.locator('#palette-custom') }).click();
      await page.locator('.sidebar-footer [data-theme-toggle]').click();
      check('in step: the Mode button does not take a theme chosen in the form away', await page.locator('#palette-custom').isChecked());

      // Back to Harbor and "follow the device" for the checks that follow.
      await go(page, '/settings/appearance');
      await page.locator('label.palette-card', { has: page.locator('#palette-harbor') }).click();
      await page.locator('label.choice', { has: page.locator('#theme-system') }).click();
      await submit(page, 'Save appearance');
    });

    // ---------- Leaving a dark-only theme gives the mode choice back (item 10) ----------
    await group('dark only', async () => {
      await go(page, '/settings/appearance');
      await page.locator('label.palette-card', { has: page.locator('#palette-terminal') }).click();
      const locked = await look(page);
      check('dark only: Terminal fixes the mode and switches the choice off', locked.modeLocked === 'dark' && locked.theme === 'dark' && (await page.locator('[data-mode-fieldset]').evaluate((f) => f.disabled)), `locked ${locked.modeLocked || 'no'}, drawn ${locked.theme}`);

      await page.locator('label.palette-card', { has: page.locator('#palette-custom') }).click();
      await page.waitForFunction(() => !document.documentElement.dataset.modeLocked, null, { timeout: 5000 }).catch(() => {});
      const after = await look(page);
      check('dark only: choosing Custom afterwards lets go of the dark mode', !after.modeLocked && after.palette !== 'terminal', `locked ${after.modeLocked || 'no'}, page theme ${after.palette}`);
      check('dark only: the mode choice and the sidebar\'s Mode button work again', !(await page.locator('[data-mode-fieldset]').evaluate((f) => f.disabled)) && (await page.locator('.sidebar-footer [data-theme-toggle]').isEnabled()));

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

    // ---------- The phone header (item 14) ----------
    await group('phone header', async () => {
      await page.setViewportSize({ width: 390, height: 800 });
      await go(page, '/');
      const closed = await page.evaluate(() => Math.round(document.querySelector('.sidebar').getBoundingClientRect().height));
      const links = await page.locator('.main-nav a').count();
      check('phone header: closed, it is the name, one button and the links', (await page.locator('.phone-menu > summary').isVisible()) && (await page.locator('.sidebar-footer').isHidden()) && (await page.locator('.phone-menu-panel').isHidden()) && (await page.locator('.main-nav a').first().isVisible()) && (await page.locator('.nav-label').isHidden()), `${closed} px tall with ${links} links`);
      check('phone header: it is well under the 339 px it was', closed <= 200, `${closed} px`);
      const row = await page.evaluate(() => {
        const brand = document.querySelector('.sidebar > .brand').getBoundingClientRect();
        const button = document.querySelector('.phone-menu > summary').getBoundingClientRect();
        return { sameRow: Math.abs((brand.top + brand.bottom) / 2 - (button.top + button.bottom) / 2) < 12, apart: brand.right <= button.left, right: Math.round(window.innerWidth - button.right) };
      });
      check('phone header: the name is at the left and the button at the right of one row', row.sameRow && row.apart && row.right <= 20, JSON.stringify(row));

      await page.locator('.phone-menu > summary').click();
      const open = await page.evaluate(() => Math.round(document.querySelector('.sidebar').getBoundingClientRect().height));
      check('phone header: open, it shows the backup line, Theme, Mode and Sign out, in place above the links', (await page.locator('#palette-select-phone').isVisible()) && (await page.locator('.phone-menu-panel [data-theme-toggle]').isVisible()) && (await page.locator('.phone-menu-panel form button[type="submit"]').isVisible()) && (await page.locator('.phone-menu-panel .sidebar-status').isVisible()) && (await page.locator('.main-nav a').first().isVisible()), `${open} px tall`);

      await page.locator('#palette-select-phone').selectOption('glacier');
      await page.waitForFunction(() => document.documentElement.dataset.palette === 'glacier');
      check('phone header: the menu\'s Theme list changes the theme, and the sidebar\'s own list follows', (await page.locator('#palette-select').inputValue()) === 'glacier');
      await page.locator('.phone-menu-panel [data-theme-toggle]').click();
      const label = (await page.locator('.sidebar-footer [data-theme-label]').textContent()).trim();
      check('phone header: the menu\'s Mode button changes the mode, and the sidebar\'s own button follows', label === (await page.locator('.phone-menu-panel [data-theme-label]').textContent()).trim() && label !== 'System', label);
      await page.locator('#palette-select-phone').selectOption('harbor');

      await page.setViewportSize({ width: 1280, height: 900 });
      await go(page, '/');
      check('phone header: above 1050 px the menu is not shown and the footer is', (await page.locator('.phone-menu').isHidden()) && (await page.locator('.sidebar-footer').isVisible()) && (await page.locator('.nav-label').isVisible()));

      // A backup that failed stays in sight on a phone, and only once on a wide screen.
      App.helper(app.env, ['failed-backup']);
      await go(page, '/');
      check('phone header: on a wide screen a failed backup is in the footer only', (await page.locator('.sidebar > .phone-alert').isHidden()) && (await page.locator('.sidebar-footer .sidebar-status a.is-danger').isVisible()));
      await page.setViewportSize({ width: 390, height: 800 });
      await go(page, '/');
      const alert = await page.evaluate(() => Math.round(document.querySelector('.sidebar').getBoundingClientRect().height));
      check('phone header: a backup that failed stays in sight under the links, with the menu closed', (await page.locator('.sidebar > .phone-alert a.is-danger').isVisible()) && /^Backup failed /.test((await page.locator('.sidebar > .phone-alert').textContent()).trim()) && (await page.locator('.phone-menu-panel .sidebar-status').count()) === 0, `${alert} px tall`);
      await page.setViewportSize({ width: 1280, height: 900 });

      // Without JavaScript: the menu still opens, and Sign out still signs out.
      await signIn(plain);
      check('phone header: without JavaScript the menu starts closed', await plain.locator('.phone-menu-panel').isHidden());
      await plain.locator('.phone-menu > summary').click();
      check('phone header: without JavaScript the menu opens', await plain.locator('.phone-menu-panel form button[type="submit"]').isVisible());
      await Promise.all([
        plain.waitForNavigation({ waitUntil: 'load' }),
        plain.locator('.phone-menu-panel form button[type="submit"]').click(),
      ]);
      check('phone header: without JavaScript Sign out signs out', pathOf(plain) === '/login', pathOf(plain));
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
      check('app lock: "Lock now" is in the account menu while the lock is on', await page.locator('.sidebar-footer form[action$="/lock/now"] button').isVisible());
      const other = await context.newPage();
      await go(other, '/');
      await Promise.all([other.waitForNavigation({ waitUntil: 'load' }), other.locator('.sidebar-footer form[action$="/lock/now"] button').click()]);
      check('app lock: "Lock now" goes to the lock page', pathOf(other) === '/lock', pathOf(other));
      await other.close();
      check('app lock: before its time is up the page stays', pathOf(page) === '/');
      await Promise.all([page.waitForURL('**/lock', { timeout: 15000 }), page.clock.fastForward('01:00:30')]);
      await page.waitForLoadState('load');
      check('app lock: with JavaScript the page moves to the lock page when its time is up', pathOf(page) === '/lock', pathOf(page));
      const focus = await page.evaluate(() => (document.activeElement ? document.activeElement.getAttribute('name') : null));
      check('app lock: the lock page puts focus in the password field', focus === 'password', String(focus));
      await submit(page, 'Unlock', { password: OWNER.password });
      check('app lock: the right password goes back to the page', pathOf(page) === '/', pathOf(page));

      // Without JavaScript: the page on screen stays until the next click, which finds the lock.
      await signIn(plain);
      await plain.locator('.phone-menu > summary').click();
      await Promise.all([plain.waitForNavigation({ waitUntil: 'load' }), plain.locator('.phone-menu-panel form[action$="/lock/now"] button').click()]);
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
