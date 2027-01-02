// The standing browser test (plan R8, R9): every page that exists, in every
// theme, light and dark (Terminal and Hearth are dark only), at 320, 390, 768 and
// 1280 px, in a real browser.
//
//   npm run test:browser                 the whole matrix
//   npm run test:browser -- --sample     a fixed sample (for pull requests): Harbor,
//                                        Glacier, High contrast and Custom, light and
//                                        dark, at 320 and 1280
//   options: --pages=home,setup   only page names that start with these
//            --themes=harbor,custom --modes=dark --widths=320,1280
//            --shard=2/6          one part of the cells: the theme, mode and width cells in
//                                 order, cut into that many runs; the parts together are the
//                                 whole, each cell once (tests/browser/shards.cjs checks it)
//            --workers=4          servers and browser tabs in parallel (default 4)
//            --port=48180         the first server's port; the others follow it
//            --out=<folder>       where the report goes (default: a temporary folder)
//            --shots=<folder>     a picture of every render as well, whole pages (default: none)
//            --report-only        exit 0 even when there are findings (a baseline run)
//            --keep               keep the temporary data folder for a look afterwards
//   environment: ANVIL_PHP (default "php"), ANVIL_CHROME (a browser to use instead of
//   the installed Chrome), ANVIL_BROWSER_DATA_DIR (an empty folder for the data).
//
// What it checks on every page, theme, mode and width:
//   - axe-core with the WCAG 2.0, 2.1 and 2.2 level A and AA rules;
//   - a visible focus indicator on every control in tab order: an outline (or a
//     ring) at least 2 px wide that reaches 3:1 against what is behind it;
//   - nothing cut: nothing reaches past the window's edge (the pages clip sideways
//     overflow rather than scroll), a control's own text fits in it, and text stays
//     in its box;
//   - no sideways scroll of the page;
//   - what axe cannot see (page-checks.cjs, gaps): every error tied to its field,
//     error summaries that link to their fields, the skip link to main as the first
//     stop, no text outside the landmarks, and targets of at least 24 px;
//   - no console errors, script errors, Content Security Policy violations or failed
//     requests, and the theme and mode asked for are the ones the page shows. A failed
//     GET or HEAD request is asked for once more first: if it then succeeds it is
//     listed in the report as retried and is not a finding (nor is the browser's own
//     "Failed to load resource" console line for it); if it fails again, or it was
//     another method, it is a finding.
// And once per page (the first theme, light, at 1280 px), with forced colors on (a
// Windows contrast theme): every stop in the tab order still shows an outline, and
// the chosen theme card and the current page keep their mark.
//
// The app runs from this working tree: PHP's built-in server, SQLite and a new data
// folder under the system's temporary folder (see app.cjs). It needs the front-end
// build (npm run build), PHP with pdo_sqlite, and Chrome. Nothing is downloaded.
// The run walks the setup wizard (checking each step on the way), finishes setup, opens the
// pages for a forgotten password (on one more server of the same install that is told it is
// the desktop app), signs in as the owner (the ledger's pages empty, then with the ledger fixture posted up
// to today by tests/browser/helper.php), then as a second person who is not the owner,
// and last puts the app in maintenance mode for the 503 page. Then a second throwaway app
// (on the ports after the first's) has the invoicing fixture replayed into it by
// helper.php replay-invoicing, with its clock held on April 30, 2027 (router.php), for
// the pages about issued invoices and the reading pages of Sales ("sales, invoicing
// fixture: ..."); and a third (on the ports after those) has the expenses fixture on top of
// that (helper.php replay-expenses), its clock held on July 31, 2027, for the pages of
// Expenses ("expenses, fixture: ..."); and a fourth has the bank fixture on that, in stages
// (helper.php replay-bank), its clock held on September 1, 2027, for the pages of Bank
// ("bank, fixture: ..."); and a fifth has the bills fixture on that (helper.php replay-bills),
// its clock held on November 22, 2027, for the pages of bills ("bills, fixture: ..."); and a
// sixth has the recurring documents fixture on that (helper.php replay-recurring), its clock
// held on January 31, 2028, for the pages of Recurring ("recurring, fixture: ..."); and a
// seventh has the estimates fixture on that (helper.php replay-estimates), its clock held on
// March 31, 2028, for the pages of estimates ("estimates, fixture: ..."). All refuse any data
// folder but the one made for this run.

'use strict';

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('playwright');
const { AxeBuilder } = require('@axe-core/playwright');
const App = require('./app.cjs');
const { layout, focusState, gaps, forcedMarks } = require('./page-checks.cjs');

const ALL_THEMES = ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast', 'terminal', 'hearth', 'custom'];
/** The presets with one mode only: the matrix draws them in dark only. */
const DARK_ONLY = ['terminal', 'hearth'];
const SAMPLE_THEMES = ['harbor', 'glacier', 'contrast', 'custom'];
const ALL_WIDTHS = [320, 390, 768, 1280];
const SAMPLE_WIDTHS = [320, 1280];
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa'];

/** The Custom theme the test uses: a pink accent that the derivation has to adjust in dark mode. */
const CUSTOM = { accent: '#c2185b', sidebar: null, tone: 'neutral', heading: 'montserrat', corners: 'soft' };

const OWNER = { name: 'Robin Okafor', email: 'owner@example.test', password: App.password() };
const PERSON = { name: 'Sam Reyes', email: 'person@example.test', password: App.password() };

// ---------- Options ----------

const argv = process.argv.slice(2);
const opt = (name) => { const a = argv.find((x) => x.startsWith(`--${name}=`)); return a ? a.slice(name.length + 3) : null; };
const list = (name) => (opt(name) ? opt(name).split(',').map((s) => s.trim()).filter(Boolean) : null);
const sample = argv.includes('--sample');
const THEMES = list('themes') || (sample ? SAMPLE_THEMES : ALL_THEMES);
const MODES = list('modes') || ['light', 'dark'];
const WIDTHS = (list('widths') || (sample ? SAMPLE_WIDTHS : ALL_WIDTHS)).map(Number);
const PAGES = list('pages');
const WORKERS = Math.max(1, Number(opt('workers') || 4));
const OUT = path.resolve(opt('out') || fs.mkdtempSync(path.join(os.tmpdir(), 'anvil-browser-report-')));
const SHOTS = opt('shots') ? path.resolve(opt('shots')) : null;
const REPORT_ONLY = argv.includes('--report-only');
const PORT = Number(opt('port') || 48180);
const KEEP = argv.includes('--keep');

for (const t of THEMES) if (!ALL_THEMES.includes(t)) throw new Error(`Unknown theme ${t}.`);

const SHARD = (() => {
  const s = opt('shard');
  if (s === null) return null;
  const m = /^(\d+)\/(\d+)$/.exec(s);
  if (!m || Number(m[1]) < 1 || Number(m[1]) > Number(m[2])) throw new Error(`--shard=${s}: give it as i/n, with i from 1 to n.`);
  return { index: Number(m[1]), of: Number(m[2]) };
})();

const ALL_CELLS = [];
for (const theme of THEMES) for (const mode of MODES) for (const width of WIDTHS) {
  if (DARK_ONLY.includes(theme) && mode !== 'dark') continue;
  ALL_CELLS.push({ theme, mode, width });
}
/** The cells this run checks: all of them, or one part (--shard), a run of consecutive cells. */
const CELLS = SHARD
  ? ALL_CELLS.slice(Math.floor(((SHARD.index - 1) * ALL_CELLS.length) / SHARD.of), Math.floor((SHARD.index * ALL_CELLS.length) / SHARD.of))
  : ALL_CELLS;
if (CELLS.length === 0) throw new Error(`--shard=${SHARD.index}/${SHARD.of}: more parts than the ${ALL_CELLS.length} cells.`);
const cellName = (c) => `${c.theme} ${c.mode} ${c.width}`;
const shardLine = () => (SHARD ? `Part ${SHARD.index} of ${SHARD.of}: ${CELLS.length} of the ${ALL_CELLS.length} cells, from ${cellName(CELLS[0])} to ${cellName(CELLS[CELLS.length - 1])}.` : null);

const wanted = (name) => !PAGES || PAGES.some((p) => name.startsWith(p));

// ---------- One render ----------

const findings = [];
let renders = 0;
const axeStats = { runs: 0, rules: 0, passes: 0 };
/** Every failed request that was asked for once more, and how the second try went. */
const retried = [];

function add(f) { findings.push(f); }

/**
 * A request that failed in the browser, asked for once more (with the page's cookies) before
 * it counts: a one-off (a request cut off by the next navigation, a server that was busy for a
 * moment) is not a finding, a second failure is. Only GET and HEAD are asked again, because
 * anything else could change something. Returns "ok" or why it failed again.
 */
async function retryOnce(w, f) {
  if (!['GET', 'HEAD'].includes(f.method)) return `not asked again (${f.method})`;
  try {
    const res = await w.context.request.fetch(f.url, { method: f.method, maxRedirects: 0 });
    return res.status() < 400 ? 'ok' : `HTTP ${res.status()}`;
  } catch (error) {
    return String(error.message).split('\n')[0];
  }
}

async function setLook(w, cell) {
  if (w.look === `${cell.theme} ${cell.mode}`) return;
  const url = w.base;
  const cookies = [
    { name: 'anvil_palette', value: cell.theme, url },
    { name: 'anvil_theme', value: cell.mode, url },
  ];
  if (cell.theme === 'custom') cookies.push({ name: 'anvil_custom', value: encodeURIComponent(w.customCookie), url });
  await w.context.addCookies(cookies);
  await w.page.emulateMedia({ colorScheme: cell.mode, reducedMotion: 'reduce' });
  w.look = `${cell.theme} ${cell.mode}`;
}

/** Tab through the page from the top; every stop needs a 2 px indicator at 3:1. */
async function focusWalk(page) {
  // Focus the body and let it go: after a blur alone, Tab goes on from the field that had the focus (an autofocus
  // field: the lock page, the expense form after a line is added), and the stops before it are never looked at.
  await page.evaluate(() => {
    const { body } = document;
    const had = body.getAttribute('tabindex');
    body.tabIndex = -1;
    body.focus();
    body.blur();
    if (had === null) body.removeAttribute('tabindex'); else body.setAttribute('tabindex', had);
    window.scrollTo(0, 0);
  });
  const stops = [];
  const seen = new Set();
  for (let i = 0; i < 200; i++) {
    await page.keyboard.press('Tab');
    const st = await page.evaluate(focusState);
    if (!st || seen.has(st.key)) break;
    seen.add(st.key);
    stops.push(st);
  }
  return stops;
}

async function check(w, name, cell, prepare) {
  const { page } = w;
  await setLook(w, cell);
  await page.setViewportSize({ width: cell.width, height: 900 });
  w.log = { console: [], errors: [], failed: [] };
  const status = await prepare(page);
  await page.evaluate(() => document.fonts.ready);
  const where = { page: name, theme: cell.theme, mode: cell.mode, width: cell.width };
  renders++;

  const shown = await page.evaluate(() => [document.documentElement.dataset.palette, document.documentElement.dataset.theme]);
  const wantedMode = DARK_ONLY.includes(cell.theme) ? 'dark' : cell.mode;
  if (shown[0] !== cell.theme || shown[1] !== wantedMode) add({ ...where, rule: 'theme-not-applied', source: 'test', target: 'html', detail: `HTTP ${status}; the page shows ${shown.filter(Boolean).join(' ') || 'no theme'}` });

  if (SHOTS) await page.screenshot({ path: path.join(SHOTS, `${name.replace(/[^a-z0-9]+/gi, '-').toLowerCase()}-${cell.width}-${cell.theme}-${cell.mode}.png`), fullPage: true });

  const axe = await new AxeBuilder({ page }).withTags(AXE_TAGS).analyze();
  axeStats.runs++;
  axeStats.rules = Math.max(axeStats.rules, axe.passes.length + axe.violations.length + axe.incomplete.length + axe.inapplicable.length);
  axeStats.passes += axe.passes.length;
  for (const v of axe.violations) {
    for (const node of v.nodes) {
      add({ ...where, rule: v.id, source: 'axe', impact: v.impact, help: v.help, helpUrl: v.helpUrl, tags: v.tags.filter((t) => /^wcag/.test(t)), target: node.target.join(' '), detail: (node.failureSummary || '').replace(/\s+/g, ' ').slice(0, 300) });
    }
  }
  for (const v of axe.incomplete.filter((x) => x.id === 'color-contrast')) {
    for (const node of v.nodes) add({ ...where, rule: 'color-contrast (needs review)', source: 'axe-review', impact: 'review', help: v.help, target: node.target.join(' '), detail: (node.any[0] && node.any[0].message || '').slice(0, 200) });
  }

  const lay = await page.evaluate(layout);
  if (lay.overflow > 0) add({ ...where, rule: 'page-scrolls-sideways', source: 'layout', target: lay.culprit || 'html', detail: `${lay.overflow} px wider than the window` });
  for (const o of lay.outside) add({ ...where, rule: 'cut-off-at-the-edge', source: 'layout', target: o.split(' spans ')[0], detail: o });
  for (const c of lay.cut) add({ ...where, rule: 'control-text-cut', source: 'layout', target: c.split(' "')[0], detail: c });
  for (const s of lay.spilled) add({ ...where, rule: 'text-out-of-its-box', source: 'layout', target: s.split(' "')[0], detail: s });

  const gap = await page.evaluate(gaps);
  for (const g of gap.untied) add({ ...where, rule: 'error-not-tied-to-its-field', source: 'gaps', target: g.split(' ')[0], detail: g });
  for (const g of gap.summaries) add({ ...where, rule: 'error-summary-not-linked', source: 'gaps', target: g.split(' links')[0].split(' is not')[0], detail: g });
  for (const g of gap.landmarks) add({ ...where, rule: 'skip-link-or-landmarks', source: 'gaps', target: g.slice(0, 60), detail: g });
  for (const g of gap.targets) add({ ...where, rule: 'target-under-24px', source: 'gaps', target: g.split(' "')[0], detail: g });

  const stops = await focusWalk(page);
  for (const s of stops) {
    if (s.zero) continue;
    if (s.width < 2 || s.ratio < 3) {
      add({ ...where, rule: s.width === 0 ? 'focus-not-visible' : 'focus-indicator-weak', source: 'focus', target: s.target, detail: `${s.text ? `"${s.text}": ` : ''}${s.kind}${s.color ? `, ${s.color} on ${s.behind}, ${s.ratio.toFixed(2)}:1` : ''}` });
    }
  }

  // Forced colors (a Windows contrast theme), once per page: the focus outline and the marks stay.
  if (cell.theme === THEMES[0] && cell.mode === MODES[0] && cell.width === Math.max(...WIDTHS)) {
    await page.emulateMedia({ forcedColors: 'active' });
    try {
      for (const s of await focusWalk(page)) {
        if (!s.zero && (s.width < 2 || !/^outline/.test(s.kind))) add({ ...where, rule: 'forced-colors-focus-lost', source: 'forced-colors', target: s.target, detail: `${s.text ? `"${s.text}": ` : ''}${s.kind} with forced colors` });
      }
      for (const m of await page.evaluate(forcedMarks)) add({ ...where, rule: 'forced-colors-mark-lost', source: 'forced-colors', target: m.slice(0, 40), detail: m });
    } finally {
      await page.emulateMedia({ forcedColors: 'none' });
    }
  }

  const csp = await page.evaluate(() => window.__anvilCsp || []);
  for (const c of csp) add({ ...where, rule: 'csp-violation', source: 'console', target: c, detail: c });
  for (const e of w.log.errors) add({ ...where, rule: 'script-error', source: 'console', target: e.slice(0, 120), detail: e });
  const passedAgain = new Set();
  for (const f of w.log.failed) {
    const again = await retryOnce(w, f);
    retried.push({ ...where, request: f.text, again });
    if (again === 'ok') passedAgain.add(f.url);
    else add({ ...where, rule: 'request-failed', source: 'network', target: f.text, detail: `${f.text}; asked for once more: ${again}` });
  }
  for (const { text: e, url } of w.log.console) {
    // The browser reports the HTTP status of an error page (or of a form refused with 422) as a console error; that is the page under test, not a fault.
    if (/^Failed to load resource: the server responded with a status of (403|404|409|419|422|503)/.test(e) && status >= 400) continue;
    // The browser's own line about a request that failed once and worked when asked for again (above).
    if (/^Failed to load resource/.test(e) && passedAgain.has(url)) continue;
    add({ ...where, rule: 'console-error', source: 'console', target: e.slice(0, 120), detail: e });
  }
}

async function each(w, name, cells, prepare) {
  if (!wanted(name)) return;
  for (const cell of cells) {
    try {
      await check(w, name, cell, prepare);
    } catch (error) {
      add({ page: name, theme: cell.theme, mode: cell.mode, width: cell.width, rule: 'test-error', source: 'test', target: name, detail: String(error.message).split('\n')[0] });
    }
  }
}

// ---------- Steps through the app ----------

async function go(page, url) {
  const res = await page.goto(url, { waitUntil: 'load' });
  return res ? res.status() : 0;
}

/** Fill the named fields of the page's main form and press its submit button with this label. */
async function submit(page, label, fields = {}) {
  for (const [name, value] of Object.entries(fields)) {
    const field = page.locator(`main [name="${name}"]`).first();
    const type = await field.getAttribute('type');
    if (type === 'radio') await page.locator(`main [name="${name}"][value="${value}"]`).check({ force: true });
    else if (type === 'checkbox') await field.setChecked(value, { force: true });
    else if (type === 'file') await field.setInputFiles(value);
    else if (await field.evaluate((el) => el.tagName === 'SELECT')) await field.selectOption(value);
    else await field.fill(value);
  }
  const [res] = await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.locator('main button[type="submit"]:not([tabindex="-1"])', { hasText: label }).first().click(),
  ]);
  return res ? res.status() : 0;
}

/**
 * The entry form's lines: one amount per line (a debit, or a credit when it starts with a
 * minus), each on the next account of the list, as a person would choose them.
 */
async function fillLines(page, amounts) {
  for (const [i, amount] of amounts.entries()) {
    const n = i + 1;
    const account = page.locator(`main select[name="lines[${n}][account]"]`);
    const value = await account.evaluate((el, k) => [...el.options].filter((o) => o.value !== '')[k].value, i);
    await account.selectOption(value);
    const credit = amount.startsWith('-');
    await page.locator(`main [name="lines[${n}][${credit ? 'credit' : 'debit'}]"]`).fill(credit ? amount.slice(1) : amount);
  }
}

async function expectPath(page, wantedPath, what) {
  const now = new URL(page.url()).pathname;
  if (now !== wantedPath) throw new Error(`${what}: expected ${wantedPath}, got ${now}`);
}

/**
 * A form posted without its token, as a forged one would be: the 419 page. The
 * framework also accepts a post that the browser marks as coming from the same
 * origin (Sec-Fetch-Site), and the browser will not let a page change that header,
 * so this one post is sent by the test without it and its answer shown in the page.
 */
async function post419(page) {
  await go(page, '/settings/appearance');
  const handler = async (route) => {
    const headers = { ...(await route.request().allHeaders()) };
    delete headers['sec-fetch-site'];
    await route.fulfill({ response: await route.fetch({ headers, maxRedirects: 0 }) });
  };
  await page.route('**/logout', handler);
  const [res] = await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.evaluate(() => {
      const form = document.createElement('form');
      form.method = 'post';
      form.action = '/logout';
      document.body.append(form);
      form.submit();
    }),
  ]);
  await page.unroute('**/logout', handler);
  return res ? res.status() : 0;
}

async function signIn(page, who) {
  await go(page, '/login');
  await submit(page, 'Sign in', { email: who.email, password: who.password });
  await expectPath(page, '/', `signing in as ${who.name}`);
}

// ---------- The run ----------

function barrier(n) {
  let waiting = 0; let release; let promise = new Promise((r) => { release = r; });
  return async () => {
    waiting++;
    const mine = promise;
    if (waiting === n) { waiting = 0; const r = release; promise = new Promise((x) => { release = x; }); r(); }
    await mine;
  };
}

async function worker(w, sync, app) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const { page } = w;
  const at = (p) => async (pg) => go(pg, p);

  // Setup, step by step. Each worker walks the wizard in its own session; only the
  // first one finishes it, once every worker has checked every step.
  await each(w, 'setup: welcome, before the code', cells, at('/install'));
  await each(w, 'setup: welcome, the server help open', cells, async (pg) => {
    const status = await go(pg, '/install');
    await pg.locator('main details.disclosure > summary').click();
    return status;
  });
  await go(page, '/install');
  const code = fs.readFileSync(path.join(app.data, 'setup-code.txt'), 'utf8').trim();
  await submit(page, 'Continue', { code });
  await expectPath(page, '/install/database', 'the setup code');
  await each(w, 'setup: welcome, after the code', cells, at('/install'));
  await each(w, 'setup: database', cells, at('/install/database'));
  await go(page, '/install/database');
  await submit(page, 'Continue');
  await expectPath(page, '/install/owner', 'the database step');
  await each(w, 'setup: owner', cells, at('/install/owner'));
  await each(w, 'setup: owner, with errors', cells, async (pg) => { await go(pg, '/install/owner'); return submit(pg, 'Continue', { name: '', email: 'not an email', password: 'short', password_confirmation: 'other' }); });
  await each(w, 'setup: import an export', cells, at('/install/import'));
  await each(w, 'setup: restore a backup', cells, at('/install/restore'));
  await go(page, '/install/owner');
  await submit(page, 'Continue', { name: OWNER.name, email: OWNER.email, password: OWNER.password, password_confirmation: OWNER.password });
  await expectPath(page, '/install/business', 'the owner step');
  await each(w, 'setup: business', cells, at('/install/business'));
  await each(w, 'setup: business, with errors', cells, async (pg) => {
    await go(pg, '/install/business');
    // A zone that is not on the list, as a form that was tampered with would send.
    await pg.evaluate(() => { const option = document.querySelector('#field-timezone option'); option.value = 'Mars/Olympus'; option.selected = true; });
    return submit(pg, 'Continue', { name: '' });
  });
  await go(page, '/install/business');
  await submit(page, 'Continue', { name: 'Juniper Lane Studio', address: '12 Juniper Lane\nPortland, OR 97201' });
  await expectPath(page, '/install/currency', 'the business step');
  await each(w, 'setup: currency', cells, at('/install/currency'));
  await each(w, 'setup: currency, with errors', cells, async (pg) => {
    await go(pg, '/install/currency');
    // A currency that is not on the list, as a form that was tampered with would send.
    await pg.evaluate(() => { const option = document.querySelector('#field-currency option'); option.value = 'XXX'; option.selected = true; });
    return submit(pg, 'Continue');
  });
  await go(page, '/install/currency');
  await submit(page, 'Continue', { currency: 'USD' });
  await expectPath(page, '/install/fiscal-year', 'the currency step');
  await each(w, 'setup: fiscal year', cells, at('/install/fiscal-year'));
  await each(w, 'setup: fiscal year, with errors', cells, async (pg) => {
    await go(pg, '/install/fiscal-year');
    await pg.evaluate(() => { const option = document.querySelector('#field-fy option'); option.value = '13'; option.selected = true; });
    return submit(pg, 'Continue');
  });
  await go(page, '/install/fiscal-year');
  await submit(page, 'Continue', { fiscal_year_start_month: '1' });
  await expectPath(page, '/install/chart', 'the fiscal-year step');
  await each(w, 'setup: chart of accounts', cells, at('/install/chart'));
  await each(w, 'setup: chart of accounts, with errors', cells, async (pg) => {
    await go(pg, '/install/chart');
    await pg.evaluate(() => document.querySelectorAll('main input[name="chart"]').forEach((r) => { r.checked = false; }));
    return submit(pg, 'Continue');
  });
  await go(page, '/install/chart');
  // No chart yet, so the ledger's empty pages can be seen; the fixture's chart comes later.
  await submit(page, 'Continue', { chart: 'import-later' });
  await expectPath(page, '/install/done', 'the chart step');
  await each(w, 'setup: review and finish', cells, at('/install/done'));
  await sync();
  if (w.index === 0) {
    await go(page, '/install/done');
    await submit(page, 'Finish setup');
    await expectPath(page, '/login', 'finishing setup');
  }
  await sync();

  // Signed out.
  await each(w, 'sign in', cells, at('/login'));
  await each(w, 'sign in, with errors', cells, async (pg) => { await go(pg, '/login'); return submit(pg, 'Sign in', { email: OWNER.email, password: 'not the password' }); });
  const forgotten = (base) => async (pg) => {
    const status = await go(pg, `${base}/login`);
    await pg.locator('main details.disclosure > summary').click();
    return status;
  };
  await each(w, 'sign in, forgot the password, on a server', cells, forgotten(w.base));
  await each(w, 'sign in, forgot the password, on the desktop', cells, forgotten(app.desktop.base));

  // A forgotten password on the desktop app. First the one page without a good pass; then the
  // pages with one, by the first worker
  // alone, because an account has one pass at a time and a reset ends every session.
  await each(w, 'reset password: can no longer be used', cells, at(`${app.desktop.base}/password/reset`));
  await sync();
  if (w.index === 0) {
    const choosing = async (pg) => {
      // Asked for outside the page first (with its cookies), so a pass that is used up is not a console error.
      const open = await w.context.request.get(`${app.desktop.base}/password/reset`);
      if (open.status() !== 200) await App.openResetPass(pg, App.makeResetPass(app.desktop));
      return go(pg, `${app.desktop.base}/password/reset`);
    };
    const reset = async (pg) => {
      await choosing(pg);
      await submit(pg, 'Set the new password', { password: OWNER.password, password_confirmation: OWNER.password });
      await expectPath(pg, '/login', 'resetting the password');
    };
    await each(w, 'reset password: choose a new one', CELLS, choosing);
    await each(w, 'reset password: choose a new one, with errors', CELLS, async (pg) => { await choosing(pg); return submit(pg, 'Set the new password', { password: 'short', password_confirmation: 'other' }); });
    await each(w, 'reset password: changed, at sign in', CELLS, async (pg) => { await reset(pg); return 200; });
    await each(w, 'home, after a reset password', CELLS, async (pg) => { await reset(pg); return submit(pg, 'Sign in', { email: OWNER.email, password: OWNER.password }); });
  }
  await sync();
  await go(page, '/');
  // (The first worker is signed in already when it looked at Home after a reset.)
  if (new URL(page.url()).pathname === '/login') await signIn(page, OWNER);

  // The owner's pages.
  await each(w, 'home', cells, at('/'));
  await each(w, 'home, the phone menu open', cells, async (pg) => {
    const status = await go(pg, '/');
    // The menu at the start of the top line is shown up to 760 px; above that the rail is.
    const menu = pg.locator('.phone-menu > summary');
    if (await menu.isVisible()) await menu.click();
    return status;
  });
  await each(w, 'settings: general', cells, at('/settings/general'));
  await each(w, 'settings: general, with errors', cells, async (pg) => {
    await go(pg, '/settings/general');
    await pg.evaluate(() => { const option = document.querySelector('#field-timezone option'); option.value = 'Mars/Olympus'; option.selected = true; });
    return submit(pg, 'Save');
  });
  await each(w, 'settings: general, the fiscal year with errors', cells, async (pg) => {
    await go(pg, '/settings/general');
    await pg.evaluate(() => { const option = document.querySelector('#field-fiscal-year option'); option.value = '13'; option.selected = true; });
    return submit(pg, 'Save the fiscal year');
  });
  await each(w, 'settings: security', cells, at('/settings/security'));
  await each(w, 'settings: security, with errors', cells, async (pg) => {
    await go(pg, '/settings/security');
    // A choice that is not on the page, as a form that was tampered with would send.
    await pg.evaluate(() => { const radio = document.querySelector('main input[name="lock"][value="60"]'); radio.value = '30'; radio.checked = true; });
    return submit(pg, 'Save');
  });
  await each(w, 'settings: security, the password with errors', cells, async (pg) => {
    await go(pg, '/settings/security');
    return submit(pg, 'Change password', { current_password: 'not the password', password: 'short', password_confirmation: 'other' });
  });
  // Every worker is signed in as the owner, and a change signs the others out: the first worker alone.
  await sync();
  if (w.index === 0) {
    await each(w, 'settings: security, the password changed', CELLS, async (pg) => {
      await go(pg, '/settings/security');
      return submit(pg, 'Change password', { current_password: OWNER.password, password: OWNER.password, password_confirmation: OWNER.password });
    });
  }
  await sync();
  if (w.index !== 0 && wanted('settings: security, the password changed')) await signIn(page, OWNER);

  // The app lock: on (60 minutes, so nothing locks by itself) for these states only, each
  // worker's own session locked with "Lock now". (Wrong passwords are not counted here: the
  // test's cache forgets them after each request; the PHP tests count them.)
  const lockOn = wanted('lock: ');
  if (w.index === 0 && lockOn) {
    await go(page, '/settings/security');
    await submit(page, 'Save', { lock: '60' });
  }
  await sync();
  const locked = async (pg) => {
    const status = await go(pg, '/lock');
    if (new URL(pg.url()).pathname === '/lock') return status;
    const [res] = await Promise.all([
      pg.waitForNavigation({ waitUntil: 'load' }),
      pg.evaluate(() => document.querySelector('form[action$="/lock/now"]').submit()),
    ]);
    return res ? res.status() : 0;
  };
  await each(w, 'lock: locked', cells, locked);
  await each(w, 'lock: wrong password', cells, async (pg) => { await locked(pg); return submit(pg, 'Unlock', { password: 'not the password' }); });
  if (lockOn) {
    await go(page, '/lock');
    if (new URL(page.url()).pathname === '/lock') await submit(page, 'Unlock', { password: OWNER.password });
    await expectPath(page, '/', 'unlocking');
  }
  await sync();
  if (w.index === 0 && lockOn) {
    await go(page, '/settings/security');
    await submit(page, 'Save', { lock: 'off' });
  }
  await sync();

  await each(w, 'settings: about', cells, at('/settings/about'));
  await each(w, 'design system', cells, at('/design'));
  await each(w, 'settings: appearance', cells, at('/settings/appearance'));
  await each(w, 'settings: appearance, with errors', cells, async (pg) => {
    await go(pg, '/settings/appearance');
    await pg.locator('main input[name="palette"][value="custom"]').check({ force: true });
    await pg.locator('#accent').fill('not a color');
    return submit(pg, 'Save appearance');
  });
  await each(w, 'settings: branding', cells, at('/settings/branding'));
  await each(w, 'settings: branding, with errors', cells, async (pg) => {
    await go(pg, '/settings/branding');
    await pg.locator('main input[name="accent"][type="text"]').fill('not a color');
    return submit(pg, 'Save accent color');
  });
  await each(w, 'settings: branding, details with errors', cells, async (pg) => {
    await go(pg, '/settings/branding');
    return submit(pg, 'Save business details', { phone: 'W'.repeat(40), email: `${'a'.repeat(120)} at example.com` });
  });
  await each(w, 'settings: export', cells, at('/settings/export'));
  await each(w, 'settings: backups, no key yet', cells, at('/settings/backups'));
  await each(w, 'settings: updates', cells, at('/settings/updates'));
  await each(w, 'error 404', cells, at('/no-such-page'));
  await each(w, 'error 419', cells, post419);
  await sync();

  // The ledger, before anything is in it: no chart, no contacts, no entries.
  await each(w, 'ledger empty: journal', cells, at('/journal'));
  await each(w, 'ledger empty: accounts', cells, at('/accounts'));
  await each(w, 'ledger empty: opening balances', cells, at('/accounts/opening'));
  await each(w, 'ledger empty: contacts', cells, at('/contacts'));
  await each(w, 'ledger empty: reports', cells, at('/reports'));
  await each(w, 'ledger empty: close the books', cells, at('/close'));
  await each(w, 'sales empty: invoices, no start date', cells, at('/sales'));
  await each(w, 'expenses empty: expenses', cells, at('/expenses'));
  await each(w, 'expenses empty: new expense', cells, at('/expenses/new'));
  await each(w, 'expenses empty: what is due, no schedule', cells, at('/recurring'));
  await each(w, 'expenses empty: the schedules, none yet', cells, at('/recurring/schedules'));
  await each(w, 'expenses empty: bills, no start date', cells, at('/expenses/bills'));
  await each(w, 'expenses empty: new bill, no start date', cells, at('/expenses/bills/new'));
  await each(w, 'expenses empty: pay a bill, no start date', cells, at('/expenses/bills/payments/new'));
  await each(w, 'expenses empty: pay several bills, no start date', cells, at('/expenses/bills/payments/run'));
  await each(w, 'expenses empty: a vendor credit, no start date', cells, at('/expenses/bills/credits/new'));
  await each(w, 'expenses empty: use a credit, no start date', cells, at('/expenses/bills/credits/use'));
  await each(w, 'expenses empty: a refund of a credit, no start date', cells, at('/expenses/bills/credit-refunds/new'));
  await each(w, 'expenses empty: what you owe, no start date', cells, at('/expenses/owed'));
  await each(w, 'expenses empty: settings, bills', cells, at('/settings/bills'));
  await each(w, 'expenses empty: carried-in bills, no start date', cells, at('/settings/bills/carried-in'));
  await each(w, 'sales empty: settings, invoicing', cells, at('/settings/invoicing'));
  await each(w, 'sales empty: carried-in items, no start date', cells, at('/settings/invoicing/carried-in'));
  await sync();

  // The ledger fixture, posted through the services up to today; then a draft, saved from the form.
  const ledger = wanted('ledger: ') || wanted('home, with figures') || wanted('sales: ');
  if (w.index === 0 && ledger) {
    App.helper(app.env, ['replay-year', 'today']);
    await go(page, '/journal/new');
    await fillLines(page, ['25.00', '-25.00']);
    await submit(page, 'Save draft', { memo: 'Printer paper' });
  }
  await sync();
  const firstHref = async (pg, from, selector, hasText) => { await go(pg, from); return pg.locator(selector, hasText ? { hasText } : {}).first().getAttribute('href'); };
  const startOfYear = `${new Date().getFullYear()}-01-01`;
  await each(w, 'home, with figures', cells, at('/'));
  await each(w, 'ledger: journal', cells, at('/journal'));
  await each(w, 'ledger: journal, drafts', cells, at('/journal/drafts'));
  await each(w, 'ledger: journal, a draft', cells, async (pg) => go(pg, await firstHref(pg, '/journal/drafts', 'main a[href*="/journal/drafts/"]')));
  await each(w, 'ledger: journal, new entry', cells, at('/journal/new'));
  await each(w, 'ledger: journal, new entry with errors', cells, async (pg) => {
    await go(pg, '/journal/new');
    await fillLines(pg, ['25.00', '-24.00']);
    return submit(pg, 'Post', { memo: 'Not balanced' });
  });
  await each(w, 'ledger: journal, a posted entry', cells, async (pg) => go(pg, await firstHref(pg, `/journal?from=${startOfYear}`, 'main a[href*="/journal/entries/"]', 'J-')));
  await each(w, 'ledger: journal, reverse', cells, async (pg) => go(pg, `${await firstHref(pg, `/journal?from=${startOfYear}`, 'main a[href*="/journal/entries/"]', 'J-')}/reverse`));
  await each(w, 'ledger: journal, reverse with errors', cells, async (pg) => {
    await go(pg, `${await firstHref(pg, `/journal?from=${startOfYear}`, 'main a[href*="/journal/entries/"]', 'J-')}/reverse`);
    // The fixture's first day: in closed books on whatever day this runs, so the reversal is always refused.
    return submit(pg, 'Reverse', { date: '2026-01-01' });
  });
  await each(w, 'ledger: accounts', cells, at('/accounts'));
  await each(w, 'ledger: accounts, new account', cells, at('/accounts/new'));
  await each(w, 'ledger: accounts, new account with errors', cells, async (pg) => { await go(pg, '/accounts/new'); return submit(pg, 'Save', { code: '1010', name: '' }); });
  await each(w, 'ledger: accounts, an account', cells, async (pg) => go(pg, await firstHref(pg, '/accounts', 'main a[href*="/accounts/"]:not([href$="/new"]):not([href$="/import"]):not([href$="/export"]):not([href*="/opening"])')));
  await each(w, 'ledger: accounts, retire refused', cells, async (pg) => {
    await go(pg, await firstHref(pg, '/accounts', 'main a[href*="/accounts/"]:not([href$="/new"]):not([href$="/import"]):not([href$="/export"]):not([href*="/opening"])'));
    return submit(pg, 'Retire');
  });
  await each(w, 'ledger: accounts, import a chart', cells, at('/accounts/import'));
  await each(w, 'ledger: opening balances, posted', cells, at('/accounts/opening'));
  await each(w, 'ledger: opening balances, import', cells, at('/accounts/opening/import'));
  await each(w, 'ledger: contacts', cells, at('/contacts'));
  await each(w, 'ledger: contacts, a contact', cells, async (pg) => go(pg, await firstHref(pg, '/contacts', 'main a[href*="/contacts/"]:not([href$="/new"])')));
  await each(w, 'ledger: contacts, new contact with errors', cells, async (pg) => { await go(pg, '/contacts/new'); return submit(pg, 'Save', { name: '' }); });
  await each(w, 'ledger: reports, trial balance', cells, at('/reports'));
  await each(w, 'ledger: reports, general ledger', cells, at('/reports/general-ledger'));
  await each(w, 'ledger: reports, balance sheet', cells, at('/reports/balance-sheet'));
  await each(w, 'ledger: reports, income statement', cells, at(`/reports/income-statement?from=${startOfYear}`));
  await each(w, 'ledger: reports, by contact', cells, at('/reports/by-contact'));
  await each(w, 'ledger: close the books', cells, at('/close'));
  await each(w, 'ledger: close the books, the year', cells, at(`/close/year/${new Date().getFullYear()}`));
  await each(w, 'ledger: close the books, reopen', cells, at('/close/reopen'));
  await each(w, 'ledger: close the books, reopen with errors', cells, async (pg) => { await go(pg, '/close/reopen'); return submit(pg, 'Reopen', { reason: '' }); });
  if (w.index === 0 && wanted('ledger: settings')) {
    await go(page, '/settings/about');
    await submit(page, 'Check the ledger now');
    await submit(page, 'Check stored documents and files');
  }
  await sync();
  await each(w, 'ledger: settings, about with both checks', cells, at('/settings/about'));
  await each(w, 'ledger: settings, general with the start date', cells, at('/settings/general'));
  await sync();

  // Sales on the replayed ledger: its customers, with no invoice, item or rate yet.
  await each(w, 'sales: customers', cells, at('/sales/customers'));
  await each(w, 'sales: customers, new customer with errors', cells, async (pg) => { await go(pg, '/sales/customers/new'); return submit(pg, 'Save', { name: '', terms_days: 'soon' }); });
  await each(w, 'sales: a customer with nothing recorded', cells, async (pg) => go(pg, await firstHref(pg, '/sales/customers', 'main td.lead a')));
  await each(w, 'sales: items, none yet', cells, at('/sales/items'));
  await each(w, 'sales: items, new item', cells, at('/sales/items/new'));
  await each(w, 'sales: items, new item with errors', cells, async (pg) => { await go(pg, '/sales/items/new'); return submit(pg, 'Save', { name: '', unit_price: '1.2.3' }); });
  await each(w, 'sales: sales tax, no rate', cells, at('/sales/tax'));
  await each(w, 'sales: sales tax, add a rate', cells, at('/sales/tax/new'));
  await each(w, 'sales: sales tax, add a rate with errors', cells, async (pg) => { await go(pg, '/sales/tax/new'); return submit(pg, 'Add the rate', { rate: 'eight' }); });
  await each(w, 'sales: new invoice', cells, at('/sales/invoices/new'));
  await each(w, 'sales: new invoice with errors', cells, async (pg) => {
    await go(pg, '/sales/invoices/new');
    return submit(pg, 'Save draft', { issue_date: '2026-02-31', 'lines[1][description]': 'Piano tuning', 'lines[1][quantity]': '2', 'lines[1][unit_price]': '1.2.3' });
  });
  await each(w, 'sales: estimates, none yet', cells, at('/sales/estimates'));
  await each(w, 'sales: new estimate', cells, at('/sales/estimates/new'));
  await each(w, 'sales: new estimate with errors', cells, async (pg) => {
    await go(pg, '/sales/estimates/new');
    return submit(pg, 'Save draft', { estimate_date: '2026-02-31', 'lines[1][description]': 'Action regulation', 'lines[1][quantity]': '2', 'lines[1][unit_price]': '1.2.3' });
  });
  await each(w, 'sales: settings, invoicing with errors', cells, async (pg) => { await go(pg, '/settings/invoicing'); return submit(pg, 'Save', { terms_days: 'soon', invoice_next: 'next' }); });
  // Settling, with customers and no invoice yet: each form, its errors and its empty states. The
  // pages about an issued document (a payment's, a credit note's, a void, a write-off, an
  // invoice's actions) are drawn on the invoicing fixture's own app (invoicingWorker, below).
  const firstCustomer = async (pg, name) => pg.locator(`main select[name="${name}"]`).evaluate((el) => [...el.options].filter((o) => o.value !== '')[0].value);
  await each(w, 'sales: record a payment', cells, at('/sales/payments/new'));
  await each(w, 'sales: record a payment with errors', cells, async (pg) => { await go(pg, '/sales/payments/new'); return submit(pg, 'Record the payment', { date: '', amount: '1.2.3' }); });
  await each(w, 'sales: record a payment, no open invoices', cells, async (pg) => {
    await go(pg, '/sales/payments/new');
    return submit(pg, 'Update totals', { customer: await firstCustomer(pg, 'customer'), amount: '40.00' });
  });
  await each(w, 'sales: apply credit, no customer chosen', cells, at('/sales/credit/apply'));
  await each(w, 'sales: apply credit, no credit', cells, async (pg) => { await go(pg, '/sales/credit/apply'); return submit(pg, 'Update', { customer: await firstCustomer(pg, 'customer') }); });
  await each(w, 'sales: refund credit with errors', cells, async (pg) => { await go(pg, '/sales/refunds/new'); return submit(pg, 'Record the refund', { amount: 'ten' }); });
  await each(w, 'sales: refund credit, no credit', cells, async (pg) => { await go(pg, '/sales/refunds/new'); return submit(pg, 'Show the credit', { customer: await firstCustomer(pg, 'customer') }); });
  await sync();

  // Backups once there is a key and a backup.
  if (w.index === 0 && (wanted('settings: backups, with a key') || wanted('home, with the backup key reminder'))) {
    try {
      await go(page, '/settings/backups');
      await submit(page, 'Create a key file');
      await go(page, '/settings/backups');
      await submit(page, 'Back up now');
    } catch (error) {
      add({ page: 'settings: backups', theme: '-', mode: '-', width: 0, rule: 'test-error', source: 'test', target: 'making a key and a backup', detail: String(error.message).split('\n')[0] });
    }
  }
  await sync();
  await each(w, 'home, with the backup key reminder', cells, at('/'));
  await each(w, 'settings: backups, with a key and a backup', cells, at('/settings/backups'));

  // Someone who is not the owner.
  if (w.index === 0 && (wanted('error 403') || wanted('settings: about, not the owner') || wanted('settings: appearance, not the owner'))) App.helper(app.env, ['add-person', PERSON.name, PERSON.email], { ANVIL_BROWSER_PASSWORD: PERSON.password });
  await sync();
  if (wanted('error 403') || wanted('settings: about, not the owner') || wanted('settings: appearance, not the owner')) {
    await page.setViewportSize({ width: 1280, height: 900 });
    await go(page, '/');
    // Sign out, the last button of the top line.
    await page.locator('.utilities form.sign-out button[type="submit"]').click();
    await page.waitForURL('**/login');
    await signIn(page, PERSON);
  }
  await each(w, 'error 403 (backups, not the owner)', cells, at('/settings/backups'));
  await each(w, 'error 403 (general, not the owner)', cells, at('/settings/general'));
  await each(w, 'settings: appearance, not the owner', cells, at('/settings/appearance'));
  await each(w, 'settings: about, not the owner', cells, at('/settings/about'));
  await sync();

  // Maintenance mode, last.
  if (w.index === 0 && wanted('error 503')) App.artisan(app.env, ['down']);
  await sync();
  await each(w, 'error 503 (maintenance)', cells, at('/'));
  await sync();
  if (w.index === 0 && wanted('error 503')) App.artisan(app.env, ['up']);
}

/**
 * Sales on the invoicing fixture (tests/Support/LarkspurInvoicing): a second throwaway app,
 * replayed by tests/browser/helper.php replay-invoicing, its servers holding the clock on
 * April 30, 2027 (router.php), the fixture's last day. The pages about issued documents:
 * each document's page and action panel, the forms that settle and correct them (filled,
 * refused, and at their question, which writes nothing), the customer's page, receivables,
 * the statement, the sales tax summary and Home. Nothing here is saved: every form sent
 * stops at a refusal or at its question.
 */
const INVOICING_TODAY = '2027-04-30';
const INVOICING_PREFIX = 'sales, invoicing fixture: ';

async function invoicingWorker(w, ids) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const at = (p) => async (pg) => go(pg, p);
  const inv = ids.invoices;
  const person = ids.contacts;
  const hollis = person['Hollis Academy of Music'];
  const okafor = person['Tamsin Okafor'];
  const westbrook = person['Westbrook Community Choir'];
  const payment = ids.payments[2];
  const voidablePayment = ids.payments[9];
  const name = (s) => INVOICING_PREFIX + s;

  await signIn(w.page, OWNER);
  await each(w, name('home'), cells, at('/'));
  await each(w, name('invoices'), cells, at('/sales'));
  await each(w, name('an open invoice and its actions'), cells, at(`/sales/invoices/${inv['INV-1054']}`));
  await each(w, name('a part-paid invoice and its actions'), cells, at(`/sales/invoices/${inv['INV-1046']}`));
  await each(w, name('a written-off invoice and its actions'), cells, at(`/sales/invoices/${inv['INV-1053']}`));
  await each(w, name('customer page, owes'), cells, at(`/sales/customers/${okafor}`));
  await each(w, name('customer page, owes and holds credit'), cells, at(`/sales/customers/${hollis}`));
  await each(w, name('customer page, nothing open'), cells, at(`/sales/customers/${westbrook}`));
  await each(w, name('customer, retire refused'), cells, async (pg) => { await go(pg, `/contacts/${hollis}`); return submit(pg, 'Retire Hollis Academy of Music'); });
  await each(w, name('receivables'), cells, at('/sales/receivables'));
  await each(w, name('receivables, an earlier month end'), cells, at('/sales/receivables?date=2027-02-28'));
  await each(w, name('receivables, a date that cannot be read'), cells, at('/sales/receivables?date=2027-02-30'));
  await each(w, name('statement'), cells, at(`/sales/statement?customer=${westbrook}&from=2027-02-01&to=2027-04-30`));
  await each(w, name('statement, from after to'), cells, at(`/sales/statement?customer=${hollis}&from=2027-04-30&to=2027-02-01`));
  await each(w, name('sales tax, the quarter'), cells, at('/sales/tax?from=2027-01-01&to=2027-03-31'));
  await each(w, name('sales tax, a month below zero'), cells, at('/sales/tax?from=2027-03-01&to=2027-03-31'));
  await each(w, name('sales tax, a date that cannot be read'), cells, at('/sales/tax?from=soon&to=2027-03-31'));
  await each(w, name('record a payment, from an invoice'), cells, at(`/sales/payments/new?invoice=${inv['INV-1054']}`));
  await each(w, name('record a payment, in closed books'), cells, async (pg) => { await go(pg, `/sales/payments/new?invoice=${inv['INV-1054']}`); return submit(pg, 'Record the payment', { date: '2027-03-30' }); });
  await each(w, name('a payment'), cells, at(`/sales/payments/${payment}`));
  await each(w, name('void a payment'), cells, at(`/sales/payments/${voidablePayment}/void`));
  await each(w, name('void a payment, the question'), cells, async (pg) => { await go(pg, `/sales/payments/${voidablePayment}/void`); return submit(pg, `Void payment ${voidablePayment}`, { reason: 'Recorded to the wrong customer' }); });
  await each(w, name('apply credit'), cells, at(`/sales/credit/apply?customer=${hollis}`));
  await each(w, name('refund credit'), cells, at(`/sales/refunds/new?customer=${hollis}`));
  await each(w, name('refund credit, the question'), cells, async (pg) => { await go(pg, `/sales/refunds/new?customer=${hollis}`); return submit(pg, 'Record the refund', { reference: '1302' }); });
  await each(w, name('a refund'), cells, at(`/sales/refunds/${ids.refunds[0]}`));
  await each(w, name('void a refund'), cells, at(`/sales/refunds/${ids.refunds[0]}/void`));
  await each(w, name('credit note'), cells, at(`/sales/invoices/${inv['INV-1054']}/credit-note`));
  await each(w, name('credit note, larger than the invoice'), cells, async (pg) => {
    await go(pg, `/sales/invoices/${inv['INV-1054']}/credit-note`);
    const income = await pg.locator('main select[name="lines[1][account]"]').evaluate((el) => [...el.options].filter((o) => o.value !== '')[0].value);
    return submit(pg, 'Issue the credit note', { reason: 'Key leads returned unused', 'lines[1][description]': 'Key leads, returned', 'lines[1][quantity]': '30', 'lines[1][unit_price]': '15.50', 'lines[1][account]': income });
  });
  await each(w, name('a credit note'), cells, at(`/sales/credit-notes/${ids.creditNotes['CN-0001']}`));
  await each(w, name('a carried-in credit'), cells, at(`/sales/credit-notes/${ids.creditNotes['CI-0001']}`));
  await each(w, name('void a credit note'), cells, at(`/sales/credit-notes/${ids.creditNotes['CN-0001']}/void`));
  await each(w, name('write off'), cells, at(`/sales/invoices/${inv['INV-1054']}/write-off`));
  await each(w, name('write off, the question'), cells, async (pg) => { await go(pg, `/sales/invoices/${inv['INV-1054']}/write-off`); return submit(pg, 'Write off', { reason: 'Customer moved away, no forwarding address' }); });
  await each(w, name('undo a write-off'), cells, at(`/sales/write-offs/${ids.writeOffs[0]}/undo`));
  await each(w, name('void an invoice'), cells, at(`/sales/invoices/${inv['INV-1054']}/void`));
  await each(w, name('void an invoice, refused'), cells, async (pg) => { await go(pg, `/sales/invoices/${inv['INV-1047']}/void`); return submit(pg, 'Void INV-1047', { reason: 'Billed twice' }); });
}

/**
 * Expenses on the expenses fixture (tests/Support/LarkspurExpenses): a third throwaway app,
 * replayed by tests/browser/helper.php replay-expenses, its servers holding the clock on
 * July 31, 2027, the fixture's last day. The list and its filters, New expense (empty, split,
 * added to, refused, as a copy and at its question), each kind of document's page, the entry
 * an expense posted, and the void. Nothing here is saved, as above.
 */
const EXPENSES_TODAY = '2027-07-31';
const EXPENSES_PREFIX = 'expenses, fixture: ';

async function expensesWorker(w, ids) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const at = (p) => async (pg) => go(pg, p);
  const name = (s) => EXPENSES_PREFIX + s;
  const account = (code) => String(ids.accounts[code]);
  const months = 'from=2027-05-01&to=2027-07-31';
  // A tool and parts on the card: two lines, the second added by its button.
  const split = async (pg, second) => {
    await go(pg, '/expenses/new');
    await submit(pg, 'Add a line', { account: account('2010'), vendor: String(ids.contacts['Keyline Parts Supply']), method: 'card', amount: '418.60', memo: 'Key-leveling tool and parts', 'lines[1][account]': account('1500'), 'lines[1][amount]': '349.00', 'lines[1][memo]': 'Key-leveling tool' });
    return { 'lines[2][account]': account('5010'), 'lines[2][amount]': second, 'lines[2][memo]': 'Key bushings and felts' };
  };

  await signIn(w.page, OWNER);
  await each(w, name('the list, three months'), cells, at(`/expenses?${months}`));
  await each(w, name('the list, a month with a void shown'), cells, at('/expenses?from=2027-05-01&to=2027-05-31&void=1'));
  await each(w, name('the list, an account on any line'), cells, at(`/expenses?${months}&account=${account('5010')}`));
  await each(w, name('the list, nothing found'), cells, at('/expenses?from=2027-08-01&to=2027-08-31'));
  await each(w, name('the list, a date that cannot be read'), cells, at('/expenses?from=soon&to=2027-07-31'));
  await each(w, name('new expense'), cells, at('/expenses/new'));
  await each(w, name('new expense, split, with an amount left to place'), cells, async (pg) => submit(pg, 'Update totals', await split(pg, '')));
  await each(w, name('new expense, split, all placed'), cells, async (pg) => submit(pg, 'Update totals', await split(pg, '69.60')));
  await each(w, name('new expense, a cent short'), cells, async (pg) => submit(pg, 'Record the expense', await split(pg, '69.59')));
  await each(w, name('new expense, everything wrong'), cells, async (pg) => { await go(pg, '/expenses/new'); return submit(pg, 'Record the expense', { date: '2027-06-30', amount: '1.2.3', 'lines[1][account]': account('2100'), 'lines[1][amount]': '0.00' }); });
  await each(w, name('new expense, the question'), cells, async (pg) => submit(pg, 'Record the expense', await split(pg, '69.60')));
  await each(w, name('new expense, a copy'), cells, at('/expenses/new?copy=8'));
  await each(w, name('an expense, refunded in part'), cells, at('/expenses/4'));
  await each(w, name('an expense, void and copied'), cells, at('/expenses/13'));
  await each(w, name('an expense, a copy'), cells, at('/expenses/14'));
  await each(w, name('a vendor refund'), cells, at('/expenses/7'));
  await each(w, name('a sales tax payment'), cells, at('/expenses/21'));
  await each(w, name('the entry of an expense'), cells, async (pg) => {
    await go(pg, '/expenses/4');
    return go(pg, await pg.locator('main .entry-facts a[href*="/journal/entries/"]').first().getAttribute('href'));
  });
  await each(w, name('void an expense in closed books'), cells, at('/expenses/6/void?copy=1'));
  await each(w, name('void an expense, refused'), cells, async (pg) => { await go(pg, '/expenses/6/void'); return submit(pg, 'Void Expense 6', { date: '2027-05-31' }); });
  await each(w, name('void an expense, the question'), cells, async (pg) => { await go(pg, '/expenses/6/void'); return submit(pg, 'Void and copy', { reason: 'Wrong vendor' }); });

  // Receipts: a document's own page shows them; a file that is not what its name says, on the
  // last step of a new expense and on a page; and the question before one is taken off.
  const notAPdf = { name: 'receipt.pdf', mimeType: 'application/pdf', buffer: Buffer.from('Paid, thank you.') };
  await each(w, name('new expense, the question, a receipt refused'), cells, async (pg) => {
    await submit(pg, 'Record the expense', await split(pg, '69.60'));
    return submit(pg, 'Record the expense', { 'receipts[]': notAPdf });
  });
  await each(w, name('an expense, a receipt refused'), cells, async (pg) => { await go(pg, '/expenses/4'); return submit(pg, 'Add the receipt', { file: notAPdf }); });
  await each(w, name('remove a receipt'), cells, at('/expenses/4/receipts/1/remove'));

  // Vendor refunds.
  const refund = (amount) => async (pg) => { await go(pg, '/expenses/refunds/new?expense=20'); return submit(pg, 'Record the refund', { amount, 'lines[1][account]': account('5010'), 'lines[1][amount]': amount }); };
  await each(w, name('record a refund'), cells, at('/expenses/refunds/new?expense=20'));
  await each(w, name('record a refund, over the expense'), cells, refund('500.00'));
  await each(w, name('record a refund, the question'), cells, refund('25.00'));

  // Transfers, "Pay this card" and the card.
  const card = account('2010');
  const transfer = (to) => async (pg) => { await go(pg, '/expenses/transfers/new'); return submit(pg, 'Record the transfer', { from: account('1010'), to: account(to), amount: '100.00', memo: 'To savings' }); };
  await each(w, name('transfers'), cells, at('/expenses/transfers'));
  await each(w, name('transfers, a date that cannot be read'), cells, at('/expenses/transfers?from=soon'));
  await each(w, name('new transfer'), cells, at('/expenses/transfers/new'));
  await each(w, name('new transfer, to itself'), cells, transfer('1010'));
  await each(w, name('new transfer, the question'), cells, transfer('1020'));
  await each(w, name('pay this card'), cells, at(`/expenses/transfers/new?card=${card}`));
  await each(w, name('a transfer'), cells, at('/expenses/transfers/4'));
  await each(w, name('void a transfer'), cells, at('/expenses/transfers/4/void'));
  await each(w, name('void a transfer, the question'), cells, async (pg) => { await go(pg, '/expenses/transfers/4/void'); return submit(pg, 'Void Transfer 4', { reason: 'Entered twice' }); });
  await each(w, name('a card'), cells, at(`/accounts/${card}/card?${months}`));

  // Sales tax: a payment, and the summary that names one.
  const payment = (over) => async (pg) => { await go(pg, '/sales/tax/payments/new'); return submit(pg, 'Record the payment', { account: account('1010'), tax_paid_over: over, 'lines[1][account]': account('7010'), 'lines[1][amount]': '1.65' }); };
  await each(w, name('record a sales tax payment'), cells, at('/sales/tax/payments/new'));
  await each(w, name('record a sales tax payment, over what is held'), cells, payment('900.00'));
  await each(w, name('record a sales tax payment, the question'), cells, payment(''));
  await each(w, name('sales tax, with a payment'), cells, at('/sales/tax?from=2027-04-01&to=2027-07-31'));

  // Vendors, a vendor's page and its contact form, the year totals, and Home with the card's tile.
  const keyline = String(ids.contacts['Keyline Parts Supply']);
  await each(w, name('vendors'), cells, at('/expenses/vendors'));
  await each(w, name('a vendor'), cells, at(`/expenses/vendors/${keyline}?${months}`));
  await each(w, name('a vendor, with a void document'), cells, at(`/expenses/vendors/${ids.contacts['Corliss Fuel and Auto']}`));
  await each(w, name('a vendor, nothing in the dates'), cells, at(`/expenses/vendors/${keyline}?from=2027-08-01&to=2027-08-31`));
  await each(w, name('a vendor, a date that cannot be read'), cells, at(`/expenses/vendors/${keyline}?from=soon`));
  await each(w, name('a vendor, its contact form'), cells, at(`/contacts/${keyline}`));
  await each(w, name('a vendor, its contact form refused'), cells, async (pg) => { await go(pg, `/contacts/${keyline}`); return submit(pg, 'Save', { name: '' }); });
  await each(w, name('add a vendor'), cells, at('/contacts/new?vendor=1'));
  await each(w, name('year totals'), cells, at('/expenses/totals'));
  await each(w, name('year totals, a year with nothing'), cells, at('/expenses/totals?year=2026'));
  await each(w, name('year totals, a year that cannot be read'), cells, at('/expenses/totals?year=soon'));
  await each(w, name('home'), cells, at('/'));
}

/**
 * Bills on the bills fixture (tests/Support/LarkspurBills): a fifth throwaway app, replayed by
 * tests/browser/helper.php replay-bills, its servers holding the clock on November 22, 2027,
 * the fixture's last day, with the books closed through October. The list and its filters, New
 * bill (empty, refused, with a number the vendor used, in closed books, at its question and as
 * a copy), a bill in each state it can be in there, its void, its settings, the carried-in
 * bills, and the terms on a vendor's form. Then the pages that pay and credit bills: the form
 * for one payment, the run's and what it recorded, the credit's, the form that uses a credit
 * and the refund's, each empty, refused and at its question; a payment, a credit and a refund
 * in each state they can be in there; and their voids. Then what bills change elsewhere: what
 * you owe, a vendor's page, Home, the lists that count what was paid, the notice of an open
 * bill, and the bank's three lines that wait (helper.php). Nothing here is saved, as above.
 */
const BILLS_TODAY = '2027-11-22';
const BILLS_PREFIX = 'bills, fixture: ';

async function billsWorker(w, ids) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const at = (p) => async (pg) => go(pg, p);
  const name = (s) => BILLS_PREFIX + s;
  const account = (code) => String(ids.accounts[code]);
  const keyline = String(ids.contacts['Keyline Parts Supply']);
  const bill = (button, fields) => async (pg) => {
    await go(pg, `/expenses/bills/new?vendor=${keyline}`);
    return submit(pg, button, { number: 'K-30900', amount: '96.25', date: '2027-11-20', 'lines[1][account]': account('5010'), 'lines[1][amount]': '96.25', 'lines[1][memo]': 'Key bushings', ...fields });
  };
  const voids = (id, button, fields) => async (pg) => { await go(pg, `/expenses/bills/${id}/void`); return submit(pg, button, fields); };

  await signIn(w.page, OWNER);
  await each(w, name('the list'), cells, at('/expenses/bills'));
  await each(w, name('the list, voids shown'), cells, at('/expenses/bills?void=1'));
  await each(w, name('the list, nothing found'), cells, at('/expenses/bills?status=overdue'));
  await each(w, name('the list, a date that cannot be read'), cells, at('/expenses/bills?from=soon'));
  await each(w, name('new bill'), cells, at('/expenses/bills/new'));
  await each(w, name('new bill, a tool on a second line'), cells, async (pg) => { await bill('Add a line', { amount: '312.40', 'lines[1][amount]': '187.40' })(pg); return submit(pg, 'Update totals', { 'lines[2][account]': account('1500'), 'lines[2][amount]': '125.00', 'lines[2][memo]': 'String-winding tool' }); });
  await each(w, name('new bill, everything wrong'), cells, bill('Record the bill', { vendor: '', date: '2027-10-30', due: '2027-10-01', amount: '1.2.3', 'lines[1][account]': '', 'lines[1][amount]': '0.00' }));
  await each(w, name('new bill, a number the vendor used'), cells, bill('Record the bill', { number: 'K-30418' }));
  await each(w, name('new bill, the question'), cells, bill('Record the bill', {}));
  await each(w, name('new bill, a copy'), cells, at('/expenses/bills/new?copy=6'));
  await each(w, name('a bill, open'), cells, at('/expenses/bills/9'));
  await each(w, name('a bill, paid by a credit and a payment'), cells, at('/expenses/bills/3'));
  await each(w, name('a bill, void'), cells, at('/expenses/bills/6'));
  await each(w, name('a bill, carried in'), cells, at('/expenses/bills/1'));
  await each(w, name('void a bill'), cells, at('/expenses/bills/9/void?copy=1'));
  await each(w, name('void a bill, refused'), cells, voids(9, 'Void Bill 9', { date: '2027-10-31' }));
  await each(w, name('void a bill, the question'), cells, voids(9, 'Void and copy', { reason: 'Wrong vendor' }));
  await each(w, name('settings, bills'), cells, at('/settings/bills'));
  await each(w, name('carried-in bills'), cells, at('/settings/bills/carried-in'));
  await each(w, name('carried-in bills, refused'), cells, async (pg) => { await go(pg, '/settings/bills/carried-in'); return submit(pg, 'Add the bill', { date: '2027-10-02', amount: 'x' }); });
  await each(w, name('a vendor\'s payment terms'), cells, at(`/contacts/${keyline}`));

  // Paying and crediting. Bill 9 is Brightwater Mutual's and Bill 10 Keyline's, both owed whole; Vendor credit 3 is Keyline's and unused.
  const form = (url, button, fields) => async (pg) => { await go(pg, url); return submit(pg, button, fields); };
  const pay = '/expenses/bills/payments/new?bill=10';
  const run = '/expenses/bills/payments/run';
  const credit = '/expenses/bills/credits/new?bill=10';
  const credited = { number: 'KC-0620', amount: '10.00', 'lines[1][account]': account('5010'), 'lines[1][amount]': '10.00', 'lines[1][memo]': 'One sent back' };
  const use = `/expenses/bills/credits/use?vendor=${keyline}`;
  const refund = `/expenses/bills/credit-refunds/new?vendor=${keyline}`;
  await each(w, name('pay a bill'), cells, at('/expenses/bills/payments/new'));
  await each(w, name('pay a bill, its amount filled'), cells, at(pay));
  await each(w, name('pay a bill, more than it is owed'), cells, form(pay, 'Record the payment', { amount: '120.00' }));
  await each(w, name('pay a bill, everything wrong'), cells, form(pay, 'Record the payment', { date: '2027-10-30', amount: '1.2.3', account: '', method: '', 'apply[10]': 'x' }));
  await each(w, name('pay a bill, the question'), cells, async (pg) => { await form(pay, 'Update totals', { amount: '120.00' })(pg); return submit(pg, 'Record the payment', { keep: true }); });
  await each(w, name('pay a bill, a copy'), cells, at('/expenses/bills/payments/new?copy=6'));
  await each(w, name('pay several bills'), cells, at(run));
  await each(w, name('pay several bills, two ticked'), cells, form(run, 'Update totals', { 'pay[9]': true, 'pay[10]': true }));
  await each(w, name('pay several bills, none ticked'), cells, form(run, 'Record the payments', { account: account('1010') }));
  await each(w, name('pay several bills, the question'), cells, form(run, 'Record the payments', { account: account('1010'), method: 'check', 'pay[9]': true, 'pay[10]': true }));
  await each(w, name('pay several bills, a check number twice'), cells, async (pg) => {
    await form(run, 'Record the payments', { account: account('1010'), method: 'check', 'pay[9]': true, 'pay[10]': true })(pg);
    return submit(pg, 'Record 2 payments', { [`check[${keyline}]`]: '1208' });
  });
  await each(w, name('pay several bills, recorded'), cells, at(`${run}s/${ids.run}`));
  await each(w, name('a payment, with a rest used later'), cells, at('/expenses/bills/payments/4'));
  await each(w, name('a payment, void and copied'), cells, at('/expenses/bills/payments/6'));
  await each(w, name('a payment, a copy'), cells, at('/expenses/bills/payments/7'));
  await each(w, name('a payment, matched at the bank'), cells, at('/expenses/bills/payments/8'));
  await each(w, name('a vendor credit'), cells, at('/expenses/bills/credits/new'));
  await each(w, name('a vendor credit, for a bill'), cells, at(credit));
  await each(w, name('a vendor credit, everything wrong'), cells, form(credit, 'Record the credit', { ...credited, date: '2027-10-30', amount: '500.00', 'lines[1][account]': '' }));
  await each(w, name('a vendor credit, the question'), cells, form(credit, 'Record the credit', credited));
  await each(w, name('a credit, unused'), cells, at('/expenses/bills/credits/3'));
  await each(w, name('a credit, applied'), cells, at('/expenses/bills/credits/1'));
  await each(w, name('a credit, paid back'), cells, at('/expenses/bills/credits/2'));
  await each(w, name('use a credit'), cells, at(use));
  await each(w, name('use a credit, no vendor chosen'), cells, at('/expenses/bills/credits/use'));
  await each(w, name('use a credit, more than is held'), cells, form(use, 'Use the credit', { 'apply[10]': '96.26' }));
  await each(w, name('take a credit off a bill'), cells, at('/expenses/bills/uses/1/take-off'));
  await each(w, name('take a credit off a bill, refused'), cells, form('/expenses/bills/uses/1/take-off', 'Take it off', { date: '2027-10-30' }));
  await each(w, name('a vendor pays a credit back'), cells, at(refund));
  await each(w, name('a vendor pays a credit back, more than is held'), cells, form(refund, 'Record the refund', { amount: '96.26' }));
  await each(w, name('a vendor pays a credit back, the question'), cells, form(refund, 'Record the refund', { account: account('1010'), method: 'check', reference: '4471' }));
  await each(w, name('a refund of a credit'), cells, at('/expenses/bills/credit-refunds/1'));
  await each(w, name('void a payment'), cells, at('/expenses/bills/payments/7/void?copy=1'));
  await each(w, name('void a payment, refused'), cells, form('/expenses/bills/payments/8/void', 'Void Bill payment 8', { reason: 'Wrong' }));
  await each(w, name('void a payment, the question'), cells, form('/expenses/bills/payments/7/void', 'Void and copy', { reason: 'Wrong account' }));
  await each(w, name('void a credit, the question'), cells, form('/expenses/bills/credits/3/void', 'Void Vendor credit 3', { reason: 'Entered twice' }));
  await each(w, name('void a refund of a credit, the question'), cells, form('/expenses/bills/credit-refunds/1/void', 'Void Credit refund 1', { reason: 'Entered twice' }));

  // What bills change elsewhere. Of the lines that wait at the bank, one may pay Bill 10, one may pay Vendor credit 3 back, and one returns a payment.
  const line = (words) => `/bank/lines/${ids.bankLines[words]}`;
  const [paid, back, returned] = [`${line('KEYLINE PARTS SUPPLY 1122')}/record/bill_payment`, `${line('KEYLINE PARTS SUPPLY REFUND')}/record/vendor_credit_refund`, `${line('RETURNED ITEM')}/returned`];
  await each(w, name('what you owe'), cells, at('/expenses/owed'));
  await each(w, name('what you owe, a day when some was late'), cells, at('/expenses/owed?date=2027-10-31'));
  await each(w, name('what you owe, nothing owed'), cells, at('/expenses/owed?date=2027-09-30'));
  await each(w, name('what you owe, a date that cannot be read'), cells, at('/expenses/owed?date=soon'));
  await each(w, name('a vendor'), cells, at(`/expenses/vendors/${keyline}`));
  await each(w, name('a vendor, voids shown'), cells, at(`/expenses/vendors/${ids.contacts['Pellbrook Hosting']}?void=1`));
  await each(w, name('the vendors'), cells, at('/expenses/vendors'));
  await each(w, name('home'), cells, at('/'));
  await each(w, name('money out'), cells, at('/expenses?from=2027-10-01&to=2027-11-30'));
  await each(w, name('year totals'), cells, at('/expenses/totals'));
  await each(w, name('owed by contact'), cells, at('/reports/by-contact'));
  await each(w, name('close the year'), cells, at('/close/year/2027'));
  await each(w, name('a new expense, a bill is open'), cells, at(`/expenses/new?vendor=${keyline}`));
  await each(w, name('a new expense, a bill is open, the question'), cells, form(`/expenses/new?vendor=${keyline}`, 'Record the expense', { account: account('1010'), method: 'other', amount: '12.00', 'lines[1][amount]': '12.00' }));
  await each(w, name('bank lines to match, a bill is open'), cells, at(`/bank/accounts/${account('1010')}`));
  await each(w, name('match by hand, a bill is open'), cells, at(`/bank/accounts/${account('1010')}/match?line=${ids.bankLines['KEYLINE PARTS SUPPLY 1122']}`));
  await each(w, name('an expense from the bank, a bill is open, the question'), cells, form(`${line('KEYLINE PARTS SUPPLY 1122')}/record/expense`, 'Record and match', { 'lines[1][account]': account('5010') }));
  await each(w, name('a bill payment from the bank'), cells, at(paid));
  await each(w, name('a bill payment from the bank, refused'), cells, form(paid, 'Record and match', { date: '2027-11-23', 'apply[10]': '1.00' }));
  await each(w, name('a bill payment from the bank, the question'), cells, form(paid, 'Record and match', {}));
  await each(w, name('a credit refunded from the bank'), cells, at(back));
  await each(w, name('a credit refunded from the bank, refused'), cells, form(back, 'Record and match', { date: '2027-11-23' }));
  await each(w, name('a credit refunded from the bank, the question'), cells, form(back, 'Record and match', {}));
  await each(w, name('a bill payment returned'), cells, at(returned));
  await each(w, name('a bill payment returned, none chosen'), cells, form(returned, 'Continue', {}));
  await each(w, name('a bill payment returned, the question'), cells, form(returned, 'Continue', { payment: '7' }));
  await each(w, name('a vendor not retired'), cells, async (pg) => { await go(pg, `/contacts/${keyline}`); return submit(pg, 'Retire Keyline Parts Supply', {}); });
}

/**
 * Recurring on the recurring documents fixture (tests/Support/LarkspurRecurring): a sixth
 * throwaway app, replayed by tests/browser/helper.php replay-recurring to the morning of
 * January 31, 2028, its servers holding the clock on that day, with the books closed through
 * 2027. What is due, with every kind of line it can have; the page that makes a bill and an
 * expense (filled in, refused and at its question), the skip and "This is the one"; the list of
 * schedules; a new schedule of each kind, empty, refused and filled from a document; a
 * schedule in each state, its change and its retiring; what a document made from one says; and
 * what Home, Sales, Expenses and the year close say of them. Then a journal entry with a date in
 * "Reverse on": its draft, the question, the two entries, and refused.
 * Nothing here is saved, as above, but for the refused entry's draft, one for each look (the last state).
 */
const RECURRING_TODAY = '2028-01-31';
const RECURRING_PREFIX = 'recurring, fixture: ';

async function recurringWorker(w, ids) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const at = (p) => async (pg) => go(pg, p);
  const name = (s) => RECURRING_PREFIX + s;
  const schedule = (called, rest = '') => `/recurring/schedules/${ids.schedules[called]}${rest}`;
  const form = (url, button, fields) => async (pg) => { await go(pg, url); return submit(pg, button, fields); };
  const last = (list) => list[list.length - 1];
  // A page a schedule's own page leads to: the entry or the draft one of its dates became.
  const from = (called, part) => async (pg) => { await go(pg, schedule(called)); return go(pg, await pg.locator(`main a[href*="${part}"]`).first().getAttribute('href')); };

  await signIn(w.page, OWNER);
  await each(w, name('what is due'), cells, at('/recurring'));
  await each(w, name('what is due, a date that is not open'), cells, at(schedule('Rent', '/2028-01-01/2/skip')));
  await each(w, name('make a bill'), cells, at(schedule('Heating', '/2028-01-30/1/make')));
  await each(w, name('make a bill, no amount'), cells, form(schedule('Heating', '/2028-01-30/1/make'), 'Record the bill', {}));
  await each(w, name('make a bill, the question'), cells, form(schedule('Heating', '/2028-01-30/1/make'), 'Record the bill', { amount: '61.40' }));
  await each(w, name('make a bill, its date in closed books'), cells, at(schedule('Storage', '/2027-12-20/1/make')));
  await each(w, name('make an expense'), cells, at(schedule("Owner's draw", '/2028-01-28/1/make')));
  await each(w, name('make an expense, no amount'), cells, form(schedule("Owner's draw", '/2028-01-28/1/make'), 'Record the expense', {}));
  await each(w, name('make an expense, the question'), cells, form(schedule("Owner's draw", '/2028-01-28/1/make'), 'Record the expense', { amount: '150.00' }));
  await each(w, name('skip'), cells, at(schedule('Hosting', '/2028-01-29/1/skip')));
  await each(w, name('skip, a reason too long'), cells, async (pg) => { await go(pg, schedule('Hosting', '/2028-01-29/1/skip')); await pg.locator('main [name="reason"]').evaluate((el) => el.removeAttribute('maxlength')); return submit(pg, 'Skip', { reason: 'x'.repeat(501) }); });
  await each(w, name('this is the one'), cells, at(schedule('Window cleaning', `/2028-01-29/1/link/${last(ids.expenses)}`)));
  await each(w, name('the schedules'), cells, at('/recurring/schedules'));
  await each(w, name('the schedules, retired shown'), cells, at('/recurring/schedules?retired=1'));
  await each(w, name('which kind of schedule'), cells, at('/recurring/schedules/new'));
  for (const kind of ['bill', 'expense', 'invoice', 'journal']) {
    await each(w, name(`new schedule, ${kind}`), cells, at(`/recurring/schedules/new/${kind}`));
    await each(w, name(`new schedule, ${kind}, refused`), cells, async (pg) => { await go(pg, `/recurring/schedules/new/${kind}`); if (kind !== 'journal') await submit(pg, 'Add a line'); return submit(pg, 'Save the schedule', { every: '0', first_date: '', last_date: '2028-01-01', times: '3' }); });
  }
  await each(w, name('repeat a bill'), cells, at(`/recurring/schedules/new/bill?from=${last(ids.bills)}`));
  await each(w, name('repeat an expense'), cells, at(`/recurring/schedules/new/expense?from=${last(ids.expenses)}`));
  await each(w, name('repeat an invoice'), cells, at(`/recurring/schedules/new/invoice?from=${last(Object.values(ids.invoices))}`));
  for (const called of ['Rent', 'Hosting', 'Insurance used', 'Monthly tuning', "Owner's draw", 'Weekly tuning', 'Old storage']) await each(w, name(`a schedule, ${called.toLowerCase()}`), cells, at(schedule(called)));
  await each(w, name('change a schedule'), cells, at(schedule('Hosting', '/change')));
  await each(w, name('change a schedule, refused'), cells, form(schedule('Rent', '/change'), 'Save the change', { name: '', first_date: '2027-12-02' }));
  await each(w, name('retire a schedule'), cells, at(schedule('Hosting', '/retire')));
  await each(w, name('a bill made from a schedule'), cells, at(`/expenses/bills/${last(ids.bills)}`));
  await each(w, name('void a bill made from a schedule'), cells, at(`/expenses/bills/${last(ids.bills)}/void`));
  await each(w, name('an invoice made from a schedule'), cells, at(`/sales/invoices/${last(Object.values(ids.invoices))}`));
  await each(w, name('void an invoice made from a schedule'), cells, at(`/sales/invoices/${last(Object.values(ids.invoices))}/void`));
  await each(w, name('an invoice draft made from a schedule'), cells, from('Weekly tuning', '/sales/drafts/'));
  await each(w, name('a journal draft made from a schedule'), cells, from('Supplies used', '/journal/drafts/'));
  await each(w, name('an entry made from a schedule'), cells, from('Insurance used', '/journal/entries/'));
  await each(w, name('home'), cells, at('/'));
  await each(w, name('invoices, one is due'), cells, at('/sales'));
  await each(w, name('expenses, some are due'), cells, at('/expenses'));
  await each(w, name('bills, some are due'), cells, at('/expenses/bills'));
  await each(w, name('the year close, one date still due'), cells, at('/close/year/2027'));
  await each(w, name('the year close, drafts made from schedules'), cells, at('/close/year/2028'));
  const [right, wrong] = ids.reverseOn;
  await each(w, name('a journal draft with reverse on'), cells, at(`/journal/drafts/${right}`));
  await each(w, name('a journal draft with reverse on, the question'), cells, at(`/journal/drafts/${right}/post`));
  await each(w, name('a journal draft with reverse on, the question refused'), cells, at(`/journal/drafts/${wrong}/post`));
  await each(w, name('an entry posted with its reversal'), cells, at(`/journal/entries/${ids.together[0]}`));
  await each(w, name('the reversal posted with its entry'), cells, at(`/journal/entries/${ids.together[1]}`));
  await each(w, name('repeat an entry'), cells, at(`/recurring/schedules/new/journal?from=${ids.together[0]}`));
  await each(w, name('a journal entry with reverse on, refused'), cells, async (pg) => {
    await go(pg, '/journal/new');
    await fillLines(pg, ['25.00', '-25.00']);
    return submit(pg, 'Post', { date: '2027-12-30', reverse_on: '2027-12-31', memo: 'Both dates in closed books' });
  });
}

/**
 * Estimates on the estimates fixture (tests/Support/LarkspurEstimates): a seventh throwaway app,
 * replayed by tests/browser/helper.php replay-estimates to March 31, 2028, its servers holding the
 * clock on that day, with the books closed through February. The list; an estimate in each state,
 * its answer and its question; choosing the lines for an invoice, with a line on a draft already,
 * every line taken, and refused; the invoice drafts copied from an estimate, one of them to a
 * contact who is not a customer yet; a customer's page and the contacts beside them; and the
 * search over all of these books: what it finds, nothing, and what it refuses. Last the history:
 * its list, narrowed, empty and refused, and changes opened; a contact's lines in pages; and the
 * check of stored documents and files when nothing is wrong, one thing is and several are.
 * Nothing here is saved, as above, but the results of that check.
 */
const ESTIMATES_TODAY = '2028-03-31';
const ESTIMATES_PREFIX = 'estimates, fixture: ';

async function estimatesWorker(w, ids, estimatesApp, sync) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const at = (p) => async (pg) => go(pg, p);
  const name = (s) => ESTIMATES_PREFIX + s;
  const estimate = (number, rest = '') => `/sales/estimates/${ids.estimates[number]}${rest}`;
  const [family, hall] = ids.invoiceDrafts.slice(-2);
  const westbrook = ids.estimateDrafts[ids.estimateDrafts.length - 1];

  await signIn(w.page, OWNER);
  await each(w, name('the estimates'), cells, at('/sales/estimates'));
  for (const [number, state] of [['EST-0001', 'replaced'], ['EST-0002', 'all invoiced'], ['EST-0003', 'declined'], ['EST-0004', 'past its last day'], ['EST-0006', 'withdrawn'], ['EST-0007', 'part invoiced'], ['EST-0008', 'not a customer']]) await each(w, name(`an estimate, ${state}`), cells, at(estimate(number)));
  await each(w, name('record an answer'), cells, at(estimate('EST-0004', '/answer')));
  await each(w, name('record an answer, refused'), cells, async (pg) => { await go(pg, estimate('EST-0004', '/answer')); return submit(pg, 'Record the answer', { date: '2028-02-01' }); });
  await each(w, name('an estimate draft'), cells, at(`/sales/estimates/drafts/${westbrook}`));
  await each(w, name('an estimate draft, the question refused'), cells, at(`/sales/estimates/drafts/${westbrook}/issue`));
  await each(w, name('choose the lines'), cells, at(estimate('EST-0004', '/invoice')));
  await each(w, name('choose the lines, one is on a draft'), cells, at(estimate('EST-0007', '/invoice')));
  await each(w, name('choose the lines, every line is invoiced'), cells, at(estimate('EST-0002', '/invoice')));
  await each(w, name('choose the lines, none chosen'), cells, async (pg) => { await go(pg, estimate('EST-0002', '/invoice')); return submit(pg, 'Make the invoice draft'); });
  await each(w, name('choose the lines, taken already'), cells, async (pg) => { await go(pg, estimate('EST-0002', '/invoice')); await pg.locator('#ch-2').check({ force: true }); return submit(pg, 'Make the invoice draft'); });
  await each(w, name('an invoice draft from an estimate'), cells, at(`/sales/drafts/${family}`));
  await each(w, name('an invoice draft from an estimate, the question'), cells, at(`/sales/drafts/${family}/issue`));
  await each(w, name('an invoice draft to someone not a customer'), cells, at(`/sales/drafts/${hall}`));
  await each(w, name('an invoice draft to someone not a customer, the question'), cells, at(`/sales/drafts/${hall}/issue`));
  await each(w, name('a customer with estimates'), cells, at(`/sales/customers/${ids.contacts['Pinecrest Senior Living']}`));
  await each(w, name('contacts, some of neither kind'), cells, at('/contacts'));

  const search = (typed, rest = '') => at(`/search?q=${encodeURIComponent(typed)}${rest}`);
  await each(w, name('search, nothing typed'), cells, at('/search'));
  await each(w, name('search, an amount'), cells, search('178.84'));
  await each(w, name('search, a name, with its contact'), cells, search('fennimore'));
  await each(w, name('search, a name between two dates'), cells, search('lindqvist', '&from=2027-01-01&to=2028-03-31'));
  await each(w, name('search, page 1 of 2'), cells, search('850'));
  await each(w, name('search, page 2 of 2'), cells, search('850', '&page=2'));
  await each(w, name('search, estimates in every state'), cells, search('EST-'));
  await each(w, name('search, nothing found'), cells, search('412.00'));
  await each(w, name('search, "From" after "To"'), cells, search('lindqvist', '&from=2028-03-31&to=2027-01-01'));
  await each(w, name('search, too long a text'), cells, search('piano '.repeat(40)));

  const march = '/settings/history?what=invoices&from=2028-03-01&to=2028-03-31';
  const change = (list, text) => async (pg) => { await go(pg, list); return go(pg, new URL(await pg.locator('.history-table a', { hasText: text }).first().getAttribute('href'), pg.url()).pathname); };
  await each(w, name('history, the newest'), cells, at('/settings/history'));
  await each(w, name('history, page 2'), cells, at('/settings/history?page=2'));
  await each(w, name('history, one kind in March'), cells, at(march));
  await each(w, name('history, nothing in these dates'), cells, at('/settings/history?what=checks&from=2028-01-01&to=2028-01-31'));
  await each(w, name('history, "From" after "To"'), cells, at('/settings/history?from=2028-03-31&to=2028-03-01'));
  await each(w, name('a change, what was recorded and what with it'), cells, change(march, 'INV-1065 issued'));
  await each(w, name('a change, before and after'), cells, change(march, 'made from EST-0005 changed'));

  const lines = (rest = '') => at(`/contacts/${ids.contacts['Cedar Lane Properties']}${rest}`);
  await each(w, name('a contact, page 1 of 2 of its lines'), cells, lines());
  await each(w, name('a contact, page 2 of 2 of its lines'), cells, lines('?page=2'));

  // The checks: every stored file is whole; then, as the last thing here, some are not, in this app's own throwaway folder.
  const check = async (damage) => {
    await sync();
    if (w.index === 0) {
      damage();
      await go(w.page, '/settings/about');
      await submit(w.page, 'Check stored documents and files');
    }
    await sync();
  };
  const stored = (folder) => fs.readdirSync(path.join(estimatesApp.data, folder)).filter((file) => /^[0-9a-f]{64}$/.test(file)).sort().map((file) => path.join(estimatesApp.data, folder, file));
  await check(() => {});
  await each(w, name('about, the documents checked and the ledger not yet'), cells, at('/settings/about'));
  await check(() => { fs.appendFileSync(stored('documents')[0], 'x'); });
  await each(w, name('about, one problem found'), cells, at('/settings/about'));
  await check(() => { fs.unlinkSync(stored('documents')[1]); fs.writeFileSync(stored('receipts')[0], 'x'); });
  await each(w, name('about, several problems found'), cells, at('/settings/about'));
  await each(w, name('a change, the check that found them'), cells, change('/settings/history?what=checks', 'problems found'));
}

/**
 * Bank on the bank fixture (tests/Support/LarkspurBank): a fourth throwaway app, its servers
 * holding the clock on September 1, 2027, the day the fixture's August statements were agreed.
 * tests/browser/helper.php replay-bank takes it through six stages, the workers waiting for
 * each other between them: no account started; August's files in, with lines still to match;
 * every account reconciled; one line typed after that, so that a file can hold all five
 * groups of the check page; lines for each thing that can be suggested beside one, with rules; and
 * deposits and statements in each state their pages can be in.
 * Nothing is imported here, but three things are kept as a person goes: what each worker records
 * from a line of its own, taken off again before the next look (the last state);
 * the card's and the checking account's number once its question is answered (so that question is
 * looked at first), and a file that waits, which goes with the data folder.
 */
const BANK_TODAY = '2027-09-01';
const BANK_PREFIX = 'bank, fixture: ';

async function bankWorker(w, bankApp, sync) {
  const cells = CELLS.filter((_, i) => i % WORKERS === w.index);
  const at = (p) => async (pg) => go(pg, p);
  const name = (s) => BANK_PREFIX + s;
  let ids = null;
  const stage = async (which) => {
    await sync();
    if (w.index === 0) bankApp.ids = JSON.parse(App.helper(bankApp.env, ['replay-bank', which], { ANVIL_BROWSER_PASSWORD: OWNER.password }));
    await sync();
    ids = bankApp.ids;
  };
  const account = (code) => String(ids.accounts[code]);
  const fixture = (file) => path.join(App.REPO, 'tests', 'Support', 'LarkspurBank', 'files', file);
  const csv = (file, lines) => ({ name: file, mimeType: 'text/csv', buffer: Buffer.from(['Date,Description,Check No.,Amount,Balance', ...lines, ''].join('\n')) });
  // A file chosen for an account: the first page that asks something of it, or the check page.
  const choose = async (pg, code, file) => {
    await go(pg, `/bank/import?account=${account(code)}`);
    return submit(pg, 'Read the file', { file: typeof file === 'string' ? fixture(file) : file });
  };
  const asks = (pg, heading) => pg.locator('main h1', { hasText: heading }).count();
  // As far as the check page, answering as the fixture does (the account's number once, below).
  const checkPage = async (pg, code, file) => {
    let status = await choose(pg, code, file);
    if (await asks(pg, 'Is this the account')) status = await submit(pg, 'Yes, this is');
    if (await asks(pg, 'Which column is which')) status = await submit(pg, 'These are right');
    return status;
  };

  await stage('none');
  await signIn(w.page, OWNER);
  await each(w, name('no account started'), cells, at('/bank'));
  await each(w, name('import, no account started'), cells, at('/bank/import'));
  await each(w, name('type a line, no account started'), cells, at('/bank/lines/new'));
  await each(w, name('imports, none yet'), cells, at('/bank/imports'));
  await each(w, name('rules, none yet'), cells, at('/bank/rules'));
  const start = async (pg, code, button, fields = {}) => { await go(pg, `/bank/accounts/${account(code)}/start`); return submit(pg, button, { date: '2027-07-31', ...fields }); };
  // Check 1205 of July, not at the bank yet: of the lines listed on July 31.
  const outstanding = async (pg, button, bank) => {
    await start(pg, '1010', 'Update the sums');
    await pg.locator('main tr', { hasText: 'check 1205' }).locator('input[name="out[]"]').check();
    return submit(pg, button, { bank });
  };
  await each(w, name('start an account'), cells, at(`/bank/accounts/${account('1010')}/start`));
  await each(w, name('start an account, an item outstanding'), cells, async (pg) => outstanding(pg, 'Update the sums', '5747.65'));
  await each(w, name('start an account, a cent off'), cells, async (pg) => outstanding(pg, 'Start 1010', '5747.64'));
  await each(w, name('start an account, an old item'), cells, async (pg) => start(pg, '1010', 'Add an old item'));
  await each(w, name('start an account, an old item refused'), cells, async (pg) => { await start(pg, '1010', 'Add an old item'); return submit(pg, 'Start 1010', { bank: '', 'old[0][number]': '988' }); });
  await each(w, name('start a card'), cells, at(`/bank/accounts/${account('2010')}/start`));

  await each(w, name('deposits, no start yet'), cells, at('/bank/deposits'));
  await each(w, name('nothing waits to be paid in'), cells, at('/bank/undeposited'));
  await each(w, name('new deposit, no payment waits'), cells, at('/bank/deposits/new'));
  await each(w, name('home, no account started'), cells, at('/'));

  await stage('imported');
  const agree = (code, closing, more = '') => `/bank/accounts/${account(code)}/reconcile?end=2027-08-31&closing=${closing}${more}`;
  await each(w, name('reconcile, the first statement'), cells, at(`/bank/accounts/${account('1010')}/reconcile`));
  await each(w, name('reconcile a card'), cells, at(`/bank/accounts/${account('2010')}/reconcile`));
  await each(w, name('reconcile, refused'), cells, at(`/bank/accounts/${account('1010')}/reconcile?end=2027-07-31&closing=lots`));
  await each(w, name('reconcile, lines to match'), cells, at(agree('1010', '3746.71')));
  await each(w, name('reconcile, lines to match and the sum off'), cells, at(agree('1010', '3739.21')));
  await each(w, name('home, lines to match'), cells, at('/'));
  await each(w, name('close the books, nothing reconciled'), cells, at('/close'));
  await each(w, name('the accounts, lines to match'), cells, at('/bank'));
  await each(w, name('an account, to match'), cells, at(`/bank/accounts/${account('1010')}`));
  const matchOf = (type) => ids.matches.find((m) => m.document_type === type) || ids.matches.find((m) => m.made === type);
  const expense = () => matchOf('expense').document_id;
  await each(w, name('an expense, its bank line'), cells, at(`/expenses/${expense()}`));
  await each(w, name('void an expense, matched at the bank'), cells, async (pg) => { await go(pg, `/expenses/${expense()}/void`); return submit(pg, 'Void Expense', { reason: 'Entered twice' }); });
  await each(w, name('a match, recorded from its line'), cells, at(`/bank/matches/${matchOf('expense').id}`));
  await each(w, name('take a match off, made with what it recorded'), cells, at(`/bank/matches/${matchOf('expense').id}/take-off`));
  await each(w, name('take a match off, no reason'), cells, async (pg) => { await go(pg, `/bank/matches/${matchOf('expense').id}/take-off`); return submit(pg, 'Take the match off'); });
  await each(w, name('take a match off'), cells, at(`/bank/matches/${matchOf('matched').id}/take-off`));
  await each(w, name('an account, matched'), cells, at(`/bank/accounts/${account('1010')}/matched`));
  await each(w, name('an account, all lines'), cells, at(`/bank/accounts/${account('1010')}/lines`));
  await each(w, name('an account, all lines, a date that cannot be read'), cells, at(`/bank/accounts/${account('1010')}/lines?from=soon`));
  await each(w, name('an account, no line yet'), cells, at(`/bank/accounts/${account('1020')}`));
  await each(w, name('a bank start'), cells, at('/bank/starts/1'));
  await each(w, name('take a start off'), cells, at('/bank/starts/2/take-off'));
  await each(w, name('take a start off, refused'), cells, at('/bank/starts/1/take-off'));
  await each(w, name('imports'), cells, at('/bank/imports'));
  await each(w, name('an import'), cells, at('/bank/imports/2'));
  await each(w, name('take an import off'), cells, at('/bank/imports/2/take-off'));
  await each(w, name('take an import off, no reason'), cells, async (pg) => { await go(pg, '/bank/imports/2/take-off'); return submit(pg, 'Take these 5 lines off'); });
  await each(w, name('take an import off, refused'), cells, at('/bank/imports/1/take-off'));
  await each(w, name('type a line'), cells, at(`/bank/lines/new?account=${account('1020')}`));
  await each(w, name('type a line, refused'), cells, async (pg) => { await go(pg, '/bank/lines/new'); return submit(pg, 'Add the line', { account: account('1020'), date: '2027-07-30', amount: '-1.15' }); });
  await each(w, name('type a line, a second one alike'), cells, async (pg) => { await go(pg, '/bank/lines/new'); return submit(pg, 'Add the line', { account: account('1010'), date: '2027-08-31', way: 'out', amount: '12.00', words: 'Account fee' }); });
  await each(w, name('choose a file'), cells, at('/bank/import'));
  await each(w, name('choose a file, none chosen'), cells, async (pg) => { await go(pg, '/bank/import'); return submit(pg, 'Read the file'); });
  for (const file of ['refused-amount-on-line-4.csv', 'refused-canadian-dollars.ofx', 'refused-investment-only.ofx', 'refused-other-account.ofx', 'refused-pdf-renamed.csv', 'refused-sign-in-page.ofx', 'refused-sign-on-error.ofx']) {
    await each(w, name(`a file refused, ${file.replace(/^refused-|\.[a-z]+$/g, '').replace(/-/g, ' ')}`), cells, async (pg) => choose(pg, '1010', file));
  }
  await each(w, name('a file, its columns'), cells, async (pg) => choose(pg, '1010', 'checking-aug-a.csv'));
  await each(w, name('a file, a column that is not one'), cells, async (pg) => { await choose(pg, '1010', 'checking-aug-a.csv'); return submit(pg, 'These are right', { 'col[date]': '2' }); });
  await each(w, name('a file, its dates'), cells, async (pg) => choose(pg, '1010', 'checking-sep.csv'));
  await each(w, name('a file, its dates not answered'), cells, async (pg) => { await choose(pg, '1020', 'checking-sep.csv'); return submit(pg, 'Read the dates that way'); });
  await each(w, name('a file, which account'), cells, async (pg) => choose(pg, '1010', 'checking-aug.qfx'));
  await each(w, name('forget the number, none kept'), cells, at(`/bank/accounts/${account('1010')}/file-number`));
  // Every worker answers for both numbers at the same moment: two writers, of which SQLite has the second wait.
  await sync();
  if (['a file, every line looks alike', 'a file, a number used twice', 'forget the number', 'a file, its signs', 'a file, its signs not answered', 'a file, its signs turned'].some((n) => wanted(name(n)))) {
    await checkPage(w.page, '1010', 'checking-aug.qfx');
    await checkPage(w.page, '2010', 'card-reversed.ofx');
  }
  await sync();
  await each(w, name('a file, every line looks alike'), cells, async (pg) => checkPage(pg, '1010', 'checking-aug.qfx'));
  await each(w, name('a file, a number used twice'), cells, async (pg) => checkPage(pg, '1010', 'reused-id.ofx'));
  await each(w, name('forget the number'), cells, at(`/bank/accounts/${account('1010')}/file-number`));
  await each(w, name('a file, its signs'), cells, async (pg) => checkPage(pg, '2010', 'card-reversed.ofx'));
  await each(w, name('a file, its signs not answered'), cells, async (pg) => { await checkPage(pg, '2010', 'card-reversed.ofx'); return submit(pg, 'Read the signs that way'); });
  await each(w, name('a file, its signs turned'), cells, async (pg) => { await checkPage(pg, '2010', 'card-reversed.ofx'); return submit(pg, 'Read the signs that way', { signs: 'plus' }); });
  await each(w, name('a file, nothing new'), cells, async (pg) => checkPage(pg, '1010', 'checking-aug-a.csv'));

  await stage('reconciled');
  await each(w, name('home, everything matched'), cells, at('/'));
  await each(w, name('close the books, reconciled'), cells, at('/close'));
  await each(w, name('a report'), cells, at(`/bank/statements/${ids.statements['1010']}`));
  await each(w, name('a card\'s report'), cells, at(`/bank/statements/${ids.statements['2010']}`));
  await each(w, name('reconcile, a statement before'), cells, at(`/bank/accounts/${account('1010')}/reconcile`));
  await each(w, name('undo a statement'), cells, at(`/bank/statements/${ids.statements['1010']}/undo`));
  await each(w, name('undo a statement, no reason'), cells, async (pg) => { await go(pg, `/bank/statements/${ids.statements['1010']}/undo`); return submit(pg, 'Undo the statement'); });
  await each(w, name('checking\'s general ledger'), cells, at(`/reports/general-ledger?account=${account('1010')}&from=2027-08-01&to=2027-08-31`));
  await each(w, name('checking\'s details'), cells, at(`/accounts/${account('1010')}`));
  await each(w, name('the card\'s own page'), cells, at(`/accounts/${account('2010')}/card`));
  await each(w, name('a deposit, on a reconciled statement'), cells, at(`/bank/deposits/${ids.deposits[0]}`));
  await each(w, name('void a deposit, refused'), cells, at(`/bank/deposits/${ids.deposits[0]}/void`));
  await each(w, name('the accounts, everything matched'), cells, at('/bank'));
  await each(w, name('an account, nothing to match'), cells, at(`/bank/accounts/${account('1010')}`));
  await each(w, name('the card, all lines'), cells, at(`/bank/accounts/${account('2010')}/lines`));
  await each(w, name('imports, some taken off'), cells, at('/bank/imports'));
  await each(w, name('an import taken off'), cells, at('/bank/imports/4'));

  await stage('typed');
  await each(w, name('a file, the five groups'), cells, async (pg) => checkPage(pg, '1010', csv('checking-late.csv', ['07/30/2027,DEPOSIT,,40.00,', '08/12/2027,NORTHGATE PARKING,,-7.50,', '08/20/2027,CARD 9900110022332216 SOMETHING ELSE,,-3.00,', '09/01/2027,PARKING NORTHGATE LOT 2,,-7.50,', '09/01/2027,MONTHLY ACCOUNT FEE,,-12.00,', '09/01/2027,DEPOSIT,,165.00,'])));

  await stage('ruled');
  const line = (words) => ids.bankLines[words];
  const checking = `/bank/accounts/${account('1010')}`;
  const record = (words, kind) => `/bank/lines/${line(words)}/record/${kind}`;
  const fee = 'CARD 9900110022332216 SOMETHING ELSE';
  const deposit = 'BRANCH DEPOSIT';
  await each(w, name('an account, each kind of suggestion'), cells, at(checking));
  await each(w, name('confirm several'), cells, at(`${checking}/confirm`));
  await each(w, name('confirm several, none ticked'), cells, async (pg) => { await go(pg, `${checking}/confirm`); for (const box of await pg.locator('main input[type="checkbox"]').all()) await box.uncheck(); return submit(pg, 'Confirm the ticked'); });
  await each(w, name('match by hand'), cells, at(`${checking}/match?line=${line(fee)}`));
  const byHand = async (pg, button) => { await go(pg, `${checking}/match?line=${line('CHECK 1208')}`); await pg.locator('main input[name="books[]"]').first().check(); return submit(pg, button); };
  await each(w, name('match by hand, the sums'), cells, async (pg) => byHand(pg, 'Update the sums'));
  await each(w, name('match by hand, the sides differ'), cells, async (pg) => byHand(pg, 'Match these'));
  for (const kind of ['expense', 'transfer', 'sales_tax_payment', 'customer_refund']) await each(w, name(`record ${kind.replace(/_/g, ' ')}`), cells, at(record(fee, kind)));
  for (const kind of ['vendor_refund', 'customer_payment', 'deposit']) await each(w, name(`record ${kind.replace(/_/g, ' ')}`), cells, at(record(deposit, kind)));
  await each(w, name('record an expense, refused'), cells, async (pg) => { await go(pg, record(fee, 'expense')); return submit(pg, 'Record and match', { date: '2027-09-02' }); });
  await each(w, name('record an expense, the question'), cells, async (pg) => { await go(pg, record(fee, 'expense')); return submit(pg, 'Record and match', { 'lines[1][account]': account('6050') }); });
  await each(w, name('record an expense, in the books already'), cells, async (pg) => { await go(pg, record('CHECK 1208', 'expense')); return submit(pg, 'Record and match', { 'lines[1][account]': account('6050') }); });
  await each(w, name('record a payment, refused'), cells, async (pg) => { await go(pg, record(deposit, 'customer_payment')); return submit(pg, 'Record and match'); });
  await each(w, name('record a payment, a customer who owes nothing'), cells, async (pg) => { await go(pg, record(deposit, 'customer_payment')); return submit(pg, 'Record and match', { customer: String(ids.contacts['Westbrook Community Choir']) }); });
  await each(w, name('record a deposit, the question'), cells, async (pg) => { await go(pg, record(deposit, 'deposit')); await pg.locator('main input[name="payments[]"]').first().check(); return submit(pg, 'Record and match'); });
  await each(w, name('record what the rules suggest'), cells, at(`${checking}/record`));
  await each(w, name('record what the rules suggest, fewer than offered'), cells, at(`${checking}/record?seen=6`));
  await each(w, name('returned, pick the payment'), cells, at(`/bank/lines/${line('RETURNED CHECK 2274')}/returned`));
  await each(w, name('returned, none picked'), cells, async (pg) => { await go(pg, `/bank/lines/${line('RETURNED CHECK 2274')}/returned`); return submit(pg, 'Continue'); });
  await each(w, name('returned, the question'), cells, async (pg) => { await go(pg, `/bank/lines/${line('RETURNED CHECK 2274')}/returned`); await pg.locator('main input[name="payment"]').first().check(); return submit(pg, 'Continue'); });
  await each(w, name('returned, no payment fits'), cells, at(`/bank/lines/${line(fee)}/returned`));
  // Pinecrest's of August 10, the last payment of the fixture's August.
  const back = ids.matches.find((m) => m.made === 'returned');
  await each(w, name('returned, the payment'), cells, at(`/sales/payments/${ids.payments[17]}`));
  await each(w, name('returned, its match'), cells, at(`/bank/matches/${back.id}`));
  await each(w, name('void an expense, on a reconciled statement'), cells, async (pg) => { await go(pg, `/expenses/${expense()}/void`); return submit(pg, 'Void Expense', { reason: 'Entered twice' }); });
  await each(w, name('take a match off, refused'), cells, at(`/bank/matches/${matchOf('expense').id}/take-off`));
  await each(w, name('rules'), cells, at('/bank/rules'));
  await each(w, name('new rule'), cells, at('/bank/rules/new'));
  await each(w, name('new rule, refused'), cells, async (pg) => { await go(pg, '/bank/rules/new'); return submit(pg, 'Save the rule'); });
  await each(w, name('edit a rule'), cells, at('/bank/rules/1'));
  await each(w, name('remove a rule, the question'), cells, async (pg) => { await go(pg, '/bank/rules/1'); return submit(pg, 'Remove this rule'); });
  await each(w, name('remember a rule'), cells, at(`/bank/rules/new?match=${ids.matches.filter((m) => m.document_type === 'expense').pop().id}`));
  // What was recorded, and "Remember this?": from this worker's own line on savings, taken off again first.
  await each(w, name('recorded, remember this'), cells, async (pg) => {
    const mine = `/bank/lines/${line(`SAVINGS FEE ${w.index % 8}`)}/record/expense`;
    await go(pg, mine);
    if (/\/matches\/\d+$/.test(pg.url())) {
      await go(pg, `${new URL(pg.url()).pathname}/take-off`);
      await submit(pg, 'Take the match off', { reason: 'To look at it again' });
      await go(pg, mine);
    }
    await submit(pg, 'Record and match', { 'lines[1][account]': account('6050') });
    return submit(pg, 'Record');
  });

  await stage('waiting');
  // The stage recorded its three last: one that can be voided, one that is void, and the return of a payment of the first.
  const [first] = ids.deposits;
  const [open, isVoid, returned] = ids.deposits.slice(-3);
  await each(w, name('deposits'), cells, at('/bank/deposits'));
  await each(w, name('payments waiting to be paid in'), cells, at('/bank/undeposited'));
  await each(w, name('the accounts, payments waiting'), cells, at('/bank'));
  await each(w, name('home, payments waiting too long'), cells, at('/'));
  await each(w, name('new deposit'), cells, at('/bank/deposits/new'));
  const withFee = async (pg, button, fields = {}) => { await go(pg, '/bank/deposits/new'); return submit(pg, button, { 'lines[1][account]': account('6040'), 'lines[1][amount]': '-3.00', 'lines[1][memo]': 'Kept back by the bank', ...fields }); };
  await each(w, name('new deposit, with a fee'), cells, async (pg) => withFee(pg, 'Add a line'));
  await each(w, name('new deposit, refused'), cells, async (pg) => withFee(pg, 'Record the deposit', { date: '2027-08-01', 'lines[1][amount]': 'some' }));
  await each(w, name('new deposit, the question'), cells, async (pg) => withFee(pg, 'Record the deposit'));
  await each(w, name('a deposit, with a fee'), cells, at(`/bank/deposits/${open}`));
  await each(w, name('a deposit, void'), cells, at(`/bank/deposits/${isVoid}`));
  await each(w, name('a deposit, one payment returned'), cells, at(`/bank/deposits/${first}`));
  await each(w, name('a return'), cells, at(`/bank/deposits/${returned}`));
  await each(w, name('void a deposit'), cells, at(`/bank/deposits/${open}/void`));
  await each(w, name('void a deposit, no reason'), cells, async (pg) => { await go(pg, `/bank/deposits/${open}/void`); return submit(pg, 'Void Deposit'); });
  await each(w, name('reconcile, the days apart'), cells, at(agree('1010', '3746.71')));
  await each(w, name('reconcile, ready, a match across the end date'), cells, at(agree('1020', '4522.08')));
  await each(w, name('reconcile, the question'), cells, async (pg) => { await go(pg, agree('1020', '4522.08')); return submit(pg, 'Finish this statement'); });
  await each(w, name('a report, recorded since'), cells, at(`/bank/statements/${ids.statements['2010']}`));
  await each(w, name('a statement undone'), cells, at(`/bank/statements/${ids.statements['1010']}`));
  await each(w, name('a payment, waiting to be paid in'), cells, at(`/sales/payments/${ids.payments[ids.payments.length - 4]}`));
  await each(w, name('a payment, paid in with a deposit'), cells, at(`/sales/payments/${ids.payments[ids.payments.length - 2]}`));
  await each(w, name('record a payment'), cells, at('/sales/payments/new'));
  await each(w, name('record a payment, refused'), cells, async (pg) => { await go(pg, '/sales/payments/new'); return submit(pg, 'Record the payment', { account: '' }); });
}

/** A browser context and page for one worker, on one server. */
async function makeWorker(browser, index, base, customCookie) {
  const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, deviceScaleFactor: 1, reducedMotion: 'reduce' });
  await context.addInitScript(() => {
    window.__anvilCsp = [];
    document.addEventListener('securitypolicyviolation', (e) => window.__anvilCsp.push(`${e.violatedDirective} ${e.blockedURI || 'inline'}`));
  });
  const page = await context.newPage();
  page.setDefaultTimeout(30000);
  const w = { index, base, context, page, customCookie, look: null, log: { console: [], errors: [], failed: [] } };
  page.on('console', (m) => { if (m.type() === 'error') w.log.console.push({ text: m.text(), url: (m.location() || {}).url || '' }); });
  page.on('pageerror', (e) => w.log.errors.push(e.message));
  page.on('requestfailed', (r) => { if (!/^data:/.test(r.url())) w.log.failed.push({ method: r.method(), url: r.url(), text: `${r.method()} ${new URL(r.url()).pathname} ${r.failure() ? r.failure().errorText : ''}` }); });
  page.on('response', (r) => { if (r.request().resourceType() !== 'document' && r.status() >= 400) w.log.failed.push({ method: r.request().method(), url: r.url(), text: `${r.request().method()} ${new URL(r.url()).pathname} ${r.status()}` }); });
  return w;
}

function summarise(meta) {
  // One instance is a rule, a page and a target; it may show in many renders.
  const instances = new Map();
  for (const f of findings) {
    const k = `${f.rule}\u0000${f.page}\u0000${f.target}`;
    const i = instances.get(k) || { rule: f.rule, source: f.source, impact: f.impact, help: f.help, helpUrl: f.helpUrl, tags: f.tags, page: f.page, target: f.target, detail: f.detail, renders: [] };
    i.renders.push(`${f.theme} ${f.mode} ${f.width}`);
    instances.set(k, i);
  }
  const all = [...instances.values()];
  const byRule = {};
  for (const i of all) {
    const r = byRule[i.rule] || (byRule[i.rule] = { rule: i.rule, source: i.source, impact: i.impact, help: i.help, helpUrl: i.helpUrl, tags: i.tags, instances: 0, occurrences: 0, pages: {} });
    r.instances++;
    r.occurrences += i.renders.length;
    (r.pages[i.page] = r.pages[i.page] || []).push(i);
  }
  const byPage = {};
  for (const i of all) {
    const p = byPage[i.page] || (byPage[i.page] = { page: i.page, instances: 0, occurrences: 0, rules: new Set() });
    p.instances++; p.occurrences += i.renders.length; p.rules.add(i.rule);
  }
  const cellCount = CELLS.length;
  const where = (renders) => {
    const set = new Set(renders);
    if (set.size === cellCount) return `every render (${cellCount})`;
    const themes = [...new Set(renders.map((r) => r.split(' ')[0]))];
    const modes = [...new Set(renders.map((r) => r.split(' ')[1]))];
    const widths = [...new Set(renders.map((r) => r.split(' ')[2]))];
    return `${set.size} of ${cellCount}: ${themes.length === THEMES.length ? 'all themes' : themes.join(', ')}; ${modes.length === MODES.length ? 'both modes' : modes.join(', ')}; ${widths.length === WIDTHS.length ? 'all widths' : widths.join(', ') + ' px'}`;
  };
  const rules = Object.values(byRule).sort((a, b) => b.instances - a.instances || b.occurrences - a.occurrences);
  const pages = Object.values(byPage).map((p) => ({ ...p, rules: [...p.rules] })).sort((a, b) => b.instances - a.instances);

  const lines = [];
  lines.push(`Anvil Books browser test: ${meta.result}`);
  lines.push(`${meta.started} to ${meta.finished} (${meta.minutes} minutes); ${renders} renders: ${meta.pages} page states x ${CELLS.length} theme, mode and width cells (${THEMES.length} themes, ${MODES.join(' and ')}, ${WIDTHS.join(', ')} px).`);
  if (SHARD) lines.push(shardLine());
  lines.push(`Themes: ${THEMES.join(', ')} (${THEMES.filter((t) => DARK_ONLY.includes(t)).join(' and ') || 'none'} dark only; Custom: accent ${CUSTOM.accent}, ${CUSTOM.tone}, ${CUSTOM.heading}, ${CUSTOM.corners}). axe-core ${meta.axe} with ${AXE_TAGS.join(', ')}; Playwright ${meta.playwright}; ${meta.browser}.`);
  lines.push(`Commit ${meta.commit}${meta.dirty ? ' with uncommitted changes' : ''}. ${WORKERS} workers. axe ran ${meta.axeRuns} times, up to ${meta.axeRules} rules a page (${meta.axePassedChecks} rule passes in all).`);
  lines.push('');
  lines.push(`Findings: ${all.length} (a rule, a page and an element), seen ${findings.length} times across the renders.`);
  const passedAgain = retried.filter((r) => r.again === 'ok');
  lines.push(`Failed requests are asked for once more before they count: ${retried.length} asked again, ${passedAgain.length} succeeded the second time (not findings), ${retried.length - passedAgain.length} failed again (findings).`);
  for (const r of passedAgain) lines.push(`  retried and passed: ${r.request} (${r.page}; ${r.theme} ${r.mode} ${r.width})`);
  lines.push('');
  lines.push('By rule (findings / times seen / pages):');
  for (const r of rules) lines.push(`  ${r.rule.padEnd(34)} ${String(r.instances).padStart(5)} ${String(r.occurrences).padStart(7)}  ${Object.keys(r.pages).length} pages${r.impact ? `, ${r.impact}` : ''}${r.tags && r.tags.length ? `, ${r.tags.join(' ')}` : ''}`);
  lines.push('');
  lines.push('By page (findings / times seen / rules):');
  for (const p of pages) lines.push(`  ${p.page.padEnd(46)} ${String(p.instances).padStart(5)} ${String(p.occurrences).padStart(7)}  ${p.rules.join(', ')}`);
  lines.push('');
  lines.push('Every finding, by rule and page:');
  for (const r of rules) {
    lines.push('');
    lines.push(`== ${r.rule}${r.help ? `: ${r.help}` : ''}${r.helpUrl ? ` (${r.helpUrl.replace(/\?.*$/, '')})` : ''}`);
    for (const [pageName, list] of Object.entries(r.pages)) {
      lines.push(`  ${pageName}`);
      for (const i of list) lines.push(`    ${i.target}\n      ${where(i.renders)}\n      ${i.detail}`);
    }
  }
  fs.mkdirSync(OUT, { recursive: true });
  fs.writeFileSync(path.join(OUT, 'browser-report.txt'), lines.join('\n') + '\n');
  fs.writeFileSync(path.join(OUT, 'browser-report.json'), JSON.stringify({ meta, byRule: rules.map((r) => ({ ...r, pages: Object.fromEntries(Object.entries(r.pages).map(([k, v]) => [k, v.map((i) => ({ target: i.target, detail: i.detail, where: where(i.renders), renders: i.renders }))])) })), byPage: pages }, null, 2));
  return { lines, instances: all.length };
}

(async () => {
  const startedAt = new Date();
  const wantsInvoicing = !PAGES || PAGES.some((p) => p.startsWith(INVOICING_PREFIX) || INVOICING_PREFIX.startsWith(p));
  const wantsExpenses = !PAGES || PAGES.some((p) => p.startsWith(EXPENSES_PREFIX) || EXPENSES_PREFIX.startsWith(p));
  const wantsBills = !PAGES || PAGES.some((p) => p.startsWith(BILLS_PREFIX) || BILLS_PREFIX.startsWith(p));
  const wantsRecurring = !PAGES || PAGES.some((p) => p.startsWith(RECURRING_PREFIX) || RECURRING_PREFIX.startsWith(p));
  const wantsEstimates = !PAGES || PAGES.some((p) => p.startsWith(ESTIMATES_PREFIX) || ESTIMATES_PREFIX.startsWith(p));
  const wantsBank = !PAGES || PAGES.some((p) => p.startsWith(BANK_PREFIX) || BANK_PREFIX.startsWith(p));
  let app = null;
  let browser;
  let invoicingApp = null;
  let expensesApp = null;
  let bankApp = null;
  let billsApp = null;
  let recurringApp = null;
  let estimatesApp = null;
  let exitCode = 1;
  try {
    // Every install's servers start here, before the browser opens, so each port is taken while
    // nothing of this run is connected yet. Started only when its pages were reached, the third
    // install found its first port in use 25 minutes into a run on GitHub (December 23, 2026): the
    // ports are among those Linux gives to outgoing connections, and the run had many open by then.
    app = await App.start({ count: WORKERS, port: PORT });
    if (wantsInvoicing) invoicingApp = await App.start({ count: WORKERS, port: PORT + WORKERS, today: INVOICING_TODAY });
    if (wantsExpenses) expensesApp = await App.start({ count: WORKERS, port: PORT + 2 * WORKERS, today: EXPENSES_TODAY });
    if (wantsBank) bankApp = await App.start({ count: WORKERS, port: PORT + 3 * WORKERS, today: BANK_TODAY });
    if (wantsBills) billsApp = await App.start({ count: WORKERS, port: PORT + 4 * WORKERS, today: BILLS_TODAY });
    if (wantsRecurring) recurringApp = await App.start({ count: WORKERS, port: PORT + 5 * WORKERS, today: RECURRING_TODAY });
    if (wantsEstimates) estimatesApp = await App.start({ count: WORKERS, port: PORT + 6 * WORKERS, today: ESTIMATES_TODAY });
    app.desktop = await App.startDesktop(app, PORT + 7 * WORKERS);
    const customCookie = App.helper(app.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
    browser = await chromium.launch(process.env.ANVIL_CHROME ? { executablePath: process.env.ANVIL_CHROME } : { channel: 'chrome' });
    const workers = [];
    for (let index = 0; index < WORKERS; index++) workers.push(await makeWorker(browser, index, app.servers[index].base, customCookie));
    const sync = barrier(WORKERS);
    await Promise.all(workers.map((w) => worker(w, sync, app)));

    // Sales on the invoicing fixture, in a second throwaway app on the ports after the first's.
    if (invoicingApp) {
      const ids = JSON.parse(App.helper(invoicingApp.env, ['replay-invoicing'], { ANVIL_BROWSER_PASSWORD: OWNER.password }));
      const invoicingCookie = App.helper(invoicingApp.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
      const invoicingWorkers = [];
      for (let index = 0; index < WORKERS; index++) invoicingWorkers.push(await makeWorker(browser, index, invoicingApp.servers[index].base, invoicingCookie));
      await Promise.all(invoicingWorkers.map((w) => invoicingWorker(w, ids)));
    }

    // Expenses on the expenses fixture, in a third, on the ports after the second's.
    if (expensesApp) {
      const ids = JSON.parse(App.helper(expensesApp.env, ['replay-expenses'], { ANVIL_BROWSER_PASSWORD: OWNER.password }));
      const expensesCookie = App.helper(expensesApp.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
      const expensesWorkers = [];
      for (let index = 0; index < WORKERS; index++) expensesWorkers.push(await makeWorker(browser, index, expensesApp.servers[index].base, expensesCookie));
      await Promise.all(expensesWorkers.map((w) => expensesWorker(w, ids)));
    }

    // Bank on the bank fixture, in a fourth, on the ports after the third's.
    if (bankApp) {
      const bankCookie = App.helper(bankApp.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
      const bankWorkers = [];
      for (let index = 0; index < WORKERS; index++) bankWorkers.push(await makeWorker(browser, index, bankApp.servers[index].base, bankCookie));
      const bankSync = barrier(WORKERS);
      await Promise.all(bankWorkers.map((w) => bankWorker(w, bankApp, bankSync)));
    }

    // Bills on the bills fixture, in a fifth, on the ports after the fourth's.
    if (billsApp) {
      const ids = JSON.parse(App.helper(billsApp.env, ['replay-bills'], { ANVIL_BROWSER_PASSWORD: OWNER.password }));
      const billsCookie = App.helper(billsApp.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
      const billsWorkers = [];
      for (let index = 0; index < WORKERS; index++) billsWorkers.push(await makeWorker(browser, index, billsApp.servers[index].base, billsCookie));
      await Promise.all(billsWorkers.map((w) => billsWorker(w, ids)));
    }

    // Recurring on the recurring documents fixture, in a sixth, on the ports after the fifth's.
    if (recurringApp) {
      const ids = JSON.parse(App.helper(recurringApp.env, ['replay-recurring'], { ANVIL_BROWSER_PASSWORD: OWNER.password }));
      const recurringCookie = App.helper(recurringApp.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
      const recurringWorkers = [];
      for (let index = 0; index < WORKERS; index++) recurringWorkers.push(await makeWorker(browser, index, recurringApp.servers[index].base, recurringCookie));
      await Promise.all(recurringWorkers.map((w) => recurringWorker(w, ids)));
    }

    // Estimates on the estimates fixture, in a seventh, on the ports after the sixth's.
    if (estimatesApp) {
      const ids = JSON.parse(App.helper(estimatesApp.env, ['replay-estimates'], { ANVIL_BROWSER_PASSWORD: OWNER.password }));
      const estimatesCookie = App.helper(estimatesApp.env, ['custom-cookie', JSON.stringify(CUSTOM)]);
      const estimatesWorkers = [];
      const estimatesSync = barrier(WORKERS);
      for (let index = 0; index < WORKERS; index++) estimatesWorkers.push(await makeWorker(browser, index, estimatesApp.servers[index].base, estimatesCookie));
      await Promise.all(estimatesWorkers.map((w) => estimatesWorker(w, ids, estimatesApp, estimatesSync)));
    }
    const finishedAt = new Date();
    const pageStates = new Set(findings.map((f) => f.page)).size;
    const run = (cmd) => { try { return require('node:child_process').execFileSync('git', cmd, { cwd: App.REPO }).toString().trim(); } catch { return ''; } };
    const meta = {
      started: startedAt.toISOString(), finished: finishedAt.toISOString(),
      minutes: ((finishedAt - startedAt) / 60000).toFixed(1),
      renders, pages: Math.round(renders / CELLS.length), pageStatesWithFindings: pageStates,
      themes: THEMES, modes: MODES, widths: WIDTHS, workers: WORKERS,
      axe: JSON.parse(fs.readFileSync(path.join(App.REPO, 'node_modules', 'axe-core', 'package.json'), 'utf8')).version,
      playwright: JSON.parse(fs.readFileSync(path.join(App.REPO, 'node_modules', 'playwright', 'package.json'), 'utf8')).version,
      browser: `${browser.browserType().name()} ${browser.version()}`,
      commit: run(['rev-parse', '--short', 'HEAD']), dirty: run(['status', '--porcelain']) !== '',
      axeRuns: axeStats.runs, axeRules: axeStats.rules, axePassedChecks: axeStats.passes,
      shard: SHARD ? { index: SHARD.index, of: SHARD.of, cells: CELLS.map(cellName), allCells: ALL_CELLS.length } : null,
      requestsRetried: retried.length, requestsPassedOnRetry: retried.filter((r) => r.again === 'ok').length, retried,
      result: findings.length ? 'FINDINGS' : 'PASS',
    };
    const { lines, instances } = summarise(meta);
    console.log(lines.slice(0, lines.indexOf('Every finding, by rule and page:')).join('\n'));
    console.log(`\nReport: ${path.join(OUT, 'browser-report.txt')}`);
    exitCode = instances && !REPORT_ONLY ? 1 : 0;
  } finally {
    if (browser) await browser.close();
    if (app) await App.stop({ ...app, keep: KEEP });
    if (invoicingApp) await App.stop({ ...invoicingApp, keep: KEEP });
    if (expensesApp) await App.stop({ ...expensesApp, keep: KEEP });
    if (bankApp) await App.stop({ ...bankApp, keep: KEEP });
    if (billsApp) await App.stop({ ...billsApp, keep: KEEP });
    if (recurringApp) await App.stop({ ...recurringApp, keep: KEEP });
    if (estimatesApp) await App.stop({ ...estimatesApp, keep: KEEP });
    if (KEEP) console.log(`Data folders kept: ${[app, invoicingApp, expensesApp, bankApp, billsApp, recurringApp, estimatesApp].filter(Boolean).map((a) => a.data).join(', ')}`);
  }
  process.exit(exitCode);
})().catch((error) => { console.error(error); process.exit(2); });
