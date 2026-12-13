/*
 * «Covered?» on Ms. Snapshotini's page (public/desks/snapshot/desk.js under node, with her real texts): what a share's
 * row says, its mark, the mover's steps or the whole place, what «Show» shows, the presets' names.
 * tests/snapshot-cover-tests.php testSnapshotCoverPage runs it per language.
 *
 *   node tests/snapcover.js public/desks/snapshot/desk.js public/desks/snapshot/lang/<code>.json <code>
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

let drawn = [];                    // every element made, for what a section drew
const node = (tag, cls, text) => {
  const n = { tag, cls: cls || '', text: text === undefined ? '' : String(text), appendChild: (c) => c, append() {}, addEventListener() {} };
  drawn.push(n);
  return n;
};
globalThis.OFFICE_DESK_TESTS = {};
globalThis.Office = {
  scope: () => T, t: (k) => k, el: node, place: (a, n) => n, sectionHead: () => node('div'), storeJson: () => null, desk: () => {}, places: () => {}, placesFrom: () => {},
  placesTook: () => {}, agent: { running: true }, lang: code, fits: () => true, store: () => null,
  tile: (o) => o, scheduleTile: () => ({}), sections: () => ({ active: () => '', places: () => [], mount: () => false, render() {}, clear() {}, pick() {}, note: () => ({ tile: '' }) }),
  fmt: { size: (b) => `${b}B`, number: (n) => String(n), date: (t) => `D${t}`, relative: (t) => `R${t}`, time: (t) => `H${t}` },
};
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const S = OFFICE_DESK_TESTS.snapshot;

const out = { pass: 0, fail: [] };
const same = (name, got, want) => {
  const g = JSON.stringify(got), w = JSON.stringify(want);
  if (g === w) out.pass++; else out.fail.push([name, got, want]);
};
const has = (name, text, ...parts) => same(name, parts.filter((p) => !String(text).includes(p)), []);
const hasnt = (name, text, ...parts) => same(name, parts.filter((p) => String(text).includes(p)), []);

const places = {
  tank: { fs: 'zfs', array: false, asleep: false, looked: 9 }, disk1: { fs: 'btrfs', array: true, asleep: true, looked: null },
  disk3: { fs: 'xfs', array: true, asleep: true, looked: null }, disk4: { fs: 'xfs', array: true, asleep: false, away: true, looked: null },
};
const state = (shares, extra = {}) => S.setState({
  plans: { plans: [{ id: 'p', label: 'Nightly', enabled: true }], runner: { script: true, enabled: true } }, zfs: { pools: [], snapshots: [], ...extra.zfs }, btrfs: { devices: [{ name: 'disk1', mount: '/mnt/disk1' }], snapshots: [] },
  cover: { places: extra.places || places, shares, plain: {}, n: extra.n ?? 0, of: shares.length, far: extra.far ?? 0 }, ...extra.state,
});
const ds = (x) => ({ place: 'tank', fs: 'zfs', kind: 'dataset', ds: 'tank/photos', plans: ['p'], newest: 5, state: 'yes', inside: 0, ...x });
const share = (x) => ({ name: 'photos', state: 'part', gap: 'part', use: 'no', pool: '', pool2: '', places: [ds()], ...x });

// ---- what a row says
let s = share({ gap: null, unseen: ['disk3'] });
state([s]);
has('a disk never looked at is named with the reason', S.coverText(s), T('cover.unseen', { n: 1, places: 'disk3' }));
same('… held as far as it goes: the mark ◐, the title says so — not that the rest lies on disks without snapshots, she doesn\'t know', [S.coverMark(s), S.coverTitle(s)], ['◐', T('cover.state.far_else')]);
const nofs = { place: 'disk3', fs: 'xfs', kind: 'disk', state: 'nofs', plans: [], newest: null };
const vms = { place: 'disk1', fs: 'btrfs', kind: 'disk', ds: '/mnt/disk1', state: 'part', plans: ['p'], newest: 5, subs: ['vm 1'], subs_n: 1 };
same('title: «the rest lies on disks without snapshots» only when that is so — not with an unknown place or subvolumes beside it',
  [[ds(), nofs], [ds(), nofs, vms], [vms]].map((x) => S.coverTitle(share({ gap: null, places: x }))).concat(S.coverTitle(share({ gap: null, places: [ds(), nofs], since: ['disk1'] }))),
  [T('cover.state.far'), T('cover.state.far_else'), T('cover.state.far_else'), T('cover.state.far_else')]);
s = share({ gap: null, since: ['disk1'] });
has('a sleeping disk written to since her look is said', S.coverText(s), T('cover.since', { n: 1, place: 'disk1' }));
s = share({ gap: null, since: ['disk1', 'disk3', 'disk5'] });
has('… several: one short sentence', S.coverText(s), T('cover.since', { n: 3, place: 'disk1' }));
hasnt('… without their names', S.coverText(s), 'disk3', 'disk5');
s = share({ state: 'unknown', gap: null, places: [], since: ['disk1'] });
same('a share found nowhere, but a sleeping disk was written to since: that is said, never «on no disk»', [S.coverMark(s), S.coverText(s)], ['💤', T('cover.since', { n: 1, place: 'disk1' })]);
s = share({ gap: null, unseen: ['disk3'] });
hasnt('… without pointing to the tick (an xfs disk isn\'t woken for it)', S.coverText(s), '«' + T('scan') + '»');
s = share({ gap: 'look', unseen: ['disk1', 'disk4'] });
has('a place that isn\'t mounted is said as such, not as asleep', S.coverText(s), T('cover.away', { place: 'disk4' }), T('cover.unseen', { n: 1, places: 'disk1' }));
s = share({ state: 'unknown', gap: 'look', places: [], unseen: ['disk1'] });
same('a share nothing is known of: asleep 💤, not mounted ?', [S.coverMark(s), S.coverMark({ ...s, unseen: ['disk4'] })], ['💤', '?']);
s = share({ places: [ds({ state: 'part', plans: [], newest: null }), { place: 'disk2', fs: 'zfs', kind: 'disk', state: 'away', plans: [], newest: null }] });
has('a share on a disk that isn\'t mounted now', S.coverText(s), T('cover.away', { place: 'disk2' }));
s = share({ places: [{ place: 'disk1', fs: 'btrfs', kind: 'disk', ds: '/mnt/disk1', state: 'part', plans: ['p'], newest: 5, subs: ['vm 1', 'vm 2'], subs_n: 30 }] });
has('subvolumes inside a btrfs share are named', S.coverText(s), T('cover.subs', { n: 30, names: 'vm 1, vm 2 …' }));
s = share({ places: [{ place: 'disk1', fs: 'btrfs', kind: 'disk', ds: '/mnt/disk1', state: 'no', plans: ['p'], newest: null, whole_sub: true }] });
same('a share that is a subvolume itself', S.coverText(s), T('cover.sub_self', { share: 'photos', place: 'disk1' }));
s = share({ places: [ds({ state: 'part', inside: 3, waits: ['db'], waits_n: 1 })] });
has('a dataset inside without a snapshot yet is named', S.coverText(s), T('cover.waits', { names: 'db' }));
s = share({ gap: 'wait', places: [ds({ state: 'wait', newest: null })] });
state([s]);
has('a plan that hasn\'t run yet: waiting for the first snapshot', S.coverText(s), T('cover.newest_none'));
same('… the title too, not «only partly»', S.coverTitle(s), T('cover.state.wait'));

// ---- the tile: what is open, and what goes as far as it can
const nightly = [share({ name: 'a', state: 'yes', gap: null }), share({ name: 'b', gap: null, places: [ds(), nofs] }), share({ name: 'c', places: [ds({ state: 'part', without: ['x'], without_n: 1 })] }), share({ name: 'd', state: 'none', gap: null, places: [] }), share({ name: 'e', gap: null, unseen: ['disk3'] })];
const dawn = nightly.map((x) => ({ ...x, since: ['disk1', 'disk3'], state: x.state === 'yes' ? 'part' : x.state === 'none' ? 'unknown' : x.state }));
const shown = (list) => [list.slice(0, 4), list].map((l) => { state(l, { n: 1, far: l.length - 3 }); return [S.coverCard({}).lines, S.bubbleText()]; });
same('a night of the mover (every sleeping disk written to): the tile and the greeting stay word for word', shown(dawn), shown(nightly));
same('… only the rows say it', dawn.map((x) => [S.coverMark(x), S.coverText(x).includes(T('cover.since', { n: 2, place: 'disk1' }))]), [['◐', true], ['◐', true], ['◐', true], ['💤', true], ['◐', true]]);
state([share({ name: 'a', state: 'yes', gap: null }), share({ name: 'b', gap: null, unseen: ['disk3'] }), share({ name: 'c' }), share({ name: 'd', state: 'nofs', gap: null }), share({ name: 'e', state: 'unknown', gap: null, places: [], unseen: ['disk3'] })], { n: 1, far: 1 });
same('the tile: the far one counted, only the open one named (never one on disks without snapshots)', S.coverCard({}).lines, [T('cover.tile_n', { have: 1, n: 5 }), T('cover.tile_far', { n: 1 }), '◐ c']);

// ---- no schedule at all: every share would read the same — no tile, no section, no word of it, no ⚠ (2026-12-13, 23 rows)
const free = share({ name: 'x', state: 'no', gap: null, places: [ds({ state: 'no', plans: [], newest: null })], unseen: ['disk3'] });
const bare = { state: { plans: { plans: [] }, cover: { places, shares: [free], plain: { tank: ['x'] }, n: 0, of: 1, far: 0 } } };
state([free], bare);
same('no schedule: the overview is off', S.coverOn(), false);
hasnt('no schedule: her greeting says nothing of it', S.bubbleText().join(' '), T('bubble.covered', { have: 0, n: 1 }));
state([free]);
same('a share in no schedule says only that, not which disks sleep; the tile doesn\'t name it', [S.coverOn(), S.coverText(free), S.coverCard({}).lines], [true, T('cover.no'), [T('cover.tile_n', { have: 0, n: 1 })]]);
same('… more than three of them stand folded behind one line, the others as rows; three stay rows', [3, 4].map((n) => {
  state([share({ name: 'a', state: 'yes', gap: null }), ...Array.from({ length: n }, (_, i) => ({ ...free, name: 'n' + i }))], { n: 1 });
  drawn = [];
  S.setView({});
  S.coverSection();
  S.setView(null);
  return [drawn.filter((x) => /(^| )sp-cover( |$)/.test(x.cls)).length, drawn.filter((x) => x.tag === 'summary').map((x) => x.text), drawn.some((x) => x.tag === 'p')];
}), [[4, [], false], [5, [T('cover.none_n', { n: 4 })], false]]);

// ---- what she says: «Tutto a posto» only when nothing is open that the owner can change
const says = (shares, extra) => { state(shares, extra); return S.bubbleText().join(' '); };
has('bubble: only disks without snapshots are left — all well', says([share({ gap: null, places: [ds(), nofs] })], { far: 1 }), T('bubble.all_well'), T('bubble.covered_far', { n: 1 }));
has('bubble: a disk written to since her look is nothing to fix — all well', says([share({ gap: null, since: ['disk1'] })], { n: 1 }), T('bubble.all_well'), T('bubble.covered', { have: 1, n: 1 }));
const else1 = says([share({ gap: null, places: [vms] })], { far: 1 });
has('bubble: subvolumes inside are nothing to fix — all well', else1, T('bubble.all_well'), T('bubble.covered_far_else', { n: 1 }));
hasnt('bubble: … without saying where the rest lies', else1, T('bubble.covered_far', { n: 1 }));
hasnt('bubble: … not while a share waits, is open, or was never looked at', ['part', 'wait', 'look'].map((g) => says([share({ gap: g })])).join(' '), T('bubble.all_well'));
const paused = { state: { plans: { plans: [{ id: 'p', label: 'x', enabled: false }] } } };
has('bubble: every schedule paused is said', says([share({ state: 'no', gap: null })], paused), T('cover.paused'));
hasnt('bubble: … and that is not «all well»', says([share({ state: 'no', gap: null })], paused), T('bubble.all_well'));

// ---- the plain folder: the mover's steps, or only the whole place
const plain = (way, x) => ({ place: 'tank', fs: 'zfs', kind: 'folder', ds: 'tank', state: 'plain', plans: [], newest: null, way, ...x });
const keys = (way, x) => S.coverHowParts(share(), plain(way, x)).map(([k, key]) => (k === 'p' ? '' : k === 'li' ? '- ' : '! ') + key);
state([share()], {});
same('how: the mover — the room and «every share» before the first step', keys('mover'), ['what', 'fix', '! room_pool', '- s1', '- s2_pool', '- s3_pool', '- s4']);
same('how: files on the array too — away only', keys('once').slice(3), ['- s1', '- s2_pool', '- s3_once', '- s4']);
for (const w of ['name', 'system', 'none', 'unmounted']) same(`how: ${w} — no steps, only the whole place in a schedule`, keys(w), ['no_' + w, 'whole']);
state([share()], { places: { ...places, disk2: { fs: 'zfs', array: true } } });
same('how: a ZFS array disk — from all array disks, back only to those with ZFS (tried on Tower: Unraid put it on the xfs disk)', keys('mover', { place: 'disk2', ds: 'disk2' }), ['what', 'fix', '! room_array', '- s1', '- s2_array', '- s3_disks', '- s3_array', '- s4']);
state([share()], { places: { tank: places.tank, disk2: { fs: 'zfs', array: true }, disk5: { fs: 'zfs', array: true } } });
same('how: … every array disk ZFS: nothing to pick', keys('mover', { place: 'disk2', ds: 'disk2' }).filter((k) => k === '- s3_disks'), []);
state([share()], { places: { ...places, disk2: { fs: 'zfs', array: true } }, zfs: { snapshots: [{ id: 'zfs:tank@x', ds: 'tank', name: 'x', t: 1 }] } });
same('how: the pool has snapshots — the room twice; a ZFS disk in the array — the empty dataset', keys('mover'),
  ['what', 'fix', '! room_pool', '! twice', '- s1', '- s2_pool', '- s3_pool', '- s4', 'left']);
for (const k of ['what', 'fix', 'room_pool', 'room_array', 'twice', 's1', 's2_pool', 's3_pool', 's3_once', 's2_array', 's3_disks', 's3_array', 's4', 'left', 'no_name', 'no_system', 'no_none', 'no_unmounted', 'whole']) T('cover.how.' + k, { share: 'x', place: 'y', disks: 'z' });

// ---- «Show»: what really holds the share, and only what has a snapshot
same('show: the dataset with those inside, the whole disk, the whole pool', S.coverHolders(share({ places: [ds(), { place: 'disk1', kind: 'disk', ds: '/mnt/disk1', newest: 4 }, plain('mover', { state: 'yes', newest: 3 })] })),
  [{ ds: 'tank/photos', inside: true }, { ds: '/mnt/disk1', inside: false }, { ds: 'tank', inside: false }]);
same('show: no snapshot yet — nothing to show', S.coverHolders(share({ places: [ds({ state: 'wait', newest: null })] })), []);

// ---- a run that left a place out: its name, never «the disk»
state([share()], { state: { plans: { plans: [{ id: 'p', label: 'Nightly', enabled: true, last_run: 7, skipped: ['zfs:tank/photos', 'zfs:tank/films', 'btrfs:/mnt/disk1'] }] } } });
same('gap: the sleeping places by name', S.coverGaps(), [T('cover.gap.asleep', { plan: T('cover.plan', { name: 'Nightly' }), when: 'D7', targets: 'tank/photos, tank/films, /mnt/disk1', places: 'tank, disk1', n: 2 })]);

// ---- the presets' names: the ending stays whole, 40 characters at most
const long = 'Familienfotos und Videos von Grosseltern 📷';
for (const k of ['hourly_name', 'daily_name']) {
  const end = T('plan.preset.' + k, { name: '' });
  const n = S.presetName(k, long);
  same(`preset ${k}: at most 40 characters, the ending whole`, [[...n].length <= 40, n.endsWith(end)], [true, true]);
  same(`preset ${k}: a short name stays`, S.presetName(k, 'Fotos'), 'Fotos' + end);
}
same('preset: the two never read the same', S.presetName('hourly_name', long) === S.presetName('daily_name', long), false);
same('every text is there, with all it names', [...missing], []);
console.log(JSON.stringify(out));
