/* Dr. Hippocrash, the disk doctor: a card for every array disk, parity disk
   and pool; what would be lost if it failed today, and whether that is saved
   elsewhere; and when something is wrong, a board at the top in place of the
   bubble: what to leave alone, what is at stake, the safe next step.
   He writes to a disk in one place alone, the operating table: a partition
   table from his record goes back onto the disk it came from, on a click and
   with the array stopped. By himself he reads from none
   either: what Unraid has in RAM is shown as it is, everything else — the
   disk file (partition tables, which disk belongs where), fresh SMART values,
   the shares' folders — comes from an examination, on a click or on the
   user's schedule.
   The second page is that operating table. With the array stopped it is all
   that opens of him (core.js stillOpen()), from what the night shift keeps in
   RAM.
   The agent part lives in agent/desks/hippocrash*.php; the boards' sentences are
   the office's own (disk.stop.*, agent/lib/diskstate.php). */
(() => {
'use strict';

const ID = 'hippocrash';
const T = Office.scope(ID);
const { el, fmt } = Office;

const SHARES_SHOWN = 12;           // shares named before «… and n more»
const STAKES_SHOWN = 6;            // … on a board
const COUNTS = ['offsite', 'partner', 'usb'];      // a copy that doesn't die with the disk
/** A file system's mark by its own name, as «Investigate» tells them apart */
const MARKS = { ext: 'ext2/3/4', vfat: 'FAT32', swap: 'Swap', lvm: 'LVM', mdraid: 'Linux RAID', luks: 'LUKS' };
const FS = { xfs: 'XFS', zfs: 'ZFS', btrfs: 'Btrfs', reiserfs: 'ReiserFS', ntfs: 'NTFS', exfat: 'exFAT' };

let state = null;
let view = null;
let page = '';                     // his two pages: '' the consulting hours, 'table' the operating table
let again = 0;                     // asks once more while a look is under way
let asks = 0;                      // … how often it did, for the same state
let age = 0;                       // s: how old the state was when it was answered, by the server's clock
let begun = null;                  // what the user just asked for: {what: exam | read | test, name, was, seen, ran}, until its end is known
let unheard = null;                // an examination that didn't come about, or brought nothing: {what, name, text, last}, said beside its button until the next one
const unfolded = new Set();        // the cards and rows opened in this visit

const patients = () => (state && Array.isArray(state.patients) ? state.patients : []).filter((p) => p && typeof p.name === 'string');
const find = (name) => patients().find((p) => p.name === name) || null;
const cases = (p) => (Array.isArray(p.cases) ? p.cases : []);
const loss = (p) => p.loss || {};
const tally = () => (state && state.tally) || {};
const ready = () => !!state && state.phase === 'ready';
/** His last look brought nothing (hung | failed): what stands here is an old state, and nothing of it may look like news */
const trouble = () => (state && ['hung', 'failed'].includes(state.trouble) ? state.trouble : '');
/** His last look was before this start of the array (agent: old): what an accident did may show only now, so «all is well» waits for the first look since */
const aged = () => !!state && state.old === true;
const OLD = 900;                   // s: as often as he looks by himself, and then some
/** Is this how things stand now: running normally, a look that went through, not long ago */
const live = () => ready() && !trouble() && !aged() && age <= OLD;

/**
 * What only the agent knows — the disk record, the self-tests, what runs right now — stands in his own answer alone (hippoPageNow()). The kept state, the web side's for the first moment and while he is
 * away, doesn't have it: then it isn't «none yet», only not known here
 */
const told = (s) => !!s && typeof s.mapping === 'boolean';
const known = () => !!(state && state.file);
/** What he last said, now that he is away: the record and the last result of a test stand, what ran then nobody knows any more. A test that ran and no result before it: not known, never «none yet» */
function resting(s) {
  const rest = (x) => (x && x.run ? (tested(x.last) || tested(x.bad) ? { ...x, run: null } : undefined) : x);
  return { ...s, looking: false, mapping: false, file: s.file ? { ...s.file, run: null } : s.file,
    smart: s.smart && Array.isArray(s.smart.disks) ? { ...s.smart, disks: s.smart.disks.map((d) => ({ ...d, test: rest(d.test) })) } : s.smart };
}
const rested = () => { if (!Office.agent.running && told(state)) state = resting(state); };
/** … a newer kept one keeps what he last said, until he answers again */
function joined(s, last) {
  const was = Office.agent.running ? last : resting(last);
  const tests = new Map(((was.smart || {}).disks || []).map((d) => [d.id, d.test]));
  return { ...s, looking: was.looking, mapping: was.mapping, file: was.file,
    smart: s.smart && Array.isArray(s.smart.disks) ? { ...s.smart, disks: s.smart.disks.map((d) => ({ test: tests.get(d.id), ...d })) } : s.smart };
}

/** His picture, in the tabs and at the reception: with the Team Lead's red mark while a disk needs somebody at once */
function mood() {
  if (table || state) Office.setDeskMood(ID, (table ? opAway().length || opDisks().some((d) => ['gone', 'changed', 'mark'].includes(d.state) && d.todo !== 'wait') : emergencies().length) ? 'alarm' : '');
}

async function load(fresh) { return Office.loadState(ID, { fresh }, took); }
function took(j) {
  if (tookTable(j)) { mood(); return; }
  const half = !!(j.ok && j.state) && !told(j.state);
  if (half && told(state)) j = { ...j, state: joined(j.state, state) };
  if (j.ok && j.state) {
    if (!state || j.state.time !== state.time) asks = 0;
    // the kept state again, as the web side has it: it doesn't know that the look failed
    const t = j.state.trouble === undefined && state && j.state.time === state.time ? state.trouble : j.state.trouble;
    state = { ...j.state, trouble: t };
    age = typeof j.age === 'number' ? j.age : 0;
  }
  if (j.ok && j.state) ended(j.state);
  mood();
  if (view) render();
  // his looks run beside the agent, which answers at once with the last state: the page asks again until the new one is there
  clearTimeout(again);
  const going = !state || half || state.looking || state.mapping || (j.stale && !trouble());
  if (going && view && Office.agent.running && (asks < 90 || exam())) again = setTimeout(() => { if (view) { asks++; load(true); } }, half && !asks ? 50 : asks < 10 ? 700 : state && state.mapping && !state.looking ? 4000 : 2500);
}

// ------------------------------------------------------------------ work the user asked for: seen at once, where it was asked for, until its end

/** An examination or a question to a disk is under way: no second one beside it */
const busy = () => !!begun || !!(state && state.mapping);

/** Asked for by a click: said on the page before the agent has answered */
async function begin(what, action, params = {}) {
  if (busy()) return;
  unheard = null;
  begun = { what, name: params.disk || '', was: what === 'exam' ? lastAt() : what === 'why' ? foundAt(params.disk) : (smartDisks().find((d) => d.name === params.disk) || {}).read, seen: false, ran: false };
  asks = 0;
  if (view) render();
  if (await send(action, params)) return;
  begun = null;
  if (['exam', 'why', 'read'].includes(what)) unheard = { what, name: params.disk || '', text: `${T('exam.refused')} ${refusal}`.trim(), last: lastAt() };
  if (view) render();
}
const lastAt = () => (file().last || {}).at || null;
const foundAt = (name) => ((cases(find(name) || {}).find((c) => c.why) || {}).why || {}).t || null;
/** An examination that brought nothing: why, as a toast and beside its button */
function unresolved(what, name, text) {
  unheard = { what, name, text, last: lastAt() };
  Office.toast(text, true);
}
/** … there, until the next one has an end of its own. Null: nothing to say */
function lostLine(what = 'exam', name = '') {
  if (!unheard || unheard.what !== what || unheard.name !== name || (what === 'exam' && unheard.last !== lastAt())) return null;
  const c = el('div', 'callout warn hc-lost', unheard.text);
  c.setAttribute('role', 'status');
  return c;
}

/** The agent's answer: still at it, or how it ended — once, as a toast, wherever the page stands now. Only of an answer of his own (a kept state doesn't say whether anything runs) */
function ended(s) {
  if (!begun || typeof s.mapping !== 'boolean') return;
  if (exam()) begun.ran = true;
  if (s.mapping) { begun.seen = true; return; }
  if (!begun.seen || s.looking) return;                // … and the look after it, which brings the new values
  const { what, name, was } = begun;
  begun = null;
  if (what === 'exam') {
    const l = file().last || {};
    // the last one's end is still the one from before: this one left nothing behind
    if (lastAt() === was) unresolved(what, '', `${T('exam.failed')} ${T('exam.why.lost')}`);
    else if (['ok', 'partly'].includes(l.how)) Office.toast(T(l.how === 'ok' ? 'exam.done' : 'exam.done_partly'));
    else if (l.why === 'user') Office.toast(`${T('exam.ended')} ${whyText(l)}`);
    else unresolved(what, '', `${T(l.how === 'stopped' ? 'exam.ended' : 'exam.failed')} ${whyText(l) || T('exam.why.lost')}`);
  } else if (what === 'why') {
    const c = cases(find(name) || {}).find((x) => x.why);
    if (c && c.why.t !== was) Office.toast(cause(c) ? title(c) : T('found.done', { name }));
    else unresolved(what, name, `${T('exam.failed')} ${T('exam.why.lost')}`);
  } else if (what === 'read') {
    const d = smartDisks().find((x) => x.name === name);
    const mute = d && d.why === 'none';
    if (mute) Office.toast(`${name}: ${T('smart.why.none')}`);
    else if (d && d.read && d.read !== was) Office.toast(T('smart.read_done', { name }));
    else unresolved(what, name, T('smart.read_none', { name }));
  }
}

/** Why the last examination didn't go through: a sentence for each reason the agent writes */
const whyText = (l) => (l && l.why && ['stopped', 'skipped', 'failed'].includes(l.how) && Office.has(`${ID}.exam.why.${l.why}`) ? T(`exam.why.${l.why}`) : '');

/** «I am examining …», where it was asked for. one: only the line of this disk's values; null: nothing runs */
function workLine(one = '') {
  const e = exam();
  const mine = begun && begun.what === (one ? 'read' : 'exam') && (!one || begun.name === one);
  const runs = e && (one ? e.one && !e.why && e.name === one : !e.one);
  if (!mine && !runs) return null;
  const c = el('div', 'callout hc-work running');
  c.setAttribute('role', 'status');
  c.append(el('span', 'spin'), el('span', '', runs ? (one ? T('smart.reading', { name: one }) : e.stop ? T('exam.stopping', { name: e.name || '–' }) : T('exam.running', { name: e.name || '–', i: Number(e.n) || 1, of: Number(e.of) || 1 }))
    : T(begun.ran ? 'exam.ending' : 'exam.beginning')));
  if (runs && !one) {
    const b = act(T('exam.stop'), () => { b.disabled = true; send('exam_stop'); });
    if (e.stop) b.disabled = true;
    c.appendChild(b);
  }
  return c;
}
/** «Investigate», for a place that can't be mounted (agent/desks/hippocrash-why.php): the button, or that it is at work. Null: not to be had here */
function whyButton(p, c) {
  const e = exam();
  if ((begun && begun.what === 'why' && begun.name === p.name) || (e && e.why && e.name === p.name)) {
    const w = el('div', 'callout hc-work running');
    w.setAttribute('role', 'status');
    w.append(el('span', 'spin'), el('span', '', T('found.running', { name: p.name })));
    return w;
  }
  return c.ask ? idle(act(T(c.why ? 'found.again' : 'found.ask'), () => begin('why', 'why', { disk: p.name, id: p.id }), c.why ? 'small plain' : 'small'), true) : null;
}
/** The button that begins an examination: off while one runs, and while Unraid isn't in normal operation */
function examButton(cls) {
  const b = act(T('exam.now'), examAsk, cls);
  if (busy() || !ready()) b.disabled = true;
  if (!ready() && state && Office.has(`${ID}.phase.${state.phase}`)) b.title = T(`phase.${state.phase}`);
  return b;
}

// ------------------------------------------------------------------ the keyboard's place

/** Each answer draws the page anew: who works with the keyboard stays on the same control — by its place, its words and its number there */
const CONTROLS = 'button, a[href], input, select, textarea, summary';
function focusMark() {
  const a = document.activeElement;
  if (!view || !a || !view.contains(a) || !a.matches(CONTROLS)) return null;
  const home = a.closest('[data-place]');
  const all = [...(home || view).querySelectorAll(CONTROLS)];
  return { a, place: home ? home.dataset.place : '', self: a === home, tag: a.tagName, text: a.textContent, i: all.indexOf(a), n: all.filter((x) => x.tagName === a.tagName && x.textContent === a.textContent).indexOf(a) };
}
function focusBack(m) {
  if (!m || !view) return;
  if (m.a.isConnected && !m.a.disabled) { m.a.focus({ preventScroll: true }); return; }
  const home = m.place ? [...view.querySelectorAll('[data-place]')].find((x) => x.dataset.place === m.place) : view;
  if (!home) return;
  const all = [...home.querySelectorAll(CONTROLS)];
  const to = m.self ? home : all.filter((x) => x.tagName === m.tag && x.textContent === m.text)[m.n] || (all[m.i] && all[m.i].tagName === m.tag ? all[m.i] : null);
  const it = to && !to.disabled ? to : all.slice(Math.max(0, m.i)).concat(all).find((x) => !x.disabled);
  if (it) it.focus({ preventScroll: true });
}
/** Drawn anew with the keyboard's place kept: the section alone, or (render()) the page */
function keepFocus(draw) {
  const m = focusMark();
  draw();
  if (m && !view.contains(document.activeElement)) focusBack(m);
}
const redraw = () => keepFocus(() => sw.render());
/** A dialog gives the keyboard back to where it was opened */
function ask(o) {
  const m = focusMark();
  return Office.dialog({ ...o, onClose: () => focusBack(m) });
}

// ------------------------------------------------------------------ words

/** «today 01:47», «yesterday 02:10», a date */
function when(t) {
  if (!t) return T('saved.no_time');
  const key = fmt.dayKey(t);
  const now = Date.now() / 1000;
  if (key === fmt.dayKey(now)) return T('saved.today', { time: fmt.time(t) });
  if (key === fmt.dayKey(now - 86400)) return T('saved.yesterday', { time: fmt.time(t) });
  return fmt.date(t);
}

/** A disk's size as it is sold and as Unraid shows it: in steps of 1000 (8 TB) — the office's own fmt.size counts in 1024 */
function size(bytes) {
  const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
  const i = Math.max(0, Math.min(Math.floor(Math.log10(Math.max(1, Number(bytes) || 0)) / 3), units.length - 1));
  const v = (Number(bytes) || 0) / 1000 ** i;
  return `${fmt.number(v, v < 10 ? 1 : 0)} ${units[i]}`;
}

function fsName(raw) {
  const s = String(raw || '').toLowerCase();
  const plain = s.replace(/^luks:/, '');
  const name = FS[plain] || plain;
  return s.startsWith('luks:') ? Office.t('disk.fs_encrypted', { fs: name }) : name;
}

/** A disk by its name — with its serial where Unraid calls a pool's first disk like the pool itself —, or that nobody can name it */
function diskName(p) {
  if (p.name) return p.name + (p.pool === p.name && !p.array && p.id && p.sit !== 'gone' ? ` (${p.id})` : '');
  return p.nr !== undefined ? Office.t('disk.unknown_nr', { nr: p.nr }) : p.former ? Office.t('disk.unknown', { dev: p.former }) : Office.t('disk.unknown_any');
}

/** What a case's words need */
function params(c) {
  const p = c.p || {};
  return { name: diskName(p), pool: p.pool || p.name || '', was: fsName(p.was || p.fs), fs: fsName(p.fs), old: p.old || '', state: p.state || '', status: p.status || '', devs: p.devs || '',
    reason: p.reason || '', n: Number(p.n !== undefined ? p.n : p.grew) || 0, since: fmt.date(p.since), seen: fmt.date(p.seen), with: (Array.isArray(p.with) ? p.with : (c.why || {}).with || []).join(', '), other: (c.why || {}).other || '', first: (Array.isArray(p.first) ? p.first : []).join(', '), less: lessText(p.less) };
}

const FAILED = ['bare', 'last', 'reserve'];
/** What «Investigate» found, where it is the cause — not beside what the disk file says, nor where the user set another type */
const cause = (c) => (c.why && c.why.kind !== 'unknown' && ['lost', 'lost_place', 'unsure', 'locked'].includes(c.sit) && Office.has(`${ID}.found.title.${c.why.kind}`) ? c.why.kind : '');
const markName = (m) => MARKS[m] || fsName(m);
/** What lies there, an encrypted one said so: LUKS is no file system */
const foundFs = (fs) => (fs === 'luks' ? T('found.luks') : fsName(fs));
/** … in words. The disks it is about: of a pool those alone that show it */
function foundParams(c) {
  const w = c.why;
  const own = (c.p || {}).name || '';
  return { name: w.disks && w.disks.length && w.kind !== 'log' && w.disks.length < (w.seen || []).length ? w.disks.join(', ') : own, fs: foundFs(w.fs), other: w.other || '', old: (w.old || []).map(markName).join(', '),
    with: Office.namesSome(w.with || []), n: (w.with || []).length, when: when(w.t) };
}
function foundText(c) {
  const w = c.why;
  const v = foundParams(c);
  const out = [];
  if (cause(c)) {
    out.push(T(`found.${w.kind}`, v));
    if (w.kind === 'imported' && w.past) out.push(T('found.past'));
    if (['front', 'gone'].includes(w.kind) && !w.record) out.push(T('found.record_none'));
  } else if (w.kind === 'unknown') {
    if (!filedCase(c)) out.push(T('found.unknown'));          // what the disk file says of it is the cause
    if (Office.has(`${ID}.found.code.${w.code}`)) out.push(T(`found.code.${w.code}`, v));
  }
  if (out.length && w.lacks && w.code !== 'missing') out.push(T('found.lacks'));
  if (out.length && v.n) out.push(T('found.many', v));
  return out;
}
/** What it was judged by: folded, a disk after the other */
function foundSeen(p, c) {
  const seen = (c.why.seen || []).filter((x) => (x.proof || []).length);
  if (!seen.length) return null;
  const det = keepFold(el('details', 'hc-details hc-seen'), `seen:${p.name}`, false);
  det.appendChild(el('summary', '', T('seen.title')));
  seen.forEach((x) => {
    if (seen.length > 1) det.appendChild(el('h4', '', x.name));
    const words = (v) => ({ ...v, fs: foundFs(v.fs), at: fmt.number(v.at), bytes: fmt.number(v.bytes), list: (v.list || []).map(([m, at]) => `${markName(m)} (${fmt.number(at)})`).join(', ') });
    det.appendChild(list(x.proof.filter(([k]) => Office.has(`${ID}.seen.${k}`)).map(([k, v]) => T(`seen.${k}`, words(v || {})))));
    if ((x.log || []).length) det.append(el('p', '', T('seen.log')), el('pre', 'hc-log', x.log.join('\n')));
  });
  return det;
}
function title(c) {
  const p = c.p || {};
  if (cause(c)) return T(`found.title.${cause(c)}`, foundParams(c));
  if (c.sit === 'table_gone' && p.other) return T('op.state.other', params(c));
  const key = c.level === 'wait' ? 'filling' : c.sit === 'split' && p.stale ? 'split_old' : c.sit === 'exposed' && p.gone ? 'exposed_gone'
    : c.sit === 'reads' && (p.start || p.before) ? (p.start ? 'reads_start' : 'reads_before') : FAILED.includes(c.sit) ? 'failed' : ['lost_place', 'unsure'].includes(c.sit) ? 'lost' : c.sit;
  return T(`case.${key}`, params(c));
}

/** What he sees: sentences of his own, then those of the board that only explain */
function reasons(c, w) {
  const p = c.p || {};
  const v = params(c);
  const out = [];
  const say = (k) => out.push(T(`why.${k}`, v));
  if (c.level === 'wait') { /* the board says it */ }
  else if (FAILED.includes(c.sit) || ['log', 'array'].includes(c.sit)) say(p.off ? 'offline' : 'state');
  else if (['lost', 'lost_place', 'emulated', 'unsure', 'retyped', 'locked', 'gone', 'shrunk', 'idle', 'aside'].includes(c.sit)) { if (c.sit !== 'lost' || p.was) say(c.sit); }
  else if (c.sit === 'exposed' && p.gone) say('away');
  else if (filedCase(c)) {
    if (p.held) { say('mark_held'); out.push(T('errors.mark_held')); }
    else say(c.sit.endsWith('_changed') || p.after === undefined ? (c.sit === 'table_gone' && p.array ? 'table_gone_array' : c.sit) : `${c.sit}_after`);
    if (p.at && p.bytes) out.push(T('why.partition', { at: fmt.number(p.at), bytes: fmt.number(p.bytes) }));
    if (p.other) say('and_other');
    if (c.sit === 'table_less' && p.boots) say('less_boots');
    if (p.head) say(`and_head_${p.head}`);
    if (p.cant && p.cant !== 'none') out.push(opNo(p.cant, v));          // why he wouldn't operate: said here already, not only once the array is stopped
    if (p.shut) say('shut');
  } else if (c.sit === 'selftest') { say(p.read ? 'selftest_read' : 'selftest'); say('selftest_until'); }
  else if (['exposed', 'parity_gone', 'away'].includes(c.sit)) say(c.sit);
  else if (c.sit === 'beside') { say('status'); say('beside'); }
  else if (['unknown', 'disabled', 'unbuilt', 'parity_off', 'overrun'].includes(c.sit)) { say(p.what || 'status'); if (p.emulated && !['overrun', 'unbuilt'].includes(c.sit)) say('computed'); if (v.with && p.what !== 'building') say('also'); }
  else if (c.sit === 'crc') say('since');
  else if (c.sit === 'wear') {
    const grew = Object.entries(p.grew || {}).map(([a, n]) => `${attr(a)} ${fmt.number(n)}`).join(', ');
    const pending = Object.entries(p.pending || {}).map(([a, n]) => `${attr(a)} ${fmt.number(n)}`).join(', ');
    if (pending) out.push(T('why.pending', { list: pending }));
    if (grew) out.push(T('why.wear', { list: grew }));
    if (Array.isArray(p.failing) && p.failing.length) out.push(T('why.failing', { names: p.failing.join(', ') }));
  }
  if (p.cause) say(`cause_${p.cause}`);
  if (p.reason) say('reason');
  out.push(...w);
  if (c.kept) out.push(T('why.kept', { when: when(c.kept) }));
  return out;
}

const attr = (a) => (Office.has(`${ID}.attr.${a}`) ? T(`attr.${a}`) : a);

/**
 * A board's sentences by what they say: n — leave alone, s — a step, w — why. The agent gives each text's key with a letter a sentence
 * (agent/lib/diskstate.php DISKSTATE_PARTS); the text is taken apart before the names go in, so no name is ever cut. Sentences of one text that
 * follow each other stay together — but for a long way of steps, one a line. A text that has another number of sentences than letters is shown whole, never cut wrongly.
 * at: a text's key → which of the steps is its first
 */
function sentences(c) {
  const out = { n: [], s: [], w: [], at: {} };
  const v = params(c);
  const hold = Object.fromEntries(Object.keys(v).map((k) => [k, `\u0001${k}\u0001`]));
  const fill = (s) => s.replace(/\u0001(\w+)\u0001/g, (m, k) => String(v[k]));
  ((c.board && c.board.parts) || []).forEach((x) => {
    if (!Array.isArray(x) || typeof x[0] !== 'string') return;
    const key = x[0].startsWith('@') ? `${ID}.board.${x[0].slice(1)}` : `disk.stop.${x[0]}`;
    if (!Office.has(key)) return;
    const letters = String(x[1] || '');
    if (letters.includes('s')) out.at[x[0]] = out.s.length;
    const text = Office.t(key, hold);
    const parts = text.replace(/([.!?])\s+/g, '$1\u0002').split('\u0002');
    if (parts.length !== letters.length) { out[letters.startsWith('n') ? 'n' : 's'].push(fill(text)); return; }
    const way = letters.replace(/[^s]/g, '').length > 3;
    let last = '';
    parts.forEach((s, i) => {
      const k = out[letters[i]] ? letters[i] : 's';
      if (k === last && !(k === 's' && way)) out[k][out[k].length - 1] += ` ${fill(s)}`;
      else out[k].push(fill(s));
      last = k;
    });
  });
  return out;
}

// ------------------------------------------------------------------ a case: the board

/** What his disk file says: a table, a file system's mark, a header */
const filedCase = (c) => /^(?:table|mark|head)_/.test(c.sit);
const list = (items, one = false) => { const u = el(one ? 'ol' : 'ul', 'hc-list'); items.forEach((x) => u.appendChild(x.nodeType ? x : el('li', '', x))); return u; };

/** A case in full: what is so, what to leave alone, what is at stake, the next step, the details */
function caseBox(p, c, top, flat) {
  const s = sentences(c);
  const box = el('div', `hc-board ${c.sit === 'unknown' && c.level !== 'bad' ? 'hc-plain' : c.level === 'bad' ? 'hc-red' : 'hc-amber'}`);
  box.dataset.sit = c.sit;
  box.appendChild(el(top ? 'h2' : 'h3', 'hc-board-title', title(c)));
  const why = cause(c) ? [...foundText(c), ...s.w] : [...(c.why ? foundText(c) : []), ...reasons(c, s.w)];
  if (why.length) box.appendChild(el('p', '', why.join(' ')));
  if (c.why && (foundText(c).length || filedCase(c))) box.appendChild(el('p', 'hc-when', T('found.at', { when: when(c.why.t) })));
  if (s.n.length) box.append(el('h4', '', T('board.leave')), list(s.n));
  if (c.level === 'bad') box.append(el('h4', '', T('board.stake')), stake(p, c));
  if (s.s.length) {
    const steps = list(s.s, filedCase(c));
    const under = (key, ...some) => { const li = steps.children[s.at[key]]; if (li && some.filter(Boolean).length) li.appendChild(el('div', 'hc-act')).append(...some.filter(Boolean)); };
    // each button right below the step that asks for it: the examination, the diagnostics, the sheet, the operating table, the forum
    under('@exam_first', whyButton(p, c) || examButton('small'), lostLine('why', p.name) || lostLine());
    under('@exam_more', examButton('small'), lostLine());
    under('@exam_ask', examButton('small'), lostLine());
    under('@lag', ...opAuto().map((x) => el('span', '', x)));
    under('@lag_stuck', forumButton(), linkButton(T('board.diag'), '/Tools/Diagnostics'));
    under('@why_first', whyButton(p, c), lostLine('why', p.name));
    toSheet(c, s.at, steps);
    under(s.at.diag !== undefined ? 'diag' : '@diag_too', linkButton(T('board.diag'), '/Tools/Diagnostics'));
    under('@safe_op', sheetButton(), linkButton(T('board.diag'), '/Tools/Diagnostics'));
    under('@back_op', page === 'table' ? linkButton(T('board.main'), '/Main') : toTable());
    if (filedCase(c)) under('@ask', forumButton(), known() && c.sit !== 'table_lost' && s.at['@head'] === undefined ? sheetButton() : null);
    if (filedCase(c)) ['@table_less', '@mark_changed', '@mark_held', '@table_parity', 'always'].forEach((k) => under(k, forumButton()));
    box.append(el('h4', '', T('board.step')), steps);
  }
  if (/_(?:changed|less)$/.test(c.sit) && !(c.p || {}).held) box.appendChild(el('div', 'hc-act')).appendChild(act(T('file.mine'), () => mineAsk({ name: (c.p || {}).name, id: (c.p || {}).id }, c.sit === 'mark_changed')));
  const look = s.at['@why_first'] === undefined && s.at['@exam_first'] === undefined ? whyButton(p, c) : null;
  if (look) box.appendChild(el('div', 'hc-act')).append(...[look, lostLine('why', p.name)].filter(Boolean));
  const seen = c.why ? foundSeen(p, c) : null;
  if (seen) box.appendChild(seen);
  const d = caseDetails(p, c, flat);
  if (d) box.appendChild(d);
  return box;
}

/** The sheet, opened in the record's place */
function openSheet() {
  paper = true;
  if (page) { page = ''; Office.subroute(''); }
  sw.pick('file', 'route');
  render();
  Office.reveal('file.title');
}

function linkButton(text, href) {
  const a = el('a', 'btn small', text);
  a.href = href;
  return a;
}
/** To the operating table: only where he can really help */
const toTable = () => linkButton(T('op.to'), `#/${ID}/table`);
function forumButton() {
  const a = linkButton(T('board.forum'), 'https://forums.unraid.net/');
  a.target = '_blank';
  a.rel = 'noopener noreferrer';
  return a;
}
function sheetButton() {
  const b = el('button', 'btn small', T('board.to_sheet'));
  b.type = 'button';
  b.onclick = openSheet;
  return b;
}

/** Right below the step that sends to the disk record: the sheet, the header — before every other button, for that is what to do first */
function toSheet(c, at, steps) {
  const p = c.p || {};
  const d = filed().find((x) => x.name === p.name && (!p.id || x.id === p.id));
  const first = (...keys) => keys.map((k) => at[k]).find((i) => i !== undefined);
  const li = steps.children[first('@head', '@head_only', '@head_calm', '@sheet')];
  if (!li || !d) return;
  const row = el('div', 'hc-act');
  if (first('@head', '@head_only', '@head_calm') !== undefined && d.head) row.appendChild(act(T('heads.download'), () => headDownload(d), 'small'));
  if (first('@head', '@sheet') !== undefined) row.appendChild(sheetButton());
  if (row.childNodes.length) li.appendChild(row);
}

/** What is at stake: from the same loss as below — the shares without a copy elsewhere first, and when they were seen there */
function stake(p, c) {
  const l = loss(p);
  const known = Array.isArray(l.shares);
  const items = (l.one === 'unknown' && known) || filedCase(c) ? [] : [lossText(p)];        // a table gone from a disk that works: parity makes up for none of it
  if (p.kind !== 'parity') items.push(known ? T(l.shares.length ? 'loss.at_least' : 'loss.none_on_it', { when: when(l.at) }) : noShares(p));
  const shares = (known ? l.shares : []).slice(0, STAKES_SHOWN).map((x) => {
    const li = el('li', 'hc-stake');
    li.append(el('b', '', `${T('loss.share', { name: x.name })}: `), savedText(p, x));
    return li;
  });
  const more = known ? l.shares.length - shares.length : 0;
  return list([...items, ...shares, ...(more > 0 ? [T('loss.more', { n: more })] : [])]);
}

/** Which disk it is, by its serial, and what it reports: folded — flat on a board that is folded itself */
function caseDetails(p, c, flat) {
  const q = c.p || {};
  const rows = [];
  if (q.id) rows.push([T('detail.id'), q.id]);
  if (Array.isArray(q.others) && q.others.length) rows.push([T('detail.others'), q.others.join(', ')]);
  smartRows(p, q.name).forEach((r) => rows.push(r));
  if (!rows.length) return null;
  if (!flat) return fold(`case:${p.name}:${c.sit}:${q.name || ''}`, rows);
  const box = el('div', 'hc-details');
  box.append(el('h4', '', T('details')), facts(rows));
  return box;
}

function facts(rows) {
  const dl = el('dl', 'kv');
  rows.forEach(([k, v]) => dl.append(el('dt', '', k), el('dd', '', v)));
  return dl;
}

/** A fold keeps what the user chose through every redraw (the look every two minutes), for this visit */
const folds = new Map();
function keepFold(det, key, open) {
  det.open = folds.has(key) ? folds.get(key) : open;
  let shown = det.open;
  det.addEventListener('toggle', () => {
    if (det.open === shown) return;          // the page setting it (toggle comes later, for the open it was built with)
    shown = det.open;
    folds.set(key, det.open);
  });
  return det;
}

function fold(key, rows) {
  const det = keepFold(el('details', 'hc-details'), key, false);
  det.append(el('summary', '', T('details')), facts(rows));
  return det;
}

/** The SMART values of a patient's disks (of one: name), as Unraid last read them */
function smartRows(p, name) {
  const all = p.smart && typeof p.smart === 'object' ? Object.entries(p.smart) : [];
  return all.filter(([n, s]) => s && (!name || n === name)).map(([n, s]) => {
    const v = (Array.isArray(s.v) ? s.v : []).map(([a, now, grew]) => T(grew > 0 ? 'smart.grew' : 'smart.value', { what: attr(a), n: now, grew }));
    const text = [(v.length ? v.join(', ') : T(s.none ? 'smart.none' : 'smart.zero')) + '.', s.from ? T('smart.from', { when: fmt.date(s.from) }) : ''].filter(Boolean).join(' ');
    return [(all.length > 1 && !name ? `${n}: ` : '') + T('detail.smart', { when: when(s.read) }), text];
  });
}

// ------------------------------------------------------------------ the loss

function lossText(p) {
  const l = loss(p);
  const key = `loss.why.${l.why || 'unseen'}`;
  const text = T(Office.has(`${ID}.${key}`) ? key : 'loss.why.unseen', { name: p.name, n: Number(l.n) || 0, with: Office.namesSome(l.with) });
  const then = trouble() && state.looked ? `${Office.sentence(T('card.as_of', { when: when(state.looked) }))}: ` : '';
  return [then + text, l.last ? T('loss.last') : '', l.kept ? T('loss.kept', { when: when(l.kept) }) : ''].filter(Boolean).join(' ');
}

/** What the last parity check found, when that wasn't nothing: a sentence, no alarm */
function checkText() {
  const c = state && state.array && state.array.check;
  return c && Number(c.n) > 0 ? T('loss.parity_check', { n: Number(c.n), when: fmt.date(c.t) }) : '';
}

function noShares(p) {
  const l = loss(p);
  return T(l.left_out ? 'loss.shares_left_out' : never() ? 'loss.shares_never' : state.mapping && !p.asleep ? 'loss.shares_mapping' : p.asleep ? 'loss.shares_asleep' : 'loss.shares_unknown');
}

/** Does a copy elsewhere hold the share, and all of it */
const saved = (x) => COUNTS.includes(x.kind);
const whole = (x) => saved(x) && !(Array.isArray(x.less) && x.less.length);
/** Nothing of it is left then. `server` and `unset` aren't among them: there he only doesn't know */
const lost = (x) => !saved(x) && !['server', 'unset'].includes(x.kind);
const tone = (x) => (whole(x) ? 'yes' : saved(x) ? 'part' : lost(x) ? 'no' : 'open');

/** How a share is saved, in words */
function savedWords(p, x) {
  const kind = [...COUNTS, 'server', 'snapshot', 'unset'].includes(x.kind) ? x.kind : 'none';
  const text = T(`saved.${kind}`, { when: when(x.at), names: (Array.isArray(x.names) ? x.names : []).join(', '), name: x.on || p.name });
  if (!saved(x) || whole(x)) return text;
  const n = (Number(x.less_n) || x.less.length) - x.less.length;
  return `${text}, ${T(n > 0 ? 'saved.less_more' : 'saved.less', { list: x.less.join(', '), n })}`;
}
const savedText = (p, x) => el('span', `hc-saved hc-${tone(x)}`, savedWords(p, x));
/** The office's own label, where a share is saved less than set: why */
const lessChip = (x) => (x.note && Array.isArray(x.note.why) && (x.note.why.length || (x.note.missed || []).length) ? Office.backupChip(x.level, x.note) : null);

/** The shares of a place, those of the same fate in one line: what happens to them, and why */
function fates(p) {
  const lines = new Map();
  sharesOf(p).forEach((x) => {
    const chip = lessChip(x);
    // what has something of its own to say stands alone
    const key = chip || (saved(x) && !whole(x)) ? `one:${x.name}` : `${x.kind}:${(x.names || []).join()}:${x.kind === 'snapshot' && x.on ? x.on : ''}`;
    const l = lines.get(key) || { x, chip, names: [], at: [] };
    l.names.push(x.name);
    l.at.push(Number(x.at) || 0);
    lines.set(key, l);
  });
  const ul = el('ul', 'hc-fates');
  const order = { no: 0, open: 1, part: 2, yes: 3 };
  [...lines.entries()].sort(([, a], [, b]) => order[tone(a.x)] - order[tone(b.x)]).forEach(([key, l]) => {
    const id = `shares:${p.name}:${key}`;
    const all = unfolded.has(id) || l.names.length <= SHARES_SHOWN + 1;
    const li = el('li', `hc-fate hc-${tone(l.x)}`);
    const mark = el('span', 'hc-tick', { no: '✕', open: '?', part: '!', yes: '✓' }[tone(l.x)]);
    mark.setAttribute('aria-hidden', 'true');
    const box = el('div');
    box.appendChild(el('b', '', (all ? l.names : l.names.slice(0, SHARES_SHOWN)).join(', ')));
    if (!all) {
      const b = el('button', 'btn small plain', T('loss.more', { n: l.names.length - SHARES_SHOWN }));
      b.type = 'button';
      b.onclick = () => { unfolded.add(id); Office.keepInPlace(b, redraw); };
      box.append(' ', b);
    }
    // of several copies the oldest: what is newer is no worse
    const at = l.at.every(Boolean) ? Math.min(...l.at) : 0;
    const why = el('small', '', `${Office.sentence(savedWords(p, { ...l.x, at }))}.`);
    if (l.chip) why.append(' ', l.chip);
    box.appendChild(why);
    li.append(mark, box);
    ul.appendChild(li);
  });
  return ul;
}

/** What a failure takes besides: with a disk out of service already, another one costs the content of both. Then the shares of all of them, each with where it lies (`on`: its snapshots lie there too); `gap`: the disks of which they aren't known */
function together(p) {
  const l = loss(p);
  if (l.one !== 'all' || !(l.with || []).length) return p;
  const lists = [...(p.kind === 'parity' ? [] : [p]), ...l.with.map((n) => find(n) || { name: n })];
  const by = new Map();
  lists.forEach((d) => sharesOf(d).forEach((x) => by.set(x.name, { ...x, on: [...((by.get(x.name) || {}).on || []), d.name] })));
  by.forEach((x) => { x.on = Office.namesSome(x.on); });
  const seen = lists.map((d) => Number(loss(d).at) || 0);
  return { ...p, gap: lists.filter((d) => !Array.isArray(loss(d).shares)).map((d) => d.name), loss: { ...l, shares: [...by.values()], at: seen.length && seen.every(Boolean) ? Math.min(...seen) : null } };
}

/** What the shares of a place come to when all of it is gone: {text, tone}, the worst in front, the rest not kept quiet */
function toll(p) {
  if (!Array.isArray(loss(p).shares)) return { text: T('fall.all'), tone: 'no' };
  const n = bare(p), some = partly(p), open = unsure(p), gap = p.gap || [];
  const also = (...x) => x.filter(Boolean).join(', ');
  const part = some ? T('loss.partly', { n: some }) : '';
  if (gap.length) return { text: also(T('fall.all_of', { names: Office.namesSome(gap) }), n ? T('loss.bare', { n }) : '', unsureText(p), part), tone: 'no' };
  if (n) return { text: also(T('fall.bare', { n }), unsureText(p), part), tone: 'no' };
  if (open) return { text: also(noneKnown(p) ? T('fall.unset') : T('fall.open', { n: open }), part), tone: 'open' };
  if (!sharesOf(p).length) return { text: T('fall.empty'), tone: 'yes' };
  return some ? { text: T('fall.partly', { n: some }), tone: 'part' } : { text: T('fall.saved'), tone: 'yes' };
}

/** One thing that can happen, what it costs, what helps. Green only of how things stand now */
function fall(what, cost, ...kids) {
  const box = el('div', 'hc-fall');
  const head = el('p', 'hc-fall-head');
  head.append(el('b', '', cost ? `${T('fall.head', { what })} ` : what));
  if (cost) head.append(el('b', `hc-${cost.tone === 'yes' && !live() ? 'open' : cost.tone}`, cost.text));
  box.append(head, ...kids.filter(Boolean).map((k) => (k.nodeType ? k : el('p', '', k))));
  return box;
}

/** How large a disk in its place has to be. Of a pool with disks of several sizes: the like of the one that failed */
function needed(p) {
  const its = [...smartDisks(), ...gonePlaces()].filter((d) => (p.kind === 'pool' ? d.pool === p.name : d.name === p.name));
  const sizes = [...new Set(its.map((d) => (d.need && num(d.need.min) ? d.need.min : 0)))];
  return { min: sizes.length === 1 ? sizes[0] : 0, max: p.kind === 'data' && its[0] && its[0].need && num(its[0].need.max) ? its[0].need.max : 0 };
}
/** «24 TB», «16 TB to 24 TB» or «at least 8 TB»: never «at least 24 TB» next to «at most 24 TB». key: the sentence, with _same and _range beside it */
function amount(key, { min, max }) {
  const to = size(max);
  return !max || max < min ? T(key, { min: size(min) }) : size(min) === to ? T(`${key}_same`, { size: to }) : T(`${key}_range`, { min: size(min), max: to });
}
const limit = (max, min = 0) => (max && max >= min ? T('need.max', { max: size(max) }) : '');

/** What to put in its place. While a board says what to be careful with (`bad`), nothing here says «put in a new one»: only how large one has to be, for later */
function replaceText(p) {
  const n = needed(p);
  if (cases(p).some((c) => c.level === 'bad')) return [T('fall.board'), n.min ? amount('fall.need', n) : ''].filter(Boolean).join(' ');
  return [n.min ? amount('fall.put', n) : T('fall.put_like'), T(p.kind === 'pool' ? 'fall.refill' : 'fall.rebuild'), limit(n.max, n.min)].filter(Boolean).join(' ');
}
/** … where something failed already: how large its replacement has to be */
function needLine(p) {
  const n = needed(p);
  return n.min ? [amount('fall.need', n), limit(n.max, n.min)].filter(Boolean).join(' ') : '';
}

/** «What do I lose if … fails today?»: what can happen, one after the other, and which shares it would take. listed: his sentence stands above it already */
function lossBody(p, listed) {
  const l = loss(p);
  const box = el('div', 'hc-loss');
  const plain = p.kind !== 'parity' && ((l.one === 'none' && ['reserve', 'parity'].includes(l.why)) || (l.one === 'all' && !(l.with || []).length));
  // of a look that failed his sentence says it itself
  const old = !live() && state.looked && !(trouble() && (listed || !plain)) ? `${Office.sentence(T('card.as_of', { when: when(state.looked) }))}.` : '';
  const kept = [old, l.kept && !listed ? T('loss.kept', { when: when(l.kept) }) : ''].filter(Boolean).join(' ');
  const bad = cases(p).some((c) => c.level === 'bad');
  const none = bad ? null : { text: T('fall.nothing'), tone: 'yes' };
  const pool = p.kind === 'pool';
  const q = together(p);
  const known = Array.isArray(loss(q).shares);
  // the shares, or why they aren't known
  const list = () => {
    const shares = known ? (sharesOf(q).length ? fates(q) : null) : el('p', '', `${noShares(p)} `);
    if (!known && never()) shares.appendChild(workLine() || examButton());
    const at = loss(q).at;
    const gap = known && (q.gap || []).length ? el('p', '', `${T('fall.gap', { names: Office.namesSome(q.gap) })} `) : null;
    if (gap && never()) gap.appendChild(workLine() || examButton());
    return [shares, gap, known && at ? el('p', 'hc-seen', T(sharesOf(q).length ? 'loss.at_least' : 'loss.none_on_it', { when: when(at) })) : null];
  };
  if (p.kind === 'parity') {
    const what = T('fall.one', { name: p.name });
    if (l.one === 'all') box.appendChild(fall(what, toll(q), old, listed ? '' : lossText(p), ...list(), T('fall.no_way')));
    else if (l.one !== 'none') box.appendChild(fall(what, null, old, listed ? '' : lossText(p), needLine(p)));
    else box.appendChild(fall(what, l.why === 'parity_off_self' ? null : none, old, listed ? '' : lossText(p), l.why === 'parity_off_self' ? needLine(p) : l.rebuild === 'yes' ? replaceText(p) : T('fall.unsure')));
  } else if (l.one === 'none' && ['reserve', 'parity'].includes(l.why)) {
    const n = Math.max(1, Number(l.n) || 1);
    box.append(fall(pool ? T('fall.some', { n }) : T('fall.one', { name: p.name }), none, kept, pool ? '' : T('fall.carries'), replaceText(p)),
      fall(T(pool ? 'fall.pool' : 'fall.more', { n }), toll(p), ...list(), pool ? '' : T('fall.also', { n })));
  } else if (l.one === 'all') {
    const why = !(l.with || []).length ? [kept, listed && l.why !== 'stripe' ? '' : T(`fall.why.${l.why}`)] : listed ? [old] : [old, lossText(p)];
    box.appendChild(fall(T(pool && l.why !== 'single' ? 'fall.any' : 'fall.one', { name: p.name }), toll(q), ...why, ...list(), l.why === 'reserve_used' ? needLine(p) : ''));
  } else {
    // failed already, or not known: his sentence, then what is at stake
    const now = [old, listed ? '' : lossText(p), l.one === 'held' ? [l.why === 'emulated' ? T('fall.can') : '', needLine(p)].filter(Boolean).join(' ') : ''].filter(Boolean);
    if (now.length) box.appendChild(fall(T('fall.now'), null, ...now));
    box.appendChild(fall(T('loss.shares'), known && sharesOf(p).length ? stakes(p) : null, ...list()));
  }
  const links = colleagues();
  if (links && known && sharesOf(q).length) box.appendChild(links);
  return box;
}

/** … where nothing is said to be gone: how they are saved, the worst in front */
function stakes(p) {
  const n = bare(p), open = unsure(p), some = partly(p);
  const text = [n ? T('loss.bare', { n }) : '', unsureText(p), some ? T('loss.partly', { n: some }) : ''].filter(Boolean).join(', ');
  return { text: text || T('fall.saved'), tone: n ? 'no' : open ? 'open' : some ? 'part' : 'yes' };
}

/** The colleagues whose work this is: ordinary links, only to those who work here */
function colleagues() {
  const link = (id) => {
    const d = Office.desks.get(id);
    if (!d || !d.hired) return null;
    const a = el('a', '', Office.t(`${id}.name`));
    a.href = `#/${id}`;
    return a;
  };
  const [backup, restore] = [link('backup'), link('restore')];
  if (!backup || !restore) return null;
  const box = el('p', 'hc-links');
  T('loss.links', { backup: '\u0001', restore: '\u0002' }).split(/([\u0001\u0002])/).forEach((x) => box.append(x === '\u0001' ? backup : x === '\u0002' ? restore : x));
  return box;
}

const sharesOf = (p) => (Array.isArray(loss(p).shares) ? loss(p).shares : []);
const bare = (p) => sharesOf(p).filter(lost).length;
const unsure = (p) => sharesOf(p).filter((x) => tone(x) === 'open').length;
/** No backup set up at Mr. Backupsy's: he knows it of none of them, so there is nothing to count */
const noneKnown = (p) => sharesOf(p).length > 0 && sharesOf(p).every((x) => x.kind === 'unset');
/** … in words */
const unsureText = (p) => (!unsure(p) ? '' : noneKnown(p) ? T('loss.unset') : T('loss.unsure', { n: unsure(p) }));
const partly = (p) => sharesOf(p).filter((x) => saved(x) && !whole(x)).length;
/** Every one of them, the worst loss first; parity, which holds no files, last */
const byLoss = () => patients().slice().sort((a, b) => (a.kind === 'parity') - (b.kind === 'parity') || (Number(loss(b).score) || 0) - (Number(loss(a).score) || 0));

// ------------------------------------------------------------------ patients

const VERDICT = { bad: 'danger', look: 'warn', wait: 'accent', unseen: '', asleep: '', ok: 'ok' };
function verdictChip(p) {
  // «nothing stood out» only of a look that went through
  const v = VERDICT[p.verdict] === undefined || (trouble() && p.verdict === 'ok') ? 'unseen' : p.verdict;
  const c = el('span', `chip ${v === 'ok' && !live() ? '' : VERDICT[v]}`.trim(), T(`verdict.${v}`));
  c.title = T(`verdict_text.${v}`);
  return c;
}

function subLine(p) {
  const layout = Office.has(`${ID}.layout.${p.layout}`) ? T(`layout.${p.layout}`) : p.layout || '';
  return [p.kind === 'parity' ? T('card.parity') : '', p.size ? size(p.size) : '', p.fs && p.fs !== 'auto' ? fsName(p.fs) : '', layout, p.build ? buildShort(p.build) : ''].filter(Boolean).join(' · ');
}
const percent = (b) => fmt.number(Number(b.percent) || 0, 1);
const buildShort = (b) => T(b.paused ? 'card.paused' : 'card.building', { percent: percent(b) });

function card(p) {
  const key = `card:${p.name}`;
  const on = unfolded.has(key);
  const b = el('button', 'hc-pt');
  b.type = 'button';
  b.setAttribute('aria-expanded', on ? 'true' : 'false');
  b.dataset.patient = p.name;
  b.dataset.verdict = p.verdict;
  Office.place(`patient:${p.name}`, b);
  b.append(el('b', '', p.name), el('small', '', subLine(p)));
  if (p.kind === 'pool' && Array.isArray(p.members) && p.members.length > 1) {
    const m = el('span', 'hc-members');
    p.members.forEach((x) => m.appendChild(el('small', x.gone ? 'hc-no' : '', [x.name, x.size ? size(x.size) : '', x.gone ? T('card.gone') : x.asleep ? T('card.asleep') : ''].filter(Boolean).join(' · '))));
    b.appendChild(m);
  }
  if (p.fewer) b.appendChild(el('small', '', T('card.fewer', { when: fmt.date(p.fewer) })));
  b.appendChild(verdictChip(p));
  if (p.verdict === 'asleep' || p.verdict === 'unseen' || !live()) b.appendChild(el('small', '', p.looked ? T('card.as_of', { when: when(p.looked) }) : T('card.never')));
  b.onclick = () => { if (on) unfolded.delete(key); else unfolded.add(key); Office.keepInPlace(b, redraw); };
  return b;
}

/** Under the open card: what is suspicious, what would be lost, the details */
function panel(p) {
  const box = el('div', 'hc-panel');
  const above = new Set(emergencies().map((x) => x.p.name));
  if (above.has(p.name)) box.appendChild(el('p', 'hc-above', T('board.above')));
  cases(p).filter((c) => c.level !== 'bad' || !above.has(p.name)).forEach((c) => box.appendChild(caseBox(p, c, false)));
  box.append(el('h3', '', T('loss.question', { name: p.name })), lossBody(p));
  const rows = [];
  if (p.kind !== 'pool' && p.id) rows.push([T('detail.id'), p.id]);
  if (p.kind === 'pool') rows.push([T('detail.members'), (p.members || []).map((m) => [m.name, m.id].filter(Boolean).join(' ')).join(', ')]);
  if (p.fs && p.fs !== 'auto') rows.push([T('detail.fs'), fsName(p.fs)]);
  if (p.looked) rows.push([T('detail.looked'), when(p.looked)]);
  if (rows.length) box.appendChild(fold(`patient:${p.name}`, rows));
  const its = smartDisks().filter((d) => (p.kind === 'pool' ? d.pool === p.name : d.name === p.name));
  if (its.length) {
    const b = el('button', 'btn small plain', T('smart.show', { name: p.name }));
    b.type = 'button';
    b.onclick = () => { its.forEach((d) => unfolded.add(`smart:${d.name}`)); groups(its).forEach((g) => { unfolded.add(`smartg:${g.key}`); unfolded.delete(`smartshut:${g.key}`); }); sw.pick('smart', 'route'); render(); Office.reveal(`smart:${its[0].name}`); };
    box.appendChild(el('div', 'hc-act')).appendChild(b);
  }
  return box;
}

let bar = null;
function patientsBar() {
  bar = bar || Office.filterBar({ key: `${ID}.patients`, label: T('patients.filter'), only: { text: T('patients.only') }, onChange: () => sw.render() });
  return bar;
}

function patientsSection() {
  const s = el('section', 'section');
  const f = patientsBar().read();
  s.append(Office.sectionHead(T('patients.title'), tallyText(), { place: 'patients.title' }), bar.el);
  const grid = el('div', 'hc-pts');
  const fits = patients().filter((p) => (!f.only || ['bad', 'look', 'wait'].includes(p.verdict))
    && Office.fits(f.words, [p.name, p.id, subLine(p), T(`verdict.${p.verdict}`), ...(p.members || []).flatMap((m) => [m.name, m.id])]));
  // the panel takes a line of its own under its card's line; the cards after it fill that line up (desk.css: dense)
  fits.forEach((p) => { grid.appendChild(card(p)); if (unfolded.has(`card:${p.name}`)) grid.appendChild(panel(p)); });
  s.appendChild(grid);
  bar.done(fits.length, patients().length, { ...sw.note('patients'), onlyAvail: patients().some((p) => ['bad', 'look', 'wait'].includes(p.verdict)) });
  return s;
}

function tallyText() {
  const n = tally();
  const k = (what) => (Number(n[what]) > 0 ? T(`tally.${what === 'sleep' ? 'sleep' : what}`, { n: Number(n[what]) }) : '');
  const who = [Number(n.disks) > 0 ? T('count.disks', { n: Number(n.disks) }) : '', Number(n.pools) > 0 ? T('count.pools', { n: Number(n.pools) }) : ''].filter(Boolean).join(', ');
  const what = [k('bad'), k('look'), k('wait'), k('unseen')].filter(Boolean);
  if (!what.length) what.push(T(trouble() || aged() ? 'verdict.unseen' : 'tally.ok'));
  // not running normally: this is how it stood then, never how it stands
  return `${who}: ${[...what, k('sleep')].filter(Boolean).join(', ')}.${!live() && state && state.looked ? ` ${Office.sentence(T('card.as_of', { when: when(state.looked) }))}.` : ''}`;
}

// ------------------------------------------------------------------ what would I lose

function lossChip(p) {
  const l = loss(p);
  const empty = l.one === 'all' && Array.isArray(l.shares) && !l.shares.length && !(l.with || []).length;
  const one = empty ? 'empty' : ['none', 'all', 'gone', 'held', 'unknown'].includes(l.one) ? l.one : 'unknown';
  return el('span', `chip ${{ none: live() && !cases(p).some((c) => c.level === 'bad') ? 'ok' : '', all: 'danger', gone: 'danger', held: 'warn' }[one] || ''}`.trim(), T(`loss.chip.${trouble() && one === 'none' ? 'unknown' : one === 'none' && p.kind === 'parity' ? 'parity' : one}`));
}

function lossSection() {
  const s = el('section', 'section');
  s.appendChild(Office.sectionHead(T('loss.title'), T('loss.sub'), { place: 'loss.title' }));
  const table = el('div', 'table');
  byLoss().forEach((p) => {
    const key = `loss:${p.name}`;
    const r = el('div', 'row nocheck unfolds hc-row');
    Office.place(`loss:${p.name}`, r);
    const main = el('div', 'row-main');
    const name = el('button', 'row-name hc-name', p.name);
    name.type = 'button';
    const meta = el('div', 'row-meta');
    meta.append(lossChip(p));
    const n = bare(p);
    const some = partly(p);
    const open = unsure(p);
    const all = sharesOf(p).length - n - some - open;
    if (n) meta.appendChild(el('span', 'hc-no', T('loss.bare', { n })));
    if (open) meta.appendChild(el('span', 'hc-open', Office.sentence(unsureText(p))));
    if (some) meta.appendChild(el('span', 'hc-part', T('loss.partly', { n: some })));
    if (all) meta.appendChild(el('span', '', T('loss.saved', { n: all })));
    if (p.kind !== 'parity' && never() && !Array.isArray(loss(p).shares)) meta.appendChild(el('span', '', T('loss.not_yet')));
    main.append(name, el('div', 'hc-say', lossText(p)), meta);
    r.appendChild(withPicture(drawnFor(p), main));
    unfolds(r, name, key, () => lossBody(p, true));
    table.appendChild(r);
  });
  s.appendChild(table);
  return s;
}

// ------------------------------------------------------------------ SMART values, in words

const SVGNS = 'http://www.w3.org/2000/svg';
function svg(tag, attrs) {
  const n = document.createElementNS(SVGNS, tag);
  Object.entries(attrs || {}).forEach(([k, v]) => n.setAttribute(k, v));
  return n;
}

const DAY = 86400;
const COOL = 15;                   // °C: where a temperature's bar begins; it ends at the disk's own limit
const WINDOW = 30;                 // days a counter's growth is told for (agent: HIPPO_DAYS)
const smartDisks = () => (state && state.smart && Array.isArray(state.smart.disks) ? state.smart.disks : []).filter((d) => d && typeof d.name === 'string');
/** Places whose disk the server has no more, with how big the next one has to be */
const gonePlaces = () => (state && state.smart && Array.isArray(state.smart.need) ? state.smart.need : []).filter((d) => d && typeof d.name === 'string');
const num = (v) => typeof v === 'number' && Number.isFinite(v);
const along = (v, [lo, hi]) => Math.max(0, Math.min(100, ((v - lo) / (hi - lo)) * 100));
const flagged = (d) => ['bad', 'look'].includes(d.level);
const silent = (d) => ['none', 'unread', 'unsure'].includes(d.why);

/** How long it has been switched on: «3,4 Jahre», «5 Monate», «12 Tage» */
function ageText(hours) {
  const years = hours / 8766;
  if (years >= 1) { const v = Math.round(years * 10) / 10; return T('smart.years', { n: v === 1 ? 1 : 2, years: fmt.number(v, 1) }); }
  const months = Math.floor(hours / 730.5);
  return months >= 1 ? T('smart.months', { n: months }) : T('smart.days', { n: Math.max(1, Math.round(hours / 24)) });
}
/** From where Unraid warns; of an NVMe without a limit of the user's own it goes by the drive's word, which he doesn't know */
const heatText = (d) => (num(d.hot) && num(d.max) ? T('smart.temp_text', { hot: d.hot, max: d.max }) : d.kind === 'nvme' ? T('smart.temp_own') : '');
const heat = (d) => (!num(d.temp) ? '' : num(d.max) && d.temp >= d.max ? 'danger' : num(d.hot) && d.temp >= d.hot ? 'warn' : '');

/**
 * What kind of disk it is, drawn like his own picture: body, platter or chips, and its lamp, as on a real one — green: awake, dark: asleep or silent, orange: something about it stands out (the words
 * beside say so). Only the SMART list lights it: beside a disk that failed or whose table is gone, green would read as «well»
 */
const DRAWN = {
  hdd: [['rect', { x: 5, y: 2, width: 22, height: 28, rx: 3, class: 'b' }], ['circle', { cx: 16, cy: 13, r: 8, class: 'p' }], ['circle', { cx: 16, cy: 13, r: 2.2, class: 'b' }], ['path', { d: 'M23.5 24.5 L17.5 16', class: 'a' }], ['circle', { cx: 23.5, cy: 24.5, r: 1.8, class: 'k' }], ['circle', { cx: 9.5, cy: 25.5, r: 1.8, class: 'l' }]],
  ssd: [['rect', { x: 5, y: 2, width: 22, height: 28, rx: 3, class: 'b' }], ['rect', { x: 9, y: 6, width: 6, height: 7, rx: 1, class: 'p' }], ['rect', { x: 17, y: 6, width: 6, height: 7, rx: 1, class: 'p' }], ['rect', { x: 9, y: 15, width: 6, height: 7, rx: 1, class: 'p' }], ['rect', { x: 17, y: 15, width: 6, height: 7, rx: 1, class: 'p' }], ['circle', { cx: 9.5, cy: 26, r: 1.8, class: 'l' }], ['path', { d: 'M15 26 H23', class: 'a' }]],
  nvme: [['path', { d: 'M4 10 H27 A2 2 0 0 1 29 12 V14.4 A1.7 1.7 0 0 0 29 17.6 V20 A2 2 0 0 1 27 22 H4 Z', class: 'b' }], ['path', { d: 'M1 11.5 H4 M1 14.5 H4 M1 17.5 H4 M1 20.5 H4', class: 'g' }], ['rect', { x: 7, y: 12.5, width: 6.5, height: 7, rx: 1, class: 'p' }], ['rect', { x: 15, y: 12.5, width: 6.5, height: 7, rx: 1, class: 'p' }], ['circle', { cx: 24.7, cy: 16, r: 1.7, class: 'l' }]],
  usb: [['rect', { x: 6, y: 1.5, width: 20, height: 20, rx: 3, class: 'b' }], ['circle', { cx: 16, cy: 10, r: 5.8, class: 'p' }], ['circle', { cx: 16, cy: 10, r: 1.7, class: 'b' }], ['circle', { cx: 9.8, cy: 18.3, r: 1.5, class: 'l' }], ['path', { d: 'M16 21.5 V25', class: 'a' }], ['rect', { x: 12.5, y: 24.5, width: 7, height: 6, rx: 1, class: 'k' }]],
  stick: [['rect', { x: 11, y: 1.5, width: 10, height: 8.5, rx: 1, class: 'p' }], ['path', { d: 'M14 4.8 V6.8 M18 4.8 V6.8', class: 'h' }], ['rect', { x: 8, y: 9.5, width: 16, height: 21, rx: 3.5, class: 'b' }], ['path', { d: 'M12 15 H20', class: 'a' }], ['circle', { cx: 16, cy: 25, r: 1.8, class: 'l' }]],
  // the server's own parts (serverSection())
  board: [['rect', { x: 3, y: 3, width: 26, height: 26, rx: 3, class: 'b' }], ['rect', { x: 7, y: 7, width: 9.5, height: 9.5, rx: 1.2, class: 'p' }], ['rect', { x: 20, y: 7, width: 2.4, height: 11, rx: .8, class: 'p' }], ['rect', { x: 24, y: 7, width: 2.4, height: 11, rx: .8, class: 'p' }], ['path', { d: 'M8 21 H17 M8 25 H14', class: 'a' }], ['circle', { cx: 23.2, cy: 24, r: 2.4, class: 'k' }]],
  cpu: [['path', { d: 'M11 2.5 V6 M16 2.5 V6 M21 2.5 V6 M11 26 V29.5 M16 26 V29.5 M21 26 V29.5 M2.5 11 H6 M2.5 16 H6 M2.5 21 H6 M26 11 H29.5 M26 16 H29.5 M26 21 H29.5', class: 'g' }], ['rect', { x: 5.5, y: 5.5, width: 21, height: 21, rx: 2.5, class: 'b' }], ['rect', { x: 10, y: 10, width: 12, height: 12, rx: 1.5, class: 'p' }], ['path', { d: 'M13 19 H19', class: 'a' }]],
  ram: [['path', { d: 'M5 21 V24.5 M9 21 V24.5 M13 21 V24.5 M19 21 V24.5 M23 21 V24.5 M27 21 V24.5', class: 'g' }], ['rect', { x: 2, y: 8.5, width: 28, height: 13, rx: 2, class: 'b' }], ['rect', { x: 5, y: 11.5, width: 4.2, height: 6, rx: .8, class: 'p' }], ['rect', { x: 11, y: 11.5, width: 4.2, height: 6, rx: .8, class: 'p' }], ['rect', { x: 17, y: 11.5, width: 4.2, height: 6, rx: .8, class: 'p' }], ['rect', { x: 23, y: 11.5, width: 4.2, height: 6, rx: .8, class: 'p' }]],
  disk: [['path', { d: 'M9 23.5 V26.5 M12.5 23.5 V26.5 M16 23.5 V26.5 M19.5 23.5 V26.5', class: 'g' }], ['rect', { x: 1.5, y: 4, width: 3, height: 25, rx: 1, class: 'k' }], ['rect', { x: 4.5, y: 6, width: 25, height: 17.5, rx: 2, class: 'b' }], ['rect', { x: 8, y: 10, width: 9, height: 9, rx: 1, class: 'p' }], ['path', { d: 'M22 11 H26 M22 14.7 H26 M22 18.4 H26', class: 'a' }]],
  net: [['rect', { x: 4, y: 4, width: 24, height: 24, rx: 3, class: 'b' }], ['path', { d: 'M8.5 9 H23.5 V19 H20 V22.5 H12 V19 H8.5 Z', class: 'p' }], ['path', { d: 'M12.5 9.6 V13 M16 9.6 V13 M19.5 9.6 V13', class: 'g' }]],
  gpu: [['path', { d: 'M9 23.5 V26.5 M12.5 23.5 V26.5 M16 23.5 V26.5 M19.5 23.5 V26.5', class: 'g' }], ['rect', { x: 1.5, y: 5, width: 3, height: 24, rx: 1, class: 'k' }], ['rect', { x: 4.5, y: 7, width: 26, height: 16.5, rx: 2.5, class: 'b' }], ['circle', { cx: 11.5, cy: 15.2, r: 5, class: 'p' }], ['circle', { cx: 23.5, cy: 15.2, r: 5, class: 'p' }], ['circle', { cx: 11.5, cy: 15.2, r: 1.5, class: 'b' }], ['circle', { cx: 23.5, cy: 15.2, r: 1.5, class: 'b' }]],
};
function picture(kind, lamp) {
  const s = svg('svg', { viewBox: '0 0 32 32', class: `hc-kind ${lamp ? `hc-lamp-${lamp}` : ''}`.trim(), 'aria-hidden': 'true' });
  DRAWN[DRAWN[kind] ? kind : 'hdd'].forEach(([tag, attrs]) => s.appendChild(svg(tag, attrs)));
  return s;
}
/** … before a disk's name, or before a pool's: what most of its disks are. its: smartDisks() of that line; none known: nothing is drawn */
function pictureOf(its, lit = false) {
  const some = its.filter((d) => KINDS.includes(d.kind));
  if (!some.length) return null;
  const many = (k) => some.filter((d) => d.kind === k).length;
  const kind = KINDS.reduce((a, b) => (many(b) > many(a) ? b : a));
  return picture(kind, !lit ? '' : some.some((d) => d.level === 'bad') ? 'bad' : some.some(odd) ? 'look' : live() && some.some((d) => !d.asleep && !silent(d)) ? 'on' : '');
}
const drawnFor = (p) => pictureOf(smartDisks().filter((d) => d.place !== 'free' && (p.kind === 'pool' ? d.pool === p.name || d.name === p.name : d.name === p.name)));
/** The picture and what stands beside it */
function withPicture(pic, box) {
  if (!pic) return box;
  box.classList.add('hc-drawn');
  box.prepend(pic);
  return box;
}

/** A mark that never says it by its colour alone: its shape, and the words beside it */
function sign(level) {
  const s = el('span', `hc-sign ${level === 'danger' ? 'hc-sign-bad' : 'hc-sign-look'}`, level === 'danger' ? '■' : '▲');
  s.setAttribute('aria-hidden', 'true');
  return s;
}

/** A bar that fills, with nothing on it that looks as if one could move it. tone: ok | warn | danger | '' — no judgement */
function fillBar(percent, tone) {
  const b = el('div', 'hc-bar');
  b.setAttribute('aria-hidden', 'true');
  const i = el('i', tone ? `hc-bar-${tone}` : '');
  i.style.width = `${Math.max(0, Math.min(100, percent))}%`;
  b.appendChild(i);
  return b;
}
/** How near a disk is to its own limit: full is critical, the tinted end is where Unraid warns. Without a limit there is nothing to measure it by: no bar */
function heatBar(d) {
  if (!num(d.temp) || !num(d.hot) || !num(d.max) || d.hot <= COOL || d.max < d.hot) return null;
  const b = fillBar(along(d.temp, [COOL, d.max]), heat(d) || 'ok');
  const end = el('u');
  end.style.left = `${along(d.hot, [COOL, d.max])}%`;
  b.prepend(end);
  return b;
}
const lifeBar = (percent) => fillBar(percent, percent <= 10 ? 'danger' : 'ok');

/** For how many days he has followed a disk's counters, at most the window his words speak of */
const followed = (d) => (d.from ? Math.min(WINDOW, Math.max(1, Math.round((Date.now() / 1000 - d.from) / DAY))) : 0);
const counters = (d) => (Array.isArray(d.counts) ? d.counts : []).filter((c) => c && num(c.n));
/** Counters that say something now: growing ones, and sectors it can't read right now (197, 198) at any number */
const speaks = (c) => c.grew > 0 || (c.n > 0 && ['197', '198'].includes(c.a));

const dayOf = (t) => fmt.date(t).replace(/\s\S+$/, '');
/** A counter as it grew, a step where it did: only what he saw himself, never a line where nothing was seen */
function growthChart(c) {
  const steps = (Array.isArray(c.steps) ? c.steps : []).filter((s) => Array.isArray(s) && num(s[0]) && num(s[1]));
  if (steps.length < 2 || !(c.grew > 0)) return null;
  const now = Date.now() / 1000;
  const t0 = steps[0][0], v0 = steps[0][1], v1 = steps[steps.length - 1][1];
  const W = 240, H = 46, x = (t) => 3 + ((t - t0) / Math.max(1, now - t0)) * (W - 10), y = (v) => H - 5 - ((v - v0) / Math.max(1, v1 - v0)) * (H - 12);
  let path = `M${x(t0).toFixed(1)} ${y(v0).toFixed(1)}`;
  steps.slice(1).forEach(([t, v]) => { path += `H${x(t).toFixed(1)}V${y(v).toFixed(1)}`; });
  path += `H${x(now).toFixed(1)}`;
  const g = svg('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', preserveAspectRatio: 'none', 'aria-label': T('smart.chart', { what: attr(c.a), from: fmt.number(v0), to: fmt.number(v1), when: fmt.date(t0) }) });
  g.append(svg('path', { class: 'hc-growth-base', d: `M3 ${y(v0).toFixed(1)}H${W - 7}`, 'vector-effect': 'non-scaling-stroke' }), svg('path', { class: 'hc-growth-line', d: path, 'vector-effect': 'non-scaling-stroke' }));
  const plot = el('div', 'hc-growth-plot');
  const dot = el('b', 'hc-growth-dot');
  dot.style.left = `${(x(now) / W) * 100}%`;
  dot.style.top = `${(y(v1) / H) * 100}%`;
  plot.append(g, dot);
  // each step can be read: a strip as high as the plot, wider than the line
  steps.slice(1).forEach(([t, v], i) => {
    const hit = el('span', 'hc-growth-hit');
    hit.style.left = `${(x(t) / W) * 100}%`;
    hit.title = T('smart.step', { when: fmt.date(t), from: fmt.number(steps[i][1]), to: fmt.number(v) });
    plot.appendChild(hit);
  });
  const cap = el('figcaption');
  cap.append(el('span', '', `${dayOf(t0)}: ${fmt.number(v0)}`), el('span', '', T('smart.today', { n: fmt.number(v1) })));
  const box = el('figure', 'hc-growth');
  box.append(plot, cap);
  return box;
}

/** One counter in a line of the list: what, how many, how many of them new */
function countLine(c) {
  const l = el('span', 'hc-count');
  if (speaks(c)) l.appendChild(sign(''));
  l.append(`${Office.sentence(attr(c.a))} `, el('b', '', fmt.number(c.n)));
  if (c.grew > 0) l.append(' ', el('small', '', T('smart.new', { n: c.grew })));
  return l;
}

const TESTS = ['ok', 'failed', 'aborted'];
const tested = (t) => !!t && TESTS.includes(t.how);
const testKind = (x) => T(`test.kind.${x.kind === 'long' ? 'long' : 'short'}`);
/** Not known here: the agent's answer is on its way, or he is away */
const blank = () => (Office.agent.running ? '…' : '–');
const blankText = () => el('p', 'hc-quiet', Office.t(Office.agent.running ? 'common.loading' : 'agent.away_title'));
/** The self-test in two short lines */
/** Asked for its self-tests, and it said nothing one could read: neither «none yet» nor a button that does nothing */
const muteTest = (x) => x.asked && typeof x.can !== 'boolean' && !tested(x.last) && !tested(x.bad);
function testCell(d) {
  const x = d.test || {};
  const box = el('div', 'hc-cell');
  if (!d.test) { box.append(el('span', 'hc-quiet', blank())); return box; }
  if (x.run) {
    const line = el('span', 'hc-main running', `${T('test.running', { percent: fmt.number(Number(x.run.percent) || 0) })} `);
    line.appendChild(el('span', 'spin'));
    box.append(line, fillBar(Number(x.run.percent) || 0), el('small', '', testKind(x.run)));
  } else if (d.why === 'unsure') return box;
  else if (x.can === false) box.append(el('span', 'hc-quiet', T('test.cannot')));
  else if (tested(x.bad) || tested(x.last)) {
    const t = tested(x.bad) ? x.bad : x.last;               // one that found errors stands until a thorough one passes
    const line = el('span', 'hc-main', T(`test.${t.how}`));
    if (t.how === 'failed') line.prepend(sign('danger'));
    box.append(line, el('small', '', [testKind(t), t.at ? fmt.relative(t.at) : num(t.ago) ? T('test.ago', { n: t.ago }) : ''].filter(Boolean).join(', ')));
  } else box.append(el('span', 'hc-quiet', T(muteTest(x) ? 'test.mute' : x.asked ? 'test.never' : 'test.unasked')));
  return box;
}

const KINDS = ['hdd', 'ssd', 'nvme', 'usb', 'stick'];
const kindText = (d) => [KINDS.includes(d.kind) ? T(`smart.kind.${d.kind}`) : '', d.size ? size(d.size) : ''].filter(Boolean).join(' ');

/** A row that opens on a click anywhere on it but on what acts itself */
function unfolds(r, name, key, body) {
  const set = (open) => {
    const was = r.querySelector('.row-detail');
    if (was) was.remove();
    if (open) { const d = el('div', 'row-detail'); d.appendChild(body()); r.appendChild(d); unfolded.add(key); } else unfolded.delete(key);
    r.classList.toggle('open', open);
    name.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  r.onclick = (e) => {
    if (e.target.closest('a, .row-detail, [data-own]') || (e.target.closest('button') && e.target !== name)) return;
    if (String(window.getSelection && window.getSelection()).length) return;
    Office.keepInPlace(r, () => set(!unfolded.has(key)));
  };
  set(unfolded.has(key));
}

/** A disk in the list: name, temperature, age, counters, self-test — the whole row opens it */
function smartRow(d) {
  const r = el('div', `row nocheck unfolds hc-row hc-sm ${d.level === 'bad' ? 'hc-sm-bad' : d.level === 'look' ? 'hc-sm-look' : ''}`.trim());
  Office.place(`smart:${d.name}`, r);
  const cell = (label, ...kids) => { const c = el('div', 'hc-cell'); c.dataset.label = label; c.append(...kids.filter(Boolean)); return c; };
  const name = el('button', 'row-name hc-name', d.name);
  name.type = 'button';
  const who = el('div', 'hc-cell hc-who');
  const what = el('small', '', [d.model, d.place === 'free' ? d.serial : ''].filter(Boolean).map((x) => `${x} · `).join(''));          // dev1 is a name for today only
  what.appendChild(el('span', 'hc-whole', kindText(d)));
  who.append(name, what);
  if (flagged(d)) { const c = el('span', `chip ${d.level === 'bad' ? 'danger' : 'warn'}`, T(`verdict.${d.level}`)); c.title = T(`verdict_text.${d.level}`); who.appendChild(c); }
  r.appendChild(withPicture(pictureOf([d], true), who));
  if (silent(d)) { const c = cell('', el('span', 'hc-quiet', T(`smart.why.${d.why}`))); c.classList.add('hc-silent'); r.appendChild(c); }
  else {
    const t = el('span', 'hc-main', num(d.temp) ? `${fmt.number(d.temp)} °C` : T(d.asleep ? 'card.asleep' : 'smart.no_value'));
    if (!num(d.temp)) t.classList.add('hc-quiet');
    if (heat(d)) t.prepend(sign(heat(d)));
    const temp = cell(T('smart.col.temp'), t, heatBar(d), num(d.temp) && num(d.hot) ? el('small', '', T('smart.temp_from', { hot: d.hot })) : null, d.asleep && d.read ? el('small', '', T('card.as_of', { when: when(d.read) })) : null);
    const used = useText(d);
    const age = cell(T('smart.col.use'), el('span', used ? 'hc-main' : 'hc-main hc-quiet', used || T('smart.no_value')), num(d.left) ? lifeBar(d.left) : null);
    const some = counters(d).filter((c) => c.n > 0).sort((a, b) => speaks(b) - speaks(a));
    const counts = cell(T('smart.col.counts'), ...(some.length ? some.slice(0, 3).map(countLine) : [el('span', 'hc-calm', T(counters(d).length ? 'smart.all_zero' : 'smart.no_counts'))]));
    counts.classList.add('hc-counts');
    if (some.length > 3) counts.appendChild(el('small', '', T('smart.more', { n: some.length - 3 })));
    const test = testCell(d);
    test.dataset.label = T('smart.col.test');
    test.classList.add('hc-test');
    r.append(temp, age, counts, test);
  }
  unfolds(r, name, `smart:${d.name}`, () => smartBody(d));
  return r;
}

/** One value: its name, the figure, whether it grows, what it means */
function valueCard({ label, value, note, text, level, extra }) {
  const c = el('div', `hc-val ${level ? 'hc-val-look' : ''}`.trim());
  const v = el('div', 'hc-val-figure', value);
  if (level) v.prepend(sign(level));
  c.append(el('div', 'hc-val-label', label), v);
  if (note) c.appendChild(el('div', 'hc-val-note', note));
  if (extra) c.appendChild(extra);
  if (text) c.appendChild(el('p', '', text));
  return c;
}

/** The open row: every value in words, the self-test, a replacement's size, all values as Unraid names them */
function smartBody(d) {
  const box = el('div', 'hc-smart');
  const vals = el('div', 'hc-vals');
  const days = followed(d);
  const count = (c) => valueCard({ label: Office.sentence(attr(c.a)), value: fmt.number(c.n), level: speaks(c) ? 'warn' : '',
    note: c.grew > 0 ? T('smart.grew_days', { n: days, grew: fmt.number(c.grew) }) : days ? T('smart.same_days', { n: days }) : '',
    extra: growthChart(c), text: T(Office.has(`${ID}.attr_text.${c.a}`) ? `attr_text.${c.a}` : 'attr_text.other') });
  // one without a place is no patient: what no counter below shows is said here
  if (Array.isArray(d.failing) && d.failing.length) box.appendChild(el('p', 'hc-warnline', T('why.failing', { names: d.failing.join(', ') })));
  if (num(d.errors) && d.errors > 0) box.appendChild(el('p', 'hc-warnline', T('case.reads', { name: d.name, n: d.errors })));
  if (!silent(d)) {
    const loud = counters(d).filter(speaks);
    loud.forEach((c) => vals.appendChild(count(c)));
    if (num(d.temp)) vals.appendChild(valueCard({ label: T('smart.col.temp'), value: `${fmt.number(d.temp)} °C`, level: heat(d), extra: heatBar(d), text: heatText(d) }));
    if (num(d.left)) vals.appendChild(valueCard({ label: T('smart.left_title'), value: `${fmt.number(d.left)} %`, level: d.left <= 10 ? 'warn' : '', extra: lifeBar(d.left), text: T('smart.left_text') }));
    if (num(d.written)) vals.appendChild(valueCard({ label: T('smart.written_title'), value: size(d.written), text: T('smart.written_text') }));
    if (num(d.hours)) vals.appendChild(valueCard(turns(d) ? { label: T('smart.age_title'), value: ageText(d.hours), note: T('smart.hours', { n: Math.round(d.hours) }), text: T('smart.age_text') }
      : { label: T('smart.age_title'), value: T('smart.hours', { n: Math.round(d.hours) }), text: T('smart.age_text_ssd') }));
    counters(d).filter((c) => !loud.includes(c)).forEach((c) => vals.appendChild(count(c)));
    box.appendChild(vals);
  } else box.appendChild(el('p', '', T(`smart.why_text.${d.place === 'free' && d.why === 'unread' ? 'free' : d.why}`, { name: d.name })));
  if (d.why === 'unsure') return box;
  const two = el('div', 'hc-two');
  two.append(testBox(d), ...(d.place === 'free' ? [] : [needBox(d)]));
  box.appendChild(two);
  const rows = Array.isArray(d.rows) ? d.rows.filter(Array.isArray) : [];
  if (rows.length) {
    const det = keepFold(el('details', 'hc-details'), `smartall:${d.name}`, false);
    det.append(el('summary', '', T('smart.all', { n: rows.length })), allValues(rows));
    box.appendChild(det);
  }
  const foot = el('div', 'hc-foot');
  foot.append(el('span', '', d.read ? T('smart.read', { when: when(d.read) }) : T('smart.never_read')));
  if (d.why !== 'none') foot.append(...[workLine(d.name) || idle(act(T(d.asleep ? 'smart.wake_read' : 'smart.fresh'), () => begin('read', 'read', { disk: d.name, id: d.id })), true), lostLine('read', d.name)].filter(Boolean));
  box.appendChild(foot);
  return box;
}

/** Unraid's own table: its names, the raw value — for those who know them */
function allValues(rows) {
  const wrap = el('div', 'hc-table');
  const table = el('table');
  const line = (cells, tag) => { const tr = el('tr'); cells.forEach((x, i) => tr.appendChild(el(tag, i > 2 ? 'hc-wide' : i === 2 ? 'hc-raw' : '', String(x ?? '')))); return tr; };
  table.append(line(['nr', 'name', 'raw', 'value', 'worst', 'limit'].map((k) => T(`smart.table.${k}`)), 'th'), ...rows.map((x) => line(x.slice(0, 6), 'td')));
  wrap.appendChild(table);
  return wrap;
}

// ------------------------------------------------------------------ self-test, replacement

/** A button whose work the agent does: off while he is away */
function act(text, fn, cls = 'small plain') {
  const b = el('button', `btn ${cls}`.trim(), text);
  b.type = 'button';
  b.disabled = !Office.agent.running;
  b.onclick = fn;
  return b;
}

/** … and off while something of his runs; reads: also while the array doesn't */
function idle(b, reads) {
  if (busy() || (reads && !ready())) b.disabled = true;
  return b;
}

/** To the agent, from a fresh state; his answer is drawn at once. refusal: why not, the last time */
let refusal = '';
async function send(action, params) {
  refusal = '';
  if (!(await Office.freshState(ID))) { refusal = Office.t('office.stale_refused', { name: Office.t(`${ID}.name`) }); return false; }
  const j = await Office.api.post(`${ID}.${action}`, params || {});
  if (!j.ok) { refusal = Office.errorText(j.error, ID); Office.toast(refusal, true); return false; }
  if (j.state) took(j);
  return j.ok;
}

const lasts = (m) => (m >= 90 ? T('test.hours', { n: Math.round(m / 60) }) : T('test.minutes', { n: Math.max(1, Math.round(m)) }));
const NOT_NOW = ['parity', 'building', 'stopped'];

/** «I am asking …»: a test just begun or cancelled, until the disk has answered */
function asked(d) {
  if (!begun || begun.what !== 'test' || begun.name !== d.name) return null;
  const s = el('span', 'hc-work running');
  s.setAttribute('role', 'status');
  s.append(el('span', 'spin'), el('span', '', T('test.asking', { name: d.name })));
  return s;
}

function testBox(d) {
  const x = d.test || {};
  const box = el('div', 'hc-part-box');
  box.appendChild(el('h4', '', T('test.title')));
  const p = (key, params, cls = '') => box.appendChild(el('p', cls, T(key, params)));
  if (!d.test) { box.appendChild(blankText()); return box; }
  if (x.can === false) { p('test.cannot_text'); return box; }
  if (x.run) {
    const line = p('test.running_text', { kind: testKind(x.run), percent: fmt.number(Number(x.run.percent) || 0) }, 'hc-main');
    line.classList.add('running');
    line.append(' ', el('span', 'spin'));
    box.append(fillBar(Number(x.run.percent) || 0));
    if (x.run.end) p('test.until', { when: Office.scheduleWhen(x.run.end) });
    if (x.run.kind === 'long' && x.sleepy) p('test.sleepy');
    box.appendChild(el('div', 'hc-act')).appendChild(asked(d) || idle(act(T('test.stop'), () => begin('test', 'test_stop', { disk: d.name, id: d.id }))));
    return box;
  }
  if (x.refused) p('test.refused', {}, 'hc-warnline');
  if (x.unseen) p('test.unseen', {}, 'hc-warnline');
  if (tested(x.last) || tested(x.bad)) {
    [x.last, x.bad].filter(tested).forEach((t) => {
      const line = p(`test.last_${t.how}`, { kind: testKind(t), when: t.at ? when(t.at) : num(t.ago) ? T('test.ago', { n: t.ago }) : T('saved.no_time') }, 'hc-main');
      if (t.how !== 'failed') { p(`test.${t.how}_text`); return; }
      line.prepend(sign('danger'));
      p(t.what === 'read' ? 'why.selftest_read' : 'why.selftest');
      p(d.place === 'parity' ? 'board.selftest_parity' : 'board.selftest', { pool: d.pool || d.name });
      p('why.selftest_until');
    });
  } else if (muteTest(x)) { p('test.mute_text'); return box; }
  else p(x.asked ? 'test.never_text' : 'test.unasked_text');
  if (NOT_NOW.includes(x.no)) { p(`test.no.${x.no}`); return box; }
  if (flagged(d)) p('test.first_backup', {}, 'hc-warnline');
  p('test.about');
  if (d.asleep) p('test.wakes', { name: d.name });
  if (x.sleepy) p('test.sleepy');
  const row = el('div', 'hc-act');
  if (asked(d)) row.append(asked(d));
  else ['short', 'long'].forEach((kind) => row.append(idle(act(num(x[kind]) ? T(`test.start_${kind}`, { time: lasts(x[kind]) }) : T(`test.go_${kind}`), () => begin('test', 'test', { disk: d.name, id: d.id, kind })))));
  box.appendChild(row);
  return box;
}

/** How big a replacement has to be, to the byte: from the disk's own size, never a guess */
function needText(n, place) {
  if (!n || !num(n.min)) return T('need.unknown');
  return [T(n.max === n.min ? 'need.exact' : 'need.min', { bytes: fmt.number(n.min) }), place === 'parity' ? T('need.parity') : limit(n.max, n.min)].filter(Boolean).join(' ');
}
function needBox(d) {
  const box = el('div', 'hc-part-box');
  const known = d.need && num(d.need.min);
  box.append(el('h4', '', T('need.title')), el('p', 'hc-main', known ? amount('need.short', d.need) : T('need.unknown')));
  if (known) box.append(el('p', '', needText(d.need, d.place)), el('p', '', T('need.why')));
  return box;
}

// ------------------------------------------------------------------ the list: a line for the array and for every pool, its disks under it

/** A hard disk: what is behind USB doesn't say it for sure, but a solid-state disk tells what is left of it */
const turns = (d) => d.kind === 'hdd' || (d.kind === 'usb' && !num(d.left));
/**
 * How much of it is used up: the maker's own estimate, or how long a hard disk has been running. Never a solid-state disk's hours as its age:
 * many leave out the time they rest, and four months look like two
 */
function useText(d) {
  return num(d.left) ? T('smart.left', { percent: fmt.number(d.left) }) : turns(d) && num(d.hours) ? T('smart.run', { age: ageText(d.hours) }) : '';
}

/** The array, each pool, and the disks without a place, with their disks */
function groups(some) {
  const by = new Map();
  some.forEach((d) => {
    const key = d.place === 'pool' && d.pool ? `pool:${d.pool}` : d.place === 'pool' ? `pool:${d.name}` : d.place === 'free' ? 'free' : 'array';
    if (!by.has(key)) by.set(key, { key, name: ['array', 'free'].includes(key) ? T(`smart.${key}`) : key.slice(5), disks: [] });
    by.get(key).disks.push(d);
  });
  return [...by.values()];
}
const span = (its, word, key) => {
  const [lo, hi] = [its.reduce((a, b) => (b < a ? b : a)), its.reduce((a, b) => (b > a ? b : a))];
  return word(lo) === word(hi) ? word(hi) : T(key, { from: word(lo), to: word(hi) });
};

/** «1.9 to 2.4 years», «9 months to 2.4 years» */
function agesText(hours) {
  const y = (h) => fmt.number(Math.round((h / 8766) * 10) / 10, 1);
  return Math.min(...hours) >= 8766 && y(Math.min(...hours)) !== y(Math.max(...hours)) ? T('smart.years', { n: 2, years: T('smart.to', { from: y(Math.min(...hours)), to: y(Math.max(...hours)) }) }) : span(hours, ageText, 'smart.to');
}

/** «6 hard disks of 24 TB» */
function groupWhat(its) {
  if (its.length === 1) return [its[0].model, kindText(its[0])].filter(Boolean).join(' · ');
  const kind = its.every((d) => d.kind === its[0].kind) && KINDS.includes(its[0].kind) ? its[0].kind : 'any';
  const what = T(`smart.group.${kind}`, { n: its.length });
  const sizes = its.map((d) => d.size).filter(num);
  if (sizes.length < its.length) return what;
  const [lo, hi] = [size(Math.min(...sizes)), size(Math.max(...sizes))];
  return lo === hi ? T('smart.group.each', { what, size: hi }) : T('smart.group.from', { what, from: lo, to: hi });
}

const isOpen = (g) => (unfolded.has(`smartg:${g.key}`) || (g.disks.some(odd) && !unfolded.has(`smartshut:${g.key}`)));

/** Something about it is worth a look: a case, a counter, its warmth, or little left of it */
const odd = (d) => flagged(d) || !!heat(d) || (num(d.left) && d.left <= 10);
/** … and what his look says of the array, or of the pool: a disk that failed or is gone reports nothing here, and that is no «nothing stood out» */
function troubled(g) {
  const its = patients().filter((p) => ['bad', 'look'].includes(p.verdict) && (g.key === 'array' ? p.kind !== 'pool' : p.kind === 'pool' && `pool:${p.name}` === g.key));
  // … but its table says nothing of how the disk itself is: that one is counted with the disk file
  const said = its.flatMap((p) => (cases(p).length ? cases(p).filter((c) => !/^table_/.test(c.sit)).map((c) => ({ name: (c.p && c.p.name) || p.name, bad: c.level === 'bad' })) : [{ name: p.name, bad: p.verdict === 'bad' }]));
  const all = [...said, ...g.disks.filter(odd).map((d) => ({ name: d.name, bad: d.level === 'bad' || heat(d) === 'danger' }))];
  return [...new Set(all.map((x) => x.name))].map((name) => ({ name, bad: all.some((x) => x.name === name && x.bad) }));
}

/** The names of all of them, on the whole server: what the tile counts and the filter leaves */
const notable = () => new Set(groups(smartDisks()).flatMap(troubled).map((x) => x.name));

/** The line of a group: what it is, how warm, whether anything stands out */
function groupRow(g) {
  const its = g.disks;
  const open = isOpen(g);
  const r = el('div', `row nocheck unfolds hc-row hc-grp ${open ? 'open' : ''}`.trim());
  Office.place(`smartg:${g.key}`, r);
  const cell = (label, ...kids) => { const c = el('div', 'hc-cell'); if (label) c.dataset.label = label; c.append(...kids.filter(Boolean)); return c; };
  const names = (some) => Office.namesSome(some.map((d) => d.name));
  const name = el('button', 'row-name hc-name', g.name);
  name.type = 'button';
  name.setAttribute('aria-expanded', open ? 'true' : 'false');
  const warm = its.filter((d) => num(d.temp));
  const hot = warm.reduce((a, d) => (['', 'warn', 'danger'].indexOf(heat(d)) > ['', 'warn', 'danger'].indexOf(a) ? heat(d) : a), '');
  const rests = its.filter((d) => !num(d.temp) && d.asleep);
  const t = el('span', warm.length ? 'hc-main' : 'hc-main hc-quiet', warm.length ? `${span(warm.map((d) => d.temp), (v) => fmt.number(v), 'smart.to')} °C` : T(rests.length ? 'card.asleep' : 'smart.no_value'));
  if (hot) t.prepend(sign(hot));
  const out = troubled(g);
  const quiet = its.filter((d) => !odd(d) && (silent(d) || !counters(d).length));
  const unread = quiet.filter((d) => ['unread', 'unsure'].includes(d.why));
  const mute = quiet.filter((d) => !unread.includes(d));
  const say = el('div', 'hc-cell');
  say.dataset.label = T('smart.col.state');
  if (out.length) {
    const bad = out.some((x) => x.bad);
    const line = el('span', `hc-main ${bad ? 'hc-no' : 'hc-part'}`, T('smart.odd', { names: names(out) }));
    line.prepend(sign(bad ? 'danger' : ''));
    say.appendChild(line);
  } else say.appendChild(quiet.length === its.length || trouble() ? el('span', 'hc-main hc-open', T('smart.open')) : el('span', `hc-main ${live() ? 'hc-yes' : 'hc-open'}`, T('smart.fine')));
  if (unread.length) say.appendChild(el('small', '', T('smart.unread', { names: names(unread) })));
  if (mute.length) say.appendChild(el('small', '', mute.length === its.length ? T('smart.mute_all', { n: its.length }) : T('smart.mute', { n: mute.length, names: names(mute) })));
  const runs = its.filter((d) => d.test && d.test.run);
  if (runs.length) say.appendChild(el('small', 'running', T('smart.testing', { names: names(runs) })));
  const left = its.map((d) => d.left).filter(num);
  const hours = its.filter(turns).map((d) => d.hours).filter(num);
  if (left.length) say.appendChild(el('small', '', T('smart.left', { percent: fmt.number(Math.min(...left)) })));
  if (hours.length) say.appendChild(el('small', '', T('smart.run', { age: agesText(hours) })));
  r.append(withPicture(pictureOf(its, true), cell('', name, el('small', '', groupWhat(its)))), cell(T('smart.col.temp'), t, warm.length && rests.length ? el('small', '', T('smart.rests', { n: rests.length, names: names(rests) })) : null), say);
  r.onclick = (e) => {
    if (e.target.closest('button') && e.target !== name) return;
    if (String(window.getSelection && window.getSelection()).length) return;
    if (open) { unfolded.delete(`smartg:${g.key}`); unfolded.add(`smartshut:${g.key}`); } else { unfolded.add(`smartg:${g.key}`); unfolded.delete(`smartshut:${g.key}`); }
    Office.keepInPlace(r, redraw);
  };
  return r;
}

const PLACE = { parity: 0, data: 1, pool: 2 };
const LEVEL = { bad: 0, look: 1 };
const byNotice = (a, b) => (LEVEL[a.level] ?? 2) - (LEVEL[b.level] ?? 2) || (PLACE[a.place] ?? 3) - (PLACE[b.place] ?? 3);

let smartFilter = null;
function smartBar() {
  smartFilter = smartFilter || Office.filterBar({ key: `${ID}.smart`, label: T('patients.filter'), only: { text: T('patients.only') }, onChange: () => sw.render() });
  return smartFilter;
}

function smartSection() {
  const s = el('section', 'section');
  const f = smartBar().read();
  s.appendChild(Office.sectionHead(T('smart.title'), T('smart.sub'), { place: 'smart.title' }));
  if (workLine() || lostLine()) s.appendChild(workLine() || lostLine());
  if (!smartDisks().length) { s.appendChild(el('p', 'hc-today', T('smart.nothing'))); return s; }
  s.appendChild(smartFilter.el);
  const table = el('div', 'table hc-smarts');
  const head = () => {
    const h = el('div', 'hc-sm hc-sm-head');
    h.setAttribute('aria-hidden', 'true');
    ['disk', 'temp', 'use', 'counts', 'test'].forEach((k) => h.appendChild(el('span', '', T(`smart.col.${k}`))));
    return h;
  };
  const some = notable();
  const fits = smartDisks().filter((d) => (!f.only || some.has(d.name)) && Office.fits(f.words, [d.name, d.model, d.serial, kindText(d)])).sort(byNotice);
  // who looks for a disk sees it at once, without its group
  if (f.only || f.words.length) table.append(head(), ...fits.map(smartRow));
  else {
    groups(smartDisks()).forEach((g) => {
      table.appendChild(groupRow(g));
      if (!isOpen(g)) return;
      const its = el('div', 'hc-in');
      its.append(head(), ...g.disks.slice().sort(byNotice).map(smartRow));
      table.appendChild(its);
    });
  }
  s.appendChild(table);
  smartFilter.done(fits.length, smartDisks().length, { ...sw.note('smart'), onlyAvail: smartDisks().some((d) => some.has(d.name)) });
  return s;
}

// ------------------------------------------------------------------ the server itself (agent/desks/hippocrash-server.php)

const server = () => (state && state.server && typeof state.server === 'object' ? state.server : null);
const serverSays = () => { const v = server(); return !!v && !!(v.board || v.cpu || v.ram || cards().length); };
const cards = () => (server() && Array.isArray(server().cards) ? server().cards : []).filter((c) => c && typeof c.id === 'string');
/** What is noticeable about it, and the cards that wait for their slot: no fault, never counted as one */
const wrong = () => (server() && Array.isArray(server().odd) ? server().odd : []);
const slower = () => cards().filter((c) => c.why === 'slot');
const linkText = (l) => `PCIe ${l.gen} ×${l.width}`;
const gb = (v) => fmt.number(v, v < 10 ? 1 : 0);
const CARD = ['nvme', 'disk', 'net', 'gpu'];
const cardKind = (c) => T(`server.kind.${CARD.includes(c.kind) ? c.kind : 'disk'}`);
/** An NVMe goes by the name its disk has in Unraid */
const cardTitle = (c) => (c.kind === 'nvme' && (c.disks || []).length ? c.disks.join(', ') : cardKind(c));

/** One part: what it is · what there is to say · how fast, how warm. says: sentences, warn: the one that needs a look */
function partRow(pic, title, sub, says, warn, side) {
  const r = el('div', `row nocheck hc-row hc-srv ${warn ? 'hc-sm-look' : ''}`.trim());
  const who = el('div', 'hc-cell');
  who.append(el('span', 'hc-piece', title), el('small', '', sub));
  const say = el('div', 'hc-cell hc-says');
  // loud is what is so, not what to do about it: the first sentence
  const [, loud, more] = /^(.*?[.!?])(?: (\p{Lu}.*))?$/su.exec(warn || '') || [];
  if (loud) { const p = el('p', 'hc-warnline', loud); p.prepend(sign('warn')); say.appendChild(p); }
  [more, ...says].filter(Boolean).forEach((x) => say.appendChild(x.nodeType ? x : el('p', '', x)));
  const end = el('div', 'hc-cell');
  end.append(...side.filter(Boolean));
  r.append(withPicture(picture(pic), who), say, end);
  return r;
}

function boardRow(b) {
  const date = b.date ? dayOf(Date.parse(`${b.date}T12:00:00`) / 1000) : '';
  const volt = num(b.battery) ? `${fmt.number(b.battery, 2)} V` : '';
  return Office.place('server.board', partRow('board', T('server.board'), b.name, [b.bios ? T(date ? 'server.bios' : 'server.bios_only', { version: b.bios, date }) : ''], b.low ? T('server.battery_low', { volt }) : '',
    volt ? [el('span', 'hc-main', volt), el('small', '', T(b.low ? 'server.battery_weak' : 'server.battery'))] : []));
}

function cpuRow(c) {
  const b = c.braked;
  const cores = [T('server.cores', { n: c.cores }), c.threads !== c.cores ? T('server.threads', { n: c.threads }) : ''].filter(Boolean).join(', ');
  const time = b ? fmt.duration(b.s) : '';
  return Office.place('server.cpu', partRow('cpu', T('server.cpu'), `${c.seats > 1 ? `${c.seats} × ` : ''}${c.name}`,
    [`${cores}.`, !b || c.long ? '' : b.n ? T('server.braked_short', { time: b.s ? time : fmt.duration(1) }) : T('server.braked_never')], c.long ? T('server.braked_long', { time }) : '',
    num(c.temp) ? [el('span', 'hc-main', `${fmt.number(c.temp)} °C`), heatBar(c), num(c.max) ? el('small', '', T('server.brakes', { max: c.max })) : null] : []));
}

function ramRow(m) {
  const says = [];
  if (m.modules && m.slots) says.push(T('server.modules', { n: m.modules, of: m.slots }));
  if (m.speed) says.push(m.slow ? T('server.ram_slow', { speed: String(m.speed), can: String(m.can) }) : T('server.ram_speed', { speed: String(m.speed) }));
  if (typeof m.ecc === 'boolean') says.push(T(m.ecc ? 'server.ecc' : 'server.no_ecc'));
  const first = [says.join(' ')];
  if (m.test) {
    const det = keepFold(el('details', 'hc-details'), 'server:test', false);
    Office.place('server.test', det);
    const steps = el('ol', 'hc-list');
    ['1', '2', '3', '4'].forEach((n) => steps.appendChild(el('li', '', T(`server.test_${n}`))));
    det.append(el('summary', '', T('server.test')), steps);
    first.push(det);
  }
  return Office.place('server.ram', partRow('ram', T('server.ram'), [fmt.size(m.bytes), m.type].filter(Boolean).join(' '), first, '', []));
}

function cardRow(c) {
  const names = (c.disks || []).join(', ');
  const has = c.kind === 'gpu' && c.why !== 'below' ? c.slot || c.can : c.now;                  // a graphics card takes its link down by itself: what the slot gives it
  const says = [
    c.kind === 'disk' && names ? T('server.disks', { names }) : '',
    c.why === 'ok' && has ? T('server.ok', { link: linkText(has) }) : c.why === 'slot' ? T('server.slot', { can: linkText(c.can), slot: linkText(c.slot) }) : c.why === 'below' ? T('server.below', { now: linkText(c.now), slot: linkText(c.slot || c.can) }) : c.why === 'asleep' ? T('server.asleep') : c.built ? T('server.built_in') : '',
    c.tight ? T('server.tight', { n: c.tight.n, need: gb(c.tight.need), have: gb(c.tight.have) }) : '',
  ];
  const less = has && c.can && has.speed < c.can.speed;
  return Office.place(`server:${c.id}`, partRow(CARD.includes(c.kind) ? c.kind : 'disk', cardTitle(c), c.name || '', says, '',
    has ? [el('span', 'hc-main', less ? T('server.of', { now: gb(has.speed), can: gb(c.can.speed) }) : `${gb(has.speed)} GB/s`), c.can ? fillBar((has.speed / c.can.speed) * 100, less ? '' : 'ok') : null] : []));
}

function serverSection() {
  const s = el('section', 'section');
  const v = server();
  s.appendChild(Office.sectionHead(T('server.title'), T('server.sub'), { place: 'server.title' }));
  if (!serverSays()) { s.appendChild(el('p', 'hc-today', T(state && state.server === undefined ? 'server.soon' : 'server.nothing'))); return s; }
  if (v.virtual) s.appendChild(el('p', 'hc-today', T('server.virtual')));
  const table = el('div', 'table hc-files');
  table.append(...[v.board && boardRow(v.board), v.cpu && cpuRow(v.cpu), v.ram && ramRow(v.ram)].filter(Boolean));
  s.appendChild(table);
  if (cards().length) {
    s.appendChild(Office.place('server.cards', el('h3', 'hc-sub', T('server.cards'))));
    const list = el('div', 'table hc-files');
    list.append(...cards().map(cardRow));
    s.appendChild(list);
  }
  if (!v.virtual && (Office.desks.get('watchman') || {}).hired) s.appendChild(el('p', 'hc-today hc-quiet', T('server.counted')));
  return s;
}

// ------------------------------------------------------------------ the disk file

const file = () => (state && state.file && typeof state.file === 'object' ? state.file : {});
const filed = () => (Array.isArray(file().disks) ? file().disks : []).filter((d) => d && typeof d.name === 'string');
const held = () => filed().filter((d) => d.at);
/** The other disks that have a place here: missing now, or without a serial */
const rest = () => (Array.isArray(file().rest) ? file().rest : []).filter((d) => d && typeof d.name === 'string');
const LABEL = { gpt: 'GPT', mbr: 'MBR' };

/** A place in words, the same in the record and on the sheet: «Disk 1», «Parity», «Pool cache, 2 of 2». Unraid's own name (disk1) stays in the commands and their files */
function placeName(d) {
  const own = String(d.name);
  const n = (/^(?:disk|parity)(\d+)$/.exec(own) || [])[1];
  if (d.place === 'data' && n) return T('place.disk', { n });
  if (d.place === 'parity') return n ? T('place.parity_n', { n }) : T('place.parity');
  if (d.place !== 'pool' || !d.pool || !own.startsWith(d.pool)) return own;
  const at = (x) => { const s = String(x.name).slice(d.pool.length); return s === '' ? 1 : /^\d+$/.test(s) ? Number(s) : 0; };
  const its = [...filed(), ...rest()].filter((x) => x.pool === d.pool && String(x.name).startsWith(d.pool));
  const of = Math.max(1, Number(d.mates) || 0, its.length, ...its.map(at));
  if (!at(d)) return T('place.pool', { name: own });             // a pool's special device (cache~log): as Unraid calls it
  return of > 1 ? T('place.pool_n', { name: d.pool, n: at(d), of }) : T('place.pool', { name: d.pool });
}

/** What a table says, as people read it: a line a partition. Never a device's letter: tomorrow it is another disk's */
function tableLines(text) {
  const out = String(text || '').split('\n').map((l) => /^\/dev\/\S*?(\d+)\s*:\s*(.+)$/.exec(l)).filter(Boolean).map((m) => {
    const v = Object.fromEntries(m[2].split(',').map((x) => /^\s*(\w+)\s*=\s*(.*?)\s*$/.exec(x)).filter(Boolean).map((x) => [x[1], x[2].replace(/^"|"$/g, '')]));
    return T(v.uuid ? 'table.line' : 'table.line_plain', { n: m[1], start: v.start || '–', size: v.size || '–', type: v.type || '–', uuid: v.uuid || '' });
  });
  return out.length ? out : [T('table.none')];
}
/** Partitions of the record that are missing today: [[number, first byte, bytes], …] */
const lessText = (less) => (Array.isArray(less) ? less : []).map((p) => `${T('file.partition')} ${p[0]} (${size(p[2])})`).join(', ');
const tableBox = (text) => list(tableLines(text));

/** none: never examined · bare: examined, and it has no table (a pool made on whole disks) · blind: examined, and never seen mounted here, so neither table nor mark was taken */
const ODD = ['gone', 'changed', 'mark'];
/** … and not being built anew by Unraid, which writes a table of its own */
const astray = (d) => ODD.includes(d.state) && d.todo !== 'wait';
/** What is wrong with a header: the good one is kept, or isn't, or a whole one of another disk stands there, or one of its two copies is broken */
const TORN = { gone: 'heads.torn_text', lost: 'heads.lost_text', other: 'heads.other_text', half: 'heads.half_text' };
const stands = (d) => (!d.at ? 'none' : d.todo === 'wait' ? 'wait' : [...ODD, 'lag', 'alike', 'asked'].includes(d.state) ? d.state : d.state === 'none' ? (d.blind ? 'blind' : 'bare') : 'ok');
function fileChip(d) {
  const key = stands(d);
  const c = el('span', `chip ${{ gone: 'danger', changed: 'warn', mark: 'warn', lag: 'warn', asked: 'warn', ok: 'ok', alike: 'ok' }[key] || ''}`.trim(), T(`file.state.${key}`));
  c.title = T(`file.state_text.${key === 'gone' && d.lost ? 'lost' : key}`);
  return c;
}

/** What stands on a disk beside its own file system (agent: besides), in words; new: only what came while he knew the disk */
const BESIDE = { zfs_member: 'zfs', crypto_LUKS: 'luks', linux_raid_member: 'mdraid', LVM2_member: 'lvm' };
const besideName = (type) => (['gpt', 'dos', 'PMBR'].includes(type) ? T('file.beside_table') : type ? markName(BESIDE[type] || type) : T('file.beside_other'));
const beside = (d) => (Array.isArray(d.beside) ? d.beside : []);
const names = (list) => [...new Set(list)].join(', ');

function fileRow(d) {
  const r = el('div', 'row nocheck unfolds hc-row hc-file');
  Office.place(`file:${d.name}`, r);
  const where = el('div', 'hc-cell');
  const name = el('button', 'row-name hc-name', placeName(d));
  name.type = 'button';
  where.append(name, el('small', '', [size(d.size), d.fs ? fsName(d.fs) : ''].filter(Boolean).join(' · ')));
  withPicture(pictureOf(smartDisks().filter((x) => x.place !== 'free' && x.name === d.name)), where);
  const which = el('div', 'hc-cell');
  which.append(el('span', 'hc-serial', d.id || '–'), el('small', '', d.at ? T(d.asleep ? 'file.slept' : 'file.checked', { when: when(d.at) }) : T('file.never')));
  const st = el('div', 'hc-cell hc-end');
  st.appendChild(fileChip(d));
  if (d.head) st.appendChild(el('small', '', T('heads.kept')));
  const fresh = beside(d).filter((b) => b.t);
  if (fresh.length) st.appendChild(el('small', 'hc-warnline', T('file.beside_new', { what: names(fresh.map((b) => besideName(b.type))) })));
  r.append(where, which, st);
  unfolds(r, name, `file:${d.name}`, () => fileBody(d));
  return r;
}

function fileBody(d) {
  const box = el('div', 'hc-smart');
  if (!d.at) { box.appendChild(el('p', '', T('file.none_text'))); return box; }
  if (d.torn) box.appendChild(el('p', 'hc-warnline', T(TORN[d.torn] || TORN.gone)));
  const way = (what) => (d.place === 'parity' ? T('sheet.no_parity', { names: placeName(d) }) : T(d.way && d.way[what] ? 'file.way' : 'file.no_way'));
  // what there is to do about its table is the agent's word alone (todo): the same as on the board, the operating table and the sheet
  const todo = () => (d.place === 'parity' ? T('sheet.no_parity', { names: placeName(d) }) : Office.has(`${ID}.file.todo.${d.todo}`) ? T(`file.todo.${d.todo}`, { examine: T('exam.now') }) : '');
  const since = d.since || null;
  if (d.todo === 'wait') box.appendChild(el('p', '', T('file.todo.wait')));
  else if (d.state === 'gone') {
    box.appendChild(el('p', 'hc-warnline', [T(d.lost ? 'file.lost_text' : d.other ? 'file.other_text' : 'file.gone_text'), since ? T('file.noticed', { when: when(since) }) : '', todo()].filter(Boolean).join(' ')));
    const b = d.todo === 'operate' ? toTable() : d.todo === 'forum' && d.place !== 'parity' ? forumButton() : null;
    if (b) box.appendChild(el('div', 'hc-act')).appendChild(b);
  } else if (d.state === 'changed') {
    box.appendChild(el('p', 'hc-warnline', T(d.shut ? 'file.changed_shut' : 'file.changed_text', { was: when(d.was_at), now: when(since || d.at), ok: T('file.mine') })));
    box.appendChild(el('div', 'hc-act')).appendChild(act(T('file.mine'), () => mineAsk(d, false)));
  } else if (d.state === 'lag') box.appendChild(el('p', 'hc-warnline', T('file.lag_text')));
  else if (d.state === 'asked') box.appendChild(el('p', 'hc-warnline', [T('file.state_text.asked'), T('file.todo.examine', { examine: T('exam.now') })].join(' ')));
  else if (d.state === 'alike' && (d.less || []).length) {
    box.appendChild(el('p', 'hc-warnline', T('file.less_text', { less: lessText(d.less), ok: T('file.mine') })));
    box.appendChild(el('div', 'hc-act')).appendChild(act(T('file.mine'), () => mineAsk(d, false)));
  }
  else if (d.state === 'alike') box.appendChild(el('p', '', T('file.alike_text')));
  if (d.state === 'mark') {
    box.appendChild(el('p', 'hc-warnline', d.part ? `${T('file.mark_gone', { when: when(d.since || d.at) })} ${way('marks')}` : `${T('file.mark_text', { when: when(d.since || d.at) })}${d.held ? '' : ` ${T('file.mark_own')}`}`));
    if (!d.part && d.held) box.appendChild(el('p', '', T('errors.mark_held')));             // no button: nobody made it anew
    else if (!d.part) box.appendChild(el('div', 'hc-act')).appendChild(act(T('file.mine'), () => mineAsk(d, true)));
  }
  const rows = [[T('detail.id'), d.id], [T('file.bytes'), T('file.bytes_n', { n: fmt.number(d.size), sector: d.sector || 512 })]];
  if (d.fs) rows.push([T('detail.fs'), fsName(d.fs)]);
  if (d.uuid) rows.push(['UUID', d.uuid]);
  if (beside(d).length) rows.push([T('file.beside'), names(beside(d).map((b) => (b.t ? T('file.beside_since', { what: besideName(b.type), when: when(b.t) }) : besideName(b.type))))]);
  if (d.luks) rows.push([T('heads.title'), d.head ? T('heads.row_kept', { when: when(d.head) }) : T('heads.row_none')]);
  if (d.lost && d.lost.at && d.lost.bytes) rows.push([T('file.partition'), T('file.partition_at', { at: fmt.number(d.lost.at), bytes: fmt.number(d.lost.bytes) })]);
  if (d.before) rows.push([T('heads.before'), T('heads.row_before', { when: when(d.before) })]);
  box.appendChild(facts(rows));
  if (d.sheet && d.sheet.beside && !d.sheet.no) box.appendChild(el('p', 'hc-warnline', T(`sheet.beside_${d.sheet.beside}`, { names: placeName(d) })));
  if (d.head || d.before) {
    const row = box.appendChild(el('div', 'hc-act'));
    if (d.head) row.appendChild(act(T('heads.download'), () => headDownload(d)));
    if (d.before) row.appendChild(act(T('heads.download_before'), () => headDownload(d, true)));
  }
  if (['bare', 'blind'].includes(stands(d))) { box.appendChild(el('p', '', T(`file.state_text.${stands(d)}`))); return box; }
  box.append(el('h4', '', T('file.table', { kind: LABEL[d.label] || '–' })), tableBox(d.table));
  const older = (Array.isArray(d.was) ? d.was : []).filter((x) => x && x.t);
  if (older.length) {
    const det = keepFold(el('details', 'hc-details'), `was:${d.name}`, d.state === 'changed');
    det.appendChild(el('summary', '', T('file.older', { n: older.length })));
    older.forEach((x) => det.append(el('p', '', T('card.as_of', { when: fmt.date(x.t) })), tableBox(x.table)));
    box.appendChild(det);
  }
  return box;
}

/** «That was me»: asked once more, with what holds from then on */
function mineAsk(d, mark) {
  ask({ title: T('mine.ask', { name: d.name }), body: T(mark ? 'mine.mark' : 'mine.table'),
    buttons: [{ text: Office.t('common.cancel'), kind: '' }, { text: T('file.mine'), act: () => send('mine', { disk: d.name, id: d.id }) }] });
}

/** A header as a file, for a place that isn't this server; before: the one before it */
async function headDownload(d, before = false) {
  const j = await Office.api.post(`${ID}.head`, { disk: d.name, id: d.id, before });
  if (!j.ok || !j.file) { Office.toast(Office.errorText(j.error, ID), true); return; }
  save(new Blob([Uint8Array.from(atob(j.file.data), (c) => c.charCodeAt(0))], { type: 'application/gzip' }), j.file.name);
}
function save(blob, name) {
  const a = el('a');
  a.href = URL.createObjectURL(blob);
  a.download = name;
  document.getElementById('sso').appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 10000);
}

/** What it is good for and what it isn't, side by side: the limit stands where the help stands */
function fileUse() {
  const two = el('div', 'hc-two');
  const part = (title, keys, cls, mark) => {
    const b = el('div', `hc-part-box ${cls}`);
    const u = el('ul', 'hc-marks');
    keys.forEach((k) => { const li = el('li'); const m = el('span', 'hc-tick', mark); m.setAttribute('aria-hidden', 'true'); li.append(m, el('span', '', T(k))); u.appendChild(li); });
    b.append(el('h4', '', title), u);
    return b;
  };
  const has = (what) => !held().length || filed().some((d) => d.way && d.way[what]);          // only what stands on the sheet
  two.append(part(T('file.helps'), [...(has('table') ? ['file.helps_table'] : []), ...(has('marks') ? ['file.helps_mark'] : []), 'file.helps_place'], 'hc-helps', '✓'), part(T('file.not'), ['file.not_format', 'file.not_else', 'file.not_dead'], 'hc-nots', '✕'));
  return two;
}

/** The switch for the headers of encrypted disks: off unless the user wants it, the reasons for and against beside it */
function headsBox() {
  const h = file().heads || {};
  const n = Number(h.n) || 0;
  const torn = Object.keys(TORN).filter((k) => filed().some((d) => d.torn === k));
  const box = el('div', 'hc-part-box');
  box.appendChild(el('h4', '', T('heads.title')));
  if (!n && !h.on) { box.appendChild(el('p', '', T('heads.none'))); return box; }
  const label = el('label', 'check');
  const cb = el('input');
  cb.type = 'checkbox';
  cb.checked = !!h.on;
  cb.disabled = !Office.agent.running;
  cb.onchange = () => { const want = cb.checked; cb.checked = !want; headsAsk(want); };
  const words = el('span', '', T('heads.switch'));
  words.appendChild(el('small', '', !h.on ? T('heads.off') : h.at ? T('heads.on', { when: when(h.at) }) : T('heads.on_none')));
  label.append(cb, words);
  box.append(label, el('p', '', T('heads.why')), el('p', '', T('heads.risk')), ...(h.on ? [el('p', '', T('heads.again'))] : []));
  torn.forEach((k) => box.appendChild(el('p', 'hc-warnline', T(TORN[k]))));
  return box;
}
function headsAsk(on) {
  ask({ title: T(on ? 'heads.ask_on' : 'heads.ask_off'), body: T(on ? 'heads.ask_on_text' : 'heads.ask_off_text'),
    buttons: [{ text: Office.t('common.cancel') }, { text: T(on ? 'heads.do_on' : 'heads.do_off'), kind: on ? '' : 'danger', act: () => send('heads', { on }) }] });
}

/** Where the file itself lies, and which of its places dies with what: only what is so on this server (the rest: help.home). A header on the very disk it opens is locked in with it */
function homeBox() {
  const box = el('div', 'hc-part-box');
  const h = file().home || {};
  const boot = h.boot === 'disk' ? 'disk' : 'stick';
  const folder = h.on ? T('home.folder_on', { name: h.on }) : T('home.folder');
  const p = (key, vars) => box.appendChild(el('p', '', T(`home.${key}`, vars)));
  box.appendChild(el('h4', '', T('home.title')));
  if (h.flash && h.same) p('same', { name: h.on });
  else p(`${h.flash ? 'twice' : 'once'}.${boot}`, { folder });
  // two places, two ways into a backup: with what Unraid starts from, or with the data folder
  p(h.flash && h.saved ? `saved.${boot}` : (h.partners || []).length ? 'saved.partner' : h.away ? 'saved.folder' : h.unset ? 'unset' : 'unsaved');
  p('print');
  if ((file().heads || {}).on && file().heads.at) p(`heads_${(h.partners || []).length ? 'partner' : h.away ? 'away' : h.unset ? 'unset' : 'here'}`);
  const inside = filed().filter((d) => d.head && d.pool && d.pool === h.on);
  if (inside.length) p('heads_inside', { names: inside.map((d) => placeName(d)).join('; '), n: inside.length }).className = 'hc-warnline';
  return box;
}

let paper = false;                 // the sheet stands in the file's place
function fileSection() {
  const s = el('section', 'section');
  const has = held().length > 0;
  const turn = has ? act(T(paper ? 'sheet.back' : 'sheet.show'), () => { paper = !paper; redraw(); }, paper ? 'small plain' : 'small') : null;
  if (turn) turn.disabled = false;
  s.appendChild(Office.sectionHead(T('file.title'), T('file.sub'), ...(turn ? [turn] : []), { place: 'file.title' }));
  if (!known()) { s.appendChild(blankText()); return s; }
  if (workLine() || lostLine()) s.appendChild(workLine() || lostLine());
  if (paper && has) { s.appendChild(sheetPart()); return s; }
  if (!has) {
    const e = el('div', 'hc-free');
    e.append(Office.avatar(ID, true), el('p', '', T('file.empty')), el('small', '', T('file.empty_text')));
    const row = el('div', 'hc-act');
    row.append(examButton(''), act(T('exam.plan'), planAsk, 'plain'));
    e.appendChild(row);
    s.append(e, fileUse());
    return s;
  }
  const table = el('div', 'table hc-files');
  const first = (d) => (astray(d) ? ODD.indexOf(d.state) : ODD.length);
  filed().slice().sort((a, b) => first(a) - first(b)).forEach((d) => table.appendChild(fileRow(d)));
  const two = el('div', 'hc-two');
  two.append(headsBox(), homeBox());
  s.append(fileUse(), el('p', 'hc-today', T('file.ages')), el('p', 'hc-today', T('file.writes')), table, two);
  return s;
}

// ------------------------------------------------------------------ the sheet: a file for the day the server doesn't start

/**
 * The sheet as a node: shown on the page and downloaded as it stands here. copy(code): a block's copy button. Printed, or made a PDF of, it has no commands (hc-sheet-file): copied from a PDF hardly one
 * comes out as it was, and nobody types them. What is left is worth a page of paper: what to do first, and which disk goes where. First what holds on any bad day, in the order of his boards; then which disk goes where; then the ways back.
 * Its commands are the agent's (hippoSheetOf()), word for word as they were tried; a disk it has none for is named with the reason
 */
function sheet(copy) {
  const p = el('article', 'hc-sheet');
  const steps = (keys) => { const ol = el('ol'); keys.forEach((k) => ol.appendChild(el('li', '', [k].flat().map((x) => T(`sheet.${x}`, { now: T('exam.now') })).join(' ')))); return ol; };
  const loud = (text) => el('p', 'hc-sheet-stop', text);
  const has = (d, what) => !!(d.sheet && Array.isArray(d.sheet[what]) && d.sheet[what].length);
  const his = held().filter((d) => d.todo === 'operate').map((d) => placeName(d));
  // where every other place says «write nothing back», the sheet says it too, above everything and again at the disk: whoever helps in the forum needs its blocks all the same
  const leave = held().filter((d) => d.todo === 'forum' && ['table', 'marks', 'head'].some((what) => has(d, what)));
  const easier = [...(his.length ? [loud(T('sheet.op', { names: his.join('; ') }))] : []), ...(leave.length ? [loud(T('sheet.ask', { names: leave.map((d) => placeName(d)).join('; ') }))] : [])];
  p.append(el('h1', '', T('sheet.title', { host: Office.config.host || 'Unraid' })), el('p', '', T('sheet.sub', { when: fmt.date(file().at) })),
    el('h2', '', T('sheet.first')), ...easier, steps(['f1', 'f2', 'f3', 'f4']),
    el('h2', '', T('sheet.places')), loud(T('sheet.only_if', { when: fmt.date(file().at) })), el('p', '', T('sheet.parity')));
  const table = el('table');
  const line = (cells, tag) => { const tr = el('tr'); cells.forEach((x) => { const c = el(tag); c.append(...[x].flat()); tr.appendChild(c); }); return tr; };
  table.append(line(['place', 'serial', 'size', 'fs'].map((k) => T(`sheet.col.${k}`)), 'th'));
  [...filed(), ...rest()].forEach((d) => table.append(line([[placeName(d), ...(d.at ? [] : [el('br'), T('sheet.unseen')])], d.id || '–', size(d.size), d.place === 'parity' ? T('sheet.no_fs') : fsName(d.fs)], 'td')));
  p.append(table);

  // the ill ones first: whoever takes the first block there is, is at the right disk
  const ill = (d) => (['gone', 'changed', 'mark'].includes(d.state) ? 0 : 1);
  const some = (what) => held().filter((d) => has(d, what)).sort((a, b) => ill(a) - ill(b));
  const none = (why) => held().filter((d) => d.sheet && d.sheet.no === why).map((d) => placeName(d));
  const only = el('div', 'hc-sheet-file');
  if (['table', 'marks', 'head'].some((what) => some(what).length)) {
    p.append(el('p', 'hc-sheet-print', T('sheet.on_paper', { copy: Office.t('common.copy') })), only);
    const halts = ['unread', 'nameless'].map((k) => [k, held().filter((d) => d.sheet && !d.sheet.no && d.sheet.beside === k && ['table', 'marks', 'head'].some((what) => has(d, what))).map((d) => placeName(d))]).filter(([, who]) => who.length);
    if (halts.length) only.append(...halts.map(([k, who]) => loud(T(`sheet.beside_${k}`, { names: who.join('; ') }))));
    only.append(el('h2', '', T('sheet.how')), loud(T('sheet.paste', { copy: Office.t('common.copy') })), steps(['w1', 'w2', 'w3', 'w4', some('head').length ? ['w5', 'w5_head'] : 'w5']));
  }
  const part = (what, title, intro) => {
    if (!some(what).length) return;
    only.append(el('h2', '', T(title)), ...intro);
    some(what).forEach((d) => {
      const b = el('section', 'hc-sheet-disk');
      b.append(el('h3', '', `${placeName(d)} · ${d.id}`),
        el('p', '', [T('file.bytes_n', { n: fmt.number(d.size), sector: d.sector || 512 }), what === 'table' ? LABEL[d.sheet.label || d.label] : '', T('card.as_of', { when: fmt.date(what === 'head' ? d.head : d.sheet.t || d.at) })].filter(Boolean).join(' · ')), ...(leave.includes(d) ? [loud(T('sheet.ask', { names: placeName(d) }))] : []));
      d.sheet[what].forEach(([k, code], i) => {
        const pre = el('pre', 'code', code);
        pre.dataset.cmd = '1';                          // in the file broken only between two words of the shell (Office.paperCommands): marked and copied by hand it still is the same command
        b.append(el('h4', '', `${i + 1}. ${T(`sheet.do.${k}`)}`), ...(d.luks && what === 'table' && k === 'write' ? [loud(T('sheet.luks'))] : []), pre, copy(code));      // right above the one block that writes the table
      });
      if (what === 'table') b.append(el('h4', '', T('sheet.should')), tableBox(d.sheet.text));
      only.appendChild(b);
    });
  };
  const array = (what, ...keys) => (some(what).some((d) => d.place === 'data') ? keys : []);         // written through md: what that asks of the array, and parity is looked at afterwards
  // an encrypted disk: its mark is the first bytes of its header. Which of the two it is, he says; the mark written before a broken header makes the header's own block stop (testHippoHeadBlock)
  const both = some('head').some((d) => has(d, 'marks'));
  part('table', 'sheet.steps', [steps(['t1', 't2', ['open', some('marks').length ? 'not_table' : 'not'], ...array('table', 't3')]), el('p', '', T('sheet.limit'))]);
  part('marks', 'sheet.marks', [steps(['m1', ...(both ? ['m0'] : []), 'm2', ...array('marks', 'a1', 'a2'), 'm3', ['open', both ? 'not_marks' : 'not'], ...array('marks', 'm4'), 'm5'])]);
  part('head', 'sheet.heads', [steps([...(both ? ['h0'] : []), ...array('head', 'a1', 'a2'), 'h1', 'h2', 'h3', ['open', 'not'], 'h4', ...array('head', 'm4')])]);
  const bare = held().filter((d) => d.sheet && !d.sheet.no && !['table', 'marks', 'head'].some((what) => has(d, what))).map((d) => placeName(d));
  const without = [...['pool', 'other', 'moved', 'kind', 'parity'].map((k) => [k, none(k)]), ['way', [...none('way'), ...bare]]].filter(([, names]) => names.length);
  if (without.length) p.append(el('h2', '', T('sheet.without')), ...without.map(([k, names]) => el('p', '', T(`sheet.no_${k}`, { names: names.join('; ') }))));
  return p;
}

const PAPER = '@page{margin:14mm}body{font:11pt/1.45 sans-serif;margin:14mm}@media print{body{margin:0}}h1{font-size:17pt;margin:0}h2{font-size:12.5pt;margin:7mm 0 2mm}h3{font-size:11pt;margin:5mm 0 1mm;overflow-wrap:anywhere}h4{font-size:9.5pt;margin:2.5mm 0 1mm}p{margin:0 0 2mm}'
  + 'table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:1.2mm 3mm 1.2mm 0;border-bottom:1px solid;vertical-align:top;overflow-wrap:anywhere}pre{font:8.5pt/1.4 monospace;white-space:pre-wrap;border:1px solid;padding:2mm;margin:1mm 0}'
  + 'li{margin:1mm 0}h2,h3,h4,h3+p{break-after:avoid}pre,tr{break-inside:avoid}.hc-sheet-stop{border:2px solid;padding:2mm;font-weight:bold}.hc-copy{font:inherit;font-size:10pt;margin-bottom:2mm}.hc-sheet-print{display:none}@media print{.hc-sheet-file{display:none}.hc-sheet-print{display:block}}';
/**
 * The downloaded sheet's own script: a block's button copies the command as the agent wrote it — by the browser's clipboard, else the old way, else the text is marked for the
 * user's own Ctrl+C. It asks nobody anything; without scripts the buttons stay hidden
 */
const COPY = `document.querySelectorAll('.hc-copy').forEach(function (b) {
  b.hidden = false;
  var pre = b.previousElementSibling;
  function say(text) { var was = b.dataset.name; b.textContent = text; setTimeout(function () { b.textContent = was; }, 2500); }
  function old() {
    var t = document.createElement('textarea'), ok = false;
    t.value = b.dataset.text; t.style.cssText = 'position:fixed;top:0;left:0;opacity:0'; document.body.appendChild(t); t.select();
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    t.remove();
    if (ok) { say(b.dataset.done); return; }
    var r = document.createRange(), s = getSelection();
    r.selectNodeContents(pre); s.removeAllRanges(); s.addRange(r); say(b.dataset.mark);
  }
  b.onclick = function () { if (navigator.clipboard) navigator.clipboard.writeText(b.dataset.text).then(function () { say(b.dataset.done); }, old); else old(); };
});`;
function copyLater(code) {
  const b = el('button', 'hc-copy', Office.t('common.copy'));
  b.type = 'button';
  b.hidden = true;
  Object.assign(b.dataset, { text: code, name: Office.t('common.copy'), done: Office.t('common.copied'), mark: T('sheet.marked') });
  return b;
}
function copyNow(code) {
  const b = el('button', 'btn small plain hc-copy', Office.t('common.copy'));
  b.type = 'button';
  b.onclick = () => Office.copy(code);
  return b;
}
/** The sheet as a page of its own: it opens anywhere, without this server */
function sheetPage() {
  const d = document.implementation.createHTMLDocument(T('sheet.title', { host: Office.config.host || 'Unraid' }));
  const meta = d.createElement('meta');
  meta.setAttribute('charset', 'utf-8');
  const style = d.createElement('style');
  style.textContent = PAPER;
  d.head.prepend(meta);
  d.head.appendChild(style);
  d.documentElement.lang = Office.lang;
  d.body.appendChild(d.importNode(sheet(copyLater), true));
  Office.paperCommands(d.body);                     // a page of its own: core.js's beforeprint doesn't reach it
  d.body.appendChild(d.createElement('script')).textContent = COPY;
  return `<!doctype html>\n${d.documentElement.outerHTML}`;
}
function sheetDownload() {
  save(new Blob([sheetPage()], { type: 'text/html;charset=utf-8' }), `${T('sheet.file')}-${String(Office.config.host || 'unraid').replace(/[^\w.-]+/g, '_')}-${fmt.dayKey(file().at)}.html`);
}
function sheetPart() {
  const box = el('div', 'hc-paper');
  const row = el('div', 'hc-act');
  const down = act(T('sheet.download'), sheetDownload, 'small');
  down.disabled = false;          // nothing of it needs the agent
  row.append(down, el('span', 'hc-quiet', T('sheet.keep')));
  box.append(row, sheet(copyNow));
  return box;
}

// ------------------------------------------------------------------ the examination: on a click or on the user's schedule

/** Nothing was ever examined: no file, no look into the folders */
const never = () => !!(state && state.file) && !file().at;
/** When the last examination was: what happened since, he may not know. The kept state says that much too */
const examAt = () => file().at || (state && state.examined) || null;
const examAge = () => (examAt() ? Date.now() / 1000 - examAt() : 0);
const exam = () => (file().run && typeof file().run === 'object' ? file().run : null);

function examAsk() {
  const sleep = smartDisks().filter((d) => d.asleep).map((d) => d.name);
  const ill = filed().filter((d) => d.skip).map((d) => d.name);
  const box = el('div', 'hc-ask');
  box.append(el('p', '', T('exam.ask_text')), list(['exam.what_table', 'exam.what_smart', 'exam.what_shares'].map((k) => T(k))));
  let wake = true;
  if (sleep.length) {
    box.appendChild(el('p', 'callout', T('exam.wakes', { names: sleep.join(', '), n: sleep.length })));
    const label = el('label', 'check');
    const cb = el('input');
    cb.type = 'checkbox';
    cb.onchange = () => { wake = !cb.checked; };
    label.append(cb, el('span', '', T('exam.leave_asleep')));
    box.appendChild(label);
  }
  if (ill.length) box.appendChild(el('p', '', T('exam.skips', { names: ill.join(', '), n: ill.length })));
  ask({ title: T('exam.ask'), body: box, buttons: [{ text: Office.t('common.cancel') }, { text: T('exam.go'), kind: '', act: () => { begin('exam', 'examine', { wake }); } }] });
}

/** The user's schedule: off, once a week, once a month, each with its time; sleeping disks are left out unless told otherwise */
function planAsk() {
  const sc = file().schedule || {};
  const m = /^(\d{1,2}) (\d{1,2}) (\*|\d{1,2}) \* (\*|[0-7])$/.exec((sc.enabled && sc.custom) || '');
  let mode = !m ? 'off' : m[4] !== '*' ? 'week' : m[3] !== '*' ? 'month' : 'off';
  const two = (n) => String(n).padStart(2, '0');
  const box = el('div', 'sched-dialog');
  box.appendChild(el('p', '', T('exam.plan_text')));
  const pick = (options, value) => { const s = el('select', 'input'); options.forEach(([v, text]) => s.appendChild(new Option(text, v))); s.value = value; return s; };
  const day = (n) => new Intl.DateTimeFormat(Office.lang, { weekday: 'long' }).format(new Date(2024, 0, 7 + n));
  const week = pick([1, 2, 3, 4, 5, 6, 0].map((n) => [String(n), day(n)]), m && m[4] !== '*' ? String(Number(m[4]) % 7) : '0');
  const month = pick(Array.from({ length: 28 }, (x, i) => [String(i + 1), T('exam.day', { n: i + 1 })]), m && m[3] !== '*' ? String(Number(m[3])) : '1');
  const time = el('input', 'input');
  time.type = 'time';
  time.value = m ? `${two(m[2])}:${two(m[1])}` : '14:00';
  const option = (id, text, field) => {
    const label = el('label', 'check');
    const input = el('input');
    input.type = 'radio';
    input.name = 'hc-plan';
    input.checked = mode === id;
    input.onchange = () => { mode = id; update(); };
    label.append(input, el('span', '', text));
    box.appendChild(label);
    if (field) box.appendChild(el('div', 'sched-field')).appendChild(field);
  };
  option('off', T('exam.off'));
  option('week', T('exam.week'), week);
  option('month', T('exam.month'), month);
  const clock = el('label', 'hc-time', T('exam.at'));
  clock.appendChild(time);
  const label = el('label', 'check');
  const wake = el('input');
  wake.type = 'checkbox';
  wake.checked = !!file().wake;
  const words = el('span', '', T('exam.wake'));
  words.appendChild(el('small', '', T('exam.wake_hint')));
  label.append(wake, words);
  box.append(clock, label);
  const update = () => { week.disabled = mode !== 'week'; month.disabled = mode !== 'month'; time.disabled = wake.disabled = mode === 'off'; };
  update();
  ask({ title: T('exam.plan_title'), body: box, buttons: [{ text: Office.t('common.cancel') }, { text: Office.t('office.schedule.save'), kind: '', act: () => {
    if (mode !== 'off' && !/^\d\d:\d\d$/.test(time.value)) { Office.toast(Office.t('office.schedule.need_time'), true); return false; }
    const [h, min] = time.value.split(':').map(Number);
    return send('schedule', { cron: mode === 'off' ? '' : `${min} ${h} ${mode === 'month' ? month.value : '*'} * ${mode === 'week' ? week.value : '*'}`, wake: wake.checked });
  } }] });
}

function examSection() {
  const s = el('section', 'section');
  if (!known()) { s.append(Office.sectionHead(T('exam.title'), T('exam.sub'), { place: 'exam.title' }), blankText()); return s; }
  s.appendChild(Office.sectionHead(T('exam.title'), T('exam.sub'), act(T('exam.plan'), planAsk), examButton('small'), { place: 'exam.title' }));
  if (workLine() || lostLine()) s.appendChild(workLine() || lostLine());
  const l = file().last || {};
  const names = (x) => (Array.isArray(x) ? x : []).filter((n) => typeof n === 'string');
  const note = (key, some) => (some.length ? T(key, { names: some.join(', '), n: some.length }) : '');
  s.appendChild(Office.scheduleBox({ schedule: file().schedule, last: file().last, off: T('tile.exam_off'), offWords: T('exam.off_words'),
    notes: [whyText(l), note('exam.slept', names(l.slept)), note('exam.skipped', names(l.skipped)), note('exam.unsure', names(l.unsure)), T('exam.waits')] }));
  return s;
}

// ------------------------------------------------------------------ the page

/** Those that need the user now, worst first as the agent has them: their boards stand in the bubble's place */
const emergencies = () => patients().filter((p) => p.verdict === 'bad').flatMap((p) => cases(p).filter((c) => c.level === 'bad').slice(0, 2).map((c) => ({ p, c })));

const sw = Office.sections({
  id: ID,
  grid: 'stats',
  default: '',
  tiles: [
    { id: 'patients', key: 'tile.patients', place: 'tile.patients', section: () => patientsSection(),
      tile: (a) => Office.stat({ label: T('tile.patients'), value: fmt.number(patients().length), sub: tallyText(), alert: Number(tally().bad) > 0, ...a }) },
    { id: 'smart', key: 'tile.smart', place: 'tile.smart', section: () => smartSection(),
      tile: (a) => {
        const n = notable().size;
        const quiet = smartDisks().filter(silent).length;
        return Office.stat({ label: T('tile.smart'), value: smartDisks().length ? fmt.number(n) : '–',
          sub: [smartDisks().length ? T('smart.tile', { n }) : T('smart.nothing'), quiet ? T('smart.tile_silent', { n: quiet }) : ''], alert: n > 0, ...a });
      } },
    { id: 'loss', key: 'tile.loss', place: 'tile.loss', section: () => lossSection(),
      tile: (a) => {
        const all = patients().filter((p) => ['all', 'gone'].includes(loss(p).one) && !(Array.isArray(loss(p).shares) && !loss(p).shares.length && !(loss(p).with || []).length));
        const open = patients().filter((p) => loss(p).one === 'unknown');
        const worst = byLoss()[0];
        return Office.stat({ label: T('tile.loss'), value: all.length ? fmt.number(all.length) : open.length || trouble() ? '–' : '0',
          sub: [all.length ? T('loss.tile_all', { n: all.length }) : T(open.length || trouble() ? 'loss.tile_unknown' : 'loss.tile_none'), all.length && worst ? T('loss.tile_worst', { name: worst.name }) : ''], alert: all.some((p) => bare(p) + partly(p) > 0), ...a });
      } },
    { id: 'file', key: 'tile.file', place: 'tile.file', section: () => fileSection(),
      tile: (a) => {
        if (!known()) return Office.stat({ label: T('tile.file'), value: blank(), sub: '', ...a });
        const ill = held().filter(astray);
        return Office.stat({ label: T('tile.file'), value: held().length ? T('file.tile', { n: held().length, of: filed().length }) : '–',
          sub: ill.length ? T('file.tile_odd', { n: ill.length }) : T(held().length ? 'file.tile_ok' : 'file.empty'), alert: ill.length > 0, ...a });
      } },
    { id: 'server', key: 'tile.server', place: 'tile.server', section: () => serverSection(),
      tile: (a) => {
        const v = server();
        const n = wrong().length;
        return Office.stat({ label: T('tile.server'), value: serverSays() && !v.virtual ? fmt.number(n) : '–',
          sub: !serverSays() ? T(state && state.server === undefined ? 'server.soon' : 'server.nothing') : v.virtual ? T('server.tile_virtual') : [T('server.tile', { n }), slower().length ? T('server.tile_slot', { n: slower().length }) : ''], alert: n > 0, ...a });
      } },
    { ...Office.scheduleTile(ID, { key: 'tile.exam' }), section: () => examSection(),
      tile: (a) => !known() ? Office.stat({ label: T('tile.exam'), value: blank(), sub: '', ...a }) : Office.scheduleTile(ID, { key: 'tile.exam', off: T('tile.exam_off'), schedule: file().schedule || null, last: exam() && !exam().one ? { at: Date.now() / 1000, how: 'running' } : file().last }).tile(a) },
  ],
});

function bubbleText() {
  if (!state) return T('bubble.loading');
  if (!patients().length) return T(ready() ? 'bubble.none' : state.phase === 'nothing' ? 'phase.nothing' : 'bubble.phase');
  if (!ready()) return T('bubble.phase');
  if (trouble()) return T('bubble.unseen');          // why and since when stands above it: troubleNote()
  const by = (v) => patients().filter((p) => p.verdict === v);
  const names = (l) => ({ names: Office.namesSome(l.map((p) => p.name)), n: l.length });
  if (by('bad').length) return names(by('bad')).names;
  const look = by('look');
  if (!aged() && look.length === 1 && cases(look[0]).every((c) => c.sit === 'crc')) return T('bubble.crc', { name: diskName(cases(look[0])[0].p || {}) });
  const back = opTop().find((o) => o.holds);
  if (back) return T(view && back.steps.some((s) => !s.runs) ? 'bubble.back' : 'op.back', { name: opPlace(back) });         // (at the reception nothing stands below)
  if (aged()) return T('bubble.aged');
  if (look.length) return T('bubble.look', names(look));
  if (by('wait').length) return T('bubble.wait', names(by('wait')));
  if (by('unseen').length) return T('bubble.unseen');
  return never() ? T('bubble.new', { file: T('tile.file'), button: T('exam.now') }) : T('bubble.ok');
}

/** The boards in the bubble's place: the first open, the others folded under it */
function boards(list) {
  const box = el('div', 'hc-boards');
  box.appendChild(caseBox(list[0].p, list[0].c, true));
  const rest = list.slice(1);
  if (rest.length) {
    box.appendChild(el('p', 'hc-more', T('board.more', { n: rest.length })));
    rest.forEach(({ p, c }) => {
      const det = keepFold(el('details', 'hc-rest'), `board:${p.name}:${c.sit}:${(c.p || {}).name || ''}`, false);
      det.append(el('summary', '', title(c)), caseBox(p, c, true, true));
      box.appendChild(det);
    });
  }
  return box;
}

// ------------------------------------------------------------------ the operating table

const PAGES = () => [{ id: '', text: T('page.consult') }, { id: 'table', text: T('page.table') }];

/**
 * He operates with the array stopped alone. Then there is no data folder and no agent: this one page lives from what the night shift keeps in RAM (src/hippocrash-stopped.php, agent/desks/hippocrash-op.php hippoOpState()), and nothing
 * else of his can be shown. null: the array runs, and the page says from the disk record who would need an operation
 */
let table = null;
let tableAgain = 0;
let tableWish = '';                // … and which one
let tableAsked = 0;                // ms: a click just left for the night shift — until its job is seen
let tableHeard = 0;                // ms: how old what the page shows is — the night shift keeps it fresh every few seconds
let tableQuiet = 0;
const TABLE_QUIET = 20000;          // (he is asked every 10 s, and what he says is 5 s old at most: a healthy server never comes near it)
/** Nobody has answered for a while: nothing that stood here is a yes any more, and nobody takes a click */
const opSilent = () => !!table && Date.now() - tableHeard >= TABLE_QUIET;
const opDisks = () => (table && Array.isArray(table.disks) ? table.disks : []).filter((d) => d && typeof d.name === 'string');
const opJob = () => (table && table.job && typeof table.job === 'object' ? table.job : null);
const ops = () => { const o = table || (state && state.op) || {}; return (Array.isArray(o.ops) ? o.ops : []).filter((x) => x && typeof x.op === 'string' && typeof x.name === 'string'); };
const opWorks = () => !!opJob() || Date.now() - tableAsked < 4000;

/** An answer that is his operating table alone; false: an ordinary one. The array is started again: the page is its old self, loaded anew when it began without the data folder */
function tookTable(j) {
  clearTimeout(tableAgain);
  const s = j.ok && j.state && j.state.stopped ? j.state.op : null;
  if (!s && !table) return false;
  const was = table;
  if (s) {
    table = s;
    tableHeard = Date.now() - 1000 * (j.age || 0);
    clearTimeout(tableQuiet);
    tableQuiet = setTimeout(() => { if (view && table) render(); }, Math.max(0, TABLE_QUIET - 1000 * (j.age || 0)) + 50);           // … even when a question never comes back
  }
  if (opJob()) tableAsked = 0;
  if (!s && Office.agent.running) {
    table = null;
    if (Office.startedWithoutData()) { location.reload(); return true; }
    if (view) render();
    return false;
  }
  const ended = s && was && opJob() === null && was.job && table.said;
  if (ended) toastSaid(table.said);
  if (view) render();
  if (view && ended && table.said.do !== 'look' && opTop().length) Office.reveal('op:result');          // on a phone the button pressed was far below it
  if (view) tableAgain = setTimeout(() => { if (view) load(false); }, opWorks() ? 1200 : !s || (s.begin || {}).do === 'settle' ? 3000 : 10000);
  return true;
}

/** How a job ended, in a word, wherever the page stands; the whole of it stands on the page */
function toastSaid(s) {
  if (s.no) Office.toast(T('op.ended'), true);
  else if (s.do !== 'look') Office.toast(T(s.do === 'undo' ? 'op.undone_short' : 'op.done_short'));
}

/** A click: left for the night shift, which checks everything anew */
async function opSend(action, params) {
  tableAsked = Date.now();
  tableWish = action;
  if (view) render();
  const j = await Office.api.post(`${ID}.${action}`, params || {});
  if (!j.ok) { tableAsked = 0; Office.toast(Office.errorText(j.error, ID), true); }
  await load(false);
  return j.ok;
}
function opButton(text, fn, cls = '') {
  const b = el('button', `btn ${cls}`.trim(), text);
  b.type = 'button';
  b.disabled = opWorks();
  b.onclick = fn;
  return b;
}

/** Why not, in a sentence: every reason the agent has (hippoOpCant(), hippoOpHeld(), hippoOpWrite()) */
const opNo = (no, p) => { const k = String(no).startsWith('held_') ? 'held' : no === 'astray' ? 'half' : no === 'placed' && table ? 'placed_stopped' : no; const v = { examine: T('exam.now'), ...p }; return Office.has(`${ID}.op.no.${k}`) ? T(`op.no.${k}`, v) : T('op.no.failed', v); };
/** After a restart Unraid may start the array by itself, with a disk that is still ill: then that is switched off first. Nothing where it is off already */
const opAuto = () => ((table || (state && state.op) || {}).auto ? [T('op.auto')] : []);
const kb = (bytes) => fmt.number(bytes / 1024, bytes % 1024 ? 1 : 0);
const opBytes = (d) => T(d.end ? 'op.bytes_both' : 'op.bytes_start', { kb: kb(d.start), n: Math.round(d.end / (d.sector || 512)) });
const opWho = (d) => [d.id, d.size ? size(d.size) : ''].filter(Boolean).join(' · ');

/** What it is, when it helps, what it can't: always there, in people's words */
function opAbout() {
  const s = el('section', 'section');
  s.appendChild(Office.sectionHead(T('op.title'), T('op.what'), { place: 'op.title' }));
  const two = Office.place('page.table', el('div', 'hc-two'));
  const part = (title, keys, cls, mark) => {
    const b = el('div', `hc-part-box ${cls}`);
    const u = el('ul', 'hc-marks');
    keys.forEach((k) => { const li = el('li'); const m = el('span', 'hc-tick', mark); m.setAttribute('aria-hidden', 'true'); li.append(m, el('span', '', T(k))); u.appendChild(li); });
    b.append(el('h4', '', title), u);
    return b;
  };
  two.append(part(T('op.helps'), ['op.helps_gone', 'op.helps_other', 'op.helps_files'], 'hc-helps', '✓'), part(T('op.not'), ['op.not_format', 'op.not_files', 'op.not_pool'], 'hc-nots', '✕'));
  s.appendChild(two);
  return s;
}

/** One disk on the table: who it is, what is wrong, and either what he would do or why he doesn't */
function opCard(d, title, lines, more, calm = false) {
  const box = el('div', `hc-board ${calm ? 'hc-plain' : 'hc-amber'} hc-op`);
  Office.place(`op:${d.name}`, box);
  box.append(el('h3', 'hc-board-title', title), el('p', 'hc-serial', opWho(d)));
  lines.filter(Boolean).forEach((x) => box.appendChild(el('p', '', x)));
  (more || []).filter(Boolean).forEach((x) => box.appendChild(x));
  return box;
}

// … while the array runs: the very boards of the consulting hours. What they say comes from the agent (hippoFileBoard()); this page works nothing out for itself

/** An ill disk that has no place any more, or isn't there */
const opAway = () => { const o = table || (state && state.op) || {}; return (Array.isArray(o.away) ? o.away : []).filter((d) => d && typeof d.name === 'string'); };
/** … (that the server has to be started anew after an operation stands on its green card already) */
const opBoards = () => patients().filter((p) => p.kind !== 'parity').flatMap((p) => {
  const mine = cases(p).filter((c) => /^table_/.test(c.sit) && !(c.sit === 'table_lag' && opTop().some((o) => o.holds && o.id === (c.p || {}).id)));
  // … and what else is wrong with that very disk: read errors change what there is to do about its table
  return cases(p).filter((c) => mine.includes(c) || ['reads', 'wear', 'crc'].includes(c.sit) && mine.some((m) => (m.p || {}).id === (c.p || {}).id)).map((c) => ({ p, c }));
});
const opCan = () => filed().some((d) => d.todo === 'operate');
/** Nobody knows yet whether he can help: an examination comes first */
const opExam = () => filed().some((d) => d.todo === 'examine') || opTop().some(opBad);
function opRunning() {
  if (!known()) return [];
  const away = opAway();
  const out = away.length ? [el('div', 'callout warn', T('op.away', { n: away.length, names: Office.namesSome(away.map((d) => d.name)) }))] : [];
  const boards = opBoards();
  if (boards.length || away.length) return [...out, ...boards.map(({ p, c }) => caseBox(p, c, false))];
  if (opTop().some((o) => !o.holds)) return [];                // how that disk is he doesn't know: what to do stands with the operation
  const free = el('div', 'hc-free');
  free.append(Office.avatar(ID, true), el('p', '', T(never() ? 'op.none_yet' : aged() ? 'bubble.aged' : 'op.none')));
  if (!never() && file().at) free.appendChild(el('small', '', T('op.none_at', { when: when(file().at) })));
  return [free];
}

// … and while it is stopped: looked at, then done

function opStopped() {
  const job = opJob();
  const out = [];
  if (opWorks()) {
    const c = el('div', 'callout hc-work running');
    c.setAttribute('role', 'status');
    const key = job && Office.has(`${ID}.op.step.${job.do}_${job.step}`) ? `${job.do}_${job.step}` : 'begin';
    c.append(el('span', 'spin'), el('span', '', T(`op.step.${key}`, { name: job && job.name ? placeName(opDisks().find((d) => d.name === job.name) || { name: job.name }) : '' })));
    out.push(c);
  }
  if (!table.stopped) {
    const c = el('div', `callout${table.long ? ' warn' : ''}`, T('op.wait'));
    if (table.long) {
      c.append(' ', T('op.wait_long'));
      opAuto().forEach((x) => c.append(el('br'), el('span', '', x)));
      c.appendChild(el('div', 'hc-act')).appendChild(linkButton(T('board.diag'), '/Tools/Diagnostics'));
    }
    out.push(c);
    return out;
  }
  const said = table.said;
  if (said && said.no && !opWorks()) {
    const d = opDisks().find((x) => x.name === said.name) || { name: said.name || '' };
    // «not operated» only where that is sure: not when something was written or he was ended in the middle, and not when the good table stands there, whoever wrote it
    const head = said.do === 'look' || ['half', 'undo_half', 'astray', 'failed', 'ok'].includes(said.no) ? '' : `${T(said.do === 'undo' ? 'op.failed_undo' : 'op.failed', { name: placeName(d) })} `;
    const c = el('div', 'callout warn', head + opNo(said.no, { name: placeName(d) }));
    if (String(said.no).startsWith('held')) opAuto().forEach((x) => c.append(el('br'), el('span', '', x)));
    out.push(c);
  }
  if (said && said.log === false && !opWorks()) out.push(el('div', 'callout warn', T('op.no_log')));
  const look = (again) => opButton(T(again ? 'op.again' : 'op.look'), () => opSend('op_look'), again ? 'small plain' : '');
  if (!table.at) {
    const c = el('div', 'hc-free');
    c.append(Office.avatar(ID, true), el('p', '', T(table.begin && table.begin.name === undefined ? 'op.look_first' : 'op.next.look')), el('small', '', T('op.look_text')));
    c.appendChild(el('div', 'hc-act')).appendChild(look(false));
    out.push(c);
    return out;
  }
  const ill = opDisks().filter((d) => ['gone', 'changed', 'mark'].includes(d.state));
  const half = opDisks().filter((d) => d.copy);               // well, and only a GPT's second copy is missing: he can write it, and nothing waits for it
  const fine = opDisks().filter((d) => ['ok', 'lag', 'alike'].includes(d.state) && !d.copy);
  const rest = opDisks().filter((d) => !['ok', 'lag', 'alike', 'gone', 'changed', 'mark'].includes(d.state));
  const begin = opWorks() ? { do: 'wait' } : table.begin || { do: 'look' };          // he works, or was asked to just now: what was true before is no yes any more
  // may the array be started: one answer for the whole page (hippoMayStart()). After an operation it is the first step on that card
  if (!opTop().some((o) => o.holds)) out.push(el('div', `callout${begin.do === 'start' && ![...(begin.pools || []), ...(begin.none || [])].length ? '' : ' warn'}`, nextText(begin)));
  if (!opTop().some((o) => o.holds) && nextAct(begin)) out[out.length - 1].appendChild(nextAct(begin));
  const say = (l) => Office.namesSome(l.map(placeName));
  const sum = el('div', 'hc-part-box');
  if (!ill.length && !opAway().length && !opTop().some(opBad) && begin.do !== 'wait' && !(begin.do === 'look' && table.at)) sum.appendChild(el('strong', '', `${T(rest.length ? 'op.none_seen' : 'op.none')} `));
  sum.append(el('span', '', [fine.length ? T('op.fine', { n: fine.length, names: say(fine) }) : '', T('op.at', { when: when(table.at) })].filter(Boolean).join(' ')));
  sum.appendChild(el('div', 'hc-act')).appendChild(look(true));
  out.push(...ill.map(opPatient), ...half.map(opPatient), sum);
  if (rest.length) {
    const box = el('div', 'hc-part-box');
    box.append(el('h4', '', T('op.rest')), list(rest.map((d) => `${placeName(d)}: ${opNo(d.cant || (d.state === 'unseen' ? 'unseen' : 'unread'), { name: placeName(d) })}${String(d.cant).startsWith('held') ? [' ', ...opAuto()].join('') : ''}`)));
    out.push(box);
  }
  return out;
}

/** A disk he looked at whose table isn't the good one */
function opPatient(d) {
  const name = placeName(d);
  const l = d.look || {};
  if (d.cant) {
    const by = d.todo === 'wait' ? [] : d.todo === 'again' ? (String(d.cant).startsWith('held') ? opAuto() : []) : d.todo === 'sheet' ? [T('op.by_sheet')] : [T('op.by_forum'), T('op.take')];
    if (d.hope) by.unshift(T('board.hope'));
    const forum = by.length && d.todo !== 'again' ? el('div', 'hc-act') : null;
    if (forum) forum.append(...askThere());
    return opCard(d, T(`op.state.${d.state === 'mark' ? 'mark' : l.state === 'other' ? 'other' : 'gone'}`, { name }), [opNo(d.cant, { name }), ...by], [forum]);
  }
  const good = tableLines(d.text);
  const now = l.state === 'other' ? T('op.now_other', { n: l.parts }) : l.state === 'gone' ? T('op.today_none') : T('op.now_torn');
  const rows = facts([[T('op.today'), now], [T('op.good'), T('op.good_is', { kind: LABEL[d.label] || '–', n: good.length })], [T('op.saves'), T('op.saves_text')]]);
  const exact = keepFold(el('details', 'hc-details'), `op:${d.name}`, false);
  exact.append(el('summary', '', T('op.exact')), facts([[T('op.today'), l.parts ? names(tableLines(l.now)) : T('op.today_none')], [T('op.good'), names(good)], [T('op.writes'), opBytes(d)]]));
  const row = el('div', 'hc-act');
  const calm = d.copy && !opTop().some((o) => o.id === d.id && opBad(o));             // half written just now: nothing calm about it, whatever works already
  row.appendChild(opButton(T('op.go'), () => opAsk(d), calm ? 'small' : ''));
  return opCard(d, T(`op.state.${l.state}`, { name }), [calm ? T('op.copy') : T('op.found', { fs: fsName(d.fs) }), d.luks ? T('op.luks') : ''], [rows, exact, row], calm);
}

function opAsk(d) {
  const name = placeName(d);
  const box = el('div', 'hc-ask');
  box.append(el('p', '', T('op.ask_serial')), el('p', 'hc-serial', opWho(d)),
    list([d.t ? T('op.ask_since', { date: fmt.date(d.t) }) : '', d.luks ? T('op.luks') : '', T('op.ask_writes', { what: opBytes(d) }), T('op.ask_files'), T('op.ask_saves'), T('op.ask_wait')].filter(Boolean)));
  ask({ title: T('op.ask', { name }), body: box,
    buttons: [{ text: Office.t('common.cancel') }, { text: T('op.go'), kind: 'danger', act: () => { opSend('op_write', { disk: d.name, id: d.id, seen: d.look.seen }); return true; } }] });
}

// … what was done

const opPlace = (o) => placeName([...opDisks(), ...filed()].find((d) => d.id === o.id && d.name === o.name) || { name: o.name });
const opBad = (o) => o.broken || ['half', 'astray', 'undo_half'].includes(o.phase);
/**
 * The operations that still ask for something: the last one on its disk, with what comes next (`holds`, `steps`: hippoOpPublic()), or one that went wrong. With the array running, an examination since says how the disk is; one broken
 * off is told by the next look already. Every other one is a line of the past
 */
const opTop = () => (opWorks() ? [] : ops().filter((o) => o.last && (o.holds ? (o.steps || []).length : opBad(o) ? !o.over : o.phase === 'undone' && o.told === false)));
/** … those shown: while a disk needs somebody at once, a green card beside it says too little to stand there, unless the server waits for a restart */
const opShown = () => opTop().filter((o) => table || !o.holds || !emergencies().length || (o.steps || []).some((s) => ['restart', 'later'].includes(s.do)));
/** What comes next, in a sentence: a step of an operation, or whether the array may be started (agent: hippoMayStart()). A word this page doesn't know is no yes */
function nextText(s) {
  const all = [...opDisks(), ...filed()];
  const at = (name) => placeName(all.find((d) => d.name === name) || { name, place: /^disk\d+$/.test(name) ? 'data' : /^parity\d*$/.test(name) ? 'parity' : '' });
  const some = (key, names) => (Array.isArray(names) && names.length ? [T(`op.next.${key}`, { names: Office.namesSome(names.map(at)), n: names.length })] : []);
  const key = s.do === 'ask' && s.own ? 'ask_own' : s.do === 'swapped' && s.pool ? 'swapped_pool' : s.do === 'parity' && s.runs ? 'parity_runs' : Office.has(`${ID}.op.next.${s.do}`) ? s.do : 'unknown';
  const name = s.name ? at(s.name) : '';
  return [...Object.entries(s.what || {}).flatMap(([how, names]) => some(how, names)), !table && key === 'later' ? T('board.lag_later', { first: name }) : T(`op.next.${key}`, { name, ...(key === 'ask_own' ? { ok: T('file.mine') } : {}) }),
    ...(s.else || []).map((x) => T(x === 'exam' ? 'board.exam_more' : `op.next.else_${x}`)), ...some('pools', s.pools), ...some('start_none', s.none), ...(key === 'restart' ? opAuto() : [])].join(' ');
}
/** Where only somebody who knows more can help: the forum, and what that somebody will ask for */
const askThere = () => [forumButton(), linkButton(T('board.diag'), '/Tools/Diagnostics')];
/** … and where that is done: the forum, Unraid's own page, an examination */
function nextAct(s) {
  const or = (x) => (s.else || []).includes(x);
  const to = [...(or('stuck') || ['ask', 'new', 'unknown'].includes(s.do) || !Office.has(`${ID}.op.next.${s.do}`) ? askThere() : (s.none || []).length ? [forumButton()] : []), ...(['absent', 'swapped', 'wanted', 'main', 'parity'].includes(s.do) ? [linkButton(T('board.main'), '/Main')] : []), ...(s.do === 'examine' || or('exam') ? [examButton('small'), lostLine()].filter(Boolean) : [])];
  const row = to.length ? el('div', 'hc-act') : null;
  if (row) row.append(...to);
  return row;
}
/** How an operation ended and what comes next, above everything else. brief: in the consulting hours, without what only the operating table can do */
function opResult(o, brief = false) {
  const p = { name: opPlace(o) };
  const box = el('div', `hc-board hc-op ${o.holds ? 'hc-green' : opBad(o) ? 'hc-red' : 'hc-amber'}`);
  Office.place('op:result', box);
  const title = el('h2', 'hc-board-title', T(o.holds ? 'op.back' : opBad(o) ? 'op.bad' : 'op.undone', p));
  if (o.holds) { const m = el('span', 'hc-tick', '✓'); m.setAttribute('aria-hidden', 'true'); title.prepend(m, ' '); }
  box.append(title, el('p', 'hc-serial', opWho(o)));
  const say = (...keys) => keys.forEach((k) => box.appendChild(el('p', '', T(`op.${k}`, { examine: T('exam.now'), ...p }))));
  const forum = () => box.appendChild(el('div', 'hc-act')).append(...askThere());
  if (o.holds) {
    const steps = list((o.steps || []).map((x) => { const li = el('li', '', nextText(x)); const row = nextAct(x); if (row) li.appendChild(row); return li; }), true);
    box.append(el('h4', '', T('op.next_title')), steps);
    if (o.tail) say('tail');
  } else if (!table && opBad(o)) { say('bad_runs'); box.appendChild(el('div', 'hc-act')).append(...[examButton('small'), lostLine()].filter(Boolean)); }
  else if (o.phase === 'astray') { say('astray', 'astray_do'); forum(); }
  else if (o.broken) say(o.phase === 'undoing' ? 'broken_undo' : 'broken');
  else if (opBad(o)) { say(o.phase); forum(); }
  else if (o.first) box.appendChild(el('p', '', T('op.undone_later', { first: placeName(opDisks().find((d) => d.name === o.first) || { name: o.first }) })));
  else { opAuto().forEach((x) => box.appendChild(el('p', '', x))); say('undone_reboot'); }
  if (brief) return box;
  const files = Array.isArray(o.files) ? o.files : [];
  if (files.length) box.appendChild(el('p', 'hint', T('op.files', { files: files.map((f) => `/boot/${f}`).join(', ') })));
  if (['ok', 'reboot', 'half'].includes(o.phase)) {
    if (!o.undo && table) box.appendChild(el('div', 'hc-act')).appendChild(opButton(T('op.undo'), () => opUndo(o), 'small plain'));
    else if (o.undo && Office.has(`${ID}.op.no_undo.${o.undo}`)) box.appendChild(el('p', 'hint', T(`op.no_undo.${o.undo}`)));
  }
  return box;
}
/** … and the backups in /boot no operation here tells of */
function opLeft() {
  const o = table || (state && state.op) || {};
  const files = Array.isArray(o.saves) ? o.saves : [];
  return files.length ? [el('p', 'hint', T('op.left', { files: files.map((f) => `/boot/${f}`).join(', ') }))] : [];
}
/** What was done before: a line each. Nothing of it is advice any more */
const opOld = () => { const top = opShown(); return opWorks() ? [] : ops().filter((o) => !top.includes(o) && (o.phase !== 'stop')); };
function opPast() {
  const some = opOld();
  if (!some.length) return opLeft();
  const s = el('section', 'section');
  s.appendChild(Office.sectionHead(T('op.past'), '', { place: 'op.past' }));
  const u = el('ul', 'hc-list');
  some.forEach((o) => {
    const li = el('li', '', `${opPlace(o)}, ${when(o.at)}: ${T(`op.line.${o.broken ? 'broken' : opBad(o) ? 'bad' : o.phase === 'undone' ? 'undone' : 'done'}`)}`);
    if ((o.files || []).length) li.append(' ', el('small', 'hc-quiet', o.files.map((f) => `/boot/${f}`).join(', ')));
    u.appendChild(li);
  });
  s.append(u, ...opLeft());
  return [s];
}
function opUndo(o) {
  const box = el('div', 'hc-ask');
  box.append(el('p', '', T('op.undo_text')), el('p', 'hc-serial', opWho(o)));
  ask({ title: T('op.undo_ask', { name: opPlace(o) }), body: box,
    buttons: [{ text: Office.t('common.cancel') }, { text: T('op.undo'), kind: 'danger', act: () => { opSend('op_undo', { op: o.op }); return true; } }] });
}

function tablePage() {
  if (opSilent()) return [el('div', 'callout warn', T('op.silent')), opAbout()];
  const out = [];
  const urgent = table ? [] : emergencies().filter((x) => !/^table_/.test(x.c.sit));          // (those stand here in full)
  if (urgent.length) {
    const c = el('div', 'callout warn', `${T('today.now', { names: Office.namesSome([...new Set(urgent.map((x) => x.p.name))]) })} `);
    const a = el('a', '', T('today.go'));
    a.href = `#/${ID}`;
    c.appendChild(a);
    out.push(c);
  }
  const today = el('section', 'section');
  today.append(Office.sectionHead(T('today.title'), '', { place: 'today.title' }), el('p', 'hc-today', T(table ? 'today.stopped' : 'today.text')));
  out.unshift(...opShown().map((o) => opResult(o)));
  out.push(...(table ? opStopped() : opRunning()), ...opPast(), opAbout());
  // … for whoever comes here with something else. Where a disk is ill, or was, its card says what to do: nothing beside it
  if (table || !opBoards().length && !opTop().length && !opAway().length) out.push(today);
  return out;
}
function tableBubble() {
  if (opSilent()) return T('bubble.table_silent');
  const back = opShown().find((o) => o.holds);
  if (!table && (!state || Office.stillOpen(ID))) return T('bubble.loading');         // just opened: who lies here isn't known yet
  if (opWorks()) return T((opJob() ? opJob().do === 'look' : tableWish === 'op_look') ? 'bubble.table_looks' : 'bubble.table_works');
  if (table && !table.stopped) return T('bubble.table_wait');
  if (back) return T('op.back', { name: opPlace(back) });
  if (!table) return T(!opBoards().length && !opAway().length && !opExam() ? (aged() ? 'bubble.aged' : 'bubble.table') : opCan() ? 'bubble.table_case' : opExam() ? 'bubble.table_exam' : 'bubble.table_cant');
  const ill = opDisks().filter((d) => ['gone', 'changed'].includes(d.state));
  const begin = table.begin || { do: 'look' };
  return T(!table.at || begin.do === 'look' ? 'bubble.table_stopped' : ill.some((d) => d.todo === 'operate') || opDisks().some((d) => d.copy) ? 'bubble.table_ready' : ill.length || opAway().length || begin.do !== 'start' || (begin.pools || []).length ? 'bubble.table_cant' : 'bubble.table');
}

/** Above everything: the new look brought nothing, so this is how things were then */
function troubleNote() {
  if (!trouble()) return [];
  const then = state.looked ? T('trouble.as_of', { when: fmt.date(state.looked) }) : T('phase.nothing');
  return [el('div', 'callout warn', `${T(`trouble.${trouble()}`)} ${then}`)];
}

/** A sheet of a version before 2.2.0 may still lie about: until the user says so, and in an emergency above all, for then it would be used */
function oldSheet() {
  const now = file().old_sheet;
  if (now !== 'examine' && now !== 'download') return [];
  const box = el('div', 'callout warn');
  const row = el('div', 'hc-act');
  const to = el('button', 'btn small', T('board.to_sheet'));
  to.type = 'button';
  to.onclick = openSheet;
  if (now === 'examine') row.appendChild(examButton('small'));
  else row.appendChild(to);
  row.appendChild(act(T('old_sheet.known'), () => send('sheet_known')));
  box.append(el('strong', '', T('old_sheet.title')), el('p', '', T('old_sheet.why')), el('p', '', T(`old_sheet.${now}`)), row);
  return [box];
}

function notes() {
  const out = oldSheet();
  const note = (text) => out.push(el('div', 'callout', text));
  if (!ready() && state.phase !== 'nothing') {
    const phase = Office.has(`${ID}.phase.${state.phase}`) ? state.phase : 'unread';
    note(`${T(`phase.${phase}`)} ${patients().length ? T(state.looked ? 'phase.as_of' : 'phase.never', { when: fmt.date(state.looked) }) : ''}`.trim());
  }
  const building = (state.array && state.array.building) || {};
  if (state.unsaved && !trouble()) note(T('trouble.unsaved'));
  if (ready() && !trouble() && age > OLD) note(T('phase.as_of', { when: fmt.date(state.looked) }));
  if (ready() && checkText()) note(checkText());
  if (ready()) Object.entries(building).forEach(([name, b]) => { if (b && Office.has(`${ID}.build.${b.what}`)) note(T(`build.${b.what}`, { name, percent: percent(b) })); });
  return out;
}

function render() { keepFocus(draw); }
function draw() {
  const desk = Office.desks.get(ID);
  const urgent = state ? emergencies() : [];
  const pages = { list: PAGES(), current: page };
  if (page === 'table') {
    // with the array stopped there is no other page of his: then no tabs either
    view.replaceChildren(Office.deskHead(desk, { bubble: tableBubble(), ...(table || Office.stillOpen(ID) ? {} : { pages }) }).head, ...tablePage());
    return;
  }
  const { head } = Office.deskHead(desk, { pages, bubble: urgent.length ? boards(urgent) : !state ? bubbleText() : Office.withGreeting(ID, bubbleText()) });
  if (urgent.length) head.classList.add('hc-urgent');
  if (!state) { view.replaceChildren(head); return; }
  const help = Office.pageHelp(ID, [[T('help.verdicts'), T('help.verdicts_text')], [T('help.growth'), T('help.growth_text')], [T('help.sleep'), T('help.sleep_text')], [T('help.server'), T('help.server_text')], [T('help.file'), T('help.file_text')], [T('help.home'), T('help.home_text')],
    [T('help.saved'), T('help.saved_text')], [T('help.why'), T('help.why_text')], [T('help.unknown'), T('help.unknown_text')]]);
  view.replaceChildren(...troubleNote(), head, help, ...opShown().map((o) => opResult(o, true)), ...notes(), ...(patients().length ? [sw.el] : []));
  if (patients().length) sw.render();
}

Office.desk({
  id: ID,
  mount(root, sub) {
    view = root;
    rested();                        // he may have fallen out while another desk was open
    page = Office.pageFrom(PAGES(), sub);
    if (Office.stillOpen(ID) && page !== 'table') { page = 'table'; Office.subroute('table'); }
    if (page === 'table') { render(); load(false); return; }
    unfolded.clear();
    folds.clear();
    if (bar) bar.reset();
    if (smartFilter) smartFilter.reset();
    paper = false;
    // #/hippocrash/disk/<name>: a colleague's link to one card (the Night Watchman's); a pool's disk opens its pool
    // #/hippocrash/smart/<name>: a disk among the SMART values, its group open (the search's)
    const m = /^disk\/([\w.~-]{1,64})$/.exec(sub || '');
    const one = /^smart\/([\w.~-]{1,64})$/.exec(sub || '');
    sw.mount(m ? '' : one ? 'smart' : sub);
    const open = () => {
      if (one && state && view) {
        const g = groups(smartDisks()).find((x) => x.disks.some((d) => d.name === one[1]));
        if (!g) return;
        unfolded.add(`smartg:${g.key}`);
        unfolded.add(`smart:${one[1]}`);
        render();
        Office.reveal(`smart:${one[1]}`);
        return;
      }
      if (!m || !state || !view) return;
      const p = find(m[1]) || patients().find((x) => (x.members || []).some((y) => y.name === m[1]));
      if (!p) return;
      unfolded.add(`card:${p.name}`);
      if (sw.active() === 'loss') sw.pick('', 'route');
      render();
      Office.reveal(`patient:${p.name}`);
    };
    render();
    if (m || one) Office.subroute(m ? '' : 'smart');
    load(false).then(open);
  },
  unmount() { view = null; clearTimeout(again); clearTimeout(tableAgain); clearTimeout(tableQuiet); },
  // asked of the agent, not of the kept file: only he knows the record, the self-tests and what runs, and he answers at once
  poll() { load(!table); },
  agentChanged() {
    if (view && page === 'table' && !table && Office.stillOpen(ID)) setTimeout(() => { if (view && !table) load(false); });          // he was told to stop the array first, and here it is
    if (!Office.agent.running) { begun = null; rested(); }
    if (view) render();
  },
  started() { if (!state && Office.agent.running) load(false); },          // his picture shows the mark on every page
  greetOk: () => true,
  async reception() {
    await load(false);
    if (!state) return null;
    const bad = emergencies();                 // which disk, and what it is: not only that somebody is needed
    return { bubble: bad.length ? `${title(bad[0].c)}.${Number(tally().bad) > 1 ? ` ${Office.sentence(T('tally.bad', { n: Number(tally().bad) }))}.` : ''}` : bubbleText(), facts: patients().length && !aged() ? [tallyText(), ...(examAge() > 86400 ? [T('op.none_at', { when: when(examAt()) })] : [])] : [] };
  },
});

// the places for the search (core.js; places.json lists the same keys): two tiles, two sections, the help; each patient an item
Office.places(ID, [
  { kind: 'section', key: 'patients.title', route: `#/${ID}/patients` },
  { kind: 'section', key: 'smart.title', route: `#/${ID}/smart` },
  { kind: 'section', key: 'loss.title', route: `#/${ID}/loss` },
  { kind: 'section', key: 'file.title', route: `#/${ID}/file` },
  { kind: 'section', key: 'exam.title', route: `#/${ID}/schedule` },
  { kind: 'section', key: 'server.title', route: `#/${ID}/server` },
  { kind: 'section', key: 'server.board', route: `#/${ID}/server`, crumb: 'server.title', shown: () => !!(server() && server().board) },
  { kind: 'section', key: 'server.cpu', route: `#/${ID}/server`, crumb: 'server.title', shown: () => !!(server() && server().cpu) },
  { kind: 'section', key: 'server.ram', route: `#/${ID}/server`, crumb: 'server.title', shown: () => !!(server() && server().ram) },
  { kind: 'section', key: 'server.test', route: `#/${ID}/server`, crumb: 'server.title', text: 'server.test_3', shown: () => !!(server() && server().ram && server().ram.test) },
  { kind: 'section', key: 'server.cards', route: `#/${ID}/server`, crumb: 'server.title', shown: () => cards().length > 0 },
  ...['verdicts', 'growth', 'sleep', 'server', 'file', 'home', 'saved', 'why', 'unknown'].map((k) => ({ kind: 'help', key: `help.${k}`, text: `help.${k}_text` })),
  ...sw.places(),
  // the operating table (#/hippocrash/table)
  { kind: 'section', key: 'op.title', route: `#/${ID}/table`, crumb: 'page.table', text: 'op.what' },
  { kind: 'section', key: 'op.past', route: `#/${ID}/table`, crumb: 'page.table', shown: () => opOld().length > 0 },
  { kind: 'section', key: 'page.table', route: `#/${ID}/table`, text: 'op.what' },
  { kind: 'section', key: 'today.title', route: `#/${ID}/table`, crumb: 'page.table' },
]);
// … each patient, each disk that is none (a pool's second one, one without a place), what the server is built of
Office.placesFrom(ID, (s) => {
  const some = (l) => (Array.isArray(l) ? l : []).filter((x) => x && typeof x === 'object');
  const patient = some(s.patients).filter((p) => typeof p.name === 'string');
  const disks = some(s.smart && s.smart.disks).filter((d) => typeof d.name === 'string');
  const what = (d) => (d ? [d.model, d.serial].filter(Boolean).join(' ') : '');
  const own = (d) => patient.some((p) => p.name === d.name);
  const v = s.server && typeof s.server === 'object' ? s.server : {};
  const at = (text, sub, anchor, words) => ({ text, sub, route: `#/${ID}/server`, anchor, words });
  return [
    ...patient.map((p) => ({ text: p.name, sub: Office.has(`${ID}.verdict.${p.verdict}`) ? T(`verdict.${p.verdict}`) : '', route: `#/${ID}/disk/${p.name}`, anchor: `patient:${p.name}`, words: what(disks.find((d) => d.name === p.name && d.place !== 'free')) })),
    ...disks.filter((d) => d.place === 'free' || !own(d)).map((d) => ({ text: d.name, sub: [T('smart.title'), d.model].filter(Boolean).join(' · '), route: `#/${ID}/smart/${d.name}`, anchor: `smart:${d.name}`, words: what(d) })),
    ...(v.board && v.board.name ? [at(v.board.name, T('server.board'), 'server.board', `BIOS UEFI ${v.board.bios || ''}`)] : []),
    ...(v.cpu && v.cpu.name ? [at(v.cpu.name, T('server.cpu'), 'server.cpu')] : []),
    ...some(v.cards).filter((c) => typeof c.id === 'string' && c.name).map((c) => at(c.name, [cardKind(c), ...(c.disks || [])].join(' · '), `server:${c.id}`, `PCIe ${T('server.cards')}`)),
  ];
});
})();
