// The setup wizard's time zone list (the "Your business" step): start it at this
// browser's own time zone, and say in the hint where it came from.
//
// The server marks the list with data-timezone-propose only until a zone has been
// chosen, so a choice already made is never changed. Without this script the list
// stays at UTC and the hint asks for a choice. A browser that names a zone the
// server's list does not have (an older name for the same place) changes nothing.
// It sets a value and text only, never a style.

function browserZone() {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
  } catch (error) {
    return '';
  }
}

function propose(select) {
  const zone = browserZone();
  const option = Array.from(select.options).find((item) => item.value === zone);

  if (!option) {
    return;
  }

  select.value = zone;

  const help = document.querySelector('[data-timezone-help]');
  const words = select.dataset.timezoneProposed;

  if (help && words) {
    help.textContent = words.replace('{zone}', option.textContent.trim());
  }
}

document.querySelectorAll('select[data-timezone-propose]').forEach(propose);
