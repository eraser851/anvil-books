// Light/dark mode, palette and font switching.
//
// The server renders data-theme, data-palette, data-font-heading and
// data-font-body on <html> from cookies, so the page is right on first paint.
// This module changes those attributes when the person makes a choice, writes
// the cookies the server reads next time, and follows the device setting while
// the mode is "system".

const THEME_COOKIE = 'anvil_theme';
const PALETTE_COOKIE = 'anvil_palette';
const MODES = ['light', 'dark', 'system'];
const MODE_LABELS = { light: 'Light', dark: 'Dark', system: 'System' };

const root = document.documentElement;
const deviceDark = window.matchMedia('(prefers-color-scheme: dark)');

function writeCookie(name, value) {
  const secure = window.location.protocol === 'https:' ? '; secure' : '';

  document.cookie = `${name}=${encodeURIComponent(value)}; path=/; max-age=${60 * 60 * 24 * 365}; samesite=lax${secure}`;
}

function syncToggles(mode) {
  document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    const next = MODES[(MODES.indexOf(mode) + 1) % MODES.length];
    const label = button.querySelector('[data-theme-label]');

    if (label) {
      label.textContent = MODE_LABELS[mode];
    }

    button.setAttribute('aria-label', `Color mode: ${MODE_LABELS[mode].toLowerCase()}. Switch to ${MODE_LABELS[next].toLowerCase()}.`);
  });
}

/** Set the light/dark mode. "system" follows the device. */
export function applyMode(mode, persist = true) {
  if (!MODES.includes(mode)) {
    return;
  }

  root.dataset.themeMode = mode;
  root.dataset.theme = mode === 'system' ? (deviceDark.matches ? 'dark' : 'light') : mode;

  if (persist) {
    writeCookie(THEME_COOKIE, mode);
  }

  syncToggles(mode);
}

function syncPaletteSelects(palette) {
  document.querySelectorAll('[data-palette-select]').forEach((select) => {
    if (select.value !== palette && Array.from(select.options).some((option) => option.value === palette)) {
      select.value = palette;
    }
  });
}

/**
 * The custom palette's stylesheet is linked by the server only when the page
 * loads with that palette. Choosing it later adds the link here.
 */
function ensureCustomStylesheet(href) {
  return new Promise((resolve, reject) => {
    const existing = document.querySelector('link[data-custom-theme]');

    if (existing && existing.getAttribute('href') === href) {
      resolve();

      return;
    }

    if (existing) {
      existing.remove();
    }

    const link = document.createElement('link');

    link.rel = 'stylesheet';
    link.href = href;
    link.dataset.customTheme = '';
    link.addEventListener('load', () => resolve());
    link.addEventListener('error', () => reject(new Error('The custom theme could not be loaded.')));
    document.head.appendChild(link);
  });
}

/** Set the palette. The key is a palette key, "contrast" or "custom". */
export async function applyPalette(palette, { persist = true, href = null } = {}) {
  if (palette === 'custom' && href) {
    try {
      await ensureCustomStylesheet(href);
    } catch (error) {
      syncPaletteSelects(root.dataset.palette);

      return;
    }
  }

  root.dataset.palette = palette;

  if (persist) {
    writeCookie(PALETTE_COOKIE, palette);
  }

  syncPaletteSelects(palette);
}

function init() {
  syncToggles(root.dataset.themeMode || 'system');

  // Follow the device while the mode is "system".
  deviceDark.addEventListener('change', () => {
    if (root.dataset.themeMode === 'system') {
      root.dataset.theme = deviceDark.matches ? 'dark' : 'light';
    }
  });

  document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
      const current = root.dataset.themeMode || 'system';

      applyMode(MODES[(MODES.indexOf(current) + 1) % MODES.length]);
    });
  });

  document.querySelectorAll('[data-palette-select]').forEach((select) => {
    select.addEventListener('change', () => {
      const option = select.options[select.selectedIndex];

      applyPalette(select.value, { href: option ? option.dataset.href || null : null });
    });
  });
}

init();
