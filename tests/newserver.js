// «Onto a new server» (Mr. Restori's page) and the commands out of Kopia, under node: the real desk.js with the real
// words and core.js's Office.kopiaBack, a stand-in page around them; one JSON line — checked by testNewServerPage in
// tests/run.php.
//
//   node tests/newserver.js <public folder> <cases.json> [lang]
//   cases.json: {states: {<name>: <his state>}, commands: [<what Office.kopiaBack.command() gets>],
//     sheets: [<what the Consultant's recovery sheet knows>]} — the Consultant's Kopia guide and sheets come out of his desk.js
//     papers: [<any shell text>] — each as Office.paperCommand() puts it on paper. Of every page and sheet: `paper`, its
//     commands (data-cmd) as [where, the command, on paper], and `plain`, its <pre> that are none
const fs = require('fs');
const [pub, casesFile, lang = 'en'] = process.argv.slice(2);
const json = (f) => JSON.parse(fs.readFileSync(f, 'utf8'));
const core = fs.readFileSync(`${pub}/assets/core.js`, 'utf8');
const strings = json(`${pub}/lang/${lang}.json`);
for (const d of ['restore', 'advisor']) Object.entries(json(`${pub}/desks/${d}/lang/${lang}.json`)).forEach(([k, v]) => { strings[`${d}.${k}`] = v; });
const missing = new Set();
const t = (key, params) => {
  let s = strings[key];
  if (s === undefined) { missing.add(key); return key; }
  if (typeof s === 'object') s = (params && params.n === 1 ? s.one : s.other) || s.other;
  return s.replace(/[⟦⟧]/g, '').replace(/\{(\w+)\}/g, (m, k) => (params && params[k] !== undefined && params[k] !== null ? String(params[k]) : m));
};
const mk = (tag, cls, text) => ({ tag, cls, text, textContent: text == null ? '' : String(text), children: [], dataset: {}, style: {}, title: '', open: false,
  append(...c) { this.children.push(...c); }, appendChild(c) { this.children.push(c); return c; }, insertBefore(c) { this.children.unshift(c); return c; }, setAttribute() {}, addEventListener() {},
  querySelector(q) { const c = q.startsWith('.') && below(this, q.slice(1)); return c || mk('x'); } });
const below = (e, cls) => { for (const c of e.children || []) { if (!c || !c.tag) continue; const hit = ` ${c.cls || ''} `.includes(` ${cls} `) ? c : below(c, cls); if (hit) return hit; } return null; };
const el = mk;
globalThis.OFFICE_DESK_TESTS = {};
globalThis.document = { createTextNode: (x) => x };
globalThis.CSS = { escape: (s) => s };
globalThis.Office = { scope: (d) => (k, p) => t(`${d}.${k}`, p), t, el, strings, locale: lang, lang, store: () => null, storeJson: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {},
  has: (k) => strings[k] !== undefined, errorText: (e) => 'error ' + e.key, api: { get: async () => ({ ok: true, part: null }) }, agent: { running: true }, fits: () => true, copy: () => {},
  desks: new Map([['advisor', { hired: true }]]), backupChip: () => null, safeHref: (h) => h, place: (k, n) => n, guideLine: () => null, tile: (o) => o,
  sectionHead: (title, sub, ...x) => { const h = mk('div', 'section-head'); h.append(mk('h2', '', title), mk('div', '', sub), ...x.filter((e) => e && e.tag)); return h; },
  fmt: { size: (b) => b + ' B', number: String, date: (x) => 'D' + x, relative: (x) => 'R' + x, time: (x) => 'T' + x, duration: (x) => x + 's', cron: (c) => c },
  sections: () => ({ el: {}, body: { querySelector: () => null, querySelectorAll: () => [] }, active: () => '', places: () => [], mount: () => false, render() {}, clear() {}, pick() {}, note: () => ({ tile: '' }) }) };
const from = core.indexOf('const kbQuote = ');
const to = core.indexOf('// on paper every fold of a guide is open');
if (from < 0 || to < from) { console.log(JSON.stringify({ error: 'core.js: the block out of Kopia not found' })); process.exit(0); }
// eslint-disable-next-line no-new-func
new Function('Office', 't', 'el', core.slice(from, to))(Office, t, el);
(0, eval)(fs.readFileSync(`${pub}/desks/restore/desk.js`, 'utf8'));
const r = OFFICE_DESK_TESTS.restore;
let dialog = null;
Object.assign(Office, { config: { host: 'NewBox' }, namesSome: (l) => l.join(', '), filterBar: () => ({ el: mk('div'), options() {}, done() {}, read: () => ({ pick: '', words: '' }) }), dialog: (x) => { dialog = x; return { close() {} }; }, dialogOpen: () => dialog, toast: () => {}, loadState: async () => {}, withGreeting: (d, x) => x });
/** the lines of an element in reading order, a command marked with «$ », what is folded with «> » */
const lines = (e, fold = '') => (e == null ? [] : typeof e === 'string' ? [fold + e]
  : [...(e.textContent !== '' && e.tag !== 'button' ? [fold + (e.tag === 'pre' ? '$ ' : e.tag === 'li' ? '- ' : '') + e.textContent] : e.tag === 'button' ? [`${fold}[${e.textContent}]`] : []),
    ...(e.children || []).flatMap((c) => lines(c, fold || (e.tag === 'details' ? '> ' : '')))]);
/** the elements marked as a command, and the <pre> that aren't */
const paper = [], plain = [];
const mark = (where, e) => {
  if (!e || !e.tag) return e;
  if (e.dataset.cmd) paper.push([where, e.textContent, Office.paperCommand(e.textContent)]);
  else if (e.tag === 'pre') plain.push([where, e.textContent]);
  (e.children || []).forEach((c) => mark(where, c));
  return e;
};
let made = 0;
Office.paperCommands = () => { made++; };                     // (a sheet puts its own on paper; here its words stay as they are)
const cases = json(casesFile);
(async () => {
const out = { states: {}, commands: (cases.commands || []).map((c) => Office.kopiaBack.command(c)), papers: (cases.papers || []).map((x) => Office.paperCommand(x)) };
for (const [name, st] of Object.entries(cases.states || {})) {
  r.setState(st);
  r.setLooking(!!st.looking);
  const x = (out.states[name] = {});
  x.facts = r.moveFacts();
  x.old = r.oldServers ? r.oldServers().map(r.oldLeft) : null;
  x.noApp = r.noAppParts ? { open: r.noAppParts().flatMap((e) => lines(e)), each: (st.restores || []).map((j) => lines(r.noAppPart(j))) } : null;
  x.move = lines(mark('move', r.moveSection()));
  x.bubble = r.bubbleText();
  x.notices = r.notices().flatMap((n) => lines(n));
  x.empty = ['apps', 'vms', 'dbs'].map((k) => r.noPackagesText(k));
  x.tiles = { kopia: r.tileLine('kopia')[0], flash: r.tileLine('flash')[0] };
  x.kopia = lines(mark('kopia', r.kopiaSection()));
  x.apps = Object.fromEntries((st.apps || []).map((a) => [a.name, lines(mark(`app ${a.name}`, r.appDetail(a)))]));
  x.vms = Object.fromEntries((st.vms || []).map((v) => [v.name, lines(mark(`vm ${v.name}`, r.vmDetail(v)))]));
  x.metas = Object.fromEntries([...(st.apps || []).map((a) => [a.name, lines(r.appMeta(a))]), ...(st.vms || []).map((v) => [v.name, lines(r.vmMeta(v))])]);
  x.usb = { tile: r.tileLine('usb'), section: r.targetsSection ? lines(r.targetsSection()) : [] };
  if (st.ask && r.filesStatesDialog) {                       // «States…» of a USB disk: {target, answer}
    Office.api.post = async () => st.ask.answer;
    await r.filesStatesDialog(st.ask.target);
    x.dialog = lines(dialog && dialog.body);
  }
  if (st.plan) x.plan = { view: lines(r.previewView(st.plan)) };
  if (st.partner_rows) x.partners = st.partners.map((p) => [r.tileLine('partner:' + p.id)[0], lines(r.partnerSection(p))]);
  x.shares = Object.fromEntries((st.shares_back || []).map((s) => [s.name, lines(mark(`share ${s.name}`, r.shareDetail(s)))]));
}
if (cases.sheets) {
  const script = fs.readFileSync(`${pub}/desks/advisor/desk.js`, 'utf8');
  (0, eval)(script);
  const a = OFFICE_DESK_TESTS.advisor;
  a.setState({ externals: {} });
  out.lost = lines(mark('lost', a.lostGuide()));
  out.howto = lines(mark('howto', a.howto('kopia', { there: false, optional: true })));
  out.sheets = cases.sheets.map((f) => {
    const doc = { head: mk('head'), body: mk('body'), documentElement: mk('html'), createElement: (tag) => mk(tag), open() {}, write() {}, close() {} };
    a.sheetInto({ document: doc, print() {} }, { access_key: 'AK', secret_key: 'SK', password: 'PW' }, f);
    return lines(mark('sheet', doc.body));
  });
  out.made = made;
}
out.missing = [...missing];
Object.assign(out, { paper, plain });
console.log(JSON.stringify(out));
})();
