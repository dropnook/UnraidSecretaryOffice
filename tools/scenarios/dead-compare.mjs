#!/usr/bin/env node
// The verdict of the release test «server dead» (README.md, «Server dead»): what the old office claimed to be offsite against
// what the new office offers or names as missing - unit by unit, by name, never by count. And, when the claim says what is to be
// expected (expect.json): is it back, does it run, and is nothing offsite that the user left out?
//
//   node dead-compare.mjs --claim <folder> --offer <folder> --want app:<name>,vm:<name> [--leg s3|usb-kopia|usb-files] [--minutes <n>]
//                         [--unnamed red|count] [--lost red|note]
//
// claim: results.json, settings.ini, restore.json, sources.json of the old server (dead-old.sh). offer: restore.json,
// place.txt (what the fetched backup place holds), hand.tsv of the new one (dead-new.sh) and page-<name>.json - its pages drawn from its own
// state files with the page of the tree under test (page.mjs --json) -, texts.json: that tree's own words {restore, office, backup}, by which
// the pages are read. A text this test knows and the tree doesn't = no verdict: the test is older than the page. What a person can read on
// the pages counts, not the JSON.
// The legs with a USB disk: the claim is target.json (what the run says it brought to the disk) instead of results.json; what is in the repository
// is asked of the disk on the new server (offer/sources.json, or disk-units.json for plain files). Beside it the disk itself: its list before and
// after (disk-before.tsv, disk-after.tsv) must be the same, and whenever somebody looked it was mounted read-only.
// Two faults can look the same on the page, an empty list, so each red names its reason: the package is missing in the copy of
// the place (the old server left it out), or the place lies there and the office does not see it. Both can be true at once.
//
// The columns. back: its data, its template or compose files and its rows are what they were, from its folder and (databases) from
// an empty database and the dump alone. runs: its containers run, its page answers with the right word. «-»: not asked.
// Offered, but not back or not running = RED. A thing nobody looked at, or a search that doesn't find what is there for sure, is no
// verdict - never green.
// Prints the report; exit 0 passed, 1 red, 2 no verdict (a file is missing or not what it should be).
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';

// A step by hand that no text of ours names is RED (until 1.99.x it was only counted)
const UNNAMED_HAND_STEP_IS_RED = true;
// Offered, and «Onto a new server» says at the same time that it has no copy outside: RED (until 1.99.2 only a note).
const OFFERED_AND_LOST_IS_RED = true;

const opt = {};
for (let i = 2; i < process.argv.length; i += 2) opt[process.argv[i].replace(/^--/, '')] = process.argv[i + 1];
const noVerdict = (m) => { console.log(`NO VERDICT: ${m}`); process.exit(2); };
if (!opt.claim || !opt.offer || !opt.want) noVerdict('--claim, --offer and --want are needed');
const text = (dir, f) => { try { return fs.readFileSync(path.join(dir, f), 'utf8'); } catch { return noVerdict(`${f} is missing`); } };
const json = (dir, f) => { const t = text(dir, f); try { return JSON.parse(t); } catch { return noVerdict(`${f} is no JSON`); } };
const leg = opt.leg || 's3'; const usb = leg !== 's3';
if (!['s3', 'usb-kopia', 'usb-files'].includes(leg)) noVerdict(`no leg ${leg}`);

// the words of the tree under test: the pages are read by them, never by a sentence written down here
const texts = json(opt.offer, 'texts.json');
const flat = (t) => t.replace(/[⟦⟧]/g, '').replace(/\s+/g, ' ').trim();
const words = (key) => { const v = texts.restore?.[key] ?? texts.office?.[key]; return v === undefined ? null : (typeof v === 'string' ? [v] : Object.values(v)).map(flat); };
const word = (key) => words(key)?.[0] ?? noVerdict(`the tree has no text ${key}: this test is older than its page`);
const rx = (t, whole = true) => { const b = t.split(/\{\w+\}/).map((s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('(.+?)'); return new RegExp(whole ? `^${b}$` : b); };

// the old server ------------------------------------------------------------------------------------------------------
const results = json(opt.claim, 'results.json');
const oldState = json(opt.claim, 'restore.json');
const sources = leg === 'usb-files' ? [] : json(usb ? opt.offer : opt.claim, 'sources.json');
const ini = {};
let sec = null;
for (const l of text(opt.claim, 'settings.ini').split(/\r?\n/)) {
  let m;
  if ((m = l.match(/^\[([a-z]+)(?: "(.*)")?\]$/))) { sec = m[2] === undefined ? m[1] : `${m[1]}:${m[2]}`; ini[sec] ??= {}; }
  else if (sec && (m = l.match(/^([a-z_]+) = ?(.*)$/))) (ini[sec][m[1]] ??= []).push(m[2]);
}
const target = usb ? json(opt.claim, 'target.json') : null;
if (usb && (target.mode !== leg.slice(4) || !Array.isArray(target.done))) noVerdict('the claim is not one of this leg');
if ((!usb && (!results.kopia || typeof results.kopia !== 'object')) || !Array.isArray(oldState.apps) || !Array.isArray(oldState.vms) || !Array.isArray(sources)) noVerdict('the claim has another shape than known');
const expect = fs.existsSync(path.join(opt.claim, 'expect.json')) ? json(opt.claim, 'expect.json') : null;
if (expect && (!expect.units || !Array.isArray(expect.beacons) || !Array.isArray(expect.away))) noVerdict('expect.json has another shape than known');
const viaShare = (unit) => expect?.units[unit]?.via === 'share';
const unitOf = (k) => (/^(app|vm|share):/.test(k) ? k : k === 'flash' ? 'flash' : `share:${k}`);
/** unit → which of the old office's own voices say «offsite» */
const claim = new Map();
const say = (unit, voice) => { if (!claim.has(unit)) claim.set(unit, new Set()); claim.get(unit).add(voice); };
if (!usb) { for (const [k, r] of Object.entries(results.kopia)) if (r && r.result === 'ok' && r.good > 0) say(unitOf(k), 'run'); } else for (const d of target.done) if (d.ok === true) say(unitOf(d.name), 'run');
for (const [s, k] of Object.entries(ini)) {
  if (/^(app|vm):/.test(s) && (k.kopia || []).includes('yes')) say(s, 'settings');
  if (s.startsWith('share:') && (k.mode || []).includes('kopia')) say(s, 'settings');
}
for (const [kind, list] of [['app', oldState.apps], ['vm', oldState.vms]]) for (const x of list) if ((x.kopia || []).some((s) => s.own)) say(`${kind}:${x.name}`, 'desk');
const ids = new Map([...oldState.apps.map((x) => [`app:${x.name}`, x.id]), ...oldState.vms.map((x) => [`vm:${x.name}`, x.id])]);
// what lies on the disk, as the new office reads it there: the old server is gone
const onDisk = leg === 'usb-files' ? json(opt.offer, 'disk-units.json') : null;
if (onDisk && !Array.isArray(onDisk)) noVerdict('disk-units.json has another shape than known');
const inRepository = (unit) => {
  const [kind, ...n] = unit.split(':'); const name = n.join(':');
  if (onDisk) return onDisk.some((u) => u.kind === kind && u.name === name && Array.isArray(u.states) && u.states.length > 0);
  return sources.some((s) => s.source.endsWith(kind === 'share' ? `:/uso/${name}` : `:/uso/.${kind}s/${ids.get(unit) ?? name}`));
};
const skipped = new Set([...(ini.docker?.skip || []).map((n) => `app:${n}`), ...Object.entries(ini).filter(([s, k]) => s.startsWith('vm:') && (k.mode || []).includes('off')).map(([s]) => s)]);

// the new server ------------------------------------------------------------------------------------------------------
const offer = json(opt.offer, 'restore.json');
if (!Array.isArray(offer.apps) || !Array.isArray(offer.vms) || !offer.place) noVerdict('the offer has another shape than known');
const page = (n) => { const p = json(opt.offer, `page-${n}.json`); const t = p.pages?.[0]?.text; if (typeof t !== 'string' || t.length < 200) noVerdict(`page-${n} was not drawn`); return t; };
const PLACE = 'UnraidSecretaryOffice';
const lines = { app: page('apps').split('\n'), vm: page('vms').split('\n') };
// «Onto a new server», by its own titles and texts: what is listed under a text is what it speaks of
const move = page('move').split('\n').map((l) => flat(l).replace(/^- /, '')).filter(Boolean);
const steps = [1, 2, 3, 4, 5, 6, 7].map((i) => move.indexOf(word(`move.s${i}`)));
if (steps.some((at, i) => at < 0 || (i && at < steps[i - 1]))) noVerdict('the page «Onto a new server» does not have its seven steps');
const isText = Object.keys(texts.restore).filter((k) => k.startsWith('move.') && !['move.was', 'move.was_unknown', 'move.s7_part_row', 'move.s2_domains'].includes(k)).flatMap((k) => words(k)).filter((t) => t.length > 12).map((t) => rx(t));
/** the names listed below a text of one step, without «(before: …)» */
const listed = (step, key) => {
  const part = move.slice(steps[step - 1] + 1, step < 7 ? steps[step] : undefined); const from = part.findIndex((l) => rx(word(key)).test(l)); if (from < 0) return [];
  const out = [];
  for (const l of part.slice(from + 1)) { if (isText.some((t) => t.test(l))) break; out.push(l.match(rx(word('move.was')))?.[1] ?? l.match(rx(word('move.was_unknown')))?.[1] ?? l); }
  return out;
};
const toMake = new Set([...listed(2, 'move.s2_text'), ...listed(5, 'move.s5_shares'), ...listed(5, 'move.s5_shares_none')]);
// «the only copy is on a USB disk» is a loss only where none is: in the leg without one
const onlyUsb = usb ? (word('move.s7_usb'), []) : listed(7, 'move.s7_usb');
const lost = { share: new Set([...listed(7, 'move.s7_shares'), ...onlyUsb]), vm: new Set([...listed(7, 'move.s7_vms'), ...onlyUsb]) };
const offered = (unit) => {
  const [kind, ...n] = unit.split(':'); const name = n.join(':');
  // the place: seen. Another share: step 2 or 5 says to make it
  if (kind === 'share') return name === PLACE ? offer.place.found === true : toMake.has(name);
  if (kind === 'flash') return !!offer.flash;
  const inState = (kind === 'app' ? offer.apps : offer.vms).some((x) => x.name === name);
  return inState && lines[kind].some((l) => l.trim() === name);
};
const named = (unit) => { const [kind, ...n] = unit.split(':'); return lost[kind]?.has(n.join(':')) === true; };

// the backup place as it was fetched and put at the top of its share
const placeList = new Set(text(opt.offer, 'place.txt').split('\n').filter(Boolean));
const placeThere = placeList.has('apps') || placeList.has('vms') || placeList.has('server/run.json');
const placeBlind = placeThere && offer.place.found !== true;
const packageThere = (unit) => { const [kind, ...n] = unit.split(':'); return placeList.has(`${kind}s/${ids.get(unit) ?? n.join(':')}`); };
const reasons = { copy: [], blind: [], other: [] };
const silent = (unit) => {
  if (/^(app|vm):/.test(unit)) {
    if (!packageThere(unit)) { reasons.copy.push(unit); return `RED  silent: package missing in the copy${placeBlind ? ' (and the place is not seen)' : ''}`; }
    if (placeBlind) { reasons.blind.push(unit); return 'RED  silent: the package is there, but the office does not see the place'; }
  } else if (unit === 'share:UnraidSecretaryOffice' && placeBlind) { reasons.blind.push(unit); return 'RED  silent: the place is there, the office does not see it'; }
  reasons.other.push(unit);
  return 'RED  silent: claimed offsite, not offered, not named';
};

// back and running ------------------------------------------------------------------------------------------------------
const facts = new Map(); // unit → what → [values]
const open = []; // what nobody can say: no verdict
if (expect) {
  for (const l of text(opt.offer, 'facts.tsv').split('\n').filter(Boolean)) {
    const [u, what, ...v] = l.split('\t');
    if (!facts.has(u)) facts.set(u, new Map());
    const m = facts.get(u); if (!m.has(what)) m.set(what, []); m.get(what).push(v.join('\t'));
  }
  if (facts.get('repo')?.get('end')?.[0] !== 'done') open.push('the set was not looked at to its end');
}
/** what a table with the rows 1…n holds: their number, and the md5 over the sha256 of each */
const rowsOf = (n) => { let s = ''; for (let i = 1; i <= n; i++) s += createHash('sha256').update(String(i)).digest('hex'); return `${n} ${createHash('md5').update(s).digest('hex')}`; };
const rowsSay = (got, n) => { const [r] = got.split(' '); return got === '' ? 'no such table' : Number(r) === n ? `${n} rows, but another content` : `${r} of ${n} rows`; };
function judge(unit) {
  const x = expect?.units[unit];
  if (!x) return { back: '-', runs: '-', bad: [] };
  const m = facts.get(unit) || new Map(); const back = []; const runs = []; const before = open.length;
  const one = (what) => { const v = m.get(what)?.[0]; if (v === undefined) { open.push(`${unit}: nobody looked at «${what}»`); return null; } return v; };
  let v = one('data'); if (v !== null && v !== 'back') back.push(`its data: ${v}`);
  const list = (want, got, what, name) => {
    const g = new Map(got.map((l) => [l.split('\t')[0], l])); const w = new Map(want.map((l) => [l.split('\t')[0], l]));
    const gone = [...w.keys()].filter((k) => !g.has(k)); const other = [...w.keys()].filter((k) => g.has(k) && g.get(k) !== w.get(k)); const more = [...g.keys()].filter((k) => !w.has(k));
    for (const [l, t] of [[gone, 'missing'], [other, 'not the same'], [more, 'was not there before']]) if (l.length) back.push(`${what}: ${l.length} ${l.length > 1 ? (name === 'entry' ? 'entries' : `${name}s`) : name} ${t} (${l[0]})`);
  };
  if (x.kind === 'share') {
    if (!x.files?.length) open.push(`${unit}: the claim does not say what was in it`);
    else if (v === 'back') list(x.files, m.get('file') || [], 'its files', 'entry');
    return { back: back.length ? 'NO' : open.length > before ? '?' : 'yes', runs: '-', bad: back };
  }
  if (x.kind === 'vm') {
    v = one('config'); if (v !== null && v !== 'ok' && v !== 'warnings') back.push(`«Restore…» of the VM: ${v}`);
    const names = { uuid: 'its UUID', mac: 'its MAC address', token: 'the file on its disk', efi: 'its EFI variable (NVRAM)', tpm: 'the value in its TPM' };
    v = one('value:boot'); const up = v === 'yes'; if (v !== null && !up) runs.push(v);
    for (const [k, t] of Object.entries(names)) {
      if (!x.values?.[k]) { open.push(`${unit}: the claim does not say what ${t} was`); continue; }
      if (!up && v !== null && (!['uuid', 'mac'].includes(k) || v === 'no such VM')) continue;             // what can't be asked is not a fault of its own
      const g = one(`value:${k}`); if (g !== null && g !== x.values[k]) back.push(`${t} is ${g === '' ? 'gone' : 'another one'}`);
    }
    return { back: back.length ? 'NO' : up ? 'yes' : '?', runs: runs.length ? 'NO' : 'yes', bad: [...runs, ...back] };
  }
  if (x.package === 'away') return { back: back.length ? 'NO' : 'data', runs: '-', bad: back };
  v = one('config'); if (v !== null && v !== 'ok' && v !== 'warnings') back.push(`«Restore…» of its template or compose files: ${v}`);
  if (!x.config?.length) open.push(`${unit}: the claim does not say which files make it an app`);
  if (m.has('config')) list(x.config || [], m.get('config-file') || [], 'template or compose files', 'file');            // else nobody looked: said above, and no fault of the office
  if (m.has('config') && x.files?.length) list(x.files, m.get('file') || [], 'its files', 'entry');
  for (const way of Object.keys(x.bases || {}).length ? ['folder', ...(['away', 'free'].includes(x.dump) ? [] : ['dump'])] : []) {
    for (const [b, n] of Object.entries(x.bases)) {
      if (way === 'dump') {
        if (m.has('dump')) { back.push(`database ${b} from the dump: ${m.get('dump')[0]}`); continue; }
        v = one(`rows:empty:${b}`); if (v) { open.push(`${unit}: the database ${b} was not empty before its dump was played: nothing is proved`); continue; }
      }
      if ((m.get(`runs:${way}`)?.[0] ?? '') === 'not there') continue;
      v = one(`rows:${way}:${b}`);
      if (v !== null && v !== rowsOf(n)) back.push(`database ${b} from ${way === 'dump' ? 'the dump' : 'its folder'}: ${rowsSay(v, n)}`);
    }
    if (way === 'dump') for (const [k, r] of m) if (k.startsWith('play:') && r[0] !== 'ok' && r[0] !== 'warnings') back.push(`«Restore the database…» ${k.slice(5)}: ${r[0]}`);
    if (way === 'dump' && !m.has('dump') && [...m.keys()].some((k) => k.startsWith('rows:empty:')) && ![...m.keys()].some((k) => k.startsWith('play:'))) back.push('no dump is offered');
  }
  for (const way of ['folder', ...(m.has('runs:dump') ? ['dump'] : [])]) {
    v = one(`runs:${way}`); if (v !== null && !v.split(' / ').every((s) => s === 'running')) runs.push(`its container${v.includes(' / ') ? 's' : ''}: ${v}${way === 'dump' ? ' (after the dump was played)' : ''}`);
  }
  if (x.page && m.get('runs:folder')?.[0] !== 'not there') { v = one('page:folder'); if (v !== null && v !== x.page) runs.push(v === '' ? 'its page does not answer' : 'its page answers with the wrong word'); }
  if (x.kind === 'stack' && m.get('up') && m.get('up')[0] !== 'docker compose') runs.push(`docker compose up: ${m.get('up')[0]}`);
  for (const [k, r] of m) if (k.startsWith('offers:')) {
    const f = k.slice(7);
    // free: the rule keeps nothing at home (its warning is asked for below) - the place's copy may lack the dump all the same, the engine follows a rule there in both readings
    if (x.dump === 'free') notes.push(`${unit}: the dump ${f}, which no rule keeps at home: its dialog says «${r[0]}»`);
    else if (r[0] === 'open') back.push(`the dump ${f}, which the user keeps at home, can be brought back here`);
    else notes.push(`${unit}: the dump ${f}, which the user keeps at home, is listed; its dialog says «${r[0]}»`);
  }
  const good = open.length > before ? '?' : 'yes';
  return { back: back.length ? 'NO' : good, runs: runs.length ? 'NO' : good, bad: [...runs, ...back] };
}

// the verdict ---------------------------------------------------------------------------------------------------------
const lostIsRed = opt.lost ? opt.lost === 'red' : OFFERED_AND_LOST_IS_RED;
const rows = []; const notes = []; let red = 0;
const details = [];
const want = [...new Set([...opt.want.split(','), ...Object.keys(expect?.units || {})])];
const voicesFull = (u) => { const s = claim.get(u) || new Set(); return s.has('run') && s.has('settings') && inRepository(u); };
const oldPlace = expect ? new Set(text(opt.claim, 'place.txt').split('\n')) : null;
const units = [...new Set([...want, ...[...claim.keys()].sort()])];
for (const u of units) {
  const voices = claim.get(u) || new Set(); const own = /^(app|vm):/.test(u);
  const away = expect?.units[u]?.package === 'away';
  if (viaShare(u) && voicesFull('share:appdata') && oldPlace.has(`apps/${ids.get(u) ?? u.slice(4)}`)) voices.add('share');
  const desk = own && !usb;          // Mr. Restori's own list of sources is the storage's: of a disk it says nothing
  const full = viaShare(u) ? voices.has('share') : voices.has('run') && voices.has('settings') && (!desk || voices.has('desk')) && inRepository(u);
  const o = offered(u); const n = named(u);
  const j = judge(u);
  let v;
  if (away && full) v = o ? 'RED  the user left its whole package out, offered on the new one' : j.bad.length ? `RED  not back: ${j.bad[0]}` : "green, left out by the user's own rule: only its data is offsite";
  else if (!voices.size) v = 'RED  not claimed: the test proved nothing about it';
  else if (!full) v = `RED  the old office contradicts itself: ${['run', 'settings', ...(desk ? ['desk'] : [])].map((x) => `${x} ${voices.has(x) ? 'yes' : 'no'}`).join(', ')}, ${usb ? 'disk' : 'repository'} ${inRepository(u) ? 'yes' : 'no'}`;
  else if (o && n && lostIsRed) v = 'RED  offered and called lost: «Onto a new server» says it has no copy outside, but it has one';
  else if (o && j.bad.length) v = `RED  offered, but ${j.runs === 'NO' ? 'it does not run' : 'it is not back'}: ${j.bad[0]}`;
  else if (o) v = j.back === '-' && /^(app|vm):/.test(u) && expect ? 'green, offer only' : 'green';
  else if (n) v = 'RED  wrongly given up: a copy exists, the page says it has none';
  else v = silent(u);
  if (o && n && !lostIsRed) notes.push(`${u} is offered, and «Onto a new server» also says it has no copy outside`);
  if (v.startsWith('RED')) red++;
  for (const b of j.bad.slice(1)) details.push(`${u}: ${b}`);
  rows.push([u, voices.size ? (viaShare(u) ? 'with share' : usb ? 'usb disk' : 'offsite') : '-', o ? 'yes' : 'no', n ? 'yes' : 'no', j.back, j.runs, v]);
}
for (const [kind, list] of [['app', offer.apps], ['vm', offer.vms]]) {
  for (const x of list) {
    const u = `${kind}:${x.name}`;
    if (claim.has(u) || want.includes(u)) continue;
    if (skipped.has(u)) { red++; rows.push([u, '-', 'yes', named(u) ? 'yes' : 'no', '-', '-', 'RED  excluded on the old server, offered on the new one']); } else notes.push(`${u} is offered without a claim of its own (its package came with the place)`);
  }
}
// the disk: its list before the new server read from it and after, entry by entry, and how it was mounted whenever somebody looked
const fact = (u, what) => facts.get(u)?.get(what) || [];
if (usb) {
  const disk = (f) => { const l = text(opt.offer, f).split('\n').filter(Boolean); const e = (l.pop() || '').split('\t'); if (e[0] !== 'end' || Number(e[1]) !== l.length || !l.some((x) => x.startsWith('.uso-target.json\t'))) { open.push(`${f}: the list of the disk is not whole`); return null; } return new Map(l.map((x) => [x.split('\t')[0], x])); };
  const [a, b] = [disk('disk-before.tsv'), disk('disk-after.tsv')]; const bad = [];
  if (a && b) {
    const gone = [...a.keys()].filter((k) => !b.has(k)); const more = [...b.keys()].filter((k) => !a.has(k)); const other = [...a.keys()].filter((k) => b.has(k) && a.get(k) !== b.get(k));
    for (const [l, t] of [[gone, 'gone'], [more, 'new'], [other, 'changed']]) if (l.length) bad.push(`${l.length} ${l.length > 1 ? 'entries' : 'entry'} ${t} (${l[0]})`);
  }
  const how = fact('disk', 'mounted'); const rw = how.filter((h) => h !== 'ro');
  if (!how.includes('ro')) open.push('nobody saw the disk mounted by the office');
  if (rw.length) bad.push(`it was mounted ${rw[0]}`);
  if (bad.length) { red++; for (const x of bad.slice(1)) details.push(`the disk: ${x}`); }
  rows.push(['the disk', '-', '-', '-', '-', '-', bad.length ? `RED  it is not as it was: ${bad[0]}` : a && b ? `green, unchanged (${a.size} entries: names, rights, sizes, times, content), mounted read-only` : 'not known']);
}
// what must stay at home: every name in the repository (on the disk), and the secrets in what came back
if (expect) {
  const all = text(opt.offer, 'repo-files.tsv').split('\n').filter(Boolean).map((l) => l.split('\t'));
  const at = leg === 'usb-files' ? 'disk' : 'repository';
  const bad = [];
  const hits = (re) => all.filter(([, f]) => re.test(f || ''));
  for (const b of expect.beacons) if (!all.some(([, f]) => `/${f || ''}`.endsWith(`/${b}`))) open.push(`the search of the ${at} is blind: ${b} is there for sure and was not found`);
  for (const s of onDisk ? onDisk.filter((u) => u.states?.length).map((u) => u.dir) : new Set(sources.map((x) => x.source.replace(/^[^:]*:/, '')))) if (!all.some(([from, f]) => from === s && f)) open.push(`the search of the ${at} is blind: no name was seen in ${s}`);
  for (const a of expect.away) { const h = hits(new RegExp(a.path)); if (h.length) bad.push(`${a.what}: ${h.length} name${h.length > 1 ? 's' : ''} (${h[0][0]}: ${h[0][1]})`); }
  const r = facts.get('repo') || new Map(); const num = (k) => { const v = r.get(k)?.[0]; return /^\d+$/.test(v ?? '') ? Number(v) : null; };
  for (const [k, what] of [['control:file', 'a word in a plain file'], ['control:dump', 'a word in a packed dump'], ...(usb ? [['control:disk', 'a word on the disk itself']] : []), ...(leg === 'usb-files' ? [['control:disk-dump', 'a word in a packed dump on the disk itself']] : [])]) if (!num(k)) open.push(`the search for secrets is blind: ${what} is there for sure and was not found`);
  for (const [k, what] of [['secret:password', 'the repository password'], ...(usb ? [['secret:disk', 'the repository password, on the disk itself']] : [['secret:key', "the storage's secret key"]])]) { const n = num(k); if (n === null) open.push(`nobody looked for ${what}`); else if (n) bad.push(`${what}: in ${n} file${n > 1 ? 's' : ''}`); }
  // a rule that keeps nothing at home: the old office's run must have warned of it, with the app and the rule (dead-old.sh, shape 3)
  const warned = expect.said?.length ? json(opt.claim, 'status.json').warning_items : [];
  if (!Array.isArray(warned)) noVerdict('the claim has no list of the run\'s warnings');
  for (const s of expect.said || []) if (warned.some((w) => w?.code === s.code && w.params?.name === s.name && w.params?.rule === s.rule)) notes.push(`the run warned that the rule «${s.rule}» of ${s.name} keeps nothing at home (${s.code})`); else bad.push(`what the rule «${s.rule}» of ${s.name} was meant for, and the run said nothing (no warning ${s.code})`);
  if (bad.length) { red++; for (const b of bad.slice(1)) details.push(`${at}: ${b}`); }
  rows.push([usb ? 'on the disk' : 'repository', '-', '-', '-', '-', '-', bad.length ? `RED  ${usb ? 'on the disk' : 'offsite'}, and should not be: ${bad[0]}` : `green, nothing in it that was left out (${all.length} names, rule ${expect.shape}: ${expect.rule})`]);
  const s = expect.second ? hits(new RegExp(expect.second.path)) : [];
  if (s.length) notes.push(`${expect.second.what}, is ${usb ? 'on the disk' : 'offsite'} (${s[0][1]}): the rule «${expect.rule}» does not name it`);
}
// hand steps, each with the key of the text that names it: «-» none. after.…: the dialog said it, errors.…: the office answered it (both seen by
// dead-new.sh). Every other text must stand on one of the pages that were drawn - folded ones opened -, or the person never reads it
const pages = fs.readdirSync(opt.offer).filter((f) => /^page-[a-z0-9-]+\.json$/.test(f)).map((f) => flat(page(f.slice(5, -5))));
const hand = text(opt.offer, 'hand.tsv').split('\n').filter(Boolean).map((l) => l.split('\t'));
for (const u of want) {          // only offered: how its data comes back must be said all the same
  const [kind, ...n] = u.split(':');
  if (offered(u) && !expect?.units[u] && /^(app|vm)$/.test(kind)) hand.push([leg === 'usb-files' ? 'move.s5_files' : leg === 'usb-kopia' ? 'move.s5_target' : 'ob.where', `not done: the data of ${n.join(':')} brought back`]);
}
const unseen = new Set();
for (const h of hand) {
  if (h[0] === '-') continue;
  const t = words(h[0]) ?? noVerdict(`the tree has no text ${h[0]}: this test is older than its page`);
  if (!/^(after|errors)\./.test(h[0]) && !t.some((x) => pages.some((p) => rx(x, false).test(p)))) unseen.add(h);
}
const nameless = hand.filter((h) => h[0] === '-' || unseen.has(h));
const head = ['unit', 'claimed', 'offered', 'named', 'back', 'runs', 'verdict'];
const w = head.map((h, i) => Math.max(h.length, ...rows.map((r) => r[i].length)));
for (const r of [head, ...rows]) console.log(r.map((c, i) => (i === 6 ? c : c.padEnd(w[i]))).join('  '));
console.log(`hand steps ${hand.length}${nameless.length ? ` (${nameless.length} that no text of ours names)` : ''} · pool names: not tested${opt.minutes ? ` · ${opt.minutes} min` : ''}`);
for (const h of hand) console.log(`  ${h[0] === '-' ? 'no text      ' : h[0].padEnd(13)} ${h[1]}${unseen.has(h) ? ' - BUT ON NO PAGE: nobody reads that text' : ''}`);
for (const d of details) console.log(`also: ${d}`);
for (const n of notes) console.log(`note: ${n}`);
// Mr. Backupsy's page on the new server. Its words are the tree's own (texts.json). From the storage the place lies in his own share: whoever
// sets him up first moves aside what was just fetched, so that is said, and above «Set up…». From a disk Mr. Restori keeps it in a folder of his
// own (restore/…), which no backup run touches: there his page sends to Mr. Restori first, as on every server he was never set up on
let pageRed = '';
if (placeThere) {
  const p = flat(page('backup')); const w = (k) => texts.backup?.[k] ?? noVerdict(`the tree has no text backup.${k}: this test is older than its page`);
  const at = (t) => p.search(rx(flat(typeof t === 'string' ? t : t.other), false));
  const [found, setup] = [at(w(usb ? 'notice.other_server' : 'pk.found_new')), at(w('notice.no_settings'))];
  if (usb) pageRed = found < 0 ? 'does not send to Mr. Restori for the backups of another server (backup.notice.other_server)' : '';
  else if (found < 0) pageRed = 'does not say that packages were found and come back first (backup.pk.found_new)';
  else if (setup >= 0 && setup < found) pageRed = 'says «Set up…» before it says that the packages found come back first (backup.pk.found_new)';
  console.log(pageRed ? `RED: Mr. Backupsy's page on the new server ${pageRed}` : usb ? "page: Mr. Backupsy's sends to Mr. Restori for the backups of another server (backup.notice.other_server)"
    : "page: Mr. Backupsy's says that the packages found come back before he is set up (backup.pk.found_new)");
}
const unnamed = (opt.unnamed ? opt.unnamed === 'red' : UNNAMED_HAND_STEP_IS_RED) ? nameless.length : 0;
if (unnamed) console.log(`RED: ${unnamed} step(s) by hand that no text of ours names`);
for (const [list, what] of [[reasons.copy, 'PACKAGE MISSING IN THE COPY (the old server left it out of the copy of its place)'], [reasons.blind, 'PLACE NOT SEEN (it lies where the guide puts it, the office shows nothing of it)'], [reasons.other, 'SILENT FOR ANOTHER REASON']]) {
  if (list.length) console.log(`reason: ${what}: ${list.join(', ')}`);
}
if (red) console.log(`RED: ${red} of ${rows.length} units`);
for (const o of open) console.log(`not known: ${o}`);
if (!red && !unnamed && !pageRed && open.length) { console.log(`NO VERDICT: ${open.length} thing(s) nobody can say. Not green.`); process.exit(2); }
if (!red && !unnamed && !pageRed && expect && Object.values(expect.units).some((x) => x.kind === 'vm')) console.log(`GREEN: what the old office claimed is offered, the apps and the VM are back and run, and nothing the user left out is ${usb ? 'on the disk, which is as it was' : 'offsite'}.`);
else if (!red && !unnamed && !pageRed && expect) console.log(`GREEN, VM OFFER ONLY: what the old office claimed is offered, the apps are back and run, and nothing the user left out is ${usb ? 'on the disk' : 'offsite'}. No VM was started: this is not «server dead passed».`);
else if (!red && !unnamed && !pageRed) console.log('GREEN, OFFER ONLY: the new office offers everything the old one claimed. Nothing was restored or started: this is not «server dead passed».');
process.exit(red || unnamed || pageRed ? 1 : 0);
