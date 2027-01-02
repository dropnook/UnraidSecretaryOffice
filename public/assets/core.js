/* Unraid Secretary Office — core
   Builds the office (language, top bar, reception, routing between desks) and
   provides what every desk needs: API, dialogs, menus, toasts, formatting.
   No framework, no build step. Desks register themselves with Office.desk().

   A desk is a plain object:
     id          folder name under public/desks/
     mount(root, sub)   render into root; sub is the rest of the URL hash
     unmount()          optional, when another desk is shown
     reception()        optional, async: { bubble, facts[], note? } for the reception (note: an element under the facts)
     poll()             optional, called every minute while the desk is shown
     started()          optional, once after the page started (any desk shown)
   Its strings live in public/desks/<id>/lang/<code>.json and are reached as
   t('<id>.<key>'), or with Office.scope('<id>') as a shortcut.
   Its state comes through Office.loadState(id, {fresh, part}, took): at once as kept, the agent's new look
   following on its own page (show first, then look); actions on what the page shows ask Office.freshState(id).
   Its places (sections, tiles, terms …) for the search: Office.places(id, [...]) beside Office.desk(), the
   elements marked with Office.place(anchor, node) — see «places and the search» below; what its state holds
   worth finding (findings, entries, shares …): Office.placesFrom(id, (state, part) => [...]) — «items» there. */
(() => {
'use strict';

const CONFIG = JSON.parse(document.getElementById('sso-config').textContent);
const API    = (CONFIG.base || '') + 'api.php';     // inside Unraid's page: the plugin's folder
const STORE  = 'office.';
const POLL   = 60000;

const Office = window.Office = {
  config: CONFIG,
  agent: { running: false },
  desks: new Map(),
  current: null,
  lang: 'en',
  locale: 'en-GB',
  strings: {},
};

// ------------------------------------------------------------------ small helpers
const $  = (s, root) => (root || document).querySelector(s);
const el = (tag, cls, text) => {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text !== undefined && text !== null) n.textContent = text;
  return n;
};
Office.$ = $;
Office.el = el;
/** Where a link may lead: the office's own pages (#…), Unraid's (/…) and http(s) — never javascript:, data: … from a state file. Else null */
Office.safeHref = (url) => (typeof url === 'string' && /^(#|\/(?![\/\\])|https?:\/\/)/i.test(url) ? url : null);
/** The office's own element: everything it shows lives in it (office.css styles nothing outside) */
const ROOT = $('#sso');
/**
 * size-switch: where a box fixed inside #sso stands is said in the office's own px — under the text-size switch's zoom
 * (size-switch.css) not the window's. w, h: the window in those px; k: what a getBoundingClientRect or a mouse position
 * is divided by to get there (Chrome and Firefox give them in the window's px, Safari already in the element's own).
 * Without zoom the window as it is and 1 — the menu, the tips and the search palette place themselves with it.
 */
function fixedSpace() {
  const z = (typeof getComputedStyle === 'function' && parseFloat(getComputedStyle(ROOT).zoom)) || 1;     // (the tests' DOM has none)
  if (z === 1) return { w: window.innerWidth, h: window.innerHeight, k: 1, z };
  const ratio = ROOT.offsetWidth ? ROOT.getBoundingClientRect().width / ROOT.offsetWidth : z;
  return { w: window.innerWidth / z, h: window.innerHeight / z, k: Math.abs(ratio - 1) < Math.abs(ratio - z) ? 1 : z, z };
}
Office.fixedSpace = fixedSpace;

Office.store = function store(key, value) {
  try {
    if (value === undefined) return localStorage.getItem(STORE + key);
    if (value === null) localStorage.removeItem(STORE + key);
    else localStorage.setItem(STORE + key, value);
  } catch (e) { /* private mode, blocked storage */ }
  return null;
};
Office.storeJson = function storeJson(key, value) {
  if (value !== undefined) { Office.store(key, JSON.stringify(value)); return value; }
  try { return JSON.parse(Office.store(key)); } catch (e) { return null; }
};

// ------------------------------------------------------------------ i18n
let plural = null;

// Unraid's own labels in the texts, ⟦Settings⟧ → ⟦User Utilities⟧, as Unraid shows them in the language it runs in
// (CONFIG.unraid_lang) — whatever the office speaks: CONFIG.unraid_words from lang/unraid/<code>.json (src/words.php);
// English, and a label without an entry, stay as written
const UNRAID_WORDS = CONFIG.unraid_words && typeof CONFIG.unraid_words === 'object' ? CONFIG.unraid_words : {};
const unraidWords = (s) => (s.indexOf('⟦') < 0 ? s
  : s.replace(/⟦([^⟦⟧]+)⟧/g, (m, label) => (typeof UNRAID_WORDS[label] === 'string' && UNRAID_WORDS[label]) || label));

/** t('key', {n: 3, name: 'x'}) — plurals as {one, other, …}, placeholders as {name}, Unraid's labels in Unraid's words */
function t(key, params) {
  let s = Office.strings[key];
  if (s === undefined || s === null) return key;   // visible on purpose: missing strings get noticed
  if (typeof s === 'object') {
    const n = params && typeof params.n === 'number' ? params.n : 0;
    let cat = 'other';
    try { cat = plural.select(n); } catch (e) { /* unknown locale */ }
    s = s[n === 0 && s.zero !== undefined ? 'zero' : cat] ?? s.other ?? '';
  }
  s = unraidWords(String(s));
  if (!params) return s;
  return s.replace(/\{(\w+)\}/g, (m, k) => {
    if (params[k] === undefined || params[k] === null) return m;
    return typeof params[k] === 'number' ? Office.fmt.number(params[k]) : String(params[k]);
  });
}
Office.t = t;
Office.scope = (desk) => (key, params) => t(`${desk}.${key}`, params);
Office.has = (key) => Office.strings[key] !== undefined;

/**
 * The browser's language: the first of navigator.languages the office speaks (de-CH → de), else English.
 * Unraid's own language only decides how its labels read (CONFIG.unraid_words). The Dashboard tile (src/dashboard.php)
 * and the server (officeBrowserLang(), Accept-Language) pick by the same rule.
 */
function browserLanguage(codes) {
  const tags = navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language || ''];
  for (const tag of tags) {
    const want = String(tag || '').toLowerCase();
    const exact = codes.find((c) => c.toLowerCase() === want);
    if (exact) return exact;
    if (codes.includes(want.split('-')[0])) return want.split('-')[0];
  }
  return 'en';
}

/** The language chosen for this browser (⋯ → Language), else the browser's */
function pickLanguage() {
  const codes = CONFIG.languages.map((l) => l.code);
  const saved = Office.store('lang');
  if (saved && codes.includes(saved)) return saved;
  return browserLanguage(codes);
}

/**
 * The notifications (made on the server, no browser there) speak the language the office was last used in: the page
 * tells the server when it shows another one than the server keeps (data/office/lang.json, CONFIG.lang_seen).
 */
function rememberLanguage() {
  if (CONFIG.lang_seen === Office.lang) return;
  CONFIG.lang_seen = Office.lang;
  Office.api.post('office.lang', { lang: Office.lang });
}

async function loadStrings(code) {
  const r = await fetch(`${API}?a=strings&lang=${encodeURIComponent(code)}&v=${CONFIG.stamp}`);
  const j = await r.json();
  Office.strings = j.strings || {};
  Office.lang = j.lang || 'en';
  const meta = Office.strings._meta || {};
  Office.locale = meta.locale || Office.lang;
  try { plural = new Intl.PluralRules(Office.locale); } catch (e) { plural = new Intl.PluralRules('en'); }
  document.documentElement.lang = Office.lang;
  document.documentElement.dir = meta.dir || 'ltr';
}

// ------------------------------------------------------------------ formatting
const intl = (kind, options) => {
  const key = `${Office.locale} ${zone()} ${kind} ${JSON.stringify(options)}`;
  if (!formats.has(key)) formats.set(key, (() => { try { return new Intl[kind](Office.locale, options); } catch (e) { return new Intl[kind]('en', options); } })());
  return formats.get(key);
};
const zone = () => [0, 6].map((m) => new Date(2026, m, 1).getTimezoneOffset()).join();      // a laptop on the move: its time zone changes while the page is open
const formats = new Map();          // each made once: making one takes far longer than using it, a list of 2,000 dates uses thousands

Office.fmt = {
  number(n, digits) {
    return intl('NumberFormat', { maximumFractionDigits: digits ?? 0 }).format(n);
  },
  /** a transfer's rate as the engine measures it, in Mbit/s: «468 Mbit/s», from 1000 on «3.5 Gbit/s» */
  bitrate(mbit) {
    const m = Number(mbit) || 0;
    return m >= 1000 ? `${Office.fmt.number(m / 1000, m < 10000 ? 1 : 0)} Gbit/s` : `${Office.fmt.number(m, m < 10 ? 1 : 0)} Mbit/s`;
  },
  size(bytes) {
    if (bytes === 0) return '0 B';
    if (bytes === null || bytes === undefined || !Number.isFinite(Number(bytes))) return '–';
    const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    // never below B: a fraction (a slow start's rate, 0.06 B/s) has a negative log — «65 undefined/s» (batch H9)
    const i = Math.max(0, Math.min(Math.floor(Math.log(Math.abs(bytes)) / Math.log(1024)), units.length - 1));
    const value = bytes / Math.pow(1024, i);
    return `${Office.fmt.number(value, i === 0 ? 0 : value < 10 ? 1 : 0)} ${units[i]}`;
  },
  date(seconds, withWeekday) {
    if (!seconds) return '–';
    const d = new Date(seconds * 1000);
    const day = intl('DateTimeFormat', withWeekday
      ? { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' }
      : { day: '2-digit', month: '2-digit', year: 'numeric' }).format(d);
    return `${day} ${Office.fmt.time(seconds)}`;
  },
  time(seconds) {
    return intl('DateTimeFormat', { hour: '2-digit', minute: '2-digit' }).format(new Date(seconds * 1000));
  },
  /** "3 hours ago", "vor 3 Stunden", … from the browser itself */
  relative(seconds) {
    if (!seconds) return '–';
    const diff = seconds - Date.now() / 1000;
    const abs = Math.abs(diff);
    const rtf = intl('RelativeTimeFormat', { numeric: 'auto' });
    if (abs < 50) return t('time.just_now');
    if (abs < 3600) return rtf.format(Math.round(diff / 60), 'minute');
    if (abs < 86400) return rtf.format(Math.round(diff / 3600), 'hour');
    // days of the calendar: 32 hours ago, late in the evening, was the day before yesterday — never «yesterday»
    const day = (ms) => new Date(ms).setHours(0, 0, 0, 0);
    if (abs < 86400 * 45) return rtf.format(Math.round((day(seconds * 1000) - day(Date.now())) / 86400000), 'day');
    if (abs < 86400 * 548) return rtf.format(Math.round(diff / 86400 / 30.4), 'month');
    return rtf.format(Math.round(diff / 86400 / 365), 'year');
  },
  dayKey(seconds) {
    const d = new Date(seconds * 1000);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  },
  dayTitle(key) {
    const [y, m, d] = key.split('-').map(Number);
    const date = new Date(y, m - 1, d);
    const days = Math.round((date - new Date(new Date().toDateString())) / 86400000);
    if (days >= -1 && days <= 0) {
      const s = intl('RelativeTimeFormat', { numeric: 'auto' }).format(days, 'day');
      return s.charAt(0).toUpperCase() + s.slice(1);
    }
    return intl('DateTimeFormat', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(date);
  },
  duration(seconds) {
    const s = Math.max(0, Math.round(seconds));
    const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
    if (d) return t('time.days_hours', { d, h });
    if (h) return t('time.hours_minutes', { h, m });
    if (!m && s > 0) return t('time.seconds', { s });     // under a minute: «40 s», never «0 min» (2026-10-13)
    return t('time.minutes', { m });
  },
  /** Common cron patterns in words, everything else as it is */
  cron(expr) {
    if (!expr) return '';
    const p = expr.trim().split(/\s+/);
    if (p.length !== 5) return expr;
    const [min, hour, dom, mon, dow] = p;
    const num = (x) => /^\d+$/.test(x);
    const at = () => Office.fmt.time(new Date(2000, 0, 1, Number(hour), Number(min)).getTime() / 1000);
    if (/^\*\/\d+$/.test(min) && hour === '*' && dom === '*' && mon === '*' && dow === '*') return t('cron.every_minutes', { n: Number(min.slice(2)) });
    if (min === '*' && hour === '*' && dom === '*' && mon === '*' && dow === '*') return t('cron.every_minutes', { n: 1 });
    if (num(min) && hour === '*' && dom === '*' && mon === '*' && dow === '*') return t('cron.hourly_at', { m: Number(min) });
    if (num(min) && /^\*\/\d+$/.test(hour) && dom === '*' && mon === '*' && dow === '*') return t('cron.every_hours', { n: Number(hour.slice(2)), m: Number(min) });
    if (num(min) && num(hour) && dom === '*' && mon === '*' && dow === '*') return t('cron.daily_at', { time: at() });
    if (num(min) && num(hour) && dom === '*' && mon === '*' && /^[0-7]$/.test(dow)) {
      const day = intl('DateTimeFormat', { weekday: 'long' }).format(new Date(2024, 0, 7 + (Number(dow) % 7)));
      return t('cron.weekly_at', { day, time: at() });
    }
    if (num(min) && num(hour) && num(dom) && mon === '*' && dow === '*') return t('cron.monthly_at', { day: Number(dom), time: at() });
    return expr;
  },
};

// ------------------------------------------------------------------ API
/** The page sits behind Unraid's login: an ended session answers with the login page */
function loggedOut(r) {
  if (!r.redirected || new URL(r.url).pathname !== '/login') return false;
  location.reload();             // Unraid shows its login, then the office again
  return true;
}

// ------------------------------------------------------------------ busy
// An action that takes more than a moment keeps clicks off the page until it is answered (a clear shield, the wait
// cursor) and shows the wave where nothing lives (2026-10-25: Unraid's logo and our large wave stood at the window's
// middle - on Ms. Snapshotini's «Tour, reading them too» it looked like a broken button). The control that started it
// says it alone when it waves itself (.running .spin); else the wave stands beside that control - right of it, else left,
// else at the end of its line of buttons (2.1.1: scrolled down it was a tiny pill in the bottom right corner, hardly seen;
// saving settings the same) - also when it is greyed out, drawn anew or in the selection bar meanwhile. No room there, or
// its dialog closed: a slim wave at the first free place of: the open dialog's foot or title line (a dialog open: there
// only), the top bar beside the messenger or after the desks' tabs, beside the desk head's actions, in the strip a head
// leaves above itself - free = in the window, inside the office, no control, row or words under it -; none free: a pill of
// its own at the top, in the middle, right under what Unraid keeps there (beside or under an open dialog, never on it).
// Never Unraid's centred logo. Reads that poll or run beside the page (a log being followed, an estimate) stay quiet.
const QUIET = /\.(read|output|log|estimate|detail|measure|where_refresh|where_measure|space_refresh|staff_order|supporter_code|supporter_claim|lang)$/;
let busyCount = 0, busyTimer = null, busyPress = null, busyFrom = null, busyEnded = 0, busyFrame = 0, busyObs = null;
const BUSY_W = 26, BUSY_H = 15, BUSY_GAP = 16;
const BUSY_NEAR = [[36, 21, 12], [BUSY_W, BUSY_H, 8]];      // beside the pressed control: width, height, distance - the larger one first
const BUSY_CONTROL = 'button, [role=button], a, select, label, input';
const BUSY_FRAMED = '.selbar, .dialog, .card, .box, .stat, .callout, .row';      // the wave stays inside the frame its control is in
const BUSY_SOLID = 'button, a, input, select, textarea, summary, label, .row, .chip, .bubble, .callout, .toast, .selbar, '
  + 'h1, h2, h3, h4, p, li, pre, td, th, img, svg, .spin, .dot';
function busyEl() {
  let el = $('#sso-busy');
  if (!el) {
    el = Object.assign(document.createElement('div'), { id: 'sso-busy', className: 'busy' });
    el.setAttribute('aria-hidden', 'true');
    el.appendChild(document.createElement('span'));
    ROOT.appendChild(el);
  }
  return el;
}
/** Where a control lives: the selection bar, a dialog, the page - one drawn anew is looked for in the same place only */
const busyHome = (e) => (e.closest('.selbar') ? 'bar' : e.closest('#sso-dialog') ? 'dialog' : 'page');
/** A control's box: a label's is its words (it may stretch over the whole line) */
function busyBox(e) {
  if (e.tagName !== 'LABEL') return e.getBoundingClientRect();
  const range = document.createRange();
  range.selectNodeContents(e);
  return range.getBoundingClientRect();
}
/** The control pressed last. opener: the page's control that opened the dialog this one is in (the dialog may close first) */
function busyPressed(c) {
  const before = busyPress;
  busyPress = c ? { el: c, text: c.textContent.trim(), at: Date.now() } : null;
  if (!c || typeof c.getBoundingClientRect !== 'function') return;         // (the tests' DOM)
  busyPress.home = busyHome(c);
  busyPress.top = c.getBoundingClientRect().top + (window.scrollY || 0);
  if (before && busyPress.home === 'dialog') busyPress.opener = before.home === 'dialog' ? before.opener : before;
}
// the control a click pressed last: its action may post a moment later (after a fresh look) - its own wave says it.
// A switch or a list that saves at once says «change»
if (ROOT && ROOT.addEventListener) {
  ROOT.addEventListener('click', (e) => {
    const c = e.target && e.target.closest ? e.target.closest('button, [role=button], a') : null;
    if (c || !(busyPress && Date.now() - busyPress.at < 50)) busyPressed(c);
  }, true);
  ROOT.addEventListener('change', (e) => {
    if (e.target && e.target.matches && e.target.matches('select, input')) busyPressed(e.target.closest('label') || e.target);
  }, true);
}
const busySeen = (e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < innerHeight && r.right > 0 && r.left < innerWidth; };
/** The control that started the action waves itself (drawn anew meanwhile: the running one with its words) */
function busyOwnWave(from) {
  if (!from) return false;
  const c = from.el.isConnected ? from.el : [...ROOT.querySelectorAll('.running')].find((x) => x.textContent.trim() === from.text);
  const w = c && c.querySelector('.spin');
  return !!w && busySeen(w);
}
/** The pressed control as it stands now - the one drawn anew in its place (same words, same home, about the same height
    of the page: never another row's) -, its dialog gone: the one that opened it; null: not in sight */
function busyControl(from) {
  if (!from || !from.home) return null;
  const open = Office.dialogOpen();
  let c = from.el.isConnected && busySeen(from.el) ? from.el : null;
  if (!c && from.text) {
    const far = (e) => (from.home === 'page' ? Math.abs(e.getBoundingClientRect().top + window.scrollY - from.top) : 0);
    c = [...ROOT.querySelectorAll(BUSY_CONTROL)].filter((e) => e.tagName === from.el.tagName && e.textContent.trim() === from.text && busyHome(e) === from.home && busySeen(e) && far(e) < 120)
      .sort((a, b) => far(a) - far(b))[0] || null;
  }
  if (!c || open !== (from.home === 'dialog')) return !open && from.opener ? busyControl(from.opener) : null;
  const r = busyBox(c);
  const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);        // not scrolled away in its box, nothing over it
  return hit && (c.contains(hit) || hit.contains(c)) ? c : null;
}
/** Right of the pressed control, else left of it, else at the ends of its line of buttons */
function busyNear(c) {
  const out = [];
  const box = busyBox(c);
  const line = [...(c.parentElement ? c.parentElement.children : [])].filter((x) => x.matches('button, a') && busySeen(x))
    .map((x) => x.getBoundingClientRect()).filter((r) => r.top < box.bottom && r.bottom > box.top);
  const ends = [box.right, box.left, Math.max(box.right, ...line.map((r) => r.right)), Math.min(box.left, ...line.map((r) => r.left))];
  ends.forEach((x, i) => BUSY_NEAR.forEach(([w, h, gap]) => out.push({ x: i % 2 ? x - gap - w : x + gap, y: box.top + (box.height - h) / 2, w, h, near: c })));
  return out;
}
/** Where the slim wave may stand ({x, y, w, h}, the window's px), best first */
function busySpots(control) {
  const out = control ? busyNear(control) : [];
  const slim = (x, y) => out.push({ x, y, w: BUSY_W, h: BUSY_H });
  const beside = (e, side) => {
    if (!e || !busySeen(e)) return;
    const r = e.getBoundingClientRect();
    slim(side === 'left' ? r.left - BUSY_GAP - BUSY_W : r.right + BUSY_GAP, r.top + (r.height - BUSY_H) / 2);
  };
  if (Office.dialogOpen()) {
    const foot = $('#sso-dialog-foot');
    if (foot && busySeen(foot)) {
      const r = foot.getBoundingClientRect();
      const first = [...foot.children].find(busySeen);
      const mid = first ? first.getBoundingClientRect() : r;
      slim(r.left + (parseFloat(getComputedStyle(foot).paddingLeft) || 0) * (r.width / (foot.offsetWidth || r.width)), mid.top + (mid.height - BUSY_H) / 2);
    }
    const title = $('#sso-dialog-title');                              // the title's line, at its end
    if (title && busySeen(title)) {
      const range = document.createRange();
      range.selectNodeContents(title);
      const words = range.getBoundingClientRect();
      out.push({ x: title.getBoundingClientRect().right - BUSY_GAP - BUSY_W, y: words.top + (words.height - BUSY_H) / 2, w: BUSY_W, h: BUSY_H, near: title });
    }
    return out;
  }
  beside(ROOT.querySelector('.topbar-right'), 'left');
  const tabs = [...ROOT.querySelectorAll('.desk-tabs > a')];
  beside(tabs[tabs.length - 1], 'right');                            // after the desks' tabs (their last row)
  const acts = [...ROOT.querySelectorAll('#sso-desk .deskhead-actions > *')].filter(busySeen);
  beside(acts[acts.length - 1], 'right');
  beside(acts[0], 'left');
  // a head that leaves a strip above itself (Dr. Hippocrash's boards fill a phone's window: nothing else is free there)
  const head = ROOT.querySelector('#sso-desk .deskhead');
  if (head && head.firstElementChild && busySeen(head)) {
    const r = head.getBoundingClientRect(), strip = head.firstElementChild.getBoundingClientRect().top - r.top;
    if (strip >= BUSY_H + 8) slim(r.right - BUSY_GAP - BUSY_W, r.top + (strip - BUSY_H) / 2);
  }
  return out;
}
/** What is to be seen of a box: cut to what its element's holders show of it (a list that scrolls, a folded box; a closed
    <details> keeps the boxes of what it hides) */
function busyClip(e, r) {
  if (typeof e.checkVisibility === 'function' && !e.checkVisibility()) return { left: 0, top: 0, right: 0, bottom: 0 };
  let { left, top, right, bottom } = r;
  for (let p = e.parentElement; p && p !== ROOT; p = p.parentElement) {
    const c = getComputedStyle(p);
    if (c.position === 'fixed') break;
    if (c.overflowX === 'visible' && c.overflowY === 'visible') continue;
    const o = p.getBoundingClientRect();
    left = Math.max(left, o.left); top = Math.max(top, o.top); right = Math.min(right, o.right); bottom = Math.min(bottom, o.bottom);
  }
  return { left, top, right, bottom };
}
/** Nothing of the page under it (a margin around), in the window and the office's own (not Unraid's bar or footer).
    Beside a control: inside that control's frame; what holds the control (its row, its card) isn't in the way, its words are */
function busyFree(s, solids, room, scope) {
  const box = { left: s.x - 4, right: s.x + s.w + 4, top: s.y - 4, bottom: s.y + s.h + 4 };
  const over = (r) => r.left < box.right && r.right > box.left && r.top < box.bottom && r.bottom > box.top && r.right > r.left && r.bottom > r.top;
  const bar = s.near && s.near.closest('.selbar');                    // in the selection bar: the page under it doesn't count
  const own = bar || scope;
  if (s.x < 8 || s.y < room.top || s.x + s.w > document.documentElement.clientWidth - 8 || s.y + s.h > (bar ? innerHeight : room.bottom)) return false;
  const frame = s.near && s.near.closest(BUSY_FRAMED);
  if (frame) {
    const f = frame.getBoundingClientRect();
    if (box.left < f.left || box.right > f.right || box.top < f.top || box.bottom > f.bottom) return false;
  }
  if (solids.some(([e, r]) => over(r) && own.contains(e) && !(s.near && e.contains(s.near) && (e !== s.near || e.matches('label, h3'))) && over(busyClip(e, r)))) return false;
  // words that lie there without an element of their own kind (a bare <div> or <span>)
  const looked = new Set();
  for (let i = 0; i <= 4; i++) {
    for (let k = 0; k <= 2; k++) {
      const at = document.elementsFromPoint(s.x + s.w * i / 4, s.y + s.h * k / 2);
      if (!at.length || !own.contains(at[0])) return false;
      at.forEach((e) => { if (e !== ROOT && own.contains(e)) looked.add(e); });
    }
  }
  const range = document.createRange();
  return ![...looked].some((e) => [...e.childNodes].some((n) => {
    if (n.nodeType !== 3 || !n.data.trim()) return false;
    range.selectNodeContents(n);
    return [...range.getClientRects()].some(over);
  }));
}
/** The lower edge of what stands at the window's top: Unraid's header and menu, the office's own bar, a section's sticky head */
function busyTop() {
  const bars = [document.getElementById('header'), document.getElementById('menu'), ROOT.querySelector('.topbar'), ROOT.querySelector('.section-head.sticky')];
  return bars.reduce((y, e) => {
    if (!e) return y;
    const r = e.getBoundingClientRect();
    return r.height && r.top <= y + 24 && r.bottom > y && r.bottom < innerHeight / 2 ? r.bottom : y;
  }, 0);
}
/** The pill's place: at the top in the middle; a dialog open: above it, else beside, else under it - never on it */
function busyPill(r, bottom) {
  const wide = document.documentElement.clientWidth;
  const mid = (wide - r.width) / 2, top = busyTop() + 8;
  if (!Office.dialogOpen()) return { x: mid, y: top };
  const d = $('#sso-dialog').getBoundingClientRect();
  if (d.top - top >= r.height + 4) return { x: mid, y: top };
  if (wide - d.right >= r.width + 16) return { x: d.right + 8, y: Math.max(top, d.top) };
  if (bottom - d.bottom >= r.height + 4) return { x: mid, y: d.bottom + 4 };
  return { x: mid, y: Math.min(d.bottom + 4, innerHeight - r.height) };
}
/** The wave to its place (when shown, and again while the page scrolls or changes under it) */
function busyPlace() {
  busyFrame = 0;
  const el = busyEl();
  if (el.style.display !== 'block' || typeof getComputedStyle !== 'function' || !el.getBoundingClientRect) return;   // (the tests' DOM)
  const wave = el.firstElementChild;
  wave.hidden = busyOwnWave(busyFrom);
  if (wave.hidden) return;
  const sr = el.getBoundingClientRect();
  const k = el.offsetWidth ? sr.width / el.offsetWidth : 1;          // the text-size switch's zoom
  const under = (parseFloat(getComputedStyle(ROOT).getPropertyValue('--under')) || 0) * k;
  let bottom = innerHeight - under - 8;
  const bars = [Office.dialogOpen() ? null : ROOT.querySelector('.selbar'), ...ROOT.querySelectorAll('#sso-toasts > *')].filter((x) => x && busySeen(x));
  bars.forEach((x) => { bottom = Math.min(bottom, x.getBoundingClientRect().top - 8); });
  el.style.display = 'none';                                          // what lies under it, not itself
  const scope = Office.dialogOpen() ? $('#sso-dialog') : ROOT;           // a dialog: the page under its backdrop doesn't count
  const solids = [...scope.querySelectorAll(BUSY_SOLID)].map((x) => [x, x.getBoundingClientRect()]).filter(([, r]) => r.width && r.height && r.bottom > 0 && r.top < innerHeight);
  const menu = document.getElementById('menu');                       // Unraid's own bar, where it stays while the page scrolls
  const room = { top: menu && unraidAbove() ? Math.max(0, menu.getBoundingClientRect().bottom) : 0, bottom };
  const spot = busySpots(busyControl(busyFrom)).find((s) => busyFree(s, solids, room, scope));
  el.style.display = 'block';
  wave.classList.toggle('busy-pill', !spot);
  wave.style.width = spot ? `${spot.w / k}px` : '';
  wave.style.height = spot ? `${spot.h / k}px` : '';
  const { x, y } = spot || busyPill(wave.getBoundingClientRect(), bottom);
  wave.style.left = `${(x - sr.left) / k}px`;
  wave.style.top = `${(y - sr.top) / k}px`;
}
function busyAgain() { if (!busyFrame) busyFrame = requestAnimationFrame(busyPlace); }
/** While shown, the wave follows the page's scrolling, the window's size and what the page draws anew under it (a button
    greyed out, a list redrawn, a dialog closed - at most ten times a second); the tests' DOM has none of it */
function busyFollow(on) {
  if (typeof window === 'undefined' || !window.addEventListener) return;
  const how = on ? 'addEventListener' : 'removeEventListener';
  window[how]('scroll', busyAgain, true);
  window[how]('resize', busyAgain);
  if (busyObs) { busyObs.disconnect(); busyObs = null; }
  if (!on || typeof MutationObserver !== 'function') return;
  let wait = 0;
  busyObs = new MutationObserver((list) => {
    const own = $('#sso-busy');
    if (wait || list.every((m) => own && own.contains(m.target))) return;
    wait = setTimeout(() => { wait = 0; busyAgain(); }, 100);
  });
  busyObs.observe(ROOT, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['class', 'style', 'hidden', 'disabled', 'open'] });
}
const busyHolds = new Map();   // a desk waiting for work it started in the background -> its safety timer
function busy(on) {
  if (on === true) busyCount++;
  else if (on === false) busyCount = Math.max(0, busyCount - 1);
  const want = busyCount > 0 || busyHolds.size > 0;
  if (want && !busyTimer) {
    // one action's second step (look anew, then save) right after the first: still the same control's
    busyFrom = busyPress && Date.now() - busyPress.at < 3000 ? busyPress : busyFrom && Date.now() - busyEnded < 1000 ? busyFrom : null;
    busyTimer = setTimeout(() => {
      if (!busyCount && !busyHolds.size) return;
      busyEl().style.display = 'block';
      busyPlace();
      busyFollow(true);
    }, 400);
  } else if (!want) {
    if (busyTimer) busyEnded = Date.now();
    clearTimeout(busyTimer);
    busyTimer = null;
    busyEl().style.display = 'none';
    busyFollow(false);
  }
}
/** Office.busy('backup.setup', true) while a desk waits for a job it started (an apply, a plan);
    false when it is done. Lets go by itself after two minutes, so the page never stays blocked. */
Office.busy = function officeBusy(key, on) {
  clearTimeout(busyHolds.get(key));
  busyHolds.delete(key);
  if (on) busyHolds.set(key, setTimeout(() => Office.busy(key, false), 120000));
  busy(null);
};
async function postBusy(action, data) {
  if (QUIET.test(action)) return postOnce(action, data);
  busy(true);
  try { return await postOnce(action, data); } finally { busy(false); }
}

Office.api = {
  /**
   * get({a: 'part', desk, part}) — never throws (review 2026-10-09): a network failure or an answer that isn't JSON
   * answers {ok: false, error: {key: 'offline'}} like post(), so a poll (a restore's or drill's job) keeps going instead of
   * stopping for good on one blip. «No connection to the server.» is said once per outage, not on every poll.
   */
  async get(params) {
    let j;
    try {
      const r = await fetch(API + '?' + new URLSearchParams(params), { cache: 'no-store' });
      if (loggedOut(r)) return { ok: false, error: { key: 'logged_out' } };
      j = await r.json();
    } catch (e) {
      j = null;
    }
    if (!j || typeof j !== 'object') {
      offline(true);
      return { ok: false, error: { key: 'offline' } };
    }
    offline(false);
    if (j.agent) Office.setAgent(j.agent);
    return j;
  },
  /** post('snapshot.delete', {ids}) — the agent answers {ok, …} or {ok:false, error:{key, params}} */
  async post(action, data) {
    return postBusy(action, data);
  },
  /**
   * download('restore.flash_download') — a file the web side hands out (src/api.php), asked like every request (a POST
   * with X-Office and the csrf token: never a plain link) and saved under the name its answer gives. {ok} or {ok:false,
   * error} as post() answers.
   */
  async download(action, data) {
    try {
      const headers = { 'Content-Type': 'application/json', 'X-Office': '1' };
      if (CONFIG.csrf) headers['X-CSRF-Token'] = CONFIG.csrf;
      const r = await fetch(API, { method: 'POST', headers, body: JSON.stringify({ a: action, ...data }) });
      if (loggedOut(r)) return { ok: false, error: { key: 'logged_out' } };
      if (!r.ok || !/^application\/(gzip|octet-stream)/.test(r.headers.get('Content-Type') || '')) {
        const j = await r.json().catch(() => null);
        return j && j.error ? j : { ok: false, error: { key: r.ok ? 'stale_page' : 'bad_answer', params: { status: r.status } } };
      }
      const name = (/filename="([^"\/]+)"/.exec(r.headers.get('Content-Disposition') || '') || [])[1] || 'download';
      const url = URL.createObjectURL(await r.blob());
      const a = el('a');
      a.href = url;
      a.download = name;
      ROOT.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 60000);
      return { ok: true, name };
    } catch (e) {
      return { ok: false, error: { key: 'offline' } };
    }
  },
};

/** The connection lost (on) or back: said once when it goes, quiet while it stays away */
let offlineSaid = false;
function offline(on) {
  if (on && !offlineSaid) Office.toast(t('errors.offline'), true);
  offlineSaid = on;
}
/** How long a poll waits after `fails` failed asks in a row: its own pace, doubled per failure, at most 30 s */
Office.pollDelay = function pollDelay(base, fails) {
  return fails > 0 ? Math.min(base * 2 ** Math.min(fails, 6), 30000) : base;
};

async function postOnce(action, data) {
  let j;
  try {
    const headers = { 'Content-Type': 'application/json', 'X-Office': '1' };
    if (CONFIG.csrf) headers['X-CSRF-Token'] = CONFIG.csrf;     // Unraid refuses any POST without it
    const r = await fetch(API, { method: 'POST', headers, body: JSON.stringify({ a: action, ...data }) });
    if (loggedOut(r)) return { ok: false, error: { key: 'logged_out' }, desk: action.split('.')[0] };
    const text = await r.text();
    try {
      j = JSON.parse(text);
    } catch (e) {
      // Unraid ends a POST with a stale csrf_token (new after a reboot) without a word
      j = { ok: false, error: { key: r.ok && text === '' ? 'stale_page' : 'bad_answer', params: { status: r.status } } };
    }
  } catch (e) {
    j = { ok: false, error: { key: 'offline' } };
  }
  if (j.agent) Office.setAgent(j.agent);
  // the agent restarted while this waited: nothing it was asked before is coming — no desk keeps the wave up for it
  if (j.error && j.error.key === 'agent_restarted') [...busyHolds.keys()].forEach((key) => Office.busy(key, false));
  j.desk = action.split('.')[0];
  return j;
}

// ------------------------------------------------------------------ states: show first, then look
/*
 * A desk's state (or a part of it) the quick way (src/api.php apiLook(), 2026-10-07): the server answers at once
 * with what it keeps — `stale` when older than the desk's refresh_after, `refreshing` while the agent looks again in the
 * background; the page then asks once more (`wait`) and shows the new state when it is there. Who asks how:
 *   the desk whose page is shown   at once, the new look follows (its mount, its poll)
 *   anyone else                    as kept, never a look (the reception's cards, the badges every page shows)
 *   stored                         as kept on the page shown too (Mr. Restori's, while the agent looks for packages itself)
 *   fresh                          wait for a new look (the Tour / «Look again» buttons, live views)
 * The same question while one is on its way gets the same answer (the reception and started() ask together: each desk
 * once). took(j, later) gets every answer worth showing — j as from Office.api.get (j.state, or j.part); later = the
 * new look that followed, handed over only while the user isn't in the middle of something (calm()) and kept in place.
 * An answer older than one already shown is dropped. Actions on what the page shows ask Office.freshState() first.
 */
const asked = new Map();            // the same GET on its way: one request
function getOnce(params) {
  const key = new URLSearchParams(params).toString();
  if (!asked.has(key)) {
    asked.set(key, Office.api.get(params).catch(() => ({ ok: false, error: { key: 'offline' } })).finally(() => asked.delete(key)));
  }
  return asked.get(key);
}

const looks = new Map();            // 'desk' or 'desk/part' -> { time, age, at, after, refreshing, pending, since, took }
const lookKey = (desk, part) => (part ? `${desk}/${part}` : desk);
/** How old the state is now, by the server's clock (its age when answered plus the time since), or null */
const lookAge = (look) => (typeof look.age === 'number' ? look.age + (Date.now() - look.at) / 1000 : look.age === null ? Infinity : null);
const lookStale = (look) => typeof look.after === 'number' && lookAge(look) > look.after;

/**
 * Older than OLD_RUN seconds and the desk's runs(data, part) says a run is going (its Office.desk registration: the
 * desks with a run card) — such a kept state isn't shown while a new look follows
 */
const OLD_RUN = 300;
function oldRun(desk, part, j) {
  const d = Office.desks.get(desk);
  const data = 'part' in j ? j.part : j.state;
  if (!d || typeof d.runs !== 'function' || !data || !(typeof j.age === 'number' && j.age > OLD_RUN)) return false;
  try { return !!d.runs(data, part || null); } catch (e) { return false; }
}

/** Note an answer; 'older' (than what was shown: drop it), 'same' (that very state), 'new', or null (no state answer) */
function noteLook(look, j) {
  if (!j || !j.ok) return null;
  const data = 'part' in j ? j.part : j.state;
  const time = data && typeof data.time === 'number' ? data.time : null;
  if (time !== null && typeof look.time === 'number' && time < look.time) return 'older';
  const same = time !== null && time === look.time;
  look.time = time;
  if ('age' in j) { look.age = j.age; look.at = Date.now(); look.after = j.refresh_after; }
  look.refreshing = !!j.refreshing;
  return same ? 'same' : 'new';
}

Office.loadState = async function loadState(desk, opts, took) {
  const { fresh, part, stored } = opts || {};
  const key = lookKey(desk, part);
  const look = looks.get(key) || {};
  looks.set(key, look);
  if (!stored) look.took = took;          // stored: the page only asks whether the agent looked meanwhile, never for a look
  look.part = part || null;
  const base = part ? { a: 'part', desk, part } : { a: 'state', desk };
  const how = fresh ? 'fresh' : stored ? 'stored' : Office.current && Office.current.id === desk ? '' : 'stored';
  const j = await getOnce(how ? { ...base, [how]: 1 } : base);
  const seen = noteLook(look, j);
  // the very state the page has, and the new look on its way: nothing to draw now. A render that throws (a kept
  // state in an older version's shape, right after an update) doesn't stop the new look: it is asked for all the
  // same and heals the page at once; the error still reaches the caller (and so the console) once, afterwards
  let failed = null;
  // a kept state older than a few minutes that says a run is going (the desk's runs()): held back while the new look is
  // on its way — never «running» from a run that ended long ago (nostromo 2026-10-19: a 40 min old state, «99 %»)
  const hold = j.ok && j.refreshing && oldRun(desk, part, j);
  look.held = hold ? j : null;
  if (!hold && seen !== 'older' && !(seen === 'same' && j.refreshing)) {
    try { took(j, false); } catch (e) { failed = e; }
  }
  if (j.ok && j.refreshing && !look.pending) followLook(desk, look, base);
  stateItems(desk, part, j, seen);          // the search's items from it (when the page is idle)
  paintAsOf(desk);
  if (failed) throw failed;
  return j;
};

/** The agent looks again: ask for that look (`wait`) and hand it over once the user is calm */
function followLook(desk, look, base) {
  look.since = Date.now();
  const p = getOnce({ ...base, wait: 1 });
  look.pending = p;
  setTimeout(() => paintAsOf(desk), ASOF_PATIENCE + 50);
  p.then((k) => whenCalm(() => tookLater(desk, look, p, k)));
}
function tookLater(desk, look, p, k) {
  if (look.pending !== p) return;          // handed over already (Office.freshState())
  look.pending = null;
  // a held state and no new one came (the agent busy or gone): the held one after all — its «as of» line says how old
  const held = look.held;
  look.held = null;
  if (held && !(k && k.ok)) k = held;
  const seen = noteLook(look, k);
  if (seen !== 'older' && look.took) {
    if (Office.current && Office.current.id === desk) Office.keepInPlace(null, () => look.took(k, true));
    else look.took(k, true);
  }
  stateItems(desk, look.part, k, seen);
  paintAsOf(desk);
}

/**
 * Before an action on what the page shows (a selection to delete, a plan's targets …): the state fresh — the look under
 * way handed over at once, a stale one looked at again (fresh). False (and said) when no fresh look could be had: never
 * act on a stale list.
 */
Office.freshState = async function freshState(desk, part) {
  const look = looks.get(lookKey(desk, part));
  if (!look || (!look.pending && !lookStale(look))) return true;     // never loaded through Office.loadState(), or fresh
  Office.busy('look.' + desk, true);       // the wave while it takes more than a moment
  try {
    if (look.pending) {                    // the look under way (a failed one isn't asked for again at once)
      const p = look.pending;
      tookLater(desk, look, p, await p);
    } else if (look.took) {
      await Office.loadState(desk, { fresh: true, part }, look.took);
    }
  } finally {
    Office.busy('look.' + desk, false);
  }
  if (!lookStale(look)) return true;
  Office.toast(t('office.stale_refused', { name: t(`${desk}.name`) }), true);
  return false;
};

/**
 * Is the user in the middle of something a new picture would disturb? A dialog or menu open, a mouse button or finger
 * down, or typing in a field of the page that its next render would build anew (fields built once, like a desk's
 * filter, carry data-keep and don't count).
 */
const TYPING = 'textarea, select, input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]):not([type=reset]):not([type=file]):not([type=range]):not([type=color])';
let pressed = 0;
function calm() {
  if (Office.dialogOpen() || Office.menuOpen() || Office.paletteOpen() || (pressed && Date.now() - pressed < 3000)) return false;
  const f = document.activeElement;
  return !(f && f.matches && f.matches(TYPING) && !f.closest('[data-keep]') && $('#sso-desk').contains(f));
}
function whenCalm(fn) {
  if (calm()) fn(); else setTimeout(() => whenCalm(fn), 250);
}
Office.calm = calm;

/**
 * «As of …»: a state older than the desk looks after shows when it was (the server's clock) — quietly, on the reception's
 * card when older than ASOF_RECEPTION (or the desk's refresh_after, if longer), under the desk's head while its page
 * shows a stale state and no new look came within ASOF_PATIENCE.
 */
const ASOF_RECEPTION = 900;
const ASOF_PATIENCE = 1500;
const asofNodes = new Map();       // desk -> the line under its head
/** The oldest state the desk has shown (its own and its parts' that are looked after), or null */
function deskLook(desk) {
  let worst = null;
  for (const [key, look] of looks) {
    if ((key === desk || key.startsWith(desk + '/')) && typeof look.after === 'number' && (!worst || lookAge(look) - look.after > lookAge(worst) - worst.after)) worst = look;
  }
  return worst;
}
function asOfText(look) {
  const when = Date.now() / 1000 - lookAge(look);
  const today = Office.fmt.dayKey(when) === Office.fmt.dayKey(Date.now() / 1000);
  return t('office.as_of', { when: today ? Office.fmt.time(when) : Office.fmt.date(when, true) });
}
/** The reception's quiet line for a desk's card, or null */
function receptionAsOf(desk) {
  const look = deskLook(desk);
  if (!look || !isFinite(lookAge(look)) || lookAge(look) <= Math.max(look.after, ASOF_RECEPTION)) return null;
  const li = el('li', 'role', asOfText(look));
  li.title = t('office.as_of_tip');
  return li;
}
function paintAsOf(desk, node) {
  node = node || asofNodes.get(desk);
  if (!node) return;
  const look = deskLook(desk);
  const waiting = look && look.pending && Date.now() - look.since < ASOF_PATIENCE;
  const show = !!look && !look.held && lookStale(look) && isFinite(lookAge(look)) && !waiting;      // held: nothing of it shows
  node.hidden = !show;
  node.textContent = show ? asOfText(look) : '';
  node.title = show ? t('office.as_of_tip') : '';
}

/** Text for an error {key, params} — desk-specific first, then the office's */
// the last error each desk showed in this page session (memory only): «Report a problem…» offers it as a part
Office.lastError = {};
Office.errorText = function errorText(error, desk) {
  if (!error) return t('errors.internal', { detail: '?' });
  let params = error.params || {};
  // the hire rules name desks by id (src/staff.php: desk, with, by) — said with their names
  if (['in_training', 'needs_colleague', 'needed_by'].includes(error.key)) {
    params = { ...params };
    for (const k of ['desk', 'with', 'by']) if (typeof params[k] === 'string' && Office.has(`${params[k]}.name`)) params[k] = t(`${params[k]}.name`);
  }
  if (typeof error.key === 'string' && !/^report_/.test(error.key)) {
    Office.lastError[desk || 'office'] = { key: error.key, params, at: Math.floor(Date.now() / 1000) };
  }
  if (desk && Office.has(`${desk}.errors.${error.key}`)) return t(`${desk}.errors.${error.key}`, params);
  if (Office.has(`errors.${error.key}`)) return t(`errors.${error.key}`, params);
  return t('errors.unknown', { key: error.key, detail: params.detail || '' });
};

// ------------------------------------------------------------------ agent status
Office.setAgent = function setAgent(info) {
  Office.agent = info || { running: false };
  // the array isn't started: the night watchman's night shift keeps watch (src/mailbox.php officeNightShift(), RAM only)
  const night = !Office.agent.running && Office.agent.night ? Office.agent.night : null;
  const dot = $('#sso-dot');
  dot.className = 'dot ' + (Office.agent.running ? 'on' : night || homeFresh(Office.agent.no_data) ? 'night' : 'off');
  dot.title = Office.agent.running ? t('agent.running', { version: Office.agent.version || '?' }) : night ? nightText(night) : t('agent.away');
  // a word next to the dot: what runs, or what doesn't
  const state = $('#sso-state');
  const no = Office.agent.no_data;
  // a first start is no alarm: calm like the night shift
  state.className = 'agent-state ' + (Office.agent.running ? 'on' : night || homeFresh(no) ? 'night' : 'off');
  $('#sso-state-label').textContent = t(Office.agent.running ? 'agent.label_on' : night ? 'agent.label_night'
    : no ? (no.array !== 'Started' ? 'agent.label_array' : homeFresh(no) ? 'agent.label_home' : no.appdata ? 'agent.label_no_appdata' : 'agent.label_no_data')
      : 'agent.label_off');
  state.title = dot.title;
  dot.removeAttribute('title');
  const notice = $('#sso-notice');
  if (Office.agent.running) {
    if (notice.dataset.kind === 'agent') { notice.hidden = true; notice.dataset.kind = ''; }
  } else if (night) {
    // calm: nothing is wrong, the office waits for the array and he keeps watch meanwhile
    notice.innerHTML = '';
    notice.className = 'notice info night';
    notice.dataset.kind = 'agent';
    const text = el('span');
    stillLines(text, true);
    text.append(el('strong', '', t('agent.array_stopped_title')), ' ', nightText(night));
    stillLines(text);
    notice.append(Office.deskIcon('watchman'), text);
    notice.hidden = false;
  } else if (homeFresh(Office.agent.no_data)) {
    homeWelcome(notice, Office.agent.no_data);
  } else if (Office.agent.no_data) {
    // the data folder (wherever it lies: no_data.dir, the truth review O13) comes with the array
    const stopped = Office.agent.no_data.array !== 'Started';
    notice.innerHTML = '';
    notice.className = 'notice';
    notice.dataset.kind = 'agent';
    const appdata = !stopped && Office.agent.no_data.appdata;     // appdata itself is gone: he never makes a share
    if (stopped) stillLines(notice, true);
    notice.append(el('strong', '', t(stopped ? 'agent.array_stopped_title' : appdata ? 'agent.no_appdata_title' : 'agent.no_data_title')), ' ',
      stopped ? (stillItems().some((k) => k.stop) ? '' : t('agent.array_stopped_text', { dir: Office.agent.no_data.dir }))
        : appdata ? t('agent.no_appdata_text', { dir: Office.agent.no_data.dir, appdata })
          : t('agent.no_data_text', { dir: Office.agent.no_data.dir }));
    if (stopped) stillLines(notice);
    notice.hidden = false;
  } else {
    notice.innerHTML = '';
    notice.className = 'notice';
    notice.dataset.kind = 'agent';
    notice.append(el('strong', '', t('agent.away_title')), ' ', t('agent.away_text'), ' ');
    const a = el('a', '', t('agent.how_to_start'));
    a.href = '#';
    a.onclick = (e) => { e.preventDefault(); Office.help(); };
    notice.append(a);
    notice.hidden = false;
  }
  if (Office.current && Office.current.agentChanged) Office.current.agentChanged();
  footer();
  updateNotice();
};

/*
 * A fresh server (2026-10-16): the share of the data folder (appdata) was never there — Unraid makes its standard shares
 * only once Docker is turned on. The agent waits and says so (no_data.home, agent/lib/firsthome.php): a welcome instead
 * of the careful «missing» text, every standard share missing with why it matters (one that was there and is gone
 * said apart, never offered), the VMs' shares only mentioned, and one button that asks the messenger to create the new
 * ones the way Unraid's ⟦Shares⟧ page does — only on this click. Then the page looks every 2 seconds for a minute; once
 * the office runs it loads anew (agentLook()).
 */
const homeFresh = (no) => !!(no && no.array === 'Started' && no.appdata && no.home && no.home.fresh);
let homeAsked = 0;                  // when this page sent the click (ms), for the wave until the agent answers
function homeWelcome(notice, no) {
  const home = no.home;
  const missing = Array.isArray(home.missing) && home.missing.length ? home.missing : [{ share: home.share, fresh: true }];
  const fresh = missing.filter((m) => m.fresh).map((m) => m.share);
  // an answer from before this page's click is an earlier try's: the wave until the new one is there
  const asked = homeAsked > 0 && Date.now() - homeAsked < 60000;
  const answer = home.answer && !(asked && home.answer.time * 1000 < homeAsked - 1000) ? home.answer : null;
  const waiting = !answer && asked;
  notice.innerHTML = '';
  notice.className = 'notice info home';
  notice.dataset.kind = 'agent';
  const text = el('div', 'home-text');
  text.append(el('strong', '', t('agent.home_title')), ' ', t('agent.home_intro', { dir: no.dir }));
  const list = el('ul', 'home-list');
  for (const m of missing) {
    const li = el('li');
    li.append(el('strong', '', m.share), ' – ', m.fresh ? t(m.share === home.share ? 'agent.home_role_data' : `agent.home_role_${m.share}`)
      : t('agent.home_gone', { share: m.share }));
    list.append(li);
  }
  text.append(list);
  if (Array.isArray(home.optional) && home.optional.length) text.append(el('p', 'home-note', t('agent.home_optional', { shares: home.optional.join(', ') })));
  text.append(el('p', 'home-note', t('agent.home_ask', { n: fresh.length, where: home.pool ? t('agent.home_where_pool', { pool: home.pool }) : t('agent.home_where_array') })));
  const acts = el('div', 'home-acts' + (waiting || (answer && answer.made) ? ' running' : ''));
  if (answer && answer.made) {
    acts.append(el('span', 'spin'), el('span', '', t('agent.home_made', { share: home.share })));
  } else if (waiting) {
    acts.append(el('span', 'spin'), el('span', '', t('agent.home_making', { shares: fresh.join(', ') })));
  } else {
    const b = el('button', 'btn small', fresh.length === 1 ? t('agent.home_make', { share: fresh[0] }) : t('agent.home_make_all'));
    b.type = 'button';
    b.onclick = () => homeMake(fresh);
    acts.append(b, el('span', 'home-or', t('agent.home_or', { n: fresh.length })));
    if (answer && answer.error) acts.append(el('p', 'home-error', Office.errorText(answer.error)));
  }
  notice.append(Office.deskIcon('caretaker'), text, acts);
  notice.hidden = false;
}
async function homeMake(shares) {
  homeAsked = Date.now();
  Office.setAgent(Office.agent);            // the wave at once
  const j = await Office.api.post('office.home_make', { shares });
  if (!j.ok) {
    homeAsked = 0;
    Office.toast(Office.errorText(j.error), true);
    Office.setAgent(Office.agent);
    return;
  }
  // the agent answers within seconds (the shares made, its folder in it, at work): asked every 2 s for a minute
  const until = Date.now() + 60000;
  const again = async () => {
    await agentLook();
    if (Office.agent.running || Date.now() > until) { homeAsked = 0; if (!Office.agent.running) Office.setAgent(Office.agent); return; }
    setTimeout(again, 2000);
  };
  setTimeout(again, 1000);
}

/*
 * The office was updated while this page was open (Unraid's plugin manager swaps the plugin's folder and starts the new
 * agent): every answer that carries the messenger (agentInfo(): its heartbeat, with its version) tells this page — when
 * the running agent's version isn't the page's own (CONFIG.version), the old page talks to the new office. One calm line
 * under the top line says so, with a button that reloads — never a reload of its own (a dialog may be half filled in).
 * Once per version: «Later» puts it away for that version (kept in this browser), a newer one brings it back.
 */
let updateShown = '';
function updateNotice() {
  const v = Office.agent && Office.agent.running ? Office.agent.version : null;
  if (typeof v !== 'string' || v === '' || !CONFIG.version || v === CONFIG.version || v === updateShown || Office.store('update.later') === v) return;
  updateShown = v;
  let node = $('#sso-update');
  if (!node) {
    node = el('p', 'notice info update');
    node.id = 'sso-update';
    $('#sso-notice').after(node);
  }
  node.innerHTML = '';
  const reload = el('button', 'btn small', t('office.updated_reload'));
  reload.type = 'button';
  reload.onclick = () => location.reload();
  const later = el('button', 'btn small plain', t('office.updated_later'));
  later.type = 'button';
  later.onclick = () => { node.hidden = true; Office.store('update.later', v); };
  node.append(el('span', '', t('office.updated', { version: v })), reload, later);
  node.hidden = false;
}

/**
 * What keeps working while the array isn't started (the agent's info `still`: [{desk, state?, ask?, page?}], src/mailbox.php —
 * from RAM only): a sentence each in the «array stopped» notice, the desk's own string `<desk>.still` (with `state`:
 * `<desk>.still_<state>`). A desk without that string: nothing.
 * `ask: {action, words}` — the ONE thing the user can ask of that desk meanwhile, which the web side hears without the
 * agent (src/api.php): a button after the sentence, asked first in a dialog (the desk's strings `<desk>.<words>`,
 * `…_title`, `…_text`, `…_yes`), then `<desk>.<action>`; the answer brings the messenger's info anew, and with it this notice.
 * `page: '<sub>'` — the desk has a page that lives without the data folder (Dr. Hippocrash's operating table): a link to it,
 * `<desk>.still_open`, and the router lets that desk open (Office.stillOpen()).
 * `first: true` — what it says comes before everything else, in bold (a disk may be at stake) · `stop: true` — it speaks
 * against starting the array: then nothing beside it says what comes back once the array runs.
 */
Office.stillOpen = (id) => {
  const k = !Office.agent.running && Office.agent.no_data && Array.isArray(Office.agent.still) ? Office.agent.still.find((x) => x && x.desk === id && typeof x.page === 'string' && /^[a-z]{1,20}$/.test(x.page)) : null;
  return k ? k.page : null;
};
const stillItems = () => (Array.isArray(Office.agent.still) ? Office.agent.still : []).filter((k) => k && typeof k === 'object');
function stillLines(into, first = false) {
  const name = /^[a-z][a-z0-9_]{0,31}$/;
  stillItems().filter((k) => !!k.first === first).forEach((k) => {
    const desk = typeof k.desk === 'string' && name.test(k.desk) ? k.desk : '';
    const key = desk ? `${desk}.still${typeof k.state === 'string' && name.test(k.state) ? '_' + k.state : ''}` : '';
    if (!key || !Office.has(key)) return;
    const line = first ? into.appendChild(el('div', 'still-first')) : into;
    line.append(...(first ? [el('strong', '', t(key))] : [' ', t(key)]));
    if (Office.stillOpen(desk) && Office.has(`${desk}.still_open`)) {
      const a = el('a', '', t(`${desk}.still_open`));
      a.href = `#/${desk}/${Office.stillOpen(desk)}`;
      a.className = 'btn small still-open';
      a.hidden = a.hash === location.hash;
      line.append(' ', a);
    }
    const ask = k.ask && typeof k.ask === 'object' ? k.ask : null;
    const words = ask && typeof ask.words === 'string' && /^[a-z][a-z0-9_.]{0,47}$/.test(ask.words) ? `${desk}.${ask.words}` : '';
    if (!ask || typeof ask.action !== 'string' || !name.test(ask.action) || !words || ![words, `${words}_title`, `${words}_text`, `${words}_yes`].every(Office.has)) return;
    const b = el('button', 'btn small', t(words));
    b.type = 'button';
    b.onclick = () => Office.dialog({
      title: t(`${words}_title`),
      body: t(`${words}_text`),
      buttons: [
        { text: t('common.cancel') },
        { text: t(`${words}_yes`), kind: 'danger', act: async () => {
          const j = await Office.api.post(`${desk}.${ask.action}`, {});
          if (!j.ok) { Office.toast(Office.errorText(j.error || { key: 'bad_answer' }, desk), true); return false; }
          return true;
        } },
      ],
    });
    line.append(' ', b);
  });
}

/** "The night watchman has been on night shift since 09:18 (12 rounds, 1 new entry) …" — {since, rounds, new} */
function nightText(night) {
  const today = Office.fmt.dayKey(night.since) === Office.fmt.dayKey(Date.now() / 1000);
  const facts = [];
  if (night.rounds > 0) facts.push(t('agent.night_rounds', { n: night.rounds }));
  facts.push(night.new > 0 ? t('agent.night_new', { n: night.new }) : t('agent.night_nothing'));
  return t('agent.night_text', { since: today ? Office.fmt.time(night.since) : Office.fmt.date(night.since), facts: facts.join(', ') });
}

/**
 * Without the data folder (the array stopped) the desks have nothing to show — their state and who works here lie
 * in it. The reception says why (the notice) and looks again every minute; once the folder is back a page that began
 * without it loads anew (who works here was unknown), the reception shows its desks again.
 */
const noData = () => !Office.agent.running && !!Office.agent.no_data;
const startedWithoutData = Office.startedWithoutData = () => !!(CONFIG.agent && CONFIG.agent.no_data && !CONFIG.agent.running);
async function agentLook() {
  const j = await Office.api.get({ a: 'agent' }).catch(() => null);
  if (!j || !j.ok || !j.agent || j.agent.no_data) return;
  if (startedWithoutData()) location.reload();
  else if (!Office.current && !$('#sso-desk .reception')) route();
}

// ------------------------------------------------------------------ toasts, copy
Office.toast = function toast(text, warn) {
  const n = el('div', 'toast' + (warn ? ' warn' : ''), text);
  $('#sso-toasts').appendChild(n);
  setTimeout(() => { n.style.opacity = '0'; setTimeout(() => n.remove(), 300); }, warn ? 6000 : 3200);
};

Office.copy = function copy(text) {
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(text).then(() => Office.toast(t('common.copied')), () => Office.toast(t('common.copy_failed'), true));
    return;
  }
  // plain http in the LAN: no clipboard API, so the old way
  const ta = el('textarea');
  ta.value = text;
  ta.setAttribute('readonly', '');
  ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
  document.body.appendChild(ta);
  ta.select();
  let ok = false;
  try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
  ta.remove();
  Office.toast(ok ? t('common.copied') : t('common.copy_failed'), !ok);
};

// ------------------------------------------------------------------ out of Kopia by hand (a new server)
/**
 * The way back out of Kopia while Mr. Backupsy isn't set up — one set of words and commands for Mr. Restori's «Onto a new
 * server» and the Consultant's Kopia guide (office strings `kback.*`; docs/GUIDE.md has the same with example values).
 *
 * command(o): one line that brings a folder back; o: client, root (null: a placeholder in angle brackets), source (below the
 * root), path (inside the source, '' = all of it), to (<share>/<path>), container, maps (share → its ⟦Container Path⟧,
 * default /restore/<share>), sparse (a VM's disk). A folder inside a source is fetched by the snapshot's ID: by the source's
 * name Kopia gives that folder itself root, r-xr-xr-x and 1970 instead of its own (0.23.1, tried on Unraid 7.4.1) - an app
 * that isn't root couldn't write into its data folder. Unraid's own jq reads the ID, the newest snapshot's that is whole:
 * `list --json` also has those that broke off (`incomplete`), the last one of a server that died in a backup; by a name
 * Kopia leaves them out itself. It never overwrites and never deletes: Kopia's own flags make it stop when the target
 * folder has something in it (0.23.1, snapshot/restore/local_fs_output.go createDirectory()). Every name is one quoted word for the shell; one with a
 * control character (no share or folder of Unraid's has one) gives null — then no command is shown.
 */
const kbQuote = (s) => `'${String(s).replace(/'/g, "'\\''")}'`;
const kbName = (s) => (/^[\w.-]+$/.test(s) ? s : kbQuote(s));          // a container's name needs no quotes
const kbWord = (s) => (/^[\w@%+=:,./-]+$/.test(s) ? String(s) : kbQuote(s));      // … nor an ordinary value: only one with something the shell would read
const kbTarget = (to, maps) => {
  const [share, ...rest] = String(to).split('/');
  return [(maps && maps[share]) || `/restore/${share}`, ...rest].join('/');
};
Office.kopiaBack = {
  quote: kbQuote,
  word: kbWord,
  target: kbTarget,
  source: (o, path) => `${o.client || t('kback.ph_client')}:${o.root === null || o.root === undefined ? t('kback.ph_root') : o.root}/${path}`,
  list: (container) => `docker exec ${kbName(container || 'kopia')} kopia snapshot list --all --max-results 1`,
  command(o) {
    const words = [o.container || 'kopia', this.source(o, o.source), kbTarget(o.to, o.maps), o.path || ''];
    // eslint-disable-next-line no-control-regex
    if (words.some((w) => /[\x00-\x1f\x7f]/.test(w)) || /(^|\/)\.\.(\/|$)/.test(`${o.source}/${words[3]}/${o.to}`)) return null;
    const kopia = `docker exec ${kbName(words[0])} kopia snapshot`;
    const from = words[3] ? `"$(${kopia} list --json ${kbQuote(words[1])} | jq -r 'map(select(.incomplete | not))[-1].id')"${kbQuote(`/${words[3]}`)}` : kbQuote(words[1]);
    return `${kopia} restore --mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks${o.sparse ? ' --write-sparse-files' : ''} ${from} ${kbQuote(words[2])}`;
  },
  /** A command with its copy button; on paper it stands in lines the shell takes (Office.paperCommands) */
  code(text) {
    const wrap = el('div', 'kback-code');
    const b = el('button', 'btn small plain', t('common.copy'));
    b.type = 'button';
    b.onclick = () => Office.copy(text);
    const pre = el('pre', 'code', text);
    pre.dataset.cmd = '1';
    wrap.append(pre, b);
    return wrap;
  },
  /** «Something doesn't work?»: what goes wrong at a step, folded, open on paper (data-print-open). fold(key, title, …kids): the desk's own, it keeps what the user chose */
  trouble(fold, key, ...texts) {
    const kids = texts.filter(Boolean).map((x) => el('p', 'role', x));
    const d = fold(`kback:${key}`, t('kback.trouble'), ...kids);
    d.dataset.printOpen = '1';
    return d;
  },
  /**
   * The five parts a) to e): Kopia installed, a path per share, connected, the source found, the backup place fetched.
   * f: client, root, repo, last, container, place {share, dir, split, parts, known: false = only the office's usual one}, shares (the ones that need a path, each
   * once), maps, fold; whole (Kopia's ⟦Container Path⟧ of /mnt/user as a whole) and linked (the shares only a link there):
   * the ones of the list said by name. What isn't known is a placeholder, with an example beside it.
   */
  parts(f) {
    const p = (key, params) => el('p', 'role', t(`kback.${key}`, params));
    const list = (...items) => { const u = el('ul', 'kback-list'); items.filter(Boolean).forEach((x) => u.appendChild(typeof x === 'string' ? el('li', '', x) : x)); return u; };
    const part = (key, ...kids) => { const b = el('div', 'kback-part'); b.append(el('div', 'kback-title', t(`kback.${key}`)), ...kids.filter(Boolean)); return b; };
    const place = f.place;
    const known = !!(f.client && f.root !== null && f.root !== undefined);
    const ex = { client: f.client || 'root@kopia', root: f.root || '/uso' };
    const paths = el('table', 'kback-table');
    const row = (tag, a, b) => { const r = el('tr'); r.append(el(tag, '', a), el(tag, '', b)); paths.appendChild(r); };
    row('th', t('kback.b_container'), t('kback.b_host'));
    f.shares.forEach((s) => row('td', `/restore/${s}`, `/mnt/user/${s}`));
    const back = { client: f.client, root: f.root, maps: f.maps, source: place.share, path: place.dir, to: 'UnraidSecretaryOffice/backup' };
    const cmd = this.command(back);
    // a repository in a folder needs a path too; what it is isn't known: asked
    const repo = !f.repo || !f.repo.type ? p('b_repo_ask') : f.repo.type === 'filesystem' && f.repo.path ? p('b_repo', { path: f.repo.path }) : null;
    // Kopia here has /mnt/user as a whole: the shares of the list that are only a link there (Unraid's exclusive ones) by name -
    // Kopia stops at them with «mkdir …: file exists» (Unraid 7, reproduced on 7.4.0); a path of their own works
    const linked = f.whole ? f.shares.filter((s) => (f.linked || []).includes(s) && !(f.maps && f.maps[s])) : [];
    const whole = linked.length ? el('p', 'callout warn', t('kback.b_whole', { path: f.whole, shares: linked.join(', ') })) : null;
    return [
      part('a', p('a_text'), list(t('kback.a_name'), t('kback.a_source'), t('kback.a_cache'), t('kback.a_password'), t('kback.a_appdata'), t('kback.a_root'))),
      part('b', p('b_text'), paths, whole || p('b_not_all'), p('b_first'), repo, p('b_apply')),
      part('c', p('c_text'), f.client ? p('c_client', { client: f.client }) : null, p('c_go'), this.trouble(f.fold, 'c', t('kback.c_new'), repo ? t('kback.c_no_dir') : null)),
      part('d', p('d_text'), this.code(this.list()), p('d_look', { share: place.share }), el('pre', 'code', `${ex.client}:${ex.root}/${place.share}`),
        p('d_read', { root: ex.root, share: place.share }), place.known === false ? p('d_other') : null, p('d_own'), p('d_broken')),
      part('e', p(known ? 'e_text' : 'e_text_unknown'), cmd ? this.code(cmd) : null,
        ...(place.split ? [p('e_split', { share: place.share, dir: place.dir, parts: place.parts.join(', ') }), p('spread')] : []),
        p('e_wait'), this.code('ls /mnt/user/UnraidSecretaryOffice/backup'), p('e_there'),
        this.trouble(f.fold, 'e', t('kback.e_not_empty'), t('kback.e_exists'), t('kback.e_nothing'), t('kback.e_no_data'), t('kback.e_no_entry', { dir: place.dir }), place.split ? null : t('kback.spread'))),
    ];
  },
  /** «What you need for it»: what this server knows, never a secret; null when it knows nothing */
  need(f) {
    if (!f.client && !f.repo && !f.last) return null;
    const r = f.repo && f.repo.connected !== false ? f.repo : null;
    const dl = el('dl', 'kv');
    const add = (key, value) => { if (value) dl.append(el('dt', '', t(`kback.${key}`)), el('dd', '', value)); };
    if (f.client && f.root !== null && f.root !== undefined) add('n_source', `${f.client}:${f.root}/${f.place.share}`);
    add('n_client', f.client);
    if (r && r.type) add('n_storage', [r.type, ...['endpoint', 'region', 'bucket', 'prefix', 'path'].map((k) => (r[k] ? t(`kback.st_${k}`, { value: r[k] }) : '')),
      r.http === true ? t('kback.st_http') : ''].filter(Boolean).join(' · '));
    add('n_last', f.last ? Office.fmt.date(f.last) : '');
    add('n_secret', t('kback.n_secret_text'));
    const b = el('div', 'kback-part');
    b.append(el('div', 'kback-title', t('kback.need')), dl);
    return b;
  },
};

// ------------------------------------------------------------------ commands on paper
/**
 * A command on a printed sheet has to work typed off the paper and copied out of the PDF, on a day when no office is there
 * to show it again. A browser breaks a long line anywhere («--no-» / «overwrite-files») and says nothing of it; so the
 * office breaks it itself: only in the blanks between two words of the shell, with « \» at the end and the next line
 * indented. The shell reads the same words.
 *
 * paperGaps(s): the runs of blanks [from, to] where that may stand. Never in quotes, after a backslash, in a comment, in a
 * placeholder («<access key>») or in a here-document and the command it belongs to. Inside «$( … )» the words of the inner
 * command count, also where quotes stand around it: the shell reads it as a command of its own. What this doesn't read for
 * certain (backticks, arithmetic, other brackets, a «case», quotes left open): no gap at all, the text stays as it is.
 */
const PAPER_COLS = 76;                 // fits A4 and Letter at the sheets' own size; a narrower paper takes smaller letters
const paperWidth = (s) => [...s].reduce((n, c) => n + (c === '\t' ? 8 : c > '~' ? 2 : 1), 0);        // no Latin letter: up to two wide
function paperGaps(s) {
  if (/(^|[\s;&|(])case\s/.test(s)) return [];
  const gaps = [], open = [], docs = [];
  let first = 0;                       // the first gap of the command being read
  let some = false, word = false;      // something stands in this line already; in the middle of a word
  let i = 0;
  const at = (re) => { re.lastIndex = i; return re.exec(s); };
  for (; i < s.length; i++) {
    const c = s[i];
    if (c === '\\') {
      i++;
      some = s[i] !== '\n';
      word = word || some;
    } else if (open[open.length - 1] === '"') {
      if (c === '"') open.pop();
      else if (c === '`' || at(/\$(\(\(|\{(?!\w+\}))/y)) return [];
      else if (at(/\$\(/y)) { open.push('$('); i++; word = false; }
    } else if (c === '\n') {
      some = word = false;
      if (docs.length) {
        if (open.length) return [];
        gaps.length = first;
        for (const d of docs.splice(0)) {
          let l;
          do {
            if (i >= s.length) return [];
            const end = s.indexOf('\n', i + 1) < 0 ? s.length : s.indexOf('\n', i + 1);
            l = s.slice(i + 1, end);
            i = end;
          } while ((d.tabs ? l.replace(/^\t+/, '') : l) !== d.end);
        }
      }
      if (!open.length) first = gaps.length;
    } else if (c === ' ' || c === '\t') {
      const to = i + at(/[ \t]+/y)[0].length;
      if (some && to < s.length && !/^\\?\n/.test(s.slice(to, to + 2))) gaps.push([i, to]);
      word = false;
      i = to - 1;
    } else if (c === '#' && !word) {
      if (open.length) return [];
      i = (s.indexOf('\n', i) < 0 ? s.length : s.indexOf('\n', i)) - 1;
    } else if (c === "'") {
      i = s.indexOf("'", i + 1);
      if (i < 0) return [];
      some = word = true;
    } else if (c === '"') {
      open.push('"');
      some = word = true;
    } else if (c === '`' || c === '(' || at(/\$(['"]|\(\(|\{(?!\w+\}))/y)) return [];
    else if (at(/\$\(/y)) {
      open.push('$(');
      i++;
      some = true;
      word = false;
    } else if (c === ')') {
      if (open.pop() !== '$(') return [];
      word = true;
    } else if (at(/<<(?!<)/y)) {
      const d = at(/<<(-?)[ \t]*(?:'([^'\n]+)'|"([^"\\$`\n]+)"|\\?([\w.-]+))(?=[\s;&|<>]|$)/y);
      if (!d || open.length) return [];
      docs.push({ tabs: !!d[1], end: d[2] || d[3] || d[4] });
      i += d[0].length - 1;
      some = word = true;
    } else {
      const m = at(/<<<|<[^\s<>|&;()'"`$\\][^<>|&;()'"`$\\\n]*>/y);
      if (m) i += m[0].length - 1;
      some = true;
      word = m ? m[0] !== '<<<' : !/[;&|<>]/.test(c);
    }
  }
  return open.length || docs.length ? [] : gaps;
}
/** The text of a command as it stands on paper: a line that fits stays as it is */
Office.paperCommand = (text) => {
  const s = String(text);
  const gaps = paperGaps(s);
  let out = '', col = 0, from = 0, gap = '';
  [...gaps, [s.length, s.length]].forEach(([a, b], k) => {
    const lines = s.slice(from, a).split('\n');
    const last = lines.length > 1 || k === gaps.length;                 // the end of its line: no « \» after it
    if (k && col + paperWidth(gap) + paperWidth(lines[0]) + (last ? 0 : 2) > PAPER_COLS) { gap = ' \\\n  '; col = 2; } else col += paperWidth(gap);
    out += gap + s.slice(from, a);
    col = lines.length > 1 ? paperWidth(lines[lines.length - 1]) : col + paperWidth(lines[0]);
    gap = s.slice(a, b);
    from = b;
  });
  return out;
};
/**
 * Every command below root (an element with data-cmd, its text the command) as it stands on paper; a line that is still too
 * long - one word of the shell, or a text not broken - gets smaller letters, never a silent break. The styles are the
 * element's own, so it works in any document, also one written out as HTML. Answer: a function that brings back what was.
 * A sheet in the office's page: data-cmd is all it needs (beforeprint, below). A sheet with a page of its own (a frame, a
 * window, a file): this once when it is built - its events would die with the office's window.
 */
Office.paperCommands = (root) => {
  const was = [...root.querySelectorAll('[data-cmd]:not([data-paper])')].map((n) => {
    const before = { n, kids: [...n.childNodes], style: n.getAttribute('style') };
    const lines = n.ownerDocument.createElement('span');
    lines.textContent = Office.paperCommand(n.textContent);
    const cols = Math.max(1, ...lines.textContent.split('\n').map(paperWidth));
    // (0.65: a letter's width in parts of its size, a little over the widest of --mono - Unraid's bitstream, 0.642)
    lines.style.cssText = `display:block;white-space:pre;font-size:min(1em, calc(100cqi / ${(cols * 0.65).toFixed(2)}))`;
    // (its width no longer comes from its text: beside a label in a flex row it takes the whole line. Written over n.style, Chrome leaves style="" behind)
    n.setAttribute('style', `${before.style || ''};display:block;flex:1 1 100%;align-self:stretch;container-type:inline-size;break-inside:avoid`);
    n.dataset.paper = '1';
    n.replaceChildren(lines);
    return before;
  });
  return () => was.forEach(({ n, kids, style }) => {
    n.replaceChildren(...kids);
    if (style === null) n.removeAttribute('style');
    else n.setAttribute('style', style);
    delete n.dataset.paper;
  });
};

// on paper every fold of a guide is open (data-print-open) and every command in lines of its own (data-cmd), afterwards as it was
let printFolds = [], printBack = [];
if (typeof window !== 'undefined' && window.addEventListener) {
  window.addEventListener('beforeprint', () => {
    printFolds = [...printFolds, ...document.querySelectorAll('#sso details[data-print-open]:not([open])')];      // twice in a row: the first ones stay known
    printFolds.forEach((d) => { d.open = true; });
    const sso = document.getElementById('sso');
    if (sso) printBack.push(Office.paperCommands(sso));
  });
  window.addEventListener('afterprint', () => {
    printFolds.forEach((d) => { d.open = false; });
    printFolds = [];
    printBack.forEach((back) => back());
    printBack = [];
  });
}

// ------------------------------------------------------------------ dialog
let closeDialog = null;
Office.dialogOpen = () => !!closeDialog;
/**
 * The dialogs on top of each other (2026-10-14, Jack Streamer's wizard opens «Take over an earlier install» over itself):
 * a dialog opened while a MODAL one is shown stacks on it — the modal one waits underneath as it is (its content, foot,
 * classes, keys, its click outside, the control that had the focus) and comes back when the one over it closes. A plain
 * dialog gives way to the next as always. Escape, the buttons and a click outside act on the top dialog only.
 */
let dialogTop = null;                 // the dialog shown: {modal, title, onKey, onclick, close}
const dialogParked = [];              // the modal ones under it: {me, body, foot, dlgCls, backCls, focus}

/** buttons: [{text, kind, act}] — when act() returns false the dialog stays open; [] = no foot (the body brings its own).
    wide: true = 760 px; 'log' = as wide and tall as the window allows (logs with long lines, 2026-10-10).
    onClose() runs however the dialog ends (button, Escape, click outside, another dialog).
    modal: true (2026-10-14, Jack Streamer's setup wizard) — an exclusive dialog: near the top, the page behind dimmed and
    blurred and inert (everything outside the dialog, Unraid's header too), a click outside does nothing and Escape calls
    onEscape() instead of closing; a dialog opened over it stacks (above). cls: a class of the desk's own on the dialog.
    foot: a node of the desk's own for the foot instead of buttons (it stays in view; the body scrolls).
    Answer: {buttons, close, setTitle, fit (to the window again, after new content)}. */
Office.dialog = function dialog({ title, body, buttons, wide, onClose, modal, onEscape, cls, foot: ownFoot }) {
  if (dialogTop && !dialogTop.modal && closeDialog) closeDialog();      // a plain dialog gives way (it may uncover a modal one)
  const backdrop = $('#sso-dialog-backdrop');
  const dlg = $('#sso-dialog');
  const box = $('#sso-dialog-body');
  const foot = $('#sso-dialog-foot');
  const titleEl = $('#sso-dialog-title');
  if (dialogTop && dialogTop.modal) {
    // over a modal one: it waits underneath, kept exactly as it is
    document.removeEventListener('keydown', dialogTop.onKey);
    dialogParked.push({ me: dialogTop, body: [...box.childNodes], foot: [...foot.childNodes], dlgCls: dlg.className, backCls: backdrop.className,
      focus: document.activeElement });
    dlg.className = 'dialog';
  } else if (closeDialog) closeDialog();
  const stacked = dialogParked.length > 0;
  dlg.classList.toggle('wide', !!wide);
  dlg.classList.toggle('log', wide === 'log');
  const own = cls ? String(cls).split(/\s+/).filter(Boolean) : [];
  own.forEach((c) => dlg.classList.add(c));
  backdrop.classList.toggle('modal', !!modal || stacked);
  titleEl.textContent = title;
  box.innerHTML = '';
  if (typeof body === 'string') box.appendChild(el('p', '', body));
  else if (body) box.appendChild(body);

  foot.innerHTML = '';
  const made = [];
  // opened by a double click: its second half lands on what has just come up under the pointer — the page behind (which closed the question at once), or a button of it
  const opened = performance.now();
  const second = (e) => e.detail > 1 && performance.now() - opened < 500;
  if (ownFoot) foot.appendChild(ownFoot);
  (ownFoot ? [] : buttons || [{ text: t('common.close') }]).forEach((b) => {
    const btn = el('button', 'btn' + (b.kind === undefined ? ' plain' : b.kind ? ' ' + b.kind : ''), b.text);
    btn.type = 'button';
    btn.onclick = async (e) => {
      if (e && second(e)) return;
      if (b.act) {
        const before = made.map((x) => x.disabled);
        made.forEach((x) => { x.disabled = true; });   // no double requests
        let r;
        try { r = await b.act(); } finally { made.forEach((x, i) => { x.disabled = before[i]; }); }
        if (r === false) return;
      }
      close();
    };
    foot.appendChild(btn);
    made.push(btn);
  });

  backdrop.hidden = false;
  dialogFit();
  // modal: everything outside the dialog inert (the office's other parts, Unraid's page around it) until it closes
  const inerted = [];
  if (modal) {
    for (let n = backdrop; n && n.parentElement && n !== document.body; n = n.parentElement) {
      for (const sib of n.parentElement.children) {
        if (sib !== n && !sib.inert && !['SCRIPT', 'STYLE', 'LINK'].includes(sib.tagName)) { sib.inert = true; inerted.push(sib); }
      }
    }
  }
  const field = box.querySelector('input.input:not([type=search])');
  if (field) { field.focus(); field.select(); } else if (made[0]) made[0].focus();

  let closed = false;
  const me = { modal: !!modal, title, onKey, close, onclick: null };
  function close() {
    if (closed) return;
    // closed while it waits underneath (its desk went away): the dialogs over it first — then it is the top one again
    if (dialogTop !== me && dialogParked.some((p) => p.me === me)) {
      while (dialogTop && dialogTop !== me && closeDialog) closeDialog();
    }
    closed = true;
    document.removeEventListener('keydown', onKey);
    inerted.forEach((x) => { x.inert = false; });
    const below = dialogTop === me ? dialogParked.pop() : null;
    if (below) {
      // the one underneath back as it was: content, foot, classes, keys, its click outside, the focus
      box.replaceChildren(...below.body);
      foot.replaceChildren(...below.foot);
      dlg.className = below.dlgCls;
      backdrop.className = below.backCls;
      titleEl.textContent = below.me.title;
      backdrop.onclick = below.me.onclick;
      document.addEventListener('keydown', below.me.onKey);
      dialogTop = below.me;
      closeDialog = below.me.close;
      dialogFit();
      if (below.focus && below.focus.isConnected && below.focus.focus) below.focus.focus({ preventScroll: true });
    } else {
      backdrop.hidden = true;
      backdrop.classList.remove('modal');
      own.forEach((c) => dlg.classList.remove(c));
      if (dialogTop === me) { dialogTop = null; closeDialog = null; }
    }
    if (onClose) onClose();
  }
  function onKey(e) {
    if (e.key === 'Escape' && modal) { e.preventDefault(); if (onEscape) onEscape(); return; }
    if (e.key === 'Escape') { e.preventDefault(); close(); return; }
    if (e.key === 'Enter' && e.target.matches && e.target.matches('input.input:not([type=search])') && made.length) {
      e.preventDefault();
      made[made.length - 1].click();
    }
  }
  document.addEventListener('keydown', onKey);
  me.onclick = (e) => { if (e.target === backdrop && !modal && performance.now() - opened >= 500) close(); };
  backdrop.onclick = me.onclick;
  backdrop.onwheel = dialogWheel;
  dialogTop = me;
  closeDialog = close;
  return { buttons: made, close, fit: () => { if (dialogTop === me) dialogFit(); },
    setTitle: (text) => { me.title = text; if (dialogTop === me) titleEl.textContent = text; } };
};

/**
 * The dialog fits the window wherever Unraid's page puts the office (2026-10-14: in Unraid the wizard's long step was cut
 * at the bottom, its foot out of reach): a transformed parent makes «position:fixed» its own box, not the window — the
 * backdrop is then put over the window by hand; the dialog is never taller than the window below its top (a margin
 * left), so its body scrolls and its head and foot stay in view. On opening, on a dialog coming back, on resize/scroll.
 * A phone zoomed in or with its keyboard open (2026-11-03: on an iPhone the dialog after a setup's «Save» opened at the
 * page's top, out of view): «fixed» is the layout viewport, what is seen only the visual one — the backdrop goes there.
 */
function dialogFit() {
  const backdrop = $('#sso-dialog-backdrop');
  if (!backdrop || backdrop.hidden) return;
  const st = backdrop.style;
  st.top = st.left = st.width = st.height = st.right = st.bottom = '';
  const s = fixedSpace();       // the office's own px (the text-size switch's zoom)
  const v = seenSpace(s);
  const r = backdrop.getBoundingClientRect();
  const top = r.top / s.k, left = r.left / s.k, height = r.height / s.k, width = r.width / s.k;
  if (Math.abs(top - v.top) > 0.5 || Math.abs(left - v.left) > 0.5 || Math.abs(height - v.h) > 0.5 || Math.abs(width - v.w) > 0.5) {
    st.top = `${v.top - top}px`;
    st.left = `${v.left - left}px`;
    st.right = st.bottom = 'auto';
    st.width = `${v.w}px`;
    st.height = `${v.h}px`;
  }
  const dlg = $('#sso-dialog');
  dlg.style.maxHeight = '';
  // the style's own limit in px — a percentage (the report on a phone: 100 %) of the backdrop's inside, never read as px
  // (2026-11-22: «100%» became 100 → the 160-px floor: a scroll in the report shrank it to a strip on a phone)
  const css = (() => {
    if (typeof getComputedStyle !== 'function') return NaN;     // (the tests' DOM has none)
    const raw = String(getComputedStyle(dlg).maxHeight || '');
    if (/^[\d.]+px$/.test(raw)) return parseFloat(raw);
    if (!/^[\d.]+%$/.test(raw)) return NaN;
    const b = getComputedStyle(backdrop);
    const inside = (st.height ? v.h : height) - (parseFloat(b.paddingTop) || 0) - (parseFloat(b.paddingBottom) || 0);
    return parseFloat(raw) / 100 * inside;
  })();
  // below its top, and never taller than what is seen (a centred dialog taller than a zoomed view would stick out both ends)
  const room = Math.min(v.top + v.h - dlg.getBoundingClientRect().top / s.k - 16, v.h - 32);
  dlg.style.maxHeight = `${Math.max(160, Math.floor(Number.isFinite(css) ? Math.min(css, room) : room))}px`;
}
/**
 * What of the window is seen, in the office's own px (s: fixedSpace()): the visual viewport where it isn't the layout
 * viewport (pinched in, iOS's zoom into a field, an open keyboard), else the whole window as fixedSpace() says
 */
function seenSpace(s) {
  const vv = window.visualViewport, doc = document.documentElement;
  const off = vv && (Math.abs(vv.scale - 1) > 0.001 || Math.abs(vv.offsetTop) > 0.5 || Math.abs(vv.offsetLeft) > 0.5
    || (doc && doc.clientHeight && Math.abs(vv.height - doc.clientHeight) > 0.5));
  if (!off) return { top: 0, left: 0, w: s.w, h: s.h };
  return { top: vv.offsetTop / s.z, left: vv.offsetLeft / s.z, w: vv.width / s.z, h: vv.height / s.z };
}
if (typeof window !== 'undefined' && window.addEventListener) {
  window.addEventListener('resize', () => dialogFit());
  window.addEventListener('scroll', () => dialogFit(), true);
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', () => dialogFit());
    window.visualViewport.addEventListener('scroll', () => dialogFit());
  }
}

/**
 * The page behind an open dialog never scrolls (2026-10-10: scrolling a log in a dialog scrolled the page once
 * the log was at its end): the wheel goes to what can scroll that way inside the dialog, else nowhere
 */
function dialogWheel(e) {
  const dy = e.deltaY, dx = e.deltaX;
  const box = $('#sso-dialog');
  for (let n = e.target; n && n !== e.currentTarget; n = n.parentElement) {
    if (!box.contains(n) || n.nodeType !== 1) continue;
    const st = getComputedStyle(n);
    const canY = /(auto|scroll)/.test(st.overflowY) && n.scrollHeight > n.clientHeight
      && ((dy < 0 && n.scrollTop > 0) || (dy > 0 && n.scrollTop + n.clientHeight < n.scrollHeight - 1));
    const canX = /(auto|scroll)/.test(st.overflowX) && n.scrollWidth > n.clientWidth
      && ((dx < 0 && n.scrollLeft > 0) || (dx > 0 && n.scrollLeft + n.clientWidth < n.scrollWidth - 1));
    if (canY || canX) return;          // this one scrolls: the browser does it
  }
  e.preventDefault();
}

Office.showErrors = function showErrors(title, errors, desk) {
  const box = el('div');
  const ul = el('ul', 'shortlist');
  errors.forEach((e) => ul.appendChild(el('li', 'error', typeof e === 'string' ? e : Office.errorText(e, desk))));
  box.appendChild(ul);
  Office.dialog({ title, body: box });
};

// ------------------------------------------------------------------ menu
Office.menu = function menu(event, items) {
  const box = $('#sso-menu');
  box.innerHTML = '';
  items.forEach((item) => {
    if (item.separator) { box.appendChild(el('hr')); return; }
    const b = el('button', item.kind === 'danger' ? 'danger' : '', item.text);
    b.type = 'button';
    b.disabled = !!item.disabled || !item.act;
    b.onclick = () => { hideMenu(); item.act(); };
    box.appendChild(b);
  });
  box.hidden = false;

  const s = fixedSpace();       // the office's own px (the text-size switch's zoom)
  let x = event.clientX / s.k, y = event.clientY / s.k;
  if ((!x && !y) || event.detail === 0) {
    const r = event.currentTarget.getBoundingClientRect();
    x = r.right / s.k - 200; y = r.bottom / s.k + 4;
  }
  x = Math.min(x, s.w - box.offsetWidth - 8);
  y = Math.min(y, s.h - box.offsetHeight - 8);
  box.style.left = Math.max(8, x) + 'px';
  box.style.top = Math.max(8, y) + 'px';
  const first = box.querySelector('button:not(:disabled)');
  if (first && event.detail === 0) first.focus();
  setTimeout(() => {
    document.addEventListener('click', hideMenu, { once: true });
    document.addEventListener('scroll', hideMenu, { once: true, capture: true });
  }, 0);
};
function hideMenu() { $('#sso-menu').hidden = true; }
Office.menuOpen = () => !$('#sso-menu').hidden;

// ------------------------------------------------------------------ selection bar
let selbar = null;
let selbarObs = null;
/** The page's foot leaves exactly the bar's room: --selbar-h is its real height, which grows when it wraps on a
 *  narrow screen (office.css .with-selbar). Measured here, not guessed — else a wrapped bar hides the last content. */
function selbarMeasure() { if (selbar) ROOT.style.setProperty('--selbar-h', selbar.offsetHeight + 'px'); }
/** Office.selbar({title, sub, buttons:[{text, kind, act}]}) or Office.selbar(null) */
Office.selbar = function setSelbar(spec) {
  if (!spec) {
    if (selbarObs) selbarObs.disconnect();
    if (selbar) { selbar.remove(); selbar = null; }
    ROOT.classList.remove('with-selbar');
    ROOT.style.removeProperty('--selbar-h');
    return null;
  }
  if (!selbar) {
    selbar = el('div', 'selbar');
    ROOT.appendChild(selbar);
    if (typeof ResizeObserver === 'function') {    // it rewraps when the window narrows — keep the reserved room true
      if (!selbarObs) selbarObs = new ResizeObserver(selbarMeasure);
      selbarObs.observe(selbar);
    }
  }
  selbar.innerHTML = '';
  const text = el('div', 'selbar-text');
  const strong = el('strong', '', spec.title);
  const sub = el('span', '', spec.sub || '');
  text.append(strong, sub);
  const buttons = el('div', 'selbar-buttons');
  (spec.buttons || []).forEach((b) => {
    const btn = el('button', 'btn' + (b.kind ? ' ' + b.kind : ''), b.text);
    btn.type = 'button';
    btn.disabled = !!b.disabled;
    btn.onclick = b.act;
    buttons.appendChild(btn);
  });
  selbar.append(text, buttons);
  ROOT.classList.add('with-selbar');
  selbarMeasure();
  return { sub };
};

// ---- run card helpers (shared: Mr. Restori's and Ms. Moverelli's run cards; tests/run.php loads this block under node)
const RUN_RATE_WINDOW = 600;                   // the median rate of the last 10 minutes, like Jack Emby's live panel
const runRateSamples = new Map();              // key -> [[time, done]]
/** A live rate (units/s): the median between the samples of the last 10 minutes; null before two readings */
Office.runRate = function runRate(key, done, now) {
  const list = (runRateSamples.get(key) || []).filter(([t]) => t >= now - RUN_RATE_WINDOW);
  if (!list.length || list[list.length - 1][1] !== done) list.push([now, done]);
  runRateSamples.set(key, list);
  const rates = [];
  for (let i = 1; i < list.length; i++) {
    const dt = list[i][0] - list[i - 1][0];
    if (dt > 0 && list[i][1] >= list[i - 1][1]) rates.push((list[i][1] - list[i - 1][1]) / dt);
  }
  if (!rates.length) return null;
  rates.sort((a, b) => a - b);
  const m = rates[Math.floor(rates.length / 2)];
  return m > 0 ? m : null;
};
let runHlLast = { key: null, at: -1, box: null };
/**
 * A run's steps as a segmented bar ([{name, full, state: done|ok|running|failed|pending}]), the current one highlighted —
 * the highlight slides from step to step (an ease-in-out of 0.7 s; under prefers-reduced-motion it jumps). $key: the run
 */
Office.runSteps = function runSteps(steps, at, key) {
  const wrap = el('div', 'run-steps-wrap');
  const ol = el('ol', 'run-steps');
  steps.forEach((st) => {
    const li = el('li', st.state === 'running' ? 'current' : st.state === 'pending' ? '' : st.state === 'failed' ? 'done failed' : 'done', st.name);
    if (st.full) li.title = st.full;
    ol.appendChild(li);
  });
  wrap.appendChild(ol);
  if (at >= 0 && typeof requestAnimationFrame === 'function') {
    const hl = el('div', 'run-steps-hl');
    hl.setAttribute('aria-hidden', 'true');
    wrap.insertBefore(hl, ol);
    const place = (b) => { hl.style.left = b.left + 'px'; hl.style.top = b.top + 'px'; hl.style.width = b.width + 'px'; hl.style.height = b.height + 'px'; };
    requestAnimationFrame(() => {
      const li = ol.children[at];
      if (!li || !li.offsetWidth) return;
      const box = { left: ol.offsetLeft + li.offsetLeft, top: ol.offsetTop + li.offsetTop, width: li.offsetWidth, height: li.offsetHeight };
      const from = runHlLast.key === key && runHlLast.at !== at && runHlLast.box ? runHlLast.box : null;
      hl.style.transition = 'none';
      place(from || box);
      if (from) { void hl.offsetWidth; hl.style.transition = ''; place(box); }
      runHlLast = { key, at, box };
    });
  }
  return wrap;
};
/** A run's big bar: the accent fill to $percent, the label over it */
Office.runBar = function runBar(percent, label) {
  const bar = el('div', 'bar run-bar');
  const fill = el('i', 'snaps');
  fill.style.width = Math.max(0, Math.min(100, percent)) + '%';
  bar.append(fill, el('span', 'run-bar-label', label));
  return bar;
};
/**
 * The night run's steps (agent/lib/nightrun.php) as a run's steps, pure — the highlight wanders with the work, like Mr.
 * Backupsy's run card (2026-10-15, the owner). With Jack Streamer and a limit: Measure · Jack Streamer gives back · Measure
 * again (the pool after his give-back) · Ms. Moverelli makes room (« · 2 passes» once a round more went) · Jack Streamer
 * fetches. Without a limit (the plan not measured): Measure · her part · his whole run. She alone (or he out tonight):
 * Measure · Make room. Where the work is comes from night.json's phase and who, between steps from the steps done (an
 * older agent's file without its «recheck» after his give-back reads the same). The one going «running», those before
 * «done». $T: Ms. Moverelli's texts (Office.scope('moverelli') — the night is hers, Jack Streamer's page shows it in the
 * same words).
 */
Office.nightSteps = function nightSteps(n, T) {
  const done = Array.isArray(n.steps) ? n.steps : [];
  const round = Number(n.round) || 1;
  const withJack = !!n.jack && !n.jack_out;
  const joint = withJack && !(n.plan && n.plan.measured === false);
  const ids = joint ? ['check', 'jack_back', 'measure', 'her', 'fill'] : withJack ? ['check', 'her', 'fill'] : ['check', 'her'];
  const herDone = done.some((x) => x && x.who === 'her');
  const backDone = done.some((x) => x && x.who === 'jack' && x.phase === 'free');
  const at = (() => {
    if (!n.phase || n.phase === 'check') return 'check';
    if (n.phase === 'fill' || (n.who === 'jack' && !joint)) return 'fill';
    if (n.who === 'jack') return 'jack_back';
    if (n.who === 'her' || !joint || herDone || round > 1) return 'her';      // her part — and the quick measure after it
    return n.phase === 'recheck' || backDone ? 'measure' : 'jack_back';
  })();
  const pos = n.phase === 'done' ? ids.length : ids.indexOf(at);
  return ids.map((id, i) => {
    const name = Office.nightStepName(id, n, T) + (id === 'her' && round > 1 ? ' · ' + T('night.rounds', { n: round }) : '');
    return { id, name, full: name, state: i < pos ? 'done' : i === pos ? 'running' : 'pending' };     // full: the tooltip where a phone cuts it
  });
};
/**
 * A night step's name, pure: check, jack_back, measure, her, fill — her part named («Ms. Moverelli makes room») while
 * Jack Streamer is in the night, plain «Make room» when she works alone
 */
Office.nightStepName = function nightStepName(id, n, T) {
  const key = { check: 'check', jack_back: 'jack_back', measure: 'recheck', fill: 'fill' }[id];
  if (key) return T('rc.phase.' + key);
  return T(n && n.jack && !n.jack_out ? 'rc.phase.her' : 'rc.phase.free');
};
/**
 * Where a stopped night stopped, as the step's name, pure: night.json `stopped_in` + `stopped_who` (an older file without
 * who: the phase's own word)
 */
Office.nightStoppedName = function nightStoppedName(n, T) {
  const ph = n.stopped_in || 'free';
  const who = n.stopped_who;
  if (who === 'jack') return Office.nightStepName(ph === 'fill' || (n.plan && n.plan.measured === false) ? 'fill' : 'jack_back', n, T);
  if (who === 'her') return Office.nightStepName('her', n, T);
  return T('rc.phase.' + ph);
};
/**
 * The night run's card — the same on Ms. Moverelli's page and Jack Emby's (2026-10-13): «Joint run», since when and how
 * long, «Stopping …» once asked, its phases. The pages add what is theirs under it and the foot. {T (her texts), now,
 * stopping, cls} → the card.
 */
Office.nightCard = function nightCard(n, o) {
  const T = o.T;
  const card = el('div', 'card running night-card' + (o.cls ? ' ' + o.cls : ''));
  const top = el('div', 'card-head');
  top.append(el('span', 'spin'), el('span', 'card-name', T('rc.night_title')));
  if (o.stopping) top.appendChild(el('span', 'chip warn', T('stopping')));
  if (n.started) top.appendChild(el('span', 'status quiet', T('rc.since', { time: Office.fmt.time(n.started), duration: Office.fmt.duration(Math.max(0, o.now - n.started)) })));
  card.appendChild(top);
  const key = `night|${n.started}`;
  const nowS = o.now ?? Date.now() / 1000;
  if (!(key in nightSeenAt)) nightSeenAt[key] = nowS;
  const steps = Office.nightFirstLook(Office.nightSteps(n, T), n, nightSeenAt[key], nowS);
  card.appendChild(Office.runSteps(steps, steps.findIndex((x) => x.state === 'running'), key));
  return card;
};
const nightSeenAt = {};      // when this browser first drew a night's card (key night|started)
/**
 * «Measure» seen at least once (owner 2026-10-16: step 1 was never highlighted — the pool is measured in a second, the
 * pages look every 3–10 s), pure: a young night (started ≤ 60 s ago, nothing done yet) first seen by this card shows
 * step 1 going for 2 s, then the highlight slides to where the work is. A night opened later shows what is.
 * $seen, $now: seconds.
 */
Office.nightFirstLook = function nightFirstLook(steps, n, seen, now) {
  const young = n && n.phase !== 'done' && !(Array.isArray(n.steps) && n.steps.length) && (Number(n.round) || 1) === 1
    && Number(n.started) > 0 && now - Number(n.started) <= 60 && now - seen < 2;
  if (!young || !steps.length || steps[0].state === 'running') return steps;
  return steps.map((x, i) => ({ ...x, state: i === 0 ? 'running' : 'pending' }));
};
/**
 * Jack Streamer's live panel's bars (his desk.js lends them: progressRows(box, view)) — Ms. Moverelli's page draws them
 * under her night card while his step runs, the same look and numbers as on his page; null while his desk isn't loaded
 */
Office.jackRows = null;
// ---- end run card helpers

/**
 * A change's mark in an apply dialog's list (Mr. Backupsy's look, «+» comes / «−» goes): <b class="diff-mark add|gone">
 * with its words for a screen reader and a tooltip ($title)
 */
Office.diffMark = function diffMark(kind, title) {
  const b = el('b', `diff-mark ${kind === 'add' ? 'add' : 'gone'}`, kind === 'add' ? '+' : '−');
  b.setAttribute('role', 'img');
  if (title) { b.setAttribute('aria-label', title); b.title = title; }
  return b;
};

// ------------------------------------------------------------------ desks & routing
Office.desk = function registerDesk(desk) {
  const meta = CONFIG.desks.find((d) => d.id === desk.id) || {};
  Office.desks.set(desk.id, { ...meta, ...desk });
};

/**
 * The staff's order (src/staff.php, data/office/staff.json "order", the same in every browser): every desk's id — the
 * team lead first, then the order the user set at the reception («Change the order»), then the rest by desk.json's
 * order. The reception's cards, the tabs and the team lead's «The team» follow it.
 */
let staffOrder = Array.isArray(CONFIG.staff_order) ? CONFIG.staff_order.slice() : [];
/** A desk's place in the staff's order (one it doesn't name: after all of them, by desk.json's order) */
Office.deskRank = function deskRank(id) {
  const i = staffOrder.indexOf(id);
  if (i >= 0) return i;
  const d = Office.desks.get(id) || CONFIG.desks.find((x) => x.id === id) || {};
  return staffOrder.length + 1000 + (d.order ?? 0);
};
/** The desks that work here, in the staff's order */
Office.staffInOrder = () => [...Office.desks.values()].filter((d) => d.hired).sort((a, b) => Office.deskRank(a.id) - Office.deskRank(b.id));
/**
 * A desk's role line («Removals lady — … and keeps an eye on the intern»): `<id>.role_solo`, when the desk's lang has it,
 * while no hired desk needs this one (desk.json "needs": Jack Streamer works only under Ms. Moverelli — without him she
 * has no intern to keep an eye on; 2026-11-07), else `<id>.role`
 */
Office.deskRole = (id) => {
  const solo = Office.strings[`${id}.role_solo`];
  const watched = [...Office.desks.values()].some((d) => d.hired && d.id !== id && [].concat(d.needs || []).includes(id));
  return t(solo !== undefined && !watched ? `${id}.role_solo` : `${id}.role`);
};

/**
 * Desks that went into another one: their old addresses lead to the part of the page that took them over
 * (2026-10: Ms. Whereabouts' work is Ms. Dustdevil's «Where is what»). The address as it should be, or null.
 */
const MOVED_DESKS = { whereabouts: 'cleanup/where' };
const RENAMED_DESKS = { emby: 'jack' };     // 2026-10-14: Jack Streamer's desk id — the rest of the address stays
function movedDesk(hash, known) {
  const [id, ...rest] = (hash.replace(/^#\/?/, '') || '').split('/');
  if (known(id)) return null;
  if (Object.prototype.hasOwnProperty.call(RENAMED_DESKS, id)) return `#/${[RENAMED_DESKS[id], ...rest].join('/')}`;
  return Object.prototype.hasOwnProperty.call(MOVED_DESKS, id) ? `#/${MOVED_DESKS[id]}` : null;
}

let routeGen = 0;                   // counts the pages drawn: Office.reveal() waits for the one it asked for
function route() {
  routeGen++;
  if (Office.paletteOpen()) closePalette(false);
  const moved = movedDesk(location.hash, (id) => Office.desks.has(id));
  if (moved) history.replaceState(null, '', moved);
  const parts = (location.hash.replace(/^#\/?/, '') || '').split('/');
  const id = parts[0] || '';
  // a notice's link (2026-11-22: the Team Lead tells the makers' news on a report): «Your reports» in the report
  // dialog, over the reception — the address goes, the dialog stays
  if (id === 'reports' && !Office.desks.has('reports')) {
    history.replaceState(null, '', '#/');
    route();
    if (CONFIG.report) Office.reportDialog('office', { yours: true });
    return;
  }
  const sub = parts.slice(1).join('/');
  let next = Office.desks.get(id) || null;
  if (noData()) next = next && Office.stillOpen(next.id) ? next : null;               // the array stopped: the reception says why (the address stays for later), but for a desk with a page that lives without it
  else if (next && !next.hired) {          // not working here (yet): the caretaker knows who could come
    Office.toast(t('office.not_hired', { name: t(`${next.id}.name`) }));
    history.replaceState(null, '', '#/caretaker');
    next = Office.desks.get('caretaker') || null;
  }
  greetings.clear();
  if (Office.current && Office.current !== next && Office.current.unmount) Office.current.unmount();
  if (Office.current !== next) Office.selbar(null);
  Office.current = next;
  hideMenu();
  tabs();
  const root = $('#sso-desk');
  root.innerHTML = '';
  root.style.minHeight = '';
  hideTip();
  window.scrollTo(0, 0);
  if (next) {
    document.title = `${t(next.id + '.name')} · ${CONFIG.host}`;
    next.mount(root, sub);
  } else {
    document.title = `${t('office.name')} · ${CONFIG.host}`;
    reception(root);
  }
}
Office.go = (hash) => { if (location.hash === hash) route(); else location.hash = hash; };
Office.subroute = (sub) => {
  const id = Office.current ? Office.current.id : '';
  history.replaceState(null, '', `#/${id}${sub ? '/' + sub : ''}`);
};

function tabs() {
  const nav = $('#sso-tabs');
  nav.innerHTML = '';
  let current = null;
  const add = (href, id, text, active) => {
    const a = el('a', active ? 'active' : '');
    a.href = href;
    if (active) { a.setAttribute('aria-current', 'page'); current = a; }
    const icon = el('span', 'tab-icon');
    icon.appendChild(Office.deskIcon(id));
    a.append(icon, el('span', '', text));
    nav.appendChild(a);
  };
  add('#/', '', t('office.reception'), !Office.current);
  // without the data folder (the array stopped) nobody's state is there: only the reception, which says why
  for (const d of noData() ? [...Office.desks.values()].filter((x) => Office.stillOpen(x.id)) : Office.staffInOrder()) add(`#/${d.id}`, d.id, t(`${d.id}.name`), Office.current === d);
  // on a phone the tabs scroll sideways in their row: the current one in view (only the row moves, not the page)
  if (current && nav.scrollWidth > nav.clientWidth) {
    nav.scrollLeft = Math.max(0, current.offsetLeft - nav.offsetLeft - (nav.clientWidth - current.offsetWidth) / 2);
  }
}

/**
 * "How to read this page", folded out under a desk's head — closed unless the
 * user opened it (remembered per desk). items: [[term (text or node), text], …]
 * A term the desk lists as a place of kind help (Office.places()) gets its anchor here, found by its words —
 * desk may be '<id>-<page>' (a page of the desk, #/<id>/<page>: its own folding, the desk's places of that route).
 */
Office.pageHelp = function pageHelp(desk, items) {
  const det = el('details', 'page-help');
  det.open = Office.store(desk + '.help') === '1';
  // remembered only when the user clicks it: the search opening it to show a term (showPlace) leaves it as it was
  // (2026-10-19: one search jump kept Mr. Backupsy's setup help open for good)
  let byUser = false;
  const sum = el('summary', '', t('common.page_help'));
  sum.addEventListener('click', () => { byUser = true; });
  det.ontoggle = () => {
    if (!byUser) return;
    byUser = false;
    Office.store(desk + '.help', det.open ? '1' : null);
  };
  det.appendChild(sum);
  const dl = el('dl', 'page-help-list');
  const [id, page = ''] = String(desk).split('-');
  const marks = new Map((placeLists.get(id) || []).filter((p) => p.kind === 'help' && p.anchor && (p.route.split('/')[2] || '') === page)
    .map((p) => [foldText(t(`${id}.${p.key}`)), p.anchor]));
  items.forEach(([term, text]) => {
    const dt = el('dt');
    if (term instanceof Node) dt.appendChild(term); else dt.textContent = term;
    const place = marks.get(foldText(dt.textContent));
    if (place) dt.dataset.place = place;
    dl.append(dt, el('dd', '', text));
  });
  det.appendChild(dl);
  return det;
};

/**
 * A section heading: a title bar (inside Unraid like its own) with the extras
 * (counts, buttons) on its right, the explanation right underneath. An extra {place: '<anchor>'} is no node: it marks
 * the heading as the place the search jumps to (Office.places()).
 */
Office.sectionHead = function sectionHead(title, sub, ...right) {
  const head = el('div', 'section-head');
  const bar = el('div', 'section-bar');
  bar.appendChild(el('h2', '', title));
  right.filter(Boolean).forEach((x) => {
    if (typeof x === 'object' && !x.nodeType && typeof x.place === 'string') head.dataset.place = x.place;
    else bar.appendChild(x);
  });
  head.appendChild(bar);
  if (sub) head.appendChild(el('div', 'section-sub', sub));
  return head;
};

/**
 * How the backup protects something — the same label on every desk: offsite / usb (2.0.0: a copy on a USB disk target)
 * / local / none, what is really there (backupProtection()). `note` (the agent's backupProtectionNote(), none from an older agent) adds what the level alone
 * doesn't say: the partner offices that really received it («local + partner»), and why it is less than set — a second
 * label beside it («set: offsite — no copy yet», «not at Vault: skipped»); with a reason the level is never green. 2.0.2:
 * `lacks` - a partner has it, but without a folder in it (a ZFS dataset of its own doesn't travel with its share).
 * opts.partners false: the page shows the partners itself (Mr. Restori: what the partner keeps).
 */
Office.backupChip = function backupChip(level, note, opts) {
  if (!level) return null;
  const n = note && typeof note === 'object' ? note : {};
  const partners = level !== 'none' && (!opts || opts.partners !== false) && Array.isArray(n.partners) ? n.partners : [];
  const reasons = backupReasons(n, opts);
  const word = partners.length ? t(level === 'offsite' ? 'protect.partner_offsite' : level === 'usb' ? 'protect.partner_usb' : 'protect.partner') : t('protect.' + level);
  // usb (2.0.0): a copy on a USB disk at the server - a disk defect and a deletion, not a fire in the same room
  let cls = partners.length ? 'ok' : ({ offsite: 'ok', usb: 'ok', local: 'warn', none: 'danger' }[level] || '');
  if (reasons.length && cls === 'ok') cls = 'warn';
  const c = el('span', 'chip ' + cls, word);
  c.title = [partners.length ? t('protect.partner_text', { names: partners.join(', ') }) : '', t('protect.' + level + '_text')].filter(Boolean).join(' ');
  if (!reasons.length) return c;
  const why = el('span', 'chip ' + (level === 'none' ? 'danger' : 'warn'), reasons[0]);
  why.title = [...reasons, ...(Array.isArray(n.why) ? n.why : []).filter((w) => Office.has('protect.why_text.' + w)).map((w) => t('protect.why_text.' + w)),
    ...((!opts || opts.partners !== false) && (Array.isArray(n.lacks) ? n.lacks : []).length ? [t('protect.why_text.partner_lacks')] : [])].join(' · ');
  const pair = el('span', 'protect-pair');
  pair.append(c, why);
  return pair;
};
/** A list of names, five at most: «a, b, c, d, e … (+3)» */
const namesSome = (list) => (Array.isArray(list) ? list : []).slice(0, 5).join(', ') + ((list || []).length > 5 ? ` … (+${list.length - 5})` : '');
Office.namesSome = namesSome;
/** The reasons of a backupChip's note in words: the level's (set vs. what the backups made), then the partners missed */
function backupReasons(n, opts) {
  const set = n.set ? t('protect.' + n.set) : '';
  const since = n.since ? Office.fmt.date(n.since) : '';
  const out = (Array.isArray(n.why) ? n.why : []).map((w) => t('protect.why.' + w, { set, since }));
  if (!opts || opts.partners !== false) {
    (Array.isArray(n.missed) ? n.missed : []).forEach((m) => out.push(t('protect.why.partner_' + (['skipped', 'failed'].includes(m.why) ? m.why : 'never'), { name: m.name })));
    (Array.isArray(n.lacks) ? n.lacks : []).forEach((l) => out.push(t('protect.why.partner_lacks', { name: l.name, list: namesSome(l.list) })));
  }
  return out;
}

/**
 * Explanations on chips (and anything with data-tip). A chip's title becomes
 * a small bubble: shown on hover with a mouse, and on click or tap everywhere —
 * the click stays with the chip, so a row under it doesn't fold. Chips that do
 * something themselves (own onclick, data-own, inside a button or link) keep
 * their click and only show the bubble on hover.
 */
let tipBox = null, tipFor = null, tipPinned = false, tipTimer = 0;
const TIP_SEL = '.chip[title], .chip[data-tip], [data-tip]';
const fineHover = window.matchMedia ? window.matchMedia('(hover: hover) and (pointer: fine)') : { matches: true };

function tipText(node) {
  if (node.hasAttribute('title')) {       // no native tooltip on top of ours
    node.dataset.tip = node.getAttribute('title');
    node.removeAttribute('title');
  }
  return node.dataset.tip || '';
}
function ownClick(node) {
  return !!(node.onclick || node.dataset.own || node.parentElement && node.parentElement.closest('button, a, label'));
}
function showTip(node, pinned) {
  const text = tipText(node);
  if (!text) return;
  if (!tipBox) {
    tipBox = el('div', 'tip');
    tipBox.setAttribute('role', 'tooltip');
    ROOT.appendChild(tipBox);
  }
  tipBox.textContent = text;
  tipBox.hidden = false;
  tipFor = node;
  tipPinned = pinned;
  // a tip shown by hovering never takes a click meant for what lies under it (1.96: a light tile's long tip over the
  // rows below); a pinned one (a click, a tap) stays selectable
  tipBox.style.pointerEvents = pinned ? '' : 'none';
  const s = fixedSpace();       // the office's own px (the text-size switch's zoom)
  const b = node.getBoundingClientRect();
  const r = { left: b.left / s.k, top: b.top / s.k, bottom: b.bottom / s.k };
  const w = tipBox.offsetWidth, h = tipBox.offsetHeight;
  const left = Math.max(8, Math.min(r.left, s.w - w - 8));
  const below = r.bottom + 6 + h <= s.h - 8;
  tipBox.style.left = left + 'px';
  tipBox.style.top = (below ? r.bottom + 6 : Math.max(8, r.top - 6 - h)) + 'px';
}
function hideTip() {
  clearTimeout(tipTimer);
  if (tipBox) tipBox.hidden = true;
  tipFor = null;
  tipPinned = false;
}
Office.hideTip = hideTip;

function initTips() {
  document.addEventListener('click', (e) => {
    const node = e.target.closest && e.target.closest(TIP_SEL);
    // a control INSIDE a node that explains itself (a row with data-tip holding buttons) keeps its click — only a
    // click on the explaining node itself (or its plain text) opens the explanation (1.36.1: the night watchman's
    // «I know, thanks» on a posture tip never fired — its row carried data-tip)
    const control = e.target.closest && e.target.closest('button, a, label, input, select, textarea, summary');
    if (!node || ownClick(node) || (control && control !== node && node.contains(control))) {
      if (tipPinned && !(tipBox && tipBox.contains(e.target))) hideTip();
      return;
    }
    e.stopPropagation();               // capture phase: the row under the chip never hears of it
    e.preventDefault();
    if (tipFor === node && tipPinned) hideTip(); else showTip(node, true);
  }, true);
  document.addEventListener('mouseover', (e) => {
    if (!fineHover.matches || tipPinned) return;
    const node = e.target.closest && e.target.closest(TIP_SEL);
    if (!node) return;
    tipText(node);
    clearTimeout(tipTimer);
    tipTimer = setTimeout(() => showTip(node, false), 250);
  });
  document.addEventListener('mouseout', (e) => {
    if (tipPinned) return;
    const node = e.target.closest && e.target.closest(TIP_SEL);
    if (node && !node.contains(e.relatedTarget)) hideTip();
  });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hideTip(); });
  window.addEventListener('scroll', hideTip, { passive: true });
  window.addEventListener('resize', hideTip);
}

/**
 * Fold or unfold something without the page jumping: the anchor (the row or
 * heading that was clicked) stays where it is on screen. Content that
 * disappears below keeps its space until the user scrolls up, so the browser
 * doesn't have to pull the page down at the bottom.
 */
Office.keepInPlace = function keepInPlace(anchor, change) {
  const desk = $('#sso-desk');
  const before = anchor && anchor.isConnected ? anchor.getBoundingClientRect().top : null;
  desk.style.minHeight = Math.max(desk.offsetHeight, parseFloat(desk.style.minHeight) || 0) + 'px';
  change();
  if (before !== null && anchor.isConnected) {
    const diff = anchor.getBoundingClientRect().top - before;
    if (Math.abs(diff) > 1) window.scrollBy(0, diff);
  }
  relaxDesk();
};
/** give back the kept space as far as it is below the visible part */
function relaxDesk() {
  const desk = $('#sso-desk');
  const min = parseFloat(desk.style.minHeight);
  if (!min) return;
  const slack = document.documentElement.scrollHeight - window.scrollY - window.innerHeight;
  const next = min - Math.max(0, slack);
  desk.style.minHeight = next > 0 ? next + 'px' : '';
  if (next > 0 && desk.offsetHeight > next + 1) desk.style.minHeight = '';    // the content is taller anyway
}

// ------------------------------------------------------------------ filters and tiles
// One filter bar for every list and two tile builders (2026-10-11, the tiles rebuild). The rule (CLAUDE.md «Tiles»): a
// tile shows a number and decides which rows below are seen — the first click shows or filters, the second shows all
// again; the page says what is filtered in one place (the bar's note line); a tile's choice is kept by the desk, filter
// words, «only …» switches and tile filters never.

/** The filter bar shows itself from this many rows of its list on (or while anything filters) — one constant for all */
Office.FILTER_MIN = 10;

/** Text as a filter compares it: lower case, accents folded (NFD, the combining marks dropped), ß → ss */
const fold = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/ß/g, 'ss');
Office.fold = fold;
/** A filter's words: 'Müller  Fotos' → ['muller', 'fotos'] (folded, split on white space, no empty ones) */
Office.filterWords = (text) => fold(text).split(/\s+/).filter(Boolean);
/**
 * Does it fit? Every word is contained in the folded hay — a string, or a list of strings joined with \u0001 (a word
 * never fits across two of them, like the watchman's entryHay). No words fit everything.
 */
Office.fits = (words, hay) => {
  if (!words || !words.length) return true;
  const h = Array.isArray(hay) ? hay.filter((x) => x !== null && x !== undefined && x !== '').map(fold).join('\u0001') : fold(hay);
  return words.every((w) => h.includes(w));
};

/** Text or a node (or a list of them) into an element */
const putInto = (node, x) => {
  if (x === null || x === undefined || x === false) return node;
  if (Array.isArray(x)) x.forEach((y) => putInto(node, y));
  else node.append(x.nodeType ? x : String(x));
  return node;
};

/**
 * The filter bar every list gets (CLAUDE.md «Tiles», «A long list stays readable»). Built once per visit — the desk
 * holds the bar across its renders and appends bar.el under the list's section head each time; the field keeps its
 * text, the focus and the selection through a drawing (data-keep: calm() lets new looks in while typing).
 *   opts: key (Office.store prefix, used ONLY for the select: '<key>.pick'), label (the field's aria-label),
 *         only {text, hint} (the «only …» switch), select {label, all} (options through bar.options()),
 *         extra [nodes on the right], min (default Office.FILTER_MIN),
 *         onChange(f, what) — called inside Office.keepInPlace(<the control that changed>, …); f = bar.read(),
 *         what = 'words' | 'only' | 'pick' | 'tile' (the chip) | 'all' («Show all») | 'gone' (the switch or the pick
 *         went away by itself: nothing to switch to, the option gone)
 *   bar.read()  → {words, only, pick, tile}
 *   bar.done(n, total, {tile, clear, onlyAvail, parts}) after the desk drew the list: shows or hides the bar, and while
 *         anything narrows the list (words, the «only …» switch, the pick, a tile, a part) the note line under the controls:
 *         «The list shows only: [VMs ×] [Manual ×] [«müller» ×] · 1 of 12 fit — Show all» — a chip per part, each
 *         × takes that part away, «Show all» all of them (the pick too); the active control carries .on
 *         (2026-10-11, Benj: a pick narrowed the list to «1 of 325» and nothing said how to get back);
 *         parts: [[name, clear], …] — more of the desk's own that narrow the list (Ms. Protocolli's time filter), a chip
 *         each after the tile's: its × calls clear() and draws (onChange what 'part'); «Show all» clears them through clear;
 *         order: [name, back] — the list's order while it isn't the list's default (it narrows nothing): said at the end of
 *         the note line, its × calls back() and draws (onChange what 'order'); «Show all» leaves it (a choice, not a filter)
 *   bar.options([[value, text, n], …]), bar.reset(), bar.tile(name | ''), bar.set({text, only, pick})
 */
Office.filterBar = function filterBar(opts) {
  const o = opts || {};
  const min = typeof o.min === 'number' ? o.min : Office.FILTER_MIN;
  const pickKey = o.key && o.select ? o.key + '.pick' : null;
  const s = { pick: (pickKey && Office.store(pickKey)) || '', tile: '', clear: null, focus: null, range: null, parts: [], order: null };
  const box = el('div', 'toolbar filterbar');
  const input = el('input', 'search filter-words');
  input.type = 'search';
  input.placeholder = t('common.filter');
  if (o.label) input.setAttribute('aria-label', o.label);
  input.autocomplete = 'off';
  input.spellcheck = false;
  input.dataset.keep = '1';
  box.appendChild(input);
  let sel = null;
  if (o.select) {
    sel = el('select', 'picker filter-pick');
    if (o.select.label) sel.setAttribute('aria-label', o.select.label);
    sel.dataset.keep = '1';
    box.appendChild(sel);
  }
  let sw = null, cb = null;
  if (o.only) {
    sw = el('label', 'switch filter-only');
    cb = el('input');
    cb.type = 'checkbox';
    sw.append(cb, el('span', '', o.only.text));
    if (o.only.hint) sw.title = o.only.hint;
    box.appendChild(sw);
  }
  const extras = (o.extra || []).filter(Boolean);
  extras.forEach((x) => box.appendChild(x));
  const hits = el('span', 'filter-hits');
  hits.setAttribute('aria-live', 'polite');
  box.appendChild(hits);
  // the note line (CLAUDE.md «Tiles»): «The list shows only: [VMs ×] [Manual ×] · 1 of 12 fit — Show all» — a chip
  // per part that narrows the list (built anew in done())
  const note = el('div', 'filter-note');
  note.hidden = true;
  const chips = el('span', 'filter-chips');
  const noteHits = el('span', 'filter-note-hits');
  noteHits.setAttribute('aria-live', 'polite');
  const all = el('button', 'btn small plain filter-all', t('common.show_all'));
  all.type = 'button';
  const noteText = el('span', 'filter-note-text', t('common.filter_only'));
  const order = el('span', 'filter-order');
  note.append(noteText, chips, noteHits, order, all);
  box.appendChild(note);
  const pickText = new Map();                       // option value → its text (for the pick's chip)

  const read = () => ({ words: Office.filterWords(input.value), only: !!(cb && cb.checked), pick: s.pick, tile: s.tile });
  const change = (anchor, what) => { if (o.onChange) Office.keepInPlace(anchor, () => o.onChange(read(), what)); };
  const setPick = (v) => {
    s.pick = v || '';
    if (sel) sel.value = s.pick;
    if (pickKey) Office.store(pickKey, s.pick || null);
  };
  input.addEventListener('input', () => change(input, 'words'));
  if (cb) cb.addEventListener('change', () => change(sw, 'only'));
  if (sel) sel.addEventListener('change', () => { setPick(sel.value); change(sel, 'pick'); });
  const cleared = (what) => {
    s.tile = '';
    if (what === 'all') s.parts = [];
    if (what === 'all') {
      input.value = '';
      if (cb) cb.checked = false;
      if (s.pick) setPick('');
    }
    if (s.clear) s.clear(what);
    change(box, what);
  };
  // a chip's ×: that part goes, the rest stays
  const chipClick = (what, part) => {
    if (what === 'tile') { cleared('tile'); return; }
    if (what === 'part') { s.parts = s.parts.filter((x) => x !== part); part[1](); change(box, 'part'); return; }
    if (what === 'order') { const back = s.order && s.order[1]; s.order = null; if (back) back(); change(box, 'order'); return; }
    if (what === 'pick') { setPick(''); change(sel || box, 'pick'); return; }
    if (what === 'only') { if (cb) cb.checked = false; change(sw || box, 'only'); return; }
    input.value = '';
    s.range = null;
    change(input, 'words');
  };
  const chipOf = (what, name, part) => {
    const chip = el('button', 'chip filter-chip');
    chip.type = 'button';
    chip.dataset.what = what;
    chip.append(el('span', 'filter-chip-name', name), el('span', 'filter-chip-x', '×'));
    chip.lastChild.setAttribute('aria-hidden', 'true');
    chip.setAttribute('aria-label', t('common.filter_clear_tile', { name }));
    chip.addEventListener('click', () => chipClick(what, part));
    return chip;
  };
  all.addEventListener('click', () => cleared('all'));
  // the focus through a drawing: the desk takes the bar out and puts it back (innerHTML = '' …) — the control that had
  // it gets it back in done(), unless the user went elsewhere meanwhile
  const keepRange = () => { if (s.focus === input) { try { s.range = [input.selectionStart, input.selectionEnd]; } catch (e) { s.range = null; } } };
  box.addEventListener('focusin', (e) => { s.focus = e.target; keepRange(); });
  box.addEventListener('focusout', () => setTimeout(() => {
    const a = document.activeElement;
    if (box.isConnected && !(a && box.contains(a))) s.focus = null;
  }, 0));
  ['input', 'keyup', 'mouseup', 'select'].forEach((ev) => input.addEventListener(ev, keepRange));
  const later = (what, anchor) => Promise.resolve().then(() => change(anchor, what));
  /** the control that had the focus gets it back, unless the user is elsewhere; false while the bar isn't on the page */
  const refocus = () => {
    const f = s.focus, a = document.activeElement;
    if (!f || !box.contains(f)) return true;
    if (!f.isConnected) return false;
    if (a !== f && (!a || a === document.body) && !f.hidden) {
      f.focus({ preventScroll: true });
      if (f === input && s.range) { try { input.setSelectionRange(s.range[0], s.range[1]); } catch (e) { /* not a text field's selection */ } }
    }
    return true;
  };

  const bar = {
    el: box,
    read,
    done(n, total, d) {
      const x = d || {};
      if ('tile' in x) s.tile = x.tile || '';
      if (x.clear) s.clear = x.clear;
      if ('parts' in x) s.parts = (Array.isArray(x.parts) ? x.parts : []).filter((p) => Array.isArray(p) && p[0] && typeof p[1] === 'function');
      if ('order' in x) s.order = Array.isArray(x.order) && x.order[0] && typeof x.order[1] === 'function' ? x.order : null;
      const avail = x.onlyAvail !== false;
      if (sw && !avail && cb.checked) { cb.checked = false; later('gone', box); }    // nothing to switch to: off, drawn anew
      const f = read();
      const filtering = !!(f.words.length || f.only || f.pick || f.tile || s.parts.length);
      // a short list with nothing filtering: the filter's own controls go, the extras (a desk's own buttons) stay —
      // the bar itself only without them
      const quiet = !(total >= min || filtering);
      input.hidden = quiet;
      if (sel) sel.hidden = quiet;
      if (sw) sw.hidden = quiet || !avail;
      box.hidden = quiet && !extras.length;
      const said = t('common.filter_hits', { n, total });
      hits.textContent = '';
      note.hidden = !filtering && !s.order;
      noteText.hidden = !filtering;
      all.hidden = !filtering;
      order.replaceChildren(...(s.order ? [filtering ? '· ' : '', chipOf('order', s.order[0])] : []));
      const parts = [];
      if (f.tile) parts.push(['tile', f.tile]);
      s.parts.forEach((p) => parts.push(['part', p[0], p]));
      if (f.pick) parts.push(['pick', pickText.get(f.pick) || f.pick]);
      if (f.only && sw && !sw.hidden) parts.push(['only', o.only.text]);
      if (f.words.length) parts.push(['words', '«' + input.value.trim() + '»']);
      chips.replaceChildren(...parts.map(([what, name, part]) => chipOf(what, name, part)));
      noteHits.textContent = filtering ? '· ' + said : '';
      input.classList.toggle('on', f.words.length > 0);
      if (sel) sel.classList.toggle('on', !!f.pick);
      if (sw) sw.classList.toggle('on', f.only);
      // the bar may still hang in a section the desk appends after done(): then once its drawing is through
      if (s.focus && !refocus()) Promise.resolve().then(refocus);
      return bar;
    },
    options(list) {
      if (!sel) return bar;
      sel.replaceChildren(new Option(o.select.all || t('common.all'), ''));
      pickText.clear();
      (list || []).forEach(([value, text]) => pickText.set(String(value), String(text)));
      (list || []).forEach(([value, text, n]) => sel.appendChild(new Option(
        n === undefined || n === null ? String(text) : `${text} (${Office.fmt.number(n)})`, String(value))));
      if (s.pick && !(list || []).some(([value]) => String(value) === s.pick)) { setPick(''); later('gone', box); }    // its option gone
      sel.value = s.pick;
      return bar;
    },
    reset() {
      input.value = '';
      if (cb) cb.checked = false;
      s.tile = '';
      s.parts = [];
      s.range = null;
      return bar;
    },
    tile(name) { s.tile = name || ''; return bar; },
    set(v) {
      const x = v || {};
      if (x.text !== undefined) input.value = String(x.text ?? '');
      if (x.only !== undefined && cb) cb.checked = !!x.only;
      if (x.pick !== undefined) setPick(x.pick);
      return bar;
    },
  };
  return bar;
};

/**
 * A number tile (.stat): div.stat, or button.stat when it does something (on). pressed true/false → aria-pressed (a
 * tile that filters or shows; pressed looks like .card.active); pressed left out with on → no aria-pressed (a tile that
 * opens a dialog — its sub line says so). controls → aria-controls, filters → data-filters (the id of the list it
 * filters: the click test looks for its note line there), tip → title, id, place (Office.place), cls (more classes).
 * label / value / sub: text or nodes; sub a list → one .stat-sub each. The click goes through addEventListener; the
 * desk wraps its own Office.keepInPlace. mark: the text of the active tile's mark (shown while pressed, with .tile-on —
 * Office.sections() gives it, and the click: a desk under the switcher spreads the helper's attributes in).
 */
Office.stat = function stat(o) {
  const b = el(o.on ? 'button' : 'div', 'stat' + (o.alert ? ' alert' : '') + (o.cls ? ' ' + o.cls : ''));
  if (o.on) {
    b.type = 'button';
    b.addEventListener('click', o.on);
    if (o.pressed !== undefined && o.pressed !== null) b.setAttribute('aria-pressed', o.pressed ? 'true' : 'false');
  }
  tileAttrs(b, o);
  b.append(putInto(el('div', 'stat-label'), o.label), putInto(el('div', 'stat-value'), o.value));
  [].concat(o.sub ?? []).filter((x) => x !== '' && x !== null && x !== undefined && x !== false)
    .forEach((x) => b.appendChild(putInto(el('div', 'stat-sub'), x)));
  tileMark(b, o, o.pressed === true);
  return b;
};
/**
 * A light tile (the Night Watchman's areas, 1.96): one line — a traffic light and a name, smaller than a number tile.
 * level: danger (waits for your answer) | warn (something to look at) | note (fine, with a tip: «!») | ok | none (grey:
 * nothing to watch here, or off) — anything else is «not known yet» (–). Never colour alone: each level has its own
 * shape (■ ▲ ●! ● ○, .light-<level>) and the tile says it in its aria-label (common.light.<level>). tip: a few lines of
 * plain text shown on hover — data-own keeps a tap the tile's (a phone has no hover: the section's head says the same).
 * The rest as Office.stat: on, pressed, controls, filters, id, place, mark, cls.
 */
Office.LIGHTS = ['danger', 'warn', 'note', 'ok', 'none'];
Office.light = function light(o) {
  const lv = Office.LIGHTS.includes(o.level) ? o.level : '';
  const b = el(o.on ? 'button' : 'div', 'light-tile ' + (lv ? `light-${lv}` : 'light-unknown') + (o.cls ? ' ' + o.cls : ''));
  if (o.on) {
    b.type = 'button';
    b.addEventListener('click', o.on);
    if (o.pressed !== undefined && o.pressed !== null) b.setAttribute('aria-pressed', o.pressed ? 'true' : 'false');
  }
  tileAttrs(b, { ...o, tip: null });
  const dot = el('span', 'light-dot', lv === 'note' ? '!' : lv ? '' : '–');
  dot.setAttribute('aria-hidden', 'true');
  const name = putInto(el('span', 'light-name'), o.label);
  b.append(dot, name);
  b.setAttribute('aria-label', `${name.textContent}: ${t(`common.light.${lv || 'unknown'}`)}`);
  if (o.tip) {
    b.dataset.tip = String(o.tip);
    b.dataset.own = '1';                 // the tip on hover only: a click or tap stays the tile's
  }
  tileMark(b, o, o.pressed === true);
  return b;
};
function tileAttrs(b, o) {
  if (o.controls) b.setAttribute('aria-controls', o.controls);
  if (o.filters) b.dataset.filters = o.filters;
  if (o.tip) b.title = o.tip;
  if (o.id) b.id = o.id;
  if (o.place) Office.place(o.place, b);
}
/**
 * The active tile's mark (CLAUDE.md «Tiles»): mark = its text («Filter on» / «Open» — Office.sections() gives it), shown
 * only while the tile is on, with .tile-on (the glow); visual only — aria-pressed says it to a screen reader. The mark
 * takes its own room, never a tile's words (a long one-word title as «Mitteilungszentrale» was covered, 2026-10-20): a
 * number tile's floats at the start of its label (the words beside it or under it), a card's ends its head line (the
 * name wraps instead of being cut); any other tile's sits in its corner (the desk keeps that free)
 */
function tileMark(b, o, on) {
  if (!o.mark || !on) return;
  b.classList.add('tile-on');
  const m = el('span', 'tile-mark', o.mark);
  m.setAttribute('aria-hidden', 'true');
  const label = b.querySelector(':scope > .stat-label');
  const head = label ? null : b.querySelector(':scope > .card-head');
  const name = label || head ? null : b.querySelector(':scope > .light-name');
  if (label) label.prepend(m);
  else if (head) head.appendChild(m);
  else if (name) name.after(m);           // a light tile: on its line, after the name
  else b.appendChild(m);
}

/**
 * A choice tile (.card) as restore's, logs' and cleanup's: button.card[aria-pressed] (on given; else a div.card).
 * name, icon (text or node, before the name), chip (text or node or a list: in the head after the name), count (a
 * number: the head's right), lines — each a string (.card-line), [left, right] (.card-figures) or a node —, extra
 * (nodes at the end), active (.active + aria-pressed true), controls, filters, tip, id, place, cls, mark as Office.stat.
 */
Office.tile = function tile(o) {
  const c = el(o.on ? 'button' : 'div', 'card' + (o.active ? ' active' : '') + (o.cls ? ' ' + o.cls : ''));
  if (o.on) {
    c.type = 'button';
    c.setAttribute('aria-pressed', o.active ? 'true' : 'false');
    c.addEventListener('click', o.on);
  }
  tileAttrs(c, o);
  const head = el('div', 'card-head');
  if (o.icon !== undefined && o.icon !== null) head.appendChild(o.icon.nodeType ? o.icon : el('span', 'card-icon', o.icon));
  head.appendChild(putInto(el('span', 'card-name'), o.name));
  [].concat(o.chip ?? []).filter((x) => x !== '' && x !== null && x !== undefined && x !== false)
    .forEach((x) => { const n = x.nodeType ? x : el('span', 'chip', x); n.classList.add('card-chip'); head.appendChild(n); });
  if (typeof o.count === 'number') head.appendChild(el('span', 'card-count', Office.fmt.number(o.count)));
  c.appendChild(head);
  (o.lines || []).filter((x) => x !== '' && x !== null && x !== undefined && x !== false).forEach((x) => {
    if (Array.isArray(x)) c.appendChild(putInto(el('div', 'card-figures'), [putInto(el('span'), x[0]), putInto(el('span'), x[1] ?? '')]));
    else c.appendChild(x.nodeType ? x : putInto(el('div', 'card-line'), x));
  });
  (o.extra || []).filter(Boolean).forEach((x) => c.appendChild(x));
  tileMark(c, o, !!o.active);
  return c;
};

// ------------------------------------------------------------------ sections (tiles v2)
/*
 * The section switcher (2026-10-11, tiles v2 — CLAUDE.md «Tiles»): a tile is a section. The row of tiles is the page's
 * table of contents; under it stands the chosen tile's section alone — or, nothing chosen, every section in the row's
 * order. The active tile glows and says «Filter on» / «Open» (.tile-on, .tile-mark); after a click the chosen section is
 * in view (the viewport rule: a desktop brings its head in only when it isn't, a phone puts it at the top under
 * Unraid's header, sticky, with «◂ All»). Mr. Restori's renderTiles()/renderSection() made general.
 *
 *   const sw = Office.sections({
 *     id: ID,                       // the store key `<id>.tile`, the routes #/<id>/<tile>, the places tile.<tile>
 *     key: 'restore.section',       // optional: a key the desk kept before
 *     grid: 'cards rs-tiles',       // the row's classes (cards | stats | the desk's own)
 *     tiles: [ … ] or () => [ … ],  // the row's order = the «nothing active» page's order
 *       { id, key,                  // key: the tile's name in the desk's lang file (its place for the search)
 *         tile: (a) => Office.tile({ name: T(key), …, ...a }),   // a = {on, pressed, active, controls, filters, mark,
 *                                   //   place}: spread it into Office.stat / Office.tile — the helper's click and marks
 *         section: () => node       // a section tile: its own section (a node holding one .section-head; null: none)
 *                | 'name',          // … or a section of `sections` (shared by several tiles)
 *         filters: T('stat.vms') }  // a filter tile: that shared section filtered — its name in the bar's note line;
 *                                   //   never kept (the store keeps the last section choice; a new visit starts there)
 *     sections: { name: () => node },   // the shared sections: each once on the «nothing active» page, at its first tile
 *     default: 'apps',              // the start tile ('' = nothing) — only while the store has no choice
 *     onPick(id, how) {},           // how: click | route | store (a visit without a tile's route) | all («◂ All») |
 *                                   //   clear (the bar's chip, «Show all») — the desk sets its filter state before
 *                                   //   anything is drawn
 *     wants: (sub) => bool,         // optional: a sub-route naming a tile the list may only have later (a partner's)
 *     filter: {                     // optional: a filter over the row (1.96, the Night Watchman's 24 tiles) — an
 *       label: () => T('…'),        //   Office.filterBar above the tiles (built at its first use: label and only may be
 *                                   //   functions, the strings come later): its words, and «only …» (only: {text, hint});
 *       only: { text, hint },       //   a tile stays in the row when its words fit (words(x): its name, what it holds)
 *       words: (x) => [ … ],        //   and, with «only …», it has a finding (finding(x)). The chosen tile always stays;
 *       finding: (x) => bool },     //   nothing chosen, the page shows the sections of the tiles in the row. Never kept:
 *                                   //   a new visit (mount) starts with the whole row. The bar's note line says it.
 *   });
 *   sw.el        <div class="sections">: the row (sw.grid) and the body (sw.body, [data-sections-body]); with `filter` its
 *                bar first (sw.bar)
 *   sw.render()  row and body anew (a new state, every answer of the agent) — the choice stays; in keepInPlace(sw.grid)
 *   sw.pick(id[, how])   like a click: the active one again → nothing; stores a section tile, never a filter tile
 *   sw.active()  the active tile's id, or '' (also while the chosen one isn't in the list)
 *   sw.mount(sub)        from the desk's mount(root, sub): a tile's sub-route picks it (true, the address back to #/<id>);
 *                        else the stored choice or the default, a filter tile off (false: sub is the desk's)
 *   sw.places()  [{kind: 'tile', key, anchor, route}] of the tiles with a key — the desk adds them to Office.places()
 *   sw.note([name])      {tile, clear} for bar.done() of the section `name`: the active filter tile's words, or ''
 *   sw.clear()   nothing active, drawn, the page back to the row (the bar's clear())
 * Nothing is hidden: a section not chosen isn't drawn. The body says what it holds: data-active (the tile), data-sections
 * (the sections drawn, in order) — the click test reads them.
 */
const SECTIONS_PHONE = 768;               // below: the phone's viewport rule
/** What Unraid keeps fixed above the page (its menu when sticky — the desktop's; a phone's is static: 0), in the office's px */
function unraidAbove() {
  const menu = document.getElementById('menu');
  if (!menu || typeof getComputedStyle !== 'function' || !/^(sticky|fixed)$/.test(getComputedStyle(menu).position)) return 0;
  return menu.offsetHeight || 0;
}
const isPhone = () => (window.matchMedia ? !window.matchMedia(`(min-width: ${SECTIONS_PHONE}px)`).matches : window.innerWidth < SECTIONS_PHONE);
Office.sections = function sections(opts) {
  const o = opts || {};
  const desk = String(o.id || '');
  const key = o.key || `${desk}.tile`;
  const shared = o.sections || {};
  const list = () => ((typeof o.tiles === 'function' ? o.tiles() : o.tiles) || []).filter((x) => x && x.id);
  const box = el('div', 'sections');
  const grid = el('div', o.grid || 'cards');
  const body = el('div', 'sections-body');
  body.id = o.bodyId || `${desk}-sections`;
  body.dataset.sectionsBody = '1';
  box.append(grid, body);
  // the row's filter (o.filter): a bar above the tiles, shown whatever the row's length (min 0), its note line the one place
  // that says the row is narrowed; its onChange runs inside keepInPlace already. Built at its first use, not when the
  // desk's script loads: its words (label, only — given as text or as a function) come from strings loaded later
  const fo = o.filter || null;
  let fbar = null;
  const barGet = () => {
    if (!fo || fbar) return fbar;
    const v = (x) => (typeof x === 'function' ? x() : x);
    fbar = Office.filterBar({ label: v(fo.label), only: v(fo.only), min: 0, onChange: () => draw() });
    fbar.el.classList.add('sections-filter');
    box.prepend(fbar.el);
    return fbar;
  };
  const ids = new Map();          // section name -> the id its element had when last drawn (data-filters points there)
  const nodes = new Map();        // tile id -> its node as last drawn
  let chosen = null;              // the choice; null: not read yet (the store, else the default)

  const tileOf = (id) => (id ? list().find((x) => x.id === id) || null : null);
  const nameOf = (x) => (typeof x.section === 'string' ? x.section : x.id);
  const isFilter = (x) => !!(x && x.filters);
  const sectionId = (name) => ids.get(name) || `${desk}-s-${name}`;
  const fromStore = () => { const v = Office.store(key); return v === null ? String(o.default || '') : v; };
  const current = () => {
    if (chosen === null) chosen = fromStore();
    return tileOf(chosen) ? chosen : '';
  };
  /** The tiles the row shows: all, or those the filter lets through (the chosen one always) */
  const shownList = (cur = current()) => {
    const all = list();
    if (!barGet()) return all;
    const f = fbar.read();
    if (!f.words.length && !f.only) return all;
    return all.filter((x) => x.id === cur || ((!f.words.length || Office.fits(f.words, fo.words ? fo.words(x) : [x.id]))
      && (!f.only || !!(fo.finding && fo.finding(x)))));
  };

  function sectionNode(name) {
    const own = list().find((x) => x.id === name && typeof x.section === 'function');
    const fn = typeof shared[name] === 'function' ? shared[name] : own ? own.section : null;
    const node = fn ? fn() : null;
    if (!node || !node.nodeType) return null;
    // a section its desk keeps and hands over again (Ms. Snapshotini's list): without what stickyHead() gave it last time
    node.querySelectorAll('.section-all').forEach((n) => n.remove());
    node.querySelectorAll('.sticky').forEach((n) => n.classList.remove('sticky'));
    if (!node.id) node.id = `${desk}-s-${name}`;
    ids.set(name, node.id);
    node.dataset.section = name;
    return node;
  }

  function tileNode(x, cur) {
    const on = x.id === cur;
    const filt = isFilter(x);
    const a = {
      on: () => pick(x.id, 'click'), pressed: on, active: on, controls: body.id,
      filters: filt ? sectionId(nameOf(x)) : undefined, mark: t(filt ? 'common.tile_filter' : 'common.tile_open'),
      place: x.place || `tile.${x.id}`,
    };
    const n = typeof x.tile === 'function' ? x.tile(a) : null;
    if (!n || !n.nodeType) return null;
    // the one place for these: what the desk's builder left out, the helper sets anyway
    n.dataset.tile = x.id;
    n.dataset.shows = nameOf(x);                            // the section it shows (the click test compares the body)
    n.setAttribute('aria-pressed', on ? 'true' : 'false');
    n.setAttribute('aria-controls', body.id);
    if (filt) n.dataset.filters = a.filters; else delete n.dataset.filters;
    if (!n.dataset.place) Office.place(a.place, n);
    if (on && !n.classList.contains('tile-on')) tileMark(n, a, true);
    return n;
  }

  /** «◂ All» and the sticky head: the chosen section's head (the phone keeps it at the top while its section scrolls) */
  function stickyHead(node) {
    const head = node && node.querySelector ? node.querySelector('.section-head') : null;
    if (!head) return;
    head.classList.add('sticky');
    const above = unraidAbove();
    head.style.top = above + 'px';
    head.style.scrollMarginTop = above + 'px';
    const all = el('button', 'chip section-all', t('common.tile_all'));
    all.type = 'button';
    all.addEventListener('click', () => pick('', 'all'));
    const bar = head.querySelector('.section-bar') || head;
    bar.prepend(all);
  }

  function draw() {
    const cur = current();
    const f = document.activeElement;
    const had = f && f !== grid && grid.contains(f) ? (f.dataset || {}).tile : null;
    nodes.clear();
    // the body first: the sections' ids are what the tiles' data-filters point at (a desk's own id stays its own)
    body.replaceChildren();
    const drawn = [];
    const add = (name) => {
      if (drawn.includes(name)) return null;
      const node = sectionNode(name);
      if (!node) return null;
      drawn.push(name);
      body.appendChild(node);
      return node;
    };
    if (cur) stickyHead(add(nameOf(tileOf(cur))));
    else shownList(cur).forEach((x) => add(nameOf(x)));
    body.dataset.active = cur;
    body.dataset.sections = drawn.join(' ');
    drawRow(cur, had);
  }

  /** the row alone: the tiles anew, the body untouched (a switch in a section that changes what a tile says) */
  function drawRow(cur = current(), had = null) {
    if (had === null) {
      const f = document.activeElement;
      had = f && f !== grid && grid.contains(f) ? (f.dataset || {}).tile : null;
    }
    nodes.clear();
    grid.replaceChildren();
    const shown = shownList(cur);
    shown.forEach((x) => {
      const n = tileNode(x, cur);
      if (!n) return;
      nodes.set(x.id, n);
      grid.appendChild(n);
    });
    if (fbar) fbar.done(shown.length, list().length, { onlyAvail: true });
    if (had && nodes.has(had) && document.activeElement !== nodes.get(had)) nodes.get(had).focus({ preventScroll: true });
  }

  /** the one deliberate move after a pick (CLAUDE.md «Tiles», the viewport rule) — keepInPlace came first */
  function move(how, was) {
    if (!grid.isConnected) return;
    const above = unraidAbove();
    const cur = current();
    if (cur) {
      const head = body.querySelector('.section-head');
      if (!head) return;
      const r = head.getBoundingClientRect();
      if (isPhone()) {
        // a short section: room below it, so its head can stand at the top (given back as the user scrolls up — relaxDesk)
        const top = Math.max(0, Math.round(r.top + window.scrollY - above));
        const desk = $('#sso-desk');
        const doc = document.documentElement;
        const short = top + window.innerHeight - (doc.scrollHeight || 0);
        if (desk && short > 0) desk.style.minHeight = Math.max(desk.offsetHeight, parseFloat(desk.style.minHeight) || 0) + short + 'px';
        window.scrollTo({ top, behavior: 'auto' });
      } else if ((r.top < above || r.bottom > window.innerHeight) && head.scrollIntoView) head.scrollIntoView({ block: 'nearest' }); /* reveal */
      return;
    }
    // nothing active: on a phone back to the row — the tile that went off in view (at the top), when it isn't
    const off = nodes.get(was);
    if (!off || !isPhone()) return;
    const r = off.getBoundingClientRect();
    if (r.top < above || r.bottom > window.innerHeight) window.scrollTo({ top: Math.max(0, Math.round(r.top + window.scrollY - above - 12)), behavior: 'auto' });
  }

  function pick(id, how) {
    const h = how || 'click';
    const was = current();
    let next = String(id || '');
    if (h === 'click' && next === was) next = '';
    chosen = next;
    const x = tileOf(next);
    if (!isFilter(x) && h !== 'start') Office.store(key, next);   // a filter tile is never kept: the last section choice stays; 'start' = a desk's own opening, never kept
    if (o.onPick) o.onPick(current(), h);
    if (grid.isConnected) Office.keepInPlace(grid, draw); else draw();
    if (h === 'route' || h === 'start') return;
    move(h, was);
    const focus = nodes.get(current() || was);
    if (focus && h !== 'clear') focus.focus({ preventScroll: true });
  }

  const sw = {
    el: box, grid, body,
    get bar() { return barGet(); },
    render() { if (grid.isConnected) Office.keepInPlace(grid, draw); else draw(); return sw; },
    /** only the tiles anew, at once — for a switch inside a section whose tile line changes with it (CLAUDE.md «Tiles») */
    row() { if (grid.isConnected) Office.keepInPlace(grid, () => drawRow()); else drawRow(); return sw; },
    pick(id, how) { pick(id, how); return sw; },
    active: () => current(),
    mount(sub) {
      chosen = null;                                        // a new visit: the stored choice (never a filter tile)
      if (barGet()) fbar.reset();                           // … and the whole row: the row's filter is never kept
      const s = String(sub || '');
      if (s && (tileOf(s) || (o.wants && o.wants(s)))) {
        chosen = s;
        if (!isFilter(tileOf(s))) Office.store(key, s);
        if (o.onPick) o.onPick(current(), 'route');
        Office.subroute('');
        return true;
      }
      if (o.onPick) o.onPick(current(), 'store');
      return false;
    },
    places: () => list().filter((x) => x.key && !String(x.id).includes(':'))
      .map((x) => ({ kind: 'tile', key: x.key, anchor: x.place || `tile.${x.id}`, route: `#/${desk}/${x.id}` })),
    note(name) {
      const x = tileOf(current());
      return { tile: isFilter(x) && (!name || nameOf(x) === name) ? String(x.filters) : '', clear: sw.clear };
    },
    clear() { pick('', 'clear'); },
  };
  return sw;
};

// ------------------------------------------------------------------ the schedule tile
/*
 * One schedule tile, the same on every desk (2026-10-29): «Schedule» in the row of Office.sections() — when the desk's
 * job runs next (its line in the plugin's cron file, officeJobSchedule() as the state carries it), when it last ran and
 * how that ended, «Off» without a line. A section tile like any other: its section is the desk's schedule settings, the
 * tile a place #/<desk>/schedule. The desk hands it among its tiles:
 *
 *   tiles: () => [ …, Office.scheduleTile(ID, {
 *     schedule: state.schedule,     // officeJobSchedule(): {enabled, custom (the cron line), next (unix|null)}; null: off
 *     every: T('…'),                // instead of a cron line: how often it goes by itself (the Night Watchman's rounds);
 *     next: 1761708600,             //   with `next` of its own (unix) — never «Off»
 *     last: { at, how },            // the last run: unix, and how it ended — ok | failed | stopped | partly | refused |
 *                                   //   skipped | running (null/absent: not run yet)
 *     sub: [ … ],                   // the desk's own lines under these (text or nodes)
 *     value: T('…'),                // the desk's own words instead of the next run (none set up, paused, nothing runs them)
 *     alert: bool,                  // default: the last run failed or went only partly
 *     card: true,                   // a .card (Office.tile) for a row of cards; default a number tile (Office.stat)
 *     chip: T('…'),                 // a card's warn label (default: how the last run ended while alert; null: none)
 *     key: 'tile.schedule',         // the tile's name in the desk's lang file (its place for the search); its words
 *     name: T('…'),                 //   default T(key) when the desk has it, else the office's «Schedule»
 *     section: () => node,          // the desk's schedule settings (a node holding one .section-head)
 *   }) ]
 * Every desk with a schedule passes this (backup and jack since 2026-10-30): docs/DEVELOPMENT.md «Tiles and lists».
 */
const SCHED_HOW = ['ok', 'failed', 'stopped', 'partly', 'refused', 'skipped', 'running'];
/** When a run comes next, short: «03:30» today, «Tomorrow, 03:30», a weekday within the week, else the date */
Office.scheduleWhen = function scheduleWhen(at, now = Date.now() / 1000) {
  if (!at) return '–';
  const day = (s) => { const d = new Date(s * 1000); return new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime(); };
  const days = Math.round((day(at) - day(now)) / 86400000);
  const time = Office.fmt.time(at);
  if (days === 0) return time;
  if (days === 1) return t('office.schedule.tomorrow', { time });
  if (days > 1 && days < 7) {
    const wd = intl('DateTimeFormat', { weekday: 'long' }).format(new Date(at * 1000));
    return t('office.schedule.on_day', { day: wd, time });
  }
  return Office.fmt.date(at);
};
/** The last run in words: «Last: 3 hours ago · done», «Running now», «Not run yet» */
Office.scheduleLast = function scheduleLast(last) {
  if (!last || !last.at) return t('office.schedule.never');
  const how = SCHED_HOW.includes(last.how) ? last.how : 'ok';
  if (how === 'running') return t('office.schedule.running');
  return t('office.schedule.last', { when: Office.fmt.relative(last.at), how: t(`office.schedule.how.${how}`) });
};
Office.scheduleTile = function scheduleTile(desk, opts) {
  const o = opts || {};
  const key = o.key || 'tile.schedule';
  return {
    id: 'schedule', key, place: 'tile.schedule', section: o.section,
    tile: (a) => {
      const sc = o.schedule || null;
      const fixed = !!o.every;
      const on = fixed || !!(sc && sc.enabled);
      const cron = !fixed && on ? String(sc.custom || '') : '';
      const next = fixed ? Number(o.next) || 0 : on ? Number(sc.next) || 0 : 0;
      // a next time already past (a page left open, a state kept while a disk slept): due, never a time gone by (B14)
      const when = next ? (next < Date.now() / 1000 - 60 ? t('office.schedule.due') : Office.scheduleWhen(next)) : '';
      const value = o.value || (!on ? o.off || t('office.schedule.off') : when || (cron ? Office.fmt.cron(cron) : '–'));
      const how = o.last && o.last.at && SCHED_HOW.includes(o.last.how) ? o.last.how : '';
      const lines = [o.value ? '' : on ? (fixed ? o.every : next ? Office.fmt.cron(cron) : '') : t('office.schedule.off_sub'),
        Office.scheduleLast(o.last), ...[].concat(o.sub ?? [])].filter((x) => x !== '' && x !== null && x !== undefined && x !== false);
      const name = o.name || (Office.has(`${desk}.${key}`) ? t(`${desk}.${key}`) : t('office.schedule.title'));
      const tip = [next ? t('office.schedule.next', { when: Office.fmt.date(next, true) }) : '', ...lines.filter((x) => typeof x === 'string'),
        cron ? `cron: ${cron}` : ''].filter(Boolean).join('\n');
      const alert = o.alert !== undefined ? !!o.alert : how === 'failed' || how === 'partly';
      const cls = 'sched-tile' + (on ? '' : ' sched-off');
      if (o.card) {
        // a card says its first line in words: «Next time: 03:30» (a number tile's value stands under its label)
        const chip = o.chip !== undefined ? o.chip : alert && how ? t(`office.schedule.how.${how}`) : null;
        return Office.tile({ name, icon: '⏱', lines: [!o.value && when ? t('office.schedule.next', { when }) : value, ...lines],
          chip: chip ? (chip.nodeType ? chip : el('span', 'chip warn', chip)) : null, tip, cls: cls + (on ? '' : ' empty-card'), ...a });
      }
      return Office.stat({ label: name, value, sub: lines, tip, alert, cls, ...a });
    },
  };
};

/**
 * The schedule tile's section, its usual body: a .box with one row — the schedule in words (or «Off» and the desk's
 * offWords), the next run, the last and how it ended — and the desk's notes under it (what slept, what it never does).
 *   section.appendChild(Office.scheduleBox({ schedule: state.schedule, last, offWords: T('…'), notes: [T('…')] }))
 * off (here and at the tile): the desk's own word for «Off», where the tile's name isn't «Schedule» — in three languages the word goes by it
 */
Office.scheduleBox = function scheduleBox(o) {
  const sc = o.schedule || {};
  const box = el('div', 'box');
  const row = el('div', 'row nocheck');
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', sc.enabled ? Office.fmt.cron(sc.custom) : o.off || t('office.schedule.off')));
  const meta = el('div', 'row-meta');
  if (sc.enabled && sc.next) {
    const next = el('span', '', t('office.schedule.next', { when: Office.scheduleWhen(sc.next) }));
    next.title = Office.fmt.date(sc.next, true);
    meta.appendChild(next);
  } else if (!sc.enabled && o.offWords) meta.appendChild(el('span', '', o.offWords));
  const last = el('span', '', Office.scheduleLast(o.last));
  if (o.last && o.last.at) last.title = Office.fmt.date(o.last.at, true);
  meta.appendChild(last);
  main.appendChild(meta);
  row.appendChild(main);
  box.appendChild(row);
  (o.notes || []).filter(Boolean).forEach((n) => box.appendChild(el('p', 'role sched-note', n)));
  return box;
};

/**
 * The schedule dialog every desk without one of its own offers (the same choices as Ms. Moverelli's): every day at a
 * time, a cron line of its own, or not on its own. Posts `<desk>.<action>` {cron} ('' = off — the agent reads it with
 * cronField() and sets it with officeJobSetSchedule()); after(j) gets the answer (its state) once saved.
 *   Office.scheduleDialog(ID, { schedule: state.schedule, intro: T('…'), time: '03:30', action: 'schedule', after })
 */
Office.scheduleDialog = function scheduleDialog(desk, opts) {
  const o = opts || {};
  const sc = o.schedule || {};
  const cur = (sc.enabled && sc.custom) || '';
  const pad = (n) => String(n).padStart(2, '0');
  const m2 = /^(\d{1,2}) (\d{1,2}) \* \* \*$/.exec(cur);
  let mode = sc.enabled ? (m2 ? 'daily' : 'custom') : 'daily';
  const time = el('input', 'input');
  time.type = 'time';
  time.value = m2 ? `${pad(m2[2])}:${pad(m2[1])}` : o.time || '03:30';
  const [dh, dm] = (o.time || '03:30').split(':').map(Number);
  const cron = el('input', 'input mono');
  cron.value = cur || `${dm} ${dh} * * *`;
  cron.spellcheck = false;
  const box = el('div', 'sched-dialog');
  if (o.intro) box.appendChild(el('p', '', o.intro));
  const name = `sched-${desk}`;
  const option = (id, text, hint, extra) => {
    const label = el('label', 'check');
    const input = el('input');
    input.type = 'radio';
    input.name = name;
    input.checked = mode === id;
    input.onchange = () => { mode = id; update(); };
    const span = el('span', '', text);
    if (hint) span.appendChild(el('small', '', hint));
    label.append(input, span);
    box.appendChild(label);
    if (extra) box.appendChild(el('div', 'sched-field')).appendChild(extra);
  };
  option('daily', t('office.schedule.daily'), t('office.schedule.daily_hint'), time);
  option('custom', t('office.schedule.custom'), t('office.schedule.custom_hint'), cron);
  option('off', t('office.schedule.off_choice'), t('office.schedule.off_hint'));
  const update = () => { time.disabled = mode !== 'daily'; cron.disabled = mode !== 'custom'; };
  update();
  return Office.dialog({
    title: o.title || t('office.schedule.title'),
    body: box,
    buttons: [
      { text: t('common.cancel') },
      { text: t('office.schedule.save'), kind: '', act: async () => {
        let expr = '';
        if (mode === 'daily') {
          if (!/^\d\d:\d\d$/.test(time.value)) { Office.toast(t('office.schedule.need_time'), true); return false; }
          const [h, m] = time.value.split(':').map(Number);
          expr = `${m} ${h} * * *`;
        } else if (mode === 'custom') expr = cron.value.trim();
        const j = await Office.api.post(`${desk}.${o.action || 'schedule'}`, { cron: expr });
        if (!j.ok) { Office.toast(Office.errorText(j.error, desk), true); return false; }
        if (!j.live) Office.toast(t('office.schedule.not_live'), true);
        else Office.toast(expr ? t('office.schedule.saved_on', { when: Office.fmt.cron(expr) }) : t('office.schedule.saved_off'));
        if (o.after) o.after(j);
        return true;
      } },
    ],
  });
};

// ------------------------------------------------------------------ staff
/** Hire one or more desks (the caretaker suggests whom); afterwards the tip jar says hello */
Office.hire = async function hire(ids) {
  const j = await Office.api.post('office.hire', { desks: ids });
  if (!j.ok) { Office.toast(Office.errorText(j.error), true); return false; }
  staffChanged(j.hired);
  tipJar(ids);
  return true;
};
/** Fire a desk: it leaves the tabs and the reception; the agent clears away what was its own (agent/lib/letgo.php) */
Office.fire = async function fire(id) {
  const j = await Office.api.post('office.fire', { desk: id });
  if (!j.ok) { Office.toast(Office.errorText(j.error), true); return false; }
  staffChanged(j.hired);
  return true;
};
/**
 * A desk's name as the object of a verb (its lang key name_object: «den Berater», «al consultor», «il signor Backupsi» —
 * the case, the article and Spanish's «a» belong to the name), else its name
 */
Office.nameObject = function nameObject(id) {
  return t(Office.has(`${id}.name_object`) ? `${id}.name_object` : `${id}.name`);
};
/** A text whose first word may be such a name: its first letter upper case, as every language starts a sentence */
Office.sentence = (s) => (s ? s.charAt(0).toLocaleUpperCase(Office.lang) + s.slice(1) : s);
/**
 * "Let X go?" — with what keeps running (the desk's fire_note); used by the caretaker and every desk's ⋯ menu. A desk
 * may add to it (its `letGo(box)`, Mr. Backupsy's «Also clear away what he kept here»): it fills the box and answers
 * {bind(button), before(), done(result)} — bind gets the «Let go» button, before() runs while the desk is still hired
 * (an unhired desk gets no write actions), the desk is let go whatever it answered or threw, and done() gets its answer.
 */
Office.fireDialog = function fireDialog(id, after) {
  const name = t(`${id}.name`);
  const box = el('div');
  box.appendChild(el('p', '', t('office.fire_text', { name })));
  if (Office.has(`${id}.fire_note`)) box.appendChild(el('p', 'callout', t(`${id}.fire_note`)));
  const desk = Office.desks.get(id);
  let extra = null;
  try { extra = desk && typeof desk.letGo === 'function' ? desk.letGo(box) : null; } catch (e) { extra = null; }
  const d = Office.dialog({
    title: Office.sentence(t('office.fire_title', { name: Office.nameObject(id) })),
    body: box,
    buttons: [
      { text: t('common.cancel') },
      { text: t('office.fire'), kind: 'danger', act: async () => {
        let result = null;
        if (extra && extra.before) {
          try { result = await extra.before(); } catch (e) { result = { ok: false, error: { key: 'internal', params: { detail: String(e && e.message || e) } } }; }
        }
        if (!await Office.fire(id)) return false;
        Office.toast(t('office.fired', { name }));
        if (after) after();
        else if (Office.current && Office.current.id === id) Office.go('#/');
        if (extra && extra.done && result) setTimeout(() => extra.done(result), 0);    // after this dialog closed
        return true;
      } },
    ],
  });
  if (extra && extra.bind) extra.bind(d.buttons[1]);
  return d;
};
function staffChanged(hired) {
  for (const d of CONFIG.desks) d.hired = hired.includes(d.id);
  for (const d of Office.desks.values()) d.hired = hired.includes(d.id);
  tabs();
}

/** "If they do their jobs well, they'd be glad of a tip!" — after hiring, unless switched off or thanked already (a supporter key) */
function tipJar(ids) {
  if (Office.store('tip.never') === '1' || Office.supporter().state === 'valid') return;
  Office.tipJar(ids);
}
/** The tip jar itself — after hiring (ids), or asked for (no ids: the button at the caretaker's team); with a valid supporter key it says thank you */
Office.tipJar = function openTipJar(ids) {
  const sup = Office.supporter();
  const thanked = sup.state === 'valid';
  // the support page's link carries a one-time code (src/supporter.php): the agent later asks the page for the key
  // the tip made — taken now, so the click opens the page at once (a window opened after a wait is blocked)
  let code = null;
  if (supportPage(sup) && sup.id) {
    Office.api.post('office.supporter_code', {}).then((j) => { if (j && j.ok && typeof j.code === 'string') code = j.code; }).catch(() => {});
  }
  const names = (ids || []).map((id) => t(`${id}.name`));
  const box = el('div', 'tip-jar');
  box.appendChild(el('div', 'tip-jar-icon', '☕'));
  const text = el('div');
  const key = !ids ? 'office.tip_text_team' : ids.length > 1 ? 'office.tip_text_many' : 'office.tip_text';
  text.appendChild(el('p', '', thanked ? t('office.supporter_thanks', { name: sup.name }) : t(key, { names: names.join(', ') })));
  text.appendChild(el('p', '', t('office.tip_credit')));     // a share goes to helmi1987, who wrote Jack Emby's tools
  text.appendChild(el('p', '', t('office.tip_shelter')));    // what goes beyond our work goes to animal shelters
  // the key part only once the support page hands keys out (none are issued by hand) — or when one is saved
  if (supportPage(sup) || sup.state !== 'none') text.appendChild(supporterPart(sup));
  const claim = sup.claim && sup.claim.open > 0;     // the support page was opened from here: its key may be waiting
  if (claim) text.appendChild(el('p', 'tip-jar-claim', t('office.supporter_claim_text')));
  const cb = el('input');
  cb.type = 'checkbox';
  if (ids) {                         // after hiring it may stop asking; asked for, it never nags
    const never = el('label', 'check');
    never.append(cb, el('span', '', t('office.tip_never')));
    text.appendChild(never);
  }
  box.appendChild(text);
  const buttons = [{ text: t(thanked ? 'common.close' : 'office.tip_later'), act: () => { if (cb.checked) Office.store('tip.never', '1'); } }];
  const give = (url) => () => {
    if (cb.checked) Office.store('tip.never', '1');
    window.open(url, '_blank', 'noopener,noreferrer');
  };
  if (Office.safeHref(CONFIG.sponsor_url) && /^https:/.test(CONFIG.sponsor_url)) buttons.push({ text: t('office.tip_sponsor'), act: give(CONFIG.sponsor_url) });
  const page = supportPage(sup);     // the support page shows the key right after the tip; else just the PayPal link
  if (claim) buttons.push({ text: t('office.supporter_claim'), act: async () => (await Office.supporterClaim(false)) > 0 });
  if (page) {
    buttons.push({ text: t('office.tip_give_page'), kind: thanked ? undefined : '', act: () => {
      give(code ? `${page}#claim=${code}` : page)();
      if (code) {
        Office.api.post('office.supporter_code', { opened: code }).then((j) => {
          if (j && j.ok) supporterChanged(j.supporter);
        }).catch(() => {});
      }
    } });
  }
  else if (CONFIG.tip_url) buttons.push({ text: t('office.tip_give'), kind: thanked ? undefined : '', act: give(CONFIG.tip_url) });
  // «don't ask again» counts however the dialog ends - Escape, a click outside, ✕ too (2026-10-17, silent controls)
  Office.dialog({ title: t(thanked ? 'office.supporter_thanks_title' : ids ? 'office.tip_title' : 'office.tip_title_team'), body: box, buttons,
    onClose: () => { if (cb.checked) Office.store('tip.never', '1'); } });
};

// ------------------------------------------------------------------ supporter key
/**
 * The supporter key (src/supporter.php): a thank-you for a tip, it unlocks nothing — the office is free
 * and complete. With a valid one the reminders stop (the tip jar after hiring, the team lead's ask) and
 * the team lead shows a small thank-you. {id: this server's ID, state: none|valid|other|invalid,
 * name, date, key_id, level, ask: the team lead asks now}
 */
Office.supporter = () => CONFIG.supporter || { id: null, state: 'none', ask: false };
// the thank-you's level, signed in the key (2026-10-08): only the plate's picture — not a rank, it unlocks nothing
// — a little office story: one coffee, a round, a cake, the whole team toasts a pay rise (2026-10-09: 🥂 for the raise)
const SUPPORTER_PICTURES = { coffee: '☕', round: '☕☕', cake: '🍰', raise: '🥂' };
/** {level, icon, text} of a key — a coffee when it names none (every key from before levels) */
Office.supporterLevel = (sup) => {
  const level = sup && Object.prototype.hasOwnProperty.call(SUPPORTER_PICTURES, sup.level) ? sup.level : 'coffee';
  return { level, icon: SUPPORTER_PICTURES[level], text: t(`office.supporter_level_${level}`) };
};
/**
 * The plate's pictures: each level of the valid keys in level order (☕ ☕☕ 🍰 🥂), with how many keys of it when more
 * than one («☕×3» — 2026-10-09: as many cups as he likes); never a rank; {icon, text} (text: for the title)
 */
Office.supporterPictures = (sup) => {
  const have = sup && Array.isArray(sup.levels) && sup.levels.length ? sup.levels : [Office.supporterLevel(sup).level];
  const levels = Object.keys(SUPPORTER_PICTURES).filter((l) => have.includes(l));
  const n = (l) => Math.max(1, parseInt(((sup && sup.counts) || {})[l], 10) || 1);
  return {
    top: levels[levels.length - 1] || 'coffee',
    count: n,
    icon: levels.map((l) => SUPPORTER_PICTURES[l] + (n(l) > 1 ? `×${n(l)}` : '')).join(' '),
    text: levels.map((l) => (n(l) > 1 ? `${n(l)} × ` : '') + t(`office.supporter_level_${l}`)).join(' · '),
  };
};
function supporterChanged(info) {
  if (info) CONFIG.supporter = info;
  claimArm();
  if (Office.current && Office.current.supporterChanged) Office.current.supporterChanged();
}
const keyDay = (iso) => {
  const d = new Date(`${iso}T12:00:00`);
  return isNaN(d) ? iso : intl('DateTimeFormat', { day: '2-digit', month: '2-digit', year: 'numeric' }).format(d);
};
Office.fmt.day = keyDay;

/** The support page (OFFICE_SUPPORT_URL) with this server's ID and the office's language, null while there is none */
function supportPage(sup) {
  if (typeof CONFIG.support_url !== 'string' || !/^https:\/\//i.test(CONFIG.support_url)) return null;
  try {
    const url = new URL(CONFIG.support_url);
    if (sup.id) url.searchParams.set('id', sup.id);
    url.searchParams.set('lang', Office.lang);
    return url.href;
  } catch (e) { return null; }
}

/** The tip jar's part about the keys: each kept key (picture, level, date, «Remove…»), this server's ID (for the support page or the tip's note) and «Enter key…» */
function supporterPart(sup) {
  const part = el('div', 'tip-jar-key');
  part.appendChild(el('div', 'field-title', t('office.supporter_title')));
  const keys = Array.isArray(sup.keys) ? sup.keys : [];
  if (keys.length) {
    const list = el('ul', 'tip-jar-keys');
    keys.forEach((k) => {
      const li = el('li', k.state === 'valid' ? '' : 'off');
      const level = Office.supporterLevel(k);
      const words = k.state === 'valid' ? t('office.supporter_key_row', { icon: level.icon, level: level.text, name: k.name, date: keyDay(k.date) })
        : k.state === 'other' ? t('office.supporter_other', { id: k.key_id, server: sup.id || '?' }) : t('office.supporter_bad_saved');
      li.appendChild(el('span', '', words));
      const rm = el('button', 'btn small danger plain', t('office.supporter_remove'));
      rm.type = 'button';
      rm.onclick = () => Office.supporterRemoveDialog(k);
      li.appendChild(rm);
      list.appendChild(li);
    });
    part.appendChild(list);
  }
  if (sup.state !== 'valid') {
    const how = !sup.id ? 'office.supporter_no_id' : supportPage(sup) ? 'office.supporter_text_page' : null;
    if (how) part.appendChild(el('p', '', t(how)));
  }
  const line = el('div', 'toolbar');
  const button = (text, cls, act) => {
    const b = el('button', cls, text);
    b.type = 'button';
    b.onclick = act;
    line.appendChild(b);
  };
  if (sup.id && sup.state !== 'valid') {
    const id = el('code', '', sup.id);
    id.title = t('office.supporter_id_title');
    line.append(el('span', '', t('office.supporter_id')), id);
    button(t('common.copy'), 'btn small plain', () => Office.copy(sup.id));
  }
  if (sup.id) button(t(keys.length ? 'office.supporter_enter_more' : 'office.supporter_enter'), 'btn small plain', Office.supporterKeyDialog);
  if (line.childNodes.length) part.appendChild(line);
  return part;
}

/** «Enter key…»: the office checks it (signature, this server) and keeps it in data/office/supporter.json */
Office.supporterKeyDialog = function supporterKeyDialog() {
  const sup = Office.supporter();
  const box = el('div');
  box.appendChild(el('p', '', t('office.supporter_enter_text')));
  const field = el('div', 'field');
  const input = el('input', 'input mono');
  input.autocomplete = 'off';
  input.spellcheck = false;
  input.maxLength = 4000;
  input.setAttribute('aria-label', t('office.supporter_title'));
  field.appendChild(input);
  if (sup.id) field.appendChild(el('small', '', t('office.supporter_for', { id: sup.id })));
  box.appendChild(field);
  const msg = el('p', 'callout warn');
  msg.hidden = true;
  box.appendChild(msg);
  Office.dialog({
    title: t('office.supporter_title'),
    body: box,
    buttons: [
      { text: t('common.cancel') },
      { text: t('office.supporter_save'), kind: '', act: async () => {
        const key = input.value.trim();
        if (!key) { msg.textContent = t('office.supporter_empty'); msg.hidden = false; input.focus(); return false; }
        const j = await Office.api.post('office.supporter_set', { key });
        if (!j.ok) { msg.textContent = Office.errorText(j.error); msg.hidden = false; return false; }
        supporterChanged(j.supporter);
        Office.toast(t(j.added === false ? 'office.supporter_known' : 'office.supporter_saved', { name: (j.key && j.key.name) || j.supporter.name || '' }));
        return true;
      } },
    ],
  });
};

/** «Remove…» of one kept key (k: its row in CONFIG.supporter.keys): nothing changes but the thank-you (and the reminders may come back) */
Office.supporterRemoveDialog = function supporterRemoveDialog(k) {
  const level = Office.supporterLevel(k);
  const which = k && k.state === 'valid' ? t('office.supporter_key_row', { icon: level.icon, level: level.text, name: k.name, date: keyDay(k.date) }) : '';
  const box = el('div');
  if (which) box.appendChild(el('p', '', which));
  box.appendChild(el('p', '', t('office.supporter_remove_text')));
  Office.dialog({
    title: t('office.supporter_remove_title'),
    body: box,
    buttons: [
      { text: t('common.cancel') },
      { text: t('office.supporter_remove_do'), kind: 'danger', act: async () => {
        const j = await Office.api.post('office.supporter_remove', k && k.ref ? { ref: k.ref } : {});
        if (!j.ok) { Office.toast(Office.errorText(j.error), true); return false; }
        supporterChanged(j.supporter);
        Office.toast(t('office.supporter_removed'));
        return true;
      } },
    ],
  });
};

/**
 * Ask the support page (through the agent — never from here) for the key a tip made: auto = the one ask on its own,
 * a minute after the page was opened; else the tip jar's «I've tipped — look for my key». Returns the keys found.
 */
Office.supporterClaim = async function supporterClaim(auto) {
  const j = await Office.api.post('office.supporter_claim', auto ? { auto: true } : {});
  if (!j.ok) {
    if (!auto) Office.toast(Office.errorText(j.error), true);
    return 0;
  }
  supporterChanged(j.supporter);
  if (j.found > 0) Office.toast(t('office.supporter_arrived', { name: j.supporter.name || '' }));
  else if (!auto) Office.toast(t(j.failed > 0 ? 'office.supporter_claim_offline' : 'office.supporter_claim_none'), j.failed > 0);
  return j.found || 0;
};
// the one ask on its own: due `wait` seconds after the answer that said so, made on the next state refresh after that
let claimDue = null;
function claimArm() {
  const c = Office.supporter().claim;
  claimDue = c && typeof c.wait === 'number' ? Date.now() + c.wait * 1000 : null;
}
function claimLook() {
  if (claimDue === null || Date.now() < claimDue || document.hidden) return;
  claimDue = null;                  // once — the agent marks the code asked, a second page asks nothing
  Office.supporterClaim(true);
}

/** The team lead's ask answered — 'later' (again in a month, at most twice more) or 'never'; kept on the server */
Office.supporterAsk = async function supporterAsk(answer) {
  const j = await Office.api.post('office.supporter_ask', { answer });
  if (!j.ok) { Office.toast(Office.errorText(j.error), true); return false; }
  supporterChanged(j.supporter);
  return true;
};

// ------------------------------------------------------------------ «Report a problem or a wish…»
/*
 * The office's reports to its makers (agent/lib/report.php, the feedback concept). The page only asks the
 * agent: office.reports (the list — where each stands, its public issue —, the cap), office.report_preview (everything that would be sent, part by part, a
 * token — no network) and, on «Send» only, office.report_send (the previewed parts still ticked). «Send» stays off
 * until the preview was looked at; a word changed after it: the preview goes, «Send» with it. While «Send» is off, a
 * line beside the buttons says why — the first reason of sendWhy() (2026-10-27: the reason used to sit far up in the
 * dialog). Nothing folds: every part of the preview, the diagnostics' files and «Your reports» show open; only long
 * contents (the log, the words) scroll inside their box. The draft is kept per
 * browser (Office.store report.draft) — a click outside or Escape loses nothing. The office shows only its own words
 * (errors.report_*), never a text of the makers' inbox.
 * Pictures (#6): up to REPORT_IMAGES_MAX screenshots (PNG, JPEG, WebP; chosen, pasted or dropped), each ≤ 2 MB as the
 * browser has it — a WebP becomes a PNG here first where the office's GD can't write WebP (CONFIG.report_images). They
 * go only with the preview: each alone to the web side (office.report_image → a ref in the RAM inbox), then the preview
 * names the refs and the agent draws each anew (src/reportimage.php). In the preview each has its own tick, and
 * «Send» needs one more while any is ticked: «I've looked at the pictures — nothing private on them» (the scrubber
 * can't blank a picture). Pictures are never kept in the draft.
 * Unraid's diagnostics (2026-10-15): one tick in the form, never ticked by default, never remembered. With it the
 * preview has the agent run Unraid's own anonymized diagnostics and clean them once more itself; the page asks
 * office.report_diag until they are ready (size, files, what the office hid) and «Send» waits for them (the line at the
 * buttons says so, with the wave). A sleeping disk: the agent refuses (report_diag_asleep) and a second
 * tick «wake them» appears. They go after the report (the answer's `diagnostics` says whether); a preview thrown away
 * or the dialog closed drops them on the server.
 * Whether the makers' inbox takes reports (2026-10-21: it was archived, every report «failed»): on opening the dialog
 * asks office.report_inbox (the agent's look at the Worker's health, at most every 10 minutes) and says it before
 * anyone writes — «Send» stays: the look can be a few minutes old, the Worker answers at once.
 */
const REPORT_KINDS = ['bug', 'wish', 'question'];
const REPORT_TITLE_MAX = 100;
const REPORT_TEXT_MAX = 4096;      // bytes, UTF-8
const REPORT_TEXT_MIN = 10;
const REPORT_NAME_MAX = 40;
const REPORT_PARTS = ['versions', 'unraid', 'language', 'team', 'error', 'log'];
const REPORT_IMAGES_MAX = 3;
const REPORT_IMAGE_PARTS = ['image1', 'image2', 'image3'];
const REPORT_IMAGE_BYTES = 2 * 1024 * 1024;      // as the browser has it; the agent makes it ≤ 1.5 MB
const REPORT_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const REPORT_DIAG_PART = 'diagnostics';
const REPORT_DIAG_POLL = 2000;     // ms between asking how far Unraid's diagnostics are
// «Your reports»: where one stands (agent/lib/report.php reportStatusAnswer()) and the only public issues linked
const REPORT_STATUS_CHIP = { received: 'quiet', seen: 'accent', done: 'ok' };
const REPORT_PUBLIC_RE = /^https:\/\/github\.com\/dropnook\/UnraidSecretaryOffice\/issues\/(\d{1,9})$/;
const REPORT_YOURS_SHOWN = 3;      // «Your reports»: the newest few, the rest behind «Show all n» (2026-11-22)
const utf8Bytes = (s) => (typeof TextEncoder === 'function' ? new TextEncoder().encode(s).length : unescape(encodeURIComponent(s)).length);

/** The page's last error of a desk as the agent takes it: a key, at most 8 plain params, a time */
function reportLastError(desk) {
  const e = Office.lastError[desk];
  if (!e || !/^[a-z0-9_.]{1,64}$/.test(e.key)) return undefined;
  const params = {};
  Object.entries(e.params || {}).filter(([k, v]) => /^[A-Za-z_][A-Za-z0-9_]{0,31}$/.test(k) && ['string', 'number', 'boolean'].includes(typeof v))
    .slice(0, 8).forEach(([k, v]) => { params[k] = typeof v === 'string' ? v.slice(0, 1000) : v; });
  return { key: e.key, params, at: e.at };
}

/** A picture's bytes as base64 (for office.report_image) */
async function reportBase64(blob) {
  const buf = new Uint8Array(await blob.arrayBuffer());
  let s = '';
  for (let i = 0; i < buf.length; i += 0x8000) s += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
  return btoa(s);
}

/** A WebP as a PNG, drawn by the browser (where the office's GD can't write WebP) — null when it can't */
async function reportWebpToPng(blob) {
  try {
    if (typeof createImageBitmap !== 'function') return null;
    const bmp = await createImageBitmap(blob);
    const c = document.createElement('canvas');
    c.width = bmp.width;
    c.height = bmp.height;
    c.getContext('2d').drawImage(bmp, 0, 0);
    if (bmp.close) bmp.close();
    return await new Promise((resolve) => c.toBlob((b) => resolve(b), 'image/png'));
  } catch (e) {
    return null;
  }
}

/** An address for a picture shown in the dialog ('' where the browser makes none) */
const reportPicUrl = (blob) => { try { return URL.createObjectURL(blob); } catch (e) { return ''; } };
const reportPicDrop = (url) => { try { if (url) URL.revokeObjectURL(url); } catch (e) { /* gone anyway */ } };

/** An error of the report's in the office's words — report_day with the time the next may go */
function reportError(error) {
  const p = (error && error.params) || {};
  if (error && error.key === 'report_day') {
    return t('errors.report_day', { n: Number(p.n) || 25, when: typeof p.next === 'number' ? Office.fmt.date(p.next) : '?' });
  }
  return Office.errorText(error);
}

/**
 * The dialog about a desk: deskId, else the desk shown (the ⋯ menu, the search's item — the reception: the office as a
 * whole); opts.example: the title's example instead of the desk's (`<desk>.report_example`, else the office's).
 * 2026-11-22 (the owner: «Betrifft» said «Das Sekretariat als Ganzes» on a desk's page; uso-inbox #20 came with our
 * title and our text only): no desk fills in a title — the user names the matter (an example in the field, «Send» says
 * it's missing) — and «About» is the desk it was opened from, never a kept draft's. The one kept draft belongs to the
 * desk it is about: shown only in a dialog about that desk, left as it is by a dialog about another one until the user
 * writes there.
 */
Office.reportDialog = function reportDialog(deskId, opts) {
  const desks = [['office', t('office.report_desk_office')]].concat(Office.staffInOrder().map((d) => [d.id, t(`${d.id}.name`)]));
  const asked = deskId || (Office.current && Office.current.id) || 'office';
  const want = desks.some(([id]) => id === asked) ? asked : 'office';
  const kept = Office.storeJson('report.draft') || {};
  const draft = kept && typeof kept === 'object' && (kept.desk || 'office') === want ? kept : {};
  const state = { kind: REPORT_KINDS.includes(draft.kind) ? draft.kind : 'bug', preview: null, sent: false, cap: null, closed: false, inbox: null, images: [], imagesOk: null,
    keeps: Object.keys(draft).length > 0,          // a draft of its own to keep on closing: taken, or written in here
    // what was put into the text for the user (2026-11-22, uso-inbox #20: a wish with not one word of his own): a draft this
    // dialog didn't keep itself (a desk filled it in — a desk's «Send to the developers…») is pre-filled; kept with the draft
    prefill: typeof draft.prefill === 'string' ? draft.prefill : draft.mine === true || typeof draft.text !== 'string' ? '' : draft.text, askedOwn: false };
  const box = el('div', 'sso-report');

  // the head: the team lead's line, the other ways, the cap
  box.appendChild(el('p', '', t('office.report_intro')));
  const ways = el('p', 'sso-report-ways');
  const link = (href, text) => {
    const a = el('a', '', text);
    a.href = href;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    return a;
  };
  if (Office.safeHref(CONFIG.forum_url) && /^https:/.test(CONFIG.forum_url)) ways.append(link(CONFIG.forum_url, t('office.report_forum')), ' · ');
  if (Office.safeHref(CONFIG.issues_url) && /^https:/.test(CONFIG.issues_url)) ways.appendChild(link(CONFIG.issues_url, t('office.report_issues')));
  if (ways.children.length) box.appendChild(ways);
  const capLine = el('p', 'sso-report-cap');
  capLine.hidden = true;
  box.appendChild(capLine);

  // the form
  const form = el('div', 'sso-report-form');
  const field = (label, input, hint) => {
    const f = el('div', 'field');
    const l = el('label', '', label);
    f.append(l, input);
    if (hint) f.appendChild(hint);
    form.appendChild(f);
    return f;
  };
  const kinds = el('div', 'seg sso-report-kinds');
  kinds.setAttribute('role', 'group');
  kinds.setAttribute('aria-label', t('office.report_kind'));
  const kindButtons = REPORT_KINDS.map((k) => {
    const b = el('button', '', t(`office.report_kind_${k}`));
    b.type = 'button';
    b.dataset.kind = k;
    b.setAttribute('aria-pressed', String(k === state.kind));
    b.onclick = () => {
      state.kind = k;
      kindButtons.forEach((x) => x.setAttribute('aria-pressed', String(x.dataset.kind === k)));
      changed();
    };
    kinds.appendChild(b);
    return b;
  });
  field(t('office.report_kind'), kinds);
  const desk = el('select', 'input');
  desks.forEach(([id, name]) => {
    const o = el('option', '', name);
    o.value = id;
    desk.appendChild(o);
  });
  desk.value = want;
  field(t('office.report_desk'), desk);
  const title = el('input', 'input');
  title.maxLength = REPORT_TITLE_MAX;
  title.autocomplete = 'off';
  title.required = true;
  // only a title the user typed (title_own: kept by this dialog since 2026-11-22 — before, a desk's draft brought ours)
  title.value = draft.title_own === true && typeof draft.title === 'string' ? draft.title : '';
  /** The title's example: the opener's, else the desk's (`<desk>.report_example`), else the office's */
  const example = () => (desk.value === want && opts && typeof opts.example === 'string' && opts.example ? opts.example
    : typeof Office.strings[`${desk.value}.report_example`] === 'string' ? t(`${desk.value}.report_example`) : t('office.report_subject_example'));
  title.placeholder = example();
  field(t('office.report_subject'), title);
  const text = el('textarea', 'input sso-report-text');
  text.rows = 6;
  text.value = typeof draft.text === 'string' ? draft.text : '';
  const count = el('small', 'sso-report-count');
  const textField = field(t('office.report_text'), text, count);
  // no word of the user's own (empty, or only what was filled in): asked once, inline — back to the text, or send anyway
  const ownAsk = el('div', 'callout sso-report-own');
  ownAsk.hidden = true;
  textField.appendChild(ownAsk);
  // the pictures: chosen, pasted (anywhere in the dialog) or dropped here
  const pics = el('div', 'sso-report-pics');
  const picList = el('div', 'sso-report-pic-list');
  const picInput = el('input');
  picInput.type = 'file';
  picInput.accept = REPORT_IMAGE_TYPES.join(',');
  picInput.multiple = true;
  picInput.hidden = true;
  const picAdd = el('button', 'btn small', t('office.report_images_add'));
  picAdd.type = 'button';
  picAdd.onclick = () => picInput.click();
  pics.append(picList, picAdd, picInput);
  field(t('office.report_images'), pics, el('small', 'sso-report-pic-hint', t('office.report_images_hint', { n: REPORT_IMAGES_MAX, mb: REPORT_IMAGE_BYTES / 1048576 })));
  // Unraid's diagnostics: only when ticked here — never ticked by default, never remembered
  const tick = (label) => {
    const l = el('label', 'check');
    const cb = el('input');
    cb.type = 'checkbox';
    l.append(cb, el('span', '', label));
    return [l, cb];
  };
  const [diagLabel, diagCb] = tick(t('office.report_diag'));
  const [wakeLabel, wakeCb] = tick(t('office.report_diag_wake'));
  wakeLabel.classList.add('sso-report-diag-wake');
  wakeLabel.hidden = true;
  const diagField = el('div', 'field sso-report-diag');
  const diagTicks = el('div');                 // not straight in .field: its labels are the field's title (office.css)
  diagTicks.append(diagLabel, el('small', '', t('office.report_diag_hint')), wakeLabel);
  diagField.appendChild(diagTicks);
  form.appendChild(diagField);
  // no name field (2026-10-08): nobody is answered by name — the forum is the place for a conversation (the agent
  // still takes an empty one: report.php reportWords())
  box.appendChild(form);

  const msg = el('p', 'callout warn');
  msg.hidden = true;
  const show = el('button', 'btn small', t('office.report_preview'));
  show.type = 'button';
  const showLine = el('div', 'toolbar sso-report-show');
  showLine.appendChild(show);
  box.append(msg, showLine);
  const preview = el('div', 'sso-report-preview');
  preview.hidden = true;
  box.appendChild(preview);
  const done = el('div', 'sso-report-done');
  done.hidden = true;
  box.appendChild(done);
  const yours = el('div', 'sso-report-yours');                   // open when it has entries, nothing to click (2026-10-27)
  yours.hidden = true;
  box.appendChild(yours);

  const words = () => ({ kind: state.kind, desk: desk.value, title: title.value.trim(), text: text.value.trim() });
  const keep = () => {
    if (state.sent || !state.keeps) return;          // nothing written here: another desk's draft stays as it was
    const w = words();
    Office.storeJson('report.draft', { ...w, mine: true, ...(w.title ? { title_own: true } : {}), ...(state.prefill ? { prefill: state.prefill } : {}) });
  };
  /** Words of the user's own: a line of the text that isn't one of the pre-filled ones (spaces aside) — none in an empty text */
  const ownWords = () => {
    const lines = (s) => String(s || '').split('\n').map((l) => l.replace(/\s+/g, ' ').trim()).filter(Boolean);
    const given = new Set(lines(state.prefill));
    return lines(text.value).some((l) => !given.has(l));
  };
  function askOwn() {
    state.askedOwn = true;
    ownAsk.innerHTML = '';
    const back = el('button', 'btn small', t('office.report_own_back'));
    back.type = 'button';
    back.onclick = () => { ownAsk.hidden = true; text.focus(); };
    const anyway = el('button', 'btn small', t('office.report_own_send'));
    anyway.type = 'button';
    anyway.onclick = () => { ownAsk.hidden = true; if (send && !send.disabled && send.onclick) send.onclick(); };
    ownAsk.append(el('p', '', t(`office.report_own_${state.kind}`)), back, ' ', anyway);
    ownAsk.hidden = false;
    if (ownAsk.scrollIntoView) ownAsk.scrollIntoView({ block: 'nearest' });
  }
  const say = (s) => { msg.textContent = s || ''; msg.hidden = !s; };
  let send = null;
  // a picture ticked: only with the tick «I've looked at the pictures»
  const picsOk = () => !(state.boxes || []).some((b) => REPORT_IMAGE_PARTS.includes(b.dataset.part) && b.checked) || !!(state.imagesOk && state.imagesOk.checked);
  const diagBusy = () => !!(state.diag && state.diag.state === 'running');
  /** Why «Send» is off: the first reason that holds as [key, params, wave] — what stops any report first (the messenger
      away, reports closed, the day's used up), then in the order the user meets them (the title, the preview, Unraid's
      diagnostics, the pictures' tick); null = «Send» is on. paintSend() sets «Send» by it and says it beside the buttons. */
  const sendWhy = () => {
    if (!Office.agent.running) return ['agent.away'];
    if (state.closed) return ['office.report_closed_note'];
    if (state.cap && state.cap.left <= 0) return ['office.report_none_left', { when: state.cap.next ? Office.fmt.date(state.cap.next) : '?' }];
    if (!title.value.trim()) return ['office.report_why_title'];
    if (!state.preview) return ['office.report_why_preview'];
    if (diagBusy()) return ['office.report_why_diag', {}, true];
    if (!picsOk()) return ['office.report_why_pictures'];
    return null;
  };
  const why = el('p', 'sso-report-why');         // in the dialog's foot, beside the buttons (put there below)
  why.setAttribute('aria-live', 'polite');
  function paintSend() {
    if (!send) return;
    const r = sendWhy();
    send.disabled = !!r;
    why.innerHTML = '';
    why.hidden = !r || state.sent;
    why.classList.toggle('running', !!(r && r[2]));      // the wave shows only inside .running
    if (r && !state.sent) {
      if (r[2]) why.append(el('span', 'spin'), ' ');
      why.append(t(r[0], r[1] || {}));
    }
  }
  const counter = () => {
    const used = utf8Bytes(text.value.trim());
    count.textContent = t('office.report_count', { used, max: REPORT_TEXT_MAX });
    count.className = 'sso-report-count' + (used > REPORT_TEXT_MAX ? ' missing' : '');
  };
  /** A preview's diagnostics gone on the server (thrown away, the dialog closed) — the agent ends a run still going */
  function dropDiag() {
    const p = state.preview;
    state.diag = null;
    if (p && p.diagnostics && !state.sent && Office.agent.running) Office.api.post('office.report_diag', { token: p.token, drop: true }).catch(() => {});
  }
  function changed() {
    state.keeps = true;
    keep();
    if (ownWords()) ownAsk.hidden = true;
    counter();
    if (state.preview) {
      dropDiag();
      state.preview = null;          // what was shown isn't what would go any more
      preview.hidden = true;
      preview.innerHTML = '';
    }
    paintSend();
  }
  [title, text].forEach((f) => { f.oninput = changed; });
  desk.onchange = () => { title.placeholder = example(); changed(); };
  diagCb.onchange = () => { if (!diagCb.checked) { wakeCb.checked = false; wakeLabel.hidden = true; } changed(); };
  wakeCb.onchange = changed;
  counter();

  function paintPics() {
    picList.innerHTML = '';
    state.images.forEach((p, i) => {
      const fig = el('div', 'sso-report-pic');
      const img = el('img');
      img.src = p.url;
      img.alt = t('office.report_part.image', { n: i + 1 });
      const x = el('button', 'btn small plain', '×');
      x.type = 'button';
      x.title = t('office.report_image_remove');
      x.setAttribute('aria-label', t('office.report_image_remove'));
      x.onclick = () => {
        reportPicDrop(p.url);
        state.images.splice(i, 1);
        paintPics();
        changed();
      };
      fig.append(img, el('small', '', Office.fmt.size(p.blob.size)), x);
      picList.appendChild(fig);
    });
    picAdd.hidden = state.images.length >= REPORT_IMAGES_MAX;
  }
  /** Pictures from the file chooser, the clipboard or a drop: PNG, JPEG, WebP, ≤ 2 MB, at most three */
  async function addPics(files) {
    let added = false;
    let said = false;
    const refuse = (m) => { say(m); said = true; };
    for (const file of files) {
      if (!file || !/^image\//.test(file.type || '')) continue;
      const name = file.name || t('office.report_part.image', { n: state.images.length + 1 });
      if (state.images.length >= REPORT_IMAGES_MAX) { refuse(t('office.report_images_full', { n: REPORT_IMAGES_MAX })); break; }
      if (!REPORT_IMAGE_TYPES.includes(file.type)) { refuse(t('office.report_image_type', { name })); continue; }
      let blob = file;
      if (file.type === 'image/webp' && !(CONFIG.report_images || []).includes('webp')) {
        blob = await reportWebpToPng(file);
        if (!blob) { refuse(t('office.report_image_type', { name })); continue; }
      }
      if (blob.size > REPORT_IMAGE_BYTES) { refuse(t('office.report_image_too_big', { name, mb: REPORT_IMAGE_BYTES / 1048576 })); continue; }
      state.images.push({ blob, name, url: reportPicUrl(blob) });
      added = true;
    }
    if (added) {
      if (!said) say('');
      paintPics();
      changed();
    }
  }
  picInput.onchange = () => { addPics([...(picInput.files || [])]); picInput.value = ''; };
  const picFiles = (list) => [...(list || [])].filter((f) => f && /^image\//.test(f.type || ''));
  box.addEventListener('paste', (e) => {
    const files = picFiles(e.clipboardData && e.clipboardData.files);
    if (!files.length) return;               // text goes where it was pasted
    e.preventDefault();
    addPics(files);
  });
  pics.addEventListener('dragover', (e) => { e.preventDefault(); pics.classList.add('drop'); });
  pics.addEventListener('dragleave', () => pics.classList.remove('drop'));
  pics.addEventListener('drop', (e) => {
    e.preventDefault();
    pics.classList.remove('drop');
    addPics(picFiles(e.dataTransfer && e.dataTransfer.files));
  });
  paintPics();

  function paintCap() {
    const c = state.cap;
    const inboxDown = state.inbox === 'inbox';                          // the makers' side: archived, issues off …
    const inboxClosed = state.inbox === 'closed' || state.inbox === 'github';
    if (inboxDown) {
      capLine.textContent = t('office.report_inbox_note');
    } else if (state.closed || inboxClosed) {
      capLine.textContent = t('office.report_closed_note');
    } else if (c && c.left <= 0) {
      capLine.textContent = t('office.report_none_left', { when: c.next ? Office.fmt.date(c.next) : '?' });
    } else if (c) {
      capLine.textContent = t('office.report_left', { n: c.left, cap: c.cap });
    }
    capLine.className = 'sso-report-cap' + (state.closed || inboxClosed || (c && c.left <= 0) ? ' callout warn' : '');     // the makers' inbox: a quiet line
    capLine.hidden = !c && !state.closed && !inboxDown && !inboxClosed;
  }
  /** «Your reports»: one list in the dialog's own scroll (2026-11-22, the owner: no scroll inside the scroll) — the
      newest REPORT_YOURS_SHOWN, the rest behind «Show all n» (never remembered); the button stays where it was clicked */
  function paintYours(list) {
    yours.innerHTML = '';
    yours.hidden = !list.length;
    if (!list.length) return;
    yours.appendChild(el('div', 'sso-report-yours-head', t('office.report_yours', { n: list.length })));
    const ul = el('ul', 'sso-report-yours-list');
    const rows = [];
    list.forEach((r) => {
      const li = el('li');
      rows.push(li);
      const head = el('span', 'sso-report-yours-title', r.title);     // no inbox number: the inbox is private (2026-10-10)
      li.appendChild(head);
      li.appendChild(el('span', 'sso-report-yours-meta', t('office.report_yours_row', { kind: t(`office.report_kind_${r.kind}`),
        desk: r.desk === 'office' ? t('office.report_desk_office') : t(`${r.desk}.name`), day: Office.fmt.date(r.sent) })));
      // where it stands (the agent asks the inbox at most hourly; unknown: nothing shown) and the public issue made of it
      const stand = el('span', 'sso-report-yours-state');
      if (Object.prototype.hasOwnProperty.call(REPORT_STATUS_CHIP, r.status)) {
        stand.appendChild(el('span', `chip ${REPORT_STATUS_CHIP[r.status]}`, t(`office.report_status.${r.status}`)));
      }
      const pub = r.public || {};
      if (Office.safeHref(pub.url) && REPORT_PUBLIC_RE.test(pub.url)) {
        if (stand.children.length) stand.append(' ');
        stand.appendChild(link(pub.url, t('office.report_public', { number: String(pub.url.match(REPORT_PUBLIC_RE)[1]) })));
      }
      if (stand.children.length) li.appendChild(stand);
      ul.appendChild(li);
    });
    yours.appendChild(ul);
    if (list.length <= REPORT_YOURS_SHOWN) return;
    const more = el('button', 'btn small plain sso-report-yours-more');
    more.type = 'button';
    const fold = () => {
      rows.forEach((li, i) => { li.hidden = !state.yoursAll && i >= REPORT_YOURS_SHOWN; });
      more.textContent = state.yoursAll ? t('office.report_yours_fewer') : t('office.report_yours_all', { n: list.length });
      more.setAttribute('aria-expanded', String(!!state.yoursAll));
    };
    more.onclick = () => {
      const scroller = $('#sso-dialog-body');
      const before = more.getBoundingClientRect().top;
      state.yoursAll = !state.yoursAll;
      fold();
      const diff = more.getBoundingClientRect().top - before;
      if (scroller && Math.abs(diff) > 1) scroller.scrollTop += diff;
    };
    fold();
    yours.appendChild(more);
  }
  function takeCap(j) {
    if (typeof j.left === 'number') state.cap = { n: j.n, left: j.left, cap: j.cap || 25, next: j.next || null };
    if (typeof j.closed === 'boolean') state.closed = j.closed;
    paintCap();
    paintSend();
  }

  /** One part of the preview: a tick box (or none: always sent), its name, its content open under it (never folded) */
  function partRow(id, content, ticked, fixed, label) {
    const row = el('div', 'sso-report-part');
    const head = el('label', 'check');
    const cb = el('input');
    cb.type = 'checkbox';
    cb.checked = ticked;
    cb.disabled = !!fixed;
    cb.dataset.part = id;
    head.append(cb, el('span', '', label || t(`office.report_part.${id}`)));
    row.appendChild(head);
    if (content) row.appendChild(content);
    preview.appendChild(row);
    return cb;
  }
  function paintPreview(j) {
    preview.innerHTML = '';
    preview.hidden = false;
    preview.appendChild(el('div', 'field-title sso-group-title', t('office.report_preview_title')));
    const p = j.parts || {};
    const w = words();
    const mine = el('div', 'sso-report-words');
    mine.appendChild(el('div', 'sso-report-words-head', `${t(`office.report_kind_${w.kind}`)} · ${w.desk === 'office' ? t('office.report_desk_office') : t(`${w.desk}.name`)}`));
    mine.appendChild(el('strong', '', w.title));
    mine.appendChild(el('pre', 'code sso-report-text-shown', w.text));
    partRow('words', mine, true, true);
    (j.hints || []).forEach((h) => preview.appendChild(el('p', 'callout', t(`office.report_hint.${h}`))));
    const line = (s) => el('div', 'sso-report-value', s);
    const v = p.versions || {};
    const boxes = [];
    const ticked = new Set(j.ticked || []);
    boxes.push(partRow('versions', line(v.engine ? t('office.report_versions_engine', { office: v.office, engine: v.engine }) : t('office.report_versions', { office: v.office })), ticked.has('versions')));
    boxes.push(partRow('unraid', line(p.unraid || '?'), ticked.has('unraid')));
    const l = p.language || {};
    boxes.push(partRow('language', line(t('office.report_language', { lang: l.lang || '?', browser: l.browser || '?' })), ticked.has('language')));
    boxes.push(partRow('team', line((p.team || []).map((id) => t(`${id}.name`)).join(', ')), ticked.has('team')));
    if (p.error) {
      const params = Object.entries(p.error.params || {}).map(([k, x]) => `${k}: ${x}`).join(' · ');
      const what = line(p.error.at ? t('office.report_error_at', { key: p.error.key, time: Office.fmt.date(p.error.at) }) : p.error.key);
      if (params) what.appendChild(el('small', '', params));
      boxes.push(partRow('error', what, ticked.has('error')));
    }
    const log = typeof p.log === 'string' ? p.log : '';
    const logBox = el('div');
    if (log) {
      const n = log.split('\n').length;
      logBox.appendChild(el('small', '', t('office.report_log_lines', { n })));
      logBox.appendChild(el('pre', 'code sso-report-log', log));          // in full, it scrolls itself
      const hidden = Object.entries(j.hidden || {});
      if (hidden.length) logBox.appendChild(el('small', 'sso-report-hidden', t('office.report_hidden', { list: hidden.map(([as, was]) => `${as} = ${was}`).join(', ') })));
    } else {
      logBox.appendChild(el('small', '', t('office.report_log_none')));
    }
    const logCb = partRow('log', logBox, !!log && ticked.has('log'));
    if (!log) logCb.disabled = true;
    boxes.push(logCb);
    state.imagesOk = null;
    (j.images || []).slice(0, REPORT_IMAGES_MAX).forEach((im, i) => {
      const pic = el('div', 'sso-report-pic-shown');
      const mine = state.images[i];
      if (mine && mine.url) {
        const img = el('img');
        img.src = mine.url;
        img.alt = t('office.report_part.image', { n: i + 1 });
        pic.appendChild(img);
      }
      pic.appendChild(el('small', '', t('office.report_image_info', { w: im.width, h: im.height, size: Office.fmt.size(im.bytes) })));
      const cb = partRow(REPORT_IMAGE_PARTS[i], pic, ticked.has(REPORT_IMAGE_PARTS[i]), false, t('office.report_part.image', { n: i + 1 }));
      cb.onchange = paintSend;
      boxes.push(cb);
    });
    if ((j.images || []).length) {
      const row = el('div', 'sso-report-part sso-report-pics-ok');
      const head = el('label', 'check');
      const ok = el('input');
      ok.type = 'checkbox';
      ok.dataset.check = 'images';
      ok.onchange = paintSend;
      head.append(ok, el('span', '', t('office.report_images_checked')));
      row.append(head, el('small', '', t('office.report_images_note')));
      preview.appendChild(row);
      state.imagesOk = ok;
    }
    if (j.diagnostics) {
      const diagBox = el('div', 'sso-report-diag-shown');
      const cb = partRow(REPORT_DIAG_PART, diagBox, ticked.has(REPORT_DIAG_PART));
      cb.onchange = paintSend;
      boxes.push(cb);
      state.diag = { state: 'running', box: diagBox, cb };
      paintDiag();
      pollDiag(j.token);
    }
    const id = line(t('office.report_id_value', { id: j.id || '?' }));
    id.appendChild(el('small', '', t('office.report_id_why')));
    partRow('id', id, true, true);
    preview.appendChild(el('p', 'sso-report-where', t('office.report_where')));
    state.boxes = boxes;
  }

  /** The diagnostics' row: the wave while Unraid collects; then size and files — or why they stay out */
  function paintDiag() {
    const d = state.diag;
    if (!d) return;
    d.box.innerHTML = '';
    if (d.state === 'running') {
      const p = el('div', 'sso-report-value running');      // the wave shows only inside .running
      p.append(el('span', 'spin'), ' ', t(d.phase === 'cleaning' ? 'office.report_diag_cleaning' : 'office.report_diag_running'));
      d.box.appendChild(p);
      d.cb.disabled = true;
    } else if (d.state === 'ready') {
      d.box.appendChild(el('div', 'sso-report-value', t('office.report_diag_ready', { size: Office.fmt.size(d.bytes), n: d.count })));
      const files = el('div', 'sso-report-diag-files');           // open, nothing to click (2026-10-27)
      files.appendChild(el('small', '', t('office.report_diag_files')));
      const names = (d.files || []).join('\n') + (d.count > (d.files || []).length ? `\n${t('office.report_diag_more', { n: d.count - d.files.length })}` : '');
      files.appendChild(el('pre', 'code sso-report-log', names));
      d.box.appendChild(files);
      d.box.appendChild(el('small', '', t('office.report_diag_note')));
      // what the office's own pass hid in them — the same placeholders as in the log
      const hidden = Object.entries(d.hidden || {});
      if (hidden.length) d.box.appendChild(el('small', 'sso-report-hidden', t('office.report_hidden', { list: hidden.map(([as, was]) => `${as} = ${was}`).join(', ') })));
      d.cb.disabled = false;
    } else {
      d.box.appendChild(el('p', 'callout warn', d.state === 'too_big'
        ? t('office.report_diag_too_big', { size: Office.fmt.size(d.bytes || 0), max: Office.fmt.size(d.max || 0) })
        : t(d.why === 'scrub' ? 'office.report_diag_scrub_failed' : 'office.report_diag_failed')));
      d.cb.checked = false;
      d.cb.disabled = true;
    }
    paintSend();
  }
  /** Asks the agent how far Unraid's diagnostics are, until they aren't running (or this preview is gone) */
  async function pollDiag(token) {
    while (state.diag && state.diag.state === 'running' && state.preview && state.preview.token === token && document.body.contains(box)) {
      await new Promise((r) => { setTimeout(r, REPORT_DIAG_POLL); });
      if (!state.preview || state.preview.token !== token || !state.diag) return;
      if (!Office.agent.running) continue;
      const a = await Office.api.post('office.report_diag', { token });
      if (!state.preview || state.preview.token !== token || !state.diag) return;
      if (!a.ok) { state.diag.state = 'failed'; paintDiag(); return; }
      if (a.state === 'running') {
        if (a.phase !== state.diag.phase) { state.diag.phase = a.phase; paintDiag(); }
        continue;
      }
      Object.assign(state.diag, { state: a.state === 'ready' || a.state === 'too_big' ? a.state : 'failed', bytes: a.bytes, max: a.max, count: a.count, files: a.files,
        hidden: a.hidden, why: a.why });
      paintDiag();
    }
  }

  show.onclick = async () => {
    const w = words();
    if (!w.title || w.text.length < REPORT_TEXT_MIN) {
      say(t('errors.report_incomplete', { min: REPORT_TEXT_MIN }));
      (w.title ? text : title).focus();
      return;
    }
    if (utf8Bytes(w.text) > REPORT_TEXT_MAX) { say(t('office.report_too_long', { max: REPORT_TEXT_MAX })); return; }
    say('');
    show.disabled = true;
    try {
      // the pictures first, each alone (a few MB each): the web side keeps them in RAM for this preview only
      const refs = [];
      for (const [i, p] of state.images.entries()) {
        const u = await Office.api.post('office.report_image', { data: await reportBase64(p.blob) });
        if (!u.ok || typeof u.ref !== 'string') {
          const e = u.error || { key: 'bad_answer' };
          // the web side looks at one picture at a time: which one it was, the page knows
          say(reportError(/^report_image_/.test(e.key) ? { ...e, params: { ...(e.params || {}), n: i + 1 } } : e));
          return;
        }
        refs.push(u.ref);
      }
      const browser = String((navigator.languages && navigator.languages[0]) || navigator.language || '').slice(0, 2).toLowerCase();
      dropDiag();                    // a preview shown before: its diagnostics go, a new run starts
      const j = await Office.api.post('office.report_preview', { ...w, lang: Office.lang, browser: /^[a-z]{2}$/.test(browser) ? browser : undefined,
        error: reportLastError(w.desk), images: refs.length ? refs : undefined,
        ...(diagCb.checked ? { diagnostics: true, ...(wakeCb.checked ? { diag_wake: true } : {}) } : {}) });
      if (!j.ok) {
        if (j.error && j.error.key === 'report_diag_asleep') wakeLabel.hidden = false;
        say(reportError(j.error));
        return;
      }
      state.preview = j;
      takeCap(j);
      paintPreview(j);
    } finally {
      show.disabled = !Office.agent.running;
      paintSend();
    }
  };

  async function doSend() {
    if (!state.preview) return false;
    if (!state.askedOwn && !ownWords()) { askOwn(); return false; }        // asked once; «Send anyway» goes on
    const parts = (state.boxes || []).filter((b) => b.checked && !b.disabled && (REPORT_PARTS.includes(b.dataset.part) || REPORT_IMAGE_PARTS.includes(b.dataset.part) || b.dataset.part === REPORT_DIAG_PART))
      .map((b) => b.dataset.part);
    const withPics = parts.some((p) => REPORT_IMAGE_PARTS.includes(p));
    if (withPics && !picsOk()) { say(t('errors.report_images_unchecked')); return false; }
    const j = await Office.api.post('office.report_send', { ...words(), token: state.preview.token, parts, ...(withPics ? { images_checked: true } : {}) });
    if (!j.ok) {
      say(reportError(j.error));
      if (j.error && j.error.key === 'report_stale') changed();
      if (j.error && j.error.key === 'report_closed') state.closed = true;
      if (j.error && j.error.key === 'report_inbox') state.inbox = 'inbox';
      if (j.error && j.error.key === 'report_day') {
        const n = Number(j.error.params && j.error.params.n) || 25;
        state.cap = { n, left: 0, cap: n, next: j.error.params && j.error.params.next };
      }
      paintCap();
      setTimeout(paintSend, 0);     // after the dialog gave the buttons back
      return false;
    }
    state.sent = true;
    state.inbox = 'open';
    Office.store('report.draft', null);
    state.images.forEach((p) => reportPicDrop(p.url));
    state.images = [];
    say('');
    [form, showLine, preview, capLine].forEach((n) => { n.hidden = true; });
    done.hidden = false;
    done.innerHTML = '';
    done.appendChild(el('p', 'sso-report-sent', t('office.report_sent')));     // no number, no link: the inbox is private
    if (j.diagnostics === 'sent') done.appendChild(el('p', '', t('office.report_diag_sent')));
    else if (typeof j.diagnostics === 'string') done.appendChild(el('p', 'callout warn', t(`office.report_diag_not_sent.${['off', 'busy'].includes(j.diagnostics) ? j.diagnostics : 'failed'}`)));
    done.appendChild(el('p', 'role', t('office.report_sent_note', { n: typeof j.left === 'number' ? j.left : 0 })));
    send.hidden = true;
    dlg.buttons[0].textContent = t('common.close');
    loadYours();
    return false;
  }

  async function loadInbox() {
    if (!Office.agent.running) return;
    const j = await Office.api.post('office.report_inbox', {});
    if (!j.ok || state.sent) return;
    state.inbox = ['open', 'inbox', 'github', 'closed'].includes(j.inbox) ? j.inbox : null;
    paintCap();
  }

  async function loadYours() {
    if (!Office.agent.running) return;
    const j = await Office.api.post('office.reports', {});
    if (!j.ok) return;
    if (!state.sent) takeCap(j);
    paintYours(j.reports || []);
  }

  const dlg = Office.dialog({
    title: t('office.report_title'),
    body: box,
    wide: true,
    buttons: [
      { text: t('common.cancel') },
      { text: t('office.report_send'), kind: '', act: doSend },
    ],
    onClose: () => {
      keep();
      dropDiag();
      state.images.forEach((p) => reportPicDrop(p.url));
      $('#sso-dialog').classList.remove('sso-report-dialog');
      $('#sso-dialog-backdrop').classList.remove('sso-report-backdrop');
    },
  });
  $('#sso-dialog').classList.add('sso-report-dialog');           // a phone: the dialog takes the screen (office.css)
  $('#sso-dialog-backdrop').classList.add('sso-report-backdrop');
  dialogFit();                     // fitted again with them (Office.dialog() fitted it without: a phone's report then grew at the first scroll)
  send = dlg.buttons[1];
  $('#sso-dialog-foot').prepend(why);
  paintSend();
  show.disabled = !Office.agent.running;
  if (!Office.agent.running) say(t('errors.agent_away'));
  title.focus();
  loadInbox();
  // opened from a notice (#/reports): «Your reports» in view once they are there
  loadYours().then(() => { if (opts && opts.yours && !yours.hidden && yours.scrollIntoView) yours.scrollIntoView({ block: 'start' }); });
  return dlg;
};

/**
 * A desk's greeting: one of its lang keys greet.1, greet.2, … picked at random,
 * the same one until the page changes. '' if the desk has none. Only a greeting
 * that is true now (2026-10-18): a desk's greetOk('greet.N') === false leaves it
 * out (Ms. Dustdevil's «a container without a picture?» only when one has none) —
 * the desk page and the reception's card alike; the random draw is kept, so the
 * pick changes only when what is true changes.
 */
const greetings = new Map();
Office.greet = function greet(id) {
  if (!greetings.has(id)) greetings.set(id, Math.random());
  const ok = (Office.desks.get(id) || {}).greetOk;
  const all = [];
  for (let i = 1; Office.has(`${id}.greet.${i}`); i++) {
    if (typeof ok !== 'function' || ok(`greet.${i}`) !== false) all.push(t(`${id}.greet.${i}`));
  }
  return all.length ? all[Math.floor(greetings.get(id) * all.length)] : '';
};
/** "Greeting. Text" — for bubbles */
Office.withGreeting = (id, text) => {
  const g = Office.greet(id);
  return g ? `${g} ${text}` : text;
};

/**
 * A desk's picture: its own drawing (desks/<id>/avatar.svg), else its emoji.
 * '' is the reception. For avatars, tabs and chips alike. A desk in a mood
 * (Office.setDeskMood) shows desks/<id>/avatar-<mood>.svg instead.
 */
const deskSrc = (d) => (d.mood ? d.avatar.replace('/avatar.svg', `/avatar-${d.mood}.svg`) : d.avatar);
Office.deskIcon = function deskIcon(id) {
  const d = id ? (Office.desks.get(id) || CONFIG.desks.find((x) => x.id === id) || {}) : null;
  const src = id ? d.avatar && deskSrc(d) : CONFIG.reception_icon;
  if (!src) return el('span', 'desk-emoji', id ? d.icon || '•' : '🛎️');
  const img = el('img', 'desk-icon');
  img.src = src;
  img.alt = '';
  img.decoding = 'async';
  if (id) img.dataset.desk = id;
  return img;
};
/** Change a desk's picture everywhere it is shown, e.g. the caretaker's badge ('' = its plain one) */
Office.setDeskMood = function setDeskMood(id, mood) {
  const d = Office.desks.get(id);
  if (!d || !d.avatar || (d.mood || '') === (mood || '')) return;
  d.mood = mood || '';
  document.querySelectorAll(`#sso img.desk-icon[data-desk="${id}"]`).forEach((img) => { img.src = deskSrc(d); });
};
/** A round avatar with a desk's picture ('' = the reception); big at the reception */
Office.avatar = function avatar(id, big) {
  const box = el('div', 'avatar' + (big ? ' big' : ''));
  box.appendChild(Office.deskIcon(id));
  return box;
};

/*
 * A desk's two pages (2026-10-11, tiles v2 — CLAUDE.md «Tiles»: two tabs = two pages, each with its own actions and its
 * own state; everything else is a section of one page, a tile): a tab strip across the head's width, under the bubble
 * and the actions, above the page help — tabs like a browser's, the active one open towards the page below.
 *   Office.pages(desk, list, current[, store]) → <nav class="desk-pages" role="tablist">, or null when list isn't two
 *     list: [{id: '', text: t('common.page_overview')}, {id: 'setup', text: T('page.setup')}] — exactly two, never more
 *     current: the id shown; each tab an <a role="tab" aria-selected href="#/<desk>[/<id>]"> — today's routes; a click
 *     is Office.go() (a new page: the top); store (Ms. Dustdevil's 'cleanup.page'): the page shown is kept there, for a
 *     route that names no page (Office.pageFrom())
 *   Office.deskHead(desk, {bubble, actions, pages: {list, current, store}}) puts it in the head.
 */
Office.pages = function pages(desk, list, current, store) {
  const id = typeof desk === 'string' ? desk : desk && desk.id;
  if (!id || !Array.isArray(list) || list.length !== 2 || list.some((p) => !p || typeof p.id !== 'string')) return null;
  const nav = el('nav', 'desk-pages');
  nav.setAttribute('role', 'tablist');
  nav.setAttribute('aria-label', t(`${id}.name`));
  const cur = list.some((p) => p.id === current) ? current : list[0].id;
  if (store) Office.store(store, cur || null);
  list.forEach((p) => {
    const on = p.id === cur;
    const a = el('a', on ? 'active' : '', p.text);
    a.href = `#/${id}${p.id ? '/' + p.id : ''}`;
    a.setAttribute('role', 'tab');
    a.setAttribute('aria-selected', on ? 'true' : 'false');
    a.dataset.page = p.id;
    a.addEventListener('click', (e) => {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button > 0) return;     // a new tab or window: the browser's
      e.preventDefault();
      Office.go(a.getAttribute('href'));
    });
    nav.appendChild(a);
  });
  return nav;
};
/** The page a route means: its first part when it names one of the list, else the kept one (store), else the first */
Office.pageFrom = function pageFrom(list, sub, store) {
  const ids = (list || []).map((p) => p.id);
  const first = String(sub || '').split('/')[0];
  if (first && ids.includes(first)) return first;
  const kept = store ? Office.store(store) : null;
  return kept !== null && ids.includes(kept) ? kept : ids[0] ?? '';
};

/** The desk head every secretary uses: avatar, name, role, speech bubble, actions — and a desk's two pages as tabs */
/**
 * A desk's «One moment, …» bubble (its `bubble.loading`) while the messenger isn't at work: no state is coming — the array
 * not started (the night shift) or the messenger away. Said instead of waiting forever (truth review B13); any other
 * bubble as it is.
 */
function stillLoading(id, bubble) {
  const words = typeof bubble === 'string' ? bubble : Array.isArray(bubble) && bubble.length === 1 && typeof bubble[0] === 'string' ? bubble[0] : null;
  if (Office.agent.running || words === null || !Office.has(`${id}.bubble.loading`) || words !== t(`${id}.bubble.loading`)) return bubble;
  const no = Office.agent.no_data;
  return t(Office.agent.night || (no && no.array !== 'Started') ? 'common.bubble_array_stopped' : 'common.bubble_away');
}

/**
 * A quiet line to the public backup guide: a question, then the link. The address is CONFIG.guide_urls' alone (src/bootstrap.php), in the office's language or, where there is none, the English page —
 * `common.guide_link` says so in those languages. chapter: its anchor there (k1 … k8). An ordinary link in a new window: nothing is loaded from there, nothing of this server is in the address.
 * null without an address
 */
Office.guideLine = (question, chapter) => {
  const at = CONFIG.guide_urls || {};
  const href = Office.safeHref(at[Office.lang] || at.en);
  if (!href) return null;
  const line = el('p', 'role guide-line', `${question} `);
  const a = el('a', '', t('common.guide_link'));
  a.href = chapter ? `${href}#${chapter}` : href;
  a.target = '_blank';
  a.rel = 'noopener noreferrer';
  const arrow = el('span', '', ' ↗');
  arrow.setAttribute('aria-hidden', 'true');
  a.appendChild(arrow);
  line.appendChild(a);
  return line;
};

Office.deskHead = function deskHead(desk, { bubble, actions, page, pageSub, pages }) {
  const head = el('div', 'deskhead');
  const text = el('div', 'deskhead-text');
  const box = el('div', 'bubble');                 // the bubble: the words, then the signature inside it
  const b = el('div', 'bubble-text');              // what the desk writes into (returned as bubble)
  const tabsNav = pages ? Office.pages(desk.id, pages.list, pages.current, pages.store) : null;
  if (page && !tabsNav) {
    // a page of the desk (its setup …): the avatar left, the desk as a way back, the page's name big, no bubble
    head.classList.add('subpage');
    head.appendChild(Office.avatar(desk.id));
    const crumb = el('a', 'deskhead-crumb', t(`${desk.id}.name`));
    crumb.href = `#/${desk.id}`;
    text.append(crumb, el('h1', '', page));
    if (pageSub) text.appendChild(el('div', 'role', pageSub));
  } else {
    // the bubble across the width, its words first and, inside it at the end on the right, the signature — the avatar
    // and the name, like a letter's close (2026-10-11, Benj; a phone shows the avatar alone, the active desk tab says
    // the name). The desk writes into `bubble` (the words) only, so the signature stays through every redraw. No role
    // line: the role («Kümmert sich um …») is said where the Team Lead introduces the team.
    if (bubble) b.append(stillLoading(desk.id, bubble));
    const sign = el('div', 'deskhead-sign');
    sign.append(Office.avatar(desk.id), el('h1', '', t(`${desk.id}.name`)));
    box.append(b, sign);
    text.appendChild(box);
    // «As of …» while the page shows a state older than the desk looks after (paintAsOf()): a tag on the bubble's
    // lower edge, out of the flow — it comes and goes without moving the page under it (2026-11-21, Benj)
    const asof = el('div', 'role deskhead-asof');
    asofNodes.set(desk.id, asof);
    paintAsOf(desk.id, asof);
    text.appendChild(asof);
  }
  head.appendChild(text);
  const act = el('div', 'deskhead-actions');
  (actions || []).forEach((a) => act.appendChild(a));
  head.appendChild(act);
  // the two pages as a tab strip across the head's whole width, last — the active tab opens into the page under it
  if (tabsNav) head.appendChild(tabsNav);
  return { head, bubble: b, actions: act, pages: tabsNav };
};

// ------------------------------------------------------------------ reception
async function reception(root) {
  Office.selbar(null);                      // a reception drawn anew is never still arranging
  const head = el('div', 'deskhead');
  head.appendChild(Office.avatar(''));
  const text = el('div', 'deskhead-text');
  text.append(el('h1', '', t('office.welcome', { host: CONFIG.host })), el('div', 'role', t('office.reception_role')));
  head.appendChild(text);
  // theme-switch: Automatic · Dark · Light on the right (theme-switch.js, only while OFFICE_THEME_SWITCH is on)
  if (Office.theme) { const acts = el('div', 'deskhead-actions'); acts.appendChild(Office.theme.control()); head.appendChild(acts); }
  // size-switch: A · A · A beside it (size-switch.js, only while OFFICE_SIZE_SWITCH is on)
  if (Office.size) (head.querySelector('.deskhead-actions') || head.appendChild(el('div', 'deskhead-actions'))).appendChild(Office.size.control());
  root.appendChild(head);
  if (noData()) return;                     // nobody's state without the data folder: the notice above says why

  const grid = el('div', 'reception');
  root.appendChild(grid);
  const cards = new Map();
  for (const desk of Office.staffInOrder()) {
    const card = el('div', 'desk-card');
    card.dataset.desk = desk.id;
    cards.set(desk.id, card);
    const top = el('div', 'desk-card-head');
    const name = el('div');
    name.append(el('h2', '', t(`${desk.id}.name`)), el('div', 'role', Office.deskRole(desk.id)));
    top.append(Office.avatar(desk.id, true), name);
    const bubble = el('div', 'bubble', '…');
    const facts = el('ul', 'facts');
    // the whole card leads to the desk (2026-11-21, Benj: no «Visit …» and no «Let go» button here any more — letting
    // go is the Team Lead's, in his team tile, and each desk's ⋯ menu) — not while the cards are being arranged, not
    // on something of its own inside the card (a link, a button, a fold), not while text is being selected
    const where = Office.has(`${desk.id}.visit`) ? t(`${desk.id}.visit`) : t('office.visit', { name: t(`${desk.id}.name`) });
    card.classList.add('desk-card-go');
    card.setAttribute('role', 'link');
    card.setAttribute('aria-label', where);
    card.tabIndex = 0;
    top.title = where;
    const visit = (e) => {
      if (grid.classList.contains('arranging') || e.target.closest('a, button, summary, input, select, textarea')) return;
      if (e.type === 'click' && String(window.getSelection && window.getSelection()).length) return;
      e.preventDefault();
      Office.go(`#/${desk.id}`);
    };
    card.addEventListener('click', visit);
    card.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target === card) visit(e); });
    card.append(top, bubble, facts);
    grid.appendChild(card);
    if (desk.reception) {
      desk.reception().then((r) => {
        bubble.innerHTML = '';
        const greeting = Office.greet(desk.id);
        if (greeting && r && r.bubble) bubble.append(greeting, ' ');
        if (r && r.bubble) bubble.append(r.bubble);
        else bubble.textContent = t('office.no_news');
        (r && r.facts || []).forEach((f) => facts.appendChild(el('li', '', f)));
        if (r && r.note instanceof Element) card.appendChild(r.note);
        // the cards show what the desks kept (never a look just for the reception): an old one says when it was
        const asof = receptionAsOf(desk.id);
        if (asof) facts.appendChild(asof);
      }).catch(() => { bubble.textContent = t('office.no_news'); });
    } else {
      bubble.textContent = t('office.no_news');
    }
  }
  arrangeable(head, grid, cards);
  // «Report a problem or a wish…» at the reception, right of «Change the order» (2026-10-10 — was the team lead's
  // button; the ⋯ menu keeps its entry, which starts with the desk shown)
  if (CONFIG.report) {
    const report = el('button', 'btn small plain', t('office.report_menu'));
    report.type = 'button';
    report.onclick = () => Office.reportDialog('office');
    ($('.deskhead-actions', head) || head.appendChild(el('div', 'deskhead-actions'))).appendChild(report);
  }
}

/**
 * «Change the order» at the reception: the user puts the staff in the order they like — the reception's cards,
 * the tabs and the team lead's «The team» follow it (Office.deskRank), kept on the server for every browser
 * (office.staff_order, src/staff.php). While arranging, the cards are small (name and role) and carry big ▲ / ▼
 * buttons (the words as a tip and for screen readers); the team lead stays first (he leads the team, his card
 * says so). The head's button turns into «✓ Done» — every move is saved at once (the last one wins, never two
 * at a time), so there is nothing to apply —, «As at the start» beside it, a hint under the welcome. The
 * selection bar at the bottom (the same two buttons) shows only while the head's are scrolled out of view
 * (a phone with many desks), never a second «✓ Done» on screen. The moved card stays where it is on screen
 * (Office.keepInPlace), the keyboard on the arrow it pressed.
 */
function arrangeable(head, grid, cards) {
  const all = () => [...cards.keys()];
  const movable = () => all().filter((id) => !Office.desks.get(id).always);
  if (movable().length < 2) return;           // the team lead and one more: nothing to put in order
  const lead = all().find((id) => Office.desks.get(id).always) || 'caretaker';
  // the head: «Change the order», while arranging «✓ Done» (the same button) with «As at the start» before it
  const start = el('button', 'btn small plain', t('office.order_change'));
  start.type = 'button';
  start.title = t('office.order_change_title');
  const back = el('button', 'btn small plain', t('office.order_default'));
  back.type = 'button';
  back.title = t('office.order_default_title');
  back.hidden = true;
  const acts = $('.deskhead-actions', head) || el('div', 'deskhead-actions');   // beside the theme switch, if any
  const group = el('span', 'order-buttons');                                    // the two wrap as one on a phone
  group.append(back, start);
  acts.appendChild(group);
  head.appendChild(acts);
  const hint = el('div', 'order-hint', t('office.order_hint', { name: t(`${lead}.name`) }));
  hint.hidden = true;
  ($('.deskhead-text', head) || head).appendChild(hint);

  // every card gets its line for arranging (shown only then): ▲ / ▼, the team lead a word why he stays first
  const moves = new Map();
  for (const [id, card] of cards) {
    const line = el('div', 'desk-card-move');
    if (Office.desks.get(id).always) {
      const chip = el('span', 'chip quiet', t('office.order_lead'));
      chip.title = t('office.order_lead_title', { name: t(`${id}.name`) });
      line.appendChild(chip);
    } else {
      // a big arrow (44 px, for fingers too): the word as a bubble on hover (initTips — the click is the move)
      // and as its name for screen readers
      const button = (glyph, label, step) => {
        const b = el('button', 'btn plain order-arrow', glyph);
        b.type = 'button';
        b.dataset.tip = label;
        b.setAttribute('aria-label', `${t(`${id}.name`)}: ${label}`);
        b.onclick = () => move(id, step, b);
        line.appendChild(b);
        return b;
      };
      moves.set(id, { up: button('▲', t('office.order_up'), -1), down: button('▼', t('office.order_down'), 1) });
    }
    card.appendChild(line);
  }

  const arranging = () => grid.classList.contains('arranging');
  const byRank = (a, b) => Office.deskRank(a) - Office.deskRank(b);
  /** they stand as a fresh office has them (desk.json's order): «As at the start» has nothing to do */
  const isDefault = () => {
    const now = movable().sort(byRank);
    return now.join() === CONFIG.desks.map((d) => d.id).filter((id) => now.includes(id)).join();
  };
  /** the cards in the staff's order, ▲ / ▼ only where there is somewhere to go */
  const place = () => {
    const ids = all().sort(byRank);
    ids.forEach((id, i) => { if (grid.children[i] !== cards.get(id)) grid.insertBefore(cards.get(id), grid.children[i] || null); });
    const free = ids.filter((id) => moves.has(id));
    free.forEach((id, i) => { moves.get(id).up.disabled = i === 0; moves.get(id).down.disabled = i === free.length - 1; });
  };
  /** what stays where it is when the cards change size: the card just moved while all of it is in view (above the
      bar), else the first card that begins in view (or the one reaching into it from above) */
  const seen = (c) => { const r = c.getBoundingClientRect(); return r.bottom > 0 && r.top < window.innerHeight; };
  const inView = () => {
    const bar = $('.selbar', ROOT);
    const bottom = bar ? bar.getBoundingClientRect().top : window.innerHeight;
    const whole = moved && moved.getBoundingClientRect();
    if (whole && whole.top >= 0 && whole.bottom <= bottom) return moved;
    return [...grid.children].find((c) => { const top = c.getBoundingClientRect().top; return top >= 0 && top < bottom; })
      || [...grid.children].find(seen) || grid;
  };
  let moved = null;
  const mark = (card) => { if (moved) moved.classList.remove('moved'); moved = card; if (card) card.classList.add('moved'); };
  /** the head's buttons as the mode is: «Change the order» — or «✓ Done» (filled) and «As at the start» */
  const headButtons = () => {
    const on = arranging();
    start.textContent = on ? t('office.order_done') : t('office.order_change');
    start.title = on ? t('office.order_done_title') : t('office.order_change_title');
    start.classList.toggle('plain', !on);
    back.hidden = hint.hidden = !on;
    back.disabled = isDefault();
  };
  /** the bar at the bottom: only while arranging and the head's buttons are out of view (headSeen, watched below) */
  let headSeen = true, watch = null;
  const bar = () => {
    if (!grid.isConnected) { stopWatch(); return; }       // the reception went (route() took the bar with it)
    if (!arranging() || headSeen) { Office.selbar(null); return; }
    Office.selbar({
      title: t('office.order_title'),
      sub: t('office.order_hint', { name: t(`${lead}.name`) }),
      buttons: [
        { text: t('office.order_default'), kind: 'plain', disabled: isDefault(), act: reset },
        { text: t('office.order_done'), act: done },
      ],
    });
  };
  /** watches whether «✓ Done» in the head is in view — under what Unraid keeps fixed (its sticky menu at the top, the
      footer below, --under) it counts as out of view; without IntersectionObserver the bar stays, as before */
  const startWatch = () => {
    stopWatch();
    if (!window.IntersectionObserver) { headSeen = false; return; }
    const menu = document.getElementById('menu');
    const above = menu && /^(sticky|fixed)$/.test(getComputedStyle(menu).position) ? menu.offsetHeight : 0;
    const under = parseFloat(getComputedStyle(ROOT).getPropertyValue('--under')) || 0;
    watch = new IntersectionObserver((entries) => {
      headSeen = entries[entries.length - 1].intersectionRatio >= 0.9;
      bar();
    }, { rootMargin: `-${Math.round(above)}px 0px -${Math.round(under)}px 0px`, threshold: [0, 0.9] });
    watch.observe(start);
  };
  const stopWatch = () => { if (watch) { watch.disconnect(); watch = null; } headSeen = true; };

  function open() {
    Office.hideTip();
    Office.keepInPlace(inView(), () => { grid.classList.add('arranging'); headButtons(); place(); });
    startWatch();
    bar();
  }
  function done() {
    Office.hideTip();
    stopWatch();
    Office.keepInPlace(inView(), () => { grid.classList.remove('arranging'); headButtons(); mark(null); });
    bar();
    start.focus({ preventScroll: true });
  }
  /** one step forward (-1) or back (+1) among the desks that can move */
  function move(id, step, b) {
    const ids = movable().sort(byRank);
    const i = ids.indexOf(id);
    const j = i + step;
    if (i < 0 || j < 0 || j >= ids.length) return;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    const card = cards.get(id);
    const focused = document.activeElement === b;
    Office.hideTip();
    setStaffOrder(ids);
    Office.keepInPlace(card, place);
    mark(card);
    // the keyboard keeps its place: on the same arrow, or at the end of the line on the other one
    if (focused) (b.disabled ? moves.get(id)[step < 0 ? 'down' : 'up'] : b).focus({ preventScroll: true });
    headButtons();
    bar();
    saveStaffOrder(ids);
  }
  /** «As at the start»: desk.json's order again (staff.json without "order") */
  function reset() {
    setStaffOrder([]);
    Office.keepInPlace(inView(), place);
    mark(null);
    headButtons();
    bar();
    saveStaffOrder([]);
  }
  start.onclick = () => (arranging() ? done() : open());
  back.onclick = reset;
}

/** The staff's order in this page at once (the movable ids as the user put them; [] = desk.json's) — the tabs follow */
function setStaffOrder(ids) {
  const always = CONFIG.desks.filter((d) => d.always).map((d) => d.id);
  staffOrder = [...always, ...ids, ...CONFIG.desks.map((d) => d.id).filter((id) => !always.includes(id) && !ids.includes(id))];
  tabs();
}

/** Keeps the order on the server (office.staff_order): one request at a time, only the newest order goes after it */
let orderSending = false, orderNext = null, orderKept = staffOrder.slice();
async function saveStaffOrder(ids) {
  orderNext = ids;
  if (orderSending) return;
  orderSending = true;
  try {
    while (orderNext) {
      const send = orderNext;
      orderNext = null;
      const j = await Office.api.post('office.staff_order', { order: send });
      if (!j.ok || !Array.isArray(j.order)) {
        // not kept: back to the order the server has, the reception drawn anew (no longer arranging)
        orderNext = null;
        staffOrder = orderKept.slice();
        Office.toast(Office.errorText(j.error), true);
        if (!Office.current) route(); else tabs();
        return;
      }
      orderKept = j.order;
      if (!orderNext) { staffOrder = j.order.slice(); tabs(); }
    }
  } finally {
    orderSending = false;
  }
}

/**
 * The office's entry in Unraid: where (its own entry in the menu bar, an
 * icon under Settings → User Utilities as before 1.17, or only a button in
 * Unraid's header) and what it is called
 * (a few names to pick — «USO», the default since 1.96.1, first, then the
 * office's word in Unraid's language and «Office» — or one of the user's own,
 * at most CONFIG.menu_max = OFFICE_MENU_MAX characters). The caretaker's agent
 * writes it into the plugin's page and its .cfg. Unraid's menu bar on this
 * page gets a new name right away; a move takes the browser to the new place.
 */
function menuNameDialog() {
  const presets = [CONFIG.menu_default || 'USO', CONFIG.menu_word, 'Office'].filter((n, i, all) => n && all.indexOf(n) === i);
  const now = CONFIG.menu_name;
  const box = el('div');
  const group = (name, title) => {
    box.appendChild(el('div', 'field-title sso-group-title', title));
    const list = [];
    const option = (value, label, hint) => {
      const l = el('label', 'check');
      const r = el('input');
      r.type = 'radio';
      r.name = name;
      r.value = value;
      const span = el('span', '', label);
      if (hint) span.appendChild(el('small', '', hint));
      l.append(r, span);
      box.appendChild(l);
      list.push(r);
      return r;
    };
    return { list, option };
  };
  const where = group('sso-menu-place', t('office.menu_where'));
  where.option('menu', t('office.menu_place_menu'));
  where.option('settings', t('office.menu_place_settings'));
  where.option('button', t('office.menu_place_button'));
  (where.list.find((r) => r.value === CONFIG.menu_place) || where.list[0]).checked = true;

  const what = group('sso-menu-name', t('office.menu_what'));
  box.appendChild(el('p', 'role', t('office.menu_text')));
  presets.forEach((n) => what.option(n, n, n === 'USO' ? t('office.menu_uso') : ''));
  const own = what.option('', t('office.menu_own'));
  const field = el('div', 'field sso-menu-own');
  const input = el('input', 'input');
  input.maxLength = CONFIG.menu_max || 15;
  input.autocomplete = 'off';
  field.append(input, el('small', '', t('office.menu_own_hint', { max: CONFIG.menu_max || 15 })));
  box.appendChild(field);
  const msg = el('p', 'callout warn');
  msg.hidden = true;
  box.appendChild(msg);
  const pick = what.list.find((r) => r.value === now) || own;
  if (pick === own) input.value = now;
  Office.dialog({
    title: t('office.menu_title'),
    body: box,
    buttons: [
      { text: t('common.cancel') },
      { text: t('office.menu_save'), kind: '', act: async () => {
        const place = where.list.find((r) => r.checked).value;
        const chosen = what.list.find((r) => r.checked);
        const name = (chosen === own ? input.value : chosen.value).trim();
        if (!name) { msg.textContent = t('office.menu_empty'); msg.hidden = false; input.focus(); return false; }
        const j = await Office.api.post('caretaker.menu_name', { name, place });
        if (!j.ok) { msg.textContent = Office.errorText(j.error, 'caretaker'); msg.hidden = false; return false; }
        if (j.place !== CONFIG.menu_place || j.place !== 'menu') {
          // a new place (or its title bar): load the page there — the same address only reloads
          if (j.url === location.pathname) location.reload(); else location.href = j.url + location.hash;
          return true;
        }
        CONFIG.menu_name = j.name;
        document.querySelectorAll(`#menu .nav-item a[href="/${CONFIG.menu_page}"]`).forEach((a) => { a.textContent = j.name; });
        Office.toast(t('office.menu_saved', { name: j.name }));
        return true;
      } },
    ],
  });
  // the dialog focuses the first text field; here the current choice comes first
  pick.checked = true;
  if (pick !== own) pick.focus();
  input.onfocus = input.oninput = () => { own.checked = true; };
}

/** Which language: like this browser, or one chosen for it */
function languageDialog() {
  const box = el('div');
  box.appendChild(el('p', '', t('office.language_text')));
  const saved = Office.store('lang');
  const radios = [];
  const option = (value, label) => {
    const l = el('label', 'check');
    const r = el('input');
    r.type = 'radio';
    r.name = 'sso-language';
    r.value = value;
    r.checked = value === (saved || '');
    l.append(r, el('span', '', label));
    box.appendChild(l);
    radios.push(r);
  };
  const like = CONFIG.languages.find((l) => l.code === browserLanguage(CONFIG.languages.map((x) => x.code)));
  option('', t('office.language_browser', { name: like ? like.name : 'English' }));
  CONFIG.languages.forEach((l) => option(l.code, l.name));
  Office.dialog({
    title: t('office.language_title'),
    body: box,
    buttons: [
      { text: t('common.cancel') },
      { text: t('office.language_use'), kind: '', act: async () => {
        const value = (radios.find((r) => r.checked) || {}).value || '';
        Office.store('lang', value || null);
        await loadStrings(pickLanguage());
        rememberLanguage();
        Office.setAgent(Office.agent);
        route();
        return true;
      } },
    ],
  });
}

// ------------------------------------------------------------------ office menu, help, log
async function showLog() {
  const pre = el('pre', 'code', t('common.loading'));
  Office.dialog({ title: t('office.log'), body: pre, wide: 'log' });
  const j = await Office.api.get({ a: 'log' });
  if (!j.ok && j.error) {
    pre.textContent = t('office.log_failed');
    return;
  }
  pre.textContent = (j.lines || []).join('\n') || t('office.log_empty');
  pre.scrollTop = pre.scrollHeight;
}

Office.help = function help() {
  const box = el('div');
  const dl = el('dl');
  // each title is a place the search finds (the office's places, officePlaces()): its key is its anchor
  const item = (key, ...parts) => {
    dl.appendChild(Office.place(key, el('dt', '', t(key))));
    const dd = el('dd');
    parts.forEach((p) => dd.append(p));
    dl.appendChild(dd);
  };
  const code = (s) => el('code', '', s);
  item('help.office_title', t('help.office_text'));
  item('help.search_title', t('help.search_text', { keys: shortcutText() }));
  item('help.order_title', t('help.order_text'));
  item('help.agent_title', t('help.agent_text'));
  item('help.dot_title', t('help.dot_text'));
  item('help.start_title', t('help.start_text'));
  item('help.languages_title', t('help.languages_text'), ' ', code('public/lang/<code>.json'), ', ',
    code('public/desks/<desk>/lang/<code>.json'), '.');
  if (Office.theme) item('help.theme_title', t('help.theme_text'));      // theme-switch
  if (Office.size) item('help.size_title', t('help.size_text'));      // size-switch
  item('help.security_title', t('help.security_text'));
  item('help.report_title', t('help.report_text'));
  box.appendChild(dl);
  Office.dialog({ title: t('help.title'), body: box, wide: true });
};

function officeMenu(e) {
  e.stopPropagation();
  const items = [
    { text: t('office.refresh'), act: () => route() },
    { text: t('office.log'), act: showLog },
    { separator: true },
    { text: t('office.menu_name', { name: CONFIG.menu_name }), act: menuNameDialog },
  ];
  if (CONFIG.languages.length > 1) items.push({ text: t('office.language'), act: languageDialog });
  items.push({ text: t('help.title'), act: Office.help });
  // «Report a problem or a wish…» — about the desk shown (the reception: the office as a whole)
  if (CONFIG.report) items.push({ text: t('office.report_menu'), act: () => Office.reportDialog(Office.current ? Office.current.id : 'office') });
  if (Office.current && !Office.current.always) {
    items.push({ separator: true }, { text: Office.sentence(t('office.fire_menu', { name: Office.nameObject(Office.current.id) })), act: () => Office.fireDialog(Office.current.id) });
  }
  if (Office.current && Office.current.menu) items.unshift(...Office.current.menu(), { separator: true });
  Office.menu(e, items);
}

function footer() {
  const f = $('#sso-footer');
  f.innerHTML = '';
  f.append(el('span', '', `Unraid Secretary Office v${CONFIG.version}`));
  if (Office.agent.version) f.append(el('span', '', t('agent.version', { version: Office.agent.version })));
  const a = el('a', '', 'GitHub');
  a.href = 'https://github.com/dropnook/UnraidSecretaryOffice';
  a.target = '_blank';
  a.rel = 'noopener noreferrer';
  f.append(a);
}

// ------------------------------------------------------------------ places and the search
/*
 * The search (2026-10-08): the magnifier in the top line, or ⌘K / Ctrl+K while the office has focus, opens a
 * palette under it that finds PLACES — a desk, a section, a tile, a step or a setting of a setup, a term of «How to read
 * this page», a guide — in every language the office speaks at once («Partn» finds «Partner-Sekretariate» in an English
 * office), and jumps there: the desk's page (its route), what folds open above it, the place scrolled into view and
 * marked. What a desk's state holds (findings, entries, apps …) are its «items» (below); nothing outside #sso.
 *
 * Every desk lists its places beside Office.desk() — Office.places(ID, [{kind, key, route, anchor, text, crumb}, …]):
 *   kind    desk | section | tile | step | setting | help | guide
 *   key     the desk's lang key of the words it is found by and shown as (like T('…'))
 *   route   where it is: '#/<desk>' (the default), or a sub-route the desk's mount() opens (a tile, its setup)
 *   anchor  what the desk marks on the element: Office.place(anchor, node), or {place: anchor} among
 *           Office.sectionHead()'s extras; default the key; null = the page itself. A help term needs no mark: pageHelp()
 *           finds it by its words (its anchor 'help:<key>')
 *   text    a lang key shown under it (a term's explanation); crumb: a lang key between the desk and it («Set up»)
 *   paras   a guide's paragraphs: the prefix of its lang keys <paras>.1, <paras>.2 … (the Consultant's guides), each marked
 *           on the page as Office.place('<paras>.<n>', node) — the search lands on the sentence it met
 *   shown   () => boolean, asked when the search looks (cheap, the desk's own rule): false = the page doesn't draw it now
 *           (Ms. Dustdevil's rooms without anything in them …) — not listed at all. Without it: always drawn
 *   part    the anchor of the part of the page it lies in: Office.reveal() lands there when the place itself isn't drawn
 * The text and the paragraphs are its SECONDARY words (phase 3): a query that meets none of its own words but meets
 * them finds it below every place met by its name — the sentence shown with the words met marked.
 * The desk's places.json (beside desk.json) lists the same keys ("keys") and the texts and paragraphs ("texts",
 * a guide's as '<paras>.*'): api.php?a=places sends the keys' words in every language, asked once on the first open —
 * never with the first paint, never per keystroke; until it answers, the office's own language finds them. The texts
 * are bigger (≈ 166 KB gzip in five languages, the words ≈ 29 — 2026-12-06): the office's language has them already (the strings),
 * English comes right after the words (api.php?a=places&part=text, ≈ 31 KB gzip) when the office speaks another one.
 * tests/run.php testSearchPlaces / testSearchGuides keep both lists, the anchors and the sections in step.
 */
const PLACE_KINDS = ['desk', 'section', 'tile', 'step', 'setting', 'help', 'guide'];
const PLACE_WEIGHT = { desk: 1, section: 0.9, tile: 0.85, step: 0.8, setting: 0.8, help: 0.7, guide: 0.7, item: 0.75, text: 0.6 };
const PLACES_SHOWN = 12;
const placeLists = new Map();       // desk ('' = the office itself) -> its places
let searchIndex = null;             // the places with their words, built on the first open (again for other strings)
let indexStrings = null;
let searchWords = null;             // api.php?a=places: {<key>: {<lang>: words}} — every language, once
let wordsAsked = null;
let searchTexts = null;             // api.php?a=places&part=text: {<key>: English text} — the texts and paragraphs
let textsAsked = null;
const textHays = new Map();         // '<lang>|<key>' -> ' word word … ' of a text, folded (built when first compared)

Office.places = function places(desk, list) {
  placeLists.set(desk, (Array.isArray(list) ? list : []).filter((p) => p && PLACE_KINDS.includes(p.kind) && typeof p.key === 'string' && p.key)
    .map((p) => ({
      desk, kind: p.kind, key: p.key,
      route: typeof p.route === 'string' ? p.route : desk ? `#/${desk}` : '#/',
      anchor: p.anchor !== undefined ? p.anchor : p.kind === 'help' ? `help:${p.key}` : p.key,
      text: p.text || null, crumb: p.crumb || null, act: typeof p.act === 'function' ? p.act : null,
      paras: typeof p.paras === 'string' && p.paras ? p.paras : null,
      shown: typeof p.shown === 'function' ? p.shown : null,
      part: typeof p.part === 'string' && p.part ? p.part : null,
    })));
  searchIndex = null;
};
/** A desk's places as listed (for the tests) */
Office.placesOf = (desk) => (placeLists.get(desk) || []).map((p) => ({ ...p }));
/** Mark a node as the place <anchor> (the search jumps there); the node back */
Office.place = (anchor, node) => {
  if (node && node.dataset && anchor) node.dataset.place = anchor;
  return node;
};

/** Words as the search compares them: lower case, no accents (ß → ss …), placeholders and punctuation out */
const foldText = (s) => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
  .replace(/ß/g, 'ss').replace(/æ/g, 'ae').replace(/œ/g, 'oe').replace(/ø/g, 'o').replace(/ł/g, 'l')
  .replace(/\{\w+\}/g, ' ').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
/** A text as a result shows it: placeholders it can't fill out — with the brackets and commas they leave empty («Its
 *  packages () …», «gdb, , onto …», 2026-12-06) —, no trailing … or : */
const placeLabel = (s) => String(s ?? '').replace(/\{\w+\}/g, '').replace(/\s*\(\s*\)/g, '').replace(/,\s*(?=[,)])/g, '')
  .replace(/\s+/g, ' ').replace(/^[\s·:,–—-]+|[\s·:,–—…-]+$/g, '').trim();
/** The words of a lang value: every form of a plural, Unraid's ⟦labels⟧ in English and in Unraid's words */
const placeWordsOf = (v) => {
  const s = v && typeof v === 'object' ? Object.values(v).filter((x) => typeof x === 'string').join(' ') : String(v ?? '');
  return s.indexOf('⟦') < 0 ? s : `${s.replace(/[⟦⟧]/g, '')} ${unraidWords(s)}`;
};

/*
 * Items — what a desk's STATE holds worth finding (phase 2, 2026-10-08): a finding, an open entry of the watch book,
 * a share, an app, a dataset, a log … Each desk names them with ONE provider beside Office.places():
 *   Office.placesFrom(ID, (state, part) => [{text, sub, route, anchor, words}, …])
 *     text    what the page shows for it, in the desk's own words (its text helpers): never a raw log line, a secret or
 *             a path the page doesn't show; ≤ ITEM_TEXT letters
 *     sub     the line under it after the desk's name (its section, its kind, its state)
 *     route   where it is ('#/<desk>' or a sub-route of the desk that opens what hides it: a tile, the entry's page)
 *     anchor  the element's data-place (Office.place()) — or its data-id: Office.reveal() takes that as a fallback
 *     words   more words it is found by (not shown)
 * The provider is called with every state (or part) that ARRIVES through Office.loadState() — the desk's own look, the
 * states kept for the reception and the badges, a later look — never by a request of its own, never per keystroke.
 * It runs when the page is idle after the state was drawn (or at once when the palette asks), ≤ 2 ms a state; what it
 * returns is kept (ITEM_CAP at most), the state itself is not. A state that came another way (the drill's certificate)
 * is handed in with Office.placesTook(ID, data, part). No state yet (the first paint): no items.
 */
const ITEM_CAP = 200;
const ITEM_TEXT = 80;
const itemProviders = new Map();    // desk -> provider
const itemLists = new Map();        // 'desk' or 'desk/part' -> its items (cleaned)
const itemWaiting = new Map();      // 'desk' or 'desk/part' -> {desk, part, data}: a state not read yet
let itemTimer = 0;
let itemIndex = null;

Office.placesFrom = function placesFrom(desk, provider) {
  if (typeof provider === 'function') itemProviders.set(desk, provider); else itemProviders.delete(desk);
  itemIndex = null;
};
/** A state that came another way than Office.loadState(): its items anew */
Office.placesTook = (desk, data, part) => itemsLater(desk, part || null, data);

/** An answer of Office.loadState() (seen: noteLook()'s word): a new state's items are read when the page is idle */
function stateItems(desk, part, j, seen) {
  if (!j || !j.ok || !seen || seen === 'older') return;
  if (seen === 'same' && itemLists.has(lookKey(desk, part))) return;      // the very state read already
  itemsLater(desk, part, 'part' in j ? j.part : j.state);
}
function itemsLater(desk, part, data) {
  if (!itemProviders.has(desk) || !data || typeof data !== 'object') return;
  itemWaiting.set(lookKey(desk, part), { desk, part, data });
  if (itemTimer) return;
  const done = () => { itemTimer = 0; if (readItems() && Office.paletteOpen()) renderPalette(); };
  itemTimer = typeof requestIdleCallback === 'function' ? requestIdleCallback(done, { timeout: 1000 }) : setTimeout(done, 30);
}
/** Read the states that wait: each desk's provider, its answer cleaned and kept. How many were read */
function readItems() {
  let n = 0;
  for (const [key, { desk, part, data }] of itemWaiting) {
    itemWaiting.delete(key);
    let list = [];
    try { list = itemProviders.get(desk)(data, part); } catch (e) { list = []; }      // a provider's slip costs its items only
    itemLists.set(key, cleanItems(desk, list));
    n++;
  }
  if (n) itemIndex = null;
  return n;
}

/** A desk's items as the search keeps them, the waiting states read first (for the tests: tools/ui-clicks.mjs walks their routes) */
Office.itemsOf = (desk) => {
  readItems();
  return [...itemLists].filter(([k]) => k === desk || k.startsWith(`${desk}/`)).flatMap(([, l]) => l.map((x) => ({ ...x })));
};
/** A text as an item shows it: one line, at most max letters (cut at a word) */
const itemText = (s, max) => {
  const v = (typeof s === 'string' || typeof s === 'number' ? String(s) : '').replace(/\s+/g, ' ').trim();
  if (v.length <= max) return v;
  const cut = v.slice(0, max - 2);
  return (cut.replace(/\s+\S*$/, '') || cut) + ' …';
};
const ITEM_ROUTE = /^#\/[a-z0-9_-]+(?:\/[^\s"'<>\\]*)?$/;
/** What a provider gave, as the search keeps it: text, a route to the desk itself, at most ITEM_CAP */
function cleanItems(desk, list) {
  const out = [];
  for (const x of Array.isArray(list) ? list : []) {
    if (out.length >= ITEM_CAP) break;
    if (!x || typeof x !== 'object') continue;
    const label = itemText(x.text, ITEM_TEXT);
    if (!label) continue;
    const own = typeof x.route === 'string' && (x.route === `#/${desk}` || x.route.startsWith(`#/${desk}/`)) && ITEM_ROUTE.test(x.route);
    out.push({ desk, kind: 'item', key: null, label, sub: itemText(x.sub, 120), words: itemText(x.words, 400),
      route: own ? x.route : `#/${desk}`, anchor: typeof x.anchor === 'string' && x.anchor ? x.anchor : null,
      text: null, crumb: null, act: null, tokens: null });
  }
  return out;
}
/** Every desk's items (the states waiting read first) */
function itemEntries() {
  if (itemWaiting.size) readItems();
  if (!itemIndex) itemIndex = [].concat(...itemLists.values());
  return itemIndex;
}

/** The office's own places: the reception, the help's parts, the language, its entry in Unraid */
function officePlaces() {
  const help = ['office', 'search', 'order', 'agent', 'dot', 'start', 'languages', 'security', 'report'].concat(Office.theme ? ['theme'] : [])   // theme-switch
    .concat(Office.size ? ['size'] : [])     // size-switch
    .map((x) => ({ kind: 'help', key: `help.${x}_title`, anchor: `help.${x}_title`, text: `help.${x}_text`, act: Office.help }));
  Office.places('', [
    { kind: 'desk', key: 'office.reception', route: '#/', anchor: null },
    { kind: 'setting', key: 'office.order_change', route: '#/', anchor: null },
    { kind: 'guide', key: 'help.title', anchor: null, act: Office.help },
    ...help,
    { kind: 'setting', key: 'office.language', anchor: null, act: languageDialog },
    { kind: 'setting', key: 'office.menu_title', anchor: null, act: menuNameDialog },
    { kind: 'setting', key: 'office.log', anchor: null, act: showLog },
    { kind: 'setting', key: 'office.report_menu', anchor: null, act: () => Office.reportDialog(), shown: () => !!CONFIG.report },
  ]);
}

/** … route: with the array stopped nobody counts as hired, but the one page that lives without it (Office.stillOpen()) is open all the same */
const hiredDesk = (id, route = '') => !id || !!Office.stillOpen(id) && route === `#/${id}/${Office.stillOpen(id)}` || !!(Office.desks.get(id) || CONFIG.desks.find((d) => d.id === id) || {}).hired;

/**
 * Every place once: the desks themselves first, then what each lists; a term named like a section of its desk is that
 * section (a section the page may not draw — shown — keeps the term beside it: the search lists the one that is there).
 * Each place's texts: its explanation (text) and a guide's paragraphs (paras), with the anchor each lands on.
 */
function placeIndex() {
  if (searchIndex && indexStrings === Office.strings) return searchIndex;
  if (!placeLists.has('')) officePlaces();
  const all = [...(placeLists.get('') || [])];
  for (const d of CONFIG.desks) {
    all.push({ desk: d.id, kind: 'desk', key: 'name', route: `#/${d.id}`, anchor: null, text: null, crumb: null, act: null });
    all.push(...(placeLists.get(d.id) || []));
  }
  const kept = new Map();
  const full = (p, k) => (p.desk ? `${p.desk}.${k}` : k);
  searchIndex = [];
  for (const p of all) {
    if (!Office.has(full(p, p.key))) continue;
    const label = placeLabel(t(full(p, p.key)));
    if (!label) continue;
    const same = `${p.desk}|${foldText(label)}`;
    const first = kept.get(same);
    if (first) {                           // the same words twice on a desk: one result, a term's explanation joins it
      if (!first.text && p.text) first.text = p.text;
      if (!first.shown) continue;
    }
    const e = { ...p, full: full(p, p.key), label, same, tokens: null, texts: [] };
    if (!first) kept.set(same, e);
    searchIndex.push(e);
  }
  for (const e of searchIndex) {
    if (e.text && Office.has(full(e, e.text))) e.texts.push({ full: full(e, e.text), anchor: e.anchor });
    for (let i = 1; e.paras && i < 100 && Office.has(full(e, `${e.paras}.${i}`)); i++) {
      e.texts.push({ full: full(e, `${e.paras}.${i}`), anchor: `${e.paras}.${i}` });
    }
  }
  indexStrings = Office.strings;
  textHays.clear();
  return searchIndex;
}

/** A place's words: as the page shows them now, as kept in the office's language, and (once there) in every other */
function placeTokens(e) {
  if (e.tokens) return e.tokens;
  const texts = e.kind === 'item' ? [e.label, e.sub, e.words] : [e.label, placeWordsOf(Office.strings[e.full])];
  const w = e.kind !== 'item' && searchWords && searchWords[e.full];
  if (w && typeof w === 'object') texts.push(...Object.values(w).map(placeWordsOf));
  e.tokens = [...new Set(texts.flatMap((s) => foldText(s).split(' ')).filter(Boolean))];
  return e.tokens;
}

/** The other languages' words, asked once (on the first open): a day in the browser's cache, like the strings */
function placeWords() {
  if (wordsAsked) {
    if (searchWords) placeTexts();               // the texts failed after the words came: asked again at this open
    return wordsAsked;
  }
  wordsAsked = fetch(`${API}?a=places&v=${encodeURIComponent(`${CONFIG.stamp}-${CONFIG.version}`)}`)
    .then((r) => r.json())
    .then((j) => {
      if (!j || !j.ok || !j.words || typeof j.words !== 'object') return;
      searchWords = j.words;
      for (const e of searchIndex || []) e.tokens = null;
      if (Office.paletteOpen()) renderPalette();
      return placeTexts();
    })
    .catch(() => { wordsAsked = null; });          // asked again at the next open
  return wordsAsked;
}

/**
 * The texts' English words, right after the words (the office's own language has its texts in the strings already; an
 * English office asks nothing). Never with the first paint, never per keystroke; a day in the browser's cache.
 */
function placeTexts() {
  if (textsAsked || Office.lang === 'en') return textsAsked;
  textsAsked = fetch(`${API}?a=places&part=text&v=${encodeURIComponent(`${CONFIG.stamp}-${CONFIG.version}`)}`)
    .then((r) => r.json())
    .then((j) => {
      if (!j || !j.ok || !j.texts || typeof j.texts !== 'object') return;
      searchTexts = j.texts;
      textHays.clear();
      if (Office.paletteOpen()) renderPalette();
    })
    .catch(() => { textsAsked = null; });          // asked again at the next open (placeWords())
  return textsAsked;
}

/** A text as the search compares it: ' word word … ' (folded, each once) — in the office's language ('') or English */
function textHay(full, lang) {
  const k = `${lang}|${full}`;
  let hay = textHays.get(k);
  if (hay === undefined) {
    const v = lang ? searchTexts && searchTexts[full] : Office.strings[full];
    hay = v ? ` ${[...new Set(foldText(placeWordsOf(v)).split(' ').filter(Boolean))].join(' ')} ` : '';
    textHays.set(k, hay);
  }
  return hay;
}
/**
 * How well a query word meets a text: 4 a word of it, 3 a word's start, 2 inside a word (from TEXT_INSIDE letters: a long
 * text has many words — «gangs» in «Rundgangs», «lock» in «Glocke» are noise), 0 not (no typing errors)
 */
const TEXT_INSIDE = 6;
const textMeets = (q, w) => w === q || w.startsWith(q) || (q.length >= TEXT_INSIDE && w.includes(q));
const hayScore = (q, hay) => (!hay.includes(q) ? 0 : hay.includes(` ${q} `) ? 4 : hay.includes(` ${q}`) ? 3 : q.length >= TEXT_INSIDE ? 2 : 0);

/**
 * A place met in its texts: every query word meets the text (or the place's own words as typed), at least one the
 * text — the best text of the place (the office's language first, then English); null when none
 */
function textHit(e, qs, own) {
  let best = null;
  for (const tx of e.texts) {
    for (const lang of searchTexts && Office.lang !== 'en' ? ['', 'en'] : ['']) {
      const hay = textHay(tx.full, lang);
      if (!hay) continue;
      let sum = 0, met = 0;
      for (let i = 0; i < qs.length && sum >= 0; i++) {
        const s = hayScore(qs[i], hay);
        const o = own(i) >= 2 ? own(i) : 0;
        if (!s && !o) sum = -1;
        else { sum += Math.max(s, o); if (s) met++; }
      }
      if (sum > 0 && met && (!best || sum > best.sum)) best = { sum, tx, lang };
    }
  }
  return best;
}

/**
 * The sentence a text hit shows: ≤ TEXT_SNIPPET letters around the first word met (… where cut), the words met marked —
 * {text, marks: [[from, to], …]}. In the language it was met in; placeholders the page fills in read «…».
 */
const TEXT_SNIPPET = 80;
function textSnippet(full, lang, qs) {
  const v = lang ? searchTexts && searchTexts[full] : Office.strings[full];
  let s = typeof v === 'string' ? v : v && typeof v === 'object' ? String(v.other || Object.values(v).find((x) => typeof x === 'string') || '') : '';
  s = (lang ? s.replace(/[⟦⟧]/g, '') : unraidWords(s)).replace(/\{\w+\}/g, '…').replace(/\s+/g, ' ').trim();
  const met = [];
  for (const m of s.matchAll(/[\p{L}\p{M}\p{N}]+/gu)) {
    const w = foldText(m[0]);
    if (qs.some((q) => textMeets(q, w))) met.push([m.index, m.index + m[0].length]);
  }
  const room = TEXT_SNIPPET - 4;
  if (s.length <= TEXT_SNIPPET) return { text: s, marks: met };
  const at = met.length ? met[0][0] : 0;
  let from = Math.max(0, Math.min(at - 24, s.length - room));
  if (from > 0) {
    const sp = s.indexOf(' ', from);
    from = sp >= 0 && sp < at ? sp + 1 : Math.min(from, at);
  }
  let to = Math.min(s.length, from + room);
  if (to < s.length) {
    const sp = s.lastIndexOf(' ', to);
    if (sp > from && (!met.length || sp >= met[0][1])) to = sp;
  }
  const head = from > 0 ? '… ' : '';
  const text = head + s.slice(from, to) + (to < s.length ? ' …' : '');
  const shift = head.length - from;
  return { text, marks: met.filter(([a, b]) => a >= from && b <= to).map(([a, b]) => [a + shift, b + shift]) };
}

/** Typing errors: Damerau-Levenshtein (adjacent swaps count one), given up beyond max */
function typoDistance(a, b, max) {
  if (Math.abs(a.length - b.length) > max) return max + 1;
  let older = null, prev = Array.from({ length: b.length + 1 }, (_, j) => j);
  for (let i = 1; i <= a.length; i++) {
    const cur = [i];
    let best = i;
    for (let j = 1; j <= b.length; j++) {
      let v = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
      if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) v = Math.min(v, older[j - 2] + 1);
      cur[j] = v;
      best = Math.min(best, v);
    }
    if (best > max) return max + 1;
    older = prev;
    prev = cur;
  }
  return prev[b.length];
}

/** How well one word of the query meets one of a place: 4 the word, 3 its start, 2 inside it, 1 a typing error away, 0 not */
function wordScore(q, w) {
  if (w === q) return 4;
  if (w.startsWith(q)) return 3;
  if (q.length >= 3 && w.includes(q)) return 2;
  if (q.length < 4) return 0;                      // shorter: too many words are one letter away
  const max = q.length >= 8 ? 2 : 1;
  for (const len of new Set([q.length - 1, q.length, q.length + 1].map((n) => Math.min(n, w.length)))) {
    if (len > 0 && typoDistance(q, w.slice(0, len), max) <= max) return 1;
  }
  return 0;
}

/** Is a place drawn now (its desk's rule: shown())? A rule that slips counts as drawn */
const placeShown = (e) => { try { return !e.shown || e.shown() !== false; } catch (err) { return true; } };

/**
 * The places and items for a query, best first (hired desks before the others), at most PLACES_SHOWN. Every word of the
 * query must meet a word of the place (in any language); typing errors count only while nothing meets the query as it
 * is typed. A place met word by word (each word as it is or at its start) comes before the items, an item before a place
 * met only inside its words; a place and an item that lead to the same spot are one result (the better one). A place
 * met only in its texts (its explanation, a guide's paragraphs — the words as typed) comes last, its sentence shown.
 * A place its desk doesn't draw now (shown) is left out.
 */
function findPlaces(query) {
  const qs = foldText(query).split(' ').filter(Boolean);
  if (!qs.length) return [];
  const whole = qs.join(' ');
  const here = Office.current ? Office.current.id : '';
  const out = [];
  const best = (q, words) => {
    let b = 0;
    for (const w of words) {
      const s = wordScore(q, w);
      if (s > b) { b = s; if (s === 4) break; }
    }
    return b;
  };
  const items = itemEntries();                              // the providers have read the states that came: shown() knows them
  for (const e of [...placeIndex(), ...items]) {
    const item = e.kind === 'item';
    if (item && !hiredDesk(e.desk)) continue;               // a desk let go: what it held is gone with it
    if (!item && !placeShown(e)) continue;                  // not drawn now: nothing to go to
    const words = placeTokens(e);
    let sum = 0, typo = false, low = 4, missed = -1;
    for (let i = 0; i < qs.length; i++) {
      const b = best(qs[i], words);
      if (!b) { sum = -1; missed = i; break; }
      sum += b;
      low = Math.min(low, b);
      typo = typo || b === 1;
    }
    if (sum < 0) {
      // not met by its own words: its texts (its own words count as typed for the other query words)
      const own = [];
      const hit = e.texts && e.texts.length
        ? textHit(e, qs, (i) => (i === missed ? 0 : own[i] !== undefined ? own[i] : (own[i] = best(qs[i], words)))) : null;
      if (!hit) continue;
      const score = (hit.sum / qs.length / 4) * PLACE_WEIGHT.text + (e.desk && e.desk === here ? 0.2 : 0);
      out.push({ e, score, rank: score - 2, typo: false, text: hit, hired: hiredDesk(e.desk, e.route) });
      continue;
    }
    let score = (sum / qs.length / 4) * PLACE_WEIGHT[e.kind];
    if (foldText(e.label) === whole) score += 0.3;            // the very words the page shows
    else if (foldText(e.label).startsWith(whole)) score += 0.15;
    if (e.desk && e.desk === here) score += 0.2;              // the desk shown first
    const rank = score + (typo ? 0 : !item && low >= 3 ? 2 : 1);
    out.push({ e, score, rank, typo, hired: hiredDesk(e.desk, e.route) });
  }
  // typing errors only while nothing meets as typed by its own words (a word in some text doesn't hide them)
  const typed = out.some((x) => !x.typo && !x.text) ? out.filter((x) => !x.typo) : out;
  typed.sort((a, b) => (b.hired - a.hired) || (b.rank - a.rank) || (a.e.label.length - b.e.label.length)
    || (Office.deskRank(a.e.desk) - Office.deskRank(b.e.desk)));
  const spots = new Set();
  const sames = new Set();
  return typed.filter(({ e, text }) => {
    if (e.same) {                            // a term and the section of its name: the one that is there
      if (sames.has(e.same)) return false;
      sames.add(e.same);
    }
    const anchor = text ? text.tx.anchor : e.anchor;
    if (!anchor) return true;
    const spot = `${e.desk}|${e.route}|${anchor}`;
    if (spots.has(spot)) return false;
    spots.add(spot);
    return true;
  }).slice(0, PLACES_SHOWN).map(({ e, score, hired, text }) => {
    const r = { desk: e.desk, key: e.key, kind: e.kind, route: e.route, anchor: e.anchor, part: e.part, act: e.act, label: e.label,
      hired, score, crumb: placeCrumb(e), detail: placeDetail(e), marks: null, text: null };
    if (text) {
      const snip = textSnippet(text.tx.full, text.lang, qs);
      // a paragraph: the sentence is the spot, the guide's own anchor the part around it
      if (text.tx.anchor !== e.anchor) Object.assign(r, { anchor: text.tx.anchor, part: e.anchor || e.part });
      Object.assign(r, { detail: snip.text, marks: snip.marks, text: e.desk ? text.tx.full.slice(e.desk.length + 1) : text.tx.full });
    }
    return r;
  });
}

/** «Mr. Backupsy › Set up», «… › How to read this page»; a desk none (its role is the line under it) */
function placeCrumb(e) {
  if (!e.desk) return [t('office.name'), e.kind === 'help' && e.act ? t('help.title') : ''].filter(Boolean).join(' › ');
  if (e.kind === 'desk') return '';
  if (e.kind === 'item') return [t(`${e.desk}.name`), e.sub].filter(Boolean).join(' › ');
  const parts = [t(`${e.desk}.name`)];
  if (e.crumb && Office.has(`${e.desk}.${e.crumb}`)) parts.push(placeLabel(t(`${e.desk}.${e.crumb}`)));
  if (e.kind === 'help') parts.push(t('common.page_help'));
  return parts.join(' › ');
}
/** The beginning of a term's explanation (a desk's: its role) */
function placeDetail(e) {
  const text = e.kind === 'desk' && e.desk ? 'role' : e.text;
  const key = text ? (e.desk ? `${e.desk}.${text}` : text) : null;
  if (!key || !Office.has(key)) return '';
  const s = placeLabel(t(key));
  return s.length > 110 ? s.slice(0, 108).replace(/\s+\S*$/, '') + ' …' : s;
}

// the palette: a field and its list under the magnifier (role combobox / listbox), like Office.menu() appended to #sso
let palette = null;
Office.paletteOpen = () => !!(palette && !palette.box.hidden);
const isMac = () => /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent || '');
const shortcutText = () => (isMac() ? '⌘K' : 'Ctrl+K');

/** A magnifier drawn with the text's colour */
function magnifier() {
  const NS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 16 16');
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('focusable', 'false');
  const c = document.createElementNS(NS, 'circle');
  [['cx', '6.8'], ['cy', '6.8'], ['r', '4.6']].forEach(([k, v]) => c.setAttribute(k, v));
  const l = document.createElementNS(NS, 'path');
  l.setAttribute('d', 'M10.3 10.3 14.2 14.2');
  [c, l].forEach((n) => { n.setAttribute('fill', 'none'); n.setAttribute('stroke', 'currentColor'); n.setAttribute('stroke-width', '1.7'); n.setAttribute('stroke-linecap', 'round'); svg.appendChild(n); });
  return svg;
}

/** The magnifier in the top line, before the messenger's word */
function searchButton() {
  const state = $('#sso-state');
  if (!state || $('#sso-search')) return;
  const b = el('button', 'search-open');
  b.type = 'button';
  b.id = 'sso-search';
  b.title = `${t('search.open')} (${shortcutText()})`;
  b.setAttribute('aria-label', t('search.open'));
  b.setAttribute('aria-haspopup', 'listbox');
  b.setAttribute('aria-expanded', 'false');
  b.appendChild(magnifier());
  b.onclick = (e) => { e.stopPropagation(); if (Office.paletteOpen()) closePalette(true); else openPalette(); };
  state.parentNode.insertBefore(b, state);
}

function buildPalette() {
  const box = el('div', 'palette');
  box.id = 'sso-palette';
  box.hidden = true;
  const field = el('div', 'palette-field');
  const input = el('input', 'palette-input');
  input.type = 'text';
  input.id = 'sso-palette-input';
  input.autocomplete = 'off';
  input.spellcheck = false;
  input.dataset.keep = '1';
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-controls', 'sso-palette-list');
  input.setAttribute('aria-expanded', 'false');
  field.append(magnifier(), input);
  const list = el('ul', 'palette-list');
  list.id = 'sso-palette-list';
  list.setAttribute('role', 'listbox');
  const foot = el('div', 'palette-foot');
  const count = el('span', 'palette-count');
  count.setAttribute('aria-live', 'polite');
  const hint = el('span', 'palette-hint');
  foot.append(count, hint);
  box.append(field, list, foot);
  ROOT.appendChild(box);
  const p = { box, input, list, count, hint, results: [], active: -1, query: null };
  input.addEventListener('input', () => renderPalette());
  input.addEventListener('keydown', (e) => {
    const n = p.results.length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (n) paletteActive(p.active < 0 ? (e.key === 'ArrowDown' ? 0 : n - 1) : (p.active + (e.key === 'ArrowDown' ? 1 : n - 1)) % n);
    } else if (e.key === 'Home' && n && e.ctrlKey) {
      e.preventDefault();
      paletteActive(0);
    } else if (e.key === 'Enter') {
      e.preventDefault();
      if (n) choosePlace(p.active < 0 ? 0 : p.active);
    } else if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      closePalette(true);
    } else if (e.key === 'Tab') {
      closePalette(false);                 // the focus moves on, the palette goes
    }
  });
  return p;
}

function openPalette() {
  if (Office.dialogOpen()) return;
  hideMenu();
  hideTip();
  if (!palette) palette = buildPalette();
  // its words in the language shown now (the language may have changed since it was built)
  palette.input.placeholder = t('search.placeholder');
  palette.input.setAttribute('aria-label', t('search.open'));
  palette.list.setAttribute('aria-label', t('search.label'));
  palette.hint.textContent = t('search.hint');
  palette.box.hidden = false;
  const b = $('#sso-search');
  if (b) b.setAttribute('aria-expanded', 'true');
  placePalette();
  palette.query = null;
  renderPalette();
  palette.input.focus();
  palette.input.select();
  placeWords();                            // the other languages' words — the first open asks, never the first paint
}

/** Close it; back to the magnifier (Esc), or the focus where it goes (a place chosen, a click elsewhere) */
function closePalette(refocus) {
  if (!Office.paletteOpen()) return;
  palette.box.hidden = true;
  palette.input.setAttribute('aria-expanded', 'false');
  const b = $('#sso-search');
  if (b) {
    b.setAttribute('aria-expanded', 'false');
    if (refocus) b.focus();
  }
}

/** Under the magnifier, right-aligned to it; on a phone the screen's width */
function placePalette() {
  const b = $('#sso-search');
  const s = fixedSpace();       // the office's own px (the text-size switch's zoom)
  const br = b && b.getBoundingClientRect ? b.getBoundingClientRect() : null;
  const r = br ? { bottom: br.bottom / s.k, right: br.right / s.k } : { bottom: 0, right: s.w };
  const w = Math.min(560, s.w - 16);
  palette.box.style.width = w + 'px';
  palette.box.style.left = Math.max(8, Math.min(r.right - w, s.w - w - 8)) + 'px';
  palette.box.style.top = Math.max(8, r.bottom + 6) + 'px';
}

function renderPalette() {
  const p = palette;
  const query = String(p.input.value || '');
  const found = query.trim() ? findPlaces(query) : [];
  p.results = found;
  p.list.innerHTML = '';
  found.forEach((r, i) => {
    const li = el('li', 'palette-item' + (r.hired ? '' : ' unhired'));
    li.id = `sso-palette-opt-${i}`;
    li.setAttribute('role', 'option');
    li.setAttribute('aria-selected', 'false');
    const icon = el('span', 'palette-icon');
    icon.appendChild(Office.deskIcon(r.desk));
    const text = el('span', 'palette-text');
    text.appendChild(el('span', 'palette-name', r.label));
    if (r.crumb) text.appendChild(el('span', 'palette-crumb', r.crumb));
    if (r.marks) {                         // the sentence a text hit met, the words met marked
      const d = el('span', 'palette-detail snippet');
      let at = 0;
      for (const [a, b] of r.marks) {
        if (a > at) d.append(r.detail.slice(at, a));
        d.appendChild(el('mark', '', r.detail.slice(a, b)));
        at = b;
      }
      if (at < r.detail.length) d.append(r.detail.slice(at));
      text.appendChild(d);
    } else if (r.detail) text.appendChild(el('span', 'palette-detail', r.detail));
    const chips = el('span', 'palette-chips');
    chips.appendChild(el('span', 'chip quiet', t(`search.kind.${r.kind}`)));
    if (!r.hired) chips.appendChild(el('span', 'chip quiet', t(noData() ? 'search.stopped' : 'search.not_hired')));
    li.append(icon, text, chips);
    li.addEventListener('mousedown', (e) => e.preventDefault());       // the field keeps the focus
    li.addEventListener('mousemove', () => { if (p.active !== i) paletteActive(i); });
    li.addEventListener('click', () => choosePlace(i));
    p.list.appendChild(li);
  });
  p.list.hidden = !found.length;
  p.input.setAttribute('aria-expanded', String(found.length > 0));
  // «3 places · 2 items»
  const items = found.filter((r) => r.kind === 'item').length;
  const places = found.length - items;
  p.count.textContent = !query.trim() ? '' : !found.length ? t('search.none', { q: query.trim() })
    : [places || !items ? t('search.results', { n: places }) : '', items ? t('search.items', { n: items }) : ''].filter(Boolean).join(' · ');
  p.active = -1;
  p.input.removeAttribute('aria-activedescendant');
  if (found.length) paletteActive(0);
}

function paletteActive(i) {
  const p = palette;
  p.active = i;
  [...p.list.children].forEach((li, j) => {
    li.classList.toggle('active', j === i);
    li.setAttribute('aria-selected', String(j === i));
  });
  const li = p.list.children[i];
  if (li) {
    p.input.setAttribute('aria-activedescendant', li.id);
    if (li.scrollIntoView) li.scrollIntoView({ block: 'nearest' });
  }
}

function choosePlace(i) {
  const r = palette && palette.results[i];
  if (!r) return;
  closePalette(false);
  Office.goToPlace(r);
}

/**
 * Go to a place: the office's own act (a dialog), else the desk's route — a desk not working here: the Team Lead's «The
 * team» (route() would say so too) — then Office.reveal(). On the page shown already (no sub-route) nothing is drawn anew.
 */
Office.goToPlace = function goToPlace(r) {
  if (r.act) {
    r.act();
    if (r.anchor) Office.reveal(r.anchor, { name: r.label, part: r.part });
    return;
  }
  if (!r.hired && noData()) {                // not let go: everybody is back once the array runs
    Office.toast(t('search.stopped_text', { name: t(`${r.desk}.name`) }));
    return;
  }
  if (!r.hired) {
    Office.toast(t('office.not_hired', { name: t(`${r.desk}.name`) }));
    const gen = routeGen;
    Office.go('#/caretaker/team');          // his «The team» tile: drawn whatever section was chosen there last
    Office.reveal('team', { since: gen, name: t('caretaker.team') });
    return;
  }
  const here = (location.hash || '#/') === r.route && r.route.split('/').length <= 2;
  if (here && r.anchor) { Office.reveal(r.anchor, { name: r.label, part: r.part }); return; }
  const gen = routeGen;
  Office.go(r.route);
  if (r.anchor) Office.reveal(r.anchor, { since: gen, name: r.label, part: r.part });
};

/**
 * Bring a place into view: [data-place="<anchor>"] in the office — else [data-id="<anchor>"] (rows that carry their id
 * already, like the watchman's posture tips: an item's anchor may name it) — at once, or as soon as the page has drawn it
 * (desks draw before their state arrives: watched for ≤ 10 s; since = only a page drawn after that route counts). Every
 * <details> above it opens; inside a folded group (.group.closed) its head stands for it (the desk opens its groups);
 * it scrolls under Unraid's menu, is marked a moment and takes the focus. For REVEAL_SETTLE more a page drawn anew (the
 * state arrived) is followed, and the place is kept where it was put while the page settles above it (a desk's head
 * that grows or shrinks when the new look arrives, «As of …» going: 11 px above the top on a phone, 2026-10-08) —
 * the user scrolling, clicking or typing ends all of it. part (the place's part of the page, Office.places()): when the
 * place isn't drawn within REVEAL_PART, that part is brought into view meanwhile; when it never comes, the part is
 * marked before search.not_there says so.
 */
const REVEAL_WAIT = 10000;
const REVEAL_SETTLE = 6000;
const REVEAL_PART = 1500;
let revealing = null;
Office.reveal = function reveal(anchor, opts) {
  if (revealing) revealing.stop();
  if (!anchor) return;
  const { since, name, part } = opts || {};
  const quote = (a) => String(a).replace(/["\\]/g, '\\$&');
  const quoted = quote(anchor);
  const sel = `[data-place="${quoted}"]`;
  const byId = `[data-id="${quoted}"]`;
  const partSel = part && part !== anchor ? `[data-place="${quote(part)}"]` : null;
  const me = {};
  let hit = null, shownNode = null, want = null, found = false, timer = 0, partTimer = 0, obs = null, sizes = null, done = false, frame = false;
  const user = ['wheel', 'touchstart', 'pointerdown', 'keydown'];
  const stop = () => {
    done = true;
    clearTimeout(timer);
    clearTimeout(partTimer);
    if (obs) obs.disconnect();
    if (sizes) sizes.disconnect();
    user.forEach((ev) => document.removeEventListener(ev, stop, true));
    if (revealing === me) revealing = null;
  };
  me.stop = stop;
  revealing = me;
  const drawn = () => !(since !== undefined && routeGen === since);
  // the place moved since it was put (the page settled above it): put back — retargeted while the smooth scroll runs
  const keep = () => {
    if (done || !shownNode || !shownNode.isConnected || want === null) return;
    const now = placeTop(shownNode);
    if (now === null || Math.abs(now - want) <= 1) return;
    const moving = Math.abs(window.scrollY - want) > 1;
    want = now;
    window.scrollTo({ top: now, behavior: moving && !reducedMotion() ? 'smooth' : 'auto' });
  };
  const keepSoon = () => {
    if (frame || done) return;
    frame = true;
    (typeof requestAnimationFrame === 'function' ? requestAnimationFrame : (f) => setTimeout(f, 16))(() => { frame = false; keep(); });
  };
  const look = () => {
    if (done || !drawn()) return;
    if (hit && hit.isConnected) { keepSoon(); return; }
    const node = ROOT.querySelector(sel) || ROOT.querySelector(byId);
    if (!node) return;
    const first = !found;
    found = true;
    hit = node;
    clearTimeout(partTimer);
    const folded = node.closest('.group.closed');
    shownNode = (folded && folded !== node && folded.querySelector('.group-head')) || node;
    want = showPlace(shownNode, first);
    if (first) {                         // found: follow a page drawn anew a little longer, then let go
      clearTimeout(timer);
      timer = setTimeout(() => { keep(); stop(); }, REVEAL_SETTLE);
    }
  };
  const partNode = () => (partSel && drawn() ? ROOT.querySelector(partSel) : null);
  setTimeout(() => { if (!done) user.forEach((ev) => document.addEventListener(ev, stop, true)); }, 0);
  if (typeof MutationObserver === 'function') {
    obs = new MutationObserver(look);
    obs.observe(ROOT, { childList: true, subtree: true });
  }
  if (typeof ResizeObserver === 'function') {          // what grows or shrinks without a node added (a line wraps anew)
    sizes = new ResizeObserver(() => { if (hit) keepSoon(); });
    sizes.observe(ROOT);
  }
  if (partSel) {
    partTimer = setTimeout(() => {                     // not drawn yet: its part in view meanwhile (no mark, no focus)
      const p = !found && !done && partNode();
      if (p) placeScroll(p, true);
    }, REVEAL_PART);
  }
  timer = setTimeout(() => {
    if (!found && !done) {
      const p = partNode();
      if (p) showPlace(p, false);
      Office.toast(t('search.not_there', { name: name || '' }));
    }
    stop();
  }, REVEAL_WAIT);
  look();
};

const reducedMotion = () => !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
/**
 * Where the page must stand for a node to sit 12 px under what Unraid keeps fixed at the top (its menu when sticky — on
 * the desktop; on a phone it is static: 12 px under the window's top), as far as the page can scroll; null in a dialog
 */
function placeTop(node) {
  if (node.closest('.dialog')) return null;
  const top = node.getBoundingClientRect().top + window.scrollY - unraidAbove() - 12;
  const doc = document.documentElement;
  const most = doc && doc.scrollHeight ? Math.max(0, doc.scrollHeight - window.innerHeight) : Infinity;
  return Math.round(Math.max(0, Math.min(top, most)));
}
/** Scroll there (a dialog: its middle); the page's top it went to, or null */
function placeScroll(node, smooth) {
  const top = placeTop(node);
  if (top === null) { node.scrollIntoView({ block: 'center' }); return null; }
  window.scrollTo({ top, behavior: smooth && !reducedMotion() ? 'smooth' : 'auto' });
  return top;
}

function showPlace(node, first) {
  for (let d = node.closest('details'); d; d = d.parentElement ? d.parentElement.closest('details') : null) {
    if (!d.open) d.open = true;
  }
  const top = placeScroll(node, first);
  node.classList.add('place-hit');
  setTimeout(() => node.classList.remove('place-hit'), 1800);
  if (!node.matches('a[href], button, input, select, textarea, summary, [tabindex]')) {
    node.setAttribute('tabindex', '-1');
    node.addEventListener('blur', () => node.removeAttribute('tabindex'), { once: true });
  }
  node.focus({ preventScroll: true });
  return top;
}

/** ⌘K / Ctrl+K while the office has the focus — or nothing outside it was clicked last (Unraid's header keeps its own) */
let pointerInOffice = true;
function searchKeys() {
  document.addEventListener('pointerdown', (e) => {
    pointerInOffice = ROOT.contains(e.target);
    if (Office.paletteOpen() && !palette.box.contains(e.target) && !e.target.closest('#sso-search')) closePalette(false);
  }, true);
  window.addEventListener('keydown', (e) => {
    if (!(e.metaKey || e.ctrlKey) || e.altKey || e.shiftKey || String(e.key).toLowerCase() !== 'k') return;
    const f = document.activeElement;
    const inOffice = (f && f !== document.body && f !== document.documentElement) ? ROOT.contains(f) : pointerInOffice;
    if (!inOffice || Office.dialogOpen()) return;
    e.preventDefault();
    e.stopPropagation();
    if (Office.paletteOpen()) closePalette(true); else openPalette();
  }, true);
  window.addEventListener('resize', () => { if (Office.paletteOpen()) placePalette(); });
}

Office.search = {
  open: openPalette, close: () => closePalette(true), find: findPlaces, words: placeWords,
  /** the texts' English words as asked after the words (for the tests): a promise, or null when none were asked */
  texts: () => textsAsked,
  /** a desk's items as the search keeps them now (for the tests) */
  items: (desk) => itemEntries().filter((e) => !desk || e.desk === desk).map(({ tokens, ...e }) => ({ ...e })),
};

// ------------------------------------------------------------------ start
async function start() {
  await loadStrings(pickLanguage());
  rememberLanguage();
  if (CONFIG.agent) Office.setAgent(CONFIG.agent);      // the array stopped, the night shift: said before any desk asks
  footer();
  $('#sso-more').onclick = officeMenu;
  $('#sso-more').setAttribute('aria-label', t('office.more'));      // the page's labels in the office's language (src/page.php has none)
  $('#sso-tabs').setAttribute('aria-label', t('office.desks_nav'));
  $('#sso-state').onclick = Office.help;
  searchButton();                      // the search: the magnifier and ⌘K / Ctrl+K — its index and words only when opened
  searchKeys();
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hideMenu(); });
  initTips();
  // the office's own links (#/<desk>…) are no third party: Unraid's page layout asks «External Link» for every <a>
  // whose href doesn't start with "/" unless it carries localURL (BodyInlineJS.php, its click on body; nostromo
  // 2026-10-23, 7.3.4: a click on the Teamchef's tab showed the dialog, OK left an empty page). Marked in the capture
  // phase, before Unraid's handler looks
  document.addEventListener('click', (e) => {
    const a = e.target.closest && e.target.closest('a[href^="#"]');
    if (a) a.classList.add('localURL');
  }, true);
  // a mouse button or finger down: a new picture waits until the click is done (calm())
  document.addEventListener('pointerdown', () => { pressed = Date.now(); }, true);
  ['pointerup', 'pointercancel'].forEach((ev) => document.addEventListener(ev, () => setTimeout(() => { pressed = 0; }, 0), true));
  window.addEventListener('scroll', relaxDesk, { passive: true });
  window.addEventListener('hashchange', route);
  // the way to a page isn't shown on that page
  window.addEventListener('hashchange', () => document.querySelectorAll('.still-open').forEach((a) => { a.hidden = a.hash === location.hash; }));
  route();
  // desks that want to know something on every page (the caretaker's badge), unless the office is locked
  for (const d of Office.desks.values()) if (d.started) d.started();
  claimArm();
  setInterval(() => {
    claimLook();                    // a tip's key: the one ask on its own, when due (src/supporter.php)
    if (document.hidden || Office.dialogOpen() || Office.menuOpen()) return;
    if (Office.current && Office.current.poll) Office.current.poll();
    else if (!Office.agent.running) agentLook();      // the reception: is the messenger back, how is the night shift
  }, POLL);
  document.addEventListener('visibilitychange', () => {
    claimLook();
    if (document.hidden || Office.dialogOpen()) return;
    if (Office.current && Office.current.poll) Office.current.poll();
    else if (!Office.agent.running) agentLook();
  });
}

document.addEventListener('DOMContentLoaded', start);
})();
