// Settings > Branding: the accent color picker and its hex field stay in step.
//
// The form works without this script (the hex field is the one that is sent);
// the script only saves typing a value by hand.

const HEX = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i;

function normalizeHex(value) {
  let digits = value.trim().replace(/^#/, '').toLowerCase();

  if (digits.length === 3) {
    digits = digits.split('').map((digit) => digit + digit).join('');
  }

  return `#${digits}`;
}

function init(form) {
  const picker = form.querySelector('[data-color-picker="accent"]');
  const text = form.querySelector('[data-hex="accent"]');

  if (!picker || !text) {
    return;
  }

  picker.addEventListener('input', () => {
    text.value = picker.value;
  });

  text.addEventListener('input', () => {
    if (HEX.test(text.value.trim())) {
      picker.value = normalizeHex(text.value);
    }
  });
}

document.querySelectorAll('[data-branding-form]').forEach(init);
