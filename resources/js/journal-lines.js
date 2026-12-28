// The lines of a journal entry or of the opening balances (resources/views/books/
// partials/entry-lines.blade.php): add and remove lines in the page and keep the
// totals under them as amounts are typed. Without this script the same buttons
// send the form back and the server draws it again, so nothing here is needed to
// post; the server checks everything again when the form is sent.
//
// Amounts are read as text into whole cents (never a floating-point number), as
// the server reads them: digits, an optional thousands comma, up to two decimals.
// Text that is not an amount counts as nothing here; the server names it.
// It changes text, attributes and classes only, never a style.
//
// Also: the reopen form's button says the date chosen (books/close/reopen).

const AMOUNT = /^\d{1,3}(,\d{3})*(\.\d{1,2})?$|^\d+(\.\d{1,2})?$|^\.\d{1,2}$/;

/** Whole cents from what was typed, or null when it is not an amount. */
function cents(text) {
  let value = String(text || '').trim();

  if (value === '') {
    return 0n;
  }

  const symbol = document.querySelector('[data-balance-bar]')?.dataset.symbol || '';

  if (symbol !== '' && value.startsWith(symbol)) {
    value = value.slice(symbol.length).trim();
  }

  if (!AMOUNT.test(value)) {
    return null;
  }

  const [whole, part = ''] = value.replace(/,/g, '').split('.');

  return BigInt(whole || '0') * 100n + BigInt((part + '00').slice(0, 2));
}

/** "1,234.56" from whole cents. */
function plain(amount) {
  const negative = amount < 0n;
  const value = negative ? -amount : amount;
  const whole = (value / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const part = (value % 100n).toString().padStart(2, '0');

  return `${negative ? '-' : ''}${whole}.${part}`;
}

function totals(table) {
  const bar = table.closest('form')?.querySelector('[data-balance-bar]');

  if (!bar) {
    return;
  }

  let debits = 0n;
  let credits = 0n;

  table.querySelectorAll('[data-line]').forEach((row) => {
    debits += cents(row.querySelector('[data-field="debit"]')?.value) ?? 0n;
    credits += cents(row.querySelector('[data-field="credit"]')?.value) ?? 0n;
  });

  const difference = debits > credits ? debits - credits : credits - debits;
  const nothingYet = debits === 0n && credits === 0n;
  const balanced = !nothingYet && difference === 0n;
  const symbol = bar.dataset.symbol || '';
  const set = (key, text) => {
    const node = bar.querySelector(`[data-key="${key}"]`);

    if (node) {
      node.textContent = text;
    }
  };

  set('debits', plain(debits));
  set('credits', plain(credits));
  set('difference', plain(difference));
  set('state', nothingYet
    ? 'No amounts yet.'
    : balanced
      ? 'Balanced: debits equal credits.'
      : `Out of balance by ${symbol}${plain(difference)}: ${debits > credits ? 'debits' : 'credits'} are more than ${debits > credits ? 'credits' : 'debits'}.`);

  bar.classList.toggle('ok', balanced);
  bar.classList.toggle('off', !nothingYet && !balanced);
  bar.querySelector('[data-state-icon="ok"]')?.toggleAttribute('hidden', !balanced);
  bar.querySelector('[data-state-icon="off"]')?.toggleAttribute('hidden', balanced);
}

/** Give every line its number again: ids, names, labels and the remove button. */
function renumber(table) {
  table.querySelectorAll('[data-line]').forEach((row, index) => {
    const n = index + 1;

    row.querySelectorAll('[id]').forEach((node) => {
      node.id = node.id.replace(/^l\d+-/, `l${n}-`);
    });
    row.querySelectorAll('label[for]').forEach((node) => {
      node.htmlFor = node.htmlFor.replace(/^l\d+-/, `l${n}-`);
      const hidden = node.querySelector('.visually-hidden');

      if (hidden) {
        hidden.textContent = `, line ${n}`;
      }
    });
    row.querySelectorAll('[name^="lines["]').forEach((node) => {
      node.name = node.name.replace(/^lines\[\d+\]/, `lines[${n}]`);
    });
    row.querySelectorAll('[aria-describedby]').forEach((node) => {
      node.setAttribute('aria-describedby', node.getAttribute('aria-describedby').replace(/\bl\d+-/g, `l${n}-`));
    });

    const number = row.querySelector('[data-line-no]');
    const name = row.querySelector('[data-line-name]');
    const remove = row.querySelector('[data-remove-line]');
    const removeName = row.querySelector('[data-remove-name]');

    if (number) {
      number.textContent = String(n);
    }

    if (name) {
      name.textContent = `Line ${n}`;
    }

    if (remove) {
      remove.value = String(n);
    }

    if (removeName) {
      removeName.textContent = `Remove line ${n}`;
    }
  });
}

/** Empty a line: its fields, and any mark the server left on it. */
function clear(row) {
  row.classList.remove('bad');
  row.querySelectorAll('.cell-error').forEach((node) => node.remove());
  row.querySelectorAll('input, textarea').forEach((node) => {
    node.value = '';
  });
  row.querySelectorAll('select').forEach((node) => {
    node.selectedIndex = 0;
  });
  row.querySelectorAll('[aria-invalid]').forEach((node) => {
    node.removeAttribute('aria-invalid');
    node.removeAttribute('aria-describedby');
  });
}

function addLine(table) {
  const rows = table.querySelectorAll('[data-line]');
  const last = rows[rows.length - 1];

  if (!last) {
    return;
  }

  const row = last.cloneNode(true);
  clear(row);
  last.after(row);
  renumber(table);
  row.querySelector('select')?.focus();
}

function removeLine(table, row) {
  if (table.querySelectorAll('[data-line]').length <= 2) {
    clear(row);
  } else {
    const next = row.nextElementSibling || row.previousElementSibling;
    row.remove();
    next?.querySelector('select')?.focus();
  }

  renumber(table);
  totals(table);
}

function start(table) {
  const form = table.closest('form');

  if (!form) {
    return;
  }

  form.querySelectorAll('[data-update-totals]').forEach((button) => button.setAttribute('hidden', ''));

  form.addEventListener('click', (event) => {
    const add = event.target.closest('[data-add-line]');
    const remove = event.target.closest('[data-remove-line]');

    if (add) {
      event.preventDefault();
      addLine(table);
    } else if (remove && table.contains(remove)) {
      event.preventDefault();
      removeLine(table, remove.closest('[data-line]'));
    }
  });

  table.addEventListener('input', (event) => {
    if (event.target.matches('[data-field="debit"], [data-field="credit"]')) {
      totals(table);
    }
  });

  totals(table);
}

function reopenButton(select) {
  const button = select.form?.querySelector('[data-reopen-button]');

  if (!button) {
    return;
  }

  const show = () => {
    const option = select.options[select.selectedIndex];
    button.textContent = option && option.value !== 'nothing' ? `Reopen to ${option.text}` : 'Reopen every date';
  };

  select.addEventListener('change', show);
  show();
}

document.querySelectorAll('[data-entry-lines]').forEach(start);
document.querySelectorAll('[data-reopen-to]').forEach(reopenButton);
