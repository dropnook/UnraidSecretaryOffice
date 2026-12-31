// The line to the public backup guide (core.js Office.guideLine()) and how the office's search finds it, under node: core.js and
// every desk.js on a stand-in page, per language. Called by tests/guide-tests.php; prints one JSON.
//   node guideline.js <core.js> <desks folder> <input.json: {config, strings: {lang: {key: text}}, words, queries: {lang: [..]}}>
'use strict';
const fs = require('fs');
const [core, desksDir, input] = process.argv.slice(2);
const { config: CONFIG, strings, words, queries } = JSON.parse(fs.readFileSync(input, 'utf8'));
const mk = (tag = '') => ({ tag, style: {}, dataset: {}, attrs: {}, hidden: true, textContent: '', className: '', offsetHeight: 0, children: [],
  classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
  appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, remove() {}, prepend() {},
  setAttribute(k, v) { this.attrs[k] = String(v); }, removeAttribute() {}, getAttribute: () => null, hasAttribute: () => false, addEventListener() {},
  querySelector: () => null, querySelectorAll: () => [], contains: () => false, closest: () => null, matches: () => false,
  getBoundingClientRect: () => ({ top: 0, bottom: 40, left: 0, right: 1000 }), focus() {}, select() {} });
globalThis.window = globalThis;
globalThis.Node = function Node() {};
globalThis.innerHeight = 800; globalThis.innerWidth = 1200; globalThis.scrollY = 0; globalThis.scrollBy = () => {}; globalThis.scrollTo = () => {};
globalThis.localStorage = { getItem: () => null, setItem() {}, removeItem() {} };
Object.defineProperty(globalThis, 'navigator', { value: { languages: ['de'], platform: 'Linux' }, configurable: true });          // node has one of its own, read-only
globalThis.history = { replaceState() {} };
globalThis.location = { hash: '', reload() {}, href: 'https://tower.test/SecretaryOffice', origin: 'https://tower.test' };
globalThis.document = { getElementById: (id) => (id === 'sso-config' ? { textContent: JSON.stringify(CONFIG) } : mk()), baseURI: 'https://tower.test/',
  querySelector: () => mk(), querySelectorAll: () => [], createElement: (t) => mk(t), createElementNS: (n, t) => mk(t), createTextNode: (t) => ({ textContent: t, children: [] }),
  addEventListener() {}, removeEventListener() {}, documentElement: { scrollHeight: 0 }, activeElement: null, hidden: false, body: mk() };
globalThis.OFFICE_DESK_TESTS = {};
const asked = [];
globalThis.fetch = async (url) => {
  asked.push(String(url));
  const a = /a=places/.test(url) && !/part=text/.test(url) ? { ok: true, langs: Object.keys(strings), words } : { ok: false };
  return { redirected: false, url, ok: true, status: 200, json: async () => a, text: async () => JSON.stringify(a) };
};
(0, eval)(fs.readFileSync(core, 'utf8'));
const O = globalThis.Office;
for (const d of CONFIG.desks) (0, eval)(fs.readFileSync(`${desksDir}/${d.id}/desk.js`, 'utf8'));
const text = (n) => (n.textContent || '') + (n.children || []).map(text).join('');
const line = (n) => {
  if (!n) return null;
  const a = n.children.find((c) => c.tag === 'a') || mk();
  return { tag: n.tag, text: text(n), kids: n.children.length, href: a.href, target: a.target, rel: a.rel, link: a.textContent, arrow: a.children.map((c) => [c.textContent, c.attrs['aria-hidden']]) };
};
const out = { lines: {}, found: {}, asked };
(async () => {
  O.search.open();
  O.search.close();
  await O.search.words();
  await new Promise((r) => setTimeout(r, 20));
  for (const [lang, s] of Object.entries(strings)) {
    O.lang = lang;
    O.strings = s;
    out.lines[lang] = [line(O.guideLine('Why?')), line(O.guideLine('Why?', 'k7'))];
    out.found[lang] = {};
    for (const q of queries[lang]) out.found[lang][q] = O.search.find(q).map((r) => [`${r.desk}:${r.key}`, r.route, r.anchor]);
  }
  process.stdout.write(JSON.stringify(out) + '\n', () => process.exit(0));
})().catch((e) => { process.stdout.write(JSON.stringify({ error: String(e && e.stack || e) }) + '\n', () => process.exit(1)); });
