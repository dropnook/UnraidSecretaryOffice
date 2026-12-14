/*
 * Ms. Snapshotini's lanes on the page (public/desks/snapshot/desk.js under node) against the agent's table
 * (agent/desks/snapshot-lanes.php snapshotSource()): tests/run.php testSnapshotLanes writes the agent's answer for a
 * list of snapshots of every kind into a file, this compares —
 *   with the agent's word (`src`): the page follows it — whose it is, what goes several at once (only hers), what stays
 *     (Mr. Backupsy's newest, any of his while a backup runs), what her ⋯ menu offers (no rename or hold on his, no
 *     rename on another tool's, «Copy path» never for ZFS);
 *   without it (an older agent's state): the page's own reading of the names gives the same lane.
 *
 *   node tests/snaplanes.js public/desks/snapshot/desk.js <fixture.json>   → one JSON line {pass, fail: [[name, got, want], …]}
 */
'use strict';
const fs = require('fs');

globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
globalThis.Office = {
  scope: () => T, t: T, el: () => ({}), storeJson: () => null, desk: () => {}, places: () => {}, placesFrom: () => {},
  placesTook: () => {}, agent: { running: true }, lang: 'en', fits: () => true, store: () => null,
  tile: (o) => ({ o }), scheduleTile: () => ({}), sections: () => ({ active: () => '', places: () => [], mount: () => false, render() {}, clear() {}, pick() {}, note: () => ({ tile: '' }) }),
  fmt: { size: (b) => `${b}B`, number: (n) => String(n), date: (t) => `D${t}`, relative: (t) => `R${t}`, time: (t) => `H${t}` },
};
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const S = OFFICE_DESK_TESTS.snapshot;
const fx = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));

const out = { pass: 0, fail: [] };
const same = (name, got, want) => {
  const g = JSON.stringify(got), w = JSON.stringify(want);
  if (g === w) out.pass++; else out.fail.push([name, got, want]);
};
const state = (backup) => S.setState({ backup: { prefixes: fx.prefixes, ...backup }, plans: { plans: fx.plans }, zfs: { pools: [], snapshots: [] } });
state({});

for (const c of fx.list) {
  const bare = { holds: [], clones: [], mounts: [], ...c.s };
  const told = { ...bare, src: c.src };
  same(`${c.what}: the page follows the agent's word`, S.laneOf(told), c.src.lane);
  if (c.by_name) same(`${c.what}: by the name alone (an older agent) the same lane`, S.laneOf(bare), c.src.lane);
  same(`${c.what}: several at once only when hers`, S.bulkable(told), c.src.lane === 'hers');
  const menu = S.rowMenu(told).map((i) => i.text || '');
  const partnerHeld = c.src.lane === 'partner';
  same(`${c.what}: «Rename» only on hers`, menu.some((t) => t.startsWith('rename')), c.src.lane === 'hers');
  same(`${c.what}: «Hold» never on Mr. Backupsy's (nor on Docker's, a VM's, a partner's copy)`, menu.includes('hold'),
    ['hers', 'tool', 'unknown'].includes(c.src.lane) && bare.fs === 'zfs');
  same(`${c.what}: «Copy path» only for btrfs`, menu.includes('common.copy_path'), bare.fs === 'btrfs' && !!bare.path);
  if (!partnerHeld) same(`${c.what}: said in the menu whose it is when not hers`, [menu.includes('lane.backup'), menu.includes('lane.foreign')],
    [c.src.lane === 'backup', ['tool', 'unknown'].includes(c.src.lane)]);
}

// what the names alone can't say: a snapshot by hand — an older agent's page keeps it as hers (as before), a new agent
// says «unknown» unless her record knows it
const hand = { id: 'zfs:tank/photos@manual-20261001-0900', fs: 'zfs', pool: 'tank', ds: 'tank/photos', name: 'manual-20261001-0900', holds: [], clones: [], mounts: [] };
same('by hand: an older agent — hers by its name, as before', [S.laneOf(hand), S.bulkable(hand)], ['hers', true]);
same('by hand: the agent says unknown — one at a time', [S.laneOf({ ...hand, src: { lane: 'unknown', by: '' } }), S.bulkable({ ...hand, src: { lane: 'unknown', by: '' } }),
  S.deletable({ ...hand, src: { lane: 'unknown', by: '' } })], ['unknown', false, true]);

// Mr. Backupsy's: his newest stays, an older one goes one at a time; while a backup runs none of his goes
const his = (extra) => ({ id: 'zfs:tank/photos@uso-backup-20261210-0300', fs: 'zfs', pool: 'tank', ds: 'tank/photos', name: 'uso-backup-20261210-0300', holds: [], clones: [], mounts: [],
  src: { lane: 'backup', by: 'backup', ...extra } });
same('his newest: not deletable, never several at once, the menu says why instead of «Delete…»',
  [S.deletable(his({ newest: true })), S.bulkable(his({ newest: true })), S.rowMenu(his({ newest: true })).map((i) => i.text).filter((t) => t && (t.startsWith('delete') || t.startsWith('why.')))],
  [false, false, ['why.engine_newest']]);
same('an older one of his: deletable one at a time, never several at once', [S.deletable(his({})), S.bulkable(his({})), S.rowMenu(his({})).some((i) => i.text === 'delete…')], [true, false, true]);
state({ running: true });
same('a backup runs: none of his is deletable, the menu says why; hers still is',
  [S.deletable(his({})), S.rowMenu(his({})).map((i) => i.text).filter((t) => t && t.startsWith('why.')), S.deletable({ ...hand, src: { lane: 'hers', by: 'made' } })],
  [false, ['why.engine_running'], true]);
state({});

// a partner's copy, its pair still there (task partner-snaps): the agent's word `del` decides — one at a time with «Delete…»
// (its note and tick are the dialog's), the last one of its dataset stays, an older agent's state (no word) keeps hands off
const copy = (src, extra) => ({ id: 'zfs:tank/UnraidSecretaryOffice-partners/a1b2c3d4/share-docs@uso-backup-20261210-0300', fs: 'zfs', pool: 'tank',
  ds: 'tank/UnraidSecretaryOffice-partners/a1b2c3d4/share-docs', name: 'uso-backup-20261210-0300', holds: [], clones: [], mounts: [],
  partner: { id: 'a1b2c3d4', name: 'vault', gone: false }, src: { lane: 'partner', by: 'partner', ...src }, ...extra });
const menuOf = (x) => S.rowMenu(x).map((i) => i.text).filter(Boolean);
same('a partner\'s copy, an older agent: hands off as before — not deletable, the menu only says whose it is',
  [S.deletable(copy({})), S.bulkable(copy({})), menuOf(copy({}))], [false, false, ['partner.hands_off']]);
same('a partner\'s copy that goes: «Delete…» one at a time, never several at once, never renamed or held',
  [S.deletable(copy({ del: 'ok' })), S.bulkable(copy({ del: 'ok' })), menuOf(copy({ del: 'ok' }))], [true, false, ['partner.hands_off', 'delete…']]);
same('a partner\'s copy, the newest of its dataset: goes too', S.deletable(copy({ del: 'ok', newest: true })), true);
same('a partner\'s copy, the last one of its dataset: stays, the menu says why',
  [S.deletable(copy({ del: 'last', newest: true })), menuOf(copy({ del: 'last', newest: true }))], [false, ['partner.hands_off', 'why.partner_last {"name":"vault"}']]);
same('a partner\'s copy somebody mounted or holds: stays, the menu says why',
  [S.deletable(copy({ del: 'ok' }, { mounts: [{ kind: 'fixed', path: '/mnt/x' }] })), menuOf(copy({ del: 'ok' }, { mounts: [{ kind: 'fixed', path: '/mnt/x' }] })),
   S.deletable(copy({ del: 'ok' }, { holds: ['keep'] })), menuOf(copy({ del: 'ok' }, { holds: ['keep'] }))],
  [false, ['partner.hands_off', 'why.partner_mounted'], false, ['partner.hands_off', 'why.held']]);
same('a partner\'s copy in its panel: whose it is, «Delete» when it goes — never hold, rename or files',
  [S.panelOf(copy({ del: 'ok' })).acts, S.panelOf(copy({ del: 'ok' })).why, S.panelOf(copy({ del: 'last' })).acts, S.panelOf(copy({ del: 'last' })).why],
  [['delete'], ['partner.hands_off'], [], ['partner.hands_off', 'why.partner_last {"name":"vault"}']]);
same('a leftover of an ended pair: one at a time as before, no word needed',
  [S.deletable(copy({}, { partner: { id: 'a1b2c3d4', name: null, gone: true } })), S.bulkable(copy({}, { partner: { id: 'a1b2c3d4', name: null, gone: true } }))], [true, false]);
// the one of Mr. Backupsy's a partner's next transfer builds on: marked in its panel, never several at once, «Delete…» stays (the dialog says what follows)
same('the shared one: marked in the panel, deletable one at a time, never several at once',
  [S.panelOf(his({ shared: ['vault', 'attic'] })).why.includes('panel.shared {"names":"vault, attic"}'), S.deletable(his({ shared: ['vault'] })), S.bulkable(his({ shared: ['vault'] })),
   S.panelOf(his({})).why.some((w) => String(w).startsWith('panel.shared'))],
  [true, true, false, false]);
same('the shared one that is also his newest: stays like every newest', S.deletable(his({ shared: ['vault'], newest: true })), false);

// how much deleting frees: said only when known — no answer, no number, or nothing of it estimated: no line at all
same('size known: a number for at least one of them', [S.sizeKnown({ bytes: 0 }, 1), S.sizeKnown({ bytes: 5000, unknown: 1 }, 3), S.sizeKnown({ bytes: 1, asleep: 1, failed: 1 }, 3)], [true, true, true]);
same('size not known: no answer, no number, none of them estimated (all btrfs, all asleep, all failed)',
  [S.sizeKnown(null, 1), S.sizeKnown({}, 2), S.sizeKnown({ bytes: null }, 2), S.sizeKnown({ bytes: 0, unknown: 2 }, 2), S.sizeKnown({ bytes: 0, asleep: 1, failed: 1 }, 2)],
  [false, false, false, false, false]);

process.stdout.write(JSON.stringify(out) + '\n');
