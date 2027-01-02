#!/usr/bin/env node
// The click test: every desk page of the office, built from this repository's files (tests/ui/harness.mjs, a stub state
// per desk from tests/ui/states/), in a headless Chrome with a throwaway profile - both themes (Dark, Light) at 1440 and
// 375 px. On each page it clicks what only opens or closes something - every <summary>, every row that unfolds, every
// folding group head, every tile (button.card, and button.stat or button.light-tile with aria-pressed: a tile that filters or shows),
// every other control with aria-expanded - and checks:
//   - the clicked one changes state (opens or closes),
//   - nothing else that folds changes with it (another <details>, row, group, tile - a tile's siblings excepted:
//     tiles are one choice of several),
//   - it and everything else stay as they were when the desk draws itself anew right after the click (the messenger's
//     word, which every answer of the agent brings - also the answer to a post the click itself made),
//   - all of it stays as clicked after 1.5 s, and after the desk draws itself anew on its own (the minute's poll with a
//     newer look, and the messenger's word once more),
//   - what comes back into view (a tile's section shown again) shows as it was left,
//   - a tile with data-filters="<id>" (core.js Office.stat / Office.tile): while it is on, #<id> shows the filter bar's
//     note line (.filter-note, visible); off, the line is gone (unless another tile filtering #<id> is on) - the note
//     line and the rows under #<id> are the tile's own change, not another's,
//   - a tile of the section switcher (core.js Office.sections - its row stands beside [data-sections-body], tiles v2):
//     on, it carries aria-pressed=true, .tile-on and a visible .tile-mark; the body holds its section alone (one
//     .section-head) and of all section heads under the row only that one is in the window - after the click's move
//     (a desktop brings it in, a phone scrolls it to the top); off, no tile glows and the body holds every section the
//     row's tiles show, in their order (a desk without [data-sections-body] is checked as before),
//   - no console error, no page error, no horizontal scrolling (after the first paint and after each round of clicks).
// Two rounds: every candidate clicked once (opened or closed) - first what the page shows, then what that brought
// into view (a row's details, a group's rows), the tiles last -, then once more back, in reverse. What opens a dialog,
// a menu or another page isn't a toggle: closed again, counted as skipped. Actions that only post (buttons without
// aria-expanded) are never clicked; a button.stat without aria-pressed opens something else (a dialog) - never clicked,
// counted as skipped. Many alike (rows of one list) are capped: 5 of a kind per section, 60 a page - never the tiles
// of a section switcher (the row is the page's table of contents).
// Every page in a context of its own (a fresh profile: nothing remembered from another page).
//
//   node tools/ui-clicks.mjs [--only advisor,backup/setup] [--themes dark,light] [--widths 1440,375] [--jobs 6] [-v]
//                            [--states <folder>]
//   --states: the desks' states from that folder instead of tests/ui/states (a server's real state files - the scenarios,
//   tools/scenarios/page.sh); only the pages are clicked then (the routes walk, the dialog stack and the first start
//   need the stub states and are left out).
//   UC_DEBUG=1 …   prints every click and the state it left
//   UC_FORCE_FAIL=<route> …   one page of that route red on purpose (tools/release.sh's retry, USO_RELEASE_FLAKY there)
// Every red page ends the output with a line «ui clicks failed: <--only route>|<page>|<theme>|<width>» (tools/release.sh
// runs those routes once more: green then = flaky, red twice = red).
//
// Needs node and playwright-core (USO_PLAYWRIGHT=<its folder>, else found in node's own paths or npx's cache) and a
// Chrome (USO_CHROME=<binary>, else Google Chrome in /Applications, else playwright's own Chromium).
// Exit: 0 all green, 1 a failure (the table says which), 2 wrong call, 3 playwright-core or Chrome missing (the caller
// may skip with a note - tools/ui-clicks.sh, tools/release.sh).
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.resolve(HERE, '..');
const require = createRequire(import.meta.url);

// ------------------------------------------------------------------ the call
const ROUTES = ['caretaker', 'backup', 'backup/setup', 'restore', 'snapshot', 'cleanup/tidy', 'cleanup/where', 'logs', 'logs/setup', 'watchman', 'watchman/vuln', 'watchman/setup', 'advisor', 'jack', 'jack/setup', 'moverelli', 'moverelli/setup', 'fanboy', 'fanboy/setup', 'hippocrash', 'hippocrash/table'];
const opt = { only: null, themes: ['dark', 'light'], widths: [1440, 375], jobs: 6, verbose: false, perGroup: 5, perPage: 60, states: null };
const args = process.argv.slice(2);
for (let i = 0; i < args.length; i++) {
  const a = args[i];
  const val = () => { if (i + 1 >= args.length) usage(); return args[++i]; };
  if (a === '--only') opt.only = val().split(',').filter(Boolean);
  else if (a === '--themes') opt.themes = val().split(',').filter((x) => ['dark', 'light'].includes(x));
  else if (a === '--widths') opt.widths = val().split(',').map(Number).filter((n) => n >= 320);
  else if (a === '--jobs') opt.jobs = Math.max(1, Number(val()) || 1);
  else if (a === '-v' || a === '--verbose') opt.verbose = true;
  else if (a === '--states') opt.states = path.resolve(val());
  else if (a === '-h' || a === '--help') usage(0);
  else usage();
}
function usage(code = 2) {
  console.error('usage: node tools/ui-clicks.mjs [--only <route>,…] [--themes dark,light] [--widths 1440,375] [--jobs n] [-v] [--states <folder>]');
  console.error('routes: ' + ROUTES.join(' '));
  process.exit(code);
}
const routes = opt.only ? opt.only.map((r) => r.replace(/^#?\/?/, '')) : ROUTES;
if (!routes.length || !opt.themes.length || !opt.widths.length) usage();
if (opt.states && !fs.existsSync(opt.states)) {
  console.error(`ui clicks: no states folder «${opt.states}»`);
  usage();
}
for (const r of routes) {
  if (!/^[a-z][a-z0-9_-]*(\/[A-Za-z0-9:._-]+)*$/.test(r) || !fs.existsSync(path.join(REPO, 'public', 'desks', r.split('/')[0], 'desk.js'))) {
    console.error(`ui clicks: no desk page «${r}»`);
    usage();
  }
}

// ------------------------------------------------------------------ playwright-core and a Chrome
function findPlaywright() {
  const tries = [process.env.USO_PLAYWRIGHT, 'playwright-core'];
  const npx = path.join(os.homedir(), '.npm', '_npx');
  try {
    for (const d of fs.readdirSync(npx)) tries.push(path.join(npx, d, 'node_modules', 'playwright-core'));
  } catch (e) { /* no npx cache */ }
  for (const t of tries.filter(Boolean)) {
    try { return require(t); } catch (e) { /* the next */ }
  }
  return null;
}
const pw = findPlaywright();
if (!pw || !pw.chromium) {
  console.log('ui clicks: playwright-core not found (USO_PLAYWRIGHT=<folder>, or `npx playwright-core --version` once) - not run');
  process.exit(3);
}
const chrome = [process.env.USO_CHROME, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '/usr/bin/google-chrome', '/usr/bin/chromium']
  .find((p) => p && fs.existsSync(p)) || (() => { try { const p = pw.chromium.executablePath(); return p && fs.existsSync(p) ? p : null; } catch (e) { return null; } })();
if (!chrome) {
  console.log('ui clicks: no Chrome found (USO_CHROME=<binary>) - not run');
  process.exit(3);
}

const { startHarness } = await import(path.join(REPO, 'tests', 'ui', 'harness.mjs'));

// ------------------------------------------------------------------ in the page
// Installed into every page: finds the candidates, gives each a key that survives the desk drawing itself anew (its
// place, its kind, its words without numbers, its rank among its likes), reads what is open.
const PAGE_HELPERS = () => {
  const desk = () => document.getElementById('sso-desk');
  const visible = (e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden'; };
  const words = (s) => String(s || '').toLowerCase().replace(/[^\p{L} ]+/gu, ' ').replace(/\s+/g, ' ').trim().slice(0, 40);
  function kindOf(e) {
    if (e.matches('details > summary')) return 'summary';
    if (e.matches('.unfolds')) return 'row';
    if (e.matches('.group-head')) return 'group';
    if (e.matches('button.card, button.stat[aria-pressed], button.light-tile[aria-pressed]')) return 'tile';
    if (e.matches('[aria-expanded]')) return 'expand';
    return null;
  }
  function label(e, kind) {
    if (kind === 'row') return words((e.querySelector('.row-name, td, th') || e).textContent);
    if (kind === 'group') return words((e.querySelector('.group-title, .group-name, strong, span') || e).textContent);
    if (kind === 'expand') return (e.id || e.className || e.tagName).toString().slice(0, 40);
    // a tile's words without its mark («Open», «Filter on» - there only while it is on): one key on and off
    // (wherever it stands: a number tile's leads its label, a card's ends its head line)
    const c = e.cloneNode(true);
    c.querySelectorAll('.tile-mark').forEach((m) => m.remove());
    return words(c.textContent);
  }
  function all() {
    const d = desk();
    const out = [];
    const ranks = new Map();
    d.querySelectorAll('details > summary, .unfolds, .group-head, button.card, button.stat[aria-pressed], button.light-tile[aria-pressed], [aria-expanded]').forEach((e) => {
      const kind = kindOf(e);
      if (!kind) return;
      // a control inside a row that unfolds is the row's own (its name, «Details»): the row stands for it
      if (kind === 'expand' && e.closest('.unfolds')) return;
      if (kind === 'expand' && e.closest('.group-head')) return;
      const place = e.closest('[data-place]');
      const base = `${kind}|${place ? place.dataset.place : ''}|${label(e, kind)}`;
      const n = (ranks.get(base) || 0) + 1;
      ranks.set(base, n);
      const section = e.closest('section, .section');
      const sectionPlace = section && section.querySelector('[data-place]');
      // a tile of the section switcher (Office.sections) is never capped: the row is the page's table of contents
      const v2 = kind === 'tile' && !!e.dataset.tile && !!e.parentElement && !!e.parentElement.parentElement
        && [...e.parentElement.parentElement.children].some((x) => x.matches('[data-sections-body]'));
      out.push({ e, kind, key: `${base}|${n}`, group: `${kind}|${sectionPlace ? sectionPlace.dataset.place : ''}`, v2 });
    });
    return out;
  }
  function stateOf(e, kind) {
    if (kind === 'summary') return e.parentElement.open ? 'open' : 'closed';
    if (kind === 'row') return e.classList.contains('open') || e.getAttribute('aria-expanded') === 'true'
      || !!e.querySelector(':scope [aria-expanded="true"]') ? 'open' : 'closed';
    if (kind === 'group') { const g = e.closest('.group'); return g && g.classList.contains('closed') ? 'closed' : 'open'; }
    if (kind === 'tile') return e.classList.contains('active') || e.getAttribute('aria-pressed') === 'true' ? 'on' : 'off';
    return e.getAttribute('aria-expanded') === 'true' ? 'open' : 'closed';
  }
  window.__uc = {
    list: () => all().filter((c) => visible(c.e) && !c.e.disabled && !c.e.closest('[disabled]'))
      .map(({ kind, key, group, v2 }) => ({ kind, key, group, v2 })),
    snap: () => Object.fromEntries(all().map((c) => [c.key, stateOf(c.e, c.kind)])),
    // mark the one to click (and where: a row's name, never its chips or buttons) - false when it isn't there
    mark(key) {
      document.querySelectorAll('[data-uc]').forEach((x) => x.removeAttribute('data-uc'));
      const c = all().find((x) => x.key === key);
      if (!c || !visible(c.e)) return false;      // not there, or hidden by an earlier click (a row of a group it closed)
      let t = c.e;
      if (c.kind === 'row') t = c.e.querySelector('.row-name') || c.e.querySelector('td, th') || c.e;
      if (c.kind === 'group') t = c.e.querySelector('.group-title, .group-name') || c.e;
      t.setAttribute('data-uc', '1');
      return true;
    },
    sibling(a, b) {          // two tiles of one choice: the same parent
      const list = all();
      const x = list.find((c) => c.key === a);
      const y = list.find((c) => c.key === b);
      return !!(x && y && x.kind === 'tile' && y.kind === 'tile' && x.e.parentElement === y.e.parentElement);
    },
    filtered(a, b) {         // b lies in the list tile a filters (data-filters): its rows, its note line
      const list = all();
      const x = list.find((c) => c.key === a);
      const y = list.find((c) => c.key === b);
      const box = x && x.kind === 'tile' && x.e.dataset.filters ? document.getElementById(x.e.dataset.filters) : null;
      return !!(box && y && box.contains(y.e));
    },
    // the note line of the list a tile filters: null (the tile filters nothing), else whether the list is there, the
    // line shows in it, and another tile filtering that list is on
    filterNote(key) {
      const c = all().find((x) => x.key === key);
      if (!c || c.kind !== 'tile' || !c.e.dataset.filters) return null;
      const id = c.e.dataset.filters;
      const box = document.getElementById(id);
      const note = !!box && [...box.querySelectorAll('.filter-note')].some((n) => !n.closest('[hidden]') && visible(n));
      const others = [...document.querySelectorAll('[data-filters]')].some((t) => t !== c.e && t.dataset.filters === id
        && (t.getAttribute('aria-pressed') === 'true' || t.classList.contains('active')));
      return { id, list: !!box, note, others };
    },
    // a tile of the section switcher (Office.sections: its row's parent holds [data-sections-body]): what the v2 rule
    // asks after its click - null for any other tile
    sections(key) {
      const c = all().find((x) => x.key === key);
      if (!c || c.kind !== 'tile' || !c.e.dataset.tile) return null;
      const grid = c.e.parentElement;
      const body = grid && grid.parentElement ? [...grid.parentElement.children].find((x) => x.matches('[data-sections-body]')) : null;
      if (!body) return null;
      const menu = document.getElementById('menu');
      const above = menu && /^(sticky|fixed)$/.test(getComputedStyle(menu).position) ? menu.getBoundingClientRect().bottom : 0;
      const inView = (e) => { const r = e.getBoundingClientRect(); return r.bottom > above + 1 && r.top < innerHeight - 1; };
      const name = (h) => words(h.textContent).slice(0, 30);
      const heads = [...body.querySelectorAll('.section-head')].filter(visible);
      const under = [...desk().querySelectorAll('.section-head')].filter((h) => visible(h) && (grid.compareDocumentPosition(h) & Node.DOCUMENT_POSITION_FOLLOWING));
      const tiles = [...grid.children].filter((x) => x.dataset.tile);
      const shows = [];
      tiles.forEach((x) => { if (x.dataset.shows && !shows.includes(x.dataset.shows)) shows.push(x.dataset.shows); });
      const mark = c.e.querySelector('.tile-mark');
      return {
        tile: c.e.dataset.tile, on: c.e.getAttribute('aria-pressed') === 'true', glow: c.e.classList.contains('tile-on'), mark: !!mark && visible(mark),
        shows: c.e.dataset.shows, active: body.dataset.active || '', drawn: (body.dataset.sections || '').split(' ').filter(Boolean), all: shows,
        glowing: tiles.filter((x) => x.classList.contains('tile-on')).length, heads: heads.length,
        headInView: heads.length === 1 && inView(heads[0]), othersInView: under.filter((h) => !heads.includes(h) && inView(h)).map(name),
      };
    },
    // number tiles that open something else (no aria-pressed): never clicked, counted as skipped
    openers: () => [...desk().querySelectorAll('button.stat:not([aria-pressed])')].filter((e) => visible(e)).length,
    within(a, b) {           // b lies inside a's own part (an unfolded row's details, a group's rows, a details' body)
      const list = all();
      const x = list.find((c) => c.key === a);
      const y = list.find((c) => c.key === b);
      if (!x || !y) return false;
      const host = x.kind === 'summary' ? x.e.parentElement : x.kind === 'group' ? (x.e.closest('.group') || x.e) : x.e;
      return host !== y.e && host.contains(y.e);
    },
    scroll() {
      const w = document.documentElement.clientWidth;
      const sw = document.documentElement.scrollWidth;
      if (sw <= w + 1) return null;
      let worst = null;
      document.querySelectorAll('#sso *').forEach((e) => {
        const r = e.getBoundingClientRect();
        if (r.width && r.right > w + 1 && (!worst || r.right > worst.r)) worst = { r: r.right, what: `${e.tagName.toLowerCase()}.${String(e.className).split(' ').join('.')}` };
      });
      return `${sw} px wide in ${w} px${worst ? ` (${worst.what}, right edge ${Math.round(worst.r)})` : ''}`;
    },
    busy: () => !!(window.Office && (Office.dialogOpen() || Office.menuOpen() || (Office.paletteOpen && Office.paletteOpen()))),
  };
};

// ------------------------------------------------------------------ one page
async function runPage(browser, harness, route, theme, width) {
  const t0 = Date.now();
  const res = { route, theme, width, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const fail = (what) => { if (res.fails.length < 40 && !res.fails.includes(what)) res.fails.push(what); };
  const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US', deviceScaleFactor: 1 });
  await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
  const page = await ctx.newPage();
  const errors = [];
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
  page.on('pageerror', (e) => {
    const at = (/\/(desks\/[^?]+|assets\/[^?]+)\?[^:]*:(\d+)/.exec(String(e.stack || '')) || []).slice(1).join(':');
    errors.push(`page error: ${String(e.message).slice(0, 160)}${at ? ` (${at})` : ''}`);
  });
  page.on('dialog', (d) => d.dismiss().catch(() => {}));
  try {
    await page.goto(`${harness.url}#/${route}`, { waitUntil: 'load' });
    await page.waitForFunction(() => window.Office && Office.current && document.querySelector('#sso-desk .section, #sso-desk section, #sso-desk .box'), null, { timeout: 15000 }).catch(() => {});
    await page.waitForTimeout(1200);
    await page.evaluate(PAGE_HELPERS);
    const wide = await page.evaluate(() => __uc.scroll());
    if (wide) fail(`horizontal scrolling after the first paint: ${wide}`);

    // the candidates, capped per section and kind
    const per = new Map();
    const list = [];
    const known = new Set();
    const pick = (found) => {
      const picked = [];
      for (const c of found) {
        if (known.has(c.key)) continue;
        known.add(c.key);
        const n = (per.get(c.group) || 0) + 1;
        per.set(c.group, n);
        if (!c.v2 && (n > opt.perGroup || list.length + picked.length >= opt.perPage)) { res.capped++; continue; }
        picked.push(c);
      }
      return picked;
    };
    const settle = async (ms) => { await page.waitForTimeout(ms); };
    // every key's state when last seen: what comes back into view (a tile's section shown again, a row unfolded
    // again) shows as it was left - the desk drew it anew, the user's choice stays
    const lastSeen = new Map();
    let shownBefore = new Set();
    const snap = async () => {
      const now = await page.evaluate(() => __uc.snap());
      for (const [k, v] of Object.entries(now)) {
        if (!shownBefore.has(k) && lastSeen.has(k) && lastSeen.get(k) !== v && clicked.has(k)) {
          fail(`${kindOf(k)} «${short(k)}» came back into view ${v}, was left ${lastSeen.get(k)}`);
        }
        lastSeen.set(k, v);
      }
      shownBefore = new Set(Object.keys(now));
      return now;
    };
    const clicked = new Set();
    const short = (key) => key.split('|').filter(Boolean).slice(0, 3).join(' · ');
    const kindOf = (key) => key.split('|')[0];
    let expected = null;      // the whole page's folding as the clicks left it
    const dropped = new Set(); // no toggle after all (a dialog, a menu, another page) or broken: not clicked again

    async function clickOne(c, round) {
      if (dropped.has(c.key)) return;
      const before = await snap();
      if (!(c.key in before)) { if (round === 2) res.hidden++; return; }     // hidden by another's click (a tile's section)
      if (!(await page.evaluate((k) => __uc.mark(k), c.key))) return;
      const hash = await page.evaluate(() => location.hash);
      try {
        await page.click('[data-uc]', { timeout: 3000 });
      } catch (e) {
        fail(`${c.kind} «${short(c.key)}»: could not be clicked (${String(e.message).split('\n')[0].slice(0, 80)})`);
        dropped.add(c.key);
        return;
      }
      await settle(250);
      // a dialog, a menu or another page: no toggle - put back, skipped
      const away = await page.evaluate((h) => location.hash.split('/')[1] !== h.split('/')[1], hash);
      if (await page.evaluate(() => __uc.busy()) || away) {
        await page.keyboard.press('Escape');
        await page.evaluate(() => { if (Office.dialogOpen() && Office.closeDialog) Office.closeDialog(); });
        if (away) { await page.evaluate((h) => { location.hash = h; }, hash); await settle(800); }
        await settle(200);
        dropped.add(c.key);
        res.skipped++;
        return;
      }
      const after = await snap();
      clicked.add(c.key);
      if (process.env.UC_DEBUG) console.log(`    [${route} ${theme} ${width}] round ${round} ${short(c.key)}: ${before[c.key]} → ${after[c.key]}`);
      if (round === 1) res.tested++;
      if (!(c.key in after)) {
        fail(`${c.kind} «${short(c.key)}»: gone after its click`);
        dropped.add(c.key);
        expected = after;
        return;
      }
      if (after[c.key] === before[c.key]) fail(`${c.kind} «${short(c.key)}» (${before[c.key]}): a click didn't change it - it stays ${after[c.key]}`);
      for (const k of Object.keys(after)) {
        if (k === c.key || !(k in before) || after[k] === before[k]) continue;
        // tiles are one choice: another one goes off when this one goes on
        if (c.kind === 'tile' && kindOf(k) === 'tile' && after[c.key] === 'on' && after[k] === 'off') continue;
        if (await page.evaluate(([a, b]) => __uc.sibling(a, b) || __uc.within(a, b) || __uc.filtered(a, b), [c.key, k])) continue;
        fail(`${c.kind} «${short(c.key)}»: its click changed ${kindOf(k)} «${short(k)}» too (${before[k]} → ${after[k]})`);
      }
      await noteCheck(c, after[c.key], 'its click');
      await sectionsCheck(c, 'its click', true);
      // the desk draws itself anew right after (as at every answer of the agent, which brings the messenger's word)
      await page.evaluate(() => Office.setAgent({ ...Office.agent }));
      await settle(80);
      const redrawn = await snap();
      if (c.key in redrawn) { await noteCheck(c, redrawn[c.key], 'the desk drew itself anew'); await sectionsCheck(c, 'the desk drew itself anew', false); }
      for (const [k, v] of Object.entries(after)) {
        if (!(k in redrawn) || redrawn[k] === v) continue;
        fail(k === c.key ? `${c.kind} «${short(c.key)}» (${v} by the click): ${redrawn[k]} again once the desk drew itself anew`
          : `${c.kind} «${short(c.key)}»: after its click the desk drew itself anew and ${kindOf(k)} «${short(k)}» went ${v} → ${redrawn[k]}`);
      }
      expected = redrawn;
    }
    // a tile that filters a list (data-filters): on → the list's note line shows, off → it is gone
    async function noteCheck(c, state, when) {
      if (c.kind !== 'tile') return;
      const n = await page.evaluate((k) => __uc.filterNote(k), c.key);
      if (!n) return;
      if (!n.list) fail(`tile «${short(c.key)}» filters #${n.id}, which isn't on the page (${when})`);
      else if (state === 'on' && !n.note) fail(`tile «${short(c.key)}» is on: no note line (.filter-note) in #${n.id} (${when})`);
      else if (state === 'off' && n.note && !n.others) fail(`tile «${short(c.key)}» is off: the note line in #${n.id} is still there (${when})`);
    }
    // a tile of the section switcher (tiles v2): on - it glows with its mark, its section alone under the row and in the
    // window (view: after the click's move); off - nothing glows, every section of the row in its order
    async function sectionsCheck(c, when, view) {
      if (c.kind !== 'tile') return;
      const v = await page.evaluate((k) => __uc.sections(k), c.key);
      if (!v) return;
      res.sections = (res.sections || 0) + (view ? 1 : 0);
      const at = `tile «${short(c.key)}» (${when})`;
      if (v.on) {
        if (!v.glow || !v.mark) fail(`${at}: on, but ${!v.glow ? 'no .tile-on' : ''}${!v.glow && !v.mark ? ' and ' : ''}${!v.mark ? 'no visible .tile-mark' : ''}`);
        if (v.glowing !== 1) fail(`${at}: ${v.glowing} tiles glow, one should`);
        if (v.active !== v.tile) fail(`${at}: on, but the body says «${v.active || 'nothing'}» is active`);
        if (v.drawn.join(' ') !== v.shows) fail(`${at}: the body holds «${v.drawn.join(' ') || 'nothing'}» - its section «${v.shows}» alone should stand there`);
        if (v.heads !== 1) fail(`${at}: ${v.heads} section heads in the body - one (its section's)`);
        if (view && v.heads === 1 && !v.headInView) fail(`${at}: its section's head isn't in the window after the click`);
        if (view && v.othersInView.length) fail(`${at}: other section heads under the row in the window too: ${v.othersInView.join(' / ')}`);
      } else {
        if (v.glow || v.mark || v.glowing) fail(`${at}: off, but ${v.glowing || 1} tile(s) still glow or carry the mark`);
        if (v.active) fail(`${at}: off, but the body says ${v.active} is active`);
        if (v.drawn.join(' ') !== v.all.join(' ')) fail(`${at}: nothing active - the body holds «${v.drawn.join(' ')}», the row's tiles show «${v.all.join(' ')}» (a section that draws nothing?)`);
      }
    }
    async function afterRound(round) {
      if (!expected) return;
      await settle(1500);
      const later = await snap();
      for (const [k, v] of Object.entries(expected)) {
        if (k in later && later[k] !== v) fail(`round ${round}: ${kindOf(k)} «${short(k)}» was ${v}, 1.5 s later ${later[k]}`);
      }
      // what the desk does on its own: the messenger's word (every answer of the agent brings it) and the minute's poll
      await page.evaluate(() => { Office.setAgent({ ...Office.agent }); if (Office.current && Office.current.poll) Office.current.poll(); });
      await settle(900);
      const anew = await snap();
      for (const [k, v] of Object.entries(expected)) {
        if (k in anew && anew[k] !== v) fail(`round ${round}: ${kindOf(k)} «${short(k)}» was ${v}, ${anew[k]} after the desk drew itself anew`);
      }
      expected = anew;
      const w = await page.evaluate(() => __uc.scroll());
      if (w) fail(`horizontal scrolling after round ${round} of clicks: ${w}`);
    }

    // round 1: each opened or closed - then what that showed (a row's details, a group's rows) the same way; tiles last
    // (a tile shows another section in place of this one)
    res.skipped += await page.evaluate(() => __uc.openers());
    const first = pick(await page.evaluate(() => __uc.list()));
    const tiles = first.filter((c) => c.kind === 'tile');
    const plain = first.filter((c) => c.kind !== 'tile');
    for (const c of plain) await clickOne(c, 1);
    const more = pick(await page.evaluate(() => __uc.list()));
    const inner = more.filter((x) => x.kind !== 'tile');
    for (const c of inner) await clickOne(c, 1);
    tiles.push(...more.filter((x) => x.kind === 'tile'));
    await afterRound(1);
    for (const c of tiles) await clickOne(c, 1);
    if (tiles.length) await afterRound(1);
    // round 2: back again - the tiles first (this section again), then the inner ones, then the rest
    for (const c of [...tiles].reverse()) await clickOne(c, 2);
    if (tiles.length) await afterRound(2);
    for (const c of [...plain, ...inner].reverse()) await clickOne(c, 2);
    await afterRound(2);
  } catch (e) {
    fail(`the run broke off: ${String(e.message).split('\n')[0].slice(0, 160)}`);
  }
  // a log dialog (status line + a long log) fits the window at every text size: title and «Close» in sight
  // (1.55.0 pushed «Close» below a short window - 2026-10-10); once per theme and width, on one page
  if (route === 'jack') {
    try {
      await page.setViewportSize({ width, height: 650 });
      for (const size of ['', 'medium', 'large']) {
        const r = await page.evaluate((size) => {
          const root = document.getElementById('sso');
          if (size) root.dataset.size = size; else delete root.dataset.size;
          const box = document.createElement('div');
          const st = document.createElement('p');
          st.textContent = 'status line';
          const pre = document.createElement('pre');
          pre.className = 'code';
          pre.textContent = Array.from({ length: 400 }, (_, i) => 'line ' + i).join('\n');
          box.append(st, pre);
          const d = Office.dialog({ title: 'log', body: box, wide: 'log' });
          const a = document.getElementById('sso-dialog').getBoundingClientRect();
          const f = document.getElementById('sso-dialog-foot').getBoundingClientRect();
          d.close();
          delete root.dataset.size;
          return { top: a.top, bottom: f.bottom, vh: innerHeight };
        }, size);
        if (r.top < 0 || r.bottom > r.vh + 1) fail(`log dialog cut at text size ${size || 'small'} (top ${Math.round(r.top)}, buttons end ${Math.round(r.bottom)} of ${r.vh})`);
      }
    } catch (e) {
      fail(`log dialog check: ${String(e.message).split('\n')[0].slice(0, 120)}`);
    }
  }
  for (const e of [...new Set(errors)].slice(0, 5)) fail(`console: ${e}`);
  await ctx.close().catch(() => {});
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ all of them
const started = Date.now();
const harness = await startHarness(opt.states ? { states: opt.states } : {});
const browser = await pw.chromium.launch({ headless: true, executablePath: chrome, args: ['--no-first-run', '--no-default-browser-check'] });
const jobs = [];
for (const route of routes) for (const theme of opt.themes) for (const width of opt.widths) jobs.push({ route, theme, width });
const results = [];
let next = 0;
await Promise.all(Array.from({ length: Math.min(opt.jobs, jobs.length) }, async () => {
  while (next < jobs.length) {
    const j = jobs[next++];
    const r = await runPage(browser, harness, j.route, j.theme, j.width);
    results.push(r);
    if (opt.verbose) console.log(`  ${r.fails.length ? 'FAIL' : 'ok  '} ${j.route} ${j.theme} ${j.width} (${(r.ms / 1000).toFixed(1)} s)`);
  }
}));
// ------------------------------------------------------------------ Ms. Dustdevil's treemap (2026-11-06: one treemap to click into)
// «Storage»: the shares at the top, what a scanned share holds drawn inside its cell; a click on a share goes inside, on a folder
// deeper; the breadcrumb, Escape and the X come back up; a share without a map scans first (the wake question for one on the
// array, the wave in its cell, it opens when the scan ends and nothing else was clicked); «Scan all…» asks once and queues;
// no horizontal scrolling and no jumping page at phone width either, by finger a tap shows and the next one goes in.
/**
 * Jack Streamer's «Check the structure…» (agent/desks/jack-structure.php): the list drawn, grouped by kind with kinds as labels;
 * who didn't answer; the clean sentence; a check at work (the wave, the button off) and its end coming by the one timer; the
 * click sends exactly one structure_start. At 1440 and 375 px.
 */
async function jackStructure(browser) {
  const res = { route: 'jack structure', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => { if (res.fails.length < 40 && !res.fails.includes(what)) res.fails.push(what); };
  const h = await startHarness({});
  const file = (name) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', `${name}.json`), 'utf8'));
  const stub = file('jack');
  const part = file('jack-structure');
  const clean = { ...stub.structure, found: 0, unmapped: 0, servers_failed: 0 };
  const cleanPart = { ...part, result: { ...part.result, found: 0, unmapped: 0, servers: [{ name: 'Emby', films: 8, series: 3, items: 11, unmapped: 0, found: 0, findings: [] }] } };
  const box = '#sso-desk .jo-structure';
  for (const width of [1440, 375]) {
    const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e.message).slice(0, 160)));
    // the stub has a real run going (the check goes beside it: his part doesn't carry the check's end); at phone width none
    const jack = width === 1440 ? stub : { ...stub, jobs: { embycache: { ...stub.jobs.embycache, running: false }, gather: stub.jobs.gather }, night: { ...stub.night, now: null } };
    try {
      h.setState('jack', jack);
      h.setState('jack-structure', part);
      await page.goto(`${h.url}#/jack/shares`, { waitUntil: 'load' });
      await page.waitForSelector(`${box} .chip`, { timeout: 8000 });
      const list = await page.evaluate((sel) => {
        const b = document.querySelector(sel);
        return { rows: [...b.querySelectorAll('.row')].map((r) => [r.querySelector('.chip').textContent, r.querySelector('.chip').title !== '', r.querySelector('.row-name').textContent, r.querySelector('.jo-structure-path').textContent]),
          text: b.textContent, wide: document.documentElement.scrollWidth > innerWidth };
      }, box);
      res.tested++;
      const kinds = list.rows.map((r) => r[0]);
      if (kinds.join('|') !== "Film in the library's root|Several films in one folder|Series without a folder") fail(`${width}: the kinds as labels, in their order: ${JSON.stringify(kinds)}`);
      if (!list.rows.every((r) => r[1])) fail(`${width}: a label without its own title`);
      if (list.rows[1][2] !== 'Ferien am See · Velotour am Rhein' || !list.rows[1][3].includes('/mnt/user/media/Familienfilme/Ferien am See (2019)')) fail(`${width}: title and path of a row: ${JSON.stringify(list.rows[1])}`);
      if (!list.rows[0][3].startsWith('Emby · ')) fail(`${width}: several servers, the row doesn't name its own: ${list.rows[0][3]}`);
      if (!list.text.includes('8 films and 3 series checked at') || !list.text.includes('3 items not in the expected pattern')) fail(`${width}: the sentence: ${list.text.slice(0, 160)}`);
      if (!list.text.includes('Plex not checked: ')) fail(`${width}: the server without an answer isn't named`);
      if (!list.text.includes('2 items lie where no folder mapping reaches')) fail(`${width}: what couldn't be judged isn't said`);
      if (list.wide) fail(`${width}: the page scrolls sideways`);
      if (await page.locator(`${box} a`).count()) fail(`${width}: a path is linked to something`);

      // the click: a dialog, then the action exactly once; the check at work: the wave, the button off
      h.setPost('jack.structure_start', () => ({ state: { ...jack, structure: { ...jack.structure, running: true } } }));
      h.setState('jack', { ...jack, structure: { ...jack.structure, running: true } });
      const before = h.posts.filter((x) => x.action === 'jack.structure_start').length;
      const check = page.getByRole('button', { name: 'Check the structure…' });
      await check.click();
      await page.waitForSelector('#sso-dialog-foot .btn', { timeout: 4000 });
      if (h.posts.filter((x) => x.action === 'jack.structure_start').length !== before) fail(`${width}: the check started before the dialog's button`);
      await page.locator('#sso-dialog-foot .btn', { hasText: 'Check' }).click();
      await page.waitForSelector(`${box} .spin`, { timeout: 4000 });
      res.tested++;
      if (h.posts.filter((x) => x.action === 'jack.structure_start').length !== before + 1) fail(`${width}: not exactly one structure_start`);
      if (!(await page.locator(`${box}`).textContent()).includes("I'm asking the media servers")) fail(`${width}: at work without saying so`);
      if (!(await check.isDisabled())) fail(`${width}: the button stays on while a check goes`);

      // its end: his state says so, the one timer picks it up and the list follows — the clean sentence, no list
      h.setState('jack', { ...jack, structure: { ...clean, time: jack.structure.time + 300 } });
      h.setState('jack-structure', { ...cleanPart, result: { ...cleanPart.result, time: jack.structure.time + 300 } });
      await page.waitForFunction((sel) => { const b = document.querySelector(sel); return b && !b.querySelector('.spin') && b.textContent.includes('everything in its place'); }, box, { timeout: 15000 });
      res.tested++;
      const end = await page.evaluate((sel) => ({ rows: document.querySelectorAll(`${sel} .row`).length, text: document.querySelector(sel).textContent }), box);
      if (end.rows) fail(`${width}: rows in a clean result`);
      if (!end.text.includes('8 films and 3 series checked at')) fail(`${width}: the clean sentence: ${end.text}`);
      if (await check.isDisabled()) fail(`${width}: the button stays off after the check`);
    } catch (e) {
      fail(`${width}: broke off: ${String(e.message).split('\n').slice(0, 3).join(' ').slice(0, 240)}`);
    }
    errors.forEach((e) => fail(`${width}: page error: ${e}`));
    await ctx.close();
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

/**
 * Jack Streamer's «Remove gdb from the flash» (round 11, a bug on a real server: the files went, the line stayed until a
 * reload): with the switch off and gdb's packages on the flash the line and its button are there; the click asks first
 * (a dialog, nothing sent), its «Remove» sends exactly one jack.gdb_remove; the agent's answer (nothing of ours on the flash) takes the line away without a reload and says
 * it is done; a refusal (jack_gdb_on) keeps the line and says why. The page's own look (show first, then look) before the
 * click, as on a real server. At 1440 and 375 px.
 */
async function jackGdbFlash(browser) {
  const res = { route: 'jack gdb flash', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => { if (res.fails.length < 40 && !res.fails.includes(what)) res.fails.push(what); };
  const h = await startHarness({});
  const stub = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'jack.json'), 'utf8'));
  const gdb = (bytes) => ({ state: 'off', flash: bytes > 0, flash_bytes: bytes, bytes: 30864588, gdb: '18.1' });
  const withGdb = (bytes) => ({ ...stub, jobs: { embycache: { ...stub.jobs.embycache, running: false }, gather: stub.jobs.gather }, night: { ...stub.night, now: null },
    settings: { ...stub.settings, live: true, live_wait: 2, live_switch: false },
    live: { on: true, wait: 2, switch: false, running: false, entries: [], gdb_status: gdb(bytes) } });
  const line = '#sso-desk .jo-gdb-flash';
  for (const width of [1440, 375]) {
    const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e.message).slice(0, 160)));
    try {
      h.setState('jack', withGdb(30864588));
      await page.goto(`${h.url}#/jack/setup/more`, { waitUntil: 'load' });
      await page.waitForSelector(`${line} .btn`, { state: 'visible', timeout: 8000 });
      res.tested++;
      if (!(await page.locator(line).textContent()).includes('stay on the flash')) fail(`${width}: the line doesn't say the packages stay on the flash`);
      // refused (switched on elsewhere meanwhile): the line stays, the reason is said
      h.setPost('jack.gdb_remove', () => ({ ok: false, error: { key: 'jack_gdb_on' } }));
      // review 2026-12-06: the button asks first (a delete on the flash); nothing is sent before the dialog's own button
      const asked = h.posts.filter((x) => x.action === 'jack.gdb_remove').length;
      await page.locator(`${line} .btn`).click();
      await page.waitForSelector('#sso-dialog-foot .btn', { state: 'visible', timeout: 4000 }).catch(() => fail(`${width}: the button doesn't ask first`));
      if (h.posts.filter((x) => x.action === 'jack.gdb_remove').length !== asked) fail(`${width}: sent before the dialog was confirmed`);
      await page.locator('#sso-dialog-foot .btn', { hasText: 'Remove gdb from the flash' }).click();
      await page.waitForFunction(() => document.body.textContent.includes('switch it off and save first'), null, { timeout: 4000 }).catch(() => fail(`${width}: a refusal isn't said`));
      res.tested++;
      if (!(await page.locator(`${line} .btn`).isVisible())) fail(`${width}: refused, but the button went`);
      // done: the agent's state has nothing of ours on the flash — the line goes at once, no reload, and it says so
      h.setState('jack', withGdb(0));
      h.setPost('jack.gdb_remove', () => ({ state: withGdb(0) }));
      const before = h.posts.filter((x) => x.action === 'jack.gdb_remove').length;
      await page.locator(`${line} .btn`).click();
      await page.locator('#sso-dialog-foot .btn', { hasText: 'Remove gdb from the flash' }).click();
      await page.waitForFunction((sel) => ![...document.querySelectorAll(`${sel} .btn`)].some((n) => n.offsetParent !== null), line, { timeout: 4000 })
        .catch(() => fail(`${width}: removed, but the button stays until a reload`));
      res.tested++;
      if (h.posts.filter((x) => x.action === 'jack.gdb_remove').length !== before + 1) fail(`${width}: not exactly one gdb_remove`);
      const after = await page.locator(line).allTextContents();
      if (after.length !== 1 || after[0] !== 'gdb is removed from the flash.') fail(`${width}: done, but its line doesn't say so in place: ${JSON.stringify(after)}`);
      if (after.join(' ').includes('stay on the flash')) fail(`${width}: removed, but the line still says the packages stay on the flash`);
    } catch (e) {
      fail(`${width}: broke off: ${String(e.message).split('\n').slice(0, 3).join(' ').slice(0, 240)}`);
    }
    errors.forEach((e) => fail(`${width}: page error: ${e}`));
    await ctx.close();
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

async function cleanupMap(browser) {
  const res = { route: 'cleanup map', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => { if (res.fails.length < 40 && !res.fails.includes(what)) res.fails.push(what); };
  const h = await startHarness({});
  const stateFile = (name) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', `${name}.json`), 'utf8'));
  const space = stateFile('cleanup-space');
  const series = space.shares.find((s) => s.name === 'series');
  const domains = space.shares.find((s) => s.name === 'domains');
  const system = space.shares.find((s) => s.name === 'system');
  // the agent's answer: what was asked for runs. mapsAlso(): a scan ended — its map there, nothing running
  const scanStub = () => h.setPost('cleanup.where_map', (body) => {
    const st = stateFile('cleanup-where-map');
    st.running = body.paths.slice(0, 1);
    st.queue = body.paths.slice(1);
    h.setState('cleanup-where-map', st);
    return { map: st };
  });
  const scanEnded = (name, measure) => {
    const st = stateFile('cleanup-where-map');
    st.maps[name] = { path: measure, at: 1793540900, took: 3, nodes: 505, bytes: 1000, partial: false };
    h.setState('cleanup-where-map', st);
    const tree = stateFile('cleanup-where-map-films');
    h.setState(`cleanup-where-map-${name}`, { ...tree, share: name, path: measure, at: 1793540900, took: 3, tree: { ...tree.tree, n: name } });
  };
  const scanReset = () => { for (const n of ['cleanup-where-map', 'cleanup-where-map-domains', 'cleanup-where-map-system']) h.setState(n, undefined); };
  const open = async (ctx) => {
    const page = await ctx.newPage();
    await page.goto(`${h.url}#/cleanup/where/space`, { waitUntil: 'load' });
    await page.waitForSelector('.cl-map-top .cl-map-cell', { timeout: 8000 });
    return page;
  };
  const cellOf = (page, name) => page.locator(`.cl-map-cell[data-share="${name}"]`);
  const crumbsOf = (page) => page.locator('.cl-map-crumbs > *:not(.cl-map-sep)').count();
  const pos = { position: { x: 8, y: 8 } };           // on the cell's own head, never on what it holds
  scanStub();
  for (const width of [1440, 375]) {
    const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
    const errors = [];
    const page = await open(ctx);
    page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });
    try {
      const crumbs = () => crumbsOf(page);
      const cell = (n) => cellOf(page, n);
      const noScroll = async (when) => {
        if (await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)) fail(`${width} px: horizontal scrolling ${when}`);
      };
      // a redraw never makes the page jump: the panel stays where it is on screen
      const steady = async (when, change) => {
        await page.evaluate(() => { const p = document.querySelector('.cl-map'); window.scrollBy(0, p.getBoundingClientRect().top - 120); });
        const top = () => page.evaluate(() => document.querySelector('.cl-map').getBoundingClientRect().top);
        const was = await top();
        await change();
        const now = await top();
        if (Math.abs(now - was) > 1.5) fail(`${width} px: the page jumped ${when} (${was} → ${now})`);
      };
      // something running in a line: the wave and the words at the line's size, never a chip
      const runningInLine = async (line, where) => {
        const wrong = await page.evaluate((sel) => {        // in one go: the poll may draw the line anew at any moment
          const box = document.querySelector(sel);
          if (box.querySelector('.chip.running')) return 'a chip';
          const r = box.querySelector('.cl-space-running');
          const wave = r && r.querySelector('.spin');
          if (!wave || !(wave.getBoundingClientRect().width > 0)) return 'no wave';
          if (!r.textContent.trim()) return 'no words';
          return getComputedStyle(r).fontSize === getComputedStyle(r.parentElement).fontSize ? '' : `${getComputedStyle(r).fontSize} in a line of ${getComputedStyle(r.parentElement).fontSize}`;
        }, line);
        if (wrong) fail(`${width} px: the running state ${where}: ${wrong}`);
      };
      // ---- the top: the shares, what a scanned one holds inside its cell, the bar
      await page.waitForSelector('.cl-map-cell[data-share="films"] .cl-map-in', { timeout: 5000 }).catch(() => fail(`${width} px: a scanned share's content is not drawn inside its cell`));
      if (await page.locator('.cl-map-cell[data-share="series"] .cl-map-in').count()) fail(`${width} px: a share without a map has content`);
      if (await page.locator('.cl-map-crumbs').count()) fail(`${width} px: a breadcrumb at the top`);
      if ((await page.locator('.cl-map-all').textContent()) !== 'Scan all…') fail(`${width} px: the bar's button says «${await page.locator('.cl-map-all').textContent()}»`);
      if (!(await page.locator('.cl-map-hint').textContent()).includes('scans it')) fail(`${width} px: the hint does not say the first click scans`);
      if (!(await cell('films').locator('.cl-space-tmrect').evaluate((e) => getComputedStyle(e).fill !== 'none'))) fail(`${width} px: the share's own fill is gone`);
      if (await page.locator('.cl-map-legend').count()) fail(`${width} px: the kinds' legend at the top`);
      if (!(await page.locator('.cl-space-unmeasured').count())) fail(`${width} px: the unmeasured line is gone`);
      await noScroll('at the top');
      const topBox = await page.locator('.cl-map-svg').getAttribute('viewBox');
      if (topBox !== (width > 640 ? '0 0 1000 360' : '0 0 400 400')) fail(`${width} px: the stage's viewBox is ${topBox}`);
      res.tested++;
      // ---- the relief: the switch in the bar; on: over files alone, the pointer through it; off: none, through a redraw and a reload
      const reliefSwitch = page.locator('.cl-map-head .cl-map-reliefseg button');
      const reliefs = () => page.locator('.cl-map-svg .cl-map-relief').count();
      const reliefOn = () => reliefSwitch.getAttribute('aria-pressed');
      const reliefRight = async (where) => {
        if ((await reliefSwitch.count()) !== 1) fail(`${width} px: no relief switch in the bar ${where}`);
        if ((await reliefOn()) !== 'true' || !(await reliefs())) fail(`${width} px: the relief is not on ${where} (${await reliefOn()}, ${await reliefs()})`);
        const wrong = await page.evaluate(() => {
          const bad = [];
          const stops = [...document.querySelectorAll('.cl-map-svg linearGradient stop')].map((x) => Number(getComputedStyle(x).stopOpacity));
          if (stops.length !== 4 || Math.max(...stops) > 0.181 || stops[1] !== 0 || stops[2] !== 0) bad.push(`the gradient's stops ${stops}`);
          for (const o of document.querySelectorAll('.cl-map-svg .cl-map-relief')) {
            const own = o.previousElementSibling;
            if (!own || !own.matches('.cl-map-rect') || own.matches('.cl-map-dir, .cl-map-dir2, .cl-map-restbox')) { bad.push(`over ${own ? own.getAttribute('class') : 'nothing'}`); continue; }
            if (['x', 'y', 'width', 'height'].some((k) => o.getAttribute(k) !== own.getAttribute(k))) bad.push('not on its file');
            if (Number(o.getAttribute('width')) < 4 || Number(o.getAttribute('height')) < 4) bad.push('on a rectangle under 4 units');
            if (getComputedStyle(o).pointerEvents !== 'none') bad.push('in the pointer\'s way');
          }
          return bad.slice(0, 3).join('; ');
        });
        if (wrong) fail(`${width} px: the relief ${where}: ${wrong}`);
      };
      const reliefOff = async (where) => {
        if ((await reliefOn()) !== 'false' || (await reliefs())) fail(`${width} px: the relief is not off ${where} (${await reliefOn()}, ${await reliefs()})`);
      };
      // ---- the colour's switch at the top too: what the shares hold takes it, the shares keep their own colour
      const topColour = page.locator('.cl-map-head .cl-map-seg button');
      if ((await topColour.count()) !== 2) fail(`${width} px: no colour switch in the bar at the top`);
      if (!(await page.locator('.cl-map-tools .cl-map-seg + .cl-map-reliefseg').count())) fail(`${width} px: at the top the relief switch is not beside the colour's`);
      await steady('switching the colour at the top', () => topColour.nth(1).click());
      if ((await topColour.nth(1).getAttribute('aria-pressed')) !== 'true') fail(`${width} px: «by age» not pressed at the top`);
      if (!(await page.locator('.cl-map-top .cl-map-in.cl-map-t-new, .cl-map-top .cl-map-in.cl-map-t-mid, .cl-map-top .cl-map-in.cl-map-t-old').count())) fail(`${width} px: at the top nothing is coloured by age`);
      if (await page.locator('.cl-map-legend').count()) fail(`${width} px: the colour's switch changed the top's own legend`);
      await noScroll('with both switches at the top');
      await topColour.nth(0).click();
      await reliefRight('at the top');
      if ((await reliefSwitch.textContent()) !== 'Relief' || !(await reliefSwitch.getAttribute('title'))) fail(`${width} px: the relief switch says «${await reliefSwitch.textContent()}», its title «${await reliefSwitch.getAttribute('title')}»`);
      await steady('switching the relief', () => reliefSwitch.click());
      await reliefOff('after its switch');
      await page.reload({ waitUntil: 'load' });
      await page.waitForSelector('.cl-map-cell[data-share="films"] .cl-map-in', { timeout: 8000 });
      await reliefOff('after a reload');
      await reliefSwitch.click();
      await reliefRight('switched on again');
      await noScroll('with the relief switch');
      res.tested++;
      // ---- the line: the pointed-at share's numbers; pointing at what a cell holds names it, path from the share's root
      if (width > 640) {
        await cell('series').hover(pos);
        if (!(await page.locator('.cl-space-tminfo').textContent()).startsWith('series')) fail('hovering a share: its numbers not in the line');
        await cell('films').locator('.cl-map-in').first().hover({ force: true });
        const said = await page.locator('.cl-map-infoline').textContent();
        if (!said.startsWith('films') || !(await page.locator('.cl-map-infoline .cl-map-path').textContent()).startsWith('/')) fail(`pointing inside a share's cell: the line says «${said}»`);
      }
      res.tested++;
      // ---- a click on a share goes inside: the breadcrumb, the kinds' legend, the X
      await steady('going into a share', () => cell('films').click(pos));
      await page.waitForSelector('.cl-map-crumbs', { timeout: 5000 });
      if (await page.locator('.cl-map-top').count()) fail(`${width} px: still the top after a click on a share`);
      const before = await crumbs();
      if (before !== 2 || !(await page.locator('.cl-map-crumbs').textContent()).startsWith('Shares')) fail(`${width} px: the breadcrumb is «${await page.locator('.cl-map-crumbs').textContent()}»`);
      if (!(await page.locator('.cl-map-legend').count())) fail(`${width} px: no kinds' legend inside a share`);
      if (await page.locator('.cl-map-all').count()) fail(`${width} px: «Scan all…» inside a share`);
      const inBox = await page.locator('.cl-map-svg').getAttribute('viewBox');
      if (inBox !== (width > 640 ? '0 0 1000 480' : '0 0 400 400')) fail(`${width} px: the stage inside a share has the viewBox ${inBox}`);
      if (!(await page.locator('.cl-map-close').getAttribute('aria-label'))) fail(`${width} px: the X has no label`);
      if (!(await page.getByRole('button', { name: 'Scan again…' }).count())) fail(`${width} px: no «Scan again…» inside a share`);
      await noScroll('inside a share');
      // a click on a share that has its map fetches nothing again (they came when the section opened)
      res.tested++;
      // ---- the relief inside: the switch beside the colour's, the legend's swatches lit like the files, a rest's never
      await reliefRight('inside a share');
      if (!(await page.locator('.cl-map-tools .cl-map-seg + .cl-map-reliefseg').count())) fail(`${width} px: the relief switch is not beside the colour's`);
      const lit = () => page.locator('.cl-map-legend .cl-map-relief').count();
      if ((await lit()) !== 9) fail(`${width} px: ${await lit()} of the legend's nine kinds have the relief`);
      if (await page.locator('.cl-map-legend .cl-map-restbox + .cl-map-relief').count()) fail(`${width} px: the legend's rest has the relief`);
      if (await page.evaluate(() => getComputedStyle(document.querySelector('.cl-map-svg .cl-map-relief')).fill === 'none')) fail(`${width} px: the overlay has no fill`);
      await reliefSwitch.click();
      await reliefOff('inside a share');
      if (await lit()) fail(`${width} px: the legend keeps the relief while it is off`);
      await page.locator('.cl-map-seg button').nth(1).click();       // another redraw: the colour's switch
      await reliefOff('after the colour\'s switch');
      await page.locator('.cl-map-seg button').nth(0).click();
      await reliefSwitch.click();
      await reliefRight('inside, on again');
      res.tested++;
      if (width > 640) {
        await page.locator('.cl-map-cell').first().hover(pos);
        const said = await page.locator('.cl-map-info').textContent();
        if (!said.includes('/') || !/[KMGT]B|B\b/.test(said)) fail(`hover box says «${said}»`);
      }
      // a rest never reads as an empty area: hatched at both levels and in the legend, its rectangle says how many and how much
      const hatched = (loc) => loc.first().evaluate((e) => getComputedStyle(e).fill.includes('url('));
      const rest = page.locator('.cl-map-cell[aria-label*="… 6 folders and 214 files"]');
      if (!(await hatched(rest.locator('.cl-map-restbox')))) fail(`${width} px: the rest's rectangle is not hatched`);
      if (!(await hatched(page.locator('.cl-map-in.cl-map-restbox')))) fail(`${width} px: a rest inside a folder is not hatched`);
      if (!(await hatched(page.locator('.cl-map-legend .cl-map-restbox')))) fail(`${width} px: the legend's rest is not hatched`);
      if (await page.evaluate(() => [...document.querySelectorAll('.cl-map pattern line')].some((l) => getComputedStyle(l).stroke === 'none'))) fail(`${width} px: the hatching has no lines`);
      const words = await rest.locator('text').allTextContents();
      if (!words[0].startsWith('… 6 folders') || !words.join(' ').includes('214 files') || words.join(' ').includes('…', 1) || !words.join(' ').includes('96 GB') || words.join(' ').includes('≈ ')) fail(`${width} px: the rest says «${words.join(' | ')}»`);
      if (width > 640) {
        await rest.hover();
        const said = await page.locator('.cl-map-info').textContent();
        if (!said.includes('… 6 folders and 214 files') || said.includes('≈') || !said.includes('in Share films') || !/\d+ GB/.test(said)) fail(`the hover box of a rest says «${said}»`);
        // a rest without `d` (a map of an older walker, and the stub's inner ones): in files alone
        await page.locator('.cl-map-in.cl-map-restbox').first().hover({ force: true });
        const inner = await page.locator('.cl-map-info .cl-map-path').textContent();
        if (!/… \d+ files?$/.test(inner)) fail(`the hover box of a rest without folders counted says «${inner}»`);
      }
      res.tested++;
      // ---- a folder goes one deeper, the breadcrumb grows
      const label = await page.locator('.cl-map-cell').first().getAttribute('aria-label');
      await steady('going into a folder', () => page.locator('.cl-map-cell').first().click(pos));
      if ((await crumbs()) !== before + 1) fail(`${width} px: a click on «${label}» did not zoom in (${before} → ${await crumbs()})`);
      await noScroll('zoomed in');
      res.tested++;
      // ---- the colour by age: the switch and the legend
      await page.locator('.cl-map-seg button').nth(1).click();
      if ((await page.locator('.cl-map-seg button').nth(1).getAttribute('aria-pressed')) !== 'true') fail(`${width} px: «by age» not pressed`);
      if ((await page.locator('.cl-map-legend .cl-space-key').count()) !== 4) fail(`${width} px: the age legend has not three buckets and the rest`);
      if (!(await page.locator('.cl-map-rect.cl-map-t-new, .cl-map-rect.cl-map-t-mid, .cl-map-rect.cl-map-t-old').count())) fail(`${width} px: no rectangle coloured by age`);
      if ((await crumbs()) !== before + 1) fail(`${width} px: switching the colour lost the place`);
      await page.locator('.cl-map-seg button').nth(0).click();
      res.tested++;
      // a fill comes from her tokens, in this theme: never transparent or black
      const fill = await page.locator('.cl-map-rect:not(.cl-map-dir):not(.cl-map-restbox)').first().evaluate((e) => getComputedStyle(e).fill);
      if (!fill || fill === 'none' || fill === 'rgb(0, 0, 0)') fail(`${width} px: a rectangle's fill is ${fill}`);
      // ---- the breadcrumb back: to the share's root, its second part
      await page.locator('.cl-map-crumb').nth(1).click();
      if ((await crumbs()) !== before) fail(`${width} px: the breadcrumb did not go back up`);
      res.tested++;
      // a folder that is one chain down to its files: drawn through to them, each level its own class; what is pointed at says
      // its whole path, a click goes one step only (into the outer cell's folder)
      const inner = (cls) => page.locator(`.cl-map-cell[aria-label^="Archiv"] .${cls}`);
      if ((await inner('cl-map-dir2').count()) < 3) fail(`${width} px: the chain's folders are not drawn inside its cell`);
      if (!(await page.locator('.cl-map-in2').count())) fail(`${width} px: no second level anywhere on the stage`);
      const file = page.locator('.cl-map-cell[aria-label^="Archiv"] .cl-map-in:not(.cl-map-dir2)').first();
      if (width > 640) {
        await file.hover({ force: true });
        const p = await page.locator('.cl-map-info .cl-map-path').textContent();
        if (!p.startsWith('/Archiv/Digitalisiert/Kassetten/Hochzeit 1998/')) fail(`the hover box names «${p}» for a file at the end of the chain`);
      }
      await file.click({ force: true });
      if ((await crumbs()) !== before + 1 || (await page.locator('.cl-map-here').textContent()) !== 'Archiv') fail(`${width} px: a click deep inside did not go one step, into «Archiv»`);
      await page.locator('.cl-map-crumb').nth(1).click();
      res.tested++;
      // ---- the window's width: drawn again only when phone ↔ desktop changes, in the same place
      const box = () => page.locator('.cl-map-svg').getAttribute('viewBox');
      const wide = await box();
      await page.locator('.cl-map-cell').first().click(pos);
      await page.evaluate(() => { document.querySelector('.cl-map-svg').dataset.same = '1'; });
      await page.setViewportSize({ width: width > 640 ? width - 200 : width + 60, height: 900 });
      await page.waitForTimeout(350);
      if (!(await page.locator('.cl-map-svg[data-same]').count())) fail(`${width} px: drawn again though phone or desktop stayed`);
      await page.setViewportSize({ width: width > 640 ? 500 : 900, height: 900 });
      await page.waitForFunction((was) => document.querySelector('.cl-map-svg').getAttribute('viewBox') !== was, wide, { timeout: 2000 }).catch(() => fail(`${width} px: the window changed sides, the viewBox stayed ${wide}`));
      if ((await crumbs()) !== before + 1) fail(`${width} px: the redraw lost the place`);
      await page.setViewportSize({ width, height: 900 });
      await page.waitForFunction((was) => document.querySelector('.cl-map-svg').getAttribute('viewBox') === was, wide, { timeout: 2000 }).catch(() => fail(`${width} px: back again, the viewBox is not ${wide}`));
      await page.locator('.cl-map-crumb').nth(1).click();
      res.tested++;
      // a scan under a minute says so, never «0 min» (the stub's took 47 s)
      if (!(await page.locator('.cl-map-line').textContent()).includes('under a minute')) fail(`${width} px: the line says «${await page.locator('.cl-map-line').textContent()}»`);
      // ---- the keyboard: Enter goes in, Escape goes up one level, out of the share to the top; at the top it does nothing
      await page.locator('.cl-map-cell').first().focus();
      await page.keyboard.press('Enter');
      if ((await crumbs()) !== before + 1) fail(`${width} px: Enter did not zoom in`);
      await page.keyboard.press('Escape');
      if ((await crumbs()) !== before) fail(`${width} px: Escape did not go up`);
      await page.keyboard.press('Escape');
      if (!(await page.locator('.cl-map-top').count())) fail(`${width} px: Escape at a share's root did not come back to the shares`);
      await page.keyboard.press('Escape');
      if (!(await page.locator('.cl-map-top').count())) fail(`${width} px: Escape at the top did something`);
      await page.keyboard.press('Enter');         // the focus is back on the share we came from
      await page.waitForSelector('.cl-map-crumbs', { timeout: 3000 }).catch(() => fail(`${width} px: back at the top the focus is not on the share`));
      res.tested++;
      // ---- the X and the breadcrumb's «Shares» come back from any depth
      await page.locator('.cl-map-cell').first().click(pos);
      await steady('on the X', () => page.locator('.cl-map-close').click());
      if (!(await page.locator('.cl-map-top').count())) fail(`${width} px: the X did not come back to the shares`);
      await cell('films').click(pos);
      await page.waitForSelector('.cl-map-crumbs', { timeout: 3000 });
      await page.locator('.cl-map-crumb').first().click();
      if (!(await page.locator('.cl-map-top').count())) fail(`${width} px: «Shares» in the breadcrumb did not come back`);
      res.tested++;
      // ---- back at the top a resize draws the top's stage, the same listener
      await page.setViewportSize({ width: width > 640 ? 500 : 900, height: 900 });
      await page.waitForFunction((was) => document.querySelector('.cl-map-top').getAttribute('viewBox') !== was, topBox, { timeout: 2000 }).catch(() => fail(`${width} px: the top's stage kept its viewBox`));
      await page.setViewportSize({ width, height: 900 });
      await page.waitForFunction((was) => document.querySelector('.cl-map-top').getAttribute('viewBox') === was, topBox, { timeout: 2000 }).catch(() => fail(`${width} px: the top's stage did not come back`));
      res.tested++;
      // ---- a scan of the share we are in: the wave and its words in the bar, «Scan again…» away; when it ends, back
      await cell('films').click(pos);
      await page.waitForSelector('.cl-map-crumbs', { timeout: 5000 });
      await page.getByRole('button', { name: 'Scan again…' }).click();
      const ask = page.getByRole('button', { name: 'Scan', exact: true });
      await ask.waitFor({ timeout: 1000 }).then(() => ask.click(), () => {});       // a share on the array asks first
      await page.waitForSelector('.cl-map-tools .cl-space-running', { timeout: 8000 }).catch(() => fail(`${width} px: inside a share its running scan is not said`));
      await runningInLine('.cl-map-tools', 'inside a share');
      await noScroll('with a scan said inside a share');
      h.setState('cleanup-where-map', undefined);
      await page.waitForSelector('.cl-map-tools .cl-space-running', { state: 'detached', timeout: 8000 }).catch(() => fail(`${width} px: inside a share the scan is still said when it ended`));
      await page.locator('.cl-map-close').click();
      res.tested++;
      // ---- a pool-only share without a map: no question, the wave in its cell, «scanning» in the line; it opens when the scan ends
      const asked = h.posts.length;
      await cell('domains').click(pos);
      await page.waitForSelector('.cl-map-over .spin', { timeout: 3000 }).catch(() => fail(`${width} px: no wave in the cell of a share being scanned`));
      if (await page.locator('.dialog:visible, [role=dialog]:visible').count()) fail(`${width} px: a question for a share on a pool only`);
      if (!(await page.locator('.cl-space-tminfo').textContent()).includes('scanning')) fail(`${width} px: the line does not say «scanning»`);
      await runningInLine('.cl-space-tminfo', 'in the line under the treemap');
      const sent = h.posts.slice(asked).filter((p) => p.action === 'cleanup.where_map').pop();
      if (!sent || JSON.stringify(sent.data && sent.data.paths) !== JSON.stringify([domains.measure])) fail(`${width} px: the scan asked for ${JSON.stringify(sent)}`);
      await noScroll('with a wave in a cell');
      scanEnded('domains', domains.measure);
      await page.waitForFunction(() => (document.querySelector('.cl-map-here') || {}).textContent === 'domains', null, { timeout: 8000 }).catch(() => fail(`${width} px: the share did not open when its scan ended`));
      await page.locator('.cl-map-close').click();
      res.tested++;
      // ---- something else clicked since: it does not open, its content appears in its cell
      await cell('system').click(pos);
      await page.waitForSelector('.cl-map-over .spin', { timeout: 3000 });
      await page.locator('.cl-map .cl-space-legend').first().click();
      scanEnded('system', system.measure);
      await page.waitForSelector('.cl-map-cell[data-share="system"] .cl-map-in', { timeout: 8000 }).catch(() => fail(`${width} px: the scanned share's content did not appear in its cell`));
      if (!(await page.locator('.cl-map-top').count())) fail(`${width} px: the share opened though something else was clicked`);
      res.tested++;
      // ---- on the array: asks first; a failed scan says so in the cell's rectangle and the line
      const asked2 = h.posts.length;
      await cell('series').click(pos);
      await page.waitForSelector('.dialog, [role=dialog]', { timeout: 3000 }).catch(() => fail(`${width} px: no wake question for a share on the array`));
      if (h.posts.length !== asked2) fail(`${width} px: the scan started before the question was answered`);
      await page.getByRole('button', { name: 'Scan', exact: true }).click();
      await page.mouse.move(5, 5);          // the pointer moves on: the dialog closed over the treemap, a cell under it would be the line's share
      await page.waitForSelector('.cl-map-over .spin', { timeout: 3000 }).catch(() => fail(`${width} px: no wave after the question`));
      const failedState = stateFile('cleanup-where-map');
      failedState.failed = { series: { at: 1793540950 } };
      h.setState('cleanup-where-map', failedState);
      await page.waitForSelector('.cl-space-tmrect.cl-map-failed', { timeout: 8000 }).catch(() => fail(`${width} px: a failed scan is not said in the cell`));
      await page.mouse.move(5, 5);
      if (!(await page.locator('.cl-space-tminfo').textContent()).includes('brought no map')) fail(`${width} px: a failed scan is not said in the line`);
      if (await page.locator('.cl-map-crumbs').count()) fail(`${width} px: a failed scan opened something`);
      scanReset();
      res.tested++;
    } catch (e) {
      fail(`${width} px: ${String(e.message).split('\n')[0].slice(0, 180)}`);
    }
    errors.forEach((e) => fail(`${width} px: ${e}`));
    await ctx.close();
    scanReset();
  }
  // ---- «Scan all…»: asks once which shares wake which disks, queues every share that can be scanned, waves in their cells
  {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
    const page = await open(ctx);
    try {
      const asked = h.posts.length;
      await page.locator('.cl-map-all').click();
      await page.waitForSelector('.dialog, [role=dialog]', { timeout: 3000 });
      const said = await page.locator('.cl-map-wakes').textContent();
      if (!said.includes('series: disk1, disk3') || said.includes('films')) fail(`scan all: the question says «${said}»`);
      if (h.posts.length !== asked) fail('scan all: queued before the question was answered');
      await page.getByRole('button', { name: 'Scan', exact: true }).click();
      await page.waitForSelector('.cl-map-all .spin', { timeout: 3000 }).catch(() => fail('scan all: no wave on the button'));
      const sent = h.posts.slice(asked).filter((p) => p.action === 'cleanup.where_map');
      const can = space.shares.filter((s) => !s.missing && s.bytes !== 0).map((s) => s.measure);
      if (sent.length !== 1 || JSON.stringify(sent[0].data.paths) !== JSON.stringify(can)) fail(`scan all: asked for ${JSON.stringify(sent.map((p) => p.data))}, not ${JSON.stringify(can)}`);
      const text = await page.locator('.cl-map-all').textContent();
      if (!text.includes(`${can.length} in the queue`)) fail(`scan all: the button says «${text}»`);
      if (!(await page.locator('.cl-map-all').isDisabled())) fail('scan all: the button can be clicked again');
      const waves = await page.locator('.cl-map-over .spin').count();
      const cells = await page.locator('.cl-map-top .cl-map-cell').count();
      if (waves !== cells) fail(`scan all: ${waves} waves over ${cells} cells`);
      if (!(await page.locator('.cl-space-unmeasured .cl-map-chip.cl-space-running .spin').count())) fail('scan all: no wave beside an unmeasured share');
      if (await page.locator('.cl-space-unmeasured .chip.running').count()) fail('scan all: an unmeasured share\'s running state is a chip');
      res.tested++;
    } catch (e) {
      fail(`scan all: ${String(e.message).split('\n')[0].slice(0, 180)}`);
    }
    await ctx.close();
    scanReset();
    // a server of pools only: nothing to ask
    const pools = JSON.parse(JSON.stringify(space));
    pools.shares = pools.shares.filter((s) => !s.unknown.length && s.primary !== 'array' && s.secondary !== 'array');
    h.setState('cleanup-space', pools);
    const ctx2 = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
    const page2 = await open(ctx2);
    try {
      await page2.locator('.cl-map-all').click();
      await page2.waitForSelector('.cl-map-all .spin', { timeout: 3000 });
      if (await page2.locator('.dialog:visible, [role=dialog]:visible').count()) fail('scan all: a question on a server of pools only');
      res.tested++;
    } catch (e) {
      fail(`scan all, pools only: ${String(e.message).split('\n')[0].slice(0, 180)}`);
    }
    await ctx2.close();
    h.setState('cleanup-space', undefined);
    scanReset();
  }
  // a very wide and deep tree: never more than 3 000 rectangles inside the cells at any level, and the largest folders got them
  {
    const m = 1600000000;
    const size = (i) => (500 - i * 7) * 1048576;
    const leaf = (n, i) => ({ n, b: size(i), f: 1, m, k: 'video' });
    const wide = (name, depth) => {
      const c = [];
      for (let i = 0; i < 48; i++) c.push(depth > 1 ? wide(`${name}-${i}`, depth - 1) : leaf(`${name}-${i}.mkv`, i));
      return { n: name, b: c.reduce((a, x) => a + x.b, 0), f: c.reduce((a, x) => a + x.f, 0), m, c };
    };
    const parts = [wide('big-a', 3), wide('big-b', 3)];
    for (let i = 0; i < 20; i++) parts.push(wide(`small-${i}`, 1));
    const tree = { n: 'films', b: parts.reduce((a, x) => a + x.b, 0), f: parts.reduce((a, x) => a + x.f, 0), m, c: parts };
    h.setState('cleanup-where-map-films', { v: 1, share: 'films', path: '/mnt/big/films', at: 1793540800, took: 47, nodes: 30000, partial: false, tree });
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
    const page = await open(ctx);
    try {
      await page.waitForSelector('.cl-map-cell[data-share="films"] .cl-map-in', { timeout: 8000 });
      const top = await page.locator('.cl-map-in').count();
      if (top > 3000) fail(`a huge tree: ${top} rectangles at the top (at most 3 000)`);
      await cellOf(page, 'films').click(pos);
      await page.waitForSelector('.cl-map-crumbs', { timeout: 8000 });
      const n = await page.locator('.cl-map-in').count();
      if (n > 3000 || n < 2500) fail(`a huge tree: ${n} rectangles inside the cells (at most 3 000, and it should use them)`);
      const first = await page.locator('.cl-map-cell').first().locator('.cl-map-in').count();
      const last = await page.locator('.cl-map-cell').last().locator('.cl-map-in').count();
      if (first <= last) fail(`a huge tree: the largest cell holds ${first} rectangles, the smallest ${last}`);
      res.tested++;
    } catch (e) {
      fail(`a huge tree: ${String(e.message).split('\n')[0].slice(0, 180)}`);
    }
    await ctx.close();
    h.setState('cleanup-where-map-films', undefined);
  }
  // ---- a share's snapshots: its content over the walked part, a hatched strip for the rest; no map, no snapshots, a du's size: no strip
  {
    const withPhotos = stateFile('cleanup-where-map');
    const photos = space.shares.find((s) => s.name === 'photos');
    withPhotos.maps.photos = { path: photos.measure, at: 1793540800, took: 47, nodes: 505, bytes: 1000, partial: false };
    const maps = (extra) => { const st = JSON.parse(JSON.stringify(withPhotos)); Object.assign(st.maps, extra); return st; };
    const tree = stateFile('cleanup-where-map-films');
    h.setState('cleanup-where-map-photos', { ...tree, share: 'photos', path: photos.measure, tree: { ...tree.tree, n: 'photos' } });
    for (const width of [1440, 375]) {
      h.setState('cleanup-where-map', undefined);
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      const page = await open(ctx);
      try {
        await page.waitForSelector('.cl-map-cell[data-share="films"] .cl-map-in', { timeout: 5000 });
        if (await cellOf(page, 'photos').locator('.cl-map-snaps').count()) fail(`${width} px: a strip on a share without a map`);
        await page.close();
        h.setState('cleanup-where-map', maps({}));
        const page2 = await open(ctx);
        const cell = cellOf(page2, 'photos');
        await page2.waitForSelector('.cl-map-cell[data-share="photos"] .cl-map-snaps', { timeout: 5000 }).catch(() => fail(`${width} px: no snapshots' strip on a scanned share with snapshots`));
        if (await cellOf(page2, 'films').locator('.cl-map-snaps').count()) fail(`${width} px: a strip on a scanned share without snapshots`);
        const num = (loc, k) => loc.evaluate((e, a) => Number(e.getAttribute(a)), k);
        const strip = cell.locator('.cl-map-snaps');
        const [sw, sh, sx, sy] = [await num(strip, 'width'), await num(strip, 'height'), await num(strip, 'x'), await num(strip, 'y')];
        const inner = await cell.locator('.cl-map-in').evaluateAll((l) => l.filter((e) => e.classList.value.split(' ').includes('cl-map-in') && !/cl-map-in[234]/.test(e.classList.value)).map((e) => ({ x: Number(e.getAttribute('x')), y: Number(e.getAttribute('y')), r: Number(e.getAttribute('x')) + Number(e.getAttribute('width')), b: Number(e.getAttribute('y')) + Number(e.getAttribute('height')) })));
        const box = { x: Math.min(...inner.map((i) => i.x)), y: Math.min(...inner.map((i) => i.y)), r: Math.max(...inner.map((i) => i.r)), b: Math.max(...inner.map((i) => i.b)) };
        const part = (sw * sh) / (sw * sh + (box.r - box.x) * (box.b - box.y));
        const want = photos.snaps / photos.bytes;
        if (Math.abs(part - want) > 0.02) fail(`${width} px: the strip is ${part.toFixed(3)} of the cell, its snapshots ${want.toFixed(3)}`);
        if (box.r > sx + sw + 0.5 || box.b > sy + sh + 0.5 || (box.r > sx + 0.5 && box.b > sy + 0.5)) fail(`${width} px: the content reaches into the strip (${JSON.stringify(box)}, strip ${sx},${sy} ${sw}×${sh})`);
        // on the side that keeps the content closer to square
        const [cw, ch] = [box.r - box.x, box.b - box.y];
        const off = (a, b) => Math.max(a / b, b / a);
        const other = sw > sh ? off(cw * (1 - want), ch / (1 - want)) : off(cw / (1 - want), ch * (1 - want));
        if (off(cw, ch) > other + 0.05) fail(`${width} px: the strip on the worse side: the content ${cw.toFixed(0)}×${ch.toFixed(0)}`);
        if (!(await strip.evaluate((e) => getComputedStyle(e).fill.includes('url(')))) fail(`${width} px: the strip is not hatched`);
        if (await page2.evaluate(() => [...document.querySelectorAll('#cl-map-snaphatch line')].some((l) => getComputedStyle(l).stroke === 'none'))) fail(`${width} px: the strip's hatching has no lines`);
        if (width > 640) {
          await strip.hover({ force: true });
          const said = await page2.locator('.cl-space-tminfo').textContent();
          if (!said.startsWith('photos') || !said.includes('of it in snapshots')) fail(`pointing at the strip: the line says «${said}»`);
          await strip.click({ force: true });
          await page2.waitForSelector('.cl-map-crumbs', { timeout: 3000 }).catch(() => fail('a click on the strip did not open the share'));
          if (await page2.locator('.cl-map-snaps').count()) fail('a strip inside the share');
          if (await page2.evaluate(() => document.querySelector('.cl-map-svg').getAttribute('viewBox')) !== '0 0 1000 480') fail('the share opened by the strip is not 480 high');
          await page2.locator('.cl-map-close').click();
          if ((await page2.locator('.cl-map-top').getAttribute('viewBox')) !== '0 0 1000 360') fail('back at the shares the stage is not 360 high');
        }
        if (await page2.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)) fail(`${width} px: horizontal scrolling with the strip`);
        res.tested++;
      } catch (e) {
        fail(`the strip, ${width} px: ${String(e.message).split('\n')[0].slice(0, 180)}`);
      }
      await ctx.close();
    }
    h.setState('cleanup-where-map-photos', undefined);
    scanReset();
  }
  // the maps come after the first draw, the largest cell's first
  {
    const films2 = stateFile('cleanup-where-map');
    films2.maps.photos = { path: '/mnt/big/photos', at: 1793540800, took: 47, nodes: 505, bytes: 1000, partial: false };
    h.setState('cleanup-where-map', films2);
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
    const page = await ctx.newPage();
    const asked = [];
    page.on('request', (r) => { const m = /part=where-map&share=([^&]+)/.exec(r.url()) || /share=([^&]+).*part=where-map/.exec(r.url()); if (m) asked.push(m[1]); });
    try {
      await page.goto(`${h.url}#/cleanup/where/space`, { waitUntil: 'load' });
      await page.waitForSelector('.cl-map-cell[data-share="films"] .cl-map-in', { timeout: 8000 });
      if (asked[0] !== 'films' || asked[1] !== 'photos') fail(`the maps were fetched in the order ${asked.join(', ')}: the largest cell's first`);
      res.tested++;
    } catch (e) {
      fail(`the maps' order: ${String(e.message).split('\n')[0].slice(0, 180)}`);
    }
    await ctx.close();
    scanReset();
  }
  // by finger: a tap shows what it is, a tap on what is shown goes in — at every level; X and «Scan all…» big enough
  {
    const ctx = await browser.newContext({ viewport: { width: 375, height: 800 }, hasTouch: true, isMobile: true, locale: 'en-US' });
    const page = await open(ctx);
    try {
      await page.waitForSelector('.cl-map-cell[data-share="films"] .cl-map-in', { timeout: 5000 });
      const high = async (loc, what) => { const b = await loc.boundingBox(); if (!b || b.height < 44) fail(`touch: ${what} is ${b && b.height} px high, not 44`); };
      await high(page.locator('.cl-map-all'), '«Scan all…»');
      const films = cellOf(page, 'films');
      await films.tap(pos);
      if (await page.locator('.cl-map-crumbs').count()) fail('touch: the first tap on a share went in instead of showing');
      if (!(await page.locator('.cl-space-tminfo').textContent()).startsWith('films')) fail('touch: the first tap on a share showed nothing in the line');
      await films.tap(pos);
      await page.waitForSelector('.cl-map-crumbs', { timeout: 3000 }).catch(() => fail('touch: the second tap on a share did not go in'));
      await high(page.locator('.cl-map-close'), 'the X');
      const before = await crumbsOf(page);
      const cell = page.locator('.cl-map-cell').first();
      await cell.tap(pos);
      if ((await crumbsOf(page)) !== before) fail('touch: the first tap went in instead of showing');
      if (!(await page.locator('.cl-map-info .cl-map-path').count())) fail('touch: the first tap showed nothing');
      await cell.tap(pos);
      if ((await crumbsOf(page)) !== before + 1) fail('touch: the second tap did not go in');
      await page.locator('.cl-map-close').tap();
      if (!(await page.locator('.cl-map-top').count())) fail('touch: the X did not come back');
      // back at the top the first tap on the same share only shows again
      await cellOf(page, 'films').tap(pos);
      if (await page.locator('.cl-map-crumbs').count()) fail('touch: coming back, the first tap went straight in');
      // a share without a map: the first tap its numbers, the second its scan
      const asked = h.posts.length;
      await cellOf(page, 'domains').tap(pos);
      if (h.posts.length !== asked) fail('touch: the first tap started a scan');
      await cellOf(page, 'domains').tap(pos);
      await page.waitForSelector('.cl-map-over .spin', { timeout: 3000 }).catch(() => fail('touch: the second tap did not start the scan'));
      if (await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)) fail('touch: horizontal scrolling');
      res.tested++;
    } catch (e) {
      fail(`touch: ${String(e.message).split('\n')[0].slice(0, 180)}`);
    }
    await ctx.close();
    scanReset();
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ the dialog stack (2026-10-14)
// A dialog opened over a modal one stacks: Escape, a click outside and its «Cancel» close only it; the one below comes back
// as it was — the typed value, the focus, still modal (the page inert). A long dialog fits the window: its body scrolls to
// its end, the head and the foot stay in view — at 1280×720 and 390 px, and with the office's box transformed and pushed
// down (as Unraid's page may do: then «fixed» is that box, not the window). On Jack Streamer's «Set up» tab.
async function dialogStack(browser, harness) {
  const res = { route: 'dialog stack', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const fail = (what) => res.fails.push(what);
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
  // a modal dialog with a field (and, long: many lines) over the page
  const outer = (long) => page.evaluate((lines) => {
    const box = document.createElement('div');
    const i = document.createElement('input');
    i.className = 'input uso-stack-field';
    box.appendChild(i);
    for (let n = 0; n < lines; n++) { const p = document.createElement('p'); p.textContent = `line ${n + 1}`; box.appendChild(p); }
    Office.dialog({ title: 'outer', body: box, modal: true, wide: true, onEscape: () => {}, buttons: [{ text: 'Close' }] });
  }, long ? 120 : 0);
  try {
    await page.goto(`${harness.url}#/jack/setup/servers`, { waitUntil: 'load' });
    await page.waitForSelector('#sso-desk .jo-instance input', { timeout: 15000 });
    await outer(false);
    const name = page.locator('.dialog .uso-stack-field');
    await name.fill('Stacked');
    const look = () => page.evaluate(() => ({ outer: document.querySelector('#sso-dialog-title').textContent === 'outer',
      value: (document.querySelector('.dialog .uso-stack-field') || {}).value, inert: document.querySelector('#sso-desk').inert,
      open: !document.querySelector('#sso-dialog-backdrop').hidden, modal: document.querySelector('#sso-dialog-backdrop').classList.contains('modal'),
      title: document.querySelector('#sso-dialog-title').textContent, focus: !!(document.activeElement && document.activeElement.matches('.dialog .uso-stack-field')) }));
    const inner = () => page.evaluate(() => { Office.dialog({ title: 'inner', body: 'over the outer one', buttons: [{ text: 'Cancel' }] }); });
    // a click outside counts only half a second after the dialog came up: before that it may be the second half of the double click that opened it
    const outside = async () => {
      await page.mouse.click(5, 890);
      const still = await look();
      if (still.title !== 'inner' || !still.open) fail(`a click outside right after the inner dialog came up closed it (${JSON.stringify(still)})`);
      await page.waitForTimeout(600);
      await page.mouse.click(5, 890);
    };
    for (const [how, end] of [['Escape', () => page.keyboard.press('Escape')], ['its «Cancel»', () => page.click('#sso-dialog-foot .btn')],
      ['a click outside', outside]]) {
      await name.focus();
      await inner();
      await page.waitForTimeout(150);
      const over = await look();
      res.tested++;
      if (over.outer || over.title !== 'inner' || !over.inert) fail(`${how}: the inner dialog is not shown on top (${JSON.stringify(over)})`);
      await end();
      await page.waitForTimeout(200);
      const back = await look();
      if (!back.open || !back.outer || back.value !== 'Stacked' || !back.modal || !back.inert || !back.focus) {
        fail(`${how} closed more than the inner dialog, or the outer one did not come back as it was (${JSON.stringify(back)})`);
      }
    }
    for (const [w, hgt, shift] of [[1280, 720, false], [390, 844, false], [1280, 720, true]]) {
      await page.setViewportSize({ width: w, height: hgt });
      await page.goto(`${harness.url}#/jack/setup/servers`, { waitUntil: 'load' });
      await page.waitForSelector('#sso-desk .jo-instance input', { timeout: 15000 });
      if (shift) {
        await page.evaluate(() => { const o = document.querySelector('#sso'); o.style.transform = 'translateZ(0)'; o.style.marginTop = '160px'; window.dispatchEvent(new Event('resize')); });
      }
      await outer(true);
      await page.waitForTimeout(300);
      const fit = await page.evaluate(() => {
        const d = document.querySelector('#sso-dialog'), b = document.querySelector('#sso-dialog-body'), f = document.querySelector('#sso-dialog-foot'), h = document.querySelector('#sso-dialog-title');
        b.scrollTop = b.scrollHeight;
        const rd = d.getBoundingClientRect(), rf = f.getBoundingClientRect(), rh = h.getBoundingClientRect();
        return { scrolls: b.scrollHeight > b.clientHeight, end: Math.abs(b.scrollTop + b.clientHeight - b.scrollHeight) <= 2,
          inside: rd.top >= 0 && rd.bottom <= innerHeight + 1, head: rh.top >= 0, foot: rf.top >= 0 && rf.bottom <= innerHeight + 1 && !!f.querySelector('.btn') };
      });
      res.tested++;
      if (!fit.scrolls || !fit.end || !fit.inside || !fit.head || !fit.foot) fail(`long dialog at ${w}×${hgt}${shift ? ' (office box transformed, pushed down)' : ''}: ${JSON.stringify(fit)}`);
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  for (const e of [...new Set(errors)]) fail(e);
  await ctx.close();
  return res;
}
// ------------------------------------------------------------------ «About» in the report dialog (2026-11-22)
// The owner on Fanboy's page saw «About: the office as a whole»; uso-inbox #20 came with our title and our text only.
// On Fanboy's page, no draft yet, the search's item («Report a problem or a wish…», it names no desk) opens it about him.
// His «Send to the makers…» opens the dialog about him: «About» Fanboy, the title empty with his example, «Send»'s line
// asking for a title; «Show what will be sent…» without one says so and puts the cursor in it; a title typed: the line
// asks for the preview. Closed, the ⋯ menu at the reception opens it about the office, empty — none of Fanboy's draft in
// it, his left as it was; on his page again (⋯ menu, then the search's item) his draft is back with the title typed.
// «Your reports» with seven: the newest three in the dialog's one scroll — no box in it that scrolls of its own —,
// «Show all 7» shows them all (the button stays in view), «Show fewer» the three again.
// Both themes at 1440 and 375 px: nothing scrolls sideways, no page error.
async function reportDesk(browser) {
  const res = { route: 'report desk', theme: 'both', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const en = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'lang', 'en.json'), 'utf8'));
  const fen = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'fanboy', 'lang', 'en.json'), 'utf8'));
  const h = await startHarness({ report: true });
  // «Your reports»: seven, newest first, each with where it stands — one with its public issue (UC_SHOTS=<folder>: pictures)
  const YOURS = ['Darker logs', 'A table for the fan curve', 'Plan ran twice', 'Restore hangs at 90 %', 'Wake disks only on a click', 'German typo', 'Old one']
    .map((title, i) => ({ kind: ['wish', 'bug', 'question'][i % 3], title, desk: ['office', 'fanboy', 'snapshot'][i % 3], sent: 1763800000 - i * 86400,
      status: ['received', 'seen', 'done'][i % 3], ...(i === 1 ? { public: { number: 31, url: 'https://github.com/dropnook/UnraidSecretaryOffice/issues/31' } } : {}) }));
  const shots = process.env.UC_SHOTS || '';
  h.setPost('fanboy.report', () => ({ report: 'Fanboy detection report v1\nBoard: Example X570' }));
  h.setPost('office.reports', () => ({ reports: [], n: 0, left: 25, cap: 25, next: null, closed: false }));
  h.setPost('office.report_inbox', () => ({ inbox: 'open' }));
  const look = () => {
    const d = document.querySelector('#sso-dialog');
    const s = d && !document.querySelector('#sso-dialog-backdrop').hidden ? d.querySelector('select') : null;
    if (!s) return null;
    const title = d.querySelector('.sso-report-form input.input');
    const why = d.querySelector('.sso-report-why');
    const warn = [...d.querySelectorAll('.callout.warn')].find((x) => !x.hidden);
    return { desk: s.value, title: title.value, example: title.placeholder, text: d.querySelector('textarea').value,
      why: why && !why.hidden ? why.textContent.trim() : null, warn: warn ? warn.textContent.trim() : null,
      focus: document.activeElement === title, wide: document.documentElement.scrollWidth > window.innerWidth + 1 };
  };
  // the search (the magnifier): «Report a problem or a wish» typed, its item clicked
  const searchReport = async (page) => {
    const words = en['office.report_menu'].replace('…', '');
    await page.click('#sso-search');
    await page.fill('#sso-palette input', words);
    await page.locator('#sso-palette .palette-item', { hasText: words }).first().click({ timeout: 5000 });
    await page.waitForSelector('#sso-dialog select', { timeout: 10000 });
  };
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        let v = null;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        await page.goto(`${h.url}?theme=${theme === 'dark' ? 'black' : 'white'}#/fanboy`, { waitUntil: 'load' });
        const mine = page.locator('#sso-desk button', { hasText: fen.report }).first();
        await mine.waitFor({ timeout: 15000 });
        await page.waitForFunction(() => Office.agent && Office.agent.running, null, { timeout: 15000 });
        // no draft yet: the search's item (it names no desk) — about the desk shown, not the office
        await searchReport(page);
        v = await page.evaluate(look);
        res.tested++;
        if (!v || v.desk !== 'fanboy' || v.title !== '' || v.text !== '') fail(`${at}: the search's item on Fanboy's page, no draft — about him (${JSON.stringify(v)})`);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(200);
        await mine.click();
        await page.waitForSelector('#sso-dialog select', { timeout: 10000 });
        await page.waitForTimeout(200);
        v = await page.evaluate(look);
        res.tested++;
        if (!v || v.desk !== 'fanboy' || v.title !== '' || v.example !== fen.report_example || v.why !== en['office.report_why_title']
          || !v.text.includes('Fanboy detection report')) fail(`${at}: Fanboy's «${fen.report}» — about him, no title of ours, his example, «Send» asks for a title (${JSON.stringify(v)})`);
        await page.click('#sso-dialog .sso-report-show .btn');
        await page.waitForTimeout(200);
        v = await page.evaluate(look);
        res.tested++;
        if (!v || v.warn !== en['errors.report_incomplete'].replace('{min}', '10') || !v.focus) fail(`${at}: the preview without a title — said, the cursor in the title (${JSON.stringify(v)})`);
        await page.fill('#sso-dialog .sso-report-form input.input', 'CPU fan missing');
        await page.waitForTimeout(100);
        v = await page.evaluate(look);
        res.tested++;
        if (!v || v.why !== en['office.report_why_preview']) fail(`${at}: a title typed — the line asks for the preview (${JSON.stringify(v)})`);
        if (v && v.wide) fail(`${at}: the dialog scrolls sideways`);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(200);
        // the reception's ⋯ menu: about the office, none of Fanboy's draft
        await page.goto(`${h.url}?theme=${theme === 'dark' ? 'black' : 'white'}#/`, { waitUntil: 'load' });
        await page.waitForFunction(() => Office.agent && Office.agent.running && !Office.current, null, { timeout: 15000 });
        await page.click('#sso-more');
        await page.locator('#sso-menu button', { hasText: en['office.report_menu'] }).click();
        await page.waitForSelector('#sso-dialog select', { timeout: 10000 });
        v = await page.evaluate(look);
        res.tested++;
        if (!v || v.desk !== 'office' || v.title !== '' || v.text !== '' || v.example !== en['office.report_subject_example']) fail(`${at}: the reception's ⋯ menu — about the office, empty (${JSON.stringify(v)})`);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(200);
        // Fanboy's page again: the ⋯ menu, then the search's item — his draft back, the title typed
        await page.goto(`${h.url}?theme=${theme === 'dark' ? 'black' : 'white'}#/fanboy`, { waitUntil: 'load' });
        await page.waitForFunction(() => Office.current && Office.current.id === 'fanboy' && Office.agent.running, null, { timeout: 15000 });
        await page.click('#sso-more');
        await page.locator('#sso-menu button', { hasText: en['office.report_menu'] }).click();
        await page.waitForSelector('#sso-dialog select', { timeout: 10000 });
        v = await page.evaluate(look);
        res.tested++;
        if (!v || v.desk !== 'fanboy' || v.title !== 'CPU fan missing' || !v.text.includes('Fanboy detection report') || v.example !== fen.report_example) {
          fail(`${at}: Fanboy's ⋯ menu — about him, his draft and the title typed (${JSON.stringify(v)})`);
        }
        await page.keyboard.press('Escape');
        await page.waitForTimeout(200);
        await searchReport(page);
        v = await page.evaluate(look);
        res.tested++;
        if (!v || v.desk !== 'fanboy' || v.title !== 'CPU fan missing') fail(`${at}: the search's item on Fanboy's page — about him, his draft (${JSON.stringify(v)})`);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(200);
        // «Your reports» (2026-11-22, the owner: no scroll inside the scroll): seven of them — the newest three in the
        // dialog's one scroll, no box that scrolls of its own; «Show all 7» shows them all, still without one
        h.setPost('office.reports', () => ({ reports: YOURS, n: 0, left: 25, cap: 25, next: null, closed: false }));
        await page.click('#sso-more');
        await page.locator('#sso-menu button', { hasText: en['office.report_menu'] }).click();
        await page.waitForSelector('#sso-dialog .sso-report-yours-more', { timeout: 10000 });
        const yoursLook = () => page.evaluate(() => {
          const y = document.querySelector('#sso-dialog .sso-report-yours');
          const inner = [y, ...y.querySelectorAll('*')].filter((n) => /(auto|scroll)/.test(getComputedStyle(n).overflowY) && n.scrollHeight > n.clientHeight + 1);
          const more = y.querySelector('.sso-report-yours-more');
          const b = document.querySelector('#sso-dialog-body');
          const r = more.getBoundingClientRect(), rb = b.getBoundingClientRect();
          return { rows: [...y.querySelectorAll('li')].filter((li) => li.offsetHeight > 0).length, inner: inner.map((n) => n.className || n.tagName),
            more: more.textContent, expanded: more.getAttribute('aria-expanded'), inView: r.top >= rb.top - 1 && r.bottom <= rb.bottom + 1, at: [r.top, r.bottom, rb.top, rb.bottom, b.scrollTop].map(Math.round),
            dialog: Math.round(document.querySelector('#sso-dialog').getBoundingClientRect().height),
            wide: b.scrollWidth > b.clientWidth + 1 || document.documentElement.scrollWidth > window.innerWidth + 1 };
        });
        let y = await yoursLook();
        const tall = y.dialog;
        res.tested++;
        if (y.rows !== 3 || y.inner.length || y.more !== en['office.report_yours_all'].other.replace('{n}', '7') || y.expanded !== 'false' || y.wide) {
          fail(`${at}: «Your reports» — the newest three, no scroll of its own, «Show all 7» (${JSON.stringify(y)})`);
        }
        if (shots) {
          await page.evaluate(() => document.querySelector('#sso-dialog .sso-report-yours-more').scrollIntoView({ block: 'end' }));
          await page.screenshot({ path: path.join(shots, `report-yours-${theme}-${width}-three.png`) });
        }
        await page.click('#sso-dialog .sso-report-yours-more');
        await page.waitForTimeout(150);
        y = await yoursLook();
        res.tested++;
        if (y.rows !== 7 || y.inner.length || y.more !== en['office.report_yours_fewer'] || y.expanded !== 'true' || !y.inView || y.wide) {
          fail(`${at}: «Show all 7» — all seven in the dialog's scroll, none of its own, the button still in view (${JSON.stringify(y)})`);
        }
        // the dialog keeps its height while its body scrolls (2026-11-22: on a phone a scroll shrank the report to a
        // 160-px strip — core.js dialogFit() read its «max-height: 100%» as 100 px)
        res.tested++;
        if (Math.abs(y.dialog - tall) > 1 || tall < 400) fail(`${at}: the dialog's height changed while its body scrolled (${tall} → ${y.dialog})`);
        if (shots) {
          await page.evaluate(() => document.querySelector('#sso-dialog .sso-report-yours-more').scrollIntoView({ block: 'end' }));
          await page.screenshot({ path: path.join(shots, `report-yours-${theme}-${width}-all.png`) });
        }
        await page.click('#sso-dialog .sso-report-yours-more');
        await page.waitForTimeout(150);
        y = await yoursLook();
        res.tested++;
        if (y.rows !== 3 || y.expanded !== 'false' || !y.inView) fail(`${at}: «Show fewer» — the three again, the button still in view (${JSON.stringify(y)})`);
        await page.keyboard.press('Escape');
        h.setPost('office.reports', () => ({ reports: [], n: 0, left: 25, cap: 25, next: null, closed: false }));
        const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        if (wide) fail(`${at}: the page scrolls sideways`);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ a fresh server's first start (2026-10-16)
// No appdata and no system share (Docker never on): the messenger waits without his data folder. The page welcomes (the
// Team Lead's icon, both shares listed, the VMs' named, «Create missing standard shares», «First start» in the top line)
// instead of the careful «missing» text, both themes at 1440 and 375 px, nothing scrolls sideways; the click posts
// office.home_make for exactly those shares and shows the wave; once
// he is at work the page loads anew and the reception is back. A share that was there and is gone keeps the careful
// text, without a button. On a harness of its own (the messenger away there).
const NO_HOME = (fresh, answer) => ({ running: false, no_data: { array: 'Started', dir: '/mnt/user/appdata/UnraidSecretaryOffice/data',
  appdata: '/mnt/user/appdata', home: { share: 'appdata', fresh, pool: 'cache', answer: answer || null,
    missing: [{ share: 'appdata', fresh }, { share: 'system', fresh: true }], optional: ['domains', 'isos'] } } });
async function firstHome(browser) {
  const res = { route: 'first start', theme: 'both', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({ agent: NO_HOME(true) });
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        h.setAgent(NO_HOME(true));
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
        await page.goto(h.url, { waitUntil: 'load' });
        await page.waitForSelector('#sso-notice.home .home-acts .btn', { timeout: 15000 });
        const look = await page.evaluate(() => ({ title: (document.querySelector('#sso-notice.home strong') || {}).textContent,
          button: (document.querySelector('#sso-notice.home .home-acts .btn') || {}).textContent,
          label: document.querySelector('#sso-state-label').textContent, icon: !!document.querySelector('#sso-notice.home img.desk-icon'),
          listed: [...document.querySelectorAll('#sso-notice.home .home-list li strong')].map((n) => n.textContent).join(','),
          optional: /domains, isos/.test(document.querySelector('#sso-notice.home').textContent),
          wide: document.documentElement.scrollWidth > innerWidth + 1, cards: document.querySelectorAll('.reception .desk-card').length }));
        res.tested++;
        if (look.title !== 'Welcome to the office!' || look.button !== 'Create missing standard shares' || look.label !== 'First start' || !look.icon
          || look.cards || look.listed !== 'appdata,system' || !look.optional) {
          fail(`${theme} ${width}: the welcome is not as it should be (${JSON.stringify(look)})`);
        }
        if (look.wide) fail(`${theme} ${width}: the page scrolls sideways`);
        if (theme === 'dark' && width === 1440) {
          const before = h.posts.length;
          await page.click('#sso-notice.home .home-acts .btn');
          await page.waitForTimeout(300);
          const post = h.posts.slice(before).find((p) => p.action === 'office.home_make');
          const wave = await page.evaluate(() => { const w = document.querySelector('#sso-notice.home .home-acts .spin'); return !!w && getComputedStyle(w).display !== 'none' && !document.querySelector('#sso-notice.home .home-acts .btn'); });
          res.tested++;
          if (!post || JSON.stringify(post.data.shares) !== '["appdata","system"]') fail(`the click did not post office.home_make for appdata and system (${JSON.stringify(post || null)})`);
          if (!wave) fail('after the click: no wave, or the button still there');
          // he made it and is at work: the page loads anew, the reception is back
          h.setAgent(null);
          await page.waitForSelector('.reception .desk-card', { timeout: 15000 }).catch(() => fail('the office at work: the page did not come back to the reception'));
          res.tested++;
        }
        for (const e of [...new Set(errors)]) fail(`${theme} ${width}: ${e}`);
        await ctx.close();
      }
    }
    // gone, not new: the careful text, no button
    h.setAgent(NO_HOME(false));
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
    const page = await ctx.newPage();
    await page.goto(h.url, { waitUntil: 'load' });
    await page.waitForSelector('#sso-notice:not([hidden]) strong', { timeout: 15000 });
    const gone = await page.evaluate(() => ({ title: document.querySelector('#sso-notice strong').textContent, button: !!document.querySelector('#sso-notice .btn'),
      label: document.querySelector('#sso-state-label').textContent }));
    res.tested++;
    if (gone.title !== 'The share appdata is missing.' || gone.button || gone.label !== 'appdata missing') fail(`gone: not the careful text (${JSON.stringify(gone)})`);
    await ctx.close();
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ the USO network's card while it is busy (2026-10-23)
// The card drawn with a join under way: the wave, the step and the time, no page error (1.71.0 rendered itself into a
// «Maximum call stack size exceeded»: the render armed the look, the look rendered), the page looks again on its own
// (POST caretaker.usonet_look) and flips to «in the network» with the answer - then looks no more. The failed and the
// leaving state drawn too (the log's lines, the wave).
async function netBusy(browser) {
  const res = { route: 'USO network card', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'caretaker.json'), 'utf8'));
  const withNet = (usonet) => ({ ...base, usonet: { ...base.usonet, ...usonet } });
  const now = Math.floor(Date.now() / 1000);
  try {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
    // joining, not in yet (JOINED=no while the helper is fetched): the wave, the step, the time
    h.setState('caretaker', withNet({ joined: false, state: 'joining', joining: 'join', ips: [], peers: [], job: { what: 'join', step: 'fetch', since: now - 47 }, slow: false, log: [] }));
    await page.goto(`${h.url}#/caretaker/partner`, { waitUntil: 'load' });
    const busy = await page.waitForSelector('.ct-net .ct-net-busy .spin', { state: 'attached', timeout: 15000 }).then(() => true, () => false);
    res.tested++;
    if (!busy) fail('joining: no wave on the card');
    const words = await page.evaluate(() => (document.querySelector('.ct-net .ct-net-busy') || {}).textContent || '');
    if (!/Fetching the helper/.test(words) || !/for \d+ s/.test(words)) fail(`joining: the step and the time are not said (${JSON.stringify(words)})`);
    const chip = await page.evaluate(() => { const c = document.querySelector('.ct-net .ct-subhead .chip'); return c ? { text: c.textContent.trim(), spin: !!c.querySelector('.spin') } : null; });
    if (!chip || !/joining/.test(chip.text) || !chip.spin) fail(`joining: the chip is not «joining» with the wave (${JSON.stringify(chip)})`);
    // the page looks again on its own; the look's answer (states/post/caretaker.usonet_look.json) says «in»: the card flips, the looks end
    const flipped = await page.waitForFunction(() => { const c = document.querySelector('.ct-net .ct-subhead .chip'); return c && /in the network/.test(c.textContent) && !document.querySelector('.ct-net .ct-net-busy'); }, null, { timeout: 12000 }).then(() => true, () => false);
    res.tested++;
    const looks = () => h.posts.filter((p) => p.action === 'caretaker.usonet_look').length;
    if (!flipped) fail(`joining → in: the card did not flip on its own (looks posted: ${looks()})`);
    const seen = looks();
    await page.waitForTimeout(5500);
    res.tested++;
    if (looks() !== seen) fail(`in the network: the page still looks at it (${looks() - seen} more looks)`);
    if (seen < 1) fail('the page never looked at the network while it was joining');
    // failed: the why and the log's lines; leaving: the wave; starting: the chip with the wave - each drawn without an error
    for (const [name, usonet, want] of [
      ['failed', { joined: false, state: 'failed', why: 'key_refused', job: null, slow: false, log: ['2026-10-23 13:40:02 helper started (PID 4242)', 'control: the key was refused'] }, '.ct-net .callout.warn, .ct-net pre.code'],
      ['slow', { joined: true, state: 'joining', joining: 'join', job: { what: 'join', step: 'login', since: now - 260 }, slow: true, log: ['control: no response yet'] }, '.ct-net .callout.warn'],
      ['leaving', { joined: true, state: 'leaving', joining: 'leave', job: { what: 'leave', step: 'leave', since: now - 5 }, slow: false, log: [] }, '.ct-net .ct-net-busy .spin'],
      ['starting', { joined: true, state: 'starting', joining: null, job: null, slow: false, log: [] }, '.ct-net .ct-subhead .chip .spin'],
      ['down', { joined: true, state: 'down', joining: null, job: null, since: now - 20, slow: false, log: [] }, '.ct-net .callout.warn'],
    ]) {
      h.setState('caretaker', withNet(usonet));
      await page.reload({ waitUntil: 'load' });
      const there = await page.waitForSelector(want, { state: 'attached', timeout: 15000 }).then(() => true, () => false);
      res.tested++;
      if (!there) fail(`${name}: not drawn as it should be («${want}» missing)`);
      if (name === 'failed') {
        const log = await page.evaluate(() => (document.querySelector('.ct-net pre.code') || {}).textContent || '');
        if (!/key was refused/.test(log)) fail('failed: the log\'s lines are not shown');
      }
      if (name === 'down') {
        // the helper is started again every minute: the page keeps looking (the lab, 2026-10-23: «not running» stood until a reload)
        const before = looks();
        const again = await page.waitForFunction(() => /in the network/.test((document.querySelector('.ct-net .ct-subhead .chip') || {}).textContent || ''), null, { timeout: 12000 }).then(() => true, () => false);
        res.tested++;
        if (!again || looks() <= before) fail(`down: the page did not look again on its own (looks: ${looks() - before})`);
      }
      await page.waitForTimeout(600);
    }
    for (const e of [...new Set(errors)]) fail(e);
    await ctx.close();
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ the routes walk (2026-10-16)
// Every place Jack Streamer's and Ms. Moverelli's search names (Office.placesOf: sections, tiles, setup steps; the items
// of their demo states: Office.itemsOf) and every '#/<desk>…' address their pages link to: each opened cold (a fresh
// load of that address) and from the reception as the search does (Office.goToPlace) - no page error, the desk drawn,
// the place named (its data-place / data-id) there and in sight. A click on a run in the search broke Jack's page
// (#/jack/history before his state was there).
const WALK = ['jack', 'moverelli'];
async function routeWalk(browser, harness, desk) {
  const res = { route: `${desk} routes`, theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => { if (res.fails.length < 40 && !res.fails.includes(what)) res.fails.push(what); };
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
  const page = await ctx.newPage();
  let errors = [];
  page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });
  page.on('dialog', (d) => d.dismiss().catch(() => {}));
  const drawn = () => page.waitForFunction((d) => window.Office && Office.current && Office.current.id === d
    && document.querySelector('#sso-desk .section, #sso-desk section, #sso-desk .box'), desk, { timeout: 8000 }).then(() => true, () => false);
  const open = async (url) => { await page.goto('about:blank'); await page.goto(url, { waitUntil: 'load' }); };
  try {
    await open(`${harness.url}#/${desk}`);
    await drawn();
    await page.waitForFunction((d) => Office.itemsOf(d).length > 0, desk, { timeout: 8000 }).catch(() => fail('no items from the demo state'));
    const found = await page.evaluate((d) => ({
      places: Office.placesOf(d).filter((p) => p.kind !== 'help' && !p.act && (!p.shown || p.shown())).map((p) => ({ route: p.route, anchor: p.anchor, what: `${p.kind} ${p.key}` })),
      items: Office.itemsOf(d).map((p) => ({ route: p.route, anchor: p.anchor, what: `item ${p.label}` })),
    }), desk);
    const src = WALK.map((d) => fs.readFileSync(path.join(REPO, 'public', 'desks', d, 'desk.js'), 'utf8')).join('\n');
    const links = [...new Set([...src.matchAll(new RegExp(`['\`](#/${desk}(?:/[a-z0-9/_-]*)?)['\`]`, 'g'))].map((m) => m[1]))]
      .map((route) => ({ route, anchor: null, what: `link ${route}` }));
    const seen = new Set();
    const targets = [...found.places, ...found.items, ...links].filter((x) => !seen.has(`${x.route}|${x.anchor}`) && seen.add(`${x.route}|${x.anchor}`));
    for (const route of new Set(targets.map((x) => x.route))) {
      errors = [];
      await open(`${harness.url}${route}`);
      if (!(await drawn())) fail(`${route} (opened cold): the desk not drawn`);
      await page.waitForTimeout(600);
      for (const e of new Set(errors)) fail(`${route} (opened cold): ${e}`);
      res.tested++;
    }
    for (const x of targets.filter((t) => t.anchor)) {
      errors = [];
      await open(`${harness.url}#/`);
      await page.waitForFunction(() => window.Office && Office.goToPlace && document.querySelector('#sso-desk'), null, { timeout: 8000 }).catch(() => {});
      await page.evaluate((t) => Office.goToPlace({ desk: t.desk, route: t.route, anchor: t.anchor, hired: true, label: t.what }), { ...x, desk });
      if (!(await drawn())) fail(`${x.what} → ${x.route}: the desk not drawn`);
      const there = await page.waitForFunction((a) => {
        const q = (s) => document.querySelector(s);
        const v = String(a).replace(/["\\]/g, '\\$&');
        const n = q(`[data-place="${v}"]`) || q(`[data-id="${v}"]`);
        return n && n.getClientRects().length > 0;
      }, x.anchor, { timeout: 6000 }).then(() => true, () => false);
      if (!there) fail(`${x.what} → ${x.route}: «${x.anchor}» not there`);
      for (const e of new Set(errors)) fail(`${x.what} → ${x.route}: ${e}`);
      res.tested++;
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await ctx.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ a pair's address and the USO network (2026-10-23)
// The first real pairing: both blocks carried the LAN, the pair reached neither way. Accept, in the network, a block with
// a LAN address: this server's USO address by itself (one line), the warning that names the block's address, the
// partner's USO address ticked — the request carries it (their_address), the line shown lets the partner in from there.
// Joining: the wave and the button off, until the network's look gives the address. «Change the address…» from the
// card's hint: the peer of the partner's name picked, the look (try → look) and its outcome said.
async function pairAddress(browser) {
  const res = { route: 'pair address', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const read = (f) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', f), 'utf8'));
  const base = read('caretaker.json');
  const acceptLook = read('post/caretaker.partner_accept.json');
  const lan = { ...acceptLook, partner: { ...acceptLook.partner, address: '192.168.3.20' },
    line: acceptLook.line.replace('from="100.64.0.3"', 'from="192.168.3.20"'), line_match: acceptLook.line,
    usonet: { ...acceptLook.usonet, peer: false, range: false, wait: false, state: 'in', match: { name: 'uso-partnernas', address: '100.64.0.3', online: true, direct: true } } };
  let accepted = null;
  h.setPost('caretaker.partner_accept', (d) => (d.step === 'look' ? lan : (accepted = d, acceptLook)));
  const errors = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-US' });
    const page = await ctx.newPage();
    page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
    const dlg = () => page.evaluate(() => { const d = document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog'); return d ? d.textContent : ''; });
    const lastBtn = '#sso-dialog-foot button:last-child';
    const acceptOpen = async () => {
      await page.goto(`${h.url}#/caretaker/partner`, { waitUntil: 'load' });
      await page.waitForFunction(() => [...document.querySelectorAll('#sso button')].some((b) => /Accept a partner/.test(b.textContent) && !b.disabled), null, { timeout: 15000 });
      await page.evaluate(() => [...document.querySelectorAll('#sso button')].find((b) => /Accept a partner/.test(b.textContent)).click());
      await page.waitForSelector('#sso-dialog textarea', { timeout: 5000 });
      await page.fill('#sso-dialog textarea', 'eyJ2IjoxfQ==');
      await page.click(lastBtn);
      await page.waitForSelector('#sso-dialog .ct-myaddr', { timeout: 5000 });
    };
    // 1. in the network, a block with the LAN: the USO line, the warning with the block's address, the partner's USO address ticked
    await acceptOpen();
    const look = await page.evaluate(() => ({ line: (document.querySelector('#sso-dialog .ct-myaddr .callout strong') || {}).textContent || '',
      warn: [...document.querySelectorAll('#sso-dialog .callout.warn')].map((n) => n.textContent).join(' | '),
      take: !!(document.querySelector('#sso-dialog .ct-outside-take input') || {}).checked,
      fold: !!(document.querySelector('#sso-dialog .ct-myaddr details') || {}).open, picker: !!document.querySelector('#sso-dialog > * > .field select') }));
    res.tested++;
    if (look.line !== 'Over the USO network: 100.64.0.4' || look.fold) fail(`accept, LAN block: not this server's USO address by itself (${JSON.stringify(look)})`);
    if (!/sent 192\.168\.3\.20 — an address outside the USO network/.test(look.warn)) fail(`accept, LAN block: no warning naming the block's address (${look.warn})`);
    if (!look.take) fail('accept, LAN block: the partner\'s USO address is not offered (ticked)');
    await page.click(lastBtn);
    await page.waitForFunction(() => /Write the line and pair/.test((document.querySelector('#sso-dialog-foot') || {}).textContent || ''), null, { timeout: 5000 });
    const line = await page.evaluate(() => (document.querySelector('#sso-dialog pre.code') || {}).textContent || '');
    res.tested++;
    if (!line.includes('from="100.64.0.3"')) fail(`accept, LAN block: the line doesn't let the partner in from its USO address (${line.slice(0, 80)})`);
    await page.check('#sso-dialog label.check input');
    await page.click(lastBtn);
    await page.waitForFunction(() => /Paste this block/i.test((document.querySelector('#sso-dialog') || {}).textContent || '') || document.querySelector('#sso-dialog .ct-pcode'), null, { timeout: 5000 }).catch(() => {});
    res.tested++;
    if (!accepted || accepted.address !== '100.64.0.4' || accepted.port !== 22 || accepted.their_address !== '100.64.0.3' || 'other' in accepted) {
      fail(`accept, LAN block: the request is not the USO address with the partner's USO address (${JSON.stringify(accepted && { address: accepted.address, their: accepted.their_address, other: accepted.other })})`);
    }
    await page.keyboard.press('Escape');

    // 2. joining: the wave, the button off — then the network's look gives the address: the line flips, the button on
    h.setPost('caretaker.partner_accept', (d) => (d.step === 'look' ? { ...lan, usonet: { ...lan.usonet, in: false, address: null, wait: true, state: 'joining', match: null } } : acceptLook));
    await acceptOpen();
    const waiting = await page.evaluate(() => ({ wave: !!document.querySelector('#sso-dialog .ct-net-wait .spin'), off: document.querySelector('#sso-dialog-foot button:last-child').disabled,
      text: (document.querySelector('#sso-dialog .ct-myaddr .callout') || {}).textContent || '' }));
    res.tested++;
    if (!waiting.wave || !waiting.off || !/joining it — a moment/.test(waiting.text)) fail(`accept, joining: no wave, or the button on (${JSON.stringify(waiting)})`);
    const flipped = await page.waitForFunction(() => /Over the USO network: 100\.64\.0\.4/.test((document.querySelector('#sso-dialog .ct-myaddr .callout') || {}).textContent || '')
      && !document.querySelector('#sso-dialog-foot button:last-child').disabled, null, { timeout: 8000 }).then(() => true, () => false);
    res.tested++;
    if (!flipped) fail('accept, joining: the address never came (the dialog didn\'t look at the network)');
    // the fold opened on purpose: the button on, the request says «other»
    await page.keyboard.press('Escape');

    // 3. «Change the address…» from the card's hint: the peer of the partner's name picked, try → look → saved (its door says no yet)
    const pair = { ...base.partners.pairs[0], reachable: false, why: 'unreachable', usonet_match: { name: 'uso-partnernas', address: '100.64.0.3', online: true, direct: true } };
    h.setState('caretaker', { ...base, partners: { ...base.partners, pairs: [pair] } });
    const now = Math.floor(Date.now() / 1000);
    let looks = 0;
    let tried = null;
    const cards = { ...base.partners, pairs: [pair] };
    h.setPost('caretaker.partner_address', (d) => {
      if (d.step === 'try') { tried = d; return { look: { address: d.address, port: d.port, time: now, state: 'looking' }, partners: cards }; }
      if (!tried) return { look: null, partners: cards };          // the dialog's own look when it opens (the pair taken anew)
      looks++;
      return { look: { address: '100.64.0.3', port: 22, time: now, state: looks < 2 ? 'looking' : 'saved', why: 'denied' }, partners: cards };
    });
    await page.goto(`${h.url}#/caretaker/partner?fresh=1`, { waitUntil: 'load' });
    await page.waitForSelector('.ct-switch button', { timeout: 15000 }).catch(() => fail('change: no hint on the card'));
    const hint = await page.evaluate(() => (document.querySelector('.ct-switch') || {}).textContent || '');
    res.tested++;
    if (!/Not reached — PartnerNAS is in the USO network: switch the address to 100\.64\.0\.3/.test(hint)) fail(`change: the card's hint (${hint})`);
    await page.click('.ct-switch button');
    await page.waitForSelector('#sso-dialog .ct-peers input[type=radio]', { timeout: 5000 });
    const picked = await page.evaluate(() => (document.querySelector('#sso-dialog .ct-peers input[type=radio]:checked') || {}).value);
    res.tested++;
    if (picked !== '100.64.0.3') fail(`change: the partner's peer is not picked (${picked})`);
    await page.click(lastBtn);
    const wave = await page.waitForSelector('#sso-dialog .ct-addr-out .spin', { state: 'attached', timeout: 3000 }).then(() => true, () => false);
    const offWhile = await page.evaluate(() => document.querySelector('#sso-dialog-foot button:last-child').disabled);
    res.tested++;
    if (!wave || !offWhile) fail(`change: no wave while it looks, or the button on (${wave}, ${offWhile})`);
    if (!tried || tried.address !== '100.64.0.3' || tried.port !== 22 || tried.id !== pair.id) fail(`change: the try (${JSON.stringify(tried)})`);
    const said = await page.waitForFunction(() => /doesn't let this server in yet/.test((document.querySelector('#sso-dialog .ct-addr-out') || {}).textContent || ''), null, { timeout: 10000 }).then(() => true, () => false);
    const close = await page.evaluate(() => document.querySelector('#sso-dialog-foot button:last-child').textContent);
    res.tested++;
    if (!said || close !== 'Close') fail(`change: the outcome is not said («door says no yet», Close) (${await dlg()})`);
    await page.click(lastBtn);

    // 4. (2026-10-24, nostromo ↔ StedyUnraid) the network card: each name once, its earlier nodes folded and faded under it
    // (one still listed online); the pair reached at its live node: no hint on the card
    h.setState('caretaker', { ...base, partners: { ...base.partners, pairs: [{ ...pair, address: '100.64.0.3', reachable: true, why: null, usonet_match: null }] } });
    await page.goto('about:blank');          // a page loaded anew: its own earlier look of the network (step 2) would be drawn instead
    await page.goto(`${h.url}#/caretaker/partner`, { waitUntil: 'load' });
    await page.waitForSelector('.ct-net .ct-net-older', { state: 'attached', timeout: 15000 }).catch(() => fail('network card: the earlier nodes are not folded under the name'));
    const net = await page.evaluate(() => {
      const rows = [...document.querySelectorAll('.ct-net .row-name')].map((n) => n.textContent);
      const folds = [...document.querySelectorAll('.ct-net details.ct-net-older')];
      return { names: rows.filter((t) => /uso-partnernas/.test(t)).length, folds: folds.map((d) => d.querySelector('summary').textContent), open: folds.some((d) => d.open),
        hint: !!document.querySelector('.ct-switch') };
    });
    res.tested++;
    if (net.names !== 1) fail(`network card: uso-partnernas listed ${net.names} times`);
    if (net.open || !net.folds.includes('2 earlier nodes of this name') || !net.folds.includes('1 earlier node of this server')) fail(`network card: the folds (${JSON.stringify(net.folds)}, open ${net.open})`);
    if (net.hint) fail('card: a «switch the address» hint while the pair answers at its live node');
    await page.click('[data-place="usonet:uso-partnernas"] details.ct-net-older summary');
    const inside = await page.evaluate(() => (document.querySelector('[data-place="usonet:uso-partnernas"] details.ct-net-older[open]') || {}).textContent || '');
    res.tested++;
    if (!/100\.64\.0\.36 · listed as online too/.test(inside) || !/«Machines»/.test(inside)) fail(`network card: the fold's lines (${inside.slice(0, 160)})`);

    // 5. «Start from a partner's copy…» in the network: this server's USO address by itself, the old picker folded; the request carries it
    let started = null;
    h.setPost('caretaker.partner_ticket_start', (d) => (d.step === 'look'
      ? { name: 'Tower', addresses: [{ address: '192.168.1.10', iface: 'br0', private: true }, { address: '100.64.0.4', iface: 'uso-net', private: true, usonet: true }],
        usonet: { in: true, address: '100.64.0.4', port: 22, peers: [], peer: false, range: false, wait: false, state: 'in', match: null } }
      : (started = d, { id: 'a1b2c3d4', block: 'eyJ2IjoxfQ==', partners: base.partners })));
    await page.evaluate(() => [...document.querySelectorAll('#sso button')].find((b) => /Start from a partner/.test(b.textContent)).click());
    await page.waitForSelector('#sso-dialog .ct-myaddr', { timeout: 5000 }).catch(() => fail('ticket start: not this server\'s USO address (no one-line address)'));
    const tline = await page.evaluate(() => ({ line: (document.querySelector('#sso-dialog .ct-myaddr .callout strong') || {}).textContent || '',
      fold: !!(document.querySelector('#sso-dialog .ct-myaddr details') || {}).open, port: [...document.querySelectorAll('#sso-dialog input[type=number]')].some((i) => i.offsetParent) }));
    res.tested++;
    if (tline.line !== 'Over the USO network: 100.64.0.4' || tline.fold || tline.port) fail(`ticket start: ${JSON.stringify(tline)}`);
    await page.click(lastBtn);
    await page.waitForFunction(() => !document.querySelector('#sso-dialog .ct-myaddr'), null, { timeout: 5000 }).catch(() => {});
    res.tested++;
    if (!started || started.address !== '100.64.0.4' || 'other' in started) fail(`ticket start: the request (${JSON.stringify(started)})`);
    await page.keyboard.press('Escape');
    for (const e of [...new Set(errors)]) fail(e);
    await ctx.close();
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ several transfers to a partner at once (engine 2.73)
// A run in its partner step sending two datasets side by side (status.json partner.streams): the run card and the bubble
// say «appdata and 1 more», the bytes of both of the estimate of both, the agent's rate (what the run moved to that
// partner) and the time left - at 1440 and 375 px, nothing scrolls sideways, no page error. A unit still waits without
// its size (an engine without partner.planned[].estimate): the line of the units going on (partnerTotal: the whole step).
async function partnerStreams(browser) {
  const res = { route: 'partner streams', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'backup.json'), 'utf8'));
  const now = Math.floor(Date.now() / 1000);
  const p0 = base.partners[0];
  const id = p0.id;
  const streams = [{ id, unit: 'share:appdata', since: now - 120, bytes: 3 * 1024 ** 3, estimate: 8 * 1024 ** 3 }, { id, unit: 'share:domains', since: now - 60, bytes: 1024 ** 3, estimate: 2 * 1024 ** 3 }];
  h.setState('backup', { ...base, running: true, holder: { holder: 'backup', mode: 'backup' },
    status: { ...base.status, phase: 'partner', result: 'running', started: now - 300, finished: 0,
      partner: { partners: [{ id, name: p0.name }], planned: ['place', 'share:appdata', 'share:domains', 'share:isos'].map((unit) => ({ id, unit })), current: streams[0], streams,
        done: [{ id, unit: 'place', snap: 'uso-backup-20261024-0200', from: null, bytes: 1024 ** 2, seconds: 3, mbit: 2.8, resumed: false }], skipped: [], failed: [], interrupted: null, interrupted_all: [] } },
    partners: [{ ...p0, current: { unit: 'share:appdata', since: now - 120, bytes: 4 * 1024 ** 3, estimate: 10 * 1024 ** 3, units: ['share:appdata', 'share:domains'], rate: 120 * 1024 ** 2, eta: 600 } }, ...base.partners.slice(1)] });
  try {
    for (const width of [1440, 375]) {
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      const page = await ctx.newPage();
      const errors = [];
      page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
      page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
      await page.goto(`${h.url}#/backup`, { waitUntil: 'load' });
      const ok = await page.waitForFunction(() => /appdata and 1 more/.test((document.querySelector('#sso') || {}).innerText || ''), null, { timeout: 15000 }).then(() => true, () => false);
      res.tested++;
      const words = await page.evaluate(() => (document.querySelector('#sso') || {}).innerText || '');
      if (!ok) fail(`${width} px: «appdata and 1 more» nowhere on the page`);
      const line = words.split('\n').find((l) => /^To .+: appdata and 1 more/.test(l)) || '';
      res.tested++;
      if (!/4(\.0)? GB of ~10(\.0)? GB/.test(line) || !/120 MB\/s/.test(line) || !/about 10 min left/.test(line)) fail(`${width} px: the run card's line is not both transfers with the rate and the time left (${JSON.stringify(line)})`);
      res.tested++;
      if (!/sending appdata and 1 more to /.test(words)) fail(`${width} px: the bubble doesn't say both transfers`);
      const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
      res.tested++;
      if (wide) fail(`${width} px: the page scrolls sideways`);
      for (const e of errors) fail(`${width} px: ${e}`);
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ the whole partner step in bytes (2026-12-19)
// A run in its partner step with two big units still waiting (tests/ui/states/backup-partner-total.json over backup.json:
// status.json partner.planned[].estimate, proposed for the engine): the run card says all that left of about all of it
// («128 GB of ~2.3 TB in all», never the two units going on alone), the rate, the time left for all of it (about 9 h) and
// the bar's time left (about 9 h, the run's end) without «plus the step to the partner» - at 1440 and 375 px, nothing scrolls sideways, no page error.
async function partnerTotal(browser) {
  const res = { route: 'partner total', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const read = (f) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', f), 'utf8'));
  const base = read('backup.json');
  const o = read('backup-partner-total.json');
  const now = Math.floor(Date.now() / 1000);
  const p0 = base.partners[0];
  const id = p0.id;
  const withId = (xs) => xs.map((x) => ({ id, ...x }));
  const streams = withId(o.status.partner.streams).map((x, i) => ({ ...x, since: now - 600 + i * 60 }));
  h.setState('backup', { ...base, running: true, holder: { holder: 'backup', mode: 'backup' },
    status: { ...base.status, ...o.status, started: now - 3600,
      partner: { ...o.status.partner, partners: [{ id, name: p0.name }], planned: withId(o.status.partner.planned), done: withId(o.status.partner.done), current: streams[0], streams } },
    partners: [{ ...p0, current: { ...o.current, since: now - 600 } }, ...base.partners.slice(1)] });
  try {
    for (const width of [1440, 375]) {
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      const page = await ctx.newPage();
      const errors = [];
      page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
      page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
      await page.goto(`${h.url}#/backup`, { waitUntil: 'load' });
      const ok = await page.waitForFunction(() => /in all \(/.test((document.querySelector('#sso') || {}).innerText || ''), null, { timeout: 15000 }).then(() => true, () => false);
      res.tested++;
      const words = await page.evaluate(() => (document.querySelector('#sso') || {}).innerText || '');
      if (!ok) fail(`${width} px: no «… in all» line on the page`);
      const line = words.split('\n').find((l) => /^To .+: now appdata and 1 more/.test(l)) || '';
      res.tested++;
      if (!/ — 128 GB of ~2\.3 TB in all \(2 of 6 done\)/.test(line) || !/71 MB\/s/.test(line) || !/about 9 h \d+ min left/.test(line)) fail(`${width} px: the run card's line is not all of the partner step with the rate and its time left (${JSON.stringify(line)})`);
      res.tested++;
      if (/plus the step to the partner/.test(words) || !/\d+ % · (9|1\d) h \d+ min left/.test(words)) fail(`${width} px: the run's bar is not the whole time with the partner step (${JSON.stringify(words.split('\n').filter((l) => / % · |Done at about/.test(l)))})`);
      const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
      res.tested++;
      if (wide) fail(`${width} px: the page scrolls sideways`);
      for (const e of errors) fail(`${width} px: ${e}`);
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ backup targets and the USB wizard (2.0.0)
// Mr. Backupsy's «Targets» against the stub states (no disk anywhere): the overview's tile «Targets» (n / m up to date)
// and its old route #/backup/kopia; the setup's step with a row per target (not plugged in, its repository missing);
// «Add target…» → USB disk: the disks that may be formatted as radios (one here), the others with their reason
// (a leftover while the agent doesn't allow it, a foreign NTFS disk, a stick, one asleep with «Wake and look» - only that
// disk's hint sent); the mode «Kopia (encrypted)» only, «unencrypted (files)» greyed; the facts; «Format» only after the
// tick - the request names that disk, its hint, Kopia, no leftover word; the progress until done, then straight on to the
// Consultant's repository for that target (#/advisor/repo/<id>: only the password, `target` sent, the recovery sheet's
// way back to «Targets»). A leftover allowed: its own sentence, leftover_ok sent. «Remove target…»: «not wiped», the id sent.
async function usbWizard(browser) {
  const res = { route: 'usb wizard', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const read = (f) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', f), 'utf8'));
  const disks = read('post/backup.target_disks.json');
  const adv = read('advisor.json');
  const kx = adv.externals.kopia;
  // the Consultant's kept state is from before the formatting (it never asks him to look): only a new look knows the
  // new target (review B1) - the page must ask for one, a kept state alone ends in «doesn't wait (any more)»
  const advWith = (fresh) => ({ ...adv, externals: { ...adv.externals, kopia: { ...kx, running: true,
    kopia: { ...kx.kopia, targets_waiting: fresh ? [...kx.kopia.targets_waiting, { id: '0badc0de', name: 'Expansion HDD', kind: 'usb' }] : kx.kopia.targets_waiting } } } });
  h.setState('advisor', ({ fresh }) => advWith(fresh));
  let repoReq = null;
  h.setPost('advisor.kopia_repo', (d) => { repoReq = d; return { facts: { server: 'Tower', target: '0badc0de', target_name: 'Expansion HDD', target_kind: 'usb', storage: 'filesystem',
    path: '/uso-targets/0badc0de/kopia', disk: { label: 'USO-0bad', folder: 'kopia' }, repo: 'a1b2c3d4e5f60718', client: 'root@kopia', time: Math.floor(Date.now() / 1000) } }; });
  const posted = (action) => h.posts.filter((x) => x.action === action).map((x) => x.data);
  try {
    for (const width of [1440, 375]) {
      const at = `${width} px`;
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      const page = await ctx.newPage();
      const errors = [];
      page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
      page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
      const dlg = () => page.evaluate(() => { const d = document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog'); return d ? d.innerText : ''; });
      const waitDlg = (re, ms = 8000) => page.waitForFunction((src) => new RegExp(src).test((document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || ''), re.source, { timeout: ms })
        .then(() => true, () => false);
      const lastBtn = '#sso-dialog-foot button:last-child';
      // nothing wider than the window: the page, and in an open dialog nothing that runs out of it
      const wide = async (what) => { res.tested++; const w = await page.evaluate(() => {
        const d = document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog');
        const r = d && d.getBoundingClientRect();
        return { page: document.documentElement.scrollWidth > window.innerWidth + 1,
          out: r ? [...d.querySelectorAll('*')].filter((e) => { const b = e.getBoundingClientRect(); return b.width && b.right > r.right + 1; }).map((e) => `${e.tagName}.${e.className}`).slice(0, 3) : [] };
      }); if (w.page || w.out.length) fail(`${at}, ${what}: wider than the window (${JSON.stringify(w)})`); };
      const addOpts = () => page.evaluate(() => [...document.querySelectorAll('#sso-dialog .bk-target-opt')].map((n) => [n.tagName, n.getAttribute('href'), n.querySelector('strong').textContent]));
      const openDisks = async () => {           // a new visit: «Add target…» → USB disk → the list
        await page.goto('about:blank');
        await page.goto(`${h.url}#/backup/setup/targets`, { waitUntil: 'load' });
        await page.waitForFunction(() => [...document.querySelectorAll('#sso-desk button')].some((b) => /^Add target/.test(b.textContent)), null, { timeout: 15000 });
        await page.click('#sso-desk button:has-text("Add target")');
        await page.click('#sso-dialog .bk-target-opt >> nth=0');
        return waitDlg(/Other disks|Can become a backup target/);
      };
      const pickDisk = async (name) => { await page.click(`#sso-dialog label.bk-tw-disk:has-text("${name}") input`); await page.click(lastBtn); return waitDlg(/What will be formatted/); };

      // the overview: the tile «Targets» and the old route
      await page.goto(`${h.url}#/backup/kopia`, { waitUntil: 'load' });
      const tile = await page.waitForFunction(() => /\d \/ 3 up to date/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).then(() => true, () => false);
      res.tested++;
      if (!tile) fail(`${at}: the tile «Targets» doesn't say «n / 3 up to date»`);
      const shown = await page.evaluate(() => [...document.querySelectorAll('#sso-desk [data-sections-body] .section-head')].map((n) => n.innerText.split('\n').filter((l) => !/All$/.test(l.trim()))[0] || ''));       // a phone's head starts with «◂ All»
      res.tested++;
      if (shown.length !== 1 || !/^Targets/.test(shown[0] || '')) fail(`${at}: #/backup/kopia doesn't show the section «Targets» alone (${JSON.stringify(shown)})`);
      await wide('the overview\'s «Targets»');

      // the setup's step
      await page.goto(`${h.url}#/backup/setup/targets`, { waitUntil: 'load' });
      const step = await page.waitForFunction(() => [...document.querySelectorAll('#sso-desk button')].some((b) => /^Add target/.test(b.textContent)), null, { timeout: 15000 }).then(() => true, () => false);
      const words = await page.evaluate(() => (document.querySelector('#sso-desk') || {}).innerText || '');
      res.tested++;
      if (!step || !/USB-Disk WD/.test(words) || !/Seagate \(Keller\)/.test(words) || !/not plugged in/.test(words) || !/needs its repository/.test(words)) {
        fail(`${at}: the step «Targets» lacks its rows (WD, Seagate not plugged in, its repository missing) or «Add target…»`);
      }
      if (!/Newly plugged in: Expansion HDD/.test(words)) fail(`${at}: the newly plugged disk is not said`);
      await wide('step «Targets»');
      // the bar «n proposals»: at the page's end it hides nothing of the step
      await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
      await page.waitForTimeout(250);
      const under = await page.evaluate(() => {
        const bar = document.querySelector('.selbar');
        if (!bar) return null;
        const r = bar.getBoundingClientRect();
        return [...document.querySelectorAll('#sso-desk p, #sso-desk small, #sso-desk button, #sso-desk .row, #sso-desk label')].filter((e) => { const b = e.getBoundingClientRect();
          return b.width && b.height && b.bottom > r.top && b.top < r.bottom && b.right > r.left && b.left < r.right; }).map((e) => e.textContent.trim().slice(0, 40));
      });
      res.tested++;
      if (!under || under.length) fail(`${at}: the bar lies over the step «Targets» at the page's end, or there is none (${JSON.stringify(under)})`);
      await page.evaluate(() => window.scrollTo(0, 0));

      // «Add target…» → USB disk → the disks
      await page.click('#sso-desk button:has-text("Add target")');
      await waitDlg(/Another office/);
      const opts = await addOpts();
      res.tested++;       // only what really adds a target (review Q4: no cloud, no network folder yet)
      if (JSON.stringify(opts.map((o) => o[2])) !== JSON.stringify(['USB disk', 'Another office (partner)']) || opts[1][1] !== '#/caretaker') fail(`${at}: «Add target…» options (${JSON.stringify(opts)})`);
      await page.click('#sso-dialog .bk-target-opt >> nth=0');
      const listed = await waitDlg(/Can become a backup target/);
      const d1 = await dlg();
      const radios = await page.evaluate(() => [...document.querySelectorAll('#sso-dialog input[name=bk-tw-disk]')].map((r) => [r.checked, r.closest('label').innerText.split('\n')[0]]));
      res.tested++;
      // two can: the blank one and the leftover (its own sentence, never «empty») - so none is picked unasked
      if (!listed || radios.length !== 2 || radios.some((r) => r[0]) || !/Expansion HDD/.test(radios[0][1]) || !/My Passport/.test(radios[1][1])) fail(`${at}: the disks to pick (${JSON.stringify(radios)})`);
      const oldRow = await page.evaluate(() => ([...document.querySelectorAll('#sso-dialog label.bk-tw-disk')].find((l) => /My Passport/.test(l.innerText)) || {}).innerText || '');
      res.tested++;
      if (!/the disk is not blank/.test(oldRow) || /\bempty\b/i.test(oldRow)) fail(`${at}: the leftover's row (${oldRow.slice(0, 200)})`);
      const a11y = await page.evaluate(() => { const g = document.querySelector('#sso-dialog fieldset'); return [!!g, g && g.querySelector('legend') ? g.querySelector('legend').textContent : '', g ? g.querySelectorAll('input[type=radio]').length : 0]; });
      res.tested++;
      if (!a11y[0] || !a11y[1] || a11y[2] !== 2) fail(`${at}: the disks are no named radio group (${JSON.stringify(a11y)})`);
      res.tested++;
      if (!/the office does not format this disk/.test(d1) || !/Found: a file system \(ntfs\) «Fotos»/.test(d1)
        || !/A USB stick or memory card/.test(d1) || !/The disk is asleep/.test(d1) || !/not against fire, theft/.test(d1)) fail(`${at}: the other disks' reasons or the honest sentence missing (${d1.slice(0, 400)})`);
      // «Wake and look»: only that disk's hint
      const before = posted('backup.target_disks').length;
      // what the waiting line says meanwhile (found on a real server: «a sleeping disk is not woken» while it wakes one)
      await page.evaluate(() => { window.__twWait = []; const o = new MutationObserver(() => document.querySelectorAll('#sso-dialog .callout.running').forEach((n) => window.__twWait.push(n.textContent)));
        o.observe(document.querySelector('#sso'), { childList: true, subtree: true }); window.__twObs = o; });
      await page.click('#sso-dialog button:has-text("Wake and look")');
      await waitDlg(/Can become a backup target/);
      const woke = posted('backup.target_disks').slice(before);
      res.tested++;
      if (!woke.length || woke[woke.length - 1].wake !== true || woke[woke.length - 1].hint !== 'usb-3c4d5e6f7081') fail(`${at}: «Wake and look» didn't send that disk's hint (${JSON.stringify(woke)})`);
      const waitSaid = await page.evaluate(() => { window.__twObs.disconnect(); return window.__twWait; });
      res.tested++;
      if (!waitSaid.some((x) => /Waking the disk/.test(x)) || waitSaid.some((x) => /not woken/.test(x))) fail(`${at}: «Wake and look» waits with the wrong words (${JSON.stringify(waitSaid.slice(0, 3))})`);
      await wide('the disks');
      // Next → the facts, the mode, the word. First the other disk, then Back: its name never stays for this one (S4)
      await pickDisk('My Passport');
      const nameA = await page.inputValue('#bk-tw-name');
      const dA = await dlg();
      await wide('the confirmation');
      await page.click('#sso-dialog-foot button:first-child');
      await waitDlg(/Can become a backup target/);
      await pickDisk('Expansion HDD');
      const nameB = await page.inputValue('#bk-tw-name');
      // «What will be formatted»: key/value rows, never the dialog's stacked list (found on a real server, 2026-12-14: label above
      // value, far apart) - on a wide screen each label beside its value, on a phone the pairs close together; Unraid's bare dl rules are in the frame
      const kv = await page.evaluate(() => { const d = document.querySelector('#sso-dialog .bk-tw dl.kv'); if (!d) return null;
        const dt = d.querySelector('dt').getBoundingClientRect(), dd = d.querySelector('dd').getBoundingClientRect();
        return { display: getComputedStyle(d).display, beside: Math.abs(dt.top - dd.top) < 3 && dd.left > dt.right, apart: dd.top - dt.bottom, perRow: d.getBoundingClientRect().height / d.querySelectorAll('dt').length }; });
      res.tested++;
      if (!kv || kv.display !== 'grid' || (width > 640 ? !kv.beside || kv.perRow > 40 : kv.apart > 6 || kv.perRow > 70)) fail(`${at}: «What will be formatted» isn't drawn as rows (${JSON.stringify(kv)})`);
      res.tested++;
      if (nameA !== 'My Passport 25E2' || nameB !== 'Expansion HDD') fail(`${at}: «Back» and another disk - the proposed names (${nameA} / ${nameB})`);
      res.tested++;
      if (!/no partition, no file system recognised/.test(dA) || /On it now\s+nothing/.test(dA)) fail(`${at}: the leftover's facts say «nothing» is on it (${dA.slice(0, 300)})`);
      res.tested++;
      if (await page.evaluate(() => !document.querySelector('#sso-dialog label[for="bk-tw-name"]'))) fail(`${at}: the name's label isn't its input's`);
      // a name the user typed stays, whatever disk
      await page.fill('#bk-tw-name', 'Cellar');
      await page.click('#sso-dialog-foot button:first-child');
      await waitDlg(/Can become a backup target/);
      await pickDisk('My Passport');
      const typed = await page.inputValue('#bk-tw-name');
      res.tested++;
      if (typed !== 'Cellar') fail(`${at}: a typed name is lost with another disk (${typed})`);
      // Escape, and a new wizard: the old pick and name are gone
      await page.keyboard.press('Escape');
      await openDisks();
      const kept = await page.evaluate(() => document.querySelectorAll('#sso-dialog input[name=bk-tw-disk]:checked').length);
      await pickDisk('Expansion HDD');
      res.tested++;
      if (kept || (await page.inputValue('#bk-tw-name')) !== 'Expansion HDD') fail(`${at}: a new wizard starts with the last one's pick or name`);
      const d2 = await dlg();
      await wide('the confirmation of the blank disk');
      const modes = await page.evaluate(() => [...document.querySelectorAll('#sso-dialog input[name=bk-tw-mode]')].map((r) => [r.checked, r.disabled]));
      const off = await page.evaluate(() => document.querySelector('#sso-dialog-foot button:last-child').disabled);
      res.tested++;
      if (JSON.stringify(modes) !== JSON.stringify([[true, false], [false, false]])) fail(`${at}: the mode - Kopia picked, files to choose (${JSON.stringify(modes)})`);
      res.tested++;
      if (!/Serial number/.test(d2) || !/NAAB1234/.test(d2) || !/Everything on this disk will be deleted/.test(d2) || !/only the backup place so far/.test(d2) || /not yet available/.test(d2) || !off) fail(`${at}: the facts, the warning or «Format» on before the tick (${d2.slice(0, 300)})`);
      await page.check('#sso-dialog .bk-tw-word input');
      // refused: the message stays in this dialog, nothing closes, nothing goes on
      h.setPost('backup.target_format', () => ({ ok: false, error: { key: 'target_format_changed', params: {} } }));
      await page.click(lastBtn);
      const refused = await waitDlg(/The disk is no longer what was shown here/);
      res.tested++;
      if (!refused || !/What will be formatted/.test(await dlg())) fail(`${at}: a refused formatting (${(await dlg()).slice(0, 200)})`);
      h.setPost('backup.target_format', null);
      await page.click(lastBtn);
      const done = await waitDlg(/is ready/, 15000);
      const fmt = posted('backup.target_format').pop() || {};
      res.tested++;
      if (fmt.disk !== 'k-expansion' || fmt.hint !== 'usb-0c1d2e3f4a5b' || fmt.mode !== 'kopia' || fmt.leftover_ok !== false || fmt.wipe_uso !== false || !fmt.name) fail(`${at}: the format request (${JSON.stringify(fmt)})`);
      res.tested++;
      if (!done || !/Create the repository/.test(await page.evaluate(() => (document.querySelector('#sso-dialog-foot') || {}).textContent || ''))) fail(`${at}: no «ready» with the way to the repository (${(await dlg()).slice(0, 200)})`);
      // «Unencrypted (files)»: both ticks before «Format», the mode sent, no repository afterwards but the first copy
      await page.keyboard.press('Escape');
      await openDisks();
      await pickDisk('Expansion HDD');
      const seenHidden = await page.evaluate(() => { const n = document.querySelector('#sso-dialog .bk-tw-seen'); return !n || n.getClientRects().length === 0; });
      await page.check('#sso-dialog input[name=bk-tw-mode] >> nth=1');
      const goOff = () => page.evaluate(() => document.querySelector('#sso-dialog-foot button:last-child').disabled);
      const df = await dlg();
      await wide('the confirmation, unencrypted');
      await page.check('#sso-dialog .bk-tw-word input');
      const oneTick = await goOff();
      await page.check('#sso-dialog .bk-tw-seen input');
      res.tested++;
      if (!seenHidden || !oneTick || (await goOff()) || !/whoever holds this USB disk can read everything/.test(df) || !/copies only changed files, but each VM as a whole/.test(df) || /copies only changed files/.test(d2)) fail(`${at}: unencrypted - «Format» waits for «Understood» too (hidden for Kopia ${seenHidden}, off with one tick ${oneTick}; ${df.slice(-300)})`);
      const jobF = read('post/backup.target_format_job.json').job;
      h.setPost('backup.target_format_job', () => ({ ok: true, job: { ...jobF, mode: 'files' } }));
      await page.click(lastBtn);
      const doneF = await waitDlg(/The next backup makes the first copy/, 15000);
      const ff = posted('backup.target_format').pop() || {};
      const footF = await page.evaluate(() => (document.querySelector('#sso-dialog-foot') || {}).textContent || '');
      res.tested++;
      if (!doneF || ff.mode !== 'files' || !/Start the first copy now/.test(footF) || /repository/i.test(footF + (await dlg()))) fail(`${at}: an unencrypted disk formatted (${JSON.stringify(ff)}, ${footF}, ${(await dlg()).slice(0, 200)})`);
      h.setPost('backup.target_format_job', null);
      await page.keyboard.press('Escape');
      await openDisks();
      await pickDisk('Expansion HDD');
      await page.check('#sso-dialog .bk-tw-word input');
      await page.click(lastBtn);
      await waitDlg(/is ready/, 15000);
      // straight on to the Consultant: only the password, `target` sent
      await page.click(lastBtn);
      const intro = await waitDlg(/The USB disk «Expansion HDD» is formatted/, 15000);
      res.tested++;
      if (!intro) fail(`${at}: #/advisor/repo/<id> didn't open the target's repository (${(await dlg()).slice(0, 200)})`);
      await page.check('#sso-dialog label.check input');
      await page.click(lastBtn);
      await waitDlg(/Repository password/);
      const fields = await page.evaluate(() => ({ storage: document.querySelectorAll('#sso-dialog input[name=storage]').length, pw: document.querySelectorAll('#sso-dialog input[type=password]').length }));
      res.tested++;
      if (fields.storage !== 0 || fields.pw !== 2) fail(`${at}: the target's form isn't the password alone (${JSON.stringify(fields)})`);
      await page.fill('#sso-dialog input[type=password] >> nth=0', 'correct-horse-battery');
      await page.fill('#sso-dialog input[type=password] >> nth=1', 'correct-horse-battery');
      await page.click(lastBtn);
      await waitDlg(/Backup target/);
      const d3 = await dlg();
      res.tested++;
      if (/restarts once/.test(d3) || !/Expansion HDD/.test(d3)) fail(`${at}: the preview (${d3.slice(0, 300)})`);
      await page.click(lastBtn);
      await waitDlg(/recovery sheet/i);
      const back = await page.evaluate(() => [...document.querySelectorAll('#sso-dialog a')].map((a) => a.getAttribute('href')));
      res.tested++;
      if (!repoReq || repoReq.target !== '0badc0de' || repoReq.mode !== 'create' || !repoReq.secret || repoReq.secret.password !== 'correct-horse-battery') fail(`${at}: the repository request (${JSON.stringify(repoReq && { ...repoReq, secret: !!repoReq.secret })})`);
      if (!back.includes('#/backup/setup/targets')) fail(`${at}: the done dialog has no way back to «Targets» (${JSON.stringify(back)})`);
      repoReq = null;
      // the password is the user's to keep: the setup ends only with «I keep this repository's password» - Close waits
      // for the tick, Escape brings the window back, the tick is told to the agent with the target
      const shut = await page.evaluate(() => document.querySelector('#sso-dialog-foot button:last-child').disabled);
      await page.keyboard.press('Escape');
      const again = await waitDlg(/First tick below that you keep the password/);
      await page.check('#sso-dialog label.check:has-text("I keep this repository\'s password") input');
      await page.click(lastBtn);
      await page.waitForFunction(() => document.querySelector('#sso-dialog-backdrop').hidden, null, { timeout: 8000 }).catch(() => {});
      const said = posted('advisor.kopia_saved').pop() || {};
      res.tested++;
      if (!shut || !again || said.target !== '0badc0de') fail(`${at}: the done dialog closes without «password kept» (close disabled ${shut}, back after Escape ${again}, told ${JSON.stringify(said)})`);
      // his reminder: the note on his page, its dialog, the tick told for «main»
      h.setState('advisor', ({ fresh }) => ({ ...advWith(fresh), kopia_unsaved: posted('advisor.kopia_saved').some((x) => x.target === 'main') ? [] : [{ id: 'main', name: '', t: 1 }, { id: '0badc0de', name: 'Expansion HDD', t: 2 }] }));
      await page.goto('about:blank');
      await page.goto(`${h.url}#/advisor/saved`, { waitUntil: 'load' });
      const rem = await waitDlg(/Kopia's own repository[\s\S]*backup target «Expansion HDD»/);
      const note = await page.evaluate(() => /Not yet said that you keep the password: Kopia's own repository, backup target «Expansion HDD»/.test(document.querySelector('#sso-desk').innerText));
      await wide('the reminder «Password kept?»');
      await page.check('#sso-dialog label.check >> nth=0');
      await page.click(lastBtn);
      await page.waitForFunction(() => document.querySelector('#sso-dialog-backdrop').hidden, null, { timeout: 8000 }).catch(() => {});
      const told = posted('advisor.kopia_saved').pop() || {};
      res.tested++;
      if (!rem || !note || told.target !== 'main') fail(`${at}: the reminder «Password kept?» (dialog ${rem}, note ${note}, told ${JSON.stringify(told)})`);
      h.setState('advisor', ({ fresh }) => advWith(fresh));
      h.posts.splice(0, h.posts.length, ...h.posts.filter((x) => x.action !== 'advisor.kopia_saved'));

      // a leftover (the owner's word of 2026-12-07: allowed after its own sentence and tick), leftover_ok sent
      await openDisks();
      await page.click('#sso-dialog label.bk-tw-disk:has-text("My Passport") input');
      await page.click(lastBtn);
      const left = await waitDlg(/I know this disk is not blank/);
      res.tested++;
      if (!left) fail(`${at}: a leftover allowed - not its own sentence (${(await dlg()).slice(0, 300)})`);
      await page.check('#sso-dialog .bk-tw-word input');
      await page.click(lastBtn);
      await waitDlg(/is ready/, 15000);
      const lf = posted('backup.target_format').pop() || {};
      res.tested++;
      if (lf.disk !== 'k-old' || lf.leftover_ok !== true) fail(`${at}: the leftover's request (${JSON.stringify(lf)})`);
      await page.click('#sso-dialog-foot button:first-child');
      // the switch off (leftover_allowed false): no choice, its reason instead
      h.setPost('backup.target_disks', () => ({ ...disks, leftover_allowed: false }));
      await openDisks();
      const noLeft = await page.evaluate(() => [...document.querySelectorAll('#sso-dialog label.bk-tw-disk')].map((l) => l.innerText.split('\n')[0]));
      res.tested++;
      if (noLeft.length !== 1 || !/Expansion/.test(noLeft[0]) || !/Not empty in the plain sense/.test(await dlg())) fail(`${at}: a leftover not allowed is offered, or its reason missing (${JSON.stringify(noLeft)})`);

      // the office's own disk: whose it is and its last copy named, wipe_uso sent; an unknown owner is no choice
      const uso = (key, model, whose) => ({ ...disks.disks[0], key, model, hint: `usb-${key}`, verdict: { state: 'uso', why: 'marker', found: [], uso: { id: 'c0ffee00', mode: 'kopia', whose, server_name: 'Vault', last_write: 1791000000 } } });
      h.setPost('backup.target_disks', () => ({ ...disks, disks: [uso('k-uso', 'Backup Plus', 'other_server'), uso('k-odd', 'Odd One', 'a_new_kind')] }));
      await openDisks();
      const own = await page.evaluate(() => [...document.querySelectorAll('#sso-dialog label.bk-tw-disk')].map((l) => l.innerText.split('\n')[0]));
      res.tested++;
      if (own.length !== 1 || !/Backup Plus/.test(own[0])) fail(`${at}: the office's disks to pick (${JSON.stringify(own)})`);
      await page.click(lastBtn);
      // … asked what is to happen first (2.0.4): taking it over with its backups chosen, erasing it behind that
      await waitDlg(/What should happen to it/);
      const ask = await page.evaluate(() => [...document.querySelectorAll('#sso-dialog input[name=bk-tw-uso]')].map((r) => [r.checked, r.closest('label').innerText.split('\n')[0]]));
      res.tested++;
      if (JSON.stringify(ask) !== JSON.stringify([[true, 'Take it over with all that is on it'], [false, 'Erase it and set it up anew']])) fail(`${at}: the office's own disk - taking it over isn't first and chosen (${JSON.stringify(ask)})`);
      await page.click('#sso-dialog input[name=bk-tw-uso] >> nth=1');
      await page.click(lastBtn);
      await waitDlg(/What will be formatted/);
      const du = await dlg();
      res.tested++;
      if (!/This disk holds backups of «Vault» \(last copy: (?!never)/.test(du)) fail(`${at}: the office's own disk - whose and its last copy (${du.slice(-400)})`);
      await page.check('#sso-dialog .bk-tw-word input');
      // … and that job fails: its reason, never «ready»
      const job = read('post/backup.target_format_job.json').job;
      h.setPost('backup.target_format_job', () => ({ job: { ...job, result: 'failed', reason: 'target_format_interrupted', reason_params: {}, wiped: false } }));
      await page.click(lastBtn);
      const failed = await waitDlg(/The formatting was stopped/, 15000);
      const uf = posted('backup.target_format').pop() || {};
      res.tested++;
      if (uf.disk !== 'k-uso' || uf.wipe_uso !== true || uf.leftover_ok !== false) fail(`${at}: the office's own disk - the request (${JSON.stringify(uf)})`);
      res.tested++;
      if (!failed || !/Nothing was written/.test(await dlg())) fail(`${at}: a failed job (${(await dlg()).slice(0, 300)})`);
      // no end seen (the job unknown): the state is unknown, never «didn't work»
      h.setPost('backup.target_disks', null);
      h.setPost('backup.target_format_job', () => ({ ok: false, error: { key: 'unknown_target', params: { target: '0badc0de' } } }));
      await openDisks();
      await pickDisk('Expansion HDD');
      await page.check('#sso-dialog .bk-tw-word input');
      await page.click(lastBtn);
      const unknown = await waitDlg(/The state is unknown/, 15000);
      res.tested++;
      if (!unknown || /No backup target was created/.test(await dlg())) fail(`${at}: a job with no end seen (${(await dlg()).slice(0, 300)})`);
      // hidden while it runs: no dialog comes back by itself
      h.setPost('backup.target_format_job', () => ({ job: { ...job, result: 'running', stage: 'mkfs', finished: null } }));
      await openDisks();
      await pickDisk('Expansion HDD');
      await page.check('#sso-dialog .bk-tw-word input');
      await page.click(lastBtn);
      await waitDlg(/Formatting/);
      const live = await page.evaluate(() => { const n = document.querySelector('#sso-dialog [aria-live]'); return n ? n.textContent : ''; });
      await page.click('#sso-dialog-foot button:has-text("Hide")');
      await page.waitForTimeout(2600);
      res.tested++;
      if (!live || (await dlg())) fail(`${at}: hiding the progress (${JSON.stringify(live)}, ${(await dlg()).slice(0, 120)})`);
      h.setPost('backup.target_format_job', null);

      // «Remove target…»
      await page.goto('about:blank');
      await page.goto(`${h.url}#/backup/setup/targets`, { waitUntil: 'load' });
      await page.waitForFunction(() => [...document.querySelectorAll('#sso-desk button')].some((b) => /^Remove target/.test(b.textContent)), null, { timeout: 15000 });
      await page.click('#sso-desk [data-place="target:deadbeef"] button:has-text("Remove target")');
      const rm = await waitDlg(/not wiped/);
      await page.click(lastBtn);
      await page.waitForTimeout(500);
      const rq = posted('backup.target_remove').pop() || {};
      res.tested++;
      if (!rm || rq.id !== 'deadbeef') fail(`${at}: «Remove target…» (${JSON.stringify(rq)})`);
      for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ the wait's wave never on the page's content (2026-10-25)
// core.js busyPlace(): an action waiting for its answer showed a large wave at the window's middle - on Ms. Snapshotini's
// disk card it sat on «Tour, reading them too» like a broken button. Now, on several pages at both widths and themes:
//   - a wait at the page's top: the slim wave shows (not the pill), inside the window, on no control, row or words
//     (beside the desk head it may stand in the window's middle: nothing there);
//   - a dialog's button that posts: the wave in the dialog's foot, on none of the dialog's controls or words;
//   - deep in the page, nothing free: the pill at the top, in the window, never at the middle (savingWave() looks closer);
//   - a button that waves itself (the disk card's «Tour, reading them too»): no other wave - until it leaves the window;
//   - the wait over: the mark gone.
const BUSY_ROUTES = ['snapshot', 'backup', 'restore', 'caretaker', 'cleanup/tidy', 'logs', 'advisor', 'jack', 'moverelli', 'watchman', 'hippocrash'];   // every desk
async function busyMark(browser) {
  const res = { route: 'busy mark', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const snap = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'snapshot.json'), 'utf8'));
  (snap.zfs.pools || []).forEach((p) => { if (p.array) p.asleep = true; });
  snap.zfs.asleep = (snap.zfs.pools || []).filter((p) => p.array).map((p) => p.name);
  h.setState('snapshot', snap);
  h.setPost('snapshot.scan', () => ({ state: snap }));
  // where the mark is and what lies under it (#sso-busy itself left out; in a dialog only the dialog's own)
  const look = () => {
    const shield = document.getElementById('sso-busy');
    const w = shield && shield.firstElementChild;
    if (!shield || getComputedStyle(shield).display === 'none') return { shown: false };
    if (!w || w.hidden) return { shown: true, wave: false };
    const r = w.getBoundingClientRect();
    shield.style.display = 'none';
    const scope = Office.dialogOpen() ? document.getElementById('sso-dialog') : document.getElementById('sso');
    const under = [...scope.querySelectorAll('button, a, input, select, textarea, summary, label, .row, .unfolds, .chip, h1, h2, h3, p, li, td, th, pre')]
      .filter((e) => { const b = e.getBoundingClientRect(); return b.width && b.height && b.left < r.right && b.right > r.left && b.top < r.bottom && b.bottom > r.top; })
      .map((e) => `${e.tagName.toLowerCase()}${e.className ? '.' + String(e.className).split(' ')[0] : ''} «${(e.textContent || '').trim().slice(0, 30)}»`);
    shield.style.display = 'block';
    const mid = r.left < innerWidth * 0.6 && r.right > innerWidth * 0.4 && r.top < innerHeight * 0.6 && r.bottom > innerHeight * 0.4;
    return { shown: true, wave: true, corner: w.classList.contains('busy-pill'), under, mid, inside: r.left >= 0 && r.top >= 0 && r.right <= document.documentElement.clientWidth && r.bottom <= innerHeight,
      box: [r.left, r.top, r.width, r.height].map(Math.round).join(',') };
  };
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        // the actions this check starts wait 2.5 s for their answer
        await page.route('**/api.php', async (r) => {
          let a = '';
          try { a = JSON.parse(r.request().postData() || '{}').a || ''; } catch (e) { /* not ours */ }
          if (/^(snapshot\.scan|uc\.slow)$/.test(a)) await new Promise((ok) => setTimeout(ok, 2500));
          await r.continue().catch(() => {});
        });
        const at = `${theme} ${width}`;
        let m;
        for (const route of BUSY_ROUTES) {
          await page.goto(`${h.url}#/${route}`, { waitUntil: 'load' });
          await page.waitForFunction(() => window.Office && Office.current && document.querySelector('#sso-desk .section, #sso-desk section, #sso-desk .box'), null, { timeout: 15000 }).catch(() => {});
          await page.waitForTimeout(600);
          // at the top: the slim wave on nothing
          await page.evaluate(() => { window.scrollTo(0, 0); Office.busy('uc', true); });
          await page.waitForTimeout(600);
          m = await page.evaluate(look);
          res.tested++;
          if (!m.shown || !m.wave) fail(`${route} ${at}: a wait at the top shows no wave`);
          else if (m.corner || m.under.length || !m.inside) fail(`${route} ${at}: the wave at the top (${m.box}${m.corner ? ', the pill' : ''}) lies on ${m.under.join(', ') || 'the window\'s edge'}`);
          // deep in the page: somewhere in the window, never at the middle
          await page.evaluate(() => window.scrollTo(0, (document.documentElement.scrollHeight - innerHeight) / 2));
          await page.waitForTimeout(300);
          m = await page.evaluate(look);
          res.tested++;
          if (!m.shown || !m.wave || !m.inside || m.mid || (!m.corner && m.under.length)) fail(`${route} ${at}: deep in the page the wave is ${!m.wave ? 'missing' : `at ${m.box}${m.under && m.under.length ? ` on ${m.under.join(', ')}` : ''}`}`);
          await page.evaluate(() => Office.busy('uc', false));
          await page.waitForTimeout(100);
          m = await page.evaluate(look);
          res.tested++;
          if (m.shown) fail(`${route} ${at}: the mark stays after the wait`);
          // a dialog's button that posts: the wave in its foot
          await page.evaluate(() => { window.scrollTo(0, 0); Office.dialog({ title: 'Wait', body: 'A moment.', buttons: [{ text: 'Cancel' }, { text: 'Go on', kind: 'primary', act: () => Office.api.post('uc.slow', {}) }] }); });
          await page.click('#sso-dialog-foot button:last-child');
          await page.waitForTimeout(700);
          m = await page.evaluate(look);
          const foot = await page.evaluate(() => { const r = document.getElementById('sso-dialog-foot').getBoundingClientRect(); const w = document.querySelector('#sso-busy span').getBoundingClientRect(); return w.top >= r.top && w.bottom <= r.bottom && w.left >= r.left && w.right <= r.right; });
          res.tested++;
          if (!m.wave || m.corner || !foot || m.under.length) fail(`${route} ${at}: a dialog's wait - the wave ${!m.wave ? 'is missing' : `at ${m.box}${!foot ? ', not in the foot' : ''}${m.under.length ? ` on ${m.under.join(', ')}` : ''}`}`);
          await page.waitForFunction(() => getComputedStyle(document.getElementById('sso-busy')).display === 'none', null, { timeout: 6000 }).catch(() => fail(`${route} ${at}: the dialog's wait never ended`));
          await page.evaluate(() => { if (Office.dialogOpen() && Office.closeDialog) Office.closeDialog(); });
          await page.keyboard.press('Escape');
        }
        // the disk card's «Tour, reading them too» waves itself: no other wave while it is in sight
        await page.goto(`${h.url}#/snapshot`, { waitUntil: 'load' });
        await page.waitForTimeout(1200);
        const tour = await page.evaluate(() => {
          const b = document.querySelector('.sp-disks .card-foot button');
          if (!b) return false;
          b.scrollIntoView({ block: 'center' });
          b.click();
          return true;
        });
        res.tested++;
        if (!tour) fail(`snapshot ${at}: no «Tour, reading them too» on the disk card (the stub's array asleep)`);
        else {
          await page.waitForTimeout(800);
          m = await page.evaluate(look);
          const own = await page.evaluate(() => { const s = document.querySelector('.sp-disks .card-foot button.running .spin'); return !!s && s.getBoundingClientRect().width > 0; });
          if (!own) fail(`snapshot ${at}: the tour's button doesn't wave while the tour runs`);
          if (!m.shown || m.wave) fail(`snapshot ${at}: the tour's button waves - ${!m.shown ? 'no wait at all (clicks not held)' : `another wave at ${m.box}`}`);
          // the button out of sight: the wave comes back
          await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
          await page.waitForTimeout(300);
          const away = await page.evaluate(() => document.querySelector('.sp-disks .card-foot button').getBoundingClientRect().bottom < 0);
          if (away) {
            m = await page.evaluate(look);
            res.tested++;
            if (!m.wave) fail(`snapshot ${at}: the tour's button out of sight - no wave`);
          }
          await page.waitForFunction(() => getComputedStyle(document.getElementById('sso-busy')).display === 'none', null, { timeout: 6000 }).catch(() => fail(`snapshot ${at}: the tour's wait never ended`));
        }
        const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        if (wide) fail(`${at}: the page scrolls sideways`);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ the wave of a saving (2.1.1, 2026-12-31)
// Scrolled down, the wait was a tiny pill in the bottom right corner, hardly seen - after «Save» the same. Now it stands
// beside the pressed button, and where nothing is free a pill of 44 px stands at the top in the middle. On every desk at 1440
// (with a bar like Unraid's that stays at the top) and 390 px, scrolled to the page's foot, a button of the check's own
// under the desk that saves:
//   - as it is, greyed out meanwhile, drawn anew before and after the wave shows: the wave beside it, on no words;
//   - in the selection bar: in the bar, on none of its words or buttons;
//   - in a dialog that stays open: in the dialog; in one that closed already: beside the button that opened it, and with
//     that one gone: the pill, not on Unraid's bar, not on the selection bar;
// then the desks' own ways to save (SAVES), at the place and with the buttons they have.
const SAVES = [
  { route: 'watchman/setup', name: 'a setting on the page', prep: () => { const b = [...document.querySelectorAll('#sso-desk .wm-setup button')].find((x) => x.textContent.trim() === 'Apply' && !x.disabled); b.dataset.uc = '1'; }, press: ['[data-uc]'] },
  { route: 'watchman/setup', name: 'a switch on the page', prep: () => { const c = [...document.querySelectorAll('#sso-desk label input[type=checkbox]')].filter((x) => x.getClientRects().length).pop(); c.closest('label').dataset.uc = '1'; }, press: ['[data-uc] input'] },
  { route: 'moverelli/setup', name: 'the settings', edit: '#sso-desk input[type=number]', prep: () => { const b = [...document.querySelectorAll('#sso-desk button')].find((x) => x.textContent.trim() === 'Apply…'); b.dataset.uc = '1'; }, press: ['[data-uc]', '#sso-dialog-foot button:last-child'] },
  { route: 'backup/setup', name: 'the setup, from the bar', prep: () => { const b = [...document.querySelectorAll('#sso-desk .seg button, #sso-desk button')].filter((x) => x.textContent.trim() === 'off' && !x.disabled && x.getClientRects().length).pop(); b.click(); }, press: ['.selbar-buttons button:last-child', '#sso-dialog-foot button:last-child'] },
  { route: 'cleanup/tidy', name: 'places left out', prep: () => { const b = [...document.querySelectorAll('#sso-desk button')].find((x) => x.textContent.trim() === 'Leave places out…'); b.dataset.uc = '1'; }, press: ['[data-uc]', '#sso-dialog-foot button:last-child'] },
  { route: 'snapshot', name: 'a schedule', prep: () => { const b = [...document.querySelectorAll('#sso-desk button')].find((x) => x.textContent.trim().startsWith('Hourly appdata')); b.dataset.uc = '1'; }, press: ['[data-uc]', '#sso-dialog-foot button:last-child'] },
  { route: 'hippocrash', name: 'the schedule', prep: () => { const b = [...document.querySelectorAll('#sso-desk button')].find((x) => x.textContent.trim() === 'Schedule…'); b.dataset.uc = '1'; }, press: ['[data-uc]', '#sso-dialog-foot button:last-child'] },
  { route: 'caretaker', name: 'an advice known', prep: () => { const b = [...document.querySelectorAll('#sso-desk button')].filter((x) => x.textContent.trim() === 'I know, thanks').pop(); b.dataset.uc = '1'; }, press: ['[data-uc]'] },
];
async function savingWave(browser) {
  const res = { route: 'saving wave', theme: 'dark', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  // the wave: beside which button, on whose words; the pill: where
  const look = (sel) => {
    const shield = document.getElementById('sso-busy');
    const w = shield && shield.firstElementChild;
    if (!shield || getComputedStyle(shield).display === 'none' || !w) return { shown: false };
    if (w.hidden) return { shown: true, own: true };
    const r = w.getBoundingClientRect(), rect = (e) => (e && e.getClientRects().length ? e.getBoundingClientRect() : null);
    const over = (b) => !!b && b.width > 0 && b.left < r.right && b.right > r.left && b.top < r.bottom && b.bottom > r.top;
    shield.style.display = 'none';
    const scope = Office.dialogOpen() ? document.getElementById('sso-dialog') : document.getElementById('sso');
    const range = document.createRange(), words = [];
    const walk = document.createTreeWalker(scope, NodeFilter.SHOW_TEXT);
    while (walk.nextNode()) {
      const n = walk.currentNode;
      if (!n.data.trim() || !n.parentElement.checkVisibility() || n.parentElement.closest('.selbar') !== (document.elementFromPoint(r.left + 1, r.top + 1) || document.body).closest('.selbar')) continue;
      let cut = null;             // cut off by a list that scrolls or a folded box: not to be seen there
      for (let p = n.parentElement; p && p !== scope && !cut; p = p.parentElement) if (getComputedStyle(p).overflowY !== 'visible' && !over(p.getBoundingClientRect())) cut = p;
      if (cut) continue;
      range.selectNodeContents(n);
      if ([...range.getClientRects()].some(over)) words.push(n.data.trim().slice(0, 30));
    }
    shield.style.display = 'block';
    const b = rect(sel ? document.querySelector(sel) : null), bar = rect(document.querySelector('.selbar')), dlg = Office.dialogOpen() ? rect(document.getElementById('sso-dialog')) : null;
    const menu = rect(document.getElementById('menu'));
    const inside = (o) => !!o && r.left >= o.left && r.right <= o.right && r.top >= o.top && r.bottom <= o.bottom;
    return { shown: true, pill: w.classList.contains('busy-pill'), words, w: Math.round(r.width), box: [r.left, r.top, r.width, r.height].map(Math.round).join(),
      // beside: level with it, and within the reach of a button or two
      beside: !!b && Math.abs((r.top + r.bottom) / 2 - (b.top + b.bottom) / 2) < 3 && (r.left >= b.right ? r.left - b.right < 20 : b.left - r.right < 20 && r.right <= b.left),
      inBar: inside(bar), inDialog: inside(dlg), onDialog: over(dlg), onBar: over(bar), onMenu: over(menu),
      top: r.top >= 0 && r.top < 130 && Math.abs((r.left + r.right) / 2 - document.documentElement.clientWidth / 2) < 3, inWindow: r.left >= 0 && r.top >= 0 && r.right <= innerWidth && r.bottom <= innerHeight };
  };
  const bar = () => { const m = document.createElement('div'); m.id = 'menu'; m.style.cssText = 'position:sticky;top:0;z-index:101;height:44px;background:#333'; document.body.prepend(m); };
  const open = async (width, route) => {
    const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
    let slow = false;
    await page.route('**/api.php', async (r) => {
      if (slow && r.request().method() === 'POST') await new Promise((ok) => setTimeout(ok, 1500));
      await r.continue().catch(() => {});
    });
    await page.goto(`${h.url}#/${route}`, { waitUntil: 'load' });
    await page.waitForFunction(() => window.Office && Office.current && document.querySelector('#sso-desk .section, #sso-desk section, #sso-desk .box'), null, { timeout: 15000 }).catch(() => {});
    await page.waitForTimeout(600);
    if (width >= 768) await page.evaluate(bar);
    return { ctx, page, errors, slowly: (on) => { slow = on; } };
  };
  const over = (page) => page.waitForFunction(() => getComputedStyle(document.getElementById('sso-busy')).display === 'none', null, { timeout: 8000 }).then(() => true, () => false);
  const check = (at, what, m, ok) => {
    res.tested++;
    if (!m.shown || (!m.own && !m.inWindow)) fail(`${at}: ${what} - ${m.shown ? `the wave out of the window (${m.box})` : 'no wave'}`);
    else if (!m.own && !m.pill && m.words.length) fail(`${at}: ${what} - the wave (${m.box}) lies on «${m.words.join('», «')}»`);
    else if (!ok(m)) fail(`${at}: ${what} - ${JSON.stringify(m)}`);
  };
  const beside = (m) => m.beside && !m.pill && m.w >= 26 && !m.onBar;
  const pill = (m) => m.pill && m.top && m.w >= 44 + 2 * 18 && !m.onMenu && !m.onBar && !m.onDialog;
  const desk = async (route, width) => {
    const at = `${route} ${width}`;
    const { ctx, page, errors, slowly } = await open(width, route);
    slowly(true);
    try {
      // the check's own section under the desk: a paragraph, a button that saves, room to be scrolled to
      const put = () => page.evaluate(() => {
        Office.selbar(null);
        document.querySelectorAll('.uc-saving').forEach((x) => x.remove());
        const box = document.createElement('section');
        box.className = 'uc-saving';
        box.innerHTML = '<div style="height:1200px"></div><p>What this setting does.</p><div class="actions"><button type="button" class="btn">Save it</button></div><p>And a line under it.</p>';
        document.getElementById('sso-footer').before(box);
        const save = () => Office.api.post('uc.slow', {});
        const make = () => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn'; b.textContent = 'Save it'; b.onclick = (e) => window.ucSave(e.currentTarget, make); return b; };
        window.ucSave = save;
        window.ucHow = (f) => { window.ucSave = f; };
        box.querySelector('.actions').replaceChildren(make());
        window.ucPost = save;
        window.scrollTo(0, document.documentElement.scrollHeight);
      });
      const btn = '.uc-saving button';
      const press = async (sel = btn) => { await page.click(sel); await page.waitForTimeout(650); };
      await put();
      await press();
      check(at, 'saving, the button as it is', await page.evaluate(look, btn), beside);
      await over(page);
      await page.evaluate(() => ucHow((b) => { b.disabled = true; return ucPost(); }));
      await press();
      check(at, 'saving, the button greyed out', await page.evaluate(look, btn), beside);
      await over(page);
      await put();
      await page.evaluate(() => ucHow((b, make) => { ucPost(); const n = make(); n.disabled = true; b.replaceWith(n); setTimeout(() => { const l = document.createElement('p'); l.textContent = 'Saved a moment ago.'; n.parentElement.before(l); const k = make(); n.replaceWith(k); }, 750); }));
      await press();
      check(at, 'saving, the button drawn anew before the wave', await page.evaluate(look, btn), beside);
      await page.waitForTimeout(450);
      check(at, 'saving, drawn anew again under the wave, a line further down', await page.evaluate(look, btn), beside);
      await over(page);
      await put();
      await page.evaluate(() => { Office.selbar({ title: '2 changes of yours', sub: 'Looked at a moment ago', buttons: [{ text: 'Discard', kind: 'plain' }, { text: 'Save', act: () => { Office.selbar({ title: '2 changes of yours', sub: 'Looked at a moment ago', buttons: [{ text: 'Discard', kind: 'plain', disabled: true }, { text: 'Save', disabled: true }] }); return ucPost(); } }] }); });
      await press('.selbar-buttons button:last-child');
      check(at, 'saving from the selection bar, drawn anew and grey', await page.evaluate(look, '.selbar-buttons button:last-child'), (m) => (m.inBar && !m.pill) || (width < 768 && pill(m)));
      await over(page);
      const ask = (open) => page.evaluate((keep) => Office.dialog({ title: 'Save it?', body: 'A line of words.', buttons: [{ text: 'Cancel' }, { text: 'Yes, save', act: () => { const p = ucPost(); return keep ? p : true; } }] }), open);
      await put();
      await ask(true);
      await press('#sso-dialog-foot button:last-child');
      check(at, 'saving in a dialog that stays open', await page.evaluate(look, null), (m) => m.inDialog && !m.pill);
      await over(page);
      await page.evaluate(() => { if (Office.dialogOpen()) document.querySelector('#sso-dialog-foot button').click(); });
      await page.evaluate(() => ucHow(() => Office.dialog({ title: 'Save it?', body: 'A line of words.', buttons: [{ text: 'Cancel' }, { text: 'Yes, save', act: () => { ucPost(); return true; } }] })));
      await page.click(btn);
      await press('#sso-dialog-foot button:last-child');
      check(at, 'saving, the dialog closed already', await page.evaluate(look, btn), beside);
      await over(page);
      await page.click(btn);
      await page.evaluate(() => { document.querySelector('.uc-saving .actions').remove(); Office.selbar({ title: '2 changes of yours', sub: '', buttons: [{ text: 'Discard', kind: 'plain' }] }); });
      await press('#sso-dialog-foot button:last-child');
      check(at, 'saving, dialog and button gone', await page.evaluate(look, null), pill);
      await over(page);
      const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
      if (wide) fail(`${at}: the page scrolls sideways`);
    } catch (e) { fail(`${at}: ${String(e.message || e).split('\n')[0].slice(0, 200)}`); }
    for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
    await ctx.close();
  };
  const real = async (s, width) => {
    const at = `${s.route} ${width}`;
    const { ctx, page, slowly } = await open(width, s.route);
    try {
      if (s.edit) await page.evaluate((sel) => { const i = [...document.querySelectorAll(sel)].find((x) => x.getClientRects().length); i.value = String(Number(i.value || 0) + 1); i.dispatchEvent(new Event('input', { bubbles: true })); i.dispatchEvent(new Event('change', { bubbles: true })); }, s.edit);
      await page.evaluate(s.prep);
      for (const sel of s.press.slice(0, -1)) { await page.click(sel, { timeout: 5000 }); await page.waitForTimeout(400); }
      slowly(true);
      const n = h.posts.length;
      await page.click(s.press[s.press.length - 1], { timeout: 5000 });
      await page.waitForTimeout(700);
      const m = await page.evaluate(look, s.press[s.press.length - 1]);
      if (process.env.UC_DEBUG) console.log(`${at} ${s.name}: ${JSON.stringify(m)}`);
      if (process.env.UC_SHOTS) await page.screenshot({ path: path.join(process.env.UC_SHOTS, `saving-${s.route.replace('/', '-')}-${s.name.replace(/\W+/g, '-')}-${width}.png`) });
      // its own wave, beside its button (or its line of buttons), in its dialog, or - nothing free there - the pill
      check(at, `saving ${s.name}`, m, (x) => x.own || x.beside || x.inBar || x.inDialog || pill(x) || (!x.pill && !x.onDialog && x.w >= 26));
      await over(page);
      res.tested++;
      if (h.posts.length === n) fail(`${at}: saving ${s.name} - nothing was sent`);
    } catch (e) { fail(`${at}: ${s.name} - ${String(e.message || e).split('\n')[0].slice(0, 200)}`); }
    await ctx.close();
  };
  const work = [];
  for (const width of [1440, 390]) {
    for (const route of [...BUSY_ROUTES, 'backup/setup', 'fanboy']) work.push(() => desk(route, width));
    for (const s of SAVES) work.push(() => real(s, width));
  }
  await Promise.all(Array.from({ length: Math.min(3, opt.jobs) }, async () => { while (work.length) await work.shift()(); }));
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ the panel of one snapshot (round 3 of her page, 2026-12-13)
// Ms. Snapshotini's list: a click on a row unfolds its panel, a click on a mark of the strip opens one under the group's
// head and leaves the group as it is - and neither asks the server anything (no look, no command, no disk). The note: what
// is typed stays through a redraw, «Save» posts it once, the row shows it as text. Both themes, both widths.
async function snapPanel(browser) {
  const res = { route: 'snap panel', theme: 'both', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const state = () => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', 'snapshot-panel.json'), 'utf8'));
  const h = await startHarness({ demo: true, alias: { snapshot: 'snapshot-panel' } });
  const one = state().zfs.snapshots.find((s) => s.src && s.src.by === 'made' && !s.mounts.length && s.ds.includes('/'));
  const words = '<b>before</b> the update';
  h.setPost('snapshot.note', (j) => {
    const st = state();
    for (const s of st.zfs.snapshots) if (s.id === j.id) s.note = j.text;
    return { state: st };
  });
  h.setPost('snapshot.hold', (j) => {
    const st = state();
    for (const s of st.zfs.snapshots) if (s.id === j.id) s.holds = ['unraid-secretary-office'];
    return { state: st };
  });
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });
        const asked = [];
        page.on('request', (r) => { if (r.url().includes('api.php')) asked.push(r.method() === 'POST' ? `POST ${(r.postData() || '').slice(0, 80)}` : r.url().split('?')[1]); });
        await page.goto(`${h.url}#/snapshot/snapshots`, { waitUntil: 'load' });
        const sel = `.row[data-id="${one.id}"]`;
        await page.waitForSelector(sel, { timeout: 15000 });
        await page.waitForTimeout(800);
        const look = () => page.evaluate((q) => {
          const r = document.querySelector(q);
          const g = r && r.closest('.group');
          const seen = (n) => !!n && n.getBoundingClientRect().height > 0;
          return { row: !!r && r.classList.contains('open'), said: r && r.querySelector('.row-name').getAttribute('aria-expanded'), panel: seen(r && r.querySelector('.sp-panel')),
            slot: seen(g && g.querySelector('.sp-slot .sp-panel')), closed: !!g && g.classList.contains('closed'), on: g ? g.querySelectorAll('.timeline circle.on').length : 0,
            acts: r ? [...r.querySelectorAll('.sp-panel-acts button')].map((b) => b.dataset.act).join() : '', wide: document.documentElement.scrollWidth > window.innerWidth + 1 };
        }, sel);
        // her page's own look, as every minute: the list is drawn anew — said so when it isn't (then the checks below say nothing)
        const anew = async () => {
          await page.evaluate((q) => { document.querySelector(q).dataset.old = '1'; return Office.desks.get('snapshot').poll(); }, sel);
          await page.waitForTimeout(200);
          if (await page.evaluate((q) => !!document.querySelector(q).dataset.old, sel)) fail(`${at}: the list wasn't drawn anew — nothing checked`);
        };
        // the row
        asked.length = 0;
        await page.click(`${sel} .row-name`);
        await page.waitForTimeout(700);
        let v = await look();
        res.tested++;
        if (!v.row || v.said !== 'true' || !v.panel || v.acts !== 'files,hold,rename,delete' || v.closed) fail(`${at}: a click on the row doesn't unfold its panel with its four buttons (${JSON.stringify(v)})`);
        if (asked.length) fail(`${at}: opening the panel asked the server: ${asked.join(' · ')}`);
        if (v.wide) fail(`${at}: the page scrolls sideways with the panel open`);
        // the note: typed, the desk drawn anew (the messenger's word), saved
        await page.fill(`${sel} [data-note]`, words);
        await anew();
        const typed = await page.evaluate((q) => { const i = document.querySelector(`${q} [data-note]`); return i && { value: i.value, focus: document.activeElement === i }; }, sel);
        res.tested++;
        if (!typed || typed.value !== words || !typed.focus) fail(`${at}: what was typed is lost once the desk draws itself anew (${JSON.stringify(typed)})`);
        const before = h.posts.length;
        await page.click(`${sel} .sp-note button`);
        await page.waitForTimeout(500);
        const sent = h.posts.slice(before).filter((p) => p.action === 'snapshot.note');
        const said = await page.evaluate((q) => { const r = document.querySelector(q); const n = r.querySelector('.row-meta .note'); return { text: n && n.textContent, html: !!(n && n.querySelector('b')), open: r.classList.contains('open'), save: !r.querySelector('.sp-note button').hidden }; }, sel);
        res.tested++;
        if (sent.length !== 1 || sent[0].data.id !== one.id || sent[0].data.text !== words || (sent[0].data.seen || {})[one.id] !== one.guid) fail(`${at}: «Save» doesn't send the note once (${JSON.stringify(sent.map((p) => p.data))})`);
        if (said.text !== `«${words}»` || said.html || !said.open || said.save) fail(`${at}: the saved note isn't in the row as text, the panel still open (${JSON.stringify(said)})`);
        // the keyboard: on the same control once the desk drew itself anew, and after an action began there
        const where = () => page.evaluate(() => { const n = document.activeElement; return n && n.closest('.row') ? `${n.closest('.row').dataset.id} ${n.dataset.note ? 'note' : n.classList[0] === 'row-name' ? 'name' : n.classList[0] === 'more' ? 'more' : n.type === 'checkbox' ? 'box' : n.dataset.act}` : n ? `${n.tagName}.${n.className}` : ''; });
        for (const [q, what] of [['.row-name', 'name'], ['.sp-panel [data-act="hold"]', 'hold'], ['.more', 'more'], ['input[type="checkbox"]', 'box']]) {
          await page.focus(`${sel} ${q}`);
          await anew();
          const now = await where();
          res.tested++;
          if (now !== `${one.id} ${what}`) fail(`${at}: the keyboard was on «${what}» and isn't after the desk drew itself anew (${now})`);
        }
        await page.fill(`${sel} [data-note]`, `${words}!`);
        await page.keyboard.press('Enter');
        await page.waitForTimeout(400);
        let key = await where();
        res.tested++;
        if (key !== `${one.id} note`) fail(`${at}: a note saved with Enter: the keyboard isn't in its field any more (${key})`);
        await page.focus(`${sel} .sp-panel [data-act="hold"]`);
        await page.keyboard.press('Enter');
        await page.waitForTimeout(500);
        key = await where();
        res.tested++;
        if (key !== `${one.id} release`) fail(`${at}: held by the keyboard: it isn't on «Release», in the same place (${key})`);
        // closed again
        await page.click(`${sel} .row-name`);
        await page.waitForTimeout(150);
        v = await look();
        res.tested++;
        if (v.row || v.panel || v.said !== 'false') fail(`${at}: the second click doesn't fold it (${JSON.stringify(v)})`);
        // the strip (a phone has none): a mark opens its panel under the head, the group stays; ✕ closes it
        if (width > 820) {
          const mark = await page.evaluate((q) => {
            const svg = document.querySelector(q).closest('.group').querySelector('.timeline');
            svg.scrollIntoView({ block: 'center' });
            const b = svg.querySelector('circle').getBoundingClientRect();
            return { x: b.left + b.width / 2, y: b.top + b.height / 2 };
          }, sel);
          asked.length = 0;
          await page.mouse.click(mark.x, mark.y);
          await page.waitForTimeout(700);
          v = await look();
          res.tested++;
          if (!v.slot || v.closed || v.on !== 1) fail(`${at}: a click on a mark doesn't open its panel under the head, the group as it was (${JSON.stringify(v)})`);
          if (asked.length) fail(`${at}: opening it by the mark asked the server: ${asked.join(' · ')}`);
          await page.evaluate((q) => document.querySelector(q).closest('.group').querySelector('.sp-panel-head button').focus(), sel);
          await page.keyboard.press('Enter');
          await page.waitForTimeout(150);
          v = await look();
          res.tested++;
          if (v.slot || v.closed || v.on) fail(`${at}: ✕ doesn't close the panel under the head (${JSON.stringify(v)})`);
          key = await page.evaluate((q) => document.activeElement === document.querySelector(q).closest('.group').querySelector('.group-head'), sel);
          res.tested++;
          if (!key) fail(`${at}: … and the keyboard isn't on the group's head then`);
        }
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ her list on a time axis (round 6 of her page, 2026-12-13)
// The fourth grouping: opening it, its steps, its arrows and a mark ask the server nothing; a dot's panel stands under its
// lane and goes out of sight with it; the keyboard (arrows, Enter, Shift+Enter) and what Shift+click selects - hers alone;
// a pool's tile filters it; no sideways scroll. And 2,000 snapshots on a phone four times slower than this Mac: < 200 ms.
async function snapAxis(browser) {
  const res = { route: 'snap axis', theme: 'both', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const state = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', 'snapshot-axis.json'), 'utf8'));
  // always at ten in the evening: the axis counts in days, the demo's times move with the clock (a run over midnight was red)
  const ahead = new Date().setHours(22, 0, 0, 0) - Date.now();
  const h = await startHarness({ demo: true, alias: { snapshot: 'snapshot-axis' }, ahead });
  const evening = (ms) => { const D = Date; globalThis.Date = class extends D { constructor(...a) { if (a.length) super(...a); else super(D.now() + ms); } static now() { return D.now() + ms; } }; };
  const lane = (ds) => `.sp-lane[data-id="vol|zfs:${ds}"]`;
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); localStorage.setItem('office.snapshot.backup', '1'); } catch (e) { /* none */ } }, theme);
        await ctx.addInitScript(evening, ahead);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });
        const asked = [];
        page.on('request', (r) => { if (r.url().includes('api.php')) asked.push(r.method() === 'POST' ? `POST ${(r.postData() || '').slice(0, 80)}` : r.url().split('?')[1]); });
        await page.goto(`${h.url}#/snapshot/snapshots`, { waitUntil: 'load' });
        await page.waitForSelector('.group', { timeout: 15000 });
        await page.waitForTimeout(800);
        const look = (ds) => page.evaluate((q) => {
          const l = document.querySelector(q);
          return { lanes: document.querySelectorAll('.sp-lane[data-id]').length, marks: l ? l.querySelectorAll('.sp-mark').length : -1, on: l ? l.querySelectorAll('.sp-mark-on').length : -1, panel: !!(l && l.querySelector('.sp-slot:not([hidden]) .sp-panel')),
            chips: [...document.querySelectorAll('#sso .section-all')].filter((x) => x.offsetWidth).length, fresh: l?.querySelector('.sp-lane-new')?.title || '',
            steps: document.querySelectorAll('[data-act^="step:"]').length, wide: document.documentElement.scrollWidth > window.innerWidth + 1, picked: document.querySelector('.check-all span').textContent,
            all: [...document.querySelectorAll('.sp-lane[data-id]')].map((x) => x.dataset.id) };
        }, lane(ds));
        const want = (ok, what, v) => { res.tested++; if (!ok) fail(`${at}: ${what} (${JSON.stringify({ ...v, all: undefined })})`); };
        asked.length = 0;
        await page.click('.seg button[data-g="axis"]');
        const app = 'cache/appdata';
        let v = await look(app);
        want(v.lanes > 8 && v.marks === 14 && !v.wide && v.steps === (width > 820 ? 3 : 0), 'the time axis: a lane per dataset, a mark per day, no sideways scroll', v);
        want(v.chips === (width > 820 ? 0 : 1), 'the section\'s head: «All» not once on a phone, or there on a desktop', v);
        want(v.fresh.endsWith('new since the last snapshot'), 'what is new in a lane doesn\'t say since when', v);
        await page.locator(`${lane('cache/domains')} .sp-mark`).last().click();
        v = await look('cache/domains');
        want(v.panel && v.on === 1 && !v.wide, 'a click on a dot doesn\'t open its panel under the lane', v);
        await page.click('[data-act="older"]');
        const gone = await look('cache/domains');
        want(!gone.panel && !gone.wide, 'an arrow: the panel stays though its mark is out of sight', gone);
        await page.click('[data-act="newer"]');
        v = await look('cache/domains');
        want(v.panel && v.on === 1, '… and isn\'t there again once its mark is', v);
        if (width > 820) for (const z of ['year', 'week', 'month']) {
          await page.click(`[data-act="step:${z}"]`);
          v = await look(app);
          want(v.marks > 0 && !v.wide, `${z}: no marks, or the page scrolls sideways`, v);
        }
        // the keyboard: one stop per lane, the arrows inside it, Enter opens, the desk drawn anew keeps it there
        await page.evaluate((q) => document.querySelector(`${q} .sp-mark[tabindex="0"]`).focus(), lane('cache/appdata/nextcloud'));
        await page.keyboard.press('ArrowLeft');
        await page.keyboard.press('ArrowLeft');
        await page.keyboard.press('Enter');
        const stand = () => page.evaluate((q) => { const m = [...document.querySelectorAll(`${q} .sp-mark`)]; return { n: m.length, at: m.indexOf(document.activeElement), stops: m.filter((x) => x.tabIndex === 0).length, open: m.findIndex((x) => x.classList.contains('sp-mark-on')) }; }, lane('cache/appdata/nextcloud'));
        let k = await stand();
        want(k.at === k.n - 3 && k.open === k.at && k.stops === 1, 'the arrows and Enter: not on the third newest, or it isn\'t open', k);
        await page.waitForTimeout(400);
        res.tested++;
        if (asked.length) fail(`${at}: the time axis asked the server: ${asked.join(' · ')}`);
        await page.evaluate(() => Office.desks.get('snapshot').poll());
        await page.waitForTimeout(250);
        k = await stand();
        want(k.at === k.n - 3 && k.open === k.at, 'the desk drew itself anew: the keyboard or the open mark is lost', k);
        // Shift+Enter from that mark to the newest: three of hers
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('Shift+Enter');
        v = await look(app);
        want(v.picked.startsWith('3 '), 'Shift+Enter from the open mark to the newest doesn\'t select three', v);
        await page.keyboard.press('Shift+Enter');
        // Shift+click over a lane with Mr. Backupsy's in it: hers alone
        const fotos = page.locator(`${lane('daten/Familienfotos')} .sp-mark`);
        await fotos.last().click({ modifiers: ['Shift'] });
        await fotos.nth(-5).click({ modifiers: ['Shift'] });
        v = await look(app);
        const hers = await page.evaluate(() => document.querySelectorAll('.sp-mark-picked').length);
        want(v.picked.startsWith('5 ') && hers === 5, `Shift+click over five days with Mr. Backupsy's in them: not just her five (${hers} marks)`, v);
        await page.evaluate(() => [...document.querySelectorAll('button')].find((b) => b.textContent === 'Clear')?.click());
        // only what is drawn is ever selected: «All», then another step, an arrow, a narrower window (review of round 6, F2)
        const sel = () => page.evaluate(() => {
          const n = (s) => Number(/^\d+/.exec(s || '')?.[0] || 0);
          const bar = document.querySelector('.selbar, #sso-selbar');
          return { picked: n(document.querySelector('.check-all span').textContent), bar: bar && bar.offsetHeight ? n(bar.textContent.trim()) : 0, title: document.querySelector('.check-all').title,
            marks: [...document.querySelectorAll('.sp-mark-picked')].reduce((sum, m) => sum + (Number(m.querySelector('.sp-n')?.textContent) || 1), 0) };
        });
        const seen = (s) => s.picked === s.bar && s.picked <= s.marks;
        await page.click('.check-all input');
        let s = await sel();
        want(s.picked > 5 && seen(s) && s.title === 'All in the time shown', '«All» on the time axis selects more than it shows, or doesn\'t say so', s);
        const full = s.picked;
        if (width > 820) {
          await page.click('[data-act="step:week"]');
          s = await sel();
          want(s.picked > 0 && s.picked < full && seen(s), 'a closer step leaves selected what isn\'t drawn any more', s);
          await page.click('[data-act="step:month"]');
          await page.click('.check-all input');
          await page.setViewportSize({ width: 375, height: 900 });
          await page.waitForTimeout(400);
          s = await sel();
          want(s.picked > 0 && s.picked < full && seen(s), 'a narrower window leaves selected what isn\'t drawn any more', s);
          await page.setViewportSize({ width, height: 900 });
          await page.waitForTimeout(400);
        }
        await page.click('[data-act="older"]');
        s = await sel();
        want(s.picked === 0 && s.bar === 0, 'an arrow leaves selected what isn\'t drawn any more', s);
        await page.click('[data-act="newer"]');
        // in a list it stays as it was: all of it, and the axis then drops what it doesn't show
        await page.click('.seg button[data-g="time"]');
        await page.click('.check-all input');
        s = await sel();
        want(s.picked > full && s.bar === s.picked && s.title === '', '«All» in a list isn\'t the whole list any more', s);
        await page.click('.seg button[data-g="axis"]');
        s = await sel();
        want(s.picked === full && seen(s), 'from a list to the axis: selected isn\'t just what it shows', s);
        await page.click('.check-all input');
        s = await sel();
        want(s.picked === 0, '«All» once more doesn\'t clear it', s);
        // a pool's tile
        await page.evaluate(() => [...document.querySelectorAll('.sp-tiles .card')].find((c) => c.querySelector('.card-name')?.textContent.startsWith('cache')).click());
        await page.waitForTimeout(300);
        v = await look(app);
        want(v.all.length > 2 && v.all.every((x) => x.startsWith('vol|zfs:cache')), `the pool's tile doesn't filter the lanes (${v.all.join(', ')})`, v);
        // «+» beside the lane's name: the new-snapshot dialog with this dataset ticked - and no such button in a snapshot's panel
        await page.click(`${lane(app)} .group-plus`);
        await page.waitForSelector('#snapshot-new-name', { timeout: 5000 });
        const fresh = await page.evaluate(() => ({ ticked: [...document.querySelectorAll('dialog[open] input[type=checkbox]:checked, [role=dialog] input[type=checkbox]:checked')].map((x) => x.closest('label')?.textContent.trim()), now: document.querySelectorAll('.sp-panel [data-act="now"], .sp-panel [data-act="new"]').length, wide: document.documentElement.scrollWidth > window.innerWidth + 1 }));
        want(fresh.ticked.length === 1 && fresh.ticked[0].includes('appdata') && !fresh.now && !fresh.wide, 'the lane\'s «+»: not the new-snapshot dialog with that dataset ticked', fresh);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(200);
        // the lane's name: the list by dataset, there
        await page.click(`${lane(app)} .sp-lane-name`);
        await page.waitForTimeout(200);
        const list = await page.evaluate(() => ({ pressed: document.querySelector('.seg button[data-g="dataset"]').getAttribute('aria-pressed'), at: document.activeElement?.closest('.group')?.dataset.id }));
        want(list.pressed === 'true' && list.at === `vol|zfs:${app}`, 'the lane\'s name doesn\'t lead to its dataset in the list', list);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
    // 2,000 of them in 60 datasets, on a slow phone
    const many = JSON.parse(JSON.stringify(state));
    const one = many.zfs.snapshots.find((s) => s.ds === 'cache/appdata' && s.src.lane === 'hers');
    const vol = many.zfs.volumes.find((x) => x.name === 'cache/appdata');
    many.zfs.volumes = Array.from({ length: 60 }, (_, i) => ({ ...vol, id: `zfs:cache/d${i}`, name: `cache/d${i}` }));
    many.zfs.snapshots = Array.from({ length: 2000 }, (_, i) => ({ ...one, id: `zfs:cache/d${i % 60}@s${i}`, vol: `zfs:cache/d${i % 60}`, ds: `cache/d${i % 60}`, name: `s${i}`, guid: String(i + 1), t: many.time - Math.floor(i / 60) * 43200 - i }));
    h.setState('snapshot', many);
    const ctx = await browser.newContext({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2, locale: 'en-US' });
    await ctx.addInitScript(evening, ahead);
    const page = await ctx.newPage();
    await page.goto(`${h.url}#/snapshot/snapshots`, { waitUntil: 'load' });
    await page.waitForSelector('.group', { timeout: 15000 });
    await page.waitForTimeout(800);
    const cdp = await ctx.newCDPSession(page);
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
    const took = [];
    let lanes = 0;
    for (let i = 0; i < 4; i++) {
      const r = await page.evaluate(() => {
        const b = document.querySelector('.seg button[data-g="axis"]');
        const from = performance.now();
        b.click();
        const height = document.body.offsetHeight;          // laid out, too
        return { ms: Math.round(performance.now() - from), lanes: document.querySelectorAll('.sp-lane[data-id]').length, height };
      });
      took.push(r.ms);
      lanes = r.lanes;
      await page.waitForTimeout(100);
    }
    res.tested++;
    if (opt.verbose) console.log(`snap axis: 2,000 snapshots in ${took.join(', ')} ms`);
    if (lanes < 60 || Math.min(...took) >= 200) fail(`2,000 snapshots on a slow phone: ${lanes} lanes in ${took.join(', ')} ms`);
    await ctx.close();
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ a partner's copies and a partner's base (2026-12-14)
// Ms. Snapshotini's page: a partner's copy goes one at a time — never a tick box, «Delete…» with its note and a tick that
// arms the button, the request says partner_ok; the last one of a dataset offers no «Delete». The one of Mr. Backupsy's
// a partner's next transfer builds on: its chip and its line, the dialog asks the agent what follows and says it.
async function snapPartner(browser) {
  const res = { route: 'snap partner', theme: 'both', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const state = () => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', 'snapshot-panel.json'), 'utf8'));
  const list = state().zfs.snapshots;
  const copy = list.find((s) => s.src && s.src.lane === 'partner' && s.src.del === 'ok' && !s.src.newest);
  const newest = list.find((s) => s.src && s.src.lane === 'partner' && s.src.del === 'ok' && s.src.newest);
  const last = list.find((s) => s.src && s.src.lane === 'partner' && s.src.del === 'last');
  const base = list.find((s) => s.src && s.src.lane === 'backup' && (s.src.shared || []).length);
  const h = await startHarness({ demo: true, alias: { snapshot: 'snapshot-panel' } });
  let mark = true;
  h.setPost('snapshot.base', () => ({ partners: [{ name: base.src.shared[0], bookmark: mark }] }));
  h.setPost('snapshot.estimate', () => ({ bytes: 3000000, unknown: 0, failed: 0, asleep: 0 }));
  h.setPost('snapshot.delete', (j) => {
    const st = state();
    st.zfs.snapshots = st.zfs.snapshots.filter((s) => !j.ids.includes(s.id));
    return { deleted: j.ids, failures: [], state: st };
  });
  const said = (a) => h.posts.filter((x) => x.action === a).map((x) => x.data);
  try {
    if (!copy || !newest || !last || !base) throw new Error('the demo state has no partner copy that goes, no newest, no last one or no base');
    for (const [theme, width] of [['dark', 1440], ['light', 375]]) {
      const at = `${theme} ${width}`;
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
      const page = await ctx.newPage();
      const errors = [];
      page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
      page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });
      const open = async (s) => {
        await page.goto('about:blank');             // a dialog left open goes with it
        await page.goto(`${h.url}#/snapshot/snapshots`, { waitUntil: 'load' });
        await page.waitForSelector('.row[data-id]', { timeout: 15000 });
        await page.waitForTimeout(500);
        const sel = `.row[data-id="${s.id}"]`;
        // a partner's copies and Mr. Backupsy's are hidden until their switch is on
        for (const text of ['Partner copies', "Mr. Backupsy's snapshots"]) {
          if (await page.$(sel)) break;
          await page.click(`label:has-text("${text}") input`, { timeout: 5000 });
          await page.waitForTimeout(300);
        }
        await page.waitForSelector(sel, { timeout: 5000 });
        if (!(await page.$(`${sel} .sp-panel`))) await page.click(`${sel} .row-name`);
        await page.waitForSelector(`${sel} .sp-panel`, { timeout: 5000 });
        return sel;
      };
      const panel = (sel) => page.evaluate((q) => {
        const r = document.querySelector(q);
        return { acts: [...r.querySelectorAll('.sp-panel-acts button')].map((b) => b.dataset.act).join(), text: r.querySelector('.sp-panel').textContent,
          tick: r.querySelector('input[data-act="pick"]').disabled, chips: [...r.querySelectorAll('.row-meta .chip')].map((c) => c.textContent).join('|') };
      }, sel);
      const dialog = () => page.evaluate(() => ({ text: document.querySelector('#sso-dialog-body').textContent,
        red: [...document.querySelectorAll('#sso-dialog-body .callout.warn')].map((c) => c.textContent).join(' | '),
        armed: !document.querySelector('#sso-dialog-foot button.danger').disabled, tick: !!document.querySelector('#sso-dialog-body .callout.warn input[type=checkbox]'),
        wide: document.documentElement.scrollWidth > window.innerWidth + 1 }));

      // ---- a partner's copy that goes: no tick box, «Delete» in its panel, the note, the tick arms the button
      for (const s of [copy, newest]) {
        h.posts.length = 0;
        const sel = await open(s);
        const p = await panel(sel);
        res.tested++;
        if (p.acts !== 'delete' || !p.tick) fail(`${at}: a partner's copy that goes doesn't offer exactly «Delete», or it can be ticked (${JSON.stringify(p)})`);
        if (!p.text.includes("A partner's copy — not renamed or held here")) fail(`${at}: its panel doesn't say whose it is (${p.text.slice(0, 200)})`);
        await page.click(`${sel} .sp-panel [data-act="delete"]`);
        await page.waitForSelector('#sso-dialog-body .callout.warn input[type=checkbox]', { timeout: 5000 });
        let d = await dialog();
        res.tested++;
        if (d.armed) fail(`${at}: «Delete» is armed before the tick`);
        if (!d.text.includes(`A copy of partner ${s.partner.name}. This state is then gone from its copy here, for good.`)) fail(`${at}: the dialog doesn't say what goes (${d.text.slice(0, 300)})`);
        if (d.text.includes('It is the newest') !== (s === newest)) fail(`${at}: «it is the newest» said for the wrong one (${s.name})`);
        // both things that can follow, as they are: larger — or whole anew with this copy put aside (which of them depends on what the sender still has)
        if (s === newest && !d.text.includes(`${s.partner.name}'s next transfer will be larger — or comes whole anew if the snapshot before it is gone there; this copy is then put aside and takes space as well.`)) {
          fail(`${at}: the newest one's dialog doesn't say both things that can follow (${d.text.slice(0, 400)})`);
        }
        if (d.text.includes('The files in the running system')) fail(`${at}: the dialog speaks of a running system's files for a partner's copy`);
        if (d.wide) fail(`${at}: the page scrolls sideways under the dialog`);
        await page.click('#sso-dialog-body .callout.warn input[type=checkbox]');
        d = await dialog();
        if (!d.armed) fail(`${at}: the tick doesn't arm «Delete»`);
        await page.click('#sso-dialog-foot button.danger');
        await page.waitForTimeout(500);
        const sent = said('snapshot.delete');
        res.tested++;
        if (sent.length !== 1 || JSON.stringify(sent[0].ids) !== JSON.stringify([s.id]) || sent[0].partner_ok !== true || sent[0].seen[s.id] !== s.guid || sent[0].unmount !== false) {
          fail(`${at}: not exactly this one with partner_ok and its guid was asked to go (${JSON.stringify(sent)})`);
        }
        if (await page.$(sel)) fail(`${at}: the deleted copy is still listed`);
      }
      // ---- the last one of its dataset: no «Delete», the panel says why, no tick box
      {
        const sel = await open(last);
        const p = await panel(sel);
        res.tested++;
        if (p.acts !== '' || !p.tick || !p.text.includes(`The last snapshot of this copy of partner ${last.partner.name} — it stays`)) fail(`${at}: the last one of a partner's copy is offered or not explained (${JSON.stringify(p)})`);
      }
      // ---- the one a partner builds on: chip, line, the dialog asks and says what follows — with and without the bookmark
      for (const m of [true, false, null]) {
        mark = m;
        h.posts.length = 0;
        const sel = await open(base);
        const p = await panel(sel);
        res.tested++;
        if (!p.chips.includes("partner's base") || !p.text.includes(`The next transfer to ${base.src.shared[0]} builds on this one`) || !p.tick || !p.acts.split(',').includes('delete')) {
          fail(`${at}: the one a partner builds on isn't marked, can be ticked or has no «Delete» (${JSON.stringify(p)})`);
        }
        await page.click(`${sel} .sp-panel [data-act="delete"]`);
        await page.waitForSelector('#sso-dialog-foot button.danger', { timeout: 5000 });
        await page.waitForTimeout(300);
        const d = await dialog();
        const want = m === true ? 'A ZFS bookmark of it stays: the transfer goes on without it.' : m === false ? 'Without it the next transfer sends everything anew.' : "Whether it goes on without it wasn't checked right now.";
        res.tested++;
        if (!d.text.includes(`The next transfer to ${base.src.shared[0]} builds on this snapshot. ${want}`)) fail(`${at}: bookmark ${m}: the dialog doesn't say what follows (${d.text.slice(0, 400)})`);
        if (d.tick || !d.armed) fail(`${at}: the one a partner builds on needs no tick — the note and «Delete» (${JSON.stringify(d)})`);
        // with the bookmark nothing follows: a plain line. Red only for «everything anew» and «not checked»
        if (d.red.includes('The next transfer to') !== (m !== true)) fail(`${at}: bookmark ${m}: the line about the partner's transfer is ${m === true ? 'red although nothing follows' : 'not red'} (${d.red.slice(0, 300)})`);
        if (JSON.stringify(said('snapshot.base').map((x) => [x.id, x.seen])) !== JSON.stringify([[base.id, { [base.id]: base.guid }]])) fail(`${at}: what follows wasn't asked of exactly this snapshot (${JSON.stringify(said('snapshot.base'))})`);
        if (m === true) {
          await page.click('#sso-dialog-foot button.danger');
          await page.waitForTimeout(500);
          const sent = said('snapshot.delete');
          if (sent.length !== 1 || JSON.stringify(sent[0].ids) !== JSON.stringify([base.id]) || sent[0].partner_ok !== true) fail(`${at}: the base wasn't asked to go alone with partner_ok (${JSON.stringify(sent)})`);
        }
      }
      // ---- one of her own says nothing of partners
      {
        h.posts.length = 0;
        const own = list.find((s) => s.src && s.src.by === 'made' && !s.mounts.length && s.ds.includes('/'));
        const sel = await open(own);
        await page.click(`${sel} .sp-panel [data-act="delete"]`);
        await page.waitForSelector('#sso-dialog-foot button.danger', { timeout: 5000 });
        await page.click('#sso-dialog-foot button.danger');
        await page.waitForTimeout(400);
        const sent = said('snapshot.delete');
        res.tested++;
        if (sent.length !== 1 || 'partner_ok' in sent[0] || said('snapshot.base').length) fail(`${at}: one of her own is sent with partner_ok or asks for a base (${JSON.stringify(sent)})`);
      }
      // ---- an ended partnership's copy (2.0.0): its panel and its dataset's head lead to Ms. Dustdevil's «What partners
      // left» — she isn't hired: to the Team Lead; one already in her storeroom says nothing of it
      {
        const st = state();
        const P = 'UnraidSecretaryOffice-partners';
        const pool = copy.pool;
        const add = (ds, partner) => {
          const vol = { ...st.zfs.volumes.find((v) => v.id === copy.vol), id: `zfs:${ds}`, name: ds, partner };
          const snap = { ...copy, id: `zfs:${ds}@${copy.name}`, vol: vol.id, ds, partner, src: { lane: 'partner' }, holds: [], mounts: [] };
          st.zfs.volumes.push(vol);
          st.zfs.snapshots.push(snap);
          return snap;
        };
        const left = add(`${pool}/${P}/deadbeef/share-Alt`, { id: 'deadbeef', name: null, gone: true, place: false, trash: false });
        const stored = add(`${pool}/${P}/_UnraidSecretaryOffice-trash-20261201-101010-share-Weg-deadbeef/share-Weg`, { id: 'deadbeef', name: null, gone: true, place: false, trash: true });
        h.setState('snapshot', st);
        // her tour found what it left (her room «What partners left» shows only then; else her page opens on «Tidying up»)
        const cl = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', 'cleanup.json'), 'utf8'));
        cl.partners = { asleep: [], list: [{ id: `partner:${pool}/deadbeef`, kind: 'partner', category: 'leftover', name: 'deadbeef', pool, dataset: `${pool}/${P}/deadbeef`,
          bytes: 157507584, snaps: 0, units: ['share:Alt'], why: null, force: false, used_by: [], notes: [], path: null }] };
        h.setState('cleanup', cl);
        for (const hired of [true, false]) {
          const sel = await open(left);
          if (!hired) {
            // not hired: the panel built anew (closed and opened again) — the heads were drawn while she was
            await page.evaluate(() => { Office.desks.get('cleanup').hired = false; });
            await page.click(`${sel} .row-name`);
            await page.waitForTimeout(200);
            if (!(await page.$(`${sel} .sp-panel`))) await page.click(`${sel} .row-name`);
            await page.waitForSelector(`${sel} .sp-panel`, { timeout: 5000 });
          }
          const w = await page.evaluate(([q, vol]) => {
            const a = document.querySelector(`${q} .sp-panel a[data-act="cleanup"]`);
            const g = [...document.querySelectorAll('.group')].find((n) => n.dataset.id === `vol|${vol}`);
            const ga = g && g.querySelector('.group-head a[data-act="cleanup"]');
            return { text: a ? a.parentNode.textContent : '', href: a ? a.getAttribute('href') : null, head: g ? (ga ? ga.getAttribute('href') : '') : null };
          }, [sel, left.vol]);
          const want = hired ? ['#/cleanup/tidy/partners', "Everything this ended partnership left goes into Ms. Dustdevil's storeroom in one step — her tour lists it: «What partners left» →"]
            : ['#/caretaker', "Everything this ended partnership left could go into Ms. Dustdevil's storeroom in one step. She doesn't work here — the Team Lead can hire her: to the Team Lead →"];
          res.tested++;
          if (w.href !== want[0] || w.text !== want[1]) fail(`${at}: an ended partnership's copy, Ms. Dustdevil ${hired ? 'hired' : 'not hired'}: its panel's way is not ${want[0]} (${JSON.stringify(w)})`);
          if (hired && w.head !== want[0]) fail(`${at}: its dataset's head doesn't lead to ${want[0]} (${JSON.stringify(w)})`);
          if (hired) {
            // her page opens with that room alone (the address keeps her page: #/cleanup/tidy)
            await page.click(`${sel} .sp-panel a[data-act="cleanup"]`);
            await page.waitForSelector('#cl-rooms-body', { timeout: 8000 });
            await page.waitForTimeout(400);
            res.tested++;
            const there = await page.evaluate(() => ({ hash: location.hash, room: document.getElementById('cl-rooms-body')?.dataset.active || '' }));
            if (there.hash !== '#/cleanup/tidy' || there.room !== 'partners') fail(`${at}: the way to Ms. Dustdevil doesn't open her room «What partners left» (${JSON.stringify(there)})`);
          }
        }
        const sel = await open(stored);
        const t = await page.evaluate((q) => ({ panel: !!document.querySelector(`${q} .sp-panel a[data-act="cleanup"]`) }), sel);
        res.tested++;
        if (t.panel) fail(`${at}: a copy already in Ms. Dustdevil's storeroom still shows the way to her`);
        await page.evaluate(() => { Office.desks.get('cleanup').hired = true; });
        h.setState('snapshot', undefined);
        h.setState('cleanup', undefined);
      }
      if (errors.length) fail(`${at}: ${errors.join(' · ')}`);
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ single files out of a ZFS snapshot (2026-12-13)
// Ms. Snapshotini's panel → Mr. Restori's browser on exactly that snapshot: he asks before he looks; every folder and the
// pick carry the snapshot's name and guid (and a root dataset's plain folder, asked for first). He isn't hired: to the Team
// Lead, and her page opens the panel again once — also after the page was loaded anew.
async function snapFiles(browser) {
  const res = { route: 'snap files', theme: 'both', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const state = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', 'snapshot-panel.json'), 'utf8'));
  const list = state.zfs.snapshots;
  const one = list.find((s) => s.src && s.src.by === 'made' && s.ds.includes('/'));
  const root = list.find((s) => s.ds === 'cache' && s.src && s.src.by === 'made');
  const h = await startHarness({ demo: true, alias: { snapshot: 'snapshot-panel' } });
  h.setPost('restore.browse', (j) => {
    const name = j.zsnap.split('@')[1];
    const m = { id: `name:${name}`, name, time: 1797000000, ours: false, kopia: false, aside: null, partner: null, bases: ['cache'] };
    const entry = (n, type) => ({ name: n, type, bytes: type === 'f' ? 1234 : null, time: 1796000000, link: null, bases: ['cache'] });
    return { from: 'local', root: `/mnt/user/${j.share || j.zsnap.split('@')[0].split('/')[1]}`, share: 'x', owner: { kind: 'share', name: 'x' }, rel: j.rel, q: '', moments: [m], snap: m.id, moment: m, asleep: [], woken: [],
      failed: [], at_partner: [], pulled: 0, here: j.rel !== 'inner', link: false, own_dataset: j.rel === 'inner' ? 'x/inner' : null, entries: j.rel ? [entry('bill.pdf', 'f')] : [entry('2026', 'd'), entry('inner', 'd')], total: 1, offset: 0, more: 0, cut: false, left: [] };
  });
  const said = (a) => h.posts.filter((x) => x.action === a).map((x) => x.data);
  try {
    for (const [theme, width] of [['dark', 1440], ['light', 375]]) {
      const at = `${theme} ${width}`;
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
      const page = await ctx.newPage();
      const errors = [];
      page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
      page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });
      const hash = () => page.evaluate(() => location.hash);
      const open = async (s) => {
        await page.goto('about:blank');             // a dialog left open goes with it
        await page.goto(`${h.url}#/snapshot/snapshots`, { waitUntil: 'load' });
        const sel = `.row[data-id="${s.id}"]`;
        await page.waitForSelector(sel, { timeout: 15000 });
        await page.waitForTimeout(600);
        if (!(await page.$(`${sel} .sp-panel`))) await page.click(`${sel} .row-name`);
        return sel;
      };
      const foot = (text) => page.click(`#sso-dialog-foot button:has-text("${text}")`, { timeout: 5000 });
      for (const s of [one, root]) {
        h.posts.length = 0;
        const sel = await open(s);
        await page.click(`${sel} .sp-panel [data-act="files"]`);
        let share = '';
        if (s === root) {
          await page.waitForSelector('.sp-folders button', { timeout: 5000 });
          share = await page.textContent('.sp-folders button');
          await page.click('.sp-folders button');
        }
        await page.waitForFunction(() => location.hash === '#/restore' && !document.querySelector('#sso-dialog-backdrop').hidden, null, { timeout: 8000 });
        res.tested++;
        if (said('restore.browse').length) fail(`${at}: he looked into ${s.id} before he was told to`);
        await page.click('#sso-dialog-body button');
        await page.waitForSelector('.rs-fb-row', { timeout: 5000 });
        const line = await page.textContent('.rs-fb-named');
        // a dataset of its own inside: said where its files would be listed, the way back stays
        await page.click('.rs-fb-row:nth-of-type(2) .row-name a');
        await page.waitForSelector('.rs-fb-list-wrap .callout', { timeout: 5000 });
        res.tested++;
        const own = await page.textContent('.rs-fb-list-wrap');
        if (!own.includes('x/inner is a dataset of its own')) fail(`${at}: a dataset inside isn't called one (${own})`);
        await page.click('.rs-fb-crumbs a');
        await page.waitForSelector('.rs-fb-row', { timeout: 5000 });
        await page.click('.rs-fb-row .row-name a');
        await page.waitForSelector('.rs-fb-row input', { timeout: 5000 });
        await page.waitForFunction(() => /bill/.test(document.querySelector('.rs-fb-row').textContent), null, { timeout: 5000 });
        await page.click('.rs-fb-row input');
        await foot('Restore');
        await page.waitForTimeout(400);
        const which = (j) => [j.zsnap, j.share || '', j.guid, j.path];
        const asked = [...said('restore.browse'), ...said('restore.preview')];
        res.tested++;
        if (!line.includes(`${s.ds}@${s.name}`)) fail(`${at}: his browser doesn't name the snapshot (${line})`);
        if (asked.length !== 5 || asked.some((j) => JSON.stringify(which(j)) !== JSON.stringify([`${s.ds}@${s.name}`, share, s.guid, undefined])) || JSON.stringify(asked[4].items) !== '["2026/bill.pdf"]') {
          fail(`${at}: not every folder and the pick are asked of exactly ${s.id} (${JSON.stringify(asked)})`);
        }
        if (await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)) fail(`${at}: the page scrolls sideways under his browser`);
      }
      // he isn't hired: to the Team Lead, then back — the page loaded anew in between
      const sel = await open(one);
      await page.evaluate(() => { Office.desks.get('restore').hired = false; });
      await page.click(`${sel} .sp-panel [data-act="files"]`);
      await foot('To the Team Lead');
      await page.waitForTimeout(400);
      res.tested++;
      if (!(await hash()).startsWith('#/caretaker')) fail(`${at}: «To the Team Lead» leads to ${await hash()}`);
      await page.reload({ waitUntil: 'load' });
      await page.waitForTimeout(500);
      const back = async () => {
        await page.evaluate(() => { location.hash = '#/snapshot'; });
        await page.waitForSelector(sel, { timeout: 8000 });
        await page.waitForTimeout(500);
        return page.evaluate((q) => { const n = document.querySelector(`${q} .sp-panel`); const r = n && n.getBoundingClientRect(); return !!r && r.top >= 0 && r.bottom <= window.innerHeight; }, sel);
      };
      res.tested++;
      if (!(await back())) fail(`${at}: back on her page the panel isn't open and in sight`);
      await page.reload({ waitUntil: 'load' });
      await page.waitForSelector(sel, { timeout: 8000 });
      await page.waitForTimeout(500);
      res.tested++;
      if (await page.$(`${sel} .sp-panel`)) fail(`${at}: … and it opens again at every visit`);
      for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ a job gone silent (OFFICE_JOB_STALE, 2026-11-07)
// A restore and a drill whose heartbeat stopped: the agent's word in the state → the sentence on the card, the wave stays,
// «running» gone, no new button; the heartbeat moving on in the job file → the sentence goes at once. Both themes, both widths.
async function staleJob(browser) {
  const res = { route: 'restore', theme: 'stale job', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const now = Math.floor(Date.now() / 1000);
  const hb = now - 31 * 60;
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  const restore = { id: '20261107-120000-aa11', kind: 'files', what: 'photos', result: 'running', started: hb - 120, heartbeat: hb, pid: 4242, finished: null,
    steps: [{ do: 'aside', path: '/mnt/user/photos', state: 'ok' }, { do: 'copy', from: '/a', to: '/mnt/user/photos', state: 'running' }] };
  const drill = { id: '20261107-130000-bb22', kind: 'drill', what: 'now', scope: 'now', result: 'running', started: hb - 120, heartbeat: hb, pid: 4243, finished: null, deadline: now + 7200,
    steps: [{ do: 'package', kind: 'app', id: 'photos', name: 'photos', state: 'running' }, { do: 'package', kind: 'app', id: 'notes', name: 'notes', state: 'pending' }] };
  const dstate = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'post', 'restore.drill_state.json'), 'utf8'));
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        // the restore: the card above the tiles
        h.setState('restore', { ...base, running: { id: restore.id, kind: restore.kind, what: restore.what, result: 'running', started: restore.started, step: 2, steps: 2, stale: true, heartbeat: hb }, drill_running: null });
        h.setState('restore-job', restore);
        await page.goto(`${h.url}#/restore`, { waitUntil: 'load' });
        const there = await page.waitForSelector('.rs-run .rs-stale', { timeout: 15000 }).then(() => true, () => false);
        res.tested++;
        if (!there) fail(`${at}: a silent restore - no sentence on its card`);
        const card = await page.evaluate(() => { const c = document.querySelector('.rs-run'); return c && { text: c.textContent, wave: !!c.querySelector('.spin'), chip: [...c.querySelectorAll('.card-head .chip')].length, buttons: [...c.querySelectorAll('button')].map((b) => b.textContent) }; });
        res.tested++;
        if (!card || !/No sign of life for 31 minutes/.test(card.text)) fail(`${at}: the card's sentence (${JSON.stringify(card)})`);
        else {
          if (!card.wave) fail(`${at}: the wave is gone from the card`);
          if (card.chip) fail(`${at}: the card still says «running»`);
          if (card.buttons.join() !== 'Journal') fail(`${at}: a new button on the card (${card.buttons.join()})`);
        }
        if (theme === 'dark' && width === 1440 && process.env.USO_STALE_SHOTS) await page.screenshot({ path: path.join(process.env.USO_STALE_SHOTS, 'restore-card.png') });
        // it wakes: the job file's heartbeat moves on, the sentence goes at the next poll
        h.setState('restore-job', { ...restore, heartbeat: now });
        const gone = await page.waitForFunction(() => { const c = document.querySelector('.rs-run'); return c && !c.querySelector('.rs-stale') && /running/.test(c.textContent); }, null, { timeout: 8000 }).then(() => true, () => false);
        res.tested++;
        if (!gone) fail(`${at}: awake again, the sentence stays`);
        // an agent that doesn't know the word yet (an older state): as before
        h.setState('restore', { ...base, running: { id: restore.id, kind: restore.kind, what: restore.what, result: 'running', started: restore.started, step: 2, steps: 2 } });
        h.setState('restore-job', restore);
        await page.reload({ waitUntil: 'load' });
        await page.waitForSelector('.rs-run', { timeout: 15000 }).catch(() => {});
        res.tested++;
        if (await page.$('.rs-run .rs-stale')) fail(`${at}: an older agent's state says the sentence`);
        // the drill: its card under the tile
        h.setState('restore', { ...base, running: null, drill_running: { id: drill.id, stale: true, heartbeat: hb } });
        h.setState('restore-job', undefined);
        h.setState('restore-drill-job', drill);
        h.setPost('restore.drill_state', () => ({ ...dstate, running: { ...drill, stale: true } }));
        await page.goto(`${h.url}#/restore/drill`, { waitUntil: 'load' });
        await page.reload({ waitUntil: 'load' });
        const box = await page.waitForSelector('.rs-dr-run .rs-stale', { timeout: 15000 }).then(() => true, () => false);
        res.tested++;
        if (!box) fail(`${at}: a silent drill - no sentence on its card`);
        else {
          const d = await page.evaluate(() => { const c = document.querySelector('.rs-dr-run'); return { text: c.textContent, wave: !!c.querySelector('.spin'), buttons: c.querySelectorAll('button').length }; });
          if (!/No sign of life for 31 minutes/.test(d.text) || !d.wave || d.buttons) fail(`${at}: the drill's card (${JSON.stringify(d)})`);
        }
        if (theme === 'dark' && width === 1440 && process.env.USO_STALE_SHOTS) await page.screenshot({ path: path.join(process.env.USO_STALE_SHOTS, 'drill-card.png') });
        const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        res.tested++;
        if (wide) fail(`${at}: the page scrolls sideways`);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        h.setState('restore-drill-job', undefined);
        h.setPost('restore.drill_state', null);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// What the restore tester found (2.0.1): a whole share's dialog - a folder the state has nothing of is not ticked and never waited for,
// why it can't start stands above the entries, a size nobody measures is given up and said, a partner's newer state with its way; an
// ended handover offers nothing to fetch; «remove what came back» says that it deletes. USO_GONE_SHOTS=<folder>: pictures (de).
async function goneShare(browser) {
  const res = { route: 'restore', theme: 'gone share', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  const L = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'restore', 'lang', 'de.json'), 'utf8'));
  const now = Math.floor(Date.now() / 1000);
  const share = (base.shares_back || []).find((x) => x.exists && x.snaps);
  const pair = (base.partners || []).find((p) => p.kind === 'pair');
  const src = (n) => `/mnt/cache/${share.name}/.zfs/snapshot/uso-backup-20261212-0300/${n}`;
  const m = { id: 'run:20261212-0300', name: 'uso-backup-20261212-0300', time: now - 86400, ours: true, kopia: false, aside: null, partner: null, usb: null };
  const entry = (name, more = {}) => ({ name, kind: 'dir', bases: ['cache'], live: true, empty: false, bytes: 5e6, paths: [src(name)], ...more });
  const plan = (o = {}) => ({ stamp: 'x', token: 't', kind: 'files', what: share.name, method: 'swap', target: { path: share.path, snap: m.id, mode: 'swap', wake: false, owner: 'share', id: share.name, items: ['Alben'] },
    blockers: [], aside: [], stops: [], downtime: 0, fill_open: null, woke: null, sizes: { need: null, logical: null, apparent: null, measuring: true, compresses: true, scale: {}, paths: [src('Alben')], free: 2e12, what: 'files' },
    steps: [{ do: 'copy', from: src('Alben'), sources: [src('Alben')], to: `${share.path}/Alben.restored-x` }], notes: [{ key: 'note.files_ds_gaps', warn: true, params: { names: 'Fotos' } }], after: [],
    share_now: { share: share.name, state: 'data', exclusive: true, asleep: [], old: null, old_known: false }, moment: { ...m, parts: [] },
    options: { whole: true, nothing_live: false, entries: [entry('Fotos', { bases: [], bytes: null, paths: [], none: true }), entry('Alben', { bytes: null }), entry('Briefe')], asleep: [], woken: [], parts: ['cache'], share: share.name, moments: [{ ...m, bases: ['cache'], holds: ['cache'] }] }, ...o });
  const newer = { pair: pair.id, name: pair.name, unit: `share:${share.name}`, snap: 'uso-backup-20261213-0300', time: now - 3600, here: now - 86400, sure: true, share: share.name };
  const ended = { id: 'aabb0011', name: pair.name, kind: 'ticket', of: 'AltesNAS', expires: now + 86400, looked: now - 86400, tried: now, reachable: false, why: 'denied', looking: false, units: [], pools: [], ended: true, living: pair.id };
  try {
    for (const width of [1440, 375]) {
      const at = `${width}`;
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'de-CH' });
      await ctx.addInitScript(() => { try { localStorage.setItem('office.theme', 'dark'); localStorage.setItem('office.lang', 'de'); } catch (e) { /* none */ } });
      const page = await ctx.newPage();
      page.on('pageerror', (e) => fail(`${at}: page error: ${String(e.message).slice(0, 160)}`));
      const shot = async (name) => { if (process.env.USO_GONE_SHOTS) await page.screenshot({ path: path.join(process.env.USO_GONE_SHOTS, `${name}-de-${width}.png`) }); };
      const text = () => page.evaluate(() => (document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || '');
      const waitText = (t, ms = 8000) => page.waitForFunction((x) => ((document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || '').includes(x), t, { timeout: ms }).then(() => true, () => false);
      const open = async (p, sizes) => {
        h.setState('restore', base);
        h.setState('restore-sizes', sizes);
        h.setPost('restore.preview', () => ({ ok: true, preview: p }));
        await page.goto(`${h.url}#/restore/shares`, { waitUntil: 'load' });
        await page.reload({ waitUntil: 'load' });
        await page.waitForFunction((n) => [...document.querySelectorAll('#sso-desk .row .row-name')].some((x) => x.textContent === n), share.name, { timeout: 8000 });
        await page.evaluate((n) => { const r = [...document.querySelectorAll('#sso-desk .row')].find((x) => (x.querySelector('.row-name') || {}).textContent === n); if (![...r.querySelectorAll('button')].length) (r.querySelector('.row-head, .row-main') || r).click(); }, share.name);
        await page.waitForFunction((t) => [...document.querySelectorAll('#sso-desk button')].some((b) => b.textContent === t), L['sh.whole'], { timeout: 8000 });
        await page.evaluate((t) => [...document.querySelectorAll('#sso-desk button')].find((b) => b.textContent === t).click(), L['sh.whole']);
        if (!(await waitText(L['rd.items']))) fail(`${at}: the share's dialog didn't open`);
        res.tested++;
      };
      const boxes = () => page.evaluate(() => [...document.querySelectorAll('#sso-dialog .rs-entry')].map((l) => { const c = l.querySelector('input'); return [l.innerText.split('\n')[0], c.checked, c.disabled]; }));
      // 1. measured by and by: what the state doesn't have is not ticked, said, and nothing goes on measuring
      const sizes = { sizes: {}, queue: [src('Alben')], running: [] };
      await open(plan(), sizes);
      if (JSON.stringify(await boxes()) !== JSON.stringify([['Fotos/', false, true], ['Alben/', true, false], ['Briefe/', false, false]])) fail(`${at}: the entries' ticks: ${JSON.stringify(await boxes())}`);
      if (!(await text()).includes(L['rd.item_none'])) fail(`${at}: an entry the state doesn't have - its reason isn't there`);
      h.setState('restore-sizes', { sizes: { [src('Alben')]: { bytes: 5e6, apparent: 5e6, at: now } }, queue: [], running: [] });
      await page.waitForFunction((t) => !(document.querySelector('#sso-dialog') || {}).innerText.includes(t), L['rd.item_measuring'], { timeout: 8000 }).catch(() => fail(`${at}: «measuring …» stays`));
      await shot('05-restore-share-not-in-state');
      await page.click('#sso-dialog .rs-confirm input');
      if (await page.evaluate((t) => [...document.querySelectorAll('#sso-dialog button')].find((b) => b.textContent === t).disabled, L['rd.go'])) fail(`${at}: everything known and confirmed - it can't be started`);
      const wide = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
      if (wide) fail(`${at}: scrolls sideways`);
      // 2. nobody measures it (the agent started anew): asked for once more, then said, never waited for ever
      const before = h.posts.filter((x) => x.action === 'restore.preview').length;
      await open(plan(), { sizes: {}, queue: [], running: [] });
      if (!(await waitText(L['rd.measure_again'], 30000))) fail(`${at}: a size nobody measures is waited for`);
      if ((await text()).includes(L['rd.item_measuring'])) fail(`${at}: given up, and still «measuring …»`);
      const asked = h.posts.filter((x) => x.action === 'restore.preview').length - before;
      if (asked !== 2) fail(`${at}: asked for ${asked} times, not once more`);
      // 3. blocked: the reason stands above the entries; a partner's newer state with its way
      await open(plan({ blockers: [{ key: 'restore_nothing_chosen', params: {} }], sizes: null, newer_at: newer }), { sizes: {}, queue: [], running: [] });
      const y = await page.evaluate(() => { const b = document.querySelector('#sso-dialog .rs-blocker'), e = document.querySelector('#sso-dialog .rs-entries'); return b && e ? b.getBoundingClientRect().top < e.getBoundingClientRect().top : null; });
      if (y !== true) fail(`${at}: why it can't start doesn't stand above the entries`);
      const fetch = L['pa.fetch'].replace('{name}', pair.name);
      if (!(await text()).includes(fetch)) fail(`${at}: the partner's newer state has no way to fetch it`);
      await shot('06-restore-share-newer-at-partner');
      h.setPost('restore.preview', () => ({ ok: true, preview: { ...plan(), kind: 'partner', what: 'x', target: { pair: pair.id, unit: newer.unit, snap: newer.snap }, options: {}, moment: null, notes: [], sizes: null } }));
      await page.evaluate((t) => [...document.querySelectorAll('#sso-dialog button')].find((b) => b.textContent === t).click(), fetch);
      await page.waitForTimeout(400);
      const last = (h.posts.filter((x) => x.action === 'restore.preview').pop() || {}).data || {};
      if (last.kind !== 'partner' || last.snap !== newer.snap) fail(`${at}: «${fetch}» asked for ${JSON.stringify(last).slice(0, 120)}`);
      await page.keyboard.press('Escape');
      // 4. a handover that has ended
      h.setState('restore', { ...base, partners: [ended, ...base.partners] });
      await page.goto(`${h.url}#/restore/move`, { waitUntil: 'load' });
      await page.reload({ waitUntil: 'load' });
      const said = L['pt.ended'].replace('{name}', pair.name);
      if (!(await page.waitForFunction((t) => document.querySelector('#sso-desk').innerText.includes(t), said, { timeout: 8000 }).then(() => true, () => false))) fail(`${at}: the ended handover isn't said`);
      const step = await page.evaluate((t) => { const c = [...document.querySelectorAll('#sso-desk .callout')].find((x) => x.innerText.includes(t)); if (c) c.scrollIntoView({ block: 'center' }); return c ? [...c.parentElement.querySelectorAll('button')].map((b) => b.textContent).join('|') : null; }, said);
      if (step !== L['pt.look']) fail(`${at}: the ended handover offers more (or less) than «${L['pt.look']}»: ${step}`);
      await shot('07-restore-ticket-ended');
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// K23 (2.1.1): something new on the server - «No, for good» and «Decide later» in the Apply dialog, what Apply then sends; what was left
// open on the overview: no orange box any more, one quiet line with the way there. UC_SHOTS=<folder>: pictures (de, fr)
async function newAnswers(browser) {
  const res = { route: 'new answers', theme: 'dark', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({ demo: true });
  const read = (...f) => JSON.parse(fs.readFileSync(path.join(REPO, ...f), 'utf8'));
  const setup = read('tests', 'ui', 'demo', 'post', 'backup.setup_get.json');
  const demo = read('tests', 'ui', 'demo', 'backup.json');
  const p = setup.plan;
  const like = (name) => JSON.parse(JSON.stringify(p.containers.find((c) => c.name === name)));
  p.containers.push({ ...like('Grafana'), name: 'paperless-ngx', image: 'paperless-ngx', previous: false, why: 'new', stop: true, binds: [{ share: 'appdata', path: 'paperless-ngx', rw: true }] });
  Object.assign(p.containers.find((c) => c.name === 'immich_machine_learning'), { why: 'new', previous: false });
  p.vms.push({ ...JSON.parse(JSON.stringify(p.vms[0])), name: 'Testlabor', why: 'new', disks: [{ share: 'domains', source: '/mnt/user/domains/Testlabor/vdisk1.img', bytes: 9e9, apparent: 4e10 }] });
  const ad = p.shares.find((s) => s.name === 'appdata');
  ad.waiting = [{ dir: 'paperless-ngx', bytes: 2.1e9 }, { dir: 'notizen', bytes: 3e8 }];
  ad.folders.push({ dir: 'paperless-ngx', container: 'paperless-ngx' });
  p.kopia = { ...p.kopia, enabled: true, running: true, ready: true, problem: null, connected: true, storage: 's3' };
  [p.O, p.P].forEach((x) => { x['kopia|enabled'] = 'yes'; x['share|appdata|mode'] = 'kopia'; x['share|UnraidSecretaryOffice|mode'] = 'kopia'; x['share|appdata|kopia_known'] = ['/emby/', '/grafana/', '/immich/', '/kopia/', '/mariadb-nextcloud/', '/prometheus/']; x['share|appdata|kopia_ignore'] = ['/kopia/']; });
  p.P['docker|known'] = [...p.O['docker|known'], 'immich_machine_learning', 'paperless-ngx'];
  Object.assign(p.P, { 'vm|Testlabor|mode': 'snapshot', 'vm|Testlabor|prepare': 'none' });
  p.declined = {};
  const wait = { folders: [{ share: 'appdata', folder: 'paperless-ngx', bytes: 2.1e9 }, { share: 'appdata', folder: 'notizen', bytes: 3e8 }], apps: ['paperless-ngx'], vms: ['Testlabor'] };
  const none = { folders: [], with: [], apps: [], vms: [], shares: [] };
  try {
    for (const [lang, locale, widths] of [['de', 'de-CH', [1440, 390]], ['fr', 'fr-CH', [1440, 390]]]) {
      const W = read('public', 'desks', 'backup', 'lang', `${lang}.json`);
      for (const width of widths) {
        const fail = (what) => res.fails.push(`${lang} ${width}: ${what}`);
        const ctx = await browser.newContext({ viewport: { width, height: 1000 }, locale });
        await ctx.addInitScript((l) => { try { localStorage.setItem('office.theme', 'dark'); localStorage.setItem('office.lang', l); } catch (e) { /* none */ } }, lang);
        const page = await ctx.newPage();
        page.on('pageerror', (e) => fail(`page error: ${String(e.message).slice(0, 160)}`));
        const shot = async (n) => { if (process.env.UC_SHOTS) await page.screenshot({ path: path.join(process.env.UC_SHOTS, `${n}-${lang}-${width}.png`) }); };
        const go = async (route) => { await page.goto('about:blank'); await page.goto(`${h.url}#/${route}`, { waitUntil: 'load' }); };
        const flat = async (what) => { if (await page.evaluate(() => { const d = document.getElementById('sso-dialog'); return document.documentElement.scrollWidth > document.documentElement.clientWidth || (!!d && d.scrollWidth > d.clientWidth + 1); })) fail(`${what} scrolls sideways`); };
        // a button in the dialog, by its words and the row it stands in; what it is not: out of sight, cut off
        const press = async (text, row) => {
          const b = row ? page.locator('#sso-dialog .bk-newlist > li', { hasText: row }).first().getByRole('button', { name: text, exact: true }) : page.locator('#sso-dialog').getByRole('button', { name: text, exact: true });
          res.tested++;
          if (await b.count() !== 1) { fail(`«${text}»${row ? ` in the row ${row}` : ''} is there ${await b.count()} times`); return; }
          await b.click({ timeout: 4000 }).catch((e) => fail(`«${text}»: ${String(e.message).slice(0, 120)}`));
          await page.waitForTimeout(150);
        };
        const says = async (t) => ((await page.locator('#sso-dialog').innerText().catch(() => '')).includes(t));
        const open = async () => {
          h.setPost('backup.setup_get', () => setup);
          await go('backup/setup');
          const apply = page.locator('#sso').getByRole('button', { name: W['setup.review'], exact: true }).first();
          await apply.waitFor({ timeout: 12000 });
          await apply.click();
          await page.locator('#sso-dialog .bk-newlist').first().waitFor({ timeout: 8000 });
        };
        const kept = [];
        h.setPost('backup.setup_decline', (r) => { kept.push(['keep', r.key]); return { ok: true, declined: {} }; });
        h.setPost('backup.setup_decline_undo', (r) => { kept.push(['undo', r.key]); return { ok: true }; });
        h.setPost('backup.setup_apply', () => ({ ok: true }));
        // 1. no for good to an app and a folder, later to the VM and the share: what Apply sends
        await open();
        await page.locator('#sso-dialog .bk-newlist').first().evaluate((x) => x.scrollIntoView({ block: 'end' }));
        await shot('pruefen-1-vorschlag');
        if (!(await says(W['setup.answers'].replace('{no}', W['setup.no']).replace('{later}', W['setup.later_go'])))) fail('the dialog doesn\'t say what the two answers mean');
        await flat('the dialog');
        await press(W['setup.no'], 'paperless-ngx');
        await press(W['setup.no'], 'appdata/notizen');
        await press(W['setup.later_go'], 'Testlabor');
        await press(W['setup.later_go'], 'Schule');
        const more = page.locator('#sso-dialog .bk-newlist > li', { hasText: 'immich_machine_learning' });
        if (await more.getByRole('button', { name: W['setup.later_go'], exact: true }).count() !== 1 || await more.getByRole('button', { name: W['setup.no'], exact: true }).count()) fail('a new container of an app that is backed up can be answered with no: that would be the whole app\'s');
        await flat('the dialog, answered');
        await page.locator('#sso-dialog .bk-newlist').nth(1).scrollIntoViewIfNeeded();
        await shot('pruefen-2-beantwortet');
        await press(W['setup.apply_go']);
        const sent = ((h.posts.filter((x) => x.action === 'backup.setup_apply').pop() || {}).data || {}).decisions;
        if (!sent) fail('Apply sent nothing');
        else {
          const has = (k, v) => (sent[k] || []).includes(v);
          if (!has('docker|known', 'paperless-ngx') || !has('docker|skip', 'paperless-ngx')) fail(`the app: known ${JSON.stringify(sent['docker|known'])}, skip ${JSON.stringify(sent['docker|skip'])}`);
          if (!has('share|appdata|kopia_ignore', '/notizen/') || !has('share|appdata|kopia_ignore', '/paperless-ngx/')) fail(`the folders: ${JSON.stringify(sent['share|appdata|kopia_ignore'])}`);
          const open2 = Object.keys(sent).filter((k) => /\|(Testlabor|Schule)\|/.test(k));
          if (open2.length) fail(`left open, and still sent: ${open2.join(', ')}`);
          if (sent['share|appdata|mode'] !== 'kopia' || has('docker|skip', 'Grafana')) fail('what is backed up changed');
        }
        if (JSON.stringify(kept.map((x) => x.join(' ')).sort()) !== JSON.stringify(['keep share|Schule|decide_later', 'keep vm|Testlabor|decide_later'])) fail(`remembered as open: ${JSON.stringify(kept)}`);
        // 2. to all of them at once
        await open();
        await press(W['setup.no_all']);
        if (!(await page.locator('#sso-dialog .bk-newlist > li', { hasText: 'Schule' }).innerText()).includes(W['setup.mode.off'])) fail('no to all: the share isn\'t «not backed up»');
        await press(W['setup.apply_go']);
        const all = ((h.posts.filter((x) => x.action === 'backup.setup_apply').pop() || {}).data || {}).decisions || {};
        if (all['share|Schule|mode'] !== 'off' || all['vm|Testlabor|mode'] !== 'off') fail(`no to all sent ${all['share|Schule|mode']}, ${all['vm|Testlabor|mode']}`);
        // 2b. over the steps (K25): one no for all of it before anything was changed, «Discard» takes it back
        h.setPost('backup.setup_get', () => setup);
        await go('backup/setup');
        const head = page.locator('#sso-desk .bk-newhead');
        await head.waitFor({ timeout: 12000 }).catch(() => fail('nothing over the steps says what waits'));
        await shot('schritte-1-wartet');
        await flat('the setup with what waits');
        res.tested++;
        await head.getByRole('button', { name: W['setup.no_all'], exact: true }).click({ timeout: 4000 }).catch((e) => fail(`no to all over the steps: ${String(e.message).slice(0, 120)}`));
        await page.waitForTimeout(200);
        const said = W['setup.new_no'].other.split('{n}')[1].split('(')[0].trim();
        if (!(await head.innerText()).includes(said)) fail(`no to all over the steps isn't said: ${(await head.innerText()).slice(0, 160)}`);
        await shot('schritte-2-nein');
        await page.locator('#sso').getByRole('button', { name: W['setup.discard'], exact: true }).first().click({ timeout: 4000 }).catch((e) => fail(`discard: ${String(e.message).slice(0, 120)}`));
        await page.waitForTimeout(200);
        if ((await head.innerText()).includes(said)) fail('discarded, and the no is still there');
        // 2c. left open before, answered now: the server hears of it with Apply, not at the click
        const noted = { ...setup, plan: { ...setup.plan, declined: { ...(setup.plan.declined || {}), 'vm|Testlabor|decide_later': { value: 'yes', time: 1 }, 'share|Schule|decide_later': { value: 'yes', time: 1 } } } };
        h.setPost('backup.setup_get', () => noted);
        await go('backup/setup');
        await head.waitFor({ timeout: 12000 }).catch(() => fail('left open: nothing over the steps says what waits'));
        kept.length = 0;
        await head.getByRole('button', { name: W['setup.no_all'], exact: true }).click({ timeout: 4000 }).catch((e) => fail(`no to what was left open: ${String(e.message).slice(0, 120)}`));
        await page.waitForTimeout(200);
        if (kept.length) fail(`told the server before Apply: ${JSON.stringify(kept)}`);
        await page.locator('#sso').getByRole('button', { name: W['setup.review'], exact: true }).first().click({ timeout: 4000 }).catch((e) => fail(`review: ${String(e.message).slice(0, 120)}`));
        await page.locator('#sso-dialog .bk-newlist').first().waitFor({ timeout: 8000 }).catch(() => fail('no dialog'));
        await press(W['setup.apply_go']);
        const answered = ((h.posts.filter((x) => x.action === 'backup.setup_apply').pop() || {}).data || {}).answered;
        if (JSON.stringify(Object.keys(answered || {}).sort()) !== JSON.stringify(['share|Schule|decide_later', 'vm|Testlabor|decide_later'])) fail(`Apply carries the answers ${JSON.stringify(answered)}`);
        // 3. the overview: asked about - an orange box; left open - only the quiet line, its button leads to the setup
        const box = W['waiting.folders'].other.split('{')[1].split('}')[1].trim().split(':')[0];
        const overview = async (waiting) => {
          h.setState('backup', { ...demo, settings_found: true, waiting });
          await go('backup');
          await page.waitForSelector('#sso-desk .row, #sso-desk table', { timeout: 8000 }).catch(() => {});
          await page.waitForTimeout(400);
          return page.evaluate((b) => ({ box: [...document.querySelectorAll('#sso-desk .callout')].filter((c) => c.innerText.includes(b)).length, line: [...document.querySelectorAll('#sso-desk .bk-left-open')].map((x) => ({ text: x.innerText, orange: x.classList.contains('callout') || !!x.closest('.callout') })) }), `${box}:`);
        };
        const asked = await overview({ ...wait, open: none });
        if (asked.box !== 1 || asked.line.length) fail(`nobody said anything: ${JSON.stringify(asked)}`);
        const quiet = await overview({ ...wait, open: { folders: ['appdata/notizen'], with: ['appdata/paperless-ngx'], apps: ['paperless-ngx'], vms: ['Testlabor'], shares: ['Schule'] } });
        if (quiet.box || quiet.line.length !== 1 || quiet.line[0].orange || !/^\D*4\D/.test(quiet.line[0].text) || !['Schule', 'paperless-ngx', 'Testlabor', 'notizen'].every((x) => quiet.line[0].text.includes(x))) fail(`all left open: ${JSON.stringify(quiet)}`);
        await flat('the overview');
        if (quiet.line.length) {
          await page.locator('#sso-desk .bk-left-open').scrollIntoViewIfNeeded();
          await shot('ueberblick-offen');
          res.tested++;
          await page.locator('#sso-desk .bk-left-open button').click({ timeout: 4000 }).catch((e) => fail(`the quiet line's button: ${String(e.message).slice(0, 120)}`));
          await page.waitForFunction(() => location.hash === '#/backup/setup', null, { timeout: 4000 }).catch(() => fail('the quiet line doesn\'t lead to the setup'));
        }
        h.setState('backup', undefined);
        await ctx.close();
      }
    }
  } catch (e) {
    res.fails.push(`stopped: ${String(e && e.message).slice(0, 300)}`);
  } finally {
    await h.close();
  }
  res.ms = Date.now() - t0;
  return res;
}
// K27 (2.1.2): Ms. Dustdevil's Docker room - an image built here says so and the dialog before removing too, «can be pulled again» only
// for the others; a build cache nobody asked about: said, the button asks; a drill is no backup. UC_SHOTS=<folder>: pictures (de)
async function imageOrigin(browser) {
  const res = { route: 'image origin', theme: 'dark', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({ demo: true });
  const read = (...f) => JSON.parse(fs.readFileSync(path.join(REPO, ...f), 'utf8'));
  const W = read('public', 'desks', 'cleanup', 'lang', 'de.json');
  const demo = read('tests', 'ui', 'demo', 'cleanup.json');
  const image = (name, pull) => ({ id: `image:${name}`, kind: 'image', image_id: `sha256:${name}`, refs: [name], name, category: 'unused', bytes: 4.2e8, created: 1791398414, path: null, pull, used_by: [], notes: [], why: null, force: false });
  const never = { at: null, size: null, reclaimable: null, count: null, shared: null, fail: null, run: null, last: null, images_gone: null };
  const state = { ...demo, docker: { ...demo.docker, cache_at: null, build: never, list: [...demo.docker.list, image('nginx:1.27', true), image('werkzeug:latest', false), image('altes-labor:3', null)] } };
  try {
    for (const width of [1440, 390]) {
      const fail = (what) => res.fails.push(`${width}: ${what}`);
      const ctx = await browser.newContext({ viewport: { width, height: 1000 }, locale: 'de-CH' });
      await ctx.addInitScript(() => { try { localStorage.setItem('office.theme', 'dark'); localStorage.setItem('office.lang', 'de'); } catch (e) { /* none */ } });
      const page = await ctx.newPage();
      page.on('pageerror', (e) => fail(`page error: ${String(e.message).slice(0, 160)}`));
      const shot = async (n) => { if (process.env.UC_SHOTS) await page.screenshot({ path: path.join(process.env.UC_SHOTS, `${n}-de-${width}.png`) }); };
      const flat = async (what) => { if (await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth)) fail(`${what} is wider than the page`); };
      const text = (sel) => page.locator(sel).first().innerText().catch(() => '');
      h.setState('cleanup', state);
      h.setPost('cleanup.cache_ask', () => ({ ok: true, state: { ...state, docker: { ...state.docker, cache_at: 1791551074, build: { ...never, at: 1791551074, size: 0, reclaimable: 0, count: 0, shared: 0 } } } }));
      await page.goto('about:blank');
      await page.goto(`${h.url}#/cleanup/tidy/docker`, { waitUntil: 'load' });
      await page.getByText('werkzeug:latest').first().waitFor({ timeout: 12000 });
      res.tested++;
      let t = await text('#sso-desk');
      for (const k of ['img.built', 'img.unknown', 'docker.build_never', 'docker.ask_now']) if (!t.includes(W[k])) fail(`the Docker room doesn't say «${W[k]}»`);
      if (t.split(W['img.built']).length !== 2) fail('«built here» stands at more than the one image built here');
      await flat('the Docker room');
      await page.getByText(W['docker.build_never']).first().scrollIntoViewIfNeeded();
      await shot('k27-1-images');
      for (const name of ['nginx:1.27', 'werkzeug:latest', 'altes-labor:3']) {
        const box = page.locator(`#sso-desk [data-place="item:image:${name}"] input[type=checkbox], #sso-desk .row:has-text("${name}") input[type=checkbox]`).first();
        await box.check({ timeout: 4000 }).catch((e) => fail(`${name} can't be ticked: ${String(e.message).split('\n')[0].slice(0, 120)}`));
      }
      const remove = page.locator('#sso').getByRole('button', { name: new RegExp(`^${W['remove.button'] || 'Entfernen'}`) }).last();
      await remove.click({ timeout: 4000 }).catch((e) => fail(`no button to remove: ${String(e.message).split('\n')[0].slice(0, 120)}`));
      await page.waitForTimeout(300);
      t = await text('#sso-dialog');
      res.tested++;
      for (const say of [W['remove.images_built'].one.replace('{names}', 'werkzeug:latest'), W['remove.images_unknown'].one.replace('{names}', 'altes-labor:3'), W['remove.images_rest']]) if (!t.includes(say)) fail(`before removing it isn't said: «${say}» - ${t.slice(0, 300)}`);
      if (t.replace(W['remove.images_rest'], '').includes(W['remove.images'])) fail('before removing «images can be pulled again» is still said of all');
      await shot('k27-2-entfernen');
      await page.keyboard.press('Escape');
      await page.waitForTimeout(200);
      await page.getByRole('button', { name: W['docker.ask_now'], exact: true }).first().click({ timeout: 4000 }).catch((e) => fail(`«Ask now»: ${String(e.message).split('\n')[0].slice(0, 120)}`));
      await page.waitForTimeout(400);
      res.tested++;
      if (!h.posts.some((x) => x.action === 'cleanup.cache_ask')) fail('«Ask now» asked nothing');
      if ((await text('#sso-desk')).includes(W['docker.build_never'])) fail('asked, and «not asked yet» still stands there');
      h.setState('cleanup', { ...state, backup_running: true, busy_what: 'drill' });
      await page.goto('about:blank');
      await page.goto(`${h.url}#/cleanup/tidy/docker`, { waitUntil: 'load' });
      await page.getByText('werkzeug:latest').first().waitFor({ timeout: 12000 });
      t = await text('#sso-desk');
      res.tested++;
      if (!t.includes(W['notice.drill']) || t.includes(W['notice.backup'])) fail('a drill is still called a backup');
      await shot('k27-3-uebung');
      await ctx.close();
    }
  } catch (e) {
    res.fails.push(`stopped: ${String(e && e.message).slice(0, 300)}`);
  } finally {
    await h.close();
  }
  res.ms = Date.now() - t0;
  return res;
}
// 2.0.2: what a partner's copy is without - the overview's callout until «I know, thanks», the row's label, the partner's row with how
// full it is; Mr. Restori's earlier copies under the newer one, fetched by their stamp. USO_COPY_SHOTS=<folder>: pictures (de).
async function partnerCopy(browser) {
  const res = { route: 'backup', theme: 'partner copy', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const read = (...f) => JSON.parse(fs.readFileSync(path.join(REPO, ...f), 'utf8'));
  const bk = read('tests', 'ui', 'states', 'backup.json');
  const rs = read('tests', 'ui', 'states', 'restore.json');
  const setup = read('tests', 'ui', 'states', 'post', 'backup.setup_get.json');
  const B = read('public', 'desks', 'backup', 'lang', 'de.json');
  const R = read('public', 'desks', 'restore', 'lang', 'de.json');
  const O = read('public', 'lang', 'de.json');
  const now = Math.floor(Date.now() / 1000);
  const id = bk.partners[0].id, name = bk.partners[0].name;
  const say = (t, o) => Object.entries(o).reduce((x, [k, v]) => x.split(`{${k}}`).join(String(v)), typeof t === 'string' ? t : t[o.n === 1 ? 'one' : 'other']);
  const left = [{ unit: 'share:docs', path: 'docs/Fotos', owner: null }];
  const run = { ...bk.partners[0].last, sent: 3, skipped: [], failed: [{ unit: 'share:appdata', why: 'refused_quota' }], left, time: now - 1800 };
  const key = `${id}|docs/Fotos`;
  const space = { used: 41.9e9, quota: 42949672960, aside: 3.3e9, free: 9e11, time: now - 1700 };
  const state = { ...bk, running: false, place_home: null, partner_left: { known: ['x|old'], partners: [{ id, name, list: ['docs/Fotos'], keys: [key], owned: [] }] },
    kopia_cache: { path: 'appdata/kopia/cache', bytes: 7.5e9, container: 'kopia', target: '/cache', partners: [name] },
    partners: [{ ...bk.partners[0], units: ['place', 'share:appdata', 'share:docs'], last: run, space }],
    history: [{ ...bk.history[0], result: 'warnings', warnings: 1, partner: [run], warning_items: [{ code: 'partner_quota', params: { partner: name, used: '41900000000', quota: '42949672960' } }] }, ...bk.history.slice(1)],
    protection: { ...bk.protection, ...Object.fromEntries(bk.shares.filter((x) => !x.flash).slice(0, 1).map((x) => [`share:${x.name}`, { level: 'local', set: 'local', why: [], since: null, partners: [name], missed: [], lacks: [{ name, list: ['Fotos'] }] }])) } };
  const unit = rs.partners[0].units.find((u) => u.unit === 'share:appdata');
  const old = { stamp: '20261223-0331', time: now - 86400, bytes: 3.3e9, snaps: [{ name: 'uso-backup-20261222-0317', used: 0, referenced: 3.3e9, creation: now - 100000 }, { name: 'uso-backup-20261221-0317', used: 1e6, referenced: 3.2e9, creation: now - 190000 }] };
  const rstate = { ...rs, partners: [{ ...rs.partners[0], old_known: true, old_bytes: 3.3e9, units: rs.partners[0].units.map((u) => (u === unit ? { ...u, snaps: u.snaps.slice(0, 1), lacks: ['jellyfin/data'], old: [old] } : u)) }] };
  try {
    for (const width of [1440, 375]) {
      const at = `${width}`;
      const ctx = await browser.newContext({ viewport: { width, height: 1000 }, locale: 'de-CH' });
      await ctx.addInitScript(() => { try { localStorage.setItem('office.theme', 'dark'); localStorage.setItem('office.lang', 'de'); } catch (e) { /* none */ } });
      const page = await ctx.newPage();
      page.on('pageerror', (e) => fail(`${at}: page error: ${String(e.message).slice(0, 160)}`));
      const shot = async (n) => { if (process.env.USO_COPY_SHOTS) await page.screenshot({ path: path.join(process.env.USO_COPY_SHOTS, `${n}-de-${width}.png`) }); };
      const desk = () => page.evaluate(() => document.querySelector('#sso-desk').innerText);
      const has = (t, ms = 8000) => page.waitForFunction((x) => document.querySelector('#sso-desk').innerText.includes(x), t, { timeout: ms }).then(() => true, () => false);
      const go = async (route) => { await page.goto(`${h.url}#/${route}`, { waitUntil: 'load' }); await page.reload({ waitUntil: 'load' }); };
      const wide = async (what) => { if (await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth)) fail(`${at}: ${what} scrolls sideways`); };
      // 1. the overview: the callout, the row's label, the count in all
      h.setState('backup', state);
      await go('backup');
      const text = say(B['notice.partner_left'], { n: 1, partner: name, list: 'docs/Fotos' });
      if (!(await has(text))) fail(`${at}: the callout isn't there: «${text}»`);
      const label = say(O['protect.why.partner_lacks'], { name, list: 'Fotos' });
      if (!(await desk()).includes(label)) fail(`${at}: the row doesn't say «${label}»`);
      if (!(await desk()).includes(say(B['protection_sum_lacks'], { n: 1 }))) fail(`${at}: the count in all doesn't say it`);
      await page.evaluate((t) => { const c = [...document.querySelectorAll('#sso-desk .callout')].find((x) => x.innerText.includes(t)); if (c) c.scrollIntoView({ block: 'center' }); }, text);
      await shot('01-backup-partner-lacks');
      await page.evaluate((t) => { const c = [...document.querySelectorAll('#sso-desk th, #sso-desk .chip')].find((x) => x.textContent === t); if (c) c.scrollIntoView({ block: 'center' }); }, label);
      await shot('02-backup-row');
      await wide('the overview');
      // 2. the partner's row: why, how full and when, the earlier copies, Kopia's cache
      await go('backup/partners');
      await has(B['partner.section']);
      const row = await desk();
      ['refused_quota'].forEach((w) => { if (!row.includes(B['partner.why_short.' + w])) fail(`${at}: the partner's row names no reason (${w})`); });
      if (!/Belegt|belegt: /.test(row) || !row.includes('appdata/kopia/cache')) fail(`${at}: the partner's row - how full it is, Kopia's cache: ${row.slice(0, 400)}`);
      await page.evaluate((t) => { const c = [...document.querySelectorAll('#sso-desk h2')].find((x) => x.textContent === t); if (c) c.scrollIntoView({ block: 'start' }); }, B['partner.section']);
      await shot('03-backup-partner-full');
      await wide('the partner section');
      // 3. «I know, thanks» sends what was known before and these, and the callout goes
      await go('backup');
      await has(text);
      h.setPost('backup.setup_decline', () => ({ ok: true, declined: {} }));
      await page.evaluate(([t, b]) => { const c = [...document.querySelectorAll('#sso-desk .callout')].find((x) => x.innerText.includes(t)); [...c.querySelectorAll('button')].find((x) => x.textContent === b).click(); }, [text, B['notice.place_known']]);
      await page.waitForTimeout(300);
      const sent = (h.posts.filter((x) => x.action === 'backup.setup_decline').pop() || {}).data || {};
      if (sent.key !== 'notice|partner_left' || JSON.stringify(sent.value) !== JSON.stringify(['x|old', key])) fail(`${at}: «${B['notice.place_known']}» sent ${JSON.stringify(sent).slice(0, 160)}`);
      if ((await desk()).includes(text)) fail(`${at}: known, and still said`);
      res.tested++;
      // 4. the setup: a share put onto its partner says at once what stays here
      const plan = JSON.parse(JSON.stringify(setup));
      const sh = plan.plan.shares.find((x) => x.name === 'appdata');
      sh.children = ['cache/appdata/drop'];
      delete sh.partner_left;
      h.setPost('backup.setup_get', () => plan);
      await go('backup/setup');
      const less = say(B['setup.partner_left'], { list: 'drop' });
      if (!(await has(less, 12000))) fail(`${at}: the setup doesn't say «${less}»`);
      await page.evaluate((t) => { const c = [...document.querySelectorAll('#sso-desk .chip')].find((x) => x.textContent === t); if (c) c.scrollIntoView({ block: 'center' }); }, less);
      await shot('04-setup-partner-lacks');
      await wide('the setup');
      // 4b. 2.1.2: Kopia's own keys go along - on the overview until «I know, thanks», each way by itself, beside what the copy is without; in
      // Kopia's row with the button, before Apply; and once they no longer do, first a backup, then what is left to do
      const kc = plan.plan.containers.find((c) => c.kopia) || {};
      if (!kc.name) fail(`${at}: the stub's plan has no Kopia container`);
      const way = (path, kind) => ({ key: `folder|${path}`, what: 'folder', path, share: 'appdata', kind, got: true });
      const fold = (path, kind, own = false) => ({ share: 'appdata', rel: path.slice(8), path, kind, own, since: 0 });
      const keysOf = (ways, more = {}) => ({ container: kc.name, share: 'appdata', rel: 'kopia', path: 'appdata/kopia', env: [], own: false, stored: null, folders: ways.map((w) => fold(w.path, w.kind)), usb: null, stays: [], past: [], known: [], looked: ['appdata', 'docs'], env_sure: true, time: now - 7200, disks: [],
        partners: ways.length ? [{ id, name, ways, folder: true, env: false, sure: true }] : [], ...more });
      const onDesk = (t) => page.evaluate((x) => [...document.querySelectorAll('#sso-desk .callout')].some((c) => c.innerText.includes(x)), t);
      const see = (t) => page.evaluate((x) => { const c = [...document.querySelectorAll('#sso-desk .callout')].find((y) => y.innerText.includes(x)); if (c) c.scrollIntoView({ block: 'center' }); }, t);
      const thanks = async (t) => {
        await page.evaluate(([x, k]) => { const c = [...document.querySelectorAll('#sso-desk .callout')].find((y) => y.innerText.includes(x)); [...c.querySelectorAll('button')].find((y) => k.includes(y.textContent)).click(); }, [t, [B['notice.place_known'], B['keys.done']]]);
        await page.waitForTimeout(300);
        return (h.posts.filter((x) => x.action === 'backup.setup_decline').pop() || {}).data || {};
      };
      const now1 = way('appdata/kopia', 'now');
      const goes = say(B['keys.goes'], { path: 'appdata/kopia', share: 'appdata', names: name });
      h.setState('backup', { ...state, kopia_keys: keysOf([now1]) });
      await go('backup');
      if (!(await has(goes))) fail(`${at}: the overview doesn't say «${goes}»`);
      if (!(await onDesk(text))) fail(`${at}: with Kopia's keys the other folder that copy is without isn't said any more`);
      await see(goes);
      await shot('06-backup-kopia-keys');
      await wide('the overview with Kopia\'s keys');
      const kept = await thanks(goes);
      if (kept.key !== 'notice|kopia_keys_known' || JSON.stringify(kept.value) !== JSON.stringify([`${id}|goes|appdata/kopia`])) fail(`${at}: Kopia's keys known - sent ${JSON.stringify(kept).slice(0, 160)}`);
      // (the partner's own row goes on saying it: the callout is what goes)
      if (await onDesk(goes)) fail(`${at}: Kopia's keys known, and still said`);
      // a new way: said again, that one alone - and a USB disk of plain files is on the overview too
      const aside = 'appdata/kopia.before-dataset-20270101-010203';
      const older = say(B['keys.old'], { path: aside, share: 'appdata', names: say(B['keys.to_both'], { names: name, disks: 'Archiv' }) });
      const stick = say(B['keys.usb'], { path: aside, share: 'appdata', names: 'Archiv' });
      h.setState('backup', { ...state, kopia_keys: keysOf([now1, way(aside, 'old')], { known: kept.value, usb: { names: ['Archiv'], ids: ['ab12cd34'], folders: [fold(aside, 'old')], env: false, sure: true } }) });
      await go('backup');
      if (!(await has(older)) || (await onDesk(stick))) fail(`${at}: a new way of the keys isn't said in one text: «${older}»`);
      if (await onDesk(goes)) fail(`${at}: with the new way the one thanked for is said again`);
      await see(older);
      await shot('09-backup-kopia-keys-old');
      await wide('the overview with an old folder of Kopia\'s');
      res.tested++;
      h.setState('backup', { ...state, kopia_keys: keysOf([now1]) });
      await go('backup/setup');
      if (!(await has(goes, 12000))) fail(`${at}: Kopia's row in the setup doesn't say «${goes}»`);
      const made = await page.evaluate((t) => { const x = [...document.querySelectorAll('#sso-desk button')].find((y) => y.textContent === t && y.closest('.row') && y.closest('.row').querySelector('.callout')); if (x) x.scrollIntoView({ block: 'center' }); return x ? x.closest('.row').innerText : ''; }, B['dsw.make']);
      if (!made) fail(`${at}: Kopia's row has no «${B['dsw.make']}»`);
      if (made.includes(B['keys.way_button'])) fail(`${at}: Kopia's row sends to the button that stands right below`);
      await shot('07-setup-kopia-keys');
      await wide('the setup with Kopia\'s keys');
      // not all looked at: no all-clear
      h.setState('backup', { ...state, kopia_keys: keysOf([], { own: true, folders: [fold('appdata/kopia', 'now', true)], stays: ['appdata/kopia'], looked: [] }) });
      await go('backup/setup');
      if (!(await has(B['setup.ct_kopia_unknown'], 12000)) || (await desk()).includes(B['setup.ct_kopia'])) fail(`${at}: a pool asleep, and Kopia's row doesn't say «${B['setup.ct_kopia_unknown']}»`);
      await page.evaluate((t) => { const c = [...document.querySelectorAll('#sso-desk .chip')].find((x) => x.textContent === t); if (c) c.scrollIntoView({ block: 'center' }); }, B['setup.ct_kopia_unknown']);
      await shot('10-setup-kopia-unknown');
      await wide('the setup, not known');
      res.tested++;
      // a dataset of its own, all looked at: «found none», how deep he looked, and the way back in the same row - its dialog says that the keys travel again
      const kids = sh.children;
      sh.children = ['cache/appdata/drop', 'cache/appdata/kopia'];
      h.setState('backup', { ...state, kopia_keys: keysOf([], { own: true, folders: [fold('appdata/kopia', 'now', true)], stays: ['appdata/kopia'], looked: plan.plan.shares.map((x) => x.name) }) });
      h.setPost('backup.folder_look', () => ({ ok: true, target: { path: '/mnt/cache/appdata/kopia', dataset: 'cache/appdata/kopia' }, blockers: [], last: { time: now - 3600, result: 'ok', fresh: true, unit: true }, stops: { containers: [kc.name], vm: null }, bytes: 4.2e6, downtime: 31, snapshots: { n: 3 } }));
      await go('backup/setup');
      if (!(await has(B['setup.ct_kopia'], 12000))) fail(`${at}: nothing goes, all looked at, and Kopia's row doesn't say «${B['setup.ct_kopia']}»`);
      const hint = await page.evaluate((t) => { const c = [...document.querySelectorAll('#sso-desk .chip')].find((x) => x.textContent === t); return c ? c.title : ''; }, B['setup.ct_kopia']);
      if (!hint.startsWith(B['setup.ct_kopia_hint'] + ' ' + B['setup.ct_kopia_when'].split('{when}')[0]) || hint.includes('{when}')) fail(`${at}: the chip doesn't say how deep he looked, and when: «${hint}»`);
      const opened = await page.evaluate(([t, w]) => { const r = [...document.querySelectorAll('#sso-desk .chip')].find((x) => x.textContent === t).closest('.row'); const d = [...r.querySelectorAll('details')].find((x) => x.querySelector('summary').textContent === w); if (!d) return ''; d.querySelector('summary').click(); r.scrollIntoView({ block: 'center' }); return r.textContent; }, [B['setup.ct_kopia'], B['dfw.why']]);
      if (!opened.includes(say(B['dfw.kopia_own'], { share: 'appdata', dir: 'kopia' })) || !opened.includes(B['dfw.make']) || opened.includes(B['dsw.make'])) fail(`${at}: Kopia's row offers no way back: «${opened.slice(0, 300)}»`);
      await shot('12-setup-kopia-way-back');
      await wide('the setup, the way back');
      await page.evaluate(([t, m]) => { const r = [...document.querySelectorAll('#sso-desk .chip')].find((x) => x.textContent === t).closest('.row'); [...r.querySelectorAll('button')].find((x) => x.textContent === m).click(); }, [B['setup.ct_kopia'], B['dfw.make']]);
      const again = say(B['dfw.keys'], { share: 'appdata', names: name });
      await page.waitForFunction((t) => ((document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || '').includes(t), again, { timeout: 8000 }).catch(() => fail(`${at}: the way back's dialog doesn't say «${again}»`));
      const asked = (h.posts.filter((x) => x.action === 'backup.folder_look').pop() || {}).data || {};
      if (asked.kind !== 'app' || asked.name !== kc.name || asked.share !== 'appdata' || asked.dir !== 'kopia') fail(`${at}: the way back asked for ${JSON.stringify(asked).slice(0, 160)}`);
      await shot('13-setup-kopia-way-back-dialog');
      await page.keyboard.press('Escape');
      sh.children = kids;
      res.tested++;
      // advised and done: the run that went without Kopia's folder names it (partner[].left), and it is no warning any more - as the agent has it then
      const calm = { ...run, failed: [], units: undefined, left: [{ unit: 'share:appdata', path: 'appdata/kopia', owner: null }] };
      const done = { ...state, partner_left: null, partners: [{ ...state.partners[0], last: calm }], history: [{ ...bk.history[0], result: 'ok', warnings: 0, partner: [calm], warning_items: [] }, ...bk.history.slice(1)] };
      const over = (ready) => keysOf([], { own: true, folders: [fold('appdata/kopia', 'now', true)], stays: ['appdata/kopia'], past: [{ ids: [id], name, shares: ['appdata'], ready, ended: now - 9000 }] });
      h.setState('backup', { ...done, kopia_keys: over(false) });
      await go('backup');
      const wait = say(B['keys.wait'], { name, shares: 'appdata' });
      const past = say(B['keys.past'], { name, shares: 'appdata' });
      if (!(await has(wait)) || (await onDesk(past))) fail(`${at}: before a backup without the keys arrived the overview doesn't say «${wait}» alone`);
      await see(wait);
      await shot('11-backup-kopia-keys-wait');
      h.setState('backup', { ...done, kopia_keys: over(true) });
      await go('backup');
      if (!(await has(past)) || (await onDesk(wait))) fail(`${at}: the overview doesn't say «${past}» alone`);
      const missing = B['notice.partner_left'].one.split('{list}')[0].replace('{partner}', name);
      if (await onDesk(missing)) fail(`${at}: Kopia's folder stays here on purpose, and its partner's copy is still called incomplete`);
      if (await page.evaluate(() => [...document.querySelectorAll('#sso-desk .chip.warn')].some((c) => c.textContent.includes('appdata/kopia')))) fail(`${at}: Kopia's folder stays here on purpose, and a chip warns about it`);
      if (!(await desk()).includes('appdata/kopia')) fail(`${at}: what the partner's copy is without isn't said anywhere any more`);
      await see(past);
      await shot('08-backup-kopia-keys-past');
      const gone = await thanks(past);
      if (JSON.stringify(gone.value) !== JSON.stringify([`${id}|past|${now - 9000}`])) fail(`${at}: the old copies known - sent ${JSON.stringify(gone).slice(0, 160)}`);
      h.setState('backup', state);
      res.tested++;
      // 5. Mr. Restori: the earlier copy under the newer one, brought back by its stamp
      h.setState('restore', rstate);
      await go(`restore/partner:${id}`);
      if (!(await has(say(R['pt.old_n'], { n: 1 })))) fail(`${at}: the unit's row says nothing of an earlier copy`);
      await page.evaluate((t) => { const x = [...document.querySelectorAll('#sso-desk .row')].find((y) => (y.querySelector('.row-name') || {}).textContent === t); (x.querySelector('.row-head, .row-main') || x).click(); }, say(R['pt.unit_share'], { name: 'appdata' }));
      const head = R['pt.old_head'].split('{')[0];
      if (!(await has(head))) fail(`${at}: the earlier copy isn't listed`);
      await page.evaluate(() => { const c = document.querySelector('#sso-desk .rs-pt-old'); if (c) c.scrollIntoView({ block: 'center' }); });
      await shot('05-restore-earlier-copy');
      await wide('«At <partner>»');
      h.setPost('restore.preview', () => ({ ok: true, preview: { stamp: 'x', token: 't', kind: 'partner', what: 'appdata', method: '', target: { pair: id, unit: 'share:appdata', snap: old.snaps[0].name, old: old.stamp, partner: name }, blockers: [], aside: [], stops: [], downtime: 0,
        steps: [], sizes: { need: 3.3e9, free: 2e12, measuring: false, compresses: true }, after: [], notes: [{ key: 'note.partner_old', params: { name, when: old.time, stamp: old.stamp } }, { key: 'note.partner_beside', params: { name } }], options: { pools: null, kind: 'pair' }, source: { path: 'x', time: old.snaps[0].creation, bytes: 3.3e9 } } }));
      await page.evaluate((t) => { let n = document.querySelector('#sso-desk .rs-pt-old').nextElementSibling; [...n.querySelectorAll('button')].find((b) => b.textContent === t).click(); }, R['pt.bring']);
      await page.waitForFunction((t) => ((document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || '').includes(t), R['note.partner_old'].split('{')[0], { timeout: 8000 }).catch(() => fail(`${at}: the dialog doesn't say that it is out of an earlier copy`));
      const ask = (h.posts.filter((x) => x.action === 'restore.preview').pop() || {}).data || {};
      if (ask.old !== old.stamp || ask.snap !== old.snaps[0].name || ask.unit !== 'share:appdata') fail(`${at}: «${R['pt.bring']}» asked for ${JSON.stringify(ask).slice(0, 160)}`);
      await shot('06-restore-earlier-copy-dialog');
      await page.keyboard.press('Escape');
      // 6. an older office there: how much, not which - nothing offered
      h.setState('restore', { ...rs, partners: [{ ...rs.partners[0], old_known: false, old_bytes: 3.3e9 }] });
      await go(`restore/partner:${id}`);
      if (!(await has(R['pt.old_unknown'].split('{size}')[1].trim().slice(0, 40)))) fail(`${at}: an older partner's earlier copies aren't said`);
      await shot('07-restore-older-partner');
      res.tested++;
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// 2.0.2: «Onto a new server» with a restore ticket, the backup place back - steps 3 and 7 say of each share only what the partner's copies
// hold: an app's unit is its own dataset, never the big share it only has mounted, its second folder, or a VM's second disk.
// USO_MOVE_SHOTS=<folder>: pictures (de) of both steps.
async function newServerCopies(browser) {
  const res = { route: 'restore', theme: 'new server copies', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  const now = Math.floor(Date.now() / 1000);
  const folder = (p, more = {}) => ({ path: `/mnt/user/${p}`, share: p.split('/')[0], whole: !p.includes('/'), containers: [], exists: false, asleep: false, protection: null, protection_note: null, places: [], snaps: 0, offsite: [], taken: false, ...more });
  const own = { own_ds: true };
  const like = (x, name, folders, shares, holds) => ({ ...x, id: name, name, folders, shares, needs: [], kopia: [], at_partner: [], unit_holds: holds, unit_ds: holds && holds[0], present: false });
  const app = (...x) => like(base.apps[0], ...x), vm = (...x) => like(base.vms[0], ...x);
  const u = '/mnt/user/';
  const unit = (n) => ({ unit: n, known: true, why: null, newest: now - 15000, snaps: [{ name: 'uso-backup-20261223-0440', used: 0, referenced: 1.2e9, creation: now - 15000 }] });
  const shares = [['appdata', 'snapshot', true], ['archiv', 'snapshot', false], ['docs', 'snapshot', true], ['domains', 'snapshot', false], ['media', 'off', false], ['nextcloud', 'snapshot', true], ['photos', 'snapshot', false], ['spiele', 'snapshot', false], ['vms2', 'snapshot', false]]
    .map(([name, mode, partner]) => ({ name, mode, partner, ...(name === 'docs' ? { ds_in: ['docs/Fotos'] } : {}) }));
  const state = { ...base, engine: { ...base.engine, settings: false, kopia: false }, shares: [], shares_back: [], kept: [], restores: [], run_time: now - 15000, networks: { known: true, keep: true, list: [] },
    offsite: { ...(base.offsite || {}), from: 'packages', shares: [], place: { share: 'UnraidSecretaryOffice', dir: 'backup', how: null, last: null, split: false, parts: [] } },
    server: { ...base.server, set: { host: 'AltesNAS', place: 'UnraidSecretaryOffice', kopia: false, vm_kopia: [], vm_partner: [], targets: [], shares: [{ name: 'UnraidSecretaryOffice', mode: 'snapshot', partner: true }, ...shares] } },
    partners: [{ id: 'aabb0011', name: 'Tower', kind: 'ticket', of: 'AltesNAS', expires: now + 86400 * 7, looked: now - 60, tried: now - 60, reachable: true, why: null, looking: false, pools: [{ name: 'cache', free: 9e11 }],
      units: ['place', 'app:Immich', 'app:Jellyfin', 'app:Paperless', 'share:appdata', 'share:docs', 'share:nextcloud', 'vm:Testlinux', 'vm:Windows'].map(unit) }],
    apps: [app('EmbyServer', [folder('appdata/emby')], [folder('media')], null), app('Immich', [folder('spiele/immich', own), folder('photos/immich')], [], [`${u}spiele/immich`]), app('Jellyfin', [folder('appdata/jellyfin', own)], [folder('media')], [`${u}appdata/jellyfin`]),
      app('Paperless', [folder('archiv/a', own), folder('archiv/b', own)], [], null)],
    vms: [vm('Testlinux', [folder('domains/Testlinux', own)], [], [`${u}domains/Testlinux`]), vm('Windows', [folder('domains/Windows', own), folder('vms2/Windows')], [], [`${u}domains/Windows`])] };
  // per step the list items under each paragraph, as the page has them
  const read = () => {
    const out = {};
    document.querySelectorAll('#sso-desk ul.kback-list').forEach((ul) => { let p = ul.previousElementSibling; const step = ul.closest('.rs-step') || ul.parentElement; out[`${(step.innerText || '').slice(0, 2)}|${(p || {}).innerText || ''}`] = [...ul.children].map((x) => x.innerText); });
    return out;
  };
  const L = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'restore', 'lang', 'de.json'), 'utf8'));
  const say = (t, o) => Object.entries(o).reduce((x, [k, v]) => x.split(`{${k}}`).join(String(v)), typeof t === 'string' ? t : (t || {})[o.n === 1 ? 'one' : 'other'] || '?');
  try {
    for (const width of [1440, 375]) {
      const at = `${width}`;
      const ctx = await browser.newContext({ viewport: { width, height: 1000 }, locale: 'de-CH' });
      await ctx.addInitScript(() => { try { localStorage.setItem('office.theme', 'dark'); localStorage.setItem('office.lang', 'de'); } catch (e) { /* none */ } });
      const page = await ctx.newPage();
      page.on('pageerror', (e) => fail(`${at}: page error: ${String(e.message).slice(0, 160)}`));
      h.setState('restore', state);
      await page.goto(`${h.url}#/restore/move`, { waitUntil: 'load' });
      await page.reload({ waitUntil: 'load' });
      await page.waitForFunction((t) => document.querySelector('#sso-desk').innerText.includes(t), L['move.s7'], { timeout: 8000 });
      const lists = await page.evaluate(read);
      const under = (t) => Object.entries(lists).filter(([k]) => k.endsWith(`|${t}`)).map(([, v]) => v.join(' · ')).join(' // ') || 'not there';
      const want = [
        [say(L['move.t_not_there'], { n: 3, name: 'Tower' }), 'media: keine Kopie ausserhalb von AltesNAS · photos: keine Kopie ausserhalb von AltesNAS · vms2: keine Kopie ausserhalb von AltesNAS'],
        [say(L['move.t_part'], { name: 'Tower' }), 'domains: Testlinux, Windows · spiele: Immich'],
        [say(L['move.unsure'], {}), 'archiv: Paperless // archiv: Paperless'],
        [say(L['move.t_inside'], { name: 'Tower' }), 'docs/Fotos'],
        [say(L['move.t_not_units'], { name: 'Tower' }), 'EmbyServer: media · Immich: photos · Jellyfin: media · Windows: vms2'],
        [say(L['move.s7_shares'], { name: 'AltesNAS' }), 'media · photos · vms2'],
        [say(L['move.s7_part'], {}), 'domains: Testlinux, Windows · spiele: Immich'],
        [say(L['move.s7_inside'], { name: 'AltesNAS' }), 'docs/Fotos'],
        [say(L['move.s7_vms'], { name: 'AltesNAS' }), 'Windows']];
      want.forEach(([t, w]) => { if (under(t) !== w) fail(`${at}: «${t}» - ${under(t)}, not ${w}`); });
      if ((await page.evaluate(() => document.querySelector('#sso-desk').innerText)).includes('media: Jellyfin')) fail(`${at}: «media: Jellyfin» - the app only has it mounted`);
      if (await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth)) fail(`${at}: scrolls sideways`);
      if (process.env.USO_MOVE_SHOTS) {
        for (const [n, key] of [['step3', 'move.s3'], ['step7', 'move.s7']]) {
          const box = await page.evaluateHandle((t) => { const steps = [...document.querySelectorAll('#sso-desk .rs-guide > *')], i = steps.findIndex((x) => x.innerText.startsWith(t)); return steps[t.startsWith('3') ? i + 1 : i]; }, L[key]);
          await box.asElement().screenshot({ path: path.join(process.env.USO_MOVE_SHOTS, `${n}-de-${width}.png`) });
        }
      }
      res.tested++;
      // F6: fetched - the app's own copy goes to its place from its entry and from its row; its share's copy never offers the empty place
      const pull = (id, u, p) => ({ ...(base.restores || [])[0], id, kind: 'partner', what: u.split(':')[1], result: 'ok', putback: null, swapped_by: null, after: [], steps: [], created: now - 600, started: now - 600, finished: now - 500,
        target: { pair: 'aabb0011', unit: u, snap: 'uso-backup-20261223-0440', partner: 'Tower', path: p, dataset: `cache/UnraidSecretaryOffice-restored/${u.replace(':', '-')}` } });
      const chip = { id: 'aabb0011', name: 'Tower', unit: 'app:Jellyfin', newest: now - 15000, n: 1 };
      h.setState('restore', { ...state, ds_run: '20261223-0440', apps: state.apps.map((x) => (x.name === 'Jellyfin' ? { ...x, at_partner: [chip] } : x)), restores: [pull('20261223-085301-aa01', 'app:Jellyfin', `${u}appdata/jellyfin`), pull('20261223-084950-aa02', 'share:appdata', `${u}appdata`)] });
      h.setPost('restore.preview', () => ({ ok: true, preview: { stamp: 'x', token: 't', kind: 'files', what: 'jellyfin', method: 'swap', target: {}, blockers: [], aside: [], stops: [], downtime: 0, steps: [], notes: [], after: [], sizes: null, options: {} } }));
      h.setPost('restore.journal', (j) => ({ ok: true, journal: { id: j.id, kind: 'partner', result: 'ok', steps: [], after: [] }, log: [], names: {}, file: null }));
      const places = async (id, name) => {
        await page.goto(`${h.url}#/restore/journal`, { waitUntil: 'load' });
        await page.reload({ waitUntil: 'load' });
        await page.waitForSelector(`#sso-desk [data-key="j:${id}"]`, { timeout: 8000 });
        await page.evaluate((k) => { const x = document.querySelector(`#sso-desk [data-key="${k}"]`); (x.querySelector('.row-head, .row-main') || x).click(); }, `j:${id}`);
        await page.waitForFunction((n) => [...document.querySelectorAll('#sso-desk .rs-places-back .row-name')].some((x) => x.textContent === n), name, { timeout: 4000 }).catch(() => {});
        return page.evaluate(() => [...document.querySelectorAll('#sso-desk .rs-places-back')].map((x) => [...x.querySelectorAll('.row')].map((c) => (c.querySelector('code, .copy-code, .mono') || c.querySelector('.row-meta')).textContent.trim())));
      };
      const mine = await places('20261223-085301-aa01', 'Jellyfin');
      if (!mine.some((l) => l.length === 1 && l[0] === `${u}appdata/jellyfin`)) fail(`${at}: the fetched app has no «${L['j.place_go']}»: ${JSON.stringify(mine)}`);
      const its = await places('20261223-084950-aa02', 'EmbyServer');
      const appdata = its.find((l) => l.includes(`${u}appdata/emby`));
      if (!appdata || appdata.includes(`${u}appdata/jellyfin`)) fail(`${at}: appdata's copy - Jellyfin's empty place offered, or no list: ${JSON.stringify(its)}`);
      if (process.env.USO_MOVE_SHOTS) { await page.evaluate(() => { const x = document.querySelector('#sso-desk .rs-places-back'); if (x) x.scrollIntoView({ block: 'center' }); }); await page.screenshot({ path: path.join(process.env.USO_MOVE_SHOTS, `fetched-de-${width}.png`) }); }
      await page.goto(`${h.url}#/restore/apps`, { waitUntil: 'load' });
      await page.reload({ waitUntil: 'load' });
      await page.waitForFunction(() => [...document.querySelectorAll('#sso-desk .row .row-name')].some((x) => x.textContent === 'Jellyfin'), null, { timeout: 8000 });
      await page.evaluate(() => { const x = [...document.querySelectorAll('#sso-desk .row')].find((y) => (y.querySelector('.row-name') || {}).textContent === 'Jellyfin'); (x.querySelector('.row-head, .row-main') || x).click(); });
      await page.waitForFunction((t) => document.querySelector('#sso-desk .rs-place') && [...document.querySelectorAll('#sso-desk .rs-place button')].some((b) => b.textContent === t), L['files.button'], { timeout: 8000 });
      await page.evaluate((t) => [...document.querySelectorAll('#sso-desk .rs-place button')].find((b) => b.textContent === t).click(), L['files.button']);
      await page.waitForTimeout(400);
      const last = (h.posts.filter((x) => x.action === 'restore.preview').pop() || {}).data || {};
      if (last.kind !== 'files' || last.path !== `${u}appdata/jellyfin` || last.snap !== 'partner:20261223-085301-aa01:app:Jellyfin') fail(`${at}: the app's row opened ${JSON.stringify(last).slice(0, 160)}`);
      res.tested++;
      // of docs only an earlier copy is left there: said with its date in the row and in the steps, and fetched by its stamp
      const old = { stamp: '20261222-0331', time: now - 80000, bytes: 1.2e9, snaps: [{ name: 'uso-backup-20261221-0331', used: 0, referenced: 1.2e9, creation: now - 170000 }] };
      const tk = state.partners[0];
      h.setState('restore', { ...state, partners: [{ ...tk, old_known: true, units: tk.units.map((x) => (x.unit === 'share:docs' ? { ...x, snaps: [], newest: null, old: [old] } : x)) }] });
      await page.goto(`${h.url}#/restore/move`, { waitUntil: 'load' });
      await page.reload({ waitUntil: 'load' });
      await page.waitForFunction((t) => document.querySelector('#sso-desk').innerText.includes(t), L['move.s7'], { timeout: 8000 });
      const only = await page.evaluate((t) => { const x = [...document.querySelectorAll('#sso-desk .rs-guide .row')].find((y) => (y.querySelector('.row-name') || {}).textContent === t); return x ? { text: x.innerText, n: x.querySelectorAll('button').length } : null; }, say(L['pt.unit_share'], { name: 'docs' }));
      if (!only || !only.text.includes(L['pt.only_old'].split('{')[0]) || only.n !== 1) fail(`${at}: only an earlier copy of docs - its row: ${JSON.stringify(only)}`);
      const after = await page.evaluate(read);
      const said = Object.entries(after).filter(([k]) => k.endsWith(`|${L['move.only_old']}`)).map(([, v]) => v.join('|'));
      if (said.length !== 2 || !said.every((x) => x.startsWith(say(L['pt.unit_share'], { name: 'docs' })))) fail(`${at}: only an earlier copy of docs - steps 3 and 7 say ${JSON.stringify(said)}`);
      if (Object.entries(after).some(([k, v]) => k.includes(L['move.s7_shares'].split('{')[0]) && v.includes('docs'))) fail(`${at}: docs is said to have no copy outside`);
      if (process.env.USO_MOVE_SHOTS) { await page.evaluate((t) => { const x = [...document.querySelectorAll('#sso-desk .rs-guide .row')].find((y) => (y.querySelector('.row-name') || {}).textContent === t); if (x) x.scrollIntoView({ block: 'center' }); }, say(L['pt.unit_share'], { name: 'docs' })); await page.screenshot({ path: path.join(process.env.USO_MOVE_SHOTS, `only-old-de-${width}.png`) }); }
      await page.evaluate((t) => { const x = [...document.querySelectorAll('#sso-desk .rs-guide .row')].find((y) => (y.querySelector('.row-name') || {}).textContent === t); const b = x && x.querySelector('button'); if (b) b.click(); }, say(L['pt.unit_share'], { name: 'docs' }));
      await page.waitForTimeout(400);
      const got = (h.posts.filter((x) => x.action === 'restore.preview').pop() || {}).data || {};
      if (got.unit !== 'share:docs' || got.old !== old.stamp || got.snap !== old.snaps[0].name) fail(`${at}: the earlier copy of docs - asked for ${JSON.stringify(got).slice(0, 160)}`);
      res.tested++;
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// 2.1.0: commands on paper (core.js Office.paperCommands): «Onto a new server» printed from the dark and the light page - each command in
// lines that end with « \» and fit the paper, black on white, the copy button gives the one line all the while, and after the print the
// page is what it was; the Consultant's sheet has its commands so from the start.
async function paperPrint(browser) {
  const res = { route: 'restore', theme: 'on paper', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  // rgb(0, 0, 0) or color(srgb 0.2 0.2 0.2): black to #333
  const dark = (c) => (c.match(/[\d.]+/g) || []).slice(0, 3).every((x) => Number(x) <= (c.startsWith('rgb') ? 51 : 0.2));
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  h.setState('restore', { ...base, engine: { ...base.engine, settings: true, kopia: true }, bases: ['cache'], shares: [{ name: 'Fotos Ärger', mode: 'kopia' }],
    offsite: { ...base.offsite, enabled: true, client: 'root@kopia', root: '/uso', repo: { connected: true, type: 's3' }, container: 'kopia', running: true, shares: [{ name: 'Fotos Ärger', primary: 'cache', secondary: null, on: [] }],
      place: { share: 'UnraidSecretaryOffice', dir: 'backup', how: 'ok', last: base.time, split: false, parts: [] } } });
  try {
    for (const theme of ['dark', 'light']) {
      const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'en-US', colorScheme: theme });
      await ctx.addInitScript((x) => { window.OFFICE_DESK_TESTS = {}; try { localStorage.setItem('office.theme', x); localStorage.setItem('office.lang', 'en'); } catch (e) { /* none */ } }, theme);
      const page = await ctx.newPage();
      page.on('pageerror', (e) => fail(`${theme}: page error: ${String(e.message).slice(0, 160)}`));
      await page.goto(`${h.url}#/restore/move`, { waitUntil: 'load' });
      await page.waitForFunction(() => document.querySelectorAll('#sso-desk [data-cmd]').length > 3, null, { timeout: 8000 });
      await page.waitForTimeout(500);
      const v = await page.evaluate(() => {
        const desk = document.querySelector('#sso-desk'), cmds = [...desk.querySelectorAll('[data-cmd]')], copied = [];
        const texts = cmds.map((n) => n.textContent), before = desk.innerHTML, copy = Office.copy;
        const take = () => { Office.copy = (x) => { copied.push(x); }; cmds.forEach((n) => (n.nextElementSibling && n.nextElementSibling.matches('.btn') ? n.nextElementSibling : n).click()); Office.copy = copy; return copied.splice(0); };
        window.dispatchEvent(new Event('beforeprint'));
        window.dispatchEvent(new Event('beforeprint'));                      // (some browsers say it twice)
        const paper = cmds.map((n) => n.textContent), during = take();
        window.dispatchEvent(new Event('afterprint'));
        return { texts, paper, during, after: take(), same: desk.innerHTML === before };
      });
      res.tested++;
      if (!v.paper.some((x) => x.includes(' \\\n  ')) || v.paper.some((x, i) => x.split(' \\\n  ').join(' ') !== v.texts[i])) fail(`${theme}: the commands on paper: ${JSON.stringify(v.paper).slice(0, 300)}`);
      if (v.during.join('\n') !== v.texts.join('\n') || v.after.join('\n') !== v.texts.join('\n')) fail(`${theme}: «Copy» gives something else than the one line: ${JSON.stringify(v.during).slice(0, 200)}`);
      if (!v.same) fail(`${theme}: after the print the page isn't what it was`);
      // A4 (718 px between the browser's margins) and a narrow paper: every line inside its box, the letters no bigger than on the page
      await page.emulateMedia({ media: 'print' });
      for (const width of [718, 420]) {
        await page.setViewportSize({ width, height: 1000 });
        const p = await page.evaluate(() => {
          window.dispatchEvent(new Event('beforeprint'));
          const cs = [...document.querySelectorAll('#sso-desk [data-cmd]')], rgb = (n) => getComputedStyle(n).color;
          const out = { wide: cs.filter((n) => n.firstChild.scrollWidth > n.firstChild.clientWidth).map((n) => n.textContent), size: cs.map((n) => parseFloat(getComputedStyle(n.firstChild).fontSize)),
            ink: [...new Set([...cs, ...document.querySelectorAll('#sso-desk .kback-title, #sso-desk .rs-step-title, #sso-desk .section-head h2')].map(rgb))], paper: getComputedStyle(document.querySelector('#sso')).backgroundColor,
            buttons: cs.filter((n) => n.nextElementSibling && n.nextElementSibling.matches('.btn') && n.nextElementSibling.offsetParent).length };
          window.dispatchEvent(new Event('afterprint'));
          return out;
        });
        res.tested++;
        if (p.wide.length) fail(`${theme}, paper ${width} px: a line is wider than its box: ${JSON.stringify(p.wide).slice(0, 200)}`);
        if (width === 718 && Math.min(...p.size) < 11) fail(`${theme}: letters of ${Math.min(...p.size)} px on A4`);
        if (!p.ink.every(dark) || p.paper !== 'rgb(255, 255, 255)') fail(`${theme}: commands and titles in ${p.ink.join(' / ')} on ${p.paper}`);
        if (p.buttons) fail(`${theme}: a copy button beside a command on paper`);
      }
      const sheet = await page.evaluate(() => {
        const f = document.body.appendChild(document.createElement('iframe'));
        OFFICE_DESK_TESTS.advisor.sheetInto(f.contentWindow, { access_key: 'a', secret_key: 'b', password: 'c' }, { server: 'Tower', time: 1, storage: 'filesystem', path: '/repo', client: 'root@kopia', lock: null });
        return [...f.contentDocument.querySelectorAll('pre')].map((n) => n.textContent);
      });
      res.tested++;
      if (sheet.length !== 2 || !sheet[0].includes('--mode=local \\\n  --no-overwrite-directories')) fail(`${theme}: the Consultant's sheet: ${JSON.stringify(sheet).slice(0, 200)}`);
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// The setup's step «Targets» with an unencrypted disk (F6): its retention saved, a loss confirmed (exactly the state shown), the
// states of a unit nobody backs up any more deleted after a question; Cancel has the focus and sends nothing. Both widths.
async function usbFilesSetup(browser) {
  const res = { route: 'usb wizard', theme: 'files disk', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'backup.json'), 'utf8'));
  const now = Math.floor(Date.now() / 1000);
  const unit = (dir, states, more = {}) => ({ dir, current: true, states, newest: now - 86400, missed: 0, live: false, last: null, suspect: null, ...more });
  const files = { oldest_copy: now - 86400, oldest_unit: 'Shares/photos', whole: true, held: [], keep: [7, 4, 6], keep_vms: 2, vms: { n: 2, sum: 3e11, largest: 2e11, lies: 6e11, measured: true, without: 0 },
    big: [{ share: 'photos', path: 'catalogue/library database.img', size: 6e10, n: 5 }], size: 2e12, free: 4e11, time: now - 86400, forget: null,
    units: [unit('Shares/photos', 14, { suspect: { from: 12, seq: 14, half: true, back: false, files: [48211, 1204], bytes: [8e11, 9e9] } }), unit('Shares/media', 3, { missed: 3 }), unit('Shares/Altes', 9, { current: false }),
      unit('VMs/Win_11', 5, { former: 'Win 11', last: { code: 'other_name', value: 'Win 11' } })] };
  const bt = (f = files, present = true) => ({ id: '5e1f00d5', name: 'USB Wohnzimmer', kind: 'usb', mode: 'files', ok: true, problem: null, created: '2026-12-01', label: 'USO-5e1f', disk_hint: 'usb-5e1f00d5aaaa', level: 'usb', reading: false, present,
    disk: null, last: { result: 'ok', why: null, finished: now - 86400, first_done: true }, files: f });
  const posted = (action) => h.posts.filter((x) => x.action === action).map((x) => x.data);
  try {
    for (const width of [1440, 375]) {
      const at = `files disk ${width}`;
      h.setState('backup', { ...base, targets: [bt()] });
      h.posts.splice(0, h.posts.length);
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      const page = await ctx.newPage();
      const errors = [];
      page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
      page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
      const waitDlg = (re, ms = 8000) => page.waitForFunction((src) => new RegExp(src).test((document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || ''), re.source, { timeout: ms }).then(() => true, () => false);
      const open = async () => { await page.goto('about:blank'); await page.goto(`${h.url}#/backup/setup/targets`, { waitUntil: 'load' }); await page.waitForSelector('#sso-desk .bk-target-keep', { timeout: 15000 }).catch(() => {}); };
      const press = (re) => page.evaluate((src) => { const b = [...document.querySelectorAll('#sso-desk .bk-target button')].find((x) => new RegExp(src).test(x.textContent)); if (!b) return null; if (!b.disabled) b.click(); return !b.disabled; }, re.source);
      const focused = () => page.evaluate(() => (document.activeElement || {}).textContent || '');
      await open();
      const text = await page.evaluate(() => (document.querySelector('#sso-desk .bk-target') || {}).innerText || '');
      res.tested++;
      if (!/More than half is missing in share photos/i.test(text) || !/is no longer backed up\. 9 states/.test(text) || /Kopia|repository/i.test(text.replace('For many states of a VM take a Kopia target.', ''))) fail(`${at}: the row's lines (${text.slice(0, 600)})`);
      res.tested++;
      if (!/The file catalogue\/library database\.img in share photos .* changed in each of the last 5 backups/.test(text) || !/2 full copies of each VM take about 745 GB, the next one included\. Room for them \(counting the VM copies already there\): 931 GB/.test(text) || /not enough/.test(text) || !/every state here is a full copy/.test(text)) fail(`${at}: full copies of VMs, large files that change (${text.slice(0, 1500)})`);
      // more copies than the disk has room for: said while it is typed; one: room for the new one beside it; none: not taken
      const typed = {};
      for (const n of ['5', '1', '0']) {
        await page.fill('#sso-desk .bk-target-keep input >> nth=3', n);
        typed[n] = await page.evaluate(() => ({ text: document.querySelector('#sso-desk .bk-target-room').innerText, off: [...document.querySelectorAll('#sso-desk .bk-target-keep button')].some((b) => b.disabled), wide: document.documentElement.scrollWidth > window.innerWidth + 1 }));
      }
      res.tested++;
      if (!/5 full copies .* about 1\.5 TB[\s\S]*not enough, about 652 GB are missing/.test(typed[5].text) || !/1 full copy of each VM takes about 466 GB, the next one included\. Room for it \(counting the VM copies already there\)/.test(typed[1].text) || /not enough/.test(typed[1].text) || typed[5].off || !typed[0].off || typed[5].wide) fail(`${at}: the room for so many copies (${JSON.stringify(typed)})`);
      await page.fill('#sso-desk .bk-target-keep input >> nth=3', '2');
      // the retention: no «Save» before a change; what is typed goes out
      const save0 = await page.evaluate(() => { const b = [...document.querySelectorAll('#sso-desk .bk-target-keep button')].find((x) => x.textContent === 'Save'); return !!b && b.getClientRects().length > 0 && !b.disabled; });
      h.setPost('backup.target_keep', () => ({ ok: true }));
      await page.fill('#sso-desk .bk-target-keep input >> nth=0', '14');
      await page.fill('#sso-desk .bk-target-keep input >> nth=3', '3');
      await page.click('#sso-desk .bk-target-keep button:has-text("Save")');
      await page.waitForTimeout(400);
      const k = posted('backup.target_keep').pop() || {};
      res.tested++;
      if (save0 || k.id !== '5e1f00d5' || Number(k.days) !== 14 || Number(k.weeks) !== 4 || Number(k.months) !== 6 || Number(k.vms) !== 3) fail(`${at}: the retention saved (before a change ${save0}, ${JSON.stringify(k)})`);
      // «That's right…»: the numbers, Cancel has the focus, the yes names the state
      h.setPost('backup.target_confirm', () => ({ ok: true }));
      await open();
      await press(/^That's right/);
      const q = await waitDlg(/48.?211 files before/);
      const f1 = await focused();
      await page.keyboard.press('Escape');
      await page.waitForTimeout(200);
      const none = posted('backup.target_confirm').length;
      await press(/^That's right/);
      await waitDlg(/files before/);
      await page.click('#sso-dialog-foot button:has-text("Yes")');
      await page.waitForTimeout(400);
      const c = posted('backup.target_confirm').pop() || {};
      res.tested++;
      if (!q || f1 !== 'Cancel' || none || c.id !== '5e1f00d5' || c.unit !== 'Shares/photos' || Number(c.seq) !== 14 || Number(c.from) !== 12) fail(`${at}: «That's right…» (${q}, focus ${f1}, sent before the yes ${none}, ${JSON.stringify(c)})`);
      // «Delete states…» of what is no longer backed up: how many, not undone; started, and watched to its end
      let state = 'running';
      h.setPost('backup.target_forget', () => ({ ok: true, asked: now }));
      h.setPost('backup.target_forget_job', () => ({ ok: true, job: { unit: 'Shares/Altes', state, why: null, started: now, finished: state === 'running' ? null : now + 3 } }));
      await open();
      await press(/^Delete states/);
      const dq = await waitDlg(/all 9 states[\s\S]*can't be undone/);
      const f2 = await focused();
      const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
      await page.keyboard.press('Escape');
      await page.waitForTimeout(200);
      const none2 = posted('backup.target_forget').length;
      await press(/^Delete states/);
      await waitDlg(/all 9 states/);
      await page.click('#sso-dialog-foot button:has-text("Delete states")');
      await page.waitForTimeout(600);
      const d = posted('backup.target_forget').pop() || {};
      res.tested++;
      if (!dq || f2 !== 'Cancel' || none2 || d.id !== '5e1f00d5' || d.unit !== 'Shares/Altes' || Number(d.states) !== 9 || wide) fail(`${at}: «Delete states…» (${dq}, focus ${f2}, sent before the yes ${none2}, ${JSON.stringify(d)}, wide ${wide})`);
      state = 'done';
      const asked = await page.waitForFunction(() => /are deleted/.test(document.body.innerText), null, { timeout: 12000 }).then(() => true, () => false);
      res.tested++;
      if (!asked) fail(`${at}: the end of the deleting is not said`);
      // a renamed VM: its earlier name's states, named as such
      h.setPost('backup.target_forget_job', () => ({ ok: true, job: { unit: 'VMs/Win_11', state: 'done', why: null, started: now, finished: now + 3 } }));
      await open();
      const row = await page.evaluate(() => (document.querySelector('#sso-desk .bk-target') || {}).innerText || '');
      await page.evaluate(() => { const b = [...document.querySelectorAll('#sso-desk .bk-target button')].filter((x) => /^Delete states/.test(x.textContent)).pop(); if (b) b.click(); });
      const rq = await waitDlg(/earlier states of VM Win 11\?[\s\S]*5 earlier states of VM Win 11 /);
      await page.click('#sso-dialog-foot button:has-text("Delete states")');
      await page.waitForTimeout(400);
      const rd = posted('backup.target_forget').pop() || {};
      const gone = await page.waitForFunction(() => /states of VM Win 11 are deleted/.test(document.body.innerText), null, { timeout: 12000 }).then(() => true, () => false);
      res.tested++;
      if (!/5 earlier states of VM Win 11 still lie in the folder of VM Win_11/.test(row) || !rq || rd.unit !== 'VMs/Win_11' || Number(rd.states) !== 5 || !gone) fail(`${at}: a renamed VM's earlier states (${rq}, ${JSON.stringify(rd)}, ${gone}, ${row.slice(-500)})`);
      // not plugged in: nothing to press
      h.setState('backup', { ...base, targets: [bt(files, false)] });
      await open();
      const away = await press(/^Delete states/);
      res.tested++;
      if (away !== false) fail(`${at}: «Delete states…» with the disk away (${away})`);
      // «That's right…» rests while that unit's states are being deleted, not while another's are; a name that is backed up again offers nothing to delete
      h.setPost('backup.target_forget_job', null);
      const gone2 = (unitName) => ({ ...files, forget: { unit: unitName, state: 'running', why: null, states: 0, started: now, finished: null },
        units: [unit('Shares/Altes', 9, { current: false, suspect: { from: 8, seq: 9, half: true, back: false, files: [48211, 1204], bytes: [8e11, 9e9] } }), unit('Shares/media', 3), unit('VMs/Win_11', 5, { former: 'Win 11', former_on: true })] });
      const rests = [];
      for (const x of ['Shares/Altes', 'Shares/media']) {
        h.setPost('backup.target_forget_job', () => ({ ok: true, job: { unit: x, state: 'running', why: null, started: now, finished: null } }));
        h.setState('backup', { ...base, targets: [bt(gone2(x))] });
        await open();
        rests.push(await press(/^That's right/));
        await page.keyboard.press('Escape');
      }
      const offered = await page.evaluate(() => [...document.querySelectorAll('#sso-desk .bk-target button')].filter((x) => /^Delete states/.test(x.textContent)).length);
      const said = await page.evaluate(() => /Win 11 still lie/.test((document.querySelector('#sso-desk .bk-target') || {}).innerText || ''));
      res.tested += 2;
      if (rests[0] !== false || rests[1] !== true) fail(`${at}: «That's right…» while the states are being deleted (${JSON.stringify(rests)}, wanted false, true)`);
      if (offered > 1 || said) fail(`${at}: the states of a name that is backed up again are offered to be deleted (${offered}, ${said})`);
      for (const a of ['target_keep', 'target_confirm', 'target_forget', 'target_forget_job']) h.setPost(`backup.${a}`, null);
      for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
      await ctx.close();
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// The pictures of piece F6 (USO_USB_SHOTS, in German): the wizard with both modes, the setup's step «Ziele» with an unencrypted
// disk - its retention, a loss to confirm, a unit nobody backs up any more -, the overview's chips and the messages of a run
async function filesShots(h, page, { shot, dlg, long, now, backup, bt, share }) {
  const run = { ...backup.history[0], run: '20261214-0300', result: 'errors', errors: 2, warnings: 3, warning_items: [
    { code: 'target_files_suspect', params: { id: bt.id, name: bt.name, unit: 'Shares/photos', state: '2026-12-14_0300', was: '2026-12-13_0300', files_before: '48211', files: '1204', bytes_before: '812345678901', bytes: '9876543210', frozen: '12' } },
    { code: 'target_files_missed', params: { id: bt.id, name: bt.name, unit: 'Shares/media', state: '2026-12-14_0300', n: '3', path: 'Serien/a.mkv' } },
    { code: 'target_files_incomplete', params: { id: bt.id, name: bt.name, unit: 'VMs/Windows 11', why: 'unreadable', value: 'domains/Windows 11/vdisk1.img', last: '2026-12-13_0300' } },
    { code: 'target_files_held', params: { id: bt.id, name: bt.name, unit: 'Shares/isos', why: 'part_missing', value: 'disk3', last: '' } },
    { code: 'target_full', params: { id: bt.id, name: bt.name, free: '3', mode: 'files', gone: 'Shares/Altes', frozen: '' } }] };
  const unit = (dir, states, more = {}) => ({ dir, current: true, states, newest: states ? now - 86400 : null, missed: 0, live: false, last: null, suspect: null, ...more });
  const files = { ...bt.files, held: [{ unit: 'Shares/isos', code: 'empty', value: 'isos', keys: ['empty:isos'] }], keep: [7, 4, 6], keep_vms: 2, vms: { n: 1, sum: 1.9e11, largest: 1.9e11, lies: 3.8e11, measured: true, without: 0 },
    big: [{ share: 'photos', path: 'Katalog/Bibliothek.img', size: 6.4e10, n: 5 }], size: 2e12, free: 4.1e11, time: now - 86400, forget: null, units: [
    unit('Shares/photos', 14, { suspect: { from: 14, seq: 14, half: true, back: false, files: [48211, 1204], bytes: [812345678901, 9876543210] } }), unit('Shares/media', 14, { missed: 3 }), unit('Shares/isos', 3, { last: { code: 'empty', value: 'isos' } }),
    unit('Apps/notes', 14, { live: true }), unit('VMs/Windows 11', 13, { last: { code: 'unreadable', value: 'domains/Windows 11/vdisk1.img' } }), unit('Flash', 14), unit('Shares/Altes', 9, { current: false, newest: now - 40 * 86400 })] };
  const own = { ...bt, files };
  const prot = { ...backup.protection, 'share:photos': { level: 'usb', set: 'offsite', why: ['target_suspect'], since: null, partners: [], missed: [] }, 'share:media': { level: 'usb', set: 'offsite', why: [], since: null, partners: [], missed: [] },
    'share:nextcloud': { level: 'usb', set: 'offsite', why: ['target_live'], since: null, partners: [], missed: [] } };
  const st = { ...backup, targets: [own], settings: { ...backup.settings, kopia_enabled: false }, protection: prot, history: [run, ...backup.history.slice(1)] };
  h.setState('backup', st);
  const has = (re, ms = 15000) => page.waitForFunction((src) => new RegExp(src).test((document.querySelector('#sso-desk') || {}).innerText || ''), re.source, { timeout: ms }).catch(() => {});
  const go = async (route, re) => { await page.goto('about:blank'); await page.goto(`${h.url}${route}`, { waitUntil: 'load' }); await has(re); await page.waitForTimeout(300); };
  const view = (sel, text) => page.evaluate(([q, t]) => { const n = [...document.querySelectorAll(q)].find((x) => x.textContent.includes(t)); if (n) n.scrollIntoView({ block: 'center' }); return !!n; }, [sel, text]);
  const press = (sel, text) => page.evaluate(([q, t]) => { const n = [...document.querySelectorAll(q)].find((x) => x.textContent.includes(t) && !x.disabled); if (n) n.click(); return !!n; }, [sel, text]);
  await go('#/backup/prot', /photos/);
  await view('#sso-desk .box .row, #sso-desk tr', 'photos');
  await shot('f6-levels');
  await go('#/backup', /Windows 11/);
  await shot('f6-messages');
  await view('#sso-desk .bk-files-said', '');
  await shot('f6b-below');
  await go('#/backup/setup/targets', /Aufbewahrung/);
  await view('#sso-desk .bk-target', bt.name);
  await shot('f6-setup-row');
  await press('#sso-desk details.bk-target-states summary', 'Stände');
  await page.evaluate(() => { const n = document.querySelector('#sso-desk .bk-target-keep input'); if (n) { n.value = '14'; n.dispatchEvent(new Event('input', { bubbles: true })); }
    const v = document.querySelectorAll('#sso-desk .bk-target-keep input')[3]; if (v) { v.value = '6'; v.dispatchEvent(new Event('input', { bubbles: true })); } });
  await view('#sso-desk details.bk-target-states', 'Stände');
  await shot('f6-setup-states');
  await press('#sso-desk .bk-target button', 'Das stimmt so');
  await dlg(/Verlust/);
  await shot('f6-right');
  await page.keyboard.press('Escape');
  await press('#sso-desk .bk-target button', 'Stände löschen');
  await dlg(/rückgängig/);
  await shot('f6-forget');
  await page.keyboard.press('Escape');
  h.setPost('backup.target_forget_job', () => ({ ok: true, job: { unit: 'Shares/Altes', state: 'running', why: null } }));
  h.setState('backup', { ...st, targets: [{ ...own, files: { ...files, forget: { unit: 'Shares/Altes', state: 'running', why: null, states: 0, started: now, finished: null },
    units: files.units.map((u) => (u.dir === 'Shares/Altes' ? { ...u, suspect: { from: 9, seq: 9, half: true, back: false, files: [1200, 31], bytes: [8e10, 2e9] } } : u)) } }] });
  await go('#/backup/setup/targets', /werden gelöscht/);
  await view('#sso-desk .bk-target', bt.name);
  await shot('f6-forget-running');
  h.setState('backup', st);
  await go('#/backup/setup/retention', /Aufbewahrung/);
  await view('#sso-desk h2, #sso-desk .section-head', 'Aufbewahrung');
  await shot('f6-retention');
  await go('#/backup/setup/targets', /Ziel hinzufügen/);
  await page.evaluate(() => { const n = document.querySelector('#sso-desk details.page-help'); if (n) n.open = true; });
  await view('#sso-desk .page-help dt', 'Was eine unverschlüsselte USB-Disk nicht kann');
  await shot('f6-help');
  // the wizard: the disk, the mode «unverschlüsselt», its word, the end
  const open = async () => { await go('#/backup/setup/targets', /Ziel hinzufügen/); await press('#sso-desk button', 'Ziel hinzufügen'); await dlg(/Partner/); await page.click('#sso-dialog .bk-target-opt >> nth=0'); await dlg(/Expansion/); };
  const plan = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'post', 'backup.setup_get.json'), 'utf8'));
  const sized = JSON.parse(JSON.stringify(plan));
  sized.plan.shares.forEach((x) => { if (['photos', 'media'].includes(x.name)) { x.gb = 620; sized.plan.P[`share|${x.name}|mode`] = 'kopia'; sized.plan.O[`share|${x.name}|mode`] = 'kopia'; } });
  const first = async () => { await open(); await page.click('#sso-dialog label.bk-tw-disk:has-text("Expansion HDD") input'); await page.click('#sso-dialog-foot button:last-child'); await dlg(/formatiert/); };
  await first();
  await shot('f6-wizard-nothing-yet');
  await page.keyboard.press('Escape');
  h.setPost('backup.setup_get', () => sized);
  await first();
  await long('f6-wizard-kopia');
  await page.click('#sso-dialog input[name=bk-tw-mode] >> nth=1');
  await page.evaluate(() => { const b = document.querySelector('#sso-dialog-body'); if (b) b.scrollTop = 0; document.querySelector('#sso-dialog input[name=bk-tw-mode]').scrollIntoView({ block: 'center' }); });
  await long('f6-wizard-files');
  await page.check('#sso-dialog .bk-tw-seen input');
  await page.check('#sso-dialog .bk-tw-word input');
  h.setPost('backup.target_format_job', () => ({ ok: true, job: { id: '0badc0de', name: 'Expansion HDD', label: 'USO-0bad', mode: 'files', result: 'done', stage: 'target', wiped: true, in_targets: true, created: now, started: now, finished: now + 9, disk: { model: 'Expansion HDD', size: 2000398934016 } } }));
  await page.click('#sso-dialog-foot button:last-child');
  await dlg(/bereit/);
  await page.waitForTimeout(2500);
  await shot('f6-wizard-done');
  h.setPost('backup.target_format_job', null);
  h.setPost('backup.target_forget_job', null);
  h.setPost('backup.setup_get', null);
  await page.keyboard.press('Escape');
  // a run going on: the step «USB-Disk»
  h.setState('backup', { ...st, running: true, status: { ...(backup.status || {}), run: '20261215-0300', result: 'running', mode: 'backup', phase: 'kopia', started: now - 600, targets: [{ id: bt.id, name: bt.name, kind: 'usb', mode: 'files', result: 'running' }] }, step: 'kopia', since: now - 60 });
  await go('#/backup', /läuft|USB/);
  await shot('f6-running');
  await press('#sso-desk button', 'Backup abbrechen');
  await dlg(/Weiterlaufen lassen/);
  await shot('f6b-stop');
  await page.keyboard.press('Escape');
  // its Kopia part is done, the USB disk still to come: the tile «Ziele» says when that part ended
  h.setState('backup', { ...st, settings: { ...st.settings, kopia_enabled: true }, history: backup.history.map((r) => ({ ...r, started: r.started - 10 * 3600, finished: r.finished - 10 * 3600 })), running: true, status: { ...(backup.status || {}), run: '20261215-0300', result: 'running', mode: 'backup', phase: 'kopia', started: now - 3600,
    kopia: { planned: ['photos', 'media'], current: null, done: [{ name: 'photos', ok: true, seconds: 900, finished: now - 1500 }, { name: 'media', ok: true, seconds: 600, finished: now - 900 }] }, targets: [{ id: bt.id, name: bt.name, kind: 'usb', mode: 'files', result: 'running' }] }, step: 'kopia', since: now - 60 });
  await go('#/backup', /läuft|USB/);
  await page.evaluate(() => { const t = [...document.querySelectorAll('#sso-desk [aria-pressed]')].find((x) => /^\s*Ziele/i.test(x.innerText)); if (t) t.scrollIntoView({ block: 'center' }); });
  await shot('f6b-tile');
}

// ------------------------------------------------------------------ a USB disk of plain files in Mr. Restori's targets (USB piece F4)
// Behind the tester's switch: a state without such a disk shows nothing of it (a found disk of plain files has no button).
// With one: its row (plain files, newest state, not plugged in), «States…» → the dialog from the list alone («plug in the
// disk», no «Read anew»), units folded open to their states with their chips (suspicious, files not read, copied while
// running, in doubt; an unfinished copy and folders without a valid record on the unit), «Restore…» only for a share that
// is here; plugged in: «Read anew» asks with `read`. A found disk of plain files: «Connect for restore…» without a password.
async function usbFiles(browser) {
  const res = { route: 'restore', theme: 'usb files', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  const now = Math.floor(Date.now() / 1000);
  const share = (base.shares_back || []).find((x) => x.exists) || { name: 'photos' };
  const found = { fs_uuid: '7a1b2c3d-0000-4000-8000-00000000f11e', label: 'USO-77aa', model: 'Portable HDD', size: 2000398934016, id: '77aa07c2', mode: 'files', server_name: 'Keller', created: '2026-11-02', whose: 'other_server' };
  const row = (present) => ({ key: '5e1f00d5', id: '5e1f00d5', name: 'USB Wohnzimmer', kind: 'usb', mode: 'files', own: true, ok: true, present, asleep: false, server: null, connected: null,
    last: { time: now - 86400, result: 'ok', finished: now - 86400, first_done: true }, newest: null, label: 'USO-5e1f', fs_uuid: '5e1f00d5-0000-4000-8000-000000000001', reading: false,
    list: { time: now - 86400, source: 'run', units: 3, states: 4, newest: now - 86400, oldest: { unit: 'Apps/notes', time: now - 9 * 86400 }, suspect: 1, unfinished: 1, odd: 2, cut: false } });
  const st = (state, time, more = {}) => ({ state, seq: 1, time, finished: time + 600, files: 1200, bytes: 52428800, missed: 0, live: false, suspect: false, doubt: false, ...more });
  const list = { time: now - 86400, source: 'run', size: 4e12, free: 3e12, odd: 2, cut: false, more: 0, units: [
    { dir: `Shares/${share.name}`, kind: 'share', name: share.name, place: false, current: true, unfinished: true, unclear: ['2026-12-03_0300'], parts: [],
      states: [st('2026-12-13_0300', now - 86400, { suspect: true, missed: 2, live: true, doubt: true }), st('2026-12-12_0300', now - 2 * 86400)] },
    { dir: 'Shares/Altes', kind: 'share', name: 'Altes', place: false, current: false, unfinished: false, unclear: [], parts: [], states: [st('2026-12-01_0300', now - 13 * 86400)] },
    { dir: 'Apps/notes', kind: 'app', name: 'Notes', place: false, current: true, unfinished: false, unclear: [], parts: ['appdata/notes'], states: [st('2026-12-05_0300', now - 9 * 86400)] },
    // the backup place comes after the apps in the list, and a first copy that has only begun has no state: one heading «Shares», and it says so
    { dir: 'Shares/Filmarchiv', kind: 'share', name: 'Filmarchiv', place: false, current: true, unfinished: true, unclear: [], parts: [], states: [] },
    { dir: 'Shares/UnraidSecretaryOffice', kind: 'share', name: 'UnraidSecretaryOffice', place: true, current: true, unfinished: false, unclear: [], parts: [], states: [st('2026-12-13_0300', now - 86400)] }] };
  const withTargets = (rows, more = {}) => ({ ...base, targets: { ...base.targets, rows: [...base.targets.rows, ...rows], ...more } });
  // one state browsed, and the whole share from it into the empty share (the agent's shapes, as rsfBrowse() and rsPlan() answer)
  const when = now - 86400;
  const top = `/mnt/addons/UnraidSecretaryOffice/targets/5e1f00d5/Tower/Shares/${share.name}/2026-12-13_0300`;
  const usb = { target: '5e1f00d5', name: 'USB Wohnzimmer', unit: `Shares/${share.name}`, state: '2026-12-13_0300', seq: 3, sub: '', present: true, bytes: 412e9, missed: 2, live: true, suspect: true, doubt: true };
  const moment = { id: 'usb:5e1f00d5:s:2026-12-13_0300', name: 'USB Wohnzimmer', time: when, ours: false, kopia: true, aside: null, partner: null, usb };
  const notes = [{ key: 'note.usb_from', params: { name: 'USB Wohnzimmer', when } }, { key: 'note.usb_missed', warn: true, params: { n: 2, names: 'Ferien/2024/IMG_0412.jpg, Ferien/2024/IMG_0413.jpg' } },
    { key: 'note.usb_live', warn: true, params: { names: 'Katalog' } }, { key: 'note.usb_suspect', warn: true, params: {} }, { key: 'note.usb_doubt', warn: true, params: {} }, { key: 'note.usb_plain', params: {} }];
  const units = { n: 1, names: `${share.name}/immich (immich)` };
  const entry = (name, type, bytes, link = null) => ({ name, type, bytes, time: when - 40 * 86400, link, bases: ['usb'] });
  const browse = (j) => ({ ok: true, from: 'kept', usb: '5e1f00d5', partner: 'USB Wohnzimmer', unit: usb.unit, ksnap: usb.state, rel: j.rel || '', q: j.q || '', time: when, asleep: [], woken: [], here: true, link: false, usb_no: null,
    usb_notes: notes.filter((n) => n.warn), entries: [entry('Ferien', 'd', null), entry('Katalog', 'd', null), entry('Übersicht aller Familienalben seit 1998, nach Jahren sortiert.pdf', 'f', 2481234), entry('neuste', 'l', null, 'Ferien/2026')], total: 4, offset: 0, more: 0, cut: false, left: [] });
  const preview = () => ({ ok: true, preview: { stamp: 'x', token: 't', kind: 'files', what: share.name, method: 'swap', target: { path: `/mnt/user/${share.name}`, snap: moment.id, mode: 'swap', wake: false, owner: 'share', id: share.name, items: null },
    blockers: [], aside: [], stops: [], downtime: null, fill: true, fill_open: null, continue_of: null, putback_of: null, woke: null, sizes: { need: 412e9, logical: 412e9, apparent: 412e9, measuring: false, free: 2.4e12, what: 'files' },
    steps: [{ do: 'files_open', target: usb.target, target_name: usb.name, states: [{ unit: usb.unit, state: usb.state, seq: 3 }] },
      { do: 'copy', fill: true, share: share.name, from: top, sources: [top], to: `/mnt/user/${share.name}`, target: usb.target, foreign: true }, { do: 'files_close', target: usb.target, target_name: usb.name }],
    notes: [...notes, { key: 'note.usb_units', warn: true, params: units }, { key: 'note.files_share_empty', params: { share: share.name } }, { key: 'note.fill', params: { n: 1200 } }, { key: 'note.fill_no_putback', params: {} }, { key: 'note.files_place', params: { path: `/mnt/user/${share.name}`, primary: 'cache', secondary: 'array' } }],
    after: [{ key: 'after.files_place', params: { path: `/mnt/user/${share.name}` } }, { key: 'after.usb_units', params: units }], share_now: { share: share.name, state: 'empty', exclusive: false, asleep: [], old: null, old_known: false },
    moment: { ...moment, parts: [{ base: 'kopia', asleep: false, covered: true, holds: true, path: top, content: false }] },
    options: { whole: true, fill: true, nothing_live: true, entries: null, asleep: [], woken: [], parts: ['cache'], share: share.name, moments: [{ ...moment, bases: ['kopia'], holds: ['kopia'] }] } } });
  // F5 «Set up here…» of an app or a VM (kind target_start): the agent's own plans, as testUsbFilesStart made them on Tower (tests/ui/states/restore-usb-start.json)
  const starts = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore-usb-start.json'), 'utf8'));
  const startOf = (unit) => ({ 'VMs/odd': 'odd', 'VMs/dup': 'dup', 'Apps/stk': 'stk' }[unit] || (String(unit || '').startsWith('VMs/') ? 'vm' : 'app'));
  const startPreview = (d) => ({ ok: true, preview: starts[startOf(((d && d.data) || d || {}).unit)] });
  // USO_USB_SHOTS=<folder>: pictures in German, 1280 and 375 (the row, the states, a state browsed, a share's plan from it, connect, take over, the move page, Mr. Backupsy's row) - no checks
  if (process.env.USO_USB_SHOTS) {
    const out = process.env.USO_USB_SHOTS;
    const ro = { ...row(true), key: 'ro-77aa07c2', id: '77aa07c2', name: 'USO-77aa', own: false, server: 'Keller', connected: now - 600, last: null, label: 'USO-77aa', fs_uuid: found.fs_uuid };
    const backup = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'backup.json'), 'utf8'));
    const bt = { id: '5e1f00d5', name: 'USB Wohnzimmer', kind: 'usb', mode: 'files', ok: true, problem: null, created: '2026-12-01', label: 'USO-5e1f', disk_hint: 'usb-5e1f00d5aaaa', level: 'usb', reading: false, present: true,
      disk: null, last: { result: 'warnings', why: null, finished: now - 86400, first_done: true },
      files: { oldest_copy: now - 9 * 86400, oldest_unit: 'Apps/notes', whole: false, held: [{ unit: `Shares/${share.name}`, code: 'empty', value: share.name, keys: [`empty:${share.name}`] },
        { unit: 'Shares/media', code: 'disk_missing', value: 'disk3', keys: ['base:disk3'] }] } };
    for (const width of [1280, 375]) {
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'de-CH' });
      await ctx.addInitScript(() => { try { localStorage.setItem('office.theme', 'light'); } catch (e) { /* none */ } });
      const page = await ctx.newPage();
      const shot = (name) => page.screenshot({ path: path.join(out, `de-${name}-${width}.png`) });
      const dlg = (re) => page.waitForFunction((src) => new RegExp(src).test((document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || ''), re.source, { timeout: 8000 }).catch(() => {});
      const click = (name, text) => page.evaluate(([n, t]) => { const r = [...document.querySelectorAll('#sso-desk .row')].find((x) => new RegExp(n).test(x.innerText)); const b = r && [...r.querySelectorAll('button')].find((x) => x.textContent.includes(t)); if (b) { b.scrollIntoView({ block: 'center' }); b.click(); } }, [name, text]);
      h.setState('restore', withTargets([row(false), ro], { found: [...base.targets.found, { ...found, fs_uuid: '7a1b2c3d-0000-4000-8000-00000000f22e', label: 'USO-99bb', id: '99bb07c2' }], files: true }));
      h.setPost('restore.target_states', () => ({ ok: true, target: '5e1f00d5', name: 'USB Wohnzimmer', own: true, present: false, asleep: false, list }));
      await page.goto(`${h.url}#/restore/usb`, { waitUntil: 'load' });
      await page.waitForFunction(() => /USB Wohnzimmer/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
      await page.evaluate(() => { const r = [...document.querySelectorAll('#sso-desk .row')].find((x) => /USB Wohnzimmer/.test(x.innerText)); if (r) r.scrollIntoView({ block: 'center' }); });
      await shot('row');
      await click('USB Wohnzimmer', 'Stände');
      await dlg(/angesteckt/);
      await page.evaluate(() => { const u = document.querySelector('#sso-dialog details.rs-uf-unit summary'); if (u) u.click(); });
      await shot('states');
      await page.evaluate(() => { const u = [...document.querySelectorAll('#sso-dialog details.rs-uf-unit')].find((x) => /Filmarchiv/.test(x.innerText)); if (u) u.scrollIntoView({ block: 'center' }); });
      await shot('states-begun');
      // the disk plugged in: one state browsed, then the whole share from it into the empty share
      h.setPost('restore.browse', browse);
      h.setPost('restore.preview', preview);
      const inDialog = (t) => page.evaluate((x) => { const b = [...document.querySelectorAll('#sso-dialog details.rs-uf-unit[open] button')].find((y) => y.textContent.includes(x)); if (b) b.click(); }, t);
      const long = async (name) => {            // what doesn't fit the dialog: its body scrolled to the end too
        await shot(name);
        const more = await page.evaluate(() => { const b = document.querySelector('#sso-dialog-body'); const s = b && [b, ...b.querySelectorAll('*'), b.parentElement].find((x) => x.scrollHeight > x.clientHeight + 40 && /auto|scroll/.test(getComputedStyle(x).overflowY)); if (s) s.scrollTop = s.scrollHeight; return !!s; });
        if (more) await shot(`${name}-end`);
      };
      await inDialog('Durchsuchen');
      await page.waitForSelector('.rs-fb-row', { timeout: 8000 }).catch(() => {});
      await page.evaluate(() => { const c = document.querySelector('.rs-fb-row input'); if (c) c.click(); });
      await long('browse');
      await page.keyboard.press('Escape');
      await click('USB Wohnzimmer', 'Stände');
      await dlg(/angesteckt/);
      await page.evaluate(() => { const u = document.querySelector('#sso-dialog details.rs-uf-unit:not([open]) summary'); if (u && !document.querySelector('#sso-dialog details.rs-uf-unit[open]')) u.click(); });
      await inDialog('Zurückholen');
      await dlg(/Gerätedateien/);
      await long('plan');
      h.setPost('restore.browse', null);
      h.setPost('restore.preview', null);
      await page.keyboard.press('Escape');
      await click('USO-99bb', 'verbinden');
      await dlg(/Passwort/);
      await shot('connect');
      await page.keyboard.press('Escape');
      await click('USO-99bb', 'übernehmen');
      await dlg(/ersetzt/);
      await shot('adopt');
      await page.keyboard.press('Escape');
      await page.goto(`${h.url}#/restore/move`, { waitUntil: 'load' });
      await page.waitForSelector('.rs-uf-move', { timeout: 15000 }).catch(() => {});
      await page.evaluate(() => { const r = document.querySelector('.rs-uf-move'); if (r) r.scrollIntoView({ block: 'center' }); });
      await shot('move');
      h.setState('backup', { ...backup, targets: [...backup.targets, bt] });
      await page.goto(`${h.url}#/backup/kopia`, { waitUntil: 'load' });
      await page.waitForFunction(() => /USB Wohnzimmer/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
      await page.evaluate(() => { const r = [...document.querySelectorAll('#sso-desk .bk-target')].find((x) => /USB Wohnzimmer/.test(x.innerText)); if (r) r.scrollIntoView({ block: 'center' }); });
      await shot('backup-row');
      await page.evaluate(() => { const r = [...document.querySelectorAll('#sso-desk .bk-target')].find((x) => /USB Wohnzimmer/.test(x.innerText)); const b = r && r.querySelector('.bk-target-held button'); if (b) b.click(); });
      await dlg(/gewollt/);
      await shot('backup-meant');
      // F5: «Hier einrichten…» of a VM, a VM whose disk lies outside its folders, a template, a stack - and the stack's line afterwards
      const unit = (dir, kind, name) => ({ dir, kind, name, place: false, current: true, unfinished: false, unclear: [], parts: [], states: [st('2026-11-03_0300', starts.vm.moment.time, { files: 6, bytes: 140000 })] });
      const listF5 = { ...list, units: [list.units[0], unit('Apps/stk', 'app', 'stk'), unit('Apps/web', 'app', 'web'), unit('VMs/dup', 'vm', 'dup'), unit('VMs/odd', 'vm', 'odd'), unit('VMs/win', 'vm', 'win')] };
      h.setState('restore', withTargets([row(true)], { files: true }));
      h.setPost('restore.target_states', () => ({ ok: true, target: '5e1f00d5', name: 'USB Wohnzimmer', own: true, present: true, asleep: false, list: listF5 }));
      h.setPost('restore.preview', startPreview);
      await page.goto(`${h.url}#/restore/usb`, { waitUntil: 'load' });
      await page.waitForFunction(() => /USB Wohnzimmer/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
      const startOn = async (name, picture, said = /Gestartet wird nichts/) => {
        await page.keyboard.press('Escape');
        await click('USB Wohnzimmer', 'Stände');
        await page.waitForSelector('#sso-dialog-backdrop:not([hidden]) details.rs-uf-unit', { timeout: 8000 }).catch(() => {});
        await page.evaluate((n) => {
          const u = [...document.querySelectorAll('#sso-dialog details.rs-uf-unit')].find((x) => (x.querySelector('.row-name') || {}).textContent === n);
          if (!u) return;
          u.open = true;
          u.scrollIntoView({ block: 'center' });
        }, name);
        if (picture === null) return;
        await page.evaluate((n) => {
          const u = [...document.querySelectorAll('#sso-dialog details.rs-uf-unit')].find((x) => (x.querySelector('.row-name') || {}).textContent === n);
          const b = u && [...u.querySelectorAll('.rs-uf-state button')].find((x) => x.textContent === 'Hier einrichten…');
          if (b) b.click();
        }, name);
        await dlg(said);
        await long(picture);
      };
      await startOn('win', null);
      await shot('start-states');
      await startOn('win', 'start-vm');
      await startOn('odd', 'start-vm-by-hand');
      await startOn('web', 'start-app');
      await startOn('stk', 'start-stack');
      // review F5b: what blocks - two disks that would be one file here; a link in the package (the stack's compose/, as a USB disk could hold it)
      await startOn('dup', 'start-vm-twice', /am selben Ort/);
      h.setPost('restore.preview', () => ({ ok: true, preview: starts.link }));
      await startOn('stk', 'start-link', /enthält einen Link/);
      await page.keyboard.press('Escape');
      h.setPost('restore.preview', null);
      h.setState('restore', { ...withTargets([row(true)], { files: true }), compose_here: true, restores: [starts.stk_row, ...(base.restores || [])] });
      h.setPost('restore.journal', () => ({ ok: true, journal: starts.stk_journal, log: '', names: {}, file: null }));
      await page.goto(`${h.url}#/restore`, { waitUntil: 'load' });
      await page.reload({ waitUntil: 'load' });           // only the address's # changed: the page anew, with the state that has the record
      await page.waitForFunction(() => /Zurückgeholt/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
      await page.evaluate(() => { const t = [...document.querySelectorAll('#sso-desk [aria-pressed]')].find((x) => /Zurückgeholt/.test(x.innerText)); if (t && t.getAttribute('aria-pressed') !== 'true') t.click(); });
      await page.waitForFunction(() => /USB-Disk eingerichtet/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
      await page.evaluate(() => {
        const r = [...document.querySelectorAll('#sso-desk details, #sso-desk .row')].find((x) => /USB-Disk eingerichtet/.test(x.innerText));
        if (!r) return;
        const s = r.tagName === 'DETAILS' ? r.querySelector('summary') : r;
        if (s) s.click();
        r.scrollIntoView({ block: 'start' });
      });
      await page.waitForFunction(() => /Stack jetzt anlegen/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 8000 }).catch(() => {});
      await page.evaluate(() => { const b = [...document.querySelectorAll('#sso-desk button')].find((x) => /Stack jetzt anlegen/.test(x.textContent)); if (b) b.scrollIntoView({ block: 'center' }); });
      await shot('start-journal');
      // a pull put back: the dataset it made is removed for good - under its own heading
      const pulled = (base.restores || []).find((x) => x.kind === 'partner');
      const ds = pulled.target.dataset;
      h.setState('restore', { ...base, restores: [{ ...pulled, putback: null, can_putback: true }] });
      h.setPost('restore.journal', () => ({ ok: true, journal: { id: pulled.id, kind: 'partner', result: 'ok', target: pulled.target, steps: [{ do: 'pull', unit: pulled.target.unit, snap: pulled.target.snap, partner: pulled.target.partner, dataset: ds, state: 'ok' }], aside: [], after: [] }, log: '', names: {}, file: null }));
      h.setPost('restore.preview', () => ({ ok: true, preview: { id: null, kind: 'putback', token: 't', what: pulled.what, target: { id: pulled.id }, putback_of: pulled.id, source: null, moment: null, options: {}, blockers: [], notes: [], stops: [], downtime: null, sizes: null, share_now: null,
        steps: [{ do: 'drop', dataset: ds }], aside: [{ what: 'drop', from: ds, to: '' }], after: [] } }));
      await page.reload({ waitUntil: 'load' });
      await page.waitForFunction(() => /Zurückgeholt/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
      await page.evaluate(() => { const t = [...document.querySelectorAll('#sso-desk [aria-pressed]')].find((x) => /Zurückgeholt/.test(x.innerText)); if (t && t.getAttribute('aria-pressed') !== 'true') t.click(); });
      await page.waitForFunction(() => /Vom Partner zurückgeholt/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
      await page.evaluate(() => { const x = [...document.querySelectorAll('#sso-desk details, #sso-desk .row')].find((y) => /Vom Partner zurückgeholt/.test(y.innerText)); const b = x && (x.tagName === 'DETAILS' ? x.querySelector('summary') : x); if (b) b.click(); });
      await page.waitForFunction(() => [...document.querySelectorAll('#sso-desk button')].some((x) => /^Zurückgeholtes entfernen/.test(x.textContent)), null, { timeout: 8000 }).catch(() => {});
      await page.evaluate(() => { const b = [...document.querySelectorAll('#sso-desk button')].find((x) => /^Zurückgeholtes entfernen/.test(x.textContent)); if (b) b.click(); });
      await dlg(/endgültig/);
      await shot('putback-drop');
      await page.keyboard.press('Escape');
      h.setPost('restore.preview', null);
      h.setPost('restore.journal', null);
      await filesShots(h, page, { shot, dlg, long, now, backup, bt, share });
      await ctx.close();
    }
    h.setState('backup', backup);
    h.setPost('restore.target_states', null);
  }
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        const posted = (a) => h.posts.filter((x) => x.action === a || x.a === a);
        const waitDlg = (re, ms = 8000) => page.waitForFunction((src) => new RegExp(src).test((document.querySelector('#sso-dialog-backdrop:not([hidden]) #sso-dialog') || {}).innerText || ''), re.source, { timeout: ms }).then(() => true, () => false);
        const rowOf = (name) => page.evaluate((n) => { const r = [...document.querySelectorAll('#sso-desk .row')].find((x) => (x.querySelector('.row-name') || {}).textContent === n); return r && { text: r.innerText, buttons: [...r.querySelectorAll('button')].map((b) => b.textContent) }; }, name);
        // no disk of plain files known: no «States…», and the section is still there with «Look for backup disks»
        h.setState('restore', withTargets([], { found: [...base.targets.found] }));
        await page.goto(`${h.url}#/restore/usb`, { waitUntil: 'load' });
        await page.waitForFunction(() => /Look for backup disks/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
        let r = null;
        res.tested++;
        if (await page.evaluate(() => /States…/.test(document.querySelector('#sso-desk').innerText) || !/Look for backup disks/.test(document.querySelector('#sso-desk').innerText))) fail(`${at}: the section «USB disks» without a disk of plain files`);
        // one found: «Connect for restore…», no password asked
        h.setState('restore', withTargets([], { found: [...base.targets.found, found], files: true }));
        h.setPost('restore.files_connect', () => ({ ok: true, target: 'ro-77aa07c2' }));
        h.setPost('restore.target_states', () => ({ ok: true, target: 'ro-77aa07c2', name: 'USO-77aa', own: false, present: true, asleep: false, list: { ...list, source: 'look' } }));
        await page.reload({ waitUntil: 'load' });
        await page.waitForFunction(() => [...document.querySelectorAll('#sso-desk .row')].some((x) => /USO-77aa/.test(x.innerText) && x.querySelector('button')), null, { timeout: 15000 }).catch(() => {});
        r = await rowOf('USO-77aa');
        res.tested++;
        if (!r || r.buttons.join() !== 'Connect for restore…,Take this disk over…') fail(`${at}: the found disk of plain files (${JSON.stringify(r)})`);
        else {
          await page.evaluate(() => [...document.querySelectorAll('#sso-desk .row')].find((x) => /USO-77aa/.test(x.innerText)).querySelector('button').click());
          const dlg = await waitDlg(/plain files, no password/);
          res.tested++;
          if (!dlg) fail(`${at}: the connect dialog of a disk of plain files`);
          else if (await page.$('#sso-dialog input[type=password]')) fail(`${at}: a password is asked for a disk of plain files`);
          await page.click('#sso-dialog-backdrop button:has-text("Connect read-only")').catch(() => {});
          const after = await waitDlg(/States on/);
          res.tested++;
          const sent = posted('restore.files_connect').pop();
          if (!after || !sent || (sent.disk || (sent.data || {}).disk) !== found.fs_uuid) fail(`${at}: connecting sends the disk and opens its states (${JSON.stringify(sent)})`);
          await page.keyboard.press('Escape');
        }
        // this server's own disk, in a drawer: the row, and its states from the list alone
        h.setPost('restore.target_states', (d) => ({ ok: true, target: '5e1f00d5', name: 'USB Wohnzimmer', own: true, present: false, asleep: false, list }));
        h.setState('restore', withTargets([row(false)]));
        await page.goto(`${h.url}#/restore/usb`, { waitUntil: 'load' });
        await page.reload({ waitUntil: 'load' });
        await page.waitForFunction(() => /USB Wohnzimmer/.test((document.querySelector('#sso-desk') || {}).innerText || ''), null, { timeout: 15000 }).catch(() => {});
        r = await rowOf('USB Wohnzimmer');
        res.tested++;
        if (!r || !/plain files/.test(r.text) || !/newest state/.test(r.text) || !/not plugged in/.test(r.text) || !/suspicious loss/.test(r.text) || !/unfinished copy/.test(r.text) || r.buttons.join() !== 'States…') {
          fail(`${at}: the row of a disk of plain files (${JSON.stringify(r)})`);
        } else {
          await page.evaluate(() => [...document.querySelectorAll('#sso-desk .row')].find((x) => /USB Wohnzimmer/.test(x.innerText)).querySelector('button').click());
          const dlg = await waitDlg(/not plugged in/);
          res.tested++;
          const d = await page.evaluate(() => { const b = document.querySelector('#sso-dialog'); return { text: b.innerText, units: b.querySelectorAll('details.rs-uf-unit').length, read: [...b.querySelectorAll('button')].some((x) => /Read anew/.test(x.textContent)) }; });
          if (!dlg || d.units !== 5 || d.read || !/plug in the disk/.test(d.text) || !/no longer backed up/.test(d.text) || !/without a valid record/.test(d.text) || !/2 things on the disk/.test(d.text)) fail(`${at}: the states dialog with the disk in a drawer (${JSON.stringify(d).slice(0, 400)})`);
          const heads = await page.evaluate(() => { const b = document.querySelector('#sso-dialog'); const n = [...b.querySelectorAll('*')].filter((x) => !x.children.length && x.textContent.trim() === 'Shares'); const u = [...b.querySelectorAll('details.rs-uf-unit')].find((x) => /Filmarchiv/.test(x.innerText)); return { shares: n.length, begun: u ? u.querySelector('summary').innerText : '' }; });
          res.tested++;
          if (heads.shares !== 1 || !/no state yet/.test(heads.begun) || /0 states/.test(heads.begun) || !/unfinished copy/.test(heads.begun)) fail(`${at}: one heading a kind, a first copy only begun (${JSON.stringify(heads)})`);
          // a unit folds open to its states: the chips, and «Restore…» for the share that is here
          await page.evaluate(() => [...document.querySelectorAll('#sso-dialog details.rs-uf-unit')].find((x) => x.querySelectorAll('.rs-uf-state').length === 2).querySelector('summary').click());
          const open = await page.evaluate(() => { const u = [...document.querySelectorAll('#sso-dialog details.rs-uf-unit')].find((x) => x.open); return { open: u.open, rows: [...u.querySelectorAll('.rs-uf-state')].map((x) => ({ text: x.innerText, buttons: [...x.querySelectorAll('button')].map((b) => b.textContent) })) }; });
          res.tested++;
          if (!open.open || open.rows.length !== 2 || !/2 files not read/.test(open.rows[0].text) || !/copied while running/.test(open.rows[0].text) || !/in doubt/.test(open.rows[0].text) || open.rows[0].buttons.join() !== 'Browse…,Restore…') fail(`${at}: a unit's states (${JSON.stringify(open).slice(0, 400)})`);
          const sideways = await page.evaluate(() => { const b = document.querySelector('#sso-dialog'); return b.scrollWidth > b.clientWidth + 1; });
          res.tested++;
          if (sideways) fail(`${at}: the states dialog scrolls sideways`);
          await page.keyboard.press('Escape');
        }
        // plugged in: «Read anew» looks at the disk itself
        h.setPost('restore.target_states', (d) => ({ ok: true, target: '5e1f00d5', name: 'USB Wohnzimmer', own: true, present: true, asleep: false, list: d.read ? { ...list, source: 'look', time: now } : list }));
        h.setState('restore', withTargets([row(true)]));
        await page.reload({ waitUntil: 'load' });
        await page.waitForFunction(() => [...document.querySelectorAll('#sso-desk .row')].some((x) => /USB Wohnzimmer/.test(x.innerText) && x.querySelector('button')), null, { timeout: 15000 }).catch(() => {});
        await page.evaluate(() => { const x = [...document.querySelectorAll('#sso-desk .row')].find((y) => /USB Wohnzimmer/.test(y.innerText)); if (x) x.querySelector('button').click(); });
        const plugged = await waitDlg(/last backup that wrote to it/);
        res.tested++;
        if (!plugged) fail(`${at}: the states dialog of a plugged disk`);
        else {
          await page.click('#sso-dialog button:has-text("Read anew")').catch(() => {});
          const looked = await waitDlg(/my last look at the disk/);
          res.tested++;
          const asked = posted('restore.target_states').pop();
          if (!looked || !asked || (asked.read ?? (asked.data || {}).read) !== true) fail(`${at}: «Read anew» asks with read (${JSON.stringify(asked)})`);
          // one state: browsed (asked of exactly that state, a tick makes «Restore…» possible), and the share's plan from it - the disk named, never Kopia
          const states = async (text) => {
            if (!(await page.$('#sso-dialog-backdrop:not([hidden]) details.rs-uf-unit'))) {
              await page.evaluate(() => { const x = [...document.querySelectorAll('#sso-desk .row')].find((y) => /USB Wohnzimmer/.test(y.innerText)); if (x) x.querySelector('button').click(); });
            }
            await page.waitForSelector('#sso-dialog-backdrop:not([hidden]) details.rs-uf-unit', { timeout: 8000 });
            await page.evaluate((t) => { const u = document.querySelector('#sso-dialog details.rs-uf-unit'); u.open = true; [...u.querySelectorAll('button')].find((b) => b.textContent === t).click(); }, text);
          };
          const fits = () => page.evaluate(() => { const b = document.querySelector('#sso-dialog'); return b.scrollWidth <= b.clientWidth + 1; });
          h.setPost('restore.browse', browse);
          h.setPost('restore.preview', preview);
          await states('Browse…');
          const listed = await page.waitForSelector('.rs-fb-row', { timeout: 8000 }).then(() => true, () => false);
          const of = (posted('restore.browse').pop() || {}).data || {};
          res.tested++;
          if (!listed || of.usb !== usb.target || of.unit !== usb.unit || of.ksnap !== '2026-12-13_0300') fail(`${at}: «Browse…» asks for exactly that state (${JSON.stringify(of)})`);
          const go = () => page.evaluate(() => { const b = [...document.querySelectorAll('#sso-dialog-foot button')].pop(); return b && !b.disabled; });
          const before = await go();
          await page.evaluate(() => document.querySelector('.rs-fb-row input').click());
          res.tested++;
          if (before || !(await go()) || !(await fits())) fail(`${at}: a state's files: nothing to restore before a tick, then yes, and it fits (${before})`);
          await page.keyboard.press('Escape');
          await states('Restore…');
          const shown = await waitDlg(/set-uid/);
          const said = await page.evaluate(() => document.querySelector('#sso-dialog').innerText);
          res.tested++;
          if (!shown || /Kopia/.test(said) || !/USB Wohnzimmer: appdata [\s\S]*Copy from the USB disk: appdata → \/mnt\/user\/appdata/.test(said.replace(/\s+/g, ' ')) || /\/targets\//.test(said) || !(await fits())) fail(`${at}: a share's plan from a state names the disk and the folder on it, never its mount, never Kopia (${JSON.stringify(said).slice(0, 500)})`);
          res.tested++;
          if (!/Which state/i.test(said) || /Which snapshot/i.test(said) || (said.match(/\/immich \(immich\)/g) || []).length !== 2) fail(`${at}: … asks «Which state», and names the app's folder that is not in it, in the notes and for afterwards (${JSON.stringify(said).slice(0, 1500)})`);
          h.setPost('restore.browse', null);
          h.setPost('restore.preview', null);
          await page.keyboard.press('Escape');
          // F5: an app's state - «Set up here…» asks the plan of kind target_start for exactly that unit and state; the plan says
          // its package comes first, and the dialog's button says «Set up here»
          h.setPost('restore.preview', startPreview);
          await page.evaluate(() => { const x = [...document.querySelectorAll('#sso-desk .row')].find((y) => /USB Wohnzimmer/.test(y.innerText)); if (x) x.querySelector('button').click(); });
          await page.waitForSelector('#sso-dialog-backdrop:not([hidden]) details.rs-uf-unit', { timeout: 8000 }).catch(() => {});
          const app = await page.evaluate(() => {
            const u = [...document.querySelectorAll('#sso-dialog details.rs-uf-unit')].find((x) => /Notes/.test(x.querySelector('summary').innerText));
            if (!u) return null;
            u.open = true;
            const b = [...u.querySelector('.rs-uf-state').querySelectorAll('button')];
            const go = b.find((x) => x.textContent === 'Set up here…');
            if (go) go.click();
            return b.map((x) => x.textContent);
          });
          // what warns stands open («Nothing is started»), what only explains is folded into «Details» (F6), its first note the package
          const startShown = (await waitDlg(/Nothing is started/)) && await page.evaluate(() => { const m = document.querySelector('#sso-dialog details.rs-pv-more'); return !!m && !m.open && /First the package of/.test(m.textContent); });
          const sent = (posted('restore.preview').pop() || {}).data || {};
          const startGo = await page.evaluate(() => ([...document.querySelectorAll('#sso-dialog-foot button')].pop() || {}).textContent);
          res.tested++;
          // what is copied to its place is nothing set aside: no such heading, and that nothing is replaced (the plan's only «aside» entries are «started»)
          const asideSaid = await page.evaluate(() => document.querySelector('#sso-dialog').innerText);
          res.tested++;
          if (/What I put aside first/.test(asideSaid) || !/Nothing is replaced, so nothing needs to go aside/.test(asideSaid) || /Put in place/.test(asideSaid)) fail(`${at}: the plan of «Set up here…» names something as set aside`);
          if (!app || app.join() !== 'Browse…,Set up here…' || !startShown || sent.kind !== 'target_start' || sent.usb !== '5e1f00d5' || sent.unit !== 'Apps/notes'
            || sent.state !== '2026-12-05_0300' || startGo !== 'Set up here' || !(await fits())) fail(`${at}: «Set up here…» of an app's state (${JSON.stringify({ app, startShown, sent, startGo })})`);
          h.setPost('restore.preview', null);
          await page.keyboard.press('Escape');
        }
        const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        res.tested++;
        if (wide) fail(`${at}: the page scrolls sideways`);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        h.setPost('restore.target_states', null);
        h.setPost('restore.files_connect', null);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ the bar over «Kept for <partner>» (2026-11-20)
// A partner whose copies this office keeps, twelve units: the bar stands over its list like over Apps, VMs and Databases;
// nothing chosen = every unit; a word narrows (a VM inside a share's copy: the share stays with only that row under it);
// the kind's pick; «only with apps or VMs»; «Show all» brings everything back. Both themes, both widths.
async function keptFilter(browser) {
  const res = { route: 'restore', theme: 'kept filter', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const now = Math.floor(Date.now() / 1000);
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  const id = 'c0ffee12';
  const snap = (n) => ({ name: `uso-backup-20261120-0${n}00`, creation: now - n * 3600, used: 262144, referenced: 1 << 30 });
  const unit = (u, inside) => ({ unit: u, dataset: `cache/UnraidSecretaryOffice-partners/${id}/${u.replace(':', '-')}`, snap: snap(1).name, time: now - 3600, new: false, stale: false,
    snaps: [snap(1), snap(2)], n: 2, newest: now - 3600, bytes: 1 << 30, inside });
  const units = [unit('place', null), unit('share:domains', [{ folder: 'Lernspiele', kind: 'vm', name: 'Lernspiele' }, { folder: 'Bastelrechner', kind: 'vm', name: 'Bastelrechner' }]),
    unit('share:appdata', [{ folder: 'fotoalbum', kind: 'app', name: 'fotoalbum' }]), unit('vm:Hausaufgaben', [{ folder: '', kind: 'vm', name: 'Hausaufgaben' }]),
    unit('app:rezepte', [{ folder: '', kind: 'app', name: 'rezepte' }]),
    ...['Familienfilme', 'Familienserien', 'Familienfotos', 'Schulsachen', 'Steuern', 'Musik', 'Vorlagen'].map((n) => unit('share:' + n, []))];
  const kept = [{ id, name: 'Grosseltern', pool: 'cache', asleep: false, used_bytes: 12 << 30, quota_gb: 0, time: now - 3600, units }];
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        h.setState('restore', { ...base, kept });
        await page.goto(`${h.url}#/restore/kept:${id}`, { waitUntil: 'load' });
        const sel = `.section:has([data-key^="kept:${id}:"])`;
        const there = await page.waitForSelector(`${sel} .filterbar input.filter-words`, { timeout: 15000 }).then(() => true, () => false);
        res.tested++;
        if (!there) { fail(`${at}: no filter bar over «Kept for Grosseltern»`); await ctx.close(); continue; }
        const look = () => page.evaluate((s) => {
          const box = document.querySelector(s);
          return { units: [...box.querySelectorAll('[data-key]')].map((r) => r.dataset.key.split(':').slice(2).join(':')),
            pkgs: [...box.querySelectorAll('.rs-kept-pkg .row-name')].map((r) => r.textContent), note: !box.querySelector('.filter-note').hidden };
        }, sel);
        let v = await look();
        res.tested++;
        if (v.units.length !== 12 || v.pkgs.length !== 3 || v.note) fail(`${at}: nothing chosen, not every unit (${JSON.stringify(v)})`);
        await page.fill(`${sel} input.filter-words`, 'lernspiele');
        await page.waitForTimeout(300);
        v = await look();
        res.tested++;
        if (v.units.join() !== 'share:domains' || v.pkgs.join() !== 'VM Lernspiele' || !v.note) fail(`${at}: a VM inside a share's copy by its name (${JSON.stringify(v)})`);
        await page.fill(`${sel} input.filter-words`, '');
        await page.selectOption(`${sel} select.filter-pick`, 'vm');
        await page.waitForTimeout(300);
        v = await look();
        res.tested++;
        if (v.units.join() !== 'vm:Hausaufgaben') fail(`${at}: the kind's pick «VMs» (${JSON.stringify(v)})`);
        await page.selectOption(`${sel} select.filter-pick`, '');
        await page.click(`${sel} label.filter-only`);
        await page.waitForTimeout(300);
        v = await look();
        res.tested++;
        if (v.units.join() !== 'share:domains,share:appdata,vm:Hausaufgaben,app:rezepte') fail(`${at}: «only with apps or VMs» (${JSON.stringify(v)})`);
        await page.click(`${sel} .filter-all`);
        await page.waitForTimeout(300);
        v = await look();
        res.tested++;
        if (v.units.length !== 12 || v.note) fail(`${at}: «Show all» (${JSON.stringify(v)})`);
        const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        res.tested++;
        if (wide) fail(`${at}: the page scrolls sideways`);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
// A whole share into an empty one (2026-12-14): its dialog - no list of 900 ticks, no choice of a way, what stops stops until
// the copy is done -; a copy that broke off: said in its entry, on the share and in a new restore's dialog, each with
// «Continue copying…», which asks the agent for exactly that one; the files that could not be read, all of them.
// Both themes, both widths; USO_FILL_SHOTS=<folder>: pictures (USO_FILL_LANG, else en).
async function fillFlow(browser) {
  const res = { route: 'restore', theme: 'whole share', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({});
  const now = Math.floor(Date.now() / 1000);
  const shots = process.env.USO_FILL_SHOTS || '';
  const lang = process.env.USO_FILL_LANG || 'en';
  const words = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'restore', 'lang', `${lang}.json`), 'utf8'));
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  const sid = '20261213-200000-ab01';
  const mid = '20261213-230000-ab02';
  const open = { id: sid, share: 'photos', path: '/mnt/user/photos', created: now - 7200 };
  const rec = (id, result, more) => ({ id, kind: 'files', what: 'photos', method: 'swap', target: { path: '/mnt/user/photos', snap: 's', mode: 'swap', wake: false, owner: 'share', id: 'photos', items: null },
    created: now - 7200, started: now - 7200, finished: now - 3600, result, reason: null, reason_params: [], failed: null, aside: [], putback_of: null, putback: null, can_putback: false, after: [],
    fill: null, continue_of: null, continued: null, ...more });
  const snap = '/mnt/cache/photos/.zfs/snapshot/uso-backup-20261213-0430';
  const copy = { do: 'copy', fill: true, share: 'photos', from: snap, sources: [snap], to: '/mnt/user/photos' };
  const missed = Array.from({ length: 90 }, (x, n) => `2019/Beach/IMG_${4711 + n}.jpg`);
  const kept = Array.from({ length: 4000 }, (x, n) => `notes/${n + 1}.md`);
  const journals = {
    [sid]: { id: sid, kind: 'files', what: 'photos', result: 'interrupted', aside: [], after: [], steps: [{ do: 'stop', containers: ['photoalbum'], state: 'ok' }, { ...copy, state: 'interrupted' }, { do: 'start', containers: ['photoalbum'], only_stopped: true, state: 'skipped' }] },
    [mid]: { id: mid, kind: 'files', what: 'photos', result: 'warnings', aside: [], after: [], steps: [{ ...copy, continue: { left: [] }, state: 'warning', note: 'copy_missed', params: { n: 90, names: missed.slice(0, 5).join(', ') + ' + 85' }, missed: missed.slice(0, 50),
      more: [{ note: 'copy_kept', params: { n: 5000, names: 'notes/1.md, notes/2.md, notes/3.md, notes/4.md, notes/5.md + 4995' } }, { note: 'copy_kept_dirs', params: { n: 1, names: 'Albums/' } }], kept: kept.slice(0, 50), kept_dirs: ['Albums/'] }] } };
  const names = { [mid]: { 0: { missed, kept } } };       // what the journal holds only the beginning of
  const logFile = '/mnt/cache/appdata/unraid-secretary-office/data/restore/x/log.txt';
  const plan = (more) => ({ stamp: 'x', token: 't', kind: 'files', what: 'photos', target: { path: '/mnt/user/photos', snap: 'm1', mode: 'swap', items: null }, blockers: [], aside: [], stops: ['photoalbum'], downtime: 0,
    sizes: { need: 412e9, logical: 412e9, apparent: 412e9, measuring: false, free: 2.4e12 }, after: [{ key: 'after.files_place', params: { path: '/mnt/user/photos' } }],
    steps: [{ do: 'stop', containers: ['photoalbum'] }, copy, { do: 'start', containers: ['photoalbum'], only_stopped: true }], ...more });
  const full = plan({ fill: true, fill_open: null, moment: { name: 'uso-backup-20261213-0430', time: now - 72000, parts: [{ base: 'cache', covered: true, holds: true, path: snap }] },
    options: { whole: true, fill: true, nothing_live: true, entries: null, asleep: [], woken: [], moments: [{ id: 'm1', name: 'uso-backup-20261213-0430', time: now - 72000, covers: ['cache'], parts: 1 }] },
    notes: [{ key: 'note.files_share_empty', params: { share: 'photos' } }, { key: 'note.fill', params: { n: 912 } }, { key: 'note.fill_no_putback', params: {} }, { key: 'note.files_place2', params: { path: '/mnt/user/photos', primary: 'cache', secondary: 'array' } },
      { key: 'note.fill_disks', params: { n: 4, free: 1.1e12 } }] });
  const half = { ...full, fill: false, fill_open: open, notes: [], stops: [], steps: [{ ...copy, fill: false, to: '/mnt/user/photos.restored-x' }], options: { ...full.options, fill: false, nothing_live: false } };
  const on = plan({ fill: true, continue_of: sid, options: { fill: true, entries: null, asleep: [], woken: [] }, steps: [{ ...copy, continue: { left: [] } }, { do: 'start', containers: ['photoalbum'], also: ['photoalbum'], only_stopped: true }], stops: [],
    sizes: { need: 180e9, measuring: false, free: 2.1e12 }, notes: [{ key: 'note.fill_continue', params: { when: now - 7200 } }, { key: 'note.fill_no_putback', params: {} }, { key: 'note.files_place2', params: { path: '/mnt/user/photos', primary: 'cache', secondary: 'array' } }] });
  const start = plan({ kind: 'putback', target: { id: sid, of: 'files' }, after: [], sizes: null, stops: [], steps: [{ do: 'start', containers: ['photoalbum'], only_stopped: true, also: ['photoalbum'] }], notes: [] });
  let broken = false;
  h.setPost('restore.journal', (j) => ({ ok: true, journal: journals[j.id], log: ['…'], names: names[j.id] || {}, file: logFile }));
  h.setPost('restore.preview', (j) => ({ ok: true, preview: j.kind === 'putback' ? start : j.kind === 'continue' ? on : broken ? half : full }));
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1280, 375]) {
        const at = `${theme} ${width}`;
        const fail = (what) => res.fails.push(`${at}: ${what}`);
        const ok = (yes, what) => { res.tested++; if (!yes) fail(what); };
        const ctx = await browser.newContext({ viewport: { width, height: width === 375 ? 812 : 1000 }, locale: lang === 'de' ? 'de-CH' : 'en-US' });
        await ctx.addInitScript(([t, l]) => { try { localStorage.setItem('office.theme', t); localStorage.setItem('office.lang', l); } catch (e) { /* none */ } }, [theme, lang]);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        const shot = async (name) => { if (shots && theme === 'dark') await page.screenshot({ path: path.join(shots, `${name}-${lang}-${width}.png`) }); };
        const put = (restores, fill) => h.setState('restore', { ...base, running: null, restores, shares_back: base.shares_back.map((x) => (x.name === 'photos' ? { ...x, fill } : x)) });
        const dlg = '#sso-dialog-backdrop:not([hidden])';
        const asked = () => h.posts.filter((x) => x.action === 'restore.preview').pop()?.data || {};
        const dialog = async () => { await page.waitForSelector(`${dlg} .rs-preview`, { timeout: 8000 }).catch(() => fail('no preview')); await page.waitForTimeout(150); return page.evaluate((s) => document.querySelector(s)?.innerText || '', dlg); };
        const close = async () => { await page.keyboard.press('Escape'); await page.waitForTimeout(250); };
        const unfold = async (key) => { const r = `[data-key="${key}"] .row-name`; await page.waitForSelector(r, { timeout: 15000 }).catch(() => fail(`no row ${key}`)); await page.locator(r).first().click(); await page.waitForTimeout(300); };
        const wide = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        const has = (text, key) => text.includes(String(words[key]).split('{')[0].trim());

        // the share empty: the plan of all of it
        broken = false;
        put([], null);
        await page.goto(`${h.url}#/restore/shares`, { waitUntil: 'load' });
        await unfold('share:photos');
        const whole = `button:has-text("${words['sh.whole']}")`;
        if (!(await page.waitForSelector(whole, { timeout: 15000 }).then(() => true, () => false))) { fail('no «whole share» button'); await ctx.close(); continue; }
        await page.locator(whole).first().click();
        let text = await dialog();
        ok(has(text, 'rd.stops_fill') && text.includes(words['rd.failstop_fill_stops']) && has(text, 'note.fill_no_putback'), `the empty share's dialog (${text.slice(0, 300)})`);
        ok((await page.locator(`${dlg} input[name="rs-way"]`).count()) === 0, 'a choice of a way for 900 entries');
        await shot('1-empty-share');
        if (shots && theme === 'dark') { await page.evaluate((s) => { document.querySelector(`${s} .rs-confirm`).scrollIntoView(); }, dlg); await shot('1b-empty-share-end'); }
        await close();

        // it broke off: the share's row, a new restore's dialog, its own entry
        broken = true;
        put([rec(sid, 'interrupted', { fill: open })], open);
        await page.goto('about:blank');
        await page.goto(`${h.url}#/restore/shares`, { waitUntil: 'load' });
        await unfold('share:photos');
        await page.waitForSelector(whole, { timeout: 15000 }).catch(() => fail('no «whole share» button (broken off)'));
        text = await page.evaluate(() => document.querySelector('#sso').innerText);
        ok(has(text, 'rd.fill_open') && text.includes(words['sh.fill_chip']), 'the share doesn\'t say it isn\'t complete');
        ok((await wide()) <= 0, 'the share scrolls sideways');
        await shot('2-share-not-complete');
        await page.locator(whole).first().click();
        text = await dialog();
        ok(has(text, 'rd.fill_open'), 'a new restore\'s dialog doesn\'t say a copy broke off');
        await shot('3-new-restore');
        await page.locator(`${dlg} button:has-text("${words['j.fill_continue']}")`).first().click();
        await page.waitForTimeout(300);
        text = await dialog();
        ok(asked().kind === 'continue' && asked().id === sid && text.includes(words['rd.go_continue']) && has(text, 'note.fill_continue'), `«Continue copying…» (${JSON.stringify(asked())})`);
        await shot('4-continue');
        await close();
        await page.goto('about:blank');
        await page.goto(`${h.url}#/restore/journal`, { waitUntil: 'load' });
        const row = (id) => `[data-key="j:${id}"]`;
        await page.waitForSelector(row(sid), { timeout: 15000 }).catch(() => fail('no entry'));
        await page.locator(`${row(sid)} .row-name`).first().click();
        await page.waitForSelector(`button:has-text("${words['j.fill_continue']}")`, { timeout: 8000 }).catch(() => fail('no «Continue copying…» in the entry'));
        await page.waitForTimeout(300);
        ok((await wide()) <= 0, 'the entry scrolls sideways');
        await shot('5-entry-broken-off');
        await page.locator(`button:has-text("${words['j.fill_continue']}")`).first().click();
        await dialog();
        ok(asked().kind === 'continue' && asked().id === sid, 'the entry\'s «Continue copying…»');
        await close();

        // its «Put back» only starts what was stopped for it: called so, and after it half a share is still half a share
        const left = { fill: open, can_putback: true, starts: ['photoalbum'] };
        for (const back of [null, { id: mid, result: 'ok', finished: now - 600, aside: [] }]) {
          put([rec(sid, 'interrupted', { ...left, can_putback: !back, putback: back })], open);
          await page.goto('about:blank');
          await page.goto(`${h.url}#/restore/journal`, { waitUntil: 'load' });
          await page.waitForSelector(row(sid), { timeout: 15000 }).catch(() => fail('no entry'));
          await page.locator(`${row(sid)} .row-name`).first().click();
          await page.waitForSelector(`button:has-text("${words['j.fill_continue']}")`, { timeout: 8000 }).catch(() => fail('no «Continue copying…» any more'));
          await page.waitForTimeout(300);
          text = await page.evaluate(() => document.querySelector('#sso').innerText);
          ok(!text.includes(words['j.putback']) && text.includes(words['j.start_left']) === !back && has(text, 'j.started_left') === !!back, `starting what was stopped (${back ? 'done' : 'offered'})`);
          ok((await wide()) <= 0, 'the entry with its start scrolls sideways');
          await page.locator(row(sid)).first().evaluate((n) => n.scrollIntoView());
          await shot(back ? '5c-entry-started' : '5b-entry-start');
          if (back) continue;
          await page.locator(`button:has-text("${words['j.start_left']}")`).first().click();
          text = await dialog();
          ok(asked().kind === 'putback' && asked().id === sid && (await page.locator(`${dlg} button:has-text("${words['rd.go_start_left']}")`).count()) === 1 && !text.includes(words['rd.go_putback']), `its dialog (${JSON.stringify(asked())})`);
          await shot('5d-start-dialog');
          await close();
        }

        // continued elsewhere, with files that could not be read, some left as they are, a folder kept out
        put([rec(mid, 'warnings', { continue_of: sid }), rec(sid, 'interrupted', { continued: { id: mid, result: 'warnings' } })], null);
        await page.goto('about:blank');
        await page.goto(`${h.url}#/restore/journal`, { waitUntil: 'load' });
        await page.waitForSelector(row(mid), { timeout: 15000 }).catch(() => fail('no entry of the second one'));
        await page.locator(`${row(sid)} .row-name`).first().click();
        await page.waitForTimeout(300);
        await page.locator(`${row(mid)} .row-name`).first().click();
        await page.waitForTimeout(300);
        await page.locator(row(mid)).first().evaluate((n) => n.scrollIntoView());
        await shot('6-files-missing');
        for (const k of ['j.missed', 'j.kept']) await page.locator(`${row(mid)} details summary:text-is("${words[k]}")`).first().click();
        await page.locator(row(mid)).first().scrollIntoViewIfNeeded();
        text = await page.evaluate(() => document.querySelector('#sso').innerText);
        ok(missed.every((m) => text.includes(m)), 'the files that could not be read: each named');
        ok(text.includes('notes/4000.md') && text.includes(logFile) && has(text, 'j.names_more'), 'more names than the page shows: where all of them are');
        ok(text.includes('Albums/') && text.includes(words['sn.copy_kept_dirs'].one.replace('{names}', 'Albums/').replace('{n}', '1')), 'the folder kept out');
        ok(has(text, 'j.continued') && !text.includes(words['j.fill_continue']), 'the entry that went on elsewhere');
        ok((await wide()) <= 0, 'the missing files scroll sideways');
        await shot('6b-files-missing-names');
        errors.forEach(fail);
        await ctx.close();
      }
    }
  } catch (e) { res.fails.push(String(e.message).slice(0, 300)); }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ Dr. Hippocrash's kept state (2026-12-30)
// The kept state (data/hippocrash.json, the web side's) has no disk record, no self-tests and nothing of what runs: only
// the agent's own answer does (agent/desks/hippocrash.php hippoPageNow()). The page took it as it is, on opening and with
// each minute's poll: «not looked up yet» for a test that had passed, «No record yet», a running test gone from the page.
// The demo's states are all the agent's. Now, at both widths:
//   - opened: what the agent knows stands there soon, and before that nothing is claimed;
//   - the poll, also one that only gets the kept state (the agent busy): all of it stays, the running test too;
//   - the agent away: a dash, never «none yet»;
//   - he falls out while the page is open and an examination and a self-test run: neither goes on on the page (it said «I am
//     examining disk1, 2 of 7» for ever), the record and the last results stay; he is back: what really runs is there again.
async function keptDoctor(browser) {
  const res = { route: 'kept doctor', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const read = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', 'hippocrash-tests.json'), 'utf8'));
  const full = read.state || read;
  const kept = JSON.parse(JSON.stringify(full));
  ['looking', 'mapping', 'trouble', 'file', 'unsaved'].forEach((k) => delete kept[k]);
  kept.smart.disks.forEach((d) => delete d.test);
  const asked = full.smart.disks.filter((d) => !d.why).length;          // one that doesn't answer has no such cell
  const h = await startHarness({});
  const en = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'hippocrash', 'lang', 'en.json'), 'utf8'));
  const WRONG = [en['test.unasked'], en['file.empty']];
  const see = (page) => page.evaluate(() => ({ text: document.getElementById('sso').innerText,
    tests: [...document.querySelectorAll('.hc-sm .hc-test')].map((e) => e.innerText.replace(/\s+/g, ' ').trim()) }));
  try {
    for (const width of [1440, 375]) {
      const fail = (what) => res.fails.push(`${width}: ${what}`);
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
      const page = await ctx.newPage();
      page.on('pageerror', (e) => fail(`page error: ${String(e.message).slice(0, 160)}`));
      // every picture the page draws is looked at, not only the last one
      await page.addInitScript((wrong) => {
        window.ucSaid = [];
        new MutationObserver(() => { const t = document.body ? document.body.innerText : ''; wrong.forEach((w) => { if (t.includes(w) && !window.ucSaid.includes(w)) window.ucSaid.push(w); }); })
          .observe(document, { childList: true, subtree: true });
      }, WRONG);
      const said = () => page.evaluate(() => window.ucSaid.splice(0));
      const whole = (v, when) => {
        res.tested++;
        if (v.tests.length !== asked) fail(`${when}: ${v.tests.length} self-tests on the page, not ${asked}`);
        if (!v.tests.some((t) => t.includes(en['test.ok'])) || !v.tests.some((t) => /\b40\b/.test(t))) fail(`${when}: the passed or the running self-test is missing: ${v.tests.join(' | ')}`);
      };
      let onlyKept = false;
      h.setAgent(null);
      h.setState('hippocrash', ({ fresh }) => (fresh && !onlyKept ? full : kept));
      await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' });
      await page.waitForFunction((ok) => [...document.querySelectorAll('.hc-sm .hc-test')].some((e) => e.innerText.includes(ok)), en['test.ok'], { timeout: 5000 }).catch(() => {});
      // a line for the array and one a pool, the disks under it: all of them opened, and they stay open through every poll
      const openAll = async () => { for (let i = 0; i < 9 && await page.locator('.hc-grp button[aria-expanded="false"]').count(); i++) await page.locator('.hc-grp button[aria-expanded="false"]').first().click(); };
      await openAll();
      whole(await see(page), 'opened');
      for (const w of await said()) fail(`opened: «${w}» was claimed`);
      for (const [when, only] of [['polled', false], ['polled, the agent busy', true]]) {
        onlyKept = only;
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await page.waitForTimeout(900);
        whole(await see(page), when);
        for (const w of await said()) fail(`${when}: «${w}» was claimed`);
      }
      // he falls out with the page open: told by an answer without a state first, then by one with the kept state
      const works = { ...JSON.parse(JSON.stringify(full)), looking: true, mapping: true };
      works.file.run = { n: 2, of: 7, name: 'disk1', one: false, stop: false };
      const line = en['exam.running'].replace('{name}', 'disk1').replace('{i}', '2').replace('{of}', '7');
      const poll = async () => { await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange'))); await page.waitForTimeout(900); };
      const runs = async (when, on) => {
        const { text, tests } = await see(page);
        const [waves, files] = await page.evaluate(() => [document.querySelectorAll('#sso .hc-work, #sso .hc-sm .running, #sso .hc-sm .spin').length, document.querySelectorAll('.hc-files > *').length]);
        res.tested++;
        if (text.includes(line) !== on) fail(`${when}: «${line}» ${on ? 'is missing' : 'still stands there'}`);
        if (on ? !waves : waves) fail(`${when}: ${waves} signs of work on the page`);
        if (!files) fail(`${when}: the disk record is gone`);
        if (tests.length !== asked || !tests.some((t) => t.includes(en['test.ok'])) || tests.some((t) => /\b40\b/.test(t)) !== on) fail(`${when}: the self-tests: ${tests.join(' | ')}`);
        if (tests.filter((t) => t === '–').length !== (on ? 0 : 1)) fail(`${when}: the test that ran, no result before it: not «–»: ${tests.join(' | ')}`);
      };
      onlyKept = false;
      h.setState('hippocrash', ({ fresh }) => (fresh && !onlyKept ? works : kept));
      await poll();
      await runs('at work', true);
      onlyKept = true;                           // what still comes is the web side's
      await page.evaluate(() => { Office.setAgent({ running: false }); });
      h.setAgent({ running: false });
      await runs('he fell out', false);
      await poll();
      await runs('he fell out, the page asked again', false);
      for (const w of await said()) fail(`he fell out: «${w}» was claimed`);
      onlyKept = false;
      h.setAgent(null);
      await poll();
      await runs('he is back', true);
      // the agent away: only the kept state
      h.setAgent({ running: false });
      await page.goto('about:blank');
      await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' });
      await page.waitForSelector('.hc-sm .hc-test', { timeout: 5000 }).catch(() => fail('the agent away: no disks on the page'));
      await page.waitForTimeout(300);
      await openAll();
      const away = await see(page);
      res.tested++;
      if (away.tests.length !== asked || away.tests.some((t) => t !== '–')) fail(`the agent away: not a dash for every self-test: ${away.tests.join(' | ')}`);
      for (const w of await said()) fail(`the agent away: «${w}» was claimed`);
      await ctx.close();
    }
  } finally {
    await h.close();
  }
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ Dr. Hippocrash without Mr. Backupsy (2.1.1)
// No backup set up at Mr. Backupsy's: whoever backs up in another way never reads that there is none, nor a number that says
// so. Five languages, the whole page: every tile, every row and card open, the boards, the disk record, its sheet on the page
// and as the file that is downloaded, the reception and the search. The states are the desk's own (tests/ui/demo), their
// shares and the record's place as the agent says them then.
async function unsetDoctor(browser) {
  const res = { route: 'unset doctor', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({});
  const state = (name) => {
    const s = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', `hippocrash-${name}.json`), 'utf8'));
    s.patients.forEach((p) => { if (Array.isArray(p.loss.shares)) p.loss.shares = p.loss.shares.map((x) => ({ name: x.name, kind: 'unset', level: null })); });
    [s.home, s.file.home].forEach((x) => Object.assign(x, { saved: false, away: false, partners: [], unset: true }));
    return s;
  };
  const CLAIMS = ['fall.open', 'loss.bare', 'loss.unsure', 'loss.partly', 'loss.saved', 'fall.bare', 'fall.partly', 'fall.saved', 'saved.snapshot', 'saved.server', 'saved.offsite', 'saved.partner', 'saved.usb',
    'home.unsaved', 'home.heads_here', 'home.heads_away', 'home.heads_partner', 'home.saved.stick', 'home.saved.disk', 'home.saved.folder', 'home.saved.partner'];
  const forms = (v) => (v && typeof v === 'object' ? Object.values(v) : [v]).map((x) => new RegExp(x.split(/\{\w+\}/).map((y) => y.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/\s+/g, '\\s+')).join('[^\\n]{1,60}?'), 'giu'));
  try {
    for (const [lang, locale] of [['de', 'de-CH'], ['en', 'en-US'], ['fr', 'fr-CH'], ['it', 'it-CH'], ['es', 'es-ES']]) {
      const w = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'hippocrash', 'lang', `${lang}.json`), 'utf8'));
      const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale, acceptDownloads: true });
      const page = await ctx.newPage();
      for (const name of ['nobackup', 'emergency', 'heads', 'disabled']) {
        const fail = (what) => res.fails.push(`${lang}, ${name}: ${what}`);
        const onError = (e) => fail(`page error: ${String(e.message).slice(0, 160)}`);
        page.on('pageerror', onError);
        const s = state(name);
        h.setState('hippocrash', s);
        // «would be gone if there is no backup» says it as it is: taken out before the rest is looked at
        const clean = (text, where) => {
          res.tested++;
          const rest = forms(w['fall.unset']).reduce((t, r) => t.replace(r, ''), text);
          for (const k of CLAIMS) for (const r of forms(w[k])) { const m = r.exec(rest); r.lastIndex = 0; if (m) fail(`${where}: ${k}: «${m[0].slice(0, 80)}»`); }
        };
        const text = () => page.evaluate(() => document.getElementById('sso').innerText);
        await page.goto('about:blank');
        await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' });
        await page.waitForSelector('.hc-pt', { timeout: 8000 });
        const shut = page.locator('.hc-pt[aria-expanded="false"], .hc-row .hc-name[aria-expanded="false"]');
        for (let i = 0; i < 60 && await shut.count(); i++) await shut.first().click();
        await page.evaluate(() => document.querySelectorAll('#sso details').forEach((d) => { d.open = true; }));
        clean(await text(), 'the page');
        const seen = await page.evaluate(() => ({ shares: [...document.querySelectorAll('.hc-saved, .hc-fate small')].map((e) => e.innerText.trim()), red: document.querySelectorAll('.hc-saved.hc-no, .hc-fate.hc-no, .row-meta .hc-no, .hc-fate.hc-yes').length,
          rows: [...document.querySelectorAll('.hc-row .row-meta .hc-open')].map((e) => e.innerText.trim()) }));
        const same = (a, b) => a.replace(/\.$/, '').toLowerCase() === b.toLowerCase();
        res.tested += 3;
        const odd = seen.shares.filter((x) => !same(x, w['saved.unset']));
        if (!seen.shares.length || odd.length) fail(`the shares: ${seen.shares.length} said, not «not known»: ${odd.slice(0, 3).join(' | ')}`);
        if (seen.red) fail(`${seen.red} of them red or ticked off`);
        const places = s.patients.filter((p) => (p.loss.shares || []).length).length;
        if (seen.rows.length !== places || seen.rows.some((x) => !same(x, w['loss.unset']))) fail(`«What would I lose?»: not once a line, without a number: ${seen.rows.join(' | ')}`);
        if (!(await text()).includes(w['home.unset'])) fail('where the record lies: «not known» is missing');
        if (s.file.heads.on && !(await text()).includes(w['home.heads_unset'])) fail('the headers\' copies: «not known» is missing');
        // the sheet: on the page, on paper (what a PDF is made of) and as the file
        await page.locator('button', { hasText: w['sheet.show'] }).first().click();
        clean(await text(), 'the sheet');
        res.tested++;
        const locked = s.file.disks.filter((d) => d.luks && d.sheet && (d.sheet.table || []).length).length;
        if ((await text()).split(w['sheet.luks']).length - 1 !== locked) fail(`the sheet: with ${locked} encrypted disks it doesn't say as often that the commands can't see how big the file system in them is`);
        const above = await page.evaluate((say) => [...document.querySelectorAll('.hc-sheet-stop')].filter((e) => e.innerText.trim() === say).map((e) => `${e.previousElementSibling?.innerText.replace(/^\d+\. /, '').trim()}|${e.nextElementSibling?.tagName}`), w['sheet.luks']);
        if (above.some((x) => x !== `${w['sheet.do.write']}|PRE`)) fail(`the sheet: the word on an encrypted disk isn't right above the block that writes its table: ${above.join(' · ')}`);
        await page.emulateMedia({ media: 'print' });
        clean(await text(), 'the sheet on paper');
        await page.emulateMedia({ media: null });
        const [file] = await Promise.all([page.waitForEvent('download', { timeout: 15000 }), page.locator('button').filter({ hasText: new RegExp(`^\\s*${w['sheet.download']}\\s*$`) }).first().click()]);
        clean(fs.readFileSync(await file.path(), 'utf8').replace(/<[^>]+>/g, ' '), 'the downloaded sheet');
        // the search, and his card at the reception
        await page.click('#sso-search');
        await page.fill('#sso-palette-input', 'disk1');
        await page.waitForTimeout(150);
        clean(await page.evaluate(() => document.getElementById('sso-palette').innerText), 'the search');
        await page.keyboard.press('Escape');
        await page.goto(`${h.url}#/`, { waitUntil: 'load' });
        await page.waitForTimeout(500);
        clean(await text(), 'the reception');
        page.off('pageerror', onError);
      }
      await ctx.close();
    }
  } catch (e) { res.fails.push(String(e.message || e).split('\n')[0].slice(0, 300)); }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// A sheet from 2.1.0 to 2.1.3 may lie about: first «Examine now», then the way to the new one, until «I know, thanks»; nobody else sees a word of it. UC_SHOTS=<folder>: pictures (de)
async function oldSheet(browser) {
  const res = { route: 'old sheet', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({});
  const state = (old, name = 'tests') => { const s = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', `hippocrash-${name}.json`), 'utf8')); const x = s.state || s; x.file.old_sheet = old; return x; };
  try {
    for (const [lang, locale, width] of [['de', 'de-CH', 1440], ['de', 'de-CH', 375], ['en', 'en-US', 375], ['fr', 'fr-CH', 1440], ['it', 'it-CH', 375], ['es', 'es-ES', 1440]]) {
      const w = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'hippocrash', 'lang', `${lang}.json`), 'utf8'));
      const ctx = await browser.newContext({ viewport: { width, height: 1000 }, locale });
      const page = await ctx.newPage();
      const is = (ok, what) => { res.tested++; if (!ok) res.fails.push(`${lang} ${width}: ${what}`); };
      page.on('pageerror', (e) => res.fails.push(`${lang} ${width}: page error: ${String(e.message).slice(0, 160)}`));
      let now = state('examine');
      h.setState('hippocrash', () => now);
      const from = h.posts.length;
      const box = page.locator('.callout', { hasText: w['old_sheet.title'] });
      const button = (k) => box.locator('button', { hasText: w[k] });
      const shot = async (n) => { if (process.env.UC_SHOTS && lang === 'de') await page.screenshot({ path: path.join(process.env.UC_SHOTS, `${n}-${width}.png`) }); };
      const open = async (s) => { now = s; await page.goto('about:blank'); await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' }); await page.locator('.hc-sm, .hc-board, .hc-grp').first().waitFor({ timeout: 8000 }).catch(() => {}); };
      const fits = async () => is(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'wider than the window');
      await open(now);
      is(await box.count() === 1 && await box.isVisible(), 'examine: not said, or twice');
      is((await box.innerText()).includes(w['old_sheet.examine']) && await button('exam.now').count() === 1 && !await button('board.to_sheet').count(), 'examine: the step or its button is wrong');
      await fits();
      await shot('1-untersuchen');
      await open(state('download'));
      is((await box.innerText()).includes(w['old_sheet.download']) && !await button('exam.now').count(), 'download: the step is wrong');
      await shot('2-herunterladen');
      await button('board.to_sheet').click();
      is(await page.locator('.hc-sheet').isVisible(), 'download: the button does not show the sheet');
      await open(state('examine', 'emergency'));
      is(await box.count() === 1 && await box.isVisible(), 'emergency: not said, just when the sheet would be used');
      await shot('3-notfall');
      is(!h.posts.slice(from).some((p) => p.action === 'hippocrash.sheet_known'), '«I know» was sent before the click');
      await open(state('download'));
      now = state(null);
      await button('old_sheet.known').click();
      await box.waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
      is(h.posts.slice(from).filter((p) => p.action === 'hippocrash.sheet_known').length === 1, '«I know» was not sent once');
      await open(state(null));
      is(!await box.count(), 'said although there is nothing to say');
      await ctx.close();
    }
  } catch (e) {
    res.fails.push(`stopped: ${String(e && e.message).slice(0, 300)}`);
  } finally {
    await h.close();
  }
  res.ms = Date.now() - t0;
  return res;
}
// ------------------------------------------------------------------ Dr. Hippocrash's «Investigate» (2.1.2)
// A disk that can't be mounted: the button asks for that disk alone, and nothing else is asked for, neither before the click nor after the answer; while he reads it says so, without a second button; then the cause
// with its evidence folded, or that he doesn't know it. No finding brings a button that does anything to the disk. Five languages, wide and narrow.
async function whyDoctor(browser) {
  const res = { route: 'why doctor', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({});
  const state = (name) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', `hippocrash-${name}.json`), 'utf8'));
  try {
    for (const [lang, locale, width] of [['de', 'de-CH', 1440], ['en', 'en-US', 375], ['fr', 'fr-CH', 375], ['it', 'it-CH', 1440], ['es', 'es-ES', 375]]) {
      const w = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'hippocrash', 'lang', `${lang}.json`), 'utf8'));
      const say = (k, v = {}) => Object.entries(v).reduce((t, [a, b]) => t.replaceAll(`{${a}}`, b), w[k]);
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale });
      const page = await ctx.newPage();
      const fail = (what) => res.fails.push(`${lang} ${width}: ${what}`);
      const is = (ok, what) => { res.tested++; if (!ok) fail(what); };
      page.on('pageerror', (e) => fail(`page error: ${String(e.message).slice(0, 160)}`));
      let now = state('emergency');
      h.setState('hippocrash', () => now);
      const from = h.posts.length;
      const asked = () => h.posts.slice(from).filter((p) => p.action.startsWith('hippocrash.') && p.action !== 'hippocrash.refresh');
      const board = page.locator('.hc-board[data-sit="lost"]').first();
      const button = (k) => board.locator('button', { hasText: new RegExp(`^\\s*${w[k]}\\s*$`) });
      const poll = async () => { await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange'))); await page.waitForTimeout(700); };
      await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' });
      await board.waitFor({ timeout: 8000 });
      is(await button('found.ask').count() === 1, 'not exactly one button «Investigate» on the board');
      is(!asked().length, 'something was asked for before the click');
      await button('found.ask').click();
      now = { ...state('emergency'), mapping: true };
      now.file.run = { n: 1, of: 1, name: 'disk2', one: true, why: true, stop: false };
      await poll();
      is(asked().length === 1 && asked()[0].action === 'hippocrash.why' && asked()[0].data.disk === 'disk2', `asked for: ${JSON.stringify(asked().map((p) => [p.action, p.data.disk]))}`);
      is((await board.innerText()).includes(say('found.running', { name: 'disk2' })) && !await button('found.ask').count(), 'at work: not said, or the button is still there');
      for (const [name, title, found] of [['why-mark', say('found.title.mark', { name: 'disk2' }), w['found.mark'].split('{old}')[0]], ['why-unknown', say('case.lost', { name: 'disk2' }), w['found.unknown']]]) {
        now = state(name);
        if (name !== 'why-mark') { await page.goto('about:blank'); await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' }); await board.waitFor({ timeout: 8000 }); } else await poll();
        is((await board.locator('.hc-board-title').innerText()).trim() === title, `${name}: the title: ${await board.locator('.hc-board-title').innerText()}`);
        is((await board.innerText()).includes(found), `${name}: what he found is missing`);
        is(await board.locator('> .hc-when').count() === 1 && await board.locator('> .hc-when').isVisible(), `${name}: when he looked isn't to be seen`);
        const seen = board.locator('details.hc-seen');
        is(await seen.count() === 1 && !await seen.evaluate((d) => d.open), `${name}: the evidence isn't there, folded`);
        await seen.locator('summary').click();
        is(await seen.locator('li').count() > 1 && await seen.locator('li').first().isVisible(), `${name}: the evidence doesn't open`);
        is(await button('found.again').count() === 1 && await board.locator('button').count() === 1, `${name}: another button than «again» on the board`);
        is(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `${name}: the page is wider than the window`);
      }
      // still open, and the beginning of its header is broken: not restarting stands before everything else
      now = state('why-open');
      await page.goto('about:blank');
      await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' });
      await board.waitFor({ timeout: 8000 });
      const open = await board.innerText();
      const at = (t) => open.indexOf(t);
      is(at(w['found.code.held']) >= 0 && at(say('board.why_copy', { name: 'disk2' })) >= 0, 'why-open: what he found, or to copy the files now, is missing');
      is(at(w['board.why_hold']) >= 0 && at(w['board.why_hold']) < at(say('board.why_copy', { name: 'disk2' })), 'why-open: not restarting is missing, or stands behind the copying');
      // never seen mounted: the disk file says that, and not that the disk has no table
      now = state('blind');
      await page.goto('about:blank');
      await page.goto(`${h.url}#/hippocrash/file`, { waitUntil: 'load' });
      const blind = page.locator('.hc-file', { has: page.locator('.chip', { hasText: new RegExp(`^${w['file.state.blind']}$`) }) });
      await blind.first().waitFor({ timeout: 8000 });
      is(await blind.count() === 1, `blind: ${await blind.count()} disks say so`);
      await blind.locator('button.hc-name').click();
      await page.waitForTimeout(300);
      const all = await page.locator('#sso').innerText();
      is(all.includes(w['file.state_text.blind']) && !all.includes(w['file.state_text.bare']), 'blind: not said, or taken for a disk without a table');
      now = state('why-unknown');
      is(asked().length === 1, 'the answer asked for something more');
      h.setAgent({ running: false });
      await page.goto('about:blank');
      await page.goto(`${h.url}#/hippocrash`, { waitUntil: 'load' });
      await board.waitFor({ timeout: 8000 });
      await page.waitForTimeout(300);
      is(await button('found.again').count() === 0 || await button('found.again').isDisabled(), 'the agent away: the button can be clicked');
      h.setAgent(null);
      await ctx.close();
    }
  } catch (e) { res.fails.push(String(e.message || e).split('\n')[0].slice(0, 300)); }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ Dr. Hippocrash's operating table
// The one page that writes to a disk. With the array running: the very boards of the consulting hours, never a button that writes. With the array stopped, no data folder there: the notice leads to it, the tab is the only one
// of a desk, nothing is asked for before a click; he looks; the write button asks with the disk's serial, «Cancel» sends nothing, «yes» sends exactly this disk, its serial and what the page showed; while he works no button can be
// clicked; what came of it, with the way back; the array runs again: the page is its old self. Five languages, wide and narrow. UC_SHOTS=<folder>: pictures (de)
async function opDoctor(browser) {
  const res = { route: 'operating table', theme: 'dark', width: 1440, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({});
  const state = (name) => { const s = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', `hippocrash${name ? `-${name}` : ''}.json`), 'utf8')); return s; };
  const STOPPED = { running: false, no_data: { array: 'Stopped', dir: '/mnt/user/appdata/UnraidSecretaryOffice/data' }, still: [{ desk: 'hippocrash', page: 'table', state: 'look', first: true }] };
  try {
    for (const [lang, locale, width] of [['de', 'de-CH', 1440], ['de', 'de-CH', 375], ['en', 'en-US', 375], ['fr', 'fr-CH', 1440], ['it', 'it-CH', 375], ['es', 'es-ES', 1440]]) {
      const w = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', 'hippocrash', 'lang', `${lang}.json`), 'utf8'));
      const D2 = w['place.disk'].replace('{n}', '2');
      const ctx = await browser.newContext({ viewport: { width, height: 1000 }, locale });
      const page = await ctx.newPage();
      const is = (ok, what) => { res.tested++; if (!ok) res.fails.push(`${lang} ${width}: ${what}`); };
      page.on('pageerror', (e) => res.fails.push(`${lang} ${width}: page error: ${String(e.message).slice(0, 160)}`));
      let now = state('table-array');
      h.setState('hippocrash', () => now);
      h.setAgent(null);
      const from = h.posts.length;
      const asked = () => h.posts.slice(from).filter((p) => p.action.startsWith('hippocrash.op_'));
      const desk = page.locator('#sso-desk');
      const text = async () => (await desk.innerText()).replace(/\s+/g, ' ');
      const has = async (k, v = {}) => (await text()).includes(Object.entries(v).reduce((t, [a, b]) => t.replaceAll(`{${a}}`, b), w[k]).replace(/⟦|⟧/g, '').replace(/\s+/g, ' ').slice(0, 60));
      const button = (k) => page.locator('#sso-desk button', { hasText: new RegExp(`^\\s*${w[k]}\\s*$`) });
      const shot = async (n) => { if (process.env.UC_SHOTS && lang === 'de') await page.screenshot({ path: path.join(process.env.UC_SHOTS, `${n}-${width}.png`), fullPage: true }); };
      const plain = (k) => w[k].replace(/⟦|⟧/g, '');
      const fits = async (n) => is(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), `${n}: wider than the window`);
      const open = async (s, at = '#/hippocrash/table') => { now = s; await page.goto('about:blank'); await page.goto(`${h.url}${at}`, { waitUntil: 'load' }); await page.locator('#sso-desk .section').first().waitFor({ timeout: 8000 }).catch(() => is(false, `${at}: nothing drawn`)); await page.waitForTimeout(250); };
      const own = () => page.locator('#sso-desk .hc-op button, #sso-desk .hc-free button').count();

      // the array runs
      await open(state('table-array'));
      const order = async (...keys) => { const t = await text(); const at = keys.map((k) => t.indexOf(w[k].replace('{name}', D2).replace(/⟦|⟧|(?!^)\{.*/gs, '').slice(0, 50))); return at.every((n, i) => n >= 0 && (!i || n > at[i - 1])); };
      is(await has('case.table_gone', { name: 'disk2' }) && await order('board.stay_op', 'board.format', 'board.copy', 'board.safe_op', 'board.back_op') && !await has('board.ask'), 'running: the case, or what to do in its order is missing');
      is(await page.locator('#sso-desk .hc-board ol > li').count() === 4 && await page.locator('#sso-desk .hc-board ol > li .hc-act').count() >= 1, 'running: the steps are not numbered, or have no button');
      is(!await own() && !await button('op.go').count(), 'running: a button on the operating table that writes');
      is(await page.locator('#sso-desk .hc-board ol > li', { hasText: plain('board.back_op') }).locator('a[href="/Main"]').count() === 1, 'running: no way to where the array is stopped');
      await fits('running');
      await shot('1-array-laeuft');
      await open(state('table-array'), '#/hippocrash');
      is(/(^|\D)0(\D|$)/.test((await page.locator('#sso-desk [data-place="tile.smart"]').first().innerText()).replace(/\s+/g, ' ')), 'the SMART tile counts a disk that has only lost its table');
      const same = await page.locator('#sso-desk .hc-board ol > li').evaluateAll((l) => l.map((x) => x.firstChild.textContent));
      await open(state('table-array'));
      is(JSON.stringify(await page.locator('#sso-desk .hc-board ol > li').evaluateAll((l) => l.map((x) => x.firstChild.textContent))) === JSON.stringify(same), 'running: the consulting hours and the operating table say two things');
      await open(state('table-lost'));
      is(await has('board.ask') && !await has('board.back_op') && !await has('board.safe_op') && await has('bubble.table_cant'), 'running, he can\'t help: not said before the array is stopped, or it is to be stopped all the same');
      await shot('2-kann-nicht-helfen');
      await open(state('table-lag'));
      is(await has('board.lag') && !await has('board.stay') && !await has('board.stay_op') && await has('case.table_lag', { name: 'disk2' }), 'running, the good table is there: not exactly one advice, to start the server once');
      await shot('2b-server-hinkt-nach');
      await open(state('changed'));
      is(await has('case.table_changed', { name: 'downloads (DEMO-SSD-4TB_L001)' }) && !await has('board.back_op') && await button('file.mine').count() === 1, 'running, laid out anew: «that was me» is missing, or the good table is to be written over the new files');
      await button('file.mine').click();
      await page.waitForTimeout(250);
      is(await page.evaluate((want) => document.querySelector('#sso-dialog').textContent.replace(/\s+/g, ' ').includes(want), w['mine.table'].replace(/\s+/g, ' ').slice(0, 120)), '«that was me»: the dialog doesn\'t say what holds from then on');
      is(await page.locator('#sso-dialog-foot button').evaluateAll((l) => l.length === 2 && l[0] === document.activeElement && !l[0].classList.contains('plain') && l[1].classList.contains('plain')), '«that was me»: «Cancel» is not the one that stands out');
      await page.locator('#sso-dialog-foot button').first().click();
      await page.waitForTimeout(250);
      await open(state(''));
      is(await has('op.none') && !await own(), 'nobody ill: not said, or a button');
      await shot('3-niemand');
      await open(state('never'));
      is(await has('op.none_yet') && !await has('op.none'), 'never examined: that nobody needs one is claimed');
      const aged = state('');
      aged.old = true;
      await open(aged, '#/hippocrash');
      is(await has('bubble.aged') && !await has('bubble.ok'), 'the array has just started: what he knew before is said as if it were today');
      // the record: one word of what to do, the same as everywhere
      await open(state('table-array'), '#/hippocrash/file');
      await page.locator('#sso-desk [data-place="file:disk2"]').click();
      await page.waitForTimeout(250);
      is(await has('file.todo.operate') && !await button('file.mine').count(), 'the record: not the operating table, or «that was me» for an accident');
      await button('sheet.show').first().click();
      await page.waitForTimeout(300);
      is(await page.evaluate((id) => (document.querySelector('.hc-sheet-disk h3') || {}).textContent?.includes(id), state('table-array').file.disks.find((x) => x.name === 'disk2').id), 'the sheet: its first block is not the ill disk\'s');
      await open(state('table'), '#/hippocrash');
      const to = page.locator('#sso-desk a', { hasText: w['op.to'] });
      is(await to.count() >= 1, 'the consulting hours: no way to the operating table');
      if (await to.count()) { await to.first().click(); await page.waitForTimeout(300); is(await has('op.title'), 'the link does not lead to the operating table'); }

      // stopped: the notice leads here
      h.setAgent(STOPPED);
      now = state('op-look');
      await page.goto('about:blank');
      await page.goto(h.url, { waitUntil: 'load' });
      const link = page.locator('#sso-notice a', { hasText: w.still_open });
      await link.waitFor({ timeout: 8000 }).catch(() => {});
      is(await link.count() === 1, 'stopped: the notice has no way to the operating table');
      is(await page.evaluate((t) => { const n = document.querySelector('#sso-notice'); const s = n.querySelector('strong'); const a = n.querySelector('a.btn'); return !!s && s.textContent === t && Number(getComputedStyle(s).fontWeight) >= 600 && !!a && a.offsetHeight >= 20; }, w.still_look), 'stopped: what comes before the start is not first, not bold, or its way there is no button');
      await fits('stopped, the notice');
      await shot('4-gestoppt-empfang');
      if (await link.count()) await link.click();
      await page.waitForTimeout(200);
      is(!await link.isVisible(), 'stopped: the notice shows the way to the page one is on');
      await button('op.look').waitFor({ timeout: 8000 }).catch(() => {});
      is(await button('op.look').count() === 1 && !asked().length, 'stopped: not exactly one button «look», or something was asked for before the click');
      is(!await page.locator('#sso-desk .tab, #sso-desk [role=tab]').count(), 'stopped: the consulting hours can be chosen');
      await fits('stopped');
      await shot('5-gestoppt');
      await open(state('op-look'), '#/hippocrash');
      is(await button('op.look').count() === 1, 'stopped: his own address does not show the operating table');
      await button('op.look').click();
      now = state('op-ill');
      await button('op.again').waitFor({ timeout: 8000 }).catch(() => {});
      is(!await has('op.next.first') && await has('op.next.wait'), 'asked to look: what was true before the click is still said');
      await page.waitForFunction(() => document.querySelector('#sso-desk .hc-op button:not([disabled])'), null, { timeout: 8000 }).catch(() => {});        // (for four seconds after a click he counts as at work)
      is(asked().length === 1 && asked()[0].action === 'hippocrash.op_look', `asked for: ${JSON.stringify(asked().map((p) => p.action))}`);

      is(await button('op.go').count() === 2, `ill: ${await button('op.go').count()} buttons that write, not 2`);
      is(await has('op.no.proof'), 'ill: why not for the third one is missing');
      await fits('ill');
      const cards = page.locator('#sso-desk .hc-op');
      const short = (k) => w[k].replace(/⟦|⟧/g, '').replace(/\s+/g, ' ').slice(0, 50);
      is((await text()).split(short('op.next.first').split('{')[0]).length === 2 && await cards.count() === 3, `ill: «don't start the array now» is not said exactly once, or not three cards (${await cards.count()})`);
      is(await has('op.today_none') && !await has('op.next.start'), 'ill: what stands there in words is missing, or the array may be started');
      is(!(await desk.innerText()).includes('0D8F2E7A') && await cards.first().locator('details').count() === 1, 'ill: sectors and types are on the card without a click, or nowhere');
      await cards.first().locator('summary').click();
      is((await cards.first().innerText()).includes('0D8F2E7A'), 'ill: «show details» does not show them');
      if (lang === 'en') {        // the page is drawn anew every ten seconds while it waits for a click
        await cards.first().evaluate((c) => { c.dataset.was = '1'; });
        await page.waitForFunction(() => !document.querySelector('#sso-desk .hc-op[data-was]'), null, { timeout: 15000 }).catch(() => {});
        is(!await page.locator('#sso-desk .hc-op[data-was]').count() && await cards.first().locator('details[open]').count() === 1, 'ill: the details fold up by themselves when the page is drawn anew');
      }
      await fits('ill, the details');
      await cards.first().locator('summary').click();
      await shot('6-befund');
      const card = page.locator('.hc-op', { hasText: D2 }).first();
      const d = now.op.disks.find((x) => x.name === 'disk2');
      is((await card.innerText()).includes(d.id), 'ill: the serial is not on the card');
      const dialog = page.locator('#sso-dialog');
      await card.locator('button').click();
      await page.waitForTimeout(250);
      is((await dialog.innerText()).includes(d.id) && (await dialog.innerText()).includes(D2) && (await dialog.innerText()).replace(/\s+/g, ' ').includes('Main'), 'the dialog does not name the disk with its serial, or not where to compare it');
      is((await dialog.innerText()).replace(/\s+/g, ' ').includes(w['op.ask_since'].split('{')[0].trim()) && !(await dialog.innerText()).includes('{date}'), 'the dialog does not say: only if nobody divided or formatted the disk anew since');
      await page.locator('#sso-dialog-foot button').first().click();
      await page.waitForTimeout(250);
      // a double click's second half, beside the dialog its first half opened, doesn't close it; a click beside it a moment later does
      await card.locator('button').click();
      await page.mouse.click(3, 3);
      is(await dialog.isVisible(), 'a double click closes the question it has just opened');
      await page.waitForTimeout(700);
      await page.mouse.click(3, 3);
      await page.waitForTimeout(250);
      is(!await dialog.isVisible() && asked().length === 1, 'a click beside the question does not close it, or it was taken for a yes');
      await card.locator('button').click();
      await page.waitForTimeout(250);
      await fits('the dialog');
      await shot('7-frage');
      await page.locator('#sso-dialog-foot button').first().click();
      await page.waitForTimeout(250);
      is(asked().length === 1, 'cancelled, and something was sent');
      await card.locator('button').click();
      await page.waitForTimeout(250);
      now = state('op-works');
      await page.locator('#sso-dialog-foot button', { hasText: w['op.go'] }).click();
      await page.waitForTimeout(900);
      const sent = asked()[1] || {};
      is(asked().length === 2 && sent.action === 'hippocrash.op_write' && JSON.stringify([sent.data.disk, sent.data.id, sent.data.seen]) === JSON.stringify(['disk2', d.id, d.look.seen]), `written: sent ${JSON.stringify(asked().slice(1))}`);
      is(await has('op.next.wait') && !await has('op.next.start') && !await has('op.none') && await has('bubble.table_works'), 'at work: the array may be started, or nothing says that it may not');
      is(await has('op.step.write_write', { name: D2 }) && await page.locator('#sso-desk .hc-work .spin').count() === 1, 'at work: the step or the wave is missing');
      is(await page.locator('#sso-desk button:not([disabled])', { hasText: new RegExp(`${w['op.go']}|${w['op.again']}`) }).count() === 0, 'at work: a button can be clicked');
      await shot('8-arbeitet');
      now = state('op-done');
      await button('op.undo').waitFor({ timeout: 8000 }).catch(() => {});
      is(await order('op.back', 'op.next_title', 'op.next.start', 'op.next.parity', 'op.undo') && await has('op.none') && await has('op.no_log'), 'done: what came of it or what to do next is missing');
      const green = page.locator('#sso-desk .hc-green');
      is(await green.count() === 1 && await green.evaluate((g) => { const t = g.getBoundingClientRect().top; return t >= 0 && t < innerHeight / 2 && [...document.querySelectorAll('#sso-desk .hc-board, #sso-desk .callout')].every((x) => x === g || g.contains(x) || g.compareDocumentPosition(x) & 4); }), 'done: the green card is not the first thing in view');
      is((await text()).includes(now.op.ops[0].files[0]) && await button('op.undo').count() === 1, 'done: the backup or the way back is missing');
      await fits('done');
      await shot('9-fertig');
      await button('op.undo').click();
      await page.waitForTimeout(250);
      is((await dialog.innerText()).includes(d.id), 'undo: the dialog does not name the serial');
      await page.locator('#sso-dialog-foot button', { hasText: w['op.undo'] }).click();
      await page.waitForTimeout(500);
      is(asked().length === 3 && asked()[2].action === 'hippocrash.op_undo' && asked()[2].data.op === now.op.ops[0].op, 'undo: not sent, or not for this operation');
      for (const [name, keys] of [['op-no', ['op.failed', 'op.no.held', 'op.auto', 'op.next.first']], ['op-half', ['op.bad', 'op.half', 'op.undo', '-op.failed', '-op.next.start', 'op.next.first']], ['op-broken', ['op.broken', 'op.next.look', 'op.go', '-op.back']], ['op-none', ['op.none', 'op.next.restart', '-op.auto', 'op.left']],
        ['op-undoing', ['op.step.undo_write', 'op.next.wait', 'bubble.table_works', '-op.next.start', '-op.none', '-op.back']], ['op-long', ['op.wait', 'op.wait_long', 'board.diag', 'bubble.table_wait', '-op.next.start', '-op.next.wait', '-bubble.table_cant', 'op.auto']],
        ['op-cant', ['op.no.proof', 'op.no.long', 'op.by_forum', '-op.failed', 'op.next.ask', 'bubble.table_cant']], ['op-unsure', ['op.none_seen', 'op.rest', 'op.no.unread', 'bubble.table_cant', '-op.next.start']], ['op-own', ['op.next.ask_own', 'op.no.other', 'op.by_forum', 'bubble.table_cant', '-op.next.ask', '-op.next.start']], ['op-mark', ['op.state.mark', 'op.no.proof', 'op.by_forum', 'op.next.ask_own', '-op.next.start', '-op.none']], ['op-later', ['op.next.else_stuck', 'board.forum', 'board.diag', '-op.next.start', '-op.next.restart']], ['op-absent', ['op.next.else_parity', 'board.main', '-op.next.start', '-op.next.wanted']], ['op-wanted', ['op.next.wanted', 'board.main', '-op.next.start']],
          ['op-failed', ['op.no.failed', '-op.failed', 'op.back', 'op.next.restart', 'op.auto']], ['op-astray', ['op.astray', 'op.astray_do', 'op.no.half', '-op.failed']]]) {
        await open(state(name));
        for (const k of keys) is(k[0] === '-' ? !await has(k.slice(1), { name: D2 }) : await has(k, { name: D2, names: D2 }), `${name}: «${k}» is missing (-: there)`);
        await fits(name);
        await shot(`10-${name}`);
      }
      const busy = state('op-look');
      busy.op.said = { at: busy.time, do: 'look', name: '', id: '', no: 'busy' };
      await open(busy);
      is(await has('op.no.busy') && await button('op.look').count() === 1, 'a look that did not go through: why not is missing, or it can\'t be asked for again');
      const twice = state('op-done');
      twice.op.ops.push({ ...twice.op.ops[0], op: '20261224-130000-0a1b', at: twice.op.ops[0].at - 900, phase: 'half', no: 'half', undo: 'later', last: false, holds: false, steps: [] });
      await open(twice);
      is(await has('op.back', { name: D2 }) && await has('op.line.bad') && !await has('op.half'), 'operated on twice: the first one still says what to do, or is not a line of the past');
      is(asked().length === 3, 'something was sent without a click');
      // the search, on a page loaded while the array is stopped: nobody counts as hired then, and the operating table is found and opens all the same
      await page.goto('about:blank');
      await page.goto(h.url, { waitUntil: 'load' });
      await page.locator('#sso-notice a', { hasText: w.still_open }).waitFor({ timeout: 8000 }).catch(() => {});
      await page.evaluate(() => { Office.desks.get('hippocrash').hired = false; });
      await page.click('#sso-search');
      await page.fill('#sso-palette-input', w['op.title']);
      await page.waitForTimeout(300);
      await page.locator('#sso-palette .palette-item:not(.unhired)', { hasText: w['op.title'] }).first().click({ timeout: 3000 }).catch(() => {});
      await page.waitForTimeout(400);
      is(await page.evaluate(() => location.hash) === '#/hippocrash/table' && await has('op.what'), 'stopped: the search does not lead to the operating table');
      for (const word of [...{ de: ['Operationstisch', 'Operation', 'operieren', 'Festplatte'], en: ['operating table', 'operation', 'operate', 'hard disk'], it: ['tavolo operatorio', 'operazione', 'operare', 'disco rigido'],
        fr: ["table d'opération", 'opération', 'opérer', 'disque dur'], es: ['mesa de operaciones', 'operación', 'operar', 'disco duro'] }[lang], 'Unmountable']) {
        await page.click('#sso-search');
        await page.fill('#sso-palette-input', word);
        await page.waitForTimeout(300);
        is(await page.locator('#sso-palette .palette-item:not(.unhired)', { hasText: w['op.title'] }).count() + await page.locator('#sso-palette .palette-item:not(.unhired)', { hasText: w['page.table'] }).count() > 0, `stopped: the search does not find the operating table by «${word}»`);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(100);
      }
      await open(state('op-none'));
      if (lang === 'en') {        // nobody answers any more: no yes and no button is left, and both come back with the next answer
        await ctx.setOffline(true);
        await page.waitForFunction((t) => document.querySelector('#sso-desk').innerText.includes(t), plain('op.silent'), { timeout: 25000 }).catch(() => {});
        is(await has('op.silent') && !await has('op.next.restart') && !await has('op.none') && !await button('op.again').count(), 'nobody answers any more: not said, or what stood there still does');
        await fits('silent');
        await shot('10-still');
        await ctx.setOffline(false);
        await button('op.again').waitFor({ timeout: 15000 }).catch(() => {});
        is(!await has('op.silent') && await has('op.next.restart'), 'there is an answer again, and the page does not take it');
      }
      // the array is started, the page still open: it loads anew and is the old one, and the way back is closed
      now = state('op-after');
      h.setAgent(null);
      await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
      await page.waitForTimeout(1800);
      is(await has('op.no_undo.started') && !await button('op.undo').count() && await page.evaluate(() => document.querySelector('#sso-desk').innerText.length > 200), 'the array runs again: the page did not come back, or still offers the way back');
      is(await order('op.back', 'op.next.files', 'op.next.examine', 'op.next.parity', 'op.none', 'op.line.done') && !await has('op.next.start') && !await page.locator('#sso-desk a', { hasText: w['today.go'] }).count(), 'the array runs again: what to do next is missing, or the array is to be started, or there is an emergency left');
      await fits('after');
      await shot('11-danach');
      await open(state('op-after-broken'));
      is(await has('op.bad', { name: D2 }) && await has('op.bad_runs', { examine: w['exam.now'] }) && !await has('op.broken') && await has('case.table_gone', { name: 'disk2' }) && await has('board.exam_ask') && !await has('board.back_op') && await has('bubble.table_exam'), 'broken off, and the array runs: what to do now is missing, or the array is not to be started');
      await fits('after, broken off');
      await shot('12-danach-abgebrochen');
      const after = state('op-after-broken');
      after.file.disks.forEach((x) => { x.state = 'ok'; x.todo = null; });
      await open(after);
      is(await has('op.bad_runs', { examine: w['exam.now'] }) && !await has('op.none'), 'broken off, the record from before knows of nothing: that nobody needs an operation is claimed');
      after.file.disks.forEach((x) => { x.at = after.op.ops[0].at + 60; });
      after.op.ops[0].over = true;
      after.patients.forEach((p) => { p.cases = []; });
      after.op.saves = after.op.ops[0].files.slice(0, 1);
      await open(after);
      is(!await has('op.bad', { name: D2 }) && await has('op.line.broken') && !await has('op.bad_runs', { examine: w['exam.now'] }) && await has('op.none') && await has('op.left'), 'examined since: still to be examined, or a backup nobody tells of is not named');
      await ctx.close();
    }
  } catch (e) {
    res.fails.push(`stopped: ${String(e && e.message).slice(0, 300)}`);
  } finally {
    await h.close();
  }
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ the line to the public backup guide (2.1.1)
// Mr. Backupsy's setup (set up, and at its very first step), Mr. Restori's page and his «Onto a new server»: one quiet line
// each, an ordinary link in a new window with the guide of the office's language, else the English one and saying so. On a
// phone it fits. The search finds it and jumps to it; the office itself asks nothing of the guide's server.
async function guideLines(browser) {
  const res = { route: 'guide lines', theme: 'dark', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const h = await startHarness({ demo: true });
  const demo = (f) => JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'demo', f), 'utf8'));
  const list = /const OFFICE_GUIDE_URLS = \[([^\]]*)\];/.exec(fs.readFileSync(path.join(REPO, 'src', 'bootstrap.php'), 'utf8'));
  const urls = Object.fromEntries([...(list ? list[1] : '').matchAll(/'(\w+)' => '([^']+)'/g)].map((m) => [m[1], m[2]]));
  try {
    if (!urls.en) throw new Error('the guide\'s address is missing in src/bootstrap.php');
    for (const [lang, locale] of [['de', 'de-CH'], ['en', 'en-US'], ['fr', 'fr-CH'], ['it', 'it-CH'], ['es', 'es-ES']]) {
      const own = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'lang', `${lang}.json`), 'utf8'));
      for (const width of [1440, 375]) {
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale });
        const page = await ctx.newPage();
        const away = [];
        page.on('request', (r) => { if (/^https?:/.test(r.url()) && new URL(r.url()).origin !== new URL(h.url).origin) away.push(r.url()); });
        for (const [route, desk, key, chapter, state] of [['backup/setup', 'backup', 'guide.line', '', null], ['backup/setup', 'backup', 'guide.line', '', 'backup-fresh.json'], ['restore', 'restore', 'guide.line', '', null],
          ['restore/move', 'restore', 'guide.line_new', '#k7', 'restore-new-server.json']]) {
          const at = `${lang} ${width}, #/${route}${state ? ` (${state})` : ''}`;
          const fail = (what) => res.fails.push(`${at}: ${what}`);
          const onError = (e) => fail(`page error: ${String(e.message).slice(0, 160)}`);
          page.on('pageerror', onError);
          h.setState(desk, state ? demo(state) : undefined);
          const w = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', desk, 'lang', `${lang}.json`), 'utf8'));
          await page.goto('about:blank');
          await page.goto(`${h.url}#/${route}`, { waitUntil: 'load' });
          await page.waitForSelector('.guide-line', { timeout: 8000 }).catch(() => {});
          await page.waitForTimeout(300);
          const seen = await page.evaluate(() => [...document.querySelectorAll('#sso .guide-line')].map((p) => {
            const a = p.querySelector('a'), r = p.getBoundingClientRect(), s = getComputedStyle(p);
            return { text: p.innerText.trim(), href: a && a.getAttribute('href'), target: a && a.target, rel: a && a.rel, links: p.querySelectorAll('a, button').length, wide: r.right > innerWidth + 1 || r.width < 40,
              box: s.borderTopWidth !== '0px' || !/^(rgba\(0, 0, 0, 0\)|transparent)$/.test(s.backgroundColor), button: !!a && !/^(rgba\(0, 0, 0, 0\)|transparent)$/.test(getComputedStyle(a).backgroundColor) };
          }));
          res.tested++;
          const hit = seen.filter((x) => x.text === `${w[key]} ${own['common.guide_link']} ↗`);
          if (hit.length !== 1) { fail(`the line is there ${hit.length} times: ${JSON.stringify(seen.map((x) => x.text))}`); page.off('pageerror', onError); continue; }
          const [x] = hit;
          if (x.href !== `${urls[lang] || urls.en}${chapter}` || x.target !== '_blank' || x.rel !== 'noopener noreferrer') fail(`the link: ${x.href}, ${x.target}, ${x.rel}`);
          if (x.links !== 1 || x.box || x.button) fail('not a quiet line: a box, a button or more than one link');
          if (x.wide) fail('it leaves the page');
          page.off('pageerror', onError);
        }
        // the search: found from the reception, Enter on it goes to the line
        if (width === 1440) {
          for (const [desk, route] of [['backup', '#/backup/setup'], ['restore', '#/restore']]) {
            const at = `${lang}, the search to #/${desk}`;
            h.setState(desk, undefined);
            const w = JSON.parse(fs.readFileSync(path.join(REPO, 'public', 'desks', desk, 'lang', `${lang}.json`), 'utf8'));
            await page.goto('about:blank');
            await page.goto(`${h.url}#/`, { waitUntil: 'load' });
            await page.waitForSelector('#sso-search', { timeout: 8000 });
            await page.click('#sso-search');
            await page.fill('#sso-palette-input', '3-2-1');
            const row = page.locator('#sso-palette', { hasText: w['guide.find'] }).getByText(w['guide.find'], { exact: false }).first();
            await row.click({ timeout: 4000 }).catch((e) => res.fails.push(`${at}: not found: ${String(e.message).split('\n')[0].slice(0, 120)}`));
            const ok = await page.waitForFunction(([r]) => location.hash === r && !!document.querySelector('.guide-line.place-hit[data-place="guide"]'), [route], { timeout: 6000 }).then(() => true, () => false);
            res.tested++;
            if (!ok) res.fails.push(`${at}: it doesn't go to the line (${await page.evaluate(() => location.hash)})`);
          }
        }
        if (away.length) res.fails.push(`${lang} ${width}: asked elsewhere: ${[...new Set(away)].slice(0, 3).join(' ')}`);
        await ctx.close();
      }
    }
  } catch (e) { res.fails.push(String(e.message || e).split('\n')[0].slice(0, 300)); }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}

// ------------------------------------------------------------------ the bars over «Restored» and «At <partner>» (2026-11-20)
// Twelve records of several kinds and outcomes: the bar over «Restored» like every list — a word, the kind's pick, the
// state's pick (said in the note line, its × and «Show all» take it away); one VM started from its own row reads
// «VM <name> ← <partner>» (an old record too), a start from the share's row keeps the share's title. «At <partner>» with
// twelve units: its bar, the kind's pick. Both themes, both widths.
async function journalFilter(browser) {
  const res = { route: 'restore', theme: 'journal filter', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const now = Math.floor(Date.now() / 1000);
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests', 'ui', 'states', 'restore.json'), 'utf8'));
  const rec = (n, kind, result, more = {}) => ({ id: `20261120-1${String(n).padStart(5, '0')}-ab${String(n).padStart(2, '0')}`, kind, what: more.what || `thing${n}`, method: null,
    target: more.target || {}, created: now - n * 3600, started: now - n * 3600, finished: now - n * 3600 + 120, result, reason: null, reason_params: [], failed: null, aside: [],
    putback_of: null, putback: more.putback || null, can_putback: false, after: [] });
  const restores = [
    rec(1, 'partner_start', 'ok', { what: 'domains ← Grandma', target: { unit: 'share:domains', partner: 'Grandma', vm: 'Lernspiele', name: 'Lernspiele' } }),     // an old record of one VM
    rec(2, 'partner_start', 'ok', { what: 'Bastel ← Grandma', target: { unit: 'share:domains', partner: 'Grandma', one: { kind: 'vm', name: 'Bastel', to: '/mnt/user/domains/Bastel' } } }),
    rec(3, 'partner_start', 'warnings', { what: 'appdata ← Grandma', target: { unit: 'share:appdata', partner: 'Grandma' } }),
    rec(4, 'files', 'ok', { what: 'photos' }), rec(5, 'files', 'failed', { what: 'videos' }), rec(6, 'files', 'ok', { what: 'notes', putback: { id: 'x', result: 'ok' } }),
    rec(7, 'db', 'ok', { what: 'recipes' }), rec(8, 'kopia', 'interrupted', { what: 'school' }), rec(9, 'make_dataset', 'ok', { what: 'appdata/recipes' }),
    rec(10, 'partner', 'ok', { what: 'appdata ← Grandma' }), rec(11, 'putback', 'ok', { what: 'notes' }), rec(12, 'files', 'refused', { what: 'music' })];
  const pid = 'f00dfeed';
  const unit = (u) => ({ unit: u, known: true, snaps: [{ name: 'uso-backup-20261120-0500', creation: now - 3600, referenced: 1 << 30 }], newest: now - 3600 });
  const partner = { id: pid, name: 'Grandma', kind: 'pair', looked: now - 600, reachable: true, looking: false, why: null,
    units: ['place', 'vm:Lernspiele', 'vm:Bastel', 'app:recipes', ...['domains', 'appdata', 'photos', 'videos', 'notes', 'school', 'music', 'isos'].map((x) => 'share:' + x)].map(unit) };
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        h.setState('restore', { ...base, restores, partners: [partner], running: null });
        await page.goto(`${h.url}#/restore/journal`, { waitUntil: 'load' });
        const sel = '.section:has([data-key^="j:"])';
        const there = await page.waitForSelector(`${sel} .filterbar input.filter-words`, { timeout: 15000 }).then(() => true, () => false);
        res.tested++;
        if (!there) { fail(`${at}: no filter bar over «Restored»`); await ctx.close(); continue; }
        const look = () => page.evaluate((s) => {
          const box = document.querySelector(s);
          return { rows: [...box.querySelectorAll('[data-key^="j:"]')].map((r) => r.querySelector('.row-name').textContent), note: !box.querySelector('.filter-note').hidden,
            to: [...box.querySelectorAll('.rs-j-to')].map((x) => x.textContent) };
        }, sel);
        let v = await look();
        res.tested++;
        if (v.rows.length !== 12 || v.note) fail(`${at}: nothing chosen, not every record (${JSON.stringify(v)})`);
        res.tested++;
        if (v.rows[0] !== 'VM Lernspiele ← Grandma' || v.rows[1] !== 'VM Bastel ← Grandma' || !/appdata ← Grandma/.test(v.rows[2]) || /^VM /.test(v.rows[2])
          || v.to.join() !== 'to /mnt/user/domains/Bastel') fail(`${at}: a VM started from its own row is named VM-wise, the share's start keeps its title (${JSON.stringify(v)})`);
        await page.fill(`${sel} input.filter-words`, 'bastel');
        await page.waitForTimeout(300);
        v = await look();
        res.tested++;
        if (v.rows.join() !== 'VM Bastel ← Grandma' || !v.note) fail(`${at}: a word (${JSON.stringify(v)})`);
        await page.fill(`${sel} input.filter-words`, '');
        await page.selectOption(`${sel} select.filter-pick`, 'files');
        await page.waitForTimeout(300);
        v = await look();
        res.tested++;
        if (v.rows.length !== 4) fail(`${at}: the kind's pick «Folders» (${JSON.stringify(v)})`);
        await page.selectOption(`${sel} select.filter-pick`, '');
        await page.selectOption(`${sel} select.rs-j-state`, 'failed');
        await page.waitForTimeout(300);
        v = await look();
        const chips = await page.$$eval(`${sel} .filter-chip`, (c) => c.map((x) => x.textContent));
        res.tested++;
        if (v.rows.length !== 1 || !chips.some((c) => /failed/.test(c))) fail(`${at}: the state's pick «failed», said in the note line (${JSON.stringify([v, chips])})`);
        await page.selectOption(`${sel} select.rs-j-state`, 'putback');
        await page.waitForTimeout(300);
        v = await look();
        res.tested++;
        if (v.rows.length !== 1) fail(`${at}: the state's pick «put back» (${JSON.stringify(v)})`);
        await page.click(`${sel} .filter-all`);
        await page.waitForTimeout(300);
        v = await look();
        const stateNow = await page.$eval(`${sel} select.rs-j-state`, (x) => x.value);
        res.tested++;
        if (v.rows.length !== 12 || v.note || stateNow !== '') fail(`${at}: «Show all» (${JSON.stringify([v, stateNow])})`);
        // «At <partner>»
        await page.goto(`${h.url}#/restore/partner:${pid}`, { waitUntil: 'load' });
        const psel = `.section:has([data-key^="pt:${pid}:"])`;
        const pbar = await page.waitForSelector(`${psel} .filterbar input.filter-words`, { timeout: 15000 }).then(() => true, () => false);
        res.tested++;
        if (!pbar) fail(`${at}: no filter bar over «At Grandma»`);
        else {
          await page.selectOption(`${psel} select.filter-pick`, 'vm');
          await page.waitForTimeout(300);
          const units = await page.$$eval(`${psel} [data-key^="pt:${pid}:"]`, (r) => r.map((x) => x.dataset.key.split(':').slice(2).join(':')));
          res.tested++;
          if (units.join() !== 'vm:Lernspiele,vm:Bastel') fail(`${at}: «At Grandma», the kind's pick «VMs» (${units.join()})`);
          await page.selectOption(`${psel} select.filter-pick`, '');
        }
        const wide = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        res.tested++;
        if (wide) fail(`${at}: the page scrolls sideways`);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
/**
 * The Night Watchman's «Add something that is always all right…» (desk.js ruleHandDialog()): the five newer container,
 * login and host types there; the names he knows suggested (a datalist; the placeholder its first name; free typing
 * stays, a name outside a full list gets a calm line); a wide one's note; SMB or NFS and a wake's kind as a choice, sent as
 * the agent takes them. Both themes, 1440 and 375 px: no sideways scrolling.
 */
async function handDialog(browser) {
  const res = { route: 'watchman/setup', theme: 'hand dialog', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        const open = async (tile) => {
          await page.goto(`${h.url}#/watchman/setup/${tile}`, { waitUntil: 'load' });
          const add = '#sso section.wm-setup .wm-setup-acts button:has-text("Add something")';
          if (!(await page.waitForSelector(add, { timeout: 15000 }).catch(() => null))) return false;
          await page.waitForTimeout(600);           // the desk draws itself once more when its state arrives
          await page.click(add);
          return page.waitForSelector('#sso .wm-rule-hand select', { timeout: 5000 }).then(() => true, () => false);
        };
        const look = () => page.evaluate(() => {
          const d = document.querySelector('#sso .wm-rule-hand');
          const [type, pick] = d.querySelectorAll('select');
          const [value, user] = d.querySelectorAll('input.search:not([type=number])');
          const list = (id) => [...document.querySelectorAll(`#${id} option`)].map((o) => o.value);
          const box = document.getElementById('sso-dialog').getBoundingClientRect();
          return { types: [...type.options].map((o) => o.value), placeholder: value.placeholder, list: list(value.getAttribute('list')),
            list2: list(user.getAttribute('list')), note: [...d.querySelectorAll('.callout.wm-hand-note')].filter((x) => !x.hidden).map((x) => x.textContent).join(),
            unknown: !d.querySelector('p.role.wm-hand-note').hidden, pick: pick.hidden ? null : [...pick.options].map((o) => [o.value, o.textContent]),
            user: !user.hidden && !user.closest('label').hidden, wide: document.documentElement.scrollWidth > innerWidth + 1 || box.right > innerWidth + 1 || box.left < -1 };
        });
        const choose = async (v) => { await page.selectOption('#sso .wm-rule-hand select >> nth=0', v); await page.waitForTimeout(80); };
        const type = async (v) => { await page.fill('#sso .wm-rule-hand input.search >> nth=0', v); await page.waitForTimeout(80); };
        res.tested++;
        if (!(await open('container'))) { fail(`${at}: no dialog on «Containers»`); await ctx.close(); continue; }
        let v = await look();
        res.tested++;
        if (!['container|privileged', 'container|host', 'container|new'].every((x) => v.types.includes(x))) fail(`${at}: the container types (${v.types.join()})`);
        await choose('container|new');
        v = await look();
        res.tested++;
        if (v.placeholder !== 'EmbyServer' || v.list.length !== 9 || !v.list.includes('immich_server') || !v.note || v.unknown || v.user || v.wide) {
          fail(`${at}: «a new container of this name»: its names, the first as the example, its note (${JSON.stringify(v)})`);
        }
        await type('Grafanna');
        v = await look();
        const notYet = v.unknown;          // «may appear»: it isn't there yet — no line
        await choose('container|privileged');
        await type('Grafana');
        v = await look();
        const known = v.unknown;
        await type('Grafanna');
        v = await look();
        res.tested++;
        if (notYet || known || !v.unknown) fail(`${at}: a known name is quiet, a typo gets its line - not for «may appear» (${notYet}, ${known}, ${v.unknown})`);
        await page.keyboard.press('Escape');
        // the protocol of a share open to guests: a choice, sent as the agent takes it
        res.tested++;
        if (!(await open('access'))) { fail(`${at}: no dialog on «Access»`); await ctx.close(); continue; }
        await choose('share|guest_write');
        v = await look();
        res.tested++;
        if (JSON.stringify(v.pick) !== JSON.stringify([['smb', 'SMB'], ['nfs', 'NFS']]) || v.user || !v.list.includes('media') || v.list.includes('flash') || v.wide) {
          fail(`${at}: guests writing — SMB or NFS a choice, the shares suggested, never the flash (${JSON.stringify(v)})`);
        }
        await page.selectOption('#sso .wm-rule-hand select >> nth=1', 'nfs');
        await type('media');
        const n = h.posts.length;
        await page.click('#sso-dialog-foot button.primary, #sso-dialog-foot button >> nth=0');
        await page.waitForTimeout(400);
        const sent = h.posts.slice(n).find((x) => x.action === 'watchman.rule_hand');
        res.tested++;
        if (!sent || sent.data.type !== 'guest_write' || sent.data.value !== 'media' || sent.data.user !== 'nfs') fail(`${at}: «Add» sends the share and nfs (${JSON.stringify(sent && sent.data)})`);
        await page.keyboard.press('Escape');
        // a wake's cause: the kind a choice, the names of that kind
        res.tested++;
        if (!(await open('wakes'))) { fail(`${at}: no dialog on «Who woke my disks?»`); await ctx.close(); continue; }
        await choose('wakes|cause');
        await page.selectOption('#sso .wm-rule-hand select >> nth=1', 'program');
        await page.waitForTimeout(80);
        v = await look();
        const prog = v.list;
        await page.selectOption('#sso .wm-rule-hand select >> nth=1', 'container');
        await page.waitForTimeout(80);
        v = await look();
        res.tested++;
        if (prog.join() !== 'soffice.bin' || !v.list.includes('fotosync') || !v.list.includes('Grafana') || (v.pick || []).length !== 8 || v.wide) {
          fail(`${at}: a cause — its kinds a choice, the names of the kind chosen (${prog.join()} / ${JSON.stringify(v)})`);
        }
        await page.keyboard.press('Escape');
        // where he knows no names: an invented example, never «…»
        await page.goto(`${h.url}#/watchman/setup/net`, { waitUntil: 'load' });
        res.tested++;
        if (!(await open('net'))) fail(`${at}: no dialog on «Network»`);
        else {
          await choose('router|link');
          v = await look();
          res.tested++;
          if (v.placeholder !== 'ether5' || !v.user || !v.list2.includes('192.168.1.1') || v.wide) fail(`${at}: a router's port — its ports, the routers as the second field's names (${JSON.stringify(v)})`);
          const ex = await page.evaluate(() => [...document.querySelectorAll('#sso .wm-rule-hand input')].map((i) => i.placeholder).filter((x) => x.includes('…')));
          res.tested++;
          if (ex.length) fail(`${at}: an example is «…» (${ex.join()})`);
        }
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
/**
 * The Night Watchman's placeholder for containers whose names change (desk.js likePanel()): at an open entry his suggestion
 * stands in a field, what it fits beneath it — the open entries by name, the ones that stay open for more rights, the rights
 * it allows — anew at every key; what can't be is said while typing and refused by the button, the dialog stays; the agent's
 * no too. In his setup the same, without an entry it fits no right is allowed; the rule's row shows its rights. Both themes, 1440 and 375 px.
 */
async function likeDialog(browser) {
  const res = { route: 'watchman/setup', theme: 'placeholder', width: 0, tested: 0, skipped: 0, capped: 0, hidden: 0, sections: 0, fails: [], ms: 0 };
  const t0 = Date.now();
  const fail = (what) => res.fails.push(what);
  const h = await startHarness({});
  const base = JSON.parse(fs.readFileSync(path.join(REPO, 'tests/ui/states/watchman.json'), 'utf8'));
  const SOCK = '-v /var/run/docker.sock';
  const one = (i, name, tokens, more) => ({ id: `wc00000000${i}`, kind: 'container_new', group: 'container', tell: true, attack: 'T1610', time: base.time - 600 - i, last: base.time - 600 - i, count: 1, open: true,
    t: { name, rights: tokens.join(' ') }, p: { name, image: 'example/view', tokens, ...more }, noted: null, by: null, told: base.time, muted: null, night: false, cat: 'container',
    offers: [{ type: 'like', on: { like: 'nightly-view-*' }, kinds: ['container_new'], rights: tokens, ask: false, covers: 5 },
      { type: 'key', on: { key: `container_new:${name}` }, kinds: ['container_new'], ask: false, covers: 1 }] });
  const series = [1, 2, 3, 4, 5].map((i) => one(i, `nightly-view-3f9c2${i}a7-2026123${i % 2}T02150${i}`, [SOCK]));
  series.push(one(6, 'nightly-view-77aa01cd-20261230T021507', ['--privileged', SOCK], { like: 'nightly-view-*', more: ['--privileged'] }));
  const rule = { id: 'r0c00000001', cat: 'container', kinds: ['container_new'], on: { like: 'photo-export-*' }, at: base.time - 86400, from: 'hand', note: '', rights: [SOCK, '--device=/dev/dri'], hits: 4, hit: base.time - 300, tile: 'container' };
  const bare = { ...rule, id: 'r0c00000002', on: { like: 'thumb-job-*' }, rights: [] };
  const state = { ...base, book: [...series, ...base.book], rules: [...base.rules, rule, bare], hand_names: { ...base.hand_names, container: [...base.hand_names.container, 'nightly-view-server'] } };
  if (!state.hand.container.includes('like')) state.hand = { ...state.hand, container: [...state.hand.container, 'like'] };
  h.setState('watchman', state);
  try {
    for (const theme of ['dark', 'light']) {
      for (const width of [1440, 375]) {
        const at = `placeholder ${theme} ${width}`;
        const ctx = await browser.newContext({ viewport: { width, height: 900 }, locale: 'en-US' });
        await ctx.addInitScript((t) => { try { localStorage.setItem('office.theme', t); } catch (e) { /* none */ } }, theme);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(`page error: ${String(e.message).slice(0, 160)}`));
        const look = () => page.evaluate(() => {
          const box = document.querySelector('#sso .wm-like');
          const dlg = document.getElementById('sso-dialog').getBoundingClientRect();
          const shown = (n) => !!n && !n.hidden && n.getClientRects().length > 0;
          if (!shown(box)) return { open: shown(document.getElementById('sso-dialog')), panel: false };
          const bad = box.querySelector('.wm-like-bad');
          return { open: true, panel: true, bad: shown(bad) ? bad.textContent : '', loud: bad.classList.contains('warn'),
            text: [...box.querySelectorAll('.wm-like-out > p')].map((p) => p.textContent), lists: [...box.querySelectorAll('.wm-like-names')].map((u) => [...u.children].map((x) => x.textContent)),
            wide: document.documentElement.scrollWidth > innerWidth + 1 || dlg.right > innerWidth + 1 || dlg.left < -1 || box.scrollWidth > box.clientWidth + 1 };
        });
        const field = '#sso .wm-like-row input';
        const press = async () => { await page.click('#sso-dialog-foot button.primary'); await page.waitForTimeout(350); };

        // at an open entry
        await page.goto(`${h.url}#/watchman/container`, { waitUntil: 'load' });
        await page.waitForSelector('#sso .wm-entry', { timeout: 15000 }).catch(() => null);
        await page.waitForTimeout(700);
        await page.evaluate(() => document.querySelectorAll('#sso .wm-fold-head:not(.open)').forEach((r) => r.click()));      // the series is one folded row
        // the entry that fits a placeholder but has more rights than it allows says so in its row, before it is unfolded
        const more = await page.evaluate(() => [...document.querySelectorAll('#sso .wm-like-more')].filter((x) => x.getClientRects().length).map((x) => x.textContent));
        res.tested++;
        if (more.length !== 1 || !/nightly-view-\* but has more rights: --privileged/.test(more[0])) fail(`${at}: the entry with more rights than its placeholder allows says so, only that one (${JSON.stringify(more)})`);
        const got = await page.evaluate((name) => {
          const row = [...document.querySelectorAll('#sso .wm-entry:not(.wm-fold-head)')].find((r) => r.textContent.includes(name));
          const btn = row && [...row.querySelectorAll('button')].find((b) => b.textContent.includes('Something like this is always all right'));
          if (btn) btn.click();
          return !!btn;
        }, series[0].p.name);
        res.tested++;
        if (!got || !(await page.waitForSelector(field, { timeout: 5000 }).catch(() => null))) { fail(`${at}: no field for a placeholder at the entry (${got})`); await ctx.close(); continue; }
        let v = await look();
        res.tested++;
        if (await page.inputValue(field) !== 'nightly-view-*' || !/Fits 5 open entries/.test(v.text[0] || '') || v.lists[0].length !== 5 || !v.lists[0].includes(series[4].p.name)
          || v.lists[1].length !== 1 || !v.lists[1][0].includes('--privileged') || !v.text.some((x) => x.includes('allowed') && x.includes(SOCK)) || !v.text.some((x) => x.includes('nightly-view-server')) || v.bad || v.wide) {
          fail(`${at}: his suggestion, the five it fits by name, the one that stays open and why, the rights, a known one (${JSON.stringify(v)})`);
        }
        await page.focus(field);
        await page.keyboard.press('End');
        for (const c of ['Backspace', 'x', '*']) await page.keyboard.press(c);
        v = await look();
        res.tested++;
        if (await page.inputValue(field) !== 'nightly-view-x*' || !/doesn't fit this entry/.test(v.bad) || v.text.length || v.wide) fail(`${at}: typed on, the field keeps the cursor and says that it no longer fits (${JSON.stringify(v)})`);
        for (const [text, why] of [['*', /At least 5/], ['nigh*', /At least 5/], ['nightly-view', /wildcard \* is missing/], ['nightly/view*', /No container can be called that/]]) {
          await page.fill(field, text);
          const n = h.posts.length;
          await press();
          v = await look();
          res.tested++;
          if (!why.test(v.bad || '') || !v.loud || !v.open || v.wide || h.posts.slice(n).some((x) => x.action === 'watchman.rule_add')) fail(`${at}: «${text}» refused with its reason, nothing sent, the dialog stays (${JSON.stringify(v)})`);
        }
        await page.fill(field, 'nightly-view-3f9c2*');
        h.setPost('watchman.rule_add', () => ({ ok: false, error: { key: 'watch_like_changed', params: {} } }));
        await press();
        v = await look();
        res.tested++;
        if (!v.open || !v.loud || !/changed meanwhile/.test(v.bad)) fail(`${at}: the agent's no is said in the dialog, it stays open (${JSON.stringify(v)})`);
        h.setPost('watchman.rule_add', () => ({ ok: true, rule: 'r0c00000003', noted: 5 }));
        const n = h.posts.length;
        await press();
        const sent = h.posts.slice(n).filter((x) => x.action === 'watchman.rule_add');
        v = await look();
        const said = await page.evaluate(() => document.querySelector('#sso').textContent);
        res.tested++;
        if (sent.length !== 1 || sent[0].data.type !== 'like' || sent[0].data.value !== 'nightly-view-3f9c2*' || JSON.stringify(sent[0].data.rights) !== JSON.stringify([SOCK]) || v.open || !/4 more entries/.test(said)) {
          fail(`${at}: sent once with the name typed and the rights shown; closed, and how many more are done (${JSON.stringify([sent.map((x) => x.data), v, /4 more entries/.test(said)])})`);
        }

        // his setup: the rules' rows, then by hand
        await page.goto(`${h.url}#/watchman/setup/container`, { waitUntil: 'load' });
        const add = '#sso section.wm-setup .wm-setup-acts button:has-text("Add something")';
        await page.waitForSelector(add, { timeout: 15000 }).catch(() => null);
        await page.waitForTimeout(600);
        const rows = await page.$$eval('#sso .wm-rule', (r) => r.map((x) => x.textContent));
        res.tested++;
        if (!rows.some((x) => x.includes('photo-export-*') && /Allowed rights:/.test(x) && x.includes('--device=/dev/dri')) || !rows.some((x) => x.includes('thumb-job-*') && /No special rights allowed yet/.test(x))) {
          fail(`${at}: the rules' rows — the placeholder and the rights it allows, or that it allows none yet (${JSON.stringify(rows)})`);
        }
        await page.click(add);
        await page.waitForSelector('#sso .wm-rule-hand select', { timeout: 5000 }).catch(() => null);
        const other = await look();
        await page.selectOption('#sso .wm-rule-hand select >> nth=0', 'container|like');
        const value = '#sso .wm-rule-hand input.search >> nth=0';
        const names = await page.evaluate(() => [...document.querySelectorAll(`#${document.querySelector('#sso .wm-rule-hand input.search').getAttribute('list')} option`)].map((o) => o.value));
        await page.fill(value, 'nightly-view-*');
        v = await look();
        res.tested++;
        if (other.panel || names.join() !== 'nightly-view-*' || !/Fits 6 open entries/.test(v.text[0] || '') || !v.lists[0][0].includes('--privileged') || !v.text.some((x) => x.includes('allowed') && x.includes('--privileged')) || v.wide) {
          fail(`${at}: in his setup — only at its type, the name suggested, all six with their rights, the one with the most on top, the rights allowed (${JSON.stringify([other.panel, names, v])})`);
        }
        await page.fill(value, 'something-else-*');
        v = await look();
        res.tested++;
        if (!/Fits no open entry/.test(v.text[0] || '') || !v.text.some((x) => /allows no special rights yet/.test(x)) || v.lists.length || v.bad) fail(`${at}: it fits no open entry — no special right is allowed, said so (${JSON.stringify(v)})`);
        const k = h.posts.length;
        await press();
        const by = h.posts.slice(k).find((x) => x.action === 'watchman.rule_hand');
        res.tested++;
        if (!by || by.data.type !== 'like' || by.data.value !== 'something-else-*' || JSON.stringify(by.data.rights) !== '[]') fail(`${at}: by hand, sent with the rights shown — none (${JSON.stringify(by && by.data)})`);
        for (const e of [...new Set(errors)]) fail(`${at}: ${e}`);
        await ctx.close();
      }
    }
  } catch (e) {
    fail(String(e.message || e).split('\n')[0].slice(0, 200));
  }
  await h.close();
  res.ms = Date.now() - t0;
  return res;
}
const walks = opt.states ? [] : WALK.filter((d) => !opt.only || routes.includes(d));
results.push(...await Promise.all(walks.map((d) => routeWalk(browser, harness, d))));
if (!opt.states && (!opt.only || routes.includes('cleanup/where'))) results.push(await cleanupMap(browser));
if (!opt.states && (!opt.only || routes.includes('cleanup/tidy'))) results.push(await imageOrigin(browser));
if (!opt.states && (!opt.only || routes.includes('jack/setup'))) results.push(await dialogStack(browser, harness));
if (!opt.states && (!opt.only || routes.includes('jack'))) results.push(await jackStructure(browser));
if (!opt.states && (!opt.only || routes.includes('jack/setup'))) results.push(await jackGdbFlash(browser));
if (!opt.states && (!opt.only || routes.includes('caretaker'))) results.push(await firstHome(browser));
if (!opt.states && (!opt.only || routes.includes('caretaker'))) results.push(await netBusy(browser));
if (!opt.states && (!opt.only || routes.includes('caretaker'))) results.push(await pairAddress(browser));
if (!opt.states && (!opt.only || routes.includes('backup'))) results.push(await partnerStreams(browser));
if (!opt.states && (!opt.only || routes.includes('backup'))) results.push(await partnerTotal(browser));
if (!opt.states && (!opt.only || routes.includes('backup/setup'))) results.push(await usbWizard(browser));
if (!opt.states && (!opt.only || routes.includes('snapshot'))) results.push(await busyMark(browser));
if (!opt.states && (!opt.only || routes.includes('snapshot') || routes.includes('backup'))) results.push(await savingWave(browser));
if (!opt.states && (!opt.only || routes.includes('snapshot'))) results.push(await snapPanel(browser));
if (!opt.states && (!opt.only || routes.includes('snapshot'))) results.push(await snapAxis(browser));
if (!opt.states && (!opt.only || routes.includes('snapshot'))) results.push(await snapFiles(browser));
if (!opt.states && (!opt.only || routes.includes('snapshot'))) results.push(await snapPartner(browser));
if (!opt.states && (!opt.only || routes.includes('fanboy'))) results.push(await reportDesk(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await staleJob(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await goneShare(browser));
if (!opt.states && (!opt.only || routes.includes('backup') || routes.includes('restore'))) results.push(await partnerCopy(browser));
if (!opt.states && (!opt.only || routes.includes('backup') || routes.includes('backup/setup'))) results.push(await newAnswers(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await newServerCopies(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await paperPrint(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await keptFilter(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await fillFlow(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await journalFilter(browser));
if (!opt.states && (!opt.only || routes.includes('restore'))) results.push(await usbFiles(browser));
if (!opt.states && (!opt.only || routes.includes('backup/setup'))) results.push(await usbFilesSetup(browser));
if (!opt.states && (!opt.only || routes.includes('watchman') || routes.includes('watchman/setup'))) results.push(await handDialog(browser));
if (!opt.states && (!opt.only || routes.includes('watchman') || routes.includes('watchman/setup'))) results.push(await likeDialog(browser));
if (!opt.states && (!opt.only || routes.includes('hippocrash'))) results.push(await keptDoctor(browser));
if (!opt.states && (!opt.only || routes.includes('hippocrash'))) results.push(await unsetDoctor(browser));
if (!opt.states && (!opt.only || routes.includes('hippocrash'))) results.push(await whyDoctor(browser));
if (!opt.states && (!opt.only || routes.includes('hippocrash'))) results.push(await oldSheet(browser));
if (!opt.states && (!opt.only || routes.includes('hippocrash'))) results.push(await opDoctor(browser));
if (!opt.states && (!opt.only || routes.includes('backup/setup') || routes.includes('restore'))) results.push(await guideLines(browser));
await browser.close();
await harness.close();

// ------------------------------------------------------------------ a forced red (tools/release.sh's retry, tested)
// UC_FORCE_FAIL=<route>: one page of that route (the first in the table's order) gets a failure of its own - how
// tools/release.sh shows its retry of a red page (USO_RELEASE_FLAKY there). Never set in a real run.
const ONLY_OF = { 'new answers': 'backup/setup', 'kept doctor': 'hippocrash', 'unset doctor': 'hippocrash', 'why doctor': 'hippocrash', 'old sheet': 'hippocrash', 'operating table': 'hippocrash', 'guide lines': 'backup/setup', 'cleanup map': 'cleanup/where', 'image origin': 'cleanup/tidy', 'dialog stack': 'jack/setup', 'jack structure': 'jack', 'jack gdb flash': 'jack/setup', 'first start': 'caretaker',
  'USO network card': 'caretaker', 'pair address': 'caretaker', 'partner streams': 'backup', 'partner total': 'backup', 'usb wizard': 'backup/setup', 'busy mark': 'snapshot', 'saving wave': 'snapshot', 'snap panel': 'snapshot', 'snap axis': 'snapshot', 'snap files': 'snapshot', 'snap partner': 'snapshot', 'report desk': 'fanboy' };
// the --only route that runs a result's page again (a route walk, a special check: its desk's route)
const onlyOf = (r) => ONLY_OF[r.route] || (r.route.endsWith(' routes') ? r.route.slice(0, -' routes'.length) : r.route);

// ------------------------------------------------------------------ the table
results.sort((a, b) => routes.indexOf(a.route) - routes.indexOf(b.route) || opt.themes.indexOf(a.theme) - opt.themes.indexOf(b.theme) || b.width - a.width);
if (process.env.UC_FORCE_FAIL) {
  const r = results.find((x) => onlyOf(x) === process.env.UC_FORCE_FAIL.replace(/^#?\/?/, ''));
  if (r) r.fails.push('forced red (UC_FORCE_FAIL - a test of tools/release.sh\'s retry, never a real failure)');
}
const pad = (s, n) => String(s).padEnd(n);
console.log(`${pad('page', 15)}${pad('theme', 7)}${pad('width', 7)}${pad('clicked', 9)}${pad('skipped', 9)}${pad('capped', 8)}result`);
for (const r of results) {
  console.log(`${pad(r.route, 15)}${pad(r.theme, 7)}${pad(r.width, 7)}${pad(r.tested, 9)}${pad(r.skipped, 9)}${pad(r.capped, 8)}${r.fails.length ? `FAIL (${r.fails.length})` : 'ok'}`);
}
const failed = results.filter((r) => r.fails.length);
for (const r of failed) {
  console.log(`\n${r.route} ${r.theme} ${r.width}:`);
  for (const f of r.fails) console.log(`  - ${f}`);
}
// for tools/release.sh: one line a red page - the --only route that runs it again | the page | its theme | its width
if (failed.length) console.log('');
for (const r of failed) console.log(`ui clicks failed: ${onlyOf(r)}|${r.route}|${r.theme}|${r.width}`);
const clicks = results.reduce((s, r) => s + r.tested, 0);
const v2 = results.reduce((s, r) => s + r.sections, 0);
console.log(`\nui clicks: ${results.length} pages, ${clicks} toggles clicked twice${v2 ? `, ${v2} switcher clicks checked (tiles v2)` : ''}, ${failed.length} failed - ${((Date.now() - started) / 1000).toFixed(0)} s`);
process.exit(failed.length ? 1 : 0);
