// Runs in the page head, before the first paint, as a separate file because
// the Content Security Policy does not allow inline scripts.
//
// The server cannot know the device's light or dark setting, so when the
// person's choice is "system" it renders light and this script corrects it
// before anything is drawn. It has no imports, so it can load as a plain script.
(function () {
  var root = document.documentElement;

  if (root.getAttribute('data-theme-mode') !== 'system') {
    return;
  }

  var dark = false;

  try {
    dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
  } catch (error) {
    dark = false;
  }

  root.setAttribute('data-theme', dark ? 'dark' : 'light');
})();
