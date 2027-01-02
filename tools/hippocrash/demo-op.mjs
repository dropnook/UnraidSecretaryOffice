#!/usr/bin/env node
// Dr. Hippocrash's operating table for the click test and the pictures: what the night shift would keep with the array stopped (agent/desks/hippocrash-op.php hippoOpState()), with the invented family's disks of
// tests/ui/demo/hippocrash-table-array.json. Their shape is the agent's own (tests/hippoop-tests.php testHippoOpDemo()).
//   node tools/hippocrash/demo-op.mjs        writes tests/ui/demo/hippocrash-op-*.json
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const demo = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', '..', 'tests', 'ui', 'demo');
const home = JSON.parse(fs.readFileSync(path.join(demo, 'hippocrash-table-array.json'), 'utf8'));
const NOW = home.file.at + 3600;
const SEEN = 'a'.repeat(64);
const foreign = (size) => `label: gpt\nlabel-id: 6B1F0C52-9D0E-4D5A-8C1B-0A7F5E3D2C11\ndevice: /dev/sdd\nunit: sectors\nfirst-lba: 34\nlast-lba: ${size / 512 - 34}\nsector-size: 512\n\n/dev/sdd1 : start=        2048, size= ${size / 512 - 4096}, type=EBD0A0A2-B9E5-4433-87C0-68B6B72699C7, uuid=0D8F2E7A-51C3-4B6E-9A0D-7E1B2C3D4E5F`;

/** Every disk but parity as the night shift names it; `look`: what he saw on it, by place — else its table is the good one, and of a pool of two he says how it is, and never operates on it */
function disks(look, seen = true) {
  return home.file.disks.filter((d) => d.place !== 'parity').map((d) => {
    const text = d.sheet ? d.sheet.text : d.table;
    const gpt = (d.sheet ? d.sheet.text : d.table || '').startsWith('label: gpt');
    const no = d.mates > 1 ? 'pool' : null;
    const l = { name: d.name, at: NOW - 60, wrong: false, own: false, no: no, state: 'ok', seen: SEEN, now: text, parts: 1, old: false, less: null, ...(look[d.name] || {}) };
    if (!l.state) ['seen', 'now', 'parts', 'old', 'less'].forEach((k) => delete l[k]);
    const cant = (seen && l.less) || no || (seen ? l.no : null);
    const stands = !seen ? 'unseen' : !l.state ? 'unknown' : l.less ? 'mark' : ['ok', 'end'].includes(l.state) ? (l.old ? 'lag' : 'ok') : l.leads === 'else' ? 'changed' : 'gone';
    const todo = stands === 'lag' ? 'restart' : !['gone', 'changed', 'mark'].includes(stands) ? null : !cant ? 'operate' : 'forum';
    return { name: d.name, place: d.place, mates: d.mates || 1, state: stands, todo, cant, hurt: false, hope: (d.mates || 1) < 2 && ['gone', 'mark'].includes(stands) && todo === 'forum' && !['errors', 'keys', 'new', 'placed', 'assigned', 'mine'].includes(cant), copy: !cant && seen && l.state === 'end', sheet: !no, id: d.id, size: d.size, label: gpt ? 'gpt' : 'mbr', fs: d.fs, luks: !!d.luks, text, sector: 512, t: NOW - 86400, look: seen ? { leads: null, ...l } : null, start: 32768, end: gpt ? 16896 : 0 };
  });
}
/** What the agent says of starting the array (hippoMayStart()), for these few cases */
const begin = (o) => {
  const ill = o.disks.filter((d) => ['gone', 'changed', 'mark'].includes(d.state));
  const unsure = o.disks.find((d) => d.state === 'unknown');
  const first = ill.find((d) => d.todo === 'operate');
  const broken = o.ops.find((x) => x.broken);
  return o.job || !o.stopped && !broken ? { do: 'wait' } : broken ? { do: 'look', name: broken.name } : !o.at ? { do: 'look' } : o.away.length ? { do: 'missing', name: o.away[0].name } : first ? { do: 'first', name: first.name } : ill.some((d) => d.place !== 'pool') ? { do: 'ask', name: ill[0].name, ...(ill[0].state === 'changed' || ill[0].state === 'mark' && ill[0].cant === 'proof' ? { own: true } : {}) } : o.disks.some((d) => d.state === 'lag') ? { do: 'restart', none: [] } : unsure ? { do: 'unsure', name: unsure.name } : { do: 'start', pools: ill.map((d) => d.name), none: o.disks.filter((d) => d.state === 'none').map((d) => d.name) };
};
const state = (o) => {
  const all = { v: 1, time: NOW, array: 'Stopped', stopped: true, long: false, auto: true, disks: disks({}), away: [], at: NOW - 60, job: null, said: { at: NOW - 60, do: 'look', name: '', id: '', no: null }, ops: [], saves: [], ...o };
  all.begin = o.begin || begin(all);
  all.ops = all.ops.map((x) => (x.holds ? { ...x, steps: [all.begin, ...x.steps] } : x));
  return { v: 1, time: NOW, stopped: true, op: all };
};
const d2 = home.file.disks.find((d) => d.name === 'disk2');
const file = (k, t) => `disk2-${d2.id.slice(-4)}-20261224-${t}-${k}.img`;
const op = (o) => ({ op: '20261224-131500-3f1a', at: NOW - 300, end: NOW - 290, name: 'disk2', id: d2.id, size: d2.size, label: 'gpt', stood: 'other', phase: 'ok', no: null, told: true, parity: true, first: null, files: [file('start', '141500'), file('end', '141500')], broken: false, undo: null, last: true, holds: true, over: false, steps: [{ do: 'parity' }], tail: false, ...o });
const bad = { holds: false, steps: [] };
/** Operated since, and the array runs again: the disk is well, and what comes next stands with the operation */
const back = () => {
  const calm = JSON.parse(fs.readFileSync(path.join(demo, 'hippocrash.json'), 'utf8')).patients.find((p) => p.name === 'disk2');
  return { ...home, tally: { ...home.tally, bad: 0 }, patients: home.patients.map((p) => (p.name === 'disk2' ? calm : p)), file: { ...home.file, disks: home.file.disks.map((d) => (d.name === 'disk2' ? { ...d, state: 'ok', todo: null } : d)) } };
};
/** … broken off: what the record knows is from before it, so the examination comes before everything else (hippoOpOpen(), hippoFileBoard()) */
const open = () => ({ ...home,
  patients: home.patients.map((p) => (p.name !== 'disk2' ? p : { ...p, cases: p.cases.map((c) => ({ ...c, board: { ...c.board, parts: [['@stay', 'n'], ['@format', 'n'], ['@exam_ask', 's'], ['@sheet', 's'], ['@diag_too', 's'], ['@copy', 's']] } })) })),
  file: { ...home.file, disks: home.file.disks.map((d) => (d.name === 'disk2' ? { ...d, todo: 'examine' } : d)) } });
const ill = { disk2: { state: 'other', now: foreign(d2.size) }, downloads: { state: 'gone', now: '', parts: 0 } };

const out = {
  'op-look': state({ disks: disks({}, false), at: null, said: null }),
  'op-none': state({ auto: false, disks: disks({ disk2: { old: true } }), saves: [`disk1-${home.file.disks.find((d) => d.name === 'disk1').id.slice(-4)}-20261220-101500-start.img`] }),
  'op-ill': state({ disks: disks({ ...ill, reise: { no: 'proof', state: 'gone', now: '', parts: 0 } }) }),
  'op-works': state({ disks: disks(ill), job: { do: 'write', step: 'write', name: 'disk2', at: NOW } }),
  // he takes it back: all was well before, and that is no yes now
  'op-undoing': state({ job: { do: 'undo', step: 'write', name: 'disk2', at: NOW }, ops: [op({ phase: 'undoing', undo: 'nothing', holds: false, steps: [] })] }),
  // the array starts, and doesn't come to an end
  'op-long': state({ array: 'Starting', stopped: false, long: true }),
  'op-done': state({ said: { at: NOW - 280, do: 'write', name: 'disk2', id: d2.id, no: null, op: '20261224-131500-3f1a', log: false }, ops: [op({})] }),
  'op-no': state({ disks: disks(ill), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'held_open' } }),
  'op-half': state({ disks: disks({ disk2: ill.disk2 }), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'half', op: '20261224-131500-3f1a' }, ops: [op({ phase: 'half', no: 'half', ...bad })] }),
  // one he can't help with: the array stays stopped, and nothing above it sounds like rescue
  'op-cant': state({ disks: disks({ disk2: { ...ill.disk2, no: 'proof' }, downloads: { ...ill.downloads, no: 'long' } }) }),
  // one that gave no answer: what only the user can know decides. And one laid out anew: fine, if that was the user
  'op-unsure': state({ disks: disks({ disk3: { state: null, no: 'unread' } }) }),
  'op-own': state({ disks: disks({ disk2: { ...ill.disk2, no: 'other', leads: 'else' } }) }),
  // the table is good, and the file system isn't there · Unraid misses a disk · it wants to change something, and that may be meant
  'op-mark': state({ disks: disks({ disk2: { less: 'proof' } }) }),
  'op-absent': state({ begin: { do: 'absent', name: 'disk3', else: ['parity'], pools: [], none: [] } }),
  'op-later': state({ begin: { do: 'later', name: 'disk3', else: ['stuck'] } }),
  'op-wanted': state({ begin: { do: 'wanted', what: { emulated: ['disk2'] }, pools: [], none: [] } }),
  'op-failed': state({ disks: disks({ disk2: { state: 'ok', old: true } }), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'failed' }, ops: [op({ phase: 'reboot', end: null, undo: 'nothing', told: false })] }),
  'op-astray': state({ disks: disks({ ...ill, disk2: { ...ill.disk2, no: 'unsure' } }), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'astray', op: '20261224-131500-3f1a' }, ops: [op({ phase: 'astray', no: 'astray', undo: 'nothing', ...bad })] }),
  'op-broken': state({ disks: disks({ disk2: ill.disk2 }), ops: [op({ phase: 'writing', end: null, broken: true, undo: 'nothing', ...bad })] }),
  // the array runs again: what he did stands on his page, what is still to be done, and that it can't be taken back any more
  'op-after': { ...back(), op: { auto: false, ops: [op({ undo: 'started', steps: [{ do: 'files' }, { do: 'examine' }, { do: 'parity' }] }), op({ op: '20261220-101500-77aa', at: NOW - 9e5, name: 'downloads', id: home.file.disks.find((d) => d.name === 'downloads').id, last: true, holds: true, over: true, steps: [], undo: 'started', files: [] })], away: [], saves: [] } },
  'op-after-broken': { ...open(), op: { auto: true, ops: [op({ phase: 'writing', end: null, broken: true, undo: 'started', ...bad })], away: [], saves: [] } },
};
for (const [name, s] of Object.entries(out)) fs.writeFileSync(path.join(demo, `hippocrash-${name}.json`), `${JSON.stringify(s)}\n`);
console.log(Object.keys(out).join(' '));
