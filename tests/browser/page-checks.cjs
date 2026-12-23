// What the browser test measures inside a page (see accessibility.cjs). Each
// function runs in the page through Playwright's page.evaluate, so it may use only
// the page's own globals.

'use strict';

/**
 * Layout: sideways scroll of the page, anything cut off at the window's edge, a
 * stacked table wider than its box, a button's word broken across lines, and
 * controls or text that are cut.
 *
 * @returns {{overflow: number, culprit: string, outside: string[], cut: string[], spilled: string[]}}
 */
function layout() {
  const root = document.documentElement;
  const vw = root.clientWidth;
  const desc = (el) => {
    const cls = typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
    const name = el.getAttribute('name') ? `[name="${el.getAttribute('name')}"]` : '';
    return `${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''}${cls}${name}`;
  };
  const visible = (el) => el.getClientRects().length > 0 && el.checkVisibility({ visibilityProperty: true });
  const hiddenText = (el) => {
    for (let a = el; a && a !== document.body; a = a.parentElement) {
      if (getComputedStyle(a).clipPath === 'inset(50%)' || a.matches('.visually-hidden, .skip-link')) return true;
    }
    return false;
  };
  const ownText = (el) => [...el.childNodes].filter((n) => n.nodeType === 3).map((n) => n.textContent).join('').replace(/\s+/g, ' ').trim();

  const overflow = root.scrollWidth - root.clientWidth;
  let culprit = '';
  if (overflow > 0) {
    let right = vw;
    for (const el of document.body.querySelectorAll('*')) {
      const r = el.getBoundingClientRect();
      if (r.width > 0 && r.right > right + 0.5 && !hiddenText(el)) { right = r.right; culprit = `${desc(el)} reaches ${Math.round(r.right)} px`; }
    }
  }

  // Anything that reaches past the window's edge. The pages clip sideways overflow
  // (overflow-x: clip on html and body, so the page never scrolls sideways), so a
  // box that is too wide is cut off instead: report the outermost such element. A
  // box inside its own sideways-scrolling container (a wide table) is fine.
  const scroller = (el) => {
    for (let a = el.parentElement; a && a !== document.body; a = a.parentElement) {
      const o = getComputedStyle(a).overflowX;
      if (o === 'auto' || o === 'scroll') return a;
    }
    return null;
  };
  const outside = [];
  for (const el of document.body.querySelectorAll('*')) {
    if (['SCRIPT', 'STYLE', 'TEMPLATE', 'OPTION'].includes(el.tagName)) continue;
    const r = el.getBoundingClientRect();
    if (r.width <= 0 || r.height <= 0 || (r.left >= -1 && r.right <= vw + 1)) continue;
    if (!visible(el) || hiddenText(el)) continue;
    const box = scroller(el);
    if (box) { const b = box.getBoundingClientRect(); if (b.left >= -1 && b.right <= vw + 1) continue; }
    const p = el.parentElement;
    if (p && p !== document.body) { const pr = p.getBoundingClientRect(); if ((pr.left < -1 || pr.right > vw + 1) && visible(p) && !hiddenText(p) && !scroller(p)) continue; }
    outside.push(`${desc(el)} spans ${Math.round(r.left)} to ${Math.round(r.right)} px of ${vw}`);
  }

  // A wide table drawn as stacked blocks (.rtable on a narrow page) has no reason to be wider than its
  // box: a cell past the table's edge is cut, or hidden until its box is scrolled, though the box may
  // scroll (above). A table drawn as a table may be wider than its box and scroll there.
  for (const table of document.querySelectorAll('table.rtable')) {
    if (!visible(table) || hiddenText(table) || getComputedStyle(table).display !== 'block') continue;
    const edge = table.getBoundingClientRect().right;
    const past = [...table.querySelectorAll('td, th')].filter((c) => visible(c) && !hiddenText(c) && !c.closest('thead') && c.getBoundingClientRect().right > edge + 1);
    if (past.length) outside.push(`${desc(table)} is stacked, and ${past.length} of its cells reach past it: ${desc(past[0])} "${past[0].textContent.replace(/\s+/g, ' ').trim().slice(0, 30)}" by ${Math.round(past[0].getBoundingClientRect().right - edge)} px`);
  }

  // A word of a button broken across two lines ("Remov" and "e"): the button is narrower than its own words,
  // though nothing reaches past anything.
  for (const el of document.querySelectorAll('button, .button')) {
    if (!visible(el) || hiddenText(el)) continue;
    const texts = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
    for (let node = texts.nextNode(); node; node = texts.nextNode()) {
      if (!node.parentElement || hiddenText(node.parentElement)) continue;
      for (const word of node.textContent.matchAll(/[\p{L}\p{N}]+/gu)) {
        const range = document.createRange();
        range.setStart(node, word.index);
        range.setEnd(node, word.index + word[0].length);
        const tops = new Set([...range.getClientRects()].filter((r) => r.width > 0).map((r) => Math.round(r.top)));
        if (tops.size > 1) outside.push(`${desc(el)} breaks its word "${word[0]}" across ${tops.size} lines`);
      }
    }
  }

  // A control whose own text does not fit inside it.
  const ctx = document.createElement('canvas').getContext('2d');
  const width = (text, s) => { ctx.font = `${s.fontStyle} ${s.fontWeight} ${s.fontSize} ${s.fontFamily}`; return ctx.measureText(text).width; };
  const cut = [];
  for (const el of document.querySelectorAll('input, select, textarea, button, .button')) {
    if (!visible(el) || hiddenText(el)) continue;
    const s = getComputedStyle(el);
    const type = el.tagName === 'SELECT' ? 'select' : el.tagName === 'INPUT' ? (el.getAttribute('type') || 'text').toLowerCase() : el.tagName === 'TEXTAREA' ? 'textarea' : 'button';
    if (['hidden', 'checkbox', 'radio', 'color', 'range', 'file', 'textarea'].includes(type)) continue;
    const room = el.clientWidth - parseFloat(s.paddingLeft) - parseFloat(s.paddingRight);
    let shown = ''; let need = 0;
    if (type === 'select') {
      const o = el.options[el.selectedIndex];
      shown = o ? o.text.trim() : '';
      need = width(shown, s) + 21; // the arrow
    } else if (type === 'button') {
      shown = el.textContent.replace(/\s+/g, ' ').trim();
      need = el.scrollWidth > el.clientWidth + 1 ? room + 2 : 0;
    } else {
      // A text field's own words are its placeholder. What someone typed, or a bank's
      // text, may run past the end of the field and scroll inside it, as in any field.
      shown = type === 'password' || el.value ? '' : (el.placeholder || '');
      need = width(shown, s) + 1;
    }
    if (shown && need > room + 0.5) cut.push(`${desc(el)} "${shown.slice(0, 40)}" needs ${Math.ceil(need)} px, has ${Math.floor(room)} px`);
  }

  // Text that runs out of its own box (a box that scrolls on purpose is fine).
  const spilled = [];
  for (const el of document.body.querySelectorAll('*')) {
    if (el instanceof SVGElement || ['SELECT', 'OPTION', 'INPUT', 'TEXTAREA', 'SCRIPT'].includes(el.tagName)) continue;
    const own = ownText(el);
    if (!own || !visible(el) || hiddenText(el)) continue;
    const s = getComputedStyle(el);
    if (s.display === 'inline' || s.display === 'contents' || s.overflowX === 'auto' || s.overflowX === 'scroll') continue;
    if (el.scrollWidth > el.clientWidth + 1 && el.clientWidth > 0) spilled.push(`${desc(el)} "${own.slice(0, 40)}" ${el.scrollWidth} > ${el.clientWidth} px`);
  }
  return { overflow, culprit, outside, cut, spilled };
}

/**
 * The focus indicator of the element that has focus: what draws it, how wide it
 * is, and its contrast with what is behind it (the outline sits outside the
 * element, on its parent's background).
 */
function focusState() {
  const parse = (c) => {
    if (!c || c === 'transparent') return null;
    const m = c.match(/rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)/);
    return m ? [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : (m[4].endsWith('%') ? parseFloat(m[4]) / 100 : +m[4])] : null;
  };
  const over = (top, bottom) => [0, 1, 2].map((i) => top[i] * top[3] + bottom[i] * (1 - top[3])).concat(1);
  const lum = ([r, g, b]) => { const f = (v) => { v /= 255; return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b); };
  const ratio = (a, b) => { const [hi, lo] = [lum(a), lum(b)].sort((x, y) => y - x); return (hi + 0.05) / (lo + 0.05); };
  const hex = (c) => '#' + c.slice(0, 3).map((v) => Math.round(v).toString(16).padStart(2, '0')).join('');
  const bgOf = (el) => {
    const layers = [];
    for (let a = el; a; a = a.parentElement) {
      const c = parse(getComputedStyle(a).backgroundColor);
      if (c && c[3] > 0) { layers.push(c); if (c[3] >= 1) break; }
    }
    let bg = [255, 255, 255, 1];
    for (const l of layers.reverse()) bg = over(l, bg);
    return bg;
  };
  const el = document.activeElement;
  if (!el || el === document.body || el === document.documentElement) return null;
  const shown = el.matches('.palette-card input') && el.nextElementSibling ? el.nextElementSibling : el;
  const s = getComputedStyle(shown);
  const r = shown.getBoundingClientRect();
  const chosen = el.tagName === 'SELECT' && el.selectedIndex >= 0 ? el.options[el.selectedIndex].text : '';
  const text = (el.getAttribute('aria-label') || chosen || (el.tagName === 'INPUT' ? '' : el.textContent) || el.value || el.getAttribute('name') || '').replace(/\s+/g, ' ').trim().slice(0, 40);
  const cls = typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
  const target = `${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''}${cls}${el.getAttribute('name') ? `[name="${el.getAttribute('name')}"]` : ''}${el.getAttribute('type') ? `[type="${el.getAttribute('type')}"]` : ''}`;
  let color = null; let px = 0; let kind = 'nothing';
  if (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) {
    color = parse(s.outlineColor); px = parseFloat(s.outlineWidth); kind = `outline ${s.outlineWidth}`;
  } else if (s.boxShadow && s.boxShadow !== 'none') {
    const m = s.boxShadow.match(/(rgba?\([^)]*\))\s+0px\s+0px\s+0px\s+([\d.]+)px/);
    if (m) { color = parse(m[1]); px = parseFloat(m[2]); kind = `ring ${m[2]}px (box-shadow)`; }
  }
  const behind = bgOf(shown.parentElement || shown);
  const c = color ? over(color, behind) : null;
  return {
    target, text, kind, width: px, color: c ? hex(c) : null, behind: hex(behind), ratio: c ? ratio(c, behind) : 0,
    zero: r.width === 0 && r.height === 0,
    key: `${target}|${text}|${Math.round(r.left + window.scrollX)},${Math.round(r.top + window.scrollY)}`,
  };
}

/**
 * What axe cannot see (plan R8, step 4):
 *  - every error message tied to its field: a visible .error (or .cell-error, a line's own
 *    message in the entry form) has an id that a control
 *    or its fieldset names in aria-describedby, a control marked aria-invalid names a
 *    visible error, and a control's own error is announced with it;
 *  - error summaries link to their fields (BM18): each message in a danger notice's
 *    list is a link to an element on the page that can take focus;
 *  - the skip link and the landmarks: one main, a skip link to it as the first stop,
 *    and no visible text outside the landmarks (header, nav, main, aside, footer);
 *  - targets of at least 24 by 24 CSS pixels (WCAG 2.5.8), a checkbox or radio
 *    through its label, or enough space around a smaller one; a link inside a
 *    sentence is exempt.
 *
 * @returns {{untied: string[], summaries: string[], landmarks: string[], targets: string[]}}
 */
function gaps() {
  const visible = (el) => el && el.getClientRects().length > 0 && el.checkVisibility({ visibilityProperty: true });
  const desc = (el) => {
    const name = el.getAttribute('name') ? `[name="${el.getAttribute('name')}"]` : '';
    return `${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''}${name}`;
  };
  const ids = (el, attr) => (el.getAttribute(attr) || '').split(/\s+/).filter(Boolean);
  const untied = [];
  const describers = [...document.querySelectorAll('[aria-describedby]')];

  for (const error of document.querySelectorAll('.error, .cell-error')) {
    if (!visible(error)) continue;
    const text = error.textContent.replace(/\s+/g, ' ').trim().slice(0, 50);
    if (!error.id) { untied.push(`.error "${text}" has no id`); continue; }
    const owners = describers.filter((el) => ids(el, 'aria-describedby').includes(error.id));
    if (owners.length === 0) { untied.push(`#${error.id} "${text}" is named by no field's aria-describedby`); continue; }
    for (const owner of owners) {
      if (owner.matches('input:not([type="radio"]):not([type="checkbox"]), select, textarea') && owner.getAttribute('aria-invalid') !== 'true') {
        untied.push(`${desc(owner)} names #${error.id} but is not aria-invalid`);
      }
    }
  }

  for (const control of document.querySelectorAll('[aria-invalid="true"]')) {
    if (!visible(control)) continue;
    const named = ids(control, 'aria-describedby').map((id) => document.getElementById(id)).filter((el) => el && el.matches('.error, .cell-error') && visible(el));
    if (named.length === 0) untied.push(`${desc(control)} is aria-invalid but names no visible error`);
  }

  const summaries = [];
  for (const list of document.querySelectorAll('.notice.danger ul')) {
    if (!visible(list)) continue;
    for (const item of list.querySelectorAll(':scope > li')) {
      const text = item.textContent.replace(/\s+/g, ' ').trim().slice(0, 50);
      const link = item.querySelector('a[href^="#"]');
      if (!link) { summaries.push(`"${text}" is not a link to its field`); continue; }
      const target = document.getElementById(decodeURIComponent(link.getAttribute('href').slice(1)));
      if (!target) { summaries.push(`"${text}" links to ${link.getAttribute('href')}, which is not on the page`); continue; }
      const focusable = target.matches('input, select, textarea, button, a[href], summary, [tabindex]') && !target.disabled;
      if (!focusable || !visible(target.matches('.visually-hidden') ? target.closest('label') : target)) summaries.push(`"${text}" links to ${desc(target)}, which cannot take focus`);
    }
  }

  const landmarks = [];
  const mains = [...document.querySelectorAll('main, [role="main"]')];
  if (mains.length !== 1) landmarks.push(`${mains.length} main landmarks`);
  const skip = document.querySelector('a.skip-link');
  if (!skip) landmarks.push('no skip link');
  else {
    const target = document.getElementById((skip.getAttribute('href') || '').replace(/^#/, ''));
    if (!target || !target.matches('main, [role="main"]')) landmarks.push(`the skip link points to ${skip.getAttribute('href')}, not to main`);
    const first = [...document.querySelectorAll('a[href], button, input, select, textarea, summary, [tabindex]')].find((el) => el.tabIndex >= 0 && !el.disabled && el.type !== 'hidden');
    if (first !== skip) landmarks.push('the skip link is not the first stop');
  }
  const LANDMARK = 'header, nav, main, aside, footer, [role="banner"], [role="navigation"], [role="main"], [role="complementary"], [role="contentinfo"], [role="region"], .skip-link';
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const outside = new Set();
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    if (!node.textContent.trim()) continue;
    const parent = node.parentElement;
    if (!parent || parent.closest('script, style, template') || !visible(parent) || parent.closest(LANDMARK)) continue;
    outside.add(`"${node.textContent.replace(/\s+/g, ' ').trim().slice(0, 40)}" is outside the landmarks`);
  }
  landmarks.push(...outside);

  const targets = [];
  const boxes = [];
  const inSentence = (el) => {
    if (el.tagName !== 'A') return false;
    const block = el.closest('p, li, td, th, dd, figcaption, span.palette-desc, .help, label');
    return Boolean(block) && block.textContent.replace(/\s+/g, ' ').trim().length > el.textContent.replace(/\s+/g, ' ').trim().length + 2;
  };
  for (const el of document.querySelectorAll('a[href], button, input, select, textarea, summary')) {
    if (el.type === 'hidden' || el.disabled) continue;
    const target = el.matches('input[type="checkbox"], input[type="radio"], .visually-hidden') ? el.closest('label') || el : el;
    if (!visible(target) || target.closest('.skip-link') || el.matches('.skip-link')) continue;
    if (el.closest('.visually-hidden') && !el.matches('.visually-hidden')) continue;
    if (inSentence(el)) continue;
    const r = target.getBoundingClientRect();
    boxes.push({ el, target, r });
  }
  for (const box of boxes) {
    const { r } = box;
    if (r.width >= 23.5 && r.height >= 23.5) continue;
    // A smaller target passes when a 24 px circle on its centre touches no other target.
    const cx = r.left + r.width / 2; const cy = r.top + r.height / 2;
    const clash = boxes.some((other) => {
      if (other === box || other.target === box.target) return false;
      const o = other.r;
      const nx = Math.max(o.left, Math.min(cx, o.right)); const ny = Math.max(o.top, Math.min(cy, o.bottom));
      return Math.hypot(nx - cx, ny - cy) < 12;
    });
    if (clash) targets.push(`${desc(box.el)} "${(box.target.textContent || box.el.value || '').replace(/\s+/g, ' ').trim().slice(0, 30)}" is ${Math.round(r.width)} x ${Math.round(r.height)} px and crowded`);
  }
  return { untied, summaries, landmarks, targets };
}

/**
 * Under forced colors (a Windows contrast theme): the focused element's outline is
 * still drawn (a box-shadow ring would vanish), and the chosen theme card and the
 * current page keep a visible mark.
 *
 * @returns {string[]}
 */
function forcedMarks() {
  const out = [];
  const card = document.querySelector('.palette-card input:checked + .palette-body');
  if (card) {
    const s = getComputedStyle(card);
    if (s.outlineStyle === 'none' || parseFloat(s.outlineWidth) < 2) out.push('the chosen theme card has no outline in forced colors');
  }
  const current = document.querySelector('.main-nav a[aria-current="page"]');
  if (current) {
    const s = getComputedStyle(current);
    if (parseFloat(s.borderLeftWidth) < 2 || s.borderLeftStyle === 'none') out.push('the current page has no mark in forced colors');
  }
  return out;
}

module.exports = { layout, focusState, gaps, forcedMarks };
