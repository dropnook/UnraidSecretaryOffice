// The office's page built from the repository's files, served on 127.0.0.1 with a stub API - for the click test
// (tools/ui-clicks.mjs) and anyone who wants to look at a desk in a real browser without a server.
//
// What it serves:
//   /SecretaryOffice                 the page as src/page.php's officeBody() makes it (the config built here the same
//                                    way: every desk of public/desks, all hired, the agent at work)
//   /plugins/unraid-secretary-office/<file>   public/<file> (core.js, office.css, the desks, their lang files)
//   …/api.php?a=strings&lang=xx      the strings as src/desks.php officeStrings() merges them (English filled in)
//   …/api.php?a=state|part           the stub state of tests/ui/states/<desk>[-<part>].json; every look a second newer
//                                    than the last (its `time`), so each one is a new look the desk draws again
//   …/api.php?a=places               no words (the search isn't what this is for)
//   …/api.php?a=agent                the messenger (at work; opts.agent / setAgent() for one away)
//   POST …/api.php                   noted (harness.posts); answered from tests/ui/states/post/<desk>.<action>.json when
//                                    there, else {ok: true} - always with the agent, like the real api.php
// Around the office the page is Unraid's: its colour palette and the theme variables of its black and white themes
// (tests/ui/unraid/: Unraid 7.3's default-color-palette.css, themes/black.css and white.css as they are), its fonts
// (Clear Sans, Bitstream Vera), its rules for bare dl/dt/dd (default-base.css) and its body - so the page, dialogs and menus have Unraid's background and colours.
// The theme: ?theme=black|white in the page's address, else the office's own switch (localStorage office.theme:
// light = white), else black.
// opts.demo serves tests/ui/demo instead of tests/ui/states: invented family data for screenshots (tools/ui-shots.mjs),
// its times moved to now (a state's `time` and every time field beside it keep their distance to it; a canned answer
// in demo/post/ likewise when it has a `time`), the server called FamilienServer and «Report a problem» in the ⋯ menu.
// opts.report: «Report a problem» there without the demo (tools/ui-clicks.mjs reportDesk()).
// opts.alias {name: file}: a desk's (or part's) state from another file of the folder - one desk in several demo states
// (tests/ui/demo/backup-run.json for a run going on, while backup.json is a quiet day).
// opts.states <folder>: a desk's state from that folder instead (a server's real state files, copied - the scenarios'
// tools/scenarios/page.sh; its post/ for canned answers), served as they are; opts.host: the server's name the page shows.
// No PHP, no dependencies: node's own http only. Nothing here touches a server.
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
export const REPO = path.resolve(HERE, '..', '..');
export const DEMO = path.join(HERE, 'demo');

// The demo family's names in English (2026-10-10: the English shots on GitHub showed «Grosseltern», «Familienfotos»):
// ui-shots passes names: DEMO_NAMES_EN for an English shot - every state, canned answer and the host go through it as text
export const DEMO_NAMES_EN = [['Liste von Vater', 'Dad\'s list'], ['Windows-Spiele', 'Windows-Games'], ['FamilienServer', 'FamilyServer'], ['Familienfotos', 'FamilyPhotos'], ['Familienvideos', 'FamilyVideos'],
  ['Familienserien', 'FamilySeries'], ['Familienfilme', 'FamilyMovies'], ['Fotos-Grosseltern', 'Photos-Grandparents'],
  ['Grosseltern', 'Grandparents'], ['Dokumente', 'Documents'], ['Handy-Tochter', 'Phone-Daughter'], ['Tochter', 'Daughter'],
  ['Mutter', 'Mom'], ['Vater', 'Dad'], ['Onkel', 'Uncle'], ['Schule', 'School'], ['daten', 'data'],
  // Mr. Restori's file browser (demo/post/restore.browse.json): a holiday folder of home videos
  ['Sommerferien', 'Summer holidays'], ['Ausflug Bergsee', 'Mountain lake trip'], ['Rohschnitt', 'Rough cut'], ['Sandburg', 'Sandcastle'],
  ['Strand am Abend', 'Beach at dusk'], ['Titelmusik', 'Title music'], ['neuester Schnitt', 'latest cut'], ['Fassung', 'Version'],
  ['vor-dem-umzug', 'before-the-move'],
  // the user's own notes and names on Ms. Snapshotini's snapshots (demo/snapshot-panel.json)
  ['letzter Stand vor der Steuererklärung', 'last state before the tax return'], ['vor dem Update von Paperless', 'before the Paperless update'],
  ['vor-update', 'before-update'], ['vor-umbau', 'before-rebuild'], ['manuell', 'manual'], ['altes-archiv', 'old-archive'], ['vor-win11', 'before-win11'],
  ['umzug', 'move'], ['Windows-Alt', 'Windows-Old'], ['vor dem Update', 'before the update'],
  // the USO network's node names (demo/caretaker-usonet.json) and the servers' local names
  ['familienserver', 'familyserver'], ['grosseltern', 'grandparents'], ['onkel', 'uncle'], ['tochter', 'daughter'],
  // Fanboy's fans and zones (tests/ui/demo/fanboy*.json, tools/fanboy/demo-states.mjs)
  ['Plattenkäfig', 'Disk cage'], ['Gehäuse', 'Case'], ['CPU-Kühler', 'CPU cooler'], ['Deckel hinten', 'Top rear'], ['Vorn unten', 'Front bottom'], ['Deckel', 'Top'], ['Vorn', 'Front']];
export function renamed(v, names) {
  if (!names || !names.length || v == null) return v;
  let t = JSON.stringify(v);
  for (const [a, b] of names) t = t.replace(new RegExp(`(?<![A-Za-zÀ-ÿ])${a}(?![A-Za-zÀ-ÿ])`, 'g'), b);
  return JSON.parse(t);
}
const UNRAID = path.join(HERE, 'unraid');
const PUBLIC = path.join(REPO, 'public');
const BASE = '/plugins/unraid-secretary-office/';
const VERSION = (/const OFFICE_VERSION = '([^']+)'/.exec(fs.readFileSync(path.join(REPO, 'src', 'bootstrap.php'), 'utf8')) || [])[1] || '0.0.0';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.svg': 'image/svg+xml', '.png': 'image/png', '.html': 'text/html', '.woff': 'font/woff' };

const readJson = (file) => { try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch (e) { return null; } };

/** Every desk as src/desks.php officeDesks() lists it (order, then id) */
export function desks() {
  return fs.readdirSync(path.join(PUBLIC, 'desks')).filter((id) => /^[a-z][a-z0-9_-]{0,31}$/.test(id)
    && fs.existsSync(path.join(PUBLIC, 'desks', id, 'desk.js')) && readJson(path.join(PUBLIC, 'desks', id, 'desk.json')))
    .map((id) => {
      const m = readJson(path.join(PUBLIC, 'desks', id, 'desk.json'));
      return { id, order: m.order ?? 100, icon: m.icon ?? '•', refresh_after: m.refresh_after ?? 300, parts: m.parts || {},
        css: fs.existsSync(path.join(PUBLIC, 'desks', id, 'desk.css')), always: !!m.always, training: !!m.training,
        with: typeof m.with === 'string' && m.with !== id ? m.with : (typeof m.needs === 'string' && m.needs !== id ? m.needs : null),
        needs: typeof m.needs === 'string' && m.needs !== id ? m.needs : null };    // as src/desks.php hands it to the page
    })
    .sort((a, b) => a.order - b.order || a.id.localeCompare(b.id));
}

/** The public backup guide's address per language, as src/bootstrap.php has it (the one place for it) */
function guideUrls() {
  const list = /const OFFICE_GUIDE_URLS = \[([^\]]*)\];/.exec(fs.readFileSync(path.join(REPO, 'src', 'bootstrap.php'), 'utf8'));
  return Object.fromEntries([...(list ? list[1] : '').matchAll(/'(\w+)' => '([^']+)'/g)].map((m) => [m[1], m[2]]));
}
function languages() {
  return fs.readdirSync(path.join(PUBLIC, 'lang')).filter((f) => /^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?\.json$/.test(f))
    .map((f) => ({ code: f.replace(/\.json$/, ''), name: ((readJson(path.join(PUBLIC, 'lang', f)) || {})._meta || {}).name || f }))
    .sort((a, b) => a.code.localeCompare(b.code));
}

function strings(code) {
  const layer = (c) => {
    const s = { ...(readJson(path.join(PUBLIC, 'lang', `${c}.json`)) || {}) };
    for (const d of desks()) {
      for (const [k, v] of Object.entries(readJson(path.join(PUBLIC, 'desks', d.id, 'lang', `${c}.json`)) || {})) if (k !== '_meta') s[`${d.id}.${k}`] = v;
    }
    return s;
  };
  const en = layer('en');
  return code === 'en' ? en : { ...en, ...layer(code) };
}

/**
 * Unraid's look around the office: the palette on :root, each theme's variables on :root[data-unraid-theme=<name>]
 * (the files' own `:root {` scoped so both can sit in one page), the fonts as default-fonts.css names them, the body
 * as default-base.css draws it (html 62.5 %, body 1.3rem on the theme's background) with #displaybox's room (1rem).
 */
function unraidCss() {
  const read = (f) => { try { return fs.readFileSync(path.join(UNRAID, f), 'utf8'); } catch (e) { return ''; } };
  const theme = (name) => read(`${name}.css`).replace(/:root\s*\{/, `:root[data-unraid-theme="${name}"] {`);
  const font = (family, weight, style, file) => `@font-face{font-family:${family};font-weight:${weight};font-style:${style};src:url('/webGui/styles/${file}') format('woff')}`;
  return [
    font('clear-sans', 'normal', 'normal', 'clear-sans.woff'), font('clear-sans', 'bold', 'normal', 'clear-sans-bold.woff'),
    font('clear-sans', 'normal', 'italic', 'clear-sans-italic.woff'),
    font('bitstream', 'normal', 'normal', 'bitstream.woff'), font('bitstream', 'bold', 'normal', 'bitstream-bold.woff'),
    read('default-color-palette.css'), theme('black'), theme('white'),
    unraidDl(read('default-base.css')),
    'html{font-family:clear-sans,sans-serif;font-size:62.5%;height:100%}',
    'body{font-size:1.3rem;color:var(--text-color);background-color:var(--background-color);margin:0;padding:1rem 1rem 4rem;'
      + '-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}',
  ].join('\n');
}

/**
 * default-base.css's rules for bare dl, dt and dd as they are (a form grid: labels right of their values from 769 px, the values
 * flex columns, a padding around each list) - every page of Unraid has them, and a list of the office that loses its own rules
 * to them is pulled apart there (found on a real server, 2026-12-14: the USB wizard's «What will be formatted»). Only those
 * blocks: the rest of the file draws Unraid's own page
 */
function unraidDl(css) {
  const out = [];
  let depth = 0, start = 0, head = '';
  for (let i = 0; i < css.length; i++) {
    if (css[i] === '{') { if (depth === 0) { head = css.slice(start, i).replace(/\/\*[\s\S]*?\*\//g, '').trim(); start = i; } depth++; }
    else if (css[i] === '}') {
      depth--;
      if (depth === 0) {
        const body = css.slice(start, i + 1);
        if (/^(dl|dt|dd|dl \+ dl)$/.test(head) || (/^@media \(min-width: 769px\)$/.test(head) && /\bdl\s*\{/.test(body))) out.push(head + body);
        start = i + 1;
      }
    }
  }
  return out.join('\n');
}

/** The fields of a state that hold a time (seconds) - moved with the state's own `time` for the demo */
const TIME_KEYS = new Set(['time', 'queued', 'started', 'finished', 'since', 'listed_at', 'updated', 'at', 'next', 'until', 'seen', 'pulse',
  'current_since', 'silent_since', 'ended', 'last_passed', 'on_watch', 'looked', 'checked', 'sent', 'last', 'first', 'created', 'when', 'run_time',
  'published', 'measured_at', 'cache_at', 'strays_at', 'flash_at', 'ca_at', 'plan_time', 'state_time', 'last_heard', 'last_try',
  'libvirt_time', 'mtime', 'abort_asked', 'from', 'to', 'ts', 'date', 'modified', 'expires', 'ack', 'noted', 'told', 'local', 'kopia',
  'kopia_played', 'good', 'paired', 'status_time', 'deadline', 'dump_time', 'newest', 'oldest', 'birth', 'start', 'end', 'stamp',
  'smart', 'due', 'collecting', 'silent_until', 'gone', 'images_gone', 't']);
function moveTimes(v, delta) {
  if (Array.isArray(v)) return v.map((x) => moveTimes(x, delta));
  if (!v || typeof v !== 'object') return v;
  const out = {};
  // a time is seconds between 2020 and 2039 (a byte count under such a key - upload.sent - stays clear of that by the demo's choice)
  for (const [k, x] of Object.entries(v)) out[k] = TIME_KEYS.has(k) && typeof x === 'number' && x > 1.58e9 && x < 2.2e9 ? x + delta : moveTimes(x, delta);
  // «on the 1st at 14:00» stays that, however far the demo is moved: the next one is reckoned anew
  const at = /^(\d+) (\d+) (\d+) \* \*$/.exec(out.enabled && out.next && out.custom ? out.custom : '');
  if (at) {
    const d = new Date(out.next * 1000);
    d.setDate(1);
    const on = (m) => Math.floor(new Date(d.getFullYear(), m, Number(at[3]), Number(at[2]), Number(at[1])).getTime() / 1000);
    out.next = on(d.getMonth()) > Date.now() / 1000 ? on(d.getMonth()) : on(d.getMonth() + 1);
  }
  return out;
}

const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

/**
 * Start the harness. opts: port (0 = any free one), statesDir or states (default tests/ui/states), host (the server's
 * name, default Tower), demo (true: tests/ui/demo, its
 * times moved to now), ahead (ms: its clock so far ahead of this Mac's - for a check that needs an hour of the day; the page's own then, too), later (ms: the shown desk's look comes stale and the new one that many ms later - off by default).
 * alias: {name: file} (see above). agent: the messenger away (see agent()). Returns { url, posts, close(), setPost(action, fn), setState(desk, state | ({fresh}) => state),
 * setAgent(agent) }.
 */
export async function startHarness(opts = {}) {
  const statesDir = opts.states || opts.statesDir || (opts.demo ? DEMO : path.join(HERE, 'states'));
  const list = desks();
  const stamp = Math.floor((Date.now() + (opts.ahead || 0)) / 1000);
  const host = renamed(opts.host || (opts.demo ? 'FamilienServer' : 'Tower'), opts.names);
  const alias = opts.alias || {};
  // opts.agent / setAgent(a): the messenger as the page hears of him — away without his data folder (a fresh server's
  // welcome, tools/ui-clicks.mjs firstHome()); null: at work
  let agentAs = opts.agent || null;
  const agent = () => (agentAs ? JSON.parse(JSON.stringify(agentAs))
    : { running: true, version: VERSION, pid: 4242, started: stamp, host, desks: list.map((d) => d.id), pulse: Math.floor((Date.now() + (opts.ahead || 0)) / 1000) });
  const config = () => ({
    version: VERSION, host,
    desks: list.map((d) => ({ ...d, hired: true, avatar: fs.existsSync(path.join(PUBLIC, 'desks', d.id, 'avatar.svg')) ? `${BASE}desks/${d.id}/avatar.svg?v=${stamp}` : null })),
    staff_order: list.map((d) => d.id), languages: languages(), stamp,
    tip_url: '', support_url: '', sponsor_url: '', report: opts.report ?? !!opts.demo, report_images: ['png', 'jpeg'], issues_url: '', forum_url: '', guide_urls: guideUrls(),
    supporter: null, base: BASE, reception_icon: `${BASE}assets/reception.svg?v=${stamp}`, agent: agent(),
    theme_switch: true, size_switch: true, csrf: 'harness', array: 'Started', menu_name: 'USO', menu_default: 'USO', menu_word: 'Sekretariat',
    menu_max: 15, menu_page: 'SecretaryOffice', menu_place: 'tasks', unraid_lang: '', unraid_words: {}, lang_seen: null,
  });
  const overrides = new Map();
  const looks = new Map();          // desk[/part] -> how often asked: each look a second newer
  const posts = [];
  // an override may be a function of the look: ({fresh}) => state - fresh when the page asked for a new look (fresh or
  // wait), so a test can serve a kept state that is behind and a new look that isn't (the Consultant after a formatting)
  const stateOf = (name, how = {}) => {
    if (overrides.has(name)) { const o = overrides.get(name); return typeof o === 'function' ? o(how) : o; }
    const s = readJson(path.join(statesDir, `${alias[name] || name}.json`));
    // the demo's times as if looked at just now (the relative words - «2 days ago», «running for 6 min» - stay as written)
    return renamed(opts.demo && s && typeof s.time === 'number' ? moveTimes(s, stamp - 5 - s.time) : s, opts.names);
  };

  function page() {
    const css = [`assets/office.css`, `assets/theme-switch.css`, `assets/size-switch.css`, ...list.filter((d) => d.css).map((d) => `desks/${d.id}/desk.css`)];
    const js = [`assets/core.js`, `assets/theme-switch.js`, `assets/size-switch.js`, ...list.map((d) => `desks/${d.id}/desk.js`)];
    const json = JSON.stringify(config()).replace(/</g, '\\u003c').replace(/&/g, '\\u0026');
    return `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Secretary Office (harness)</title>
<script>(function(){var t=(/[?&]theme=(black|white)(?:&|$)/.exec(location.search)||[])[1];if(!t){try{t=localStorage.getItem('office.theme')==='light'?'white':'black'}catch(e){t='black'}}document.documentElement.setAttribute('data-unraid-theme',t)})()</script>
<style>
${unraidCss()}
</style>
${css.map((f) => `<link rel="stylesheet" href="${esc(BASE + f)}?v=${stamp}">`).join('\n')}
</head><body>
<div class="sso in-unraid" id="sso">
<script>(function(){try{var t=localStorage.getItem('office.theme');if(t==='dark'||t==='light'){document.getElementById('sso').setAttribute('data-theme',t)}}catch(e){}})()</script>
<script>(function(){try{var s=localStorage.getItem('office.size');if(s==='medium'||s==='large'){document.getElementById('sso').setAttribute('data-size',s)}}catch(e){}})()</script>
<header class="topbar">
  <nav class="desk-tabs" id="sso-tabs" aria-label="Desks"></nav>
  <div class="topbar-right">
    <button class="agent-state" id="sso-state" type="button"><span class="agent-label" id="sso-state-label"></span><span class="dot" id="sso-dot"></span></button>
    <button class="more" id="sso-more" type="button" aria-label="More">⋯</button>
  </div>
</header>
<p class="notice" id="sso-notice" hidden></p>
<main class="page" id="sso-desk"></main>
<footer class="footer" id="sso-footer"></footer>
<div class="menu" id="sso-menu" hidden></div>
<div class="dialog-backdrop" id="sso-dialog-backdrop" hidden>
  <div class="dialog" id="sso-dialog" role="dialog" aria-modal="true" aria-labelledby="sso-dialog-title">
    <h3 id="sso-dialog-title"></h3>
    <div class="dialog-body" id="sso-dialog-body"></div>
    <div class="dialog-foot" id="sso-dialog-foot"></div>
  </div>
</div>
<div class="toasts" id="sso-toasts" aria-live="polite"></div>
</div>
<script id="sso-config" type="application/json">${json}</script>
${js.map((f) => `<script src="${esc(BASE + f)}?v=${stamp}"></script>`).join('\n')}
</body></html>`;
  }

  function answer(res, status, body, type = 'application/json') {
    res.writeHead(status, { 'Content-Type': `${type}; charset=utf-8`, 'Cache-Control': 'no-store' });
    res.end(typeof body === 'string' ? body : JSON.stringify(body));
  }

  function look(q) {
    const desk = q.get('desk') || '';
    const part = q.a === 'part' ? (q.get('part') || '') : '';
    const d = list.find((x) => x.id === desk);
    if (!d) return { ok: false, error: { key: 'unknown_desk', params: { desk } } };
    let share = q.get('share') || '';       // a part kept per share (src/api.php apiPartOfShare()): <desk>-<part>-<share>.json
    for (const [a, b] of opts.names || []) if (share === b) share = a;      // the page asks by the name it was shown, the file has the family's
    const name = part ? `${desk}-${part}${share ? '-' + share : ''}` : desk;
    const s = stateOf(name, { fresh: !!(q.get('fresh') || q.get('wait')) });
    const n = (looks.get(name) || 0) + 1;
    looks.set(name, n);
    let data = s;
    if (s && typeof s === 'object' && !Array.isArray(s)) data = { ...s, time: (typeof s.time === 'number' ? s.time : stamp) + n };
    const after = part ? ((d.parts[part] || {}).refresh_after ?? 600) : d.refresh_after;
    // opts.later (ms): the shown desk's look is stale, the agent looks again - the page asks once more (wait=1) and
    // draws that new look once the user is calm (core.js followLook()), like a real state older than refresh_after
    const later = !!(opts.later && !q.get('stored') && !q.get('wait') && !q.get('fresh'));
    // opts.laterAge (s): that stale state's age (default just past refresh_after)
    const r = { ok: true, agent: agent(), age: data ? (later ? opts.laterAge ?? after + 5 : 5) : null, stale: !data || later, refreshing: later, refresh_after: after };
    r[part ? 'part' : 'state'] = data ?? null;
    return r;
  }

  const handlers = new Map();
  const server = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    const p = decodeURIComponent(u.pathname);
    if (p === '/' || p === '/SecretaryOffice') return answer(res, 200, page(), 'text/html');
    if (p === '/favicon.ico') { res.writeHead(204); return res.end(); }
    if (p === BASE + 'api.php') {
      if (req.method === 'POST') {
        let body = '';
        req.on('data', (c) => { body += c; });
        req.on('end', () => {
          let j = {};
          try { j = JSON.parse(body); } catch (e) { /* noted as it is */ }
          const action = String(j.a || '');
          posts.push({ action, data: j, at: Date.now() });
          // setPost(action, fn): that action answered by fn(request) — one test's steps (look, do) each their own answer
          let canned = handlers.has(action) ? handlers.get(action)(j)
            : /^[a-z][a-z0-9_-]*\.[a-z][a-z0-9_]*$/.test(action) ? readJson(path.join(statesDir, 'post', `${alias[action] || action}.json`)) : null;
          if (opts.demo && canned && typeof canned.time === 'number') canned = moveTimes(canned, stamp - 5 - canned.time);
          canned = renamed(canned, opts.names);
          answer(res, 200, { ok: true, ...(canned || {}), agent: agent() });
        });
        return undefined;
      }
      const q = u.searchParams;
      q.a = q.get('a');
      if (q.a === 'strings') {
        const code = languages().some((l) => l.code === q.get('lang')) ? q.get('lang') : 'en';
        return answer(res, 200, { ok: true, lang: code, strings: strings(code) });
      }
      if (q.a === 'state' || q.a === 'part') {
        const r = look(q);
        if (opts.later && q.get('wait')) { setTimeout(() => answer(res, 200, r), opts.later); return undefined; }
        return answer(res, 200, r);
      }
      if (q.a === 'places') return answer(res, 200, q.get('part') === 'text' ? { ok: true, lang: 'en', texts: {} } : { ok: true, langs: languages().map((l) => l.code), words: {} });
      if (q.a === 'agent') return answer(res, 200, { ok: true, agent: agent() });
      if (q.a === 'log') return answer(res, 200, { ok: true, lines: [] });
      return answer(res, 404, { ok: false, error: { key: 'bad_request' } });
    }
    if (p.startsWith(BASE)) {
      const file = path.normalize(path.join(PUBLIC, p.slice(BASE.length)));
      if (!file.startsWith(PUBLIC + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return answer(res, 404, 'not found', 'text/plain');
      res.writeHead(200, { 'Content-Type': TYPES[path.extname(file)] || 'application/octet-stream', 'Cache-Control': 'no-store' });
      return fs.createReadStream(file).pipe(res);
    }
    // Unraid's fonts (tests/ui/unraid/)
    const font = /^\/webGui\/styles\/([a-z-]+\.woff)$/.exec(p);
    if (font && fs.existsSync(path.join(UNRAID, font[1]))) {
      res.writeHead(200, { 'Content-Type': 'font/woff', 'Cache-Control': 'no-store' });
      return fs.createReadStream(path.join(UNRAID, font[1])).pipe(res);
    }
    // pictures of Unraid's and other plugins' a state names (icons): a blank one, never a 404 in the console
    if (/^\/(plugins|webGui|state)\/.*\.(png|jpe?g|svg|gif|ico)$/i.test(p)) {
      res.writeHead(200, { 'Content-Type': 'image/svg+xml', 'Cache-Control': 'no-store' });
      return res.end('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
    }
    return answer(res, 404, 'not found', 'text/plain');
  });
  await new Promise((ok) => server.listen(opts.port || 0, '127.0.0.1', ok));
  const url = `http://127.0.0.1:${server.address().port}/SecretaryOffice`;
  return {
    url, posts, desks: list,
    setState(name, s) { if (s === undefined) overrides.delete(name); else overrides.set(name, s); },
    setAgent(a) { agentAs = a || null; },
    setPost(action, fn) { if (fn) handlers.set(action, fn); else handlers.delete(action); },
    close: () => new Promise((ok) => server.close(ok)),
  };
}

// run on its own: `node tests/ui/harness.mjs [port] [--demo]` serves until Ctrl-C (to look at a desk by hand in a browser
// of your own; --demo: the invented family data of tests/ui/demo)
if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const demo = process.argv.includes('--demo');
  const port = Number(process.argv.slice(2).find((a) => /^\d+$/.test(a))) || 8099;
  startHarness({ port, demo }).then((h) => console.log(`harness: ${h.url}${demo ? '#/jack' : '#/advisor'}  (?theme=white for Unraid's white theme)`));
}
