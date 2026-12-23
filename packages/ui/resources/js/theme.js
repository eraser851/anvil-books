// Light/dark mode, palette and font switching, and the page's small keyboard helpers.
//
// The server renders data-theme, data-palette, data-font-heading and
// data-font-body on <html> from cookies, so the page is right on first paint.
// This module changes those attributes when the person makes a choice, writes
// the cookies the server reads next time, and follows the device setting while
// the mode is "system".
//
// A theme with one mode only (Terminal, Hearth, or the Omarchy theme followed)
// sets data-mode-locked: the page is drawn in that mode, the Mode button is off
// and says why, and the person's own mode (data-theme-mode) is kept for when
// another theme is chosen.
//
// Every change is also announced on the document as an "anvil:look" event
// ({ kind: 'mode' or 'palette', persist }), so a form that shows the same choices
// (Settings > Appearance) can stay in step with the sidebar's Theme list and Mode
// button instead of posting an old choice back.

const THEME_COOKIE = 'anvil_theme';
const PALETTE_COOKIE = 'anvil_palette';
const MODES = ['light', 'dark', 'system'];
const MODE_LABELS = { light: 'Light', dark: 'Dark', system: 'System' };

// Follow Omarchy asks the server whether the desktop's theme changed when the
// window comes back into focus, but at most once in this long.
const OMARCHY_EVERY_MS = 60 * 1000;
let omarchyAskedAt = 0;

const root = document.documentElement;
const deviceDark = window.matchMedia('(prefers-color-scheme: dark)');

function writeCookie(name, value) {
  const secure = window.location.protocol === 'https:' ? '; secure' : '';

  document.cookie = `${name}=${encodeURIComponent(value)}; path=/; max-age=${60 * 60 * 24 * 365}; samesite=lax${secure}`;
}

function lockedMode() {
  return root.dataset.modeLocked || null;
}

/** Tell the page that the look changed: which part, and whether the choice was kept in a cookie. */
function announce(kind, persist) {
  document.dispatchEvent(new CustomEvent('anvil:look', { detail: { kind, persist } }));
}

function paletteLabel() {
  const select = document.querySelector('[data-palette-select]');
  const option = select ? Array.from(select.options).find((item) => item.value === root.dataset.palette) : null;

  return option ? option.textContent.trim() : 'This theme';
}

function syncToggles(mode) {
  const locked = lockedMode();

  document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    const next = MODES[(MODES.indexOf(mode) + 1) % MODES.length];
    const label = button.querySelector('[data-theme-label]');

    if (label) {
      label.textContent = MODE_LABELS[locked || mode];
    }

    button.disabled = Boolean(locked);

    if (locked) {
      const why = root.dataset.palette === 'omarchy' ? 'Your Omarchy theme decides light or dark.' : `${paletteLabel()} is dark only.`;

      button.setAttribute('aria-label', `Color mode: ${locked}. ${why}`);
    } else {
      button.setAttribute('aria-label', `Color mode: ${MODE_LABELS[mode].toLowerCase()}. Switch to ${MODE_LABELS[next].toLowerCase()}.`);
    }
  });
}

function drawnMode(mode) {
  return lockedMode() || (mode === 'system' ? (deviceDark.matches ? 'dark' : 'light') : mode);
}

/** Set the light/dark mode. "system" follows the device. A one-mode theme keeps its mode. */
export function applyMode(mode, persist = true) {
  if (!MODES.includes(mode)) {
    return;
  }

  root.dataset.themeMode = mode;
  root.dataset.theme = drawnMode(mode);

  if (persist) {
    writeCookie(THEME_COOKIE, mode);
  }

  syncToggles(mode);
  announce('mode', persist);
}

function syncPaletteSelects(palette) {
  document.querySelectorAll('[data-palette-select]').forEach((select) => {
    if (select.value !== palette && Array.from(select.options).some((option) => option.value === palette)) {
      select.value = palette;
    }
  });
}

/**
 * A generated stylesheet (the custom palette's, or the Omarchy theme's) is linked
 * by the server only when the page loads with that palette. Choosing it later adds
 * the link here.
 */
function ensureStylesheet(href, marker) {
  return new Promise((resolve, reject) => {
    const existing = document.querySelector(`link[${marker}]`);

    if (existing && existing.getAttribute('href') === href) {
      resolve();

      return;
    }

    const link = document.createElement('link');

    link.rel = 'stylesheet';
    link.href = href;
    link.setAttribute(marker, '');
    link.addEventListener('load', () => {
      if (existing) {
        existing.remove();
      }

      resolve();
    });
    link.addEventListener('error', () => {
      link.remove();
      reject(new Error('The theme could not be loaded.'));
    });
    document.head.appendChild(link);
  });
}

/**
 * Set the palette. The key is a palette key, "contrast", "custom" or "omarchy".
 * href: the generated stylesheet the palette needs; lock: the one mode it has.
 */
export async function applyPalette(palette, { persist = true, href = null, lock = null } = {}) {
  if ((palette === 'custom' || palette === 'omarchy') && href) {
    try {
      await ensureStylesheet(href, palette === 'omarchy' ? 'data-omarchy-theme' : 'data-custom-theme');
    } catch (error) {
      syncPaletteSelects(root.dataset.palette);

      return;
    }
  }

  root.dataset.palette = palette;

  if (lock) {
    root.dataset.modeLocked = lock;
  } else {
    delete root.dataset.modeLocked;
  }

  root.dataset.theme = drawnMode(root.dataset.themeMode || 'system');

  if (persist) {
    writeCookie(PALETTE_COOKIE, palette);
  }

  syncPaletteSelects(palette);
  syncToggles(root.dataset.themeMode || 'system');
  announce('palette', persist);
}

/**
 * Follow Omarchy: when the window comes back into focus, ask whether the Omarchy
 * theme has changed since the page was drawn, and if so use the new colors. Only
 * while Follow Omarchy is the theme, and at most once a minute: a window that is
 * clicked in and out of does not ask the server each time.
 */
async function checkOmarchy() {
  const link = document.querySelector('link[data-omarchy-theme][data-status]');

  if (root.dataset.palette !== 'omarchy' || !link) {
    return;
  }

  const now = Date.now();

  if (omarchyAskedAt !== 0 && now - omarchyAskedAt < OMARCHY_EVERY_MS) {
    return;
  }

  omarchyAskedAt = now;

  try {
    const response = await fetch(link.dataset.status, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const status = await response.json();

    if (!status.available) {
      // The theme can no longer be read: the server draws the look for everyone instead.
      window.location.reload();

      return;
    }

    if (status.hash !== link.dataset.omarchyHash) {
      await ensureStylesheet(status.href, 'data-omarchy-theme');

      const fresh = document.querySelector('link[data-omarchy-theme]');

      fresh.dataset.omarchyHash = status.hash;
      fresh.dataset.status = link.dataset.status;
      root.dataset.modeLocked = status.mode;
      root.dataset.theme = status.mode;
      syncToggles(root.dataset.themeMode || 'system');
    }
  } catch (error) {
    // The page keeps the colors it has.
  }
}

/**
 * A table wider than its box scrolls sideways inside it. Such a box becomes a
 * named region in the tab order, so it can be scrolled from the keyboard; a box
 * that fits is left out of the tab order.
 */
function syncScrollRegions() {
  document.querySelectorAll('.table-wrap').forEach((box, index) => {
    const scrolls = box.scrollWidth > box.clientWidth + 1;

    if (scrolls) {
      const caption = box.querySelector('caption');

      if (caption && !caption.id) {
        caption.id = `table-caption-${index + 1}`;
      }

      box.setAttribute('tabindex', '0');
      box.setAttribute('role', 'region');

      if (caption) {
        box.setAttribute('aria-labelledby', caption.id);
      } else {
        box.setAttribute('aria-label', 'Table, scrolls sideways');
      }
    } else if (box.getAttribute('tabindex') === '0') {
      ['tabindex', 'role', 'aria-labelledby', 'aria-label'].forEach((name) => box.removeAttribute(name));
    }
  });
}

function init() {
  syncToggles(root.dataset.themeMode || 'system');

  // Follow the device while the mode is "system".
  deviceDark.addEventListener('change', () => {
    if (root.dataset.themeMode === 'system' && !lockedMode()) {
      root.dataset.theme = deviceDark.matches ? 'dark' : 'light';
    }
  });

  document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
      if (lockedMode()) {
        return;
      }

      const current = root.dataset.themeMode || 'system';

      applyMode(MODES[(MODES.indexOf(current) + 1) % MODES.length]);
    });
  });

  document.querySelectorAll('[data-palette-select]').forEach((select) => {
    select.addEventListener('change', () => {
      const option = select.options[select.selectedIndex];

      applyPalette(select.value, {
        href: option ? option.dataset.href || null : null,
        lock: option ? option.dataset.modeLocked || null : null,
      });
    });
  });

  window.addEventListener('focus', checkOmarchy);

  syncScrollRegions();

  // And again once the fonts are in: a table can become wider than its box only then, and it
  // would be left without the keyboard focus that lets it be scrolled.
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(syncScrollRegions);
  }

  let resizeTimer = null;

  window.addEventListener('resize', () => {
    window.clearTimeout(resizeTimer);
    resizeTimer = window.setTimeout(syncScrollRegions, 150);
  });
}

init();
