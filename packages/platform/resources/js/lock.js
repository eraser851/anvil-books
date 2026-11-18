// The app lock's page script (Settings > Security; see Anvil\Platform\Lock\AppLock).
//
// The lock is decided on the server: a request after the minutes without use
// finds the lock page. Without this script the page already on screen stays
// visible until the next click. With it, the page moves to the lock page when
// the time is up, so an unattended screen does not keep showing the books.
//
// It waits the seconds the page was given, then asks the server how long is
// left (another tab may have been used meanwhile); asking does not count as
// use. When nothing is left, it goes to the lock page. It sends nothing else
// and keeps nothing.
(() => {
  const data = document.querySelector('[data-app-lock]');

  if (!data) {
    return;
  }

  const statusUrl = data.dataset.lockStatus;
  const lockUrl = data.dataset.lockPage;
  const first = Number.parseInt(data.dataset.lockIn ?? '', 10);

  if (!statusUrl || !lockUrl || !Number.isFinite(first)) {
    return;
  }

  // A minute between questions at most, and a second after the time is up at least.
  const later = (seconds) => window.setTimeout(ask, Math.min(Math.max(seconds, 0) + 1, 3600) * 1000);

  async function ask() {
    try {
      const response = await fetch(statusUrl, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        cache: 'no-store',
      });

      // Signed out meanwhile (or the session ended): the lock page sends to the sign-in page.
      if (response.status === 401 || response.status === 419) {
        window.location.assign(lockUrl);

        return;
      }

      if (!response.ok) {
        later(60);

        return;
      }

      const status = await response.json();

      if (status.locked) {
        window.location.assign(lockUrl);
      } else if (typeof status.seconds_left === 'number') {
        later(status.seconds_left);
      }
      // The lock was turned off meanwhile: nothing more to do on this page.
    } catch {
      // The server cannot be reached (the desktop app was closed, say): ask again in a minute.
      later(60);
    }
  }

  later(first);
})();
