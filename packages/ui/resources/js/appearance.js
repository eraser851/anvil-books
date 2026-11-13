// Settings > Appearance: live choices, the preview and the custom theme.
//
// Mode, palette and font choices apply to the page straight away (Save keeps
// them). The Preview shows the chosen theme in both modes (or its one mode) with
// its accent ramp: for a shipped theme the preview boxes simply carry its
// data-palette, so the stylesheet draws them. For a custom theme, the server works
// out the full set of colors, so the colors are always the same ones that are
// saved and checked for contrast. This script asks the server for them and sets
// them on the preview boxes with element.style.setProperty. That is the CSS object
// model, which the Content Security Policy allows; there are no inline style
// attributes.
//
// A theme with one mode only (Terminal, Hearth, Follow Omarchy) switches the mode
// radios off, with the reason tied to them, and keeps the person's own choice for
// when another theme is chosen. Choosing Custom after such a theme gives the mode
// choice back: Custom is not drawn on the page until it is saved, so the page goes
// to the theme its card names (the person's saved Custom colors, or else a theme
// with both modes) instead of staying locked in the dark one.
//
// The form stays in step with the sidebar. When it opens it reads the theme and
// the mode the page is drawn with, and it reads them again whenever the sidebar's
// Theme list or Mode button changes them ("anvil:look", from theme.js), so Save
// never posts an older choice back over a newer one.

import { applyMode, applyPalette } from './theme.js';

const HEX = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i;
const root = document.documentElement;

function normalizeHex(value) {
  let digits = value.trim().replace(/^#/, '').toLowerCase();

  if (digits.length === 3) {
    digits = digits.split('').map((digit) => digit + digit).join('');
  }

  return `#${digits}`;
}

function checked(form, name) {
  const input = form.querySelector(`input[type="radio"][name="${name}"]:checked`);

  return input ? input.value : '';
}

function setRadio(form, name, value) {
  const input = form.querySelector(`input[type="radio"][name="${name}"][value="${value}"]`);

  if (input) {
    input.checked = true;
  }
}

function init(form) {
  const customFields = form.querySelector('[data-custom-fields]');
  const omarchyPanel = form.querySelector('[data-omarchy-panel]');
  const accent = form.querySelector('[data-hex="accent"]');
  const accentPicker = form.querySelector('[data-color-picker="accent"]');
  const sidebar = form.querySelector('[data-hex="sidebar"]');
  const sidebarPicker = form.querySelector('[data-color-picker="sidebar"]');
  const heading = form.querySelector('[name="heading"]');
  const startFrom = form.querySelector('[data-start-from]');
  const boxes = form.querySelectorAll('[data-preview-mode]');
  const previewTitle = form.querySelector('[data-preview-title]');
  const previewModes = form.querySelector('[data-preview-modes]');
  const note = form.querySelector('[data-preview-note]');
  const adjustments = form.querySelector('[data-preview-adjustments]');
  const problem = form.querySelector('[data-preview-problem]');
  const modeFieldset = form.querySelector('[data-mode-fieldset]');
  const modeNote = form.querySelector('[data-mode-note]');
  const ownModeInput = form.querySelector('[data-own-mode]');
  const presets = JSON.parse(form.dataset.presets || '{}');
  const previewUrl = form.dataset.previewUrl;

  let lastTokens = null;
  let timer = null;
  let request = null;
  let ownMode = ownModeInput ? ownModeInput.value : 'system';

  const chosenCard = () => form.querySelector('input[name="palette"]:checked');

  /** The Custom colors set on the preview boxes, removed again when another theme is chosen. */
  function clearCustomTokens() {
    boxes.forEach((box) => {
      Array.from(box.style).forEach((name) => box.style.removeProperty(name));
    });
  }

  function applyCustomTokens(data) {
    lastTokens = data;

    if (checked(form, 'palette') !== 'custom') {
      return;
    }

    const headingOverride = root.dataset.fontHeading && root.dataset.fontHeading !== 'theme';

    boxes.forEach((box) => {
      const mode = box.dataset.previewMode;
      const tokens = data[mode];

      if (!tokens) {
        return;
      }

      Object.entries(tokens).forEach(([name, value]) => {
        if (name === 'font-heading' && headingOverride) {
          box.style.removeProperty('--font-heading');

          return;
        }

        box.style.setProperty(`--${name}`, value);
      });

      box.style.setProperty('color-scheme', mode);
    });
  }

  function apply(data) {
    applyCustomTokens(data);

    if (note && adjustments) {
      adjustments.replaceChildren(
        ...data.adjustments.map((message) => {
          const item = document.createElement('li');

          item.textContent = message;

          return item;
        }),
      );
      note.hidden = data.adjustments.length === 0;
    }

    if (problem) {
      problem.hidden = true;
    }
  }

  function query() {
    const params = new URLSearchParams();

    params.set('accent', accent.value.trim());

    if (sidebar.value.trim() !== '') {
      params.set('sidebar', sidebar.value.trim());
    }

    params.set('tone', checked(form, 'tone'));
    params.set('heading', heading.value);
    params.set('corners', checked(form, 'corners'));

    return params;
  }

  async function refresh() {
    const accentOk = HEX.test(accent.value.trim());
    const sidebarOk = sidebar.value.trim() === '' || HEX.test(sidebar.value.trim());

    if (!accentOk || !sidebarOk) {
      if (problem) {
        problem.textContent = 'Enter a color like #1d5fbf. The preview keeps the last valid colors.';
        problem.hidden = false;
      }

      return;
    }

    if (request) {
      request.abort();
    }

    request = new AbortController();

    try {
      const response = await fetch(`${previewUrl}?${query().toString()}`, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        signal: request.signal,
      });

      if (!response.ok) {
        throw new Error('Preview failed.');
      }

      apply(await response.json());
    } catch (error) {
      if (error.name === 'AbortError') {
        return;
      }

      if (problem) {
        problem.textContent = 'The preview could not be updated. Your choices can still be saved.';
        problem.hidden = false;
      }
    }
  }

  function schedule() {
    window.clearTimeout(timer);
    timer = window.setTimeout(refresh, 150);
  }

  /** The mode radios: off, with the reason, for a one-mode theme; the person's own choice otherwise. */
  function syncMode(card) {
    if (!modeFieldset) {
      return;
    }

    const lock = card ? card.dataset.modeLocked || null : null;

    modeFieldset.disabled = Boolean(lock);

    if (lock) {
      const own = form.querySelector(`input[type="radio"][name="theme"][value="${ownMode}"]`);

      setRadio(form, 'theme', lock);

      if (modeNote) {
        modeNote.textContent = (card.dataset.lockNote || '').replace('{own}', own ? own.dataset.label : ownMode);
        modeNote.hidden = false;
      }

      modeFieldset.setAttribute('aria-describedby', 'mode-note');
    } else {
      setRadio(form, 'theme', ownMode);

      if (modeNote) {
        modeNote.hidden = true;
      }

      modeFieldset.removeAttribute('aria-describedby');
    }
  }

  /**
   * Read the page's own theme and mode into the form. what: 'palette', 'mode', or
   * both when left out. A theme that has no card here (none is drawn without one)
   * leaves the cards as they are.
   */
  function readPage(what) {
    if (what !== 'mode') {
      const card = form.querySelector(`input[type="radio"][name="palette"][value="${root.dataset.palette}"]`);

      if (card) {
        card.checked = true;
      }
    }

    if (what !== 'palette') {
      ownMode = root.dataset.themeMode || ownMode;

      if (ownModeInput) {
        ownModeInput.value = ownMode;
      }
    }

    showChosen();
  }

  /** The preview boxes, its title and the panels that belong to the chosen theme. */
  function showChosen() {
    const card = chosenCard();
    const key = card ? card.value : root.dataset.palette;
    const lock = card ? card.dataset.modeLocked || null : null;

    if (customFields) {
      customFields.hidden = key !== 'custom';
    }

    if (omarchyPanel) {
      omarchyPanel.hidden = key !== 'omarchy';
    }

    if (key !== 'custom') {
      clearCustomTokens();
    }

    boxes.forEach((box) => {
      box.dataset.palette = key;
      box.hidden = Boolean(lock) && box.dataset.previewMode !== lock;
    });

    if (key === 'custom' && lastTokens) {
      applyCustomTokens(lastTokens);
    }

    if (previewTitle && card) {
      previewTitle.textContent = `How ${card.dataset.label} looks`;
    }

    if (previewModes) {
      previewModes.textContent = lock ? (lock === 'dark' ? 'Dark only.' : 'Light only.') : 'Light and dark.';
    }

    syncMode(card);
  }

  // Color picker and hex field stay in step.
  [[accent, accentPicker], [sidebar, sidebarPicker]].forEach(([text, picker]) => {
    if (!text || !picker) {
      return;
    }

    picker.addEventListener('input', () => {
      text.value = picker.value;
      schedule();
    });

    text.addEventListener('input', () => {
      if (HEX.test(text.value.trim())) {
        picker.value = normalizeHex(text.value);
      }

      schedule();
    });
  });

  form.querySelectorAll('input[name="tone"], input[name="corners"], [name="heading"]').forEach((input) => {
    input.addEventListener('change', schedule);
  });

  // "Start from" copies a theme's choices into the fields.
  if (startFrom) {
    // The control only works with the script, so it is hidden until the script runs.
    const field = startFrom.closest('[data-start-from-field]');

    if (field) {
      field.hidden = false;
    }

    startFrom.addEventListener('change', () => {
      const preset = presets[startFrom.value];

      if (!preset) {
        return;
      }

      accent.value = preset.accent;
      accentPicker.value = preset.accent;
      sidebar.value = preset.sidebar || '';

      if (preset.sidebar) {
        sidebarPicker.value = preset.sidebar;
      }

      setRadio(form, 'tone', preset.tone);
      heading.value = preset.heading;
      setRadio(form, 'corners', preset.corners);
      schedule();
    });
  }

  // Palette, mode and font choices apply to the page as they are made.
  form.querySelectorAll('input[name="palette"]').forEach((input) => {
    input.addEventListener('change', () => {
      showChosen();

      if (input.value !== 'custom') {
        applyPalette(input.value, { persist: false, href: input.dataset.href || null, lock: input.dataset.modeLocked || null });
      } else if (root.dataset.modeLocked && input.dataset.pagePalette) {
        // Leaving a one-mode theme for Custom: the page leaves it too, so light or dark can be chosen again.
        applyPalette(input.dataset.pagePalette, { persist: false, href: input.dataset.pageHref || null, lock: null });
      }
    });
  });

  form.querySelectorAll('input[type="radio"][name="theme"]').forEach((input) => {
    input.addEventListener('change', () => {
      if (modeFieldset && modeFieldset.disabled) {
        return;
      }

      ownMode = input.value;

      if (ownModeInput) {
        ownModeInput.value = ownMode;
      }

      applyMode(input.value, false);
    });
  });

  const fontHeading = form.querySelector('[name="font_heading"]');
  const fontBody = form.querySelector('[name="font_body"]');

  if (fontHeading) {
    fontHeading.addEventListener('change', () => {
      root.dataset.fontHeading = fontHeading.value;

      if (lastTokens) {
        applyCustomTokens(lastTokens);
      }
    });
  }

  if (fontBody) {
    fontBody.addEventListener('change', () => {
      root.dataset.fontBody = fontBody.value;
    });
  }

  // The sidebar's Theme list or Mode button changed the look (a choice the form itself
  // makes is not kept in a cookie, and is already in the form).
  document.addEventListener('anvil:look', (event) => {
    if (event.detail && event.detail.persist) {
      readPage(event.detail.kind);
    }
  });

  // When the form opens, and when the browser brings the page back from its history with
  // the form as it was left: read what the page is drawn with. A form that came back with
  // errors keeps what was chosen, so it can be corrected.
  if (form.hasAttribute('data-keep-choices')) {
    showChosen();
  } else {
    readPage();
  }

  window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
      readPage();
    }
  });

  if (form.dataset.initial) {
    apply(JSON.parse(form.dataset.initial));
  } else {
    refresh();
  }
}

const form = document.querySelector('[data-appearance-form]');

if (form) {
  init(form);
}
