// What the browser test measures inside a page (see accessibility.cjs). Each
// function runs in the page through Playwright's page.evaluate, so it may use only
// the page's own globals.

'use strict';

/**
 * Layout: sideways scroll of the page, anything cut off at the window's edge, and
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
      shown = type === 'password' ? '' : (el.value || el.placeholder || '');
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

module.exports = { layout, focusState };
