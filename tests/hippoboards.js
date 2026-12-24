// Dr. Hippocrash's page takes the office's boards apart into «leave alone», «next step» and «why» (public/desks/hippocrash/desk.js sentences()):
//   node tests/hippoboards.js <public folder> <boards: JSON file [{name, parts: [[key, letters], …]}, …]>
// One JSON line {pass, fail}: in every language nothing of a text is lost or doubled, what forbids stands under «leave alone», and a name with a full stop
// in it is never cut.
'use strict';
const fs = require('fs');
const [, , pub, file] = process.argv;
const src = fs.readFileSync(`${pub}/desks/hippocrash/desk.js`, 'utf8');
const body = (/\nfunction sentences\(c\) \{[\s\S]*?\n\}\n/.exec(src) || [''])[0];
const boards = JSON.parse(fs.readFileSync(file, 'utf8'));
const out = { pass: 0, fail: [] };
const same = (what, got, want) => { if (JSON.stringify(got) === JSON.stringify(want)) out.pass++; else out.fail.push([what, got, want]); };
same('the function is there', body.length > 200, true);
const v = { name: 'Gerät (Nr. 2. Reihe)', pool: 'tank. a', was: 'XFS', old: 'S. 1', fs: 'ZFS' };
for (const lang of ['en', 'de', 'it', 'fr', 'es']) {
  const strings = { ...JSON.parse(fs.readFileSync(`${pub}/lang/${lang}.json`, 'utf8')) };
  Object.entries(JSON.parse(fs.readFileSync(`${pub}/desks/hippocrash/lang/${lang}.json`, 'utf8'))).forEach(([k, s]) => { strings[`hippocrash.${k}`] = s; });
  const Office = { has: (k) => strings[k] !== undefined, t: (k, p) => String(strings[k]).replace(/\{(\w+)\}/g, (m, x) => (p && p[x] !== undefined ? String(p[x]) : m)) };
  const sentences = new Function('Office', 'ID', 'params', `${body}\nreturn sentences;`)(Office, 'hippocrash', () => v);
  const words = (s) => s.split(/\s+/).filter(Boolean).sort();
  for (const b of boards) {
    const s = sentences({ board: { parts: b.parts } });
    const whole = b.parts.map(([k]) => Office.t(k.startsWith('@') ? `hippocrash.board.${k.slice(1)}` : `disk.stop.${k}`, v)).join(' ');
    same(`${lang} ${b.name}: nothing lost, nothing twice`, words([...s.n, ...s.s, ...s.w].join(' ')), words(whole));
    same(`${lang} ${b.name}: as many of each as its letters say`, [s.n.length > 0, s.s.length > 0, s.w.length > 0], ['n', 's', 'w'].map((l) => b.parts.some(([, x]) => x.includes(l))));
    same(`${lang} ${b.name}: no name cut`, [...s.n, ...s.s, ...s.w].some((x) => /\u0001|\u0002|\(Nr\.$|^2\. Reihe/.test(x)), false);
  }
  const odd = sentences({ board: { parts: [['bare', 'nss'], ['none', 'n'], ['gone', 'n']] } });
  same(`${lang}: another number of sentences than letters: shown whole, a text that isn't there left out`, [odd.n.length, odd.s.length], [2, 0]);
}
console.log(JSON.stringify(out));
