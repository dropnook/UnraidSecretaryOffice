// Mr. Restori's page, the restore matrix's gaps 6–12 (task/restore-gaps), under node: desk.js loaded with a stand-in
// Office (as testTruthRestPages), its helpers run on small states; one JSON line with what each case gave — checked by
// testRestoreGapsPage in tests/run.php.
//
//   node tests/restoregaps.js public/desks/restore/desk.js
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const mk = (tag, cls, text) => ({ tag, cls, text, textContent: text == null ? '' : String(text), children: [], dataset: {}, style: {}, title: '',
  append(...c) { this.children.push(...c); }, appendChild(c) { this.children.push(c); return c; }, setAttribute() {}, addEventListener() {} });
const fmt = { size: (b) => b + ' B', number: (n) => String(n), date: (t) => 'D' + t, relative: (t) => 'R' + t, time: (t) => 'T' + t, duration: (s) => s + 's', cron: (c) => c };
globalThis.document = { createTextNode: (t) => t };
globalThis.CSS = { escape: (s) => s };
globalThis.Office = { scope: () => T, t: T, el: mk, fmt, store: () => null, storeJson: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {},
  has: () => true, errorText: (e) => 'error ' + e.key, api: { get: async () => ({ ok: true, part: null }) }, agent: { running: true }, lang: 'en', fits: () => true,
  desks: new Map(), backupChip: () => null, safeHref: (h) => h,
  place: (k, n) => n, tile: (o) => o, sections: () => ({ el: {}, body: { querySelector: () => null }, active: () => '', places: () => [], mount: () => false, render() {}, clear() {}, pick() {}, note: () => ({ tile: '' }) }) };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const r = OFFICE_DESK_TESTS.restore;
const out = {};
/** every text of an element and its children, in order */
const texts = (e) => (e == null ? [] : typeof e === 'string' ? [e] : [e.textContent, ...(e.children || []).flatMap(texts)].filter((x) => x !== ''));

// ---- #10: a new server with a ticket — the empty Apps and VMs say where their packages come from
const base = { time: 1, place: { base: null, found: false, share: '' }, engine: { found: true }, kopia: {}, apps: [], vms: [], shares_back: [], restores: [], kept: [] };
const ticket = { id: 'a1b2c3d4', name: 'OldNAS', kind: 'ticket', of: 'Tower', expires: 99, looked: 5, units: [{ unit: 'place', snaps: [{ name: 's', creation: 5 }], newest: 5 }] };
r.setState({ ...base, partners: [ticket] });
out.t10 = { apps: r.noPackagesText('apps'), vms: r.noPackagesText('vms'), dbs: r.noPackagesText('dbs'), link: texts(r.noPackages('apps')), bubble: r.bubbleText(), tile: r.tileLine('partner:a1b2c3d4')[0] };
r.setState({ ...base, partners: [] });
out.t10.plain = [r.noPackagesText('apps'), r.noPackagesText('vms'), r.bubbleText()];
r.setState({ ...base, place: { base: '/mnt/user/UnraidSecretaryOffice/backup', found: true }, partners: [ticket] });
out.t10.found = [r.noPackagesText('apps'), r.noPackagesText('vms')];

// ---- #12: the boot pool's own snapshots named on «The flash» — read-only, single pieces by hand, never rolled back
const boot = { dataset: 'flash/boot', count: 3, newest: { name: 'uso-backup-20261025-0300', time: 9 }, oldest: 1, path: '/boot/.zfs/snapshot', asleep: false };
out.t12 = {
  on: texts(r.bootSnapsPart({ mode: 'tar', boot })),
  asleep: texts(r.bootSnapsPart({ mode: 'snapshot', boot: { ...boot, count: null, newest: null, asleep: true } })),
  these: texts(r.bootSnapsPart({ mode: 'snapshot', boot }))[0],
  none: r.bootSnapsPart({ mode: 'tar', boot: { ...boot, count: 0, newest: null } }),
  stick: r.bootSnapsPart({ mode: 'tar', boot: null }),
  old: r.bootSnapsPart({ mode: 'tar' }),
};

// ---- #9 (and #8's second step): what a Kopia restore or a partner pull brought back goes to its place from its journal
const st9 = { ...base, place: { base: '/b', found: true }, partners: [], kopia: { enabled: true, running: true, restore: { dest: '/restore', source: '/mnt/user/k/restore' }, root: '/data' },
  apps: [{ id: 'Nextcloud', name: 'Nextcloud', folders: [{ path: '/mnt/user/appdata/nextcloud', share: 'appdata' }], shares: [{ path: '/mnt/user/nextcloud', share: 'nextcloud', whole: true }], kopia: [{ source: '.apps/Nextcloud', own: true, covers: 'all' }] }],
  vms: [{ id: 'Win', name: 'Win', folders: [{ path: '/mnt/user/domains/Win', share: 'domains' }], kopia: [{ source: '.vms/Win', own: true, covers: 'all' }] }],
  shares_back: [{ name: 'appdata', path: '/mnt/user/appdata' }, { name: 'nextcloud', path: '/mnt/user/nextcloud' }, { name: 'domains', path: '/mnt/user/domains' }, { name: 'photos', path: '/mnt/user/photos' }] };
r.setState(st9);
const jr = (kind, target, o = {}) => ({ id: 'J1', kind, result: 'ok', target, putback: null, ...o });
const pl = (x) => r.placesBack(x).map((u) => [u.path, u.snap]);
out.t9 = {
  share: pl(jr('kopia', { source: 'appdata', snapshot: 'ab' })),
  own: pl(jr('kopia', { source: '.apps/Nextcloud', snapshot: 'ab' })),
  vm: pl(jr('kopia', { source: '.vms/Win', snapshot: 'ab' })),
  path: pl(jr('kopia', { source: 'appdata', snapshot: 'ab', path: 'nextcloud', mode: 'stage', live: '/mnt/user/appdata/nextcloud' })),
  pathCopy: pl(jr('kopia', { source: 'appdata', snapshot: 'ab', path: 'nextcloud', mode: 'copy', live: '/mnt/user/appdata/nextcloud' })),
  partner: pl(jr('partner', { pair: 'p1', unit: 'share:appdata', path: '/mnt/user/appdata', dataset: 'cache/appdata.restored-20261025-120000' })),
  partnerPlace: pl(jr('partner', { pair: 'p1', unit: 'place', path: null })),
  putBack: pl(jr('partner', { pair: 'p1', unit: 'share:appdata', path: '/mnt/user/appdata' }, { putback: { id: 'x', result: 'ok' } })),
  failed: pl(jr('kopia', { source: 'appdata', snapshot: 'ab' }, { result: 'failed' })),
  // 2.0.1 (F32, F16): the agent looked at what lies there — also on a server without settings (no «own» source known)
  held: pl(jr('kopia', { source: '.apps/Nextcloud', snapshot: 'ab' }, { holds: ['/mnt/user/appdata/nextcloud'], lacks: ['/mnt/user/nextcloud'] })),
  lackText: texts(r.placesPart(jr('kopia', { source: '.apps/Nextcloud', snapshot: 'ab' }, { holds: ['/mnt/user/appdata/nextcloud'], lacks: ['/mnt/user/nextcloud'] }))).filter((t) => t.startsWith('j.place_lacks')),
  asleepText: [r.placesPart(jr('kopia', { source: '.apps/Gone', snapshot: 'ab' }, { holds_asleep: true })), r.placesPart(jr('kopia', { source: '.apps/Gone', snapshot: 'ab' }))].map((n) => (n ? texts(n) : null)),
  labels: r.placesBack(jr('kopia', { source: 'appdata', snapshot: 'ab' })).map((u) => u.label),
};
// the app row's «From offsite»: the source's own «Restore…», the guide named as the way by hand
const kb = (k) => { r.setState({ ...st9, kopia: { ...st9.kopia, ...k } }); return texts(r.kopiaBlock([{ source: 'appdata', covers: 'data', last: 5 }])); };
out.t9.block = kb({});
out.t9.blockNoMap = kb({ restore: null });

// ---- #8: «From a partner» in an app's and a VM's row — the unit that holds it pulled whole (said first), then its folders
const snapsOf = (n) => [{ name: 'uso-backup-20261024-0300', creation: 20, referenced: 244850688 }, { name: 'uso-backup-20261023-0300', creation: 10, referenced: 1 }].slice(0, n);
const pnas = { id: 'p1', name: 'PartnerNAS', kind: 'pair', units: [{ unit: 'place', snaps: snapsOf(2) }, { unit: 'share:appdata', snaps: snapsOf(2) }, { unit: 'vm:Win', snaps: snapsOf(1) }] };
const nc = { ...st9.apps[0], at_partner: [{ id: 'p1', name: 'PartnerNAS', unit: 'share:appdata', newest: 20, n: 2 }] };
const win = { ...st9.vms[0], at_partner: [{ id: 'p1', name: 'PartnerNAS', unit: 'vm:Win', newest: 20, n: 1 }] };
const st8 = { ...st9, partners: [pnas], apps: [nc], vms: [win] };
r.setState(st8);
out.t8 = { fresh: texts(r.partnerPart(nc, 'app')), lead: texts(r.fetchLead(nc, nc.at_partner[0])), leadOwn: texts(r.fetchLead(win, win.at_partner[0])),
  chip: r.atPartnerChip(nc.at_partner[0], nc).title, packageOnly: texts(r.partnerPart({ ...nc, at_partner: [] }, 'app')) };
r.setState({ ...st8, partners: [] });
out.t8.none = r.partnerPart({ ...nc, at_partner: [] }, 'app');
r.setState(st8);
const pulled = jr('partner', { pair: 'p1', unit: 'share:appdata', path: '/mnt/user/appdata', dataset: 'cache/appdata.restored-20261025-120000', snap: 'uso-backup-20261024-0300' }, { finished: 30 });
const placePulled = jr('partner', { pair: 'p1', unit: 'place', path: null, snap: 'uso-backup-20261024-0300' }, { id: 'J2', finished: 31 });
r.setState({ ...st8, restores: [placePulled, pulled] });
out.t8.pulled = texts(r.partnerPart(nc, 'app'));
out.t8.owner = r.ownerPlaces(pulled, 'app', 'Nextcloud').map((u) => [u.path, u.snap]);
r.setState({ ...st8, restores: [{ ...pulled, putback: { id: 'x', result: 'ok' } }] });
out.t8.dropped = texts(r.partnerPart(nc, 'app')).filter((t) => t.startsWith('pa.'));
r.setState({ ...st8, restores: [{ ...pulled, swapped_by: 'J9' }] });
out.t8.swapped = texts(r.partnerPart(nc, 'app')).filter((t) => t.startsWith('pa.'));

// 2.0.1 (F19): a pull that has no folder of it — never a click without an answer
const toasts = [];
Office.toast = (t) => toasts.push(t);
r.placesFor(null, 'app', 'Nextcloud');
out.t8.none_said = toasts;

// ---- #6: a pull of a whole share — «Swap it in…» from its entry; swapped: the way to the swap's entry
r.setState(st8);
const sw = (t, o = {}) => r.swapPart(jr('partner', { pair: 'p1', unit: 'share:appdata', path: '/mnt/user/appdata', partner: 'PartnerNAS', ...t }, o));
out.t6 = {
  beside: texts(sw({ dataset: 'cache/appdata.restored-20261025-120000' })),
  ticket: texts(sw({ dataset: 'tank/appdata.restored-20261025-120000', how: 'share_exists' })),
  parent: sw({ dataset: 'tank/UnraidSecretaryOffice-restored/share-appdata' }),
  vm: r.swapPart(jr('partner', { pair: 'p1', unit: 'vm:Win', dataset: 'cache/domains/Win.restored-20261025-120000' })),
  swapped: texts(sw({ dataset: 'cache/appdata.restored-20261025-120000' }, { swapped_by: 'J9' })),
  places: r.placesBack(jr('partner', { pair: 'p1', unit: 'share:appdata', path: '/mnt/user/appdata' }, { swapped_by: 'J9' })),
  putBack: sw({ dataset: 'cache/appdata.restored-20261025-120000' }, { putback: { id: 'x', result: 'ok' } }),
};

// ---- #7: all of libvirt.img from the page — what it replaces said first, only with the VM service off
const buttons = (e) => (e == null || typeof e === 'string' ? [] : [...(e.tag === 'button' ? [[e.textContent, !!e.disabled]] : []), ...(e.children || []).flatMap(buttons)]);
const lvState = (on) => ({ ...st9, vm_service: on, libvirt_img: '/mnt/user/system/libvirt/libvirt.img', server: { libvirt: '/b/server/libvirt.tar.gz', libvirt_time: 40, libvirt_bytes: 9 } });
r.setState(lvState(false));
const offFold = r.vmAllFold('/b/server/libvirt.tar.gz');
out.t7 = { off: texts(offFold), offButtons: buttons(offFold) };
r.setState(lvState(true));
const onFold = r.vmAllFold('/b/server/libvirt.tar.gz');
out.t7.on = texts(onFold);
out.t7.onButtons = buttons(onFold);

// ---- review M4: the «Put back» hint of a libvirt restore whose build failed (nothing swapped) vs one that swapped
out.m4 = [r.putbackHint({ kind: 'libvirt', aside: [] }), r.putbackHint({ kind: 'libvirt', aside: [{ from: 'a', to: 'b' }] }), r.putbackHint({ kind: 'partner_swap', aside: [] })];

// ---- 2.0.1, F35 and F39: a Docker network Unraid would silently miss, and a container without template or compose file
const ct = (name, o = {}) => ({ name, image: 'img/' + name, digest: '', template: '', service: '', now: 'missing', nets: [], ...o });
const again = { folders: [{ from: '/mnt/user/appdata/zz', to: '/data', ro: false, volume: false }], ports: ['8080 → 80/tcp'], vars: ['DB_PASSWORD'], devices: [], networks: ['zz-net'], restart: 'always', privileged: false };
const appOf = (o) => ({ id: 'zz', name: 'zz', path: '/b/apps/zz', folders: [], shares: [], templates: [], compose: null, dumps: [], sqlite: [], nextcloud: [], containers: [ct('zz')], present: false, ...o });
const net = (o = {}) => ({ name: 'zz-net', here: false, unraid: false, subnet: '172.18.0.0/16', fixed: false, apps: ['zz'], containers: ['zz'], command: 'docker network create zz-net', ...o });
const only = (e, re) => texts(e).filter((t) => re.test(t));
const steps = (nets, app) => { r.setState({ ...base, networks: nets }); return only({ children: r.appFirst(app) }, /^\d\. |^net\.|^again\.|^docker /); };
const tplApp = appOf({ templates: [{ file: 'my-zz.xml', now: 'missing' }], containers: [ct('zz', { template: 'my-zz.xml' })] });
out.t201 = {
  net: steps({ known: true, keep: false, list: [net()] }, tplApp),
  here: steps({ known: true, keep: false, list: [net({ here: true })] }, tplApp),
  silent: steps({ known: false, keep: true, list: [net({ here: null })] }, tplApp),
  hand: steps({ known: true, keep: true, list: [] }, appOf({ containers: [ct('zz', { again })] })),
  back: (r.setState({ ...base, networks: { known: true, keep: true, list: [net(), net({ name: 'b', here: true })] } }), only(r.moveNets(true), /^docker |^b$/)),
  lan: steps({ known: true, keep: true, list: [net({ taken: 'lan', fixed: true, command: null })] }, tplApp),
  oldLan: (r.setState({ ...base, networks: { known: true, keep: true, list: [net({ here: true, taken: 'lan', command: null })] } }), only(r.moveNets(false), /./)),
  old: (r.setState({ ...base, networks: { known: true, keep: true, list: [net({ here: true }), net({ name: 'br0', unraid: true, here: true, command: null })] } }), only(r.moveNets(false), /./)),
};

// 2.0.1, F44 and F45: only the partner is left — what was never there, by name, and where it lay last; the first look from here
const set44 = { host: 'Tower', place: 'UnraidSecretaryOffice', kopia: true, targets: [{ id: 'u1', name: 'Blue disk', level: 'usb', mode: 'files' }], vm_partner: [], vm_kopia: [],
  shares: [{ name: 'UnraidSecretaryOffice', mode: 'kopia', partner: true }, { name: 'appdata', mode: 'kopia', partner: true }, { name: 'photos', mode: 'kopia', partner: false }, { name: 'scratch', mode: 'off', partner: false }] };
const tk = (o = {}) => ({ ...ticket, reachable: true, units: [{ unit: 'place', known: true, snaps: [{ name: 's', creation: 5 }] }, { unit: 'share:appdata', known: true, snaps: [{ name: 's', creation: 5 }] }], ...o });
const album = appOf({ id: 'Album', name: 'Album', folders: [{ share: 'appdata', path: '/mnt/user/appdata/album' }], shares: [{ share: 'photos', path: '/mnt/user/photos' }] });
const move = (p) => { const b = mk('div'); r.ticketBlock(b, p); return only(b, /^move\.t_(unknown|not|lay|part)|^move\.s7_part_row|^pt\.look$/); };
r.setState({ ...base, server: { set: set44 }, partners: [tk()], apps: [album] });
out.t44 = { list: r.notAtTicket(), page: move(tk()) };
r.setState({ ...base, server: { set: set44 }, partners: [tk({ looked: null })], apps: [album] });
out.t44.unasked = [r.notAtTicket(), move(tk({ looked: null, units: [] }))];
r.setState({ ...base, partners: [tk()] });
out.t44.early = [r.notAtTicket(), move(tk())];
r.setState({ ...base, server: { set: set44 }, partners: [] });
out.t44.none = r.notAtTicket();
// the review of 2.0.1: a VM and an app sent as units of their own come back into their share (R5) - one rule with step 7's list
const setR5 = { ...set44, kopia: false, targets: [], shares: [...set44.shares.map((x) => ({ ...x, mode: 'snapshot' })), { name: 'domains', mode: 'snapshot', partner: false }, { name: 'photos2', mode: 'snapshot', partner: false }] };
const unit = (u) => ({ unit: u, known: true, snaps: [{ name: 's', creation: 5 }] });
const tkR5 = tk({ units: [unit('place'), unit('share:appdata'), unit('vm:Win'), unit('app:Album2')] });
r.setState({ ...base, shares: [], shares_back: [], server: { set: setR5 }, partners: [tkR5], apps: [appOf({ id: 'Album2', name: 'Album2', folders: [{ share: 'photos2', path: '/mnt/user/photos2/a' }] })], vms: [{ id: 'Win', name: 'Win', folders: [{ share: 'domains', path: '/mnt/user/domains/Win' }] }] });
const r5 = r.notAtTicket(), f5 = r.moveFacts();
out.t44.units = [r5.shares.map((x) => x.name), r5.part.map((x) => [x.name, x.units]), f5.lostShares, f5.partShares.map((x) => [x.name, x.units]), move(tkR5)];
// … after this server's own first backup the settings in the place are its own (R9)
r.setState({ ...base, server: { set: { ...set44, host: 'NewBox' } }, partners: [tk()], apps: [album] });
out.t44.ownset = r.notAtTicket();

// 2.0.1, F37: what an app keeps itself, by the old server's word, while its folder isn't back yet
const ownApp = (exists) => appOf({ folders: [{ path: '/mnt/user/appdata/zz', exists }], own_backups: [{ kind: 'immich', path: '/mnt/user/appdata/zz/backups', files: 14, newest: 5 }] });
r.setState(base);
out.t37 = [texts(r.ownBlock(ownApp(false))).filter((t) => /^own\.(not|files)/.test(t)), texts(r.ownBlock(ownApp(true))).filter((t) => /^own\.(not|files)/.test(t))];

// ---- what the restore tester found (2.0.1)
// 11: an entry the state has nothing of is never ticked, «all» leaves it out, and nothing is waited for that nobody measures
const inputs = (e) => (e == null || typeof e === 'string' ? [] : [...(e.tag === 'input' ? [e] : []), ...(e.children || []).flatMap(inputs)]);
const ents = [{ name: 'Fotos', kind: 'dir', bases: [], live: true, bytes: null, paths: [], none: true }, { name: 'a', kind: 'dir', bases: ['c'], live: true, bytes: null, paths: ['/s/a'] }, { name: 'b', kind: 'dir', bases: ['c'], live: false, bytes: 5, paths: ['/s/b'] }];
const pl11 = { target: { items: ['a', 'b'], snap: 'x' }, options: { share: 'zz', parts: ['c'], entries: ents } };
let sent = null;
const f11 = r.entriesField(ents, pl11, (p) => { sent = p({ snap: 'x' }); }, {}, new Set());
const in11 = inputs(f11);
const was11 = in11.map((i) => [!!i.checked, !!i.disabled]);
in11[0].checked = true;
in11[0].onchange();
const none = new Set();
out.t11 = {
  boxes: was11, all: sent.items, texts: texts(f11).filter((t) => /rd\.item_(measuring|none|unknown)/.test(t)),
  wanted: r.sizesWanted(pl11, { measuring: true, paths: ['/s/a', '/s/b'] }, { '/s/b': { bytes: 5, apparent: 5 } }, none),
  onlyNone: r.sizesWanted({ options: { entries: [ents[0], { ...ents[1], unsized: true }] } }, null, {}, none),
  given: r.sizesWanted(pl11, { measuring: true, paths: ['/s/a'] }, {}, new Set(['/s/a'])),
  givenText: texts(r.entriesField(ents, pl11, () => {}, {}, new Set(['/s/a']))).filter((t) => /rd\.item_(measuring|unknown)/.test(t)),
  lost: r.sizesLost(['/s/a', '/s/b', '/s/c'], { queue: ['/s/a'], running: ['/s/b'] }),
  said: texts(r.previewView({ kind: 'files', steps: [] }, { measuring: true, unknown: ['/s/a'] })).filter((t) => /^rd\.measur/.test(t)),
};
// 4: a newer state at the partner, in the dialog
const n4 = { pair: 'p1', name: 'PartnerNAS', unit: 'app:zz', snap: 's', time: 20, here: 10, sure: true, share: 'appdata' };
r.setState(st8);
out.t4 = [n4, { ...n4, here: null }, { ...n4, unit: 'share:appdata', sure: false }].map((n) => texts(r.newerNote(n, { what: 'zz', target: { owner: 'app', id: 'zz' } }, () => {})).map((t) => t.split(' ')[0]).filter((t) => /^(rd|pa)\./.test(t)));
Office.sectionHead = (t) => mk('div', '', t);
// 15: a handover that has ended — said, no way to fetch from it anywhere, the way to the living pairing
const ended = { ...ticket, name: 'PartnerNAS', units: [], reachable: false, why: 'denied', ended: true, living: 'p1' };
const onTicket = (p) => { const b = mk('div'); r.ticketBlock(b, p); return b; };
r.setState({ ...st8, server: { set: set44 }, partners: [ended, pnas] });
out.t15 = { step: only(onTicket(ended), /^(pt|move)\./), buttons: buttons(onTicket(ended)), section: only(r.partnerSection(ended), /^pt\.(ended|as_of|beside|bring)/), tile: r.tileLine('partner:' + ended.id)[0],
  alone: only(r.partnerSection({ ...ended, living: null }), /^pt\.ended/), not: r.notAtTicket(), first: r.noPackagesText('apps'), silent: only(onTicket({ ...ticket, reachable: false, why: 'unreachable' }), /^(pt\.(ended|as_of)|move\.t_pull$)/) };
// 8: a share that server keeps by a pairing is never «not at» it on the same row
r.setState({ ...base, server: { set: set44 }, partners: [tk()], apps: [album] });
const not8 = r.notAtTicket().shares.map((x) => x.name);
r.setState({ ...base, server: { set: set44 }, partners: [tk(), { id: 'p1', name: 'OldNAS', kind: 'pair', units: [unit('share:photos')] }], apps: [album] });
out.t8b = [not8, r.notAtTicket().shares.map((x) => x.name)];

console.log(JSON.stringify(out));
