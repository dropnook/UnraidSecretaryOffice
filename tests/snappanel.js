/*
 * The panel of one snapshot on Ms. Snapshotini's page (public/desks/snapshot/desk.js under node, with her real texts and
 * a small stand-in for the browser's elements): its lines and buttons by whose the snapshot is, the strip's marks, the
 * time axis (its cells, its marks, what Shift+click selects), the note's field — and that opening one, by the row or by a mark, posts nothing and asks for no new look.
 * tests/snapshot-panel-tests.php testSnapshotPanelPage runs it per language.
 *
 *   node tests/snappanel.js public/desks/snapshot/desk.js public/desks/snapshot/lang/<code>.json <code>
 *     → one JSON line {pass, fail: [[name, got, want], …]}
 */
'use strict';
const fs = require('fs');
const lang = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const code = process.argv[4];
const rules = new Intl.PluralRules(code);
const missing = new Set();
const T = (key, p) => {
  let t = lang[key];
  if (t && typeof t === 'object') t = t[rules.select((p && p.n) || 0)] || t.other;
  if (typeof t !== 'string') { missing.add(key); return key; }
  const text = t.replace(/\{([a-z0-9_]+)\}/g, (m, k) => (p && p[k] !== undefined ? String(p[k]) : m));
  if (/\{[a-z0-9_]+\}/.test(text)) missing.add(`${key}: ${text}`);
  return text;
};

// ---- elements: only what a row, its panel and the strip use
class Node {
  constructor(tag, cls = '', text) {
    this.tag = tag; this.kids = []; this.attrs = {}; this.dataset = {}; this.style = { setProperty() {} }; this.on = {}; this.parent = null;
    this.className = cls;
    if (text !== undefined && text !== null) this.append(String(text));
  }
  get classes() { return this.className.split(' ').filter(Boolean); }
  get classList() {
    const set = (c, on) => { const l = this.classes.filter((x) => x !== c); if (on) l.push(c); this.className = l.join(' '); return on; };
    return { add: (c) => set(c, true), remove: (c) => set(c, false), contains: (c) => this.classes.includes(c), toggle: (c, on) => set(c, on === undefined ? !this.classes.includes(c) : on) };
  }
  append(...n) { n.forEach((x) => { if (x instanceof Node) x.parent = this; this.kids.push(x); }); }
  appendChild(n) { this.append(n); return n; }
  replaceChildren(...n) { this.kids = []; this.append(...n); }
  remove() { if (this.parent) this.parent.kids = this.parent.kids.filter((x) => x !== this); }
  get textContent() { return this.kids.map((k) => (k instanceof Node ? k.textContent : k)).join(''); }
  set textContent(t) { this.kids = [String(t)]; }
  setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'class') this.className = String(v); }
  getAttribute(k) { return this.attrs[k] ?? null; }
  addEventListener(k, f) { this.on[k] = f; }
  getBoundingClientRect() { return { left: 0, top: 0, width: 150, height: 20 }; }
  all(f, out = []) { for (const k of this.kids) if (k instanceof Node) { if (f(k)) out.push(k); k.all(f, out); } return out; }
  querySelectorAll(sel) { return sel === '[data-id]' ? this.all((n) => n.dataset.id !== undefined) : []; }
  querySelector(sel) { return this.all((n) => n.classes.includes(sel.replace('.', '')))[0] || null; }
  closest() { return null; }
  scrollIntoView() { moved.push(this.dataset.id); }
  blur() {} focus() {}
}
globalThis.document = { createElementNS: (ns, t) => new Node(t) };
globalThis.window = { getSelection: () => '' };

const moved = [];                 // what was scrolled to
const kept = new Map();           // the browser's session storage
globalThis.sessionStorage = { getItem: (k) => kept.get(k) ?? null, setItem: (k, v) => kept.set(k, v), removeItem: (k) => kept.delete(k) };
const went = [];                  // where Office.go() led
const dialogs = [];
const toasts = [];
const asked = [];
const sent = [];
const hit = (what) => (...a) => { if (what === 'post') sent.push(a); asked.push(what + ' ' + a.map((x) => (typeof x === 'string' ? x : '')).join(' ')); return Promise.resolve({ ok: true, state: {} }); };
globalThis.OFFICE_DESK_TESTS = {};
globalThis.Office = {
  scope: () => T, t: (k) => k, el: (t, c, x) => new Node(t, c, x), storeJson: () => null, desk: () => {}, places: () => {}, placesFrom: () => {},
  placesTook: () => {}, agent: { running: true }, lang: code, fits: () => true, store: () => null, keepInPlace: (n, f) => f(), selbar: () => ({}), desks: new Map([['backup', { hired: true }], ['restore', { hired: true }]]),
  go: (hash) => went.push(hash), dialog: (o) => { const d = { ...o, open: true, close() { d.open = false; } }; dialogs.push(d); return d; },
  api: { post: hit('post'), get: hit('get') }, state: hit('state'), freshState: hit('freshState'), busy: () => {}, toast: (t) => toasts.push(t), menu: () => {},
  tile: (o) => o, scheduleTile: () => ({}), sections: () => ({ active: () => '', places: () => [], mount: () => false, render() {}, clear() {}, pick() {}, note: () => ({ tile: '' }) }),
  fmt: { size: (b) => `${b}B`, number: (n) => String(n), date: (t) => `D${t}`, relative: (t) => `R${t}`, time: (t) => `H${t}`, day: (d) => d },
};
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const S = OFFICE_DESK_TESTS.snapshot;

const out = { pass: 0, fail: [] };
const same = (name, got, want) => {
  const g = JSON.stringify(got), w = JSON.stringify(want);
  if (g === w) out.pass++; else out.fail.push([name, got, want]);
};

const soon = Math.floor(Date.now() / 1000) + 86400;
const base = (over = {}) => ({
  backup: { prefixes: ['uso-backup-'], found: true, running: false },
  plans: { plans: [{ id: 'p', label: 'Nightly', enabled: true, keep: 24, max_days: 14, targets: ['zfs:tank/photos'] }], runner: { script: true, enabled: true } },
  zfs: { pools: [{ name: 'tank' }], snapshots: [], volumes: [{ id: 'zfs:tank', pool: 'tank', name: 'tank', type: 'filesystem', mount: '/mnt/tank', files: ['Musik', 'My photos'] }, { id: 'zfs:tank/photos', pool: 'tank', name: 'tank/photos', type: 'filesystem', mount: '/mnt/tank/photos', files: true },
    { id: 'zfs:tank/office', pool: 'tank', name: 'tank/office', type: 'filesystem', mount: '/mnt/tank/office' }] },
  btrfs: { devices: [{ mount: '/mnt/disk1', name: 'disk1', array: true, scanned: 5 }], snapshots: [] },
  cover: { places: {}, shares: [{ name: 'photos', places: [] }], plain: {}, n: 0, of: 1, far: 0 }, ...over,
});
S.setState(base());
const z = (name, lane, x = {}) => ({ id: `zfs:tank/photos@${name}`, fs: 'zfs', pool: 'tank', vol: 'zfs:tank/photos', ds: 'tank/photos', name, t: 1000, used: 4, refer: 18, written: 6, holds: [], clones: [], mounts: [], guid: '1',
  src: typeof lane === 'string' ? { lane, by: lane } : lane, ...x });
const plan = { lane: 'hers', by: 'plan', plan: 'p' };
const acts = (s) => S.panelOf(s).acts.join(' ');
const whys = (s) => S.panelOf(s).why;

// ---- the lanes (§4 of the concept): what it offers, what it says instead of a button
const p = z('uso-plan-p-20261213-0300', plan, { goes: { t: soon, by: 'keep' } });
same('a schedule\'s: everything', [acts(p), whys(p), S.panelOf(p).note], ['files hold rename delete', [], true]);
same('… from whom, when it goes', [S.panelOf(p).from, S.panelOf(p).goes], [T('panel.from_plan', { name: 'Nightly' }), T('panel.goes_keep', { when: `D${soon}`, n: 24 })]);
same('… by its days', S.panelOf({ ...p, goes: { t: soon, by: 'days' } }).goes, T('panel.goes_days', { when: `D${soon}`, n: 14 }));
same('… of which share, its sizes', S.panelOf(p).parts.map(([t]) => t), [T('panel.share', { name: 'photos' }), '18B', T('panel.written', { size: '6B' }), T('panel.used', { size: '4B' })]);
// the oldest snapshot of a dataset (found on a real server, 2026-12-14: «new back then 1.3 TB» on every dataset's first one):
// ZFS's `written` of one with none before it is everything in it — no such line; the next one keeps its number, whoever
// made the one before it and whether the list shows that one or not
{
  const first = z('uso-plan-p-first', plan, { t: 500, guid: '31', written: 18 });
  const others = z('autosnap_between', { lane: 'tool', by: 'sanoid' }, { t: 700, guid: '32', written: 3 });
  const next = z('uso-plan-p-next', plan, { t: 900, guid: '33', written: 6 });
  const elsewhere = { ...z('uso-plan-p-first', plan, { t: 800, guid: '34', written: 9 }), id: 'zfs:tank/office@uso-plan-p-first', vol: 'zfs:tank/office', ds: 'tank/office' };
  const b = base();
  b.zfs.snapshots = [next, others, first, elsewhere];
  S.setState(b);
  const sizes = (x) => S.panelOf(x).parts.map(([t]) => t).slice(1);
  same('the oldest of its dataset: no «new back then» (nothing before it to compare with)', sizes(first), ['18B', T('panel.used', { size: '4B' })]);
  same('… the ones after it keep theirs — another tool\'s, and hers after another tool\'s', [sizes(others), sizes(next)],
    [['18B', T('panel.written', { size: '3B' }), T('panel.used', { size: '4B' })], ['18B', T('panel.written', { size: '6B' }), T('panel.used', { size: '4B' })]]);
  same('… each dataset has its own oldest', sizes(elsewhere), ['18B', T('panel.used', { size: '4B' })]);
  S.setState(base());
}
same('when it goes: not known — no line', S.panelOf(z('uso-plan-p-1', plan)).goes, '');
same('… a date that has passed — no line', S.panelOf({ ...p, goes: { t: 1000, by: 'keep' } }).goes, '');
same('… a schedule that is gone — no line', S.panelOf({ ...p, src: { lane: 'hers', by: 'plan', plan: 'q' } }).goes, '');
const held = z('uso-plan-p-2', plan, { goes: { t: soon, by: 'keep' }, holds: ['unraid-secretary-office'] });
same('held by her: it stays, the hold can go, no delete', [S.panelOf(held).goes, acts(held), whys(held)], [T('panel.held'), 'files release rename', []]);
const other = z('uso-plan-p-3', plan, { goes: { t: soon, by: 'keep' }, holds: ['sync'] });
same('held by another: no date, said by whom, no delete', [S.panelOf(other).goes, acts(other), whys(other)], ['', 'files rename', [T('held_by', { holds: 'sync' })]]);
const made = z('before', { lane: 'hers', by: 'made' });
same('made by hand here', [S.panelOf(made).from, S.panelOf(made).goes, acts(made)], [T('panel.from_made'), '', 'files hold rename delete']);
const fixed = z('mounted', { lane: 'hers', by: 'made' }, { mounts: [{ path: '/mnt/addons/x', kind: 'fixed' }] });
same('mounted for good: no rename, said why', [acts(fixed).includes('rename'), whys(fixed)], [false, [T('panel.mounted', { paths: '/mnt/addons/x' })]]);
const clones = z('cl', { lane: 'hers', by: 'made' }, { clones: ['tank/c'] });
same('with clones: no delete, said why', [acts(clones).includes('delete'), whys(clones)], [false, [T('why.clones', { clones: 'tank/c' })]]);

const his = z('uso-backup-20261212-0300', { lane: 'backup', by: 'backup' });
same('Mr. Backupsy\'s: no hold, no rename, no note — one at a time', [acts(his), whys(his), S.panelOf(his).note, S.panelOf(his).goes], ['files delete', ['backup'], false, '']);
const newest = z('uso-backup-20261213-0300', { lane: 'backup', by: 'backup', newest: true });
same('… his newest: no delete', [acts(newest), whys(newest)], ['files', ['backup', T('panel.newest')]]);
S.setState(base({ backup: { prefixes: ['uso-backup-'], found: true, running: true, since: 1 } }));
same('… during a run: none of his goes', [acts(his), whys(his)], ['files', ['backup', T('why.engine_running')]]);
S.setState(base());

const tool = z('autosnap_2026', { lane: 'tool', by: 'sanoid' });
same('another tool\'s: hold and delete, no rename', [acts(tool), whys(tool), S.panelOf(tool).note], ['files hold delete', [T('lane.foreign')], true]);
const unknown = z('who-knows', { lane: 'unknown', by: '' });
same('unknown: the same, and said so', [acts(unknown), S.panelOf(unknown).from], ['files hold delete', T('panel.from_unknown')]);
const partner = z('uso-backup-1', { lane: 'partner', by: 'partner' }, { partner: { id: 'a', name: 'Vault', gone: false } });
same('a partner\'s: nothing', [acts(partner), S.panelOf(partner).note, whys(partner).length], ['', false, 1]);
const docker = z('1', { lane: 'docker', by: 'docker' }, { docker: true, vol: 'zfs:tank/l', ds: 'tank/l' });
same('Docker\'s: nothing', [acts(docker), S.panelOf(docker).note, whys(docker)], ['', false, [T('why.docker')]]);
const vm = { id: 'vm:HA/x', fs: 'vm', pool: 'VMs', vol: 'vm:HA', ds: 'HA', name: 'x', t: 1000, holds: [], clones: [], src: { lane: 'vm', by: 'vm' }, overlay: 9 };
same('a VM\'s: nothing but why', [acts(vm), S.panelOf(vm).note, whys(vm).length], ['', false, 1]);
same('… its VM gone: the entry can go, as before', [acts({ ...vm, overlay: null, orphaned: true, unlistable: true }), whys({ ...vm, orphaned: true, unlistable: true })], ['unlist', []]);
const bt = { id: 'btrfs:/mnt/disk1/.btrfs-snap/a', fs: 'btrfs', pool: 'disk1', vol: 'btrfs:/mnt/disk1', ds: '/mnt/disk1', name: 'a', path: '/mnt/disk1/.btrfs-snap/a', t: 1000, used: null, refer: null, written: null, holds: [], clones: [], mounts: [],
  src: { lane: 'hers', by: 'made' }, without: { n: 1, names: ['domains/Win11'] } };
same('btrfs: no hold; the subvolume that isn\'t in it by name', [acts(bt), S.panelOf(bt).parts, S.panelOf(bt).without], ['rename delete', [['disk1', '']], T('panel.without_sub', { n: 1, names: 'domains/Win11' })]);
same('a pool\'s top: so many datasets, three names and more', S.panelOf(z('x', { lane: 'hers', by: 'made' }, { vol: 'zfs:tank', ds: 'tank', without: { n: 14, names: ['a', 'b', 'c'] } })).without, T('panel.without_ds', { n: 14, names: 'a, b, c …' }));
same('nothing left out — no line', S.panelOf(p).without, '');
same('no panel offers a path', JSON.stringify([p, bt, his, tool].map((s) => S.panelBox(s).textContent)).match(/\.zfs|btrfs-snap/i), null);

// ---- single files (§2.5): the link with the snapshot's guid, a root dataset's plain folder first, not offered, not hired
const root = z('x +1', { lane: 'tool', by: 'sanoid' }, { vol: 'zfs:tank', ds: 'tank', id: 'zfs:tank@x +1', guid: '42' });
const office = z('x', plan, { vol: 'zfs:tank/office', ds: 'tank/office' });
const click = (s, key) => S.panelBox(s).all((n) => n.tag === 'button' && n.dataset.act === key)[0].onclick();
const menuHas = (s) => S.rowMenu(s).some((i) => i.text === T('files_back') + '…');
click(p, 'files');
same('files: straight to this snapshot, by name and guid', [went, dialogs.length], [['#/restore/browse?zsnap=tank%2Fphotos%40uso-plan-p-20261213-0300&guid=1'], 0]);
went.length = 0;
click(root, 'files');
const folders = dialogs[0].body.all((n) => n.tag === 'button');
same('… a root dataset: which plain folder first', [went, dialogs[0].body.textContent, folders.map((b) => b.textContent)], [[], T('files.which') + 'MusikMy photos', ['Musik', 'My photos']]);
folders[1].onclick();
same('… then with that folder', [went, dialogs[0].open], [['#/restore/browse?zsnap=tank%40x%20%2B1&share=My%20photos&guid=42'], false]);
same('… the ⋯ menu the same, and only where the panel offers it', [p, root, his, tool, office, partner, docker, vm, bt].map((s) => [acts(s).split(' ').includes('files'), menuHas(s)]),
  [[true, true], [true, true], [true, true], [true, true], [false, false], [false, false], [false, false], [false, false], [false, false]]);
const line = (s) => S.panelBox(s).textContent.includes(T('panel.files_btrfs'));
same('btrfs: one line without a link, only for one his page lists', [line({ ...bt, files: true }), S.panelBox({ ...bt, files: true }).all((n) => n.tag === 'a').length, line(bt), line(p)], [true, 0, false, false]);
Office.desks.get('restore').hired = false;
same('… not while he doesn\'t work here', line({ ...bt, files: true }), false);
went.length = 0;
dialogs.length = 0;
click(p, 'files');
same('he isn\'t hired: two lines, nothing kept yet', [went, dialogs[0].body.textContent, kept.size], [[], T('files.who') + T('files.then'), 0]);
dialogs[0].buttons[1].act();
same('… to the Team Lead, the panel kept for this visit', [went, dialogs[0].buttons[1].text, [...kept.values()].map((v) => JSON.parse(v))], [['#/caretaker/team'], T('files.to_lead'), [{ id: p.id, who: '1', strip: '' }]]);
same('… read once', [S.remembered()?.id, kept.size, S.remembered()], [p.id, 0, null]);
Office.desks.get('restore').hired = true;
went.length = 0;
asked.length = 0;

// ---- opening: the row, then a mark of the strip
const row = S.buildRow(p);
const panel = () => row.querySelector('.sp-panel');
same('the row is closed at first', [panel(), row.classes.includes('open')], [null, false]);
row.onclick({ target: new Node('div') });
same('a click on the row unfolds its panel', [!!panel(), row.classes.includes('open'), panel().all((n) => n.tag === 'button' && n.dataset.act && n.dataset.act !== 'note').map((b) => b.dataset.act)], [true, true, ['files', 'hold', 'rename', 'delete']]);
let picked = null;
const strip = S.timeline([p, { ...made, t: 1000 + 86400 }], (s) => { picked = s.id; });
const marks = strip.svg.all((n) => n.tag === 'circle');
same('the strip: a mark each', marks.length, 2);
let stopped = 0;
const at = (x) => strip.svg.on.click({ clientX: x, stopPropagation: () => { stopped++; } });
at(+marks[0].attrs.cx);
same('a click on a mark picks that snapshot and never reaches the head (the group stays as it is)', [picked !== null, stopped], [true, 1]);
picked = null;
at(75);
same('… beside every mark: nothing picked, nothing folded', [picked, stopped], [null, 2]);
same('opening asks the server nothing: no post, no new look', asked, []);

// ---- the time axis: a lane per dataset, a cell per day (a month on a page 1000 px wide), the newest on the right
{
  const DAY = 86400;
  const noon = new Date(); noon.setHours(12, 0, 0, 0);
  const now = noon.getTime() / 1000;
  const ago = (d, h = 0) => { const x = new Date(noon); x.setDate(x.getDate() - d); x.setHours(12 + h); return x.getTime() / 1000; };      // by the calendar: a clock change in between bends nothing
  const list = [
    z('uso-plan-p-a', plan, { t: ago(0), guid: '10', written: 5 }), z('uso-plan-p-b', plan, { t: ago(1), guid: '11', written: 2e9 }),
    z('uso-backup-20261212-0300', { lane: 'backup', by: 'backup' }, { t: ago(1, 2), guid: '12' }), z('uso-plan-p-held', plan, { t: ago(2), guid: '13', holds: ['unraid-secretary-office'] }),
    z('autosnap_x', { lane: 'tool', by: 'sanoid' }, { t: ago(3), guid: '14', written: 1 }), z('by-hand', { lane: 'hers', by: 'made' }, { t: ago(4), guid: '15', written: 2e7 }),
    z('old', { lane: 'hers', by: 'made' }, { t: ago(200), guid: '16' }), z('no-time', { lane: 'hers', by: 'made' }, { t: 0, guid: '17' }),
  ];
  const b = base();
  b.zfs.snapshots = list;
  b.zfs.volumes[1].written = 77;
  S.setState(b);
  S.setGrouping('axis');
  asked.length = 0;
  const group = () => S.makeGroups(list);
  let a = S.axisSpan();
  same('axis: 30 days, today the last, a cell a day', [a.days, a.cell, a.to - a.from, a.narrow], [30, 1, 30, false]);
  const cells = S.axisCells(group()[0].items, a);
  same('axis: a cell per day, the oldest first, the newest at the right end — one older than the axis and one without a time stay out',
    cells.map(([i, l]) => [i, l.map((s) => s.name)]), [[25, ['by-hand']], [26, ['autosnap_x']], [27, ['uso-plan-p-held']], [28, ['uso-backup-20261212-0300', 'uso-plan-p-b']], [29, ['uso-plan-p-a']]]);
  same('axis: one dated ahead of the clock stands at the end', S.axisCells([z('ahead', plan, { t: now + 3 * DAY })], a).map(([i]) => i), [29]);
  let box = S.axisBox(group());
  const marksOf = () => box.all((n) => n.classes.includes('sp-mark'));
  const looks = (m) => m.kids[0].className + '|' + m.textContent;
  same('axis: hers a dot, held a lock, another\'s a ring, several their number; three sizes by what was new', marksOf().map(looks),
    ['sp-dot|', 'sp-dot sp-dot-other sp-dot-small|', 'sp-lock|🔒', 'sp-n|2', 'sp-dot sp-dot-small|']);
  same('axis: … one of the keyboard\'s stops per lane, the newest', marksOf().map((m) => m.tabIndex), [-1, -1, -1, -1, 0]);
  {
    // the oldest of its dataset, however much it holds: the ordinary mark, its title without «new back then»
    const one = z('uso-plan-p-o1', plan, { t: ago(3), guid: '21', written: 2e9 }), two = z('uso-plan-p-o2', plan, { t: ago(1), guid: '22', written: 2e9 });
    const o = base();
    o.zfs.snapshots = [two, one];
    S.setState(o);
    const om = S.axisBox(S.makeGroups([two, one])).all((n) => n.classes.includes('sp-mark'));
    same('axis: the oldest snapshot of its dataset — the ordinary mark and no «new back then» in its title; the next one big, with it',
      om.map((m) => [m.kids[0].className, String(m.title).includes(T('panel.written', { size: '2000000000B' }))]), [['sp-dot', false], ['sp-dot sp-dot-big', true]]);
    S.setState(b);
    box = S.axisBox(group());
  }
  same('axis: what is new in it since the newest snapshot', box.querySelector('.sp-lane-new').textContent === '' ? '' : box.all((n) => n.classes.includes('sp-lane-new')).map((n) => n.textContent), [T('axis.new', { size: '77B' })]);
  same('axis: «+» beside the lane\'s name, where a snapshot can be taken', box.all((n) => n.classes.includes('group-plus')).map((n) => [n.dataset.act, n.title]), [['new', T('new_from_here')]]);
  const click = (i, more = {}) => { const m = marksOf()[i]; box.all((n) => n.classes.includes('sp-track') && n.onclick)[0].onclick({ target: { closest: () => m }, ...more }); };
  const slot = () => box.querySelector('.sp-slot');
  click(0);
  same('axis: a dot opens that snapshot\'s panel under its lane', [slot().hidden, slot().all((n) => n.classes.includes('sp-panel')).map((n) => n.dataset.id), marksOf().map((m) => m.classes.includes('sp-mark-on'))],
    [false, ['zfs:tank/photos@by-hand'], [true, false, false, false, false]]);
  click(0);
  same('axis: … a second click closes it', slot().hidden, true);
  same('axis: opening it, a mark, its panel: the server is asked nothing', asked, []);
  click(0);
  click(4, { shiftKey: true });
  same('axis: Shift+click from the mark clicked last to this one selects hers alone — never Mr. Backupsy\'s, another tool\'s, a held one',
    S.selected().sort(), ['zfs:tank/photos@by-hand', 'zfs:tank/photos@uso-plan-p-a', 'zfs:tank/photos@uso-plan-p-b']);
  click(4, { shiftKey: true });
  same('axis: … once more: no longer', S.selected(), []);
  S.axis.from = null;
  toasts.length = 0;
  click(1, { shiftKey: true });
  same('axis: … on another tool\'s alone: nothing selected, said why', [S.selected(), toasts], [[], [T('axis.single')]]);
  S.axis.zoom = 'year';
  a = S.axisSpan();
  same('axis: a year: cells of weeks, 364 days', [a.days, a.cell >= 7, S.axisCells(group()[0].items, a).reduce((n, [, l]) => n + l.length, 0)], [364, true, 7]);
  S.axis.width = 375;
  a = S.axisSpan();
  same('axis: on a phone 14 days, a cell a day, whatever the step', [a.days, a.cell, a.narrow], [14, 1, true]);
  box = S.axisBox(group());
  same('axis: … and no steps there', box.all((n) => String(n.dataset.act || '').startsWith('step:')).length, 0);
  S.axis.width = 0;
  S.axis.zoom = 'month';
  S.axis.back = 40;
  box = S.axisBox(group());
  same('axis: nothing in view, its newest older: said, the way there', box.all((n) => n.dataset.act === 'before').map((n) => n.textContent), [`‹ R${ago(200)}`]);
  S.axis.back = 0;

  // review of round 6, F1: the rows open under a number show what is selected, whichever way it was
  const trio = ['x', 'y', 'w'].map((n, i) => z(n, { lane: 'hers', by: 'made' }, { t: ago(1) + i, guid: '2' + i }));
  const lane = (l) => { b.zfs.snapshots = l; S.setState(b); S.axis.lanes = []; box = S.axisBox(S.makeGroups(l)); };
  const ticks = () => slot().all((n) => n.tag === 'input' && n.type === 'checkbox').map((n) => n.checked);
  lane(trio);
  click(0);
  same('axis: a number no step takes apart opens its rows, none ticked', ticks(), [false, false, false]);
  click(0, { shiftKey: true });
  same('axis: Shift+click on it: selected, and its rows ticked', [S.selected().length, ticks()], [3, [true, true, true]]);
  click(0, { shiftKey: true });
  same('axis: … once more: none, its rows not ticked any more', [S.selected().length, ticks()], [0, [false, false, false]]);
  click(0);

  // F3: the mark clicked last went out of sight (the window is narrow now): Shift+click doesn't count from it
  lane([0, 5, 20].map((d, i) => z('d' + d, { lane: 'hers', by: 'made' }, { t: ago(d), guid: '3' + i })));
  click(0);
  S.axis.width = 375;
  S.axis.lanes = [];
  box = S.axisBox(S.makeGroups(b.zfs.snapshots));
  click(1, { shiftKey: true });
  same('axis: Shift+click never counts from a mark out of sight', S.selected(), ['zfs:tank/photos@d0']);
  click(1, { shiftKey: true });
  S.axis.width = 0;
  for (const k of ['axis.all_title', 'axis.sub', 'axis.sub_shift', 'axis.week', 'axis.month', 'axis.year', 'axis.older', 'axis.newer', 'axis.to_list', 'axis.mine', 'axis.other', 'axis.size', 'group.axis', 'group.axis_title']) T(k);
  S.setGrouping('dataset');
  S.setState(base());
  asked.length = 0;
}

// ---- the note: text, never markup
const noted = S.panelBox({ ...made, note: '<img src=x>' });
const input = noted.all((n) => n.tag === 'input')[0];
const save = noted.all((n) => n.dataset.act === 'note')[0];
same('the note: in its field, as it was typed; 200 characters; «Save» only after a change', [input.value, input.maxLength, save.hidden], ['<img src=x>', 200, true]);
input.value = 'new';
input.oninput();
same('… changed: «Save» is there', save.hidden, false);
input.value = '<img src=x>';
input.oninput();
same('… back as it was: gone again', save.hidden, true);
same('… in the row as text', S.buildRow({ ...made, note: '<b>x</b>' }).querySelector('.note').kids, ['«<b>x</b>»']);
same('typing alone saves nothing', asked, []);

// ---- another snapshot under the same name (a script's `@latest`): nothing typed or opened for the first carries over to it
const latest = (guid, x = {}) => z('latest', { lane: 'hers', by: 'made' }, { guid, ...x });
const put = (...list) => { const b = base(); b.zfs.snapshots = list; S.setState(b); };
const field = (s) => S.panelBox(s).all((n) => n.dataset.note)[0];
put(latest('7'));
let f = field(latest('7'));
f.value = 'for the first';
f.oninput();
S.buildRow(latest('7')).onclick({ target: new Node('div') });
put(latest('7', { used: 5 }));
same('drawn anew: the same snapshot keeps its panel and what was typed', [field(latest('7')).value, S.buildRow(latest('7')).classes.includes('open')], ['for the first', true]);
put(latest('8'));
same('another one under its name: closed, the field empty', [field(latest('8')).value, S.buildRow(latest('8')).classes.includes('open')], ['', false]);
put(latest('8'));
f = field(latest('8'));
f.value = 'y';
f.oninput();
put(latest('8'), bt);
sent.length = 0;
for (const s of [latest('8'), bt]) {
  const b = S.panelBox(s);
  const i = b.all((n) => n.dataset.note)[0];
  i.value = 'words';
  i.oninput();
  b.all((n) => n.dataset.act === 'note')[0].onclick();
}
same('what is sent says which one was shown: its guid, a btrfs one\'s time', sent.map(([, d]) => d.seen), [{ 'zfs:tank/photos@latest': '8' }, { 'btrfs:/mnt/disk1/.btrfs-snap/a': '1000' }]);
S.setState(base());

for (const k of ['errors.snapshot_other', 'panel.note', 'panel.note_save', 'panel.note_saved', 'panel.note_gone', 'panel.reading', 'panel.used_less', 'panel.pool', 'errors.note_failed']) T(k, { detail: 'x', name: 'y' });
same('every text is there, with all it names', [...missing], []);
console.log(JSON.stringify(out));
