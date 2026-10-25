// Settings > Appearance: live choices and the custom theme preview.
//
// Mode, palette and font choices apply to the page straight away (Save keeps
// them). For a custom theme, the server works out the full set of colors, so
// the colors are always the same ones that are saved and checked for contrast.
// This script asks the server for them and sets them on the two preview panels
// with element.style.setProperty. That is the CSS object model, which the
// Content Security Policy allows; there are no inline style attributes.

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
  const input = form.querySelector(`input[name="${name}"]:checked`);

  return input ? input.value : '';
}

function setRadio(form, name, value) {
  const input = form.querySelector(`input[name="${name}"][value="${value}"]`);

  if (input) {
    input.checked = true;
  }
}

function init(form) {
  const customFields = form.querySelector('[data-custom-fields]');
  const accent = form.querySelector('[data-hex="accent"]');
  const accentPicker = form.querySelector('[data-color-picker="accent"]');
  const sidebar = form.querySelector('[data-hex="sidebar"]');
  const sidebarPicker = form.querySelector('[data-color-picker="sidebar"]');
  const heading = form.querySelector('[name="heading"]');
  const startFrom = form.querySelector('[data-start-from]');
  const panels = form.querySelectorAll('[data-preview-mode]');
  const note = form.querySelector('[data-preview-note]');
  const adjustments = form.querySelector('[data-preview-adjustments]');
  const used = form.querySelector('[data-preview-used]');
  const problem = form.querySelector('[data-preview-problem]');
  const presets = JSON.parse(form.dataset.presets || '{}');
  const previewUrl = form.dataset.previewUrl;

  let lastTokens = null;
  let timer = null;
  let request = null;

  function showCustomFields() {
    if (customFields) {
      customFields.hidden = checked(form, 'palette') !== 'custom';
    }
  }

  function apply(data) {
    lastTokens = data;

    const headingOverride = root.dataset.fontHeading && root.dataset.fontHeading !== 'theme';

    panels.forEach((panel) => {
      const mode = panel.dataset.previewMode;
      const tokens = data[mode];

      if (!tokens) {
        return;
      }

      Object.entries(tokens).forEach(([name, value]) => {
        if (name === 'font-heading' && headingOverride) {
          panel.style.removeProperty('--font-heading');

          return;
        }

        panel.style.setProperty(`--${name}`, value);
      });

      panel.style.setProperty('color-scheme', mode);
    });

    if (used) {
      used.textContent = `Accent in use: ${data.light['accent']} in light mode, ${data.dark['accent']} in dark mode.`;
    }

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
      showCustomFields();

      if (input.value !== 'custom') {
        applyPalette(input.value, { persist: false });
      }
    });
  });

  form.querySelectorAll('input[name="theme"]').forEach((input) => {
    input.addEventListener('change', () => applyMode(input.value, false));
  });

  const fontHeading = form.querySelector('[name="font_heading"]');
  const fontBody = form.querySelector('[name="font_body"]');

  if (fontHeading) {
    fontHeading.addEventListener('change', () => {
      root.dataset.fontHeading = fontHeading.value;

      if (lastTokens) {
        apply(lastTokens);
      }
    });
  }

  if (fontBody) {
    fontBody.addEventListener('change', () => {
      root.dataset.fontBody = fontBody.value;
    });
  }

  showCustomFields();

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
