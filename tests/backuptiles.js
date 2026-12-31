/*
 * Mr. Backupsy's overview tiles and the table they filter (public/desks/backup/desk.js, under node; tiles v2, 2026-10-11 —
 * a tile is a section): overviewTiles() — which tiles in the row's order, what each says, the section each shows and
 * which filters the table, the last backup carrying how long it took, the containers' part and a newer tour, the
 * schedule the office's schedule tile (its options: next, last and how it ended, how long a run takes), «Protection», «Changed» and «Restore» —, tileList() (what the switcher gets: ids,
 * keys, sections, the filter's words; every tile before a state), tileNode() (Office.stat with the switcher's attributes
 * spread in), protRows() + protView() — the rows each tile leaves (the flash's own row as an archive or not backed up),
 * the bar's words and «only what isn't protected», a group with no fit keeping its head — and historyRows() (the
 * backups' words). The matcher is core.js's own (Office.fold / filterWords / fits, read from it).
 *
 *   node tests/backuptiles.js public/desks/backup/desk.js public/assets/core.js   → one JSON line {pass, fail: [[name, got, want], …]}
 *
 * tests/run.php testBackupTiles runs it on the server; on the Mac it runs as it is.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const deskFile = process.argv[2] || path.join(__dirname, '../public/desks/backup/desk.js');
const coreFile = process.argv[3] || path.join(__dirname, '../public/assets/core.js');
globalThis.OFFICE_DESK_TESTS = {};
const said = [];             // every node's text as it was made (the nodes keep no children)
let words = null;            // a block that looks at the sentences themselves sets it to a language's texts
const T = (k, p) => (words ? words(k, p || {}) : k + (p ? ' ' + JSON.stringify(p) : ''));
globalThis.Office = {
  scope: () => T, t: T, has: () => false, store: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {},
  selbar: () => {},
  el: (tag, cls, text) => { said.push(text || ''); return { tag, cls, text, dataset: {}, appendChild() {}, append() {} }; },
  place: (anchor, node) => { node.place = anchor; return node; },
  stat: (o) => ({ o, dataset: {} }),
  // the office's schedule tile (core.js, tests/sections.js schedule): here what he hands it
  scheduleTile: (desk, o) => ({ id: 'schedule', key: o.key, place: 'tile.schedule', section: o.section, desk, o }),
  // core.js's label: the level's word, «local + partner (+ offsite)» for partners that received it; the note kept to look at
  backupChip: (level, note) => (level ? { tag: 'span', cls: 'chip', dataset: {}, note: note || null,
    text: note && (note.partners || []).length && level !== 'none' ? (level === 'offsite' ? 'protect.partner_offsite' : 'protect.partner') : 'protect.' + level } : null),
  fmt: { date: (t) => `date(${t})`, relative: (t) => `rel(${t})`, size: (b) => `${b} B`, number: (n) => String(n), bitrate: (m) => `${m} Mbit/s`, cron: (c) => `cron(${c})`,
    duration: (s) => `${Math.round(s / 60)} min`, time: (t) => `time(${t})` },
};
// core.js's matcher as it is (the block between «const fold» and the next helper)
const core = fs.readFileSync(coreFile, 'utf8');
const a = core.indexOf('const fold = '), z = core.indexOf('/** Text or a node');
new Function('Office', core.slice(a, z))(globalThis.Office);
(0, eval)(fs.readFileSync(deskFile, 'utf8'));
const B = OFFICE_DESK_TESTS.backup;

const out = { pass: 0, fail: [] };
const same = (name, got, want) => {
  const g = JSON.stringify(got), w = JSON.stringify(want);
  if (g === w) out.pass++; else out.fail.push([name, got, want]);
};

// ---------------------------------------------------------------- a server: Kopia on, the flash in a snapshot
const NOW = 1791600000;
Date.now = () => (NOW + 60) * 1000;          // the page's clock: the tests' (a next time «in 5 hours», never one already past)
// a share at «kopia» has its good copy offsite (the rows go by results: the truth review P2)
const share = (name, mode, more) => ({ name, mode, method: 'auto', retention: null, ignores: [], excluded: [], locations: ['maple'], fs: ['zfs'],
  last: mode === 'kopia' ? { ok: true, good: NOW - 3600, time: NOW - 3600, seconds: 5 } : null, ...more });
const vm = (name, more) => ({ name, running: true, configured: true, mode: 'snapshot', prepare: 'freeze', retention: null, share: 'domains', share_mode: 'snapshot',
  snap: 'yes', own: [`maple/domains/${name}`], disks: [], last: null, ...more });
const app = (name, files, more) => ({ name, folder: name, type: 'template', result: 'ok', stale: false, run: 'r1', time: NOW - 3600, bytes: 100,
  files: files.map((what) => ({ what, path: `${name}/${what}`, bytes: 10, run: 'r1', time: NOW - 3600 })), ...more });
const run = (started, more) => ({ run: 'r' + started, started, finished: started + 14, result: 'ok', message: '', errors: 0, warnings: 0, downtime: 65,
  packages: null, kopia: [{ name: 'appdata', ok: true, seconds: 5 }], kopia_skipped: [], kopia_asleep: [], asleep: null, log: 'run.log', ...more });
// a row's protection as the agent sends it (1.99.8, F2: backupProtectionRows() — tests/run.php testBackupProtectionRows reckons
// it); a row the state names none of: its level as set (an older agent)
const P = (level, more) => ({ level, set: level, why: [], since: null, partners: [], missed: [], ...more });
const base = () => ({
  found: true, compatible: true, running: false,
  // the backup place (media) goes to Vault: media, its packages and its flash … what the agent says of them
  protection: { 'share:media': P('local', { partners: ['Vault'] }), place: P('local', { partners: ['Vault'] }), 'app:immich': P('local', { partners: ['Vault'] }),
    'app:nextcloud': P('local', { partners: ['Vault'] }), 'app:emby': P('offsite', { partners: ['Vault'] }) },
  settings: { kopia_enabled: true, dumps: [{ container: 'immich_postgres', type: 'postgres' }], nextcloud: [], flash: 'snapshot', dumps_share: 'media',
    zfs_retention: '7 4 6', kopia_keep: {} },
  shares: [share('appdata', 'kopia'), share('Écoles', 'snapshot', { locations: ['hazel'] }), share('media', 'snapshot'), share('system', 'off'),
    share('flash', 'kopia', { method: 'flash', locations: ['boot'], flash: true, last: { ok: true, good: NOW - 7200, time: NOW - 7200 } })],
  vms: [vm('win'), vm('lab', { configured: false }), vm('old', { mode: 'off' })],
  items: [{ kind: 'vm', name: 'win', last: { ok: true, good: NOW - 3600 } }, { kind: 'app', name: 'emby', last: { ok: true, good: NOW - 3600 } }],
  packages: { found: true, time: NOW - 3600, base: '/mnt/user/media/unraid-backup', apps: [app('immich', ['dump', 'template']), app('nextcloud', ['template'], { result: 'errors' }),
    app('emby', ['sqlite', 'template'])], vms: [], old_runs: 0 },
  containers: { up: true, total: 10, running: 8, kept: 6, stopped: 2, kopia: { name: 'kopia', exists: true, running: true } },
  partners: [{ id: 'p1', name: 'Vault', units: ['place'], current: null,
    last: { sent: 2, bytes: 2048, mbit: 80, time: NOW - 600, units: [{ unit: 'place' }], skipped: [{ unit: 'share:x', why: 'not_agreed' }], failed: [] } }],
  schedule: { script: true, frequency: 'custom', custom: '30 4 * * *', enabled: true, next: NOW + 18000 },
  status: { mode: 'backup', finished: NOW - 3000, result: 'ok' },
  history: [run(NOW - 3600, { result: 'warnings', warnings: 1 }), run(NOW - 90000)],
  skips: [{ time: NOW - 50000, reason: 'skipped_busy_setup' }],
  dumps: [], drift: null,
});

const byKeyOf = (list, k) => list.find((t) => t.key === k) || null;
// ---------------------------------------------------------------- overviewTiles(): a tile is a section (tiles v2)
B.setState(base());
let tiles = B.overviewTiles();
const byKey = (k) => tiles.find((t) => t.key === k) || null;
same('tiles: which, in the row\'s order (no «Took», «Containers» or «Last tour» of their own; drift only with something drifted)',
  tiles.map((t) => t.key), ['last', 'schedule', 'targets', 'dumps', 'apps', 'vms', 'flash', 'prot', 'partners', 'restore']);
same('tiles: the section each shows (the table shared by the filter tiles and «Protection»)', tiles.map((t) => t.section),
  ['history', 'schedule', 'targets', 'prot', 'prot', 'prot', 'prot', 'prot', 'partners', 'restore']);
same('tiles: which filters the table (the others show their section whole)', tiles.map((t) => t.filters),
  [null, null, null, 'dumps', 'apps', 'vms', 'flash', null, null, null]);
same('tiles: no dialog opener any more (the schedule is a section with «Change…»)', tiles.filter((t) => 'dialog' in t).length, 0);
same('tiles: the row\'s ids are the switcher\'s (TILES), in its order', tiles.map((t) => t.key),
  B.TILES.map(([id]) => id).filter((id) => tiles.some((t) => t.key === id)));
const last = byKey('last');
same('last backup: the result, its date and how long it took in the first sub line',
  [last.value, last.sub[0]], ['result.warnings', `date(${NOW - 3600}) · 14\u00a0s`]);
same('last backup: the containers\' part in the second (downtime, stopped, kept running)', last.sub[1],
  'stat.downtime {"duration":"1 min"} · stat.ct_stopped {"n":2} · stat.ct_kept {"n":6}');
same('last backup: no third line while no tour came after it', last.sub.length, 2);
// the office's schedule tile (Office.scheduleTile, 2026-10-30): his schedule as it is, the last backup and how it ended
// («warnings» = partly done), how long a run takes and when it should be done; no own value while the engine is set up
const sched = () => byKey('schedule').sched;
same('schedule: the office\'s schedule tile — his schedule, no own value, the last backup partly done, the run\'s length and end',
  [sched().key, sched().schedule.custom, sched().value, sched().last, sched().sub, sched().alert, byKey('schedule').alert],
  ['stat.schedule', '30 4 * * *', '', { at: NOW - 3586, how: 'partly' }, [`schedule.duration {"duration":"0 min","end":"time(${NOW + 18014})"}`, ''], false, false]);
same('partners: one short line per partner, the whole text in the tip (the section has a row each, the search\'s anchor)',
  [byKey('partners').sub, byKey('partners').tip.startsWith('partner.tile_sent'), byKey('partners').alert],
  [[`partner.short_sent {"name":"Vault","when":"rel(${NOW - 600})"} · partner.short_skipped {"n":1}`], true, true]);
same('flash: snapshot + offsite, its last copy', [byKey('flash').value, byKey('flash').sub], ['stat.flash_offsite', [`stat.flash_last {"when":"rel(${NOW - 7200})"}`]]);
// the backup place (media) goes to Vault: media and its two packages count «local + partner» (2026-10-23), not «only local»
same('protection: the rows not protected as its value, the levels in its line, alert while any',
  [byKey('prot').value, byKey('prot').sub, byKey('prot').alert],
  ['stat.prot_off {"n":4}', ['protection_sum_partner {"kopia":4,"partner":3,"snapshot":2,"off":2}'], true]);
same('restore: without Mr. Restori\'s certificate his name and where the backups lie', [byKey('restore').value, byKey('restore').sub, byKey('restore').alert],
  ['restore.name', ['stat.restore_where'], false]);

// the very first run on a server going (2026-12-13, the tester of 1.99.9: «18 not protected», «1 not backed up» while it was
// just backing them up): no alarm of what isn't there yet; a later run, a tour and an agent that doesn't say as ever
const during = (more) => { const s = base(); s.protection['vm:win'] = P('none'); s.vms = [vm('win')]; B.setState({ ...s, ...more }); const of = (k) => B.overviewTiles().find((t) => t.key === k);
  return [of('prot').value, of('prot').alert || false, of('vms').sub[0].includes('vm_unsafe')]; };
const ever = during({});
same('first run going: «Protection» says so, no alert, no VM «not backed up»', during({ running: true, first_run: null, holder: { holder: 'backup' } }), ['stat.prot_first', false, false]);
same('… a later run, a tour before the first run, an agent that says nothing of it, nothing running: as ever',
  [during({ running: true, first_run: NOW - 90000, holder: { holder: 'backup' } }), during({ running: true, first_run: null, holder: { holder: 'check' } }), during({ running: true, holder: { holder: 'backup' } }), during({ first_run: null })],
  [ever, ever, ever, ever]);
same('… as ever is with its alarms', [ever[0].startsWith('stat.prot_off'), ever[1], ever[2]], [true, true, true]);

// the tour: the last backup's third line, only when it finished after the last backup
let s = base();
s.status = { mode: 'check', finished: NOW - 60, result: 'ok' };
B.setState(s);
same('tour: newer than the last backup - the last backup\'s third line, no tile of its own',
  [B.overviewTiles().find((t) => t.key === 'last').sub[2], B.overviewTiles().some((t) => t.key === 'tour')],
  [`stat.tour_line {"what":"stat.last_check","result":"result.ok","when":"rel(${NOW - 60})"}`, false]);
s.status = { mode: 'check', finished: NOW - 60, result: 'errors' };
B.setState(s);
same('tour: one that went wrong makes the tile alert', B.overviewTiles().find((t) => t.key === 'last').alert, true);
s.status = { mode: 'dryrun', finished: NOW - 7200, result: 'ok' };
B.setState(s);
same('tour: older than the last backup - not said', B.overviewTiles().find((t) => t.key === 'last').sub.length, 2);
s.history = [];
B.setState(s);
same('tour: no backup yet - said under «no backup yet»', B.overviewTiles().find((t) => t.key === 'last').sub,
  ['bubble.no_runs', `stat.tour_line {"what":"stat.last_dryrun","result":"result.ok","when":"rel(${NOW - 7200})"}`]);
// the schedule off; Docker off; no settings yet
s = base();
s.schedule = { script: true, frequency: 'disabled', custom: null, enabled: false, next: null };
s.containers = { up: false };
B.setState(s);
tiles = B.overviewTiles();
same('schedule off: the tile\'s «Off» (no own value), alert, «click to set it», no run\'s length, its section',
  [sched().value, sched().alert, sched().sub.filter(Boolean), byKey('schedule').section], ['', true, ['stat.schedule_hint'], 'schedule']);
same('Docker off: said in the last backup\'s sub line', byKey('last').sub[1], 'common.docker_off');
s.schedule = { script: false, enabled: false };
s.history = [];
B.setState(s);
tiles = B.overviewTiles();
same('schedule not set up yet: «not scheduled» as its value, alert, «click to set it», not run yet',
  [sched().value, sched().alert, sched().sub.filter(Boolean), sched().last], ['stat.not_scheduled', true, ['stat.schedule_hint'], null]);
s = base();
s.running = true;
s.status = { mode: 'backup', started: NOW - 120, result: 'running' };
B.setState(s);
tiles = B.overviewTiles();
same('schedule: a backup going on — «Running now» on the tile', sched().last, { at: NOW - 120, how: 'running' });
s.status = { mode: 'check', started: NOW - 120, result: 'running' };
s.history[0] = run(NOW - 3600, { result: 'aborted', message: 'array_stopping' });
B.setState(s);
tiles = B.overviewTiles();
same('schedule: a tour going on is no backup — the last backup (an array stop: stopped)', sched().last, { at: NOW - 3586, how: 'stopped' });
// drift and the drill
s = base();
s.drift = { time: NOW - 300, items: [{ level: 'warn', code: '', value: '', text: 'x' }, { level: 'info', code: '', value: '', text: 'y' }] };
B.setState(s);
tiles = B.overviewTiles();
same('drift: a tile «Changed» before «Restore» while something drifted — its count, when checked, alert for a warning',
  [tiles.map((t) => t.key).slice(-2), byKey('drift').value, byKey('drift').sub, byKey('drift').alert, byKey('drift').section],
  [['drift', 'restore'], 'stat.drift_n {"n":2}', [`drift_checked {"when":"rel(${NOW - 300})"}`], true, 'drift']);
s.drift.items = [{ level: 'info', code: '', value: '', text: 'y' }];
B.setState(s);
same('drift: only infos - no alert', B.overviewTiles().find((t) => t.key === 'drift').alert, false);
Office.desks = new Map([['restore', { hired: true }]]);
s.drill = { result: 'failed', ended: NOW - 86400, proven: 5, total: 6, failed: ['immich'] };
B.setState(s);
same('restore: Mr. Restori hired — his drill\'s certificate, a failed one alerts', ['value', 'sub', 'alert'].map((k) => B.overviewTiles().find((t) => t.key === 'restore')[k]),
  ['stat.drill_failed', [`date(${NOW - 86400})`], true]);
delete Office.desks;

// ---------------------------------------------------------------- tileList() and tileNode(): what the switcher gets
B.setState(base());
let list = B.tileList();
same('tileList: the switcher\'s tiles — id, lang key (its place), the filter\'s words in the note line',
  list.map((x) => [x.id, x.key, x.filters || null]),
  [['last', 'stat.last', null], ['schedule', 'stat.schedule', null], ['targets', 'tile.kopia', null], ['dumps', 'tile.dumps', 'tile.dumps'],
    ['apps', 'tile.apps', 'tile.apps'], ['vms', 'tile.vms', 'tile.vms'], ['flash', 'tile.flash', 'tile.flash'], ['prot', 'tile.prot', null],
    ['partners', 'partner.tile', null], ['restore', 'tile.restore', null]]);
same('tileList: the filter tiles and «Protection» share the table (prot), every other tile brings its own section',
  list.map((x) => (typeof x.section === 'string' ? x.section : typeof x.section)),
  ['function', 'function', 'function', 'prot', 'prot', 'prot', 'prot', 'prot', 'function', 'function']);
B.setState(null);
list = B.tileList();
same('tileList: no state yet - every tile of the row (a route or the search may name any), the filter tiles marked as such',
  [list.map((x) => x.id), list.filter((x) => x.filters).map((x) => x.id)],
  [B.TILES.map(([id]) => id), ['dumps', 'apps', 'vms', 'flash']]);
B.setState(base());
tiles = B.overviewTiles();
const attrs = { on: () => 1, pressed: true, active: true, controls: 'backup-sections', filters: 'bk-protection', mark: 'common.tile_filter', place: 'tile.vms' };
const vmsNode = B.tileNode(tiles.find((t) => t.key === 'vms'), attrs).o;
same('tileNode: Office.stat with the tile\'s words and the switcher\'s attributes spread in (the click, pressed, controls, filters, mark, place)',
  [vmsNode.label, vmsNode.value, typeof vmsNode.on, vmsNode.pressed, vmsNode.controls, vmsNode.filters, vmsNode.mark, vmsNode.place],
  ['stat.vms', '3', 'function', true, 'backup-sections', 'bk-protection', 'common.tile_filter', 'tile.vms']);
same('tileNode: a partner\'s sub line is plain text (the anchor partner:<id> is its row in the section)', B.tileNode(tiles.find((t) => t.key === 'partners'), {}).o.sub.every((x) => typeof x === 'string'), true);

// ---------------------------------------------------------------- the counts: rows each filter tile leaves
B.setState(base());
same('counts: rows each tile shows (offsite: appdata, the flash, a VM with its own source, an app with its own; dumps; apps; VMs; flash)',
  B.protTileCounts(), { kopia: 4, flash: 1, vms: 3, apps: 3, dumps: 1 });

// ---------------------------------------------------------------- protView(): what each tile leaves, words, «only …»
const rows = B.protRows();
const W = (text) => Office.filterWords(text);
const view = (f) => {
  const v = B.protView(rows, { words: [], only: false, tile: '', ...f });
  const g = {};
  Object.keys(v.groups).forEach((k) => { g[k] = v.groups[k] === null ? null : v.groups[k].map((r) => r.name); });
  return { g, n: v.n, total: v.total };
};
same('rows: shares (offsite, local, off; the flash among them), VMs, apps', rows.map((r) => `${r.kind}:${r.name}`),
  ['share:appdata', 'share:flash', 'share:Écoles', 'share:media', 'share:system', 'vm:win', 'vm:lab', 'vm:old', 'app:immich', 'app:nextcloud', 'app:emby']);
same('no filter: everything', view({}), { g: { share: ['appdata', 'flash', 'Écoles', 'media', 'system'], vm: ['win', 'lab', 'old'], app: ['immich', 'nextcloud', 'emby'] }, n: 11, total: 11 });
same('tile offsite: shares with Kopia, VMs and apps that go offsite', view({ tile: 'kopia' }),
  { g: { share: ['appdata', 'flash'], vm: ['win'], app: ['emby'] }, n: 4, total: 11 });
same('tile databases: the apps with a dump; the other groups not drawn', view({ tile: 'dumps' }), { g: { share: null, vm: null, app: ['immich'] }, n: 1, total: 11 });
same('tile packages: the apps group', view({ tile: 'apps' }), { g: { share: null, vm: null, app: ['immich', 'nextcloud', 'emby'] }, n: 3, total: 11 });
same('tile VMs: the VMs group', view({ tile: 'vms' }), { g: { share: null, vm: ['win', 'lab', 'old'], app: null }, n: 3, total: 11 });
same('tile flash: the flash row', view({ tile: 'flash' }), { g: { share: ['flash'], vm: null, app: null }, n: 1, total: 11 });
same('words: a pool (the shares\' locations, the VMs\' datasets)', view({ words: W('maple') }).n, 6);
same('words: accents folded, case', view({ words: W('ECOLES') }).g.share, ['Écoles']);
same('words: the protection word as the row shows it (a VM not set up shows its share\'s)', view({ words: W('protect.none') }).g, { share: ['system'], vm: ['old'], app: [] });
same('words: a group drawn but with no fit keeps its head (an empty list: one «nothing fits» line)', view({ words: W('immich') }).g,
  { share: [], vm: [], app: ['immich'] });
same('only what isn\'t protected: a share off, a VM not set up or left out, a package with errors', view({ only: true }).g,
  { share: ['system'], vm: ['lab', 'old'], app: ['nextcloud'] });
same('only + tile VMs', view({ only: true, tile: 'vms' }), { g: { share: null, vm: ['lab', 'old'], app: null }, n: 2, total: 11 });
same('the unprotected rows in all (the switch is offered while there are any)', B.protView(rows, { words: [], only: false, tile: '' }).off, 4);
// Kopia off: nothing goes offsite
s = base();
s.settings.kopia_enabled = false;
B.setState(s);
same('Kopia off: the offsite tile counts nothing, the flash still has its row', [B.protTileCounts().kopia || 0, B.protTileCounts().flash],
  [0, 1]);
same('Kopia off and no extra target: no «Targets» tile at all', B.overviewTiles().some((t) => t.key === 'targets'), false);
s.settings.flash = 'tar';
s.shares = s.shares.filter((x) => !x.flash);
B.setState(s);
same('flash as an archive: a row of its own (as protected as the backup place: media is a snapshot share - local)',
  [B.protTileCounts().flash, B.protRows().filter((r) => r.id === '\u0000flash').map((r) => [r.name, r.level, r.off, r.x.archive])],
  [1, [['flash', 'local', false, true]]]);
same('flash as an archive: its row stands with the local shares (before what isn\'t backed up)', B.protRows().filter((r) => r.kind === 'share').map((r) => r.name),
  ['appdata', 'Écoles', 'media', 'flash', 'system']);
s.settings.flash = 'off';
B.setState(s);
same('flash not backed up: its row says so and counts as unprotected', B.protRows().filter((r) => r.id === '\u0000flash').map((r) => [r.level, r.off]), [['none', true]]);
same('flash not backed up: the protection tile counts it', B.overviewTiles().find((t) => t.key === 'prot').value, 'stat.prot_off {"n":5}');

// ---------------------------------------------------------------- historyRows(): the backups' words
B.setState(base());
const h = B.historyRows();
same('history: runs and skips newest first', h.map((x) => (x.skip ? 'skip' : 'run')), ['run', 'skip', 'run']);
same('history: the words - the date as the row shows it, the result', h.map((x) => x.hay.slice(0, 2)),
  [[`date(${NOW - 3600})`, 'result.warnings'], [`date(${NOW - 50000})`, 'result.skipped'], [`date(${NOW - 90000})`, 'result.ok']]);
same('history: a word fits its rows only', h.filter((x) => Office.fits(W('warnings'), x.hay)).length, 1);

// ---------------------------------------------------------------- progress(): the very first backup's rough estimate (2026-10-15)
{
  const now = Math.floor(Date.now() / 1000);
  const GB = 10 ** 9;
  const run = (o) => ({ found: true, running: true, estimates: { sources: {}, before: null, prepare: null, total: null, partner: {} }, upload: null, rough: null,
    status: { run: 'r1', mode: 'backup', phase: 'kopia', started: now - 7200,
      kopia: { planned: ['appdata', 'media', 'flash'], done: [{ name: 'appdata', ok: true, seconds: 1000 }], current: 'media', current_since: now - 1000 } }, ...o });
  // appdata 100 GB in 1000 s, media 500 GB: 100 GB read in its first 1000 s → 200 GB in 2000 s = 100 MB/s, 400 GB left = 4000 s
  const up = { source: 'media', first: true, since: now - 1000, size: 500 * GB, read: 100 * GB, sent: 0, rate: null, left: null, time: now };
  B.setState(run({ upload: up, rough: { sizes: { appdata: 100 * GB, media: 500 * GB, flash: null }, complete: true } }));
  let p = B.progress();
  same('first estimate: the first backup in the Kopia step — rough, from this run\'s rate (done + going up), the flash as nothing',
    [p.rough, Math.round(p.eta - now), p.percent], [true, 4000, 64]);
  same('first estimate: the run card and the bubble say it is rough', [B.bubbleText().some((x) => x.startsWith('bubble.eta_rough'))], [true]);
  // the one going up measured on its own (windowed rate, left): its own measure; the next source at this run's rate
  B.setState(run({ upload: { ...up, rate: 50 * 10 ** 6, left: 3000 }, status: { ...run().status, kopia: { planned: ['media', 'isos'], done: [], current: 'media', current_since: now - 1000 } },
    rough: { sizes: { media: 500 * GB, isos: 10 * GB }, complete: true } }));
  p = B.progress();
  same('first estimate: the one going up by its own measure, the next at this run\'s rate (100 GB in 1000 s)', [p.rough, Math.round(p.eta - now)], [true, 3100]);
  // a size not known (a place that isn't ZFS): no estimate, as before
  B.setState(run({ upload: up, rough: { sizes: { appdata: 100 * GB, media: 500 * GB, flash: null, isos: null }, complete: true },
    status: { ...run().status, kopia: { ...run().status.kopia, planned: ['appdata', 'media', 'isos'] } } }));
  same('first estimate: a source of unknown size — none', [B.progress().eta, B.progress().rough], [null, false]);
  // no sizes yet (an agent before this, or not looked at yet): none
  B.setState(run({ upload: up }));
  same('first estimate: without the sizes — none, as before', B.progress().eta, null);
  // before the upload: none yet, and the card says a rough one comes
  B.setState(run({ status: { ...run().status, phase: 'snapshots', kopia: { planned: ['appdata'], done: [], current: null } } }));
  same('first estimate: before the upload — none yet, a rough one announced', [B.progress().eta, B.progress().firstRun], [null, true]);
  // a later run: unchanged — earlier runs' durations, never rough
  B.setState(run({ estimates: { sources: { appdata: 60, media: 600, flash: 5 }, prepare: 100, total: 900, partner: {} }, upload: null,
    rough: { sizes: { appdata: 1, media: 1 }, complete: true }, status: { ...run().status, kopia: { ...run().status.kopia, current_since: now - 100 } } }));
  p = B.progress();
  same('first estimate: a later run goes by earlier runs, never rough', [p.rough, Math.round(p.eta - now), p.overdue], [false, 505, false]);
}

// ---------------------------------------------------------------- found on a real server with a USB disk (2026-12-14): the run's extra targets
{
  const now = Math.floor(Date.now() / 1000);
  const est = { sources: { appdata: 60 }, prepare: 100, total: 1740, partner: {} };
  const tg = (o) => ({ id: 'a1b2c3d4', kind: 'usb', mode: 'files', name: 'WD', state: 'yes', result: 'planned', why: null, done: [], first_copy: false, current: null, current_since: null, ...o });
  const run = (targets, o) => ({ found: true, running: true, estimates: est, upload: null, rough: null, target_now: [], targets: [],
    status: { run: 'r1', mode: 'backup', phase: 'kopia', started: now - 600, kopia: { planned: ['appdata'], done: [{ name: 'appdata', ok: true, seconds: 50 }], current: null, current_since: null }, targets }, ...o });
  // Kopia done, the USB disk's first copy going on: no time, never «99 % · 0 min»
  const t1 = tg({ result: 'running', first_copy: true, current: 'Fotos', current_since: now - 720, done: [{ name: 'UnraidSecretaryOffice', ok: true, seconds: 20, finished: now - 720 }] });
  B.setState(run([t1], { target_now: [{ id: 'a1b2c3d4', used: 412 * 10 ** 9, size: 4 * 10 ** 12 }] }));
  let p = B.progress();
  same('run card: a USB disk on its first copy after Kopia - no time and no percent, the disk named', [p.eta, p.percent, p.targetFirst && p.targetFirst.name], [null, null, 'WD']);
  const l = B.targetRunLine(t1);
  same('run card: the target\'s line - its name, the unit it writes and since when, what is done, how much lies on the disk, no time on a first copy',
    [l.cls, l.name, l.info], ['current', 'run_target.name {"name":"WD"}',
      'run_target.now {"what":"Fotos","d":"12 min"} · run_target.done {"n":1} · run_target.used {"used":"412000000000 B","size":"4000000000000 B"} · run_target.first']);
  // a later copy: at least what is left of a whole run's usual length (29 min)
  B.setState(run([tg({ result: 'running', current: 'Fotos', current_since: now - 60 })]));
  p = B.progress();
  same('run card: a later copy onto the disk - the time left of a whole run, not 0', [Math.round(p.eta - now), p.percent < 99], [1140, true]);
  // its turn still to come, a first copy: no time either; a disk left out this run (skipped) changes nothing
  B.setState(run([tg({ first_copy: true })]));
  same('run card: a first copy still to come - no time', B.progress().eta, null);
  B.setState(run([tg({ result: 'skipped', first_copy: true })]));
  same('run card: a disk left out this run (not plugged in) - the time as before', Math.round(B.progress().eta - now), 0);
  // engine 2.99.9: the storage does not answer - said since when, no time left told while it lasts; over again: as before
  const q = (kopia, targets) => { const r = run(targets || []); r.status.kopia = { ...r.status.kopia, ...kopia }; B.setState(r); return B.progress(); };
  p = q({ planned: ['appdata', 'media'], current: 'media', current_since: now - 400, silent_since: now - 180 });
  same('silent storage: the run card says since when and tells no time left', [p.silent, p.eta, p.restEta, B.bubbleText().filter((x) => /^silent|eta/.test(x))],
    [{ since: now - 180, name: '' }, null, null, [`silent.now {"when":"time(${now - 180})","name":""}`]]);
  p = q({ planned: ['appdata', 'media'], current: 'media', current_since: now - 400, silent_since: null });
  same('silent storage: it answers again - nothing said', [p.silent, B.bubbleText().some((x) => x.startsWith('silent'))], [null, false]);
  const t2 = tg({ kind: 's3', name: 'B2', result: 'running', current: 'Fotos', current_since: now - 720, silent_since: now - 180 });
  p = q({}, [t2]);
  same('silent storage: an extra target\'s, named, in its own line too', [p.silent, p.eta, B.targetRunLine(t2).info.includes(`silent.short {"when":"time(${now - 180})"}`)],
    [{ since: now - 180, name: 'B2' }, null, true]);
  // «Stop the run?»: plain files onto the disk are no Kopia
  same('stop: plain files being copied say so, Kopia\'s upload says Kopia', [B.abortNowText(run([tg({ result: 'running' })]).status), B.abortNowText(run([]).status), B.abortNowText({ ...run([]).status, phase: 'snapshots' })],
    ['abort_files {"name":"WD"}', 'abort_kopia', '']);
  // F6b: the tile «Targets» while a run goes on - its own Kopia part counts once every planned source is through, not yesterday's
  const part = (kopia, more = {}) => { const r = run([tg({ result: 'running' })]); r.status = { ...r.status, kopia, ...more }; B.setState(r); return B.mainRunDone(); };
  const did = (name, ok, finished) => ({ name, ok, seconds: 5, finished });
  same('targets tile: the running backup\'s Kopia part - done, one still to come, one going on, some skipped, a tour',
    [part({ planned: ['a', 'b'], current: null, done: [did('a', true, now - 900), did('b', false, now - 600)] }), part({ planned: ['a', 'b'], current: null, done: [did('a', true, now - 900)] }),
      part({ planned: ['a'], current: 'a', done: [did('a', true, now - 900)] }), part({ planned: [], current: null, done: [] }),
      part({ planned: ['a'], current: null, done: [did('a', true, now - 900)] }, { mode: 'check' })].map((x) => x && x.finished), [now - 600, null, null, null, null]);
  part({ planned: ['a', 'b'], current: null, done: [did('a', true, now - 900), did('b', false, now - 600)] });
  same('targets tile: ... the row says the same', B.mainLast(), { finished: now - 600, result: 'warnings' });
  // «Start backup»: a target whose first copy is still to come is named beside the last runs' length
  const st = run([], { running: false, status: null });
  st.targets = [{ id: 'a1b2c3d4', name: 'WD', kind: 'usb', mode: 'files', ok: true, present: true, last: { result: 'aborted', finished: now - 3600, first_done: false } },
    { id: '0badc0de', name: 'Old', kind: 'usb', mode: 'kopia', ok: true, present: false, last: null }];
  B.setState(st);
  same('start: the last runs\' length, and the first copy onto the disk on top (one not plugged in left out)', B.startHint(), 'start_hint_first {"duration":"29 min","names":"WD"}');
  st.targets[0].last.first_done = true;
  B.setState(st);
  same('start: ... its first copy made - the length alone', B.startHint(), 'start_hint {"duration":"29 min"}');

  // K24 (2026-12-31): a disk full for days was «the first copy» every night. Full last time and still: said as that everywhere, the estimate goes on without it
  const GB = 2 ** 30;
  const FULL = { kind: 'full', since: now - 5 * 86400, sure: true, at: now - 86400, free: 2 * GB, whole_gb: false, nothing: true, broke: null, units: [], none: ['Shares/Fotos', 'VMs/win'] };
  const disk = (full, o) => ({ id: 'a1b2c3d4', name: 'WD', kind: 'usb', mode: 'files', ok: true, present: true, level: 'usb', full, last: { result: 'failed', why: 'full', finished: now - 86400, first_done: false }, ...o });
  const night = (t, full, o) => { B.setState({ ...run([tg({ first_copy: true, ...t })], o), targets: [disk(full)] }); return B.progress(); };
  const since = `targets.full.since {"when":"date(${now - 5 * 86400})"}`;
  const free = `targets.full.free {"free":"${2 * GB} B"}`;
  const none = 'targets.full.none {"what":"targets.unit.share {\\"name\\":\\"Fotos\\"}, targets.unit.vm {\\"name\\":\\"win\\"}"}';
  p = night({}, FULL);
  same('full target: its turn still to come - the estimate goes on without it, no first copy, the disk named as full', [Math.round(p.eta - now), p.targetFirst, (p.targetsFull || []).map((x) => x.name)], [1140, null, ['WD']]);
  same('full target: ... its line in the run card says full, how much was free, what has no copy there', B.targetRunLine(tg({ first_copy: true })).info, ['run_target.full', free, none, 'run_target.next'].join(' · '));
  const unmeasured = { ...FULL, free: null };
  night({}, unmeasured);
  same('full target: never measured - «unknown», no number', B.targetRunLine(tg({ first_copy: true })).info.includes('targets.full.free {"free":"targets.full.unknown"}'), true);
  B.setState({ ...run([tg({ first_copy: true })], { estimates: { ...est, total: null } }), targets: [disk(FULL)] });
  same('full target: no whole run to go by, the full disk alone waits - it doesn\'t take the estimate away', B.progress().eta !== null, true);
  const size = 3000 * GB;
  const wr = { result: 'running', current: 'Fotos', current_since: now - 60 };
  p = night(wr, FULL, { target_now: [{ id: 'a1b2c3d4', used: size - 3 * GB, size }] });
  same('full target: it is being written, no more room than then - full, no first copy', [p.targetFirst, B.targetRunLine(tg({ first_copy: true, ...wr })).info.endsWith('run_target.full')], [null, true]);
  p = night(wr, FULL, { target_now: [{ id: 'a1b2c3d4', used: size - 900 * GB, size }] });
  same('full target: it has room again - its first copy as before, no time', [p.targetFirst && p.targetFirst.name, p.eta, p.targetsFull || [], B.targetRunLine(tg({ first_copy: true, ...wr })).info.endsWith('run_target.first')], ['WD', null, [], true]);
  p = night({ ...wr, done: [{ name: 'Media', ok: true, seconds: 5, finished: now }] }, unmeasured);
  same('full target: how much was free is not known, a part went there - it has room again', p.targetFirst && p.targetFirst.name, 'WD');
  p = night({}, null);
  same('full target: the agent says it has room - today\'s way', [p.targetFirst && p.targetFirst.name, p.eta], ['WD', null]);
  p = night({}, { ...FULL, kind: 'tight', units: ['Shares/Fotos'] });
  same('full target: only a part no longer fits - no first copy, and not «full» either', [p.targetFirst, p.targetsFull || [], B.targetRunLine(tg({ first_copy: true })).info], [null, [], 'run_target.next']);
  night({ result: 'failed', why: 'full' }, FULL);
  const over = ['failed', 'warnings', 'skipped'].map((result) => { const x = B.targetRunLine(tg({ result, why: 'full' })); return [x.cls, x.mark, x.info]; });
  same('full target: its step over (failed, some copied, left out as full) - since when, how much is free, what is missing; never a bare «failed»', over, over.map(() => ['failed', '!', [since, free, none].join(' · ')]));
  // the start's hint, the rows, the tile
  const idle = (full, o) => { B.setState({ ...run([], { running: false, status: null }), targets: [disk(full, o)] }); return B.targetRows().find((r) => r.id === 'a1b2c3d4'); };
  let row = idle(FULL);
  same('full target: «Start backup» says full, not first copy', B.startHint(), `start_hint {"duration":"29 min"} start_hint_full ${JSON.stringify({ name: 'WD', what: [since, free, none].join(' · ') })}`);
  same('full target: its row - first in the list, not up to date, last tried', [row.rank, row.current, !!row.full, B.targetLastText(row)], [0, false, true, `targets.last_tried {"when":"rel(${now - 86400})"}`]);
  let tile = B.targetsTile({});
  same('full target: the tile says since when, how much was free, how many parts have no copy - and alerts', [tile.alert, tile.sub.some((x) => x.includes('targets.full.since') && x.includes('targets.full.free') && x.includes('targets.full.none_n'))], [true, true]);
  const rowText = (d) => { const r = idle(FULL, d); said.length = 0; B.targetRowNode(r); return said.join(' '); };
  same('full target: ... the way out of plain files says nothing of Kopia, also before their size is known', [{}, { mode: 'kopia' }].map((d) => rowText(d).includes('files_way')), [true, false]);
  row = idle(undefined);
  same('full target: an agent before it - the last step\'s word alone, nothing measured', [!!row.full, row.full && row.full.free, B.startHint().includes('start_hint_first')], [true, null, false]);
  row = idle({ ...FULL, none: [], broke: 'media', free: 0, whole_gb: true, sure: false }, { mode: 'kopia' });
  same('full target: Kopia - since then at least, under 1 GB, the source it ran out at', B.startHint().includes('targets.full.since_least') && B.startHint().includes('targets.full.under') && B.startHint().includes('targets.full.no_room'), true);
  row = idle(null, { last: { result: 'warnings', why: null, finished: now - 86400, first_done: false } });
  same('full target: room again - the hint is the first copy\'s again', B.startHint(), 'start_hint_first {"duration":"29 min","names":"WD"}');
  const many = { ...FULL, none: ['a', 'b', 'c', 'd', 'e'].map((x) => 'Shares/' + x) };
  idle(many);
  same('full target: many parts - three named, the others counted', B.startHint().includes('targets.full.more'), true);
  B.setState(base());
}

// ---------------------------------------------------------------- K23 (2026-12-31): what was left open on purpose is no question any more - a quiet line with the way there
{
  const st = base();
  st.settings_found = true;
  st.waiting = { folders: [{ share: 'appdata', folder: 'pg', bytes: 5 }, { share: 'appdata', folder: 'loose', bytes: 5 }, { share: 'appdata', folder: 'x', bytes: 5 }], apps: ['pg', 'btc'], vms: ['vmnew'],
    open: { folders: ['appdata/loose'], with: ['appdata/pg'], apps: ['pg'], vms: ['vmnew'], shares: ['Filme'] } };
  Office.agent = Office.agent || { running: true };
  const texts = () => B.notices().map((n) => [n.cls, n.text]).filter((x) => /^waiting\./.test(x[1] || ''));
  B.setState(st);
  same('left open: the box counts and names only what nobody said anything about', B.waitingText(), 'waiting.callout {"n":2} waiting.folders {"n":1,"list":"appdata/x (5 B)"} · waiting.apps {"n":1,"list":"btc"}');
  const n = texts();
  same('left open: … below it one quiet line, what is open by name - an app\'s or VM\'s folder with its own', n.filter((x) => /left_open/.test(x[1])),
    [['role bk-left-open', `waiting.left_open ${JSON.stringify({ n: 4, list: ['setup.new_share {"name":"Filme"}', 'setup.new_app {"name":"pg"}', 'setup.new_vm {"name":"vmnew"}', 'appdata/loose'].join(', ') })}`]]);
  st.waiting = { folders: [], apps: ['pg'], vms: [], open: { folders: [], with: [], apps: ['pg'], vms: [], shares: [] } };
  B.setState(st);
  same('left open: only that - no box, no word of it in his bubble, the quiet line', [texts().some((x) => /callout/.test(x[1])), B.bubbleText().some((x) => x.startsWith('bubble.waiting')), texts().filter((x) => /left_open/.test(x[1])).length], [false, false, 1]);
  st.waiting = { folders: [], apps: ['pg'], vms: [] };
  B.setState(st);
  same('left open: an agent that can\'t tell yet - asked about as before', [texts().some((x) => /callout/.test(x[1])), texts().some((x) => /left_open/.test(x[1]))], [true, false]);
  B.setState(base());
}

// ---------------------------------------------------------------- 2026-10-23: a unit at a partner says so (the owner: a VM that goes to
// Nostromo with domains read «only local» on the overview) — which partner holds a row is the agent's word (1.99.8, F2:
// backupProtectionRows(); tests/run.php testBackupTruthProtection T05/T06 and testBackupProtectionRows reckon it)
{
  const s = base();
  s.shares.push(share('domains', 'snapshot'), share('docs', 'off'));
  s.vms = [vm('inshare', { own: [] }), vm('ownds'), vm('ownsent', { name: 'ownsent' }), vm('elsewhere', { own: [], share: 'isos' })];
  s.packages = { found: true, base: '/mnt/maple/media/backup', apps: [app('web', ['template']), app('db', ['template'], { dirs: ['appdata/db'] })], vms: [] };
  s.protection = { 'share:domains': P('local', { partners: ['Vault'] }), 'share:media': P('local', { partners: ['Vault'] }), 'share:appdata': P('offsite'), 'share:docs': P('none'),
    'vm:inshare': P('local', { partners: ['Vault'] }), 'vm:ownds': P('local', { missed: [{ name: 'Vault', why: 'never', code: '' }] }), 'vm:ownsent': P('local', { partners: ['Vault'] }),
    'vm:elsewhere': P('local'), place: P('local', { partners: ['Vault'] }), 'app:web': P('local', { partners: ['Vault'] }), 'app:db': P('local', { partners: ['Vault'] }) };
  B.setState(s);
  const rows = B.protRows();
  const by = (kind, name) => rows.find((r) => r.kind === kind && r.name === name);
  same('travel: the rows carry the partners the agent names — shares, VMs, apps; one it calls missed has none; a share at «off» not protected (no partner word)',
    [by('share', 'domains').partners, by('share', 'media').partners, by('share', 'appdata').partners, B.protChip(by('share', 'docs')) && by('share', 'docs').level,
      ['inshare', 'ownds', 'ownsent', 'elsewhere'].map((n) => by('vm', n).partners), by('vm', 'ownds').missed.map((m) => m.why), [by('app', 'web').partners, by('app', 'db').partners]],
    [['Vault'], ['Vault'], [], 'none', [['Vault'], [], ['Vault'], []], ['never'], [['Vault'], ['Vault']]]);
  const c = B.protChip(by('vm', 'inshare'));
  same('travel: the chip says «local + partner» (offsite: «… + offsite»), green, the partner named in its tip; the bar finds the word and the name',
    [c.text, c.note.partners, B.protChip(by('share', 'appdata')).text, by('vm', 'inshare').hay.includes('setup.level.partner') && by('vm', 'inshare').hay.includes('Vault')],
    ['protect.partner', ['Vault'], 'protect.offsite', true]);
  s.protection['vm:inshare'] = P('offsite', { partners: ['Vault'] });
  B.setState(s);
  same('travel: … its share offsite too: «local + partner + offsite»', B.protChip(B.protRows().find((r) => r.name === 'inshare')).text, 'protect.partner_offsite');
  // a VM only local in a share at Kopia (its folder in kopia_ignore): «only local», never «offsite» — the level as set (vmLevel),
  // the row's level the agent's (an older agent: the level as set)
  const vs = { ...s, shares: s.shares.map((x) => (x.name === 'domains' ? { ...x, ignores: ['/left/'] } : x)), partners: [], protection: undefined,
    vms: [vm('left', { own: [], share_mode: 'kopia', disks: [{ source: '/mnt/user/domains/left/vdisk1.img' }] }), vm('in', { own: [], share_mode: 'kopia', disks: [{ source: '/mnt/user/domains/in/vdisk1.img' }] })] };
  B.setState(vs);
  same('travel: a VM left out of its share\'s Kopia source is only local; one inside it offsite; no partner - the line as before',
    [B.vmLevel(vs.vms[0], true), B.vmLevel(vs.vms[1], true), B.protSum(B.protRows()).split(' ')[0]], ['local', 'offsite', 'protection_sum']);
}

// ---------------------------------------------------------------- INV-TRUTH (the truth review 2026-10, P2): a row says what the
// results show, never more than settings.ini — since 1.99.8 (F2) the agent works each row out (backupProtectionRows(), the
// same as every desk: tests/run.php testBackupTruthProtection, testBackupProtectionRows); the page draws it, and its own
// tiles and bubble go by the state as before
{
  const rowOf = (rows, kind, name) => rows.find((r) => r.kind === kind && r.name === name);
  // T02: the repository suddenly empty (kopia_held) — the agent's rows say «held», the Kopia and flash tiles alert, the bubble never «saved offsite»
  let s = base();
  s.kopia_held = { repo: 'r1', identity: 'root@tower', before: 48, now: 0, when: NOW - 600, time: NOW - 600, gone: false };
  s.status = null;
  s.history = [run(NOW - 3600), run(NOW - 90000)];
  s.protection = { ...s.protection, 'share:appdata': P('local', { set: 'offsite', why: ['kopia_held'] }) };
  B.setState(s);
  let rows = B.protRows();
  tiles = B.overviewTiles();
  same('truth T02: held — appdata only local with «held» beside it (the agent\'s); the Kopia tile alerts and says so first; the flash tile alerts',
    [rowOf(rows, 'share', 'appdata').level, rowOf(rows, 'share', 'appdata').set, rowOf(rows, 'share', 'appdata').why,
      byKeyOf(tiles, 'targets').alert, byKeyOf(tiles, 'targets').sub[0].startsWith('stat.kopia_held'), byKeyOf(tiles, 'flash').alert, byKeyOf(tiles, 'flash').sub],
    ['local', 'offsite', ['kopia_held'], true, true, true, ['stat.kopia_held']]);
  same('truth T02: held — the bubble says the last backup went, never «… saved offsite», and says the copy is empty',
    [B.bubbleText().some((x) => x.startsWith('bubble.last_ok_kopia')), B.bubbleText().some((x) => x.startsWith('bubble.last_ok ')), B.bubbleText().includes('bubble.kopia_held')],
    [false, true, true]);
  // T10: the storage takes nothing — the copies there stay (offsite), each with the reason; the tile alerts
  s = base();
  s.kopia_writes = { state: 'stuck', since: NOW - 7200, by: 'server', storage: 's3', time: NOW };
  s.status = null;
  s.history = [run(NOW - 3600), run(NOW - 90000)];
  s.protection = { ...s.protection, 'share:appdata': P('offsite', { why: ['kopia_stuck'], since: NOW - 7200 }) };
  B.setState(s);
  rows = B.protRows();
  tiles = B.overviewTiles();
  same('truth T10: stuck — appdata offsite with «takes nothing since» beside it (never green alone); the Kopia tile alerts',
    [rowOf(rows, 'share', 'appdata').level, rowOf(rows, 'share', 'appdata').why, rowOf(rows, 'share', 'appdata').since, B.protChip(rowOf(rows, 'share', 'appdata')).note.since,
      byKeyOf(tiles, 'targets').alert, byKeyOf(tiles, 'targets').sub[0].startsWith('stat.kopia_stuck'), B.bubbleText().some((x) => x.startsWith('bubble.last_ok_kopia'))],
    ['offsite', ['kopia_stuck'], NOW - 7200, NOW - 7200, true, true, false]);
  // 2.0.1, M14: the storage gone at the start of a run — said as that, never «an error in the settings»; a real one beside it still is
  const said = () => B.notices().map((n) => n.textContent || n.text || '').filter((x) => /offsite_away|drift_errors/.test(x)).map((x) => x.split(' ')[0]);
  s = base();
  s.drift = { time: NOW, items: [{ level: 'error', code: 'kopia_unreachable', params: { name: 'kopia' }, text: 'x' }] };
  B.setState(s);
  const m14 = [said()];
  same('M14: ... and no «something changed on the server»: neither in the bubble nor as a tile',
    [B.bubbleText().some((x) => x.startsWith('bubble.drift')), !!byKeyOf(B.overviewTiles(), 'drift')], [false, false]);
  s.offsite = { unreachable_since: NOW - 7200, run: '20260101-0100', last: NOW, last_run: '20260101-0100' };
  B.setState(s);
  m14.push(said());
  s.drift = { ...s.drift, items: s.drift.items.concat({ level: 'error', code: 'share_gone', params: {}, text: 'y' }) };
  B.setState(s);
  m14.push(said());
  same('M14: the storage gone at the start - a callout of its own (with «since» once a run said it), no error in the settings; another error is still counted',
    m14, [['notice.offsite_away_now'], ['notice.offsite_away'], ['notice.offsite_away', 'notice.drift_errors']]);
  // T09: set offsite, Kopia never made a copy — only local, «no copy yet»
  s = base();
  s.protection = { ...s.protection, 'share:appdata': P('local', { set: 'offsite', why: ['kopia_never'] }) };
  B.setState(s);
  rows = B.protRows();
  same('truth T09: no copy yet — appdata only local, «set: offsite — no copy yet»; still in the Kopia tile\'s filter (it goes there as set)',
    [rowOf(rows, 'share', 'appdata').level, rowOf(rows, 'share', 'appdata').set, rowOf(rows, 'share', 'appdata').why, rowOf(rows, 'share', 'appdata').tiles.includes('kopia')],
    ['local', 'offsite', ['kopia_never'], true]);
  same('truth T09: … the protection tile is not «all protected» while a row is less than set',
    [B.overviewTiles().find((t) => t.key === 'prot').value.startsWith('stat.prot_ok')], [false]);
  // T05: the partner skipped (or never received) a unit — no «local + partner», the partner named as missed, counted only local
  s = base();
  s.protection = { ...s.protection, 'share:media': P('local', { missed: [{ name: 'Vault', why: 'skipped', code: 'asleep' }] }),
    'share:Écoles': P('local', { missed: [{ name: 'Vault', why: 'never', code: '' }] }), place: P('local'), 'app:immich': P('local'), 'app:nextcloud': P('local'), 'app:emby': P('offsite') };
  B.setState(s);
  rows = B.protRows();
  same('truth T05: skipped at the partner — media (the backup place) only local, Vault missed «skipped»; Écoles never sent — missed «never»; the sum counts no partner',
    [rowOf(rows, 'share', 'media').partners, rowOf(rows, 'share', 'media').missed, rowOf(rows, 'share', 'Écoles').missed, B.protSum(rows).startsWith('protection_sum ')],
    [[], [{ name: 'Vault', why: 'skipped', code: 'asleep' }], [{ name: 'Vault', why: 'never', code: '' }], true]);
  // T07: a new share (drift share_new) is a row, not backed up; the protection tile never «all protected»
  s = base();
  s.shares = s.shares.filter((x) => x.name !== 'system');
  s.drift = { time: NOW - 60, items: [{ level: 'warn', code: 'share_new', params: { name: 'photos', locations: 'maple', bytes: '1' } }], policies: null };
  B.setState(s);
  rows = B.protRows();
  tiles = B.overviewTiles();
  same('truth T07: a new share is a row at «not backed up» with its reason, counted unprotected',
    [rowOf(rows, 'share', 'photos') && rowOf(rows, 'share', 'photos').level, rowOf(rows, 'share', 'photos') && rowOf(rows, 'share', 'photos').why,
      rowOf(rows, 'share', 'photos') && rowOf(rows, 'share', 'photos').off, byKeyOf(tiles, 'prot').value.startsWith('stat.prot_ok')],
    ['none', ['new_share'], true, false]);
  s.truth = { runs: 2, no_snaps: [], new: [] };
  B.setState(s);
  same('truth T07: the agent\'s truth decides (a share it no longer calls new: no row)', B.protRows().some((r) => r.name === 'photos'), false);
  // T08: a share whose file system takes no snapshot — «local» holds nothing: not backed up, its reason beside it
  s = base();
  s.protection = { ...s.protection, 'share:Écoles': P('none', { set: 'local', why: ['no_snaps'] }) };
  B.setState(s);
  rows = B.protRows();
  same('truth T08: no snapshot possible — Écoles at «snapshot» is not backed up («no snapshot possible»), counted unprotected',
    [rowOf(rows, 'share', 'Écoles').level, rowOf(rows, 'share', 'Écoles').set, rowOf(rows, 'share', 'Écoles').why, rowOf(rows, 'share', 'Écoles').off],
    ['none', 'local', ['no_snaps'], true]);
  // an older agent's state (no rows of its): each row at its level as set, nothing said beside it — never «not backed up» unasked
  s.protection = undefined;
  B.setState(s);
  same('truth: an older agent — the level as set, no reason', [rowOf(B.protRows(), 'share', 'Écoles').level, rowOf(B.protRows(), 'share', 'Écoles').why], ['local', []]);
  // no backup run yet: nothing is protected, whatever is set
  s = base();
  s.history = [];
  s.truth = { runs: 0, no_snaps: [], new: [] };
  s.protection = Object.fromEntries([...B.protRows().map((r) => [r.kind === 'share' ? (r.x.flash ? 'flash' : 'share:' + r.name) : r.id.startsWith('app:') ? r.id : 'vm:' + r.name,
    P('none', { set: r.set, why: r.set === 'none' ? [] : ['no_run'] })]), ['place', P('none', { set: 'local', why: ['no_run'] })]]);
  B.setState(s);
  same('truth: before the first backup no row is protected (each says «no backup yet»: the agent\'s)',
    [B.protRows().filter((r) => r.level !== 'none').length, rowOf(B.protRows(), 'share', 'appdata').why], [0, ['no_run']]);
  // T21: the section's line is the tile's line (both protSum(protRows()))
  B.setState(base());
  same('truth T21: the protection tile\'s line is protSum of the rows', B.overviewTiles().find((t) => t.key === 'prot').sub, [B.protSum(B.protRows())]);
  // 1.99.8 (F2): an app whose folder no snapshot can hold — the agent's word (none, not_held) on this page too, its own label beside
  // the backup place's in its row
  s = base();
  s.protection = { ...s.protection, 'app:immich': P('none', { set: 'local', why: ['not_held'] }) };
  B.setState(s);
  rows = B.protRows();
  same('F2: an app the agent calls «not backed up» (its folder a btrfs subvolume) is that here too — counted unprotected, never «offsite / not all of it»',
    [rowOf(rows, 'app', 'immich').level, rowOf(rows, 'app', 'immich').why, rowOf(rows, 'app', 'immich').off, B.protChip(rowOf(rows, 'app', 'immich')).text],
    ['none', ['not_held'], true, 'protect.none']);
}

// ---------------------------------------------------------------- the truth review's rest (T22–T27, B12, B14, S9): what the
// overview, the start dialog and the setup say is what is there — on the tests' clock (Date.now pinned to NOW)
{
  Date.now = () => NOW * 1000;
  const tileOf = (k) => B.overviewTiles().find((t) => t.key === k) || null;
  // T25: a daily schedule whose last due time passed 4 h ago with no backup since — the last backup's tile alerts and says so
  let s = base();
  s.status = null;
  s.schedule = { ...s.schedule, prev: NOW - 4 * 3600, next: NOW + 20 * 3600 };
  s.history = [run(NOW - 30 * 3600)];
  B.setState(s);
  same('truth T25: a scheduled backup that didn\'t run — tile «last» alerts and names it',
    [tileOf('last').alert, tileOf('last').sub.includes(`stat.missed {"when":"date(${NOW - 4 * 3600})"}`), B.missedRun()], [true, true, NOW - 4 * 3600]);
  s.history = [run(NOW - 4 * 3600 + 30)];
  B.setState(s);
  same('truth T25: … the backup of that time ran — nothing missed', [B.missedRun(), tileOf('last').alert], [null, false]);
  s.history = [run(NOW - 30 * 3600)];
  s.schedule.prev = NOW - 3600;
  B.setState(s);
  same('truth T25: … due an hour ago (a run may wait its turn) — not yet said', B.missedRun(), null);
  s.schedule.prev = null;
  B.setState(s);
  same('truth T25: … an older agent (no prev) — never guessed', B.missedRun(), null);
  // B14: a next time already past is never «next backup … ago»
  s = base();
  s.schedule = { ...s.schedule, next: NOW - 3 * 3600 };
  B.setState(s);
  same('truth B14: the next time past — handed as it is (the tile says «due now»), no «done around» a time gone by',
    [tileOf('schedule').sched.schedule.next, tileOf('schedule').sched.sub.filter(Boolean)], [NOW - 3 * 3600, []]);
  // T24: one dump the last run couldn't make (the engine kept the earlier one) — the databases tile alerts and says it
  s = base();
  s.packages.apps[0].files[0] = { ...s.packages.apps[0].files[0], run: 'r0', time: NOW - 21 * 86400 };
  B.setState(s);
  same('truth T24: an older dump kept in a current package — the tile alerts, «1 kept from an earlier backup»',
    [tileOf('dumps').alert, tileOf('dumps').sub[0].includes(`stat.db_old {"n":1,"when":"rel(${NOW - 21 * 86400})"}`)], [true, true]);
  B.setState(base());
  same('truth T24: … every dump of this run — calm', tileOf('dumps').alert, false);
  // B12: the packages tile names packages with warnings, not only errors
  s = base();
  s.packages.apps[2].result = 'warnings';
  B.setState(s);
  same('truth B12: a package with warnings is said on the packages tile', tileOf('apps').sub[0].includes('stat.pk_warnings {"n":1}'), true);
  // B12: a warning without a code — the bubble says where to read it, never «ended with a warning» alone
  s = base();
  s.status = null;
  B.setState(s);
  same('truth B12: a warning without a code — «which one, its log says»', B.bubbleText().includes('bubble.warn_in_log'), true);
  // T23: a VM set up whose share isn't backed up — «1 frozen» never calm: the tile alerts and counts it
  s = base();
  s.vms = [vm('win', { share_mode: 'off', own: [] })];
  B.setState(s);
  same('truth T23: a VM set up, its share off — the VMs tile alerts, «1 not backed up»',
    [tileOf('vms').alert, tileOf('vms').sub[0].includes('stat.vm_unsafe {"n":1}')], [true, true]);
  s.vms = [vm('win')];
  B.setState(s);
  same('truth T23: … its share snapshotted — calm', tileOf('vms').alert, false);
  // T22: a new VM no plan has seen — never «only in the local snapshots so far», its tip says it isn't known
  s = base();
  s.vms = [vm('lab', { configured: false, share: '', share_mode: null, snap: null })];
  s.waiting = { folders: [], apps: [], vms: ['lab'] };
  B.setState(s);
  same('truth T22: a new VM whose disks no plan saw — «unknown», the callout and the bubble say «not known»',
    [B.vmUnset(s.vms[0]), B.waitingUnsure(), B.waitingText().startsWith('waiting.callout_unsure'), B.bubbleText().some((x) => x.startsWith('bubble.waiting_unsure'))],
    ['unknown', true, true, true]);
  s.vms = [vm('lab', { configured: false })];
  B.setState(s);
  same('truth T22: … in a snapshotted share — «only in the local snapshots so far» holds', [B.vmUnset(s.vms[0]), B.waitingText().startsWith('waiting.callout ')], ['local', true]);
  s.vms = [vm('lab', { configured: false, share_mode: 'off' })];
  B.setState(s);
  same('truth T22: … in a share not backed up — «none»', B.vmUnset(s.vms[0]), 'none');
  s.waiting = { folders: [], apps: [], vms: ['lab'], docker: 'off' };
  B.setState(s);
  same('truth: Docker stopped — the waiting list says new apps weren\'t looked for', B.waitingText().includes('waiting.apps_unknown'), true);
  // T26: «Start a backup» says what this run really does
  s = base();
  B.setState(s);
  same('truth T26: as usual — the full backup\'s words', B.runHint('backup', true), 'mode_hint.backup mode_hint.stops');
  s.containers = { ...s.containers, up: false };
  B.setState(s);
  same('truth T26: Docker stopped — no dumps, no packages, nothing offsite (both full and without upload); the partner named',
    [B.runHint('backup', true), B.runHint('nokopia', true), B.runHint('dryrun', true)],
    ['mode_hint.nodocker_partners {"partners":"Vault"}', 'mode_hint.nodocker_partners {"partners":"Vault"}', 'mode_hint.dryrun']);
  s.containers = { ...s.containers, up: false, silent: true };
  B.setState(s);
  same('truth T26: Docker silent — the run would end at once', B.runHint('backup', true), 'mode_hint.docker_silent');
  s = base();
  s.kopia_held = { repo: 'r1', time: NOW };
  B.setState(s);
  same('truth T26: the copy held — nothing offsite', B.runHint('backup', true), 'mode_hint.backup_held mode_hint.stops');
  s = base();
  s.kopia_writes = { state: 'stuck', since: NOW - 7200 };
  B.setState(s);
  same('truth T26: the storage taking nothing — the upload fails', B.runHint('backup', true), `mode_hint.backup_stuck {"when":"date(${NOW - 7200})"} mode_hint.stops`);
  // P1: a USB disk is a copy, too
  const U = (o) => ({ id: 'a1b2c3d4', name: 'WD', kind: 'usb', mode: 'files', ok: true, present: true, ...o });
  const hint = (o, t, m = 'backup', kopia = false) => { s = { ...base(), ...o, targets: t }; B.setState(s); return B.runHint(m, kopia); };
  same('truth P1: «Start a backup» with a USB disk - never «nothing goes offsite» over a disk about to be written', [
    hint({}, [U()]), hint({}, [U({ present: false })]), hint({}, [U({ ok: false })]), hint({}, []), hint({}, [U()], 'nokopia', true).endsWith('mode_hint.and_targets {"names":"WD"} mode_hint.stops'),
    hint({}, [U({ mode: 'kopia' })], 'nokopia', true).includes('and_targets'), hint({ kopia_held: { repo: 'r1', time: NOW } }, [U({ mode: 'kopia' })], 'backup', true), hint({ containers: { up: false } }, [U()]).endsWith('{"names":"WD"}'), hint({}, [U()], 'backup', true)],
    ['mode_hint.backup_targets {"names":"WD"} mode_hint.stops', 'mode_hint.targets_away {"names":"WD"} mode_hint.stops', 'mode_hint.backup_local_partners {"partners":"Vault"} mode_hint.stops', 'mode_hint.backup_local_partners {"partners":"Vault"} mode_hint.stops', true, false, 'mode_hint.backup_held mode_hint.and_targets {"names":"WD"} mode_hint.stops', true, 'mode_hint.backup mode_hint.stops']);
  // 2026-12-16: a server without a container that would be stopped - nothing stands still, nothing is said of it
  const none = { containers: { ...base().containers, running: 6, stopped: 0 } };
  same('run hint: no container is stopped - no word of containers standing still', [hint(none, [U()]), hint(none, [], 'nokopia', true), hint(none, [], 'backup', true)],
    ['mode_hint.backup_targets {"names":"WD"}', 'mode_hint.nokopia_partners {"partners":"Vault"}', 'mode_hint.backup']);
  // T27: old Kopia sources — the user's own are never set to «manual» unseen
  const plan = { kopia: { sources: [{ state: 'orphan', why: 'gone', kind: 'app', name: 'Fotobuch', source: '/x/.apps/Fotobuch' }] } };
  B.setup.retire = null;
  same('truth T27: only the office\'s own old sources — ticked by default', B.retireOn(plan), true);
  plan.kopia.sources.push({ state: 'gone', source: 'root@tower:/mnt/user/photos' });
  B.setup.plan = plan;
  B.setup.draft = {};
  same('truth T27: one of the user\'s own among them — unticked by default, its row «stays as it is»',
    [B.retireOn(plan), B.oldSourceWords(plan.kopia.sources[1])], [false, 'setup.sources.row_other {"what":"root@tower:/mnt/user/photos"}']);
  B.setup.retire = true;
  same('truth T27: ticked by hand — its row says this Apply sets it to «manual»', B.oldSourceWords(plan.kopia.sources[1]),
    'setup.sources.row_other_manual {"what":"root@tower:/mnt/user/photos"}');
  B.setup.retire = null;
  // S9: a share asleep on the backup place's pool is woken anyway — never «left out»
  B.setup.plan = { shares: [{ name: 'media', locations: 'maple' }] };
  B.setup.draft = { 'general|asleep_pools': 'skip', 'general|dumps_share': 'media' };
  same('truth S9: asleep on the backup place\'s pool — «woken anyway», elsewhere «left out»',
    [B.asleepChip(['maple']).title, B.asleepChip(['hazel']).title],
    ['setup.asleep.chip_place {"names":"maple"}', 'setup.asleep.chip_skip {"names":"hazel"}']);
  B.setup.plan = null;
  B.setup.draft = null;
  Date.now = () => (NOW + 60) * 1000;
}

// ---------------------------------------------------------------- «Retention at a glance» (2026-10-30): the agent's summary
{
  const keep = [7, 0, 7, 4, 12, 3];
  const unit = (kind, name, more) => ({ kind, name, local: { d: 7, w: 4, m: 6 }, local_how: 'inherited', local_from: 'global', kopia: keep, kopia_how: 'inherited',
    kopia_from: 'global', partners: [], partner_from: null, differs: false, ...more });
  const rt = { local: { d: 7, w: 4, m: 6, set: true }, btrfs_days: 7, kopia: { on: true, keep, set: true }, differ: 2, keep_theirs: [{ id: 'p2', name: 'Lodge', retention: { d: 3, w: 2, m: 1 } }],
    units: [unit('share', 'appdata', { local: { d: 14, w: 8, m: 12 }, local_how: 'own', local_from: null, differs: true,
      partners: [{ id: 'p1', name: 'Vault', holds: 9, at: NOW - 900 }] }),
    unit('share', 'Familienfilme', { kopia: [3, 0, 3, 2, 1, 0], kopia_how: 'own', kopia_from: null, differs: true }),
    unit('share', 'scratch', { local: { days: 7 }, local_how: 'btrfs', kopia: null, kopia_how: 'not_offsite', kopia_from: null }),
    unit('share', 'system', { local: null, local_how: 'off', local_from: null, kopia: null, kopia_how: 'not_offsite', kopia_from: null }),
    unit('vm', 'win', { local_from: 'share:domains', kopia: null, kopia_how: 'not_offsite', kopia_from: null, partners: [{ id: 'p1', name: 'Vault', holds: null, at: null }], partner_from: 'share:domains' }),
    unit('app', 'immich', { local_from: 'share:appdata', kopia_from: 'share:appdata' }),
    unit('flash', 'flash', { local_from: 'place:media', kopia_from: 'place:media' })] };
  const st = base();
  st.retention = rt;
  B.setState(st);
  const ts = B.overviewTiles();
  const r = ts.find((t) => t.key === 'retention');
  same('retention: its tile right after the schedule, its own section (no filter)', [ts.map((t) => t.key).slice(0, 3), r.section, r.filters], [['last', 'schedule', 'retention'], 'retention', null]);
  same('retention: the rule for everything as the value, Kopia\'s six keeps under it, the label «2 units differ», the six named in the tip',
    [r.value, r.sub, r.chip, r.tip],
    ['setup.tile.u_new {"n":7} · setup.tile.u_w {"n":4} · setup.tile.u_m {"n":6}', ['ret.kopia {"keeps":"7 · 0 · 7 · 4 · 12 · 3"}'], 'ret.differ {"n":2}',
      'ret.keeps_tip {"list":"setup.p_latest · setup.p_hourly · setup.p_daily · setup.p_weekly · setup.p_monthly · setup.p_annual"}']);
  same('retention: TILES knows it (route #/backup/retention, place tile.retention)', B.TILES.find(([id]) => id === 'retention'), ['retention', 'tile.retention', 'retention']);
  const tl = B.tileList().find((t) => t.id === 'retention');
  same('retention: the switcher gets its key and a section of its own', [tl.key, typeof tl.section], ['tile.retention', 'function']);
  st.retention = { ...rt, kopia: { on: false, keep, set: false }, differ: 0 };
  B.setState(st);
  const r2 = B.overviewTiles().find((t) => t.key === 'retention');
  same('retention: Kopia off — «no offsite», no label while nothing differs', [r2.sub, r2.chip, r2.tip], [['ret.no_offsite'], '', '']);
  st.retention = undefined;
  B.setState(st);
  same('retention: an older agent\'s state without the summary — no tile', B.overviewTiles().some((t) => t.key === 'retention'), false);
  const c = (i) => B.retentionCells(rt.units[i]);
  same('retention cells: a share\'s own local rule (label «own»), Kopia inherited quiet with where it comes from, the partner with its copies',
    [c(0).local, c(0).kopia.muted, c(0).kopia.tip, c(0).partner],
    [{ text: 'setup.tile.u_new {"n":14} · setup.tile.u_w {"n":8} · setup.tile.u_m {"n":12}', own: true, muted: false, tip: 'ret.own_tip' }, true, 'ret.from_global',
      [{ text: 'ret.partner_holds {"name":"Vault","n":9}', tip: `ret.partner_tip {"name":"Vault","when":"rel(${NOW - 900})"}` }]]);
  same('retention cells: Kopia\'s own six', [c(1).kopia.text, c(1).kopia.own], ['3 · 0 · 3 · 2 · 1 · 0', true]);
  same('retention cells: a btrfs share — whole days, not offsite «—»', [c(2).local.text, c(2).local.tip, c(2).kopia.text, c(2).kopia.tip],
    ['ret.btrfs {"days":"count.days {\\"n\\":7}"}', 'ret.btrfs_tip', '—', 'ret.no_offsite']);
  same('retention cells: a share not backed up', [c(3).local.text, c(3).local.muted, c(3).partner], ['ret.off', true, []]);
  same('retention cells: a VM like its share, the partner not heard yet and through its share',
    [c(4).local.tip, c(4).partner], ['ret.from_share {"name":"domains"}', [{ text: 'ret.partner_unheard {"name":"Vault"}', tip: 'ret.from_share {"name":"domains"} · ret.partner_tip_never {"name":"Vault"}' }]]);
  same('retention cells: the flash like the backup place', [c(6).local.tip, c(6).kopia.tip], ['ret.from_place {"name":"media"}', 'ret.from_place {"name":"media"}']);
  same('retention: names as the other sections say them', rt.units.map(B.retUnitName),
    ['appdata', 'Familienfilme', 'scratch', 'system', 'src.vm {"name":"win"}', 'partner.unit_app {"name":"immich"}', 'tile.flash']);
  same('retention view: «only those with their own», the words over names and cells', [B.retentionView(rt.units, { words: [], only: true }).map((u) => u.name),
    B.retentionView(rt.units, { words: ['vault'], only: false }).map((u) => u.name), B.retentionView(rt.units, { words: [], only: false }).length],
    [['appdata', 'Familienfilme'], ['appdata', 'win'], 7]);
  B.setState(base());
}

// ---------------------------------------------------------------- 2.0.0: the backup targets (tile «Targets», the USB wizard's rules)
{
  const rowOf = (rows, kind, name) => rows.find((r) => r.kind === kind && r.name === name);
  const T1 = { id: 'a1b2c3d4', name: 'WD', kind: 'usb', mode: 'kopia', ok: true, level: 'usb', present: true, label: 'USO-a1b2', last: { result: 'ok', finished: NOW - 3500 } };
  const T2 = { id: 'deadbeef', name: 'Seagate', kind: 'usb', mode: 'kopia', ok: false, problem: 'no_repo', level: 'usb', present: false, disk: { absent_since: NOW - 86400 }, last: null };
  const T3 = { id: '00c0ffee', name: 'B2', kind: 's3', mode: 'kopia', ok: true, level: 'offsite', reading: true, last: { result: 'ok', finished: NOW - 90000 } };
  const st = base();
  st.targets = [T1, T2, T3, { id: 'not-an-id', name: 'x' }];
  st.truth = { main: { level: 'offsite', storage: 's3' } };
  B.setState(st);
  const tr = B.targetRows();
  same('targets: one row each (an id not of 8 hex left out), worst first - a problem, not current, then current («main» before the extra one)',
    tr.map((r) => [r.id, r.rank, r.now, r.problem]),
    [['deadbeef', 0, 'unplugged', 'no_repo'], ['00c0ffee', 2, 'reading', ''], ['main', 3, '', ''], ['a1b2c3d4', 3, 'plugged', '']]);
  same('targets: kind and level words (a USB disk in Kopia mode, S3; «main» offsite)', tr.map((r) => [r.kind, r.level]),
    [['usb_kopia', 'usb'], ['s3', 'offsite'], ['main', 'offsite'], ['usb_kopia', 'usb']]);
  same('targets: «not plugged in» says since when', B.targetNowText(tr[0]), `targets.state.unplugged · targets.since {"when":"date(${NOW - 86400})"}`);
  same('targets: no copy yet / the last copy', [B.targetLastText(tr[0]), B.targetLastText(tr[3])], ['targets.last_none', `targets.last {"when":"rel(${NOW - 3500})"}`]);
  const tt = byKeyOf(B.overviewTiles(), 'targets');
  same('tile «Targets»: «2 / 4 up to date», a line per target worst first, alert while one needs a look',
    [tt.value, tt.sub.length, tt.sub[0], tt.alert, tt.label],
    ['targets.current {"n":2,"m":4}', 4, 'targets.line {"name":"Seagate","what":"targets.problem.no_repo"}', true, 'tile.kopia']);
  // found on a real server (2026-12-14): «main» with a Kopia policy that differs, its copy an hour old - still «up to date», the tile alerts
  const tm = B.targetsTile({ trouble: true, what: 'stat.kopia_policies_bad' });
  same('tile «Targets»: «main» with something to look at and a current copy - counted as up to date by its age, the tile alerts',
    [tm.value, tm.alert], ['targets.current {"n":2,"m":4}', true]);
  st.targets = [T1];
  B.setState(st);
  same('tile «Targets»: ... with one current USB disk: «2 / 2», still alerting for «main»', [B.targetsTile({ trouble: true, what: 'x' }).value, B.targetsTile({ trouble: true, what: 'x' }).alert],
    ['targets.current {"n":2,"m":2}', true]);
  st.targets = [T1, T2, T3, { id: 'not-an-id', name: 'x' }];
  B.setState(st);
  same('tile «Targets»: a file mode and a folder have their own words', [B.targetKind({ kind: 'usb', mode: 'files' }), B.targetKind({ kind: 'folder' }), B.targetKind({})],
    ['usb_files', 'folder', 'main']);
  // the levels are the agent's (1.99.8 F2, backupProtectionRows() with the targets in it - tests/run.php testTargetLevels): the page
  // shows the row it is given, «USB disk» too, and reckons nothing from the targets itself
  st.targets = [T1];
  st.truth = { targets: [{ id: T1.id, name: 'WD', level: 'usb', good: { media: NOW - 3500, appdata: NOW - 3500 } }] };
  st.protection = { ...(st.protection || {}), 'share:media': { level: 'usb', set: 'local', why: [], since: null }, 'share:appdata': { level: 'offsite', set: 'offsite', why: [], since: null },
    'share:Écoles': { level: 'local', set: 'local', why: [], since: null } };
  B.setState(st);
  const pr = B.protRows();
  same('levels: the agent\'s row - a share on a USB disk → usb; a share offsite stays offsite', [rowOf(pr, 'share', 'media').level, rowOf(pr, 'share', 'appdata').level, rowOf(pr, 'share', 'Écoles').level],
    ['usb', 'offsite', 'local']);
  same('levels: their rank (usb between local and offsite)', B.LEVEL_RANK, { none: 0, local: 1, usb: 2, offsite: 3 });
  // S1 / Q2: «main» where it lies - a folder on a USB disk is «USB disk» for its row and what it holds, never offsite
  const mainRow = () => B.targetRows().find((r) => r.id === 'main');
  const lvOf = (main) => { st.truth = { main, targets: [] }; B.setState(st); return mainRow().level; };
  same('S1: «main»\'s own row - on a USB disk / on this server / in S3 / not told yet (what it holds: the agent\'s rows)',
    [lvOf({ level: 'usb', storage: 'filesystem' }), lvOf({ level: 'local', storage: 'filesystem' }), lvOf({ level: 'offsite', storage: 's3' }),
      lvOf({ level: null, storage: 'filesystem' }), lvOf({ level: null, storage: 's3' }), lvOf(undefined)],
    ['usb', 'local', 'offsite', 'unknown', 'unknown', 'unknown']);
  // S5: a target's copy older than the newest run's start still counts - and says so, with that copy's time
  const s5 = (why, since) => { st.protection['share:media'] = { level: 'usb', set: 'local', why, since };
    B.setState(st); const r = rowOf(B.protRows(), 'share', 'media'); return [r.level, r.why, r.since]; };
  same('S5: the agent\'s row says the USB disk\'s copy is from before the newest run (target_old, since then) - shown as given; nothing said, nothing shown',
    [s5(['target_old'], NOW - 3500), s5([], null)], [['usb', ['target_old'], NOW - 3500], ['usb', [], null]]);
  // B2: the Kopia targets that take copies - whole, or waiting for their repository; an invalid one or a files-mode disk not
  st.targets = [T1, T2, { ...T1, id: '0badc0de', ok: false, problem: 'invalid' }, { ...T1, id: '0ddba11a', mode: 'files' }];
  B.setState(st);
  same('B2: Kopia targets - whole and waiting count, invalid and files mode not', B.kopiaTargets().map((t) => t.id), ['a1b2c3d4', 'deadbeef']);
  same('F6: the targets that take copies - an unencrypted disk counts, an invalid one not', B.copyTargets().map((t) => t.id), ['a1b2c3d4', 'deadbeef', '0ddba11a']);
  // 2.0.1: «main»'s storage did not answer in the last run - not up to date though sources went before it; so does a target's;
  // and a run stopped by hand in the middle of its uploads (kopia_open) is no copy of it
  {
    const was = { offsite: st.offsite, targets: st.targets, truth: st.truth, history: st.history };
    const now2 = () => [mainRow().current, mainRow().problem, B.targetProblemText(mainRow())];
    st.targets = [T1]; st.offsite = null; B.setState(st);
    const fine = now2();
    st.offsite = { unreachable_since: NOW - 7200 }; B.setState(st);
    same('away: «main» fine / its storage did not answer in the last run - not current, says since when, first in the list',
      [fine, now2(), B.targetRows()[0].id, B.targetsTile({}).value],
      [[true, '', ''], [false, 'away', `stat.offsite_unreachable_since {"when":"date(${NOW - 7200})"}`], 'main', 'targets.current {"n":1,"m":2}']);
    st.offsite = null; st.targets = [{ ...T1, last: { result: 'failed', why: 'unreachable', finished: NOW - 3500 } }]; B.setState(st);
    const tw = B.targetRows().find((r) => r.id === T1.id);
    same('away: an extra target that did not answer in the last run', [tw.current, tw.problem, B.targetProblemText(tw)], [false, 'away', 'targets.problem.away']);
    st.targets = [T1]; st.history = [{ ...st.history[0], kopia_open: 2 }, ...st.history.slice(1)]; B.setState(st);
    same('stopped by hand in the middle of the uploads: «main» not up to date', [B.mainLast() && B.mainLast().result, mainRow().current], ['aborted', false]);
    Object.assign(st, was); B.setState(st);
  }
  // «local + USB disk» with an unencrypted disk alone: copies leave the server, no Kopia repository takes one
  st.settings.kopia_enabled = false;
  st.targets = [{ ...T1, mode: 'files' }];
  B.setState(st);
  const draft = B.setup.draft;
  B.setup.draft = {};
  same('F6: an unencrypted disk alone - copies, and no repository', [!!B.kopiaCopies(), !!B.kopiaRepos()], [true, false]);
  B.setup.draft = draft;
  st.settings.kopia_enabled = true;
  st.targets = [T1];
  // Kopia off, a USB target only: the tile stays (its target), «main» isn't a row
  st.settings.kopia_enabled = false;
  st.truth = {};
  B.setState(st);
  same('Kopia off, one USB target: the tile shows the target alone', [B.targetRows().map((r) => r.id), byKeyOf(B.overviewTiles(), 'targets').value],
    [['a1b2c3d4'], 'targets.current {"n":1,"m":1}']);
  // the wizard: which disk may be formatted, and with which word - a leftover only while the agent allows it, never «empty»
  const d = (state, more) => ({ offered: true, key: 'k1', verdict: { state, ...more } });
  same('wizard: formattable - empty, unfinished plain; foreign, unreadable never; not offered never',
    [B.twFormattable(d('empty'), {}), B.twFormattable(d('unfinished'), {}), B.twFormattable(d('foreign'), {}), B.twFormattable(d('unreadable'), {}),
      B.twFormattable({ ...d('empty'), offered: false }, {})],
    ['plain', 'plain', null, null, null]);
  same('wizard: a leftover only with leftover_allowed (its own sentence), the office\'s disk only when it can tell whose',
    [B.twFormattable(d('leftover'), { leftover_allowed: false }), B.twFormattable(d('leftover'), {}), B.twFormattable(d('leftover'), { leftover_allowed: true }),
      B.twFormattable(d('uso', { uso: { whose: 'unknown' } }), {}), B.twFormattable(d('uso', { uso: { whose: 'other_server' } }), {}),
      B.twFormattable(d('uso', { uso: { whose: 'mine' } }), {}), B.twFormattable(d('uso', { uso: { whose: 'other_target' } }), {}),
      B.twFormattable(d('uso', { uso: { whose: 'new_kind' } }), {}), B.twFormattable(d('uso', { uso: {} }), {})],
    [null, null, 'leftover', null, 'uso', 'uso', 'uso', null, null]);
  same('wizard: the verdict\'s words', [B.twVerdictKey({ state: 'empty', why: 'table_empty' }), B.twVerdictKey({ state: 'empty', why: 'blank' }),
    B.twVerdictKey({ state: 'uso', uso: { whose: 'mine' } }), B.twVerdictKey({ state: 'odd' }), B.twVerdictKey({ state: 'leftover' })],
    ['tdisk.verdict.empty_table', 'tdisk.verdict.empty_blank', 'tdisk.verdict.uso_mine', 'tdisk.verdict.unreadable', 'tdisk.verdict.leftover']);
  same('wizard: what was found, in words', B.twFound({ found: [{ kind: 'fs', type: 'ntfs', label: 'Photos', size: 100 }, { kind: 'luks' }] }),
    'tdisk.found.fs {"type":"ntfs"} «Photos» 100 B, tdisk.found.luks {"type":"?"}');
  B.setState(base());
}

// ---------------------------------------------------------------- 2.0.0 F6: the messages about an unencrypted USB disk - the same
// sentences as the engine's notification (tests/usb-files-tests.php testUsbFilesWords reads the same list)
{
  const de = JSON.parse(fs.readFileSync(path.join(path.dirname(deskFile), 'lang/de.json'), 'utf8'));
  const keep = Office.has, fmt = { ...Office.fmt };
  Office.strings = Object.fromEntries(Object.entries(de).map(([k, v]) => ['backup.' + k, v]));
  Office.has = (k) => Office.strings[k] !== undefined;
  words = (k, p) => { let s = de[k]; if (s === undefined) return k; if (typeof s === 'object') s = p.n === 1 ? s.one : s.other; return s.replace(/\{(\w+)\}/g, (m, x) => (p[x] === undefined ? m : String(p[x]))); };
  const two = (n) => String(n).padStart(2, '0');
  Office.fmt.date = (t) => { const d = new Date(t * 1000); return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())} ${two(d.getHours())}:${two(d.getMinutes())}`; };
  Office.fmt.size = (b) => { const g = b / 2 ** 30; return `${g < 10 ? g.toFixed(1) : Math.round(g)} GB`; };
  const list = JSON.parse(fs.readFileSync(path.join(__dirname, 'usb-files-words.json'), 'utf8'));
  list.forEach((w) => same(`F6 words: ${w.code} ${w.params.why || w.params.n || ''}`, B.warnLines({ warning_items: [{ code: w.code, params: w.params }] }), [w.de]));
  same('F6 words: a full Kopia disk keeps its own words', B.warnLines({ warning_items: [{ code: 'target_full', params: { name: 'WD', free: '3', keep: '50' } }] })[0].includes('Kopia'), true);
  same('F6 words: a message without what its sentence needs is left out', B.warnLines({ warning_items: [{ code: 'target_files_low', params: { name: 'USB' } }] }), []);
  // F6b: the bubble says the two worst, each its first sentence; the callout below holds every one whole
  {
    const item = (code, why) => list.find((w) => w.code === code && (!why || w.params.why === why));
    const unit = (w, name) => ({ code: w.code, params: { ...w.params, unit: `Shares/${name}` } });
    const low = item('target_files_low'), held = item('target_files_held', 'empty'), bad = item('target_files_suspect'), inc = item('target_files_incomplete', 'unreadable');
    const s = base();
    const mk = (items, targets) => { B.setState({ ...s, targets: targets || [], history: [run(NOW - 3600, { result: 'warnings', warnings: items.length, warning_items: items }), ...s.history.slice(1)] }); };
    const usb = (b) => b.filter((x) => /USB/.test(x) || /…/.test(x) || /mehr als die Hälfte/.test(x));
    mk([low, held, inc, bad].map((w) => ({ code: w.code, params: w.params })));
    same('F6b bubble: what costs data first - missing at the source, no new state, not copied, what can wait', B.filesSaid(B.lastRun()).map((m) => m.code), ['target_files_suspect', 'target_files_incomplete', 'target_files_held', 'target_files_low']);
    const b = B.bubbleText('');
    same('F6b bubble: ... two short sentences, then how many more stand below', [b.filter((x) => /Hälfte|kein neuer Stand|nicht auf die USB-Disk|wird voll/.test(x)).map((x) => (x.match(/[.!?](\s|$)/g) || []).length), b.includes('… und 2 weitere Meldungen stehen unten.')], [[1, 1], true]);
    same('F6b bubble: ... on the setup\'s page they stand in the overview, not below', [B.bubbleText('setup').includes('… und 2 weitere Meldungen stehen in meinem Überblick.'), B.bubbleText('setup').some((x) => /stehen unten/.test(x))], [true, false]);
    same('F6b bubble: ... and below really stands a callout with all four, whole', [B.notices().filter((n) => /bk-files-said/.test(n.cls || '')).length, B.filesSaid(B.lastRun()).map((m) => m.text)], [1, [bad.de, inc.de, held.de, low.de]]);
    mk([unit(held, 'St. Moritz 2024')]);
    same('F6b bubble: a full stop in a name ends no sentence; one message has no «more»', [B.filesSaid(B.lastRun())[0].short.replace(/\u00a0/g, ' '), B.bubbleText('').some((x) => /weitere/.test(x))],
      ['Share St. Moritz 2024 wurde nicht auf die USB-Disk USB kopiert: Fotos war leer und war es vorher nicht.', false]);
    same('F6b bubble: ... nor «which warning it was, its log says»', B.bubbleText('').includes(de['bubble.warn_in_log']), false);
    const t = (suspect) => [{ id: bad.params.id, name: 'USB', kind: 'usb', mode: 'files', ok: true, present: true, last: null, files: { units: [{ dir: bad.params.unit, current: true, states: 3, newest: NOW, suspect }], held: [] } }];
    mk([{ code: bad.code, params: bad.params }], t({ from: 3, seq: 3, half: true }));
    const open = B.filesSaid(B.lastRun()).length;
    mk([{ code: bad.code, params: bad.params }], t(null));
    same('F6b bubble: a loss confirmed since is said no more', [open, B.filesSaid(B.lastRun()).length], [1, 0]);
    // round 4 (K6 again): the run said «more than half» of the open state against its own predecessor; the row judges the open loss against the newest
    // state (backupTargetLoss()) and says «something is missing» - the bubble says what the row says, never «more than half» above it
    const said = (suspect) => { mk([{ code: bad.code, params: bad.params }], t(suspect)); return /mehr als die Hälfte/.test(B.filesSaid(B.lastRun())[0].text) ? 'half' : /fehlt etwas/.test(B.filesSaid(B.lastRun())[0].text) ? 'part' : /zwischendurch/.test(B.filesSaid(B.lastRun())[0].text) ? 'back' : '?'; };
    same('F6b bubble (K6): the row\'s word - half, something, back again', [said({ from: 3, seq: 3, half: true }), said({ from: 3, seq: 3, half: false }), said({ from: 3, seq: 3, half: false, back: true })], ['half', 'part', 'back']);
    // round 5 (the restore tester's N7): the newest loss made good again, an older one not - said in the past, never «is missing» now
    const was = (suspect) => { mk([{ code: bad.code, params: bad.params }], t(suspect)); return /fehlte etwas, das vorher da war: Der neuste Stand hat wieder/.test(B.filesSaid(B.lastRun())[0].text); };
    same('F6b bubble (N7): the newest loss made good again - «was missing», not «is missing»', [was({ from: 1, seq: 3, half: false, again: true }), was({ from: 1, seq: 3, half: false })], [true, false]);
    // round 6 (review 5 F1): made good against the last loss, but more than half still missing against the first - «more than half», never the past
    same('F6b bubble (F1): half and again - «more than half is missing», not «was missing»', [said({ from: 1, seq: 3, half: true, again: true }), was({ from: 1, seq: 3, half: true, again: true })], ['half', false]);
    // round 4 (N5): «take it over at Mr. Restori» from the last run - not in the head once the marker was read since and names no other server
    const os = (other) => { mk([{ code: 'target_other_server', params: { id: bad.params.id, name: 'USB' } }], [{ ...t(null)[0], ...(other === undefined ? {} : { other }) }]); return B.warnLines(B.lastRun(), true).length; };
    same('F6b bubble (N5): another server\'s mark - said while it is there (named or not) and by an agent that knows no marker word; not after the take-over',
      [os('Alt'), os(''), os(undefined), os(null), B.warnLines(B.lastRun(), false).length], [1, 1, 1, 0, 1]);
    B.setState(base());
  }
  words = null;
  Office.has = keep;
  Object.assign(Office.fmt, fmt);
  delete Office.strings;
}

console.log(JSON.stringify(out));
