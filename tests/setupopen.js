/*
 * Mr. Backupsy's setup under node (2.0.4): what falls out is named (setupDropped()), new things can be left open one by one
 * («Don't take it» on their row: laterSet()), what leaves the house for the first time is listed with sizes (firstOut()), new
 * ignore rules are handed over to be counted (newIgnores()), a backup disk plugged in again is taken up before it is erased
 * (twOffice()), and what the table says of a last copy (lastCell()) and of a package's warnings (pkWhy()).
 *
 *   node tests/setupopen.js public/desks/backup/desk.js   → one JSON line {<case>: …}; tests/setup-open-tests.php looks at it
 */
'use strict';
const fs = require('fs');

const node = (tag, cls, text) => {
  const n = { tag, cls: cls || '', text: text === undefined || text === null ? '' : String(text), kids: [], dataset: {}, style: {}, hidden: false, isConnected: true };
  n.append = (...c) => { n.kids.push(...c); };
  n.appendChild = (c) => { n.kids.push(c); return c; };
  n.insertBefore = (c) => { n.kids.unshift(c); return c; };
  n.setAttribute = (k, v) => { n[k] = v; };
  n.addEventListener = () => {};
  n.querySelector = () => null;
  n.querySelectorAll = () => [];
  n.classList = { add() {}, remove() {}, toggle() {}, contains: () => false };
  Object.defineProperty(n, 'firstChild', { get: () => n.kids[0] });
  Object.defineProperty(n, 'lastChild', { get: () => n.kids[n.kids.length - 1] });
  Object.defineProperty(n, 'children', { get: () => n.kids });
  return n;
};
const all = (n, f, out = []) => { if (n && typeof n === 'object') { if (f(n)) out.push(n); (n.kids || []).forEach((k) => all(k, f, out)); } return out; };
const textOf = (n) => (typeof n === 'string' ? n : n ? [n.text, ...(n.kids || []).map(textOf)].filter(Boolean).join(' ') : '');
const T = (k, p) => k + (p && Object.keys(p).length ? ' ' + JSON.stringify(p) : '');
const out = {};
let dialog = null;
let went = null;
globalThis.OFFICE_DESK_TESTS = {};
globalThis.document = { getElementById: () => null, querySelector: () => null, querySelectorAll: () => [], createElement: (t) => node(t), createTextNode: (t) => String(t) };
globalThis.Option = function Option(text, value) { const n = node('option', '', text); n.value = value; return n; };
globalThis.Office = {
  scope: () => T, t: T, has: () => true, store: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => {}, busy: () => {}, toast: () => {},
  el: node, place: (a, n) => { n.place = a; return n; }, keepInPlace: (n, f) => f(), agent: { running: true }, desks: new Map([['restore', { hired: true }]]), strings: {},
  backupChip: () => node('span', 'chip'), go: (h) => { went = h; },
  dialog: (o) => { const d = { ...o, buttons: (o.buttons || []).map((b) => ({ ...b, disabled: false, focus() {} })), close() {}, fit() {} }; dialog = { ...o, made: d }; return d; },
  fmt: { size: (b) => `${b} B`, relative: (t) => `rel(${t})`, date: (t) => `date(${t})`, number: (n) => String(n), duration: (s) => `${Math.round(s)} s`, time: String, cron: String, bitrate: String },
};
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const S = b.setup;

// ---- a server: three known apps and one VM at «local + offsite», and new since the last setup: two shares, an app with a database, a VM, a loose folder
const ct = (name, why, more) => ({ name, image: name, why, running: true, project: '', volumes: [], offers: [], binds: [{ share: 'appdata', path: name, rw: true }], ...more });
const sh = (name, more) => ({ name, exists: true, method: 'snap', where: 'maple', locations: 'maple', folders: [], waiting: [], children: [], notes: [], bytes: 1000, logical: 1000, why: 'previous', ...more });
const O = {
  'general|dumps_share': 'Place', 'kopia|enabled': 'yes', 'kopia|container': 'kopia', 'kopia|ignore': ['*.bak'], 'zfs|retention': '7 4 6',
  'docker|known': ['kopia', 'c1', 'c2', 'c3'], 'docker|no_stop': [], 'docker|skip': [],
  'share|appdata|mode': 'kopia', 'share|appdata|kopia_ignore': ['/kopia/'], 'share|appdata|kopia_known': ['/c1/', '/c2/', '/c3/'], 'share|Place|mode': 'kopia', 'share|docs|mode': 'kopia', 'share|domains|mode': 'kopia',
  'app|c1|kopia': 'yes', 'app|c1|folder': ['appdata/c1'], 'app|c1|kopia_retention': '7 0 7 4 6 1', 'app|c2|kopia': 'yes', 'app|c2|folder': ['appdata/c2'], 'app|c3|kopia': 'yes', 'app|c3|folder': ['appdata/c3'],
  'dump|c2|type': 'mariadb', 'vm|vm1|mode': 'snapshot', 'vm|vm1|prepare': 'freeze', 'vm|vm1|kopia': 'yes', 'vm|vm1|folder': ['domains/vm1'],
};
const plan = () => ({
  time: 2000, have_settings: true, preset_new: 'auto', docker_service: true, vm_service: true, bases: [{ name: 'maple', fs: 'zfs' }], missing_databases: [], messages: [], partners: [], nextcloud: [], apps: [],
  flash: { dataset: '', fs: 'vfat' }, kopia: { container: 'kopia', candidates: ['kopia'], mappings: [], sources: [] },
  O: JSON.parse(JSON.stringify(O)),
  P: { ...JSON.parse(JSON.stringify(O)), 'docker|known': ['kopia', 'c1', 'c2', 'c3', 'newapp', 'newdb'], 'docker|no_stop': ['newapp', 'newdb'], 'dump|newdb|type': 'postgres',
    'share|Filme|mode': 'kopia', 'share|Musik|mode': 'kopia', 'vm|vmnew|mode': 'snapshot', 'vm|vmnew|prepare': 'none', 'flash|mode': 'tar', 'libvirt|mode': 'tar', 'general|preset_new': 'auto' },
  shares: [sh('appdata', { app_share: ['docker'], folders: ['c1', 'c2', 'c3', 'newapp', 'newdb', 'kopia'].map((d) => ({ dir: d, container: d })), waiting: [{ dir: 'newapp', bytes: 5 }, { dir: 'newdb', bytes: 5 }, { dir: 'loose', bytes: 7 }] }),
    sh('Place'), sh('docs', { bytes: 300, logical: 300 }), sh('domains', { bytes: 50, logical: 50 }), sh('Filme', { why: 'new', bytes: 9000 }), sh('Musik', { why: 'new', bytes: null, logical: null, method: 'live' })],
  containers: [ct('kopia', 'kopia', { kopia: true }), ct('c1', 'x', { previous: true }), ct('c2', 'x', { previous: true }), ct('c3', 'x', { previous: true }),
    ct('newapp', 'new', { project: 'stack' }), ct('newdb', 'new', { project: 'stack' })],
  databases: [{ container: 'c2', type: 'mariadb', dumpable: true }, { container: 'newdb', type: 'postgres', dumpable: true }],
  vms: [{ name: 'vm1', why: 'previous', agent: 'yes', snap: 'yes', own: ['maple/domains/vm1'], disks: [{ share: 'domains', source: '/mnt/maple/domains/vm1/a.img' }], bytes: 40, apparent: 400 },
    { name: 'vmnew', why: 'new', agent: 'yes', snap: 'yes', own: ['maple/domains/vmnew'], disks: [{ share: 'domains', source: '/mnt/maple/domains/vmnew/a.img' }], bytes: 10, apparent: 20 }],
});
const open = (p = plan()) => { S.plan = p; S.draft = null; S.base = null; S.choice = null; b.setState({ settings: { kopia_enabled: true, dumps_share: 'Place' }, shares: [], items: [], targets: [], truth: { main: { level: 'offsite' } } }); b.setupDraftKeep(); };
const WHOLE = /^(?:(?:dump|nextcloud|app)\|.+\|[a-z_]+|vm\|.+\|(?:kopia|folder|kopia_retention|kopia_ignore))$/;       // the agent's BACKUP_SETUP_WHOLE
/** The saved lines setup.sh would drop that nobody named: none, ever */
const unsaid = () => { const sent = b.setupDecisions(); const d = b.setupDropped ? b.setupDropped() : []; return Object.keys(S.plan.O).filter((k) => WHOLE.test(k) && !(k in sent) && !d.includes(k)); };
const newKeys = () => Object.keys(b.setupDecisions()).filter((k) => /\|(Filme|Musik|vmnew|stack|newapp|newdb)\|/.test(k)).sort();
const lists = () => { const d = b.setupDecisions(); return { known: d['docker|known'], run: d['docker|no_stop'], skip: d['docker|skip'], ignore: d['share|appdata|kopia_ignore'], folders: d['share|appdata|kopia_known'] }; };
const rows = () => b.setupNewRows().map((r) => [r.name.replace(/ \{.*"name":"([^"]+)".*/, ' $1'), !!r.later]);
const changes = () => b.setupChangeItems().items.map((x) => x.id).sort();

// ---- K1: what falls out is named
open();
out.nothing = { dropped: b.setupDropped ? b.setupDropped() : null, unsaid: unsaid() };
S.levels['app:ct:c1'] = 1; S.levels['app:ct:c2'] = 0; S.levels['vm:vm1'] = 1; b.setupDerive();
out.lowered = { dropped: b.setupDropped ? b.setupDropped() : null, unsaid: unsaid() };

// ---- K2: one new share taken in, the rest left open - by the dialog's own buttons
const dialogRows = () => all(dialog.body, (n) => n.tag === 'li').map(textOf);
const buttonOf = (key, row) => all(row ? all(dialog.body, (n) => n.tag === 'li' && textOf(n).includes(row))[0] : dialog.body, (n) => n.tag === 'button' && n.text === key)[0];
open();
b.setupApply();
out.before = { keys: newKeys(), rows: rows(), changes: changes(), said: all(dialog.body, (n) => n.tag === 'p').map((n) => n.text).filter((t) => /apply_group/.test(t)),
  proposals: dialogRows().filter((t) => /docker_known|docker_no_stop|kopia_ignore/.test(t)) };
if (b.laterSet) {
  buttonOf('setup.later_all').onclick();
  out.none = { keys: newKeys(), ...lists(), changes: changes(), rows: rows(), dump: 'dump|newdb|type' in b.setupDecisions(), said: all(dialog.body, (n) => n.tag === 'p').map((n) => n.text).filter((t) => /apply_group/.test(t)) };
  buttonOf('setup.later_take', '"name":"Filme"').onclick();
  out.one = { keys: newKeys(), ...lists(), changes: changes(), rows: rows(), unsaid: unsaid(), kept: Object.entries(S.plan.declined).map(([k, d]) => [k, d.value]).sort() };
  // a new plan (a tour, after the Apply): what was left open is still open, the others' choices stay
  const declined = S.plan.declined;
  S.draft['share|docs|mode'] = 'snapshot';
  S.plan = { ...plan(), time: 3000, declined }; b.setupDraftKeep();
  out.replan = { keys: newKeys(), rows: rows(), docs: S.draft['share|docs|mode'] };
  // an app left open and one more container of it since: something nobody was asked about - asked again
  const more = { ...plan(), time: 4000, declined };
  more.containers.push(ct('newthird', 'new', { project: 'stack' })); more.P['docker|known'].push('newthird');
  open(more);
  out.third = rows().find(([n]) => /new_app/.test(n));
  // decided on its row in the steps: open no more
  open({ ...plan(), declined });
  b.laterSet('app:stack:stack', false);
  out.taken = { rows: rows(), known: b.setupDecisions()['docker|known'], dump: b.setupDecisions()['dump|newdb|type'] || null, kept: Object.keys(S.plan.declined).sort() };
  // the backup place's own share and a share an app taken in lies in can't be left open on their own
  const home = plan(); delete home.O['share|Place|mode']; open(home);
  out.place = b.setupNewRows().filter((r) => /Place/.test(r.name)).map((r) => r.key);
  // declined before 2.0.4: [docker] known alone - its new app is taken in with its row all the same, never half
  open({ ...plan(), declined: { 'docker|known': { value: ['kopia', 'c1', 'c2', 'c3', 'newapp', 'newdb'], time: 1 }, 'share|Musik|mode': { value: b.setup.draft['share|Musik|mode'] || 'off', time: 1 } } });
  out.old = { known: b.setupDecisions()['docker|known'], musik: rows().find(([n]) => /Musik/.test(n)) };
  // a default for everything decides what was left open too
  open({ ...plan(), declined });
  b.presetChoose('local', false);
  out.preset = rows().filter(([, l]) => l).length;
}

// ---- M9: a USB disk took everything so far, «main» is switched on
const usb = () => { const p = plan(); p.O['kopia|enabled'] = 'no'; p.P['kopia|enabled'] = 'no'; return p; };
const disk = { id: 'a0000001', kind: 'usb', mode: 'kopia', name: 'USB', level: 'usb', ok: true };
if (b.firstOut) {
  S.plan = usb(); S.draft = null; S.base = null; S.choice = null;
  b.setState({ settings: { dumps_share: 'Place' }, shares: [], items: [], targets: [disk], truth: { main: { level: null } } });
  b.setupDraftKeep();
  out.outOff = b.firstOut();
  b.dset('kopia|enabled', 'yes'); b.setupDerive();
  const f = b.firstOut();
  b.setupApply();
  const box = dialog.body.kids[0];
  out.outOn = { rows: f.rows.map((r) => [r.name, r.bytes, r.with]), bytes: f.bytes, unknown: f.unknown, sum: f.rows.reduce((n, r) => n + (r.bytes || 0), 0) === f.bytes,
    first: box.cls, title: box.kids[0].text, listed: all(box, (n) => n.tag === 'li').length, said: all(box, (n) => n.tag === 'p').map((n) => n.text.split(' ')[0]) };
  // going there already: nothing to say; one more share does
  open(); [...['Filme', 'Musik'].map((n) => 'share:' + n), 'app:stack:stack', 'vm:vmnew'].forEach((k) => b.laterSet(k, true));
  out.outSame = b.firstOut();
  const p = plan(); p.O['share|docs|mode'] = 'snapshot'; p.P['share|docs|mode'] = 'snapshot'; open(p);
  b.dset('share|docs|mode', 'kopia');
  out.outOne = b.firstOut().rows.map((r) => [r.name, r.bytes]);
}

// ---- M7: the rules that are new, for the agent to count; its answer in words
if (b.newIgnores) {
  open();
  b.dset('share|docs|kopia_ignore', ['*.txt']); b.dset('share|appdata|kopia_ignore', ['/kopia/', '/c1/', '/cache/']); b.dset('app|c3|kopia_ignore', ['/appdata/c3/logs/']);
  const saved = b.setupSaved();
  out.ignores = b.newIgnores(saved, b.setupApplyChanges(saved).view);
  b.dset('kopia|ignore', ['*.bak', '*.iso']);
  out.global = b.newIgnores(saved, b.setupApplyChanges(saved).view).filter((u) => u.all).map((u) => [u.name, u.add, u.keep]);
  const r = (files, bytes, hf, hb, more) => ({ files, bytes, hit_files: hf, hit_bytes: hb, part: false, asleep: [], unread: [], ...more });
  const u = { kind: 'share', name: 'docs', add: ['*.txt'], keep: [] };
  const say = (x, y) => b.ignoreLines([x], [y]).map((l) => [l.text.split(' ')[0], l.warn, l.text.split(' ').filter((w) => /^setup\./.test(w)).length]);
  out.ignoreSay = [say(u, r(2013, 1300, 2010, 100)), say(u, r(2013, 1300, 20, 1250)), say(u, r(100, 100, 100, 100)), say(u, r(100, 100, 3, 3)), say(u, r(0, 0, 0, 0)), say({ ...u, all: true }, r(100, 100, 3, 3)),
    say(u, r(0, 0, 0, 0, { asleep: ['disk1'] })), say(u, r(100, 100, 3, 3, { part: true, unread: ['!x'] }))];
}

// ---- M15: a backup disk of the office's in «Add target…»
if (b.twOffice) {
  const x = (whose, mode) => ({ key: 'k', offered: true, model: 'Disk', size: 1, verdict: { state: 'uso', uso: { id: 'a', whose, mode, server_name: 'Tower', label: 'USO-1234', fs_uuid: 'aa-bb', last_write: 5 } } });
  const look = (whose, mode) => {
    b.setTw({ pick: 'k', name: '', nameFor: null, typed: false, mode: 'kopia', tick: false, seen: false, look: { disks: [], modes: ['kopia', 'files'] } });
    went = null; b.twOffice(x(whose, mode));
    const radios = all(dialog.body, (n) => n.type === 'radio');
    const words = all(dialog.body, (n) => n.tag === 'span').map((n) => n.text);
    return { radios, said: [radios.map((r) => r.checked), words, dialog.body.kids[0].text.split(' ')[0]] };
  };
  out.again = [look('mine', 'files').said, look('other_server', 'kopia').said];
  look('mine', 'files'); dialog.buttons[1].act();
  out.againGo = went;
  Office.desks.set('restore', { hired: false });
  look('mine', 'files');
  out.againNoRestori = [dialog.buttons[1].act(), went, all(dialog.body, (n) => n.text === 'tw.uso_no_restori')[0].hidden];
  Office.desks.set('restore', { hired: true });
  const w = look('mine', 'files'); w.radios[1].onchange(); went = null;
  const timer = globalThis.setTimeout; let later = null; globalThis.setTimeout = (f) => { later = f; return 0; };
  const closed = dialog.buttons[1].act(); globalThis.setTimeout = timer;
  later();
  out.againWipe = [closed, went, dialog.buttons.map((y) => y.text), all(dialog.body, (n) => /^tw\.warn/.test(n.text)).length];
}

// ---- M1, M2: a time in «Last offsite» is one offsite, or says «here»; what a package lacks
if (b.lastCell) {
  b.setState({ settings: { dumps_share: 'Place' }, shares: [{ name: 'Place', mode: 'kopia', last: { ok: true, time: 50 } }, { name: 'bad', mode: 'kopia', last: { ok: false, time: 60, good: 40 } }, { name: 'here', mode: 'snapshot', last: null }] });
  out.last = [b.lastCell('local', 100, null, 'here'), b.lastCell('offsite', 100, null, 'Place'), b.lastCell('offsite', 100, { last: { ok: true, time: 70 } }, 'Place'), b.lastCell('offsite', 100, null, 'bad'),
    b.lastCell('local', 100, null, 'Place'), b.lastCell('usb', 100, null, 'Place'), b.lastCell('none', null, null, 'here')].map((n) => n.text);
  out.why = [b.pkWhy({ why: ['no_compose', 'dump_failed'] }), b.pkWhy({ why: [] }), b.pkWhy({})];
}
console.log(JSON.stringify(out));
