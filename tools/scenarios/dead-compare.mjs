#!/usr/bin/env node
// The verdict of the release test «server dead», first version (README.md, «Server dead»): what the old office claimed to
// be offsite against what the new office offers or names as missing - unit by unit, by name, never by count.
//
//   node dead-compare.mjs --claim <folder> --offer <folder> --want app:<name>,vm:<name> [--minutes <n>] [--unnamed red|count] [--lost red|note]
//
// claim: results.json, settings.ini, restore.json, sources.json of the old server (dead-old.sh). offer: restore.json,
// place.txt (what the fetched backup place holds), hand.tsv of the new one (dead-new.sh) and page-move.json, page-apps.json, page-vms.json - its pages drawn from its own
// state files with the page of the tree under test (page.mjs --json). What a person can read on them counts, not the JSON.
// Two faults can look the same on the page, an empty list, so each red names its reason: the package is missing in the copy of
// the place (the old server left it out), or the place lies there and the office does not see it. Both can be true at once.
// Prints the report; exit 0 passed, 1 red, 2 no verdict (a file is missing or not what it should be).
import fs from 'node:fs';
import path from 'node:path';

// A step by hand that no text of ours names: counted and listed for 1.99.3, RED from 2.0.0 on. Then this becomes true.
const UNNAMED_HAND_STEP_IS_RED = false;
// Offered, and «Onto a new server» says at the same time that it has no copy outside: RED (until 1.99.2 only a note).
const OFFERED_AND_LOST_IS_RED = true;

const opt = {};
for (let i = 2; i < process.argv.length; i += 2) opt[process.argv[i].replace(/^--/, '')] = process.argv[i + 1];
const noVerdict = (m) => { console.log(`NO VERDICT: ${m}`); process.exit(2); };
if (!opt.claim || !opt.offer || !opt.want) noVerdict('--claim, --offer and --want are needed');
const text = (dir, f) => { try { return fs.readFileSync(path.join(dir, f), 'utf8'); } catch { return noVerdict(`${f} is missing`); } };
const json = (dir, f) => { const t = text(dir, f); try { return JSON.parse(t); } catch { return noVerdict(`${f} is no JSON`); } };

// the old server ------------------------------------------------------------------------------------------------------
const results = json(opt.claim, 'results.json');
const oldState = json(opt.claim, 'restore.json');
const sources = json(opt.claim, 'sources.json');
const ini = {};
let sec = null;
for (const l of text(opt.claim, 'settings.ini').split(/\r?\n/)) {
  let m;
  if ((m = l.match(/^\[([a-z]+)(?: "(.*)")?\]$/))) { sec = m[2] === undefined ? m[1] : `${m[1]}:${m[2]}`; ini[sec] ??= {}; }
  else if (sec && (m = l.match(/^([a-z_]+) = ?(.*)$/))) (ini[sec][m[1]] ??= []).push(m[2]);
}
if (!results.kopia || typeof results.kopia !== 'object' || !Array.isArray(oldState.apps) || !Array.isArray(oldState.vms) || !Array.isArray(sources)) noVerdict('the claim has another shape than known');
const unitOf = (k) => (/^(app|vm|share):/.test(k) ? k : k === 'flash' ? 'flash' : `share:${k}`);
/** unit → which of the old office's own voices say «offsite» */
const claim = new Map();
const say = (unit, voice) => { if (!claim.has(unit)) claim.set(unit, new Set()); claim.get(unit).add(voice); };
for (const [k, r] of Object.entries(results.kopia)) if (r && r.result === 'ok' && r.good > 0) say(unitOf(k), 'run');
for (const [s, k] of Object.entries(ini)) {
  if (/^(app|vm):/.test(s) && (k.kopia || []).includes('yes')) say(s, 'settings');
  if (s.startsWith('share:') && (k.mode || []).includes('kopia')) say(s, 'settings');
}
for (const [kind, list] of [['app', oldState.apps], ['vm', oldState.vms]]) for (const x of list) if ((x.kopia || []).some((s) => s.own)) say(`${kind}:${x.name}`, 'desk');
const ids = new Map([...oldState.apps.map((x) => [`app:${x.name}`, x.id]), ...oldState.vms.map((x) => [`vm:${x.name}`, x.id])]);
const inRepository = (unit) => {
  const [kind, ...n] = unit.split(':'); const name = n.join(':');
  return sources.some((s) => s.source.endsWith(kind === 'share' ? `:/uso/${name}` : `:/uso/.${kind}s/${ids.get(unit) ?? name}`));
};
const skipped = new Set([...(ini.docker?.skip || []).map((n) => `app:${n}`), ...Object.entries(ini).filter(([s, k]) => s.startsWith('vm:') && (k.mode || []).includes('off')).map(([s]) => s)]);

// the new server ------------------------------------------------------------------------------------------------------
const offer = json(opt.offer, 'restore.json');
if (!Array.isArray(offer.apps) || !Array.isArray(offer.vms) || !offer.place) noVerdict('the offer has another shape than known');
const page = (n) => { const p = json(opt.offer, `page-${n}.json`); const t = p.pages?.[0]?.text; if (typeof t !== 'string' || t.length < 200) noVerdict(`page-${n} was not drawn`); return t; };
const lines = { app: page('apps').split('\n'), vm: page('vms').split('\n') };
const move = page('move');
const at = move.indexOf('What does not come back');
if (at < 0) noVerdict('the page «Onto a new server» has no part «What does not come back»');
const lost = {};
for (const l of move.slice(at).split('\n')) { const m = l.match(/^(?:\d+ )?(app|share|vm)s?: (.*)$/i); if (m) lost[m[1].toLowerCase()] = ` ${m[2]} `; }
const offered = (unit) => {
  const [kind, ...n] = unit.split(':'); const name = n.join(':');
  if (kind === 'share') return name === offer.place.share && offer.place.found === true;
  if (kind === 'flash') return !!offer.flash;
  const inState = (kind === 'app' ? offer.apps : offer.vms).some((x) => x.name === name);
  return inState && lines[kind].some((l) => l.trim() === name);
};
const named = (unit) => { const [kind, ...n] = unit.split(':'); return (lost[kind] || '').includes(` ${n.join(':')} `); };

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

// the verdict ---------------------------------------------------------------------------------------------------------
const lostIsRed = opt.lost ? opt.lost === 'red' : OFFERED_AND_LOST_IS_RED;
const rows = []; const notes = []; let red = 0;
const want = opt.want.split(',');
const units = [...new Set([...want, ...[...claim.keys()].sort()])];
for (const u of units) {
  const voices = claim.get(u) || new Set(); const own = /^(app|vm):/.test(u);
  const full = voices.has('run') && voices.has('settings') && (!own || voices.has('desk')) && inRepository(u);
  const o = offered(u); const n = named(u);
  let v;
  if (!voices.size) v = 'RED  not claimed: the test proved nothing about it';
  else if (!full) v = `RED  the old office contradicts itself: ${['run', 'settings', ...(own ? ['desk'] : [])].map((x) => `${x} ${voices.has(x) ? 'yes' : 'no'}`).join(', ')}, repository ${inRepository(u) ? 'yes' : 'no'}`;
  else if (o && n && lostIsRed) v = 'RED  offered and called lost: «Onto a new server» says it has no copy outside, but it has one';
  else if (o) v = 'green';
  else if (n) v = 'RED  wrongly given up: a copy exists, the page says it has none';
  else v = silent(u);
  if (o && n && !lostIsRed) notes.push(`${u} is offered, and «Onto a new server» also says it has no copy outside`);
  if (v.startsWith('RED')) red++;
  rows.push([u, voices.size ? 'offsite' : '-', o ? 'yes' : 'no', n ? 'yes' : 'no', '-', '-', v]);
}
for (const [kind, list] of [['app', offer.apps], ['vm', offer.vms]]) {
  for (const x of list) {
    const u = `${kind}:${x.name}`;
    if (claim.has(u) || want.includes(u)) continue;
    if (skipped.has(u)) { red++; rows.push([u, '-', 'yes', named(u) ? 'yes' : 'no', '-', '-', 'RED  excluded on the old server, offered on the new one']); } else notes.push(`${u} is offered without a claim of its own (its package came with the place)`);
  }
}
// hand steps: a new office can't look into Kopia before Mr. Backupsy is set up, so the own sources' data is fetched in Kopia itself
const hand = text(opt.offer, 'hand.tsv').split('\n').filter(Boolean).map((l) => l.split('\t'));
const gap = want.filter((u) => offered(u) && !((u.startsWith('app:') ? offer.apps : offer.vms).find((x) => `${u.split(':')[0]}:${x.name}` === u)?.kopia || []).some((s) => s.own));
if (gap.length) hand.push([move.includes('What lies offsite comes back in Kopia itself') ? 'kg.unset' : 'known gap', `the data of ${gap.join(' and ')} restored in Kopia itself: the new office can't look into Kopia yet`]);
const head = ['unit', 'claimed', 'offered', 'named', 'back', 'runs', 'verdict'];
const w = head.map((h, i) => Math.max(h.length, ...rows.map((r) => r[i].length)));
for (const r of [head, ...rows]) console.log(r.map((c, i) => (i === 6 ? c : c.padEnd(w[i]))).join('  '));
console.log(`hand steps ${hand.length}${hand.some((h) => h[0] === '-') ? ` (${hand.filter((h) => h[0] === '-').length} that no text of ours names)` : ''} · pool names: not tested${opt.minutes ? ` · ${opt.minutes} min` : ''}`);
for (const h of hand) console.log(`  ${h[0] === '-' ? 'no text      ' : h[0].padEnd(13)} ${h[1]}`);
for (const n of notes) console.log(`note: ${n}`);
const unnamed = (opt.unnamed ? opt.unnamed === 'red' : UNNAMED_HAND_STEP_IS_RED) ? hand.filter((h) => h[0] === '-').length : 0;
if (unnamed) console.log(`RED: ${unnamed} step(s) by hand that no text of ours names`);
for (const [list, what] of [[reasons.copy, 'PACKAGE MISSING IN THE COPY (the old server left it out of the copy of its place)'], [reasons.blind, 'PLACE NOT SEEN (it lies where the guide puts it, the office shows nothing of it)'], [reasons.other, 'SILENT FOR ANOTHER REASON']]) {
  if (list.length) console.log(`reason: ${what}: ${list.join(', ')}`);
}
if (red) console.log(`RED: ${red} of ${rows.length} units`);
if (!red && !unnamed) console.log('GREEN, OFFER ONLY: the new office offers everything the old one claimed. Nothing was restored or started: this is not «server dead passed».');
process.exit(red || unnamed ? 1 : 0);
