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

/** Every disk but parity as the night shift names it; `look`: what he saw on it, by place — else its table is the good one, and a pool of two is never read */
function disks(look, seen = true) {
  return home.file.disks.filter((d) => d.place !== 'parity').map((d) => {
    const text = d.sheet ? d.sheet.text : d.table;
    const gpt = (d.sheet ? d.sheet.text : d.table || '').startsWith('label: gpt');
    const no = d.mates > 1 ? 'pool' : null;
    const l = { name: d.name, at: NOW - 60, no: no, state: no ? null : 'ok', seen: SEEN, now: text, parts: 1, old: false, ...(look[d.name] || {}) };
    if (!l.state) ['seen', 'now', 'parts', 'old'].forEach((k) => delete l[k]);
    return { name: d.name, place: d.place, id: d.id, size: d.size, label: gpt ? 'gpt' : 'mbr', fs: d.fs, luks: !!d.luks, text, sector: 512, no, look: seen ? l : null, start: gpt ? 32768 : 32768, end: gpt ? 16896 : 0 };
  });
}
const state = (o) => ({ v: 1, time: NOW, stopped: true, op: { v: 1, time: NOW, array: 'Stopped', stopped: true, auto: true, disks: disks({}), at: NOW - 60, job: null, said: { at: NOW - 60, do: 'look', name: '', id: '', no: null }, ops: [], saves: [], ...o } });
const d2 = home.file.disks.find((d) => d.name === 'disk2');
const file = (k, t) => `disk2-${d2.id.slice(-4)}-20261224-${t}-${k}.img`;
const op = (o) => ({ op: '20261224-131500-3f1a', at: NOW - 300, end: NOW - 290, name: 'disk2', id: d2.id, size: d2.size, label: 'gpt', stood: 'other', phase: 'ok', no: null, told: true, parity: true, files: [file('start', '141500'), file('end', '141500')], broken: false, undo: null, ...o });
/** Examined before the operation and not since: the record still says «gone», and his consulting hours know that it is back (agent/desks/hippocrash-cases.php hippoFiled()) */
const back = () => {
  const calm = JSON.parse(fs.readFileSync(path.join(demo, 'hippocrash.json'), 'utf8')).patients.find((p) => p.name === 'disk2');
  const was = home.patients.find((p) => p.name === 'disk2').cases[0].p;
  const disk2 = { ...calm, verdict: 'look', cases: [{ sit: 'table_back', level: 'look', p: was, board: { calm: true, parts: [['@table_back', 'ss']] } }] };
  return { ...home, tally: { ...home.tally, bad: 0, look: 1 }, patients: home.patients.map((p) => (p.name === 'disk2' ? disk2 : p)), file: { ...home.file, disks: home.file.disks.map((d) => (d.name === 'disk2' ? { ...d, back: true } : d)) } };
};
const ill = { disk2: { state: 'other', now: foreign(d2.size) }, downloads: { state: 'gone', now: '', parts: 0 } };

const out = {
  'op-look': state({ disks: disks({}, false), at: null, said: null }),
  'op-none': state({ auto: false, disks: disks({ disk2: { old: true } }), saves: [`disk1-${home.file.disks.find((d) => d.name === 'disk1').id.slice(-4)}-20261220-101500-start.img`] }),
  'op-ill': state({ disks: disks({ ...ill, reise: { no: 'proof', state: 'gone', now: '', parts: 0 } }) }),
  'op-works': state({ disks: disks(ill), job: { do: 'write', step: 'write', name: 'disk2', at: NOW } }),
  'op-done': state({ said: { at: NOW - 280, do: 'write', name: 'disk2', id: d2.id, no: null, op: '20261224-131500-3f1a', log: false }, ops: [op({})] }),
  'op-no': state({ disks: disks(ill), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'held_open' } }),
  'op-half': state({ disks: disks({ disk2: { state: 'end' } }), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'half', op: '20261224-131500-3f1a' }, ops: [op({ phase: 'half', no: 'half' })] }),
  'op-mine': state({ disks: disks({ disk2: { ...ill.disk2, no: 'mine' }, downloads: { ...ill.downloads, no: 'long' } }), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'mine' } }),
  'op-failed': state({ disks: disks({ disk2: { state: 'ok', old: true } }), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'failed' }, ops: [op({ phase: 'reboot', end: null, undo: 'nothing' })] }),
  'op-astray': state({ disks: disks({ ...ill, disk2: { ...ill.disk2, no: 'unsure' } }), said: { at: NOW - 20, do: 'write', name: 'disk2', id: d2.id, no: 'astray', op: '20261224-131500-3f1a' }, ops: [op({ phase: 'astray', no: 'astray', undo: 'nothing' })] }),
  'op-broken': state({ disks: disks({ disk2: { state: 'end' } }), ops: [op({ phase: 'writing', end: null, broken: true, undo: 'nothing' })] }),
  // the array runs again: what he did stands on his page, what is still to be done, and that it can't be taken back any more
  'op-after': { ...back(), op: { auto: false, ops: [op({ undo: 'started' })], saves: [] } },
  'op-after-broken': { ...home, op: { auto: true, ops: [op({ phase: 'writing', end: null, broken: true, undo: 'started' })], saves: [] } },
};
for (const [name, s] of Object.entries(out)) fs.writeFileSync(path.join(demo, `hippocrash-${name}.json`), `${JSON.stringify(s)}\n`);
console.log(Object.keys(out).join(' '));
