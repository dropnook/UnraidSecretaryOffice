/* Ms. Snapshotini — keeps track of every snapshot on the server: ZFS, btrfs and
   VMs. Create, delete (with a space estimate), rename, hold, unmount.
   The agent part lives in agent/desks/snapshot.php. */
(() => {
'use strict';

const ID = 'snapshot';
const T = Office.scope(ID);
const { el, fmt } = Office;
const NAME_RULE = /^[A-Za-z0-9][A-Za-z0-9_.:+-]{0,79}$/;
const ROWS_AT_ONCE = 400;          // bigger groups are only drawn when opened
const OUR_HOLDS = ['unraid-secretary-office', 'snapshots-webseite'];
const FS_ORDER = { zfs: 0, btrfs: 1, vm: 2 };

let state = null;                  // last scan from the agent
let snaps = [];
let index = new Map();
let firstOfDs = new Set();        // ids: the oldest snapshot of each ZFS dataset (setState())
let selection = new Set();
let fresh = new Set();             // highlighted for a moment
let grouping = Office.store('snapshot.grouping') || 'dataset';
let folded = Office.storeJson('snapshot.folded') || {};
let busy = false;
let reading = false;               // a tour reading the sleeping ones too is on its way: the disk card's button waves
let estimateNo = 0;
let estimateTimer = null;
let groupRefs = [];
let view = null;                   // DOM of the mounted desk
const BULK_MAX = 1000;             // several of hers at once: the agent's SNAPSHOT_BULK_MAX
const BULK_LOOK_MS = 2000;         // … its status asked this often while it is at work
let bulkTimer = null;
const NOTE_MAX = 200;              // characters of a note: the agent's SNAPSHOT_NOTE_LEN
let opened = new Set();            // rows unfolded: snapshot ids
let marked = new Map();            // a group's strip, a lane of the time axis: its key → the snapshot whose mark was clicked
let focusWas = null;               // where the keyboard was in her list when an action began
let comeBack = null;               // a panel to open again: she is shown next after a way to the Team Lead (remember())
let drafts = new Map();            // notes typed and not saved yet: snapshot id → text (a redraw keeps them)

// ------------------------------------------------------------------ loading
/** Her state: as kept at once, a new look following on her page (core.js Office.loadState()); refresh waits for a new look */
async function load(refresh) {
  return Office.loadState(ID, { fresh: refresh }, (j) => { if (j.ok) setState(j.state); });
}

/*
 * Selecting means deleting: what she does to a snapshot or a schedule starts from a fresh look (Office.freshState(),
 * never a stale list) — the snapshot or plan as it is now, null when it is gone (her list shows that already).
 */
async function freshSnap(s) {
  if (!(await Office.freshState(ID))) return null;
  const now = index.get(s.id) || null;
  if (!now || !isOther(now, s)) return now;
  failed({ error: { key: 'snapshot_other', params: { name: `${s.ds}@${s.name}` } } });
  return null;
}
/** Which one it is beyond its name, which another can have by now (a script's `@latest`): its guid, a btrfs one's time — '': not known */
function who(s) { return s.fs === 'zfs' ? s.guid || '' : s.fs === 'btrfs' && !s.detected && s.t ? String(s.t) : ''; }
function isOther(a, b) { return !!who(a) && !!who(b) && who(a) !== who(b); }
/** … said with every action: what the page showed under each id, the agent refuses another one */
function seen(list) { return Object.fromEntries(list.filter(who).map((s) => [s.id, who(s)])); }
async function freshPlan(p) {
  if (!(await Office.freshState(ID))) return null;
  return p ? (state?.plans?.plans || []).find((x) => x.id === p.id) || null : undefined;
}

function setState(s) {
  state = s;
  const was = index;
  snaps = s ? [...(s.zfs?.snapshots || []), ...(s.btrfs?.snapshots || []), ...(s.vm?.snapshots || [])] : [];
  index = new Map(snaps.map((x) => [x.id, x]));
  // the oldest snapshot of each dataset, among ALL of them (whoever made them, whatever the list shows now): ZFS's
  // `written` of one with none before it is everything in it — not «new back then»
  const oldest = new Map();
  for (const x of (s && s.zfs?.snapshots) || []) {
    if (typeof x.ds !== 'string') continue;
    const o = oldest.get(x.ds);
    if (!o || (x.t || 0) < (o.t || 0)) oldest.set(x.ds, x);
  }
  firstOfDs = new Set([...oldest.values()].map((x) => x.id));
  for (const id of [...selection]) {
    const x = index.get(id);
    if (!x || !bulkable(x) || isOther(x, was.get(id) || x)) selection.delete(id);
  }
  if (s) {                           // a panel goes with its snapshot — also when another one has its name now
    const gone = (id) => !index.has(id) || isOther(index.get(id), was.get(id) || index.get(id));
    for (const id of [...opened]) if (gone(id)) opened.delete(id);
    for (const [key, id] of [...marked]) if (gone(id)) marked.delete(key);
    for (const id of [...drafts.keys()]) if (gone(id)) drafts.delete(id);
  }
  pickPending();                     // a kept pool: its tile on once its state is there
  const kept = Office.store('snapshot.pool');
  if (s && kept && !filterPools().has(kept)) Office.store('snapshot.pool', null);      // the pool went: forgotten
  if (view) render();
  reopen();
  bulkWatch();                       // a deletion of several at work: its line follows it
}

/** New in a snapshot since the one before it in its dataset (ZFS's `written`) — null: not known, or there is none before it */
function newThen(s) { return typeof s.written === 'number' && !firstOfDs.has(s.id) ? s.written : null; }

function filterPools() {
  const r = new Set();
  for (const p of state?.zfs?.pools || []) r.add(p.name);
  for (const d of state?.btrfs?.devices || []) r.add(d.name);
  if (state?.vm?.available) r.add('VMs');
  return r;
}

/** The ZFS pools that sleep: never asked, shown as she last saw them (the state marks them) */
function poolsAsleep() { return (state?.zfs?.pools || []).filter((p) => p.asleep); }
function poolOf(name) { return (state?.zfs?.pools || []).find((p) => p.name === name) || null; }

/** What sleeps right now — the btrfs disks and the ZFS pools — by name: «wake» reads them on purpose */
function sleepingParts() {
  return [...(state?.btrfs?.devices || []).filter((d) => d.asleep).map((d) => d.name), ...poolsAsleep().map((p) => p.name)];
}

/** How a sleeping pool's snapshots are to be read: as she last saw them, from when */
function asleepTitle(s) {
  const p = poolOf(s.pool);
  return p && p.looked ? T('pool_asleep_chip_title', { pool: s.pool, when: fmt.date(p.looked, true) }) : T('pool_asleep_never', { pool: s.pool });
}

// ------------------------------------------------------------------ understanding snapshots
/**
 * Where a snapshot comes from. The agent says whose it is (`src` = {lane, by, plan} on every snapshot — ONE table,
 * agent/desks/snapshot-lanes.php snapshotSource()): hers by a schedule or made on this page, Mr. Backupsy's, a tool known
 * by its names, or unknown — then the label is the prefix of its name. A state of an older agent has no `src`: read from
 * the names alone, as before (sourceByName(); tests/snaplanes.js compares the two for the known names).
 */
function source(s) {
  const src = s.src;
  if (!src || typeof src.lane !== 'string') return sourceByName(s);
  if (src.lane === 'docker') return { key: 'docker', label: T('source.docker') };
  if (src.lane === 'vm') return { key: 'vm', label: T('source.vm') };
  if (src.lane === 'partner' && s.partner) return { key: 'partner:' + (s.partner.id || ''), label: partnerLabel(s.partner), partner: true };
  if (src.lane === 'backup') return { key: 'backup', label: T('source.backup') };
  if (src.lane === 'hers') {
    const plan = src.by === 'plan' ? (state?.plans?.plans || []).find((x) => x.id === src.plan) || null : null;
    return plan ? { key: 'plan:' + plan.id, label: '⏱ ' + plan.label, plan } : { key: 'manual', label: T('source.manual') };
  }
  return nameSource(s);               // another tool's, or unknown: never «by hand here» — that is only what her record names
}

/** Whose it is: hers | backup | tool | unknown | partner | vm | docker — the agent's word, else (an older agent) by the name */
function laneOf(s) {
  if (s.src && typeof s.src.lane === 'string') return s.src.lane;
  const k = sourceByName(s).key;
  if (k === 'docker' || k === 'vm' || k === 'backup') return k;
  if (k.startsWith('partner:')) return 'partner';
  if (k.startsWith('plan:') || k === 'manual') return 'hers';
  return ['sanoid', 'syncoid', 'zas'].includes(k) ? 'tool' : 'unknown';
}
function mine(s) { return laneOf(s) === 'hers'; }

/** By the name alone — what the page did before the agent said whose a snapshot is */
function sourceByName(s) {
  if (s.docker) return { key: 'docker', label: T('source.docker') };
  if (s.fs === 'vm') return { key: 'vm', label: T('source.vm') };
  // a partner office's copy (received by the door) — its uso-backup-* names are the partner's engine's, not ours
  if (s.partner) return { key: 'partner:' + (s.partner.id || ''), label: partnerLabel(s.partner), partner: true };
  // the engine's first: what matches its names is never a schedule's (her retention leaves it alone too)
  if (fromBackup(s)) return { key: 'backup', label: T('source.backup') };
  const plan = planOf(s);
  if (plan) return { key: 'plan:' + plan.id, label: '⏱ ' + plan.label, plan };
  if (/^(manual|manuell)-/i.test(s.name) || s.name.startsWith(T('default_prefix'))) return { key: 'manual', label: T('source.manual') };
  return nameSource(s);
}

/** A tool known by its names, else the prefix of the name */
function nameSource(s) {
  if (s.name.startsWith('autosnap_')) return { key: 'sanoid', label: 'Sanoid' };
  if (s.name.startsWith('syncoid_')) return { key: 'syncoid', label: 'Syncoid' };
  if (s.name.startsWith('zfs-auto-snap')) return { key: 'zas', label: 'zfs-auto-snapshot' };
  const m = s.name.match(/^([A-Za-z][A-Za-z0-9]*?)[-_.]?\d{4}[-_.]?\d{2}/);
  if (m) return { key: 'p:' + m[1].toLowerCase(), label: m[1].toLowerCase() };
  return { key: 'other', label: T('source.other') };
}

function sourceChip(src) {
  return src.key === 'backup' ? 'chip accent' : src.key === 'manual' ? 'chip warn' : src.plan ? 'chip ok' : src.partner ? 'chip outline' : 'chip';
}

/** «partner's copy (vault)» — or, its pair gone, a leftover; the partners' place itself */
function partnerLabel(p) {
  if (p.place) return T('partner.place');
  const name = p.name || p.id || '?';
  return p.gone ? T('partner.left', { name }) : T('partner.copy', { name });
}
/** A partner's copy, its pair still there: never renamed, held or a target of hers; deleted only one at a time, after its note and tick */
function partnerLocked(x) { return !!(x && x.partner && !x.partner.gone); }
/**
 * The way to Ms. Dustdevil for what an ended partnership left (2.0.0, the owner: deleting it here one at a time was
 * tedious, and he didn't know she puts all of it away at once): her room «What partners left» (#/cleanup/tidy/partners),
 * or — she isn't hired — the Team Lead, who can hire her. Only on a copy of an ended pair: never the partners' place
 * itself, never what already lies in her storeroom (`trash`). Null otherwise. The link never folds a group's head.
 */
function cleanupWay(x) {
  const p = x && x.partner;
  if (!p || !p.gone || p.place || p.trash) return null;
  const hired = !!Office.desks?.get?.('cleanup')?.hired;
  const span = el('span', '', T(hired ? 'partner.left_way' : 'partner.left_way_hire') + ' ');
  const a = el('a', '', T(hired ? 'partner.left_way_link' : 'partner.left_way_hire_link'));
  a.href = hired ? '#/cleanup/tidy/partners' : '#/caretaker';
  a.dataset.act = 'cleanup';
  a.onclick = (e) => e.stopPropagation();
  a.onkeydown = (e) => e.stopPropagation();
  span.appendChild(a);
  return span;
}
/** Does it go (the agent's word `del`): 'ok' one at a time, 'last' the last one of its dataset stays, '' an older agent says nothing — hands off as before */
function partnerDel(s) { return partnerLocked(s) && s.src && typeof s.src.del === 'string' ? s.src.del : ''; }
/** The partners whose next transfer builds on it — one of Mr. Backupsy's the agent marked (`shared`) */
function sharedFor(s) { return !s.partner && s.src && Array.isArray(s.src.shared) ? s.src.shared.filter((n) => typeof n === 'string') : []; }

/**
 * Made by the backup engine: exactly <prefix>YYYYMMDD-HHMM for one of its prefixes (uso-backup-, and the older
 * unraidbackup- while that is its default — the agent's backupSnapPrefixes()), btrfs: YYYYMMDD-HHMM
 */
function fromBackup(s) {
  const name = s.name || '';
  if (s.fs === 'btrfs' && /^\d{8}-\d{4}$/.test(name)) return true;
  if ((s.fs || 'zfs') === 'zfs' && name.startsWith('uso-usb-')) return true;      // 2.0.0: reserved for his USB targets' own snapshots (the agent's snapshotEngineMade())
  const list = state?.backup?.prefixes || (state?.backup?.prefix ? [state.backup.prefix] : []);
  return list.some((p) => p && name.startsWith(p) && /^\d{8}-\d{4}$/.test(name.slice(p.length)));
}

/**
 * The schedule a snapshot belongs to: uso-plan-<plan>-YYYYMMDD-HHMM (up to 1.27: auto-<plan>-…) — never one older than
 * the plan (`born`, the agent's snapPlanOwns(): a deleted plan's of the same name stay ordinary snapshots)
 */
function planOf(s) {
  const m = /^(?:uso-plan|auto)-([a-z0-9][a-z0-9-]*)-(\d{8}-\d{4})$/.exec(s.name || '');
  const p = m ? (state?.plans?.plans || []).find((x) => x.id === m[1]) || null : null;
  return p && typeof p.born_stamp === 'string' && m[2] < p.born_stamp ? null : p;      // the server's clock, as in the name
}

/** Mounts that must go before deleting (zfs handles .zfs/snapshot automounts itself) */
function fixedMounts(s) { return (s.mounts || []).filter((m) => m.kind !== 'auto'); }
function backupRunning() { return !!state?.backup?.running; }
function usedByBackup(s) { return backupRunning() && (s.mounts || []).some((m) => m.backup && m.kind !== 'auto'); }
function ourHold(s) { return (s.holds || []).some((h) => OUR_HOLDS.includes(h)); }

/** One of Mr. Backupsy's that stays: while a backup runs none of his goes, and never his newest where he still backs up (the agent's `newest`) */
function engineStays(s) { return laneOf(s) === 'backup' && (backupRunning() || !!(s.src && s.src.newest)); }

/** One at a time, with its dialog */
function deletable(s) {
  return s.fs !== 'vm' && !s.docker && !(s.holds && s.holds.length) && !(s.clones && s.clones.length) && !usedByBackup(s)
    && (!partnerLocked(s) || (partnerDel(s) === 'ok' && !fixedMounts(s).length)) && !engineStays(s);
}
/** Several at once (the tick boxes): only her own — Mr. Backupsy's and other tools' go one at a time (the agent refuses the rest: bulk_not_mine) */
function bulkable(s) { return deletable(s) && mine(s); }

function whyNot(s) {
  if (s.docker) return T('why.docker');
  if (s.fs === 'vm') return vmWhy(s);
  if (partnerLocked(s)) {
    const name = s.partner.name || s.partner.id || '';
    if (partnerDel(s) === 'last') return T('why.partner_last', { name });
    if (partnerDel(s) !== 'ok') return T('why.partner', { name });
    if (fixedMounts(s).length) return T('why.partner_mounted');
  }
  if (usedByBackup(s)) return T('why.backup');
  if (laneOf(s) === 'backup' && backupRunning()) return T('why.engine_running');
  if (engineStays(s)) return T('why.engine_newest');
  if (s.holds && s.holds.length) return T('why.held');
  if (s.clones && s.clones.length) return T('why.clones', { clones: s.clones.join(', ') });
  return '';
}

function mountText(m) {
  return m.path + (m.kind === 'overlay' ? `  (${T('mount.overlay')})` : m.kind === 'auto' ? `  (${T('mount.auto')})` : '');
}

/** Same run: same name — or same source with the same timestamp
    (the backup script names ZFS snapshots «uso-backup-YYYYMMDD-HHMM» — before «unraidbackup-…» —, btrfs ones just «YYYYMMDD-HHMM»). */
function runOf(s) {
  if (s.docker) return { key: 'docker', title: T('docker_layers') };
  const src = source(s);
  const m = s.name.match(/(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})$/);
  if (m && src.key !== 'other' && src.key !== 'vm') {
    const when = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]).getTime() / 1000;
    return { key: `${src.key}|${m[0]}`, title: `${src.label} · ${fmt.date(when)}` };
  }
  return { key: 'name|' + s.name, title: s.name };
}

function targets() {
  const r = [];
  for (const v of state?.zfs?.volumes || []) if (!partnerLocked(v)) r.push(v);      // a partner's copies are never her targets
  for (const d of state?.btrfs?.devices || []) {
    r.push({ id: 'btrfs:' + d.mount, fs: 'btrfs', pool: d.name, name: d.mount, used: d.size - d.free, asleep: d.asleep, children: 0 });
  }
  return r;
}

function visible() { return snaps.filter((s) => !s.docker); }

function stamp() {
  const d = new Date();
  const z = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}${z(d.getMonth() + 1)}${z(d.getDate())}-${z(d.getHours())}${z(d.getMinutes())}`;
}

// ------------------------------------------------------------------ what she says
function bubbleText() {
  const parts = [];
  if (!state) return [Office.agent.running ? T('bubble.no_scan') : T('bubble.no_data')];
  const real = visible();
  let space = 0;
  for (const p of state.zfs?.pools || []) space += p.snapused || 0;
  for (const s of state.btrfs?.snapshots || []) space += s.used || 0;
  parts.push(T('bubble.count', { n: real.length, size: fmt.size(space) }));
  const cov = coverOn() ? coverCount() : null;
  if (cov) parts.push(T('bubble.covered', { have: cov.n, n: cov.of }) + (cov.far ? ' ' + T((coverShares() || []).map(coverCalm).some((x) => coverFar(x) && !coverNofs(x)) ? 'bubble.covered_far_else' : 'bubble.covered_far', { n: cov.far }) : ''));
  // «Tutto a posto» only when it is: a schedule whose last run failed or went only partly, or schedules without their
  // cron line, are said instead
  const trouble = (state.plans?.plans || []).filter((p) => p.enabled && (p.result === 'failed' || p.result === 'partly'));
  if (runnerOff()) parts.push(T('bubble.runner_off'));
  if (plansPaused()) parts.push(T('cover.paused'));
  if (trouble.length) parts.push(T('bubble.plans_trouble', { n: trouble.length, names: trouble.map((p) => p.label).join(', ') }));
  // … nor while something of a share is open that the owner can change, or a plain folder's ⚠ shows
  const open = (coverOn() && coverShares().some((x) => coverGap(x))) || Object.keys(state.cover?.plain || {}).some((k) => plainOpen(k).length);
  if (!runnerOff() && !plansPaused() && !trouble.length && !open) parts[parts.length - 1] += ' ' + T('bubble.all_well');
  const mounted = real.filter((s) => fixedMounts(s).length).length;
  if (backupRunning()) {
    parts.push(T('bubble.backup', { since: fmt.time(state.backup.since), step: state.backup.step || '…' }));
  }
  if (mounted) parts.push(T('bubble.mounted', { n: mounted }));
  const asleep = (state.btrfs?.devices || []).filter((d) => d.asleep).length;
  if (asleep) parts.push(T('bubble.asleep', { n: asleep }));
  const pools = poolsAsleep();
  if (pools.length) parts.push(T('bubble.pools_asleep', { n: pools.length, names: pools.map((p) => p.name).join(', ') }));
  if (!Office.agent.running) parts.push(T('bubble.offline', { when: fmt.date(state.time) }));
  return parts;
}

// ------------------------------------------------------------------ the desk
Office.desk({
  id: ID,

  /**
   * sub: a tile's (#/snapshot/schedule, #/snapshot/snapshots — the switcher picks it like a click; #/snapshot/plans, the
   * tile's address before 1.78, picks «Schedules» too: the dashboard's links); «datasets» (the
   * search's): her list alone, grouped by dataset, no pool and no source picked — the dataset sought among the groups.
   * Else the kept choice: a pool (snapshot.pool, once her state has its tile) or a section (snapshot.tile).
   */
  mount(root, sub) {
    const kept = sub ? null : Office.store('snapshot.pool');
    coverOnlyEnd();
    if (sub === 'datasets') {
      grouping = 'dataset';
      Office.store('snapshot.grouping', grouping);
    }
    view = build(root);
    sw.mount(sub === 'datasets' ? 'snapshots' : sub === 'plans' ? 'schedule' : sub);
    pendingPool = kept || null;
    if (sub === 'datasets') view.bar.set({ pick: '' });
    pickPending();                    // her state known already (an earlier visit): at once
    comeBack = remembered();
    axis.back = 0;
    axis.many = axis.from = null;
    window.addEventListener('resize', axisFit);
    render();
    reopen();
    bulkWatch();                      // a job at work when she was last seen: followed from here
    load(false);
  },

  unmount() {
    view = null;
    window.removeEventListener('resize', axisFit);
    clearTimeout(bulkTimer);
    bulkTimer = null;
    Office.selbar(null);
  },

  poll() { load(false); },

  agentChanged() { if (view) { buttons(); renderHead(); } },

  menu() {
    const on = Office.agent.running && !busy;
    const asleep = sleepingParts();
    return [
      { text: T('scan'), act: () => scan(false), disabled: !on },
      { text: T('scan_wake', { names: asleep.join(', ') || '–' }), act: () => scan(true), disabled: !on || !asleep.length },
    ];
  },

  async reception() {
    if (!state) await load(false);
    const facts = [];
    if (state) {
      facts.push(T('fact.pools', { pools: T('count.zfs_pools', { n: (state.zfs?.pools || []).length }), disks: T('count.btrfs_disks', { n: (state.btrfs?.devices || []).length }) }));
      const vm = (state.vm?.snapshots || []).length;
      if (vm) facts.push(T('fact.vm', { n: vm }));
      facts.push(Office.t('common.scanned_ago', { when: fmt.relative(state.time) }));
    }
    return { bubble: bubbleText().join(' '), facts };
  },
});

// ------------------------------------------------------------------ building
function build(root) {
  const v = { root };
  const scanBtn = el('button', 'btn plain');
  scanBtn.type = 'button';
  scanBtn.append(el('span', 'spin'), T('scan'));
  scanBtn.title = T('scan_title');
  scanBtn.onclick = () => scan(!!(view && view.wake.checked));
  // wake the sleeping disks for this scan — off unless switched on, never remembered (like Ms. Dustdevil's tour)
  const wakeLabel = el('label', 'switch');
  const wake = el('input');
  wake.type = 'checkbox';
  const wakeText = el('span', '', T('wake'));
  wakeLabel.append(wake, wakeText);
  wakeLabel.title = T('wake_title');
  // switched on: said right under it that it holds for the next tour only (2026-10-17, silent controls: a switch that changed
  // nothing until «Tour» and was off again afterwards, said only in its tip); «Tour» beside it is the one button
  const wakeNote = el('span', 'sp-wake-note', T('wake_once'));
  const wakeBox = el('span', 'sp-wake');
  wakeBox.append(wakeLabel, wakeNote);
  const wakeSync = () => { wakeNote.hidden = !wake.checked || wakeLabel.hidden; };
  wake.onchange = wakeSync;
  const newBtn = el('button', 'btn', T('new'));
  newBtn.type = 'button';
  newBtn.onclick = () => createDialog([]);
  const head = Office.deskHead({ id: ID, icon: Office.desks.get(ID).icon }, { actions: [wakeBox, scanBtn, newBtn] });
  root.appendChild(head.head);
  root.appendChild(Office.pageHelp(ID, [
    [T('help.tiles'), T('help.tiles_text')],
    [T('help.group'), T('help.group_text')],
    [T('help.select'), T('help.select_text')],
    [T('help.name'), T('help.name_text')],
    [T('help.menu'), T('help.menu_text')],
    [el('span', 'chip solid', '🔒 ' + T('held')), T('help.held')],
    [el('span', 'chip outline', '📌 ' + T('mounted')), T('help.mounted')],
    [el('span', 'chip outline', '📌 ' + T('used_by_backup')), T('help.backup')],
    [el('span', 'chip quiet', '💤 ' + T('disk_asleep')), T('help.asleep')],
    [el('span', 'chip quiet', '💤 ' + T('pool_asleep_chip')), T('help.pool_asleep')],
    [el('span', 'chip outline', T('partner.chip')), T('help.partner')],
    [el('span', 'chip warn', T('vm_gone')), T('help.vm_gone')],
    [T('plans'), T('help.plans')],
    [T('cover.tile'), T('help.cover')],
    [T('help.sources'), T('help.sources_text')],
    [T('docker_layers'), T('help.docker')],
    [T('help.scan'), T('help.scan_text')],
  ]));
  Object.assign(v, { scanBtn, newBtn, wakeLabel, wake, wakeText, wakeSync, bubble: head.bubble });

  // the row and the chosen section (the switcher, sw); her two sections are built once and drawn anew in place
  root.appendChild(sw.el);
  v.plans = el('section', 'section');
  v.plans.id = 'sp-plans';

  // the list
  const list = el('section', 'section');
  list.id = 'sp-list';
  v.seg = el('div', 'seg');
  v.seg.setAttribute('role', 'group');
  for (const g of ['dataset', 'run', 'time', 'axis']) {
    const b = el('button', '', T('group.' + g));
    b.type = 'button';
    b.title = T('group.' + g + '_title');
    b.dataset.g = g;
    b.onclick = () => { grouping = g; Office.store('snapshot.grouping', g); renderList(); };
    v.seg.appendChild(b);
  }

  const all = el('label', 'check-all');
  v.allBox = el('input');
  v.allBox.type = 'checkbox';
  v.allLabel = el('span', '', Office.t('common.all'));
  v.all = all;
  all.append(v.allBox, v.allLabel);
  v.allBox.onchange = () => {
    const vis = onPage(filtered()).filter(bulkable);
    const every = vis.length > 0 && vis.every((s) => selection.has(s.id));
    vis.forEach((s) => (every ? selection.delete(s.id) : selection.add(s.id)));
    renderList();
  };
  v.foldBtn = el('button', 'btn plain small', T('fold_all'));
  v.foldBtn.type = 'button';
  v.foldBtn.onclick = foldAll;
  v.dockerSwitch = el('label', 'switch');
  v.dockerBox = el('input');
  v.dockerBox.type = 'checkbox';
  v.dockerBox.checked = Office.store('snapshot.docker') === '1';
  v.dockerText = el('span', '', T('docker_layers'));
  v.dockerSwitch.append(v.dockerBox, v.dockerText);
  v.dockerBox.onchange = () => { Office.store('snapshot.docker', v.dockerBox.checked ? '1' : null); fillSources(); renderList(); sw.row(); };
  // Mr. Backupsy's snapshots and a partner office's copies: hidden unless switched on — here one mostly looks for one's own
  const hideSwitch = (name) => {
    const label = el('label', 'switch');
    const box = el('input');
    box.type = 'checkbox';
    box.checked = Office.store('snapshot.' + name) === '1';
    const text = el('span');
    label.append(box, text);
    box.onchange = () => { Office.store('snapshot.' + name, box.checked ? '1' : null); fillSources(); renderList(); sw.row(); };
    return { label, box, text };
  };
  v.backupShow = hideSwitch('backup');
  v.partnerShow = hideSwitch('partner');
  // the filter bar (core.js Office.filterBar, CLAUDE.md «Tiles»), built with the page once per visit: the words (folded,
  // never kept), the source as its select (kept: snapshot.list.pick), the three switches beside it — a view choice, kept
  // as before; the all-box at its start; the pool tiles' filter in its note line
  v.bar = Office.filterBar({ key: 'snapshot.list', label: T('list.filter_label'), select: { label: T('source.label'), all: T('source.all') },
    extra: [v.foldBtn, v.backupShow.label, v.partnerShow.label, v.dockerSwitch],
    onChange: () => renderList() });
  v.bar.el.insertBefore(all, v.bar.el.firstChild);

  v.bulk = el('div');                // a deletion of several of hers: at work, or how it ended
  v.bulk.hidden = true;
  v.list = el('div');
  v.empty = el('p', 'empty');
  v.vmAway = el('div');              // a deleted VM's entries taken out of Unraid's list, in the storeroom (issue #3)
  const box = el('div', 'box');
  box.append(v.list, v.empty);
  list.append(v.bulk, v.bar.el, v.vmAway, box);              // its head comes with its first drawing by the switcher
  v.listSection = list;
  return v;
}

function render() {
  if (!view) return;
  renderHead();
  dockerSwitch();
  hideSwitches();
  fillSources();
  renderVmAway();
  drawTiles();                        // the row and the chosen section (the list, the schedules — drawn in place)
  buttons();
}

function renderHead() {
  const sleeping = sleepingParts();
  view.wakeText.textContent = sleeping.length ? T('wake_n', { names: sleeping.join(', ') }) : T('wake');
  view.wakeLabel.hidden = !sleeping.length && !view.wake.checked;
  view.wakeSync();
  view.bubble.innerHTML = '';
  view.bubble.append(Office.withGreeting(ID, bubbleText().join(' ')));
}

function buttons() {
  if (!view) return;
  const off = !Office.agent.running || busy;
  view.scanBtn.disabled = off;
  view.wakeSync();
  view.newBtn.disabled = off || !state;
  view.list?.querySelectorAll?.('.sp-panel button[data-act]:not([data-act="close"])').forEach((b) => { b.disabled = off; });
}

// ------------------------------------------------------------------ the tiles (tiles v2)
/*
 * Her row (tiles v2, CLAUDE.md «Tiles»): a tile is a section. A card per pool, «Array» with every array disk (a row
 * each in one card, btrfs and ZFS alike — like Unraid's Main page), the VMs — each a filter tile: «Snapshots» with only its snapshots (the note line names it); «Schedules» —
 * their section; «Snapshots» at the end — the list unfiltered. Nothing chosen (her start): the whole page — the list
 * (at its first tile, the first pool), then the schedules. The pool tiles' choice stays kept as snapshot.pool (the one
 * filter the concept keeps: a pool is where one looks); a section tile's as snapshot.tile, as the switcher keeps it.
 */
const POOL = 'pool:';
let diskBoxes = new Map();         // the disk cards being drawn (the array's, a btrfs pool's): disk name → {card, rows}
let pendingPool = null;            // a kept pool waiting for her state (its tile comes with it)
const sw = Office.sections({
  id: ID,                          // kept as snapshot.tile, routes #/snapshot/<tile>
  grid: 'cards sp-tiles',
  default: '',
  tiles: () => [
    ...ownPools().map((p) => ({ id: POOL + p.name, place: `pool:${p.name}`, section: 'list', filters: p.name, tile: (a) => zfsCard(p, a) })),
    ...diskCards().flatMap((g) => [{ id: g.id, section: 'list', tile: () => diskCard(g) },
      ...g.disks.map((x) => ({ id: POOL + x.name, place: `pool:${x.name}`, section: 'list', filters: x.name, tile: (a) => diskRow(x, a) }))]),
    ...(state?.vm?.available ? [{ id: POOL + 'VMs', place: 'pool:VMs', section: 'list', filters: 'VMs', tile: (a) => vmCard(state.vm, a) }] : []),
    // «Covered?»: which shares her schedules take (no schedule, or an older agent's state without `cover`: no tile)
    ...(coverOn() ? [{ id: 'covered', key: 'cover.tile', section: () => coverSection(), tile: (a) => coverCard(a) }] : []),
    Office.scheduleTile(ID, plansSchedule()),             // «Schedules»: the office's schedule tile, her plans as a whole
    { id: 'snapshots', key: 'snapshots', place: 'tile.snapshots', section: 'list', tile: (a) => snapsCard(a) },
  ],
  sections: { list: () => listSection() },
  wants: (sub) => sub === 'covered',          // «Covered?» comes with her state (an older agent's has none)
  onPick(id, how) {
    if (how === 'store') return;               // a new visit: the kept pool comes back with her state (mount())
    pendingPool = null;
    coverOnlyEnd();                            // a tile picked: her whole list again
    Office.store('snapshot.pool', String(id).startsWith(POOL) ? id.slice(POOL.length) : null);
  },
});
/** The ZFS pools with a card of their own: every pool but the array's ZFS disks (their rows are in «Array») */
function ownPools() { return (state?.zfs?.pools || []).filter((p) => p.array !== true); }
/**
 * The disk cards (holders in the row, no tiles themselves): «Array» with every array disk — Unraid's disk1, disk2 …,
 * btrfs ones and ZFS-formatted ones (a one-disk pool each), told by the agent's `array` (disks.ini type="Data", never
 * the name: a pool may be called «disk9») — and a card for each btrfs filesystem outside it (a btrfs pool, an
 * unassigned disk). A disk is in the array or outside, never both. A state from before 1.59 has no flag: its btrfs
 * disks are the array's, its ZFS pools pools. → [{id, title, disks: [{kind: 'btrfs'|'zfs', name, d|p}]}]
 */
function diskCards() {
  const btrfs = state?.btrfs?.devices || [];
  const of = (d) => ({ kind: 'btrfs', name: d.name, d });
  const arr = [...btrfs.filter((d) => d.array !== false).map(of),
    ...(state?.zfs?.pools || []).filter((p) => p.array === true).map((p) => ({ kind: 'zfs', name: p.name, p }))]
    .sort((a, b) => a.name.localeCompare(b.name, 'en', { numeric: true }));
  return [...(arr.length ? [{ id: 'card:array', title: T('array'), disks: arr }] : []),
    ...btrfs.filter((d) => d.array === false).map((d) => ({ id: 'card:btrfs:' + d.name, title: d.name, disks: [of(d)] }))];
}
/** The tile filter: a pool's, a disk's or the VMs' name — null: all */
function poolFilter() {
  const a = sw.active();
  return a.startsWith(POOL) ? a.slice(POOL.length) : null;
}
/** The kept pool once her state is there: its tile on, as a route would (no move); a pool gone: forgotten */
function pickPending() {
  if (!pendingPool || !state) return;
  const name = pendingPool;
  pendingPool = null;
  if (filterPools().has(name)) sw.pick(POOL + name, 'route');
  else Office.store('snapshot.pool', null);
}
/** The row anew (a tile's state changed: busy, a scan) — the focus stays on a disk's row it was on */
function drawTiles() {
  const f = document.activeElement;
  const had = f && view && sw.grid.contains(f) && f.dataset ? f.dataset.tile : null;
  const at = focusAt();              // the list is taken out of the page while the section is put in anew
  sw.render();
  refocus(had);
  focusBack(at);
}
function refocus(tile) {
  if (!tile || !view) return;
  const again = sw.grid.querySelector(`[data-tile="${CSS.escape(tile)}"]`);
  if (again && document.activeElement !== again) again.focus({ preventScroll: true });
}

/**
 * A pool's snapshots by where they come from (decision 3 of the tiles rebuild) — pure, the tests run it under node.
 * list: her snapshots; pool: a ZFS pool of her state ({name, snapused, fs}) — only its snapshots —, or a disk card's
 * {fs: 'btrfs', names} (its disks' snapshots; neither name nor names: the whole list). src: source() (where one comes from). Returns {n (without Docker's), used (the pool's
 * usedbysnapshots — what all of them hold together; null without), sized (ZFS: each snapshot's `used`; btrfs: counts
 * only), lines: [{key, n, bytes}]} — backup, plans, manual, partner, other, docker (last); sources without one left out;
 * bytes the sum of `used` (a lower bound: what several share is in none's `used`), null when not sized and for Docker.
 */
const SPLIT_ORDER = ['backup', 'plans', 'manual', 'partner', 'other', 'docker'];
function poolSplit(list, pool, src = source) {
  const want = Array.isArray(pool.names) ? new Set(pool.names) : pool.name ? new Set([pool.name]) : null;
  const mine = (Array.isArray(list) ? list : []).filter((s) => s && (!want || want.has(s.pool)));
  const sized = pool.fs === 'zfs';
  const by = new Map(SPLIT_ORDER.map((k) => [k, { key: k, n: 0, bytes: 0 }]));
  for (const s of mine) {
    const x = src(s);
    const key = s.docker ? 'docker' : x.key === 'backup' ? 'backup' : x.plan ? 'plans' : x.key === 'manual' ? 'manual' : x.partner ? 'partner' : 'other';
    const e = by.get(key);
    e.n++;
    if (typeof s.used === 'number') e.bytes += s.used;
  }
  const lines = [...by.values()].filter((e) => e.n > 0).map((e) => ({ ...e, bytes: sized && e.key !== 'docker' ? e.bytes : null }));
  return { n: mine.filter((s) => !s.docker).length, used: sized && typeof pool.snapused === 'number' ? pool.snapused : null, sized, lines };
}
/**
 * The split in words: «All: 25 · 692 MB used», then a line per source — the first with a size «≥ 410 MB freed by
 * deleting», the others «≥ 120 MB» (each with the tip why «at least»), btrfs and Docker counts only. → [{text, tip}]
 */
function splitLines(sp) {
  const out = [{ text: sp.used !== null ? T('split.all_used', { n: fmt.number(sp.n), size: fmt.size(sp.used) }) : T('split.all', { n: fmt.number(sp.n) }), tip: '' }];
  let first = true;
  for (const l of sp.lines) {
    const source = T('split.' + l.key);
    if (l.bytes === null || l.bytes <= 0) {
      out.push({ text: T('split.line', { source, n: fmt.number(l.n) }), tip: '' });
      continue;
    }
    out.push({ text: T(first ? 'split.line_free' : 'split.line_size', { source, n: fmt.number(l.n), size: fmt.size(l.bytes) }), tip: T('split.tip') });
    first = false;
  }
  return out;
}
function splitBox(sp) {
  const box = el('div', 'sp-split');
  splitLines(sp).forEach((l, i) => {
    const line = el('div', 'card-line' + (i ? ' sp-split-line' : ''), l.text);
    if (l.tip) line.title = l.tip;
    box.appendChild(line);
  });
  return box;
}


/** A tile built by hand (a pool's card, a disk's row): a real button with the switcher's click and pressed state */
function asTile(node, a) {
  node.type = 'button';
  node.setAttribute('aria-pressed', a.pressed ? 'true' : 'false');
  node.addEventListener('click', a.on);
  return node;
}

function zfsCard(p, a) {
  const card = asTile(Office.place(`pool:${p.name}`, el('button', 'card' + (a.active ? ' active' : '') + (p.count ? '' : ' empty-card') + (p.asleep ? ' asleep' : ''))), a);
  const head = el('div', 'card-head');
  head.append(el('span', 'card-name', p.name), el('span', 'tag', 'ZFS'));
  if (p.asleep) {
    // never asked while it sleeps: what she last saw of it, from when — «Wake sleeping disks» + Tour reads it
    head.append(el('span', 'status quiet', '💤 ' + T('asleep')));
    card.title = p.looked ? T('pool_asleep_title', { pool: p.name, when: fmt.date(p.looked, true) }) : T('pool_asleep_never', { pool: p.name });
  } else {
    head.append(el('span', 'status' + (p.health === 'ONLINE' ? '' : ' bad'), p.health === 'ONLINE' ? T('online') : p.health));
  }
  card.appendChild(head);
  // usable space without parity (dataset view), else the pool view
  const total = p.used !== null ? p.used + p.avail : p.size;
  const used = p.used !== null ? p.used : p.alloc;
  card.appendChild(spaceBar(total, used, p.snapused));
  const figures = el('div', 'card-figures');
  figures.append(el('span', '', T('used_of', { used: fmt.size(used), total: fmt.size(total) })), el('span', '', `${Math.round(used / total * 100)} %`));
  card.appendChild(figures);
  const sp = poolSplit(snaps, { ...p, fs: 'zfs' });
  if (sp.n || sp.lines.length) card.appendChild(splitBox(sp));
  else card.appendChild(el('div', 'card-line', p.asleep && !p.looked ? T('never_read') : T('none')));
  if (p.asleep && p.looked) card.appendChild(el('div', 'card-line quiet', `💤 ${T('as_of', { when: fmt.relative(p.looked) })}`));
  const plain = plainOpen(p.name);      // plain folders no plan of hers holds (none while a plan takes the pool itself)
  if (plain.length) {
    const line = el('div', 'card-line sp-plain-line', '⚠ ' + T('cover.card_plain', { n: plain.length }));
    line.title = T('cover.card_plain_title', { names: plain.join(', '), place: p.name });
    card.appendChild(line);
  }
  return card;
}

function spaceBar(total, used, snapshots) {
  const bar = el('div', 'bar');
  const data = el('i', 'data');
  const s = el('i', 'snaps' + (snapshots ? '' : ' none'));
  const share = (x) => `${Math.max(0, Math.min(100, x / total * 100))}%`;
  data.style.width = share(Math.max(0, used - (snapshots || 0)));
  s.style.width = share(snapshots || 0);
  bar.title = T('bar_title', { data: fmt.size(used - (snapshots || 0)), snaps: fmt.size(snapshots || 0), free: fmt.size(total - used) });
  bar.append(data, s);
  return bar;
}


/** A disk of a disk card as one shape: its sizes, its snapshots, when she last read it */
function diskFacts(x) {
  if (x.kind === 'zfs') {
    const p = x.p;
    const total = p.used !== null && p.used !== undefined ? p.used + p.avail : p.size;
    return { total, used: p.used !== null && p.used !== undefined ? p.used : p.alloc, mount: `/mnt/${p.name}`, asleep: !!p.asleep, error: null,
      n: p.count || 0, read: p.asleep && !p.looked ? null : (p.looked || null), bad: !p.asleep && p.health && p.health !== 'ONLINE' ? p.health : '' };
  }
  const d = x.d;
  return { total: d.size, used: d.size - d.free, mount: d.mount, asleep: !!d.asleep, error: d.error || null,
    n: (state?.btrfs?.snapshots || []).filter((s) => s.ds === d.mount).length, read: d.scanned || null, bad: '' };
}

/**
 * A disk card (no tile itself — a holder in the row): «Array» or a btrfs pool, a row per disk, each a filter tile
 * (each drawn into it by its own tile), the split by source under them, the foot with «Wake & scan»
 */
function diskCard(g) {
  const card = el('div', 'card sp-disks' + (g.disks.length > 3 ? ' wide' : ''));
  const facts = g.disks.map(diskFacts);
  const asleep = g.disks.filter((x, i) => facts[i].asleep);
  const head = el('div', 'card-head');
  head.append(el('span', 'card-name', g.title));
  head.append(el('span', 'status quiet', asleep.length ? T('asleep_count', { n: asleep.length }) : T('all_awake')));
  card.appendChild(head);
  const rows = el('div', 'minirows');
  card.appendChild(rows);
  g.disks.forEach((x) => diskBoxes.set(x.name, { card, rows }));
  // by source: counts only (btrfs knows no size per snapshot) — sized only when every disk is ZFS
  const names = g.disks.map((x) => x.name);
  const mine = snaps.filter((s) => (s.fs === 'btrfs' || s.fs === 'zfs') && names.includes(s.pool));
  const zfsOnly = g.disks.every((x) => x.kind === 'zfs');
  const sp = poolSplit(mine, zfsOnly ? { fs: 'zfs', names, snapused: g.disks.reduce((t, x) => t + (x.p.snapused || 0), 0) } : { fs: 'btrfs', names });
  if (mine.length) card.appendChild(splitBox(sp));
  const foot = el('div', 'card-foot');
  const last = Math.max(0, ...facts.map((f) => f.read || 0));
  foot.append(el('span', '', `${T('count', { n: sp.n })} · ${last ? Office.t('common.scanned_ago', { when: fmt.relative(last) }) : T('never_read')}`));
  if (asleep.length) {
    // the wave before its label while such a tour runs (drawn anew meanwhile), as the head's «Tour» button does
    const w = el('button', 'btn plain small' + (reading ? ' running' : ''));
    w.append(el('span', 'spin'), T('wake_scan'));
    w.type = 'button';
    w.disabled = !Office.agent.running || busy;
    w.title = T('wake_scan_title', { disks: asleep.map((x) => x.name).join(', ') });
    w.onclick = () => scan(true);
    foot.appendChild(w);
  }
  card.appendChild(foot);
  return card;
}

/**
 * A disk's row in its card (btrfs or ZFS, its tag on the row) — a filter tile of the switcher drawn into that card (the
 * switcher draws nothing for it: null), so it carries what the switcher would set: the click, pressed, data-tile,
 * data-filters, the glow and its mark; the card itself is no tile (no aria-pressed)
 */
function diskRow(x, a) {
  const box = diskBoxes.get(x.name);
  if (!box) return null;
  const { card, rows } = box;
  card.removeAttribute('aria-pressed');
  card.removeAttribute('aria-controls');
  const f = diskFacts(x);
  const row = asTile(Office.place(`pool:${x.name}`, el('button', 'minirow' + (f.asleep ? ' asleep' : '') + (a.active ? ' active' : ''))), a);
  row.addEventListener('click', () => refocus(POOL + x.name));        // drawn anew: the focus back on it
  row.dataset.tile = POOL + x.name;
  row.dataset.shows = 'list';
  row.dataset.filters = a.filters;
  row.setAttribute('aria-controls', a.controls);
  const bar = el('div', 'bar thin');
  const i = el('i', 'data');
  i.style.width = `${f.total ? Math.max(0, Math.min(100, f.used / f.total * 100)) : 0}%`;
  bar.appendChild(i);
  let info = f.read ? T('count', { n: f.n }) : T('never_read');
  if (f.asleep) info = '💤 ' + info;
  if (f.bad) info = '⚠ ' + f.bad;
  if (f.error) info = '⚠ ' + T('error');
  const plain = x.kind === 'zfs' ? plainOpen(x.name) : [];      // a ZFS array disk: its plain folders no plan holds
  if (plain.length && !f.bad && !f.error) info = '⚠ ' + info;
  row.title = [
    plain.length ? T('cover.card_plain_title', { names: plain.join(', '), place: x.name }) : '',
    T('disk_used', { mount: f.mount, used: fmt.size(f.used), total: fmt.size(f.total) }),
    f.read ? T('last_read', { when: fmt.date(f.read) }) : T('never_searched'),
    f.asleep ? T('asleep_hint') : '',
    f.error ? Office.errorText(f.error, ID) : '',
  ].filter(Boolean).join('\n');
  row.append(el('span', 'minirow-name', x.name), el('span', 'tag', x.kind === 'zfs' ? 'ZFS' : 'btrfs'), bar, el('span', 'minirow-info', info));
  if (a.active) {
    row.classList.add('tile-on');
    const m = el('span', 'tile-mark', a.mark);
    m.setAttribute('aria-hidden', 'true');
    row.appendChild(m);
  }
  rows.appendChild(row);
  return null;
}

function vmCard(part, a) {
  const card = asTile(Office.place('pool:VMs', el('button', 'card' + (a.active ? ' active' : '') + (part.snapshots.length ? '' : ' empty-card'))), a);
  const head = el('div', 'card-head');
  head.append(el('span', 'card-name', 'VMs'), el('span', 'tag', 'libvirt'));
  head.append(el('span', 'status quiet', T('vm_count', { n: part.domains.length })));
  card.appendChild(head);
  const perVm = new Map(part.domains.map((d) => [d, 0]));
  part.snapshots.forEach((s) => perVm.set(s.ds, (perVm.get(s.ds) || 0) + 1));
  const figures = el('div', 'card-figures');
  figures.append(el('span', '', [...perVm].map(([d, n]) => (n ? `${d} (${n})` : d)
    + (part.domains.includes(d) ? '' : ` – ${T('vm_gone_short')}`)).join(' · ') || T('no_vms')));
  card.appendChild(figures);
  const line = el('div', 'card-line');
  if (part.snapshots.length) line.append(el('b', '', T('count', { n: part.snapshots.length })), ` · ${T('managed_in_unraid')}`);
  else line.append(T('no_vm_snapshots'));
  card.appendChild(line);
  return card;
}

/** Enabled schedules without their runner (the cron line): nothing of them runs, so no «next run» */
function runnerOff() {
  const r = state?.plans?.runner || {};
  return (state?.plans?.plans || []).some((p) => p.enabled) && !(r.script && r.enabled);
}

/**
 * «Schedules» on the office's schedule tile (Office.scheduleTile): her plans as a whole — the next one due, the newest
 * run and how it ended, how many are active; none yet, all paused or their runner (the cron line) gone: said instead of
 * a next run (nothing runs them — T20). A plan whose last run failed or went partly: the warn label. Its section: «Schedules»
 */
function plansSchedule() {
  const plans = state?.plans?.plans || [];
  const on = plans.filter((p) => p.enabled);
  const off = runnerOff();
  const nexts = off ? [] : on.map((p) => p.next).filter((n) => typeof n === 'number' && n > 0);
  const ran = plans.filter((p) => Number(p.last_run) > 0).sort((x, y) => y.last_run - x.last_run)[0] || null;
  const bad = on.find((p) => p.result === 'failed' || p.result === 'partly');
  const how = (r) => (r === 'failed' || r === 'partly' || r === 'skipped' ? r : r === 'gone' ? 'skipped' : 'ok');
  return {
    key: 'plans', card: true, section: () => plansSection(),
    schedule: { enabled: on.length > 0 && !off, custom: on.length === 1 ? on[0].cron : '', next: nexts.length ? Math.min(...nexts) : null },
    value: !plans.length ? T('plans_tile.none') : !on.length ? T('plans_tile.paused', { n: plans.length }) : off ? T('plans_tile.runner_off') : '',
    last: ran ? { at: ran.last_run, how: how(ran.result) } : null,
    sub: on.length && !off ? [T('plans_tile.on', { n: on.length })] : [],
    alert: off || !!bad,
    chip: bad ? Office.t(`office.schedule.how.${bad.result}`) : null,
  };
}

/** What her snapshots take: the ZFS pools' usedbysnapshots and the btrfs snapshots' own sizes (the bubble says it too) */
function snapSpace() {
  let space = 0;
  for (const p of state?.zfs?.pools || []) space += p.snapused || 0;
  for (const s of state?.btrfs?.snapshots || []) space += s.used || 0;
  return space;
}
/**
 * «Snapshots» at the end of the row: how many (without Docker's layers) and what they take, what the switches hide
 * («hidden: 49 of Mr. Backupsy's, 8 partner copies»); its section: the list, unfiltered
 */
function snapsCard(a) {
  const lines = [];
  if (state) {
    lines.push(`${T('count', { n: visible().length })} · ${fmt.size(snapSpace())}`);
    const hid = hiddenCounts(visible());
    const what = [hid.backup ? T('count.hidden_backup', { n: hid.backup }) : '', hid.partner ? T('count.hidden_partner', { n: hid.partner }) : ''].filter(Boolean);
    if (what.length) lines.push(T('snaps_tile.hidden', { what: what.join(', ') }));
  } else lines.push('…');
  return Office.tile({ name: T('snapshots'), icon: '📸', lines, ...a });
}

/** «Schedules» as a section (her tile, and on the whole page) */
function plansSection() {
  renderPlans();
  return view.plans;
}
/** «Snapshots»: her list — filtered to the pool of a pool tile, all of it under «Snapshots» and on the whole page */
function listSection() {
  if (!view.listHead) {
    view.listHead = Office.sectionHead(T('snapshots'), T('snapshots_sub'), view.seg, { place: 'snapshots' });
    view.listSection.prepend(view.listHead);
  }
  renderList();
  return view.listSection;
}

// ------------------------------------------------------------------ «Am I covered?» (agent/desks/snapshot-cover.php)
/*
 * state.cover: per share whether her schedules take it, per place its folder lies on — and the shares that are a
 * plain folder on ZFS. All of it from her state: nothing is asked while the page draws. An older agent's state has
 * no `cover`: no tile, no lines.
 */
function coverShares() { const c = state?.cover; return c && Array.isArray(c.shares) ? c.shares : null; }
/** She has a schedule at all: without one every share is in none — nothing to say, no tile, no line (nostromo: 23 times the same) */
function coverOn() { return !!coverShares() && (state?.plans?.plans || []).length > 0; }
function coverCount() {
  const c = state?.cover;
  return coverShares() && Number.isInteger(c.n) && Number.isInteger(c.of) && c.of > 0 ? { n: c.n, of: c.of, far: Number.isInteger(c.far) ? c.far : 0 } : null;
}
/** What of a share the owner can still change: part | wait | look, or null — an older agent's state says it by «part» alone */
function coverGap(s) { return s.gap !== undefined ? s.gap : s.state === 'part' ? 'part' : null; }
/** Held as far as it goes: nothing left the owner can change */
function coverFar(s) { return s.state === 'part' && coverGap(s) === null; }
/** … and really all of the rest lies on disks without snapshots (not in subvolumes, not somewhere she doesn't know of) */
function coverNofs(s) { return coverFar(s) && ![...(s.unseen || []), ...(s.since || [])].length && (s.places || []).every((e) => e.state === 'yes' || e.state === 'nofs'); }
/**
 * A share as it counts for what she says and for the tile: without `since` (a sleeping disk was written to after her
 * look) — that comes with every night of the mover, and nothing there may change by it. Its own row says it.
 */
function coverCalm(s) {
  if (!(s.since || []).length) return s;
  const places = s.places || [], calm = { ...s, since: [] };
  if (!(s.unseen || []).length) calm.state = !places.length ? 'none' : places.every((e) => e.state === 'yes') ? 'yes' : s.state;
  return calm;
}
/** She has schedules, and every one of them is paused */
function plansPaused() { const l = state?.plans?.plans || []; return l.length > 0 && l.every((p) => !p.enabled); }
/** A place's plain folders that no plan of hers holds — empty while a plan takes the place's root dataset, or while she has none */
function plainOpen(place) {
  const list = coverOn() ? state?.cover?.plain?.[place] : null;
  return Array.isArray(list) ? list.filter((x) => typeof x === 'string') : [];
}
/** Every share that is a plain folder on this ZFS place, held or not (the picker's greyed rows) */
function plainOn(place) {
  return (coverShares() || []).filter((s) => (s.places || []).some((e) => e.place === place && e.kind === 'folder')).map((s) => s.name);
}
function planNames(ids) {
  const all = state?.plans?.plans || [];
  return (ids || []).map((id) => T('cover.plan', { name: (all.find((p) => p.id === id) || {}).label || id })).join(', ');
}
const COVER_MARK = { yes: '✓', part: '◐', no: '✗', nofs: '✗', none: '✗', unknown: '?' };
const coverState = (s) => (Object.hasOwn(COVER_MARK, s.state) ? s.state : 'unknown');
const coverPlace = (name) => state?.cover?.places?.[name] || {};
const coverMark = (s) => (coverState(s) === 'unknown' && [...(s.unseen || []), ...(s.since || [])].some((x) => coverPlace(x).asleep) ? '💤' : COVER_MARK[coverState(s)]);
const coverCls = (s) => (s.state === 'yes' ? 'sp-cover-yes' : coverGap(s) ? 'sp-cover-part' : 'sp-cover-no');
const coverTitle = (s) => T('cover.state.' + (coverFar(s) ? (coverNofs(s) ? 'far' : 'far_else') : s.state === 'part' && coverGap(s) === 'wait' ? 'wait' : coverState(s)));
/** A list of names as far as it fits a line; n: how many there are in all */
const coverNames = (list, n, max = 20) => (list || []).slice(0, max).join(', ') + ((n ?? list.length) > Math.min(max, (list || []).length) ? ' …' : '');

/** One place of a share in words; multi: the share lies on several places — each named */
function coverPlaceText(e, multi, share) {
  const place = e.fs && e.fs !== 'zfs' ? `${e.place} (${e.fs})` : e.place;
  if (e.state === 'away' && !e.unmounted) return T('cover.away', { place: e.place });
  const by = planNames(e.plans);
  const held = e.state === 'yes' || e.state === 'wait';        // wait: in a plan, no snapshot of it yet (said after it)
  let what;
  if (e.unmounted) what = T('cover.unmounted', { name: e.unmounted });
  else if (e.whole_sub) what = T('cover.sub_self', { share, place: e.place });
  else if (e.kind === 'dataset') {
    if (e.only) what = T('cover.only_inside', { n: e.only, plans: by });
    else if (e.without_n) what = `${by} ${T('cover.without', { n: e.without_n, names: coverNames(e.without, e.without_n) })}`;
    else if (held || e.waits_n) what = by + (e.inside ? ' ' + T('cover.with_inside', { n: e.inside }) : '');
    else what = T('cover.no');
    if (e.waits_n) what += ' · ' + T('cover.waits', { names: coverNames(e.waits, e.waits_n) });
  } else if (e.kind === 'folder') what = held ? T('cover.root', { plans: by, place: e.place }) : T('cover.plain');
  else if (e.state === 'nofs') what = T('cover.nofs');
  else if (e.subs_n) what = `${by} ${T('cover.subs', { n: e.subs_n, names: coverNames(e.subs, e.subs_n) })}`;
  else what = e.plans && e.plans.length ? by + (e.subs_unread && e.state === 'part' ? ' · ' + T('cover.subs_unread') : '') : T('cover.no');
  if (e.plans && e.plans.length && !e.whole_sub) what += ' · ' + (e.newest ? T('cover.newest', { when: fmt.relative(e.newest) }) : T('cover.newest_none'));
  if (e.asleep) return '💤 ' + T('cover.asleep', { place, when: e.looked ? fmt.date(e.looked, true) : '–', what });
  return multi || e.kind === 'folder' || e.unmounted || e.state === 'nofs' ? T('cover.at', { place, what }) : what;
}

/** Why a share can't be ✓ yet: the places she never looked at for it, those written to since her look — asleep, or not mounted now */
function coverUnseenText(s) {
  const away = [...(s.unseen || []), ...(s.since || [])].filter((x) => coverPlace(x).away);
  const asleep = (s.unseen || []).filter((x) => !coverPlace(x).away);
  const since = (s.since || []).filter((x) => !coverPlace(x).away);
  return [...(asleep.length ? [T('cover.unseen', { n: asleep.length, places: coverNames(asleep, asleep.length, 5) })] : []),
    ...(since.length ? [T('cover.since', { n: since.length, place: since[0] })] : []),
    ...(away.length ? [T('cover.away', { place: coverNames(away, away.length, 5) })] : [])];
}

/** A share's line: each place, then what she doesn't know */
function coverText(s) {
  const places = s.places || [];
  const unseen = coverUnseenText(s);
  if (!places.length) return unseen.length ? unseen.join(' · ') : T(coverState(s) === 'unknown' ? 'cover.unknown' : 'cover.nowhere');
  const none = places.every((e) => e.state === 'no' && !e.whole_sub);      // (a plain folder nobody holds says so itself)
  if (none && s.state === 'no') return T('cover.no');      // the owner's choice: where else it may lie changes nothing
  return [...(none ? [T('cover.no')] : places.map((e) => coverPlaceText(e, places.length > 1 || unseen.length > 0, s.name))), ...unseen].join(' · ');
}

/** «Covered?» in her row: how many shares her schedules take, and the first they take only partly (not those where nothing is left to change, nor those in none: the owner's choice) */
function coverCard(a) {
  const c = coverCount();
  const lines = [c ? T('cover.tile_n', { have: c.n, n: c.of }) : T('cover.none')];
  if (c && c.far) lines.push(T('cover.tile_far', { n: c.far }));
  const open = (coverShares() || []).map(coverCalm).filter((s) => !['yes', 'no', 'nofs'].includes(s.state) && !(['part', 'unknown'].includes(s.state) && coverGap(s) === null));
  if (open.length) lines.push(open.slice(0, 3).map((s) => `${coverMark(s)} ${s.name}`).join(' · ') + (open.length > 3 ? ' …' : ''));
  return Office.tile({ name: T('cover.tile'), icon: '☂', lines, ...a });
}

function coverRow(s) {
  const row = Office.place(`share:${s.name}`, el('div', 'row nocheck sp-cover'));
  const main = el('div', 'row-main');
  const name = el('div', 'row-name text');
  const mark = el('span', 'sp-cover-mark ' + coverCls(s), coverMark(s));
  mark.title = coverTitle(s);
  name.append(mark, ' ' + s.name);
  main.appendChild(name);
  const places = s.places || [];
  main.appendChild(el('div', 'row-meta sp-cover-text', coverText(s)));
  row.appendChild(main);
  const acts = el('div', 'sp-cover-acts');
  const btn = (key, act) => {
    const b = el('button', 'btn plain small', T(key));
    b.type = 'button';
    b.onclick = act;
    acts.appendChild(b);
    return b;
  };
  const plain = places.find((e) => e.state === 'plain');
  if (plain) btn('cover.btn.how', () => coverHow(s, plain));
  if (coverHolders(s).length) btn('cover.btn.view', () => coverView(s));
  if (places.some((e) => (e.state === 'no' && !e.whole_sub) || e.without_n || e.only)) btn('cover.btn.plan', () => planDialog(null, coverPlanPre(s))).disabled = !Office.agent.running;
  row.appendChild(acts);
  return row;
}

/** What really holds the share, of what her schedules' snapshots are there: [{ds, inside}] — its dataset with those inside, the whole pool, the whole disk */
function coverHolders(s) {
  return (s.places || []).filter((e) => e.newest && e.ds).map((e) => ({ ds: e.ds, inside: e.kind === 'dataset' }));
}
let coverOnly = null;              // «View» of a share: {name, list: coverHolders()} — her list shows these alone, until the chip goes
const coverFits = (s) => !coverOnly || coverOnly.list.some((h) => s.ds === h.ds || (h.inside && String(s.ds).startsWith(h.ds + '/')));

function coverOnlyEnd() {
  if (!coverOnly) return;
  coverOnly = null;
  grouping = Office.store('snapshot.grouping') || 'dataset';
}

/** The share's snapshots: her list by dataset, only what holds the share (the kept grouping stays what it was) */
function coverView(s) {
  view.bar.set({ text: '', pick: '' });
  sw.pick('snapshots', 'click');             // (ends an earlier one)
  coverOnly = { name: s.name, list: coverHolders(s) };
  grouping = 'dataset';
  renderList();
}

/** A new schedule for a share: its dataset on each ZFS place and each btrfs disk it lies on, preselected */
function coverPlanPre(s) {
  const mounts = new Map((state?.btrfs?.devices || []).map((d) => [d.name, d.mount]));
  const ids = (s.places || []).map((e) => (e.kind === 'dataset' ? `zfs:${e.ds || `${e.place}/${s.name}`}` : e.fs === 'btrfs' && mounts.has(e.place) ? `btrfs:${mounts.get(e.place)}` : null));
  return { label: s.name.slice(0, 40), targets: ids.filter(Boolean), share: s.name };
}

/**
 * A plain folder: what it means for her snapshots, and what helps — [{kind: p | callout | li, key}]. Unraid's mover makes it a
 * dataset where that works (`way`, agent/desks/snapshot-cover.php snapshotCoverWay()); else the
 * whole place in a schedule. What to know comes before the first step.
 */
function coverHowParts(s, e) {
  const way = e.way || 'mover';
  if (way !== 'mover' && way !== 'once') return [['p', 'no_' + way], ['p', 'whole']];
  const onArray = !!coverPlace(e.place).array;
  const twice = !onArray && snaps.some((x) => x.ds === (e.ds || e.place) && !x.docker);       // its snapshots keep the old copy
  const loose = onArray && Object.values(state?.cover?.places || {}).some((p) => p.array && !['zfs', 'btrfs'].includes(p.fs));   // … Unraid picks the disk
  return [['p', 'what'], ['p', 'fix'], ['callout', onArray ? 'room_array' : 'room_pool'], ...(twice ? [['callout', 'twice']] : []),
    ['li', 's1'], ['li', onArray ? 's2_array' : 's2_pool'], ...(loose ? [['li', 's3_disks']] : []), ['li', onArray ? 's3_array' : way === 'once' ? 's3_once' : 's3_pool'], ['li', 's4'],
    ...(!onArray && Object.values(state?.cover?.places || {}).some((p) => p.array && p.fs === 'zfs') ? [['p', 'left']] : [])];
}

function coverHow(s, e) {
  const zfs = Object.entries(state?.cover?.places || {}).filter(([, d]) => d.array && d.fs === 'zfs').map(([name]) => name);
  const p = { share: s.name, place: e.place, disks: zfs.join(', ') };
  const box = el('div', 'sp-how');
  let ol = null;
  for (const [kind, key] of coverHowParts(s, e)) {
    const n = el(kind === 'li' ? 'li' : 'p', kind === 'callout' ? 'callout' : '', T('cover.how.' + key, p));
    if (kind !== 'li') { box.appendChild(n); continue; }
    if (!ol) box.appendChild(ol = el('ol'));
    ol.appendChild(n);
  }
  Office.dialog({ title: T('cover.how.title', p), body: box, wide: true, buttons: [{ text: Office.t('common.close') }] });
}

/** Her schedules' last runs that left something out, each with its reason (her plans' states) */
function coverGaps() {
  const out = [];
  for (const p of state?.plans?.plans || []) {
    if (!p.enabled || !p.last_run) continue;
    const q = { plan: T('cover.plan', { name: p.label }), when: fmt.date(p.last_run, true) };
    const skipped = (p.skipped || []).map((t) => String(t).replace(/^(zfs|btrfs):/, ''));
    const places = [...new Set(skipped.map((t) => (t.startsWith('/') ? t.split('/').pop() : t.split('/')[0])))];
    if (skipped.length) out.push(T('cover.gap.asleep', { ...q, targets: skipped.join(', '), places: places.join(', '), n: places.length }));
    if (p.result === 'failed' || p.result === 'partly') out.push(T('cover.gap.' + p.result, q));
  }
  return out;
}

const COVER_FOLD = 3;              // so many shares in no schedule stand as rows; more are folded
const folds = new Map();
/** A <details> the owner opened or closed stays so while the page is drawn anew — for this page's life */
function keepFold(det, key, open) {
  det.open = folds.has(key) ? folds.get(key) : open;
  let shown = det.open;
  det.addEventListener('toggle', () => {
    if (det.open === shown) return;          // the page setting it
    shown = det.open;
    folds.set(key, det.open);
  });
  return det;
}
/** «Covered?» as a section: a row per share */
function coverSection() {
  if (!view.cover) {
    view.cover = el('section', 'section');
    view.cover.id = 'sp-cover';
  }
  const box = view.cover;
  box.innerHTML = '';
  box.appendChild(Office.sectionHead(T('cover.tile'), T('cover.sub'), { place: 'cover.tile' }));
  const shares = coverShares() || [];
  if (!shares.length) {
    box.appendChild(el('p', 'empty', T('cover.none')));
    return box;
  }
  // those in no schedule are the owner's choice: more than a few of them stand folded behind one line
  const none = shares.filter((s) => s.state === 'no');
  const folded = none.length > COVER_FOLD ? none : [];
  const rows = shares.filter((s) => !folded.includes(s));
  if (rows.length) {
    const list = el('div', 'box');
    rows.forEach((s) => list.appendChild(coverRow(s)));
    box.appendChild(list);
  }
  if (folded.length) {
    const det = keepFold(el('details', 'sp-cover-none'), 'cover-none', false);
    det.appendChild(el('summary', '', T('cover.none_n', { n: folded.length })));
    const list = el('div', 'box');
    folded.forEach((s) => list.appendChild(coverRow(s)));
    det.appendChild(list);
    box.appendChild(det);
  }
  if (plansPaused()) box.appendChild(el('p', 'callout sp-cover-gap', T('cover.paused')));
  // the tour's tick helps only where snapshots can be (the others are looked at when they are awake anyway)
  const tick = [...new Set(shares.filter((s) => s.state !== 'no').flatMap((s) => s.unseen || []))].filter((x) => coverPlace(x).asleep && ['zfs', 'btrfs'].includes(coverPlace(x).fs));
  if (tick.length) box.appendChild(el('p', 'callout sp-cover-gap', T('cover.unseen_tour', { n: tick.length, places: tick.join(', ') })));
  coverGaps().forEach((g) => box.appendChild(el('p', 'callout sp-cover-gap', g)));
  return box;
}

/** A preset's schedule named after the label: at most 40 characters (snapPlanSave()), the ending always whole — else the two read the same */
function presetName(key, name) {
  const room = 40 - [...T('plan.preset.' + key, { name: '' })].length;
  return T('plan.preset.' + key, { name: [...name].slice(0, Math.max(1, room)).join('').trim() });
}

/**
 * The shares the mover takes away from a place the chosen targets snapshot: [{from, to, shares}] — her snapshots there
 * keep what the mover moved away until they go. chosen: the picker's ids; recursive: datasets below come along.
 */
function moverHeld(chosen, recursive) {
  const places = state?.cover?.places || {};
  const mounts = new Map((state?.btrfs?.devices || []).map((d) => [d.name, d.mount]));
  const out = new Map();
  for (const s of coverShares() || []) {
    if ((s.use !== 'yes' && s.use !== 'prefer') || !s.pool) continue;
    for (const e of s.places || []) {
      // the mover's source: «yes» the pool, «prefer» the other side (the second pool, else the array)
      const from = s.use === 'yes' ? e.place === s.pool : (s.pool2 ? e.place === s.pool2 : !!places[e.place]?.array);
      if (!from) continue;
      const taken = e.fs === 'btrfs' ? chosen.has(`btrfs:${mounts.get(e.place)}`)
        : e.fs === 'zfs' && (chosen.has(`zfs:${e.ds || `${e.place}/${s.name}`}`) || (chosen.has(`zfs:${e.place}`) && (recursive || e.kind === 'folder')));
      if (!taken) continue;
      const to = s.use === 'yes' ? (s.pool2 || T('array')) : s.pool;
      const key = `${e.place}\n${to}`;
      if (!out.has(key)) out.set(key, { from: e.place, to, shares: [] });
      if (!out.get(key).shares.includes(s.name)) out.get(key).shares.push(s.name);
    }
  }
  return [...out.values()];
}

// ------------------------------------------------------------------ filters
function dockerParent() { return state?.zfs?.docker_parent || 'cache/system'; }

function dockerSwitch() {
  const n = snaps.filter((s) => s.docker).length;
  view.dockerSwitch.hidden = n === 0;
  view.dockerText.textContent = `${T('docker_layers')} (${fmt.number(n)})`;
  view.dockerSwitch.title = T('docker_title', { parent: dockerParent() });
}

/** Mr. Backupsy's own snapshots (a partner's copies carry the same names but are the partner's) */
function isBackupSnap(s) { return !s.docker && !s.partner && source(s).key === 'backup'; }
function hiddenBySwitch(s) {
  return (s.docker && !view.dockerBox.checked) || (s.partner && !view.partnerShow.box.checked)
    || (!view.backupShow.box.checked && isBackupSnap(s));
}
/** Of a list, what the two switches hide (Mr. Backupsy's, a partner's copies — Docker's layers are counted apart) */
function hiddenCounts(list) {
  const r = { backup: 0, partner: 0 };
  for (const s of list) {
    if (s.docker) continue;
    if (s.partner && !view.partnerShow.box.checked) r.partner++;
    else if (!view.backupShow.box.checked && isBackupSnap(s)) r.backup++;
  }
  return r;
}
function hideSwitches() {
  const set = (sw, n, key) => {
    sw.label.hidden = n === 0;
    sw.text.textContent = `${T(key)} (${fmt.number(n)})`;
    sw.label.title = T(key + '_title');
  };
  set(view.backupShow, snaps.filter(isBackupSnap).length, 'show_backup');
  set(view.partnerShow, snaps.filter((s) => s.partner).length, 'show_partner');
}

/** The bar's select: the sources of what the switches show, with counts — only once her state is there (before it, a kept pick would count as gone) */
function fillSources() {
  if (!state) return;
  const seen = new Map();
  for (const s of snaps) {
    if (hiddenBySwitch(s)) continue;
    const src = source(s);
    const e = seen.get(src.key) || { label: src.label, n: 0 };
    e.n++;
    seen.set(src.key, e);
  }
  view.bar.options([...seen.entries()].sort((a, b) => a[1].label.localeCompare(b[1].label, Office.lang)).map(([key, e]) => [key, e.label, e.n]));
}

/** What the switches show */
function switched() { return snaps.filter((s) => !hiddenBySwitch(s)); }
/** Her list as the bar counts it («n of m»): every snapshot — Docker's layers only while their switch shows them */
function listed() { return snaps.filter((s) => !s.docker || view.dockerBox.checked); }
/** What the pool tile, the source and the words let through, before the switches */
function matching() {
  const f = view.bar.read();
  const pool = poolFilter();
  return listed().filter((s) => (!pool || s.pool === pool) && (!f.pick || source(s).key === f.pick) && coverFits(s) && Office.fits(f.words, snapHay(s)));
}
/** A snapshot's words for the filter: dataset@name, its source, «mounted», a VM snapshot's description, its note */
const snapHay = (s) => [`${s.ds}@${s.name}`, source(s).label, fixedMounts(s).length ? T('mounted') : '', s.description || '', s.note || ''];
function filtered() { return matching().filter((s) => !hiddenBySwitch(s)); }
/** Of these, what the page shows — selecting means deleting, so only that can be selected: on the time axis what stands in the time drawn, in a list every row */
const onPage = (list) => (grouping === 'axis' && axis.span ? axisCells(list, axis.span).flatMap(([, at]) => at) : list);

// ------------------------------------------------------------------ groups
/** A group is a dataset or disk: in the list by dataset, and as a lane of the time axis */
function byDataset() { return grouping === 'dataset' || grouping === 'axis'; }
function makeGroups(list) {
  const map = new Map();
  const add = (key, info, s) => {
    if (!map.has(key)) map.set(key, { key, ...info, items: [] });
    map.get(key).items.push(s);
  };
  for (const s of list) {
    if (s.docker) { add('docker', { title: T('docker_layers'), kind: 'docker' }, s); continue; }
    if (byDataset()) add('vol|' + s.vol, { title: s.ds, kind: s.fs, vol: s.vol }, s);
    else if (grouping === 'run') { const r = runOf(s); add('run|' + r.key, { title: r.title, kind: 'run' }, s); }
    else add('day|' + fmt.dayKey(s.t), { title: s.t ? fmt.dayTitle(fmt.dayKey(s.t)) : T('time_unknown'), kind: 'day' }, s);
  }
  const groups = [...map.values()];
  const newest = (g) => Math.max(...g.items.map((s) => s.t));
  for (const g of groups) {
    if (grouping === 'run' && g.kind !== 'docker') g.items.sort((a, b) => a.ds.localeCompare(b.ds, Office.lang));
    else g.items.sort((a, b) => b.t - a.t);
  }
  groups.sort((a, b) => {
    if (a.kind === 'docker' || b.kind === 'docker') return a.kind === 'docker' ? 1 : -1;
    if (byDataset()) return (FS_ORDER[a.kind] - FS_ORDER[b.kind]) || a.title.localeCompare(b.title, Office.lang);
    return newest(b) - newest(a);
  });
  return groups;
}

function isFolded(g) { return g.key in folded ? folded[g.key] : g.kind === 'docker'; }
function setFolded(g, value) { folded[g.key] = value; Office.storeJson('snapshot.folded', folded); }

// ------------------------------------------------------------------ list
/** Her list, drawn anew — the keyboard stays on its control, a note being typed keeps its text (drafts) and the cursor */
function renderList() {
  if (!view) return;
  const at = focusAt() || focusWas;
  drawList();
  focusBack(at);
}
/** Where the keyboard is in her list: the snapshot or group (data-id) and the control there (data-act) — null: elsewhere */
function focusAt() {
  const n = globalThis.document?.activeElement;
  const box = n?.dataset?.act && view?.list?.contains?.(n) ? n.closest('[data-id]') : null;
  return box && { id: box.dataset.id, act: n.dataset.act, from: n.selectionStart, to: n.selectionEnd };
}
/** … and back there, unless it is somewhere else by now; a control that went (hold → release, «Save»): the one in its place, else the name */
function focusBack(at) {
  const now = globalThis.document?.activeElement;
  if (!at || (now && now !== document.body)) return;
  const there = [...view.list.querySelectorAll('[data-act]')].filter((x) => x.closest('[data-id]').dataset.id === at.id && !x.disabled && !x.hidden);
  for (const act of [at.act, { hold: 'release', release: 'hold', older: 'newer', newer: 'older' }[at.act], 'open', 'close', 'head']) {
    const n = there.find((x) => x.dataset.act === act) || (act === at.act && act.startsWith('mark:') ? there.filter((x) => x.dataset.act.startsWith('mark:')).pop() : null);
    if (!n) continue;
    n.focus({ preventScroll: true });
    if (act === 'text') n.setSelectionRange(at.from, at.to);
    return;
  }
}
function drawList() {
  const list = view.list;
  const empty = view.empty;
  axis.width = view.root?.clientWidth || 0;        // measured before the list is empty: measured after, the page would jump up
  list.innerHTML = '';
  groupRefs = [];
  axis.lanes = [];
  renderBulk();
  const sub = view.listHead?.querySelector?.('.section-sub');
  if (sub) sub.textContent = grouping === 'axis' ? T('axis.sub') + (axisNarrow() ? '' : ' · ' + T('axis.sub_shift')) : T('snapshots_sub');
  view.seg.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.g === grouping)));

  if (!state) {
    empty.hidden = false;
    empty.innerHTML = '';
    if (Office.agent.running) {
      empty.append(el('strong', '', T('empty.no_scan')), T('empty.no_scan_text'));
      const b = el('button', 'btn', T('scan_now'));
      b.type = 'button';
      b.onclick = () => scan(false);
      empty.append(el('br'), b);
    } else {
      empty.append(el('strong', '', T('empty.no_data')), T('empty.no_data_text'));
    }
    barDone(0);
    selectionChanged();
    foldButton();
    return;
  }
  const shown = filtered();
  // selecting means deleting: what the filter hides is not selected (only what is drawn can be, onPage())
  axis.span = grouping === 'axis' ? axisSpan() : null;
  const ids = new Set(onPage(shown).map((s) => s.id));
  for (const id of [...selection]) if (!ids.has(id)) selection.delete(id);
  barDone(shown.length);
  if (!shown.length) {
    empty.hidden = false;
    empty.innerHTML = '';
    const any = snaps.some((s) => !s.docker);
    // everything the filter would show hidden by the switches: say how many, and which switch shows them (2026-10-12:
    // «0 of 0 fit» on a pool of 25 made it look empty)
    const hid = hiddenCounts(matching());
    const names = [hid.backup ? `«${T('show_backup')}»` : '', hid.partner ? `«${T('show_partner')}»` : ''].filter(Boolean);
    if (names.length) empty.append(el('strong', '', T('empty.switched', { n: hid.backup + hid.partner })), T('empty.switched_text', { names: names.join(', ') }));
    else empty.append(el('strong', '', any ? T('empty.filtered') : T('empty.none')), any ? T('empty.filtered_text') : T('empty.none_text'));
    selectionChanged();
    foldButton();
    return;
  }
  empty.hidden = true;
  if (grouping === 'axis') list.appendChild(axisBox(makeGroups(shown), axis.span));
  else for (const g of makeGroups(shown)) list.appendChild(buildGroup(g));
  selectionChanged();
  foldButton();
}
/** The bar after drawing: «n of m fit» (m = her whole list — what the switches hide counts, the empty list says so), the pool tile's note line */
function barDone(n) {
  view.bar.done(n, state ? listed().length : 0, { ...sw.note('list'), parts: coverOnly ? [[T('cover.only_share', { name: coverOnly.name }), coverOnlyEnd]] : [] });
}

function foldButton() {
  const groups = [...view.list.querySelectorAll('.group')];
  const open = groups.some((g) => !g.classList.contains('closed'));
  view.foldBtn.hidden = grouping === 'axis';            // its lanes don't fold
  view.foldBtn.disabled = groups.length === 0;
  view.foldBtn.textContent = open || !groups.length ? T('fold_all') : T('unfold_all');
  view.foldBtn.dataset.fold = open ? '1' : '';
}

function foldAll() {
  const fold = view.foldBtn.dataset.fold === '1';
  for (const r of groupRefs) folded[r.key] = fold;
  Office.storeJson('snapshot.folded', folded);
  Office.keepInPlace(view.foldBtn, renderList);
}

function buildGroup(g) {
  const box = Office.place(g.vol ? `ds:${g.vol}` : null, el('div', 'group' + (isFolded(g) ? ' closed' : '')));
  box.dataset.id = g.key;
  const head = el('div', 'group-head');
  head.tabIndex = 0;
  head.setAttribute('role', 'button');
  head.dataset.act = 'head';

  const removable = g.items.filter(bulkable);
  const cb = el('input');
  cb.type = 'checkbox';
  cb.dataset.act = 'group';
  cb.disabled = !removable.length;
  cb.title = removable.length ? T('select_group') : T('nothing_deletable');
  cb.onclick = (e) => {
    e.stopPropagation();
    const every = removable.every((s) => selection.has(s.id));
    removable.forEach((s) => (every ? selection.delete(s.id) : selection.add(s.id)));
    renderList();
  };

  const arrow = el('span', 'group-arrow', '▼');
  const mid = el('div', 'group-mid');
  const title = el('div', 'group-title');
  title.append(el('span', '', g.title));
  if (g.kind === 'docker') title.append(el('span', 'chip quiet', T('read_only')));
  mid.appendChild(title);

  const meta = [T('count', { n: g.items.length })];
  if (g.kind === 'zfs') {
    const v = (state.zfs.volumes || []).find((x) => x.id === g.vol);
    if (v) meta.push(T('group.uses', { size: fmt.size(v.snapused) }));
    const p = g.items[0] && poolOf(g.items[0].pool);
    if (p && p.asleep) meta.push('💤 ' + (p.looked ? T('as_of', { when: fmt.relative(p.looked) }) : T('asleep')));
  }
  if (g.kind === 'btrfs') {
    const d = (state.btrfs.devices || []).find((x) => 'btrfs:' + x.mount === g.vol);
    if (d && d.scanned) meta.push(Office.t('common.scanned_ago', { when: fmt.relative(d.scanned) }));
    if (d && d.asleep) meta.push('💤 ' + T('asleep'));
  }
  if (g.kind === 'run') {
    meta[0] = T('dataset_count', { n: new Set(g.items.map((s) => s.ds)).size });
    const zfs = g.items.filter((s) => s.fs === 'zfs');
    if (zfs.length) meta.push(T('group.uses', { size: fmt.size(zfs.reduce((a, s) => a + (s.used || 0), 0)) }));
  }
  if (g.kind === 'vm') {
    const f = grouping === 'dataset' ? vmFolder(g.title) : null;
    if (g.items.some((s) => s.orphaned)) meta.push(T('vm_gone'));
    else if (g.items.some((s) => s.active)) meta.push(T('vm_on_newest'));
    if (f && f.orphan) meta.push(T('vm_nothing_left'));
    else if (f && f.left.length) meta.push(T('vm_left_count', { n: f.left.length }));
  }
  if (g.kind === 'docker') meta.push(T('docker_meta', { parent: dockerParent() }));
  const mounted = g.items.filter((s) => fixedMounts(s).length).length;
  if (mounted) meta.push('📌 ' + T('mounted_count', { n: mounted }));
  mid.appendChild(el('div', 'group-meta', meta.join(' · ')));
  const way = g.kind === 'zfs' && cleanupWay((state.zfs.volumes || []).find((x) => x.id === g.vol));
  if (way) mid.appendChild(el('div', 'group-meta')).appendChild(way);

  head.append(cb, arrow, mid);
  const orphanVm = g.kind === 'vm' && grouping === 'dataset' && vmFolder(g.title)?.orphan;
  if (orphanVm) {
    // a deleted VM's entries with nothing left on disk: out of Unraid's list, all at once
    const b = el('button', 'btn plain small', T('unlist') + '…');
    b.type = 'button';
    b.dataset.act = 'unlist';
    b.disabled = !Office.agent.running || busy;
    b.onclick = (e) => { e.stopPropagation(); askUnlist(g.title); };
    head.appendChild(b);
  }
  const rows = el('div', 'group-rows');
  const slot = el('div', 'sp-slot');             // the panel of the strip's mark, between head and rows — there when the group is folded too
  slot.hidden = true;
  if (grouping === 'dataset' && g.kind !== 'docker' && g.kind !== 'vm') {
    const strip = timeline(g.items, (s) => {
      if (marked.get(g.key) === s.id) marked.delete(g.key); else marked.set(g.key, s.id);
      const row = opened.delete(s.id) && [...rows.children].find((x) => x.dataset.id === s.id);      // one panel per snapshot: here now
      Office.keepInPlace(head, () => { draw(); if (row) row.replaceWith(buildRow(s)); });
    });
    const draw = () => {
      const s = g.items.find((x) => x.id === marked.get(g.key));
      slot.replaceChildren(...(s ? [panelBox(s, (e) => { marked.delete(g.key); Office.keepInPlace(head, draw); if (!e.detail) head.focus({ preventScroll: true }); })] : []));
      slot.hidden = !s;
      strip.mark(s ? s.id : null);
    };
    draw();
    head.appendChild(strip.svg);
    head.appendChild(plusOf(g));
  }

  const fill = () => { rows.innerHTML = ''; g.items.forEach((s) => rows.appendChild(buildRow(s))); };
  if (!isFolded(g) || g.items.length <= ROWS_AT_ONCE) fill();

  const toggle = () => {
    const closed = !box.classList.contains('closed');
    box.classList.toggle('closed', closed);
    setFolded(g, closed);
    foldButton();
    if (!closed && !rows.firstChild) fill();
  };
  head.onclick = (e) => { Office.keepInPlace(head, toggle); if (e.detail > 0) head.blur(); };
  head.onkeydown = (e) => { if (e.target === head && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); Office.keepInPlace(head, toggle); } };

  box.append(head, slot, rows);
  groupRefs.push({ key: g.key, cb, removable });
  return box;
}

/**
 * Tiny time axis: when the snapshots of a group were taken. A click on a mark (the nearest one) opens that snapshot's
 * panel — the group stays as it is (the head's own click folds it). {svg, mark(id)}: the one whose panel is open stands out.
 */
function timeline(items, pick) {
  const NS = 'http://www.w3.org/2000/svg';
  const W = 150, H = 20, PAD = 5;
  const now = Date.now() / 1000;
  const oldest = Math.min(...items.map((s) => s.t || now));
  const span = Math.min(Math.max(now - oldest, 7 * 86400), 120 * 86400) * 1.05;
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('class', 'timeline');
  svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
  const marks = [];
  const title = document.createElementNS(NS, 'title');
  title.textContent = T('timeline_title', { n: Math.round(span / 86400) });
  svg.appendChild(title);
  const line = (x1, y1, x2, y2, cls) => {
    const l = document.createElementNS(NS, 'line');
    l.setAttribute('x1', x1); l.setAttribute('y1', y1); l.setAttribute('x2', x2); l.setAttribute('y2', y2);
    l.setAttribute('class', cls);
    svg.appendChild(l);
  };
  line(PAD, H / 2, W - PAD, H / 2, 'axis');
  for (let d = 7; d * 86400 < span; d += 7) {
    const x = W - PAD - (d * 86400) / span * (W - 2 * PAD);
    line(x, H / 2 - 3, x, H / 2 + 3, 'tick');
  }
  line(W - PAD, H / 2 - 5, W - PAD, H / 2 + 5, 'tick');
  for (const s of [...items].filter((x) => x.t).sort((a, b) => a.t - b.t)) {
    const x = Math.max(PAD, W - PAD - (now - s.t) / span * (W - 2 * PAD));
    const c = document.createElementNS(NS, 'circle');
    c.setAttribute('cx', x.toFixed(1));
    c.setAttribute('cy', H / 2);
    c.setAttribute('r', '4');
    if (s.holds && s.holds.length) c.setAttribute('class', 'held');
    const tip = document.createElementNS(NS, 'title');
    tip.textContent = fmt.date(s.t, true) + (s.note ? ` — ${s.note}` : '');
    c.appendChild(tip);
    svg.appendChild(c);
    marks.push({ s, x, c });
  }
  svg.addEventListener('click', (e) => {
    e.stopPropagation();
    const box = svg.getBoundingClientRect();
    const at = (e.clientX - box.left) / (box.width || W) * W;
    const near = marks.reduce((a, b) => (a && Math.abs(a.x - at) < Math.abs(b.x - at) ? a : b), null);
    if (near && Math.abs(near.x - at) <= 8) pick(near.s);
  });
  return { svg, mark: (id) => marks.forEach((m) => m.c.classList.toggle('on', m.s.id === id)) };
}

// ------------------------------------------------------------------ the list on a time axis
/*
 * The fourth grouping (round 6 of her page's concept): a lane per dataset or disk, its snapshots as marks, the newest on
 * the right. A cell of a lane (a quarter of a day, a day, a week …: as fine as its width allows) with one snapshot shows
 * it as a dot, with more their number. A dot opens the snapshot's panel under its lane, a number the closest step that
 * takes it apart, else their rows. All of it from her state: opening it, a step or an arrow asks nothing.
 * On a phone the lanes are 14 days wide and there are no steps.
 */
const AXIS = {                     // days shown · the cells' sizes to choose from (days) · a line and a date every … days
  week: { days: 7, cells: [0.25, 0.5, 1], line: 1 },
  month: { days: 30, cells: [1, 2, 5], line: 7 },
  year: { days: 364, cells: [7, 14, 28], line: 28 },
  phone: { days: 14, cells: [1], line: 7 },
};
const AXIS_CELL = 16;              // px a cell has at least
const AXIS_SIDES = 316;            // px beside the marks: the lane's name and what is new in it
const AXIS_SMALL = 10 * 1048576;   // new in a snapshot (`written`): less is a small dot …
const AXIS_BIG = 1073741824;       // … from here on a big one
/** zoom: the step (kept) · back: so many days before today the axis ends · many: {key, ids} a number's rows, open ·
    from: {key, lo, hi} the mark clicked last, where Shift+click counts from · span: the time drawn, axisSpan() then · drawn: what axisFit() compares · lanes: {key, paint(): its marks' state, draw(): what is open under it} */
const axis = { zoom: AXIS[Office.store('snapshot.zoom')] && Office.store('snapshot.zoom') !== 'phone' ? Office.store('snapshot.zoom') : 'month', back: 0, many: null, from: null, width: 0, span: null, drawn: '', lanes: [] };

const axisWidth = () => axis.width || 1000;
const axisNarrow = () => axisWidth() < 560;
/** A moment as a day's number, the rest its time of day — by the calendar, so that a clock change bends nothing */
function dayPos(t) {
  const d = new Date(t * 1000);
  return Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()) / 864e5 + (d.getHours() * 60 + d.getMinutes()) / 1440;
}
const dayIso = (n) => new Date(n * 864e5).toISOString().slice(0, 10);

/** What the axis shows at a step: days from … to (not itself), the cells' size, narrow: a phone's */
function axisSpan(zoom = axis.zoom, back = axis.back) {
  const narrow = axisNarrow();
  const step = narrow ? AXIS.phone : AXIS[zoom];
  const width = narrow ? axisWidth() - 30 : axisWidth() - AXIS_SIDES;
  const to = Math.floor(dayPos(Date.now() / 1000)) + 1 - back;
  return { narrow, days: step.days, line: step.line, from: to - step.days, to,
    cell: step.cells.find((c) => width * c / step.days >= AXIS_CELL) || step.cells[step.cells.length - 1], width };
}
/** A lane's snapshots by cell, the oldest cell first: [[cell, [snapshot …, newest first]] …]; one dated ahead of the clock stands at the end */
function axisCells(items, a) {
  const cells = new Map();
  for (const s of items) {
    if (!s.t) continue;
    const at = axis.back ? dayPos(s.t) : Math.min(dayPos(s.t), a.to - 0.001);
    if (at < a.from || at >= a.to) continue;
    const i = Math.floor((at - a.from) / a.cell);
    if (cells.has(i)) cells.get(i).push(s); else cells.set(i, [s]);
  }
  return [...cells].sort((x, y) => x[0] - y[0]);
}

/** Another step, or another time: around `day` (a number's click, a lane's newest); a wider step stays as new as it can with what was in view */
function axisMove(zoom, day) {
  const was = axisSpan();
  const today = was.to + axis.back;
  axis.zoom = zoom;
  Office.store('snapshot.zoom', zoom);
  const days = axisSpan().days;
  const to = day !== undefined ? Math.ceil(day + days / 2) : days > was.days ? was.from + days : was.to;
  axisTurn(today - to);
}
/** … ending `back` days before today: what was open by its place there is closed, and Shift+click counts anew — never from a mark out of sight */
function axisTurn(back) {
  axis.back = Math.max(0, back);
  axis.many = axis.from = null;
  Office.keepInPlace(view.seg, renderList);
}
/** The window's width changed: drawn anew only when the cells do */
function axisFit() {
  if (!view || grouping !== 'axis' || !axis.drawn) return;
  axis.width = view.root.clientWidth;
  const a = axisSpan();
  if (axis.drawn !== `${a.narrow} ${a.cell}`) renderList();
}

/** The closest step that takes these apart — null: none does */
function axisCloser(list) {
  if (axisNarrow()) return null;
  const at = list.map((s) => dayPos(s.t));
  const mid = (Math.min(...at) + Math.max(...at)) / 2;
  const steps = Object.keys(AXIS).slice(0, 3).reverse();          // year, month, week
  for (const zoom of steps.slice(steps.indexOf(axis.zoom) + 1)) {
    const today = axisSpan(zoom, 0).to;
    const back = Math.max(0, today - Math.ceil(mid + AXIS[zoom].days / 2));
    if (axisCells(list, axisSpan(zoom, back)).length > 1) return { zoom, day: mid };
  }
  return null;
}

/** Shift+click on a mark: hers from the mark clicked last in this lane up to here are selected — only what may go several at once; all of them already: no longer */
function axisPick(g, list) {
  const own = { key: g.key, lo: list[list.length - 1].t, hi: list[0].t };
  const there = onPage(g.items);
  const from = axis.from && axis.from.key === g.key && there.some((s) => s.t >= axis.from.lo && s.t <= axis.from.hi) ? axis.from : own;      // never from a mark out of sight
  const lo = Math.min(own.lo, from.lo), hi = Math.max(own.hi, from.hi);
  const may = there.filter((s) => s.t >= lo && s.t <= hi && bulkable(s));
  axis.from = from;
  if (!may.length) { Office.toast(whyNot(list[0]) || T('axis.single')); return; }
  const every = may.every((s) => selection.has(s.id));
  may.forEach((s) => (every ? selection.delete(s.id) : selection.add(s.id)));
  if (axis.many?.key === g.key) axis.lanes.find((l) => l.key === g.key)?.draw();      // the rows open under a number: their ticks too
  selectionChanged();
}

/** One mark: a dot — hers filled, someone else's a ring, held a lock, in three sizes by what was new in it — or a number */
function axisMark([i, list], a) {
  const s = list[0];
  const b = el('button', 'sp-mark');
  b.type = 'button';
  b.tabIndex = -1;
  b.dataset.act = 'mark:' + s.id;
  b.style.left = `${i * a.cell / a.days * 100}%`;
  b.style.width = `${a.cell / a.days * 100}%`;
  if (list.length > 1) {
    b.append(el('span', 'sp-n' + (list.some(mine) ? '' : ' sp-dot-other'), list.length > 999 ? '999+' : String(list.length)));
    b.title = `${T('count', { n: list.length })}\n${fmt.date(list[list.length - 1].t)} – ${fmt.date(s.t)}`;
  } else {
    const held = (s.holds || []).length > 0;
    const wrote = newThen(s);       // the oldest of its dataset: the ordinary mark, no «new back then»
    const size = wrote === null ? '' : wrote < AXIS_SMALL ? ' sp-dot-small' : wrote >= AXIS_BIG ? ' sp-dot-big' : '';
    b.append(el('span', held ? 'sp-lock' : 'sp-dot' + (mine(s) ? '' : ' sp-dot-other') + size, held ? '🔒' : ''));
    b.title = [fmt.date(s.t, true), [source(s).label, held ? T('held') : '', wrote !== null ? T('panel.written', { size: fmt.size(wrote) }) : ''].filter(Boolean).join(' · '), s.note ? `«${s.note}»` : ''].filter(Boolean).join('\n');
  }
  b.setAttribute('aria-label', b.title.replace(/\n/g, ' · '));
  return b;
}

/** A lane: its name (to the list by dataset, there), its marks, what is new in it since its newest snapshot — and under it what is open */
function axisLane(g, a) {
  const vol = (state.zfs?.volumes || []).find((x) => x.id === g.vol);
  const pool = g.kind === 'zfs' ? poolOf(g.items[0].pool) : null;
  const disk = g.kind === 'btrfs' ? (state.btrfs?.devices || []).find((x) => 'btrfs:' + x.mount === g.vol) : null;
  const asleep = !!(pool?.asleep || disk?.asleep);
  const box = el('div', 'sp-lane' + (asleep ? ' sp-lane-asleep' : ''));
  box.dataset.id = g.key;
  const name = el('button', 'sp-lane-name');
  name.type = 'button';
  const cut = g.kind === 'zfs' ? g.title.lastIndexOf('/') : -1;          // too long: its last part stays readable
  const words = el('span', 'sp-lane-words');
  if (cut > 0) words.append(el('span', '', g.title.slice(0, cut)));
  words.append(el('span', '', g.title.slice(Math.max(0, cut))));
  name.appendChild(words);
  name.dataset.act = 'head';
  name.title = `${g.title}\n${T('axis.to_list')}`;
  name.onclick = () => {
    grouping = 'dataset';
    Office.store('snapshot.grouping', grouping);
    setFolded(g, false);
    renderList();
    const head = [...view.list.querySelectorAll('.group')].find((n) => n.dataset.id === g.key)?.querySelector('.group-head');
    if (!head) return;
    head.scrollIntoView({ block: 'center' });          /* reveal */ // the lane's dataset in the list
    head.focus({ preventScroll: true });
  };
  const looked = pool ? pool.looked : disk?.scanned;
  if (asleep) name.appendChild(el('small', '', '💤 ' + (looked ? T('as_of', { when: fmt.relative(looked) }) : T('asleep'))));
  const track = el('div', 'sp-track');
  track.setAttribute('role', 'group');
  track.setAttribute('aria-label', g.title);
  const cells = axisCells(g.items, a);
  const marks = cells.map((c) => ({ list: c[1], b: axisMark(c, a) }));
  marks.forEach((m) => track.appendChild(m.b));
  const before = cells.length ? null : g.items.find((s) => s.t && dayPos(s.t) < a.from);
  if (before) {                        // its newest is older than what is shown: said, and the way there
    const b = el('button', 'sp-before', '‹ ' + fmt.relative(before.t));
    b.type = 'button';
    b.dataset.act = 'before';
    b.title = fmt.date(before.t, true);
    b.onclick = () => axisMove(axis.zoom, dayPos(before.t));
    track.appendChild(b);
  } else if (!g.items.some((s) => s.t)) track.appendChild(el('span', 'sp-before', T('time_unknown')));
  const fresh = el('span', 'sp-lane-new', typeof vol?.written === 'number' ? T('axis.new', { size: fmt.size(vol.written) }) : '');
  if (typeof vol?.written === 'number') {
    fresh.title = T('axis.new_title', { size: fmt.size(vol.written) });
    fresh.setAttribute('role', 'note');
    fresh.setAttribute('aria-label', fresh.title);
  }
  const slot = el('div', 'sp-slot');
  const head = el('div', 'sp-lane-head');
  head.append(name, ...(targets().some((v) => v.id === g.vol) ? [plusOf(g)] : []));
  box.append(head, track, fresh, slot);

  const focusMark = (m) => { marks.forEach((x) => { x.b.tabIndex = x === m ? 0 : -1; }); };
  if (marks.length) focusMark(marks[marks.length - 1]);
  const open = () => marks.find((m) => (axis.many?.key === g.key ? m.list.some((s) => axis.many.ids.includes(s.id)) : m.list.some((s) => s.id === marked.get(g.key))));
  const paint = () => {
    const on = slot.hidden ? null : open();
    marks.forEach((m) => {
      m.b.classList.toggle('sp-mark-on', m === on);
      m.b.setAttribute('aria-expanded', String(m === on));
      m.b.classList.toggle('sp-mark-picked', selection.size > 0 && m.list.some((s) => selection.has(s.id)));
    });
  };
  const close = (e) => {
    const m = open();
    if (axis.many?.key === g.key) axis.many = null; else marked.delete(g.key);
    Office.keepInPlace(track, draw);
    if (!e.detail) (m ? m.b : name).focus({ preventScroll: true });
  };
  const draw = () => {
    const rows = axis.many?.key === g.key ? g.items.filter((s) => axis.many.ids.includes(s.id) && marks.some((m) => m.list.includes(s))) : [];
    const s = rows.length || !open() ? null : g.items.find((x) => x.id === marked.get(g.key));      // out of sight with its mark
    if (rows.length) {
      const head = el('div', 'sp-panel-head');
      const x = el('button', 'more', '✕');
      x.type = 'button';
      x.dataset.act = 'close';
      x.setAttribute('aria-label', Office.t('common.close'));
      x.onclick = close;
      head.append(el('span', 'mono', `${g.title} · ${T('count', { n: rows.length })}`), x);
      slot.replaceChildren(head, ...rows.map((r) => buildRow(r)));
    } else slot.replaceChildren(...(s ? [panelBox(s, close)] : []));
    slot.hidden = !rows.length && !s;
    slot.classList.toggle('sp-slot-rows', rows.length > 0);
    paint();
  };
  track.onclick = (e) => {
    const m = marks.find((x) => x.b === e.target.closest?.('.sp-mark'));
    if (!m) return;
    focusMark(m);
    if (e.shiftKey) { axisPick(g, m.list); return; }
    axis.from = { key: g.key, lo: m.list[m.list.length - 1].t, hi: m.list[0].t };
    const was = m === open() && !slot.hidden;
    const s = m.list[0];
    if (m.list.length > 1) {
      const closer = was ? null : axisCloser(m.list);
      if (closer) { axisMove(closer.zoom, closer.day); return; }
    }
    const other = axis.many && axis.many.key !== g.key ? axis.lanes.find((l) => l.key === axis.many.key) : null;      // one number open on the page
    axis.many = null;
    marked.delete(g.key);
    if (!was && m.list.length > 1) axis.many = { key: g.key, ids: m.list.map((x) => x.id) };
    else if (!was) { opened.delete(s.id); marked.set(g.key, s.id); }
    Office.keepInPlace(track, () => { draw(); if (other) other.draw(); });
  };
  track.addEventListener('focusin', (e) => { const m = marks.find((x) => x.b === e.target); if (m) focusMark(m); });
  track.onkeydown = (e) => {
    const at = marks.findIndex((m) => m.b === e.target);
    const to = { ArrowLeft: at - 1, ArrowRight: at + 1, Home: 0, End: marks.length - 1 }[e.key];
    if (at < 0 || to === undefined || e.altKey || e.ctrlKey || e.metaKey) return;
    e.preventDefault();
    const m = marks[to];
    if (m) m.b.focus();
  };
  axis.lanes.push({ key: g.key, paint, draw });
  draw();
  return { box, cells };
}

/** «+» of a dataset or disk, in its group's head and in its lane: a new snapshot of it (unseen where none can be taken) */
function plusOf(g) {
  const vol = (state.zfs?.volumes || []).find((x) => x.id === g.vol);
  const plus = el('button', 'group-plus', '+');
  plus.type = 'button';
  plus.dataset.act = 'new';
  plus.title = partnerLocked(vol) ? T('partner.no_target') : T('new_from_here');
  plus.setAttribute('aria-label', `${plus.title}: ${g.title}`);
  plus.disabled = !Office.agent.running || partnerLocked(vol);
  plus.onclick = (e) => { e.stopPropagation(); createDialog([g.vol]); };
  return plus;
}

/** The time axis: the steps and the arrows, the dates, a lane per group, what the marks mean */
function axisBox(groups, a = axisSpan()) {
  axis.span = a;
  const box = el('div', 'sp-axis' + (a.narrow ? ' sp-axis-narrow' : ''));
  axis.drawn = `${a.narrow} ${a.cell}`;
  const tools = el('div', 'sp-axis-tools');
  tools.dataset.id = 'axis';
  const button = (cls, text, act, go) => {
    const b = el('button', cls, text);
    b.type = 'button';
    b.dataset.act = act;
    b.onclick = go;
    return b;
  };
  if (!a.narrow) {
    const seg = el('div', 'seg');
    seg.setAttribute('role', 'group');
    for (const z of ['week', 'month', 'year']) {
      const b = button('', T('axis.' + z), 'step:' + z, () => axisMove(z));
      b.setAttribute('aria-pressed', String(z === axis.zoom));
      seg.appendChild(b);
    }
    tools.appendChild(seg);
  }
  const step = (n) => () => axisTurn(axis.back + n);
  const older = button('btn plain small', '‹', 'older', step(a.days));
  older.title = T('axis.older');
  older.setAttribute('aria-label', T('axis.older'));
  older.disabled = !groups.some((g) => g.items.some((s) => s.t && dayPos(s.t) < a.from));
  const newer = button('btn plain small', '›', 'newer', step(-a.days));
  newer.title = T('axis.newer');
  newer.setAttribute('aria-label', T('axis.newer'));
  newer.disabled = axis.back === 0;
  const nav = el('span', 'sp-axis-nav');
  nav.append(older, el('span', 'sp-axis-days', `${fmt.day(dayIso(a.from))} – ${fmt.day(dayIso(a.to - 1))}`), newer);
  tools.appendChild(nav);
  box.appendChild(tools);

  box.style.setProperty('--sp-line', `${a.line / a.days * 100}%`);
  const dates = el('div', 'sp-track sp-dates');
  dates.setAttribute('aria-hidden', 'true');
  const day = (opts) => { try { return new Intl.DateTimeFormat(Office.locale || Office.lang, { ...opts, timeZone: 'UTC' }); } catch (e) { return new Intl.DateTimeFormat('en', { ...opts, timeZone: 'UTC' }); } };
  const [word, date] = [day({ weekday: 'short' }), day({ day: 'numeric', month: 'short' })];
  const each = a.line * Math.ceil(58 / (a.width * a.line / a.days));          // room for a date: every line, or every other …
  for (let n = a.to - each; n >= a.from; n -= each) {
    const at = new Date(n * 864e5);
    const l = el('span', '', a.line === 1 ? `${word.format(at)} ${at.getUTCDate()}` : date.format(at));
    l.style.left = `${(n - a.from) / a.days * 100}%`;
    dates.appendChild(l);
  }
  const top = el('div', 'sp-lane sp-lane-dates');
  top.append(el('span'), dates, el('span'));
  box.appendChild(top);

  const there = new Set();
  for (const g of groups) {
    const lane = axisLane(g, a);
    box.appendChild(lane.box);
    for (const [, list] of lane.cells) for (const s of list) there.add((s.holds || []).length ? 'held' : mine(s) ? 'mine' : 'other');
  }
  const legend = el('p', 'sp-axis-legend');
  const say = (icon, text) => { const x = el('span'); x.append(icon, ' ' + text); legend.appendChild(x); };
  if (there.has('mine')) say(el('span', 'sp-dot'), T('axis.mine'));
  if (there.has('other')) say(el('span', 'sp-dot sp-dot-other'), T('axis.other'));
  if (there.has('held')) say(el('span', 'sp-lock', '🔒'), T('held'));
  if (there.size) { legend.appendChild(el('span', '', T('axis.size'))); box.appendChild(legend); }
  return box;
}

// ------------------------------------------------------------------ the panel of one snapshot
/*
 * Round 3 of her page's concept: a click on a row, or on a mark of the strip, unfolds it. Everything in it is in her
 * state already — opening one asks the server nothing (no look, no command, no disk). A line that has nothing to say
 * isn't there; instead of a missing button one line says why.
 */

/** When it goes, in words — the agent's `goes` (snapshot-panel.php); '' where that isn't known or is past */
function goesText(s) {
  if (ourHold(s)) return T('panel.held');
  const g = s.goes;
  if (!g || !Number.isFinite(g.t) || g.t * 1000 <= Date.now() || (s.holds || []).length) return '';
  const p = (state?.plans?.plans || []).find((x) => x.id === (s.src && s.src.plan));
  if (!p) return '';
  return g.by === 'days' ? T('panel.goes_days', { when: fmt.date(g.t), n: p.max_days }) : T('panel.goes_keep', { when: fmt.date(g.t), n: p.keep });
}

/** Who made it, in her words */
function fromText(s) {
  const src = source(s);
  const lane = laneOf(s);
  if (lane === 'hers') return src.plan ? T('panel.from_plan', { name: src.plan.label }) : T('panel.from_made');
  if (lane === 'backup') return Office.t('backup.name');
  if (lane === 'vm') return 'Unraid';
  if (lane === 'unknown') return T('panel.from_unknown');
  return src.label;                   // Docker, a tool by its name, a partner
}

/** What it is of: a share by its name, a whole pool, a disk, else the dataset */
function ofText(s) {
  if (s.fs === 'vm' || s.docker) return '';
  if (s.fs === 'btrfs') {
    const d = (state?.btrfs?.devices || []).find((x) => x.mount === s.ds);
    return !d || d.array ? s.pool : T('panel.pool', { name: s.pool });
  }
  if (!s.ds.includes('/')) return T('panel.pool', { name: s.ds });
  const v = (state?.zfs?.volumes || []).find((x) => x.id === s.vol);
  const m = /^\/mnt\/[^/]+\/([^/]+)$/.exec((v && v.mount) || '');
  return m && (coverShares() || []).some((x) => x.name === m[1]) ? T('panel.share', { name: m[1] }) : s.ds;
}

/** «ohne das Subvolume domains/Win11»: what lies inside and isn't in it (the agent's `without`) */
function withoutText(s) {
  const w = s.without;
  if (!w || !(w.n > 0) || !Array.isArray(w.names)) return '';
  return T(s.fs === 'btrfs' ? 'panel.without_sub' : 'panel.without_ds', { n: w.n, names: w.names.join(', ') + (w.n > w.names.length ? ' …' : '') });
}

/** Can a note be put on it: not on Mr. Backupsy's, a partner's, Docker's or Unraid's */
function notable(s) { return ['hers', 'tool', 'unknown'].includes(laneOf(s)) || (laneOf(s) === 'partner' && !partnerLocked(s)); }

/**
 * What its panel says and offers, by whose it is (the lanes of round 2):
 * {from, goes, parts: [[text, tip]], without, note, why: [text | 'backup'], files (btrfs: who brings single files back),
 * acts: [files|hold|release|rename|unlist|delete]}
 */
function panelOf(s) {
  const lane = laneOf(s);
  const has = (n) => n !== null && n !== undefined;
  const fixed = fixedMounts(s);
  const parts = [[ofText(s), '']];
  if (has(s.refer)) parts.push([fmt.size(s.refer), T('panel.data_hint')]);
  if (newThen(s) !== null) parts.push([T('panel.written', { size: fmt.size(s.written) }), T('panel.written_hint')]);
  if (has(s.used)) parts.push([T('panel.used', { size: fmt.size(s.used) }), T('panel.used_hint') + (s.written > s.used ? '\n' + T('panel.used_less') : '')]);
  if (has(s.overlay)) parts.push([T('overlay') + ' ' + fmt.size(s.overlay), T('overlay_title')]);

  const why = [];
  if (s.docker || s.fs === 'vm') { if (!s.unlistable) why.push(whyNot(s)); }      // a gone VM's entry: its chips and the button say it
  else if (partnerLocked(s)) {
    // a partner's copy: whose it is, then why it stays (the last one, held, mounted) — one that goes says nothing more
    if (partnerDel(s)) why.push(T('partner.hands_off'));
    if (whyNot(s)) why.push(whyNot(s));
  } else {
    if (lane === 'backup') why.push('backup');
    if (sharedFor(s).length) why.push(T('panel.shared', { names: sharedFor(s).join(', ') }));
    if (usedByBackup(s)) why.push(T('panel.reading'));
    else if (engineStays(s)) why.push(backupRunning() ? T('why.engine_running') : T('panel.newest'));
    if ((s.holds || []).length && !ourHold(s)) why.push(T('held_by', { holds: s.holds.join(', ') }));
    if ((s.clones || []).length) why.push(T('why.clones', { clones: s.clones.join(', ') }));
    if (lane === 'hers' && fixed.length && !usedByBackup(s)) why.push(T('panel.mounted', { paths: fixed.map((m) => m.path).join(', ') }));
    if (lane === 'tool' || lane === 'unknown') why.push(T('lane.foreign'));
    if (cleanupWay(s)) why.push('cleanup');
  }

  const acts = [];
  if (filesOf(s)) acts.push('files');
  if (s.fs === 'zfs' && !s.docker && !partnerLocked(s)) {
    if (ourHold(s)) acts.push('release');
    else if (!(s.holds || []).length && lane !== 'backup') acts.push('hold');
  }
  if (lane === 'hers' && !fixed.length) acts.push('rename');
  if (s.unlistable) acts.push('unlist');
  if (deletable(s)) acts.push('delete');
  return { from: fromText(s), goes: goesText(s), parts: parts.filter(([t]) => t), without: withoutText(s), note: notable(s), why, files: s.fs === 'btrfs' && s.files && restoriHere() ? T('panel.files_btrfs') : '', acts };
}

// ---- single files out of a ZFS snapshot: Mr. Restori's file browser (a link — the desks know each other only so)
/** The agent's `files` on its dataset: true, or a root dataset's plain folders; null: none from this one (none is offered) */
function filesOf(s) {
  if (s.fs !== 'zfs' || s.docker || partnerLocked(s)) return null;
  const f = ((state?.zfs?.volumes || []).find((v) => v.id === s.vol) || {}).files;
  return f === true || (Array.isArray(f) && f.length) ? f : null;
}
const restoriHere = () => !!Office.desks?.get?.('restore')?.hired;

/** To his browser on exactly this snapshot (its guid goes along); a root dataset: first which plain folder */
function filesBack(s) {
  const folders = filesOf(s);
  if (!folders) return;
  const title = T('files_back');
  if (!restoriHere()) {
    const body = el('div');
    body.append(el('p', '', T('files.who')), el('p', 'role', T('files.then')));
    Office.dialog({ title, body, buttons: [{ text: Office.t('common.cancel') },
      { text: T('files.to_lead'), kind: '', act: () => { remember(s); Office.go('#/caretaker/team'); } }] });
    return;
  }
  const go = (share) => Office.go('#/restore/browse?zsnap=' + encodeURIComponent(`${s.ds}@${s.name}`)
    + (share ? '&share=' + encodeURIComponent(share) : '') + (s.guid ? '&guid=' + encodeURIComponent(s.guid) : ''));
  if (folders === true) { go(''); return; }
  const body = el('div');
  body.appendChild(el('p', '', T('files.which')));
  const list = el('div', 'sp-folders');
  body.appendChild(list);
  const d = Office.dialog({ title, body, buttons: [{ text: Office.t('common.cancel') }] });
  folders.forEach((name) => {
    const b = el('button', 'btn small plain', name);
    b.type = 'button';
    b.onclick = () => { d.close(); go(name); };
    list.appendChild(b);
  });
}

/** For this visit (the browser's session storage): the snapshot whose panel opens again when she is shown next, once */
const COME_BACK = 'office.snapshot.open';
function remember(s) {
  const strip = [...marked].find(([, id]) => id === s.id);
  try { sessionStorage.setItem(COME_BACK, JSON.stringify({ id: s.id, who: who(s), strip: strip ? strip[0] : '' })); } catch (e) { /* blocked storage */ }
}
function remembered() {
  try {
    const was = JSON.parse(sessionStorage.getItem(COME_BACK));
    sessionStorage.removeItem(COME_BACK);
    return was && typeof was.id === 'string' ? was : null;
  } catch (e) { return null; }
}
function reopen() {
  if (!comeBack || !state || !view) return;
  const was = comeBack;
  comeBack = null;
  const s = index.get(was.id);
  if (!s || (was.who && who(s) && who(s) !== was.who)) return;
  const strip = byDataset() && (was.strip || (grouping === 'axis' ? 'vol|' + s.vol : ''));      // the axis has no row to open it in
  if (strip) {
    marked.set(strip, s.id);
    const days = axisSpan();             // on the axis a panel stands with its mark: there
    if (grouping === 'axis' && s.t && dayPos(s.t) < days.from) axis.back = Math.max(0, days.to + axis.back - Math.ceil(dayPos(s.t) + days.days / 2));
  }
  else {
    opened.add(s.id);
    makeGroups(filtered()).filter((g) => isFolded(g) && g.items.includes(s)).forEach((g) => setFolded(g, false));
  }
  renderList();
  const at = [...view.list.querySelectorAll('[data-id]')].find((n) => n.dataset.id === s.id && (!strip || n.classList.contains('sp-panel')));
  if (at) at.scrollIntoView({ block: 'center' });     /* reveal */ // the panel left open for the way to the Team Lead
}

const PANEL_ACTS = {
  files: ['files_back', '…', (s) => filesBack(s)],
  hold: ['hold', '', (s) => hold(s, true)],
  release: ['release', '', (s) => hold(s, false)],
  rename: ['rename', '…', (s) => renameDialog(s)],
  unlist: ['unlist', '…', (s) => askUnlist(s.ds)],
  delete: ['delete', '…', (s) => askDelete([s])],
};

/** Its panel: in a row (the row is its head), or under a group's head with a head of its own — then with `close` */
function panelBox(s, close) {
  const p = panelOf(s);
  const box = el('div', 'sp-panel' + (close ? '' : ' row-detail'));
  if (close) {
    box.dataset.id = s.id;
    const head = el('div', 'sp-panel-head');
    const x = el('button', 'more', '✕');
    x.type = 'button';
    x.dataset.act = 'close';
    x.setAttribute('aria-label', Office.t('common.close'));
    x.onclick = close;
    head.append(el('span', 'mono', `${s.ds}@${s.name}`), x);
    box.appendChild(head);
  }
  const dl = el('dl', 'kv');
  const line = (key, ...nodes) => { const dd = el('dd'); dd.append(...nodes); dl.append(el('dt', '', T(key)), dd); return dd; };
  // the row says when it was made; under the strip the panel does
  line('panel.from', p.from + (close && s.t ? ` · ${fmt.date(s.t)} · ${fmt.relative(s.t)}` : ''));
  if (p.goes) line('panel.goes', p.goes);
  if (p.parts.length) {
    const dd = line('panel.in');
    p.parts.forEach(([text, tip], i) => {
      const x = el('span', '', text);
      if (tip) x.title = tip;
      dd.append(...(i ? [' · '] : []), x);
    });
    if (p.without) dd.appendChild(el('div', 'sp-without', p.without));
  }
  if (p.note) line('panel.note', noteField(s));
  box.appendChild(dl);

  if (p.why.length) {
    const l = el('p', 'sp-panel-why');
    p.why.forEach((w, i) => {
      if (i) l.append(' · ');
      if (w === 'cleanup') { l.appendChild(cleanupWay(s)); return; }
      if (w !== 'backup') { l.append(w); return; }
      const there = Office.desks?.get?.('backup')?.hired;
      const a = el(there ? 'a' : 'span', '', T('panel.backup'));
      if (there) a.href = '#/backup';
      l.appendChild(a);
    });
    box.appendChild(l);
  }
  if (p.files) box.appendChild(el('p', 'sp-panel-why', p.files));
  if (p.acts.length) {
    const row = el('div', 'sp-panel-acts');
    p.acts.forEach((key) => {
      const [text, dots, act] = PANEL_ACTS[key];
      const b = el('button', 'btn small plain' + (key === 'delete' ? ' danger' : ''), T(text) + dots);
      b.type = 'button';
      b.dataset.act = key;
      b.disabled = !Office.agent.running || busy;
      b.onclick = () => act(s);
      row.appendChild(b);
    });
    box.appendChild(row);
  }
  return box;
}

/** The note: one line of the user's own words. «Save» comes with the first change, Enter saves, Escape takes it back */
function noteField(s) {
  const box = el('div', 'sp-note');
  const input = el('input', 'input');
  input.type = 'text';
  input.maxLength = NOTE_MAX;
  input.value = drafts.has(s.id) ? drafts.get(s.id) : s.note || '';
  input.placeholder = T('panel.note_hint');
  input.autocomplete = 'off';
  input.dataset.note = s.id;
  input.dataset.act = 'text';
  input.setAttribute('aria-label', T('panel.note'));
  const save = el('button', 'btn small', T('panel.note_save'));
  save.type = 'button';
  save.dataset.act = 'note';
  save.disabled = !Office.agent.running || busy;
  const sync = () => {
    const changed = input.value !== (s.note || '');
    if (changed) drafts.set(s.id, input.value); else drafts.delete(s.id);
    save.hidden = !changed;
  };
  input.oninput = sync;
  input.onkeydown = (e) => {
    if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); if (!save.hidden && !save.disabled) save.click(); }
    if (e.key === 'Escape' && !save.hidden) { e.stopPropagation(); input.value = s.note || ''; sync(); }
  };
  save.onclick = () => saveNote(s, input.value);
  sync();
  box.append(input, save);
  return box;
}

async function saveNote(s, text) {
  setBusy(true);
  const j = await Office.api.post(`${ID}.note`, { id: s.id, text, seen: seen([s]) });
  setBusy(false);
  if (!j.ok) { failed(j); return; }
  if (drafts.get(s.id) === text) drafts.delete(s.id);      // typed on meanwhile: that stays in the field
  setState(j.state);
  Office.toast(T(text.trim() ? 'panel.note_saved' : 'panel.note_gone'));
}

/** A renamed snapshot keeps its open panel and what was typed */
function panelMoves(from, to) {
  if (opened.delete(from)) opened.add(to);
  for (const [key, id] of marked) if (id === from) marked.set(key, to);
  if (axis.many) axis.many.ids = axis.many.ids.map((id) => (id === from ? to : id));
  if (drafts.has(from)) { drafts.set(to, drafts.get(from)); drafts.delete(from); }
}

function buildRow(s) {
  const row = el('div', 'row unfolds' + (selection.has(s.id) ? ' selected' : '') + (fresh.has(s.id) ? ' new' : '') + (opened.has(s.id) ? ' open' : ''));
  row.dataset.id = s.id;

  const cb = el('input');
  cb.type = 'checkbox';
  cb.dataset.act = 'pick';
  cb.checked = selection.has(s.id);
  cb.disabled = !bulkable(s);
  cb.title = !cb.disabled ? T('select') : deletable(s) ? T('why.single') : whyNot(s);
  cb.setAttribute('aria-label', T('select_one', { name: `${s.ds}@${s.name}` }));
  cb.onchange = () => {
    if (cb.checked) selection.add(s.id); else selection.delete(s.id);
    row.classList.toggle('selected', cb.checked);
    selectionChanged();
  };

  const main = el('div', 'row-main');
  const label = grouping === 'run' ? s.ds : s.name;
  const name = el('div', 'row-name link', label);
  name.tabIndex = 0;
  name.setAttribute('role', 'button');
  name.dataset.act = 'open';
  name.setAttribute('aria-expanded', String(opened.has(s.id)));
  main.appendChild(name);

  const meta = el('div', 'row-meta');
  if (grouping === 'time') meta.appendChild(el('span', 'mono', s.ds));
  if (grouping === 'run' && s.name !== label) meta.appendChild(el('span', 'mono', s.name));
  const when = el('span', '', s.t ? `${fmt.date(s.t)} · ${fmt.relative(s.t)}` : T('time_unknown'));
  if (s.t) when.title = fmt.date(s.t, true);
  meta.appendChild(when);
  const src = source(s);
  const srcChip = el('span', sourceChip(src), src.label);
  if (src.partner) srcChip.title = T(s.partner.gone ? 'partner.left_title' : 'partner.copy_title', { name: s.partner.name || s.partner.id || '' });
  meta.appendChild(srcChip);
  if (sharedFor(s).length) {
    const c = el('span', 'chip outline', T('shared.chip'));       // a partner's next transfer builds on it
    c.title = T('shared.title', { names: sharedFor(s).join(', ') });
    meta.appendChild(c);
  }
  if (s.holds && s.holds.length) {
    const c = el('span', 'chip solid', '🔒 ' + T('held'));
    c.title = 'Hold: ' + s.holds.join(', ');
    meta.appendChild(c);
  }
  const fixed = fixedMounts(s);
  if (fixed.length) {
    const c = el('span', 'chip outline', '📌 ' + (usedByBackup(s) ? T('used_by_backup') : T('mounted')));
    c.title = T('mounted_at') + '\n' + fixed.map(mountText).join('\n');
    meta.appendChild(c);
  } else if ((s.mounts || []).length) {
    const c = el('span', 'chip quiet', T('opened'));
    c.title = T('opened_title');
    meta.appendChild(c);
  }
  if (s.clones && s.clones.length) meta.appendChild(el('span', 'chip', T('has_clones')));
  if (s.fs === 'btrfs' && s.readonly === false) meta.appendChild(el('span', 'chip', T('writable')));
  if (s.detected === 'mount') {
    const c = el('span', 'chip quiet', '💤 ' + T('disk_asleep'));
    c.title = T('detected_title');
    meta.appendChild(c);
  }
  if (s.asleep) {
    const c = el('span', 'chip quiet', '💤 ' + T('pool_asleep_chip'));
    c.title = asleepTitle(s);
    meta.appendChild(c);
  }
  if (s.fs === 'vm') {
    if (s.description) meta.appendChild(el('span', 'note', `«${s.description}»`));
    if (s.active) {
      const c = el('span', 'chip accent', T('vm_current'));
      c.title = T('vm_current_title');
      meta.appendChild(c);
    }
    if (s.orphaned) {
      const c = el('span', 'chip warn', T('vm_gone'));
      c.title = T('vm_gone_title');
      meta.appendChild(c);
      if (s.unlistable) meta.appendChild(el('span', 'chip quiet', T('vm_nothing_left')));
      else if ((s.left || []).length) {
        const l = el('span', 'chip outline', T('vm_left_chip'));
        l.title = leftText(s.left);
        meta.appendChild(l);
      }
    }
  }
  if (s.note) meta.appendChild(el('span', 'note', `«${s.note}»`));
  if (s.used !== null && s.used !== undefined) meta.appendChild(el('span', 'narrow-only', T('used_short', { size: fmt.size(s.used) })));
  main.appendChild(meta);

  const figures = el('div', 'figures');
  if (s.used !== null && s.used !== undefined) {
    figures.append(el('b', '', fmt.size(s.used)), el('span', '', T('used')));
    figures.title = T('figures_title');
  }
  if (s.refer !== null && s.refer !== undefined) figures.append(el('b', '', fmt.size(s.refer)), el('span', '', T('data')));
  if (s.overlay !== null && s.overlay !== undefined) {
    figures.append(el('b', '', fmt.size(s.overlay)), el('span', '', T('overlay')));
    figures.title = T('overlay_title');
  }

  const more = el('button', 'more', '⋯');
  more.type = 'button';
  more.setAttribute('aria-label', T('actions'));
  more.dataset.act = 'more';
  more.disabled = !rowMenu(s).length;      // Docker's layers, a VM's entry: the row itself says all there is
  more.onclick = (e) => { e.stopPropagation(); Office.menu(e, rowMenu(s)); };
  row.oncontextmenu = (e) => {
    if (more.disabled || e.target.closest('.sp-panel')) return;
    e.preventDefault();
    Office.menu(e, rowMenu(s));
  };

  row.append(cb, main, figures, more);
  if (opened.has(s.id)) row.appendChild(panelBox(s));
  // a click anywhere on the row — but on its own controls — unfolds its panel
  const toggle = () => Office.keepInPlace(row, () => {
    const on = !opened.has(s.id);
    if (on) opened.add(s.id); else opened.delete(s.id);
    const strip = on && [...marked].find(([, id]) => id === s.id);
    if (strip) { marked.delete(strip[0]); renderList(); return; }      // it was open under the strip: here now
    row.classList.toggle('open', on);
    name.setAttribute('aria-expanded', String(on));
    if (on) row.appendChild(panelBox(s)); else row.querySelector('.sp-panel')?.remove();
  });
  row.onclick = (e) => {
    if (e.target.closest('button, a, input, select, textarea, label, .sp-panel, [data-own]')) return;
    if (String(window.getSelection ? window.getSelection() : '').length) return;      // selecting text
    toggle();
  };
  name.onkeydown = (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } };
  return row;
}

function rowMenu(s) {
  const on = Office.agent.running && !busy;
  const items = [];
  if (bulkable(s)) {
    items.push({ text: selection.has(s.id) ? T('deselect') : T('select'), act: () => {
      if (selection.has(s.id)) selection.delete(s.id); else selection.add(s.id);
      renderList();
    } });
  }
  // a btrfs snapshot is a plain folder: its path may be copied. A ZFS snapshot's path under .zfs is never offered — every
  // look into it mounts the snapshot (and that mount is what a later rename trips over); files come back with Mr. Restori
  if (s.fs === 'btrfs' && s.path) items.push({ text: Office.t('common.copy_path'), act: () => Office.copy(s.path) });
  if (partnerLocked(s)) {
    items.push({ text: T('partner.hands_off'), disabled: true });       // never renamed, held or unmounted by her
    if (deletable(s)) {
      items.push({ separator: true });
      items.push({ text: T('delete') + '…', kind: 'danger', act: () => askDelete([s]), disabled: !on });      // one at a time, its note and tick in the dialog
    } else if (partnerDel(s) && whyNot(s)) {
      items.push({ separator: true });
      items.push({ text: whyNot(s), disabled: true });
    }
    return items;
  }
  if (filesOf(s)) items.push({ text: T('files_back') + '…', act: () => filesBack(s) });
  const lane = laneOf(s);
  if (s.fs === 'zfs' && !s.docker) {
    if (ourHold(s)) items.push({ text: T('release'), act: () => hold(s, false), disabled: !on });
    else if (s.holds && s.holds.length) items.push({ text: T('held_by', { holds: s.holds.join(', ') }), disabled: true });
    else if (lane !== 'backup') items.push({ text: T('hold'), act: () => hold(s, true), disabled: !on });      // never a hold of hers on one of his
  }
  if (fixedMounts(s).length) {
    const locked = usedByBackup(s);
    items.push({ text: locked ? T('unmount_locked') : T('unmount') + '…', act: () => askUnmount(s), disabled: !on || locked });
  }
  if (s.unlistable) {
    items.push({ separator: true });
    items.push({ text: T('unlist') + '…', act: () => askUnlist(s.ds), disabled: !on });
  }
  if ((s.fs === 'zfs' || s.fs === 'btrfs') && !s.docker && lane === 'hers') {      // only her own are renamed
    const mounted = fixedMounts(s).length > 0;
    items.push({ text: mounted ? T('rename_mounted') : T('rename') + '…', act: () => renameDialog(s), disabled: !on || mounted });
  }
  if (lane === 'backup') items.push({ text: T('lane.backup'), disabled: true });
  else if ((lane === 'tool' || lane === 'unknown' || lane === 'partner') && !s.docker) items.push({ text: T('lane.foreign'), disabled: true });
  if (deletable(s)) {
    items.push({ separator: true });
    items.push({ text: T('delete') + '…', kind: 'danger', act: () => askDelete([s]), disabled: !on });
  } else if (engineStays(s)) {
    items.push({ separator: true });
    items.push({ text: whyNot(s), disabled: true });
  }
  return items;
}

// ------------------------------------------------------------------ selection
function selectionChanged() {
  if (!view) return;
  const vis = onPage(filtered()).filter(bulkable);
  const n = selection.size;
  view.all.title = grouping === 'axis' ? T('axis.all_title') : '';
  view.allLabel.textContent = n === 0 ? Office.t('common.all') : T('selected', { n });
  view.allBox.disabled = !vis.length;
  view.allBox.checked = vis.length > 0 && vis.every((s) => selection.has(s.id));
  view.allBox.indeterminate = !view.allBox.checked && vis.some((s) => selection.has(s.id));
  for (const r of groupRefs) {
    const inside = r.removable.filter((s) => selection.has(s.id)).length;
    r.cb.checked = inside > 0 && inside === r.removable.length;
    r.cb.indeterminate = inside > 0 && inside < r.removable.length;
  }
  axis.lanes.forEach((l) => l.paint());
  clearTimeout(estimateTimer);
  if (!n) { Office.selbar(null); return; }
  const bar = Office.selbar({
    title: T('selected_title', { n }),
    sub: Office.agent.running ? T('estimating') : '',
    buttons: [
      { text: T('clear'), kind: 'plain', act: () => { selection.clear(); renderList(); } },
      { text: T('delete'), kind: 'danger', act: () => askDelete([...selection].map((id) => index.get(id))), disabled: !Office.agent.running || busy },
    ],
  });
  if (Office.agent.running) estimateTimer = setTimeout(() => estimateBar(bar.sub), 300);
}

async function estimateBar(sub) {
  const no = ++estimateNo;
  const j = await estimate([...selection]);
  if (no !== estimateNo) return;
  sub.textContent = sizeKnown(j, selection.size) ? reclaimText(j) : '';      // not known: no line at all, never «frees about –»
}

async function estimate(ids) {
  const j = await Office.api.post(`${ID}.estimate`, { ids });
  return j.ok ? j : null;
}

/** Does the estimate say a size at all? (No answer, no number, or none of the n could be estimated: no.) */
function sizeKnown(j, n) {
  return !!j && typeof j.bytes === 'number' && Number.isFinite(j.bytes) && ((j.unknown || 0) + (j.asleep || 0) + (j.failed || 0)) < n;
}

function reclaimText(j) {
  let s = T('frees', { size: fmt.size(j.bytes) });
  if (j.unknown) s += ' ' + T('frees_unknown', { n: j.unknown });
  if (j.asleep) s += ' — ' + T('delete.asleep_unknown', { n: j.asleep });
  return s;
}

// ------------------------------------------------------------------ actions
function setBusy(on, button) {
  if (on) focusWas = focusAt();      // a control switched off meanwhile loses the keyboard: back to it afterwards
  busy = on;
  if (button) button.classList.toggle('running', on);
  buttons();
  if (!on) { focusBack(focusWas); focusWas = null; }
}

function failed(j) { Office.toast(Office.errorText(j.error, ID), true); }

async function scan(wake) {
  if (busy) return;
  setBusy(true, view && view.scanBtn);
  reading = !!wake;
  if (view) drawTiles();
  const sleeping = sleepingParts();
  if (wake && sleeping.length) Office.toast(T('waking', { names: sleeping.join(', ') }));
  const j = await Office.api.post(`${ID}.scan`, { wake: !!wake });
  reading = false;
  setBusy(false, view && view.scanBtn);
  if (view) { view.wake.checked = false; view.wakeSync(); }
  if (!j.ok) { if (view) drawTiles(); failed(j); return; }
  fresh = new Set(j.new || []);
  setState(j.state);
  setTimeout(() => fresh.clear(), 4000);
  const parts = [T('scan_done', { n: visible().length })];
  const n = (j.new || []).length, gone = (j.gone || []).length;
  if (n) parts.push(T('scan_new', { n }));
  if (gone) parts.push(T('scan_gone', { n: gone }));
  if (!n && !gone) parts.push(T('scan_same'));
  // read with «wake»: what slept before — still asleep (ZFS often answers from memory) or woken up for it (the agent's
  // `slept`, from disks.ini after the read; an older agent sends none). n: the sleeping disks, for «the disk(s)»
  const slept = Array.isArray(j.slept) ? j.slept.filter((x) => x && typeof x.name === 'string') : [];
  for (const [key, pick] of [['scan_read_woke', (x) => !x.asleep], ['scan_read_asleep_zfs', (x) => x.asleep && x.fs === 'zfs'], ['scan_read_asleep', (x) => x.asleep && x.fs !== 'zfs']]) {
    const l = slept.filter(pick);
    if (l.length) parts.push(T(key, { names: l.map((x) => x.name).join(', '), n: l.reduce((t, x) => t + (x.disks > 0 ? x.disks : 1), 0) }));
  }
  const asleep = (state.btrfs?.devices || []).filter((d) => d.asleep).length;
  if (asleep && !wake) parts.push(T('scan_skipped', { n: asleep }));
  const pools = poolsAsleep().length;
  if (pools && !wake) parts.push(T('scan_pools_kept', { n: pools }));
  Office.toast(parts.join(' · '));
}

/** A snapshot on a sleeping pool: the action would wake the pool — asked first, never done on her own */
function askWakeFor(s, what, go) {
  const box = el('div');
  box.appendChild(el('p', '', T('wake_for.text', { name: `${s.ds}@${s.name}`, pool: s.pool })));
  box.appendChild(el('p', 'callout', T('wake_for.note')));
  const d = Office.dialog({
    title: T('wake_for.title', { pool: s.pool }),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('wake_for.confirm', { what }), kind: '', act: () => { setTimeout(go, 0); } },
    ],
  });
  d.buttons[0].focus();
}

async function hold(s, on, wake) {
  s = await freshSnap(s);
  if (!s) return;
  if (s.asleep && !wake) { askWakeFor(s, on ? T('hold') : T('release'), () => hold(s, on, true)); return; }
  setBusy(true);
  const j = await Office.api.post(`${ID}.${on ? 'hold' : 'release'}`, { id: s.id, wake: !!wake, seen: seen([s]) });
  setBusy(false);
  if (!j.ok) { failed(j); return; }
  setState(j.state);
  Office.toast(on ? T('held_done', { name: s.name }) : T('released_done', { name: s.name }));
}

async function renameDialog(s, suggestion) {
  s = await freshSnap(s);
  if (!s) return;
  const box = el('div');
  const field = el('div', 'field');
  const label = el('label', '', T('rename.new_name'));
  const input = el('input', 'input mono');
  input.value = suggestion || s.name;
  input.id = 'snapshot-rename';
  label.htmlFor = input.id;
  input.autocomplete = 'off';
  input.spellcheck = false;
  const hint = el('small', '', T('rename.hint', { ds: s.ds }));
  field.append(label, input, hint);
  box.appendChild(field);
  // one of a schedule's: under another name the schedule no longer counts it — and never thins it out
  if (s.src && s.src.by === 'plan') box.appendChild(el('p', 'callout', T('rename.plan_note')));
  // on a sleeping pool: renaming wakes it — only with the box ticked (never on her own)
  let wakeBox = null;
  if (s.asleep) {
    const c = el('div', 'callout warn');
    c.appendChild(el('p', '', T('rename.asleep', { ds: s.ds, pool: s.pool })));
    wakeBox = check(T('rename.wake', { pool: s.pool }), T('wake_for.note'));
    c.appendChild(wakeBox.label);
    box.appendChild(c);
  }
  const d = Office.dialog({
    title: T('rename.title'),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('rename'), kind: '', act: async () => {
        const name = input.value.trim();
        if (!NAME_RULE.test(name)) { hint.className = 'missing'; input.focus(); return false; }
        if (name === s.name) return true;
        if (wakeBox && !wakeBox.input.checked) return false;
        setBusy(true);
        const j = await Office.api.post(`${ID}.rename`, { id: s.id, name, wake: !!(wakeBox && wakeBox.input.checked), seen: seen([s]) });
        setBusy(false);
        if (!j.ok) { failed(j); return false; }
        if (j.id) { fresh = new Set([j.id]); panelMoves(s.id, j.id); }
        setState(j.state);
        setTimeout(() => fresh.clear(), 4000);
        Office.toast(T('rename.done', { name }));
        return true;
      } },
    ],
  });
  if (wakeBox) {
    d.buttons[1].disabled = true;
    wakeBox.input.onchange = () => { d.buttons[1].disabled = !wakeBox.input.checked; };
  }
}

/**
 * One snapshot: deleted at once, as before — with a line saying whose it is when it isn't hers. Several: only her own, as a
 * job in the background (the agent's snapshot.bulk_delete; at most BULK_MAX) — what isn't hers or is mounted is left out
 * and counted, it goes one at a time.
 */
async function askDelete(picked) {
  const bulk = picked.length > 1;
  const now = bulk ? (await Office.freshState(ID)) && picked.map((s) => index.get(s.id)) : [await freshSnap(picked[0])];
  if (!now) return;
  const all = now.filter((s, i) => s && !isOther(s, picked[i]));
  const list = bulk ? all.filter((s) => bulkable(s) && !fixedMounts(s).length) : all.filter(deletable);
  const left = all.length - list.length;
  if (!list.length) { if (left) Office.toast(T('delete.none_mine'), true); return; }
  const n = list.length;
  const box = el('div');
  box.appendChild(el('p', '', T('delete.intro', { n })));
  const ul = el('ul', 'shortlist');
  list.slice(0, 300).forEach((s) => {
    const li = el('li', '', `${s.ds}@${s.name}`);
    li.appendChild(el('span', '', fmt.date(s.t)));
    ul.appendChild(li);
  });
  if (n > 300) ul.appendChild(el('li', '', T('delete.more', { n: n - 300 })));
  box.appendChild(ul);

  const reclaim = el('p', 'reclaim');
  reclaim.append(el('span', '', T('delete.estimating')));
  box.appendChild(reclaim);

  // a partner's copy: its note and a tick; the one a partner's next transfer builds on: what follows — both say so to the agent (partner_ok)
  let partnerBox = null;
  let partnerOk = false;
  if (!bulk && partnerLocked(list[0])) {
    const name = list[0].partner.name || list[0].partner.id || '';
    const c = el('div', 'callout warn');
    c.appendChild(el('p', '', T('delete.partner_line', { name }) + (list[0].src && list[0].src.newest ? ' ' + T('delete.partner_newest', { name }) : '')));
    partnerBox = check(T('delete.partner_tick'));
    c.appendChild(partnerBox.label);
    box.appendChild(c);
    partnerOk = true;
  } else if (!bulk) {
    // whose it is, said once and plainly — her own need no line
    const lane = laneOf(list[0]);
    const shared = sharedFor(list[0]);
    if (shared.length) {
      // asked of this server alone (the engine's bookmark of it): never of the partner, never of a sleeping pool
      const j = await Office.api.post(`${ID}.base`, { id: list[0].id, seen: seen(list) });
      const said = new Map(((j.ok && j.partners) || []).map((x) => [x.name, x.bookmark]));
      // with the bookmark nothing follows for that partner: a plain line. Red only for «everything anew» and «not checked»
      const calm = [];
      const warn = el('div', 'callout warn');
      shared.forEach((name) => {
        const mark = said.has(name) ? said.get(name) : null;
        const text = T('delete.shared_line', { name }) + ' ' + T(mark === true ? 'delete.shared_mark' : mark === false ? 'delete.shared_anew' : 'delete.shared_unknown');
        if (mark === true) calm.push(el('p', 'callout', text));
        else warn.appendChild(el('p', '', text));
      });
      if (warn.firstChild) box.appendChild(warn);
      calm.forEach((c) => box.appendChild(c));
      partnerOk = true;
    }
    if (lane === 'backup') box.appendChild(el('p', 'callout warn', T('delete.backup_line')));
    else if (lane === 'tool') box.appendChild(el('p', 'callout warn', T('delete.tool_line', { tool: source(list[0]).label })));
    else if (lane !== 'hers') box.appendChild(el('p', 'callout warn', T('delete.unknown_line')));
  } else {
    if (left) box.appendChild(el('p', 'callout', T('delete.bulk_left', { n: left })));
    if (n > BULK_MAX) box.appendChild(el('p', 'callout warn', T('delete.bulk_max', { max: BULK_MAX })));
    else box.appendChild(el('p', 'callout', T('delete.bulk_note')));
  }

  const mounted = list.filter((s) => fixedMounts(s).length);
  if (mounted.length) {
    const c = el('div', 'callout warn');
    c.append(el('strong', '', T('delete.mounted', { n: mounted.length })), ' ', T('delete.mounted_text'));
    const mu = el('ul', 'shortlist');
    mu.style.margin = '8px 0 0';
    mounted.forEach((s) => fixedMounts(s).forEach((m) => mu.appendChild(el('li', '', mountText(m)))));
    c.appendChild(mu);
    box.appendChild(c);
  }
  // on a sleeping pool: deleting wakes it — only with the box ticked; unticked, those stay and the rest goes
  const sleeping = list.filter((s) => s.asleep);
  let wakeBox = null;
  if (sleeping.length) {
    const pools = [...new Set(sleeping.map((s) => s.pool))].join(', ');
    const c = el('div', 'callout warn');
    c.append(el('strong', '', T('delete.asleep', { n: sleeping.length, pools })), ' ', T('delete.asleep_text'));
    wakeBox = check(T('delete.wake', { pools }), T('wake_for.note'));
    wakeBox.label.style.margin = '8px 0 0';
    c.appendChild(wakeBox.label);
    box.appendChild(c);
  }
  const chosen = () => (wakeBox && wakeBox.input.checked ? list : list.filter((s) => !s.asleep));
  if (!partnerBox) box.appendChild(el('p', 'callout', T('delete.note')));      // a partner's copy: its own line says what goes, for good

  const label = () => { const k = chosen().length; return mounted.length ? T('delete.unmount_and_delete', { n: k }) : T('delete.confirm', { n: k }); };
  const d = Office.dialog({
    title: T('delete.title', { n }),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: label(), kind: 'danger',
        act: () => {
          const l = chosen();
          if (!l.length || (bulk && l.length > BULK_MAX)) return false;
          const wake = !!(wakeBox && wakeBox.input.checked);
          // several: the job — an agent that doesn't know it yet (its state carries no `bulk`) deletes them as before
          if (bulk && state && state.bulk !== undefined) bulkStart(l, wake);
          else remove(l.map((s) => s.id), mounted.length > 0, wake, false, seen(l), partnerOk);
          return true;
        } },
    ],
  });
  d.buttons[0].focus();   // safe default: Enter cancels
  const usable = () => chosen().length > 0 && !(bulk && chosen().length > BULK_MAX) && (!partnerBox || partnerBox.input.checked);
  d.buttons[1].disabled = !usable();
  if (wakeBox) {
    wakeBox.input.onchange = () => { d.buttons[1].textContent = label(); d.buttons[1].disabled = !usable(); };
  }
  if (partnerBox) partnerBox.input.onchange = () => { d.buttons[1].disabled = !usable(); };

  estimate(list.map((s) => s.id)).then((j) => {
    reclaim.innerHTML = '';
    if (!sizeKnown(j, list.length)) { reclaim.remove(); return; }      // not known: the line is left out
    reclaim.append(T('delete.frees_before'), ' ', el('b', '', fmt.size(j.bytes)), ' ', T('delete.frees_after'));
    if (j.unknown) reclaim.append(el('span', '', ' — ' + T('delete.btrfs_unknown', { n: j.unknown })));
    if (j.asleep) reclaim.append(el('span', '', ' — ' + T('delete.asleep_unknown', { n: j.asleep })));
  });
}

// ------------------------------------------------------------------ several at once: the job
async function bulkStart(list, wake) {
  setBusy(true);
  const j = await Office.api.post(`${ID}.bulk_delete`, { ids: list.map((s) => s.id), wake: !!wake, seen: seen(list) });
  setBusy(false);
  if (!j.ok) { failed(j); return; }
  selection.clear();
  setState(j.state);
  Office.toast(T('bulk.started', { n: list.length }));
}

/** While her state says a job is at work: its status asked every two seconds (no scan), the line drawn anew; ended → a fresh look */
function bulkWatch() {
  if (bulkTimer || !view || !state || !state.bulk || !state.bulk.running) return;
  bulkTimer = setTimeout(async () => {
    bulkTimer = null;
    if (!view || !state) return;
    const j = await Office.api.post(`${ID}.bulk_status`, {});
    if (!view || !state) return;
    if (j.ok && j.bulk && j.bulk.running) { state.bulk = j.bulk; renderBulk(); bulkWatch(); return; }
    if (j.ok) { await load(true); return; }                    // ended: her list as it is now, with the result
    bulkWatch();                                               // the messenger away for a moment: asked again
  }, BULK_LOOK_MS);
}

/** The job's line above her list: at work («12 of 23», the wave), or how it ended — with what stayed and «OK» to put it away */
function renderBulk() {
  if (!view) return;
  const b = state && state.bulk;
  view.bulk.innerHTML = '';
  view.bulk.hidden = !b;
  if (!b) return;
  const total = b.total || 0;
  // a stop the user asked for is no trouble: plain, like «done» — the warning is for «interrupted», the array stopping, and what couldn't be deleted
  const calm = !b.failed && (b.state === 'done' || (b.state === 'stopped' && b.why === 'user'));
  const c = el('div', 'callout sp-bulk' + (b.running ? ' running' : calm ? '' : ' warn'));
  if (b.running) {
    c.append(el('span', 'spin'), el('span', '', T('bulk.running', { n: total, done: b.done || 0 })));
    // the way out: it ends before its next piece — what it had done is said then
    const stop = el('button', 'btn plain small', T(b.stopping ? 'bulk.stopping' : 'bulk.stop'));
    stop.type = 'button';
    stop.disabled = !!b.stopping || !Office.agent.running;
    stop.onclick = async () => {
      stop.disabled = true;
      const j = await Office.api.post(`${ID}.bulk_stop`, {});
      if (!j.ok) { failed(j); stop.disabled = false; return; }
      if (state && j.bulk !== undefined) { state.bulk = j.bulk; renderBulk(); }
    };
    const acts = el('span', 'sp-bulk-acts');
    acts.appendChild(stop);
    c.append(acts, el('small', '', T('bulk.running_note')));
    view.bulk.appendChild(c);
    return;
  }
  const text = b.state === 'done'
    ? (b.failed ? T('bulk.done_partly', { n: total, deleted: b.deleted || 0, failed: b.failed }) : T('bulk.done', { n: b.deleted || 0 }))
    : T(b.state === 'stopped' ? (b.why === 'user' ? 'bulk.stopped_user' : 'bulk.stopped') : 'bulk.interrupted', { n: total, done: b.done || 0, deleted: b.deleted || 0 });
  c.appendChild(el('span', '', text));
  const acts = el('span', 'sp-bulk-acts');
  if ((b.failures || []).length) {
    const why = el('button', 'btn plain small', T('bulk.why'));
    why.type = 'button';
    why.onclick = () => Office.showErrors(T('delete.partly'), b.failures, ID);
    acts.appendChild(why);
  }
  const ok = el('button', 'btn plain small', T('bulk.ok'));
  ok.type = 'button';
  ok.disabled = !Office.agent.running || busy;
  ok.onclick = async () => {
    const j = await Office.api.post(`${ID}.bulk_clear`, {});
    if (!j.ok) { failed(j); return; }
    setState(j.state);
  };
  acts.appendChild(ok);
  c.appendChild(acts);
  view.bulk.appendChild(c);
}

async function remove(ids, unmount, wake, free, shown, partnerOk) {
  setBusy(true);
  Office.toast(T('deleting', { n: ids.length }));
  // free: the automounts ZFS can't drop itself (inside a container or process, or one it called busy) are unmounted first
  // partner_ok: the dialog showed a partner's copy with its tick, or what follows for a partner's next transfer
  const j = await Office.api.post(free ? `${ID}.free_mounts` : `${ID}.delete`,
    { ids, wake: !!wake, seen: shown, ...(free ? {} : { unmount: !!unmount }), ...(partnerOk && !free ? { partner_ok: true } : {}) });
  setBusy(false);
  if (!j.ok) { failed(j); return; }
  (j.deleted || []).forEach((id) => selection.delete(id));
  setState(j.state);
  const n = (j.deleted || []).length;
  if (n) Office.toast(T('deleted', { n }));
  const failures = j.failures || [];
  if (!failures.length) return;
  const title = n ? T('delete.partly') : T('delete.failed');
  // «dataset is busy» where she can see the mount: listed as the others, and «Free and delete…» for those
  const freeable = free ? [] : failures.filter((f) => f.free && typeof f.id === 'string');
  if (!freeable.length) { Office.showErrors(title, failures, ID); return; }
  const box = el('div');
  const ul = el('ul', 'shortlist');
  failures.forEach((e) => ul.appendChild(el('li', 'error', Office.errorText(e, ID))));
  box.appendChild(ul);
  Office.dialog({
    title,
    body: box,
    buttons: [
      { text: Office.t('common.close') },
      { text: T('free.button'), kind: 'danger', act: () => { askFree(freeable, wake, shown); return true; } },
    ],
  });
}

/** «Free and delete…»: names where each one hangs and what happens, then deletes them with free_mounts */
async function askFree(freeable, wake, shown) {
  if (!(await Office.freshState(ID))) return;
  const list = freeable.filter((f) => index.has(f.id));
  if (!list.length) return;
  const n = list.length;
  const box = el('div');
  box.appendChild(el('p', '', T('free.intro', { n })));
  const ul = el('ul', 'shortlist');
  list.forEach((f) => {
    const li = el('li', '', f.params.name);
    const p = f.params;
    li.appendChild(el('span', '', f.key === 'busy_in_container' ? T('free.in_container', { container: p.container, path: p.path })
      : f.key === 'busy_in_process' ? T('free.in_process', { comm: p.comm, pid: p.pid, path: p.path }) : T('free.on_host', { path: p.path })));
    ul.appendChild(li);
  });
  box.appendChild(ul);
  box.appendChild(el('p', 'callout', T('free.note')));
  const d = Office.dialog({
    title: T('free.title'),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('free.confirm', { n }), kind: 'danger', act: () => { remove(list.map((f) => f.id), false, wake, true, shown); return true; } },
    ],
  });
  d.buttons[0].focus();   // safe default: Enter cancels
}

async function askUnmount(s) {
  s = await freshSnap(s);
  if (!s) return;
  const box = el('div');
  box.appendChild(el('p', '', T('unmount.intro', { name: `${s.ds}@${s.name}` })));
  const ul = el('ul', 'shortlist');
  fixedMounts(s).forEach((m) => {
    const li = el('li', '', m.path);
    li.appendChild(el('span', '', m.kind === 'overlay' ? T('mount.overlay') : m.backup ? T('mount.by_backup') : ''));
    ul.appendChild(li);
  });
  box.appendChild(ul);
  box.appendChild(el('p', 'callout', T('unmount.note')));
  if (s.asleep) box.appendChild(el('p', 'callout warn', T('unmount.asleep', { pool: s.pool }) + ' ' + T('wake_for.note')));
  Office.dialog({
    title: T('unmount'),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: s.asleep ? T('unmount.wake') : T('unmount'), kind: '', act: async () => {
        setBusy(true);
        const j = await Office.api.post(`${ID}.unmount`, { id: s.id, wake: !!s.asleep, seen: seen([s]) });
        setBusy(false);
        if (!j.ok) { failed(j); return false; }
        setState(j.state);
        const n = (j.unmounted || []).length;
        Office.toast(n === 1 ? T('unmount.done_one', { path: j.unmounted[0] }) : T('unmount.done', { n }));
        return true;
      } },
    ],
  });
}

// ------------------------------------------------------------------ new snapshot
// ------------------------------------------------------------------ schedules
const WEEKDAYS = [1, 2, 3, 4, 5, 6, 0];

/** cron → what the dialog shows: hourly at :MM, daily at HH:MM, weekly on D at HH:MM, or the expression itself */
function planEvery(cron) {
  const p = (cron || '').trim().split(/\s+/);
  const num = (x) => /^\d+$/.test(x);
  if (p.length === 5 && num(p[0]) && p[1] === '*' && p[2] === '*' && p[3] === '*' && p[4] === '*') return { kind: 'hourly', minute: +p[0] };
  if (p.length === 5 && num(p[0]) && num(p[1]) && p[2] === '*' && p[3] === '*' && p[4] === '*') return { kind: 'daily', h: +p[1], m: +p[0] };
  if (p.length === 5 && num(p[0]) && num(p[1]) && p[2] === '*' && p[3] === '*' && /^[0-7]$/.test(p[4])) return { kind: 'weekly', h: +p[1], m: +p[0], dow: +p[4] % 7 };
  return { kind: 'custom', cron: cron || '' };
}

/** Her schedules — folded until the card «Schedules» opens them; none yet: her suggestion as a button */
function renderPlans() {
  const box = view.plans;
  box.innerHTML = '';
  const info = state?.plans || { plans: [] };
  const add = el('button', 'btn small', T('plan.new'));
  add.type = 'button';
  add.disabled = !Office.agent.running;
  add.onclick = () => planDialog(null);
  box.appendChild(Office.sectionHead(T('plans'), T('plans_sub'), add, { place: 'plans' }));
  const plans = info.plans || [];
  if (!plans.length) {
    const p = el('p', 'empty sp-plans-empty', T('plan.none') + ' ');
    const b = el('button', 'btn small', T('plan.suggest'));
    b.type = 'button';
    b.disabled = !Office.agent.running || !state;
    b.onclick = () => planDialog(null, suggestion());
    p.appendChild(b);
    box.appendChild(p);
    return;
  }
  const list = el('div', 'box');
  plans.forEach((p) => list.appendChild(planRow(p)));
  box.appendChild(list);
  if (runnerOff()) box.appendChild(el('p', 'callout warn', T('plan.runner_off')));
}

function planRow(p) {
  const row = Office.place(`plan:${p.id}`, el('div', 'row nocheck unfolds sp-plan' + (p.enabled ? '' : ' paused')));
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', '⏱ ' + p.label));
  const meta = el('div', 'row-meta');
  if (!p.enabled) meta.appendChild(el('span', 'chip quiet', T('plan.paused')));
  meta.appendChild(el('span', '', fmt.cron(p.cron)));
  meta.appendChild(el('span', '', T('plan.keeps', { n: p.keep }) + (p.max_days ? ' · ' + T('plan.max_days', { n: p.max_days }) : '')));
  meta.appendChild(el('span', '', p.targets.map((t) => t.replace(/^(zfs|btrfs):/, '')).join(', ') + (p.recursive ? ' ' + T('plan.with_children') : '')));
  const gone = Object.keys(p.gone || {});        // targets the runs can't find any more (since when), told once
  if (gone.length) {
    const chip = el('span', 'chip warn', T('plan.gone'));
    chip.title = T('plan.gone_title', { targets: gone.map((t) => t.replace(/^(zfs|btrfs):/, '')).join(', '), since: fmt.date(Math.min(...gone.map((t) => p.gone[t]))) });
    meta.appendChild(chip);
  }
  main.appendChild(meta);
  const when = el('div', 'row-meta');
  if (p.enabled && p.next && !runnerOff()) when.appendChild(el('span', '', T('plan.next', { when: fmt.relative(p.next) })));
  if (p.result) {
    const chip = el('span', 'chip ' + ({ ok: 'ok', skipped: 'quiet', gone: 'quiet', partly: 'warn', failed: 'danger' }[p.result] || ''), T('plan.result.' + p.result));
    const lines = [T('plan.last', { when: fmt.date(p.last_run) }), T('plan.made', { created: p.created, deleted: p.deleted })];
    if ((p.skipped || []).length) lines.push(T('plan.skipped', { targets: p.skipped.map((t) => t.replace(/^(zfs|btrfs):/, '')).join(', ') }));
    (p.detail || []).forEach((f) => lines.push(Office.errorText(f, ID)));
    chip.title = lines.join('\n');
    when.append(chip, el('span', '', T('plan.last', { when: fmt.relative(p.last_run) })));
  }
  main.appendChild(when);
  row.appendChild(main);
  const fig = el('div', 'figures');
  fig.append(el('b', '', String(p.count)), el('span', '', T('plan.snapshots')), el('b', '', p.bytes ? fmt.size(p.bytes) : '–'), el('span', '', ''));
  row.appendChild(fig);
  const more = el('button', 'more', '⋯');
  more.type = 'button';
  more.setAttribute('aria-label', T('actions'));
  more.onclick = (e) => { e.stopPropagation(); Office.menu(e, planMenu(p)); };
  row.appendChild(more);
  row.onclick = (e) => { if (!e.target.closest('button, a, [data-own]')) planDialog(p); };
  row.oncontextmenu = (e) => { e.preventDefault(); Office.menu(e, planMenu(p)); };
  return row;
}

function planMenu(p) {
  const ok = Office.agent.running;
  return [
    { text: T('plan.edit'), act: ok ? () => planDialog(p) : null },
    { text: T('plan.run_now'), act: ok ? () => planRunNow(p) : null },
    { text: p.enabled ? T('plan.pause') : T('plan.resume'), act: ok ? () => planToggle(p) : null },
    { separator: true },
    { text: T('plan.delete'), act: ok ? () => planDelete(p) : null, kind: 'danger' },
  ];
}

async function planRunNow(p) {
  p = await freshPlan(p);
  if (!p) return;
  Office.toast(T('plan.running', { name: p.label }));
  const j = await Office.api.post(`${ID}.plan_run`, { id: p.id });
  if (!j.ok) { failed(j); return; }
  setState(j.state);
  const r = j.result || {};
  if ((r.detail || []).length) Office.showErrors(T('plan.result.' + r.result), r.detail, ID);
  else Office.toast(T('plan.made', { created: r.created || 0, deleted: r.deleted || 0 }));
}

async function planToggle(p) {
  p = await freshPlan(p);
  if (!p) return;
  const j = await Office.api.post(`${ID}.plan_toggle`, { id: p.id, enabled: !p.enabled });
  if (!j.ok) { failed(j); return; }
  setState(j.state);
  Office.toast(p.enabled ? T('plan.paused_now', { name: p.label }) : T('plan.resumed', { name: p.label }));
}

async function planDelete(p) {
  p = await freshPlan(p);
  if (!p) return;
  Office.dialog({
    title: T('plan.delete_title', { name: p.label }),
    body: el('p', '', T('plan.delete_text', { n: p.count })),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('plan.delete'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.plan_delete`, { id: p.id });
        if (!j.ok) { failed(j); return false; }
        setState(j.state);
        return true;
      } },
    ],
  });
}

/**
 * Her suggestion when there is no schedule yet: hourly, 24 kept (the new plan's defaults), of appdata — every appdata
 * dataset she can snapshot (none: the dialog starts without targets)
 */
function suggestion() {
  return { label: T('plan.suggest_label'), targets: targets().filter((v) => v.fs === 'zfs' && /(^|\/)appdata$/.test(v.name || '')).map((v) => v.id) };
}

/** New or changed schedule: what, when, how many to keep; pre: a new one's label and targets (her suggestion) */
async function planDialog(p, pre) {
  p = await freshPlan(p);
  if (p === null || !state) return;     // gone meanwhile (undefined: a new one)
  p = p || null;
  // a target that is gone (the share deleted, the dataset renamed) can't be shown by the picker, so it can't be unticked:
  // the selection starts without it and the dialog says so — the plan loses it when saved (the agent drops it too)
  const have = new Set(targets().map((v) => v.id));
  const gone = p ? p.targets.filter((t) => !have.has(t)) : [];
  const chosen = new Set(p ? p.targets.filter((t) => have.has(t)) : ((pre && pre.targets) || []).filter((t) => have.has(t)));
  const box = el('div', 'sp-plan-form');
  const field = (label, input, hint) => {
    const f = el('div', 'field');
    f.append(el('label', '', label), input);
    if (hint) f.appendChild(el('small', '', hint));
    return f;
  };
  const input = (value, type) => {
    const i = el('input', 'input');
    if (type) i.type = type;
    i.value = value;
    return i;
  };

  const label = input(p ? p.label : (pre && pre.label) || T('plan.default_label'));
  label.maxLength = 40;
  box.appendChild(field(T('plan.label'), label, T('plan.label_hint')));

  // a new schedule: a good start to pick — «often» is two schedules (hourly and daily), «rarely» one; «own»: the fields below
  let preset = 'own';
  const presetNote = el('p', 'callout sp-preset-note');
  let presetSync = () => {};
  if (!p) {
    const f = el('div', 'field sp-presets');
    f.setAttribute('role', 'radiogroup');
    f.appendChild(el('label', '', T('plan.preset.label')));
    ['often', 'rare', 'own'].forEach((k) => {
      const l = el('label', 'sp-preset');
      const r = el('input');
      r.type = 'radio';
      r.name = 'sp-preset';
      r.value = k;
      r.checked = k === preset;
      r.onchange = () => { preset = k; presetSync(); };
      l.append(r, el('span', '', T('plan.preset.' + k)));
      f.appendChild(l);
    });
    box.appendChild(f);
  }

  // when
  const every = planEvery(p ? p.cron : '0 * * * *');
  const kind = el('select', 'picker');
  ['hourly', 'daily', 'weekly', 'custom'].forEach((k) => kind.appendChild(new Option(T('plan.every.' + k), k)));
  kind.value = every.kind;
  const pad = (n) => String(n).padStart(2, '0');
  const minute = input(String(every.minute ?? 0), 'number');
  minute.min = 0;
  minute.max = 59;
  const time = input(every.h !== undefined ? `${pad(every.h)}:${pad(every.m)}` : '03:00', 'time');
  const dow = el('select', 'picker');
  WEEKDAYS.forEach((d) => dow.appendChild(new Option(T('plan.dow.' + d), String(d))));
  dow.value = String(every.dow ?? 0);
  const cron = input(every.cron || (p ? p.cron : '0 */6 * * *'));
  cron.classList.add('mono');
  cron.spellcheck = false;
  const whenRow = el('div', 'sp-when');
  const whenFields = {
    hourly: field(T('plan.at_minute'), minute),
    daily: field(T('plan.at_time'), time),
    weekly: el('div', 'sp-when'),
    custom: field(T('plan.cron'), cron, T('plan.cron_hint')),
  };
  whenFields.weekly.append(field(T('plan.on_day'), dow), field(T('plan.at_time'), time.cloneNode()));
  const weeklyTime = whenFields.weekly.querySelector('input');
  weeklyTime.value = time.value;
  const showWhen = () => {
    whenRow.innerHTML = '';
    whenRow.append(field(T('plan.every_label'), kind), whenFields[kind.value]);
  };
  kind.onchange = showWhen;
  showWhen();
  box.appendChild(whenRow);

  // keep
  const keepRow = el('div', 'sp-when');
  const keep = input(String(p ? p.keep : 24), 'number');
  keep.min = 1;
  keep.max = 1000;
  const days = input(String(p ? p.max_days : 0), 'number');
  days.min = 0;
  days.max = 3650;
  keepRow.append(field(T('plan.keep'), keep, T('plan.keep_hint')), field(T('plan.days'), days, T('plan.days_hint')));
  box.appendChild(keepRow);
  box.appendChild(presetNote);
  presetSync = () => {
    whenRow.hidden = keepRow.hidden = preset !== 'own';
    presetNote.hidden = preset === 'own';
    presetNote.textContent = preset === 'own' ? '' : T('plan.preset.' + preset + '_note');
  };
  presetSync();

  // what
  const recursive = check(T('create.recursive'), T('plan.recursive_hint'));
  recursive.input.checked = p ? !!p.recursive : true;
  // the mover takes files away from what these targets snapshot: said while it is so (the share's own settings)
  const moverBox = el('div', 'sp-mover-warn');
  const moverSync = () => {
    moverBox.innerHTML = '';
    moverHeld(chosen, recursive.input.checked).forEach((m) => moverBox.appendChild(el('p', 'callout',
      T('plan.mover_warn', { n: m.shares.length, shares: m.shares.join(', '), from: m.from, to: m.to }))));
  };
  const picker = targetPicker(chosen, recursive.input, moverSync);
  box.appendChild(picker.field);
  box.appendChild(moverBox);
  if (gone.length) box.appendChild(el('p', 'callout warn', T('plan.gone_left_out', { targets: gone.map((t) => t.replace(/^(zfs|btrfs):/, '')).join(', ') })));
  const asleep = check(T('plan.skip_asleep'), T('plan.skip_asleep_hint'));
  asleep.input.checked = p ? !!p.skip_asleep : true;
  box.append(recursive.label, asleep.label);
  box.appendChild(el('p', 'callout', T('plan.note')));

  const cronOf = () => {
    const [h, m] = (kind.value === 'weekly' ? weeklyTime.value : time.value).split(':').map(Number);
    if (kind.value === 'hourly') return `${Math.min(59, Math.max(0, +minute.value || 0))} * * * *`;
    if (kind.value === 'daily') return `${m} ${h} * * *`;
    if (kind.value === 'weekly') return `${m} ${h} * * ${dow.value}`;
    return cron.value.trim();
  };

  Office.dialog({
    title: p ? T('plan.edit_title', { name: p.label }) : pre && pre.share ? T('plan.new_title_share', { share: pre.share }) : T('plan.new_title'),
    body: box,
    wide: true,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('plan.save'), kind: '', act: async () => {
        if (!chosen.size) { Office.toast(T('plan.need_targets'), true); return false; }
        if (!label.value.trim()) { Office.toast(T('plan.need_label'), true); label.focus(); return false; }
        const base = { id: p ? p.id : '', targets: [...chosen], recursive: recursive.input.checked, skip_asleep: asleep.input.checked };
        const name = label.value.trim();
        // a preset's schedules: hourly at the full hour keeping 24, daily at 03:00 keeping 14 — named after the label
        const hourly = { ...base, label: presetName('hourly_name', name), cron: '0 * * * *', keep: 24, max_days: 0 };
        const daily = { ...base, label: presetName('daily_name', name), cron: '0 3 * * *', keep: 14, max_days: 0 };
        const plans = preset === 'often' ? [hourly, daily] : preset === 'rare' ? [daily]
          : [{ ...base, label: name, cron: cronOf(), keep: +keep.value, max_days: +days.value || 0 }];
        let saved = 0;
        for (const plan of plans) {
          const j = await Office.api.post(`${ID}.plan_save`, { plan });
          if (!j.ok) {
            failed(j);
            if (saved) Office.toast(T('plan.preset.partly', { name: plans[0].label }), true);
            return saved > 0;            // the first one stands: the dialog closes, her list shows it
          }
          saved++;
          setState(j.state);
        }
        Office.toast(T('plan.saved', { when: plans.map((x) => fmt.cron(x.cron)).join(', ') }));
        return true;
      } },
    ],
  });
  picker.draw();
  label.focus();
}

/**
 * Where snapshots go: pools and their datasets, btrfs disks — with a filter,
 * whole pools at once, and what comes along when "recursive" is ticked.
 * Used by "New snapshot" and by the schedules.
 */
function targetPicker(chosen, recursive, onCount) {
  const all = targets();
  const byId = new Map(all.map((v) => [v.id, v]));
  const targetField = el('div', 'field');
  const fhead = el('div', 'field-title');
  const filter = el('input', 'input small');
  filter.type = 'search';
  filter.placeholder = Office.t('common.filter');
  filter.setAttribute('aria-label', T('create.filter'));
  fhead.append(el('span', '', T('create.from')), filter);
  const list = el('div', 'targets');
  targetField.append(fhead, list);


  const below = (v) => all.filter((w) => w.fs === 'zfs' && w.name.startsWith(v.name + '/'));

  function draw() {
    list.innerHTML = '';
    const q = filter.value.trim().toLowerCase();
    const along = new Set();
    if (recursive.checked) {
      for (const id of chosen) {
        const v = byId.get(id);
        if (v && v.fs === 'zfs') below(v).forEach((w) => along.add(w.id));
      }
    }
    const pools = new Map();
    for (const v of all) {
      if (q && !v.name.toLowerCase().includes(q)) continue;
      const key = v.fs === 'btrfs' ? T('array') + ' (btrfs)' : v.pool;
      if (!pools.has(key)) pools.set(key, []);
      pools.get(key).push(v);
    }
    for (const [pool, items] of pools) {
      const ph = el('label', 'target-pool');
      const pcb = el('input');
      pcb.type = 'checkbox';
      const inside = items.filter((v) => chosen.has(v.id)).length;
      pcb.checked = inside === items.length;
      pcb.indeterminate = inside > 0 && inside < items.length;
      pcb.onchange = () => { items.forEach((v) => (pcb.checked ? chosen.add(v.id) : chosen.delete(v.id))); draw(); };
      ph.append(pcb, pool, el('small', '', items[0].fs === 'btrfs' ? T('create.whole_disks') : T('create.pool')));
      list.appendChild(ph);
      for (const v of items) {
        const row = el('label', 'target' + (along.has(v.id) && !chosen.has(v.id) ? ' along' : ''));
        const cb = el('input');
        cb.type = 'checkbox';
        cb.checked = chosen.has(v.id);
        cb.onchange = () => { if (cb.checked) chosen.add(v.id); else chosen.delete(v.id); draw(); };
        const n = el('span', 'ds-name');
        if (v.fs === 'zfs') {
          const parts = v.name.split('/');
          n.style.paddingLeft = `${(parts.length - 1) * 14}px`;
          if (parts.length > 1) n.append(el('i', '', parts.slice(0, -1).join('/') + '/'));
          n.append(parts[parts.length - 1]);
        } else {
          n.append(v.name);
        }
        let info = fmt.size(v.used);
        if (v.asleep) info = '💤 ' + info;
        if (along.has(v.id) && !chosen.has(v.id)) info = T('create.comes_along') + ' · ' + info;
        row.append(cb, n, el('small', '', info));
        list.appendChild(row);
        // a pool itself: it holds the plain folders at its top too — said with their names
        const folders = v.fs === 'zfs' && v.name === v.pool ? plainOn(v.pool) : [];
        if (folders.length) list.appendChild(el('div', 'sp-target-note', T('plan.root_holds', { names: folders.join(', '), n: folders.length })));
      }
      // shares that are a plain folder on this pool: no dataset, so no target — listed greyed, with why
      if (items[0].fs === 'zfs') {
        for (const name of plainOn(pool)) {
          if (q && !`${pool}/${name}`.toLowerCase().includes(q)) continue;
          const row = el('label', 'target sp-target-plain');
          const cb = el('input');
          cb.type = 'checkbox';
          cb.disabled = true;
          const n = el('span', 'ds-name');
          n.style.paddingLeft = '14px';
          n.append(el('i', '', pool + '/'), name);
          row.append(cb, n, el('small', '', T('plan.plain_row')));
          row.title = T('plan.plain_row_title', { share: name, place: pool });
          list.appendChild(row);
        }
      }
    }
    if (!pools.size) list.appendChild(el('p', 'empty', T('create.nothing_found')));
    onCount(chosen.size + [...along].filter((id) => !chosen.has(id)).length);
  }


  filter.oninput = draw;
  recursive.addEventListener('change', draw);
  return { field: targetField, draw, byId };
}

/** preselected: the datasets and disks ticked */
async function createDialog(preselected) {
  if (!(await Office.freshState(ID))) return;      // her picker shows what is there now
  if (!state) return;
  const chosen = new Set(preselected || []);
  const box = el('div');

  const nameField = el('div', 'field');
  const nameLabel = el('label', '', T('create.name'));
  const name = el('input', 'input mono');
  name.id = 'snapshot-new-name';
  nameLabel.htmlFor = name.id;
  name.value = T('default_prefix') + stamp();
  name.autocomplete = 'off';
  name.spellcheck = false;
  const nameHint = el('small', '', T('create.name_hint'));
  nameField.append(nameLabel, name, nameHint);
  box.appendChild(nameField);

  const recursive = check(T('create.recursive'), T('create.recursive_hint'));
  const picker = targetPicker(chosen, recursive.input, (n) => {
    if (d) {
      d.buttons[1].textContent = n ? T('create.confirm', { n }) : T('create.create');
      d.buttons[1].disabled = n === 0;
    }
  });
  box.appendChild(picker.field);
  const keep = check(T('create.hold'), T('create.hold_hint'));
  box.append(recursive.label, keep.label);
  box.appendChild(el('p', 'callout', T('create.note')));
  let d = null;
  const draw = picker.draw;
  const byId = picker.byId;


  d = Office.dialog({
    title: T('create.title'),
    body: box,
    wide: true,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('create.create'), kind: '', act: async () => {
        const n = name.value.trim();
        if (!NAME_RULE.test(n)) { nameHint.className = 'missing'; name.focus(); return false; }
        if (!chosen.size) return false;
        const sleepy = [...chosen].map((id) => byId.get(id)).filter((v) => v && v.asleep);
        if (sleepy.length) Office.toast(T('create.waking', { disks: [...new Set(sleepy.map((v) => v.pool))].join(', ') }));
        setBusy(true, view && view.newBtn);
        // a target that sleeps (💤 in the picker): the agent lists its pool fresh first — that wakes it, as chosen here
        const j = await Office.api.post(`${ID}.create`, { targets: [...chosen], name: n, recursive: recursive.input.checked, hold: keep.input.checked, wake: sleepy.length > 0 });
        setBusy(false, view && view.newBtn);
        if (!j.ok) { failed(j); return false; }
        fresh = new Set(j.created || []);
        setState(j.state);
        setTimeout(() => fresh.clear(), 4000);
        const made = (j.created || []).length;
        if (made) Office.toast(T('created', { n: made }));
        if ((j.failures || []).length) Office.showErrors(made ? T('create.partly') : T('create.failed'), j.failures, ID);
        return true;
      } },
    ],
  });
  draw();
  name.focus();
}

function check(text, small) {
  const label = el('label', 'check');
  const input = el('input');
  input.type = 'checkbox';
  const span = el('span', '', text);
  if (small) span.appendChild(el('small', '', small));
  label.append(input, span);
  return { label, input };
}

// ------------------------------------------------------------------ a deleted VM's entries in Unraid's list (issue #3)
/*
 * Unraid's VM page shows snapshots only of VMs that exist: the entries a deleted VM left in its list
 * (snapshotdb/<VM>) can't be removed there. When nothing of them is left on disk (the agent checks every
 * entry by its method — state.vm.folders, `unlistable` on each), the whole VM's list goes into Ms. Dustdevil's
 * storeroom; «Put back» returns it (state.vm.away) — never over a VM of that name created again.
 */
function vmFolder(vm) { return (state?.vm?.folders || []).find((f) => f.vm === vm) || null; }
function leftText(left) { return (left || []).map((x) => x.zfs || x.file).join(', '); }

function vmUnsureText(u) {
  const what = u.what || '?';
  switch (u.why) {
    case 'method': return T('why.vm_unsure_method', { what: u.what || T('vm_method_none') });
    case 'asleep': return T('why.vm_unsure_asleep', { what });
    case 'no_dataset': return T('why.vm_unsure_no_dataset', { what });
    case 'no_zfs': return T('why.vm_unsure_no_zfs', { what });
    case 'link': return T('why.vm_unsure_link', { what });
    case 'unreadable': return T('why.vm_unsure_unreadable', { what });
    default: return T('why.vm_unsure_no_path');
  }
}

/** Why a VM snapshot can't be deleted here — and for a deleted VM's entries: what is left, or that they can go */
function vmWhy(s) {
  if (!s.orphaned) return T('why.vm');
  if (s.unlistable) return T('why.vm_orphan');
  if ((s.left || []).length) {
    return T('why.vm_left', { left: leftText(s.left) }) + ' ' + (s.left.some((x) => x.zfs) ? T('why.vm_left_zfs') : T('why.vm_left_files'));
  }
  if (s.unsure) return vmUnsureText(s.unsure);
  const f = vmFolder(s.ds);
  return f && !f.orphan ? T('why.vm_folder_left') : T('why.vm');
}

async function askUnlist(vm) {
  if (!(await Office.freshState(ID))) return;
  const f = vmFolder(vm);
  if (!f || !f.orphan) { Office.toast(T('errors.vm_unlist_not_orphan', { vm }), true); return; }
  const box = el('div');
  box.appendChild(el('p', '', T('unlist.intro', { vm })));
  const ul = el('ul', 'shortlist');
  snaps.filter((s) => s.fs === 'vm' && s.ds === vm).forEach((s) => {
    const li = el('li', '', s.name);
    li.appendChild(el('span', '', s.t ? fmt.date(s.t) : ''));
    ul.appendChild(li);
  });
  box.appendChild(ul);
  box.appendChild(el('p', 'callout', T('unlist.note', { vm })));
  const d = Office.dialog({
    title: T('unlist.title', { vm }),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('unlist.confirm', { n: f.entries }), kind: 'danger', act: () => { unlist(vm); return true; } },
    ],
  });
  d.buttons[0].focus();   // safe default: Enter cancels
}

async function unlist(vm) {
  setBusy(true);
  const j = await Office.api.post(`${ID}.vm_unlist`, { vm });
  setBusy(false);
  if (!j.ok) { failed(j); return; }
  setState(j.state);
  Office.toast(T('unlist.done', { vm }));
}

async function relist(a) {
  setBusy(true);
  const j = await Office.api.post(`${ID}.vm_relist`, { id: a.id });
  setBusy(false);
  if (!j.ok) { failed(j); return; }
  setState(j.state);
  Office.toast(T('relist.done', { vm: a.vm }));
}

/** The lists taken out of Unraid's list, waiting in the storeroom: each with «Put back» (not while a VM of that name exists) */
function renderVmAway() {
  const box = view.vmAway;
  box.innerHTML = '';
  const away = state?.vm?.away || [];
  box.hidden = !away.length;
  if (!away.length) return;
  const c = el('div', 'callout');
  c.append(el('strong', '', T('away.title')), ' ', T('away.text'));
  const ul = el('ul', 'shortlist');
  ul.style.margin = '8px 0 0';
  away.forEach((a) => {
    const li = el('li');
    const left = el('span', '', `${a.vm} · ${T('away.entries', { n: a.entries })} · ${fmt.date(a.time)}`);
    if (a.vm_back || a.taken) left.appendChild(el('small', '', ' — ' + (a.vm_back ? T('errors.vm_relist_vm_back', { vm: a.vm }) : T('errors.vm_relist_taken', { vm: a.vm }))));
    const b = el('button', 'btn plain small', T('relist'));
    b.type = 'button';
    b.title = T('relist_title');
    b.disabled = !Office.agent.running || busy || a.vm_back || a.taken;
    b.onclick = () => relist(a);
    li.append(left, b);
    ul.appendChild(li);
  });
  c.appendChild(ul);
  box.appendChild(c);
}

// her places for the search (core.js «places and the search»; places.json beside desk.json lists the same keys)
// (each section by the route of its tile: a section stands under the row only while its tile is chosen)
Office.places(ID, [
  { kind: 'section', key: 'plans', route: '#/snapshot/schedule' },
  { kind: 'section', key: 'snapshots', route: '#/snapshot/snapshots' },
  { kind: 'help', key: 'cover.tile', text: 'help.cover' },
  ...sw.places(),                     // «Schedules», «Snapshots» (the pools' tiles are found as her items: pool:<name>)
  ...[['held', 'help.held'], ['mounted', 'help.mounted'], ['used_by_backup', 'help.backup'], ['disk_asleep', 'help.asleep'],
    ['pool_asleep_chip', 'help.pool_asleep'], ['partner.chip', 'help.partner'], ['vm_gone', 'help.vm_gone'], ['plans', 'help.plans'], ['docker_layers', 'help.docker']]
    .map(([key, text]) => ({ kind: 'help', key, text })),
  ...['tiles', 'group', 'select', 'name', 'menu', 'sources', 'scan'].map((x) => ({ kind: 'help', key: `help.${x}`, text: `help.${x}_text` })),
]);

// what her state holds for the search (core.js «items»): the pools and disks (their cards), the schedules, the datasets
// that have snapshots (a group of her list, grouped by dataset — #/snapshot/datasets sets that grouping, as a click would)
const DATASETS_MAX = 150;
Office.placesFrom(ID, (s) => {
  const out = [];
  (s.zfs?.pools || []).forEach((p) => out.push({ text: p.name, sub: `${T('storage')} · ZFS`, anchor: `pool:${p.name}` }));
  (s.btrfs?.devices || []).forEach((d) => out.push({ text: d.name, sub: `${T('storage')} · btrfs`, anchor: `pool:${d.name}` }));
  (s.plans?.plans || []).forEach((p) => out.push({ text: p.label, sub: T('plans'), route: `#/${ID}/schedule`, anchor: `plan:${p.id}` }));      // their section opens
  const sets = new Map();
  for (const x of [...(s.zfs?.snapshots || []), ...(s.btrfs?.snapshots || []), ...(s.vm?.snapshots || [])]) {
    if (!x || x.docker || !x.vol || typeof x.ds !== 'string') continue;
    const d = sets.get(x.vol) || { title: x.ds, n: 0 };
    d.n++;
    sets.set(x.vol, d);
  }
  [...sets].sort((a, b) => a[1].title.localeCompare(b[1].title)).slice(0, DATASETS_MAX).forEach(([vol, d]) => out.push({
    text: d.title, sub: `${T('snapshots')} · ${T('count', { n: d.n })}`, route: `#/${ID}/datasets`, anchor: `ds:${vol}` }));
  return out;
});

if (globalThis.OFFICE_DESK_TESTS) {
  globalThis.OFFICE_DESK_TESTS.snapshot = { setState, poolSplit, splitLines, source, sourceByName, laneOf, deletable, bulkable, rowMenu, panelOf, panelBox, filesOf, filesBack, remembered, buildRow, timeline, axis, axisSpan, axisCells, axisBox, axisPick, makeGroups,
    selected: () => [...selection], setGrouping: (g) => { grouping = g; }, sizeKnown, sw, build, render, hiddenCounts, filtered, listed, snapsCard, plansSchedule, bubbleText, planRow,
    setView: (v) => { view = v; }, view: () => view, pickPending, poolFilter, diskCards,
    coverText, coverOn, coverSection, coverMark, coverTitle, coverCard, coverHowParts, coverHolders, coverGaps, coverView, presetName };
}
})();
