/*
 * Kopia's own keys on Mr. Backupsy's page under node (2.1.2): what the draft sends where (keysGo()), in which words (keysLines(), keysChip()), what
 * «Make it a dataset of its own…» takes (keysTarget()).
 *
 *   node tests/kopiakeys.js public/desks/backup/desk.js tests/ui/states/post/backup.setup_get.json   → one JSON line; tests/kopia-keys-tests.php looks at it
 */
'use strict';
const fs = require('fs');

globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, t) => ({ tag, className: cls || '', textContent: t == null ? '' : String(t), children: [], dataset: {}, style: {}, appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {}, addEventListener() {} });
const desks = new Map([['cleanup', { hired: true }]]);
globalThis.Office = { scope: () => T, t: T, el, fmt: { size: (b) => `${b} B`, relative: (t) => `R${t}`, date: (t) => `D${t}` }, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => {},
  has: () => true, strings: {}, store: () => null, storeJson: () => null, agent: { running: true }, config: { host: 'me' }, desks, place: (k, n) => n, keepInPlace: () => {}, sections: () => ({ places: () => [] }), dialog: () => {}, namesSome: (l) => l.join(', ') };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const S = b.setup;
const ID = '2ec7accd';
const plan = JSON.parse(fs.readFileSync(process.argv[3], 'utf8')).plan;
const at = (path, kind = 'now', own = false) => ({ path, share: path.split('/')[0], rel: path.split('/').slice(1).join('/'), kind, own });
const k = { container: 'Kopia', share: 'appdata', rel: 'kopia', path: 'appdata/kopia', env: [], own: false, stored: null, folders: [at('appdata/kopia')], partners: [], usb: null, stays: [], past: [], known: [], looked: ['appdata'], env_sure: true, time: 7 };
const draft = (keys, ids = [ID], change = () => {}) => {
  b.setState({ kopia_keys: keys });
  S.plan = JSON.parse(JSON.stringify(plan));
  S.plan.shares.find((x) => x.name === 'appdata').partner_ok = true;
  change(S.plan);
  b.setupDraftFromPlan();
  S.plan.shares.forEach((sh) => b.dset(`share|${sh.name}|partner`, []));
  b.dset('share|appdata|mode', 'snapshot');
  b.dset('share|appdata|partner', ids);
  return b.keysGo(S.plan);
};
const said = (...a) => b.keysLines(draft(...a)).map((t) => t.split(' ')[0]);
const own = { ...k, own: true, folders: [at('appdata/kopia', 'now', true)] };
const out = { none: said(k, []), draft: said(k), own: said(own), second: said({ ...k, folders: [...k.folders, at('appdata/kopia-old', 'old')] }), old: said(undefined),
  stored: said({ ...own, folders: [...own.folders, at('appdata/x', 'stored')] }),
  usb: said({ ...k, env: ['KOPIA_PASSWORD'], usb: { names: ['Stick'], ids: ['ab12cd34'], folders: [at('appdata/kopia')], env: true, sure: true } }, []) };
// the same folder to a partner and onto a USB disk: one text; two different ones: two
const stick = (path) => ({ names: ['Stick'], ids: ['ab12cd34'], folders: [at(path)], env: false, sure: true });
const words = (line) => (line.match(/(?:^| )keys\.[a-z_]+/g) || []).map((x) => x.trim());
const older = { ...own, folders: [at('appdata/kopia-old', 'old')] };
const merged = b.keysLines(draft({ ...older, usb: stick('appdata/kopia-old') }));
out.both_old = merged.map((t) => t.split(' ')[0]);
out.both_to = JSON.parse(merged[0].slice(merged[0].indexOf('{'))).names;
out.apart = said({ ...older, usb: stick('appdata/kopia-two') });
desks.get('cleanup').hired = false;
out.alone = said({ ...own, folders: [...own.folders, at('appdata/x', 'stored')] });
S.plan = null;
b.setState({ kopia_keys: { ...k, partners: [{ id: ID, name: 'Tower', ways: [{ key: 'folder|appdata/kopia', what: 'folder', path: 'appdata/kopia', share: 'appdata', kind: 'now', got: true }], folder: true, env: false, sure: true }] } });
out.now = b.keysLines(b.keysGo())[0];
out.row = b.keysLines(b.keysGo(), true)[0];
const chip = (...a) => { const c = b.keysChip(draft(...a)); hints.push(c.title || ''); return c.textContent; };
const hints = [];
out.chips = [chip(k), chip(own), chip({ ...own, looked: [] }), chip({ ...own, env_sure: false }), chip({ ...own, looked: ['Filme'] })];
// the overview: each way by itself until «I know, thanks» - and a USB disk speaks up there too
const ways = [{ key: 'folder|appdata/kopia', what: 'folder', path: 'appdata/kopia', share: 'appdata', kind: 'now', got: true }, { key: 'env', what: 'env', got: true }];
const over = (known, keys) => {
  b.setState({ settings_found: true, settings: {}, mounted: [], kopia_keys: { ...k, env: ['KOPIA_PASSWORD'], known, ...keys } });
  return b.notices().map((n) => n.textContent + n.children.filter((c) => typeof c === 'string').join('')).flatMap(words).filter((x) => /^keys\.(goes|env|usb)/.test(x));
};
const toPartner = { partners: [{ id: ID, name: 'Tower', ways, folder: true, env: true, sure: true }] };
out.over = [over([], toPartner), over([`${ID}|goes|appdata/kopia`], toPartner), over([`${ID}|goes|appdata/kopia`, `${ID}|goes|env:KOPIA_PASSWORD`], toPartner),
  over([], { usb: stick('appdata/kopia') }), over(['ab12cd34|goes|appdata/kopia'], { usb: stick('appdata/kopia') })];
out.hints = hints;
// Kopia in a stack: its containers, and the stack's name
const binds = [{ share: 'appdata', path: 'kopia', rw: true }];
const pod = (name, project) => ({ name, image: 'x', why: 'previous', running: true, project, volumes: [], offers: [], binds });
const only = (p, list) => { p.containers = [...p.containers.filter((c) => !(c.binds || []).some((x) => x.share === 'appdata' && String(x.path || '').split('/')[0] === 'kopia') && c.name !== 'Kopia'), ...list]; };
draft(k, [ID], (p) => only(p, [pod('Kopia', 'backup'), pod('kopia-db', 'backup')]));
out.stack = b.keysTarget(S.plan);
out.both = b.keysLines(draft({ ...k, usb: stick('appdata/kopia') }, [ID], (p) => only(p, [pod('Kopia', '')]))).flatMap(words);
draft(k, [ID], (p) => only(p, [pod('Kopia', '')]));
out.alone_ct = (({ name, stack, members }) => [name, stack, members])(b.keysTarget(S.plan) || {});
// «Back into a plain folder…» in Kopia's own row
const backTo = (keys, children, list = [pod('Kopia', '')]) => {
  draft(keys, [ID], (p) => { only(p, list); p.shares.find((x) => x.name === 'appdata').children = children; });
  const t = b.keysTarget(S.plan, true);
  return t && [t.kind, t.name, t.share, t.dir, t.members];
};
out.way_back = [backTo(own, ['cache/appdata/kopia']), backTo(k, []), backTo({ ...own, rel: 'kopia/config' }, ['cache/appdata/kopia/config']), backTo(own, ['cache/appdata/kopia'], [pod('Kopia', ''), pod('web', '')]), b.keysTarget(S.plan)];
// the setup's «without …»
const kids = (p) => { const sh = p.shares.find((x) => x.name === 'appdata'); sh.children = ['cache/appdata/kopia', 'cache/appdata/web']; delete sh.partner_left; };
const left = () => b.unitLeft('share:appdata', [ID], S.plan).map((c) => c.folder).sort();
draft(own, [ID], kids); out.left = left();
const labelled = () => (b.leftChip('share:appdata') || {}).textContent;
out.chip_left = labelled();
draft({ ...own, stays: ['appdata/kopia'] }, [ID], kids); out.left_stays = left(); out.chip_stays = labelled();
// onto a USB disk of plain files, as the draft stands
const disk = { ...k, disks: [{ id: 'ab12cd34', name: 'Stick' }], folders: [at('appdata/kopia-old/conf', 'now')] };
const onto = (change, keys = disk, ids = [ID]) => { draft(keys, ids); Object.keys(S.draft).filter((x) => /^(app|vm)\|.*\|kopia$/.test(x)).forEach((x) => b.dset(x, 'no')); b.dset('share|appdata|kopia_ignore', []); b.dset('kopia|ignore', []); b.dset('share|appdata|kopia_known', ['*']); change(); return b.keysLines(b.keysGo(S.plan)).map((t) => t.split(' ')[0]); };
const off = () => b.dset('share|appdata|mode', 'kopia');
out.disk = [onto(() => {}, disk, []), onto(off), onto(() => { off(); b.dset('share|appdata|kopia_ignore', ['/kopia-old/']); }), onto(() => { off(); b.dset('kopia|ignore', ['kopia*']); }), onto(() => { off(); b.dset('share|appdata|kopia_known', ['/web/']); }),
  onto(() => { b.dset('app|kopia-b|kopia', 'yes'); b.dset('app|kopia-b|folder', ['appdata/kopia-old']); }), onto(() => {}, { ...disk, env: ['KOPIA_PASSWORD'] })];
// his cache beside the keys
const cache = (keys, path) => { draft(keys, [ID], (p) => only(p, [pod('Kopia', '')])); return b.kopiaCacheText({ path, bytes: 5, container: 'Kopia', target: '/app/cache' }, 'Tower').split(' ')[0]; };
const gets = { partners: [{ id: ID, name: 'Tower', ways: [{ what: 'folder', path: 'appdata/kopia' }], sure: true }] };
out.cache = [cache({ ...k, ...gets }, 'appdata/kopia/cache'), cache({ ...k, ...gets }, 'appdata/kopia-cache'), cache(k, 'appdata/kopia/cache')];
// the two dialogs: what «a dataset of its own» takes away, and that the way back sends the keys along again
let box = null;
Office.dialog = (d) => { box = d.body; return { querySelector: () => null, querySelectorAll: () => [] }; };
Office.api = { post: async () => ({ ok: true, target: { path: '/mnt/cache/appdata/kopia', dataset: 'cache/appdata/kopia' }, blockers: [], last: null, stops: {} }) };
const lines = (n) => [n.textContent, ...(n.children || []).flatMap((c) => (typeof c === 'string' ? [c] : lines(c)))].filter(Boolean);
const dialog = async (fn) => { box = null; await fn({ kind: 'app', name: 'Kopia', share: 'appdata', dir: 'kopia', members: ['Kopia'] }).catch(() => {}); return box ? lines(box).filter((t) => /^(dsw\.(no_swap|keys)|dfw\.keys)/.test(t)) : null; };
(async () => {
  const hired = desks.get('cleanup').hired;
  desks.get('cleanup').hired = true;
  draft(k);
  out.make = await dialog(b.setupMakeDataset);
  desks.get('cleanup').hired = false;
  out.make_alone = await dialog(b.setupMakeDataset);
  desks.get('cleanup').hired = true;
  draft(k, []);
  out.make_stays = await dialog(b.setupMakeDataset);
  draft({ ...k, folders: [at('appdata/kopia-old', 'old')] });
  out.make_other = await dialog(b.setupMakeDataset);
  desks.get('cleanup').hired = hired;
  draft(own);
  out.back = await dialog(b.setupMakeFolder);
  draft(own, []);
  out.back_later = await dialog(b.setupMakeFolder);
  draft({ ...own, folders: [] });
  out.back_other = await dialog(b.setupMakeFolder);
  console.log(JSON.stringify(out));
})();
