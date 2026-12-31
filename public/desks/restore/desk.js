/* Mr. Restori — brings back what is gone, from what Mr. Backupsy's engine keeps:
   the packages per app and VM in the backup place (and earlier nights' packages in
   that share's snapshots), the local snapshots of their folders, and Kopia.
   Organised by app and VM: what can come back from where, with dates — and he brings it back
   himself: every restore is shown as a preview first (what happens, what goes aside where, how
   long what stops), confirmed, then runs as a job whose journal this page follows; «Put back»
   undoes it. The agent part lives in agent/desks/restore.php. */
(() => {
'use strict';

const ID = 'restore';
const T = Office.scope(ID);
const { el, fmt } = Office;
const SECTIONS = ['apps', 'vms', 'shares', 'dbs', 'flash', 'kopia', 'usb', 'journal', 'move', 'drill'];
const ICONS = { apps: '📦', vms: '🖥️', shares: '📁', dbs: '🗄️', flash: '💾', kopia: '☁️', usb: '🔌', journal: '📓', move: '🚚', drill: '🧪', partner: '🏢', kept: '🗂️' };
const SELF = (typeof document !== 'undefined' && document.currentScript && document.currentScript.src) || '';     // drill.js lies next to this file
const HOLDERS = ['backup', 'check', 'dryrun', 'setup', 'restore', 'other'];
const JOB_POLL = 2000;
const FB_PAGE = 200;                          // the file browser's page (agent: RS_BROWSE_PAGE) and the names read of a folder (RS_BROWSE_READ)
const FB_READ = 20000;
const TPL = '/boot/config/plugins/dockerMan/templates-user';

let state = null;
let view = null;
const expanded = new Set();                   // rows unfolded on this page
const versions = new Map();                   // "app:<id>" -> {loading, list, error}
const kopiaVersions = new Map();              // "app:<id>" -> {loading, list, error}: what Kopia keeps of its package (1.72)
let shown = [];                               // the rows of the section being drawn, for its "Unfold all"
let job = null;                               // the restore going on (or the last one): data/restore-job.json
let jobTimer = null;
const journals = new Map();                   // id -> {loading, journal, log, error} — a journal unfolded on the page
const journalShown = new Map();               // id -> {box, fill, fail}: the journal's box drawn last (the page re-renders while one loads)
let looking = false;                          // a look of his is on its way (the agent asked again)
let firstTimer = null;                        // never set up here: the open page asks for his newest look (watchFirst())
const FIRST_POLL = 10000;
let agentWas = null;                          // the agent running when the page was drawn last
// the bars over the lists — Apps, VMs, Databases, one each (core.js Office.filterBar, built once; with nothing chosen all
// three lists stand on the page): its words (name, the chips, partners) and «only what's missing» — never kept, a new
// visit starts with the whole list
const listBars = new Map();

// ------------------------------------------------------------------ loading
/** His state: as kept at once, a new look following on his page (core.js Office.loadState()); fresh waits for a new look */
async function load(fresh) {
  if (fresh) journals.forEach((v, id) => { if (v.error) journals.delete(id); });   // a journal that failed to load is asked again
  return Office.loadState(ID, { fresh }, took);
}
function took(j) {
  if (j.ok && j.state) state = j.state;
  looking = !!j.refreshing;          // the agent looks again: he says so instead of «found nothing» from the last look
  if (view) render();
  watchFirst();
  if (state && state.running && !jobTimer) pollJob();
}

/**
 * Mr. Backupsy never set up here (a new server): no settings and no run of his. Then a missing package means «not found»,
 * never «they come with the first backup»: that one could overwrite what is still to come back (agent: backupEverSet())
 */
const neverSet = () => engine().settings === false && ['settings', 'packages'].includes((state.place || {}).from || 'settings');

/**
 * Backup disks plugged in that he doesn't read yet (2026-12-16: one stood there, and the page said «no packages, start at
 * Onto a new server»): not looked at (`plugged`, their labels from the device links, nothing mounted for it), or looked at
 * and not connected. This server's own former disk only where Mr. Backupsy was never set up
 */
function newDisks() {
  const tg = targets();
  const found = (tg.found || []).filter((f) => f.id && f.label && (['other_server', 'unknown'].includes(f.whose) || (f.whose === 'mine' && neverSet())));
  return { labels: [...(tg.plugged || []), ...found.map((f) => f.label)], look: (tg.plugged || []).length > 0 };
}

/** The disks of other servers connected for restore - his first word as long as Mr. Backupsy was never set up here */
const connectedDisks = () => (neverSet() ? targets().rows.filter((x) => !x.own) : []);

/** «The backup disk of Tower is connected: 5 shares, 2 apps, 1 VM.» - what its list says; a disk read with Kopia has no list here */
function connectedText(x) {
  const k = (x.list && x.list.kinds) || {};
  const what = [['share', 'shares'], ['app', 'apps'], ['vm', 'vms']].filter(([one]) => k[one]).map(([one, many]) => T(`count.${many}`, { n: k[one] }));
  return T(what.length ? 'notice.usb_connected' : 'notice.usb_connected_only', { server: x.server || '?', what: what.join(', ') });
}

/** «Look for backup disks»: each with the office's label mounted read-only for a moment (agent: rstLook()) */
async function lookForDisks() {
  const j = await Office.api.post(`${ID}.targets_look`, {});
  if (!j.ok) Office.toast(Office.errorText(j.error, ID), true);
  else Office.toast(T('tg.looked', { n: j.found }));
  await load(true);
}

/** «Look again now», beside the sentence that nothing is here */
function lookAgain() {
  const b = button(T('look_now'), 'small', async () => {
    b.disabled = true;
    looking = true;
    render();
    await load(true);
  });
  b.disabled = !Office.agent.running || looking;
  return b;
}

/** Never set up here: the agent looks for packages on its own (rsFirstTick()), the open page takes each new look of his */
function watchFirst() {
  clearTimeout(firstTimer);
  firstTimer = null;
  if (!view || !state || !neverSet()) return;
  firstTimer = setTimeout(async () => {
    if (document.hidden || looking) { watchFirst(); return; }
    await Office.loadState(ID, { stored: true }, (j) => {
      if (view && j.ok && j.state && j.state.time !== state.time) Office.keepInPlace(null, () => took(j));
    });
    watchFirst();
  }, FIRST_POLL);
}

/** While a restore runs: its notice, the tiles and the sections anew — the page stays where it is (a fold opened to read
    keeps the sections as they are, unless the journal is the one shown) */
function refreshLive() {
  if (!view || !view.notes || !state) { if (view) render(); return; }
  view.notes.innerHTML = '';
  notices().forEach((n) => view.notes.appendChild(n));
  placeRunCard();
  const keep = sw.body.querySelectorAll('details[open]').length;
  if (sw.active() === 'journal' || !keep) sw.render();
}

/** Follows a restore while it runs: its journal straight from disk every two seconds (api part "job") */
let jobFails = 0;
let chained = null;            // a restore that opens the next step when it is done: {job, kind, id of the app or VM}
async function pollJob() {
  clearTimeout(jobTimer);
  jobTimer = null;
  const j = await Office.api.get({ a: 'part', desk: ID, part: 'job' });
  jobFails = j.ok ? 0 : jobFails + 1;          // a blip: the poll goes on, slower (Office.pollDelay)
  const was = job && job.result;
  const sig = (x) => (x ? JSON.stringify([x.id, x.result, (x.steps || []).map((s) => [s.state, s.progress || null])]) : '');
  const before = sig(job);
  if (j.ok && j.part) job = j.part;
  const live = job && ['queued', 'running'].includes(job.result);
  if (view) {
    if (sig(job) !== before && (live || was !== (job && job.result))) {
      journals.delete(job && job.id);
      refreshLive();
    } else if (live) placeRunCard();         // its time left and «since» move on
    if (live) jobTimer = setTimeout(pollJob, Office.pollDelay(JOB_POLL, jobFails));
    else if (was && ['queued', 'running'].includes(was)) {
      Office.toast(T('job.done.' + (job.result === 'ok' ? 'ok' : job.result === 'warnings' ? 'warnings' : 'failed'), { what: job.what }), job.result !== 'ok');
      versions.clear();            // a package Kopia brought back is an earlier version now
      await load(true);
      // a pull started for an app or VM (gap 8): its folders' restore on what came back
      const c = chained && job && chained.job === job.id ? chained : null;
      if (c) {
        chained = null;
        const r = (state.restores || []).find((x) => x.id === c.job);
        if (r && ['ok', 'warnings'].includes(r.result)) placesFor(r, c.kind, c.id);
      }
    }
  }
}

// ------------------------------------------------------------------ helpers
function chip(text, cls, title) {
  const c = el('span', 'chip' + (cls ? ' ' + cls : ''), text);
  if (title) c.title = title;
  return c;
}

function button(text, kind, act) {
  const b = el('button', 'btn' + (kind ? ' ' + kind : ''), text);
  b.type = 'button';
  b.onclick = act;
  return b;
}

function sectionBox(title, sub, ...extra) {
  const s = el('section', 'section');
  s.appendChild(Office.sectionHead(title, sub, ...extra));
  return s;
}

/** Marks an element whose text is a command: on paper it stands in lines the shell takes (core.js Office.paperCommands) */
const asCommand = (n) => { n.dataset.cmd = '1'; return n; };
/** A block of commands with a copy button */
function codeBlock(text) {
  const wrap = el('div', 'rs-code');
  wrap.appendChild(asCommand(el('pre', 'code', text)));
  wrap.appendChild(button(Office.t('common.copy'), 'small plain', () => Office.copy(text)));
  return wrap;
}

/** A path you can copy with a click (it doesn't fold the row it sits in) */
function copyCode(text) {
  const c = el('code', 'rs-copy', text);
  c.title = Office.t('common.copy');
  c.dataset.own = '1';
  c.onclick = () => Office.copy(text);
  return c;
}

/**
 * A path inside a ZFS snapshot as «/mnt/cache/Fotos@<name>/…»: said, never as the .zfs/snapshot path — whoever opens that
 * one makes ZFS mount the snapshot by itself (restore-mounts.php); he reads it under a mount of his own
 */
const snapAt = (text) => String(text).replace(/\/\.zfs\/snapshot\//g, '@');
const inZfs = (path) => snapAt(path) !== String(path);
const pathCode = (path) => (inZfs(path) ? el('code', '', snapAt(path)) : copyCode(path));

/** A numbered step of a guide: title, text, commands to copy */
function rstep(title, text, cmd) {
  const s = el('div', 'rs-step');
  s.appendChild(el('div', 'rs-step-title', title));
  if (text) s.appendChild(el('div', 'role', text));
  if (cmd) s.appendChild(codeBlock(cmd));
  return s;
}

/**
 * A folded part the user opened or closed stays so: his page is drawn anew with every new look (the minute's poll too)
 * and when a tile shows its section again — kept per key for this page's life (closed until touched)
 */
const folds = new Map();
function keepFold(det, key, open = false) {
  det.open = folds.has(key) ? folds.get(key) : open;
  let shown = det.open;
  det.addEventListener('toggle', () => {
    if (det.open === shown) return;          // the page setting it (toggle comes later, for the open it was built with)
    shown = det.open;
    folds.set(key, det.open);
  });
  return det;
}

/** A folded part of a detail: a summary to click, the rest under it (key: what keeps it open or closed) */
function fold(key, title, ...kids) {
  const d = keepFold(el('details', 'rs-how'), key);
  d.appendChild(el('summary', '', title));
  kids.filter(Boolean).forEach((k) => d.appendChild(k));
  return d;
}

/** A block inside a row's details: a small title, then what comes back from there */
function block(title, sub) {
  const b = el('div', 'rs-block');
  b.appendChild(el('div', 'rs-block-title', title));
  if (sub) b.appendChild(el('div', 'role', sub));
  return b;
}

function dl(items) {
  const d = el('dl', 'kv');
  items.filter(Boolean).forEach(([term, ...parts]) => {
    d.appendChild(el('dt', '', term));
    const dd = el('dd');
    parts.filter((p) => p !== null && p !== undefined && p !== '').forEach((p) => dd.append(p));
    d.appendChild(dd);
  });
  return d;
}

const q = (s) => `'${String(s).replace(/'/g, "'\\''")}'`;
const date = (t) => (t ? fmt.date(t) : '?');

/** Names as the language lists them: "a", "a and b", "a, b and c" (the browser's Intl, commas where it has none) */
function andList(names) {
  try { return new Intl.ListFormat(Office.locale, { style: 'long', type: 'conjunction' }).format(names); } catch (e) { return names.join(', '); }
}
const apps = () => (state && state.apps) || [];
const partners = () => (state && state.partners) || [];
const partnerOf = (id) => partners().find((p) => p.id === id) || null;
const kept = () => (state && state.kept) || [];            // what this office keeps of partners («Kept for <partner>»)
const keptOf = (id) => kept().find((p) => p.id === id) || null;
const vms = () => (state && state.vms) || [];
const sharesBack = () => (state && state.shares_back) || [];   // every share that can come back (1.72, his «Shares» tile)
const engine = () => (state && state.engine) || {};
const kopia = () => (state && state.kopia) || {};
// the Container Path Kopia names its sources after: the real one (the engine's last compare, or the container's
// mapping of mount_root) - /uso only as an example while it isn't known
const KOPIA_ROOT_EXAMPLE = '/uso';
const kopiaRoot = () => kopia().root || KOPIA_ROOT_EXAMPLE;
const kopiaRootNote = () => (kopia().root ? null : el('p', 'role', T('kg.root_example', { root: KOPIA_ROOT_EXAMPLE, path: engine().mount_root || '' })));
const snapshotLink = (text) => Object.assign(el('a', '', text), { href: '#/snapshot' });

/**
 * All local snapshots of a set of folders: how many, the newest — and the parts (pools, disks) of a split share where
 * the folders are but no snapshot holds them (R10: never a green «7 local snapshots» while one part has none)
 */
function snapSummary(folders) {
  const all = folders.flatMap((f) => f.places || []);
  const n = all.reduce((s, p) => s + (p.count || 0), 0);
  const newest = Math.max(0, ...folders.map((f) => f.newest || 0));
  const asleep = folders.some((f) => f.asleep);
  const bare = [...new Set(all.filter((p) => p.exists && !p.asleep && !p.count).map((p) => p.base))];
  return { n, newest, asleep, bare };
}

/** The newest Kopia copy among the sources of an app or VM */
function kopiaNewest(sources) {
  return Math.max(0, ...(sources || []).map((s) => s.last || 0));
}

function snapsChip(folders) {
  if (!folders.length) return null;
  const s = snapSummary(folders);
  if (s.asleep && !s.n) return chip(T('chip.snaps_asleep'), 'quiet', T('chip.snaps_asleep_hint'));
  if (s.n && s.bare.length) {
    return chip(T('chip.snaps_part', { n: s.n, when: fmt.relative(s.newest), bases: s.bare.join(', ') }), 'warn', T('chip.snaps_part_hint', { bases: s.bare.join(', ') }));
  }
  return s.n ? chip(T('chip.snaps', { n: s.n, when: fmt.relative(s.newest) }), 'ok', T('chip.snaps_hint'))
    : chip(T('chip.no_snaps'), 'warn', T('chip.no_snaps_hint'));
}

/** When Kopia last copied it: the sources that hold that part (covers: all — its own source —, data, package) */
function kopiaChip(sources, covers) {
  const list = (sources || []).filter((s) => covers.includes(s.covers || 'data'));
  if (!kopia().enabled || !list.length) return null;
  const t = kopiaNewest(list);
  // its own source holds all its folders, some of them, or only its package (2026-12-09): said as it is
  const some = list.find((s) => s.covers === 'some');
  const hint = T('chip.kopia_hint_' + (list.some((s) => s.covers === 'all') ? 'all' : some ? 'some' : covers[0] === 'package' ? (list.some((s) => s.own) ? 'own_package' : 'package') : 'data'),
    { source: list.map((s) => `${kopiaRoot()}/${s.source}`).join(', '), list: some ? ownHolds(some) : '' });
  return t ? chip(T('chip.kopia', { when: fmt.relative(t) }), 'ok', hint) : chip(T('chip.kopia_never'), 'warn', T('chip.kopia_never_hint') + ' ' + hint);
}

/** The folders an own source holds of its app or VM (covers «some»: the engine's folder lines that hold one of its folders) */
const ownHolds = (s) => (Array.isArray(s.holds) ? s.holds : []).join(', ');

/** Chips about one thing, with a small label in front: "Package: …", "Data: …" */
function chipGroup(label, chips) {
  const list = chips.filter(Boolean);
  if (!list.length) return null;
  const g = el('span', 'rs-chipgroup');
  g.appendChild(el('span', 'rs-chiplabel', label));
  list.forEach((c) => g.appendChild(c));
  return g;
}

/** The restore going on now: the job file while it says so, else what the agent saw */
function runningJob() {
  if (job && ['queued', 'running'].includes(job.result)) {
    const at = (job.steps || []).filter((x) => ['running', 'ok', 'warning', 'failed'].includes(x.state)).length;
    return { id: job.id, kind: job.kind, what: job.what, step: at, steps: (job.steps || []).length };
  }
  // the agent's last word — stale while it is away (an array stop, a restart): a restore outlives it (atd), so its own
  // file decides. The file naming the same job and saying it is over: nothing runs (W4-2, 2026-10-30)
  const running = state && state.running ? state.running : null;
  if (running && job && job.id === running.id) return null;
  return running;
}

/**
 * A job that went silent (the agent's word: running.stale, its look at most 5 min old): the minutes without a sign of
 * life for the page's sentence, else null. The job file the page polls knows first when it woke: a newer sign of life there
 * (its heartbeat less `quiet`, how long the child it waits for had not moved — the job itself beats on meanwhile; a minute
 * apart, as the two come in whole seconds from two writes) ends the sentence at once. The rule itself (OFFICE_JOB_STALE, the
 * process still there) is the agent's alone.
 */
function silentMinutes(run, j, now) {
  if (!run || !run.stale || !Number(run.heartbeat)) return null;
  if (j && j.id === run.id && Number(j.heartbeat) - (Number(j.quiet) || 0) > Number(run.heartbeat) + 60) return null;
  return Math.max(1, Math.floor((now - Number(run.heartbeat)) / 60));
}
/** The restore going on, silent: its minutes (the agent's list is the one that knows; the wave stays, nothing becomes a button) */
const restoreSilent = (now) => silentMinutes(state && state.running, job, now === undefined ? Date.now() / 1000 : now);

/** Who holds the engine's lock, unless it is a restore of his own */
function otherHolder() {
  const h = engine().holder;
  if (!h || runningJob()) return null;
  if (h.holder === 'restore' && h.mode === 'drill') return 'drill';      // my own drill, on copies
  return HOLDERS.includes(h.holder) ? h.holder : 'other';
}

/** May he start a restore now? (the agent checks again) */
const canRestore = () => !!(Office.agent.running && state && !runningJob() && !otherHolder());

/**
 * Why no restore may start now ('' = it may): a restore going on, the agent away (then who held the lock at his last look is
 * no longer known), who holds the engine's lock
 */
const restoreWhyNot = () => (canRestore() ? '' : runningJob() ? T('rd.wait_restore') : !Office.agent.running ? Office.t('agent.away')
  : otherHolder() ? T('notice.busy_' + otherHolder()) : '');

/** How often a dialog whose button waits asks for his kept look (heldAnew()) */
const HELD_ASK = 4000;

/**
 * His kept look, as kept (never a look): taken when it is newer; marked `outdated` or older than refresh_after (`stale`) → his look
 * taken anew (the wait of a «Look again», at most every 10 s). A failure says nothing: the reason beside the button stays as it was
 */
let heldFreshAt = 0;
async function heldAnew() {
  const j = await Office.loadState(ID, { stored: true }, (k) => {
    if (!(k.ok && k.state && state && k.state.time !== state.time)) return;
    if (view) Office.keepInPlace(null, () => took(k)); else took(k);
  });
  if (j && j.ok && j.state && j.stale && Date.now() - heldFreshAt >= 10000) { heldFreshAt = Date.now(); await load(true); }
}

/** A small button that opens a restore's preview */
function restoreButton(text, req, title, how) {
  const b = button(text, 'small', () => restoreDialog(req, title || text, how));
  b.dataset.own = '1';
  b.disabled = !canRestore();
  if (b.disabled) b.title = restoreWhyNot();
  return b;
}

/** The folder whose protection is the weakest among the folders of an app or VM, as on every desk (its note says why) */
function weakestFolder(folders) {
  const order = ['none', 'local', 'usb', 'offsite'];
  // among equals one whose note says why it is less than set
  const why = (n) => (n && ((n.why || []).length || (n.missed || []).length || (n.lacks || []).length) ? 0 : 1);
  return folders.filter((f) => f.protection).sort((a, b) => order.indexOf(a.protection) - order.indexOf(b.protection)
    || why(a.protection_note) - why(b.protection_note))[0] || null;
}
/** A folder's protection label: the level and why it is less than set — the partners are the row's own «at» labels */
// the partners stay in the word: «only local» beside «at <partner>» would contradict it (the at-partner chip is the way there)
const protChip = (f) => (f ? Office.backupChip(f.protection, f.protection_note) : null);

// ------------------------------------------------------------------ bubble
// greet.2 «Which state do you want? I'll bring it back as it was.» only with packages to bring back (2026-10-18: a bubble
// is true right now — never on a server without a backup yet)
const greetOk = (key) => key !== 'greet.2' || apps().length + vms().length > 0;

function bubbleText() {
  if (!state) return T('bubble.loading');
  const e = engine();
  if (!e.found) return T('bubble.no_engine');
  if (state.place.asleep && !apps().length) return T('bubble.asleep');
  const run = runningJob();
  if (run) {
    const silent = restoreSilent();
    return T('bubble.restoring', { what: run.what, n: run.step, total: run.steps }) + (silent === null ? '' : ' ' + T('rc.stale', { n: silent }));
  }
  // a receiver keeps partners' copies without packages of its own (1.60.1): said as it is, not «they come with the first backup»
  const held = kept().reduce((n, p) => n + (p.units || []).filter((u) => (u.n || 0) > 0).length, 0);
  const tp = !state.place.found && ticketPartner();       // a new server with a ticket: the packages come with the partner's copy (gap 10)
  if (!held && !tp && neverSet() && !state.place.found) {
    const fresh = newDisks().labels;
    if (fresh.length) return `${T('notice.usb_new', { n: fresh.length, label: andList(fresh) })} ${T('bubble.usb_new')}`;
    if (connectedDisks().length) return connectedText(connectedDisks()[0]);
    return looking ? T('bubble.looking') : `${T((state.unseen || []).length ? 'bubble.nothing_awake' : 'bubble.nothing_here')} ${T('bubble.old_gone')}`;
  }
  if (!apps().length && !vms().length) return held ? T('bubble.kept_only', { n: held }) : tp ? T('bubble.no_packages_ticket', { name: tp.name }) : T('bubble.no_packages');
  const out = [T('bubble.ready', { apps: T('count.apps', { n: apps().length }), vms: T('count.vms', { n: vms().length }), when: date(state.run_time) })];
  if (otherHolder()) out.push(T('bubble.busy_' + otherHolder()));
  const gone = apps().filter((a) => a.present === false).length + vms().filter((v) => v.state === 'missing').length;
  if (gone) out.push(T('bubble.gone', { n: gone }));
  // Docker didn't answer: whether the apps are still here can't be seen — said, never «gone» (T12; an older state: no key)
  if (state.docker === 'off' || state.docker === 'silent') out.push(T('bubble.docker_unknown', { docker: Office.t(`common.docker_${state.docker}`) }));
  return out.join(' ');
}

// ------------------------------------------------------------------ rendering
function render() {
  const root = view;
  root.innerHTML = '';
  shown = [];
  const again = button(T('look_again'), 'plain', async () => {
    again.disabled = true;
    await load(true);
  });
  again.disabled = !Office.agent.running;
  const { head } = Office.deskHead(Office.desks.get(ID), { bubble: Office.withGreeting(ID, bubbleText()), actions: [again] });
  root.appendChild(head);
  root.appendChild(Office.pageHelp(ID, [
    [T('help.tiles'), T('help.tiles_text')],
    [T('help.row'), T('help.row_text')],
    [T('help.shares'), T('help.shares_text')],
    [T('help.dbs'), T('help.dbs_text')],
    [T('help.package'), T('help.package_text')],
    [T('help.snapshots'), T('help.snapshots_text')],
    [T('help.kopia'), T('help.kopia_text')],
    ...['offsite', 'usb', 'local', 'none'].map((l) => [Office.backupChip(l), Office.t('protect.' + l + '_text')]),
    [T('help.commands'), T('help.commands_text')],
    [T('help.chips'), T('help.chips_text')],
    [T('help.restoring'), T('help.restoring_text')],
    [T('help.journal'), T('help.journal_text')],
    [T('help.drill'), T('help.drill_text')],
  ]));
  const guide = Office.place('guide', Office.guideLine(T('guide.line')));
  if (guide) root.appendChild(guide);
  if (!state) { root.appendChild(el('p', 'empty', Office.t('common.loading'))); return; }
  const notes = el('div', 'rs-notices');
  notices().forEach((n) => notes.appendChild(n));
  root.appendChild(notes);           // his restore hints: over the row, at every click
  view.notes = notes;
  // a restore going on (1.60.1, a user: like Mr. Backupsy's run): its card in the row's place, the journal under it
  const card = el('div', 'rs-runcard');
  view.card = card;
  root.appendChild(card);
  root.appendChild(sw.el);           // the row and under it the chosen section — or, nothing chosen, all of them
  placeRunCard();
  sw.render();
}

/**
 * The run card in its place above the tiles (a user: «during a restore I always want to see the big graphic»): while a
 * restore runs it stands under the bubble whatever tile is open, the tiles stay; from the job file (the poll), or - until
 * the poll has it - from what the agent saw (its step of how many)
 */
function placeRunCard() {
  if (!view || !view.card) return;
  const j = liveJob();
  const run = j ? null : runningJob();
  view.card.innerHTML = '';
  if (j) view.card.appendChild(runCard(j, Date.now() / 1000));
  else if (run) view.card.appendChild(runCardShort(run));
}

/** The card before the job file is read: its title, «running» with the wave, step n of m */
function runCardShort(run) {
  const card = el('div', 'card rs-run running');
  const top = el('div', 'card-head');
  const silent = restoreSilent();
  top.append(el('span', 'spin'), el('span', 'card-name', journalTitle({ kind: run.kind, what: run.what })));
  if (silent === null) top.appendChild(chip(T('jr.running'), 'accent'));
  card.appendChild(top);
  if (silent !== null) card.appendChild(el('p', 'callout warn rs-stale', T('rc.stale', { n: silent })));
  card.appendChild(el('div', 'card-line', T('tile.journal_step', { n: run.step, total: run.steps })));
  return card;
}

/** Whose backup place was fetched: the server's name (a disk of plain files), else what Kopia calls its maker (root@tower) */
const placeFrom = (t) => t.server || (/^files@/.test(t.from) ? ((state.server || {}).set || {}).host || '?' : t.from);

function notices() {
  const out = [];
  const callout = (text, warn) => out.push(el('p', 'callout' + (warn ? ' warn' : ''), text));
  const e = engine();
  const ticket = tickets().length > 0;
  // first what is plugged in: a backup disk nobody connected yet, then the connected ones of another server
  const fresh = newDisks();
  const joined = connectedDisks();
  if (fresh.labels.length) {
    const p = el('p', 'callout', T('notice.usb_new', { n: fresh.labels.length, label: andList(fresh.labels) }));
    const go = button(T('notice.usb_go'), 'small', () => { openSection('usb'); if (fresh.look && Office.agent.running) lookForDisks(); });
    p.append(' ', go);
    out.push(p);
  }
  joined.forEach((x) => {
    const p = el('p', 'callout', connectedText(x));
    p.append(' ', x.mode === 'files' ? button(T('uf.states'), 'small', () => filesStatesDialog(x.key)) : button(T('notice.usb_go'), 'small', () => openSection('usb')));
    if (!state.place.found) p.append(' ', button(T('move.title'), 'small plain', () => openSection('move')));
    out.push(p);
  });
  if (e.found && neverSet() && !state.place.base && !ticket && (fresh.labels.length || joined.length)) {
    // said above: never «nothing here» beside a backup disk
  } else if (e.found && neverSet() && !state.place.base && !ticket) {
    // a new server, or an office never set up: never a way into the first backup before what lies elsewhere is back
    if (!looking) {
      const p = el('p', 'callout');
      const un = state.unseen || [];
      p.append(un.length ? `${T('notice.nothing_awake')} ${T('notice.unseen', { n: un.length, names: andList(un) })}` : T('notice.nothing_here'), ' ', T('notice.first_back'), ' ');
      p.append(button(T('move.title'), 'small', () => openSection('move')), ' ', lookAgain());
      out.push(p);
    }
  } else if (!e.found) callout(T(kept().length ? 'notice.no_engine_kept' : 'notice.no_engine'), !kept().length);
  else if (!state.place.base) callout(T(ticket ? 'notice.no_place_ticket' : 'notice.no_place'), !ticket);
  else if (state.place.asleep) callout(T('notice.asleep', { path: state.place.base }), false);
  else if (!state.place.found) callout(T('notice.no_packages', { path: state.place.base }), false);
  // B42: Mr. Backupsy's settings are gone — the place as his last runs had it (agent: rsPlaceShare())
  // never set up here, only packages in the office's share (a new server, fetched back from offsite): that — nothing is «gone»
  // (no alarm: it names the next step, and the guide opens there)
  if (e.found && state.place.base && state.place.from === 'packages') {
    const p = el('p', 'callout', T('notice.found_new', { path: state.place.base }));
    p.append(' ', button(T('move.title'), 'small', () => openSection('move')));
    out.push(p);
  }
  if (e.found && state.place.base && state.place.from && !['settings', 'packages'].includes(state.place.from)) callout(T('notice.settings_gone', { path: state.place.base }), true);
  if (state.place.target) callout(T('notice.place_target', { name: state.place.target.name, from: placeFrom(state.place.target), when: date(state.place.target.time), path: state.place.base }), false);
  if (state.place.partner) callout(T('notice.place_partner', { name: state.place.partner.name, when: date(state.place.partner.time), path: state.place.base }), false);
  // 2.0.4 (N5): set up here, and something of the old server is surely not here - until it is ticked off. What is here, or wasn't looked at,
  // or is here and empty, is no alarm (the office installed anew on the very same server: nothing is gone there); the list itself stays
  oldServers().map(oldLeft).forEach((l) => {
    const n = l.open.filter((x) => x.now === 'missing').length;
    if (!n) return;
    const p = el('p', 'callout', T(l.same ? 'notice.old_left_same' : 'notice.old_left', { name: l.host, n }));
    p.append(' ', button(T('move.title'), 'small', () => openSection('move')));
    out.push(p);
  });
  // a restore going on: no banner — its run card stands in the row's place (placeRunCard())
  if (!runningJob() && otherHolder()) callout(T('notice.busy_' + otherHolder()), true);
  return out;
}

function tileLine(sec) {
  if (sec === 'apps') {
    const gone = apps().filter((a) => a.present === false).length;
    return [T('tile.apps_line', { n: apps().length }), gone ? T('tile.gone', { n: gone }) : state.run_time ? fmt.relative(state.run_time) : ''];
  }
  if (sec === 'vms') {
    const gone = vms().filter((v) => v.state === 'missing').length;
    return [T('tile.vms_line', { n: vms().length }), gone ? T('tile.gone', { n: gone }) : ''];
  }
  if (sec === 'shares') {
    const list = sharesBack();
    const gone = list.filter((x) => !x.exists).length;
    const newest = Math.max(0, ...list.map((x) => x.newest || 0));
    return [T('tile.shares_line', { n: list.length }), gone ? T('tile.shares_missing', { n: gone }) : newest ? fmt.relative(newest) : ''];
  }
  if (sec === 'dbs') {
    const all = dbGroups().flatMap((g) => g.items);
    const dumps = all.filter((x) => x.kind === 'db').length;
    const copies = all.reduce((s, x) => s + (x.kind === 'sqlite' ? x.copies.length : 0), 0);
    if (!dumps && !copies) return [T('tile.dbs_none'), ''];
    const t = Math.max(0, ...all.map((x) => x.time || 0));
    return [[dumps ? T('tile.dbs_dumps', { n: dumps }) : '', copies ? T('tile.dbs_copies', { n: copies }) : ''].filter(Boolean).join(' · '), t ? fmt.relative(t) : ''];
  }
  if (sec === 'journal') {
    const run = runningJob();
    if (run) {
      const silent = restoreSilent();
      return [T('tile.journal_running', { what: run.what }), silent === null ? T('tile.journal_step', { n: run.step, total: run.steps }) : T('jr.silent', { n: silent })];
    }
    const list = state.restores || [];
    // after a restore the tile says how the last one went (like Mr. Backupsy's «Last backup» after a run)
    const last = list[0];
    return [[T('tile.journal_line', { n: list.length }), last && Office.has(`${ID}.jr.${last.result}`) ? T('jr.' + last.result) : ''].filter(Boolean).join(' · '),
      last ? fmt.relative(last.finished || last.created) : ''];
  }
  if (sec === 'kopia') {
    if (!kopia().enabled) return [T(neverSet() ? 'tile.kopia_unset' : 'tile.kopia_off'), ''];
    const t = Math.max(0, ...(state.shares || []).map((s) => s.last || 0), ...apps().map((a) => kopiaNewest(a.kopia)), ...vms().map((v) => kopiaNewest(v.kopia)));
    const dk = kopia().docker;          // Docker not answering: its container can't be looked for (an older state: no key)
    return [kopia().container ? T('tile.kopia_on', { name: kopia().container })
      : dk === 'off' || dk === 'silent' ? Office.t(`common.docker_${dk}`) : T('tile.kopia_missing'), t ? fmt.relative(t) : ''];
  }
  if (sec === 'usb') {
    const tg = targets();
    const fresh = newDisks().labels;
    const n = tg.rows.length + tg.found.length + (tg.unknown || 0);
    if (fresh.length) return [T('tile.usb_line', { n }), T('tile.usb_new', { label: fresh.join(', ') })];
    if (connectedDisks().length) return [T('tile.usb_line', { n }), T('tile.usb_connected', { server: connectedDisks()[0].server || '?' })];
    const t = Math.max(0, ...tg.rows.map((x) => (x.list ? x.list.newest : x.own ? x.last && x.last.time : x.newest) || 0));
    return [n ? T('tile.usb_line', { n }) : T('tile.usb_none'), t ? fmt.relative(t) : ''];
  }
  if (sec === 'drill') return Office.restoreDrill ? Office.restoreDrill.tileLine() : [T('drill.tile_none'), ''];
  if (sec === 'flash') {
    const mode = flashMode();
    if (mode === 'snapshot') return [T('tile.flash_snapshot'), ''];
    if (mode === 'off') return [T(neverSet() ? 'tile.flash_none_here' : 'tile.flash_off'), ''];
    return state.flash ? [T('tile.flash_line', { size: fmt.size(state.flash.bytes) }), fmt.relative(state.flash.time)] : [T('tile.flash_none'), ''];
  }
  if (sec.startsWith('kept:')) {
    const p = keptOf(sec.slice(5));
    if (!p) return ['', ''];
    const held = p.units.filter((u) => u.n);
    const newest = Math.max(0, ...held.map((u) => u.newest || 0));
    const inside = keptInsideCount(held);
    return [p.asleep ? T('tile.kept_asleep', { pool: p.pool }) : !held.length ? T('tile.kept_none')
      : inside ? T('tile.kept_line_inside', { n: held.length, inside }) : T('tile.kept_line', { n: held.length }), newest ? fmt.relative(newest) : ''];
  }
  if (sec.startsWith('partner:')) {
    const p = partnerOf(sec.slice(8));
    if (!p) return ['', ''];
    const now = p.units.filter((u) => u.snaps.length || u.sent), held = now.length ? now : p.units.filter(oldNewest);
    const newest = Math.max(0, ...held.map((u) => u.newest || u.sent || (oldNewest(u) || {}).creation || 0));
    const line = held.length && !now.length ? T('tile.partner_old', { n: held.length }) : held.length ? T(p.kind === 'ticket' ? 'tile.partner_line_ticket' : 'tile.partner_line', { n: held.length, of: p.of || '' })
      : p.looked === null ? T(p.looking ? 'tile.partner_asking' : 'tile.partner_never') : T('tile.partner_none');
    if (p.ended) return [T('tile.partner_ended'), ''];
    if (p.why === 'no_pair') return [T('tile.partner_no_pair'), ''];      // it no longer knows this pair: what it keeps is unknown now
    return [p.reachable === false ? T('tile.partner_as_of', { when: date(p.looked) }) : line, newest ? fmt.relative(newest) : ''];
  }
  return [T('tile.move_line'), ''];
}

/**
 * The tiles: his sections, and after «Databases» one «At <partner>» per partner office that keeps copies of mine and
 * one «Kept for <partner>» per partner whose copies this office keeps (the receiver's side: «Start here…»)
 */
function sections() {
  const out = SECTIONS.slice();
  out.splice(out.indexOf('dbs') + 1, 0, ...partners().map((p) => 'partner:' + p.id), ...kept().map((p) => 'kept:' + p.id));
  return out;
}

/**
 * The row and the section under it (core.js Office.sections, CLAUDE.md «Tiles»): a tile per section, «Apps» to start;
 * nothing chosen = every section in the row's order. Kept as restore.section, the sub-routes #/restore/<section> (and
 * partner:<id>, a tile the state brings later) pick a tile like a click.
 */
const sw = Office.sections({
  id: ID,
  key: 'restore.section',
  grid: 'cards rs-tiles',
  default: 'apps',
  tiles: () => sections().map((sec) => ({
    id: sec, key: sec.startsWith('partner:') || sec.startsWith('kept:') ? '' : `tile.${sec}`, place: `tile.${sec}`,
    tile: (a) => sectionTile(sec, a), section: () => sectionOf(sec),
  })),
  wants: (sub) => /^(partner|kept):[0-9a-f]{8}$/.test(sub),
  onPick: (id, how) => { if (id === 'drill' && how === 'click' && Office.restoreDrill) Office.restoreDrill.refresh(); },
});

/** A section's tile: its icon and name, and its line (what is there, how fresh — the drill's: how often he practises) */
function sectionTile(sec, a) {
  const src = sec.startsWith('partner:') ? partnerOf(sec.slice(8)) : null;
  const kp = sec.startsWith('kept:') ? keptOf(sec.slice(5)) : null;
  const [line, right] = state ? tileLine(sec) : ['', ''];
  const going = sec === 'journal' && !!state && !!runningJob();       // «Step 1 of 4» with the wave while it runs
  return Office.tile({ name: src ? T('tile.partner', { name: src.name }) : kp ? T('tile.kept', { name: kp.name }) : T('tile.' + sec),
    icon: el('span', 'rs-tile-icon', ICONS[src ? 'partner' : kp ? 'kept' : sec]),
    lines: [[line, going && right ? waving(right) : right]], ...a });
}

/** A section as the switcher draws it — its rows' «Unfold all» reaches only its own rows */
function sectionOf(sec) {
  shown = [];
  if (sec === 'apps') return appsSection();
  if (sec === 'vms') return vmsSection();
  if (sec === 'shares') return sharesSection();
  if (sec === 'dbs') return dbsSection();
  if (sec === 'kopia') return kopiaSection();
  if (sec === 'usb') return targetsSection();
  if (sec === 'flash') return flashSection();
  if (sec === 'journal') return journalSection();
  if (sec === 'move') return moveSection();
  if (sec === 'drill') return Office.restoreDrill ? Office.restoreDrill.section() : drillWaiting();
  if (sec.startsWith('kept:')) { const k = keptOf(sec.slice(5)); return k ? keptSection(k) : null; }
  const p = sec.startsWith('partner:') ? partnerOf(sec.slice(8)) : null;
  return p ? partnerSection(p) : null;
}

/** «Drill» while drill.js is still on its way */
function drillWaiting() {
  const s = sectionBox(T('drill.title'), T('drill.sub'), { place: 'drill.title' });
  s.appendChild(el('p', 'empty', Office.t('common.loading')));
  return s;
}

/** A link that opens a section (never closes it, as a second click on its tile would) and brings its head into view */
function openSection(sec) {
  sw.pick(sec, 'route');
  const head = sw.body.querySelector('.section-head[data-place]');
  if (head) Office.reveal(head.dataset.place);
}

/** "Unfold all" / "Fold all" for the rows of a list */
function unfoldAll() {
  const rows = shown;            // this section's rows (sectionOf() began the list; they are added as they are drawn)
  const b = button(T('unfold_all'), 'small plain', () => {
    const open = !rows.every((r) => r.open());
    Office.keepInPlace(b, () => rows.forEach((r) => r.set(open)));
    b.textContent = T(open ? 'fold_all' : 'unfold_all');
  });
  return b;
}

/** A row that unfolds to its details when clicked anywhere but its own buttons, links and fields (right: its own buttons) */
function unfoldingRow(key, name, meta, detail, right) {
  const r = Office.place(key, el('div', 'row nocheck unfolds rs-row'));      // its key is its place (the search's items)
  r.dataset.key = key;
  const main = el('div', 'row-main');
  const n = el('div', 'row-name text', name);
  n.title = T('details');
  main.append(n, meta);
  r.appendChild(main);
  if (right) r.appendChild(right);
  let box = null;
  const set = (open) => {
    if (!open && box) { box.remove(); box = null; expanded.delete(key); r.classList.remove('open'); }
    if (open && !box) {
      box = el('div', 'row-detail rs-detail');
      box.appendChild(detail());
      r.appendChild(box);
      expanded.add(key);
      r.classList.add('open');
    }
  };
  r.onclick = (e) => {
    if (e.target.closest('button, a, input, select, textarea, summary, .row-detail, [data-own]')) return;
    if (String(window.getSelection && window.getSelection()).length) return;     // selecting text
    Office.keepInPlace(r, () => set(!box));
  };
  shown.push({ open: () => !!box, set });
  if (expanded.has(key)) set(true);
  return r;
}

// ------------------------------------------------------------------ the bars over the lists
/** The bar over one list (apps, vms, dbs) — built once, held across the renders */
function bar(list) {
  if (listBars.has(list)) return listBars.get(list);
  const b = Office.filterBar({
    key: `restore.list.${list}`,
    label: T('list.filter_label'),
    only: { text: T('list.only_missing'), hint: T('list.only_missing_hint') },
    onChange: () => { if (view) sw.render(); },
  });
  listBars.set(list, b);
  return b;
}

/**
 * The rows of a list the bar leaves: each [x, meta] with its words — its name and what its chips say (package, data,
 * partners) — and whether it is missing; «n of m fit» said by the bar, its switch only while something is missing
 */
function barRows(s, name, list, wordsOf, missing) {
  const b = bar(name);
  const f = b.read();
  s.appendChild(b.el);
  const fits = list.filter((x) => (!f.only || missing(x)) && Office.fits(f.words, wordsOf(x)));
  b.done(fits.length, list.length, { onlyAvail: list.some(missing) });
  return fits;
}
/** «Nothing fits» under the bar */
const noFit = () => el('p', 'empty', T('list.none_fit'));

// ------------------------------------------------------------------ apps
/** A restore ticket here (a new server): the gone server's copies at a partner, the backup place among them */
const tickets = () => partners().filter((p) => p.kind === 'ticket' && !p.ended);
const ticketPartner = () => tickets()[0] || null;

/**
 * What an empty Apps, VMs or Databases says (the restore matrix's gap 10): packages in the place but none of this kind —
 * none there; no place yet on a new server with a ticket — they come with the backup place from that partner (the one
 * step «Onto a new server» starts with); Mr. Backupsy never set up here — none found; else with his first backup run
 */
function noPackagesText(kind) {
  if (state.place.found) return T(`${kind}_none`);
  if (kind === 'dbs' && apps().length) return T('dbs_none');
  const tp = ticketPartner();
  if (!tp && neverSet()) return T(looking ? 'bubble.looking' : 'none_here');
  return tp ? T(kind === 'vms' ? 'vms_from_ticket' : 'apps_from_ticket', { name: tp.name }) : T('apps_no_packages');
}

/** The empty line, with the way to that step when the packages wait at a ticket's partner */
function noPackages(kind) {
  const p = el('p', 'empty', noPackagesText(kind));
  const tp = !state.place.found && ticketPartner();
  if (tp) {
    const go = el('a', '', T('ticket_link', { name: tp.name }));
    go.href = '#/restore';
    go.dataset.own = '1';
    go.onclick = (e) => { e.preventDefault(); openSection('move'); };
    p.append(' ', go);
  }
  return p;
}

function appsSection() {
  const list = apps();
  const s = sectionBox(T('apps'), T('apps_sub'), list.length > 1 ? unfoldAll() : null, { place: 'apps' });
  if (!list.length) { s.appendChild(noPackages('apps')); return s; }
  const metas = new Map(list.map((a) => [a, appMeta(a)]));
  const fits = barRows(s, 'apps', list, (a) => [a.name, a.id, metas.get(a).textContent], (a) => a.present === false);
  const box = el('div', 'box');
  fits.forEach((a) => box.appendChild(appRow(a, metas.get(a))));
  if (!fits.length) box.appendChild(noFit());
  s.appendChild(box);
  s.append(...noAppParts());
  const files = el('p', 'role rs-foot');
  files.append(T('apps_files'), ' ');
  if (Office.desks.has('snapshot') && Office.desks.get('snapshot').hired) files.appendChild(snapshotLink(T('snapshot_link')));
  s.appendChild(files);
  return s;
}

/**
 * The chips of an app or VM in two labelled groups, so it is clear what each refers to: its package
 * (the small files in the backup place — when written, and when Kopia took it along with the backup
 * place's share) and its data (its folders: local snapshots, Kopia, the protection as on every desk).
 */
function rowChips(meta, x, extraPackage, extraData) {
  const own = (x.kopia || []).some((s) => s.covers === 'all' || s.covers === 'some');     // its package goes with its folders
  const pkg = chipGroup(T('chip.label_package'), [
    chip(T('chip.package', { when: date(x.time) }), x.stale ? 'warn' : '', T(x.stale ? 'chip.stale_hint' : 'chip.package_hint', { path: x.path, when: date(x.time) })),
    // 1.99.8: from what Mr. Backupsy's first backup here found and moved aside whole (found-…), not one of his
    x.found ? chip(T('chip.found'), 'quiet', T('chip.found_hint', { path: x.path })) : null,
    ...extraPackage,
    own ? null : kopiaChip(x.kopia, ['package']),
  ]);
  const data = chipGroup(T('chip.label_data'), [...extraData, snapsChip(x.folders), kopiaChip(x.kopia, ['data', 'all', 'some']), ...(x.at_partner || []).map((c) => atPartnerChip(c, x)),
    protChip(weakestFolder(x.folders))]);
  [pkg, data].forEach((g) => { if (g) meta.appendChild(g); });
}

/**
 * «at <partner>»: a partner office keeps a unit this row's data lies in — a click fetches it from there (the restore matrix's
 * gap 8): pulled already, its folders' restore; else the pull, said first how much comes (the whole unit). While he can't
 * restore (another restore, the engine busy): its tile.
 */
function atPartnerChip(c, owner) {
  const x = chip(T('chip.at_partner', { name: c.name }), c.n ? 'ok' : 'warn', c.n ? T('chip.at_partner_go', { name: c.name, unit: unitLabel(c.unit), n: c.n, when: date(c.newest) }) : onlyOldAt(c));
  x.dataset.own = '1';
  x.onclick = () => {
    const kind = vms().includes(owner) ? 'vm' : 'app';
    const pulled = pulledOf(c.id, c.unit);
    if (!canRestore()) openSection('partner:' + c.id);
    else if (pulled) placesFor(pulled, kind, owner.id);
    else partnerFetch(owner, kind, c);
  };
  return x;
}

function appMeta(a) {
  const meta = el('div', 'row-meta');
  meta.appendChild(el('span', '', T('type.' + (a.type || 'container'))));
  if (a.present === false) meta.appendChild(chip(T('chip.gone'), 'danger', T('chip.gone_hint')));
  const nc = a.nextcloud.find((n) => n.open && a.present);
  if (nc) meta.appendChild(chip(T(nc.open === 'nc_upgrade' ? 'chip.nc_upgrade' : 'chip.nc_maintenance'), 'warn', T('nc.open_' + nc.open, { container: nc.container })));
  const first = a.present === true ? null : firstChip(a);
  if (first) meta.appendChild(first);
  const hand = byHand(a).filter((c) => c.now !== 'running' && c.now !== 'stopped');
  if (hand.length) meta.appendChild(chip(T('chip.by_hand'), 'warn', T('chip.by_hand_hint', { n: hand.length, names: hand.map((c) => c.name).join(', ') })));
  if (netsFor(a).length) meta.appendChild(chip(T('chip.net'), 'warn', T('chip.net_hint', { n: netsFor(a).length, names: netsFor(a).map((x) => x.name).join(', ') })));
  rowChips(meta, a, a.dumps.length ? [chip(T('chip.dumps', { n: a.dumps.length }), '', T('chip.dumps_hint'))] : [], []);
  const drilled = Office.restoreDrill && Office.restoreDrill.appChip('app', a.id);
  if (drilled) meta.appendChild(drilled);
  return meta;
}

function appRow(a, meta) {
  return unfoldingRow('app:' + a.id, a.name, meta || appMeta(a), () => appDetail(a));
}

function containerChips(list) {
  const span = el('span', 'rs-chips');
  list.forEach((c) => {
    const cls = c.now === 'running' ? 'ok' : c.now === 'stopped' ? 'warn' : c.now === 'unknown' ? 'quiet' : 'danger';
    span.appendChild(chip(c.name, cls, T('ct.' + c.now, { image: c.image, digest: c.digest || '–' })));
  });
  return span;
}

function appDetail(a) {
  const box = el('div');
  box.appendChild(dl([
    [T('d.package'), copyCode(a.path), ' · ', date(a.time), a.result && a.result !== 'ok' ? ` · ${T('result.' + a.result)}` : ''],
    [T('d.containers'), containerChips(a.containers)],
  ]));
  const needs = needsBlock(a);
  if (needs) box.appendChild(needs);
  (a.db_in || []).forEach((d) => {
    const p = el('p', 'role', T('d.db_in', { name: d.name }));
    p.append(' ', button(T('d.db_in_go', { name: d.name }), 'small plain', () => openApp(d.id)));
    box.appendChild(p);
  });
  a.nextcloud.filter((n) => n.open).forEach((n) => {
    const b = el('div', 'callout warn', T('nc.open_' + n.open, { container: n.container }));
    b.appendChild(codeBlock(`docker exec -u ${n.user} ${n.container} php ${n.occ} ${n.open === 'nc_upgrade' ? 'upgrade' : 'maintenance:mode --off'}`));
    box.appendChild(b);
  });
  const first = firstBack() && a.present !== true && !a.offsite_kopia;
  if (first) box.append(...appFirst(a));
  else {
    if (a.offsite_kopia) box.appendChild(el('p', 'callout', T('ob.kopia_app')));
    else if (firstBack()) box.appendChild(dataBlock(T('from_kopia'), a, true));
    box.appendChild(packageBlock(a));
  }
  if (!first || [...a.folders, ...a.shares].some((f) => f.snaps || f.asleep)) box.appendChild(snapshotsBlock(a.folders, a.shares, a));
  if (kopia().enabled) box.appendChild(kopiaBlock(a.kopia));
  const pa = partnerPart(a, 'app');
  if (pa) box.appendChild(pa);
  if ((a.own_backups || []).length) box.appendChild(ownBlock(a));
  return box;
}

/** An app's containers that came from no template and no compose file (2.0.1): the package's facts to make them again */
const byHand = (a) => (a.compose && a.compose.files.length ? [] : a.containers.filter((c) => c.again));

/** The Docker networks of their own an app needs that aren't here (2.0.1); without an answer from Docker: only for one that isn't here */
const netsFor = (a) => ((state.networks || {}).list || []).filter((n) => n.apps.includes(a.id) && (n.here === false || (n.here === null && a.present === false)));

/**
 * Networks Unraid would silently miss: once each, who needs it, first the setting that keeps it, then the one command.
 * Nothing is made by him: the user copies it.
 */
function netsBlock(list, title = 'net.title') {
  if (!list.length) return null;
  const st = state.networks || {};
  const b = title ? block(T(title)) : el('div');
  b.appendChild(el('p', 'callout warn', T(st.known ? 'net.text' : 'net.text_unknown', { n: list.length })));
  const own = list.filter((n) => !n.unraid);
  if (own.length && !st.keep) b.appendChild(el('p', 'role', T('net.keep')));
  list.forEach((n) => {
    const part = el('div', 'rs-part');
    const t = el('div', 'rs-part-title');
    t.appendChild(copyCode(n.name));
    part.appendChild(t);
    part.appendChild(el('p', 'role', T('net.for', { names: n.containers.join(', ') })));
    if (n.unraid) part.appendChild(el('p', 'role', T('net.unraid')));
    else if (n.taken) part.appendChild(el('p', 'role', T('net.' + n.taken, { subnet: n.subnet })));
    else {
      part.appendChild(codeBlock(n.command));
      part.appendChild(el('p', 'role', [n.subnet && !n.fixed ? T('net.subnet', { subnet: n.subnet }) : '', T('net.driver')].filter(Boolean).join(' ')));
    }
    b.appendChild(part);
  });
  return b;
}

/** What the package knows of a container that has to be made by hand: image, folders, ports, network - of the variables only the names */
function againBlock(a) {
  const list = byHand(a);
  if (!list.length) return null;
  const b = block(T('again.title'));
  b.appendChild(el('p', 'callout warn', T('again.text', { n: list.length })));
  list.forEach((c) => {
    const x = c.again;
    const lines = (items) => { const s = el('span', 'rs-lines'); items.forEach((i) => s.appendChild(el('div', '', i))); return s; };
    b.appendChild(fold(`again:${a.id}:${c.name}`, c.name, dl([
      [T('again.image'), copyCode(c.image)],
      x.folders.length ? [T('again.folders'), lines(x.folders.map((f) => `${f.from} → ${f.to}${f.ro ? ' · ' + T('again.ro') : ''}${f.volume ? ' · ' + T('again.volume') : ''}`))] : null,
      x.ports.length ? [T('again.ports'), lines(x.ports)] : null,
      [T('again.networks'), x.networks.join(', ')],
      x.restart && x.restart !== 'no' ? [T('again.restart'), x.restart] : null,
      x.devices.length ? [T('again.devices'), lines(x.devices)] : null,
      x.privileged ? [T('again.privileged'), T('again.yes')] : null,
      x.vars.length ? [T('again.vars'), x.vars.join(', ')] : null,
    ])));
  });
  b.appendChild(el('p', 'role', T('again.values', { file: `${a.path}/manifest.json` })));
  return b;
}

/** Another server's packages, found here without Mr. Backupsy ever set up: an app or VM that isn't here comes back data first */
const firstBack = () => neverSet() && (state.place || {}).from === 'packages';

/**
 * An app that isn't on this new server, in the order that works (the tester's findings f, h, l): its data, its template or
 * compose files, only then the first start, and its database dump only if that is still needed
 */
function appFirst(a) {
  const steps = [];
  const step = (key, ...kids) => {
    const s = block(`${steps.length + 1}. ${T(key)}`);
    s.append(...kids.filter(Boolean));
    steps.push(s);
  };
  const tpl = a.templates.length > 0;
  const cmp = !!a.compose && a.compose.files.length > 0;
  if (a.folders.length || a.shares.length) step('first.data', dataBlock(null, a, false));
  const nets = netsBlock(netsFor(a), null);
  if (nets) step('first.net', nets);
  const again = againBlock(a);
  if (again) step('first.again', again);
  if (tpl || cmp) {
    const p = el('div', 'rs-part rs-act');
    p.append(restoreButton(T('cfg.button'), { kind: 'config', app: a.id }, T('rd.title.config', { what: a.name })), ' ', el('span', 'role', T('cfg.button_hint')));
    step(tpl ? 'first.template' : 'first.compose', p, tpl ? templatesPart(a, true) : null, cmp ? composePart(a, true) : null);
    step('first.start', el('p', 'role', T('first.start_text')), ...a.containers.filter((c) => tpl && c.template).map((c) => el('p', 'role', T('after.tpl_add', { container: c.name, template: c.template }))),
      tpl && !a.containers.some((c) => c.template) ? el('p', 'role', T('tpl.after')) : null, cmp ? el('p', 'role', T('cmp.after')) : null);
  }
  if (a.dumps.length || (a.sqlite || []).length) step('first.db', el('p', 'role', T('first.db_text')), a.dumps.length ? dumpsPart(a) : null, (a.sqlite || []).length ? sqlitePart(a) : null);
  if (!steps.length) steps.push(el('p', 'role', T('pk_nothing')));
  steps.push(earlierPart('app', a));
  return steps;
}

/** The folders of an app or VM: which aren't here, and the ready commands out of Kopia by the old server's settings */
function dataBlock(title, x, isHere) {
  const b = title ? block(title) : el('div');
  const list = [...x.folders, ...(x.shares || [])];
  const vm = vms().includes(x);
  if (!list.length && !vm) b.appendChild(el('p', 'role', T('snaps.none')));
  list.forEach((f) => {
    const part = el('div', 'rs-part');
    const say = (key, params, cls) => part.appendChild(el('p', cls || 'role', T(key, { path: f.path, ...params })));
    const t = el('div', 'rs-part-title rs-folder');
    t.append(copyCode(f.path));
    part.appendChild(t);
    const off = f.offsite || [];
    if (f.asleep) say('ob.asleep');
    else if (!f.exists && !isHere) say(vm ? 'ob.missing_vm' : 'ob.missing');
    if (off.length) {
      say(f.exists ? (vm ? 'ob.there_vm' : 'ob.there') : 'ob.where');
      const holes = vm && keepsHoles(f);
      part.append(...offsiteCommands(off, holes), ...(vm && !holes ? [el('p', 'role', T('ob.full_size'))] : []), ...offsiteNeeds(off));
    } else {
      const whole = f.whole && (sharesBack().find((s) => s.name === f.share) || {}).offsite_whole === false;
      say(whole ? 'ob.not_whole' : f.snaps ? 'ob.snaps' : (x.at_partner || []).length ? 'ob.partner' : f.exists ? 'ob.none_there' : 'ob.none', { share: f.share });
    }
    (f.old_pools || []).forEach((pool) => say('ob.old_pool', { pool }, 'callout warn'));
    b.appendChild(part);
  });
  const parts = list.flatMap((f) => f.offsite || []);
  if (parts.length) b.appendChild(offsiteTrouble(`${vm ? 'vm' : 'app'}:${x.id}`, parts));
  return b;
}

/** «data first» in the row: a folder isn't here and could come back — starting the app now would begin empty */
function firstChip(x) {
  const open = firstBack() && !x.offsite_kopia && [...(x.folders || []), ...(x.shares || [])].some((f) => !f.exists && !f.asleep && ((f.offsite || []).length || f.snaps));
  return open ? chip(T('first.chip'), 'warn', T('first.chip_hint')) : null;
}

/** What the package holds and how it goes back: dumps, database copies, templates, compose files; earlier nights */
function packageBlock(a) {
  const b = block(T('from_package', { when: date(a.time) }), a.stale ? T('chip.stale_hint', { when: date(a.time) }) : null);
  if (a.dumps.length) b.appendChild(dumpsPart(a));
  if ((a.sqlite || []).length) b.appendChild(sqlitePart(a));
  const nets = netsBlock(netsFor(a));
  if (nets) b.appendChild(nets);
  const again = againBlock(a);
  if (again) b.appendChild(again);
  if (a.templates.length) b.appendChild(templatesPart(a));
  if (a.compose && a.compose.files.length) b.appendChild(composePart(a));
  if (a.templates.length || (a.compose && a.compose.files.length)) {
    const p = el('div', 'rs-part rs-act');
    p.append(restoreButton(T('cfg.button'), { kind: 'config', app: a.id }, T('rd.title.config', { what: a.name })), ' ', el('span', 'role', T('cfg.button_hint')));
    b.appendChild(p);
  }
  if (!a.dumps.length && !(a.sqlite || []).length && !a.templates.length && !(a.compose && a.compose.files.length) && !again) {
    b.appendChild(el('p', 'role', T('pk_nothing')));
  }
  b.appendChild(earlierPart('app', a));
  return b;
}

/**
 * The command that plays a dump back into its running container, with the credentials the dump
 * used (the package names the variables) - for Immich through its documented sed first.
 */
function dumpCommand(file, d, immich) {
  const c = d.container;
  if (d.type === 'mariadb') {
    const bin = d.client === 'mysql' ? 'mysql' : 'mariadb';
    const who = d.login === 'user' && d.user_var ? `-u"$${d.user_var}" -p"$${d.password_var}"` : `-uroot -p"$${d.password_var || 'MARIADB_ROOT_PASSWORD'}"`;
    return `zcat ${q(file)} | docker exec -i ${c} sh -c 'exec ${bin} ${who}'`;
  }
  if (d.type === 'postgres') {
    // pg_dumpall --clean: connect to the database postgres, as the user the dump was made with
    const fix = immich ? ` | sed "s/SELECT pg_catalog.set_config('search_path', '', false);/SELECT pg_catalog.set_config('search_path', 'public, pg_catalog', true);/g"` : '';
    return `zcat ${q(file)}${fix} | docker exec -i ${c} sh -c 'PGPASSWORD="\${POSTGRES_PASSWORD:-}" exec psql -X -U "\${POSTGRES_USER:-postgres}" -d postgres'`;
  }
  if (d.type === 'mongodb') {
    const who = d.login === 'none' ? '' : ` -u "$${d.user_var || 'MONGO_INITDB_ROOT_USERNAME'}" -p "$${d.password_var || 'MONGO_INITDB_ROOT_PASSWORD'}" --authenticationDatabase admin`;
    return `docker exec -i ${c} sh -c 'exec mongorestore --drop --archive --gzip${who}' < ${q(file)}`;
  }
  return '';
}

function dumpsPart(a) {
  const part = el('div', 'rs-part');
  part.appendChild(el('div', 'rs-part-title', T('db.title')));
  part.appendChild(el('p', 'role', T('db.text')));
  const list = el('div', 'box');
  a.dumps.forEach((d) => {
    const row = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', d.file.split('/').pop()));
    const meta = el('div', 'row-meta');
    meta.append(el('span', '', fmt.size(d.bytes)), el('span', '', date(d.time)));
    if (d.kept) meta.appendChild(chip(T('db.kept'), 'warn', T('db.kept_hint')));
    const ct = a.containers.find((x) => x.name === d.container);
    if (ct) meta.appendChild(chip(ct.image, 'quiet rs-img', T('db.image_hint', { digest: ct.digest || '–' })));
    main.appendChild(meta);
    row.appendChild(main);
    const cmd = dumpCommand(`${a.path}/${d.file}`, d, a.immich);
    const right = el('div', 'rs-right');
    const b = button(T('copy_command'), 'small plain', () => Office.copy(cmd));
    b.title = cmd;
    b.disabled = !cmd;
    right.append(b, restoreButton(T('db.button'), { kind: 'db', app: a.id, file: d.file }, T('rd.title.db', { what: a.name, file: d.file.split('/').pop() })));
    row.appendChild(right);
    list.appendChild(row);
  });
  part.appendChild(list);
  part.appendChild(el('p', 'role', T('db.version')));
  if (a.dumps.some((d) => d.type === 'postgres')) part.appendChild(el('p', 'role', T('db.pg_role')));
  if (a.db_only) part.appendChild(el('p', 'callout', T('db.alone')));
  if (a.immich) part.appendChild(immichSteps(a));
  if (a.nextcloud.length) part.appendChild(nextcloudSteps(a));
  return part;
}

/** Immich wants its dump in a fresh database, through its sed (otherwise the vector extensions break) */
function immichSteps(a) {
  const pg = a.dumps.find((d) => d.type === 'postgres');
  const others = a.containers.map((c) => c.name).filter((n) => !pg || n !== pg.container);
  const how = fold(`immich:${a.id}`, T('immich.title', { name: a.name }));
  if (!pg) { how.appendChild(el('p', 'role', T('immich.web'))); return how; }
  how.append(
    rstep(T('immich.s1'), T('immich.s1_text'), others.length ? `docker stop ${others.join(' ')}` : null),
    rstep(T('immich.s2'), T('immich.s2_text', { env: `${a.path}/compose/.env` }), `docker stop ${pg.container}`),
    rstep(T('immich.s3'), T('immich.s3_text'), `docker start ${pg.container}`),
    rstep(T('immich.s4'), null, dumpCommand(`${a.path}/${pg.file}`, pg, true)),
    rstep(T('immich.s5'), null, others.length ? `docker start ${others.join(' ')}` : null),
    el('p', 'role', T('immich.web')),
  );
  return how;
}

/** Nextcloud: maintenance mode around the restore; clients told about an older state afterwards */
function nextcloudSteps(a, d = a.dumps[0]) {
  const n = a.nextcloud.find((x) => !x.same_as) || a.nextcloud[0];
  const occ = (cmd) => `docker exec -u ${n.user} ${n.container} php ${n.occ} ${cmd}`;
  return fold(`nc:${a.id}:${d ? d.file : ''}`, T('nc.title', { name: a.name }),
    rstep(T('nc.s1'), null, occ('maintenance:mode --on')),
    rstep(T('nc.s2'), T('nc.s2_text'), d ? dumpCommand(`${a.path}/${d.file}`, d, false) : null),
    rstep(T('nc.s3'), null, occ('maintenance:mode --off')),
    rstep(T('nc.s4'), T('nc.s4_text'), `${occ('maintenance:data-fingerprint')}\n${occ('files:scan --all')}`));
}

/**
 * The media servers' databases (engine 2.19): consistent copies made while the server kept running - back over
 * the database with the server stopped; its -wal and -shm belong to the state being replaced and go.
 */
function sqlitePart(a) {
  const part = el('div', 'rs-part');
  part.appendChild(el('div', 'rs-part-title', T('sq.title')));
  part.appendChild(el('p', 'role', T('sq.text')));
  const list = el('div', 'box');
  a.sqlite.forEach((x) => {
    const row = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', x.source.split('/').pop()));
    const meta = el('div', 'row-meta');
    meta.append(el('span', '', fmt.size(x.bytes || 0)), el('span', '', date(x.time)));
    meta.appendChild(x.check === 'ok' ? chip(T('sq.checked'), 'ok', T('sq.checked_hint')) : chip(T('sq.unchecked'), '', T('sq.unchecked_hint')));
    if (x.kept) meta.appendChild(chip(T('sq.kept'), 'warn', T('sq.kept_hint')));
    main.appendChild(meta);
    row.appendChild(main);
    const cmd = sqliteCommand(a, [x]);
    const right = el('div', 'rs-right');
    const b = button(T('copy_command'), 'small plain', () => Office.copy(cmd));
    b.title = cmd;
    right.appendChild(b);
    row.appendChild(right);
    list.appendChild(row);
  });
  part.appendChild(list);
  [...new Set(a.sqlite.map((x) => x.container))].forEach((c) => {
    const p = el('div', 'rs-act');
    p.appendChild(restoreButton(T('sq.button', { name: c }), { kind: 'sqlite', app: a.id, container: c }, T('rd.title.sqlite', { what: c })));
    part.appendChild(p);
  });
  part.appendChild(el('p', 'role', T('sq.after')));
  return part;
}

/** Copies of one media server back by hand: the server stops, each copy over its database (-wal/-shm go), the server starts */
function sqliteCommand(a, copies) {
  const c = copies[0].container;
  const each = copies.map((x) => {
    const dir = x.source.slice(0, x.source.lastIndexOf('/'));
    return `cp ${q(a.path + '/' + x.file)} ${q(x.source)} && chown --reference=${q(dir)} ${q(x.source)} && chmod 0644 ${q(x.source)} && rm -f ${q(x.source + '-wal')} ${q(x.source + '-shm')}`;
  });
  return [`docker stop ${c}`, ...each, `docker start ${c}`].join(' && ');
}

/** A file of the package next to its place on the server: the same, different, or missing there */
function nowChip(now) {
  return chip(T('now.' + now), now === 'same' ? 'ok' : now === 'differs' ? 'warn' : 'danger', T('now.' + now + '_hint'));
}

function templatesPart(a, later) {
  const part = el('div', 'rs-part');
  part.appendChild(el('div', 'rs-part-title', T('tpl.title')));
  part.appendChild(el('p', 'role', T('tpl.text', { dir: TPL })));
  const rows = el('div', 'rs-files');
  a.templates.forEach((t) => {
    const line = el('div', 'rs-file');
    line.append(el('code', '', t.file), nowChip(t.now));
    rows.appendChild(line);
  });
  part.appendChild(rows);
  const missing = a.templates.filter((t) => t.now === 'missing');
  if (missing.length) part.appendChild(codeBlock(missing.map((t) => `cp -n ${q(`${a.path}/${t.file}`)} ${TPL}/`).join('\n')));
  if (!later) part.appendChild(el('p', 'role', T('tpl.after')));          // later: the start is a step of its own (appFirst())
  return part;
}

function composePart(a, later) {
  const c = a.compose;
  const root = state.compose_root;
  const part = el('div', 'rs-part');
  part.appendChild(el('div', 'rs-part-title', T('cmp.title')));
  part.appendChild(el('p', 'role', c.dir ? T('cmp.text', { dir: `${root}/${c.dir}` }) : T('cmp.no_dir')));
  const rows = el('div', 'rs-files');
  (c.now || []).forEach((f) => {
    const line = el('div', 'rs-file');
    line.append(el('code', '', f.file), nowChip(f.now));
    rows.appendChild(line);
  });
  part.appendChild(rows);
  if (c.dir && (c.now || []).some((f) => f.now === 'missing')) {
    part.appendChild(codeBlock(`mkdir -p ${q(`${root}/${c.dir}`)} && cp -rn ${q(`${a.path}/compose/.`)} ${q(`${root}/${c.dir}/`)}`));
  }
  if (c.indirect) part.appendChild(el('p', 'role', T('cmp.indirect')));
  if (!later) part.appendChild(el('p', 'role', T('cmp.after')));
  return part;
}

/**
 * Earlier nights' packages of an app or VM, from the snapshots of the backup place's share: asked once for the
 * page and shared by every part that shows them (the app's row, the databases tile)
 */
function versionsOf(kind, p) {
  const key = `${kind}:${p.id}`;
  const have = versions.get(key);
  if (have && !have.error) return have.wait || Promise.resolve(have);
  const wait = Office.api.post(`${ID}.versions`, { kind, id: p.id }).then((j) => {
    const v = j.ok ? { list: j.versions } : { error: j.error };
    versions.set(key, v);
    return v;
  });
  versions.set(key, { loading: true, wait });
  return wait;
}

/**
 * What Kopia keeps of a package (1.72): asked once for the page when «Earlier backups» opens — only where a source holds
 * it (its own, or the backup place's share) and Kopia can be asked
 */
function kopiaVersionsOf(kind, p) {
  const key = `${kind}:${p.id}`;
  const have = kopiaVersions.get(key);
  if (have && !have.error) return have.wait || Promise.resolve(have);
  const wait = Office.api.post(`${ID}.versions_kopia`, { kind, id: p.id }).then((j) => {
    const v = j.ok ? { list: j.versions || [] } : { error: j.error };
    kopiaVersions.set(key, v);
    return v;
  });
  kopiaVersions.set(key, { loading: true, wait });
  return wait;
}
const kopiaHolds = (p) => kopia().enabled && kopia().running && !!kopia().restore && (p.kopia || []).some((s) => ['all', 'some', 'package'].includes(s.covers));
/** A Kopia snapshot of the package already brought back: the version it became stands in the list */
const kopiaFetched = (c) => (state.restores || []).some((r) => r.kind === 'kopia' && ['ok', 'warnings'].includes(r.result) && r.target
  && r.target.snapshot === c.snapshot && r.target.source === c.source && (r.target.path === c.path || !r.target.path));

/**
 * Where what a restore brought back belongs (the restore matrix's gaps 9 and 8): the folders of the apps and VMs, and the
 * shares, that a finished Kopia restore staged in its restore folder (a whole source, or one path of it kept there) or a
 * partner pull holds — each with the moment it became for step 4's dialog, as the agent names it (rsKopiaRestored():
 * `kopia:<journal>`, rspRestored(): `partner:<journal>:<unit>`). Nothing for one put back, failed, or already in place.
 *
 * @return list<{path, label, whole, snap}>
 */
function placesBack(r) {
  const t = (r && r.target) || {};
  if (!r || !['ok', 'warnings'].includes(r.result) || r.putback || r.swapped_by) return [];
  const units = [];
  const own = (x) => (x.kopia || []).filter((k) => k.own).map((k) => k.source);
  apps().forEach((a) => [...(a.folders || []), ...(a.shares || [])].forEach((f) => units.push({ path: f.path, label: a.name, whole: !!f.whole, own: own(a), ds: f.own_ds === true })));
  vms().forEach((v) => (v.folders || []).forEach((f) => units.push({ path: f.path, label: v.name, whole: false, own: own(v), ds: f.own_ds === true })));
  sharesBack().forEach((x) => units.push({ path: x.path, label: T('pt.unit_share', { name: x.name }), whole: true, own: [] }));
  const inside = (p, root) => p === root || p.startsWith(String(root).replace(/\/+$/, '') + '/');
  const shareOf = (p) => String(p).split('/')[3] || '';
  let fits = null;
  let snap = '';
  if (r.kind === 'kopia') {
    snap = 'kopia:' + r.id;
    const src = String(t.source || '');
    if (!t.path && Array.isArray(r.holds)) fits = (u) => r.holds.includes(u.path);   // what lies there, looked at by the agent (2.0.1)
    else if (t.path) fits = t.mode === 'stage' && t.live ? (u) => inside(u.path, t.live) : null;
    else if (src.startsWith('.')) fits = (u) => u.own.includes(src);       // an app's or VM's own source: all its folders
    else fits = (u) => shareOf(u.path) === src;
  } else if (r.kind === 'partner' && t.unit && t.unit !== 'place' && t.path) {
    snap = `partner:${r.id}:${t.unit}`;
    // 2.0.2: a folder that was a dataset of its own in that very run is only an empty place in its share's copy - it comes with its own unit
    const empty = (u) => u.ds && u.path !== t.path && t.unit.startsWith('share:') && !!state.ds_run && String(t.snap || '').endsWith(state.ds_run);
    fits = (u) => inside(u.path, t.path) && !empty(u);
  }
  if (!fits) return [];
  const seen = new Set();
  return units.filter((u) => fits(u) && !seen.has(u.path) && seen.add(u.path)).map((u) => ({ path: u.path, label: u.label, whole: u.whole, snap }));
}

/** A pull that can become its share (gap 6): a whole share's, landed beside its dataset at a pool's top, still here */
const swappable = (r) => !!r && r.kind === 'partner' && ['ok', 'warnings'].includes(r.result) && !r.putback && !r.swapped_by && r.target
  && String(r.target.unit || '').startsWith('share:') && /^[^/]+\/[^/]+\.restored-\d{8}-\d{6}$/.test(String(r.target.dataset || ''));

/** «Swap it in…» under a pull of a whole share, or — swapped — the way to the swap's entry (gap 6) */
function swapPart(r) {
  const share = String((r.target || {}).unit || '').slice(6);
  if (r.swapped_by) {
    const p = el('p', 'role');
    const go = el('a', '', T('j.swapped', { share }));
    go.href = '#/restore';
    go.dataset.own = '1';
    go.onclick = (e) => { e.preventDefault(); openJournal(r.swapped_by); };
    p.appendChild(go);
    return p;
  }
  if (!swappable(r)) return null;
  const p = el('div', 'rs-act');
  p.append(restoreButton(T('j.swap'), { kind: 'partner_swap', id: r.id }, T('rd.title.swap', { share, name: r.target.partner || '' })), ' ',
    el('span', 'role', T('j.swap_hint', { share })));
  return p;
}

/** «Now to their place…»: each folder or share a restore brought back, with step 4's dialog on that moment */
function placesPart(r, list = placesBack(r)) {
  // a share the app uses that is no part of this copy (2.0.1): fetched on its own
  const lacks = r && ['ok', 'warnings'].includes(r.result) && !r.putback ? r.lacks || [] : [];
  if (!list.length && r && r.holds_asleep) return el('p', 'role', T('j.place_asleep'));      // his look wakes no disk
  if (!list.length && !lacks.length) return null;
  const part = el('div', 'rs-pv-part rs-places-back');
  const lack = lacks.length ? el('p', 'role', T('j.place_lacks', { n: lacks.length, paths: lacks.join(', ') })) : null;
  if (!list.length) { part.appendChild(lack); return part; }
  part.appendChild(el('div', 'rs-part-title', T('j.place_title')));
  part.appendChild(el('div', 'role', T(r.kind === 'partner' ? 'j.place_text_partner' : 'j.place_text', { n: list.length })));
  const box = el('div', 'box');
  list.forEach((u) => {
    const row = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name text', u.label));
    const meta = el('div', 'row-meta');
    meta.appendChild(copyCode(u.path));
    main.appendChild(meta);
    row.appendChild(main);
    const right = el('div', 'rs-right');
    right.appendChild(restoreButton(T('j.place_go'), { kind: 'files', path: u.path, snap: u.snap },
      u.whole ? T('rd.title.share', { share: u.path.split('/')[3] }) : T('rd.title.files', { what: u.path })));
    row.appendChild(right);
    box.appendChild(row);
  });
  part.appendChild(box);
  if (lack) part.appendChild(lack);
  return part;
}

/**
 * 2.0.4 (N4): what lies in a fetched copy of appdata and belongs to no app of the last package (agent: rsoNoApp()) - no other list
 * names it. In the entry of that fetch all of them; under the apps and in step 5 (`open`) only those that aren't here yet
 */
function noAppPart(r, open = false) {
  const list = ((r && r.no_app) || []).filter((x) => !open || x.here === false);          // (null: its disk sleeps here - not looked, so not «not here»)
  const t = (r && r.target) || {};
  if (!list.length || r.putback || r.swapped_by) return null;
  const share = r.kind === 'partner' ? String(t.unit).slice(6) : String(t.source);
  const snap = r.kind === 'partner' ? `partner:${r.id}:${t.unit}` : `kopia:${r.id}`;
  const part = el('div', 'rs-pv-part');
  part.append(el('div', 'rs-part-title', T('noapp.title', { n: list.length, share })), el('div', 'role', T('noapp.text', { share, when: date(r.finished || r.created) })));
  const box = el('div', 'box');
  list.forEach((x) => {
    const row = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name text', x.name));
    const meta = el('div', 'row-meta');
    meta.appendChild(copyCode(`/mnt/user/${share}/${x.name}`));
    if (x.here !== false) meta.appendChild(x.here ? chip(T('old.here'), 'quiet', T('noapp.here_hint')) : chip(T('old.unlooked'), 'quiet', T('old.unlooked_hint')));
    main.appendChild(meta);
    row.appendChild(main);
    const right = el('div', 'rs-right');
    right.appendChild(restoreButton(T('j.place_go'), { kind: 'files', path: `/mnt/user/${share}`, items: [x.name], snap }, T('rd.title.files', { what: `/mnt/user/${share}/${x.name}` })));
    row.appendChild(right);
    box.appendChild(row);
  });
  part.appendChild(box);
  if (r.no_app_more) part.appendChild(el('p', 'role', T('noapp.more', { share, max: r.no_app_more })));
  return part;
}
/** ... of every fetch still there, each folder once: from the newest that has it */
function noAppParts() {
  const seen = new Set();
  return (state.restores || []).map((r) => noAppPart({ ...r, no_app: (r.no_app || []).filter((x) => { const k = `${(r.target || {}).unit || (r.target || {}).source}/${x.name}`.replace(/^share:/, ''); return !seen.has(k) && seen.add(k); }) }, true)).filter(Boolean);
}

/** Earlier nights' packages, from the snapshots of the backup place's share - read when opened; and what Kopia keeps (1.72) */
function earlierPart(kind, p) {
  const key = `${kind}:${p.id}`;
  const det = keepFold(el('details', 'rs-how'), `earlier:${key}`);
  det.appendChild(el('summary', '', T('earlier.title', { n: state.place.snaps || 0 })));
  const out = el('div');
  det.appendChild(out);
  const show = () => {
    out.innerHTML = '';
    const v = versions.get(key);
    const kv = kopiaHolds(p) ? kopiaVersions.get(key) : null;
    if (!v || v.loading) { out.appendChild(el('p', 'role', Office.t('common.loading'))); return; }
    if (v.error) { out.appendChild(el('p', 'role', Office.errorText(v.error, ID))); return; }
    // the offsite ones in the same list, newest first: fetched first («Get from Kopia…»), then like any other
    const offsite = kv && kv.list ? kv.list.filter((c) => !kopiaFetched(c)).map((c) => ({ ...c, fetch: true })) : [];
    const all = [...v.list, ...offsite].sort((a, b) => (b.run_time || b.time || 0) - (a.run_time || a.time || 0));
    if (kv && kv.loading) {
      const w = el('p', 'role running');
      w.append(el('span', 'spin'), ' ', T('earlier.kopia_asking'));
      out.appendChild(w);
    } else if (kv && kv.error) out.appendChild(el('p', 'role', `${T('earlier.kopia_failed')} ${Office.errorText(kv.error, ID)}`));
    if (!all.length) { out.appendChild(el('p', 'role', T('earlier.none'))); return; }
    out.appendChild(el('p', 'role', T('earlier.text')));
    const box = el('div', 'box');
    all.forEach((x) => {
      if (x.fetch) { box.appendChild(kopiaVersionRow(kind, p, x)); return; }
      const row = el('div', 'row nocheck');
      const main = el('div', 'row-main');
      main.appendChild(el('div', 'row-name text', T('earlier.from', { when: date(x.run_time) })));
      const meta = el('div', 'row-meta');
      if (x.kopia) meta.appendChild(chip(T('earlier.kopia_chip'), 'ok', T('earlier.kopia_got_hint', { path: x.path })));
      // 1.99.8: a package of what Mr. Backupsy's first backup here found and moved aside (found-…) - no snapshot
      if (x.found) meta.appendChild(chip(T('chip.found'), 'quiet', T('chip.found_hint', { path: x.path })));
      else meta.appendChild(el('span', '', T(x.kopia ? 'earlier.kopia_snap' : 'earlier.snap', { when: date(x.time) })));
      const dbs = [...x.dumps, ...(x.sqlite || [])];
      if (dbs.length) meta.appendChild(el('span', '', dbs.map((d) => `${d.file.split('/').pop()} (${fmt.size(d.bytes)}, ${date(d.time)})`).join(', ')));
      meta.appendChild(copyCode(x.path));
      main.appendChild(meta);
      row.appendChild(main);
      const items = kind === 'app'
        ? [...x.dumps.map((d) => ({ text: T('earlier.restore_dump', { file: d.file.split('/').pop() }),
                                     act: () => restoreDialog({ kind: 'db', app: p.id, file: d.file, version: x.snap }, T('rd.title.db', { what: p.name, file: d.file.split('/').pop() })) })),
           ...[...new Set((x.sqlite || []).map((c) => c.container))].map((c) => ({ text: T('earlier.restore_sqlite', { name: c }),
                                     act: () => restoreDialog({ kind: 'sqlite', app: p.id, container: c, version: x.snap }, T('rd.title.sqlite', { what: c })) })),
           { text: T('earlier.restore_config'), act: () => restoreDialog({ kind: 'config', app: p.id, version: x.snap }, T('rd.title.config', { what: p.name })) }]
        : [{ text: T('earlier.restore_vm'), act: () => restoreDialog({ kind: 'vm', vm: p.id, version: x.snap }, T('rd.title.vm', { what: p.name })) }];
      const right = el('div', 'rs-right');
      const mb = button(T('earlier.restore'), 'small plain', (ev) => Office.menu(ev, items.map((it) => ({ ...it, disabled: !canRestore() }))));
      mb.dataset.own = '1';
      right.appendChild(mb);
      row.appendChild(right);
      box.appendChild(row);
    });
    out.appendChild(box);
  };
  det.ontoggle = async () => {
    if (!det.open) return;
    show();
    await versionsOf(kind, p);
    show();
    if (kopiaHolds(p)) {
      const kv = kopiaVersionsOf(kind, p);
      show();
      await kv;
      if (det.open) show();
    }
  };
  return det;
}

/** A package as Kopia keeps it, not fetched yet: «Get from Kopia…» brings that package alone into the restore folder */
function kopiaVersionRow(kind, p, x) {
  const row = el('div', 'row nocheck');
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', T('earlier.from', { when: date(x.run_time || x.time) })));
  const meta = el('div', 'row-meta');
  meta.appendChild(chip(T('earlier.kopia_chip'), 'ok', T('earlier.kopia_hint', { source: `${kopiaRoot()}/${x.source}` })));
  meta.appendChild(el('span', '', T('earlier.kopia_snap', { when: date(x.time) })));
  main.appendChild(meta);
  row.appendChild(main);
  const right = el('div', 'rs-right');
  right.appendChild(restoreButton(T('earlier.kopia_fetch'), { kind: 'kopia', source: x.source, snapshot: x.snapshot, path: x.path, mode: 'stage' },
    T('rd.title.kopia_pkg', { what: p.name, when: date(x.time) })));
  row.appendChild(right);
  return row;
}

/** The local snapshots of the folders an app or VM keeps its data in, and of whole shares it binds */
function snapshotsBlock(folders, shares, owner) {
  const all = [...folders, ...(shares || [])];
  const b = block(T('from_snapshots'), all.length ? T('snaps.text') : T('snaps.none'));
  all.forEach((f) => b.appendChild(unitPart(f, owner)));
  return b;
}

/** The share of a folder, when it is missing on this server: data can't come back before the user creates it */
function missingShare(owner, share) {
  const n = ((owner && owner.needs) || []).find((x) => x.share === share);
  return n && n.state === 'missing' ? n : null;
}

/** A folder (or a whole share) an app or VM keeps its data in: where it lies, its snapshots, «Restore…» */
function unitPart(f, owner) {
  const part = el('div', 'rs-part');
  const title = el('div', 'rs-part-title rs-folder');
  title.append(copyCode(f.path));
  if (f.whole) title.append(' ', chip(T('snaps.whole_chip'), 'quiet', T('snaps.whole_hint')));
  const pc = protChip(f);
  if (pc) title.append(' ', pc);
  if (!f.whole && !f.exists && !f.asleep) title.append(' ', chip(T('snaps.missing'), 'danger', T('snaps.missing_hint')));
  // from a moment of its snapshots, or from what Kopia brought back into its restore folder
  const fromKopia = (state.restores || []).some((r) => r.kind === 'kopia' && ['ok', 'warnings'].includes(r.result));
  if (owner && (f.snaps || f.asleep || fromKopia || f.usb)) {
    const b = restoreButton(T('files.button'), { kind: 'files', path: f.path }, f.whole ? T('rd.title.share', { share: f.share }) : T('rd.title.files', { what: f.path }));
    if (missingShare(owner, f.share)) {
      b.disabled = true;
      b.title = T('needs.missing_button', { share: f.share });
    }
    title.append(' ', b, ' ', browseButton({ path: f.path }, T('fb.title', { what: f.path })));
  }
  part.appendChild(title);
  if (f.whole) part.appendChild(el('div', 'role', T('snaps.whole', { share: f.share, names: andList(f.containers || []), n: (f.containers || []).length })));
  else if (f.containers && f.containers.length) part.appendChild(el('div', 'role', T('snaps.used_by', { names: f.containers.join(', ') })));
  (f.places || []).forEach((p) => {
    const line = el('div', 'rs-place');
    const where = p.dataset ? T('snaps.zfs', { base: p.base, dataset: p.dataset }) : T('snaps.base', { base: p.base, fs: p.fs || '?' });
    line.appendChild(el('span', 'rs-place-where', where));
    if (p.asleep) {
      line.appendChild(chip(T('snaps.asleep'), 'quiet', T('snaps.asleep_hint')));
      // a ZFS pool asleep: what he last saw of it (never a look now) — as of when, how many snapshots held it then
      if (p.kept && p.kept.looked) {
        const k = el('span', '', T('snaps.kept', { n: p.kept.count, when: fmt.relative(p.kept.looked) }));
        k.title = T('snaps.kept_hint', { when: fmt.date(p.kept.looked, true), newest: p.kept.newest ? fmt.date(p.kept.newest) : '–' });
        line.appendChild(k);
      }
    } else if (!p.count) line.appendChild(chip(T('snaps.zero'), 'warn', T('snaps.zero_hint', { fs: p.fs || '?' })));
    else line.appendChild(el('span', '', T('snaps.count', { n: p.count, when: date(p.latest && p.latest.time) })));
    if (p.own_dataset && !f.whole) line.appendChild(chip(T('snaps.own_ds'), 'quiet', T('snaps.own_ds_hint')));
    if ((p.inner || []).length) line.appendChild(chip(T('snaps.inner', { n: p.inner.length }), 'warn', T('snaps.inner_hint', { list: p.inner.join(', ') })));
    part.appendChild(line);
    if (p.latest && !inZfs(p.latest.path)) {
      const look = el('div', 'role rs-look');
      look.append(T('snaps.look'), ' ', copyCode(p.latest.path));
      part.appendChild(look);
    }
  });
  // snapshots of the share around it where it is only an empty place (2.0.1): not counted above, said why
  if (f.gaps) {
    const line = el('div', 'rs-place');
    line.appendChild(chip(T('snaps.gaps', { n: f.gaps }), 'warn', T(f.gaps_why === 'vm' ? 'snaps.gaps_hint_vm' : 'snaps.gaps_hint')));
    part.appendChild(line);
  }
  if (f.usb) part.appendChild(usbLine(f.usb));
  return part;
}

/** What the USB disks of plain files have of it (agent: rsfMark()): how many states, the newest - known with nothing mounted */
function usbLine(u) {
  const line = el('div', 'rs-place');
  line.appendChild(el('span', '', T('uf.has', { name: andList(u.disks), n: u.n, when: date(u.newest) })));
  if (!u.present) line.append(' ', chip(T('tg.unplugged'), 'warn', T('uf.plug_hint')));
  return line;
}

/** The shares an app or VM keeps its data in, as they are here — before data comes back they must be there */
function needsBlock(x) {
  const list = x.needs || [];
  if (!list.length) return null;
  const b = block(T('needs.title'), T('needs.text'));
  list.forEach((n) => b.appendChild(needLine(n)));
  return b;
}

function needLine(n) {
  const line = el('div', 'rs-need');
  const head = el('div', 'rs-place');
  const cls = { data: 'ok', empty: 'quiet', missing: 'danger', unknown: 'quiet' }[n.state] || 'quiet';
  head.append(el('code', '', n.share), ' ', chip(T('needs.' + n.state), cls, T('needs.' + n.state + '_hint')));
  line.appendChild(head);
  if (n.state === 'missing') {
    line.appendChild(el('div', 'role', T('needs.create', { share: n.share })));
    const odd = oddShare(n.share, n.old && n.old.primary);
    if (odd) line.appendChild(odd);
    oldSettingsLines(n).forEach((x) => line.appendChild(x));
  }
  return line;
}

/** The names Unraid 7.4's ⟦Add Share⟧ takes (ShareEdit.page); an old share, or one made by hand, can have another */
const unraidTakes = (name) => /^[A-Za-z][A-Za-z0-9._-]*$/.test(name) && !name.endsWith('.');
/** … and which Mr. Restori takes for a share at all (the agent's RS_SHARE_NAME) */
const restoriTakes = (name) => /^[\p{L}\p{N}_ .-]{1,64}$/u.test(name);

/**
 * The command that makes a share Unraid's own form refuses: a folder at the top of the pool the share lay on - where this
 * server has that one, else its first pool, else its first disk -, with the mode and owner Unraid gives a new share (a
 * plain mkdir as root would leave a share only root writes to). The user's command: the office never makes a share
 */
function shareCommand(name, primary) {
  const bases = state.bases || [];
  const base = bases.includes(primary) ? primary : (primary !== 'array' && bases.find((b) => !/^disk\d+$/.test(b))) || bases.find((b) => /^disk\d+$/.test(b)) || bases[0] || T('sh.ph_pool');
  const path = `/mnt/${base}/${name}`;
  const q = /["$`\\!]/.test(path) ? Office.kopiaBack.quote(path) : `"${path}"`;
  return `mkdir -m 777 ${q} && chown nobody:users ${q}`;
}

/** For a missing share whose name Unraid may refuse: the command to copy; none for an ordinary name */
function oddShare(name, primary) {
  if (unraidTakes(name)) return null;
  const p = el('div', 'role', T('sh.odd_command') + ' ');
  p.appendChild(asCommand(copyCode(shareCommand(name, primary))));
  return p;
}

/** A missing share's settings on the old server, from the package — information only: this server may have other pools */
function oldSettingsLines(n) {
  if (!n.old) return [el('div', 'role', T('needs.old_none'))];
  return [el('div', 'role', T('needs.old', { settings: oldSettingsText(n.old) })),
    el('div', 'role', (n.old.missing_pools || []).length ? T('needs.pools_missing', { names: n.old.missing_pools.join(', ') }) : T('needs.old_info'))];
}

function oldSettingsText(o) {
  const store = (s) => (s === 'array' ? T('needs.array') : s);
  const parts = [T('needs.o_primary', { name: store(o.primary) })];
  if (o.secondary) parts.push(T('needs.o_secondary', { name: store(o.secondary) }));
  if (o.mover) parts.push(T('needs.o_mover', o.mover === 'to_primary' ? { from: store(o.secondary), to: store(o.primary) } : { from: store(o.primary), to: store(o.secondary) }));
  parts.push(T('needs.o_allocator', { name: ['highwater', 'mostfree', 'fillup'].includes(o.allocator) ? T('needs.alloc_' + o.allocator) : o.allocator }));
  parts.push(['any', 'manual'].includes(o.split) ? T('needs.o_split_' + o.split) : T('needs.o_split', { level: o.split }));
  if (o.floor) parts.push(T('needs.o_floor', { size: fmt.size(o.floor) }));
  if ((o.include || []).length) parts.push(T('needs.o_include', { list: o.include.join(', ') }));
  if ((o.exclude || []).length) parts.push(T('needs.o_exclude', { list: o.exclude.join(', ') }));
  parts.push(T('needs.o_smb_' + (['yes', 'hidden'].includes(o.smb) ? o.smb : 'no')));
  if (o.smb === 'yes' || o.smb === 'hidden') parts.push(T('needs.o_security_' + (['secure', 'private'].includes(o.security) ? o.security : 'public')));
  parts.push(T('needs.o_nfs_' + (o.nfs === 'yes' ? 'yes' : 'no')));
  return parts.join(', ');
}

/** Where Kopia has an app or VM: its own source, or its share's */
function kopiaBlock(sources) {
  const b = block(T('from_kopia'), sources.length ? T('kp.text') : T('kp.none'));
  sources.forEach((s) => {
    const line = el('div', 'rs-place');
    line.append(copyCode(`${kopiaRoot()}/${s.source}`), ' ');
    line.appendChild(el('span', '', T('kp.covers_' + (s.own && s.covers === 'package' ? 'own_package' : s.covers || (s.own ? 'all' : 'data')), { list: ownHolds(s) })));
    line.appendChild(s.last ? chip(T('chip.kopia', { when: fmt.relative(s.last) }), 'ok', fmt.date(s.last)) : chip(T('chip.kopia_never'), 'warn', T('chip.kopia_never_hint')));
    // 1.72: straight into that source's snapshots — browsed, a folder or a file of it, or all of it; the source's own
    // «Restore…», as on the Offsite tile (the restore matrix's gap 9: one hop, never the general guide first)
    if (kopia().restore && (s.own || s.covers !== 'package')) {      // its own source: whatever it holds (4051377a)
      const go = button(T('kr.button'), 'small', () => kopiaDialog(s.source, `${kopiaRoot()}/${s.source}`));
      go.dataset.own = '1';
      go.disabled = !canRestore() || !kopia().running;
      line.append(' ', go);
    }
    b.appendChild(line);
  });
  if (sources.length) {
    // with a restore folder the buttons above are the way; the guide is the way by hand (KopiaUI) — without one, it is
    // the way, and says how to map a folder
    const go = el('a', '', T(kopia().restore ? 'kp.guide_hand' : 'kp.guide'));
    go.href = '#/restore';
    go.onclick = (e) => { e.preventDefault(); openSection('kopia'); };
    const p = el('p', 'role');
    p.appendChild(go);
    b.appendChild(p);
  }
  return b;
}

// ------------------------------------------------------------------ from a partner (the restore matrix's gap 8)
/** The pulls of this unit from this partner that are still here (done, not put back, not swapped in): their journal rows, newest first */
const pullsOf = (pair, unit) => (state.restores || []).filter((r) => r.kind === 'partner' && ['ok', 'warnings'].includes(r.result) && !r.putback
  && r.target && r.target.pair === pair && r.target.unit === unit && !r.swapped_by);
/** ... the one of the newest moment there is (2.0.2: never an earlier copy's, nor an older moment's, taken for it); null: not fetched */
function pulledOf(pair, unit) {
  const n = partnerNewest(pair, unit);
  return pullsOf(pair, unit).find((r) => !n || (r.target.snap === n.name && (r.target.old || null) === (n.old || null))) || null;
}
/** Which moment a pull is, in words: its time, and that it is out of an earlier copy */
function pullMoment(r) {
  const u = ((partnerOf(r.target.pair) || {}).units || []).find((x) => x.unit === r.target.unit) || {};
  const from = r.target.old ? ((u.old || []).find((o) => o.stamp === r.target.old) || {}).snaps : u.snaps;
  const s = (from || []).find((x) => x.name === r.target.snap);
  const m = /(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)$/.exec(r.target.snap || '');
  const when = s ? date(s.creation) : m ? date(new Date(+m[1], m[2] - 1, +m[3], +m[4], +m[5]).getTime() / 1000) : r.target.snap || '';
  return T(r.target.old ? 'pa.moment_old' : 'pa.moment', { when });
}

/** The newest moment in the partner's earlier copies of a unit, with the copy it lies in (`old`); null: none */
function oldNewest(u) {
  const o = (u && u.old || []).find((x) => (x.snaps || []).length);
  return o ? { ...o.snaps[0], old: o.stamp } : null;
}
/** What to ask the partner for a moment: an earlier copy's by its stamp */
const askOf = (pair, unit, s) => ({ kind: 'partner', pair, unit, snap: s.name, ...(s.old ? { old: s.old } : {}) });
/** The chip's words where only an earlier copy is left there (rspChips(): n 0) */
const onlyOldAt = (c) => T('pt.only_old_at', { name: c.name, unit: unitLabel(c.unit), when: date((c.old || {}).newest) });

/** The newest moment a partner has of a unit: its copy's, else - only an earlier copy is left (2.0.2) - the newest one's in that, with `old` */
function partnerNewest(pair, unit) {
  const p = partnerOf(pair);
  const u = p && (p.units || []).find((y) => y.unit === unit);
  return (u && u.snaps && u.snaps[0]) || oldNewest(u);
}

/** A small action button of his (off while he can't restore) */
function actButton(text, act) {
  const b = button(text, 'small', act);
  b.dataset.own = '1';
  b.disabled = !canRestore();
  if (b.disabled) b.title = runningJob() ? T('rd.wait_restore') : otherHolder() ? T('notice.busy_' + otherHolder()) : '';
  return b;
}

/**
 * «From a partner» in an app's or VM's row: per partner unit its data lies in — what is kept there; pulled already: its
 * folders back on that moment; else «Fetch from <partner>…» (the whole unit comes — said in the dialog first). Then its
 * package: in the backup place at the partner, pulled on its own (then «Earlier backups» offers it).
 */
function partnerPart(x, kind) {
  const list = x.at_partner || [];
  const places = partners().filter((p) => partnerNewest(p.id, 'place'));
  if (!list.length && !places.length) return null;
  const b = block(T('from_partner'), T(kind === 'vm' ? 'pa.text_vm' : 'pa.text'));
  list.forEach((c) => {
    const line = el('div', 'rs-place');
    line.appendChild(el('span', '', c.n ? T('pa.line', { name: c.name, unit: unitLabel(c.unit), n: c.n, when: date(c.newest) }) : onlyOldAt(c)));
    const pulls = pullsOf(c.id, c.unit), pulled = pulls[0];
    // swapped in as its share (gap 6): that copy is the share now — nothing to fetch or place
    const swapped = !pulled && (state.restores || []).find((r) => r.kind === 'partner' && r.swapped_by && !r.putback && r.target
      && r.target.pair === c.id && r.target.unit === c.unit);
    const swap = swapped && (state.restores || []).find((r) => r.id === swapped.swapped_by);
    if (swapped) line.append(' ', chip(T('pa.swapped', { when: date((swap && (swap.finished || swap.started)) || swapped.finished) }), 'ok', T('j.swapped', { share: String(c.unit).slice(6) })));
    else {
      // each says which moment it is; the newest one is offered as long as it isn't among them (2.0.2)
      pulls.forEach((r) => line.append(' ', chip(T('pa.pulled', { when: date(r.finished) }), 'ok', T('pa.pulled_hint', { name: c.name })), ' ', el('span', 'role', pullMoment(r)),
        ' ', actButton(T('files.button'), () => placesFor(r, kind, x.id))));
    }
    if (!swapped && !pulledOf(c.id, c.unit) && partnerNewest(c.id, c.unit)) line.append(' ', actButton(T('pa.fetch', { name: c.name }), () => partnerFetch(x, kind, c)));
    const all = el('a', '', T('sh.partner_all'));
    all.href = `#/${ID}/partner:${c.id}`;
    all.onclick = (e) => { e.preventDefault(); openSection('partner:' + c.id); };
    line.append(' ', oldAt(c), ' ', all);
    b.appendChild(line);
  });
  places.forEach((p) => {
    const line = el('div', 'rs-place');
    if (pulledOf(p.id, 'place')) line.appendChild(el('span', '', T('pa.package_pulled', { name: p.name })));
    else {
      const snap = partnerNewest(p.id, 'place');
      line.append(el('span', '', T('pa.package', { name: p.name })), ' ',
        restoreButton(T('pa.place_fetch'), askOf(p.id, 'place', snap),
          T('rd.title.partner', { what: unitLabel('place'), name: p.name, when: date(snap.creation) })));
    }
    b.appendChild(line);
  });
  return b;
}

/** 2.0.2: earlier copies of a unit at its partner, said in the row that offers the newest one (the way there: the link after it) */
const oldAt = (c) => (c.old && c.n ? chip(T('pt.old_n', { n: c.old.n }), 'warn', T('sh.partner_old', { name: c.name, when: date(c.old.newest) })) : '');
/** What a pull brings, said before it starts (gap 8): the partner sends whole units — a share with every folder in it */
function fetchLead(x, c) {
  const snap = (c.snap && ((((partnerOf(c.id) || {}).units || []).find((u) => u.unit === c.unit) || {}).snaps || []).find((x) => x.name === c.snap)) || partnerNewest(c.id, c.unit) || {};
  const params = { unit: unitLabel(c.unit), size: fmt.size(snap.referenced || 0), name: c.name, when: date(snap.creation) };
  const box = el('div', 'rs-fetch-lead');
  box.appendChild(el('p', 'callout', String(c.unit).startsWith('share:') ? T('pa.whole', { ...params, what: x.name }) : T('pa.whole_own', params)));
  return box;
}

/** «Fetch from <partner>…»: the pull of the unit's newest moment — then, once it is here, its folders' restore opens */
function partnerFetch(x, kind, c) {
  const snap = partnerNewest(c.id, c.unit);
  if (!snap) { openSection('partner:' + c.id); return; }
  restoreDialog(askOf(c.id, c.unit, snap),
    T('rd.title.partner', { what: unitLabel(c.unit), name: c.name, when: date(snap.creation) }), { lead: fetchLead(x, c), then: { kind, id: x.id } });
}

/** The folders of one app or VM among what a restore brought back (placesBack) */
function ownerPlaces(r, kind, id) {
  const o = (kind === 'vm' ? vms() : apps()).find((y) => y.id === id);
  if (!o) return [];
  const mine = new Set([...(o.folders || []), ...(o.shares || [])].map((f) => f.path));
  return placesBack(r).filter((u) => mine.has(u.path));
}

/** After a pull for an app or VM: its folders' restore on that moment — one opens at once, several are offered */
function placesFor(r, kind, id) {
  const list = ownerPlaces(r, kind, id);
  const o = (kind === 'vm' ? vms() : apps()).find((y) => y.id === id);
  if (!list.length || !o) {
    // never a click without an answer (2.0.1, F19): which folder isn't told, so the copy itself is shown
    Office.toast(T('pa.then_none', { what: o ? o.name : id }), true);
    if (r) openJournal(r.id);
    return;
  }
  if (list.length === 1) {
    const u = list[0];
    restoreDialog({ kind: 'files', path: u.path, snap: u.snap }, u.whole ? T('rd.title.share', { share: u.path.split('/')[3] }) : T('rd.title.files', { what: u.path }));
    return;
  }
  Office.dialog({ title: T('pa.then_title', { what: o.name }), body: placesPart(r, list), wide: true, buttons: [{ text: Office.t('common.close') }] });
}

/** What the apps keep themselves (Emby's plugin, Jellyfin, Plex, Immich) - a second way back */
function ownBlock(a) {
  const b = block(T('own.title'), T('own.text'));
  // the package's word is from the old server: its folder may not be back yet (2.0.1, F37)
  const gone = (p) => [...(a.folders || []), ...(a.shares || [])].find((f) => !f.exists && !f.asleep && (p === f.path || String(p).startsWith(f.path + '/')));
  const items = a.own_backups.map((o) => [T('own.kind.' + o.kind), copyCode(o.path), ' ',
    el('span', 'role', o.asleep ? T('own.asleep') : gone(o.path) ? T('own.not_here', { path: gone(o.path).path }) : o.files ? T('own.files', { n: o.files, when: fmt.relative(o.newest) }) : T('own.empty')),
    el('div', 'role', T('own.how.' + o.kind))]);
  b.appendChild(dl(items));
  return b;
}

// ------------------------------------------------------------------ VMs
function vmsSection() {
  const list = vms();
  const s = sectionBox(T('vms'), T('vms_sub'), list.length > 1 ? unfoldAll() : null, { place: 'vms' });
  if (!state.vm_service) s.appendChild(el('p', 'callout', T('vm.service_off')));
  const lv = state.server && state.server.libvirt;
  if (lv) s.appendChild(vmAllFold(lv));
  if (!list.length) { s.appendChild(noPackages('vms')); return s; }
  const metas = new Map(list.map((v) => [v, vmMeta(v)]));
  const fits = barRows(s, 'vms', list, (v) => [v.name, v.id, metas.get(v).textContent], (v) => v.state === 'missing');
  const box = el('div', 'box');
  fits.forEach((v) => box.appendChild(vmRow(v, metas.get(v))));
  if (!fits.length) box.appendChild(noFit());
  s.appendChild(box);
  return s;
}

/**
 * All of libvirt.img back from its archive (the restore matrix's gap 7): what it replaces said first (every VM definition
 * and network), the VM service off in Unraid (the user), then he swaps the image for a copy with the archive in it — the
 * old one aside, «Put back» possible —, the VM service on again; the way by hand in a terminal folded below
 */
function vmAllFold(a) {
  const img = state.libvirt_img || '/mnt/user/system/libvirt/libvirt.img';
  const off = !state.vm_service;
  const go = restoreButton(T('vm.all_button'), { kind: 'libvirt' }, T('rd.title.libvirt', { when: date(state.server.libvirt_time) }));
  if (!off) { go.disabled = true; go.title = T('vm.all_wait_off'); }
  const s2 = rstep(T('vm.all_2_office'), T(off ? 'vm.all_2_text' : 'vm.all_2_wait', { file: img }));
  const act = el('div', 'rs-act');
  act.appendChild(go);
  s2.appendChild(act);
  return fold('vm.all', T('vm.all', { when: date(state.server.libvirt_time), size: fmt.size(state.server.libvirt_bytes || 0) }),
    el('p', 'role', T('vm.all_text', { file: a })),
    el('p', 'callout warn', T('vm.all_replaces', { when: date(state.server.libvirt_time) })),
    rstep(T('vm.all_1'), T('vm.all_1_text')),
    s2,
    rstep(T('vm.all_3'), T('vm.all_3_text')),
    fold('vm.all_hand', T('vm.all_hand'),
      rstep(T('vm.all_2'), null, `mkdir -p /tmp/libvirt-img && mount -o loop ${q(img)} /tmp/libvirt-img && tar -xzf ${q(a)} -C /tmp/libvirt-img --strip-components=1 && umount /tmp/libvirt-img`)));
}

function vmStateChip(v) {
  if (v.state === null || v.state === undefined) return chip(T('vm.unknown'), 'quiet', T('vm.unknown_hint'));
  if (v.state === 'missing') return chip(T('vm.missing'), 'danger', T('vm.missing_hint'));
  return chip(v.state === 'running' ? T('vm.running') : v.state === 'shut off' ? T('vm.off') : v.state, v.state === 'running' ? 'ok' : '', T('vm.state_hint'));
}

/** Is the VM here? (the VM service off: nobody knows) */
const vmHere = (v) => v.state !== null && v.state !== undefined && v.state !== 'missing';

function vmMeta(v) {
  const meta = el('div', 'row-meta');
  meta.appendChild(vmStateChip(v));
  const first = vmHere(v) ? null : firstChip(v);
  if (first) meta.appendChild(first);
  rowChips(meta, v, v.tpm ? [chip(T('vm.tpm'), 'quiet', T('vm.tpm_hint'))] : [], []);
  const drilled = Office.restoreDrill && Office.restoreDrill.appChip('vm', v.id);
  if (drilled) meta.appendChild(drilled);
  return meta;
}

function vmRow(v, meta) {
  return unfoldingRow('vm:' + v.id, v.name, meta || vmMeta(v), () => vmDetail(v));
}

function vmDetail(v) {
  const box = el('div');
  box.appendChild(dl([
    [T('d.package'), copyCode(v.path), ' · ', date(v.time)],
    v.disks.length ? [T('d.disks'), v.disks.map((d) => (d.snapshot ? `${d.source} (${d.snapshot})` : d.source)).join(', ')] : null,
    v.hostdev ? [T('d.hostdev'), T('vm.hostdev', { n: v.hostdev })] : null,
  ]));
  // not here, or nobody knows (the VM service off), on a new server: its disks first, then its definition
  const first = firstBack() && !vmHere(v);
  const needs = needsBlock(v);
  if (first) {
    if (needs) box.appendChild(needs);
    const d = block(`1. ${T('first.disks')}`);
    d.appendChild(dataBlock(null, v, false));
    const out = v.disks.filter((x) => !v.folders.some((f) => `${x.source.replace(/^\/mnt\/[^/]+\//, '/mnt/user/')}/`.startsWith(f.path + '/')));
    if (out.length) d.appendChild(el('p', 'role', T('first.disks_out', { list: out.map((x) => x.source).join(', ') })));
    box.appendChild(d);
  } else if (firstBack()) box.appendChild(dataBlock(T('from_kopia'), v, true));
  const b = block(first ? `2. ${T('first.definition')}` : T('from_package', { when: date(v.time) }), v.stale ? T('chip.stale_hint', { when: date(v.time) }) : null);
  if (first && !state.vm_service) b.appendChild(el('p', 'role', T('first.vm_service')));
  const files = el('div', 'rs-files');
  const add = (text, hint) => {
    const line = el('div', 'rs-file');
    line.append(el('code', '', text));
    if (hint) line.append(el('span', 'role', hint));
    files.appendChild(line);
  };
  if (v.xml) add(v.xml, T('vm.f_xml'));
  v.nvram.forEach((n) => add(`nvram/${n}`, /S\d{14}_VARS/.test(n) ? T('vm.f_nvram_snap') : T('vm.f_nvram')));
  if (v.tpm) add(`tpm/${v.uuid}/`, T('vm.f_tpm'));
  if (v.snapshotdb) add('snapshotdb/snapshots.db', T('vm.f_snapdb'));
  b.appendChild(files);
  if (v.xml) {
    const p = el('div', 'rs-part rs-act');
    p.append(restoreButton(T('vm.button'), { kind: 'vm', vm: v.id }, T('rd.title.vm', { what: v.name })), ' ', el('span', 'role', T('vm.button_hint')));
    b.appendChild(p);
  }
  b.appendChild(vmCommands(v));
  b.appendChild(earlierPart('vm', v));
  box.appendChild(b);
  if (first) {
    const s = block(`3. ${T('first.vm_start')}`);
    s.appendChild(el('p', 'role', T('after.vm_start', { name: v.name })));
    box.appendChild(s);
  } else if (needs) box.appendChild(needs);
  if (!first || v.folders.some((f) => f.snaps || f.asleep)) box.appendChild(snapshotsBlock(v.folders, [], v));
  if (kopia().enabled) box.appendChild(kopiaBlock(v.kopia));
  const pa = partnerPart(v, 'vm');
  if (pa) box.appendChild(pa);
  return box;
}

/** A single VM back from its package: NVRAM and TPM state into libvirt, then define it - also one that is gone */
function vmCommands(v) {
  const p = v.path;
  const snapVars = v.nvram.filter((n) => /S\d{14}_VARS/.test(n));
  const cmds = [];
  v.nvram.filter((n) => !/S\d{14}_VARS/.test(n)).forEach((n) => cmds.push(`cp -a ${q(`${p}/nvram/${n}`)} /etc/libvirt/qemu/nvram/`));
  if (v.tpm && v.uuid) cmds.push(`mkdir -p /etc/libvirt/qemu/swtpm/tpm-states && cp -a ${q(`${p}/tpm/${v.uuid}`)} /etc/libvirt/qemu/swtpm/tpm-states/`);
  if (v.xml) cmds.push(`virsh define ${q(`${p}/${v.xml}`)}`);
  if (v.autostart) cmds.push(`virsh autostart ${q(v.name)}`);
  const how = fold(`vm:${v.id}`, T('vm.one', { name: v.name }),
    el('p', 'role', T('vm.one_text', { name: v.name, when: date(v.time) })),
    cmds.length ? codeBlock(cmds.join('\n')) : null,
    el('p', 'role', [v.state === null || v.state === undefined ? T('vm.one_unknown') : vmHere(v) ? T('vm.one_after') : '', v.tpm ? T('vm.one_tpm') : ''].filter(Boolean).join(' ')));
  if (v.disks.length) how.appendChild(el('p', 'role', T('vm.disks', { list: v.disks.map((d) => (d.snapshot ? `${d.source} (${d.snapshot})` : d.source)).join(', ') })));
  // Unraid's own VM snapshots (a chain of disk files): their list and UEFI variables, only if that chain comes back too
  if (v.snapshotdb || snapVars.length) {
    const more = [];
    if (v.snapshotdb) more.push(`mkdir -p ${q(`/etc/libvirt/qemu/snapshotdb/${v.name}`)} && cp -a ${q(`${p}/snapshotdb/.`)} ${q(`/etc/libvirt/qemu/snapshotdb/${v.name}/`)}`);
    snapVars.forEach((n) => more.push(`cp -a ${q(`${p}/nvram/${n}`)} /etc/libvirt/qemu/nvram/`));
    how.append(el('p', 'role', T('vm.snaps')), codeBlock(more.join('\n')));
  }
  return how;
}

// ------------------------------------------------------------------ shares (1.72)
/**
 * Every share, not only those an app binds whole (the restore matrix's gap 1): its local snapshots — the whole share
 * back (what is there goes aside first) or folders at its top, in step 4's dialog —, its Kopia source (browsed, one
 * file or folder or all of it) and its units at partners (pulled beside, then a moment of the share)
 */
function sharesSection() {
  const list = sharesBack();
  const s = sectionBox(T('shares'), T('shares_sub'), list.length > 1 ? unfoldAll() : null, { place: 'shares' });
  if (!list.length) { s.appendChild(el('p', 'empty', T('shares_none'))); return s; }
  const metas = new Map(list.map((x) => [x, shareMeta(x)]));
  const fits = barRows(s, 'shares', list, (x) => [x.name, metas.get(x).textContent], (x) => !x.exists);
  const box = el('div', 'box');
  fits.forEach((x) => box.appendChild(unfoldingRow('share:' + x.name, x.name, metas.get(x), () => shareDetail(x))));
  if (!fits.length) box.appendChild(noFit());
  s.appendChild(box);
  s.appendChild(el('p', 'role rs-foot', T('shares_foot')));
  return s;
}

function shareMeta(x) {
  const meta = el('div', 'row-meta');
  if (!x.exists) meta.appendChild(chip(T('sh.missing_chip'), 'danger', T('sh.missing_hint', { share: x.name })));
  if (x.fill) meta.appendChild(chip(T('sh.fill_chip'), 'danger', T('j.fill_open', { path: x.fill.path })));
  const snaps = snapsChip([x]);
  if (snaps && x.exists) meta.appendChild(snaps);
  const kc = x.kopia ? kopiaChip([{ ...x.kopia, covers: 'data' }], ['data']) : null;
  if (kc) meta.appendChild(kc);
  (x.at_partner || []).forEach((c) => meta.appendChild(atPartnerChip(c)));
  if (x.usb) meta.appendChild(chip(T('sh.usb_chip', { when: fmt.relative(x.usb.newest) }), 'ok', T('uf.has', { name: andList(x.usb.disks), n: x.usb.n, when: date(x.usb.newest) })));
  const not = notAtTicket(), lay = not && not.shares.find((s) => s.name === x.name);
  if (lay) meta.appendChild(chip(T('sh.not_at', { name: not.names }), 'warn', layText(lay, not.of)));
  if (x.pulled) meta.appendChild(chip(T('sh.pulled_chip', { n: x.pulled }), 'quiet', T('sh.pulled_hint')));
  const pc = protChip(x);
  if (pc) meta.appendChild(pc);
  if ((x.whole_of || []).length) meta.appendChild(chip(T('sh.whole_of', { names: x.whole_of.join(', ') }), 'quiet', T('sh.whole_of_hint')));
  return meta;
}

/** Was something of this share brought back by Kopia (a moment of it in step 4's dialog)? */
function shareFromKopia(x) {
  return (state.restores || []).some((r) => r.kind === 'kopia' && ['ok', 'warnings'].includes(r.result) && r.target
    && (r.target.path ? String(r.target.live || '').startsWith(`${x.path}/`) : r.target.source === x.name || String(r.target.source || '').startsWith('.')));
}

/** A share's data out of Kopia on a new server, by the old server's settings: the ready command, or why there is none */
function shareFirst(x) {
  const b = block(T('from_kopia'));
  const off = x.offsite || [];
  const say = (key) => b.appendChild(el('p', 'role', T(key, { share: x.name, path: x.path })));
  if (x.offsite_whole === false) { say('ob.not_whole'); return b; }
  if (!off.length) { say((x.folders_of || []).length || (x.vms || []).length ? 'ob.share_units' : 'ob.share_none'); return b; }
  say('ob.where');
  b.append(...offsiteCommands(off), ...offsiteNeeds(off));
  say('ob.share_part');
  const one = T('ob.ph_folder');
  const single = [{ source: off[0].source, path: one, to: `${x.name}/${one}` }];
  b.append(...offsiteCommands(single), offsiteTrouble(`share:${x.name}`, single));
  return b;
}

function shareDetail(x) {
  const box = el('div');
  if (!x.exists) {
    box.appendChild(el('p', 'callout warn', T('sh.missing', { share: x.name })));
    const odd = oddShare(x.name, x.old && x.old.primary);
    if (odd) box.appendChild(odd);
    oldSettingsLines({ old: x.old }).forEach((l) => box.appendChild(l));
  }
  const users = [...(x.whole_of || []), ...(x.folders_of || [])];
  if (users.length || (x.vms || []).length) {
    box.appendChild(el('p', 'role', [users.length ? T('sh.used_by', { names: users.join(', ') }) : '', (x.vms || []).length ? T('sh.vms', { names: x.vms.join(', ') }) : '']
      .filter(Boolean).join(' ')));
  }
  if (x.fill) box.appendChild(fillOpenNote(x.fill));
  if (firstBack()) box.appendChild(shareFirst(x));
  // local: the whole share, or folders at its top (step 4's dialog, the share its owner)
  const usbOnly = !x.snaps && !x.asleep && x.usb && !x.pulled && !shareFromKopia(x);
  const b = block(T(usbOnly ? 'from_usb' : 'from_snapshots'), x.snaps ? T('sh.snaps_text') : x.asleep ? T('sh.snaps_asleep') : usbOnly ? T('sh.snaps_usb') : x.pulled || shareFromKopia(x) ? T('sh.snaps_other') : T('sh.snaps_none'));
  const part = unitPart({ ...x, whole: false, containers: [], exists: x.exists }, null);
  const can = x.exists && (x.snaps || x.asleep || x.pulled || x.usb || shareFromKopia(x));
  if (can) {
    const t = part.querySelector('.rs-part-title');
    t.append(' ', restoreButton(T('sh.whole'), { kind: 'files', path: x.path, mode: 'swap' }, T('rd.title.share', { share: x.name })),
      ' ', restoreButton(T('sh.folders'), { kind: 'files', path: x.path, items: [] }, T('rd.title.share_part', { share: x.name })),
      ' ', browseButton({ path: x.path }, T('fb.title', { what: x.name })));
  }
  b.appendChild(part);
  if (can) b.appendChild(el('p', 'role', T('sh.ways')));
  box.appendChild(b);
  if (kopia().enabled) box.appendChild(shareKopiaBlock(x));
  if ((x.at_partner || []).length) box.appendChild(sharePartnerBlock(x));
  return box;
}

/** Offsite: the share's Kopia source — browsed in Kopia's dialog (a file, a folder or all of it) */
function shareKopiaBlock(x) {
  const k = kopia();
  const b = block(T('from_kopia'), x.kopia ? T('sh.kopia_text') : T('sh.kopia_none', { mode: T('sh.mode.' + (['off', 'snapshot', 'kopia'].includes(x.mode) ? x.mode : 'other')) }));
  if (!x.kopia) return b;
  const line = el('div', 'rs-place');
  line.append(copyCode(`${kopiaRoot()}/${x.kopia.source}`), ' ');
  line.appendChild(x.kopia.last ? chip(T('chip.kopia', { when: fmt.relative(x.kopia.last) }), 'ok', fmt.date(x.kopia.last)) : chip(T('chip.kopia_never'), 'warn', T('chip.kopia_never_hint')));
  if (k.restore) {
    const go = button(T('sh.kopia_button'), 'small', () => kopiaDialog(x.kopia.source, `${kopiaRoot()}/${x.kopia.source}`));
    go.dataset.own = '1';
    go.disabled = !canRestore() || !k.running || !x.exists;
    if (!k.running) go.title = T('kg.container_stopped', { name: k.container || 'kopia', root: kopiaRoot() });
    line.append(' ', go);
  }
  b.appendChild(line);
  if (!k.restore) b.appendChild(el('p', 'role', `${T('kr.none')} ${T('kr.how', { name: k.container || 'kopia' })}`));
  return b;
}

/** At a partner: the share's unit there — pulled beside (the existing pull), then a moment of the share above */
function sharePartnerBlock(x) {
  const b = block(T('sh.partner_title'), T('sh.partner_text'));
  (x.at_partner || []).forEach((c) => {
    const p = partnerOf(c.id);
    const u = p && (p.units || []).find((y) => y.unit === c.unit);
    const newest = u && partnerNewest(c.id, c.unit);
    const line = el('div', 'rs-place');
    line.appendChild(el('span', '', c.n ? T('sh.partner_line', { name: c.name, n: c.n, when: date(c.newest) }) : onlyOldAt(c)));
    if (newest) {
      line.append(' ', restoreButton(T('sh.partner_pull', { name: c.name }), askOf(c.id, c.unit, newest),
        T('rd.title.partner', { what: unitLabel(c.unit), name: c.name, when: date(newest.creation) })));
    }
    const all = el('a', '', T('sh.partner_all'));
    all.href = `#/${ID}/partner:${c.id}`;
    all.onclick = (e) => { e.preventDefault(); openSection('partner:' + c.id); };
    line.append(' ', oldAt(c), ' ', all);
    b.appendChild(line);
    // pulled beside it already: it can become the share (gap 6) — the old dataset aside, put back possible
    pullsOf(c.id, c.unit).filter(swappable).forEach((pulled) => {
      const sw = el('div', 'rs-place');
      sw.append(el('span', '', T('sh.partner_pulled', { name: c.name, when: date(pulled.finished) })), ' ', el('span', 'role', pullMoment(pulled)), ' ',
        restoreButton(T('j.swap'), { kind: 'partner_swap', id: pulled.id }, T('rd.title.swap', { share: x.name, name: c.name })));
      b.appendChild(sw);
    });
  });
  return b;
}

// ------------------------------------------------------------------ databases
/**
 * Every database dump and media server's database copy in the apps' packages, per app, as the packages list them.
 * A dump is one entry (MariaDB: one database; Postgres and MongoDB: the whole server); the SQLite copies of one
 * container are one entry — they go back together (kind sqlite restores all of them).
 */
function dbGroups(list = apps()) {
  return list.map((a) => {
    const items = (a.dumps || []).map((d) => ({ kind: 'db', key: `db:${a.id}:${d.file}`, engine: d.type === 'mariadb' && d.client === 'mysql' ? 'mysql' : d.type,
      db: d.db || null, file: d.file, container: d.container, bytes: d.bytes || 0, time: d.time || null, kept: !!d.kept, dump: d }));
    const servers = new Map();
    (a.sqlite || []).forEach((x) => { if (!servers.has(x.container)) servers.set(x.container, []); servers.get(x.container).push(x); });
    servers.forEach((copies, c) => items.push({ kind: 'sqlite', key: `sq:${a.id}:${c}`, engine: 'sqlite', container: c, copies,
      bytes: copies.reduce((s, x) => s + (x.bytes || 0), 0), time: Math.max(0, ...copies.map((x) => x.time || 0)) || null,
      kept: copies.some((x) => x.kept), checked: copies.every((x) => x.check === 'ok') }));
    return { app: a, items };
  }).filter((g) => g.items.length);
}

/** An entry as the list names it: the engine and the database (a whole server's dump: all databases; SQLite: the files) */
function dbName(x) {
  const name = x.kind === 'sqlite' ? x.copies.map((c) => c.source.split('/').pop()).join(', ') : x.db || T('dbs.all');
  return T('dbs.name', { engine: T('dbs.engine.' + x.engine), name });
}

/** What «Restore…» asks for: the existing plans (db: one dump; sqlite: all copies of one server), optionally an earlier night's */
const dbRequest = (a, x, version) => ({ ...(x.kind === 'db' ? { kind: 'db', app: a.id, file: x.file } : { kind: 'sqlite', app: a.id, container: x.container }),
  ...(version ? { version } : {}) });
const dbTitle = (a, x) => (x.kind === 'db' ? T('rd.title.db', { what: a.name, file: x.file.split('/').pop() }) : T('rd.title.sqlite', { what: x.container }));

/** An entry's signature: the night(s) its files come from — an earlier night with the same is the same copy */
const dbSig = (files) => files.map((f) => `${f.file}@${f.time || 0}`).sort().join(',');

/**
 * The earlier nights' copies of one entry, from the package's versions (newest snapshot first): each night's copy
 * once, never the one listed (a snapshot taken after a night without a new dump holds the same)
 */
function earlierOf(list, x) {
  const seen = new Set([dbSig(x.kind === 'db' ? [x] : x.copies)]);
  const out = [];
  (list || []).forEach((v) => {
    const files = x.kind === 'db' ? (v.dumps || []).filter((d) => d.file === x.file) : (v.sqlite || []).filter((c) => c.container === x.container);
    const sig = dbSig(files);
    if (!files.length || seen.has(sig)) return;
    seen.add(sig);
    out.push({ snap: v.snap, snap_time: v.time, time: Math.max(0, ...files.map((f) => f.time || 0)) || null, bytes: files.reduce((s, f) => s + (f.bytes || 0), 0),
      path: x.kind === 'db' ? `${v.path}/${x.file}` : `${v.path}/db` });
  });
  return out;
}

function dbsSection() {
  const groups = dbGroups();
  const n = groups.reduce((s, g) => s + g.items.length, 0);
  const s = sectionBox(T('dbs'), T('dbs_sub'), n > 1 ? unfoldAll() : null, { place: 'dbs' });
  if (!groups.length) { s.appendChild(noPackages('dbs')); return s; }
  // the bar over every entry; a group keeps its head over the entries that fit (its app's name counts for each)
  const all = groups.flatMap((g) => g.items.map((x) => ({ g, x, meta: dbMeta(g.app, x) })));
  const fits = new Set(barRows(s, 'dbs', all, (r) => [r.g.app.name, dbName(r.x), r.x.container, r.x.file, r.meta.textContent], (r) => r.g.app.present === false));
  const box = el('div', 'box');
  groups.forEach((g) => {
    const rows = all.filter((r) => r.g === g && fits.has(r));
    if (!rows.length) return;
    box.appendChild(dbHead(g.app));
    rows.forEach((r) => box.appendChild(dbRow(g.app, r.x, r.meta)));
  });
  if (!fits.size) box.appendChild(noFit());
  s.appendChild(box);
  return s;
}

/** The app as a tinted subheading: its name, gone or stale, and the way to its own row */
function dbHead(a) {
  const h = el('div', 'rs-subhead rs-dbhead');
  h.appendChild(el('span', '', a.name));
  if (a.present === false) h.appendChild(chip(T('chip.gone'), 'danger', T('chip.gone_hint')));
  if (a.stale) h.appendChild(chip(T('result.stale'), 'warn', T('chip.stale_hint', { when: date(a.time) })));
  const go = el('a', 'rs-dbhead-link', T('dbs.to_app'));
  go.href = '#/restore';
  go.onclick = (e) => { e.preventDefault(); openApp(a.id); };
  h.appendChild(go);
  return h;
}

/** «Apps» with the app's row unfolded and in view (the bar's filter cleared: it could hide that row) */
function openApp(id) {
  expanded.add('app:' + id);
  bar('apps').set({ text: '', only: false });
  sw.pick('apps', 'route');
  const r = sw.body.querySelector(`[data-key="${CSS.escape('app:' + id)}"]`);
  if (r) r.scrollIntoView({ block: 'start', behavior: 'smooth' });     /* reveal */ // the row a link asked for
}

/** One dump, or one media server's copies: container, size, the night, where the package is kept; «Restore…» */
function dbMeta(a, x) {
  const meta = el('div', 'row-meta');
  const ct = a.containers.find((c) => c.name === x.container);
  meta.appendChild(ct ? containerChips([ct]) : el('span', 'mono', x.container));
  meta.append(el('span', '', fmt.size(x.bytes)), el('span', '', date(x.time)));
  if (x.kept) meta.appendChild(x.kind === 'db' ? chip(T('db.kept'), 'warn', T('db.kept_hint')) : chip(T('sq.kept'), 'warn', T('sq.kept_hint')));
  if (x.kind === 'sqlite') meta.appendChild(x.checked ? chip(T('sq.checked'), 'ok', T('sq.checked_hint')) : chip(T('sq.unchecked'), '', T('sq.unchecked_hint')));
  const kept = Office.backupChip(a.package_protection, a.package_protection_note, { partners: false });
  if (kept) meta.appendChild(kept);
  return meta;
}

function dbRow(a, x, given) {
  const meta = given || dbMeta(a, x);
  const right = el('div', 'rs-right');
  right.appendChild(restoreButton(T('db.button'), dbRequest(a, x), dbTitle(a, x)));
  const r = unfoldingRow(x.key, dbName(x), meta, () => dbDetail(a, x), right);
  r.classList.add('rs-dbrow');
  return r;
}

/** An entry unfolded: its files in the package, the way by hand (the app's own for Immich and Nextcloud), earlier nights */
function dbDetail(a, x) {
  const box = el('div');
  if (x.kind === 'db') {
    const ct = a.containers.find((c) => c.name === x.container);
    box.appendChild(dl([
      [T('dbs.d_file'), copyCode(`${a.path}/${x.file}`), ' · ', fmt.size(x.bytes), ' · ', date(x.time)],
      ct ? [T('dbs.d_image'), chip(ct.image, 'quiet rs-img', T('db.image_hint', { digest: ct.digest || '–' }))] : null,
    ]));
    if (a.immich && x.engine === 'postgres') box.appendChild(immichSteps(a));
    else if ((a.nextcloud || []).length) box.appendChild(nextcloudSteps(a, x.dump));
    else {
      const cmd = dumpCommand(`${a.path}/${x.file}`, x.dump, false);
      if (cmd) box.appendChild(fold(`hand:${x.key}`, T('dbs.by_hand'), el('p', 'role', T('dbs.by_hand_text')), codeBlock(cmd), x.engine === 'postgres' ? el('p', 'role', T('db.pg_role')) : null));
    }
  } else {
    const files = el('div', 'rs-files');
    x.copies.forEach((c) => {
      const line = el('div', 'rs-file');
      line.append(copyCode(`${a.path}/${c.file}`), el('span', '', fmt.size(c.bytes || 0)), el('span', 'role', T('dbs.goes_to', { path: c.source })));
      files.appendChild(line);
    });
    box.appendChild(dl([[T('dbs.d_copies'), files]]));
    box.appendChild(fold(`hand:${x.key}`, T('dbs.by_hand'), el('p', 'role', T('sq.text')), codeBlock(sqliteCommand(a, x.copies))));
  }
  box.appendChild(earlierDbPart(a, x));
  return box;
}

/** Earlier nights of one entry, from the snapshots of the backup place (read when opened), each with «Restore…» */
function earlierDbPart(a, x) {
  const det = keepFold(el('details', 'rs-how'), `earlier:${x.key}`);
  det.appendChild(el('summary', '', T('earlier.title', { n: state.place.snaps || 0 })));
  const out = el('div');
  det.appendChild(out);
  const show = () => {
    out.innerHTML = '';
    const v = versions.get('app:' + a.id);
    if (!v || v.loading) { out.appendChild(el('p', 'role', Office.t('common.loading'))); return; }
    if (v.error) { out.appendChild(el('p', 'role', Office.errorText(v.error, ID))); return; }
    const list = earlierOf(v.list, x);
    if (!list.length) { out.appendChild(el('p', 'role', T('dbs.earlier_none'))); return; }
    const rows = el('div', 'box');
    list.forEach((e) => {
      const row = el('div', 'row nocheck');
      const main = el('div', 'row-main');
      main.appendChild(el('div', 'row-name text', T(x.kind === 'db' ? 'dbs.earlier_dump' : 'dbs.earlier_copies', { when: date(e.time) })));
      const meta = el('div', 'row-meta');
      meta.append(el('span', '', fmt.size(e.bytes)), el('span', '', T('earlier.snap', { when: date(e.snap_time) })), pathCode(e.path));
      main.appendChild(meta);
      row.appendChild(main);
      const right = el('div', 'rs-right');
      right.appendChild(restoreButton(T('db.button'), dbRequest(a, x, e.snap), dbTitle(a, x)));
      row.appendChild(right);
      rows.appendChild(row);
    });
    out.appendChild(rows);
  };
  det.ontoggle = async () => {
    if (!det.open) return;
    show();
    await versionsOf('app', a);
    show();
  };
  return det;
}

// ------------------------------------------------------------------ Kopia
function kopiaSection() {
  const k = kopia();
  const s = sectionBox(T('kopia'), T('kopia_sub'), { place: 'kopia' });
  if (!k.enabled) {
    s.append(...(engine().settings === false ? kopiaUnset() : [el('p', 'callout', T('kg.off')), adviserLink()]).filter(Boolean));
    // never set up here: nothing comes out of Kopia's own repository through him — a backup disk (USB) he reads himself («USB disks»)
    if (engine().settings === false) s.appendChild(el('p', 'role', T('kg.unset_disk')));
    return s;
  }
  const box = el('div', 'box rs-guide');
  if (!k.container && (k.docker === 'off' || k.docker === 'silent')) box.appendChild(el('p', 'callout warn', T('kg.docker_down', { docker: Office.t(`common.docker_${k.docker}`) })));
  else if (!k.container) box.appendChild(el('p', 'callout warn', T('kg.no_container')));
  else box.appendChild(el('p', 'role', T(k.running ? 'kg.container' : 'kg.container_stopped', { name: k.container, root: kopiaRoot() })));
  box.append(
    rstep(T('kg.s1'), T('kg.s1_text', { name: k.container || 'kopia' })),
    rstep(T('kg.s2'), T('kg.s2_text', { root: kopiaRoot() })),
    rstep(T('kg.s3'), k.restore ? T('kg.s3_mapped', { dest: k.restore.dest, source: k.restore.source }) : T('kg.s3_text')),
    rstep(T('kg.s4'), T('kg.s4_text')),
  );
  const note = kopiaRootNote();
  if (note) box.insertBefore(note, box.children[1] || null);
  box.appendChild(el('p', 'callout', T('kg.password')));
  s.appendChild(box);
  // restoring with the office: into a writable folder of the Kopia container
  const w = el('div', 'box rs-guide');
  w.appendChild(el('div', 'rs-step-title', T('kr.title')));
  if (k.restore) w.appendChild(el('p', 'role', T('kr.mapped', { dest: k.restore.dest, source: k.restore.source })));
  else {
    w.appendChild(el('p', 'callout warn', T('kr.none')));
    w.appendChild(el('p', 'role', T('kr.how', { name: k.container || 'kopia' })));
  }
  s.appendChild(w);
  // the sources: apps and VMs with a source of their own first, then the shares
  const src = el('div', 'box rs-sources');
  const head = (text) => src.appendChild(el('div', 'rs-subhead', text));
  const row = (path, last, note, source) => {
    const r = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', path));
    const meta = el('div', 'row-meta');
    if (note) meta.appendChild(el('span', '', note));
    main.appendChild(meta);
    r.appendChild(main);
    const right = el('div', 'rs-right');
    right.appendChild(last ? chip(T('chip.kopia', { when: fmt.relative(last) }), 'ok', fmt.date(last)) : chip(T('chip.kopia_never'), 'warn', T('chip.kopia_never_hint')));
    right.appendChild(button(Office.t('common.copy'), 'small plain', () => Office.copy(path)));
    if (source && k.restore) {
      const b = button(T('kr.button'), 'small', () => kopiaDialog(source, path));
      b.disabled = !canRestore() || !k.running;
      right.appendChild(b);
    }
    r.appendChild(right);
    src.appendChild(r);
  };
  const own = [...apps().flatMap((a) => a.kopia.filter((x) => x.own).map((x) => ({ ...x, name: a.name }))),
    ...vms().flatMap((v) => v.kopia.filter((x) => x.own).map((x) => ({ ...x, name: v.name })))];
  if (own.length) {
    head(T('kg.own'));
    own.forEach((x) => row(`${kopiaRoot()}/${x.source}`, x.last, T(x.covers === 'package' ? 'kg.own_note_package' : x.covers === 'some' ? 'kg.own_note_some' : 'kg.own_note', { name: x.name, list: ownHolds(x) }), x.source));
  }
  const shares = (state.shares || []).filter((x) => x.mode === 'kopia');
  if (shares.length) {
    head(T('kg.shares'));
    shares.forEach((x) => row(`${kopiaRoot()}/${x.name}`, x.last, x.flash ? T('kg.flash_note') : '', x.flash ? null : x.name));
  }
  s.appendChild(el('div', 'section-sub', T('kg.sources')));
  s.appendChild(src);
  return s;
}

// ------------------------------------------------------------------ backup targets (2.0.0)
const targets = () => (state && state.targets) || { rows: [], found: [], unknown: 0, kopia: null };

/**
 * «USB disks» (2.0.0 F6: a section of its own, before under «Offsite (Kopia)» - a disk of plain files has nothing of either):
 * this server's backup targets and the disks connected for restore only, each listed from the target itself on a click; the
 * USB disks his last look found («Connect for restore…», «Take over…»)
 */
function targetsSection() {
  const tg = targets();
  const s = sectionBox(T('tg.title'), T('tg.sub'), { place: 'tg.title' });
  const box = el('div', 'box rs-sources');
  const k = tg.kopia;
  const all = [...tg.rows, ...tg.found];
  if (k && all.some((x) => x.mode !== 'files')) {          // what Kopia needs, only where a disk needs it (2.0.4: not for one nobody has looked at yet)
    if (!k.container) box.appendChild(el('p', 'callout warn', T(k.docker === 'off' || k.docker === 'silent' ? 'tg.docker_down' : 'tg.no_container')));
    else if (!k.running) box.appendChild(el('p', 'callout warn', T('tg.container_stopped', { name: k.container })));
    else if (!k.mapping || !k.mapping.slave) box.appendChild(el('p', 'callout warn', T('tg.mapping', { name: k.container, host: k.want.host, target: k.want.target })));
    else if (!k.restore) box.appendChild(el('p', 'callout warn', T('kr.none')));
  }
  const ready = !!(k && k.container && k.running);
  const line = (name, metas, buttons, anchor) => {
    const r = Office.place(anchor, el('div', 'row nocheck'));
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name text', name));
    const meta = el('div', 'row-meta');
    metas.filter(Boolean).forEach((m) => meta.appendChild(m));
    main.appendChild(meta);
    r.appendChild(main);
    const right = el('div', 'rs-right');
    buttons.filter(Boolean).forEach((b) => right.appendChild(b));
    r.appendChild(right);
    box.appendChild(r);
  };
  const act = (text, kind, fn, on = true) => { const b = button(text, kind, fn); b.disabled = !Office.agent.running || !on; return b; };
  tg.rows.forEach((x) => {
    if (x.mode === 'files') { filesTargetLine(x, line, act); return; }
    const last = x.own ? x.last && x.last.time : x.newest;
    line(x.name || x.id, [
      x.own ? null : chip(T('tg.readonly'), 'quiet', T('tg.readonly_hint')),
      !x.own && x.server ? el('span', '', T('tg.of_server', { name: x.server })) : null,
      last ? chip(T('tg.last', { when: fmt.relative(last) }), 'ok', fmt.date(last)) : x.own ? chip(T('tg.never'), 'warn', T('tg.never_hint')) : null,
      x.present === false ? chip(T('tg.unplugged'), 'warn', T('tg.unplugged_hint')) : null,
      x.reading ? chip(T('tg.reading'), 'warn', T('tg.reading_hint')) : null,
      // review W1: this server's own Kopia disk, its mark naming another server (a new USB stick here, or taken over): the user decides
      otherMark(x) ? chip(T('uf.other'), 'warn', otherHint(x)) : null,
    ], [
      // an own target Mr. Backupsy's list calls not usable (ok false): nothing I could ask - no button that only refuses
      x.own && !x.ok ? null : act(T('tg.show'), 'small', () => targetDialog(x.key), ready && x.present !== false),
      otherMark(x) ? act(T('uf.adopt_own'), 'small plain', () => kopiaAdoptOwnDialog(x), x.present !== false) : null,
      x.own ? null : act(T('tg.adopt'), 'small plain', () => adoptDialog({ fs_uuid: x.fs_uuid, label: x.label || x.name, server_name: x.server, mode: 'kopia' }), ready && x.present !== false),
      x.own ? null : act(T('tg.disconnect'), 'small plain', () => targetDisconnect(x)),
    ], 'tg:' + x.key);
  });
  tg.found.forEach((f) => {
    const whose = f.whose === 'other_server' ? T('tg.whose.other_server', { name: f.server_name || '?' }) : T('tg.whose.' + f.whose);
    line(f.label, [
      el('span', '', [f.model, f.size ? fmt.size(f.size) : ''].filter(Boolean).join(' · ')),
      el('span', '', whose),
      f.mode === 'files' ? chip(T('tg.files_mode'), 'quiet', T('uf.mode_hint')) : null,
    ], [
      // a disk of plain files: read without Kopia and without a password
      f.id && f.mode === 'files' && f.whose !== 'none' ? act(T('tg.connect'), 'small', () => filesConnectDialog(f)) : null,
      f.id && f.mode === 'files' && f.whose !== 'none' ? act(T('uf.adopt'), 'small plain', () => filesAdoptDialog(f)) : null,
      f.id && f.mode === 'kopia' ? act(T('tg.connect'), 'small', () => connectDialog(f), ready) : null,
      f.id && f.mode === 'kopia' ? act(T('tg.adopt'), 'small plain', () => adoptDialog(f), ready) : null,
    ], f.fs_uuid ? 'tg:found:' + f.fs_uuid : null);
  });
  if (!tg.rows.length && !tg.found.length && !tg.unknown) box.appendChild(el('p', 'empty', T('tg.none')));
  if (tg.unknown) box.appendChild(el('p', 'callout', T('tg.unknown', { n: tg.unknown, label: andList(tg.plugged || []) })));
  const foot = el('p', 'role');
  const look = act(T('tg.look'), 'small plain', async () => {
    look.disabled = true;
    await lookForDisks();
  });
  foot.appendChild(look);
  if (tg.looked) foot.append(' ', T('tg.looked_at', { when: date(tg.looked) }));
  box.appendChild(foot);
  s.appendChild(box);
  return s;
}

/** A USB disk of plain files in the list: its states are known with nothing mounted; plugged in or not, asleep, being read */
function filesTargetLine(x, line, act) {
  const l = x.list;
  line(x.name || x.label || x.id, [
    chip(T('tg.files_mode'), 'quiet', T('uf.mode_hint')),
    x.own ? null : chip(T('tg.readonly'), 'quiet', T('uf.readonly_hint')),
    !x.own && x.server ? el('span', '', T('tg.of_server', { name: x.server })) : null,
    l && l.newest ? chip(T('uf.newest', { when: fmt.relative(l.newest) }), 'ok', fmt.date(l.newest)) : chip(T('uf.no_state'), 'warn', T('uf.no_state_hint')),
    l && l.oldest && l.oldest.time !== l.newest ? el('span', '', T('uf.oldest', { unit: usbUnitLabel(l.oldest.unit), when: date(l.oldest.time) })) : null,
    l && l.suspect ? chip(T('uf.suspect'), 'warn', T('uf.suspect_hint')) : null,
    l && l.unfinished ? chip(T('uf.unfinished'), 'warn', T('uf.unfinished_hint')) : null,
    x.present === false ? chip(T('tg.unplugged'), 'warn', T('uf.plug_hint')) : x.asleep ? chip(T('uf.asleep'), 'quiet', T('uf.asleep_hint')) : null,
    x.reading ? chip(T('tg.reading'), 'warn', T('tg.reading_hint')) : null,
    // review M1: this server's own disk, its mark naming another server (a new USB stick here, or taken over): read read-only, the user decides
    otherMark(x) ? chip(T('uf.other'), 'warn', otherHint(x)) : null,
  ], [
    act(T('uf.states'), 'small', () => filesStatesDialog(x.key)),
    otherMark(x) ? act(T('uf.adopt_own'), 'small plain', () => filesAdoptDialog({ fs_uuid: x.fs_uuid, label: x.label || x.name, name: x.name, server_name: x.other, own: true }), x.present !== false) : null,
    x.own ? null : act(T('uf.adopt'), 'small plain', () => filesAdoptDialog({ fs_uuid: x.fs_uuid, label: x.label || x.name, server_name: x.server }), x.present !== false),
    x.own ? null : act(T('tg.disconnect'), 'small plain', () => targetDisconnect(x, 'uf.disconnect_text')),
  ], 'tg:' + x.key);
}

/** This server's own disk whose mark names another server, by the last reading of it (agent: rsfOther(), targetOtherMark(); '': the mark names none) */
const otherMark = (x) => !!x && x.own && typeof x.other === 'string';
const otherHint = (x) => (x.other ? T('uf.other_hint', { name: x.other }) : T('uf.other_hint_unnamed'));

/** A unit's folder on the disk in words: «Share Fotos», «App nextcloud», «VM Windows 11», «Flash» */
function usbUnitLabel(dir) {
  const [kind, ...rest] = String(dir || '').split('/');
  const k = { Shares: 'share', Apps: 'app', VMs: 'vm', Flash: 'flash' }[kind];
  return k ? [T('tg.kind.' + k), rest.join('/')].filter(Boolean).join(' ') : String(dir || '');
}

/**
 * «States…»: the units and states of a USB disk of plain files, as known with nothing mounted (the engine's list, or my
 * own look) — «Read anew» looks at the disk itself. Unfinished copies and dated folders without a valid record are
 * shown as what they are, never offered. A share that is here: «Restore…» opens its dialog on that state.
 */
async function filesStatesDialog(key, how = {}) {
  const body = el('div', 'rs-kb');
  const row = targets().rows.find((x) => x.key === key);
  const d = Office.dialog({ title: T('uf.dialog', { name: (row && (row.name || row.label)) || key }), body, wide: true, buttons: [{ text: Office.t('common.close') }] });
  const draw = (j) => {
    body.innerHTML = '';
    if (!j.ok) { body.appendChild(el('p', 'callout warn', Office.errorText(j.error, ID))); }
    const read = (wake) => button(T(wake ? 'uf.wake_read' : 'uf.read'), 'small plain', () => ask({ read: true, wake }));
    const l = j.ok ? j.list : null;
    if (j.ok) {
      const head = el('p', l && j.present !== false ? 'role' : 'callout');
      if (j.present === false) head.append(T(l ? 'uf.plug' : 'uf.plug_none'), ' ');
      else if (j.asleep) head.append(T('uf.asleep_text'), ' ');
      if (l && l.time) head.append(T(l.source === 'run' ? 'uf.known_run' : 'uf.known_look', { when: date(l.time) }), ' ');
      if (j.present !== false) { const b = read(!!j.asleep); b.disabled = !Office.agent.running; head.appendChild(b); }
      body.appendChild(head);
      if (otherMark(j)) {
        const warn = el('p', 'callout warn', otherHint(j) + ' ');
        const b = button(T('uf.adopt_own'), 'small plain', () => { d.close(); filesAdoptDialog({ fs_uuid: j.fs_uuid, label: (row && (row.label || row.name)) || j.name, name: row ? row.name : j.name, server_name: j.other, own: true }); });
        b.disabled = !Office.agent.running || j.present === false;
        warn.appendChild(b);
        body.appendChild(warn);
      }
    } else {
      const b = read(j.error && j.error.key === 'restore_files_asleep');
      b.disabled = !Office.agent.running;
      body.appendChild(el('p', 'rs-act', '')).appendChild(b);
    }
    if (!l) return;
    if (!l.units.length) { body.appendChild(el('p', 'empty', T('uf.empty'))); }
    let kind = null;
    let box = null;
    // one heading a kind, the backup place last among the shares (the list has it apart)
    const order = ['share', 'app', 'vm', 'flash'];
    const at = (u) => order.indexOf(u.kind) * 2 + (u.place ? 1 : 0);
    l.units.map((u, i) => ({ u, i })).sort((a, b) => at(a.u) - at(b.u) || a.i - b.i).map((x) => x.u).forEach((u) => {
      if (u.kind !== kind) {
        kind = u.kind;
        body.appendChild(el('div', 'rs-subhead', T('uf.kind.' + u.kind)));
        box = el('div', 'box');
        body.appendChild(box);
      }
      const det = keepFold(el('details', 'rs-uf-unit'), `uf:${key}:${u.dir}`);
      const sum = el('summary', 'row nocheck');
      const main = el('div', 'row-main');
      main.appendChild(el('div', 'row-name text', u.kind === 'flash' ? T('tg.kind.flash') : u.name + (u.name !== u.dir.split('/').slice(1).join('/') ? ` (${u.dir.split('/').slice(1).join('/')})` : '')));
      const meta = el('div', 'row-meta');
      meta.appendChild(el('span', '', u.states.length ? T('uf.states_n', { n: u.states.length }) : T('uf.states_none')));
      if (u.place) meta.appendChild(chip(T('tg.kind.place'), 'quiet', T('uf.place_hint')));
      if (u.states.length) meta.appendChild(chip(T('uf.newest', { when: fmt.relative(u.states[0].time) }), 'ok', fmt.date(u.states[0].time)));
      if (u.current === false) meta.appendChild(chip(T('uf.not_current'), 'quiet', T('uf.not_current_hint')));
      if (u.unfinished) meta.appendChild(chip(T('uf.unfinished'), 'warn', T('uf.unfinished_hint')));
      if ((u.unclear || []).length) meta.appendChild(chip(T('uf.unclear', { n: u.unclear.length }), 'warn', T('uf.unclear_hint', { names: u.unclear.slice(0, 5).join(', ') })));
      if (u.states.some((x) => x.suspect)) meta.appendChild(chip(T('uf.suspect'), 'warn', T('uf.suspect_hint')));
      main.appendChild(meta);
      sum.appendChild(main);
      det.appendChild(sum);
      const known = u.kind === 'share' && !u.place ? (state.shares_back || []).find((x) => x.name === u.name) : null;
      const share = known && known.exists ? known : null;
      // a share that isn't here: why its states have no «Restore…», and what to do - never a missing button without a word
      if (u.kind === 'share' && !u.place && !share) {
        meta.appendChild(chip(T('needs.missing'), 'danger', T('needs.missing_hint')));
        if (!known && !restoriTakes(u.name)) det.appendChild(el('p', 'role', T('uf.odd_share')));
        else {
          det.appendChild(el('p', 'callout warn', T('needs.create', { share: u.name })));
          const odd = oddShare(u.name, known && known.old && known.old.primary);
          if (odd) det.appendChild(odd);
        }
      }
      u.states.forEach((x) => {
        const r = el('div', 'row nocheck rs-uf-state');
        const m = el('div', 'row-main');
        m.appendChild(el('div', 'row-name', date(x.time)));
        const mm = el('div', 'row-meta');
        mm.append(el('span', '', T('uf.files_n', { n: x.files })), el('span', '', fmt.size(x.bytes)));
        if (x.missed) mm.appendChild(chip(T('uf.missed', { n: x.missed }), 'warn', T('uf.missed_hint')));
        if (x.live) mm.appendChild(chip(T('uf.live'), 'warn', T('uf.live_hint')));
        if (x.suspect) mm.appendChild(chip(T('uf.suspect'), 'warn', T('uf.suspect_hint')));
        if (x.doubt) mm.appendChild(chip(T('uf.doubt'), 'warn', T('uf.doubt_hint')));
        m.appendChild(mm);
        r.appendChild(m);
        const right = el('div', 'rs-right');
        if (u.place) {
          const b = button(T('tg.fetch_place'), 'small', () => { d.close(); restoreDialog({ kind: 'usb_place', usb: key, state: x.state }, T('uf.title_place', { name: j.name || key })); });
          b.disabled = !canRestore();
          right.appendChild(b);
        }
        // any unit, also a share this server doesn't have and the flash: its files and folders, into the restore folder
        const br = button(T('uf.browse'), 'small plain', () => { d.close(); browseDialog({ usb: key, unit: u.dir, ksnap: x.state }, T('uf.title_browse', { unit: usbUnitLabel(u.dir), when: date(x.time) })); });
        br.disabled = !Office.agent.running;
        right.appendChild(br);
        // an app (template or stack) or a VM: «Start here…» - its package first onto this server, its folders where nothing is (F5)
        if (u.kind === 'app' || u.kind === 'vm') {
          const b = button(T('uf.start'), 'small plain', () => { d.close(); restoreDialog({ kind: 'target_start', usb: key, unit: u.dir, state: x.state }, T('uf.title_start', { name: u.name, when: date(x.time) })); });
          b.disabled = !canRestore();
          right.appendChild(b);
        }
        if (share) {
          const snap = `usb:${key}:s:${x.state}`;
          const b = button(T('uf.restore'), 'small plain', () => { d.close(); restoreDialog({ kind: 'files', path: share.path, snap }, T('uf.title_share', { share: share.name })); });
          b.disabled = !canRestore();
          right.appendChild(b);
        }
        r.appendChild(right);
        det.appendChild(r);
      });
      box.appendChild(det);
    });
    if (l.more) body.appendChild(el('p', 'role', T('kb.more', { n: l.more })));
    if (l.odd) body.appendChild(el('p', 'role', T('uf.odd', { n: l.odd })));
    if (l.cut) body.appendChild(el('p', 'callout warn', T('uf.cut')));
  };
  const ask = async (more) => {
    body.innerHTML = '';
    const wait = el('p', 'role running');
    wait.append(el('span', 'spin'), ' ', T(more && more.read ? 'uf.reading' : 'tg.loading'));
    body.appendChild(wait);
    const j = await Office.api.post(`${ID}.target_states`, { target: key, ...(more || {}) });
    if (!Office.dialogOpen()) return;
    draw(j);
    if (more && more.read && j.ok) load(true);
  };
  await ask(how.read ? { read: true } : null);
}

/** «Connect for restore…» for a disk of plain files: read-only, no password — nothing on it changes */
function filesConnectDialog(f) {
  Office.dialog({
    title: T('tg.connect_title', { label: f.label }),
    body: el('p', '', T('uf.connect_text', { label: f.label, name: f.server_name || '?' })),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('tg.connect_go'), kind: '', act: async () => {
        const j = await Office.api.post(`${ID}.files_connect`, { disk: f.fs_uuid });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        Office.toast(T('tg.connected', { label: f.label }));
        await load(true);
        setTimeout(() => filesStatesDialog(j.target), 0);
        return true;
      } },
    ],
  });
}

/**
 * «Take this disk over…» for a disk of plain files: the question first - this server replaces the old one (its folder goes
 * on, its states become this server's) or is another server (a folder of its own beside) -, none chosen; then the tick.
 * Without an answer nothing is sent. No password.
 */
function filesAdoptDialog(f) {
  const body = el('div');
  // this server's own target with another server's mark (review M1): only «as this server's» - the old id its heir, no second question
  // round 5 (N8): the disk named in its text as in the title
  // 2.0.4: this server's own disk, taken out of its targets and back again - no other server to speak of, its folder goes on
  const back = !f.own && f.whose === 'mine';
  const called = f.name || (back ? f.target_name : '');
  const shown = called && called !== f.label ? `${called} (${f.label})` : f.label;
  body.appendChild(el('p', '', T(back ? 'uf.adopt_back_text' : f.own ? (f.server_name ? 'uf.adopt_own_text' : 'uf.adopt_own_text_unnamed') : 'uf.adopt_text', { label: shown, name: f.server_name || '?' })));
  // review K3: what the server that wrote it called the disk, when its mark says so
  if (!f.own && !back && f.target_name && f.target_name !== f.label) body.appendChild(el('p', '', T('tg.adopt_called', { server: f.server_name || '?', name: f.target_name })));
  if (!back && (!f.own || f.server_name)) body.appendChild(el('p', 'callout warn', T('tg.adopt_warn', { name: f.server_name || '?' })));
  let how = f.own || back ? 'replace' : '';
  const ways = el('div', 'field rs-way');
  (f.own || back ? [] : ['replace', 'beside']).forEach((m) => {
    const l = el('label', 'check');
    const r = el('input');
    r.type = 'radio';
    r.name = 'rs-uf-how';
    r.onchange = () => { how = m; };
    const text = el('span', '', T('uf.adopt_' + m, { name: f.server_name || '?' }));
    text.appendChild(el('small', '', T(`uf.adopt_${m}_hint`, { name: f.server_name || '?' })));
    l.append(r, text);
    ways.appendChild(l);
  });
  if (!f.own && !back) body.appendChild(ways);
  // 2.0.4: how long its states stay from now on, before the click - as it was here, else nothing goes until the user has said it
  if (back) body.appendChild(el('p', '', Array.isArray(f.keep) ? T('uf.adopt_keep', { days: f.keep[0], weeks: f.keep[1], months: f.keep[2], vms: f.keep[3] }) : T('uf.adopt_keep_ask')));
  // this server's own target with another server's mark: its numbers stay, unless that server wrote there (rsfAdopt()) - only the disk tells
  if (f.own) body.appendChild(el('p', '', T('uf.adopt_own_keep')));
  const lab = el('label', 'rs-ok');
  const ok = el('input');
  ok.type = 'checkbox';
  lab.append(ok, ' ', T('tg.adopt_confirm'));
  body.appendChild(lab);
  Office.dialog({
    title: T('tg.adopt_title', { label: shown }),
    body,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('tg.adopt_go'), kind: 'danger', act: async () => {
        if (!how) { ways.querySelector('input').focus(); return false; }
        if (!ok.checked) { ok.focus(); return false; }
        const j = await Office.api.post(`${ID}.files_adopt`, { disk: f.fs_uuid, confirm: true, how, ...(back && f.target_name ? { name: f.target_name } : {}) });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        Office.toast(T(j.keep_ask ? 'uf.adopted_ask' : f.own ? 'tg.adopted_own' : 'tg.adopted', { name: j.name }));
        await load(true);
        return true;
      } },
    ],
  });
}

/**
 * «Take over as this server's…» for this server's own Kopia disk whose mark names another server (review W1): what it does,
 * the tick - then only its mark is written anew. No password, no question of how.
 */
function kopiaAdoptOwnDialog(x) {
  const body = el('div');
  body.appendChild(el('p', '', T(x.other ? 'tg.adopt_own_text' : 'tg.adopt_own_text_unnamed', { label: x.name || x.id, name: x.other || '?' })));
  if (x.other) body.appendChild(el('p', 'callout warn', T('tg.adopt_warn', { name: x.other })));
  const lab = el('label', 'rs-ok');
  const ok = el('input');
  ok.type = 'checkbox';
  lab.append(ok, ' ', T('tg.adopt_confirm'));
  body.appendChild(lab);
  Office.dialog({
    title: T('tg.adopt_title', { label: x.name || x.id }),
    body,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('tg.adopt_go'), kind: 'danger', act: async () => {
        if (!ok.checked) { ok.focus(); return false; }
        if (!(await Office.freshState(ID))) return false;
        const now = targets().rows.find((r) => r.key === x.key);
        if (!now || !otherMark(now)) { await load(true); return true; }        // taken over meanwhile (or gone): the page says what is
        const j = await Office.api.post(`${ID}.target_adopt_own`, { target: x.id, confirm: true });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        Office.toast(T('tg.adopted_own', { name: j.name }));
        await load(true);
        return true;
      } },
    ],
  });
}

/** What a target holds, asked of the target itself: its sources by who made them, each with «Restore…» */
async function targetDialog(key) {
  const body = el('div', 'rs-kb');
  const wait = el('p', 'role running');
  wait.append(el('span', 'spin'), ' ', T('tg.loading'));
  body.appendChild(wait);
  const row = targets().rows.find((x) => x.key === key);
  const d = Office.dialog({ title: T('tg.dialog', { name: (row && row.name) || key }), body, wide: true, buttons: [{ text: Office.t('common.close') }] });
  const j = await Office.api.post(`${ID}.target_sources`, { target: key });
  if (!Office.dialogOpen()) return;
  body.innerHTML = '';
  if (!j.ok) { body.appendChild(el('p', 'callout warn', Office.errorText(j.error, ID))); return; }
  if (!j.sources.length) { body.appendChild(el('p', 'empty', T('tg.empty'))); return; }
  if (!j.restore) body.appendChild(el('p', 'callout warn', T('kr.none')));
  body.appendChild(el('p', 'callout', T(j.place ? 'tg.place_hint' : 'tg.no_place')));
  if (j.skipped) body.appendChild(el('p', 'role', T('tg.skipped', { n: j.skipped })));
  let from = null;
  let box = null;
  j.sources.forEach((x) => {
    if (x.from !== from) {
      from = x.from;
      body.appendChild(el('div', 'rs-subhead', T('tg.from', { from })));
      box = el('div', 'box');
      body.appendChild(box);
    }
    const r = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', x.path));
    const meta = el('div', 'row-meta');
    meta.append(el('span', '', T('tg.kind.' + x.kind)), el('span', '', T('tg.snaps', { n: x.snaps })));
    if (x.bytes !== null && x.bytes !== undefined) meta.appendChild(el('span', '', fmt.size(x.bytes)));
    main.appendChild(meta);
    r.appendChild(main);
    const right = el('div', 'rs-right');
    right.appendChild(x.last ? chip(T('tg.last', { when: fmt.relative(x.last) }), 'ok', fmt.date(x.last)) : chip(T('tg.incomplete'), 'warn', T('tg.incomplete_hint')));
    if (j.restore && x.kind !== 'flash') {
      const b = button(T(x.kind === 'place' ? 'tg.fetch_place' : 'kr.button'), x.kind === 'place' ? 'small' : 'small plain',
        () => { d.close(); kopiaDialog(x.source, x.path, { target: key, origin: x.origin }); });
      b.disabled = !canRestore();
      right.appendChild(b);
    }
    r.appendChild(right);
    box.appendChild(r);
  });
  if (j.more) body.appendChild(el('p', 'role', T('kb.more', { n: j.more })));
}

/** A password typed for one request: it leaves the page in `secret` only (the web side hands it on through RAM) */
function passwordField(label, hint) {
  const f = el('div', 'field');
  f.appendChild(el('label', '', label));
  const i = el('input', 'input mono');
  i.type = 'password';
  i.autocomplete = 'off';
  i.spellcheck = false;
  f.appendChild(i);
  if (hint) f.appendChild(el('small', '', hint));
  return [f, i];
}

/** «Connect for restore…»: read-only, with the password of the disk's recovery sheet */
function connectDialog(f) {
  const body = el('div');
  body.appendChild(el('p', '', T('tg.connect_text', { label: f.label, name: f.server_name || '?' })));
  const [field, pw] = passwordField(T('tg.password'), T('tg.password_hint'));
  body.appendChild(field);
  Office.dialog({
    title: T('tg.connect_title', { label: f.label }),
    body,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('tg.connect_go'), kind: '', act: async () => {
        if (!pw.value) { pw.focus(); return false; }
        const j = await Office.api.post(`${ID}.target_connect`, { disk: f.fs_uuid, secret: { password: pw.value } });
        pw.value = '';
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        Office.toast(T('tg.connected', { label: f.label }));
        await load(true);
        setTimeout(() => targetDialog(j.target), 0);
        return true;
      } },
    ],
  });
}

/** «Take over…»: this server writes to the disk from now on — only with the tick and the password */
function adoptDialog(f) {
  const body = el('div');
  const back = f.whose === 'mine';             // this server's own, taken out of its targets (filesAdoptDialog())
  body.appendChild(el('p', '', T(back ? 'tg.adopt_back_text' : 'tg.adopt_text', { label: f.label, name: f.server_name || '?' })));
  if (!back) {
    if (f.target_name && f.target_name !== f.label) body.appendChild(el('p', '', T('tg.adopt_called', { server: f.server_name || '?', name: f.target_name })));
    body.appendChild(el('p', 'callout warn', T('tg.adopt_warn', { name: f.server_name || '?' })));
    body.appendChild(el('p', 'role', T('tg.adopt_retention')));
  }
  const [field, pw] = passwordField(T('tg.password'), T('tg.password_hint'));
  body.appendChild(field);
  const lab = el('label', 'rs-ok');
  const ok = el('input');
  ok.type = 'checkbox';
  lab.append(ok, ' ', T('tg.adopt_confirm'));
  body.appendChild(lab);
  Office.dialog({
    title: T('tg.adopt_title', { label: f.label }),
    body,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('tg.adopt_go'), kind: 'danger', act: async () => {
        if (!ok.checked) { ok.focus(); return false; }
        if (!pw.value) { pw.focus(); return false; }
        const j = await Office.api.post(`${ID}.target_adopt`, { disk: f.fs_uuid, confirm: true, ...(back && f.target_name ? { name: f.target_name } : {}), secret: { password: pw.value } });
        pw.value = '';
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        // taken over, but the repository's maintenance stayed with the old server: said, with the way out (no passing toast)
        // (opened once this dialog has closed: the office shows one dialog at a time)
        if (j.owner_set === false) setTimeout(() => Office.dialog({ title: T('tg.adopt_title', { label: f.label }), body: el('p', 'callout warn', T('tg.adopted_no_owner', { name: j.name })), buttons: [{ text: Office.t('common.close') }] }), 0);
        else Office.toast(T('tg.adopted', { name: j.name }));
        await load(true);
        return true;
      } },
    ],
  });
}

function targetDisconnect(x, text = 'tg.disconnect_text') {
  Office.dialog({
    title: T('tg.disconnect_title', { name: x.name }),
    body: el('p', '', T(text)),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('tg.disconnect'), kind: '', act: async () => {
        const j = await Office.api.post(`${ID}.target_disconnect`, { target: x.key });
        if (!j.ok) Office.toast(Office.errorText(j.error, ID), true);
        await load(true);
        return true;
      } },
    ],
  });
}

/**
 * The Offsite tile where Mr. Backupsy isn't set up: he fetches nothing from Kopia there. The old server's settings in the
 * backup place say what went offsite — the shares' ready commands here, the apps' and VMs' in their rows; without them
 * the way that brings the backup place back first.
 */
function kopiaUnset() {
  const o = offsite();
  if (o.from !== 'packages' || !o.enabled) {
    return [el('p', 'callout', `${T('kg.unset')} ${T(o.from === 'packages' ? 'kg.unset_none' : 'kg.unset_way')}`), o.from === 'packages' ? null : moveLink()];
  }
  const out = [el('p', 'callout', `${T('kg.unset')} ${T('kg.unset_how')}`), moveLink(), el('p', 'role', T('kg.unset_units'))];
  const list = sharesBack().filter((x) => x.offsite_whole && (x.offsite || []).length);
  if (list.length) {
    const box = el('div', 'box rs-guide');
    box.appendChild(el('div', 'rs-step-title', T('kg.shares')));
    list.forEach((x) => {
      const part = el('div', 'rs-part');
      part.appendChild(el('div', 'rs-part-title', x.name));
      part.append(...offsiteCommands(x.offsite));
      box.appendChild(part);
    });
    box.append(...offsiteNeeds(list.flatMap((x) => x.offsite)), offsiteTrouble('shares', list.flatMap((x) => x.offsite)));
    out.push(box);
  }
  return out;
}

/** The way to «Onto a new server» on his own page */
function moveLink() {
  const p = el('p', 'role');
  const a = el('a', '', T('move_link'));
  a.href = '#/restore';
  a.dataset.own = '1';
  a.onclick = (e) => { e.preventDefault(); openSection('move'); };
  p.appendChild(a);
  return p;
}

// ---- the ready commands out of Kopia, from the old server's settings (agent: rsOffsiteMark(); core.js Office.kopiaBack)
/**
 * Whether Kopia may leave a VM disk's empty parts out (--write-sparse-files): only where its share lies on XFS or Btrfs. On
 * ZFS with its usual record size of 128 KiB Kopia 0.23.1 breaks off with «panic: slice bounds out of range» and leaves an
 * empty disk behind (tried on Unraid 7.4.1); not known counts as ZFS. Without it the disk is whole, only bigger.
 */
const keepsHoles = (f) => (f.places || []).length > 0 && f.places.every((p) => ['xfs', 'btrfs'].includes(p.fs));
/** The pools and disks a share was on, when it was more than one: Kopia can have a folder for each of them in its source */
const wasOn = (share) => { const on = ((offsite().shares || []).find((x) => x.name === share) || {}).on || []; return on.length > 1 ? on : []; };

/** One command per part; a name no command may carry: said, and its source (nothing shown that isn't safe to paste) */
function offsiteCommands(parts, sparse) {
  const o = offsite();
  return parts.flatMap((p) => {
    const cmd = Office.kopiaBack.command({ client: o.client, root: o.root, maps: o.maps, container: o.container, source: p.source, path: p.path, to: p.to, sparse });
    const on = p.path === '' ? wasOn(p.source) : [];
    return [cmd ? Office.kopiaBack.code(cmd) : el('p', 'role', T('ob.no_command')), ...(cmd && on.length ? [el('p', 'role', T('ob.split_whole', { share: p.source, on: on.join(', ') }))] : [])];
  });
}

/** What is still missing for these commands: values in angle brackets, Kopia itself, a path to a share */
function offsiteNeeds(parts) {
  const o = offsite();
  const out = [];
  const say = (key, params) => out.push(el('p', 'role', T(key, params)));
  if (!o.client || o.root === null || o.root === undefined) say('ob.placeholders');
  const paths = [...new Set(parts.map((p) => p.to.split('/')[0]))].filter((s) => !(o.maps || {})[s]).map((s) => `/restore/${s}`)
    .filter((p) => !Object.values(o.maps || {}).includes(p));        // a share Unraid takes only under another name: its path is there
  if (!o.container && state.docker === 'up') say('ob.no_kopia');
  else if (paths.length) say('ob.path', { paths: paths.join(', ') });
  if (o.container && !o.running) say('ob.stopped', { name: o.container });
  return out;
}

/** «Something doesn't work?» under such commands: something in the folder already, nothing on the server, no such source or folder, a share that was split */
function offsiteTrouble(key, parts) {
  const p = parts.find((x) => x.path !== '' && wasOn(x.to.split('/')[0]).length);
  const split = () => {
    const share = p.to.split('/')[0];
    const on = wasOn(share);
    const own = p.source !== share;                               // an app's or VM's own source has the share's name first
    const rel = own ? p.path.split('/').slice(1).join('/') : p.path;
    return T('ob.split', { share, on: on.join(', '), from: `/${p.path}`, to: [own ? `/${share}` : '', on[0], rel].join('/') });
  };
  return Office.kopiaBack.trouble(fold, `row:${key}`, Office.t('kback.e_not_empty'), T('ob.nothing'), ...(p ? [split(), Office.t('kback.spread')] : []), T('ob.no_data'));
}

function adviserLink() {
  if (!Office.desks.has('advisor')) return null;
  const a = el('a', '', T('move.advisor'));
  a.href = '#/advisor';
  const p = el('p', 'role');
  p.appendChild(a);
  return p;
}

// ------------------------------------------------------------------ at a partner office
/** A unit in words: the backup place, a share, a VM */
function unitLabel(u) {
  if (u === 'place') return T('pt.unit_place');
  if (String(u).startsWith('share:')) return T('pt.unit_share', { name: u.slice(6) });
  if (String(u).startsWith('vm:')) return T('pt.unit_vm', { name: u.slice(3) });
  if (String(u).startsWith('app:')) return T('pt.unit_app', { name: u.slice(4) });
  return String(u || '');
}

/** «Look again»: his tick hands the look to atd (never this request); the page looks for the answer a few times */
async function partnerLook(p, btn) {
  if (btn) btn.disabled = true;
  const j = await Office.api.post(`${ID}.partner_look`, {});
  if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); if (btn) btn.disabled = false; return; }
  Office.toast(T('pt.asking', { name: p.name }));
  followAsk();
}
/** … and the page takes the answer as soon as it is in (2.0.4: the button stood grey for more than a minute): his kept state every 3 s, two minutes at most */
let askTimer = null;
function followAsk(left = 40) {
  clearTimeout(askTimer);
  askTimer = setTimeout(async () => {
    if (!view) return;
    await Office.loadState(ID, { stored: true }, (j) => {
      if (view && j.ok && j.state && JSON.stringify(j.state.partners) !== JSON.stringify(state.partners)) Office.keepInPlace(null, () => took(j));
    });
    // (the first rounds: the agent has the wish, his state doesn't say it yet)
    if (left > 1 && (left > 37 || partners().some((x) => x.looking))) followAsk(left - 1);
  }, 3000);
}

/** A partner's earlier copy as its stamp says it, when its door gives no time («20261223-0331») */
const oldWhen = (o) => (o.time ? date(o.time) : o.stamp);
/**
 * The moments of one unit at a partner, newest first, each with «Bring back…» - and below them those of the partner's earlier
 * copies of it (2.0.2, RT12: after a loss here the next backup sent all of it anew; what the partner had before lies beside it)
 */
function partnerMoments(p, u) {
  const box = el('div', 'box');
  if (!u.snaps.length) {
    box.appendChild(el('p', 'empty', p.why === 'no_pair' ? T('pt.no_pair_unit', { name: p.name })
      : u.why ? T('pt.unit_why', { why: T('pt.why.' + u.why) }) : oldNewest(u) ? noMoment(u) : T('pt.unit_empty')));
  }
  momentRows(box, p, u, u.snaps, null);
  (u.old || []).forEach((o) => {
    const h = el('div', 'rs-pt-old');
    h.append(el('strong', '', T('pt.old_head', { when: oldWhen(o) })), o.bytes ? ' ' + T('pt.old_size', { size: fmt.size(o.bytes) }) : '');
    h.appendChild(el('p', 'role', T('pt.old_text', { name: p.name, host: Office.config.host })));
    box.appendChild(h);
    momentRows(box, p, u, o.snaps || [], o);
  });
  return box;
}
function momentRows(box, p, u, snaps, old) {
  snaps.forEach((s, i) => {
    const r = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name text', date(s.creation)));
    const meta = el('div', 'row-meta');
    if (i === 0) meta.appendChild(chip(T(old ? 'pt.old_newest' : 'pt.newest'), old ? '' : 'ok'));
    meta.appendChild(el('span', 'mono', s.name));
    if (s.referenced !== null && s.referenced !== undefined) meta.appendChild(el('span', '', T('pt.size', { size: fmt.size(s.referenced) })));
    if (s.used) meta.appendChild(el('span', '', T('pt.own', { size: fmt.size(s.used) })));
    if ((s.lacks || []).length) meta.appendChild(chip(T('pt.lacks', { list: Office.namesSome(s.lacks) }), 'warn', Office.t('protect.why_text.partner_lacks')));
    if ((s.lacks_maybe || []).length) meta.appendChild(chip(T('pt.lacks_maybe', { list: Office.namesSome(s.lacks_maybe) }), 'warn', T('pt.lacks_maybe_hint')));
    main.appendChild(meta);
    r.appendChild(main);
    const right = el('div', 'rs-right');
    right.appendChild(restoreButton(T('pt.bring'), { kind: 'partner', pair: p.id, unit: u.unit, snap: s.name, ...(old ? { old: old.stamp } : {}) },
      T('rd.title.partner', { what: unitLabel(u.unit), name: p.name, when: date(s.creation) })));
    r.appendChild(right);
    box.appendChild(r);
  });
}

/** A unit without a moment: sent since the last look (2.0.2, the engine's record), only an earlier copy left, nothing there, or not asked yet */
const noMoment = (u) => (u.sent ? T('pt.sent', { when: date(u.sent) }) : oldNewest(u) ? T('pt.only_old', { when: date(oldNewest(u).creation) }) : u.known ? T('pt.none') : T('pt.unknown'));

/** The bar over «At <partner>» (one per partner, like «Kept for <partner>»): the words (the unit, its chips), its kind as the pick */
function partnerBarRows(s, p, noPair) {
  const key = 'pt:' + p.id;
  if (!listBars.has(key)) {
    listBars.set(key, Office.filterBar({ key: 'restore.list.pt', label: T('pt.filter_label'), select: { label: T('kept.kind_label'), all: T('kept.kind_all') },
      onChange: () => { if (view) sw.render(); } }));
  }
  const b = listBars.get(key);
  b.options(['share', 'vm', 'app', 'place'].map((k) => [k, T('kept.kind.' + k), p.units.filter((u) => keptKind(u) === k).length]).filter((k) => k[2] > 0));
  const f = b.read();
  if (p.units.length) s.appendChild(b.el);
  const out = p.units.filter((u) => (!f.pick || keptKind(u) === f.pick) && Office.fits(f.words, [unitLabel(u.unit), u.unit, u.newest ? date(u.newest) : '',
    u.snaps.length ? T('pt.moments', { n: u.snaps.length }) : noPair ? T('pt.unknown_now') : noMoment(u),
    (u.lacks || []).length ? T('pt.lacks', { list: Office.namesSome(u.lacks) }) : '', (u.old || []).length ? T('pt.old_n', { n: u.old.length }) : '']));
  b.done(out.length, p.units.length);
  return out;
}

/** A handover by ticket whose door lets this server in no more: over, said plainly, with the way to the living pairing (the restore tester, 15) */
function endedNote(p) {
  const c = el('div', 'callout warn', T('pt.ended', { name: p.name }) + ' ');
  const on = p.living && partnerOf(p.living);
  if (on) {
    const a = el('a', '', T('pt.ended_living', { name: on.name }));
    a.href = `#/${ID}/partner:${on.id}`;
    a.onclick = (e) => { e.preventDefault(); openSection('partner:' + on.id); };
    c.appendChild(a);
  } else c.append(T('pt.ended_none', { name: p.name }));
  return c;
}

/** «At <partner>»: what a partner office keeps of mine — per unit its moments with sizes; «as of …» when it didn't answer */
function partnerSection(p) {
  const again = button(T('pt.look'), 'small plain', () => partnerLook(p, again));
  again.disabled = !Office.agent.running || p.looking;
  const sub = p.ended ? T('pt.sub_ended', { name: p.name, of: p.of }) : p.kind === 'ticket' ? T('pt.sub_ticket', { name: p.name, of: p.of, until: date(p.expires) }) : T('pt.sub', { name: p.name });
  const s = sectionBox(T('pt.title', { name: p.name }), sub, again, { place: `pt:${p.id}` });
  const noPair = p.why === 'no_pair';      // it answers but no longer knows this pair (set up anew): its copies unknown now
  if (p.looking) s.appendChild(el('p', 'callout running', T('pt.looking', { name: p.name })));
  else if (p.ended) s.appendChild(endedNote(p));
  else if (noPair) {
    const c = el('p', 'callout warn', T('pt.no_pair', { name: p.name }) + ' ');
    const a = el('a', '', T('pt.no_pair_link'));
    a.href = '#/caretaker/partner';
    c.appendChild(a);
    s.appendChild(c);
  } else if (p.looked === null) s.appendChild(el('p', 'callout', T(p.reachable === false ? 'pt.never_answered' : 'pt.never', { name: p.name, why: T('pt.why.' + (p.why || 'unreachable')) })));
  else if (p.reachable === false) s.appendChild(el('p', 'callout warn', T('pt.as_of', { name: p.name, when: date(p.looked), why: T('pt.why.' + (p.why || 'unreachable')) })));
  else s.appendChild(el('p', 'role', T('pt.looked', { when: date(p.looked) })));
  if (p.ended) return s;
  s.appendChild(el('p', 'role', T('pt.beside')));
  // an older office there says how much its earlier copies take, not which they are: said so, nothing promised (2.0.2)
  if (!p.old_known && p.old_bytes) s.appendChild(el('p', 'callout', T('pt.old_unknown', { name: p.name, size: fmt.size(p.old_bytes) })));
  const box = el('div', 'box');
  const fits = partnerBarRows(s, p, noPair);
  if (p.units.length && !fits.length) box.appendChild(noFit());
  fits.forEach((u) => {
    const meta = el('div', 'row-meta');
    meta.appendChild(u.snaps.length ? chip(T('pt.moments', { n: u.snaps.length }), '', T('pt.moments_hint', { name: p.name }))
      : chip(noPair ? T('pt.unknown_now') : noMoment(u), 'quiet', noPair ? T('pt.why.no_pair') : u.why ? T('pt.why.' + u.why) : ''));
    if (u.newest) meta.appendChild(el('span', '', T('pt.newest_at', { when: date(u.newest) })));
    if (u.snaps[0] && u.snaps[0].referenced) meta.appendChild(el('span', '', fmt.size(u.snaps[0].referenced)));
    if ((u.lacks || []).length) meta.appendChild(chip(T('pt.lacks', { list: Office.namesSome(u.lacks) }), 'warn', Office.t('protect.why_text.partner_lacks')));
    if ((u.old || []).length) meta.appendChild(chip(T('pt.old_n', { n: u.old.length }), 'warn', T('pt.old_text', { name: p.name, host: Office.config.host })));
    box.appendChild(unfoldingRow(`pt:${p.id}:${u.unit}`, unitLabel(u.unit), meta, () => partnerMoments(p, u)));
  });
  s.appendChild(box);
  return s;
}

/**
 * What a kept moment carries (the look job read it: rspKeptPeek()): the apps and VMs inside — the folders of a share's
 * copy, or an app's or VM's own unit — each {folder, kind, name}; null: not read
 */
const insideName = (x) => T(x.kind === 'vm' ? 'pt.unit_vm' : 'pt.unit_app', { name: x.name });
/** «2 apps · 1 VM» over the units' newest moments (each name once), '' when nothing was read */
function keptInsideCount(units) {
  const seen = { app: new Set(), vm: new Set() };
  let read = false;
  units.forEach((u) => { if (Array.isArray(u.inside)) { read = true; u.inside.forEach((x) => seen[x.kind] && seen[x.kind].add(x.name)); } });
  if (!read) return '';
  const parts = [seen.app.size ? T('count.apps', { n: seen.app.size }) : '', seen.vm.size ? T('count.vms', { n: seen.vm.size }) : ''].filter(Boolean);
  return parts.length ? andList(parts) : '';
}
/** The words for what a moment carries: its names, none, not read (asleep, not yet, couldn't) */
function insideText(p, x, unread) {
  if (Array.isArray(x)) return x.length ? T('kept.inside', { list: andList(x.map(insideName)) }) : T('kept.inside_none');
  return p.asleep ? T('kept.inside_asleep', { pool: p.pool }) : unread ? T('kept.inside_failed') : T('kept.inside_unread');
}

/**
 * 2.0.1: the databases a moment holds as bare data (rspBareDir(): their marks, no package beside them) - said while the
 * partner's backup place, where dump and template lie, isn't kept here; null: none, or not known
 */
function bareChip(p, s, unit) {
  const bare = s && Array.isArray(s.bare) ? s.bare : [];
  if (!bare.length || p.units.some((u) => u.unit === 'place' && u.snaps.length)) return null;      // with the place here: a row of its own (keptBareRow)
  return chip(T('kept.bare', { n: bare.length, list: andList(bare.map((b) => b || unit.replace(/^[a-z]+:/, ''))) }), 'warn', T('kept.bare_hint', { name: p.name }));
}

/** The moments of one unit kept here for a partner, newest first, each with «Start here…» (kind partner_start) */
// 2.0.1: a database whose folder is in this copy without a package — by its app's name when the backup place kept here has the
// package: what lies here, what lies there, and the way to the files (its place's browser); no «Start here…», he can't start from two copies at once
function keptBareRow(p, u, x) {
  const word = x.folder || u.unit.replace(/^[a-z]+:/, '');
  const pk = x.package;
  const r = Office.place(`kept:${p.id}:${u.unit}:bare:${x.folder}`, el('div', 'row nocheck rs-kept-pkg'));
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', T('kept.bare_name', { name: pk ? pk.name : word })));
  const meta = el('div', 'row-meta');
  meta.appendChild(el('span', '', T('kept.bare_here', { unit: unitLabel(u.unit) })));
  if (pk) {
    const parts = [pk.dumps ? T('kept.bare_part.dump') : '', pk.template ? T('kept.bare_part.template') : ''].filter(Boolean);
    meta.appendChild(parts.length ? el('span', '', T('kept.bare_there', { n: parts.length, list: andList(parts), path: pk.path })) : el('span', '', T('kept.bare_there_none')));
    if (!pk.dumps) meta.appendChild(chip(T('kept.bare_no_dump'), 'warn'));
    if (!pk.template) meta.appendChild(chip(T('kept.bare_no_template'), 'warn'));
  } else {
    meta.appendChild(x.place === 'unread' ? el('span', '', T('kept.bare_unread')) : chip(T('kept.bare_nowhere'), 'warn', T(x.place === 'no' ? 'kept.bare_hint' : 'kept.bare_hint_place', { name: p.name })));
  }
  main.appendChild(meta);
  r.appendChild(main);
  const place = p.units.find((y) => y.unit === 'place' && y.snaps.length);
  if (pk && place) {
    const right = el('div', 'rs-right');
    right.appendChild(browseButton({ kept: p.id, unit: 'place', ksnap: place.snaps[0].name }, T('fb.title_kept', { what: unitLabel('place'), name: p.name, when: date(place.snaps[0].creation) })));
    r.appendChild(right);
  }
  return r;
}

function keptMoments(p, u) {
  const box = el('div', 'box');
  if (!u.snaps.length) {
    box.appendChild(el('p', 'empty', p.asleep ? T('kept.asleep', { pool: p.pool }) : T('kept.unit_empty')));
    return box;
  }
  u.snaps.forEach((s, i) => {
    const r = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name text', date(s.creation)));
    const meta = el('div', 'row-meta');
    if (i === 0) meta.appendChild(chip(T('pt.newest'), 'ok'));
    meta.appendChild(el('span', 'mono', s.name));
    if (s.referenced !== null && s.referenced !== undefined) meta.appendChild(el('span', '', T('pt.size', { size: fmt.size(s.referenced) })));
    if (u.unit !== 'place') meta.appendChild(el('span', 'rs-kept-inside', insideText(p, s.inside, s.unread)));
    const bare = bareChip(p, s, u.unit);
    if (bare) meta.appendChild(bare);
    main.appendChild(meta);
    r.appendChild(main);
    const right = el('div', 'rs-right');
    right.appendChild(browseButton({ kept: p.id, unit: u.unit, ksnap: s.name }, T('fb.title_kept', { what: unitLabel(u.unit), name: p.name, when: date(s.creation) })));
    right.appendChild(restoreButton(T('kept.start'), { kind: 'partner_start', pair: p.id, unit: u.unit, snap: s.name },
      T('rd.title.partner_start', { what: unitLabel(u.unit), name: p.name, when: date(s.creation) })));
    r.appendChild(right);
    box.appendChild(r);
  });
  return box;
}

// ------------------------------------------------------------------ the flash (2026-10-25: a user couldn't find its archive)
/** How Mr. Backupsy keeps the flash: tar (an archive in the backup place), snapshot (a boot pool's snapshots), off */
// (found without a setup, on a new server: the archive that lies there - also in a place fetched from a disk or a partner -, whatever the mode was)
const flashMode = () => (state.flash && neverSet() ? 'tar' : (state.flash_backup || {}).mode || (state.engine || {}).flash || 'off');

/**
 * «The flash»: the newest archive — when, how big, where it lives (here, offsite with the place's share, at a partner in the
 * place's unit) — and «Download…»; with a boot pool's snapshots or switched off, that instead. Never single files back.
 */
function flashSection() {
  const s = sectionBox(T('flash.title'), T('flash.sub'), { place: 'flash.title' });
  const fb = state.flash_backup || {};
  const mode = flashMode();
  const box = el('div', 'box');
  if (mode === 'snapshot' || mode === 'off' || !state.flash) {
    box.appendChild(el('p', 'empty', T(mode === 'snapshot' ? 'flash.snapshot_text' : mode === 'off' ? (neverSet() ? 'flash.none_here' : 'flash.off_text') : 'flash.none_text')));
    if (mode === 'snapshot') {
      const c = Office.backupChip(fb.protection, fb.protection_note);
      if (c) { const m = el('div', 'row-meta'); m.append(c, ' ', el('span', '', T('flash.where_offsite_own'))); box.appendChild(m); }
    }
    s.appendChild(box);
    const boot = bootSnapsPart(fb);
    if (boot) s.appendChild(boot);
    return s;
  }
  const f = state.flash;
  const r = el('div', 'row nocheck');
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', 'flash.tar.gz'));
  const meta = el('div', 'row-meta');
  const c = Office.backupChip(fb.protection, fb.protection_note);
  if (c) meta.appendChild(c);
  meta.appendChild(el('span', '', date(f.time)));
  meta.appendChild(el('span', '', fmt.size(f.bytes)));
  main.appendChild(meta);
  // where it lives: here, offsite (with the backup place's share), at the partners that received the place
  const where = el('div', 'rs-flash-where');
  where.appendChild(el('div', 'mono', T('flash.where_here', { path: f.path })));
  if (fb.protection === 'offsite') where.appendChild(el('div', '', T('flash.where_offsite', { share: (state.place || {}).share || '' })));
  const partnersOf = ((fb.protection_note || {}).partners || []);
  if (partnersOf.length) where.appendChild(el('div', '', T('flash.where_partner', { names: andList(partnersOf), unit: T('pt.unit_place') })));
  main.appendChild(where);
  r.appendChild(main);
  const right = el('div', 'rs-right');
  const b = button(T('flash.download'), 'small', () => flashDownload(f));
  b.dataset.own = '1';
  // handed out is only what lies in the office's own share (src/api.php apiFlashFile()): elsewhere its path above is the way
  const p = state.place || {};
  if (!p.partner && (!p.target || String(f.path).startsWith('/mnt/user/UnraidSecretaryOffice/restore/'))) right.appendChild(b);
  r.appendChild(right);
  box.appendChild(r);
  s.appendChild(box);
  const boot = bootSnapsPart(fb);
  if (boot) s.appendChild(boot);
  s.appendChild(el('p', 'role', T('flash.single_files')));
  s.appendChild(el('p', 'role', T('flash.new_server')));
  return s;
}

/**
 * The boot pool's own snapshots (the restore matrix's gap 12): one more place the flash lives — how many of its dataset,
 * the newest, its read-only folder to copy single pieces from by hand. Only named (the flash is download only): no
 * button, the boot pool never rolled back here. Nothing when the flash isn't on ZFS or none are there.
 */
function bootSnapsPart(fb) {
  const b = fb && fb.boot;
  if (!b || (!b.asleep && !b.count)) return null;
  const part = el('div', 'rs-flash-boot');
  if (b.asleep) { part.appendChild(el('p', 'role', T('flash.boot_snaps_asleep', { dataset: b.dataset }))); return part; }
  const line = el('p', '');
  // kept with snapshots (the engine's mode): these are the ones his text above means — else one more place besides the archive
  line.append(T(fb.mode === 'snapshot' ? 'flash.boot_snaps_these' : 'flash.boot_snaps', { n: b.count, dataset: b.dataset, when: date(b.newest && b.newest.time) }), ' ');
  if (b.newest) line.appendChild(copyCode(`${b.path}/${b.newest.name}`));
  part.append(line, el('p', 'role', T('flash.boot_snaps_how')));
  return part;
}

/** «Download…»: what the archive holds said first (the licence key, the password hashes), then the browser saves it */
function flashDownload(f) {
  const body = el('div');
  body.appendChild(el('p', 'callout warn', T('flash.download_text')));
  body.appendChild(el('p', '', T('flash.download_size', { when: date(f.time), size: fmt.size(f.bytes) })));
  if ((state.place || {}).asleep) body.appendChild(el('p', 'callout', T('flash.download_wakes')));
  body.appendChild(el('p', 'role', T('flash.single_files')));
  Office.dialog({ title: T('flash.download_title'), body, buttons: [
    { text: Office.t('common.cancel') },
    { text: T('flash.download_go'), kind: '', act: async () => {
      Office.busy(ID, true);
      try {
        const j = await Office.api.download(`${ID}.flash_download`);
        if (j.ok) Office.toast(T('flash.downloaded', { name: j.name }));
        else Office.toast(Office.errorText(j.error, ID), true);
      } finally {
        Office.busy(ID, false);
      }
    } },
  ] });
}

/** One app or VM inside a kept share's newest moment: its name, where it lies, «Start here…» for it alone (`only`) */
function keptPackageRow(p, u, x, snap) {
  const r = Office.place(`kept:${p.id}:${u.unit}:${x.folder}`, el('div', 'row nocheck rs-kept-pkg'));
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', insideName(x)));
  const meta = el('div', 'row-meta');
  const where = el('span', '', T('kept.package_meta', { unit: unitLabel(u.unit), when: date(snap.creation) }));
  where.title = T('kept.package_hint', { unit: unitLabel(u.unit), name: p.name });
  meta.appendChild(where);
  main.appendChild(meta);
  r.appendChild(main);
  const right = el('div', 'rs-right');
  // `pkg`: this app or VM is what comes back (rspPlanOne), its share only where it lands; `only` for an older agent
  right.appendChild(restoreButton(T('kept.start'), { kind: 'partner_start', pair: p.id, unit: u.unit, snap: snap.name, only: [x.folder], pkg: x.folder },
    T('rd.title.partner_start', { what: insideName(x), name: p.name, when: date(snap.creation) })));
  r.appendChild(right);
  return r;
}

/** A kept unit's kind (the bar's pick): share, vm, app or place */
const keptKind = (u) => (u.unit === 'place' ? 'place' : String(u.unit).split(':')[0]);
/** The apps and VMs a share's newest moment carries, each a row of its own under it */
const keptPkgs = (u) => (u.snaps[0] && Array.isArray(u.inside) && String(u.unit).startsWith('share:') ? u.inside.filter((x) => x.folder) : []);

/**
 * The bar over «Kept for <partner>» (one per partner, like the Apps, VMs and Databases bars): the words (the unit's name,
 * the apps and VMs inside, its chips' words), the kind as its pick, «only with apps or VMs». A unit fits by its own words
 * or by an app or VM inside — then only those rows of it stand under it. Each [{u, pkgs}].
 */
function keptBarRows(s, p) {
  const key = 'kept:' + p.id;
  if (!listBars.has(key)) {
    listBars.set(key, Office.filterBar({
      key: 'restore.list.kept',
      label: T('kept.filter_label'),
      select: { label: T('kept.kind_label'), all: T('kept.kind_all') },
      only: { text: T('kept.only_inside'), hint: T('kept.only_inside_hint') },
      onChange: () => { if (view) sw.render(); },
    }));
  }
  const b = listBars.get(key);
  const kinds = ['share', 'vm', 'app', 'place'].map((k) => [k, T('kept.kind.' + k), p.units.filter((u) => keptKind(u) === k).length]).filter((k) => k[2] > 0);
  b.options(kinds);
  const f = b.read();
  if (p.units.length) s.appendChild(b.el);
  const carries = (u) => keptKind(u) === 'vm' || keptKind(u) === 'app' || (Array.isArray(u.inside) && u.inside.length > 0) || (u.bare || []).length > 0;
  const bareWords = (x) => [x.folder, x.package ? x.package.name : ''];
  const out = [];
  p.units.forEach((u) => {
    if ((f.pick && keptKind(u) !== f.pick) || (f.only && !carries(u))) return;
    const pkgs = keptPkgs(u);
    const own = [unitLabel(u.unit), u.unit, u.new ? T('kept.new') : '', u.stale ? T('kept.stale') : '', u.newest ? date(u.newest) : ''];
    const bares = u.bare || [];
    if (Office.fits(f.words, own.concat(Array.isArray(u.inside) ? u.inside.map(insideName) : [], ...bares.map(bareWords)))) {
      // by its own words: all of it; else by what it carries: only those
      const all = Office.fits(f.words, own);
      out.push({ u, pkgs: all ? pkgs : pkgs.filter((x) => Office.fits(f.words, [insideName(x), x.folder])), bares: all ? bares : bares.filter((x) => Office.fits(f.words, bareWords(x))) });
    }
  });
  b.done(out.length, p.units.length, { onlyAvail: p.units.some(carries) });
  return out;
}

/**
 * «Kept for <partner>»: what this office keeps of a partner (the door's datasets on this server's pool — never mounted,
 * never changed), per unit its moments; the way back for the partner (a new server pulls through the Team Lead's
 * «Start from a partner's copy…»), or «Start here…»: this server starts from a copy itself (an independent copy on the
 * same pool, the partner's stays as it is)
 */
function keptSection(p) {
  const title = T('kept.title', { name: p.name });     // a dynamic place (kept:<id>), like the partner sections
  const s = sectionBox(title, T('kept.sub', { name: p.name, pool: p.pool }), { place: `kept:${p.id}` });
  s.appendChild(el('p', 'callout', T('kept.way', { name: p.name })));
  if (p.asleep) s.appendChild(el('p', 'callout warn', T('kept.asleep', { pool: p.pool })));
  if (p.used_bytes) s.appendChild(el('p', 'role', p.quota_gb ? T('kept.room', { used: fmt.size(p.used_bytes), quota: fmt.size(p.quota_gb * 1024 ** 3), pool: p.pool }) : T('kept.room_free', { used: fmt.size(p.used_bytes), pool: p.pool })));
  const box = el('div', 'box');
  if (!p.units.length) box.appendChild(el('p', 'empty', T('kept.none', { name: p.name })));
  const fits = keptBarRows(s, p);
  if (p.units.length && !fits.length) box.appendChild(noFit());
  fits.forEach(({ u, pkgs, bares }) => {
    const meta = el('div', 'row-meta');
    meta.appendChild(u.n ? chip(T('pt.moments', { n: u.n }), '', T('kept.moments_hint', { name: p.name })) : chip(T('kept.none_short'), 'quiet'));
    if (u.newest) meta.appendChild(el('span', '', T('pt.newest_at', { when: date(u.newest) })));
    if (u.bytes) meta.appendChild(el('span', '', fmt.size(u.bytes)));
    if (u.new) meta.appendChild(chip(T('kept.new'), 'accent'));
    if (u.stale) meta.appendChild(chip(T('kept.stale'), 'warn', T('kept.stale_hint', { when: date(u.time) })));
    if (u.unit !== 'place' && u.n) meta.appendChild(el('span', 'rs-kept-inside', insideText(p, u.inside, (u.snaps[0] || {}).unread)));
    box.appendChild(unfoldingRow(`kept:${p.id}:${u.unit}`, unitLabel(u.unit), meta, () => keptMoments(p, u)));
    // what a share's copy carries, each app and VM a row of its own under it, «Start here…» on its newest moment
    const newest = u.snaps[0];
    if (newest) pkgs.forEach((x) => box.appendChild(keptPackageRow(p, u, x, newest)));
    if (newest) bares.forEach((x) => box.appendChild(keptBareRow(p, u, x)));
  });
  s.appendChild(box);
  return s;
}

/**
 * On a new server with a restore ticket: the gone server's copies at its partner, unit by unit — the backup place first
 * (its packages make the rest of this guide work with what is at hand), then the shares and VMs.
 */
/**
 * What the gone server had that isn't at the partner whose ticket is here (2.0.1, F44): its shares by the settings it left in
 * the backup place, the apps and VMs with a folder in them, and where each lay last by those settings: offsite, on a USB disk,
 * with another partner, or nowhere else. Null: no ticket that was answered, or the backup place isn't back yet (nothing known).
 */
function notAtTicket() {
  // set up here: the old server's list has its own place then (oldLeft()) - whose settings lie in the place says no name for sure,
  // the new server mostly has the old one's
  if (engine().settings === true && oldServers().length) return null;
  const set = (state.server && state.server.set) || null;
  const given = tickets();
  // whose settings lie in the place? After this server's own first backup they are its own, not the gone one's any more (R9)
  const same = (a, b) => String(a).toLowerCase() === String(b).toLowerCase();
  if (!set || (set.host && given.some((p) => p.of && !same(p.of, set.host)))) return null;
  if (!(set.shares || []).length || !given.length || given.some((p) => p.looked === null || (p.units || []).some((u) => !u.known && !u.snaps.length && !oldNewest(u)))) return null;
  // … and what the same server keeps for this one by a pairing: a row never says «at X» and «not at X» (the restore tester, 8)
  const names = new Set(given.map((p) => p.name));
  const there = new Set(partners().filter((p) => names.has(p.name)).flatMap((p) => p.units.filter((u) => u.snaps.length || oldNewest(u)).map((u) => u.unit)));
  const own = ['UnraidSecretaryOffice', set.place];
  const offsiteTo = [set.kopia ? T('lay.kopia') : null, ...(set.targets || []).map((t) => T(t.level === 'usb' ? 'lay.usb' : t.level === 'offsite' ? 'lay.offsite' : 'lay.folder', { name: t.name || t.id }))].filter(Boolean);
  const where = (x) => [...(x.mode === 'kopia' ? offsiteTo : []), bySettings(set, x.partner, x.partners) ? T('lay.partner') : null].filter(Boolean);
  // a share only its apps and VMs of which lie there as units of their own isn't empty afterwards: only what else was in it is missing (R5)
  const copy = copiesHold(there);
  const away = set.shares.filter((x) => !own.includes(x.name) && !there.has(`share:${x.name}`)).map((x) => ({ name: x.name, where: where(x), units: copy.units.get(x.name) || [] }));
  const known = new Set(set.shares.map((x) => x.name).filter((n) => !own.includes(n)));
  const units = (list, kind) => list.map((x) => ({ name: x.name, shares: [...new Set(dirsOf(x).filter((f) => known.has(f.share) && !(copy.unsure(kind, x) && !copy.has(f))).flatMap(copy.lacks))] })).filter((x) => x.shares.length);
  return { names: andList(given.map((p) => p.name)), of: given[0].of || set.host || '?', shares: away.filter((x) => !x.units.length && !copy.open.has(x.name)), part: away.filter((x) => x.units.length && !copy.open.has(x.name)),
    unsure: away.filter((x) => copy.open.has(x.name)).map((x) => ({ name: x.name, units: [...new Set([...x.units, ...copy.open.get(x.name)])] })),
    inside: copy.gaps(set.shares.filter((x) => known.has(x.name))), apps: units(apps(), 'app'), vms: units(vms(), 'vm') };
}

/**
 * 2.0.2 (the review's H3): what the old settings sent to a partner counts only while no partner that answered here knows better - the
 * ticket's partner said what it has. $to: the partners' names (an agent before it: not said, then any answer beats them)
 */
function bySettings(set, sent, to) {
  const told = tickets().filter((p) => !p.ended && p.looked !== null && !(p.units || []).some((u) => !u.known && !u.snaps.length && !oldNewest(u))).map((p) => p.name);
  if (!sent || !told.length) return !!sent;
  return Array.isArray(to) && (set.partners || []).length > told.length && to.some((n) => !told.includes(n));
}
/** The units of which only an earlier copy is left at a partner, as the page says them: «<unit>: <its newest moment>» */
const onlyOld = (list) => list.flatMap((p) => (p.units || []).filter((u) => !u.snaps.length && !u.sent && oldNewest(u)).map((u) => ({ unit: u.unit, text: T('pt.only_old_row', { unit: unitLabel(u.unit), name: p.name, when: date(oldNewest(u).creation) }) })));

/** Per share the names of the apps and VMs with a folder in it that passes the test - what comes back of a share only in part */
function unitsByShare(list, test) {
  const m = new Map();
  list.forEach((u) => dirsOf(u).filter((f) => f.share && test(f, u)).forEach((f) => m.set(f.share, [...new Set([...(m.get(f.share) || []), u.name])])));
  return m;
}
/** The folders of an app or VM, and the shares an app has as a whole */
const dirsOf = (u) => [...(u.folders || []), ...(u.shares || [])];

/**
 * 2.0.2: what the copies at a partner really hold ($there: its units, «share:<s>», «app:<a>», «vm:<v>»), folder by folder - the one
 * source for every «lies there» and «has a copy outside». A unit of an app or a VM is one dataset (`unit_holds`, the agent's
 * rspUnitMark()), never its other folders nor the shares it only has mounted; a share's copy is without the datasets of their own
 * in it (`own_ds`, `ds_in`). Kopia and a USB disk are asked per folder instead (`offsite`, `taken`, a disk's own list).
 *   has(f)     the folder is in one of them · lacks(f) what of it isn't: [] | the share | <share>/<folder> …
 *   inside(f)  the datasets inside a folder or share that is there, and no unit brings them; gaps(shares): all of them
 *   units      share => the apps and VMs whose own unit holds a folder in it
 *   unsure(kind, u)  its unit is there, and what is in it isn't known; open: share => their names, never said to be lost or kept
 */
function copiesHold(there) {
  // (an agent before 2.0.2 doesn't say what a unit holds: with one folder and no share there is only that one)
  const holds = (u) => (u.unit_holds !== undefined ? u.unit_holds : dirsOf(u).length === 1 && (u.folders || []).length === 1 ? [u.folders[0].path] : null);
  const all = [['app', apps()], ['vm', vms()]].flatMap(([kind, list]) => list.filter((u) => there.has(`${kind}:${u.name}`)).map((u) => ({ id: `${kind}:${u.name}`, u, holds: holds(u) })));
  const tops = all.flatMap((x) => x.holds || []);
  const below = (path, list) => list.some((t) => path === t || String(path).startsWith(`${t}/`));
  const has = (f) => below(f.path, tops) || (there.has(`share:${f.share}`) && f.own_ds !== true);
  const sent = all.flatMap((x) => (x.u.unit_ds ? [x.u.unit_ds] : x.holds || []));
  const inside = (f) => (f.ds_in || []).filter((d) => !sent.includes(`/mnt/user/${d}`));
  const blank = all.filter((x) => !x.holds);
  return {
    has, inside,
    gaps: (shares) => [...new Set([...shares.filter((x) => there.has(`share:${x.name}`)), ...all.flatMap((x) => dirsOf(x.u).filter((f) => below(f.path, x.holds || [])))].flatMap(inside))].sort(),
    lacks: (f) => (has(f) ? inside(f) : [there.has(`share:${f.share}`) ? String(f.path).slice('/mnt/user/'.length) : f.share]),
    units: unitsByShare(all.map((x) => x.u), (f, u) => below(f.path, all.find((x) => x.u === u).holds || [])),
    unsure: (kind, u) => blank.some((x) => x.id === `${kind}:${u.name}`),
    open: unitsByShare(blank.map((x) => x.u), (f) => !has(f)),
  };
}

/**
 * 2.0.4 (N5): what the gone server had that isn't here again, after this server's own set-up. The agent kept what steps 3 and 7 were
 * made of (state.old_server, restore-old.php: a list per backup of an old server); the same code makes the same list of it here, whatever
 * lies in the backup place now.
 */
const oldServers = () => (state && Array.isArray(state.old_server) ? state.old_server : []).filter((o) => o && o.view);
function withOld(o, fn) {
  const now = state;
  const set = o.view.server.set, same = (p) => String(p.of || '').toLowerCase() === String(set.host || '').toLowerCase();
  // a ticket that still lets this server in: what it answered since counts too
  const live = tickets().filter((p) => p.looked !== null && same(p));
  const kept = (o.view.partners || []).map((p) => live.find((q) => q.id === p.id) || p);
  state = { ...o.view, partners: [...kept, ...live.filter((q) => !kept.some((p) => p.id === q.id))], engine: { ...engine(), settings: false, kopia: false }, shares: [], shares_back: [],
    offsite: { from: 'packages', place: {}, shares: [], maps: {} } };
  try { return fn(); } finally { state = now; }
}
/**
 * One old server's lines, each once: {id (agent: RSO_ID_RE), text, now, had, done}. `now`, by the agent's one rule for all of them (rsoHere()): here ·
 * missing · asleep (not looked: neither) · part (an app with one of its folders empty or not there) · empty (a share that is here with nothing in it: maybe it always was). Two kinds: what lay in no copy
 * (at the partner whose ticket is here, or outside at all) - it stays until it is ticked; and what had a copy (`had`) - only while it is not here. What of
 * that is here, or was once (`back`), doesn't go without a word: `seen`, folded under the list until it is ticked too - an app started from its
 * template before anything was fetched has content as well. `same`: the old server has this one's name - nobody knows whether it is another one.
 */
function oldLeft(o) {
  const at = (id) => (o.here || {})[id] || 'asleep', back = o.back || [];
  const seen = [];
  const rows = withOld(o, () => {
    const f = moveFacts(), n = notAtTicket(), of = o.host || '?', out = new Map();
    const add = (id, text) => { if (!out.has(id)) out.set(id, { id, text: at(id) === 'empty' ? `${text}. ${T('old.empty_too')}` : text, now: at(id) }); };
    const each = (list, key) => list.forEach((x) => add(`share:${x.name}`, T(key, { share: x.name, names: x.units.join(', ') })));
    if (n) n.shares.forEach((x) => add(`share:${x.name}`, layText(x, n.of)));
    f.lostShares.forEach((x) => add(`share:${x}`, T('move.t_lay_none', { share: x, of })));
    each([...(n ? n.part : []), ...f.partShares], 'old.part');
    each([...(n ? n.unsure : []), ...f.unsure], 'old.unsure');
    [...(n ? n.inside : []), ...f.inside].forEach((x) => add(`inside:${x}`, T('old.inside', { path: x })));
    f.lostVms.forEach((x) => add(`vm:${x}`, T('old.vm', { name: x })));
    // … and what had a copy: where, only as far as somebody said so (`paths`: only these folders of an app)
    f.had.forEach((x) => {
      if (out.has(x.id)) return;
      const now = at(x.id), name = unitLabel(x.id);
      if (back.includes(x.id) || now === 'here') { seen.push({ id: x.id, name, now }); return; }
      const none = (o.hollow || {})[x.id] || [], gone = (o.absent || {})[x.id] || [];
      out.set(x.id, { id: x.id, had: true, now, text: now === 'empty' ? T('old.empty', { name })
        : now === 'part' ? T(!gone.length ? 'old.had_part' : none.length ? 'old.had_part_both' : 'old.had_part_gone', { name, n: gone.length, paths: andList(gone.length ? gone : none), empty: andList(none) })
          : T(`old.had_${x.how}${x.paths ? '_some' : ''}`, { name, partner: andList(x.names), paths: andList(x.paths || []) }) });
    });
    return [...out.values()];
  });
  rows.forEach((x) => { x.done = (o.done || []).includes(x.id); });
  // (had a copy, and its disk sleeps here: named apart, nothing to tick)
  const shown = rows.filter((x) => !x.had || x.now !== 'asleep');
  return { list: o.id, host: o.host || '?', same: !!o.host && String(o.host).toLowerCase() === String(state.host || '').toLowerCase(), when: o.when, rows: shown, open: shown.filter((x) => !x.done),
    seen: seen.filter((x) => !(o.done || []).includes(x.id)), unlooked: rows.filter((x) => x.had && x.now === 'asleep').map((x) => unitLabel(x.id)) };
}
async function oldTick(list, ids, on) {
  const j = await Office.api.post(`${ID}.old_done`, { list, ids, on });
  if (!j.ok) Office.toast(Office.errorText(j.error, ID), true);
  else if (j.state) state = j.state;
  render();
}
/** A list on «Onto a new server», above the steps: a tick per line, the ticked ones folded away and open again with a click */
function oldBlock(l) {
  if (!l.rows.length && !l.unlooked.length && !l.seen.length) return null;
  const part = el('div', 'rs-old');
  part.appendChild(el('div', 'rs-part-title', T(l.same ? 'old.title_same' : 'old.title', { name: l.host })));
  const lines = (list) => {
    const box = el('div');
    list.forEach((x) => {
      const row = el('label', 'check');
      const tick = el('input');
      tick.type = 'checkbox';
      tick.checked = x.done;
      tick.disabled = !Office.agent.running;
      tick.onchange = () => { tick.disabled = true; oldTick(l.list, [x.id], tick.checked); };
      row.append(tick, el('span', '', x.text));
      if (['here', 'asleep'].includes(x.now)) row.append(' ', chip(T(x.now === 'asleep' ? 'old.unlooked' : /^(share|inside):/.test(x.id) ? 'old.here' : 'old.here_unit'), 'quiet', T(x.now === 'asleep' ? 'old.unlooked_hint' : 'old.here_hint')));
      box.appendChild(row);
    });
    return box;
  };
  const lost = l.open.filter((x) => !x.had), had = l.open.filter((x) => x.had);
  if (lost.length) part.append(el('p', 'callout', T('old.text', { name: l.host, when: date(l.when) })), lines(lost));
  if (had.length) part.append(el('p', 'callout', T('old.had_text', { name: l.host })), lines(had));
  if (l.open.length || l.seen.length) {
    const all = button(T('old.all'), 'small plain', () => oldTick(l.list, [...l.open, ...l.seen].map((x) => x.id), true));
    all.disabled = !Office.agent.running;
    const act = el('div', 'rs-act');
    act.appendChild(all);
    part.append(el('p', 'role', T('old.stays')), act);
  } else if (l.rows.length) part.appendChild(el('p', 'role', T('old.none')));
  if (l.unlooked.length) part.appendChild(el('p', 'role', T('old.unlooked_list', { names: andList(l.unlooked) })));
  // what is here, by the names: a VM is only known to be set up, and one that was here and isn't any more has no content to speak of
  const gone = (x) => ['missing', 'empty'].includes(x.now), vm = (x) => x.id.startsWith('vm:');
  [['old.seen', l.seen.filter((x) => !gone(x) && !vm(x))], ['old.seen_vm', l.seen.filter((x) => !gone(x) && vm(x))], ['old.seen_gone', l.seen.filter(gone)]].forEach(([key, list]) => {
    if (!list.length) return;
    const names = el('ul', 'kback-list');
    list.forEach((x) => names.appendChild(el('li', '', x.name)));
    part.appendChild(fold(`move:${key}:${l.list}`, T(key, { n: list.length }), names, key === 'old.seen_gone' ? null : el('p', 'role', T('old.seen_text'))));
  });
  const done = l.rows.filter((x) => x.done);
  if (done.length) part.appendChild(fold(`move:old_done:${l.list}`, T('old.done', { n: done.length }), lines(done)));
  return part;
}

const layText = (x, of) => (x.where.length ? T('move.t_lay', { share: x.name, where: andList(x.where) }) : T('move.t_lay_none', { share: x.name, of }));

/**
 * ... as a list: per share where it lay last, then the apps and VMs that miss a folder because of it. In step 7 (`short`) only
 * those that lie elsewhere: the ones without any copy have their own list there
 */
function notAtBlock(short = false) {
  const n = notAtTicket();
  if (n && short) n.shares = n.shares.filter((x) => x.where.length);
  const miss = n ? [...n.apps, ...n.vms] : [];
  const old = short || !n ? [] : onlyOld(tickets());
  if (!n || !(n.shares.length || (!short && [n.part, n.unsure, n.inside, miss, old].some((x) => x.length)))) return null;
  const part = el('div', 'rs-not-at');
  const rows = (items) => { const ul = el('ul', 'kback-list'); items.forEach((x) => ul.appendChild(el('li', '', x))); part.appendChild(ul); };
  if (n.shares.length) {
    part.appendChild(el('p', 'callout warn', T('move.t_not_there', { n: n.shares.length, name: n.names })));
    rows(n.shares.map((x) => layText(x, n.of)));
  }
  if (short) return part;
  if (n.part.length) {
    part.appendChild(el('p', 'role', T('move.t_part', { name: n.names })));
    rows(n.part.map((x) => T('move.s7_part_row', { share: x.name, names: x.units.join(', ') })));
  }
  const say = (text, items) => { if (items.length) { part.appendChild(el('p', 'role', text)); rows(items); } };
  say(T('move.only_old'), old.map((x) => x.text));
  say(T('move.unsure'), n.unsure.map((x) => T('move.s7_part_row', { share: x.name, names: x.units.join(', ') })));
  say(T('move.t_inside', { name: n.names }), n.inside);
  say(T('move.t_not_units', { name: n.names }), miss.map((x) => T('move.s7_part_row', { share: x.name, names: x.shares.join(', ') })));
  part.appendChild(el('p', 'role', T('move.t_lay_set')));
  return part;
}

function ticketBlock(box, p) {
  const st = rstep(T('move.t_title', { name: p.name, of: p.of }), T(p.ended ? 'pt.sub_ended' : 'move.t_text', { name: p.name, of: p.of, until: date(p.expires) }));
  // asked from here, never by way of another page (2.0.1, F45); also a handover that ended (2.0.2: it may be let in again)
  const askHere = () => {
    const ask = button(T('pt.look'), 'small', () => partnerLook(p, ask));
    ask.disabled = !Office.agent.running || p.looking;
    const act = el('div', 'rs-act');
    act.appendChild(ask);
    return act;
  };
  if (p.ended) {
    st.append(endedNote(p), askHere());
    box.appendChild(st);
    return;
  }
  if (p.looked === null) {
    st.appendChild(el('div', 'role', T(p.looking ? 'pt.looking' : 'move.t_unknown', { name: p.name })));
    st.appendChild(askHere());
  }
  else if (p.reachable === false) st.appendChild(el('div', 'callout warn', T('pt.as_of', { name: p.name, when: date(p.looked), why: T('pt.why.' + (p.why || 'unreachable')) })));
  const list = el('div', 'box');
  p.units.forEach((u) => {
    const r = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name text', unitLabel(u.unit)));
    const meta = el('div', 'row-meta');
    // the place pulled already (its packages are what the page shows): no «first» any more
    if (u.unit === 'place') meta.appendChild(state.place.partner ? chip(T('move.t_done'), 'ok', T('move.t_done_hint')) : chip(T('move.t_first'), 'accent', T('move.t_first_hint')));
    if (u.snaps[0]) meta.append(el('span', '', date(u.snaps[0].creation)), el('span', '', fmt.size(u.snaps[0].referenced || 0)));
    else meta.appendChild(chip(noMoment(u), 'quiet'));
    if (u.snaps[0] && oldNewest(u)) meta.appendChild(chip(T('pt.old_n', { n: u.old.length }), 'warn', T('sh.partner_old', { name: p.name, when: date(oldNewest(u).creation) })));
    main.appendChild(meta);
    r.appendChild(main);
    const right = el('div', 'rs-right');
    const best = u.snaps[0] || oldNewest(u);
    if (best) right.appendChild(restoreButton(T('move.t_pull'), askOf(p.id, u.unit, best), T('rd.title.partner', { what: unitLabel(u.unit), name: p.name, when: date(best.creation) })));
    r.appendChild(right);
    list.appendChild(r);
  });
  st.appendChild(list);
  const more = el('a', '', T('move.t_more', { name: p.name }));
  more.href = '#/restore';
  more.onclick = (e) => { e.preventDefault(); openSection('partner:' + p.id); };
  const line = el('p', 'role');
  line.appendChild(more);
  st.appendChild(line);
  st.appendChild(el('div', 'role', T('move.t_shares')));
  const not = notAtBlock();
  if (not) st.appendChild(not);
  else if (p.looked !== null && !(state.server && state.server.set)) st.appendChild(el('div', 'role', T('move.t_not_later', { of: p.of, name: p.name })));
  box.appendChild(st);
}

// ------------------------------------------------------------------ onto a new server
// what he knows of Kopia and the shares for it (agent: rsOffsite(); an older agent: nothing)
const offsite = () => (state && state.offsite) || { from: null, place: {}, shares: [], maps: {} };
/** Kopia's place of the packages: what Office.kopiaBack needs, with placeholders where he doesn't know */
const kopiaBackFacts = () => {
  const o = offsite();
  return { client: o.client || null, root: o.root || null, repo: o.repo || null, maps: o.maps || {}, container: o.container || 'kopia',
    whole: typeof o.whole === 'string' ? o.whole : null, linked: Array.isArray(o.linked) ? o.linked : [],
    place: { share: 'UnraidSecretaryOffice', dir: 'backup', split: false, parts: [], known: !!o.from, ...o.place }, last: (o.place || {}).last || null, fold };
};

/**
 * What this server's shares and VMs leave on a new one. Here (settings of its own): what its backups made — a share, an
 * app's folder or a VM comes back when a copy lives outside (offsite after a Kopia copy, a partner's newest copy, or what a
 * partner keeps of it). On a new server with the gone one's backup place (no settings here): as that server had them set
 * (state.server.set, each folder's `offsite`) — settings, said so; a restore ticket's units count as kept once its partner answered (before that: `unasked`).
 *   known      false: nothing is known of the old server — then nothing may be said to be lost, nor that everything is safe
 *   shares     every share, with its storage as it was · first: the ones step 2 creates, the office's own and those an app
 *              or VM gets data back into (and appdata: Kopia lives there) · paths: those of them Kopia writes into
 *   lostShares no copy outside at all · partShares: only what some apps and VMs have in it ({name, units}) · lostVms
 *   unsure     shares with a folder of an app or VM whose copy at the partner is there and nobody knows what is in it ({name, units}):
 *              neither lost nor kept · inside: datasets of their own in a share at the partner - its copy is without them (2.0.2, copiesHold())
 *   usbShares, usbVms, usbApps (2.0.0): their only copy outside the server's own pools is on a USB disk (here: the level «USB
 *              disk» a run made; on a new server: what went offsite there while only a USB disk took copies) — never «lost»,
 *              and never called safe: the disk stood beside the server. usbApps: only those whose share isn't there as a whole
 *   unasked    {shares, vms}: only at a partner that never answered its ticket - whether it has them, nobody knows · had: what had a copy, {id, how, names}
 *   flash      where the flash as a source of its own (snapshot mode) goes: offsite | usb | null
 * On a new server every place that took copies got the same: whatever went offsite (the agent's `taken`, the engine's rule), and
 * «main» counts as one of them. A USB disk of plain files connected here is not asked by the settings but by its own list (`usb`).
 * The backup place and the office's own share are step 3, never in the lists of what is lost.
 */
function moveFacts() {
  // a ticket the partner never answered (2.0.4): its units are what it was given for, nobody has seen them there. Nothing is said to be lost
  // for that, and nothing to be there: `unasked`, what would have no copy without them
  const asked = tickets().filter((p) => p.looked === null).flatMap((p) => (p.units || []).map((u) => u.unit));
  const f = moveFactsBy(asked, true);
  if (!asked.length) return { ...f, unasked: { shares: [], vms: [] } };
  const sure = moveFactsBy(asked, false);
  const of = (x) => [...x.lostShares, ...x.partShares.map((y) => y.name)];
  const shares = of(sure).filter((n) => !of(f).includes(n)), vmsOut = sure.lostVms.filter((n) => !f.lostVms.includes(n));
  const open = new Set([...shares.map((n) => `share:${n}`), ...vmsOut.map((n) => `vm:${n}`), ...f.had.filter((x) => !sure.had.some((y) => y.id === x.id)).map((x) => x.id)]);
  const who = [...new Set(tickets().filter((p) => p.looked === null).map((p) => p.name))];
  return { ...f, unasked: { shares, vms: vmsOut }, had: f.had.map((x) => (open.has(x.id) ? { id: x.id, how: 'ask', names: who } : sure.had.find((y) => y.id === x.id) || x)) };
}
/** $asked: the units of tickets nobody answered yet, $count: as if they were there */
function moveFactsBy(asked, count) {
  const o = offsite();
  const here = (state.shares || []).filter((x) => !x.flash);
  const set = (state.server && state.server.set) || null;
  const useHere = here.length > 0 || !set || !(set.shares || []).length;
  const byKopia = useHere ? (f) => f.protection === 'offsite' : (f) => (f.offsite || []).length > 0;
  const noted = (f) => ((f.protection_note || {}).partners || []).length > 0 || (f.at_partner || []).length > 0;
  const byName = new Map(useHere ? sharesBack().map((x) => [x.name, x]) : set.shares.map((x) => [x.name, x]));
  // the old server's places besides «main» (its server/targets.ini): an offsite one keeps what went offsite like «main» does; one in a
  // folder on that server is gone with it; a USB disk is a level of its own - by its own list where that very disk is connected here
  const old = useHere ? [] : set.targets || [];
  const offSet = !useHere && (!!set.kopia || old.some((t) => t.level === 'offsite'));
  const lists = useHere ? [] : targets().rows.filter((r) => !r.own && r.mode === 'files' && r.list && !r.list.cut && (old.some((t) => t.id === r.id) || (!!set.host && r.server === set.host)));
  const blind = old.some((t) => t.level === 'usb' && !lists.some((r) => r.id === t.id));
  const onUsb = (went, has) => (blind && went) || lists.some((r) => ((has || {}).disks || []).includes(r.name));
  // did a folder go offsite there? (`taken`; an agent before it: «main»'s parts - never enough for a VM, whose disks only `vm_kopia` looked at -, or its share as a whole)
  const went = (f, vm) => (f.taken === undefined ? (!vm && (f.offsite || []).length > 0) || (byName.get(f.share) || {}).mode === 'kopia' : f.taken === true);
  // the units a partner has: a ticket's (not one it was asked for and has nothing of) and what the settings sent; here: what the partners named
  const there = new Set(useHere ? [...apps(), ...vms(), ...sharesBack()].flatMap((x) => (x.at_partner || []).map((c) => c.unit))
    : [...tickets().filter((p) => p.looked !== null).flatMap((p) => (p.units || []).filter((u) => u.known !== true || (u.snaps || []).length || oldNewest(u)).map((u) => u.unit)),
      ...[...set.shares.filter((x) => bySettings(set, x.partner, x.partners)).map((x) => `share:${x.name}`),
        ...(set.vm_partner || []).filter((n) => bySettings(set, true, (set.vm_partners || {})[n])).map((n) => `vm:${n}`)].filter((u) => !asked.includes(u)),
      ...(count ? asked : [])]);
  const copy = copiesHold(there);
  const atPartner = (x) => !!x && there.has(`share:${x.name}`);
  const shareKept = useHere ? (x) => !!x && (byKopia(x) || noted(x)) : (x) => !!x && ((x.mode === 'kopia' && offSet) || atPartner(x));
  const shareUsb = useHere ? (x) => !!x && x.protection === 'usb' : (x) => !!x && onUsb(x.mode === 'kopia', x.usb);
  const folderKept = (f, vm = false) => (useHere ? byKopia(f) || noted(f) : offSet && went(f, vm)) || copy.has(f);
  // (null: a rule could have left a disk of the VM out - then no state of the folder says that the disk is in it)
  const folderUsb = (f, vm = false) => (useHere ? f.protection === 'usb' : f.taken !== null && onUsb(went(f, vm), f.usb));
  const whole = (v, test) => (v.folders || []).length > 0 && !v.disks_else && v.folders.every((f) => test(f, true));
  const vmGone = (v) => !useHere && offSet && (set.vm_kopia || []).includes(v.name);        // (all its disks went offsite)
  const vmKept = (v) => (useHere ? (v.at_partner || []).length > 0 : there.has(`vm:${v.name}`)) || vmGone(v) || whole(v, folderKept);
  const places = ['UnraidSecretaryOffice', useHere ? state.place.share : set.place];
  // here: the shares set up at Mr. Backupsy's and those he was told to leave open (2.0.4: no section for them - up to then nothing said that they have no copy).
  // Before the set-up nothing is known: a new server's own empty shares say nothing about where the copies are (`known`, step 3 asks then)
  const names = !useHere ? set.shares.map((x) => x.name) : here.length ? [...new Set([...here, ...sharesBack()].map((x) => x.name))] : [];
  // what apps and VMs get back, share by share
  const kopiaShares = new Set();
  const keeps = (f) => { if (byKopia(f)) kopiaShares.add(f.share); return true; };
  const keptVms = vms().filter(vmKept).map((v) => ({ name: v.name, folders: v.folders, vm: true, gone: vmGone(v) }));
  const units = unitsByShare([...apps(), ...keptVms], (f, u) => (u.gone || folderKept(f, !!u.vm)) && !places.includes(f.share) && keeps(f));
  const out = names.filter((n) => !places.includes(n) && byName.has(n) && !shareKept(byName.get(n)));
  const lost = out.filter((n) => !shareUsb(byName.get(n)));
  // 2.0.2: a VM of which the copy outside has only some of the disks isn't kept - what is missing can be on a USB disk
  const vmAll = (v) => vmGone(v) || (vmKept(v) && !v.disks_else && (copy.unsure('vm', v) || (v.folders || []).every((f) => folderKept(f, true))));
  const vmUsb = (v) => !vmAll(v) && whole(v, (f, vm) => folderKept(f, vm) || folderUsb(f, vm));
  const appUsb = (a) => [...(a.folders || []), ...(a.shares || [])].filter((f) => !folderKept(f) && folderUsb(f));
  // … and what comes back only from a USB disk
  const usbUnits = unitsByShare([...apps().map((a) => ({ name: a.name, folders: appUsb(a) })), ...vms().filter(vmUsb).map((v) => ({ name: v.name, folders: v.folders }))], (f) => !places.includes(f.share));
  const inShare = (n) => [...new Set([...(units.get(n) || []), ...(usbUnits.get(n) || [])])];
  // 2.0.2: what a partner's copy is without, and nothing else outside has it either
  const other = (path) => [...apps().map((a) => [a, false]), ...vms().map((v) => [v, true])].some(([u, vm]) => dirsOf(u).some((f) => `/mnt/user/${path}/`.startsWith(`${f.path}/`) && (useHere ? byKopia(f) || f.protection === 'usb' : (offSet && went(f, vm)) || folderUsb(f, vm))));
  const keptWhole = new Set(names.filter((n) => byName.has(n) && (shareUsb(byName.get(n)) || (useHere ? byKopia(byName.get(n)) : byName.get(n).mode === 'kopia' && offSet))));        // Kopia and a USB disk take the datasets in a share along
  const lie = names.map((n) => byName.get(n)).filter((x) => x && !places.includes(x.name) && atPartner(x));
  // (here the runs say it: what every partner that has the share is without)
  const ran = (x) => { const n = x.protection_note || {}, l = n.lacks || []; return l.length && l.length >= (n.partners || []).length ? l[0].list.filter((d) => l.every((y) => y.list.includes(d))).map((d) => `${x.name}/${d}`) : []; };
  const inside = (useHere ? lie.flatMap(ran) : copy.gaps(lie)).filter((d) => !other(d) && !keptWhole.has(d.split('/')[0]));
  const open = new Map([...copy.open].filter(([n]) => lost.includes(n)));
  const sorted = (list) => [...list].filter((n) => n && !places.includes(n)).sort((a, b) => a.localeCompare(b));
  // 2.0.4: what had a copy, for the list that stays after the set-up (oldLeft()): {id, how, names} - `at` a partner that answered and said so, `ask` one that didn't, `usb` only on a
  // USB disk, `set` by the settings alone (what really arrived nobody here knows); an app with only some of its folders there: `paths`, these. Not an app's or a VM's package of an earlier run, nor Kopia itself
  const holders = (units, test) => [...new Set(tickets().filter((p) => p.looked !== null && (p.units || []).some((u) => units.includes(u.unit) && test(u))).map((p) => p.name))];
  const seen = (u) => (u.snaps || []).length > 0 || !!oldNewest(u);
  const hadOf = (id, units, out) => {
    const names = holders(units, seen), ask = names.length ? [] : holders(units, (u) => u.known !== true);        // (its ticket names it, its answer didn't)
    return { id, how: names.length ? 'at' : ask.length ? 'ask' : out ? 'set' : 'usb', names: names.length ? names : ask };
  };
  const said = copiesHold(new Set(tickets().filter((p) => p.looked !== null).flatMap((p) => (p.units || []).filter(seen).map((u) => u.unit))));
  const hadApp = (a) => {
    const x = hadOf(`app:${a.name}`, ofUnit('app', { ...a, shares: [] }), a.folders.some((f) => folderKept(f)));
    if (x.how === 'ask' || (x.how === 'at' && said.unsure('app', a))) return x;            // (what is in its copy isn't known: no word of a part)
    const lie = a.folders.filter((f) => (x.how === 'at' ? said.has(f) : x.how === 'set' ? folderKept(f) : folderUsb(f)));
    const paths = (lie.length ? lie.map((f) => f.path) : a.unit_holds || []).map((p) => String(p).slice('/mnt/user/'.length));
    return lie.length === a.folders.length || !paths.length ? x : { ...x, paths };
  };
  const ofUnit = (kind, u) => [`${kind}:${u.name}`, ...dirsOf(u).filter((f) => f.own_ds !== true).map((f) => `share:${f.share}`)];
  const had = useHere ? [] : [...names.filter((n) => !places.includes(n) && byName.has(n) && (shareKept(byName.get(n)) || shareUsb(byName.get(n)))).map((n) => hadOf(`share:${n}`, [`share:${n}`], shareKept(byName.get(n)))),
    ...apps().filter((a) => !a.stale && !a.offsite_kopia && (a.folders || []).some((f) => folderKept(f) || folderUsb(f))).map(hadApp),
    ...vms().filter((v) => !v.stale && (vmAll(v) || vmUsb(v))).map((v) => hadOf(`vm:${v.name}`, ofUnit('vm', v), vmAll(v)))];
  const stores = new Map((o.shares || []).map((x) => [x.name, x]));
  return {
    known: names.length > 0,
    shares: names.map((n) => ({ name: n, primary: null, secondary: null, ...stores.get(n) })),
    first: ['UnraidSecretaryOffice', ...sorted(new Set([...units.keys(), ...usbUnits.keys(), ...names.filter((n) => n === 'appdata')]))], paths: ['UnraidSecretaryOffice', ...sorted(kopiaShares)],
    kopia: useHere ? !!engine().kopia : !!set.kopia,
    asSet: useHere ? null : { name: set.host || '?', when: state.run_time },
    flash: (useHere ? !!engine().kopia || (state.flash_backup || {}).protection === 'offsite' : offSet) ? 'offsite'
      : (useHere ? (state.flash_backup || {}).protection === 'usb' : old.some((t) => t.level === 'usb')) ? 'usb' : null,
    lostShares: lost.filter((n) => !inShare(n).length && !open.has(n)), partShares: lost.filter((n) => inShare(n).length && !open.has(n)).map((n) => ({ name: n, units: inShare(n) })),
    unsure: [...open].map(([n, list]) => ({ name: n, units: [...new Set([...inShare(n), ...list])] })), inside,
    lostVms: vms().filter((v) => !vmAll(v) && !vmUsb(v)).map((v) => v.name), had,
    usbShares: out.filter((n) => shareUsb(byName.get(n))), usbVms: vms().filter(vmUsb).map((v) => v.name),
    usbApps: apps().filter((a) => appUsb(a).some((f) => lost.includes(f.share) || f.own_ds === true)).map((a) => a.name),
  };
}

/**
 * Onto a new server (this one burnt, was stolen or retired): the whole way, in the order it has to go — Unraid, the first
 * shares, the backup place (Kopia by hand: the shared parts of core.js Office.kopiaBack; a partner's restore ticket), the
 * office, the data, only then the backup — and by name what doesn't come back. Printed on the old server it has that
 * server's own values in every command, never a password or key. The same steps are in docs/GUIDE.md «Onto a new server».
 */
function moveSection() {
  // 2.0.4 (N3): paper is for the day this server is gone - never printed from an older look (a page open since before the last backup)
  const print = button(looking ? T('move.print_look') : T('move.print'), 'small plain', async () => {
    const at = view, began = Date.now();
    looking = true;
    openSection('move');
    if (view) render();
    const j = await load(true);
    if (view !== at) return;                       // gone to another page meanwhile
    openSection('move');
    // (`age`: by the server's clock. The agent busy or away: the answer is the last look he kept - that one is no paper to keep)
    if (j && j.ok && typeof j.age === 'number' && j.age <= (Date.now() - began) / 1000 + 15) { setTimeout(() => window.print(), 100); return; }
    const say = el('div');
    say.append(el('p', '', T('move.print_old', { when: state && state.time ? fmt.date(state.time, true) : '?' })), el('p', '', T(Office.agent.running ? 'move.print_busy' : 'move.print_away')));
    Office.dialog({ title: T('move.print_not'), body: say, buttons: [{ text: Office.t('common.close') }] });
  });
  print.disabled = looking;
  const s = sectionBox(T('move.title'), T(engine().settings === false ? 'move.sub_new' : 'move.sub'), print, { place: 'move.title' });
  const o = offsite();
  const f = moveFacts();
  const kb = kopiaBackFacts();
  const readUp = Office.guideLine(T('guide.line_new'), 'k7');          // the public guide's chapter «when the whole server is gone»
  if (readUp) s.appendChild(readUp);
  const box = el('div', 'box rs-guide');
  const role = (key, params) => el('div', 'role', T(key, params));
  const list = (items) => { const u = el('ul', 'kback-list'); items.forEach((x) => u.appendChild(el('li', '', x))); return u; };
  const step = (title, ...kids) => {
    const st = rstep(title);
    kids.flat().filter(Boolean).forEach((x) => st.appendChild(x));
    box.appendChild(st);
  };
  const store = (n) => (n === 'array' ? T('needs.array') : n);
  const was = (x) => (x.primary ? T('move.was', { name: x.name, settings: [T('needs.o_primary', { name: store(x.primary) }), x.secondary ? T('needs.o_secondary', { name: store(x.secondary) }) : ''].filter(Boolean).join(', ') }) : x.name);
  const wasOr = (x) => (x.primary ? was(x) : T('move.was_unknown', { name: x.name }));
  // Unraid 7.4's ⟦Add Share⟧ takes only these names (ShareEdit.page); an old share, or one made by hand, can have another
  // (Kopia: a similar name does, its path is the user's; from a disk of plain files he looks for the share by its own name)
  const odd = (names) => {
    const n = names.filter((x) => !unraidTakes(x));
    const takes = n.filter(restoriTakes), other = byDisk ? [] : n.filter((x) => !restoriTakes(x));
    return n.length ? [other.length ? role('move.odd_name', { names: other.join(', ') }) : null, ...(!takes.length ? [] : [role('move.odd_command', { names: takes.join(', ') }), ...takes.map((x) => { const p = el('div', 'role'); p.appendChild(asCommand(copyCode(shareCommand(x, shareOf(x).primary)))); return p; })])] : null;
  };
  const shareOf = (n) => f.shares.find((x) => x.name === n) || { name: n };
  const old = f.asSet ? f.asSet.name : state.host || '?';
  const isBack = !!f.asSet;                                   // the gone server's backup place is here already
  // the partner offices that keep the backup place (a pair's or a ticket's unit with a moment)
  const placeAt = [...new Set(partners().filter((p) => (p.units || []).some((u) => u.unit === 'place' && ((u.snaps || []).length || u.sent || oldNewest(u)))).map((p) => p.name))];
  const onlyOlds = onlyOld(partners()), oldPlace = onlyOlds.filter((x) => x.unit === 'place').map((x) => x.text);

  // a partner that wasn't asked yet, or whose answer says nothing of the backup place: nothing is claimed lost
  const placeMaybe = partners().filter((p) => p.kind === 'pair' && !placeAt.includes(p.name) && (p.looked === null || p.why === 'no_pair' || (p.units || []).some((u) => u.unit === 'place' && !u.known))).map((p) => p.name);
  const here = !isBack && engine().settings === true;         // Mr. Backupsy is set up here: what goes offsite is known
  const how = isBack ? (o.enabled ? 'ok' : 'none') : o.from ? (o.place || {}).how : here && !engine().kopia ? 'off' : null;
  // this server's USB disks in Kopia mode that got a copy (his own rows, rstLastCopy()): every run sends the backup place to each
  const disks = here ? targets().rows.filter((x) => x.own && x.kind === 'usb' && x.last && x.last.time).map((x) => x.name || x.id) : [];
  // … of them the unencrypted ones (plain files): read without Kopia and without a password - their own sentence
  const fdisks = here ? targets().rows.filter((x) => x.own && x.kind === 'usb' && x.mode === 'files' && x.last && x.last.time).map((x) => x.name || x.id) : [];
  const kdisks = disks.filter((n) => !fdisks.includes(n));
  // … and whether a disk is a way on this page at all: one of those, one connected here for restore, or the place fetched from one
  const diskWay = disks.length > 0 || !!state.place.target || targets().rows.some((x) => !x.own);
  // … a disk of plain files has other buttons («States…»), and its states are listed with the share, app or VM itself
  const conn = targets().rows.filter((x) => !x.own && x.mode === 'files');
  // the move goes by such a disk: one connected here, the backup place fetched from it or from nowhere yet. Then the page shows that
  // way only; Kopia and the others are behind one question (2026-12-16: five steps for Kopia beside a disk that needs none)
  const byDisk = state.place.target ? /^files@/.test(state.place.target.from || '') : !state.place.partner && conn.length > 0;
  const filesWay = fdisks.length > 0 || conn.length > 0 || byDisk;
  const kopiaWay = diskWay && (!filesWay || kdisks.length > 0 || targets().rows.some((x) => !x.own && x.mode !== 'files'));
  const onlyHere = here && (how === 'local' || (how === 'off' && !kb.last)) && !placeAt.length && !placeMaybe.length && !disks.length;       // no copy of the backup place outside

  oldServers().map(oldLeft).forEach((l, i) => { const b = i && !l.open.length && !l.seen.length ? null : oldBlock(l); if (b) box.appendChild(b); });
  if (state.old_broken) box.appendChild(el('p', 'callout warn', T('old.broken', { path: state.old_broken })));
  if (!f.known && !byDisk) box.appendChild(el('p', 'callout', T('move.unknown')));
  else if (isBack) box.appendChild(el('p', 'callout', T(f.kopia && !byDisk ? 'move.back' : 'move.back_no_kopia', { name: old })));

  const flash = () => {
    const mode = o.from ? o.flash : (here && engine().flash) || null;
    if (mode === 'tar') return onlyHere || (isBack && !state.flash) ? null : role('move.s1_flash_tar', { path: state.flash && isBack ? state.flash.path : '/mnt/user/UnraidSecretaryOffice/backup/flash/flash.tar.gz' });
    if (mode === 'snapshot' && f.flash) return role(f.flash === 'usb' ? 'move.s1_flash_usb' : 'move.s1_flash_snapshot');
    return role(mode === null ? 'move.s1_flash_unknown' : 'move.s1_flash_off');
  };
  step(T('move.s1'), role('move.s1_text'), flash());

  step(T('move.s2'), role('move.s2_text'), list(f.known ? f.first.map((n) => was(shareOf(n))) : ['UnraidSecretaryOffice', 'appdata', T('move.s2_domains')]),
    f.known ? odd(f.first) : null, role('move.s2_pools'), role('move.s2_docker'));

  // Kopia's five parts: open where a copy lies there or nothing is known; Kopia switched off here: only a question to unfold
  // (an old copy that is the only one stays open); the place only local, but something else in Kopia: a) to c), for step 5
  const guide = how !== 'local' && how !== 'none' && !(how === 'off' && (!kb.last || placeAt.length > 0));
  const others = how === 'local' && here ? f.paths.filter((n) => n !== 'UnraidSecretaryOffice') : [];
  const parts = () => [role('move.s3_kopia'), Office.kopiaBack.need(kb), ...Office.kopiaBack.parts({ ...kb, shares: f.known ? f.paths : ['UnraidSecretaryOffice', 'appdata', 'domains'] })];
  const folded = (key, ...kids) => { const d = fold(`move:${key}`, T(`move.${key}`), ...kids); d.dataset.printOpen = '1'; return d; };
  const off = how !== 'off' ? null : kb.last ? el('p', placeAt.length || disks.length ? 'role' : 'callout warn', T('move.s3_off')) : onlyHere ? el('p', 'callout warn', T('move.s3_only_here')) : null;
  if (byDisk) {
    const got = conn.some((x) => state.place.target && state.place.target.id === x.key);
    const other = [placeAt.length ? role('move.s3_partner', { names: andList(placeAt) }) : !f.known ? role('move.s3_partner_ask') : null, ...(guide || how === 'off' ? parts() : [])].filter(Boolean);
    step(T('move.s3'), role('move.s3_text'), state.place.target && !got ? role('move.s3_target_done', { name: state.place.target.name, when: date(state.place.target.time) }) : null,
      filesMoveLines('s3'), other.length ? folded('s3_elsewhere', ...other) : null);
  } else step(T('move.s3'), role('move.s3_text'),
    state.place.partner ? role('move.s3_partner_done', { name: state.place.partner.name, when: date(state.place.partner.time) })
      : placeAt.length ? role('move.s3_partner', { names: andList(placeAt) }) : !f.known ? role('move.s3_partner_ask') : null,
    !state.place.partner && oldPlace.length ? [role('move.only_old'), list(oldPlace)] : null,
    here && placeMaybe.length && !placeAt.length ? role('move.s3_partner_unsure', { names: andList(placeMaybe) }) : null,
    // a backup disk (USB, Kopia mode): he reads it himself, so the office comes first - like the partner's way
    state.place.target ? role('move.s3_target_done', { name: state.place.target.name, when: date(state.place.target.time) })
      : kdisks.length ? role('move.s3_target', { names: andList(kdisks) }) : !f.known && !fdisks.length ? role('move.s3_target_ask') : null,
    !state.place.target && fdisks.length ? role('move.s3_files_own', { names: andList(fdisks) }) : null,
    // a USB disk of plain files this server reads for restore, or found plugged in: connect, fetch the backup place - no password
    filesMoveLines('s3'),
    how === 'local' && !isBack ? (disks.length ? role('move.s3_local_usb') : placeAt.length || placeMaybe.length ? role('move.s3_local_partner') : el('p', 'callout warn', T('move.s3_only_here'))) : null,
    how === 'never' ? (disks.length ? role('move.s3_never_usb') : el('p', 'callout warn', T('move.s3_never'))) : null,
    off, guide ? parts() : how === 'off' ? folded('s3_earlier', ...parts()) : null,
    others.length ? folded('s3_rest', Office.kopiaBack.need({ ...kb, root: null, last: null }), ...Office.kopiaBack.parts({ ...kb, shares: others }).slice(0, 3)) : null);
  partners().filter((p) => p.kind === 'ticket').forEach((p) => ticketBlock(box, p));

  step(T('move.s4'), role('move.s4_text'), role('move.s4_not_yet'));

  const rest = f.shares.filter((x) => !f.first.includes(x.name));
  step(T('move.s5'), !f.known ? role('move.s5_shares_unknown') : !rest.length ? null : rest.some((x) => x.primary) ? [role('move.s5_shares'), list(rest.map(wasOr))] : [role('move.s5_shares_none'), list(rest.map((x) => x.name))],
    f.known ? odd(rest.map((x) => x.name)) : null, (guide || others.length) && !byDisk ? role('move.s5_path') : null, kopiaWay ? role('move.s5_target') : null, filesWay ? role('move.s5_files') : null, role('move.s5_apps'), noAppParts(), moveNets(isBack), role('move.s5_vms'), role('move.s5_data'), role(byDisk ? 'move.s5_appdata_disk' : 'move.s5_appdata'));

  step(T('move.s6'), (guide || others.length) && !byDisk ? [role('move.s6_path', { root: kb.root || Office.t('kback.ph_root'), host: '/mnt/addons/UnraidSecretaryOffice/snapshots' }), role('move.s6_root'), role('move.s6_go')] : role('move.s6_go_only'));

  const usbOnly = [...f.usbShares, ...f.usbApps, ...f.usbVms];
  const unasked = [...f.unasked.shares, ...f.unasked.vms];
  const lost = f.lostShares.length + f.partShares.length + f.unsure.length + f.inside.length + f.lostVms.length + usbOnly.length + unasked.length;
  step(T('move.s7'), !f.known ? role('move.s7_unknown') : [
    !lost && !onlyOlds.length && !(notAtTicket() || { shares: [] }).shares.length ? role('move.s7_none', { name: old }) : null,
    f.lostShares.length ? [role('move.s7_shares', { name: old }), list(f.lostShares)] : null,
    notAtBlock(true),
    f.partShares.length ? [role('move.s7_part'), list(f.partShares.map((x) => T('move.s7_part_row', { share: x.name, names: x.units.join(', ') })))] : null,
    onlyOlds.length ? [role('move.only_old'), list(onlyOlds.map((x) => x.text))] : null,
    unasked.length ? [role('move.unasked', { names: andList([...new Set(tickets().filter((p) => p.looked === null).map((p) => p.name))]) }), list(unasked)] : null,
    f.unsure.length ? [role('move.unsure'), list(f.unsure.map((x) => T('move.s7_part_row', { share: x.name, names: x.units.join(', ') })))] : null,
    f.inside.length ? [role('move.s7_inside', { name: old }), list(f.inside)] : null,
    f.lostVms.length ? [role('move.s7_vms', { name: old }), list(f.lostVms)] : null,
    usbOnly.length ? [role('move.s7_usb', { name: old }), list(usbOnly)] : null,
    (guide || others.length || disks.length) && !byDisk ? role('move.s7_acl') : null,
    f.asSet ? role('move.s7_as_set', { name: old, when: date(f.asSet.when) }) : null].flat(),
    // … and only at the end, on the user's word: the disk of plain files becomes this server's (nothing was written to it before)
    filesMoveLines('s7'));
  s.appendChild(box);
  return s;
}

/** Step 5, before the templates: the Docker networks the apps need — those not here; printed on the old server: all it has */
function moveNets(isBack) {
  const all = (state.networks || {}).list || [];
  if (isBack) return netsBlock(all.filter((n) => n.here !== true), null);
  const own = all.filter((n) => !n.unraid);
  if (!own.length) return null;
  const box = el('div', 'role', T('move.s5_nets', { n: own.length }));
  own.forEach((n) => box.appendChild(n.taken ? el('div', '', `${n.name}: ${T('net.' + n.taken, { subnet: n.subnet })}`) : codeBlock(n.command)));
  return box;
}

/**
 * The move page's lines for a USB disk of plain files: in step 3 a disk found plugged in («Connect for restore…») and one
 * connected («Fetch the backup place…», «States…»); in step 7 «Take this disk over…» for a connected one. None here: nothing.
 */
function filesMoveLines(where) {
  const tg = targets();
  const out = [];
  const line = (text, ...buttons) => { const d = el('div', 'role rs-uf-move', text + ' '); buttons.filter(Boolean).forEach((b) => { b.disabled = b.disabled || !Office.agent.running; d.append(b, ' '); }); out.push(d); };
  const conn = (tg.rows || []).filter((x) => x.mode === 'files' && !x.own);
  if (where === 's3') {
    (tg.found || []).filter((x) => x.mode === 'files' && x.id && x.whose !== 'none').forEach((x) => line(T('move.s3_files_found', { label: x.label, name: x.server_name || '?' }),
      button(T('tg.connect'), 'small', () => filesConnectDialog(x))));
    conn.forEach((x) => {
      const got = state.place.target && state.place.target.id === x.key;
      const fetch = button(T('tg.fetch_place'), 'small', () => restoreDialog({ kind: 'usb_place', usb: x.key }, T('uf.title_place', { name: x.name || x.label })));
      fetch.disabled = !canRestore();
      line(T(got ? 'move.s3_files_got' : 'move.s3_files', { name: x.name || x.label, server: x.server || '?' }), got ? null : fetch, button(T('uf.states'), 'small plain', () => filesStatesDialog(x.key)));
    });
  } else {
    conn.forEach((x) => line(T('move.s7_files_adopt', { name: x.name || x.label, server: x.server || '?' }),
      button(T('uf.adopt'), 'small plain', () => filesAdoptDialog({ fs_uuid: x.fs_uuid, label: x.label || x.name, server_name: x.server }))));
  }
  return out;
}

// ------------------------------------------------------------------ restoring: preview and start
/** Params from the agent made readable: sizes, dates, lists, the reasons behind a "why" */
function nice(params) {
  const out = {};
  Object.entries(params || {}).forEach(([k, v]) => {
    if (v === null || v === undefined) out[k] = '';
    else if (Array.isArray(v)) out[k] = snapAt(v.join(', '));
    else if (typeof v === 'object') return;
    else if (['need', 'free', 'bytes'].includes(k) && typeof v === 'number') out[k] = fmt.size(v);
    else if (['when', 'time', 'disks'].includes(k) && typeof v === 'number') out[k] = fmt.date(v);
    else if (k === 'why') out[k] = T('why.' + v);
    else if (['primary', 'secondary'].includes(k) && v === 'array') out[k] = T('needs.array');
    else out[k] = typeof v === 'string' ? snapAt(v) : v;
  });
  return out;
}

/** A blocker or a refusal in words */
const problemText = (p) => Office.errorText({ key: p.key, params: nice(p.params) }, ID);

/**
 * A path below a USB disk's mount (/mnt/addons/…/targets/<id>/<server>/<unit>/<state>/…) as one knows it: an app's or a VM's
 * part (domains/win), of a share or the flash that name first (Fotos/2024); null: no such path
 */
function usbPath(path) {
  const m = /^\/mnt\/addons\/UnraidSecretaryOffice\/targets\/[^/]+\/[^/]+\/((?:Shares|Apps|VMs)\/([^/]+)|Flash)\/\d{4}-\d\d-\d\d_\d{4}(?:\/+([^]*))?$/.exec(String(path));
  if (!m) return null;
  return /^(Apps|VMs)/.test(m[1]) && m[3] ? m[3] : [m[2] || m[1], m[3]].filter(Boolean).join('/');
}

/** What a copy step takes from a USB disk, its paths as usbPath() says them; null: no step of that kind */
function usbFrom(s) {
  if (s.do !== 'copy') return null;
  const all = (Array.isArray(s.sources) && s.sources.length ? s.sources : [s.from]).map(usbPath);
  return all.length && all.every((x) => x !== null) ? all.join(' + ') : null;
}

/** A step's line gets as its title the whole path where its words leave it out (the log has it, too) */
function stepTitle(node, s) {
  if (usbFrom(s) !== null) node.title = stepText(s, true);
  return node;
}

/** One step of a plan or a journal in words; whole: with a USB disk's path as it is mounted */
function stepText(s, whole = false) {
  let key = s.do;
  if (s.do === 'start' && s.only_stopped) key = 'start_again';
  if (s.do === 'play' && s.immich) key = 'play_immich';
  if (s.do === 'aside' && s.optional) key = 'aside_optional';
  if (s.do === 'pull' && s.resume) key = 'pull_resume';
  if (s.do === 'kopia' && s.path) key = 'kopia_path';
  if (s.do === 'copy' && s.continue) key = 'copy_continue';
  const usb = whole ? null : usbFrom(s);
  if (usb !== null) return T(s.continue ? 'step.copy_usb_continue' : 'step.copy_usb', { ...nice(s), from: usb });
  if (s.do === 'pull' || s.do === 'pull_local') return T('step.' + key, { ...nice(s), unit: unitLabel(s.unit) });
  // a VM not defined (said why in the plan), one app's folder (2026-11-20): their own words; an older step as before
  if (s.do === 'start_from') return T('step.start_from_' + (s.kind === 'vm' ? (s.define === false ? 'vm_keep' : 'vm') : s.kind === 'look' ? 'look' : s.kind === 'app' && s.to ? 'app' : 'share'), nice(s));
  if (s.do === 'files_start') return T('step.files_start_' + (s.kind === 'vm' ? (s.define === false ? 'vm_keep' : 'vm') : 'app'), nice(s));
  return T('step.' + key, nice(s));
}

function listBlock(title, items) {
  const box = el('div', 'rs-pv-part');
  box.appendChild(el('div', 'rs-part-title', title));
  const ul = el('ul', 'rs-pv-list');
  items.forEach((it) => ul.appendChild(typeof it === 'string' ? el('li', '', it) : (() => { const li = el('li'); li.append(it); return li; })()));
  box.appendChild(ul);
  return box;
}

const DETAIL_NOTES = new Set(['note.usb_plain', 'note.usb_start_map', 'note.usb_start']);
/** What a restore will do: where from, the steps, what goes aside where, what stops how long, sizes, what to know */
function previewView(p, sizes) {
  const box = el('div', 'rs-preview');
  // one app's or VM's own conflict is said above, with its ways out right under it (oneOptions)
  (p.blockers || []).filter((b) => !oneSaid(p, b)).forEach((b) => box.appendChild(el('p', 'callout warn rs-blocker', problemText(b))));
  if ((p.blockers || []).some((b) => ['restore_vm_service_off', 'restore_vm_name'].includes(b.key))) return box;       // nothing was looked at: that sentence, nothing of steps or sizes
  if (p.share_now && p.share_now.state === 'missing') oldSettingsLines(p.share_now).forEach((x) => box.appendChild(x));
  if (p.moment) box.appendChild(momentView(p.moment));
  if (p.source) {
    const src = el('p', 'role rs-pv-src');
    src.append(T('rd.from'), ' ', el('code', '', p.source.path || ''));
    const bits = [p.source.time ? date(p.source.time) : '', p.source.bytes ? fmt.size(p.source.bytes) : '',
      p.source.incomplete ? T('kr.incomplete') : ''].filter(Boolean);         // a Kopia snapshot whose upload broke off
    if (bits.length) src.append(' · ', bits.join(' · '));
    box.appendChild(src);
  }
  // what nobody must decide on (F6, «Set up here…» from a USB disk: five paragraphs before the steps) folded, warnings never
  const detail = (p.notes || []).filter((n) => !n.warn && DETAIL_NOTES.has(n.key));
  const folded = detail.length > 1 ? detail : [];
  // «on {primary}» with «array» in it was no sentence («auf array»)
  const noteKey = (n) => (n.key === 'note.files_place' && (n.params || {}).primary === 'array' ? 'note.files_place_array' : n.key);
  const note = (n) => el('p', n.warn ? 'callout warn' : n.key.startsWith('note.method_') ? 'callout' : 'role', T(noteKey(n), nice(n.params)));
  (p.notes || []).filter((n) => !folded.includes(n)).forEach((n) => box.appendChild(note(n)));
  if (folded.length) {
    const det = keepFold(el('details', 'rs-pv-more'), 'pv-more');
    det.appendChild(el('summary', '', T('rd.more')));
    folded.forEach((n) => det.appendChild(note(n)));
    box.appendChild(det);
  }
  if ((p.steps || []).length) {
    const ol = el('ol', 'rs-pv-steps');
    // the VM's new disk paths stand in the folded part above: the step says where (the journal has no such part)
    const see = folded.some((n) => n.key === 'note.usb_start_map');
    p.steps.forEach((s) => ol.appendChild(stepTitle(el('li', '', see && s.do === 'files_start' && s.kind === 'vm' && s.define !== false ? T('step.files_start_vm_see', nice(s)) : stepText(s)), s)));
    const part = el('div', 'rs-pv-part');
    part.append(el('div', 'rs-part-title', T('rd.steps')), ol);
    box.appendChild(part);
  }
  // («started»: what is copied to its place - nothing of it is set aside, and the steps above say it already; the journal has no such entry)
  const said = (l) => l.map((a) => T('aside.' + a.what, nice(a)));
  const aside = (p.aside || []).filter((a) => !['started', 'drop'].includes(a.what));
  // a pull put back removes the dataset it made: said for itself, never under «nothing is deleted»
  const drop = (p.aside || []).filter((a) => a.what === 'drop');
  box.appendChild(aside.length ? listBlock(T(drop.length ? 'rd.aside_plain' : 'rd.aside'), said(aside)) : el('p', 'role', T('rd.aside_none')));
  if (drop.length) box.appendChild(listBlock(T('rd.drop'), said(drop)));
  box.appendChild(el('p', 'role', (p.stops || []).length ? p.fill ? T('rd.stops_fill', { names: p.stops.join(', ') }) : T('rd.stops', { names: p.stops.join(', '), time: fmt.duration(Math.max(60, p.downtime || 0)) }).replace(/\.\.$/, '.') : T('rd.no_stops')));
  const sz = sizes || p.sizes;
  if (sz) {
    if (sz.unknown) box.appendChild(el('p', 'callout warn', T('rd.measure_failed', { paths: sz.unknown.join(', ') })));
    else if (sz.measuring) box.appendChild(el('p', 'role rs-measuring', T('rd.measuring')));
    else if (sz.need !== null && sz.need !== undefined) {
      const free = sz.free !== null && sz.free !== undefined;
      box.appendChild(el('p', 'role', T(free ? 'rd.sizes' : 'rd.size', { need: fmt.size(sz.need), free: fmt.size(sz.free || 0) })));
      // sparse files (a VM's disk): their files say much more than the data in them — the copy keeps the holes
      const data = sz.logical || sz.need;
      if (sz.apparent && sz.apparent > data * 1.5 && sz.apparent - data > 1073741824) {
        box.appendChild(el('p', 'role', T('rd.sparse', { apparent: fmt.size(sz.apparent), data: fmt.size(data) })));
      }
    }
  }
  if ((p.after || []).length) box.appendChild(listBlock(T('rd.after'), p.after.map((a) => T(a.key, nice(a.params)))));
  const onlyStarts = p.kind === 'putback' && !!(p.steps || []).length && p.steps.every((s) => s.do === 'start');       // nothing moved: nothing to bring back
  if (p.kind !== 'config' && p.kind !== 'kopia' && !onlyStarts) box.appendChild(el('p', 'role', T(drop.length ? 'rd.failstop_drop' : p.kind === 'putback' ? 'rd.failstop_putback' : !p.fill ? 'rd.failstop' : (p.steps || []).some((s) => s.do === 'start') ? 'rd.failstop_fill_stops' : 'rd.failstop_fill')));
  return box;
}

/** Step 4's source: the moment, and per part of the share (pool or disk) what it holds of it */
function momentView(m) {
  const wrap = el('div', 'rs-pv-part');
  const src = el('p', 'role rs-pv-src');
  src.append(T('rd.from'), ' ', el('strong', '', m.kept ? T('rd.snap_kept', { name: m.kept, snap: m.name }) : m.partner ? T('rd.snap_partner', { name: m.partner }) : m.usb ? T('rd.snap_usb', { name: m.usb.name }) : m.kopia ? T('rd.snap_kopia', { name: m.name }) : m.name), ' · ', date(m.time));
  if (m.aside) src.append(' · ', T('rd.m_aside', { name: m.aside.split('/').pop() }));
  wrap.appendChild(src);
  const ul = el('ul', 'rs-pv-list');
  (m.parts || []).forEach((x) => {
    const li = el('li');
    li.append(el('strong', '', x.base === 'kopia' ? (m.usb ? m.usb.name : m.partner || 'Kopia') : x.base), ': ');
    if (x.asleep) li.append(T('rd.part_asleep'));
    else if (!x.covered) li.append(T(x.content ? 'rd.part_uncovered_content' : 'rd.part_uncovered'));
    else if (!x.holds) li.append(T('rd.part_empty'));
    else {
      const usb = usbPath(x.path), code = usb === null ? pathCode(x.path) : el('code', '', usb);
      if (usb !== null) code.title = x.path;
      li.append(code);
    }
    ul.appendChild(li);
  });
  wrap.appendChild(ul);
  return wrap;
}

/**
 * A restore's dialog: options (files: which moment, a whole share's entries, copy or swap, wake), the preview from the agent,
 * an explicit «I have read it», then the start with the preview's token — the agent builds the plan
 * again and runs it only when it is still the same.
 */
async function restoreDialog(req, title, how = {}) {
  if (!(await Office.freshState(ID))) return;      // what comes back rests on his look: a fresh one (the preview looks again too)
  const body = el('div', 'rs-dlg');
  if (how.lead) body.appendChild(how.lead);        // what the caller says first (a pull for an app: the whole unit comes)
  const opts = el('div', 'rs-opts');
  const pv = el('div');
  const ok = el('label', 'check rs-confirm');
  const okBox = el('input');
  okBox.type = 'checkbox';
  ok.append(okBox, el('span', '', T('rd.confirm')));
  const why = el('div');           // why it can't start: above a whole share's entries, never out of sight below them
  body.append(why, opts, pv, ok);
  let plan = null;
  let sizes = null;
  let timer = null;
  let ask = { ...req };
  let seq = 0;                   // the newest preview asked for: an older answer arriving late is dropped
  let sizeMap = null;            // path -> {bytes}: what the agent measured in the background
  let sizeFails = 0;             // its asks in a row that didn't come through (Office.pollDelay)
  let entrySig = '';
  let lost = 0;                  // looks in a row in which a size was missing and nobody was measuring it
  let again = false;             // … then asked for once more
  let given = new Set();         // … and what still wasn't measured then: said, never waited for
  const d = Office.dialog({
    title,
    body,
    wide: true,
    onClose: () => clearTimeout(timer),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T(req.kind === 'putback' ? (how.starts ? 'rd.go_start_left' : how.drops ? 'rd.go_drop' : 'rd.go_putback') : req.kind === 'target_start' ? 'rd.go_setup' : req.kind === 'partner_start' ? 'rd.go_start' : req.kind === 'partner_swap' ? 'rd.go_swap' : req.kind === 'continue' ? 'rd.go_continue' : 'rd.go'), kind: 'danger', act: start },
    ],
  });
  const go = d.buttons[1];
  const ready = () => !!plan && !(plan.blockers || []).length && (plan.steps || []).length && okBox.checked && !(sizes || plan.sizes || {}).measuring;
  const update = () => { go.disabled = !ready(); ok.hidden = !!plan && !!(plan.blockers || []).length; };      // blocked: nothing happens, nothing to confirm
  okBox.onchange = update;

  // a choice changes only its own field of what is asked — the others (the entries ticked, copy or swap, wake) stay,
  // also when it comes from options drawn before the last preview arrived; a function gets what is asked now
  const onChange = (patch) => { ask = { ...ask, ...(typeof patch === 'function' ? patch(ask) : patch) }; preview(); };
  let sleepers = [];             // the parts seen asleep: named on «wake» also once they are awake
  const options = () => {
    entrySig = signature();
    filesOptions(opts, plan, ask, onChange, sizeMap, sleepers, given);
    if (plan.newer_at) opts.prepend(newerNote(plan.newer_at, plan, d.close));
    if (plan.fill_open) opts.prepend(fillOpenNote(plan.fill_open, d.close));
  };

  const show = () => {
    pv.innerHTML = why.innerHTML = '';
    const v = previewView(plan, sizes);
    if (req.kind === 'files' && plan.options && plan.options.whole) v.querySelectorAll(':scope > .rs-blocker').forEach((b) => why.appendChild(b));
    pv.appendChild(v);
    if (sizes && sizes.unknown) pv.appendChild(button(T('rd.measure_again'), 'small', () => { again = false; preview(); }));
    update();
  };

  async function preview() {
    clearTimeout(timer);
    const mine = ++seq;
    go.disabled = true;
    pv.innerHTML = why.innerHTML = '';
    // «wake» ticked while a part sleeps: the agent wakes it and waits until it answers (seconds, up to a minute or so)
    const waking = ask.wake && plan && plan.options ? (plan.options.asleep || []) : [];
    if (waking.length) {
      const w = el('p', 'callout running rs-waking');
      w.append(el('span', 'spin'), ' ', T('rd.waking', { base: waking.join(', ') }));
      pv.appendChild(w);
    } else pv.appendChild(el('p', 'role', T('rd.loading')));
    const j = await Office.api.post(`${ID}.preview`, { ...ask, ...(plan ? { stamp: plan.stamp } : {}) });
    if (mine !== seq) return;
    pv.innerHTML = '';
    if (!j.ok) { plan = null; pv.appendChild(el('p', 'callout warn', Office.errorText(j.error, ID))); update(); return; }
    plan = j.preview;
    sizes = plan.sizes;
    given = new Set();
    if (plan.options) sleepers = [...new Set([...sleepers, ...(plan.options.asleep || []), ...(plan.options.woken || [])])];
    if (plan.options && req.kind === 'files') options();
    if (plan.options && (req.kind === 'continue' || req.kind === 'usb_place' || req.kind === 'target_start')) { opts.innerHTML = ''; wakeOption(opts, plan.options, ask, onChange, sleepers); }
    if (plan.options && req.kind === 'kopia') kopiaOptions(opts, plan, ask, onChange, sleepers);
    if (plan.options && req.kind === 'pick') pickOptions(opts, plan, ask, onChange, sleepers);
    if (plan.options && req.kind === 'partner') partnerOptions(opts, plan, ask, onChange);
    if (plan.options && req.kind === 'partner_start') startOptions(opts, plan, ask, onChange, d.close);
    lost = 0;
    show();
    if (waiting().length) watchSize();
  }

  // what is still to be measured: what comes back, and the entries of a whole share, for the choice
  const waiting = () => sizesWanted(plan, sizes, sizeMap, given);
  const signature = () => JSON.stringify(((plan && plan.options && plan.options.entries) || []).map((e) => [entryBytes(e, sizeMap), entryWaits(e, given)]));

  // sizes are measured in the background: the page asks until they are there
  async function watchSize() {
    const mine = seq;
    const j = await Office.api.get({ a: 'part', desk: ID, part: 'sizes' });
    if (mine !== seq || !plan || !Office.dialogOpen()) return;
    sizeFails = j.ok ? 0 : sizeFails + 1;
    sizeMap = j.ok ? (j.part && j.part.sizes) || {} : sizeMap || {};      // a blip keeps what was measured
    const done = sizes && sizes.measuring ? sizesDone(sizes, sizeMap) : null;
    if (done) {
      sizes = done;
      if (sizes.free !== null && sizes.free !== undefined && sizes.need > sizes.free * 0.95) { await preview(); return; }    // the agent says it won't fit
    }
    // missing, and nobody measures it (the agent started anew, it can't be read): asked for once more, then said - never waited for ever
    let said = false;
    const left = j.ok ? sizesLost(waiting(), j.part) : [];
    lost = left.length ? lost + 1 : j.ok ? 0 : lost;
    if (lost >= 3) {
      lost = 0;
      if (!again) { again = true; await preview(); return; }
      left.forEach((x) => given.add(x));
      const no = sizes && sizes.measuring ? sizePaths(sizes).filter((x) => given.has(x)) : [];
      if (no.length) { sizes = { ...sizes, unknown: no }; said = true; }
    }
    if (req.kind === 'files' && plan.options && signature() !== entrySig) options();
    if (done || said) show();
    if (waiting().length) timer = setTimeout(watchSize, Office.pollDelay(JOB_POLL, sizeFails));
  }

  async function start() {
    if (!ready()) return false;
    const j = await Office.api.post(`${ID}.start`, { ...ask, stamp: plan.stamp, token: plan.token });
    if (!j.ok) {
      if (j.error && j.error.key === 'restore_changed') { Office.toast(Office.errorText(j.error, ID), true); await preview(); okBox.checked = false; update(); return false; }
      Office.toast(j.error ? problemText(j.error) : Office.errorText(j.error, ID), true);
      return false;
    }
    if (j.state) state = j.state;
    if (j.journal) job = j.journal;
    if (how.then && j.id) chained = { ...how.then, job: j.id };      // once it is done: the next step opens (gap 8)
    Office.toast(T('rd.started', { what: plan.what }));
    expanded.add('j:' + j.id);
    sw.pick('journal', 'route');
    render();
    pollJob();
    return true;
  }

  preview();
}

/** A copy of all of this share broke off: said before anything else, with the way on ($close: the dialog it stands in) */
function fillOpenNote(f, close = null) {
  const p = el('p', 'callout warn');
  const go = button(T('j.fill_continue'), 'small', () => { if (close) close(); restoreDialog({ kind: 'continue', id: f.id }, T('rd.title.continue', { share: f.share })); });
  go.dataset.own = '1';
  go.disabled = !canRestore();
  p.append(T('rd.fill_open', { share: f.share, when: date(f.created) }), ' ', go);
  const saved = fillSavedNote(f);
  if (saved) p.append(' ', saved);
  return p;
}

/**
 * What is to come back is gone here, and a partner keeps a newer state than the ones offered (the restore tester, 4): when, and
 * the way to fetch it - by what its last look said, nobody is asked. A share's copy: whether it is in it shows once it is here.
 */
function newerNote(n, plan, close) {
  const what = plan.what || '';
  const p = el('p', 'callout warn');
  const go = button(T('pa.fetch', { name: n.name }), 'small', () => {
    close();
    const kind = plan.target && plan.target.owner;
    const x = kind === 'app' || kind === 'vm' ? (kind === 'vm' ? vms() : apps()).find((y) => y.id === plan.target.id) : null;
    restoreDialog({ kind: 'partner', pair: n.pair, unit: n.unit, snap: n.snap }, T('rd.title.partner', { what: unitLabel(n.unit), name: n.name, when: date(n.time) }),
      x ? { lead: fetchLead(x, { id: n.pair, unit: n.unit, name: n.name, snap: n.snap }), then: { kind, id: x.id } } : {});
  });
  go.dataset.own = '1';
  go.disabled = !canRestore();
  p.append(T(n.here ? 'rd.newer_at' : 'rd.newer_only', { name: n.name, unit: unitLabel(n.unit), when: date(n.time), here: n.here ? date(n.here) : '' }), ' ',
    ...(n.sure ? [] : [T('rd.newer_maybe', { what }), ' ']), go);
  return p;
}

/** … and what the copy had moved aside when it broke off (someone saved it meanwhile): where it lies, never unsaid */
function fillSavedNote(f) {
  const names = (f && f.saved) || [];
  const n = (f && f.saved_n) || names.length;
  if (!n) return null;
  return T('j.fill_saved', { n, names: names.slice(0, 5).join(', ') + (n > 5 ? ` + ${n - 5}` : '') });
}

/**
 * Step 4's options: which moment (newest first, with the parts of the share it covers), a whole share's entries
 * (with their sizes), copy next to it or swap it in (put it in place, when nothing is there), wake a sleeping disk
 */
function filesOptions(box, plan, ask, change, sizeMap, sleepers, given) {
  box.innerHTML = '';
  const o = plan.options || {};
  if ((o.moments || []).length) {
    const f = el('div', 'field');
    const label = el('label', '', T(/^usb:/.test(plan.target.snap || '') ? 'rd.state' : 'rd.snap'));
    const sel = el('select', 'input');
    sel.id = 'rs-snap';
    label.htmlFor = sel.id;
    if (!plan.target.snap) {
      const op = el('option', '', T('rd.m_choose'));
      op.value = '';
      op.selected = true;
      sel.appendChild(op);
    }
    o.moments.forEach((m) => {
      const op = el('option', '', momentLabel(m, o));
      op.value = m.id;
      op.selected = m.id === plan.target.snap;
      sel.appendChild(op);
    });
    sel.onchange = () => change({ snap: sel.value });
    f.append(label, sel);
    box.appendChild(f);
  }
  if (o.whole && (o.entries || []).length) box.appendChild(entriesField(o.entries, plan, change, sizeMap, given));
  const way = el('div', 'field');
  way.appendChild(el('div', 'field-title', T('rd.way')));
  // all of it into an empty share, more entries than he handles one by one: only straight in
  if (!o.fill || (o.entries || []).length) ['copy', 'swap'].forEach((m) => {
    const l = el('label', 'check');
    const r = el('input');
    r.type = 'radio';
    r.name = 'rs-way';
    r.checked = (ask.mode || plan.target.mode || 'copy') === m;
    r.onchange = () => change((now) => ({ mode: m, snap: now.snap || plan.target.snap || '' }));
    const key = m === 'swap' && o.nothing_live ? 'rd.way_place' : 'rd.way_' + m;
    const text = el('span', '', T(key));
    text.appendChild(el('small', '', T(m === 'swap' && o.fill ? 'rd.way_fill_hint' : key + '_hint')));
    l.append(r, text);
    way.appendChild(l);
  });
  if (way.children.length > 1) box.appendChild(way);
  wakeOption(box, o, ask, change, sleepers);
}

/** «Wake»: only while a part of the share sleeps (or was woken for this preview) */
function wakeOption(box, o, ask, change, sleepers) {
  if ((o.asleep || []).length || ask.wake) {
    const l = el('label', 'check');
    const c = el('input');
    c.type = 'checkbox';
    c.checked = !!ask.wake;
    c.onchange = () => change({ wake: c.checked });
    const names = (o.asleep || []).length ? o.asleep : (o.woken || []).length ? o.woken : (sleepers || []);
    const text = el('span', '', T('rd.wake', { base: names.join(', ') || '–' }));
    text.appendChild(el('small', '', T(ask.wake && !(o.asleep || []).length ? 'rd.woke' : 'rd.wake_hint', { base: names.join(', ') || '–' })));
    l.append(c, text);
    box.appendChild(l);
  }
}

/** A pull on a new server: the pool it lands on (awake ZFS pools; the plan says where on it) */
function partnerOptions(box, plan, ask, change) {
  box.innerHTML = '';
  const pools = (plan.options || {}).pools;
  if (!pools) return;
  const f = el('div', 'field');
  const label = el('label', '', T('rd.pool'));
  const sel = el('select', 'input');
  sel.id = 'rs-pool';
  label.htmlFor = sel.id;
  pools.forEach((p) => {
    const op = el('option', '', p.asleep ? T('rd.pool_asleep', { name: p.name }) : T('rd.pool_free', { name: p.name, free: fmt.size(p.free || 0) }));
    op.value = p.name;
    op.disabled = !!p.asleep;
    op.selected = p.name === (ask.pool || plan.target.pool || (plan.target.dataset || '').split('/')[0]);
    sel.appendChild(op);
  });
  sel.onchange = () => change({ pool: sel.value });
  f.append(label, sel);
  if (!pools.length) f.appendChild(el('small', '', T('rd.pool_none')));
  box.appendChild(f);
}

/**
 * «Start here…»'s preflight: a taken folder is said with the two choices — «Cancel — I'll tidy up first» (the dialog
 * closes) or «Beside as <name>.from-<partner>» (a share holding data: «Only the copy — then «Restore…» per folder»);
 * beside chosen, a line says so and offers the way back
 */
function startOptions(box, plan, ask, change, close) {
  box.innerHTML = '';
  // when one would do this here at all: this server takes over a partner that is gone (else: a new server pulls)
  box.appendChild(el('p', 'callout', T('rd.start_when', { name: (plan.target && plan.target.partner) || '' })));
  if (plan.options.package) { oneOptions(box, plan, ask, change, close); return; }
  const found = plan.options.found || [];
  if (found.length) box.appendChild(foundField(found, change, ask.beside ? null : plan.options.into || null));
  const needs = plan.options.needs || [];
  if (needs.length) box.appendChild(needsField(needs, plan, ask, change));
  const c = plan.options.conflict;
  if (!c) return;
  if (ask.beside) {
    const p = el('p', 'callout rs-start-beside');
    p.append(T(c.beside_as ? 'rd.start_beside_on' : 'rd.start_copy_only_on', { path: c.beside_as || c.path }), ' ');
    const back = button(T('rd.start_back'), 'small plain', () => change({ beside: false }));
    p.appendChild(back);
    box.appendChild(p);
    return;
  }
  const p = el('div', 'rs-start-conflict');          // the blocker above says what is taken; here the two ways on
  const row = el('div', 'rs-act');
  const cancel = button(T('rd.start_cancel'), 'small plain', () => close());
  const beside = button(c.beside_as ? T('rd.start_beside', { name: c.beside_as.split('/').pop() }) : T('rd.start_copy_only'), 'small', () => change({ beside: true }));
  row.append(cancel, ' ', beside);
  p.appendChild(row);
  box.appendChild(p);
}

/** A blocker of one app's or VM's own start that its options already say (the preview leaves it out) */
const oneSaid = (plan, b) => !!(plan.options && plan.options.package) && /^restore_partner_one_/.test(b.key || '');

/**
 * «Start here…» of ONE app or VM from its own row (rspPlanOne): one sentence where it comes to and that it is set up —
 * nothing about its share. A VM's disks outside its folder each said by path. Only a real conflict (its folder here with
 * content, a VM of that name defined here) gets its ways out: «Cancel — I'll tidy up first», and beside as
 * <folder>.from-<partner> where that helps (a folder here, no VM of that name); the blocker above says it by name
 */
function oneOptions(box, plan, ask, change, close) {
  const o = plan.options.package;
  const c = plan.options.conflict;
  const needs = plan.options.needs || [];
  if (needs.length) box.appendChild(needsField(needs, plan, ask, change));
  if (o.here === 'comes' || o.here === 'beside') {
    const line = el('p', 'rs-one');
    line.append(T(o.here === 'beside' ? 'rd.one_beside_on' : o.kind === 'app' ? 'rd.one_app' : o.define === false ? 'rd.one_vm_files' : 'rd.one_vm', { name: o.name, path: o.to }));
    if (o.here === 'beside') line.append(' ', button(T('rd.start_back'), 'small plain', () => change({ beside: false })));
    box.appendChild(line);
    (o.outside || []).forEach((d) => box.appendChild(el('p', d.device === 'disk' ? 'callout warn rs-one-disk' : 'role rs-one-disk',
      T(d.device === 'disk' ? 'rd.one_disk_outside' : d.here ? 'rd.one_media_here' : 'rd.one_media_missing', { path: d.path }))));
    return;
  }
  // the conflict in one sentence by name, its ways out right under it (a name he doesn't make: the sentence alone)
  (plan.blockers || []).filter((b) => oneSaid(plan, b)).forEach((b) => box.appendChild(el('p', 'callout warn', problemText(b))));
  if (!c || (c.why !== 'exists' && c.why !== 'vm_defined')) return;
  const row = el('div', 'rs-act rs-start-conflict');
  row.appendChild(button(T('rd.start_cancel'), 'small plain', () => close()));
  if (c.beside_as) row.append(' ', button(T('rd.one_beside', { name: c.beside_as.split('/').pop() }), 'small', () => change({ beside: true })));
  box.appendChild(row);
}

/**
 * The shares the app(s) bind (1.60.1, a user: dropnook needs the share drop): one that isn't here blocks the start (the
 * office never creates a share - Unraid's ⟦Shares⟧ does; «Look again» re-plans) unless «only the app's own folder» is
 * ticked; one that is here and kept from the partner too can come along (a tick)
 */
function needsField(needs, plan, ask, change) {
  const f = el('div', 'field rs-needs');
  const partner = (plan.target && plan.target.partner) || '';
  needs.forEach((n) => {
    if (!n.exists) {
      const p = el('p', 'callout warn', T('rd.needs_missing', { name: n.apps.join(', '), share: n.share }) + (n.kept ? ' ' + T('rd.needs_kept', { share: n.share }) : '') + ' ');
      p.appendChild(button(T('rd.needs_again'), 'small plain', () => change({})));
      f.appendChild(p);
    } else if (n.kept) {
      const l = el('label', 'check');
      const cb = el('input');
      cb.type = 'checkbox';
      cb.checked = !!n.with;
      cb.onchange = () => change({ with: needs.filter((x) => (x.share === n.share ? cb.checked : x.with)).map((x) => x.share) });
      l.append(cb, ' ', T('rd.needs_with', { share: n.share }));
      f.appendChild(l);
    }
  });
  if (needs.some((n) => !n.exists) || ask.only_folder) {
    const l = el('label', 'check');
    const cb = el('input');
    cb.type = 'checkbox';
    cb.checked = !!ask.only_folder;
    cb.onchange = () => change({ only_folder: cb.checked });
    l.append(cb, ' ', T('rd.only_folder'));
    f.appendChild(l);
  }
  return f;
}

/**
 * A share's copy from a partner (1.60.1): the apps and VMs its packages name, each with a tick (all by default) — only
 * the ticked ones are brought back (`only`, their folder names). Into a share that is absent or empty the rest of the
 * share comes whole as before; into one holding data (`into`, 2026-11-20: rspPlanInto) nothing else of it — each ticked
 * one says what happens to it: comes to <share>/<folder>, or is here already and stays, or is refused
 */
function foundField(found, change, into) {
  const f = el('div', 'field rs-found');
  f.appendChild(el('div', 'field-title', into ? T('rd.found_into', { path: into }) : T('rd.found')));
  const tick = () => change({ only: [...f.querySelectorAll('input[type=checkbox]')].filter((x) => x.checked).map((x) => x.value) });
  found.forEach((x) => {
    const l = el('label', 'check');
    const cb = el('input');
    cb.type = 'checkbox';
    cb.value = x.folder;
    cb.checked = x.on !== false;
    cb.onchange = tick;
    // its name and, into a share holding data, what happens to it here — one text that wraps as a whole beside the tick
    // (only while ticked: an unticked one stays out anyway)
    const what = el('span', 'rs-found-what', T(x.kind === 'vm' ? 'pt.unit_vm' : 'pt.unit_app', { name: x.name }) + (x.name !== x.folder ? ` (${x.folder})` : ''));
    if (into && x.on !== false && x.here) {
      what.append(' — ', el('span', `rs-found-here ${x.here === 'comes' ? 'rs-found-comes' : 'rs-found-stays'}`, T('rd.found_here.' + x.here, { path: x.to || '', name: x.name })));
      (x.outside || []).forEach((d) => what.append(el('span', `rs-found-disk ${d.device === 'disk' ? 'rs-found-stays' : 'rs-found-comes'}`,
        T(d.device === 'disk' ? 'rd.one_disk_outside' : d.here ? 'rd.one_media_here' : 'rd.one_media_missing', { path: d.path }))));
    }
    l.append(cb, ' ', what);
    f.appendChild(l);
  });
  return f;
}

/** What is to know of a state on a USB disk of plain files, in words: not plugged in, files not read, copied while running, a loss, in doubt */
function usbStateWords(u) {
  return [u.present === false ? T('tg.unplugged') : null, u.missed ? T('uf.missed', { n: u.missed }) : null, u.live ? T('uf.live') : null,
    u.suspect ? T('uf.suspect') : null, u.doubt ? T('uf.doubt') : null].filter(Boolean);
}

/** A moment in the list: when, its name, whose, which parts of the share it covers, whether it holds anything of it */
function momentLabel(m, o) {
  if (m.partner) return [`${date(m.time)} — ${T('rd.snap_partner', { name: m.partner })}`, m.holds && !m.holds.length ? T('rd.m_empty') : m.empty ? T('rd.m_folder_empty') : ''].filter(Boolean).join(' · ');
  if (m.usb) {
    // the share's own copy and the app's of the same run: the same disk, the same time - then whose (2.0.4); an empty one says so like any other
    const twin = (o.moments || []).some((x) => x.usb && x.id !== m.id && x.usb.name === m.usb.name && date(x.time) === date(m.time));
    return [`${date(m.time)} — ${T('rd.snap_usb', { name: m.usb.name })}`, twin ? usbUnitLabel(m.usb.unit) : '', ...usbStateWords(m.usb), m.holds && !m.holds.length ? T('rd.m_empty') : m.empty ? T('rd.m_folder_empty') : ''].filter(Boolean).join(' · ');
  }
  if (m.kopia) return `${date(m.time)} — ${T('rd.snap_kopia', { name: m.name })}`;
  const bits = [`${date(m.time)} — ${m.name}`];
  if (m.aside) bits.push(T('rd.m_aside', { name: m.aside.split('/').pop() }));
  if (m.ours) bits.push(T('rd.snap_ours'));
  if ((o.parts || []).length > 1) bits.push(m.bases.length >= o.parts.length ? T('rd.m_all') : T('rd.m_some', { bases: m.bases.join(' + ') }));
  if (m.holds && !m.holds.length) bits.push(T('rd.m_empty'));
  else if (m.empty) bits.push(T('rd.m_folder_empty'));
  return bits.join(' · ');
}

/**
 * A whole share's entries at its top: all of them, or the ones ticked. What is ticked stays across re-plans (another
 * moment, copy or swap, wake); an entry the chosen moment doesn't hold drops out.
 */
function entriesField(entries, plan, change, sizeMap, given) {
  const f = el('div', 'field rs-entries');
  f.appendChild(el('div', 'field-title', T('rd.items')));
  const has = entries.filter((e) => !e.none);          // one the state has nothing of stands there with its reason, never to be ticked
  const chosen = new Set(plan.target.items || has.map((e) => e.name));
  const send = () => change((now) => ({ snap: now.snap || plan.target.snap, items: has.map((e) => e.name).filter((n) => chosen.has(n)) }));
  const all = el('label', 'check');
  const allBox = el('input');
  allBox.type = 'checkbox';
  allBox.checked = has.length > 0 && has.every((e) => chosen.has(e.name));
  allBox.disabled = !has.length;
  allBox.onchange = () => { has.forEach((e) => (allBox.checked ? chosen.add(e.name) : chosen.delete(e.name))); send(); };
  all.append(allBox, el('span', '', T('rd.items_all', { share: (plan.options || {}).share || '' })));
  f.appendChild(all);
  const multi = ((plan.options || {}).parts || []).length > 1;
  entries.forEach((e) => {
    const l = el('label', 'check rs-entry');
    const c = el('input');
    c.type = 'checkbox';
    c.checked = !e.none && chosen.has(e.name);
    c.disabled = !!e.none;
    c.onchange = () => { if (c.checked) chosen.add(e.name); else chosen.delete(e.name); send(); };
    const text = el('span', '', e.kind === 'file' ? e.name : `${e.name}/`);
    const bytes = entryBytes(e, sizeMap);
    const meta = [e.none ? T('rd.item_none') : bytes !== null ? fmt.size(bytes) : T(entryWaits(e, given) ? 'rd.item_measuring' : 'rd.item_unknown'), T(e.live ? 'rd.item_there' : e.empty ? 'rd.item_empty' : 'rd.item_not_there')];
    if (multi && (e.bases || []).length) meta.push(e.bases.join(' + '));
    text.appendChild(el('small', '', meta.join(' · ')));
    l.append(c, text);
    f.appendChild(l);
  });
  return f;
}

/** An entry's size: from the plan, or from what was measured since (all of its parts), null while not known */
function entryBytes(e, sizeMap) {
  if (e.bytes !== null && e.bytes !== undefined) return e.bytes;
  const paths = e.paths || [];
  if (!sizeMap || !paths.length) return null;
  let sum = 0;
  for (const x of paths) {
    const got = sizeMap[x];
    if (!measured(got)) return null;
    sum += got.bytes;
  }
  return sum;
}

/** Is an entry's size still to come? Not for one the state has nothing of, or whose size nobody can say */
const entryWaits = (e, given) => (e.bytes === null || e.bytes === undefined) && !e.none && !e.unsized && (e.paths || []).length > 0 && !(e.paths || []).some((x) => given && given.has(x));

const sizePaths = (sizes) => sizes.paths || (sizes.path ? [sizes.path] : []);

/** The paths a dialog waits for: of what comes back while that is measured, and of a whole share's entries */
function sizesWanted(plan, sizes, sizeMap, given) {
  const of = [...(sizes && sizes.measuring && !sizes.unknown ? sizePaths(sizes) : []),
    ...((plan && plan.options && plan.options.entries) || []).filter((e) => entryWaits(e, given)).flatMap((e) => e.paths)];
  return [...new Set(of)].filter((x) => !measured((sizeMap || {})[x]) && !given.has(x));
}

/** Those of them nobody measures: not in the agent's queue, and not running */
function sizesLost(paths, part) {
  const on = new Set([...((part && part.queue) || []), ...((part && part.running) || [])]);
  return paths.filter((x) => !on.has(x));
}

/** A size the agent measured — with its apparent size (older entries came from a du that missed unmounted ZFS snapshots) */
const measured = (g) => !!g && typeof g.bytes === 'number' && g.apparent !== undefined;

/**
 * The plan's sizes once every source is measured, summed like the agent does (rsSizesNeed): allocated; for a target that
 * doesn't compress, each ZFS source scaled to its data's own size (sizes.scale); the apparent size for sparse files.
 */
function sizesDone(sizes, sizeMap) {
  const paths = sizePaths(sizes);
  const got = paths.map((x) => sizeMap[x]);
  if (!got.length || !got.every(measured)) return null;
  const scale = sizes.scale || {};
  let alloc = 0, logical = 0, apparent = 0;
  got.forEach((g, i) => {
    alloc += g.bytes;
    logical += Math.round(g.bytes * (scale[paths[i]] || 1));
    apparent += typeof g.apparent === 'number' ? g.apparent : g.bytes;
  });
  return { ...sizes, need: sizes.compresses ? alloc : logical, logical, apparent, measuring: false };
}

/**
 * Step 6: which Kopia snapshot of a source — Kopia is asked first (seconds) —, then all of it into the restore folder
 * («This one…»), or «Browse…» it (1.72): one folder at a time, each file and folder with «Restore…» of its own
 */
async function kopiaDialog(source, path, of = {}) {
  const body = el('div', 'rs-kb');
  body.appendChild(el('p', 'role', T('kr.loading', { source: path })));
  const d = Office.dialog({ title: T('rd.title.kopia', { what: path }), body, wide: true, buttons: [{ text: Office.t('common.cancel') }] });
  const j = await Office.api.post(`${ID}.kopia_list`, { source, ...of });
  if (!Office.dialogOpen()) return;
  let seq = 0;
  const pickWhole = (s) => { d.close(); restoreDialog({ kind: 'kopia', source, snapshot: s.id, ...of }, T('rd.title.kopia', { what: path })); };
  const list = () => {
    seq++;
    body.innerHTML = '';
    if (!j.ok) { body.appendChild(el('p', 'callout warn', Office.errorText(j.error, ID))); return; }
    if (!j.snapshots.length) { body.appendChild(el('p', 'role', T('kr.none_snaps'))); return; }
    body.appendChild(el('p', 'role', T('kr.choose')));
    const box = el('div', 'box');
    j.snapshots.slice(0, 60).forEach((s) => {
      const r = el('div', 'row nocheck');
      const main = el('div', 'row-main');
      main.appendChild(el('div', 'row-name', date(s.time)));
      const meta = el('div', 'row-meta');
      meta.append(el('span', '', fmt.size(s.bytes)), el('span', '', T('kr.files', { n: s.files })));
      if (s.dirs !== null && s.dirs !== undefined) meta.appendChild(el('span', '', T('kr.dirs', { n: s.dirs })));
      if (s.failed) meta.appendChild(chip(T('kr.failed', { n: s.failed }), 'warn', T('kr.failed_hint')));
      if (s.description) meta.appendChild(el('span', '', s.description));
      if (s.incomplete) meta.appendChild(chip(T('kr.incomplete'), 'warn', s.incomplete));
      main.appendChild(meta);
      r.appendChild(main);
      const right = el('div', 'rs-right');
      right.append(button(T('kb.browse'), 'small plain', () => browse(s, '')), button(T('kr.pick'), 'small', () => pickWhole(s)));
      r.appendChild(right);
      box.appendChild(r);
    });
    body.appendChild(box);
  };
  // one folder of a snapshot: where it is (each part a way back up), its entries — a folder opens, each has «Restore…»
  async function browse(s, rel) {
    const mine = ++seq;
    body.innerHTML = '';
    const wait = el('p', 'role running');
    wait.append(el('span', 'spin'), ' ', T('kb.loading', { path: rel || '/' }));
    body.appendChild(wait);
    const ls = await Office.api.post(`${ID}.kopia_ls`, { source, snapshot: s.id, path: rel, ...of });
    if (mine !== seq || !Office.dialogOpen()) return;
    body.innerHTML = '';
    const crumbs = el('div', 'rs-kb-crumbs');
    const crumb = (text, act) => { const a = el('a', '', text); a.href = '#'; a.onclick = (e) => { e.preventDefault(); act(); }; return a; };
    crumbs.append(crumb(T('kb.all_snaps'), list), ' › ', crumb(`${path} · ${date(s.time)}`, () => browse(s, '')));
    const parts = rel ? rel.split('/') : [];
    parts.forEach((p, i) => crumbs.append(' / ', i === parts.length - 1 ? el('strong', '', p) : crumb(p, () => browse(s, parts.slice(0, i + 1).join('/')))));
    body.appendChild(crumbs);
    if (!ls.ok) { body.appendChild(el('p', 'callout warn', Office.errorText(ls.error, ID))); return; }
    if (ls.split && !rel) body.appendChild(el('p', 'role', T('kb.split')));
    if (ls.live) {
      const where = el('p', 'role');
      where.append(T('kb.live'), ' ', copyCode(ls.live));
      body.appendChild(where);
    }
    if (!ls.entries.length) { body.appendChild(el('p', 'empty', T('kb.empty'))); return; }
    const box = el('div', 'box rs-kb-list');
    ls.entries.forEach((e) => {
      const sub = rel ? `${rel}/${e.name}` : e.name;
      const r = el('div', 'row nocheck');
      const main = el('div', 'row-main');
      const name = el('div', 'row-name text');
      if (e.type === 'd') name.appendChild(crumb(`${e.name}/`, () => browse(s, sub)));
      else name.textContent = e.name;
      main.appendChild(name);
      const meta = el('div', 'row-meta');
      if (e.bytes !== null && e.bytes !== undefined) meta.appendChild(el('span', '', fmt.size(e.bytes)));
      if (e.files !== null && e.files !== undefined) meta.appendChild(el('span', '', T('kr.files', { n: e.files })));
      if (e.time) meta.appendChild(el('span', '', date(e.time)));
      if (!e.live) meta.appendChild(chip(T('kb.stage_only'), 'quiet', T('kb.stage_only_hint')));
      main.appendChild(meta);
      r.appendChild(main);
      const right = el('div', 'rs-right');
      const go = button(T('kb.restore'), 'small', () => {
        d.close();
        restoreDialog({ kind: 'kopia', source, snapshot: s.id, path: sub, ...of }, T('rd.title.kopia_path', { what: sub, when: date(s.time) }));
      });
      go.disabled = !canRestore();
      right.appendChild(go);
      r.appendChild(right);
      box.appendChild(r);
    });
    body.appendChild(box);
    if (ls.more) body.appendChild(el('p', 'role', T('kb.more', { n: ls.more })));
    if (!rel) {
      const all = el('p', 'role');
      all.appendChild(button(T('kb.whole'), 'small plain', () => pickWhole(s)));
      body.appendChild(all);
    }
  }
  list();
}

/**
 * One path out of Kopia (1.72): next to what is there, swapped in (put in place when nothing is there), or only into the
 * restore folder — what only goes there (the office's own share, a package) has that way alone; wake a sleeping disk
 */
function kopiaOptions(box, plan, ask, change, sleepers) {
  box.innerHTML = '';
  const o = plan.options || {};
  const ways = o.way || [];
  if (ways.length > 1) {
    const way = el('div', 'field');
    way.appendChild(el('div', 'field-title', T('rd.way')));
    ways.forEach((m) => {
      const l = el('label', 'check');
      const r = el('input');
      r.type = 'radio';
      r.name = 'rs-kway';
      r.checked = (ask.mode || plan.target.mode) === m;
      r.onchange = () => change({ mode: m });
      const key = m === 'swap' && o.nothing_live ? 'rd.way_place' : m === 'stage' ? 'rd.way_stage' : 'rd.way_' + m;
      const text = el('span', '', T(key));
      text.appendChild(el('small', '', T(key + (o.kind === 'file' && m !== 'stage' ? '_file_hint' : '_hint'))));
      l.append(r, text);
      way.appendChild(l);
    });
    box.appendChild(way);
  } else if (ways[0] === 'stage') box.appendChild(el('p', 'role', T('rd.way_stage_only')));
  if ((o.asleep || []).length || ask.wake) {
    const l = el('label', 'check');
    const c = el('input');
    c.type = 'checkbox';
    c.checked = !!ask.wake;
    c.onchange = () => change({ wake: c.checked });
    const names = (o.asleep || []).length ? o.asleep : (o.woken || []).length ? o.woken : (sleepers || []);
    const text = el('span', '', T('rd.wake', { base: names.join(', ') || '–' }));
    text.appendChild(el('small', '', T(ask.wake && !(o.asleep || []).length ? 'rd.woke' : 'rd.wake_hint', { base: names.join(', ') || '–' })));
    l.append(c, text);
    box.appendChild(l);
  }
}

// ------------------------------------------------------------------ the file browser (matrix gap 4)
/** A small button that opens the file browser on a moment of a unit, a share or a partner's kept copy */
function browseButton(from, title) {
  const b = button(T('fb.button'), 'small plain', () => browseDialog(from, title));
  b.dataset.own = '1';
  return b;
}

/**
 * Single files and folders at any depth of a moment (the restore matrix's gap 4): which moment (local snapshots, what
 * Kopia or a partner brought back — or one moment of a partner's copy kept here), one folder per request (the agent lists
 * it, paged, with a search over the whole folder), a tick per file and folder across folders, then «Restore…» with the
 * three ways. A link is shown as one (its text), never opened; a sleeping disk is said, with «wake».
 * from.zsnap (Ms. Snapshotini's link, with its guid and a root dataset's plain folder `share`): exactly that snapshot —
 * named, no list to choose from; every folder and the pick are asked by it.
 */
async function browseDialog(from, title) {
  if (!(await Office.freshState(ID))) return;
  const body = el('div', 'rs-fb');
  const go = { text: T('fb.go'), kind: '', act: () => pick() };
  const d = Office.dialog({ title, body, wide: true, buttons: [{ text: Office.t('common.cancel') }, go] });
  const goBtn = d.buttons[1];
  const usb = !!from.usb;                   // a state on a USB disk of plain files («States…»): like a kept copy, only into the restore folder
  const kept = !!from.kept || usb;
  const named = from.zsnap || '';
  let at = { ...from };          // what is asked: the start and its moment
  let rel = '';
  let q = '';
  let offset = 0;
  let wake = false;
  let seq = 0;
  let last = null;
  const picked = new Map();      // rel -> {kind}: what is ticked, across folders of the one moment
  // round 5 (the restore tester's N6): the button grey only with the reason beside it, and looked at again while the dialog is open -
  // it is free as soon as what holds it is over, without a new pick or a reload
  const update = () => {
    const why = picked.size ? restoreWhyNot() : '';
    goBtn.disabled = !picked.size || !canRestore();
    goBtn.title = why;
    const w = body.querySelector('.rs-fb-wait');
    if (w) { w.textContent = why; w.hidden = !why; }
  };
  update();
  // round 6 (review 5 M1/F3): what his kept look says, every few seconds - the agent marks it `outdated` once the lock it saw held is
  // free (rsRunTick()); then (or when it is older than refresh_after) his look taken anew. The agent away: the reason beside the
  // button says so (restoreWhyNot()), never a red message at every turn. Round 7 (review 6 K1): asked also while the agent is away -
  // the kept look is read without him and says nothing red (heldAnew()); its answer is the only one that says he is back (the page's
  // own beat rests while a dialog is open)
  let askedAt = 0;
  let asking = false;
  const watch = setInterval(async () => {
    if (!Office.dialogOpen() || !document.body.contains(goBtn)) { clearInterval(watch); return; }
    if (picked.size && !canRestore() && !asking && Date.now() - askedAt >= HELD_ASK) {
      asking = true;
      askedAt = Date.now();
      try { await heldAnew(); } finally { asking = false; }
    }
    update();
  }, 2000);

  async function look() {
    const mine = ++seq;
    const wait = el('p', 'role running');
    wait.append(el('span', 'spin'), ' ', T(wake ? 'fb.waking' : 'fb.loading', { path: rel || '/' }));
    const listBox = body.querySelector('.rs-fb-list-wrap');
    if (listBox) { listBox.innerHTML = ''; listBox.appendChild(wait); } else { body.innerHTML = ''; body.appendChild(wait); }
    const j = await Office.api.post(`${ID}.browse`, { ...at, rel, q, offset, wake });
    if (mine !== seq || !Office.dialogOpen()) return;
    wake = false;
    if (!j.ok) { body.innerHTML = ''; body.appendChild(el('p', 'callout warn', problemText(j.error || { key: 'unknown' }))); return; }
    if (named && j.root) {
      // the title: the folder it is about (the snapshot is named below it)
      const head = body.closest('#sso-dialog') && body.closest('#sso-dialog').querySelector('#sso-dialog-title');
      if (head) head.textContent = T('fb.title', { what: j.root.replace(/^\/mnt\/user\//, '') });
    }
    rel = j.rel || '';
    last = j;
    draw(j);
  }

  function draw(j) {
    // typing in the search redraws the folder: the field keeps the focus and what is typed since the request went out
    const was = body.querySelector('.rs-fb-search');
    const typing = !!was && document.activeElement === was;
    if (typing) q = was.value;
    body.innerHTML = '';
    if (kept) body.appendChild(el('p', 'callout', T(usb ? 'uf.browse_note' : 'fb.kept_note', { name: j.partner || '' })));
    // which moment (local): the one named in the link, else newest first, the one shown chosen
    if (named) body.appendChild(el('p', 'role rs-fb-named', T('fb.named', { name: named }) + (j.moment ? ' · ' + date(j.moment.time) : '')));
    else if (!kept && (j.moments || []).length) {
      const f = el('div', 'field');
      const label = el('label', '', T((j.moment || {}).usb ? 'rd.state' : 'rd.snap'));
      const sel = el('select', 'input');
      sel.id = 'rs-fb-snap';
      label.htmlFor = sel.id;
      j.moments.forEach((m) => {
        const op = el('option', '', momentLabel(m, {}));
        op.value = m.id;
        op.selected = m.id === j.snap;
        sel.appendChild(op);
      });
      sel.onchange = () => { at = { ...at, snap: sel.value }; picked.clear(); offset = 0; update(); look(); };
      f.append(label, sel);
      body.appendChild(f);
    } else if (kept && j.time) body.appendChild(el('p', 'role', T(usb ? 'uf.browse_from' : 'fb.kept_from', { name: j.partner || '', unit: usb ? usbUnitLabel(j.unit) : unitLabel(j.unit), when: date(j.time) })));
    if ((j.asleep || []).length) {
      const p = el('p', 'callout warn', T('fb.asleep', { base: j.asleep.join(', ') }) + ' ');
      p.appendChild(button(T('fb.wake'), 'small', () => { wake = true; look(); }));
      body.appendChild(p);
    }
    if ((j.failed || []).length) body.appendChild(el('p', 'callout warn', T('errors.restore_wake_failed', { base: j.failed.join(', ') })));
    // my copy at a partner: comes over whole first, then it is a moment here
    (j.at_partner || []).forEach((c) => {
      const p = el('p', 'role rs-fb-partner', T(j.pulled ? 'fb.partner_pulled' : 'fb.partner_hint', { name: c.name }) + ' ');
      if (!j.pulled) p.appendChild(button(T('fb.partner_go', { name: c.name }), 'small plain', () => { d.close(); sw.pick('partner:' + c.id, 'route'); render(); }));
      body.appendChild(p);
    });
    if (named && !j.moment) return;               // its pool asleep: said above, with «wake»
    if (!kept && !j.snap) { body.appendChild(el('p', 'empty', T((j.asleep || []).length ? 'fb.none_awake' : 'fb.no_moment'))); return; }
    // a state on a USB disk: not plugged in, asleep (never woken by a look), not as listed any more - said in the list's place
    if (j.usb_no) {
      const p = el('p', 'callout warn', problemText(j.usb_no) + ' ');
      if (j.usb_no.key === 'restore_files_asleep') p.appendChild(button(T('fb.wake'), 'small', () => { wake = true; look(); }));
      body.appendChild(p);
      return;
    }
    (j.usb_notes || []).filter((n) => n.warn).forEach((n) => body.appendChild(el('p', 'callout warn', T(n.key, nice(n.params)))));
    // where: the start and each folder a way back up
    const crumbs = el('div', 'rs-kb-crumbs rs-fb-crumbs');
    const crumb = (text, act) => { const a = el('a', '', text); a.href = '#'; a.onclick = (e) => { e.preventDefault(); act(); }; return a; };
    const top = usb ? usbUnitLabel(j.unit) : kept ? unitLabel(j.unit) : (j.root || '').replace(/^\/mnt\/user\//, '');
    const parts = rel ? rel.split('/') : [];
    crumbs.appendChild(parts.length ? crumb(top, () => open('')) : el('strong', '', top));
    parts.forEach((p, i) => crumbs.append(' / ', i === parts.length - 1 ? el('strong', '', p) : crumb(p, () => open(parts.slice(0, i + 1).join('/')))));
    body.appendChild(crumbs);
    // a search over the whole folder (the agent filters; a large folder too)
    const s = el('input', 'input rs-fb-search');
    s.type = 'search';
    s.placeholder = T('fb.search');
    s.setAttribute('aria-label', T('fb.search'));
    s.value = q;
    let timer = null;
    s.oninput = () => { clearTimeout(timer); timer = setTimeout(() => { q = s.value; offset = 0; look(); }, 350); };
    body.appendChild(s);
    if (typing) { s.focus(); s.setSelectionRange(s.value.length, s.value.length); }
    const wrap = el('div', 'rs-fb-list-wrap');
    body.appendChild(wrap);
    list(wrap, j, crumb);
    const foot = el('div', 'rs-fb-foot');
    const n = el('span', 'role', picked.size ? T('fb.picked', { n: picked.size }) : T('fb.pick_hint'));
    foot.appendChild(n);
    if (picked.size) foot.append(' ', button(T('fb.clear'), 'small plain', () => { picked.clear(); update(); draw(last); }));
    body.appendChild(foot);
    const wait = el('p', 'callout rs-fb-wait');
    wait.hidden = true;
    body.appendChild(wait);
    update();
  }

  function list(wrap, j, crumb) {
    if (j.link) { wrap.appendChild(el('p', 'callout warn', T('fb.link_dir'))); return; }
    if (j.own_dataset) { wrap.appendChild(el('p', 'callout warn', T('errors.restore_browse_own_dataset', { share: j.own_dataset }))); return; }
    if (!j.here) { wrap.appendChild(el('p', 'empty', T(named ? 'fb.not_here_named' : 'fb.not_here'))); return; }
    if (!(j.entries || []).length) { wrap.appendChild(el('p', 'empty', q ? T('fb.empty_search', { q }) : T('fb.empty'))); return; }
    const sub = (e) => (rel ? `${rel}/${e.name}` : e.name);
    const box = el('div', 'box rs-fb-list');
    const all = el('label', 'check rs-fb-all');
    const allBox = el('input');
    allBox.type = 'checkbox';
    allBox.checked = j.entries.every((e) => picked.has(sub(e)));
    allBox.onchange = () => { j.entries.forEach((e) => (allBox.checked ? picked.set(sub(e), { kind: e.type }) : picked.delete(sub(e)))); update(); draw(last); };
    all.append(allBox, el('span', '', T('fb.all_page')));
    box.appendChild(all);
    j.entries.forEach((e) => {
      const path = sub(e);
      const r = el('div', 'row rs-fb-row');
      const c = el('input');
      c.type = 'checkbox';
      c.checked = picked.has(path) || [...picked.keys()].some((x) => path.startsWith(x + '/'));
      c.disabled = !picked.has(path) && c.checked;          // a folder picked takes it along
      c.setAttribute('aria-label', e.name);
      c.onchange = () => { if (c.checked) picked.set(path, { kind: e.type }); else picked.delete(path); update(); draw(last); };
      const main = el('div', 'row-main');
      const name = el('div', 'row-name text');
      if (e.type === 'd') name.appendChild(crumb(`${e.name}/`, () => open(path)));
      else name.textContent = e.name;
      main.appendChild(name);
      const meta = el('div', 'row-meta');
      if (e.type === 'l') meta.appendChild(chip(T('fb.link_chip'), 'quiet', T('fb.link_hint', { target: e.link || '' })));
      if (e.type === 'l' && e.link) meta.appendChild(el('span', 'mono', `→ ${e.link}`));
      if (e.bytes !== null && e.bytes !== undefined) meta.appendChild(el('span', '', fmt.size(e.bytes)));
      if (e.time) meta.appendChild(el('span', '', date(e.time)));
      if ((last.moment && (last.moment.bases || []).length > 1) && (e.bases || []).length) meta.appendChild(el('span', '', e.bases.join(' + ')));
      main.appendChild(meta);
      r.append(c, main);
      box.appendChild(r);
    });
    wrap.appendChild(box);
    // pages: where in the folder, the way on and back
    if (j.total > j.entries.length) {
      const pg = el('div', 'rs-fb-pages');
      pg.appendChild(el('span', 'role', T('fb.page', { from: j.offset + 1, to: j.offset + j.entries.length, total: j.total })));
      if (j.offset > 0) pg.append(' ', button(T('fb.prev'), 'small plain', () => { offset = Math.max(0, j.offset - FB_PAGE); look(); }));
      if (j.more) pg.append(' ', button(T('fb.next'), 'small plain', () => { offset = j.offset + j.entries.length; look(); }));
      wrap.appendChild(pg);
    }
    if (j.cut) wrap.appendChild(el('p', 'role', T('fb.cut', { n: FB_READ })));
    if ((j.left || []).length) wrap.appendChild(el('p', 'role', T('fb.left', { n: j.left.length, names: j.left.join(', ') })));
  }

  function open(path) {
    rel = path;
    q = '';
    offset = 0;
    const f = body.querySelector('.rs-fb-search');
    if (f) { f.value = ''; f.blur(); }          // another folder: its own search, from nothing
    look();
  }

  function pick() {
    if (!picked.size || !last) return false;
    const items = [...picked.keys()];
    const when = date(kept ? last.time : (last.moment || {}).time);
    const what = items.length === 1 ? items[0].split('/').pop() : T('fb.n_items', { n: items.length });
    const req = usb ? { kind: 'pick', usb: at.usb, unit: at.unit, ksnap: at.ksnap, items, mode: 'folder' }
      : kept ? { kind: 'pick', kept: at.kept, unit: at.unit, ksnap: at.ksnap, items, mode: 'folder' }
      : named ? { kind: 'pick', ...at, items } : { kind: 'pick', path: at.path, snap: last.snap, items };
    restoreDialog(req, T('rd.title.pick', { what, when }));
    return true;
  }

  if (from.ask) {
    // a link (#/restore/browse?zsnap=…) may come from outside the office's page: the look — a mount of that snapshot —
    // only after a click here (review 1.81.0, N12)
    delete at.ask;
    body.innerHTML = '';
    body.appendChild(el('p', '', T('fb.ask', { what: from.zsnap || '' })));
    body.appendChild(button(T('fb.ask_go'), '', () => look()));
  } else {
    look();
  }
}

/**
 * A pick's options: next to what is there, swapped in (put in place when nothing is there), or into the restore folder —
 * from a partner's kept copy only the folder; the items picked, each said whether something is there now; wake
 */
function pickOptions(box, plan, ask, change, sleepers) {
  box.innerHTML = '';
  const o = plan.options || {};
  const ways = o.way || [];
  const file = (o.items || []).length && o.items.every((i) => i.kind === 'file');
  if (ways.length > 1) {
    const way = el('div', 'field');
    way.appendChild(el('div', 'field-title', T('rd.way')));
    ways.forEach((m) => {
      const l = el('label', 'check');
      const r = el('input');
      r.type = 'radio';
      r.name = 'rs-pway';
      r.checked = (ask.mode || plan.target.mode) === m;
      r.onchange = () => change({ mode: m });
      // one file: the file's words; several (or a folder): each of them
      const many = !file || o.items.length > 1;
      const key = m === 'folder' ? 'rd.way_folder' : m === 'swap' && o.nothing_live ? 'rd.way_place' : 'rd.way_' + m;
      const text = el('span', '', T(m === 'copy' ? (many ? 'rd.way_copy_pick' : 'rd.way_copy_file') : key));
      text.appendChild(el('small', '', T(m === 'folder' ? 'rd.way_folder_hint' : many ? key + '_pick_hint' : key + '_file_hint')));
      l.append(r, text);
      way.appendChild(l);
    });
    box.appendChild(way);
  } else box.appendChild(el('p', 'role', T('rd.way_folder_only')));
  if ((o.items || []).length) {
    // a partner's kept copy goes only into the restore folder: whether something is «there» here says nothing
    box.appendChild(listBlock(T('rd.picked'), o.items.map((i) => `${i.rel}${i.kind === 'dir' ? '/' : ''}${i.time ? ` (${date(i.time)})` : ''}`
      // … nor is it known while a part of the share sleeps
      + (o.partner || (i.found && i.there === null) ? '' : ` — ${T(!i.found ? 'rd.item_not_in' : i.there ? 'rd.item_there' : 'rd.item_not_there')}`))));
  }
  if ((o.asleep || []).length || ask.wake) {
    const l = el('label', 'check');
    const c = el('input');
    c.type = 'checkbox';
    c.checked = !!ask.wake;
    c.onchange = () => change({ wake: c.checked });
    const names = (o.asleep || []).length ? o.asleep : (o.woken || []).length ? o.woken : (sleepers || []);
    const text = el('span', '', T('rd.wake', { base: names.join(', ') || '–' }));
    text.appendChild(el('small', '', T(ask.wake && !(o.asleep || []).length ? 'rd.woke' : 'rd.wake_hint', { base: names.join(', ') || '–' })));
    l.append(c, text);
    box.appendChild(l);
  }
}

// ------------------------------------------------------------------ the journal
const FOUND = { 'template put': 'template', 'template left as it is': 'kept', 'a Compose stack': 'stack', 'no template': 'none',
  'copy only': 'copy_only', 'a VM of that name is here': 'exists', 'VM service off': 'service_off', 'odd name': 'odd' };
/**
 * What a copy from a partner or a USB disk held, apps first, only what there is. The journal (an old one, too) has it as the agent
 * writes it: «stk (a Compose stack) · dumps: a.sql.gz», «vmB (a VM of that name is here)», «–» for none; what it doesn't know stands as it is
 */
function foundText(params) {
  const list = (k) => (Array.isArray(params[k]) ? params[k] : []).map(String).filter((x) => x !== '–');
  let dumps = false;
  const app = (x) => {
    const m = /^([^]*) \((template put|template left as it is|a Compose stack|no template)\)(?: · dumps: ([^]*))?$/.exec(x);
    if (!m) return x;
    dumps = dumps || !!m[3];
    return T('found.app', { name: m[1], how: [T('found.' + FOUND[m[2]]), m[3] ? T('found.dumps', { names: m[3] }) : ''].filter(Boolean).join('; ') });
  };
  const vm = (x) => {
    const m = /^([^]*) \(fitted to this server: [^()]*\)$/.exec(x);
    return T('found.vm', { name: m ? m[1] : x, how: T(m ? 'found.fitted' : 'found.defined') });
  };
  const refused = (x) => {
    const m = /^([^]*) \((copy only|a VM of that name is here|VM service off|odd name)\)$/.exec(x);
    return m ? T('found.vm', { name: m[1], how: T('found.' + FOUND[m[2]]) }) : x;
  };
  const found = [...list('apps').map(app), ...list('vms').map(vm), ...list('refused').map(refused)].join(', ');
  return T('sn.start_share_found', { found }) + (dumps ? ' ' + T(params.dumps_spare ? 'sn.start_share_dumps_spare' : 'sn.start_share_dumps') : '');
}

/** A VM defined from another server's copy, fitted to this host (1.60.1): what was changed, one line each (sa.<code>) */
function adaptedList(st, jid = null) {
  const list = st && st.params && Array.isArray(st.params.adapted) ? st.params.adapted.filter((x) => x && Office.has(`${ID}.sa.${x.code}`)) : [];
  const stacks = st && st.params && Array.isArray(st.params.stacks) ? st.params.stacks.filter((k) => k && Office.has(`${ID}.sk.${k.state}`)) : [];
  if (!list.length && !stacks.length) return null;
  const box = el('div', 'role');
  // a Compose stack from another server (1.60.1): made here (not started), left, or waiting for the Compose Manager
  stacks.forEach((k) => {
    const line = el('div', '', T('sk.' + k.state, { name: k.name || '', path: k.path || '' }));
    if (k.state === 'no_manager' || k.state === 'no_manager_cli') {
      const a = el('a', '', T('sk.to_apps'));
      a.href = '/Apps';
      line.append(' ', a);
      // 1.60.1: the Compose Manager here now (as the page last looked) - the stack part alone, from the copy recorded
      if (jid && state && state.compose_here) {
        const b = button(T('sk.create_now'), 'small', async () => {
          b.disabled = true;
          const r = await Office.api.post(`${ID}.stack_create`, { id: jid, name: k.name || '' });
          if (!r.ok) { Office.toast(Office.errorText(r.error, ID), true); b.disabled = false; return; }
          Office.toast(T('sk.' + ((r.stack && r.stack.state) || 'created'), { name: k.name || '', path: (r.stack && r.stack.path) || '' }));
          journals.delete(jid);
          await load(true);
        });
        line.append(' ', b);
      }
    }
    box.appendChild(line);
    const ul = el('ul', 'rs-adapted');
    (k.mapped || []).forEach(([from, to]) => ul.appendChild(el('li', '', T('sk.mapped', { from, to }))));
    (k.missing || []).forEach((path) => ul.appendChild(el('li', '', T('sk.missing', { path }))));
    // 1.60.1: a share the stack uses didn't come with the copy and isn't here - said plainly
    (k.shares_missing || []).forEach((share) => box.appendChild(el('p', 'callout warn', T('sk.share_missing', { name: k.name || '', share }))));
    if (ul.children.length) box.appendChild(ul);
  });
  if (!list.length) return box;
  box.appendChild(el('div', '', T('sa.head', { name: st.params.name || '' })));
  const ul = el('ul', 'rs-adapted');
  const num = (o) => Object.fromEntries(Object.entries(o || {}).map(([k, v]) => [k, typeof v === 'string' && /^\d{1,9}$/.test(v) ? Number(v) : v]));
  list.forEach((x) => ul.appendChild(el('li', '', T('sa.' + x.code, num(x.params)))));
  box.appendChild(ul);
  return box;
}

// ------------------------------------------------------------------ the run card (1.60.1)
/** The job file while a restore runs (the poll's), else null */
const liveJob = () => (job && ['queued', 'running'].includes(job.result) && Array.isArray(job.steps) ? job : null);

/** A step's short name for the card (ss.<kind>); the full sentence with its paths stays in the journal (its title here) */
function shortStep(st) {
  const key = st.do === 'start_from' ? 'start_from_' + (st.kind === 'vm' ? 'vm' : st.kind === 'look' ? 'look' : 'share') : st.do;
  return Office.has(`${ID}.ss.${key}`) ? T('ss.' + key) : stepText(st);
}

/** The live rate of a running copy step (core.js Office.runRate: the median of the last 10 minutes), null before two readings */
const stepRate = (key, done, now) => Office.runRate(key, done, now);
// the steps that move data: their size is what takes time; every other step counts as short
const COPY_STEPS = ['pull', 'pull_local', 'copy', 'kopia'];
const stepBytes = (st, j) => (Number(st.bytes) > 0 ? Number(st.bytes) : st.do === 'copy' && j.sizes && Number(j.sizes.need) > 0 ? Number(j.sizes.need) : null);

/**
 * What the card shows of a job, pure (tests/run.php runs it under node): the steps (short name, state), the current
 * one's percent, its time left from the live rate (only with its size known) and the whole's end (only when every copy
 * step still to come has a size), the counts. No history: a restore runs once
 */
function runCardData(j, now) {
  const steps = j.steps.map((st) => ({ name: shortStep(st), full: stepText(st, true), state: st.state || 'pending' }));
  const at = j.steps.findIndex((st) => st.state === 'running');
  const cur = at >= 0 ? j.steps[at] : null;
  const pr = cur && cur.progress ? cur.progress : null;
  const total = pr && Number(pr.total) > 0 ? Number(pr.total) : null;
  const done = pr && Number(pr.done) >= 0 ? Number(pr.done) : null;
  const percent = pr && pr.percent !== null && pr.percent !== undefined ? Number(pr.percent) : total && done !== null ? Math.floor(100 * done / total) : null;
  let left = null;
  let end = null;
  if (cur && total && done !== null) {
    const rate = stepRate(`${j.id}|${at}`, done, now);
    if (rate) {
      left = Math.max(0, (total - done) / rate);
      const rest = j.steps.slice(at + 1).filter((st) => COPY_STEPS.includes(st.do));
      const sizes = rest.map((st) => stepBytes(st, j));
      if (sizes.every((b) => b !== null)) end = now + left + sizes.reduce((a, b) => a + b, 0) / rate;
    }
  }
  return { title: journalTitle(j), started: j.started || null, steps, at, percent: percent === null || Number.isNaN(percent) ? null : Math.min(100, percent),
    left, end, errors: j.steps.filter((st) => st.state === 'failed').length, warnings: j.steps.filter((st) => st.state === 'warning').length };
}

/** The card: like Mr. Backupsy's run — the steps as a segmented bar, the current one with the wave, the bar, the end, the counts */
function runCard(j, now) {
  const d = runCardData(j, now);
  const card = el('div', 'card rs-run running');
  const top = el('div', 'card-head');
  const silent = restoreSilent(now);
  top.append(el('span', 'spin'), el('span', 'card-name', d.title));
  if (silent === null) top.appendChild(chip(T('jr.running'), 'accent'));
  if (d.started) top.appendChild(el('span', 'status quiet', T('rc.since', { time: fmt.time(d.started), duration: fmt.duration(now - d.started) })));
  card.appendChild(top);
  if (silent !== null) card.appendChild(el('p', 'callout warn rs-stale', T('rc.stale', { n: silent })));
  // the steps and the bar: core.js's run card helpers (shared with Ms. Moverelli's run card)
  card.appendChild(Office.runSteps(d.steps, d.at, j.id));
  if (d.percent !== null) card.appendChild(Office.runBar(d.percent, `${d.percent} %` + (d.left !== null ? ' · ' + T('rc.left', { left: fmt.duration(d.left) }) : '')));
  if (d.end) card.appendChild(el('div', 'card-line', T('rc.end', { time: fmt.time(d.end) })));
  j.steps.forEach((st) => { const a = adaptedList(st); if (a) card.appendChild(a); });      // a VM fitted to this host: said here too
  const foot = el('div', 'card-foot');
  foot.appendChild(el('span', '', `${T('rc.errors', { n: d.errors })}, ${T('rc.warnings', { n: d.warnings })}`));
  foot.appendChild(button(T('rc.log'), 'small plain', () => { expanded.add('j:' + j.id); openSection('journal'); }));
  card.appendChild(foot);
  return card;
}

function journalSection() {
  const list = state.restores || [];
  const s = sectionBox(T('journal'), T('journal_sub'), list.length > 1 ? unfoldAll() : null, { place: 'journal' });
  if (!list.length && !runningJob()) { s.appendChild(el('p', 'empty', T('journal_none'))); return s; }
  const box = el('div', 'box');
  // the running one from the job file (fresher than the agent's list)
  const rows = list.slice();
  if (job && !rows.some((r) => r.id === job.id)) rows.unshift({ ...job, can_putback: false, failed: null });
  const shown = rows.map((r) => (job && job.id === r.id ? { ...r, result: job.result, finished: job.finished } : r));
  const fits = journalBarRows(s, shown);
  fits.forEach((r) => box.appendChild(journalRow(r)));
  if (!fits.length) box.appendChild(noFit());
  s.appendChild(box);
  return s;
}

/** A record's kind for the bar's pick: its kind, files picked in a moment apart */
const journalKind = (r) => (r.kind === 'files' && r.target && r.target.pick ? 'pick' : r.kind || 'files');
/** Put back (all of it or with warnings): a state of its own beside its result — never half a share, where it only started what had been stopped */
const journalPutBack = (r) => !!(!r.fill && r.putback && ['ok', 'warnings'].includes(r.putback.result));
/** A running or queued record counts as «running» for the state's pick */
const journalState = (r) => (r.result === 'queued' ? 'running' : r.result || 'running');
/** The state's pick (built once, beside the bar's own pick): its value, '' = every state */
let journalStatePick = null;

/**
 * The bar over «Restored» (core.js Office.filterBar, like every list): the words (its title, what it brought and from
 * where — the partner, the moment, what went aside where), the kind of record as the bar's pick, the state (done, with
 * warnings, failed, interrupted, not started, running, put back) as a second pick of the desk's own — said in the note
 * line as a part, its × takes it away, «Show all» too. Both with counts; nothing chosen = every record.
 */
function journalBarRows(s, rows) {
  if (!listBars.has('journal')) {
    journalStatePick = el('select', 'picker rs-j-state');
    journalStatePick.setAttribute('aria-label', T('jl.state_label'));
    journalStatePick.dataset.keep = '1';
    journalStatePick.onchange = () => Office.keepInPlace(journalStatePick, () => { if (view) sw.render(); });
    const b = Office.filterBar({
      key: 'restore.list.journal',
      label: T('jl.filter_label'),
      select: { label: T('jl.kind_label'), all: T('jl.kind_all') },
      onChange: () => { if (view) sw.render(); },
    });
    b.el.insertBefore(journalStatePick, b.el.querySelector('.filter-hits'));
    listBars.set('journal', b);
  }
  const b = listBars.get('journal');
  const pick = journalStatePick;
  const kinds = [...new Set(rows.map(journalKind))];
  b.options(kinds.map((k) => [k, T(Office.has(`${ID}.jl.kind.${k}`) ? 'jl.kind.' + k : 'jl.kind.other'), rows.filter((r) => journalKind(r) === k).length]));
  const states = ['ok', 'warnings', 'failed', 'interrupted', 'refused', 'running'].filter((x) => rows.some((r) => journalState(r) === x));
  if (rows.some(journalPutBack)) states.push('putback');
  const stateText = (x) => (x === 'putback' ? T('jl.putback') : T('jr.' + x));
  const count = (x) => rows.filter((r) => (x === 'putback' ? journalPutBack(r) : journalState(r) === x)).length;
  const was = pick.value;
  pick.replaceChildren(new Option(T('jl.state_all'), ''), ...states.map((x) => new Option(`${stateText(x)} (${Office.fmt.number(count(x))})`, x)));
  pick.value = states.includes(was) ? was : '';
  const f = b.read();
  s.appendChild(b.el);
  const want = pick.value;
  const out = rows.filter((r) => (!f.pick || journalKind(r) === f.pick) && (!want || (want === 'putback' ? journalPutBack(r) : journalState(r) === want))
    && Office.fits(f.words, journalWords(r)));
  // a short list with nothing chosen: the bar keeps quiet (its own controls hide), the state's pick with it
  pick.hidden = rows.length < Office.FILTER_MIN && !f.words.length && !f.pick && !want;
  pick.classList.toggle('on', !!want);
  b.done(out.length, rows.length, { parts: want ? [[stateText(want), () => { pick.value = ''; }]] : [], clear: (what) => { if (what === 'all') pick.value = ''; } });
  return out;
}

/** What a record's words are: its title, what it brought, from where (partner, moment, method) and what went aside where */
function journalWords(r) {
  const t = r.target || {};
  const one = journalOne(r);
  return [journalTitle(r), r.what, T('jr.' + journalState(r)), date(r.started || r.created), t.partner, t.snap, t.unit, t.share, t.vm, t.app, t.name, r.method,
    one && one.to, ...(r.aside || []).flatMap((a) => [a.from, a.to])].filter((x) => typeof x === 'string' && x !== '');
}

/** «Working, no need to wait» (CLAUDE.md: the wave): x with the office's wave after it, inside .running — the
 * journal's «running» chips, the tile's step while a restore runs */
const waving = (x) => { const w = el('span', 'running'); w.append(el('span', 'spin'), ' ', ...[].concat(x)); return w; };
const resultClass = (r) => ({ ok: 'ok', warnings: 'warn', failed: 'danger', refused: 'warn', interrupted: 'danger', running: 'accent', queued: 'quiet' }[r] || '');

/**
 * «Start here…» of one app or VM (2026-11-20): {kind, name, to} — what came back, named VM-wise. From target.one (an agent
 * since then); an older record of one from a share's row (its target names the vm or app beside a share unit), or of a
 * VM's or app's own unit, read from what it has (no `to` then). A start from a share's row: null (the share's title).
 */
function journalOne(r) {
  if (r.kind !== 'partner_start') return null;
  const t = r.target || {};
  if (t.one && typeof t.one.name === 'string' && ['vm', 'app'].includes(t.one.kind)) return t.one;
  const unit = String(t.unit || '');
  if (/^(vm|app):/.test(unit)) return { kind: unit.slice(0, unit.indexOf(':')), name: unit.slice(unit.indexOf(':') + 1), to: '' };
  if (unit.startsWith('share:') && (typeof t.vm === 'string' || typeof t.app === 'string')) return { kind: t.vm ? 'vm' : 'app', name: t.vm || t.app, to: '' };
  return null;
}

function journalTitle(r) {
  const one = journalOne(r);
  if (one) return T(one.kind === 'vm' ? 'jk.partner_start_vm' : 'jk.partner_start_app', { name: one.name, partner: (r.target || {}).partner || '' });
  if (r.continue_of) return T('jk.continue', { what: r.what });
  if (r.kind === 'files' && r.target && r.target.pick) return T('jk.pick', { what: r.what });        // files and folders picked in a moment
  return r.kind === 'putback' ? T('jk.putback', { what: r.what }) : T('jk.' + r.kind, { what: r.what });
}

function journalRow(r) {
  const meta = el('div', 'row-meta');
  // silent (the agent's word, restoreSilent()): said on its row too; the wave stays, it runs as far as anyone knows
  const silent = r.result === 'running' && state && state.running && state.running.id === r.id ? restoreSilent() : null;
  const head = silent !== null ? chip(T('jr.silent', { n: silent }), 'warn', T('rc.stale', { n: silent }))
    : chip(T('jr.' + r.result), resultClass(r.result), r.reason ? problemText({ key: r.reason, params: r.reason_params }) : null);
  meta.appendChild(r.result === 'running' ? waving(head) : head);
  meta.appendChild(el('span', '', date(r.started || r.created)));
  if (r.finished && r.started) meta.appendChild(el('span', '', fmt.duration(Math.max(1, r.finished - r.started))));
  if (r.putback && !r.fill) meta.appendChild(chip(T('j.put_back', { result: T('jr.' + r.putback.result) }), 'quiet', T('j.put_back_hint')));
  if (r.fill) meta.appendChild(chip(T('sh.fill_chip'), 'danger', T('j.fill_open', { path: r.fill.path })));
  if (r.continued && r.continued.result !== 'refused') meta.appendChild(chip(T('j.continued_chip'), 'quiet', T('j.continued')));
  if (r.failed) meta.appendChild(el('span', 'role', T('j.failed_at', { n: r.failed.n })));
  if (r.unlisted) meta.appendChild(chip(T('j.unlisted_chip'), 'warn', T('j.unlisted_chip_tip', { share: r.unlisted.share })));
  const one = journalOne(r);
  if (one && one.to) meta.appendChild(el('span', 'rs-j-to', T('j.start_to', { path: one.to })));
  return unfoldingRow('j:' + r.id, journalTitle(r), meta, () => journalDetail(r));
}

/** A journal unfolded: its steps (with what each found), what went aside where, what to do afterwards, the log; «Put back» */
function journalDetail(r) {
  const box = el('div');
  const live = job && job.id === r.id && ['queued', 'running'].includes(job.result) ? job : null;
  const have = journals.get(r.id);
  const fill = (j, log, names = {}, file = '') => {
    box.innerHTML = '';
    if (r.putback_of) box.appendChild(el('p', 'role', T('j.putback_of')));
    if (r.reason) box.appendChild(el('p', 'callout warn', problemText({ key: r.reason, params: r.reason_params })));
    // a copy an array stop or a power cut cut midway: never a finished restore — «Remove the unfinished copy…» below
    const left = r.unfinished || [];
    if (left.length) box.appendChild(el('p', 'callout warn', T('j.unfinished', { paths: left.join(', ') })));
    // a whole share's copy that broke off: not complete, and the way on; continued: which entry went on with it
    if (r.fill && !live) {
      box.appendChild(el('p', 'callout warn', T('j.fill_open', { path: r.fill.path })));
      if (fillSavedNote(r.fill)) box.appendChild(el('p', 'callout warn', fillSavedNote(r.fill)));
      if (r.putback && r.putback.finished && ['ok', 'warnings'].includes(r.putback.result)) box.appendChild(el('p', 'role', T('j.started_left', { when: date(r.putback.finished) })));
      const p = el('div', 'rs-act');
      p.append(restoreButton(T('j.fill_continue'), { kind: 'continue', id: r.id }, T('rd.title.continue', { share: r.fill.share })), ' ', el('span', 'role', T('j.fill_continue_hint')));
      box.appendChild(p);
    } else if (r.continued && r.continued.result !== 'refused') {
      const p = el('p', 'role');
      p.append(T('j.continued'), ' ', entryLink(r.continued.id, 'j.continued_entry'));
      box.appendChild(p);
    }
    const ol = el('ol', 'rs-pv-steps rs-j-steps');
    (j.steps || []).forEach((s, at) => {
      const li = el('li', 'rs-j-' + (s.state || 'pending'));
      // a step a power cut ended reads «interrupted» (its journal settled by the agent), never with the wave
      const sc = chip(T('state.' + (s.state || 'pending')), resultClass({ ok: 'ok', warning: 'warnings', failed: 'failed', running: 'running', interrupted: 'interrupted' }[s.state] || 'queued'));
      li.append(s.state === 'running' ? waving(sc) : sc, ' ', stepText(s));
      stepTitle(li, s);
      const pr = s.progress;
      if (pr && s.state === 'running') {
        const pct = pr.percent !== null && pr.percent !== undefined ? pr.percent : pr.total ? Math.floor(100 * pr.done / pr.total) : null;
        const line = pr.line || (pct !== null ? `${pct} %` : pr.done ? fmt.size(pr.done) : '');
        if (line) li.append(' · ', line);
        if (pct !== null) { const bar = el('div', 'bar thin rs-bar'); const i = el('i', 'data'); i.style.width = Math.min(100, pct) + '%'; bar.appendChild(i); li.appendChild(bar); }
      }
      const notes = s.note && s.state !== 'running' ? [s, ...(s.more || [])] : [];
      notes.forEach((x) => li.appendChild(el('div', 'role', x.note === 'start_share_found' ? foundText(x.params || {}) : T('sn.' + x.note, nice(x.params)))));
      if (s.state !== 'running') { const a = adaptedList(s, j.id || r.id); if (a) li.appendChild(a); }
      // the sentences name the first five; here all of them (the agent's `names`, where the journal holds only the beginning)
      notes.forEach((x) => {
        const k = x.note.replace(/^copy_/, '');
        const list = (names[at] || {})[k] || s[k] || [];
        if (list.length <= 5) return;
        const more = (x.params || {}).n - list.length;
        const part = el('div');
        part.appendChild(el('pre', 'code rs-j-log', list.join('\n')));
        if (more > 0 && file) part.appendChild(el('p', 'role', T('j.names_more', { n: more, file })));
        li.appendChild(fold(`${k}:${r.id}`, T('j.' + k), part));
      });
      if (s.detail) li.appendChild(el('pre', 'code rs-j-detail', String(s.detail)));
      ol.appendChild(li);
    });
    box.appendChild(ol);
    const aside = (j.aside || []);
    if (aside.length) box.appendChild(listBlock(T('rd.aside'), aside.map((a) => { const x = el('span'); x.append(copyCode(a.to), ' ← ', a.from.replace(/^(db|vm):/, '')); return x; })));
    const pb = r.putback && !r.fill && ['ok', 'warnings'].includes(r.putback.result) ? r.putback : null;
    if (pb) box.appendChild(putBackView(pb));     // undone: what «Afterwards» said is over — where the restored state went instead
    if (pb && r.unlisted) box.appendChild(unlistedPart(r.unlisted, r.id));
    else if ((j.after || r.after || []).length && ['ok', 'warnings'].includes(j.result || r.result)) box.appendChild(listBlock(T('rd.after'), (j.after || r.after).map((a) => T(a.key, nice(a.params)))));
    // staged in Kopia's restore folder, or pulled beside: each folder it holds to its place, from here (gaps 9 and 8)
    const places = !live && !pb ? placesPart(r) : null;
    if (places) box.appendChild(places);
    const lone = !live && !pb ? noAppPart(r) : null;
    if (lone) box.appendChild(lone);
    if (log && log.length) {
      const part = el('div');
      if (log.length >= 300 && file) part.appendChild(el('p', 'role', T('j.log_end', { n: log.length, file })));
      part.appendChild(el('pre', 'code rs-j-log', log.join('\n')));
      box.appendChild(fold(`log:${r.id}`, T('j.log'), part));
    }
    // a pull of a whole share (gap 6): swapped in from here — or it is the share now (its own entry puts it back)
    const sw6 = !live && !pb ? swapPart(r) : null;
    if (sw6) box.appendChild(sw6);
    if (r.swapped_by) {
      // nothing to remove while it is the share: the swap's entry puts it back first
    } else if (r.can_putback) {
      const p = el('div', 'rs-act');
      if (left.length) {
        p.append(restoreButton(T('j.remove_unfinished'), { kind: 'putback', id: r.id }, T('rd.title.unfinished', { what: journalTitle(r) })), ' ', el('span', 'role', T('j.remove_unfinished_hint')));
      } else if (r.fill && (r.starts || []).length) {
        const names = r.starts.join(', ');           // nothing of the copy goes aside: it only starts what was stopped for it
        p.append(restoreButton(T('j.start_left'), { kind: 'putback', id: r.id }, T('rd.title.start_left', { names }), { starts: true }), ' ', el('span', 'role', T('j.start_left_hint', { names })));
      } else {
        p.append(restoreButton(T(r.kind === 'partner' ? 'j.drop' : 'j.putback'), { kind: 'putback', id: r.id }, T(r.kind === 'partner' ? 'rd.title.drop' : 'rd.title.putback', { what: journalTitle(r) }), { drops: r.kind === 'partner' }), ' ',
          el('span', 'role', T(putbackHint(r))));
      }
      box.appendChild(p);
    } else if (!live && ['ok', 'warnings'].includes(r.result) && !r.putback && r.kind !== 'putback') box.appendChild(el('p', 'role', T(r.kind === 'kopia' ? 'j.no_putback_kopia' : 'j.no_putback')));
  };
  const fail = (error) => { box.innerHTML = ''; box.appendChild(el('p', 'callout warn', Office.errorText(error, ID))); };
  // the page may draw this row anew while the journal is on its way: the answer goes to the box shown then
  journalShown.set(r.id, { box, fill, fail });
  if (live) fill(live, null);
  else if (have && have.journal) fill(have.journal, have.log, have.names, have.file);
  else if (have && have.error) fail(have.error);      // «Look again» asks again
  else {
    box.appendChild(el('p', 'role', Office.t('common.loading')));
    if (!have) {
      journals.set(r.id, { loading: true });
      Office.api.post(`${ID}.journal`, { id: r.id }).then((j) => {
        journals.set(r.id, j.ok ? { journal: j.journal, log: j.log, names: j.names, file: j.file } : { error: j.error });
        const to = journalShown.get(r.id);
        if (!to || !to.box.isConnected) return;  // folded meanwhile: unfolding shows it
        if (j.ok) to.fill(j.journal, j.log, j.names, j.file);
        else to.fail(j.error);
      });
    }
  }
  return box;
}

/**
 * A swap put back that left its share no folder (2026-10-29): Unraid lists a share only while a folder of it exists —
 * said plainly, and where it is safe the share's empty folder in one click (an empty dataset on its ZFS pool, as
 * Unraid makes one; never a share made by me — its settings are the user's and stay); else why not
 */
function unlistedPart(u, id) {
  const part = el('div', 'rs-pv-part');
  part.appendChild(el('p', 'callout warn', T('j.unlisted', { share: u.share })));
  if (!u.can) {
    part.appendChild(el('p', 'role', T('j.unlisted_why.' + (u.why || 'there'), { share: u.share, pool: u.pool || '', folder: u.folder || '' })));
    return part;
  }
  const p = el('div', 'rs-act');
  const b = button(T('j.unlisted_make'), 'small', () => unlistedDialog(u.share, id));
  b.dataset.own = '1';
  b.disabled = !canRestore();
  p.appendChild(b);
  part.appendChild(p);
  return part;
}

async function unlistedDialog(share, id) {
  if (!(await Office.freshState(ID))) return;
  // looked up again by the entry's id: still off the list, still offered
  const r = ((state && state.restores) || []).find((x) => x.id === id);
  const u = r && r.unlisted && r.unlisted.share === share ? r.unlisted : null;
  if (!u || !u.can) { await load(true); return; }          // listed again, or no longer safe: the entry says so now
  Office.dialog({
    title: T('j.unlisted_make_title', { share }),
    body: el('p', '', T('j.unlisted_make_text', { share, folder: u.folder })),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('j.unlisted_make_go'), kind: '', act: async () => {
        const j = await Office.api.post(`${ID}.share_folder`, { share });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); await load(true); return true; }
        Office.toast(T('j.unlisted_made', { share, folder: j.folder }));
        journals.delete(id);
        await load(true);
        return true;
      } },
    ],
  });
}

/** What «Put back» does, said beside it — a libvirt restore whose build failed swapped nothing: only its leftover copy goes aside (review M4) */
function putbackHint(r) {
  if (r.kind === 'partner') return 'j.drop_hint';
  if (r.kind === 'partner_start') return 'j.start_putback_hint';
  if (r.kind === 'partner_swap') return r.target && r.target.fresh ? 'j.swap_putback_hint_fresh' : 'j.swap_putback_hint';
  if (r.kind === 'libvirt') return (r.aside || []).length ? 'j.libvirt_putback_hint' : 'j.libvirt_leftover_hint';
  return 'j.putback_hint';
}

/** A restore that was put back: when, where what it had restored went (<x>.putback-<time>), and its put back's own entry */
function putBackView(pb) {
  const part = el('div', 'rs-pv-part');
  part.appendChild(el('div', 'rs-part-title', T('j.undone', { when: date(pb.finished) })));
  if ((pb.aside || []).length) {
    part.appendChild(el('div', 'role', T('j.undone_aside')));
    const ul = el('ul', 'rs-pv-list');
    pb.aside.forEach((a) => { const li = el('li'); li.append(copyCode(a.to), ' ← ', String(a.from).replace(/^(db|vm):/, '')); ul.appendChild(li); });
    part.appendChild(ul);
  } else part.appendChild(el('div', 'role', T('j.undone_nothing')));
  const p = el('p', 'role');
  p.appendChild(entryLink(pb.id));
  part.appendChild(p);
  return part;
}

/** The way to another restore's own entry in the journal */
function entryLink(id, key = 'j.undone_entry') {
  const go = el('a', '', T(key));
  go.href = '#/restore';
  go.dataset.own = '1';
  go.onclick = (e) => { e.preventDefault(); openJournal(id); };
  return go;
}

/** «Journal» with one entry unfolded and in view */
function openJournal(id) {
  expanded.add('j:' + id);
  sw.pick('journal', 'route');
  const r = view && sw.body.querySelector(`[data-key="${CSS.escape('j:' + id)}"]`);
  if (r) r.scrollIntoView({ block: 'start', behavior: 'smooth' });     /* reveal */ // the row a link asked for
}

// ------------------------------------------------------------------ desk
// ------------------------------------------------------------------ the drill (drill.js, next to this file)
/** drill.js gets the helpers it shares with this page; it says when it has something new to show */
function drillHelpers() {
  const redraw = () => { if (view && view.notes) sw.render(); };       // the drill's tile, and its section where it stands
  // 2.0.4: what no drill tries - it knows this server's own copies and «main»'s in Kopia, no other target and no partner
  const untried = () => {
    const at = partners().filter((p) => p.kind === 'pair' && (p.units || []).some((u) => u.snaps.length || u.sent)).map((p) => p.name);
    const on = targets().rows.filter((r) => r.own).map((r) => r.name || r.id);
    const what = [at.length ? T('drill.untried_partner', { names: andList([...new Set(at)]) }) : null, on.length ? T('drill.untried_target', { names: andList(on) }) : null].filter(Boolean);
    return what.length ? T('drill.untried', { what: andList(what) }) : '';
  };
  return { T, fmt, date, chip, button, sectionBox, unfoldingRow, fold, listBlock, redraw, untried, tiles: redraw, shown: () => !!view,
    drillSilent: (j) => silentMinutes(state && state.drill_running, j, Date.now() / 1000) };
}
function loadDrill() {
  if (Office.restoreDrill || !SELF) return;
  const s = document.createElement('script');
  s.src = SELF.replace(/desk\.js(\?[^#]*)?$/, 'drill.js$1');
  s.onload = () => {
    if (!Office.restoreDrill) return;
    Office.restoreDrill.init(drillHelpers());
    if (view && sw.active() === 'drill') Office.restoreDrill.refresh();
    else if (view) Office.restoreDrill.settings();
  };
  (document.currentScript && document.currentScript.parentNode || document.body || document.head).appendChild(s);
}
loadDrill();

Office.desk({
  id: ID,
  runs: (s) => !!s.running,       // core.js: an old kept state saying so isn't shown
  /** sub: a section (#/restore/drill — the Team Lead's and Mr. Backupsy's links; the others the search's) — that one open */
  async mount(root, sub) {
    view = root;
    listBars.forEach((b) => b.reset());     // a new visit (or the search's way to a row): the whole lists
    // #/restore/browse?zsnap=<dataset>@<name>[&share=<plain folder of a root dataset>][&guid=<the snapshot's>]: Ms.
    // Snapshotini's «Restore files…» — the page, then the browser on exactly that snapshot
    const asked = /^browse\?/.test(sub || '') ? new URLSearchParams(sub.slice(7)) : null;
    const browse = asked && asked.get('zsnap');
    if (asked) { sub = ''; Office.subroute(''); }
    // #/restore/adopt?disk=<filesystem's uuid>: Mr. Backupsy's «Add target…» found a backup disk of the office's (2.0.4)
    const adopt = /^adopt\?/.test(sub || '') ? new URLSearchParams(sub.slice(6)).get('disk') : null;
    if (adopt !== null) { sub = 'usb'; Office.subroute('usb'); }
    sw.mount(sub);
    render();
    if (sw.active() === 'drill' && Office.restoreDrill) Office.restoreDrill.refresh();
    else if (Office.restoreDrill) Office.restoreDrill.settings();       // the drill tile's frequency
    await load(false);
    pollJob();             // a restore started elsewhere shows at once
    if (browse && view === root) {
      const more = Object.fromEntries(['share', 'guid'].map((k) => [k, asked.get(k)]).filter(([, v]) => v));
      browseDialog({ zsnap: browse, ...more, ask: true }, T('fb.title', { what: more.share || browse }));
    }
    if (adopt && view === root) {
      await lookForDisks();
      const f = targets().found.find((x) => x.fs_uuid === adopt);
      if (view === root && f) (f.mode === 'files' ? filesAdoptDialog : adoptDialog)(f);
    }
  },
  unmount() { view = null; clearTimeout(jobTimer); jobTimer = null; clearTimeout(firstTimer); firstTimer = null; if (Office.restoreDrill) Office.restoreDrill.stop(); },
  poll() { load(false); },
  // every answer carries the agent's info: draw anew only when it comes or goes (the buttons depend on it) — not on
  // each answer, which would fold what is open (earlier nights asked for when a fold opens)
  greetOk,
  agentChanged() {
    const running = !!Office.agent.running;
    if (view && running !== agentWas) render();
    agentWas = running;
  },
  async reception() {
    if (!state) await load(false);
    if (!state) return null;
    const facts = [];
    if (apps().length) facts.push(T('fact.apps', { n: apps().length, when: date(state.run_time) }));
    if (vms().length) facts.push(T('fact.vms', { n: vms().length }));
    if (kopia().enabled) facts.push(T('fact.kopia'));
    return { bubble: bubbleText(), facts };
  },
});

// his places for the search (core.js «places and the search»; places.json beside desk.json lists the same keys): each tile
// opens through its sub-route, the section under it (drill.js has the drill's)
Office.places(ID, [
  ...sw.places(),
  ...[['apps', 'apps'], ['vms', 'vms'], ['shares', 'shares'], ['dbs', 'dbs'], ['kopia', 'kopia'], ['journal', 'journal'], ['move.title', 'move'], ['drill.title', 'drill'], ['flash.title', 'flash']]
    .map(([key, sec]) => ({ kind: 'section', key, route: `#/restore/${sec}` })),
  // the line to the public backup guide under the head: found by «guide», «3-2-1», «ransomware»
  { kind: 'guide', key: 'guide.find', text: 'guide.line', anchor: 'guide' },
  // the USB disks: found by «USB», «target», «recovery sheet»
  { kind: 'section', key: 'tg.title', text: 'tg.sub', route: `#/${ID}/usb` },
  ...['tiles', 'row', 'shares', 'dbs', 'package', 'snapshots', 'kopia', 'commands', 'chips', 'restoring', 'journal', 'drill']
    .map((x) => ({ kind: 'help', key: `help.${x}`, text: `help.${x}_text` })),
]);

// what his state holds for the search (core.js «items»): the apps and VMs with packages, the databases, the partner
// offices' tiles — each opened through its tile's sub-route; the drill's certificate (drill.js hands it in, part
// «drill»): what was proven, per app and VM
Office.placesFrom(ID, (s, part) => {
  const out = [];
  if (part === 'drill') {
    const by = new Map();
    (s.items || []).forEach((it) => {
      if (!it) return;
      const key = ['app', 'vm'].includes(it.of) ? `${it.of}:${it.id}` : it.of === 'share' ? 'share' : 'server';
      if (!by.has(key)) by.set(key, []);
      by.get(key).push(it);
    });
    by.forEach((items, key) => {
      const worst = ['failed', 'warning', 'not_checked', 'asleep'].find((r) => items.some((it) => it.result === r)) || 'ok';
      out.push({ text: key === 'share' ? T('drill.shares') : key === 'server' ? T('drill.server') : items[0].name,
        sub: `${T('drill.title')} · ${T('drill.state.' + worst)}`, route: `#/${ID}/drill`, anchor: 'dr:' + key });
    });
    return out;
  }
  (s.apps || []).forEach((a) => out.push({ text: a.name, sub: T('tile.apps'), route: `#/${ID}/apps`, anchor: 'app:' + a.id }));
  (s.vms || []).forEach((v) => out.push({ text: v.name, sub: T('tile.vms'), route: `#/${ID}/vms`, anchor: 'vm:' + v.id }));
  (s.shares_back || []).forEach((x) => out.push({ text: x.name, sub: T('tile.shares'), route: `#/${ID}/shares`, anchor: 'share:' + x.name }));
  dbGroups(s.apps || []).forEach((g) => g.items.forEach((x) => out.push({ text: `${dbName(x)} · ${g.app.name}`, sub: T('tile.dbs'),
    route: `#/${ID}/dbs`, anchor: x.key })));
  (s.partners || []).forEach((p) => out.push({ text: T('tile.partner', { name: p.name }), route: `#/${ID}/partner:${p.id}`, anchor: `tile.partner:${p.id}` }));
  const tg = s.targets && typeof s.targets === 'object' ? s.targets : {};
  (Array.isArray(tg.rows) ? tg.rows : []).forEach((x) => { if (x && x.key) out.push({ text: x.name || x.id || x.key, sub: T('tg.title'), route: `#/${ID}/usb`, anchor: 'tg:' + x.key }); });
  (Array.isArray(tg.found) ? tg.found : []).forEach((f) => { if (f && f.fs_uuid) out.push({ text: f.label || f.fs_uuid, sub: T('tg.title'), route: `#/${ID}/usb`, anchor: 'tg:found:' + f.fs_uuid }); });
  return out;
});

// tests/run.php runs the databases tile's logic and the preview's sizes under node
if (globalThis.OFFICE_DESK_TESTS) {
  globalThis.OFFICE_DESK_TESTS.restore = { setState: (s) => { state = s; }, greetOk, shareFromKopia, kopiaFetched, dbGroups, dbName, dbRequest, earlierOf, tileLine, sizesDone, sizesWanted, sizesLost, entriesField,
    noPackagesText, noPackages, bootSnapsPart, placesBack, placesPart, placesFor, netsBlock, againBlock, moveNets, ownBlock, notAtTicket, notAtBlock, oldServers, oldLeft, noAppPart, noAppParts, copiesHold, ticketBlock, appFirst, packageBlock, swapPart, swappable, vmAllFold, putbackHint, kopiaBlock, partnerPart, partnerSection, partnerMoments, newerNote, shareMeta, fetchLead, atPartnerChip, ownerPlaces, setJob: (j) => { job = j; }, appMeta, vmMeta, setLooking: (x) => { looking = x; }, runCardData, runCard, shortStep, liveJob, runCardShort, bubbleText, snapsChip, moveFacts, silentMinutes, drillHelpers, momentLabel, followAsk,
    moveSection, notices, kopiaSection, appDetail, vmDetail, shareDetail, previewView, stepText, foundText, targetsSection, filesStatesDialog };
}
})();
