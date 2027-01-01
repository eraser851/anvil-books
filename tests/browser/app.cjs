// The app under test for the browser test (tests/browser/accessibility.cjs): a
// throwaway install on SQLite in a temporary data folder outside the repository,
// served by PHP's built-in server on the loopback address.
//
// Nothing here touches a real install: the data folder is a new empty folder under
// the system's temporary folder (or ANVIL_BROWSER_DATA_DIR, which must be empty and
// outside the repository), and it is removed at the end unless --keep is given.
// Every setting the app reads is set in the environment of the processes started
// here, so a developer's own .env file cannot change what is tested. The folder holds
// a token new for each run (.anvil-browser-test), given only to the processes started
// here: the invoicing fixture's replay (helper.php) and the held clock (router.php)
// refuse any folder without it, so neither can reach a real install.
//
// It can also be run on its own, to look at a fresh install by hand or to take
// pictures of it:
//   node tests/browser/app.cjs [--port=48180]
// starts one server on a new data folder (not set up yet), prints its address and the
// folder, and stops, removing the folder, on Ctrl+C.

'use strict';

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const crypto = require('node:crypto');
const http = require('node:http');
const net = require('node:net');
const { spawn, execFileSync } = require('node:child_process');

const REPO = path.resolve(__dirname, '..', '..');
const PRODUCT = JSON.parse(fs.readFileSync(path.join(REPO, 'product.json'), 'utf8'));
const SERVER_PHP = path.join(REPO, 'vendor', 'laravel', 'framework', 'src', 'Illuminate', 'Foundation', 'resources', 'server.php');

const php = () => process.env.ANVIL_PHP || 'php';

/** A new, empty data folder that is certainly not a real install's. */
function makeDataFolder() {
  let folder = process.env.ANVIL_BROWSER_DATA_DIR;
  if (folder) {
    folder = path.resolve(folder);
    if (fs.existsSync(folder) && fs.readdirSync(folder).length) throw new Error(`ANVIL_BROWSER_DATA_DIR (${folder}) must be empty.`);
    fs.mkdirSync(folder, { recursive: true });
  } else {
    folder = fs.mkdtempSync(path.join(os.tmpdir(), 'anvil-browser-test-'));
  }
  const real = fs.realpathSync(folder);
  const inside = (parent) => { const rel = path.relative(parent, real); return rel === '' || (!rel.startsWith('..') && !path.isAbsolute(rel)); };
  if (inside(REPO)) throw new Error('The test data folder must be outside the repository.');
  for (const base of [process.env.LOCALAPPDATA, process.env.XDG_DATA_HOME, path.join(os.homedir(), '.local', 'share')].filter(Boolean)) {
    const appFolder = path.join(base, PRODUCT.desktop.data_folder);
    if (fs.existsSync(appFolder) && inside(fs.realpathSync(appFolder))) throw new Error(`Refusing to use the desktop app's own data folder (${appFolder}).`);
  }
  for (const sub of ['storage/app/private', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'backups']) {
    fs.mkdirSync(path.join(real, sub), { recursive: true });
  }
  fs.writeFileSync(path.join(real, 'database.sqlite'), '');
  // This run's token: what only the browser test may do (helper.php replay-invoicing,
  // router.php's clock) checks that the folder holds it and the process was given it.
  fs.writeFileSync(path.join(real, MARKER), crypto.randomBytes(32).toString('hex'));
  return real;
}

/** The file that marks a data folder as this run's (see test-folder.php). */
const MARKER = '.anvil-browser-test';

/**
 * The environment of every process: the desktop app's settings (production, SQLite in
 * the data folder, the storage folder moved there too) plus what the test needs.
 */
function environment(data, port, today) {
  const key = 'base64:' + crypto.randomBytes(32).toString('base64');
  return {
    ...process.env,
    APP_NAME: PRODUCT.name,
    APP_ENV: 'production',
    APP_DEBUG: 'false',
    APP_KEY: key,
    APP_URL: `http://127.0.0.1:${port}`,
    APP_MAINTENANCE_DRIVER: 'file',
    ANVIL_DATA_DIR: data,
    LARAVEL_STORAGE_PATH: path.join(data, 'storage'),
    ANVIL_PRODUCT_NAME: PRODUCT.name,
    ANVIL_PALETTE: PRODUCT.palette,
    ANVIL_THEME: PRODUCT.theme,
    ANVIL_ACCENT: PRODUCT.accent,
    ANVIL_LOGO: '',
    // The design page is part of what is tested.
    ANVIL_DESIGN_PAGE: 'true',
    ANVIL_BACKUP_KDF: 'interactive',
    ANVIL_BACKUP_SCHEDULE: 'false',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: path.join(data, 'database.sqlite'),
    ANVIL_BROWSER_TOKEN: fs.readFileSync(path.join(data, MARKER), 'utf8'),
    // With the clock held on another day (router.php), sessions are kept in the database,
    // whose last-activity times come from the same clock; the file driver would compare
    // the held day with the files' real times and forget every session at once.
    SESSION_DRIVER: today ? 'database' : 'file',
    ANVIL_BROWSER_TODAY: today || '',
    // The rate limits keep their counts in the cache. The array cache forgets them after
    // each request, so the hundreds of page loads a minute this test makes are not
    // limited. The limits themselves have their own PHP tests.
    CACHE_STORE: 'array',
    QUEUE_CONNECTION: 'sync',
    LOG_CHANNEL: 'single',
    LOG_LEVEL: 'warning',
    MAIL_MAILER: 'log',
  };
}

function artisan(env, args) {
  return execFileSync(php(), ['artisan', ...args], { cwd: REPO, env, stdio: ['ignore', 'pipe', 'pipe'] }).toString();
}

/** Runs tests/browser/helper.php in the app (see that file). */
function helper(env, args, extraEnv = {}) {
  return execFileSync(php(), [path.join(__dirname, 'helper.php'), ...args], { cwd: REPO, env: { ...env, ...extraEnv }, stdio: ['ignore', 'pipe', 'pipe'] }).toString().trim();
}

function get(url) {
  return new Promise((resolve) => {
    const req = http.get(url, (res) => { res.resume(); res.on('end', () => resolve(res.statusCode)); });
    req.on('error', () => resolve(0));
    req.setTimeout(5000, () => { req.destroy(); resolve(0); });
  });
}

async function waitUp(base, ms = 30000) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    if ((await get(`${base}/up`)) === 200) return;
    await new Promise((r) => setTimeout(r, 200));
  }
  throw new Error(`The app did not answer at ${base}/up.`);
}

/** Refuses a port something else already listens on: its /up could answer for another app. */
function assertPortFree(port) {
  return new Promise((resolve, reject) => {
    const probe = net.createServer();
    probe.once('error', (error) => reject(error.code === 'EADDRINUSE'
      ? new Error(`Port ${port} on 127.0.0.1 is already in use; choose others with --port=<first port>.`)
      : error));
    probe.listen(port, '127.0.0.1', () => probe.close(resolve));
  });
}

/**
 * One PHP built-in server on the loopback address (with the clock held, router.php).
 *
 * variables_order is given with E: Laravel reads LARAVEL_STORAGE_PATH from $_ENV or $_SERVER
 * only, and the built-in server fills neither from the environment under "GPCS", which
 * php.ini-production sets (CI's PHP has it). Without it the app's log, sessions and compiled
 * views went to the repository's own storage folder there. The desktop app's php.ini sets the same.
 */
function startServer(env, port, logFile) {
  const out = fs.openSync(logFile, 'a');
  const router = env.ANVIL_BROWSER_TODAY ? path.join(__dirname, 'router.php') : SERVER_PHP;
  const child = spawn(php(), ['-d', 'variables_order=EGPCS', '-S', `127.0.0.1:${port}`, router], { cwd: path.join(REPO, 'public'), env, stdio: ['ignore', out, out], windowsHide: true });
  return { child, base: `http://127.0.0.1:${port}`, port };
}

/**
 * The app: a data folder, the migrations, and `count` servers (PHP's server answers
 * one request at a time, so each worker of the test gets its own). With `today`
 * (YYYY-MM-DD) the servers hold the clock on that day (router.php).
 */
async function start({ count = 1, port = 48180, today = null } = {}) {
  if (!fs.existsSync(path.join(REPO, 'public', 'build', 'manifest.json'))) {
    throw new Error('There is no front-end build. Run "npm run build" first.');
  }
  for (let i = 0; i < count; i++) {
    await assertPortFree(port + i);
  }
  const data = makeDataFolder();
  const env = environment(data, port, today);
  artisan(env, ['migrate', '--force', '--no-interaction']);
  // The setup code, made once here as the desktop launcher does, so the servers
  // never race to make it.
  artisan(env, ['anvil:setup-code']);
  const servers = [];
  for (let i = 0; i < count; i++) {
    // Each server compiles views into a folder of its own. On Windows, two servers
    // compiling the same view at the same moment can fail to rename the compiled
    // file into place ("Access is denied"), and that request then fails.
    const views = path.join(data, 'storage', 'framework', `views-${i}`);
    fs.mkdirSync(views, { recursive: true });
    servers.push(startServer({ ...env, VIEW_COMPILED_PATH: views }, port + i, path.join(data, `server-${i}.log`)));
  }
  try {
    await Promise.all(servers.map((s) => waitUp(s.base)));
    // A server that could not take its port has exited; whatever answered was not this app.
    const gone = servers.find((s) => s.child.exitCode !== null);
    if (gone) throw new Error(`The server for port ${gone.port} stopped; see its log in ${data}.`);
  } catch (error) {
    await stop({ servers, data, keep: true });
    throw error;
  }
  return { data, env, servers };
}

/**
 * One more server on the same install, told that it is the desktop app, as the launchers tell
 * theirs (ANVIL_INSTALL_DIR): the pages for a forgotten password exist only there. stop()
 * stops it with the others.
 */
async function startDesktop(app, port) {
  await assertPortFree(port);
  const views = path.join(app.data, 'storage', 'framework', 'views-desktop');
  fs.mkdirSync(views, { recursive: true });
  const env = { ...app.env, APP_URL: `http://127.0.0.1:${port}`, ANVIL_INSTALL_DIR: path.join(app.data, 'program') };
  const server = startServer({ ...env, VIEW_COMPILED_PATH: views }, port, path.join(app.data, 'server-desktop.log'));
  app.servers.push(server);
  await waitUp(server.base);
  if (server.child.exitCode !== null) throw new Error(`The server for port ${port} stopped; see its log in ${app.data}.`);
  return { env, base: server.base };
}

/**
 * What the menu item "reset my password" does before it opens a window: leave a one-time pass
 * in a local page. Gives back that page's file: address, which is what the launcher opens.
 */
function makeResetPass(desktop) {
  artisan(desktop.env, ['anvil:password:reset', '--launcher']);
  return pathToFileURL(path.join(desktop.env.ANVIL_DATA_DIR, 'password-reset.html')).href;
}

/** Open that local page, and wait for the page its script goes on to. */
async function openResetPass(page, address) {
  // The script leaves the local page while it is still loading, so that load itself may be cut short.
  await page.goto(address, { waitUntil: 'commit' });
  await page.waitForURL(/^http:.*\/password\/reset(\/open)?$/, { waitUntil: 'load' });
}

async function stop({ servers, data, keep = false }) {
  for (const s of servers) {
    if (s.child.exitCode === null) {
      s.child.kill();
      await new Promise((r) => { s.child.once('exit', r); setTimeout(r, 3000); });
    }
  }
  if (!keep && data) {
    for (let i = 0; i < 5; i++) {
      try { fs.rmSync(data, { recursive: true, force: true }); break; } catch { await new Promise((r) => setTimeout(r, 500)); }
    }
  }
}

/** A throwaway password, never printed. */
const password = () => crypto.randomBytes(18).toString('base64url');

module.exports = { REPO, PRODUCT, start, startDesktop, makeResetPass, openResetPass, stop, artisan, helper, password, waitUp };

if (require.main === module) {
  (async () => {
    const portArg = process.argv.find((a) => a.startsWith('--port='));
    const app = await start({ count: 1, port: portArg ? Number(portArg.slice(7)) : 48180 });
    console.log(`Serving ${app.servers[0].base}\nData folder: ${app.data}\nCtrl+C stops the server and removes the folder.`);
    const done = async () => { await stop(app); process.exit(0); };
    process.on('SIGINT', done);
    process.on('SIGTERM', done);
  })().catch((error) => { console.error(error.message); process.exit(1); });
}
