/*
 * Mr. Backupsy's setup under node (2.0.4): what falls out is named (setupDropped()), new things can be left open one by one
 * («Decide later» on their row: laterSet()) or answered with no for good (noSet(), K23), what leaves the house for the first time is listed with sizes (firstOut()), new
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
  // settings.ini as setup.sh writes it: empty lists left out - an app left open changes none of them
  const bare = plan(); delete bare.O['docker|no_stop']; delete bare.O['docker|skip'];
  open(bare); b.setupApply(); buttonOf('setup.later_all').onclick();
  out.bare = { changes: changes(), run: lists().run };
  open(); b.setupApply(); buttonOf('setup.later_all').onclick();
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
  // declined in 2.0.3: the whole proposed list of [docker] known (and no_stop) - what it was said of stays open, until taken in on its row
  const whole = ['kopia', 'c1', 'c2', 'c3', 'newapp', 'newdb'];
  open({ ...plan(), declined: { 'docker|known': { value: whole, time: 1 }, 'docker|no_stop': { value: ['newapp', 'newdb'], time: 1 }, 'share|Musik|mode': { value: 'off', time: 1 } } });
  out.old = { ...lists(), dump: 'dump|newdb|type' in b.setupDecisions(), rows: rows().filter(([n]) => /Musik|stack/.test(n)), docker: changes().filter((k) => /^docker/.test(k)) };
  b.laterSet('app:stack:stack', false);
  out.oldTaken = { known: b.setupDecisions()['docker|known'], kept: Object.keys(S.plan.declined).sort() };
  // … no_stop alone declined there: taken in, but stopped for the snapshot like any other
  open({ ...plan(), declined: { 'docker|no_stop': { value: ['newapp', 'newdb'], time: 1 } } });
  out.oldStop = [b.setupDecisions()['docker|known'].length, b.setupDecisions()['docker|no_stop']];
  // a default for everything decides what was left open too
  open({ ...plan(), declined });
  b.presetChoose('local', false);
  out.preset = rows().filter(([, l]) => l).length;
}

// ---- K23: «No, for good» beside «Decide later» - what the draft then sends is what makes a thing no longer new
{
  const sent = () => { const d = b.setupDecisions(); return { ...lists(), Filme: d['share|Filme|mode'], Musik: d['share|Musik|mode'], vm: [d['vm|vmnew|mode'], d['vm|vmnew|prepare'], d['vm|vmnew|kopia'] || ''], dump: d['dump|newdb|type'] || '' }; };
  const state = () => b.setupNewRows().map((r) => [r.name.replace(/ \{.*"name":"([^"]+)".*/, ' $1'), r.no ? 'no' : r.later ? 'later' : 'take', r.how]);
  const texts = () => all(dialog.body, (n) => n.tag === 'p').map((n) => n.text).filter((t) => /apply_group|setup\.answers/.test(t));
  const answers = (row) => all(all(dialog.body, (n) => n.tag === 'li' && textOf(n).includes(row))[0], (n) => n.tag === 'button').map((n) => n.text);
  const old = () => { const d = b.setupDecisions(); return ['share|docs|mode', 'share|appdata|mode', 'share|domains|mode', 'app|c1|kopia', 'app|c2|kopia', 'app|c3|kopia', 'vm|vm1|kopia', 'vm|vm1|mode', 'dump|c2|type'].map((k) => d[k]); };
  open(); b.setupApply();
  const before = JSON.stringify(sent());
  const k = out.no = { said: texts(), before: ['"name":"stack"', '"name":"vmnew"', '"name":"Filme"', 'appdata/loose', 'appdata/newapp'].map(answers), old: [old()] };
  const press = (key, row) => { const x = buttonOf(key, row); if (x) x.onclick(); };
  press('setup.no', '"name":"stack"'); press('setup.no', 'appdata/loose');
  k.two = { sent: sent(), rows: state(), said: texts(), answers: answers('"name":"stack"'), unsaid: unsaid(), kept: Object.keys(S.plan.declined || {}) };
  press('setup.later_take', '"name":"stack"'); press('setup.later_take', 'appdata/loose');
  k.back = JSON.stringify(sent()) === before;
  press('setup.no_all');
  k.all = { sent: sent(), rows: state().map((r) => r[1]), said: texts(), changes: changes() };
  k.old.push(old());
  // what Apply writes, looked at again: nothing of it is new or proposed any more
  const next = { ...plan(), time: 9000 }; const d = b.setupDecisions();
  next.O = { ...next.O, ...JSON.parse(JSON.stringify(d)) }; next.P = JSON.parse(JSON.stringify(next.O));
  next.containers.forEach((c) => { if (c.why === 'new') c.why = 'not_backed_up'; }); next.vms.forEach((v) => { v.why = 'previous'; });
  next.shares.forEach((x) => { x.why = 'previous'; x.waiting = []; });
  open(next); k.after = [b.setupNewRows().length, changes()];
  // left open first, then no; and no first, then left open: the last word counts, the note goes and comes
  open(); b.setupApply(); press('setup.later_all'); press('setup.no', '"name":"vmnew"'); press('setup.no', '"name":"Musik"');
  k.fromLater = { rows: state().filter((r) => /vmnew|Musik/.test(r[0])), kept: Object.keys(S.plan.declined).sort() };
  press('setup.later_go', '"name":"vmnew"');
  k.toLater = { rows: state().filter((r) => /vmnew/.test(r[0])), kept: Object.keys(S.plan.declined).sort(), keys: newKeys() };
  // stored before 2.1.1 as «decide later»: still open, whatever the page offers now
  open({ ...plan(), declined: { 'app|stack|decide_later': { value: ['newapp', 'newdb'], time: 1 }, 'share|appdata|folders_later': { value: ['loose'], time: 1 } } });
  k.stored = { rows: state().filter((r) => r[1] === 'later').map((r) => r[0]), known: lists().known, ignore: lists().ignore };
  // one more container of a known app: a no would be the whole app's - not offered, unless that app is off anyway
  const member = (skip) => { const p = plan(); p.containers.find((c) => c.name === 'c1').project = 's1'; p.containers.push(ct('c1x', 'new', { project: 's1' })); p.P['docker|known'].push('c1x');
    ['O', 'P'].forEach((x) => { Object.keys(p[x]).filter((y) => y.startsWith('app|c1|')).forEach((y) => { if (!skip) p[x][y.replace('app|c1|', 'app|s1|')] = p[x][y]; delete p[x][y]; }); if (skip) { p[x]['docker|skip'] = ['c1']; p[x]['docker|no_stop'] = ['c1']; } }); return p; };
  open(member(false)); b.setupApply(); k.member = [answers('"name":"c1x"')];
  press('setup.no_all'); k.member.push(b.setupDecisions()['app|s1|kopia']);
  open(member(true)); b.setupApply(); k.member.push(answers('"name":"c1x"')); press('setup.no', '"name":"c1x"'); k.member.push(lists().skip);
  // K25: one no for all of it - in the dialog also for what was left open, and over the steps; «Discard» brings back what was open
  if (b.setupNewHead) {
    const stored = () => ({ ...plan(), declined: { 'app|stack|decide_later': { value: ['newapp', 'newdb'], time: 1 }, 'share|appdata|folders_later': { value: ['loose'], time: 1 }, 'vm|vmnew|decide_later': { value: 'yes', time: 1 }, 'flash|mode': { value: 'tar', time: 1 } } });
    const notes = () => Object.keys(S.plan.declined).sort();
    const nos = () => all(dialog.body, (n) => n.tag === 'button' && n.text === 'setup.no_all');
    const again = () => { S.laterWas = {}; S.no.clear(); open(stored()); };
    again(); b.setupApply();
    const e = k.every = { buttons: nos().length };
    nos()[1].onclick(); e.left = state(); e.leftNotes = notes();
    again(); const shared = JSON.stringify(b.setupDecisions());
    e.head = textOf(b.setupNewHead()).replace(/\s+/g, ' '); e.apps = !!b.noAllButton((x) => /^app:/.test(x.key));
    all(b.setupNewHead(), (n) => n.tag === 'button')[0].onclick();
    e.all = state().map((r) => r[1]); e.old = old(); e.after = textOf(b.setupNewHead());
    b.setupBarSpec().buttons[0].act();
    e.back = [state().filter((r) => r[1] === 'later').map((r) => r[0]), notes(), JSON.stringify(b.setupDecisions()) === shared];
    // one click on «off» in its row, then «Discard»
    b.noSet('vm:vmnew'); e.one = notes(); b.setupBarSpec().buttons[0].act(); e.oneBack = notes();
    // the second review: until Apply the server hears nothing of an answer - the notes stand there with their day and reminder; Apply carries
    // the answers, and a plan that comes meanwhile opens nothing again
    if (b.laterAnswers) {
      const posts = []; Office.api = { post: (name, d) => { posts.push([name.split('.')[1], d.key]); return Promise.resolve({ ok: true }); } };
      const told = () => { const p = stored(); p.declined['vm|vmnew|decide_later'].told = 9; p.declined['share|appdata|folders_later'].value = ['loose', 'gone']; return p; };
      const fresh = () => { S.laterWas = {}; S.no.clear(); open(told()); posts.length = 0; };
      fresh(); const was = JSON.stringify(S.plan.declined);
      b.noSet('vm:vmnew'); e.single = [posts.length, b.laterAnswers()];
      S.plan = b.laterOver({ ...told(), time: 3000 }); b.setupDraftKeep(); e.over = [state().find((r) => /vmnew/.test(r[0]))[1], Object.keys(b.laterAnswers())];
      b.laterBack(); e.asWas = JSON.stringify(Object.fromEntries(Object.entries(S.plan.declined).sort())) === JSON.stringify(Object.fromEntries(Object.entries(JSON.parse(was)).sort()));
      fresh(); b.noAll(() => true); e.quiet = [posts.length, b.laterAnswers()];
      // left open after all: as it stood, nothing to tell; a new one is told at once
      fresh(); b.noSet('vm:vmnew'); S.no.delete('vm:vmnew'); b.laterSet('vm:vmnew', true); b.laterSet('share:Musik', true); e.again = [posts.slice(), b.laterAnswers(), S.plan.declined['vm|vmnew|decide_later'].told];
      // what was set by hand is not «everything»: not counted, not touched - the VM's level, the share's mode
      S.laterWas = {}; S.no.clear(); open(); const n = b.noRows().length;
      S.levels['vm:vmnew'] = 2; b.setupDerive(); S.draft['share|Filme|mode'] = 'kopia'; b.setupDerive();
      const mine = () => b.setupNewRows().filter((r) => r.hand && !r.owned).map((r) => r.key).sort();
      e.hand = [mine(), n - b.noRows().length, textOf(b.setupNewHead()).replace(/\s+/g, ' ')];
      b.noAll(() => true); e.handKept = [mine(), S.levels['vm:vmnew'], b.setupDecisions()['share|Filme|mode'], b.setupDecisions()['share|Musik|mode']];
      // a new share two new VMs lie in, proposed for offsite: its level is theirs until their «no» - that is nobody's hand, the share gets its «no» too
      const lain = plan(); lain.shares.push(sh('Spiele', { why: 'new' })); lain.P['share|Spiele|mode'] = 'kopia';
      Object.assign(lain.vms.find((v) => v.name === 'vmnew'), { own: [], disks: [{ share: 'Spiele', source: '/mnt/maple/Spiele/vmnew/a.img' }] });
      lain.vms.push({ name: 'vmtwo', why: 'new', agent: 'yes', snap: 'yes', own: [], disks: [{ share: 'Spiele', source: '/mnt/maple/Spiele/vmtwo/a.img' }], bytes: 10, apparent: 20 }); lain.P['vm|vmtwo|mode'] = 'snapshot'; lain.P['share|Spiele|kopia_ignore'] = ['/vmtwo/'];
      S.laterWas = {}; S.no.clear(); open(lain); b.noAll(() => true); e.follows = b.setupNewRows().filter((r) => /Spiele|vmnew|vmtwo/.test(r.name)).map((r) => [r.key, !!r.no, !!r.hand]);
      delete Office.api; S.laterWas = {}; S.no.clear(); open(stored());
    }
    // left open since, beside what was open before: both stay
    b.laterSet('wait:appdata/loose', false); b.laterSet('share:Musik', true); b.laterBack(); e.both = notes();
    // an app that is backed up and got one more container: no button takes it out
    S.laterWas = {}; open(member(false)); b.noAll(() => true); e.member = b.setupDecisions()['app|s1|kopia'];
    S.laterWas = {};
  }
  // an ordinary proposal keeps its «Leave out», and the setup's list of what was declined has what is open by itself
  open({ ...plan(), declined: { 'share|Musik|decide_later': { value: 'yes', time: 1 }, 'flash|mode': { value: 'tar', time: 1 } } });
  k.declined = b.declinedList ? all(b.declinedList(), (n) => n.cls === 'field-title').map((n) => n.text) : null;
  open(); b.setupApply(); k.ordinary = answers('flash');
}

// ---- S1: a share that goes to Kopia for the first time, and something new in it left open
const local = (p) => {              // «domains» and «appdata» only local so far, with what lies in them
  [p.O, p.P].forEach((x) => { ['app|c1', 'app|c2', 'app|c3', 'vm|vm1'].forEach((k) => ['kopia', 'folder', 'kopia_retention'].forEach((y) => delete x[`${k}|${y}`])); x['share|domains|mode'] = 'snapshot'; x['share|appdata|mode'] = 'snapshot'; delete x['share|appdata|kopia_known']; x['share|appdata|kopia_ignore'] = []; });
  p.shares.find((s) => s.name === 'appdata').waiting = [];
  return p;
};
const lift = (key) => { S.levels[key] = 2; b.setupDerive(); };
const firstTime = (steps) => {
  open(local(plan())); steps.forEach((f) => f());
  const d = b.setupDecisions();
  const f = b.firstOut();
  return { domains: [d['share|domains|mode'], d['share|domains|kopia_ignore'] || []], appdata: [d['share|appdata|mode'], d['share|appdata|kopia_ignore'] || []],
    out: f ? f.rows.map((r) => [r.name, r.bytes, r.without]) : null, how: b.setupNewRows().filter((r) => r.later && !r.owned).map((r) => [r.key, r.how]) };
};
if (b.laterSet) {
  out.firstVm = firstTime([() => lift('vm:vm1'), () => b.laterSet('vm:vmnew', true)]);
  out.firstVm2 = firstTime([() => b.laterSet('vm:vmnew', true), () => lift('vm:vm1')]);
  out.firstApp = firstTime([() => lift('app:ct:c1'), () => b.laterSet('app:stack:stack', true)]);
  // the new VM itself had been raised, its share with it - left open again, nothing goes
  out.firstBack = firstTime([() => lift('vm:vmnew'), () => b.laterSet('vm:vmnew', true)]);
  // a known app got one new container, left open: its folder isn't the app's yet
  const member = plan(); member.containers.find((c) => c.name === 'c1').project = 's1'; member.containers.push(ct('c1x', 'new', { project: 's1' })); member.P['docker|known'].push('c1x');
  ['O', 'P'].forEach((x) => { Object.keys(member[x]).filter((k) => k.startsWith('app|c1|')).forEach((k) => { member[x][k.replace('app|c1|', 'app|s1|')] = member[x][k]; delete member[x][k]; }); });
  member.shares.find((s) => s.name === 'appdata').waiting.push({ dir: 'c1x', bytes: 3 });
  open(member); b.laterSet('app:stack:s1', true);
  const lit = (key) => all(b.levelPick(key), (n) => n.tag === 'button' && n.cls === 'on').map((n) => n.text);
  out.member = { folder: b.setupDecisions()['app|s1|folder'], lit: lit('app:stack:s1'), row: b.setupNewRows().filter((r) => /c1x/.test(r.name)).map((r) => [r.key, !!r.later]) };
  open(); b.laterSet('app:stack:stack', true); out.member.newLit = lit('app:stack:stack');
  // N2: a share that went out so far without a record of its folders - what lies in it goes on, left open or not. Set to it while nothing
  // took copies, it goes for the first time after all
  const went = (main, usb = false, now = 'yes') => {
    const p = plan(); [p.O, p.P].forEach((x) => { x['kopia|enabled'] = main; });
    open(p); if (usb) b.setState({ settings: { kopia_enabled: main === 'yes', dumps_share: 'Place' }, shares: [], items: [], targets: [{ id: 'a0000001', name: 'WD', kind: 'usb', mode: 'files', ok: true }], truth: {} });
    b.dset('kopia|enabled', now); b.setupDerive(); b.laterSet('vm:vmnew', true);
    const d = b.setupDecisions();
    return [d['share|domains|mode'], d['share|domains|kopia_ignore'] || [], b.setupNewRows().filter((r) => r.key === 'vm:vmnew').map((r) => r.how)];
  };
  out.went = [went('yes'), went('no')];
  // N5: only a USB disk took it so far - with «main» switched on now it goes to the cloud for the first time; without, it goes on as it did
  out.usb = [went('no', true), went('no', true, 'no')];
}

// ---- S3: what the user changed in a list stays, whatever is proposed for the rest of it
if (b.laterSet) {
  const pals = [{ id: 'aaaaaaaa', name: 'Pal', address: '10.0.0.2' }, { id: 'bbbbbbbb', name: 'Two', address: '10.0.0.3' }];
  const withPals = (p) => { p.partners = pals; p.shares.forEach((s) => { s.partner_ok = true; }); [p.O, p.P].forEach((x) => { x['partner|aaaaaaaa|name'] = 'Pal'; x['partner|bbbbbbbb|name'] = 'Two'; }); return p; };
  const his = () => { const d = b.setupDecisions(); return { ignore: d['share|appdata|kopia_ignore'], known: d['share|appdata|kopia_known'], partner: d['share|docs|partner'] || [] }; };
  open(withPals(plan()));
  b.dset('share|appdata|kopia_ignore', [...b.setup.draft['share|appdata|kopia_ignore'].filter((x) => x !== '/kopia/'), '/private/']);
  b.waitSet(b.waitingFolders().find((w) => w.dir === 'loose'), 'kopia');
  b.dset('share|docs|partner', ['aaaaaaaa']);
  out.his = { before: his() };
  b.setupApply(); (buttonOf('setup.later_go', '"name":"stack"') || buttonOf('setup.decline', '"name":"stack"')).onclick(); out.his.left = his();
  buttonOf('setup.later_take', '"name":"stack"').onclick(); out.his.taken = his();
  buttonOf('setup.later_all').onclick(); out.his.none = his();
  // … a new look with other proposals for the same lists: one more new app, a rule and a partner proposed anew; one partner gone
  open(withPals(plan()));
  b.dset('share|appdata|kopia_ignore', [...b.setup.draft['share|appdata|kopia_ignore'], '/private/']);
  b.waitSet(b.waitingFolders().find((w) => w.dir === 'loose'), 'kopia');
  b.dset('share|docs|partner', ['aaaaaaaa']);
  const next = withPals({ ...plan(), time: 5000 });
  next.containers.push(ct('later', 'new')); next.P['docker|known'].push('later'); next.shares.find((s) => s.name === 'appdata').waiting.push({ dir: 'later', bytes: 1 });
  next.P['share|appdata|kopia_ignore'] = ['/kopia/', '/logs/']; next.P['share|docs|partner'] = ['bbbbbbbb'];
  S.plan = next; b.setupDraftKeep(); out.his.look = his();
  const gone = withPals({ ...plan(), time: 6000 }); gone.partners = [pals[1]]; S.plan = gone; b.setupDraftKeep(); out.his.gone = his().partner;
  // a mode an app had raised its share to goes with the app's level, one the user set himself stays
  open(local(plan())); b.dset('share|docs|mode', 'snapshot'); lift('app:stack:stack'); b.laterSet('app:stack:stack', true);
  out.his.modes = ['share|appdata|mode', 'share|docs|mode'].map((k) => b.setupDecisions()[k]);
  // N3: … also one an app «takes along» (its tick), whichever way the user set it, and beneath the level a new app had raised it to
  const docs = (was, mine, app, left) => {
    const p = plan(); [p.O, p.P].forEach((x) => { x['share|docs|mode'] = was; });
    ['c1', 'newapp'].forEach((n) => p.containers.find((c) => c.name === n).binds.push({ share: 'docs', path: 'x', rw: true }));
    open(p); b.dset('share|docs|mode', mine);
    S.levels['app:ct:c1'] = 1; S.levels['app:stack:stack'] = 2; S.deps.add(`${app}|docs`); b.setupDerive();
    const before = b.setupDecisions()['share|docs|mode']; b.laterSet(left, true);
    return [before, b.setupDecisions()['share|docs|mode']];
  };
  out.his.along = { off: docs('kopia', 'off', 'ct:c1', 'share:Musik'), out: docs('snapshot', 'kopia', 'ct:c1', 'share:Musik'), left: docs('kopia', 'snapshot', 'stack:stack', 'app:stack:stack') };
}

// ---- S4: a stack set up for offsite, all its containers with new names
{
  const p = plan();
  [p.O, p.P].forEach((x) => { x['app|immich|kopia'] = 'yes'; x['app|immich|folder'] = ['appdata/immich']; x['app|immich|kopia_retention'] = '3 0 3 0 0 0'; });
  p.O['share|appdata|kopia_known'].push('/immich/'); p.P['share|appdata|kopia_known'].push('/immich/');
  p.containers.push(ct('immich-server-1', 'new', { project: 'immich', binds: [{ share: 'appdata', path: 'immich', rw: true }] })); p.P['docker|known'].push('immich-server-1');
  open(p);
  const seen = () => dialogRows().filter((t) => t.includes('immich'));
  const state = () => ({ level: S.levels['app:stack:immich'], kopia: b.setupDecisions()['app|immich|kopia'] || null, unsaid: unsaid(), dropped: b.setupDropped ? b.setupDropped() : null });
  b.setupApply();
  out.renamed = { ...state(), said: seen().length };
  S.levels['app:stack:immich'] = 1; b.setupDerive(); b.setupApply();
  // what is handed over as taken out on purpose is what the dialog shows as going, line by line
  out.lowerNew = { ...state(), rows: ['kopia', 'folder', 'kopia_retention'].map((k) => dialogRows().some((t) => t.startsWith(b.changeLabel(`app|immich|${k}`)))) };
  open({ ...p, P: { ...p.P, 'general|preset_new': 'local' }, O: { ...p.O, 'general|preset_new': 'local' } });
  out.renamedPreset = state().level;
  // more changes than the dialog lists: the rest is counted, a line that goes is always among the listed
  const many = plan();
  for (let i = 0; i < 90; i++) { const n = `s${String(i).padStart(2, '0')}`; many.shares.push(sh(n)); many.O[`share|${n}|mode`] = 'snapshot'; many.P[`share|${n}|mode`] = 'snapshot'; }
  open(many); for (let i = 0; i < 90; i++) b.dset(`share|s${String(i).padStart(2, '0')}|mode`, 'kopia');
  S.levels['vm:vm1'] = 1; b.setupDerive(); b.setupApply();
  out.many = { more: dialogRows().filter((t) => t.startsWith('setup.apply_more')), dropped: b.setupDropped ? b.setupDropped() : null, unsaid: unsaid(), others: b.setupShown ? b.setupShown().rows.filter((k) => !/\|s\d\d\|/.test(k)) : null,
    vm: dialogRows().filter((t) => t.startsWith(b.changeLabel('vm|vm1|kopia'))).length };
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
  // a waiting folder of nobody, a new VM in a share that goes already, the backup place with what lies in it
  const wait = plan(); wait.shares.find((s) => s.name === 'domains').waiting = [{ dir: 'vmnew', bytes: 10 }]; open(wait); ['share:Filme', 'share:Musik', 'app:stack:stack'].forEach((k) => b.laterSet(k, true));
  b.waitSet(b.waitingFolders().find((w) => w.dir === 'loose'), 'kopia'); lift('vm:vmnew');
  out.outMore = (b.firstOut() || { rows: [] }).rows.map((r) => [r.name.replace(/ \{.*"name":"([^"]+)".*/, ' $1'), r.bytes]);
  const place = plan(); place.O['share|Place|mode'] = 'snapshot'; place.P['share|Place|mode'] = 'kopia'; open(place);
  const said = () => all(b.firstOutBox(), (n) => n.tag === 'li').map((n) => n.text).filter((t) => t.startsWith('Place'));
  out.outPlace = said(); b.dset('flash|mode', 'off'); out.outPlace.push(...said());
  // … and at a partner: each new one with its size
  const pal = plan(); pal.partners = [{ id: 'aaaaaaaa', name: 'Pal', address: '10.0.0.2' }]; pal.shares.forEach((s) => { s.partner_ok = true; }); [pal.O, pal.P].forEach((x) => { x['partner|aaaaaaaa|name'] = 'Pal'; });
  pal.O['share|docs|partner'] = ['aaaaaaaa']; pal.P['share|docs|partner'] = ['aaaaaaaa']; open(pal);
  b.dset('share|domains|partner', ['aaaaaaaa']); b.dset('share|Musik|partner', ['aaaaaaaa']); b.dset('share|Musik|mode', 'kopia');
  out.partnerSize = b.partnerApplyLines().map(([, how]) => how);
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
  // one rule for everything on a server of many shares: what nobody looked at is counted, never passed over
  const many = plan(); for (let i = 0; i < 70; i++) { many.shares.push(sh(`x${i}`)); many.O[`share|x${i}|mode`] = 'kopia'; many.P[`share|x${i}|mode`] = 'kopia'; }
  open(many); b.dset('kopia|ignore', ['*.bak', '*.iso']);
  const all74 = b.newIgnores(b.setupSaved(), b.setupApplyChanges(b.setupSaved()).view);
  const answer = all74.slice(0, 60).map((x, i) => r(100, 100, 3, 3, i === 0 ? { asleep: ['disk1'] } : i === 1 ? { part: true } : i === 2 ? { unread: ['*.iso'] } : {}));
  out.unseen = [all74.length, b.ignoreLines(all74, answer).map((l) => l.text.replace(/,"list".*/, ''))];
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
