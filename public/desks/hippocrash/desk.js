/* Dr. Hippocrash, the disk doctor: a card for every array disk, parity disk
   and pool; what would be lost if it failed today, and whether that is saved
   elsewhere; and when something is wrong, a board at the top in place of the
   bubble: what to leave alone, what is at stake, the safe next step.
   The desk only looks: no action, no repair, nothing told to a colleague.
   The second page, the operating table, is empty for now: it shows what is
   planned, each marked «comes later», and what will never be done.
   The agent part lives in agent/desks/hippocrash*.php; the boards' sentences are
   the office's own (disk.stop.*, agent/lib/diskstate.php). */
(() => {
'use strict';

const ID = 'hippocrash';
const T = Office.scope(ID);
const { el, fmt } = Office;

const SHARES_SHOWN = 12;           // shares named before «… and n more»
const CALM_SHOWN = 8;              // rows where a failure costs nothing, before «… and n more»
const STAKES_SHOWN = 6;            // … on a board
const COUNTS = ['offsite', 'partner', 'usb'];      // a copy that doesn't die with the disk
const FS = { xfs: 'XFS', zfs: 'ZFS', btrfs: 'Btrfs', reiserfs: 'ReiserFS', ntfs: 'NTFS', exfat: 'exFAT' };

/* What the operating table is meant for (the plan's stages 3 to 5). NOTHING OF IT IS BUILT: every card says so. An operation that comes gets its
   `act` here — a function that starts it —, and its card a button in place of «comes later». original: what happens to it — copy: nothing, the
   work is done on a copy · read: it is only read. */
const OPERATIONS = [
  { id: 'rescue', original: 'read', act: null },
  { id: 'files', original: 'read', act: null },
  { id: 'repair', original: 'copy', act: null },
  { id: 'open', original: 'read', act: null },
];
const NEVER = ['format', 'config', 'rebuild', 'assign', 'original'];

let state = null;
let view = null;
let page = '';                     // his two pages: '' the consulting hours, 'table' the operating table
let again = 0;                     // asks once more while a look is under way
let asks = 0;                      // … how often it did, for the same state
let age = 0;                       // s: how old the state was when it was answered, by the server's clock
const unfolded = new Set();        // the cards and rows opened in this visit

const patients = () => (state && Array.isArray(state.patients) ? state.patients : []).filter((p) => p && typeof p.name === 'string');
const find = (name) => patients().find((p) => p.name === name) || null;
const cases = (p) => (Array.isArray(p.cases) ? p.cases : []);
const loss = (p) => p.loss || {};
const tally = () => (state && state.tally) || {};
const ready = () => !!state && state.phase === 'ready';
/** His last look brought nothing (hung | failed): what stands here is an old state, and nothing of it may look like news */
const trouble = () => (state && ['hung', 'failed'].includes(state.trouble) ? state.trouble : '');
const OLD = 900;                   // s: as often as he looks by himself, and then some
/** Is this how things stand now: running normally, a look that went through, not long ago */
const live = () => ready() && !trouble() && age <= OLD;

async function load(fresh) { return Office.loadState(ID, { fresh }, took); }
function took(j) {
  if (j.ok && j.state) {
    if (!state || j.state.time !== state.time) asks = 0;
    // the kept state again, as the web side has it: it doesn't know that the look failed
    const t = j.state.trouble === undefined && state && j.state.time === state.time ? state.trouble : j.state.trouble;
    state = { ...j.state, trouble: t };
    age = typeof j.age === 'number' ? j.age : 0;
  }
  if (view) render();
  // his looks run beside the agent, which answers at once with the last state: the page asks again until the new one is there
  clearTimeout(again);
  const going = !state || state.looking || state.mapping || (j.stale && !trouble());
  if (going && view && Office.agent.running && asks < 90) again = setTimeout(() => { if (view) { asks++; load(true); } }, state && state.mapping && !state.looking ? 4000 : asks < 10 ? 700 : 2500);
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
    reason: p.reason || '', n: Number(p.n !== undefined ? p.n : p.grew) || 0, since: fmt.date(p.since), with: (Array.isArray(p.with) ? p.with : []).join(', ') };
}

const FAILED = ['bare', 'last', 'reserve'];
function title(c) {
  const p = c.p || {};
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
 */
function sentences(c) {
  const out = { n: [], s: [], w: [] };
  const v = params(c);
  const hold = Object.fromEntries(Object.keys(v).map((k) => [k, `\u0001${k}\u0001`]));
  const fill = (s) => s.replace(/\u0001(\w+)\u0001/g, (m, k) => String(v[k]));
  ((c.board && c.board.parts) || []).forEach((x) => {
    if (!Array.isArray(x) || typeof x[0] !== 'string') return;
    const key = x[0].startsWith('@') ? `${ID}.board.${x[0].slice(1)}` : `disk.stop.${x[0]}`;
    if (!Office.has(key)) return;
    const letters = String(x[1] || '');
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

const list = (items) => { const u = el('ul', 'hc-list'); items.forEach((x) => u.appendChild(x.nodeType ? x : el('li', '', x))); return u; };

/** A case in full: what is so, what to leave alone, what is at stake, the next step, the details */
function caseBox(p, c, top, flat) {
  const s = sentences(c);
  const box = el('div', `hc-board ${c.sit === 'unknown' && c.level !== 'bad' ? 'hc-plain' : c.level === 'bad' ? 'hc-red' : 'hc-amber'}`);
  box.dataset.sit = c.sit;
  box.appendChild(el(top ? 'h2' : 'h3', 'hc-board-title', title(c)));
  const why = reasons(c, s.w);
  if (why.length) box.appendChild(el('p', '', why.join(' ')));
  if (s.n.length) box.append(el('h4', '', T('board.leave')), list(s.n));
  if (c.level === 'bad') box.append(el('h4', '', T('board.stake')), stake(p));
  if (s.s.length) {
    const steps = list(s.s);
    // the diagnostics come first (diskstateBoardParts()), their button right below
    if (((c.board.parts || [])[0] || [])[0] === 'diag') {
      const a = el('a', 'btn small', T('board.diag'));
      a.href = '/Tools/Diagnostics';
      const act = el('div', 'hc-act');
      act.appendChild(a);
      steps.firstChild.appendChild(act);
    }
    box.append(el('h4', '', T('board.step')), steps);
  }
  const d = caseDetails(p, c, flat);
  if (d) box.appendChild(d);
  return box;
}

/** What is at stake: from the same loss as below — the shares without a copy elsewhere first, and when they were seen there */
function stake(p) {
  const l = loss(p);
  const known = Array.isArray(l.shares);
  const items = l.one === 'unknown' && known ? [] : [lossText(p)];
  if (p.kind !== 'parity') items.push(known ? T(l.shares.length ? 'loss.at_least' : 'loss.none_on_it', { when: when(l.at) }) : noShares(p));
  const shares = (known ? l.shares : []).slice(0, STAKES_SHOWN).map((x) => {
    const li = el('li', 'hc-stake');
    li.append(el('b', '', `${x.name}: `), savedText(p, x));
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

function rebuildText(p) {
  const r = loss(p).rebuild;
  return T(r === 'yes' ? (p.kind === 'parity' ? 'loss.rebuild_parity' : 'loss.rebuild_yes') : r === 'no' ? 'loss.rebuild_no' : 'loss.rebuild_unknown');
}

function noShares(p) {
  const l = loss(p);
  return T(l.left_out ? 'loss.shares_left_out' : state.mapping && !p.asleep ? 'loss.shares_mapping' : p.asleep ? 'loss.shares_asleep' : 'loss.shares_unknown');
}

/** Does a copy elsewhere hold the share, and all of it */
const saved = (x) => COUNTS.includes(x.kind);
const whole = (x) => saved(x) && !(Array.isArray(x.less) && x.less.length);

/** How one share is saved, in words; the office's own label beside it says why it is less than set */
function savedText(p, x) {
  const box = el('span', `hc-saved ${whole(x) ? 'hc-yes' : saved(x) ? 'hc-part' : 'hc-no'}`);
  const kind = ['offsite', 'partner', 'usb', 'server', 'snapshot'].includes(x.kind) ? x.kind : 'none';
  let text = T(`saved.${kind}`, { when: when(x.at), names: (Array.isArray(x.names) ? x.names : []).join(', '), name: p.name });
  if (Array.isArray(x.less) && x.less.length) {
    const n = (Number(x.less_n) || 0) - x.less.length;
    text += `, ${T(n > 0 ? 'saved.less_more' : 'saved.less', { list: x.less.join(', '), n })}`;
  }
  box.textContent = text;
  return box;
}

/** «What do I lose if … fails today?»: lost, rebuilt, the shares */
function lossBody(p) {
  const l = loss(p);
  const box = el('div', 'hc-loss');
  const row = (k, v, cls) => {
    const r = el('div', 'hc-line');
    const val = el('div', cls || '');
    if (v && v.nodeType) val.appendChild(v); else val.textContent = v;
    r.append(el('div', 'hc-key', k), val);
    box.appendChild(r);
  };
  row(T('loss.lost'), lossText(p), l.one === 'all' || l.one === 'gone' ? 'hc-no' : '');
  row(T('loss.rebuild'), rebuildText(p), l.rebuild === 'no' ? 'hc-no' : '');
  if (p.kind === 'parity') return box;
  if (!Array.isArray(l.shares)) { row(T('loss.shares'), noShares(p)); return box; }
  row(T('loss.shares'), T(l.shares.length ? 'loss.at_least' : 'loss.none_on_it', { when: when(l.at) }));
  const all = unfolded.has(`shares:${p.name}`);
  l.shares.slice(0, all ? undefined : SHARES_SHOWN).forEach((x) => {
    const v = el('span', 'hc-share-val');
    v.appendChild(savedText(p, x));
    // the reason why it is less than set, as on every desk (a snapshot alone doesn't count here: only its reason)
    const chip = x.note && Array.isArray(x.note.why) && (x.note.why.length || (x.note.missed || []).length) ? Office.backupChip(x.level, x.note) : null;
    if (chip) v.append(' ', chip);
    row(x.name, v);
  });
  if (!all && l.shares.length > SHARES_SHOWN) {
    const b = el('button', 'btn small plain', T('loss.more', { n: l.shares.length - SHARES_SHOWN }));
    b.type = 'button';
    b.onclick = () => { unfolded.add(`shares:${p.name}`); Office.keepInPlace(b, () => sw.render()); };
    box.appendChild(b);
  }
  const links = colleagues();
  if (links && l.shares.length) box.appendChild(links);
  return box;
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
const bare = (p) => sharesOf(p).filter((x) => !saved(x)).length;
const partly = (p) => sharesOf(p).filter((x) => saved(x) && !whole(x)).length;
const byLoss = () => patients().slice().sort((a, b) => (Number(loss(b).score) || 0) - (Number(loss(a).score) || 0));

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
  b.onclick = () => { if (on) unfolded.delete(key); else unfolded.add(key); Office.keepInPlace(b, () => sw.render()); };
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
  smartRows(p).forEach((r) => rows.push(r));
  if (rows.length) box.appendChild(fold(`patient:${p.name}`, rows));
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
  if (!what.length) what.push(T(trouble() ? 'verdict.unseen' : 'tally.ok'));
  // not running normally: this is how it stood then, never how it stands
  return `${who}: ${[...what, k('sleep')].filter(Boolean).join(', ')}.${!live() && state && state.looked ? ` ${Office.sentence(T('card.as_of', { when: when(state.looked) }))}.` : ''}`;
}

// ------------------------------------------------------------------ what would I lose

function lossChip(p) {
  const l = loss(p);
  const empty = l.one === 'all' && Array.isArray(l.shares) && !l.shares.length && !(l.with || []).length;
  const one = empty ? 'empty' : ['none', 'all', 'gone', 'held', 'unknown'].includes(l.one) ? l.one : 'unknown';
  return el('span', `chip ${{ none: live() ? 'ok' : '', all: 'danger', gone: 'danger', held: 'warn' }[one] || ''}`.trim(), T(`loss.chip.${trouble() && one === 'none' ? 'unknown' : one}`));
}

function lossSection() {
  const s = el('section', 'section');
  s.appendChild(Office.sectionHead(T('loss.title'), T('loss.sub'), { place: 'loss.title' }));
  const table = el('div', 'table');
  // what costs nothing, on a big server: the first few, the rest on a click
  const all = byLoss();
  const calm = all.filter((p) => loss(p).one === 'none');
  const folded = calm.length > CALM_SHOWN && !unfolded.has('loss:rest') ? new Set(calm.slice(CALM_SHOWN)) : new Set();
  all.filter((p) => !folded.has(p)).forEach((p) => {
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
    const all = sharesOf(p).length - n - some;
    if (n) meta.appendChild(el('span', 'hc-no', T('loss.bare', { n })));
    if (some) meta.appendChild(el('span', 'hc-part', T('loss.partly', { n: some })));
    if (all) meta.appendChild(el('span', '', T('loss.saved', { n: all })));
    main.append(name, el('div', 'hc-say', lossText(p)), meta);
    r.appendChild(main);
    const set = (open) => {
      const was = r.querySelector('.row-detail');
      if (was) was.remove();
      if (open) { const d = el('div', 'row-detail'); d.appendChild(lossBody(p)); r.appendChild(d); unfolded.add(key); } else unfolded.delete(key);
      r.classList.toggle('open', open);
      name.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    r.onclick = (e) => {
      if (e.target.closest('a, .row-detail, [data-own]') || (e.target.closest('button') && e.target !== name)) return;
      if (String(window.getSelection && window.getSelection()).length) return;
      Office.keepInPlace(r, () => set(!unfolded.has(key)));
    };
    set(unfolded.has(key));
    table.appendChild(r);
  });
  s.appendChild(table);
  if (folded.size) {
    const b = el('button', 'btn small plain hc-restbtn', T('loss.rest', { n: folded.size }));
    b.type = 'button';
    b.onclick = () => { unfolded.add('loss:rest'); Office.keepInPlace(table, () => sw.render()); };
    s.appendChild(b);
  }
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
    { id: 'loss', key: 'tile.loss', place: 'tile.loss', section: () => lossSection(),
      tile: (a) => {
        const all = patients().filter((p) => ['all', 'gone'].includes(loss(p).one) && !(Array.isArray(loss(p).shares) && !loss(p).shares.length && !(loss(p).with || []).length));
        const open = patients().filter((p) => loss(p).one === 'unknown');
        const worst = byLoss()[0];
        return Office.stat({ label: T('tile.loss'), value: all.length ? fmt.number(all.length) : open.length || trouble() ? '–' : '0',
          sub: [all.length ? T('loss.tile_all', { n: all.length }) : T(open.length || trouble() ? 'loss.tile_unknown' : 'loss.tile_none'), all.length && worst ? T('loss.tile_worst', { name: worst.name }) : ''], alert: all.some((p) => bare(p) + partly(p) > 0), ...a });
      } },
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
  if (look.length === 1 && cases(look[0]).every((c) => c.sit === 'crc')) return T('bubble.crc', { name: diskName(cases(look[0])[0].p || {}) });
  if (look.length) return T('bubble.look', names(look));
  if (by('wait').length) return T('bubble.wait', names(by('wait')));
  if (by('unseen').length) return T('bubble.unseen');
  return T('bubble.ok');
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

function operation(o) {
  const said = el('dl', 'hc-op');
  [['when', T(`op.${o.id}.when`)], ['what', T(`op.${o.id}.what`, { obj: Office.lang === 'de' ? Office.nameObject('restore') : Office.t('restore.name') })], ['original', T(`op.original_${o.original}`)]]
    .forEach(([k, v]) => said.append(el('dt', '', T(`op.${k}`)), el('dd', '', v)));
  return Office.tile({ name: T(`op.${o.id}.title`), chip: T('op.later'), cls: 'hc-opcard', extra: [said] });
}

/** The operating table: free — and what it is meant for one day, said as what it is: planned, not there */
function tablePage() {
  const out = [];
  const urgent = emergencies();
  if (urgent.length) {
    const c = el('div', 'callout warn', `${T('today.now', { names: Office.namesSome([...new Set(urgent.map((x) => x.p.name))]) })} `);
    const a = el('a', '', T('today.go'));
    a.href = `#/${ID}`;
    c.appendChild(a);
    out.push(c);
  }
  const free = el('div', 'hc-free');
  free.append(Office.avatar(ID, true), el('p', '', T('table.empty')), el('small', '', T('table.free')));
  const section = (head, ...kids) => { const s = el('section', 'section'); s.append(head, ...kids); return s; };
  const cards = el('div', 'cards');
  OPERATIONS.forEach((o) => cards.appendChild(operation(o)));
  out.push(free, section(Office.sectionHead(T('table.title'), T('table.sub'), { place: 'table.title' }), cards),
    section(Office.sectionHead(T('never.title'), '', { place: 'never.title' }), list(NEVER.map((k) => T(`never.${k}`)))),
    section(Office.sectionHead(T('today.title'), '', { place: 'today.title' }), el('p', 'hc-today', T('today.text'))));
  return out;
}

/** Above everything: the new look brought nothing, so this is how things were then */
function troubleNote() {
  if (!trouble()) return [];
  const then = state.looked ? T('trouble.as_of', { when: fmt.date(state.looked) }) : T('phase.nothing');
  return [el('div', 'callout warn', `${T(`trouble.${trouble()}`)} ${then}`)];
}

function notes() {
  const out = [];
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

function render() {
  const desk = Office.desks.get(ID);
  const urgent = state ? emergencies() : [];
  const pages = { list: PAGES(), current: page };
  if (page === 'table') {
    view.replaceChildren(Office.deskHead(desk, { bubble: T('bubble.table'), pages }).head, ...tablePage());
    return;
  }
  const { head } = Office.deskHead(desk, { pages, bubble: urgent.length ? boards(urgent) : !state ? bubbleText() : Office.withGreeting(ID, bubbleText()) });
  if (urgent.length) head.classList.add('hc-urgent');
  if (!state) { view.replaceChildren(head); return; }
  const help = Office.pageHelp(ID, [[T('help.verdicts'), T('help.verdicts_text')], [T('help.growth'), T('help.growth_text')], [T('help.sleep'), T('help.sleep_text')],
    [T('help.saved'), T('help.saved_text')], [T('help.unknown'), T('help.unknown_text')]]);
  view.replaceChildren(...troubleNote(), head, help, ...notes(), ...(patients().length ? [sw.el] : []));
  if (patients().length) sw.render();
}

Office.desk({
  id: ID,
  mount(root, sub) {
    view = root;
    page = Office.pageFrom(PAGES(), sub);
    if (page === 'table') { render(); load(false); return; }
    unfolded.clear();
    folds.clear();
    if (bar) bar.reset();
    // #/hippocrash/disk/<name>: a colleague's link to one card (the Night Watchman's); a pool's disk opens its pool
    const m = /^disk\/([\w.~-]{1,64})$/.exec(sub || '');
    sw.mount(m ? '' : sub);
    const open = () => {
      if (!m || !state || !view) return;
      const p = find(m[1]) || patients().find((x) => (x.members || []).some((y) => y.name === m[1]));
      if (!p) return;
      unfolded.add(`card:${p.name}`);
      if (sw.active() === 'loss') sw.pick('', 'route');
      render();
      Office.reveal(`patient:${p.name}`);
    };
    render();
    if (m) Office.subroute('');
    load(false).then(open);
  },
  unmount() { view = null; clearTimeout(again); },
  // a state only the agent has (kept in RAM), or none that went through: asked of him, not of the kept file
  poll() { load(!!trouble() || !!(state && state.unsaved)); },
  agentChanged() { if (view) render(); },
  greetOk: () => true,
  async reception() {
    if (!state) await load(false);
    if (!state) return null;
    return { bubble: Number(tally().bad) > 0 ? T('tally.bad', { n: Number(tally().bad) }) + '.' : bubbleText(), facts: patients().length ? [tallyText()] : [] };
  },
});

// the places for the search (core.js; places.json lists the same keys): two tiles, two sections, the help; each patient an item
Office.places(ID, [
  { kind: 'section', key: 'patients.title', route: `#/${ID}/patients` },
  { kind: 'section', key: 'loss.title', route: `#/${ID}/loss` },
  ...['verdicts', 'growth', 'sleep', 'saved', 'unknown'].map((k) => ({ kind: 'help', key: `help.${k}`, text: `help.${k}_text` })),
  ...sw.places(),
  // the operating table (#/hippocrash/table)
  ...['table', 'never', 'today'].map((k) => ({ kind: 'section', key: `${k}.title`, route: `#/${ID}/table`, crumb: 'page.table' })),
]);
Office.placesFrom(ID, (s) => (Array.isArray(s.patients) ? s.patients : []).filter((p) => p && typeof p.name === 'string')
  .map((p) => ({ text: p.name, sub: Office.has(`${ID}.verdict.${p.verdict}`) ? T(`verdict.${p.verdict}`) : '', route: `#/${ID}/disk/${p.name}`, anchor: `patient:${p.name}` })));
})();
