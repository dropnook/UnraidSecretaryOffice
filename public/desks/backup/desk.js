/* Mr. Backupsy — runs the unraid-backup script: what it is doing right now and
   when it will be done, how the last nights went, which shares are protected
   how, what changed since the setup, and how to get things back.
   The agent part lives in agent/desks/backup.php, the engine in backup/. */
(() => {
'use strict';

const ID = 'backup';
/**
 * His words. Those of the setup that say «offsite» for the level with Kopia have a twin «<key>_usb» for a server whose only
 * Kopia targets are USB disks (onlyUsb()): nothing leaves the house there, and «local + USB disk» is what it is
 */
const words = Office.scope(ID);
const T = (key, vars) => words(USB_WORDS.has(key) && onlyUsb() ? key + '_usb' : key, vars);
const USB_WORDS = new Set([
  'setup.sum_level.2', 'setup.tile.ret_offsite', 'setup.msg.place_not_kopia', 'setup.app_dep_own', 'setup.app_dep_own_hint', 'setup.level.2',
  'setup.level.partner_kopia', 'setup.level_hint.2', 'setup.level_hint.partner_kopia', 'setup.lock_pkg', 'setup.ds_kopia', 'setup.retention_sub',
  'setup.r_exceptions', 'setup.vm_upload_hint', 'setup.lock_place_hint', 'setup.lock_min_hint', 'setup.items', 'setup.items_sub',
  'setup.new_chip_hint_kopia', 'setup.new_chip_hint_kopia_partner', 'setup.waiting_kopia', 'setup.waiting_kopia_hint', 'setup.preset.kopia', 'setup.preset.kopia_partner',
  'setup.preset.kopia_text', 'setup.preset.kopia_size', 'setup.preset.kopia_new_text', 'setup.preset.kopia_new_none', 'partner.where_offsite',
  'partner.where_both', 'partner.via_own_source', 'partner.with_share_offsite', 'partner.with_share_both', 'partner.via_share_offsite']);
/** «{n} <noun>» from the lang key count.<what> — its one/other forms (several counts in one text are composed of these) */
const nOf = (what, n) => T('count.' + what, { n: Number(n) || 0 });
const { el, fmt } = Office;
const LIVE_POLL = 5000;
const SETUP_STALE = 600;          // seconds: an older plan gets a warning on the setup page
const SETUP_REPLAN = 60;          // seconds: an older plan is read again when the setup page opens (a share made meanwhile)
const KOPIA_ROOT_EXAMPLE = '/uso'; // the Kopia container path new setups are shown, while the real one isn't known

// phases of a run (status.json "phase") grouped into the steps the desk shows
const STEPS = [
  ['prepare', ['start', 'inventory']],
  ['dumps', ['vm_shutdown', 'maintenance', 'manifest', 'stopping_apps', 'dumps']],     // vm_shutdown: engine 2.22, before anything stops
  ['snapshots', ['stopping', 'vms', 'snapshots', 'starting']],
  ['partner', ['partner']],                                // engine 2.27: to the partner offices, before Kopia (shown only in a run that has partners)
  ['kopia', ['mounting', 'kopia']],
  ['finish', ['unmounting', 'cleanup', 'aborting', 'done']],
];

const KOPIA_STEP = STEPS.findIndex(([n]) => n === 'kopia');

let state = null;
let view = null;
let page = 'main';             // 'main' or 'setup' (#/backup/setup)
let liveTimer = null;

// ------------------------------------------------------------------ loading
/** His state: as kept at once, a new look following on his page (core.js Office.loadState()); fresh waits for a new look */
async function load(fresh) {
  return Office.loadState(ID, { fresh }, took);
}
function took(j) {
  const was = !!(state && state.running);
  if (j.ok && j.state) state = j.state;
  if (view && page === 'main') render();
  // 1.60.1 (a user: the tour «hung» on the setup page - its buttons grey, the bubble «still checking»): the setup page
  // follows the run too and is drawn anew once it ends
  else if (view && page === 'setup' && was !== !!(state && state.running)) renderSetup();
  schedule();
}

/** While a run is going on, look every few seconds - on both pages (the setup's buttons wait for it too) */
function schedule() {
  clearTimeout(liveTimer);
  if (view && (page === 'main' || page === 'setup') && state && (state.running || (state.setup && state.setup.running))) {
    liveTimer = setTimeout(() => {
      if (!document.hidden && !Office.dialogOpen() && !Office.menuOpen()) load(true);
      else schedule();
    }, LIVE_POLL);
  }
}

// ------------------------------------------------------------------ helpers
/** Durations, with seconds when it was quick */
const dur = (seconds) => (seconds < 60 ? `${Math.max(0, Math.round(seconds))}\u00a0s` : fmt.duration(seconds));   // «13 s» never broken apart

function chip(text, cls, title) {
  const c = el('span', 'chip' + (cls ? ' ' + cls : ''), text);
  if (title) c.title = title;
  return c;
}

const RESULT_CHIP = { ok: 'ok', warnings: 'warn', errors: 'danger', failed: 'danger', aborted: 'warn', running: 'accent', skipped: 'warn' };
function resultChip(result) {
  return chip(T('result.' + result), RESULT_CHIP[result] || '');
}

/** A section with its heading, the explanation under it, and extras on the right */
function section(title, sub, ...extra) {
  const s = el('section', 'section');
  s.appendChild(Office.sectionHead(title, sub, ...extra));
  return s;
}

function button(text, kind, act) {
  const b = el('button', 'btn' + (kind ? ' ' + kind : ''), text);
  b.type = 'button';
  b.onclick = act;
  return b;
}

/** Why a run ended: known codes translated (engine 2.65: with the run's message_params - sizes as sizes - when the
 *  words need them, else the code's words without them: message.<code>_plain), the script's own words otherwise */
function messageText(m, params) {
  const code = String(m).replace(/^exit \d+$/, 'exit');
  if (!Office.has(`${ID}.message.${code}`)) return m;
  const p = { detail: m };
  Object.entries(params && typeof params === 'object' ? params : {}).forEach(([k, v]) => {
    p[k] = (k === 'free' || k === 'need') && /^\d+$/.test(String(v)) ? fmt.size(Number(v)) : String(v);
  });
  const raw = Office.strings[`${ID}.message.${code}`];
  const need = typeof raw === 'string' ? [...raw.matchAll(/\{(\w+)\}/g)].map((x) => x[1]) : [];
  if (need.every((k) => p[k] !== undefined)) return T('message.' + code, p);
  return Office.has(`${ID}.message.${code}_plain`) ? T(`message.${code}_plain`) : m;
}

/** A Kopia source as the run names it: a share, "flash", or app:<name> / vm:<name> (a source of its own, engine 2.19) */
function srcLabel(name) {
  const m = /^(app|vm):(.*)$/.exec(name || '');
  if (m) return T('src.' + m[1], { name: m[2] });
  return name === 'flash' ? T('flash') : name;
}
/** A list of names, five at most: «a, b, c, d, e … (+3)» */
const namesSome = (list) => list.slice(0, 5).join(', ') + (list.length > 5 ? ` … (+${list.length - 5})` : '');
/** A unit that goes to a partner office (engine 2.27): the backup place, share:<name>, vm:<name> */
function unitLabel(u) {
  if (u === 'place') return T('partner.unit_place');
  const m = /^(share|vm|app):(.*)$/.exec(u || '');
  return m ? (m[1] === 'vm' ? T('src.vm', { name: m[2] }) : m[1] === 'app' ? T('partner.unit_app', { name: m[2] }) : m[2]) : (u || '');
}
/** A partner's name: as the run names it (status.json partner.partners), else as settings.ini does (state.partners) */
function partnerName(id, run) {
  const p = ((run && run.partners) || []).find((x) => x.id === id) || ((state && state.partners) || []).find((x) => x.id === id);
  return p ? p.name : id;
}
/** Why a unit didn't go to a partner, in a few words (the engine's code when no text knows it) */
const partnerWhyShort = (w) => (Office.has(`${ID}.partner.why_short.${w}`) ? T('partner.why_short.' + w) : w);
/** How many units a run's partner phase has done with so far (sent, skipped, failed) */
const partnerDoneCount = (p) => ((p && p.done) || []).length + ((p && p.skipped) || []).length + ((p && p.failed) || []).length;
/** A run's mode as the card titles it: a --no-kopia run (engine 2.42: status.json skip_kopia) is «Backup without the offsite upload» */
const runModeOf = (s) => (s && s.mode === 'backup' && s.skip_kopia ? 'nokopia' : (s && s.mode) || 'backup');
/**
 * The transfer going on, as the agent reckons it (state.partners[].current: rate = the median of the last 10 minutes,
 * estimate from zfs send -nP, eta): «To vault: appdata — 1.2 of ~4.3 GB · 85 MB/s · about 1 min left (2 of 3 done)»
 */
function partnerRateOf(s) {
  const pc = s && s.partner && s.partner.current;
  if (!pc) return null;
  const mine = ((state && state.partners) || []).find((x) => x.id === pc.id);
  const c = mine && mine.current && mine.current.unit === pc.unit ? mine.current : null;
  // engine 2.73: several datasets at once — their sums (the agent's rate is what the run moved to that partner)
  const many = partnerStreamsOf(s);
  const bytes = many ? many.reduce((a, x) => a + (x.bytes || 0), 0) : pc.bytes || 0;
  const own = many && many.every((x) => x.estimate) ? many.reduce((a, x) => a + x.estimate, 0) : null;
  return { bytes, estimate: (c && c.estimate) || (many ? own : pc.estimate) || null, rate: c && typeof c.rate === 'number' ? c.rate : null,
    eta: c && typeof c.eta === 'number' ? c.eta : null };
}
/** Engine 2.73: the transfers going on to the current partner when there are several at once (status.json partner.streams), else null */
function partnerStreamsOf(s) {
  const pc = s && s.partner && s.partner.current;
  const many = pc && Array.isArray(s.partner.streams) ? s.partner.streams.filter((x) => x && x.id === pc.id) : [];
  return many.length > 1 ? many : null;
}
/** «appdata» — or, several at once, «appdata and 2 more» */
const partnerUnitsLabel = (units) => (units.length > 1 ? T('partner.units_more', { unit: unitLabel(units[0]), n: units.length - 1 }) : unitLabel(units[0]));
const partnerNowUnits = (s) => partnerUnitsLabel((partnerStreamsOf(s) || [s.partner.current]).map((x) => x.unit));
/**
 * The whole partner step in bytes, over every unit of the run like its «(24 of 28 done)»: what left so far (the units sent,
 * the ones going on) and about all of it (those, plus what the engine expects to send of each unit still waiting:
 * status.json partner.planned[].estimate — proposed for the engine, its run log already names the sizes). Null when a unit
 * going on or waiting has no size (an engine without that field, a resumed transfer): then the line of the units going on
 * only, as before. A real server (2026-12-19, a first transfer of ~2.6 TB) read «88 GB of ~358 GB» — the two units going on.
 */
function partnerTotalOf(s) {
  const p = s && s.partner;
  if (!p || !Array.isArray(p.planned) || !p.planned.length) return null;
  const key = (x) => `${x.id}|${x.unit}`;
  const num = (v) => (typeof v === 'number' && v >= 0 ? v : null);
  const over = new Set();
  let done = 0, total = 0;
  (p.done || []).forEach((x) => { over.add(key(x)); done += num(x.bytes) || 0; total += num(x.bytes) || 0; });
  [...(p.skipped || []), ...(p.failed || [])].forEach((x) => over.add(key(x)));      // nothing more goes of these
  const going = Array.isArray(p.streams) && p.streams.length ? p.streams : (p.current ? [p.current] : []);
  for (const x of going) {
    if (over.has(key(x))) continue;
    over.add(key(x));
    if (!(num(x.estimate) > 0)) return null;
    done += num(x.bytes) || 0;
    total += Math.max(x.estimate, num(x.bytes) || 0);
  }
  for (const x of p.planned) {
    if (over.has(key(x))) continue;
    if (num(x.estimate) === null) return null;
    total += x.estimate;
  }
  return { done, total };
}
function partnerNowText(s) {
  const pc = s.partner.current;
  const r = partnerRateOf(s) || { bytes: pc.bytes || 0, estimate: null, rate: null, eta: null };
  const base = { name: partnerName(pc.id, s.partner), unit: partnerNowUnits(s), n: partnerDoneCount(s.partner), total: (s.partner.planned || []).length };
  const all = partnerTotalOf(s);
  const parts = [all ? T('partner.now_all', { ...base, done: fmt.size(all.done), size: fmt.size(all.total) })
    : r.estimate ? T('partner.now_of', { ...base, done: fmt.size(r.bytes), size: fmt.size(r.estimate) }) : T('partner.now', { ...base, size: fmt.size(r.bytes) })];
  if (r.rate) parts.push(T('partner.rate', { rate: fmt.size(r.rate) }));
  // the time left: all of it at the measured rate when every unit has its size, else that of the units going on
  const eta = all && r.rate ? Math.ceil(Math.max(0, all.total - all.done) / r.rate) : r.eta;
  if (eta !== null && r.rate) parts.push(eta < 60 ? T('partner.left_soon') : T('partner.left', { left: fmt.duration(Math.ceil(eta / 60) * 60) }));
  return parts.join(' · ');
}

/** The own Kopia source of an app or VM (state.items), if it has one */
const itemOf = (kind, name) => (state && state.items || []).find((i) => i.kind === kind && i.name === name) || null;
/** A chip for an app's or VM's own Kopia source: when Kopia last had it */
function itemChip(it) {
  const l = it.last;
  // no folder in its source ([app] folder): only its package goes there — never said as if its data did (2026-12-09)
  const pkg = it.kind === 'app' && Array.isArray(it.folders) && !it.folders.length ? '_pkg' : '';
  const text = !l ? T('item.chip_never' + pkg) : l.ok ? T('item.chip' + pkg, { when: fmt.relative(l.time) }) : T('item.chip_failed');
  return chip(text, l && !l.ok ? 'danger' : 'ok', T('item.chip_hint' + pkg, { path: it.path || '.' + it.kind + 's/' + it.name }));
}

const lastRun = () => (state && state.history && state.history[0]) || null;
/**
 * The scheduled backup that didn't run (the truth review T25): the schedule's last due time (the agent's `prev`) passed by
 * more than half its interval (at most 3 h - a run may wait its turn behind Ms. Moverelli's) and no backup started since.
 * Null while one runs or waits for its minute, before the first backup, without a schedule, or from an older agent (no prev).
 */
function missedRun() {
  const sc = state && state.schedule;
  const last = lastRun();
  if (!sc || !sc.enabled || typeof sc.prev !== 'number' || !last || live() || state.queued) return null;
  const every = typeof sc.next === 'number' && sc.next > sc.prev ? sc.next - sc.prev : 6 * 3600;
  if (Date.now() / 1000 - sc.prev < Math.min(3 * 3600, Math.max(900, every / 2))) return null;
  return last.started >= sc.prev - 120 ? null : sc.prev;
}
const missedLine = () => (missedRun() ? T('stat.missed', { when: fmt.date(missedRun()) }) : '');
/** A run that ended because the array was being stopped (engine 2.24): stopped on purpose, nothing lost — never a failure */
const arrayStopped = (r) => !!(r && r.result === 'aborted' && r.message === 'array_stopping');
/** How many shares a run left out because their pool slept (engine 2.28, asleep_pools = skip) */
const asleepUnits = (r) => (r && r.asleep && r.asleep.units) || 0;
/**
 * The newest backup run that was skipped because the lock was busy (engine 2.20: state.skips) — as long
 * as no run finished or started after it. Skips are no runs: history, «last run» and estimates never see them.
 */
function newSkip() {
  const k = ((state && state.skips) || [])[0];
  // engine 2.82: a scheduled start without settings is no run kept from its work - the page's «not set up» says it
  if (!k || k.reason === 'settings_missing') return null;
  const last = lastRun();
  if (last && (last.finished || last.started) >= k.time) return null;
  const s = status();
  if (live() && s && s.started > k.time) return null;
  return k;
}
/** Why a run was skipped, in words: which run, and who had the lock (holder from lock-holder.json, its phase from status.json) */
function skipText(k) {
  if (k.reason === 'settings_missing') return T('skipped.frame_unset', { when: fmt.date(k.time, true) });   // engine 2.82
  const h = k.holder || {};
  let why = 'skipped.why_' + (['backup', 'check', 'dryrun', 'setup', 'restore'].includes(h.kind) ? h.kind : 'other');
  if (h.kind === 'backup' && h.phase === 'kopia' && h.current) why = 'skipped.why_backup_kopia';
  if (h.kind === 'restore' && h.what) why = 'skipped.why_restore_what';
  const text = T(why, { since: h.started ? fmt.date(h.started, true) : '…', source: srcLabel(h.current || ''), what: h.what || '' });
  return T('skipped.frame_' + (['check', 'dryrun'].includes(k.mode) ? k.mode : 'backup'), { when: fmt.date(k.time, true), why: text });
}
/** The packages in the backup place (engine 2.18+), null before the first run that wrote some */
const packages = () => {
  const pk = state && state.packages;
  return pk && pk.found && (pk.apps.length || pk.vms.length || pk.server) ? pk : null;
};
/** The packages found without settings (B42: settings.ini gone; the agent looked where the last runs wrote, else in the
 *  office's share — `from`; `packages`: never set up here, they lay in the office's share): shown read only until he is set
 *  up. An older agent says no `from`: settings */
const pkUnset = () => { const pk = packages(); return !!(pk && pk.from && pk.from !== 'settings'); };
const status = () => (state && state.status) || null;
const live = () => !!(state && state.running);
const canAct = () => !!(state && state.found && state.compatible && Office.agent.running);
/** Mr. Restori holds the engine's lock (a restore of his): no run, check or setup meanwhile — the agent refuses too */
const restoring = () => !!(state && state.holder && state.holder.holder === 'restore');
/**
 * The kind of run going on: backup, check (the «Tour» button) or dryrun — the lock's note first (status.json may
 * still be the last run's for a moment), then status.json; anything else is a run
 */
function runMode() {
  const h = state && state.holder;
  if (h && ['backup', 'check', 'dryrun'].includes(h.holder)) return h.holder;
  const s = status();
  return s && s.result === 'running' && ['check', 'dryrun'].includes(s.mode) ? s.mode : 'backup';
}
/**
 * One run a minute (the agent refuses a second one in the minute the last one started: backupMinuteTaken() — the run's
 * name and its snapshots carry the minute). After an apply the agent starts its own plan + tour, and a click on «Tour»
 * right after met that refusal (Benj, 2026-10-12): the page knows the last run's start (status.json, any mode) and
 * says so before the click — {left: seconds until the minute changes, mode, started} while the last run started in this
 * minute and nothing runs now, else null. The agent's refusal stays the last guard (the clocks may differ by seconds).
 */
function minuteTaken(now = Date.now() / 1000) {
  const s = status();
  // 1.60.1 (a user: a tour, a plan or an apply made him wait): only a real backup holds its minute - its snapshots carry it
  if (!s || !(s.started > 0) || live() || ['check', 'dryrun'].includes(s.mode)) return null;
  const left = Math.ceil((Math.floor(s.started / 60) + 1) * 60 - now);
  // a browser behind the server's clock sees a start «ahead»: still this minute (up to two, anything further is no clock)
  return left > 0 && left <= 120 ? { left, mode: 'backup', started: s.started, at: (Math.floor(s.started / 60) + 1) * 60 } : null;
}
let minuteTimer = null;
/**
 * The buttons that start a run (the head's «Tour» and «Start a run…», the start dialog's button) grey while the minute
 * is taken, their tooltip counting the seconds down; at the minute's change they come back and the page is drawn again
 * (the bubble's «The tour just ran» goes). blocked() = every other reason they are grey.
 */
function minuteGuard(buttons, blocked = () => false, onFree = null) {
  clearInterval(minuteTimer);
  const tick = () => {
    const m = minuteTaken();
    // never grey for the minute (1.60.1): a backup asked for now starts at the next minute (the agent queues it)
    buttons.forEach((b) => { b.disabled = blocked(); b.title = m ? T('minute.queue_hint', { time: fmt.time(m.at) }) : ''; });
    return m;
  };
  if (!tick()) return;
  minuteTimer = setInterval(() => {
    if (tick()) return;
    clearInterval(minuteTimer);
    if (onFree) onFree();
  }, 1000);
}
/** The page drawn again at the minute's change (not under an open dialog: it keeps its own buttons) */
function minuteFree() {
  if (!view || Office.dialogOpen()) return;
  if (page === 'setup') renderSetup(); else render();
}

/** A stop text named by that kind: «Stop the tour» for a check, «Stop the dry run», a backup keeps «Stop the run» */
const stopKey = (key, mode = runMode()) => (mode === 'backup' ? key : `${key}_${mode}`);

/**
 * The Kopia source going up for the first time right now (agent: backupUpload()) — its size, what
 * Kopia read so far, the rate; null for any other source. Its seconds left as of now (measured at u.time).
 */
function uploadNow() {             // not firstUpload(): that name is the setup's reckoning below, and a second declaration wins
  const s = status();
  const u = state && state.upload;
  return u && u.first && live() && s && s.kopia && s.kopia.current === u.source ? u : null;
}
const firstLeft = (u) => (u.left === null || u.left === undefined ? null : Math.max(0, u.left - (Date.now() / 1000 - u.time)));

/**
 * A first upload in words: Mr. Backupsy's bubble (bubble.first_*) or the run card's plain line (first.*).
 * The rate is what Kopia reads (rchar); what it really sent so far (wchar) follows on its own.
 */
function firstText(u, bubble) {
  const pre = bubble ? 'bubble.first_' : 'first.';
  const sent = u.sent > 0 ? ' ' + T(pre + 'sent', { sent: fmt.size(u.sent) }) : '';
  return firstWords(u, pre) + sent;
}
function firstWords(u, pre) {
  const share = srcLabel(u.source);
  if (u.size === null || u.size === undefined) return T(pre + 'nosize', { share });
  const size = fmt.size(u.size);
  const left = firstLeft(u);
  if (!u.rate || left === null) return T(pre + 'measuring', { share, size });
  const rate = fmt.size(u.rate);
  if (left < 60) return T(pre + 'soon', { share, size, rate });
  return T(pre + 'eta', { share, size, rate, time: fmt.time(Date.now() / 1000 + left) });
}

/**
 * The rate of this run's offsite upload so far, for the very first backup's rough estimate (2026-10-15): the sources done
 * (their sizes, agent: state.rough, in their real seconds) and the one going up (what Kopia read since it started) —
 * before a minute of that, the rate measured on the one going up. Bytes/s, null while nothing was measured.
 */
function roughRate(s, u) {
  const sizes = (state.rough && state.rough.sizes) || {};
  let bytes = 0;
  let secs = 0;
  ((s.kopia && s.kopia.done) || []).forEach((d) => {
    if (d.ok && typeof sizes[d.name] === 'number' && d.seconds > 0) { bytes += sizes[d.name]; secs += d.seconds; }
  });
  if (u && typeof u.read === 'number' && u.time > u.since) { bytes += u.read; secs += u.time - u.since; }
  return secs >= 60 && bytes > 0 ? bytes / secs : (u && u.rate) || null;
}

/**
 * Where the run is and when it will be done, from the durations of earlier runs — except a source going
 * to Kopia for the first time: its own measure (size, rate), never "late". The very first backup (no good run
 * to go by: estimates.total null) gets a rough one in the Kopia step (`rough`): a source not started yet at its
 * size at this run's rate (roughRate()), the flash (never measured, a few MB) as nothing
 */
function progress() {
  const s = status();
  if (!s || !live()) return null;
  const est = state.estimates || { sources: {} };
  const now = Date.now() / 1000;
  const planned = (s.kopia && s.kopia.planned) || [];
  const done = new Map(((s.kopia && s.kopia.done) || []).map((d) => [d.name, d]));
  const phase = s.phase;
  const step = Math.max(0, STEPS.findIndex(([, phases]) => phases.includes(phase)));
  const first = uploadNow();
  const firstRun = est.total === null || est.total === undefined;
  const sizes = (firstRun && state.rough && state.rough.sizes) || null;
  const rate = sizes ? roughRate(s, first) : null;
  let remaining = 0;
  let known = true;
  let overdue = false;

  // the very first backup: what is left of a source at its size and this run's rate (null: can't be told)
  const roughLeft = (name) => {
    if (!sizes) return null;
    if (name === 'flash' && typeof sizes[name] !== 'number') return 0;
    if (typeof sizes[name] !== 'number' || !rate) return null;
    const gone = name === s.kopia.current && s.kopia.current_since ? now - s.kopia.current_since : 0;
    return Math.max(0, sizes[name] / rate - gone);
  };
  const sourceLeft = (name) => {
    if (first && name === first.source) {
      const left = first.rate && first.size !== null && first.size !== undefined ? firstLeft(first) : roughLeft(name);
      if (left === null) known = false;
      return left || 0;
    }
    const e = est.sources[name];
    if (e === undefined || e === null) {
      const left = roughLeft(name);
      if (left === null) known = false;
      return left || 0;
    }
    if (name === s.kopia.current && s.kopia.current_since) {
      const elapsed = now - s.kopia.current_since;
      if (elapsed > e) overdue = true;
      return Math.max(0, e - elapsed);
    }
    return e;
  };

  // the partner step (engine 2.27; status.json partner.planned once the inventory is done): every planned transfer not made
  // yet at the seconds of its last one (agent: estimates.partner) — a unit never sent makes that step unknown, never 99 %
  // (2026-10-12); the rest still has its time (partnerUnknown, 2026-10-17). Before the plan (the inventory) the units the
  // partners got last time (status.json partner.partners from the run's first line, engine 2.45)
  const sp = s.partner && Array.isArray(s.partner.planned) ? s.partner : null;
  const pest = est.partner || {};
  const unitKey = (x) => `${x.id}|${x.unit}`;
  let partnerUnknown = false;
  const partnerLeft = () => {
    if (!sp) return 0;
    if (!sp.planned.length) {
      return (sp.partners || []).reduce((sum, x) => {
        const last = Object.keys(pest).filter((k) => k.startsWith(x.id + '|'));
        if (!last.length) partnerUnknown = true;
        return last.reduce((a, k) => a + (typeof pest[k] === 'number' ? pest[k] : 0), sum);
      }, 0);
    }
    const over = new Set([...(sp.done || []), ...(sp.skipped || []), ...(sp.failed || []), ...(sp.current ? [sp.current] : []), ...(sp.streams || [])].map(unitKey));
    return sp.planned.reduce((sum, x) => {
      if (over.has(unitKey(x))) return sum;
      const e = pest[unitKey(x)];
      if (typeof e !== 'number') { partnerUnknown = true; return sum; }
      return sum + e;
    }, 0);
  };

  if (s.phase === 'partner') {
    // a unit on its way to a partner (engine 2.42): what is left of this transfer at the measured rate — before the rate,
    // its last transfer's seconds less the time it is on its way —, then the partner units after it, then Kopia's sources
    // — past that time without a rate: «longer than usual», never a 99 % that sits (2026-10-17)
    const pr = partnerRateOf(s);
    // every unit with its size (partnerTotalOf) and a rate: all that is left of the step at that rate, the units waiting too
    const pt = pr && pr.rate ? partnerTotalOf(s) : null;
    if (pt) remaining += Math.max(0, pt.total - pt.done) / pr.rate;
    else if (pr && pr.eta !== null && pr.rate) remaining += pr.eta;
    else if (sp && sp.current && typeof pest[unitKey(sp.current)] === 'number') {
      // several at once (engine 2.73): they go side by side — the one with the most left
      const left = Math.max(...(partnerStreamsOf(s) || [sp.current]).map((x) => (typeof pest[unitKey(x)] === 'number' ? pest[unitKey(x)] : pest[unitKey(sp.current)])
        - (now - (x.since || now))));
      if (left < 0) overdue = true;
      remaining += Math.max(0, left);
    } else if (sp && sp.current) partnerUnknown = true;
    if (!pt) remaining += partnerLeft();
    planned.forEach((n) => { remaining += sourceLeft(n); });
  } else if (step < KOPIA_STEP) {
    // the part before the partner step (an agent before 2026-10-12: before Kopia, the partners' last time in it)
    const pre = typeof est.prepare === 'number' ? est.prepare : est.before;
    if (typeof pre === 'number') remaining += Math.max(0, pre - (now - s.started));
    else if (!planned.length && !(sp && sp.planned.length) && est.total) remaining += Math.max(0, est.total - (now - s.started));
    else known = false;
    if (typeof est.prepare === 'number') remaining += partnerLeft();
    planned.forEach((n) => { remaining += sourceLeft(n); });
  } else if (step === KOPIA_STEP) {
    planned.filter((n) => !done.has(n)).forEach((n) => { remaining += sourceLeft(n); });
  }
  // the extra targets (status.json targets, engine 2.87) come after Kopia's sources - found on a real server (2026-12-14): a USB
  // disk being written read «99 % · 0 min left». One still before or in its step: on its first copy no time at all (hours,
  // never a wrong one); else at least what is left of a whole run's usual length (earlier runs had its step in them). One full
  // last time (K24) takes no copy worth hours: the estimate goes on without it, and the card says so
  const tgts = pendingTargets(s);
  const targetsFull = tgts.filter((t) => fullNow(t.id));
  const targetFirst = tgts.find(isFirstCopy) || null;
  if (targetFirst) known = false;
  else if (tgts.length) {
    if (typeof est.total === 'number') {
      const rest = est.total - (now - s.started);
      if (rest > remaining) remaining = rest;
      else if (rest < 0 && remaining <= 0 && tgts.some((t) => t.result === 'running')) overdue = true;
    } else if (tgts.length > targetsFull.length) known = false;
  }
  const elapsed = now - s.started;
  const silent = storageSilent(s);
  const whole = known && !partnerUnknown && !silent;
  return {
    silent,
    targetFirst,
    targetsFull,
    step,
    planned,
    done,
    eta: whole ? now + remaining : null,
    percent: whole && elapsed + remaining > 0 ? Math.min(99, Math.round(elapsed / (elapsed + remaining) * 100)) : null,
    // the rest known, the partner step not (a unit never sent): the rest's end — «plus the partner step»
    restEta: known && partnerUnknown && !silent ? now + remaining : null,
    overdue,
    first,
    rough: firstRun && known,
    firstRun,
  };
}

/**
 * The storage the run going on writes to does not answer (engine 2.99.9, status.json silent_since beside the upload going on):
 * {since, name: '' for «main», else the target's} - or null. While it lasts no time left is told: nothing arrives
 */
function storageSilent(s) {
  const at = (x) => (x && x.current && typeof x.silent_since === 'number' && x.silent_since > 0 ? x.silent_since : 0);
  if (!s) return null;
  if (at(s.kopia)) return { since: at(s.kopia), name: '' };
  const t = (Array.isArray(s.targets) ? s.targets : []).find((x) => x && x.result === 'running' && at(x));
  return t ? { since: at(t), name: t.name || t.id } : null;
}
const storageSilentText = (q) => T(q.name ? 'silent.now_target' : 'silent.now', { when: fmt.time(q.since), name: q.name });

/** This run's extra targets still to come or being written (status.json targets: result planned | running) */
const pendingTargets = (s) => (s && Array.isArray(s.targets) ? s.targets : []).filter((t) => t && typeof t.id === 'string' && ['planned', 'running'].includes(t.result));

/**
 * A USB target whose last step found no room (the agent's `full`, backupTargetFull(); an agent before it: the last step's why),
 * null: it has room as far as known - also while a run writes to it and its disk has clearly more free than at that step
 */
function targetFull(id) {
  const t = extraTargets().find((x) => x.id === id);
  if (!t) return null;
  const f = t.full && typeof t.full === 'object' ? t.full
    : t.full === undefined && t.last && t.last.why === 'full' ? { kind: 'full', since: null, sure: false, at: t.last.finished || 0, free: null, nothing: false, broke: null, units: [], none: [] } : null;
  if (!f || f.kind !== 'full') return f;
  const look = ((state && state.target_now) || []).find((x) => x && x.id === id);
  const run = live() && pendingTargets(status()).find((x) => x.id === id);
  if (look && typeof f.free === 'number' ? look.size - look.used > f.free + 2 ** 30 + look.size / 100
    : run && (Array.isArray(run.done) ? run.done : []).some((d) => d && d.ok)) return null;
  return f;
}
/** … full altogether: nothing new goes there (not only some units that no longer fit) */
const fullNow = (id) => { const f = targetFull(id); return f && f.kind === 'full' ? f : null; };
/** This run makes the target's first copy: none is there and it can come - never of a disk without room for it (K24) */
const isFirstCopy = (t) => !!t.first_copy && !targetFull(t.id);
/** Bytes free at that step, in words: «unknown» when nobody measured it, never a 0 made of whole GB */
const fullFree = (f) => (typeof f.free !== 'number' ? T('targets.full.unknown') : f.whole_gb && f.free < 2 ** 30 ? T('targets.full.under') : fmt.size(f.free));
/** What had no room, as far as known, '' otherwise: the units without any copy there, else those (or the Kopia source) it ran out at; count: only how many */
function fullMissing(f, count) {
  const none = (Array.isArray(f.none) ? f.none : []).map(filesUnit);
  const what = none.length ? none : f.broke ? [srcLabel(f.broke)] : (Array.isArray(f.units) ? f.units : []).map(filesUnit);
  if (!what.length) return '';
  if (count && none.length) return T('targets.full.none_n', { n: none.length });
  const names = what.slice(0, 3).join(', ') + (what.length > 3 ? ' ' + T('targets.full.more', { n: what.length - 3 }) : '');
  return T(none.length ? 'targets.full.none' : 'targets.full.no_room', { what: names });
}
/** A full target in words: full since when, how much was free, what had no room */
const fullText = (f, count) => [f.since ? T(f.sure ? 'targets.full.since' : 'targets.full.since_least', { when: fmt.date(f.since) }) : T('targets.full.chip'),
  T('targets.full.free', { free: fullFree(f) }), fullMissing(f, count)].filter(Boolean).join(' · ');

/** The extra targets this run copies to: they are written in the step «offsite», with Kopia switched off too (a USB disk of plain files) */
const runTargets = (s) => (s && Array.isArray(s.targets) ? s.targets : []).filter((t) => t && t.result && t.result !== 'skipped');
/** A step's name; «offsite» is «USB disk» where «main» takes nothing and every target of this run is one */
const stepWord = (s, name) => {
  const to = runTargets(s);
  const mainOff = !!(s && s.skip_kopia) || !!(state && state.settings && state.settings.kopia_enabled === false);
  return T(name === 'kopia' && mainOff && to.length && to.every((t) => t.kind === 'usb') ? 'step.kopia_usb' : 'step.' + name);
};

/**
 * The run card's line of an extra target in this run (found on a real server, 2026-12-14: nothing of the USB disk while it was
 * written): its name, what it writes now and since when, how many units are done, how much lies on its disk (the agent's look at
 * its mount: state.target_now) - and on its first copy that no time can be told yet. Pure: {cls, mark, name, info}
 */
function targetRunLine(t) {
  const now = Date.now() / 1000;
  const done = (Array.isArray(t.done) ? t.done : []).filter((d) => d && typeof d.name === 'string');
  const bad = done.filter((d) => !d.ok).length;
  const look = ((state && state.target_now) || []).find((x) => x && x.id === t.id) || null;
  const info = [];
  let cls = '';
  let mark = '·';
  const full = fullNow(t.id);
  if (t.why === 'full' && !['planned', 'running'].includes(t.result)) {          // this run's step ended there: never a bare «failed», «✓» or nothing at all
    cls = 'failed';
    mark = '!';
    if (done.length) info.push(T('run_target.done', { n: done.length - bad }) + (bad ? ' · ' + T('run_target.failed', { n: bad }) : ''));
    info.push(full ? fullText(full) : T('targets.full.chip'));
  } else if (t.result === 'running') {
    cls = 'current';
    mark = '';
    if (t.current && typeof t.silent_since === 'number' && t.silent_since > 0) info.push(T('silent.short', { when: fmt.time(t.silent_since) }));
    if (t.current) info.push(T('run_target.now', { what: srcLabel(String(t.current)), d: dur(now - (t.current_since || now)) }));
    if (done.length) info.push(T('run_target.done', { n: done.length - bad }) + (bad ? ' · ' + T('run_target.failed', { n: bad }) : ''));
    if (look && look.size > 0) info.push(T('run_target.used', { used: fmt.size(look.used), size: fmt.size(look.size) }));
    if (full) info.push(T('run_target.full'));
    else if (isFirstCopy(t)) info.push(T('run_target.first'));
  } else if (t.result === 'planned') {
    if (full) info.push(T('run_target.full'), T('targets.full.free', { free: fullFree(full) }), fullMissing(full));
    info.push(isFirstCopy(t) ? T('run_target.first_next') : T('run_target.next'));
  } else if (['ok', 'warnings'].includes(t.result)) {
    cls = t.result === 'ok' ? 'ok' : 'failed';
    mark = t.result === 'ok' ? '✓' : '!';
    info.push(T('run_target.done', { n: done.length - bad }) + (bad ? ' · ' + T('run_target.failed', { n: bad }) : ''));
  } else if (t.result) {
    cls = 'failed';
    mark = '✕';
    info.push(t.result === 'aborted' ? T('run_target.aborted') : T('failed'));
  }
  return { cls, mark, name: T('run_target.name', { name: t.name || t.id }), info: info.filter(Boolean).join(' · ') };
}

/** His words in the head; pg 'setup': the setup page (no backup place yet: that first — bubblePlace()) */
function bubbleText(pg) {
  if (!state) return [T('bubble.loading')];
  if (!state.found) return [T('bubble.missing')];
  if (state.asleep) return [T('bubble.asleep')];
  const out = [];
  const s = status();
  if (live()) {
    const p = progress();
    if (s && s.mode !== 'backup') out.push(T('bubble.running_' + s.mode));
    else if (s && s.kopia.current) {
      out.push(T('bubble.running_kopia', { share: srcLabel(s.kopia.current), n: s.kopia.done.length + 1, total: s.kopia.planned.length }));
      if (p && p.first) out.push(firstText(p.first, true));
    } else if (s && s.phase === 'vm_shutdown') out.push(T('bubble.running_vm_shutdown'));
    else if (s && s.phase === 'partner' && s.partner && s.partner.current) {
      const pc = s.partner.current;
      out.push(T('partner.bubble', { unit: partnerNowUnits(s), name: partnerName(pc.id, s.partner), n: partnerDoneCount(s.partner) + 1, total: (s.partner.planned || []).length }));
    }
    else if (s) out.push(T('bubble.running_phase', { step: stepWord(s, STEPS[p ? p.step : 0][0]) }));
    else out.push(T('bubble.running_old', { step: state.step || '…' }));
    if (p && p.silent) out.push(storageSilentText(p.silent));
    else if (p && p.eta) out.push(T(p.overdue ? 'bubble.eta_late' : p.rough ? 'bubble.eta_rough' : 'bubble.eta', { time: fmt.time(p.eta) }));
    else if (p && p.restEta) out.push(T('bubble.eta_partner_unknown', { time: fmt.time(p.restEta) }));
    if (newSkip()) out.push(T('bubble.skipped', { when: fmt.relative(newSkip().time) }));
    return out;
  }
  const last = lastRun();
  const place = pg === 'setup' ? bubblePlace() : '';
  if (place) out.push(place);
  const taken = minuteTaken();
  if (taken) out.push(T('minute.ran_' + taken.mode, { time: fmt.time(taken.started) }));
  if (state.queued) out.push(T('minute.queued', { time: fmt.time(state.queued.at) }));     // 1.60.1: it starts at the next minute
  if (state.live_wait) out.push(T('live_wait.now'));       // a backup waits for a live fetch of Jack Streamer (at most an hour)
  if (!last) { if (!place) out.push(T('bubble.no_runs')); }        // no place, no backup: the place says it, once
  else {
    const k = last.kopia || [];
    const ok = k.filter((x) => x.ok).length;
    const when = fmt.relative(last.finished || last.started);
    // «… saved offsite» only while the copies are safe: held or taking nothing, it says so instead (the truth review T02, T10)
    const unsafe = !!state.kopia_held || !!kopiaStuck();
    if (last.result === 'ok') out.push(k.length && !unsafe ? T('bubble.last_ok_kopia', { when, ok, total: k.length }) : T('bubble.last_ok', { when }));
    else if (arrayStopped(last)) out.push(T('bubble.last_array_stop', { when }));
    // only parts that weren't there (engine 2.87): the callouts below say it all, the log has nothing to add
    else if (last.result === 'errors' && last.errors > 0 && last.errors === partsMissed(last, true).length + partsMissed(last, false).length) out.push(T('bubble.last_parts', { when }));
    else out.push(T('bubble.last_' + last.result, { when, errors: last.errors, warnings: last.warnings, n: last.result === 'errors' ? last.errors : last.warnings }));
    if (partsMissed(last, false).length) out.push(T('bubble.part_solved', { parts: partsMissed(last, false).join(', ') }));
    const gap = unheldMissed(last);
    if (gap && !unheldOpen().length) out.push(T('bubble.part_solved', { parts: gap }));
    const lines = warnLines(last, true);
    out.push(...lines);
    // unencrypted USB disks: two short sentences at most, what costs data first - every message stands whole in the callout below (notices)
    const said = filesSaid(last);
    out.push(...said.slice(0, FILES_IN_BUBBLE).map((m) => m.short));
    if (said.length > FILES_IN_BUBBLE) out.push(T(pg === '' ? 'bubble.files_more' : 'bubble.files_more_page', { n: said.length - FILES_IN_BUBBLE }));
    // a warning without a code of its own (an older engine, a plain warn line): which one, its log says - never left unnamed (B12)
    // (Nextcloud's open folder and what no snapshot can hold have their own callouts)
    if (last.result === 'warnings' && !lines.length && !filesItems(last).length && !gap && !(last.warning_items || []).some((w) => w && ['nc_datadir_readable', 'partner_left'].includes(w.code))) out.push(T('bubble.warn_in_log'));
    // 2.0.4: «I know, thanks» took the callout away - then nothing else says why the last backup ended with a warning. Only when it was the run's
    // one reason: what a partner lacks stands in every run, also in one that had its warning for something else
    else if (last.result === 'warnings' && !leftNew() && 'partner_left' in state && onlyLeft(last) && leftLines(last).length) out.push(T('bubble.left_known', { what: leftLines(last).join(' · ') }));
    if (asleepUnits(last)) out.push(T('bubble.asleep_left', { n: asleepUnits(last), pools: (last.asleep.pools || []).join(', ') }));
    if (state.kopia_held) out.push(T('bubble.kopia_held'));
    else if (kopiaStuck()) out.push(T('bubble.kopia_stuck', { when: fmt.date(kopiaStuck().since) }));
    const age = Date.now() / 1000 - (last.finished || last.started);
    if (age > 36 * 3600) out.push(T('bubble.old', { days: Math.floor(age / 86400) }));
  }
  if (newSkip()) out.push(T('bubble.skipped', { when: fmt.relative(newSkip().time) }));
  if (waitingCount()) out.push(T(waitingUnsure() ? 'bubble.waiting_unsure' : 'bubble.waiting', { n: waitingCount() }));
  if (state.schedule && state.schedule.script && !state.schedule.enabled) out.push(T('bubble.no_schedule'));
  const drift = driftItems().filter((d) => d.level !== 'info').length;
  if (drift) out.push(T('bubble.drift', { n: drift }));
  return out;
}

// ------------------------------------------------------------------ rendering
// his two pages as tabs in the head (CLAUDE.md «Tiles», two tabs = two pages): the overview (#/backup, always) and the
// setup (#/backup/setup) — no crumb, no «← Back», no head button «Set up…» (the callouts' buttons that lead there stay)
const PAGES = () => [{ id: '', text: Office.t('common.page_overview') }, { id: 'setup', text: T('setup.page') }];

/** The desk's own actions, in the head on both pages: a tour and «Start a run…» — while a run goes on, stopping it */
function deskActions() {
  const actions = [];
  if (state && state.found) {
    if (live()) {
      actions.push(button(T(stopKey('abort')), 'danger plain', abortRun));      // grey once asked (the card says what it waits for)
    } else {
      actions.push(button(T('check'), 'plain', () => startRun('check')));
      actions.push(button(T('start'), '', chooseRun));
      if (state.queued) {                  // 1.60.1: a backup waiting for the next minute - it can be called off
        actions.push(button(T('minute.cancel'), 'plain', async () => {
          const j = await Office.api.post(`${ID}.start_cancel`, {});
          if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return; }
          if (j.state) state = j.state;
          render();
        }));
      }
    }
    const blocked = () => !canAct() || !!(state.setup && state.setup.running) || (restoring() && !live()) || (live() && !!state.abort_asked);
    actions.forEach((b) => { b.disabled = blocked(); });
    if (!live()) minuteGuard(actions, blocked, minuteFree);     // one run a minute: grey until the minute changes
    else clearInterval(minuteTimer);
  }
  return actions;
}

/** The desk head of either page: the bubble, the desk's actions, the two tabs */
function deskHeadOf(current) {
  return Office.deskHead(Office.desks.get(ID), { bubble: Office.withGreeting(ID, bubbleText(current).join(' ')), actions: deskActions(),
    pages: { list: PAGES(), current } }).head;
}

function render() {
  const root = view;
  root.innerHTML = '';
  root.appendChild(deskHeadOf(''));
  root.appendChild(Office.pageHelp(ID, [
    [T('help.run'), T('help.run_text')],
    [T('help.results'), T('help.results_text')],
    [T('help.tiles'), T('help.tiles_text')],
    [T('help.protection'), T('help.protection_text')],
    ...['offsite', 'usb', 'local', 'none'].map((l) => [Office.backupChip(l), Office.t('protect.' + l + '_text')]),
    [T('help.rules'), T('help.rules_text')],
    [T('help.vms'), T('help.vms_text')],
    [T('help.subvol'), T('help.subvol_text')],
    [T('help.packages'), T('help.packages_text')],
    [T('help.items'), T('help.items_text')],
    [T('help.waiting'), T('help.waiting_text')],
    [T('help.buttons'), T('help.buttons_text')],
    [T('setup_open'), T('help.setup')],
    [T('history'), T('help.history')],
    [T('drift'), T('help.drift')],
    [T('restore'), T('help.restore')],
  ]));

  if (!state) { root.appendChild(el('p', 'empty', Office.t('common.loading'))); return; }
  if (!state.found) { root.appendChild(missing()); return; }

  // hints over the row: they stay at every click
  notices().forEach((n) => root.appendChild(n));
  const s = switcher();
  // a run going on: its card in the row's place, and the whole page under it (nothing to pick without the row)
  // a run going on (1.60.1): its card above the tiles, whatever tile is open - the tiles stay
  if (live()) root.appendChild(runningCard());
  Office.place('overview', s.grid);
  root.appendChild(s.el);
  s.render();
  // the footer, quiet and plain, under every section: no backup is a guarantee, the data stays the user's responsibility
  root.appendChild(el('p', 'bk-disclaimer', T('disclaimer')));
}

function missing() {
  const box = el('div', 'box');
  const p = el('div', 'empty');
  p.appendChild(el('strong', '', T('missing.title')));
  p.append(T('missing.text', { dir: state.dir }));
  box.appendChild(p);
  return box;
}

/**
 * What is new and waits for the user's decision — only local and kept running so far (engine 2.21, agent
 * backupWaiting()): new folders in shares that go to Kopia, new apps, new VMs. Decided in the setup. Only what nobody said
 * anything about yet: what was left open on purpose («Decide later», the agent's `open`) has a quiet line (K23, leftOpen())
 */
function waiting() {
  const w = (state && state.waiting) || { folders: [], apps: [], vms: [] };
  const o = w.open;
  if (!o) return w;                                 // an agent before 2.1.1: it can't tell
  const said = new Set([...(o.folders || []), ...(o.with || [])]);
  return { ...w, folders: (w.folders || []).filter((f) => !said.has(`${f.share}/${f.folder}`)), apps: (w.apps || []).filter((a) => !(o.apps || []).includes(a)), vms: (w.vms || []).filter((v) => !(o.vms || []).includes(v)) };
}
/** What the user left open on purpose, by name (a folder of an app or VM left open waits with that one) */
function leftOpen() {
  const o = (state && state.waiting && state.waiting.open) || {};
  return [...(o.shares || []).map((name) => T('setup.new_share', { name })), ...(o.apps || []).map((name) => T('setup.new_app', { name })), ...(o.vms || []).map((name) => T('setup.new_vm', { name })), ...(o.folders || [])];
}
const waitingCount = () => { const w = waiting(); return (w.folders || []).length + (w.apps || []).length + (w.vms || []).length; };
function waitingText() {
  const w = waiting();
  const short = (list) => (list.length > 4 ? [...list.slice(0, 4), '…'] : list).join(', ');
  const parts = [];
  if ((w.folders || []).length) {
    parts.push(T('waiting.folders', { n: w.folders.length, list: short(w.folders.map((f) => `${f.share}/${f.folder}${f.bytes ? ' (' + fmt.size(f.bytes) + ')' : ''}`)) }));
  }
  if ((w.apps || []).length) parts.push(T('waiting.apps', { n: w.apps.length, list: short(w.apps) }));
  if ((w.vms || []).length) parts.push(T('waiting.vms', { n: w.vms.length, list: short(w.vms) }));
  // Docker not running: new apps couldn't be looked for - said, never «none» (the agent's waiting.docker)
  if (w.docker === 'off' || w.docker === 'silent') parts.push(T('waiting.apps_unknown'));
  return T(waitingUnsure() ? 'waiting.callout_unsure' : 'waiting.callout', { n: waitingCount() }) + ' ' + parts.join(' · ');
}
/** A VM not set up yet: what its row and tip can truly say - in its share's snapshot, nothing holds it, or not known yet */
function vmUnset(v) {
  if (!v.share_mode) return 'unknown';         // no plan has seen where its disks lie yet
  return vmLevel(v, !!(state.settings && state.settings.kopia_enabled)) === 'none' ? 'none' : 'local';
}
const vmUnsetHint = (v) => T({ unknown: 'vm.not_set_up_unknown', none: 'vm.not_set_up_none', local: 'vm.not_set_up_hint' }[vmUnset(v)]);
/** A new VM waiting whose disks no local snapshot is known to hold: «only in the local snapshots so far» isn't true for it (T22) */
const waitingUnsure = () => (waiting().vms || []).some((n) => { const v = (state.vms || []).find((x) => x.name === n); return !v || vmUnset(v) !== 'local'; });

/** Engine 2.49: its folder or settings.ini isn't root's alone - it refuses to work, the agent starts nothing (the command shown) */
function untrustedCallout() {
  const t = state && state.engine_trust;
  if (!t || t.code !== 'engine_untrusted' || typeof t.path !== 'string') return null;
  const p = el('p', 'callout warn', T('notice.untrusted', { path: t.path }) + ' ');
  p.appendChild(el('code', '', String(t.cmd || '')));
  return p;
}

function notices() {
  const out = [];
  const callout = (text, warn, ...more) => {
    const c = el('p', 'callout' + (warn ? ' warn' : ''), text);
    more.filter(Boolean).forEach((m) => c.append(' ', m));
    out.push(c);
  };
  if (state.asleep) callout(T('notice.asleep'), false);
  if (!state.compatible) callout(T('notice.too_old', { version: state.version || '?' }), true);
  if (state.setup && state.setup.running) {
    callout(T('notice.setup_running'), false, button(T('setup_open'), 'small plain', () => Office.go(`#/${ID}/setup`)));
  }
  if (restoring()) {
    const drill = state.holder.mode === 'drill';          // Mr. Restori's drill: practising on copies, not bringing anything back
    const go = Office.desks.has('restore') ? button(T('notice.restoring_go'), 'small plain', () => Office.go(drill ? '#/restore/drill' : '#/restore')) : null;
    callout(drill ? T('notice.drilling') : T('notice.restoring', { what: state.holder.what || '–' }), false, go);
  }
  const untrusted = untrustedCallout();
  if (untrusted) out.push(untrusted);
  // a new server with the old one's packages: bring back first, then set up (the protection table, which says it too, is empty here)
  const lie = packages();
  const bringFirst = !state.settings_found && !!lie && lie.from === 'packages';
  if (bringFirst) callout(T('pk.found_new', { path: lie.base }), true, Office.desks.has('restore') ? button(T('notice.restoring_go'), 'small', () => Office.go('#/restore')) : null);
  if (!state.settings_found) callout(T('notice.no_settings'), !bringFirst, button(T('setup_open'), bringFirst ? 'small plain' : 'small', () => Office.go(`#/${ID}/setup`)));
  // never set up and no packages here: another server's may still be offsite
  if (!state.settings_found && !bringFirst && (state.packages || {}).from === 'settings' && Office.desks.has('restore')) {
    callout(T('notice.other_server'), false, button(T('notice.restoring_go'), 'small plain', () => Office.go('#/restore/move')));
  }
  // engine 2.56: the repository suddenly empty - the Kopia step held until the snapshots are back or the user says it is new
  const held = state.kopia_held;
  if (held && typeof held.repo === 'string') {
    const more = el('span', 'bk-held-acts');
    const adv = Office.desks.get('advisor');
    if (adv && adv.hired) {
      more.appendChild(button(T('held.guide'), 'small plain', () => { Office.go('#/advisor'); Office.reveal('lock.8', { name: T('held.guide'), part: 'ext.kopia' }); }));
    }
    const ok = button(T('held.accept'), 'small plain', heldAccept);
    ok.disabled = !canAct() || live() || restoring();
    more.appendChild(ok);
    callout(T('held.callout', { when: fmt.date(held.when), before: String(held.before), now: String(held.now), since: fmt.date(held.time) }), true, more);
  }
  // engine 2.87: a part of a source isn't there (a locked dataset, a missing pool or disk) - it is held until the part is
  // back; gone for good: one click, after a dialog that says what happens then
  partsHeld().forEach((h) => {
    let ok = null;
    if (h.accept) {
      ok = button(T('parts.accept'), 'small plain', () => partAccept(h.key));
      ok.disabled = !canAct() || live() || restoring();
    }
    callout([partText(h), partLast(h)].filter(Boolean).join(' '), true, ok);
  });
  // engine 2.86.3: a folder that should be in the backup and that no snapshot can hold, as the last look found it
  // (not one he was told is intended: that only stands in its share's details)
  const unheld = unheldOpen();
  if (unheld.length) {
    const ok = unheld.some((u) => u.key) ? button(T('parts.accept'), 'small plain', () => unheldAccept(unheld.map((u) => u.key))) : null;
    if (ok) ok.disabled = !canAct() || live() || restoring();
    callout([T('warn_code.not_held_subvol', { list: unheldNames(unheld) }), unheldLater(unheld)].filter(Boolean).join(' '), true, ok);
  }
  // engine 2.68: the offsite storage takes nothing (Kopia's server log, or a run's upload ended by its stall watchdog) -
  // what to look at, and «Restart Kopia…» after a confirmation (never by himself)
  const stuck = kopiaStuck();
  if (stuck) {
    const b = button(T('writes.restart'), 'small plain', kopiaRestart);
    b.disabled = !canAct() || live() || restoring();
    callout(T('writes.callout', { since: fmt.date(stuck.since), storage: stuck.storage || '–' }), true, b);
  }
  // engine 2.99.9: the uploads go through, but Kopia's server itself hangs - in the words of its notification
  if (state.kopia_writes && state.kopia_writes.silent > 0) {
    callout(T('notify.kopia_server_silent', { since: fmt.date(state.kopia_writes.silent), name: (state.settings && state.settings.kopia_container) || 'kopia' }), true);
  }
  // engine 2.62 (nc_datadir_readable): Nextcloud's data folder readable by others, still so now (agent backupNcOpen()) -
  // one click closes it after a dialog that shows what changes (2026-10-19: instead of a command to type)
  ncOpen().forEach((o) => {
    const b = button(T('nc_open.close'), 'small', () => ncOpenClose(o.name));
    b.disabled = !canAct();
    callout(T('nc_open.callout', { name: o.name, path: o.path }), true, b);
  });
  // what the last backup said about unencrypted USB disks, each message whole (the bubble has the first two, short)
  const said = live() ? [] : filesSaid(lastRun());
  if (said.length) {
    const c = el('div', 'callout warn bk-files-said');
    const ul = el('ul');
    said.forEach((m) => ul.appendChild(el('li', '', m.text)));
    c.append(el('strong', '', T('notice.files', { when: fmt.date(lastRun().started, true) })), ul);
    out.push(c);
  }
  const sc = state.schedule || {};
  if (sc.script && !sc.enabled) {     // no settings yet: "no settings" says it all
    const b = button(T('schedule.open'), 'small', scheduleDialog);
    b.disabled = !Office.agent.running;  // the messenger away: nobody would take the request
    callout(T('notice.schedule_off'), true, b);
  }
  // 2.0.1: a repository that can't be reached is no error in the settings - nothing to take over, nothing to set up anew
  const errors = driftItems().filter((d) => d.level === 'error').length;
  if (driftAway() || kopiaAway()) callout(kopiaAway() ? T('notice.offsite_away', { when: fmt.date(kopiaAway()) }) : T('notice.offsite_away_now'), true);
  if (errors) callout(T('notice.drift_errors', { n: errors }), true);
  const last = lastRun();
  if (!live() && last && last.result === 'failed' && last.message === 'interrupted') callout(T('notice.interrupted'), true);
  if (!live() && arrayStopped(last)) {
    const left = state.left || {};
    const list = [...(left.stopped || []), ...(left.vms || []).map((name) => T('left.vm', { name })), ...(left.maintenance || []).map((name) => T('left.maintenance', { name }))];
    const n = (last.kopia_skipped || []).length;
    callout(T('notice.array_stop', { when: fmt.date(last.started, true) }) + (n ? ' ' + T('notice.array_stop_kopia', { n }) : '')
      + (list.length ? ' ' + T('notice.array_stop_left', { list: list.join(', ') }) : ''), false);
  }
  // engine 2.28: a share left out asleep night after night is backed up nowhere - the engine warned once, the page says it while it lasts
  if (last && last.asleep && (last.asleep.long || []).length) {
    const long = last.asleep.long;
    callout(T('asleep.long', { n: long.length, shares: long.join(', '), nights: Math.max(...long.map((x) => last.asleep.nights[x] || 0)) }), true,
      button(T('setup_open'), 'small', () => Office.go(`#/${ID}/setup`)));
  }
  const skip = newSkip();
  if (skip) callout(skipText(skip) + ' ' + T('skipped.next'), true);
  // 2.0.1: units go to a partner, the backup place stays here and nobody said it should - with the way to its switch
  const home = state.place_home && Array.isArray(state.place_home.partners) ? state.place_home : null;
  if (home) {
    const go = button(T('notice.place_home_go'), 'small', () => { setup.focus = 'place'; Office.go(`#/${ID}/setup`); });
    // it can't: the reason and the way out - and it can be put to rest, for these partners
    const known = home.why ? button(T('notice.place_known'), 'small plain', async () => {
      known.disabled = true;
      const j = await Office.api.post(`${ID}.setup_decline`, { key: PLACE_KNOWN, value: home.ids });
      if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); known.disabled = false; return; }
      state.place_home = null;
      render();
    }) : null;
    callout(T(home.why ? 'notice.place_cannot' : 'notice.place_home', { partners: home.partners.join(', '), why: home.why ? T('partner.why_short.' + home.why) : '' }), true, go, known);
  }
  // 2.0.2 (RT1): a partner's copy is without a folder somebody may count on - until «I know, thanks»; a new one speaks up again
  const lp = state.partner_left && Array.isArray(state.partner_left.partners) ? state.partner_left : null;
  (lp ? lp.partners : []).forEach((g) => {
    const own = (g.owned || []).map((u) => unitLabel(u));
    const go = own.length ? button(T('setup_open'), 'small', () => Office.go(`#/${ID}/setup`)) : null;
    const known = button(T('notice.place_known'), 'small plain', async () => {
      known.disabled = true;
      const j = await Office.api.post(`${ID}.setup_decline`, { key: LEFT_KNOWN, value: [...new Set([...(state.partner_left || lp).known, ...g.keys])].slice(-200) });
      if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); known.disabled = false; return; }
      const cur = state.partner_left || lp;
      const rest = cur.partners.filter((x) => x.id !== g.id);
      state.partner_left = rest.length ? { known: [...cur.known, ...g.keys], partners: rest } : null;
      render();
    });
    known.disabled = !canAct();
    callout([T('notice.partner_left', { n: g.list.length, partner: g.name, list: namesSome(g.list) }), own.length ? T('notice.partner_left_owned', { n: own.length, list: namesSome(own) }) : ''].filter(Boolean).join(' '), false, go, known);       // amber: a known limit, nothing broke
  });
  // 2.1.2: Kopia's own keys go to a partner, readable there - and, once they no longer do, what is left to do. Each once, until «I know, thanks»
  const kk = state.kopia_keys;
  const keysSaid = (keys, done, text, go) => {
    const known = button(T(done), 'small plain', async () => {
      known.disabled = true;
      const all = [...new Set([...((state.kopia_keys || kk).known || []), ...keys])].slice(-200);
      const j = await Office.api.post(`${ID}.setup_decline`, { key: KEYS_KNOWN, value: all });
      if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); known.disabled = false; return; }
      if (state.kopia_keys) state.kopia_keys = { ...state.kopia_keys, known: all };
      render();
    });
    known.disabled = !canAct();
    callout(text, false, go, known);
  };
  if (kk && Array.isArray(kk.folders)) {
    const said = kk.known || [];
    const fresh = (id, w) => keysKnown(id, w).some((x) => !said.includes(x));
    const lines = keysLines(keysGo(null, fresh));
    const ways = [...(kk.partners || []).flatMap((p) => (p.ways || []).map((w) => [p.id, w])),
      ...(kk.usb ? kk.usb.ids.flatMap((id) => [...kk.usb.folders.map((f) => [id, { what: 'folder', path: f.path }]), ...(kk.usb.env ? [[id, { what: 'env' }]] : [])]) : [])];
    if (lines.length) keysSaid(ways.flatMap(([id, w]) => keysKnown(id, w)), 'notice.place_known', lines.join(' '), kk.container ? button(T('setup_open'), 'small', () => { setup.focus = `ct:${kk.container}`; Office.go(`#/${ID}/setup`); }) : null);
    // they go there no more: «let the old copies be deleted» only once one without them has arrived, before that «first a backup»
    (kk.past || []).forEach((p) => {
      const keys = p.ids.map((id) => `${id}|${p.ready ? 'past' : 'wait'}|${p.ended}`);
      if (keys.some((x) => !said.includes(x))) keysSaid(keys, p.ready ? 'keys.done' : 'notice.place_known', T(p.ready ? 'keys.past' : 'keys.wait', { name: p.name, shares: p.shares.join(', ') }), null);
    });
  }
  if (waitingCount() && state.settings_found) {
    const go = button(T('waiting.decide'), 'small', () => { setup.focus = 'waiting'; Office.go(`#/${ID}/setup`); });
    go.disabled = !canAct() || live() || restoring();
    callout(waitingText(), false, go);
  }
  const open = state.settings_found ? leftOpen() : [];
  if (open.length) {                                // said once by the user: number and way there, no box that asks
    const go = button(T('waiting.decide'), 'small plain', () => { setup.focus = 'waiting'; Office.go(`#/${ID}/setup`); });
    go.disabled = !canAct() || live() || restoring();
    const p = el('p', 'role bk-left-open', T('waiting.left_open', { n: open.length, list: open.length > 4 ? open.slice(0, 4).join(', ') + ' …' : open.join(', ') }));
    p.append(' ', go);
    out.push(p);
  }
  if (!live() && (state.mounted || []).length && !(state.settings && state.settings.keep_mounts)) {
    const b = button(T('unmount'), 'small plain', unmount);
    b.disabled = !canAct();
    callout(T('notice.mounted', { n: state.mounted.length }), false, b);
  }
  return out;
}

/** Under the steps: the stretch in which apps and VMs are held - before, now, done */
function holdBracket(s, p, shown) {
  const from = shown.findIndex(([n]) => n === 'dumps');
  const to = shown.findIndex(([n]) => n === 'snapshots');
  const held = ((state.paused || {}).stopped || []).length;
  let cls = '';
  let text = T('hold.before');
  if (s.downtime_s) { cls = 'done'; text = T('hold.done', { duration: fmt.duration(s.downtime_s) }); }
  else if (p.step >= from) { cls = 'now'; text = held ? T('hold.now', { n: held }) : T('hold.now_none'); }
  const row = el('div', 'bk-hold');
  row.style.gridTemplateColumns = `repeat(${shown.length}, minmax(0, 1fr))`;
  const span = el('div', 'bk-hold-span ' + cls, text);
  span.style.gridColumn = `${from + 1} / ${to + 2}`;
  row.appendChild(span);
  return row;
}

/** A run is going on: steps, Kopia sources, ready at about … */
/**
 * The current step's highlight slides (1.60.1, a user: it jumped): one element behind the step list, moved over the current
 * step with an ease-in-out of 0.7 s, its width the step's. No move on the first drawing or while the step stays - a
 * redraw at every poll starts from where it stood (bkHlLast); under prefers-reduced-motion it jumps (office.css)
 */
let bkHlLast = { key: null, at: -1, box: null };
function bk_slideMark(wrap, ol, key, at) {
  if (at < 0 || typeof requestAnimationFrame !== 'function') return;
  const hl = el('div', 'bk-steps-hl');
  hl.setAttribute('aria-hidden', 'true');
  wrap.insertBefore(hl, ol);
  const place = (b) => { hl.style.left = b.left + 'px'; hl.style.top = b.top + 'px'; hl.style.width = b.width + 'px'; hl.style.height = b.height + 'px'; };
  requestAnimationFrame(() => {
    const li = ol.children[at];
    if (!li || !li.offsetWidth) return;
    const box = { left: ol.offsetLeft + li.offsetLeft, top: ol.offsetTop + li.offsetTop, width: li.offsetWidth, height: li.offsetHeight };   // li sits in the positioned ol
    const from = bkHlLast.key === key && bkHlLast.at !== at && bkHlLast.box ? bkHlLast.box : null;
    hl.style.transition = 'none';
    place(from || box);
    if (from) {
      void hl.offsetWidth;                // the start position laid out before the move
      hl.style.transition = '';
      place(box);
    }
    bkHlLast = { key, at, box };
  });
}

/** A run gone silent (the agent's word, state.silent): its minutes for the card's sentence, else null. The rule is the agent's alone. */
const silentMinutes = (silent, now) => (silent && Number(silent.since) ? Math.max(1, Math.floor((now - Number(silent.since)) / 60)) : null);

function runningCard() {
  const s = status();
  const p = progress();
  const box = section(T('now'), T('now_sub'), { place: 'now' });
  // the whole card is .running: the wave beside «running», on the current step, the current Kopia source, the abort
  // note (CLAUDE.md: the wave) — until 1.60.1 only a card with a Kopia list got the class, so the step's wave never showed
  const card = el('div', 'card bk-run running');

  const top = el('div', 'card-head');
  top.append(el('span', 'spin'), el('span', 'card-name', s ? T('mode.' + runModeOf(s)) : T('mode.backup')), chip(T('result.running'), 'accent'));
  const since = s ? s.started : state.since;
  if (since) top.appendChild(el('span', 'status quiet', T('since', { time: fmt.time(since), duration: fmt.duration(Date.now() / 1000 - since) })));
  card.appendChild(top);
  const silent = silentMinutes(state.silent, Date.now() / 1000);
  if (silent !== null) card.appendChild(el('p', 'callout warn bk-silent', T('run.silent', { n: silent })));
  // «Abort» was sent: what the engine still waits for before it cleans up (it hears the signal after its current step)
  if (state.abort_asked) {
    const ph = s && s.phase;
    const ft = pendingTargets(s).find((t) => t.result === 'running' && t.mode === 'files');       // plain files onto a USB disk: no Kopia there
    const wait = ph === 'stopping_apps' || ph === 'stopping' ? 'apps' : ph === 'vm_shutdown' ? 'vm' : ph === 'kopia' ? (ft ? 'files' : 'kopia') : 'step';
    const note = el('p', 'callout warn bk-aborting');
    note.append(el('span', 'spin'), ' ', T('aborting_wait.' + wait, { when: fmt.time(state.abort_asked), name: ft ? ft.name || ft.id : '' }));
    card.appendChild(note);
  }

  if (!s) {
    card.appendChild(el('div', 'card-line', T('old_step', { step: state.step || '…' })));
    box.appendChild(card);
    return box;
  }

  const steps = el('ol', 'bk-steps');
  // the partners' step only in a run that sends to partners (engine 2.27)
  const shown = STEPS.map(([name], i) => [name, i]).filter(([name]) => name !== 'partner' || s.partner);
  shown.forEach(([name, i]) => {
    const li = el('li', i < p.step ? 'done' : i === p.step ? 'current' : '', stepWord(s, name));     // the highlight says it runs: no wave here
    // struck through - and why: offsite switched off, or on but nothing goes this time. Not while the run still looks
    // around (step 0 has no plan yet — 2026-10-11 on a test server the step stood struck through at 0 % and Kopia then sent 31)
    if (name === 'kopia' && !runTargets(s).length && (s.skip_kopia || (!p.planned.length && (p.step > 0 || (state.settings && state.settings.kopia_enabled === false))))) {
      li.classList.add('skipped');
      li.dataset.tip = s.skip_kopia ? T('step.kopia_skipped_nokopia') : state.settings && state.settings.kopia_enabled === false ? T('step.kopia_skipped_off') : T('step.kopia_skipped_none');
    }
    if (!li.dataset.tip) li.title = stepWord(s, name);     // a narrow card ends a long name in «…» (desk.css)
    steps.appendChild(li);
  });
  const sw = el('div', 'bk-steps-wrap');
  sw.appendChild(steps);
  card.appendChild(sw);
  bk_slideMark(sw, steps, s.run || String(s.started || ''), shown.findIndex(([, i]) => i === p.step));
  card.appendChild(holdBracket(s, p, shown));

  if (p.percent !== null) {
    // the bar says itself how far and how long still
    const bar = el('div', 'bar bk-bigbar');
    const fill = el('i', 'snaps');
    fill.style.width = p.percent + '%';
    const left = p.eta && !p.overdue ? ' · ' + T('eta_left', { left: fmt.duration(p.eta - Date.now() / 1000) }) : '';
    bar.append(fill, el('span', 'bk-bar-label', `${Math.round(p.percent)} %${left}`));
    card.appendChild(bar);
  }
  const line = el('div', 'card-line');
  if (p.silent) { line.classList.add('bk-silent'); line.append(storageSilentText(p.silent)); }
  else if (p.eta) line.append(T(p.overdue ? 'eta_late' : p.rough ? 'eta_rough' : 'eta_at', { time: fmt.time(p.eta) }));
  else if (p.restEta) line.append(T('eta_partner_unknown', { time: fmt.time(p.restEta) }));
  // the very first backup before its upload: a rough estimate comes once that is measured (2026-10-15)
  else line.append(p.targetFirst ? T('eta_target_first', { name: p.targetFirst.name || p.targetFirst.id })
    : T(p.first ? 'eta_first' : p.firstRun && p.planned.length && p.step < KOPIA_STEP ? 'eta_first_wait' : 'eta_unknown'));
  if (!p.silent && !p.targetFirst && p.targetsFull.length) line.append(' · ', T('eta_without', { names: p.targetsFull.map((t) => t.name || t.id).join(', ') }));
  if (s.downtime_s) line.append(' · ', T('downtime_was', { duration: fmt.duration(s.downtime_s) }));
  if (s.packages && s.packages.written) line.append(' · ', T('pk.run_packed', { apps: nOf('apps', s.packages.apps), vms: nOf('vms', s.packages.vms) }));
  card.appendChild(line);
  if (s.phase === 'vm_shutdown') card.appendChild(el('div', 'card-line', T('vm_shutdown_now')));
  if (s.phase === 'partner' && s.partner && s.partner.current) card.appendChild(el('div', 'card-line', partnerNowText(s)));
  if (p.first) card.appendChild(el('div', 'card-line', firstText(p.first, false)));

  // what is paused right now: stopped containers, Nextcloud in maintenance mode
  const pz = state.paused || {};
  if ((pz.stopped || []).length || (pz.maintenance || []).length) {
    const paused = el('div', 'bk-paused');
    if ((pz.stopped || []).length) {
      const row = el('div', 'bk-paused-row');
      row.append(el('span', 'bk-paused-label', T('paused.stopped', { n: pz.stopped.length })));
      pz.stopped.forEach((n) => row.appendChild(chip(n, 'warn')));
      paused.appendChild(row);
    }
    if ((pz.maintenance || []).length) {
      const row = el('div', 'bk-paused-row');
      row.append(el('span', 'bk-paused-label', T('paused.maintenance')));      // no time: the engine rewrites that file now and then
      pz.maintenance.forEach((n) => row.appendChild(chip(n, 'warn')));
      paused.appendChild(row);
    }
    paused.appendChild(el('div', 'bk-paused-note', T('paused.note')));
    card.appendChild(paused);
  }

  if (p.planned.length) {
    const list = el('div', 'bk-sources');
    const est = state.estimates.sources || {};
    p.planned.forEach((name) => {
      const d = p.done.get(name);
      const current = s.kopia.current === name;
      const r = el('div', 'bk-source' + (d ? (d.ok ? ' ok' : ' failed') : current ? ' current' : ''));
      const icon = d ? (d.ok ? '✓' : '✕') : current ? '' : '·';
      const mark = el('span', 'bk-mark', icon);
      if (current) mark.appendChild(el('span', 'spin'));
      r.append(mark, el('span', 'bk-source-name', srcLabel(name)));
      const first = current && p.first;
      let info = '';
      if (d) info = d.ok ? dur(d.seconds) : T('failed');
      else if (current && p.silent && !p.silent.name) info = T('silent.short', { when: fmt.time(p.silent.since) });
      else if (first) info = dur(Date.now() / 1000 - s.kopia.current_since) + ' · ' + T('src_first');
      else if (current) info = dur(Date.now() / 1000 - s.kopia.current_since) + (est[name] ? ' · ' + T('src_last', { d: dur(est[name]) }) : '');
      else if (est[name]) info = T('src_last', { d: dur(est[name]) });
      const inf = el('span', 'bk-source-info', info);
      if (first) inf.title = T('src_first_hint');
      else if (est[name] && !d) inf.title = T('src_last_hint');
      r.appendChild(inf);
      list.appendChild(r);
    });
    card.appendChild(list);
  }

  // the extra targets of this run (a USB disk, S3): after Kopia's sources, each with what it does now
  const tl = (Array.isArray(s.targets) ? s.targets : []).filter((t) => t && typeof t.id === 'string' && (t.result !== 'skipped' || t.why === 'full'));
  if (tl.length) {
    const list = el('div', 'bk-sources bk-run-targets');
    tl.forEach((t) => {
      const x = targetRunLine(t);
      const r = el('div', 'bk-source' + (x.cls ? ' ' + x.cls : ''));
      const mark = el('span', 'bk-mark', x.mark);
      if (x.cls === 'current') mark.appendChild(el('span', 'spin'));
      r.append(mark, el('span', 'bk-source-name', x.name), el('span', 'bk-source-info', x.info));
      list.appendChild(r);
    });
    card.appendChild(list);
  }

  const foot = el('div', 'card-foot');
  foot.appendChild(el('span', '', T('counts', { errors: nOf('errors', s.errors), warnings: nOf('warnings', s.warnings) })));
  if (s.log) foot.appendChild(button(T('show_log'), 'small plain', () => showLog(s.log, true)));
  card.appendChild(foot);
  box.appendChild(card);
  return box;
}

// ---- the overview's tiles (tiles v2, 2026-10-11 — CLAUDE.md «Tiles»: a tile is a section). The row is the page's table
// of contents, the section switcher holds it: a click shows that tile's section alone under the row, the second click (or
// «◂ All», «Show all») the whole page again in the row's order; nothing active at the start. «Last backup» → the backups,
// «Schedule» → a row section with «Change…», «Offsite» / «Databases» / «Packages» / «VMs» / «Flash» → «Is everything
// protected?» filtered (filter tiles: never stored), «Protection» → the table whole, «Partners» → a row per partner,
// «Changed» → what changed since the setup, «Restore» → where the backups lie. Hints over the row (the callouts) and
// the footer stay at every click; a run going on puts its card in the row's place and shows the whole page.
// overviewTiles() is pure (no DOM: tests/backuptiles.js runs it under node), tileList() hands it to the switcher.
const PROT_ID = 'bk-protection';                  // the section holding the table and its bar: aria-controls, data-filters
const PROT_TILES = ['dumps', 'apps', 'vms', 'flash'];
// every tile in the row's order with its lang key (its place and route #/backup/<id>) and the section it shows
const TILES = [['last', 'stat.last', 'history'], ['schedule', 'stat.schedule', 'schedule'], ['retention', 'tile.retention', 'retention'], ['targets', 'tile.kopia', 'targets'],
  ['dumps', 'tile.dumps', 'prot'], ['apps', 'tile.apps', 'prot'], ['vms', 'tile.vms', 'prot'], ['flash', 'tile.flash', 'prot'],
  ['prot', 'tile.prot', 'prot'], ['partners', 'partner.tile', 'partners'], ['drift', 'tile.drift', 'drift'], ['restore', 'tile.restore', 'restore']];
const TILE_KEY = Object.fromEntries(TILES.map(([id, key]) => [id, key]));
const TILE_SECTION = Object.fromEntries(TILES.map(([id, , s]) => [id, s]));
const tileRoute = (id) => `#/${ID}/${id}`;
let protBar = null;                            // the table's filter bar, built once per visit (mount() drops it)
let histBar = null;                            // the history's
let retBar = null;                             // «Retention at a glance»'s
let protShown = [];                            // the rows drawn now that unfold: {open(), set(open)} — «Unfold all»
let sw = null;                                 // the switcher, made at the first draw (switcher())

/** The filter tile that is on ('' = none): the table shows only its rows — never stored (the switcher keeps no filter) */
const protFilter = () => { const a = sw ? sw.active() : ''; return PROT_TILES.includes(a) ? a : ''; };

/** The row and the sections under it (core.js's section switcher) — one per page life, drawn anew with every state */
function switcher() {
  if (sw) return sw;
  sw = Office.sections({
    id: ID,                      // kept as backup.tile, routes #/backup/<tile>, places tile.<tile>
    grid: 'stats bk-stats',
    default: '',                 // the start: no tile — the whole page (his page is a report, the most important on top)
    tiles: () => tileList(),
    sections: { prot: () => protection() },
  });
  return sw;
}

/**
 * The tiles for the switcher: overviewTiles() as they stand (without a state yet every tile of TILES, so a route or the
 * search can name any of them), each with the section it shows — the table shared by the filter tiles and «Protection»
 */
function tileList() {
  const own = { history: () => historySection(), schedule: () => scheduleSection(), retention: () => retentionSection(), partners: () => partnersSection(),
    drift: () => driftSection(), restore: () => restoreSection(), targets: () => targetsSection() };
  const shows = (id) => (TILE_SECTION[id] === 'prot' ? 'prot' : own[TILE_SECTION[id]]);
  const filters = (id) => (PROT_TILES.includes(id) ? T('tile.' + id) : undefined);      // a filter tile: its name in the note line
  if (!state || !state.found) return TILES.map(([id, key]) => ({ id, key, section: shows(id), filters: filters(id), tile: () => null }));
  return overviewTiles().map((d) => (d.sched ? Office.scheduleTile(ID, { ...d.sched, section: shows(d.key) })
    : { id: d.key, key: TILE_KEY[d.key], section: shows(d.key), filters: filters(d.filters), tile: (a) => tileNode(d, a) }));
}

/** One tile of overviewTiles() as Office.stat — the switcher's attributes (a: the click, aria-pressed, the mark …) spread in;
 *  its place for the search is tile.<id> (the switcher's own, named here too); a label under the lines (`chip`: «Retention») */
function tileNode(d, a) {
  return Office.stat({ label: d.running ? waveLabel(d.label) : d.label, value: d.value, sub: d.chip ? [...d.sub, chip(d.chip, 'accent', d.chipTip)] : d.sub, alert: d.alert, tip: d.tip, cls: d.cls, ...a, place: `tile.${d.key}` });
}
/** A label with the wave left of it (a run going on: the last backup's tile; CLAUDE.md: the wave) */
function waveLabel(text) {
  const w = el('span', 'running');
  w.append(el('span', 'spin'), ' ', text);
  return w;
}

/** How a backup run ended (history[].result) in the schedule tile's words (core.js Office.scheduleLast) */
const SCHED_HOW = { ok: 'ok', warnings: 'partly', errors: 'partly', failed: 'failed', aborted: 'stopped', skipped: 'skipped', running: 'running' };
/**
 * «Schedule» on the office's schedule tile (Office.scheduleTile), its options, pure: the next backup (its cron line in
 * words under it, «due now» once past — B14), the last backup and how it ended (a backup going on: «Running now»), about
 * how long a run takes and when it should be done; off: «Off» and «click to set it»; not set up yet: «not scheduled» —
 * alert while no line runs it. His «Last backup» tile keeps the rest of that run. Its section: scheduleSection()
 */
function scheduleOpts() {
  const sc = state.schedule || {};
  const last = lastRun();
  const s = status();
  const took = typicalDuration();
  const ahead = sc.enabled && sc.next && sc.next >= Date.now() / 1000 - 60;
  return {
    key: 'stat.schedule', schedule: sc, value: sc.script ? '' : T('stat.not_scheduled'),
    last: live() && s && s.mode === 'backup' ? { at: s.started || Date.now() / 1000, how: 'running' }
      : last ? { at: last.finished || last.started, how: SCHED_HOW[last.result] || 'ok' } : null,
    sub: [ahead && took ? T('schedule.duration', { duration: fmt.duration(took), end: fmt.time(sc.next + took) }) : '', sc.enabled ? '' : T('stat.schedule_hint')],
    alert: !sc.enabled,
  };
}

/** «2 hours ago» etc.: durations with seconds when quick (dur), the containers' part of the last backup in one line */
function containersLine(last) {
  const c = state.containers;
  if (c && c.silent) return T('stat.docker_silent');                // switched on but silent: said as such (B15)
  if (c && c.up === false) return Office.t('common.docker_off');      // Docker stopped: said, not left out (1.43)
  const parts = [];
  if (last && last.downtime) parts.push(T('stat.downtime', { duration: dur(last.downtime) }));
  if (c && c.stopped) parts.push(T('stat.ct_stopped', { n: c.stopped }));
  if (c && c.kept) parts.push(T('stat.ct_kept', { n: c.kept }));
  return parts.join(' · ');
}

/** A partner's line on the tile, short (one line each): how the last sending went; the long one goes into the tip */
function partnerShort(p) {
  const l = p.last;
  if (p.current) return T('partner.short_now', { name: p.name });
  if (p.apply) return partnerApplyText(p);
  if (!l) return T('partner.short_never', { name: p.name });
  const parts = [l.sent ? T('partner.short_sent', { name: p.name, when: fmt.relative(l.time) }) : T('partner.tile_none', { name: p.name, when: fmt.relative(l.time) })];
  // full: the reason on the tile itself, with the partner's numbers (2.0.2) - the one thing only somebody there can change
  const full = [...l.failed, ...l.skipped].find((x) => ['refused_quota', 'no_space', 'no_room'].includes(x.why));
  if (l.failed.length) parts.push(T('partner.short_failed', { n: l.failed.length }));
  if (l.skipped.length) parts.push(T('partner.short_skipped', { n: l.skipped.length }));
  // (its pool full: what is free there, never the quota's numbers)
  const space = spaceNow(p);
  const room = !full || !space ? '' : full.why === 'no_space' ? (space.free === null || space.free === undefined ? '' : T('partner.short_free', { size: fmt.size(space.free) }))
    : space.quota ? `${fmt.size(space.used)} / ${fmt.size(space.quota)}` : '';
  if (full) parts.push(partnerWhyShort(full.why) + (room ? ` (${room}, ${fmt.date(space.time)})` : ''));
  if (leftPaths(l).length) parts.push(T('partner.tile_left', { list: namesSome(leftPaths(l)) }));
  return parts.join(' · ');
}
/** … and in full: what went, how much, how fast, what was skipped or failed and why; while a run sends to it, what now */
const partnerLong = (p) => [...partnerParts(p), partnerSpace(p)].filter(Boolean).join(' · ');
function partnerParts(p) {
  const l = p.last;
  const parts = [];
  if (p.apply && !p.current) parts.push(partnerApplyText(p));
  if (p.current) parts.push(T('partner.tile_now', { name: p.name, unit: partnerUnitsLabel(p.current.units || [p.current.unit]), size: fmt.size(p.current.bytes || 0) }));
  else if (!l) { if (!p.apply) parts.push(T('partner.tile_never', { name: p.name, n: p.units.length })); } else {
    parts.push(l.sent ? T('partner.tile_sent', { name: p.name, n: l.sent, size: fmt.size(l.bytes), rate: fmt.bitrate(l.mbit || 0), when: fmt.relative(l.time) })
      : T('partner.tile_none', { name: p.name, when: fmt.relative(l.time) }));
    if (l.skipped.length) parts.push(T('partner.tile_skipped', { n: l.skipped.length, list: namesSome(l.skipped.map((x) => unitLabel(x.unit))), why: [...new Set(l.skipped.map((x) => partnerWhyShort(x.why)))].join(', ') }));
    if (l.failed.length) parts.push(T('partner.tile_failed', { n: l.failed.length, why: [...new Set(l.failed.map((x) => partnerWhyShort(x.why)))].join(', ') }));
    if (leftPaths(l).length) parts.push(T('partner.tile_left', { list: namesSome(leftPaths(l)) }));
  }
  return parts;
}
const partnerTrouble = (p) => !!(p.ended || (p.from || []).length
  || (p.last && !p.current && (p.last.failed.length || p.last.skipped.some((x) => !['array_stopping', 'signal'].includes(x.why)))));
/**
 * 1.60.1: what waits for «Apply» (the agent's partners[].apply): a partner ended at the Team Lead — paired anew as
 * `anew` (its units go there at the next Apply) or not (they go) — or a pair that settings.ini gives nothing yet
 */
function partnerApplyText(p) {
  if (p.ended && (p.choose || []).length && (p.units || []).length) return T('partner.short_choose', { name: p.name, m: p.choose.length, n: p.units.length });
  if (p.ended && p.anew) return T('partner.short_anew', { name: p.name, new: p.anew.name, n: (p.units || []).length });
  if (p.ended) return T('partner.short_ended', { name: p.name });
  if ((p.from || []).length) return T('partner.short_from', { name: p.name, from: p.from.map((f) => f.name).join(', '), n: p.from.reduce((a, f) => a + f.n, 0) });
  return T('partner.short_apply', { name: p.name });
}

/**
 * 2.0.2 (RT1): what the copies of a run that went to a partner are without - datasets inside a share, an app or a VM stay here
 * (the run's own word, partner[].left): «at Tower without Vereinsarchiv/Fotos», a line per partner
 */
const leftPaths = (p) => [...new Set((Array.isArray(p.left) ? p.left : []).map((x) => x.path))];
const leftLines = (r) => ((r && r.partner) || []).filter((p) => leftPaths(p).length).map((p) => T('partner.left_line', { name: p.name, list: namesSome(leftPaths(p)) }));
/** Was that the run's only warning? (one without a code of its own counts too: then there are more warnings than items) */
const onlyLeft = (r) => { const w = r.warning_items || []; return w.length > 0 && w.every((x) => x && x.code === 'partner_left') && (r.warnings || 0) <= w.length; };
/** Is there something among it nobody said «I know, thanks» to? (the overview's callout) */
const leftNew = () => !!(state && state.partner_left && (state.partner_left.partners || []).length);
/** Its newest word on that: its last answer, or - when the last run found it full after that - the numbers of that run */
function spaceNow(p) {
  const run = p.last && ((state && state.history) || []).find((r) => r.run === p.last.run);
  const x = ((run && run.warning_items) || []).map((i) => (/^partner_quota/.test(i.code) ? i.params || {} : {})).find((q) => q.partner === p.name && q.used && q.quota);
  const then = x ? { used: Number(x.used), quota: Number(x.quota), aside: null, free: null, time: run.finished || p.last.time } : null;
  return then && !(p.space && p.space.time > then.time) ? then : p.space || null;
}
/** 2.0.2 (M11): what this server's copies take at a partner, by its last answer, and when that was - '' when it never said */
function partnerSpace(p) {
  const s = spaceNow(p);
  if (!s || typeof s.used !== 'number') return '';
  const when = fmt.date(s.time);
  return [s.quota ? T('partner.space', { name: p.name, used: fmt.size(s.used), quota: fmt.size(s.quota), when }) : T('partner.space_open', { name: p.name, used: fmt.size(s.used), when }),
    s.aside ? T('partner.space_aside', { size: fmt.size(s.aside) }) : ''].filter(Boolean).join(' ');
}

/** A sub line long enough to be clamped on a phone gets the whole text as its tip too */
const tipOf = (subs) => { const t = subs.filter(Boolean).join('\n'); return t.length > 48 ? t : ''; };

/** Mr. Restori's desk, when the office has it (his drill's certificate counts only while he works here) */
const restoriHired = () => { const r = Office.desks && Office.desks.get ? Office.desks.get('restore') : null; return !!(r && r.hired); };

/**
 * The overview's tiles, pure (no DOM): [{key (the tile's id: TILES), label, value, sub: [text], alert, tip, cls,
 * section (the section it shows: history | schedule | prot | partners | drift | restore), filters (a PROT_TILES key: the
 * rows it leaves in «Is everything protected?»; null: the section whole)}], in the row's order. The last backup (how
 * long it took, the containers' part, and a tour or dry run when newer), the schedule, offsite (Kopia), databases,
 * packages, VMs, the flash, the protection in all, the partners (when there are), what changed since the setup (when
 * something did), getting things back.
 */
function overviewTiles() {
  const set = state.settings || {};
  const out = [];
  const add = (d) => out.push({ sub: [], alert: false, filters: null, ...d, section: TILE_SECTION[d.key], tip: d.tip || tipOf(d.sub || []) });
  const last = lastRun();
  const s = status();
  // a tour or a dry run after the last backup: the last backup's third line (an older one is noise beside it)
  const tour = s && s.mode !== 'backup' && s.finished && (!last || s.finished > (last.finished || last.started))
    ? T('stat.tour_line', { what: T('stat.last_' + s.mode), result: T('result.' + s.result), when: fmt.relative(s.finished) }) : '';
  const tourBad = !!tour && s.result !== 'ok';
  if (last) {
    const when = [arrayStopped(last) ? T('stat.last_array_stop', { when: fmt.date(last.started, true) }) : fmt.date(last.started, true)];
    if (last.finished) when.push(dur(last.finished - last.started));
    // engine 2.28: the shares it left out because their pool slept (the user's choice - the result stays ok)
    if (asleepUnits(last)) when.push(T('asleep.left_out', { n: asleepUnits(last) }));
    add({ key: 'last', label: T('stat.last'), running: live(), value: T('result.' + last.result), sub: [when.join(' · '), containersLine(last), ...leftLines(last), tour, missedLine()].filter(Boolean),
      alert: (last.result !== 'ok' && !arrayStopped(last)) || tourBad || !!missedRun() || (leftLines(last).length > 0 && leftNew()) });
  } else {
    add({ key: 'last', label: T('stat.last'), running: live(), value: '–', sub: [T('bubble.no_runs'), tour, missedLine()].filter(Boolean), alert: tourBad || !!missedRun() });
  }
  // the office's schedule tile (Office.scheduleTile): here its options, pure — tileList() hands them to core.js
  const sched = scheduleOpts();
  add({ key: 'schedule', label: T('stat.schedule'), sched, alert: sched.alert });
  // what is kept how long (the agent's retention summary — an older agent's state has none: no tile)
  const rt = state.retention;
  if (rt && rt.local) add({ key: 'retention', label: T('tile.retention'), ...retentionTile(rt) });
  const c = state.containers;
  // the targets (2.0.0, was «Offsite»): «2 / 3 up to date», a line per target, worst first — «main»'s line (Kopia's
  // container, the repository, its policies, the last run's sources) as the tile said it before
  let mainK = null;
  if (set.kopia_enabled) {
    // the newest run that got as far as Kopia (a run that stopped before it says nothing about Kopia)
    // - the run going on counts as soon as its Kopia part is done
    const withKopia = mainRunDone() || (state.history || []).find((r) => (r.kopia || []).length);
    const k = (withKopia && withKopia.kopia) || [];
    const okCount = k.filter((x) => x.ok).length;
    const skipped = ((withKopia && withKopia.kopia_skipped) || []).length;     // an array stop ended that run: they wait for the next one
    const kc = c && c.kopia;
    const repoNo = s && s.kopia && s.kopia.state === 'no';
    const pol = state.drift && Array.isArray(state.drift.policies) ? state.drift.policies : null;
    const bad = pol ? pol.filter((p) => !p.ok).length : 0;
    const sub = [];
    if (c && c.silent) sub.push(T('stat.docker_silent'));         // B15: Kopia's container can't be looked at
    else if (kc) sub.push(c.up === false ? Office.t('common.docker_off')
      : !kc.exists ? T('stat.kopia_missing_ct', { name: kc.name }) : kc.running ? T('stat.kopia_running', { name: kc.name }) : T('stat.kopia_stopped', { name: kc.name }));
    // engine 2.66: the repository unreachable from run to run - since the first run that couldn't reach it (B16)
    const away = state.offsite && state.offsite.unreachable_since ? state.offsite : null;
    if (away) sub.push(T('stat.offsite_unreachable_since', { when: fmt.date(away.unreachable_since) }));
    else if (repoNo) sub.push(T('stat.kopia_repo_problem'));
    if (pol) sub.push(bad ? T('stat.kopia_policies_bad', { n: bad }) : T('stat.kopia_policies_ok'));
    // the repository suddenly empty (engine 2.56), the storage taking nothing (2.68): the copies the count names aren't
    // safe — said first, and the tile alerts (the truth review T02, T10)
    const held = !!state.kopia_held;
    const stuck = kopiaStuck();
    if (stuck) sub.unshift(T('stat.kopia_stuck', { when: fmt.date(stuck.since) }));
    if (held) sub.unshift(T('stat.kopia_held'));
    const open = (withKopia && withKopia.kopia_open) || 0;      // stopped by hand in the middle: not this run's copy
    const trouble = held || !!stuck || open > 0 || (kc && (!kc.exists || !kc.running)) || !!(c && c.silent) || repoNo || !!away || bad > 0 || (k.length && okCount !== k.length);
    if (k.length && okCount !== k.length) sub.splice(held || stuck ? 1 : 0, 0, T('stat.kopia_missing', { n: k.length - okCount }));
    else if (withKopia) sub.splice((held ? 1 : 0) + (stuck ? 1 : 0), 0, T('stat.kopia_when', { when: fmt.relative(withKopia.started) }));
    if (skipped) sub.unshift(T('stat.kopia_skipped', { n: skipped }));
    if (open) sub.unshift(T('stat.kopia_open', { n: open }));
    const slept = ((withKopia && withKopia.kopia_asleep) || []).length;     // engine 2.28: their pool slept - left out by choice
    if (slept) sub.push(T('stat.kopia_asleep', { n: slept }));
    mainK = { what: sub.join(' · '), trouble: !!trouble, sources: k.length ? `${okCount} / ${k.length + skipped}` : '' };
  }
  const tt = targetsTile(mainK);
  if (tt) add(tt);
  // databases: dumped before every snapshot, and the newest dumps
  const dbs = set.dumps || [];
  const pk = packages();
  if (dbs.length || (set.nextcloud || []).length) {
    const latest = (state.dumps || []).find((d) => d.files.length);
    const cur = pk ? pk.apps.filter((a) => !a.stale) : [];
    const pkDumps = cur.flatMap((a) => a.files.filter((f) => f.what === 'dump'));
    // a dump the last run couldn't make: the engine kept the earlier one in the package (its run isn't the package's) - the
    // newest dump's time alone would hide it (the truth review T24)
    const kept = cur.flatMap((a) => a.files.filter((f) => f.what === 'dump' && f.run && a.run && f.run !== a.run));
    const sub = [];
    if (pkDumps.length) sub.push(T('stat.db_last', { when: fmt.relative(Math.max(...pkDumps.map((f) => f.time))), size: fmt.size(pkDumps.reduce((a, f) => a + f.bytes, 0)) }));
    else if (latest) sub.push(T('stat.db_last', { when: fmt.relative(latest.time), size: fmt.size(latest.files.reduce((a, f) => a + f.bytes, 0)) }));
    else if (dbs.length) sub.push(T('never'));
    if (kept.length) sub.push(T('stat.db_old', { n: kept.length, when: fmt.relative(Math.min(...kept.map((f) => f.time || 0).filter(Boolean), Date.now() / 1000)) }));
    if ((set.nextcloud || []).length) sub.push(T('stat.db_nextcloud'));
    add({ key: 'dumps', label: T('stat.dbs'), value: String(dbs.length), sub: [sub.join(' · ')], alert: kept.length > 0, filters: 'dumps' });
  }
  // the packages: per app and VM its small files, written by every run
  if (pk) {
    const cur = [...pk.apps, ...pk.vms].filter((x) => !x.stale);
    const bad = cur.filter((x) => x.result === 'errors').length;
    const warned = cur.filter((x) => x.result === 'warnings').length;       // B12: a warning is said, not only errors
    const stale = pk.apps.length + pk.vms.length - cur.length;
    const sub = [pk.time ? T('stat.pk_when', { when: fmt.relative(pk.time) }) : T('never')];
    if (pkUnset()) sub.unshift(T('stat.pk_unset'));
    if (bad) sub.push(T('stat.pk_errors', { n: bad }));
    if (warned) sub.push(T('stat.pk_warnings', { n: warned }));
    if (stale) sub.push(T('stat.pk_stale', { n: stale }));
    if (pk.old_runs) sub.push(T('stat.pk_old', { n: pk.old_runs }));
    if (pk.asleep) sub.push(T('stat.pk_asleep'));
    add({ key: 'apps', label: T('stat.packages'), value: T('stat.pk_value', { apps: nOf('apps', pk.apps.length - pk.apps.filter((a) => a.stale).length),
      vms: nOf('vms', pk.vms.length - pk.vms.filter((v) => v.stale).length) }), sub: [sub.join(' · ')], alert: bad > 0, filters: 'apps' });
  } else if (state.packages && state.packages.old_runs) {
    add({ key: 'apps', label: T('stat.packages'), value: '–', sub: [T('stat.pk_first')], filters: 'apps' });
  }
  const vms = state.vms || [];
  if (vms.length) {
    const count = {};
    vms.forEach((v) => {
      const k = !v.configured ? 'unset' : v.mode === 'off' && v.own.length ? 'off' : v.prepare;
      count[k] = (count[k] || 0) + 1;
    });
    const sub = ['freeze', 'pause', 'shutdown', 'none', 'off', 'unset'].filter((k) => count[k]).map((k) => T('stat.vm_' + k, { n: count[k] }));
    // set up, but nothing holds it (its share not backed up, no snapshot possible for its disks): said and alerted, never
    // «1 frozen» calm beside a row «not backed up» (the truth review T23)
    const unsafe = firstRunNow() ? 0 : protRows().filter((r) => r.kind === 'vm' && r.x.configured && r.level === 'none' && !(r.x.mode === 'off' && r.x.own.length)).length;
    if (unsafe) sub.push(T('stat.vm_unsafe', { n: unsafe }));
    add({ key: 'vms', label: T('stat.vms'), value: String(vms.length), sub: [sub.join(' · ')], alert: !!count.unset || unsafe > 0, filters: 'vms' });
  }
  const flash = set.flash || 'off';
  const fl = (state.shares || []).find((x) => x.flash);
  const tarRun = (state.dumps || []).find((d) => d.flash);
  let fv; let fsub = ''; let falert = false;
  if (flash === 'snapshot') {
    fv = set.kopia_enabled ? T('stat.flash_offsite') : T('stat.flash_local');
    if (fl && fl.last) { fsub = fl.last.ok ? T('stat.flash_last', { when: fmt.relative(fl.last.time) }) : T('failed'); falert = !fl.last.ok; }
    else if (set.kopia_enabled) fsub = T('never');
    // set offsite, but the copy isn't safe: the repository held, the storage taking nothing, no copy yet (the truth review T02)
    if (set.kopia_enabled && (state.kopia_held || kopiaStuck() || !(fl && fl.last && fl.last.good))) {
      falert = true;
      if (state.kopia_held) fsub = T('stat.kopia_held');
      else if (kopiaStuck()) fsub = [fsub, T('stat.kopia_stuck', { when: fmt.date(kopiaStuck().since) })].filter(Boolean).join(' · ');
    }
  } else if (flash === 'tar') {
    fv = T('stat.flash_tar');
    const t = pk && pk.flash ? pk.flash.time : tarRun ? tarRun.time : null;
    fsub = t ? T('stat.flash_last', { when: fmt.relative(t) }) : T('never');
  } else { fv = T('stat.flash_off'); falert = true; }
  add({ key: 'flash', label: T('stat.flash'), value: fv, sub: fsub ? [fsub] : [], alert: falert, filters: 'flash' });
  // the protection in all: the table whole — how many rows lie offsite, only local, nowhere
  const rows = protRows();
  const lv = (l) => rows.filter((r) => r.level === l).length;
  const off = rows.filter((r) => r.off).length;
  // protected, but less than set (no copy offsite yet, the partner skipped it, no snapshot possible): never «all protected». A gap in
  // a partner's copy isn't less than set: no partner takes a dataset inside - the line below counts it (2.0.2)
  const less = rows.filter(lessThanSet).length;
  if (firstRunNow()) add({ key: 'prot', label: T('tile.prot'), value: T('stat.prot_first'), sub: [] });
  else add({ key: 'prot', label: T('tile.prot'), value: off ? T('stat.prot_off', { n: off }) : less ? T('stat.prot_less', { n: less }) : T('stat.prot_ok'),
    sub: [protSum(rows)], alert: off + less > 0 });
  // the partner offices (engine 2.27): one short line per partner, the whole text in the tip — the section has a row each
  const partners = state.partners || [];
  if (partners.length) {
    add({ key: 'partners', label: T('partner.tile'), value: partners.map((p) => p.name).join(', '), cls: 'bk-ptile',
      sub: partners.map(partnerShort), tip: partners.map(partnerLong).join('\n'), alert: partners.some(partnerTrouble) });
  }
  // what changed on the server since the setup (the engine's drift) — only while something did
  const drift = driftItems();
  if (drift.length) {
    add({ key: 'drift', label: T('tile.drift'), value: T('stat.drift_n', { n: drift.length }),
      sub: state.drift.time ? [T('drift_checked', { when: fmt.relative(state.drift.time) })] : [], alert: drift.some((d) => d.level !== 'info') });
  }
  // getting things back: where the backups lie, Mr. Restori's way — and his drill's certificate while he works here
  const dr = restoriHired() ? state.drill : null;
  add({ key: 'restore', label: T('tile.restore'), value: dr ? T({ failed: 'stat.drill_failed', unproven: 'stat.drill_unproven' }[dr.result] || 'stat.drill_passed') : Office.t('restore.name'),
    sub: [dr ? fmt.date(dr.ended) : T('stat.restore_where')], alert: !!dr && ['failed', 'unproven'].includes(dr.result) });
  // no backup place yet (2026-10-21): the setup starts with it - the tiles of what a backup makes say so first
  // (the packages found without settings keep their tile: they are there, read only)
  if (placeFirstNeeded()) out.forEach((d) => { if (!['partners', 'drift', 'restore'].includes(d.key) && !(d.key === 'apps' && pkUnset())) { d.sub = [T('tile.place_first')]; d.tip = ''; d.alert = d.key === 'last'; } });
  return out;
}

const lessThanSet = (r) => !r.off && ((r.why || []).length > 0 || (r.missed || []).length > 0);
/** The table in all, in words: offsite · (local + partner, only when one is) · only local · not backed up */
function protSum(rows) {
  const lv = (l) => rows.filter((r) => r.level === l).length;
  const partner = rows.filter((r) => r.level === 'local' && (r.partners || []).length).length;
  const sum = partner ? T('protection_sum_partner', { kopia: lv('offsite'), partner, snapshot: lv('local') - partner, off: lv('none') })
    : T('protection_sum', { kopia: lv('offsite'), snapshot: lv('local'), off: lv('none') });
  // 2.0.2: a row at a partner whose copy there is without a folder in it - said beside the count that says «partner»
  const partly = rows.filter((r) => (r.lacks || []).length).length;
  const all = partly ? [sum, T('protection_sum_lacks', { n: partly })].join(' · ') : sum;
  // 2.0.0: rows whose best copy lies on a USB disk target - said beside, never counted as offsite
  return lv('usb') ? [T('protection_sum_usb', { n: lv('usb') }), all].join(' · ') : all;
}
/** No backup place in settings.ini (nothing set up, or set up without one): the setup's first step waits */
const placeFirstNeeded = () => !!(state && state.found && (state.settings_found === false
  || (!!state.settings && 'dumps_share' in state.settings && !state.settings.dumps_share)));

// ---- «Is everything protected?»: the rows as data (pure: tests/backuptiles.js), the filter on them, then the table
/** The words the filter bar meets for a row's partners: the chip's word and the partners' names */
const partnerHay = (level, partners) => (partners.length && level !== 'none' ? [T(level === 'offsite' ? 'setup.level.partner_kopia' : 'setup.level.partner'), ...partners] : []);
// (a row at a USB disk with partners: the chip says «local + partner + USB disk» - Office.backupChip(); its words are the level's)
/**
 * A row's protection as its label (Office.backupChip()): what is really there — «local + partner (+ offsite)» only for
 * partners that received it — and beside it why it is less than set (the truth review P2)
 */
function protChip(r) {
  return Office.backupChip(r.level, { set: r.set || r.level, why: r.why || [], since: r.since || null, partners: r.partners || [], missed: r.missed || [], lacks: r.lacks || [] });
}

// ---- what is really there (the truth review P2): a row's level from the results, never from settings.ini alone
/** The results the page reads itself: the agent's state.truth — new shares (an older agent's state: its drift says them),
 *  what no snapshot can hold (its callouts). The rows' levels come from the agent (rowProt()) */
function truth() {
  const t = (state && state.truth) || {};
  const drift = (state && state.drift && state.drift.items) || [];
  const named = (codes) => drift.filter((d) => codes.includes(d.code) && d.params && typeof d.params.name === 'string').map((d) => d.params.name);
  return {
    fresh: (Array.isArray(t.new) ? t.new : named(['share_new', 'share_renamed'])).filter((n) => !((state && state.shares) || []).some((x) => x.name === n)),
    unheld: Array.isArray(t.unheld) ? t.unheld : [],       // engine 2.86.3: what no snapshot can hold [{share, path, vms, key, accepted, later}]
  };
}
/** Where «main»'s copies lie: usb | local | offsite, null while it can't be told (the agent's backupMainLevel()) */
function mainLevel() {
  const m = state && state.truth && state.truth.main;
  return m && ['usb', 'local', 'offsite'].includes(m.level) ? m.level : null;
}
/** The levels from the weakest up (2.0.0: usb between local and offsite) */
const LEVEL_RANK = { none: 0, local: 1, usb: 2, offsite: 3 };
/**
 * A row's protection as the agent works it out (1.99.8, the audit's F2: backupProtectionRows() — the one place, the same
 * as every desk says it; this page reckoned it a second time before, and the two had drifted apart): {level (what is really
 * there), set, why, since, partners (reached), missed}. key: share:<name> | flash | place | vm:<name> | app:<folder>. An
 * older agent's state carries none: the level as set (`set`, from the settings), nothing said beside it
 */
function rowProt(key, set) {
  const p = state && state.protection && typeof state.protection === 'object' ? state.protection[key] : null;
  if (p && typeof p === 'object' && 'level' in p) {
    return { level: p.level || null, set: p.set || null, why: Array.isArray(p.why) ? p.why : [], since: p.since || null,
      partners: Array.isArray(p.partners) ? p.partners : [], missed: Array.isArray(p.missed) ? p.missed : [],
      ...(Array.isArray(p.lacks) && p.lacks.length ? { lacks: p.lacks } : {}),                                // 2.0.2: there, but without these folders
      ...(Array.isArray(p.partners_data) && p.partners_data.length ? { data: p.partners_data } : {}) };       // 2.0.1: there only with its data
  }
  return { level: set || null, set: set || null, why: [], since: null, partners: [], missed: [] };
}

/** Every row of the table: {kind share|vm|app, id, name, hay (the words the bar meets), off (unprotected), tiles (the
 *  PROT_TILES that count it), level (what is really there) with set, why, since, partners (reached) and missed — the
 *  agent's (rowProt())} in the table's order: shares (offsite, local, off; the flash among them; new shares at the end), VMs, apps */
function protRows() {
  const kopiaOn = !!(state.settings && state.settings.kopia_enabled);
  const order = { kopia: 0, snapshot: 1, off: 2 };
  const rows = [];
  const t = truth();
  const word = (level) => Office.t('protect.' + level);
  [...(state.shares || [])].sort((a, b) => (order[a.mode] - order[b.mode]) || a.name.localeCompare(b.name)).forEach((s) => {
    const lt = rowProt(s.flash ? 'flash' : 'share:' + s.name, shareLevel(s, kopiaOn));
    const tiles = [];
    if (s.mode === 'kopia' && (kopiaOn || copyTargets().length)) tiles.push('kopia');
    if (s.flash) tiles.push('flash');
    rows.push({ kind: 'share', id: s.flash ? '\u0000flash' : s.name, name: s.flash ? T('flash') : s.name, x: s, ...lt, off: lt.level === 'none', tiles,
      hay: [s.flash ? T('flash') : s.name, word(lt.level), s.mode === 'kopia' && !kopiaOn && !copyTargets().length ? T('mode_kopia_off') : '', s.method === 'live' ? T('live') : '',
        ...(s.locations || []), ...partnerHay(lt.level, lt.partners)] });
  });
  // a share new (or renamed) since the setup: not backed up at all until the setup takes it (the truth review T07)
  t.fresh.forEach((name) => {
    const d = ((state.drift && state.drift.items) || []).find((x) => ['share_new', 'share_renamed'].includes(x.code) && x.params && x.params.name === name);
    const loc = d && d.params.locations ? String(d.params.locations).split(/,\s*/).filter(Boolean) : [];
    rows.push({ kind: 'share', id: name, name, level: 'none', set: 'none', why: ['new_share'], since: null, off: true, tiles: [], partners: [], missed: [],
      x: { name, mode: 'off', method: 'auto', retention: null, ignores: [], excluded: [], locations: loc, fs: [], last: null, fresh: true },
      hay: [name, word('none'), T('new_share'), ...loc] });
  });
  // the flash kept as an archive in its package (or not at all) is no share of the engine's — still a row of its own here,
  // so «Flash» always has its line: the archive as protected as the backup place, none at all = not backed up
  if (!rows.some((r) => r.x.flash)) {
    const flash = (state.settings && state.settings.flash) || 'off';
    const set = flash === 'tar' ? placeLevel(kopiaOn) : 'none';
    const lt = rowProt('flash', set);
    const rank = { offsite: 0, usb: 1, local: 2, none: 3 };
    rows.splice(rows.filter((r) => rank[r.level] <= rank[lt.level]).length, 0, { kind: 'share', id: '\u0000flash', name: T('flash'), ...lt, off: lt.level === 'none',
      tiles: ['flash', ...(set === 'offsite' ? ['kopia'] : [])],
      x: { name: 'flash', flash: true, mode: flash, archive: true }, hay: [T('flash'), word(lt.level), flash === 'tar' ? T('stat.flash_tar') : ''] });
  }
  (state.vms || []).forEach((v) => {
    const set = vmLevel(v, kopiaOn);
    const lt = rowProt('vm:' + v.name, set);
    const pools = [...new Set((v.own || []).map((d) => String(d).split('/')[0]))];
    rows.push({ kind: 'vm', id: 'vm:' + v.name, name: v.name, x: v, ...lt, off: !v.configured || lt.level === 'none', tiles: ['vms', ...(set === 'offsite' ? ['kopia'] : [])],
      hay: [v.name, word(lt.level), v.configured && v.mode !== 'off' ? T('vm.prep.' + v.prepare) : '', !v.configured ? T('vm.not_set_up') : '', v.share, ...pools, ...partnerHay(lt.level, lt.partners)] });
  });
  const pk = packages();
  if (pk) {
    const placeSet = placeLevel(kopiaOn);
    pk.apps.forEach((a) => {
      const ai = kopiaOn ? itemOf('app', a.name) : null;
      // its own Kopia source takes its package along; else it is the backup place's share
      const set = ai && placeSet !== 'offsite' ? 'offsite' : placeSet;
      // the agent's: the weakest of its package and the folders it binds — what its folders say on every desk
      const lt = rowProt('app:' + a.folder, set);
      const tiles = ['apps'];
      if (a.files.some((f) => f.what === 'dump')) tiles.push('dumps');
      if (set === 'offsite') tiles.push('kopia');
      rows.push({ kind: 'app', id: 'app:' + a.folder, name: a.name, x: a, ...lt, off: a.result === 'errors' || lt.level === 'none', tiles,
        hay: [a.name, a.folder !== a.name ? a.folder : '', word(lt.level), T('pk.type.' + (a.type || 'container')), pkWord(a), ...partnerHay(lt.level, lt.partners)] });
    });
  }
  return rows;
}
const shareLevel = (s, kopiaOn) => (s.mode === 'kopia' ? (kopiaOn ? 'offsite' : 'local') : s.mode === 'snapshot' ? 'local' : 'none');
/** A package's state in a word, as its chip says it */
const pkWord = (p) => T(p.stale ? 'pk.stale' : p.result === 'errors' ? 'pk.errors' : p.result === 'warnings' ? 'pk.warnings' : 'pk.ok');
/** How many rows each filtering tile counts */
function protTileCounts() {
  const n = {};
  protRows().forEach((r) => r.tiles.forEach((t) => { n[t] = (n[t] || 0) + 1; }));
  return n;
}
/**
 * The table as the filter leaves it (pure): f = {words, only, tile}. A group the tile rules out as a whole isn't drawn; a
 * group drawn with no row fitting keeps its head and one «nothing fits» line. → {groups: {share|vm|app: null | [rows]},
 * n (rows fitting), total (rows in all), off (unprotected rows in all)}
 */
function protView(rows, f) {
  const groups = {};
  let n = 0;
  ['share', 'vm', 'app'].forEach((kind) => {
    const all = rows.filter((r) => r.kind === kind);
    const byTile = f.tile ? all.filter((r) => r.tiles.includes(f.tile)) : all;
    if (!byTile.length) { groups[kind] = null; return; }
    const fit = byTile.filter((r) => (!f.only || r.off) && Office.fits(f.words, r.hay));
    n += fit.length;
    groups[kind] = fit;
  });
  return { groups, n, total: rows.length, off: rows.filter((r) => r.off).length };
}

/** The table's bar: words (names, the protection word, the pool), «only what is not protected», «Unfold all» */
function protFilterBar() {
  if (protBar) return protBar;
  const all = button(T('unfold_all'), 'small plain', () => {
    const open = protShown.some((x) => !x.open());
    Office.keepInPlace(all, () => protShown.forEach((x) => x.set(open)));
    protAllLabel();
  });
  all.classList.add('bk-unfold-all');
  protBar = Office.filterBar({ key: 'backup.protect', label: T('protect.filter_label'), only: { text: T('protect.only_off'), hint: T('protect.only_off_hint') },
    extra: [all], onChange: () => switcher().render() });
  protBar.all = all;
  return protBar;
}
function protAllLabel() {
  if (!protBar) return;
  protBar.all.textContent = protShown.some((x) => !x.open()) ? T('unfold_all') : T('fold_all');
  protBar.all.hidden = !protShown.length;
}

/**
 * The column «Last offsite» of what is no share (2.0.4: the flash, a VM and every app stood there with the time of their
 * package on this server, as if it had left the house): the time of its copy offsite when it has one - its own Kopia source's,
 * else its share's -, any other time said as one here
 */
function lastCell(level, local, item, share) {
  const l = item && item.last ? item.last : ((state.shares || []).find((x) => x.name === share && x.mode === 'kopia') || {}).last;
  const off = level === 'offsite' && l ? (l.ok ? l.time : l.good) : null;          // on a USB disk it hasn't left the house
  const td = el('td', off || !local ? '' : 'role', off ? fmt.relative(off) : local ? T('last_here', { when: fmt.relative(local) }) : '');
  if (off || local) td.title = off ? fmt.date(off) : `${fmt.date(local)} — ${T('last_here_hint')}`;
  return td;
}

/** Is everything protected? Every share with its mode and last offsite copy; a row unfolds to its rules */
const protOpen = new Set();      // unfolded rows (share names), kept across re-renders
function protection() {
  const shares = state.shares || [];
  const kopiaOn = state.settings && state.settings.kopia_enabled;
  // the same words as its tile: the rows as they really are (the truth review T21)
  const box = section(T('protection'), protSum(protRows()), { place: 'protection' });
  box.id = PROT_ID;
  protShown = [];
  if (!shares.length) { box.appendChild(el('p', 'empty', T('no_shares'))); return box; }
  const gone = goneCallout();
  if (gone) box.appendChild(gone);

  const bar = protFilterBar();
  box.appendChild(bar.el);
  const rows = protRows();
  const f = { ...bar.read(), tile: protFilter() };
  const v = protView(rows, f);

  const wrap = el('div', 'box table-wrap');
  const table = el('table', 'grid bk-protect');
  const thead = el('thead');
  const hr = el('tr');
  ['share', 'mode', 'last_copy', 'took', 'details'].forEach((k) => hr.appendChild(el('th', '', T('col.' + k))));
  thead.appendChild(hr);
  table.appendChild(thead);
  const body = el('tbody');
  const none = () => {
    const tr = el('tr', 'bk-none');
    const td = el('td', 'bk-filter-none', T('filter_none'));
    td.colSpan = 5;
    tr.appendChild(td);
    body.appendChild(tr);
  };
  const head = (cls, text, chipNode, title) => {
    const g = el('tr', 'bk-group' + (cls ? ' ' + cls : ''));
    const gth = el('th', '', text);
    gth.colSpan = 5;
    if (chipNode) gth.append(' ', chipNode);
    if (title) gth.title = title;
    g.appendChild(gth);
    body.appendChild(g);
  };
  /** a row that unfolds to its details, kept open across drawings (protOpen) */
  const unfolding = (tr, name, id, detail) => {
    tr.classList.add('unfolds');
    name.classList.add('link');
    name.title = T('details');
    let dtr = null;
    const set = (open) => {
      if (!open && dtr) { dtr.remove(); dtr = null; protOpen.delete(id); tr.classList.remove('open'); }
      if (open && !dtr) {
        dtr = el('tr', 'bk-detail');
        const td = el('td');
        td.colSpan = 5;
        td.appendChild(detail());
        dtr.appendChild(td);
        tr.after(dtr);
        protOpen.add(id);
        tr.classList.add('open');
      }
    };
    // the whole row unfolds (chips explain themselves on a click, see initTips)
    tr.onclick = (e) => {
      if (e.target.closest('button, a, input, select, [data-own], .chip')) return;
      if (String(window.getSelection && window.getSelection()).length) return;
      Office.keepInPlace(tr, () => set(!dtr));
      protAllLabel();
    };
    protShown.push({ open: () => !!dtr, set });
    if (protOpen.has(id)) set(true);
  };

  if (v.groups.share) {
    if (!v.groups.share.length) none();
    v.groups.share.forEach((r) => {
      const s = r.x;
      if (s.archive) { body.appendChild(flashArchiveRow(r)); return; }
      const tr = Office.place(s.flash ? 'row:flash' : `row:share:${s.name}`, el('tr'));
      const name = el('th', '', r.name);
      tr.appendChild(name);
      const modeCell = el('td');
      // the same labels as everywhere in the office: offsite / only local / not backed up - «+ partner» when it goes to one
      modeCell.appendChild(protChip(r));
      // «Kopia off» only when nothing takes copies: a USB disk target alone takes them (review B2)
      if (s.mode === 'kopia' && !kopiaOn && !copyTargets().length) modeCell.append(' ', chip(T('mode_kopia_off'), 'warn'));
      if (s.method === 'live') modeCell.append(' ', chip(T('live'), 'warn', T('live_hint')));
      const pol = s.mode === 'kopia' && kopiaOn ? policyOf(s) : null;
      if (pol && pol.skipped) modeCell.append(' ', chip(T('policy.skipped_short'), 'danger', T('policy.skipped')));
      else if (pol && !pol.ok) modeCell.append(' ', chip(T('policy.differs_short'), 'warn', T('policy.differs')));
      tr.appendChild(modeCell);
      const lastTd = el('td');
      const took = el('td');
      if (s.mode === 'kopia' && s.last) {
        if (s.last.ok) lastTd.append(fmt.relative(s.last.time));
        else {
          lastTd.appendChild(chip(T('failed'), 'danger'));
          lastTd.append(' ', s.last.good ? T('good_before', { when: fmt.relative(s.last.good) }) : '');
        }
        lastTd.title = fmt.date(s.last.time);
        took.textContent = s.last.seconds ? dur(s.last.seconds) : '';
      } else if (s.mode === 'kopia') {
        lastTd.appendChild(el('span', 'role', T('never')));
      }
      tr.append(lastTd, took);
      const details = [];
      if (s.ignores.length) details.push(T('ignores', { n: s.ignores.length }));
      if (s.excluded.length) details.push(T('excluded', { n: s.excluded.length }));
      if (s.retention) details.push(T('retention_own', { r: s.retention }));
      if (s.locations.length) details.push(s.locations.join(', '));
      tr.appendChild(el('td', '', details.join(' · ')));
      body.appendChild(tr);
      if (s.mode !== 'off') unfolding(tr, name, r.id, () => protectionDetail(s, kopiaOn));
    });
  }

  // the VMs: their disks are in their share's snapshot - here how each one is treated for it
  if (v.groups.vm) {
    head('', T('vm.group'));
    if (!v.groups.vm.length) none();
    v.groups.vm.forEach((r) => {
      const vm = r.x;
      const tr = Office.place(`row:vm:${vm.name}`, el('tr'));
      const name = el('th', '', vm.name);
      tr.appendChild(name);
      const modeCell = el('td');
      modeCell.appendChild(protChip(r));
      if (vm.configured && vm.mode !== 'off') modeCell.append(' ', chip(T('vm.prep.' + vm.prepare), vm.prepare === 'none' ? 'warn' : '', T('vm.prep_text.' + vm.prepare)));
      if (!vm.configured) modeCell.append(' ', chip(T('vm.not_set_up'), 'warn', vmUnsetHint(vm)));
      const vp = vmPackage(vm.name);
      if (vp && (vp.stale || vp.result === 'errors')) modeCell.append(' ', pkChip(vp));
      const vi = kopiaOn ? itemOf('vm', vm.name) : null;
      if (vi) modeCell.append(' ', itemChip(vi));
      tr.appendChild(modeCell);
      const last = vm.last;
      const home = folderOf(((vm.disks || [])[0] || {}).source);
      const when = lastCell(r.level, last && last.snapshot ? last.time : null, vi, home && home.share);
      const took = el('td', '', last && ['frozen', 'paused', 'shutdown'].includes(last.done) ? dur(last.seconds) : '');
      tr.append(when, took);
      tr.appendChild(el('td', '', last ? T('vm.done.' + last.done) : ''));
      body.appendChild(tr);
      unfolding(tr, name, r.id, () => vmDetail(vm));
    });
  }

  // the apps: what their package in the backup place holds (the data itself is in their shares above)
  const pk = packages();
  if (v.groups.app && pk) {
    const placeRow = rowProt('place', placeLevel(kopiaOn));
    head('bk-apps', T('pk.group') + ' ', protChip(placeRow), T('pk.group_hint', { path: pk.base + '/apps' }));
    if (pkUnset()) {
      const tr = el('tr', 'bk-pk-unset');
      const td = el('td', 'role', pk.from === 'packages' ? T('pk.found_new', { path: pk.base }) : T('pk.found_unset', { path: pk.base }));
      td.colSpan = 5;
      tr.appendChild(td);
      body.appendChild(tr);
    }
    // 1.99.8 (F1): what his first backup here found and moved aside whole - Mr. Restori offers it
    if ((pk.found_aside || []).length) {
      const tr = el('tr', 'bk-pk-unset');
      const td = el('td', 'role', T('pk.found_aside', { path: pk.found_aside.join(', ') }));
      td.colSpan = 5;
      tr.appendChild(td);
      body.appendChild(tr);
    }
    if (!v.groups.app.length) none();
    v.groups.app.forEach((r) => {
      const a = r.x;
      const tr = Office.place(`row:app:${a.folder}`, el('tr'));
      const name = el('th', '', a.name);
      tr.appendChild(name);
      const st = el('td');
      st.appendChild(pkChip(a));
      // its own level beside the group's (the backup place's) when it differs: a folder of it holds less (1.99.8, F2)
      if (r.level !== placeRow.level || r.why.join() !== placeRow.why.join()) { const c = protChip(r); if (c) st.append(' ', c); }
      // a partner the group's head (the backup place) doesn't name already: its own unit, or its folder in a share that goes
      const more = r.partners.filter((n) => !placeRow.partners.includes(n));
      const shown = r.level !== placeRow.level || r.why.join() !== placeRow.why.join();
      if (!shown) (r.lacks || []).forEach((l) => st.append(' ', chip(Office.t('protect.why.partner_lacks', { name: l.name, list: namesSome(l.list) }), 'warn', Office.t('protect.why_text.partner_lacks'))));
      if (more.length) st.append(' ', chip(T('prot.at_partner', { partners: more.join(', ') }), 'ok', T('prot.partner_hint', { partners: more.join(', ') })));
      if ((r.data || []).length) st.append(' ', chip(T('prot.data_at_partner', { partners: r.data.join(', ') }), 'warn', T(state.place_why ? 'partner.data_only_hint_cannot' : 'partner.data_only_hint', { partners: r.data.join(', ') })));
      const ga = goneOf('app', a.folder);
      if (ga && ga.moved_to) st.append(' ', chip(T('pk.moved'), 'warn', T('pk.moved_hint', { other: ga.moved_to })));
      else if (ga) st.append(' ', chip(T('pk.gone'), 'warn', T('pk.gone_hint.app', { name: a.name })));
      if (a.files.some((f) => f.what === 'dump' && f.run && f.run !== a.run)) st.append(' ', chip(T('pk.kept'), 'warn', T('pk.kept_hint')));
      if (a.files.some((f) => f.what === 'sqlite' && f.run && f.run !== a.run)) st.append(' ', chip(T('pk.sq_kept'), 'warn', T('pk.sq_kept_hint')));
      const ai = kopiaOn ? itemOf('app', a.name) : null;
      if (ai) st.append(' ', itemChip(ai));
      tr.appendChild(st);
      tr.append(lastCell(r.level, a.time, ai, (state.settings || {}).dumps_share), el('td'));
      const dumps = a.files.filter((f) => f.what === 'dump').length;
      tr.appendChild(el('td', '', [T('pk.type.' + (a.type || 'container')), dumps ? T('pk.dumps', { n: dumps }) : '', fmt.size(a.bytes)].filter(Boolean).join(' · ')));
      body.appendChild(tr);
      unfolding(tr, name, r.id, () => pkDetail(a));
    });
  }
  if (!v.groups.share && !v.groups.vm && !(v.groups.app && pk)) none();      // a filter tile with no row (nothing goes offsite)
  table.appendChild(body);
  wrap.appendChild(table);
  box.appendChild(wrap);
  protAllLabel();
  // the note line names the filter tile that is on (its × and «Show all»: nothing active — the whole page again)
  bar.done(v.n, v.total, { ...switcher().note('prot'), onlyAvail: v.off > 0 });

  const set = state.settings || {};
  const facts = [];
  if (set.zfs_retention) facts.push(T('fact.zfs', { r: set.zfs_retention }));
  if (set.btrfs_days) facts.push(T('fact.btrfs', { n: Number(set.btrfs_days) }));
  if (kopiaOn) {
    const k = set.kopia_keep || {};
    facts.push(T('fact.kopia', { d: k.daily ?? '–', w: k.weekly ?? '–', m: k.monthly ?? '–', y: k.annual ?? '–' }));
  } else facts.push(T('fact.kopia_off'));
  box.appendChild(el('p', 'role', facts.join(' · ')));
  brakeGaps().forEach((g) => box.appendChild(el('p', 'callout warn', g)));       // engine 2.63: the btrfs retention not held, the brake out of snapshots
  return box;
}

/** The flash's row when it is kept as an archive in its package (or not at all): no share of the engine's, no rules */
function flashArchiveRow(r) {
  const tr = Office.place('row:flash', el('tr'));
  tr.appendChild(el('th', '', r.name));
  const modeCell = el('td');
  modeCell.appendChild(protChip(r));
  if (r.x.mode === 'tar') modeCell.append(' ', chip(T('stat.flash_tar')));
  const pk = packages();
  const tarRun = (state.dumps || []).find((d) => d.flash);
  const t = r.x.mode !== 'tar' ? null : pk && pk.flash ? pk.flash.time : tarRun ? tarRun.time : null;
  tr.append(modeCell, lastCell(r.level, t, null, (state.settings || {}).dumps_share), el('td'), el('td', '', r.x.mode === 'tar' && pk ? `${pk.base}/flash` : ''));
  return tr;
}

/** The backup place's own protection: its share's mode (the packages' history lies in its snapshots) */
function placeLevel(kopiaOn) {
  const set = state.settings || {};
  const sh = (state.shares || []).find((x) => x.name === set.dumps_share);
  if (!sh || sh.mode === 'off') return 'none';
  return sh.mode === 'kopia' && kopiaOn ? 'offsite' : 'local';
}

const vmPackage = (name) => { const pk = packages(); return pk ? pk.vms.find((x) => x.name === name) || null : null; };

/** A package whose app or VM is gone (the agent's packages_gone, agent/desks/backup-gone.php) - or null */
const goneOf = (kind, folder) => ((state && state.packages_gone) || []).find((g) => g.kind === kind && g.folder === folder) || null;

/**
 * The packages whose app or VM no longer exists (2026-10-17: Mr. Restori's drill said «image missing» for them on every
 * run): a line each with «Into the storeroom» - Ms. Dustdevil's, put back or emptied there, never deleted at once
 */
function goneCallout() {
  const all = (state && state.packages_gone) || [];
  if (!all.length) return null;
  const box = el('div', 'callout bk-gone');
  const list = (gs, line) => {
    const ul = el('ul', 'shortlist');
    gs.forEach((g) => {
      const li = el('li', '', line(g));
      const b = button(T('pk.gone_aside'), 'small', () => packageAside(g));
      b.title = T('pk.gone_aside_tip');
      b.disabled = !Office.agent.running || !!state.running;
      li.appendChild(b);
      ul.appendChild(li);
    });
    box.appendChild(ul);
  };
  // gone, and (owner 2026-10-17) moved: a stale package whose app another app's current package backs up now - by the
  // same containers or the same own folder, said which
  const gone = all.filter((g) => !g.moved_to);
  const moved = all.filter((g) => g.moved_to && (g.signal === 'containers' || g.signal === 'folders'));
  if (gone.length) {
    box.appendChild(el('p', '', T('pk.gone_intro', { n: gone.length })));
    list(gone, (g) => T('pk.gone_line.' + g.kind, { name: g.name }));
  }
  if (moved.length) {
    box.appendChild(el('p', '', T('pk.moved_intro', { n: moved.length })));
    list(moved, (g) => T('pk.moved_line.' + g.signal, { name: g.name, other: g.moved_to }));
  }
  return box;
}

/** «Into the storeroom»: on a fresh look, the package looked up again; a dialog says where it goes and how it comes back */
async function packageAside(g0) {
  if (!(await Office.freshState(ID))) return;
  const g = goneOf(g0.kind, g0.folder);
  if (!g) { Office.toast(Office.errorText({ key: 'package_aside_gone', params: { name: g0.name } }, ID), true); render(); return; }
  const box = el('div');
  box.appendChild(el('p', '', g.moved_to ? T('pk.moved_text', { name: g.name, other: g.moved_to, signal: T('pk.signal.' + (g.signal === 'folders' ? 'folders' : 'containers')) })
    : T('pk.gone_text.' + g.kind, { name: g.name })));
  box.appendChild(el('p')).appendChild(copyCode(g.path));
  box.appendChild(el('p', 'role', T('pk.gone_back')));
  Office.dialog({
    title: T('pk.gone_title', { name: g.name }),
    body: box,
    buttons: [{ text: Office.t('common.cancel') }, { text: T('pk.gone_aside'), act: async () => {
      const j = await Office.api.post(`${ID}.package_aside`, { kind: g.kind, folder: g.folder });
      if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
      if (j.state) state = j.state;
      Office.toast(T('pk.gone_done', { name: g.name }));
      render();
      return true;
    } }],
  });
}

/** A package's state: written by the last run (ok / with warnings / with errors), or stale (an earlier run's) */
/** What a package's warnings were (engine 2.99.12: its manifest's `why`, codes), in words; '' an older package says none */
const pkWhy = (p) => (p.why || []).filter((c) => Office.has(`${ID}.pk.why.${c}`)).map((c) => T('pk.why.' + c)).join('; ');
function pkChip(p) {
  if (p.stale) return chip(T('pk.stale'), 'warn', T('pk.stale_hint', { when: p.time ? fmt.date(p.time) : '?' }));
  if (p.result === 'errors') return chip(T('pk.errors'), 'danger', T('pk.errors_hint'));
  if (p.result === 'warnings') return chip(T('pk.warnings'), 'warn', pkWhy(p) ? T('pk.warnings_why', { why: pkWhy(p) }) : T('pk.warnings_hint'));
  return chip(T('pk.ok'), 'ok', T('pk.ok_hint'));
}

/** An unfolded package: where it lies, its files (and from which run a kept one is), the images it names */
function pkDetail(p) {
  const box = el('div', 'bk-pdetail');
  const dl = el('dl', 'kv');
  const add = (term, ...content) => {
    const dd = el('dd');
    content.forEach((c) => dd.append(c));
    dl.append(el('dt', '', term), dd);
  };
  add(T('pk.d_where'), copyCode(p.path));
  if (pkWhy(p)) add(T('pk.d_why'), pkWhy(p));
  const files = el('div', 'bk-rules');
  p.files.filter((f) => f.what !== 'error').forEach((f) => {
    files.append(el('code', '', f.path), ' ', el('span', 'role', fmt.size(f.bytes)));
    if (f.run && f.run !== p.run) files.append(' ', chip(T('pk.kept_from', { when: f.time ? fmt.date(f.time) : f.run }), 'warn', T('pk.kept_hint')));
    files.appendChild(el('br'));
  });
  add(T('pk.d_files'), p.files.length ? files : el('span', 'role', T('pk.no_files')));
  if (p.containers && p.containers.length) {
    const imgs = el('div', 'bk-rules');
    p.containers.forEach((c) => imgs.append(el('span', '', c.name + ': '), el('code', '', c.image), el('br')));
    add(T('pk.d_images'), imgs, el('span', 'role', T('pk.d_images_hint')));
  }
  if ((p.sqlite || []).length) add(T('pk.d_sqlite'), T('pk.d_sqlite_text', { n: p.sqlite.filter((q) => q.present).length }));
  if ((p.own_backups || []).length) {
    const ob = el('div', 'bk-rules');
    p.own_backups.forEach((o) => ob.append(el('span', '', T('own.kind.' + o.kind) + ': '), el('code', '', o.path), el('br')));
    add(T('pk.d_own'), ob);
  }
  const it = itemOf('app', p.name);
  if (it && state.settings && state.settings.kopia_enabled) add(T('item.d_source'), copyCode(it.path || '.apps/' + p.name), ' ', el('span', 'role', it.retention ? T('item.keeps_own', { r: it.retention }) : T('item.keeps_all')));
  box.appendChild(dl);
  box.appendChild(el('p', 'role bk-pfoot', T('pk.d_restore')));
  return box;
}
/** A VM's folder left out of its share's Kopia source (kopia_ignore: a VM only local in a share at Kopia) */
function vmLeftOut(v) {
  const f = folderOf(((v.disks || [])[0] || {}).source);
  const sh = f && (state.shares || []).find((x) => x.name === f.share);
  return !!(sh && (sh.ignores || []).includes(`/${f.dir}/`));
}

/** A VM's protection: its share's, unless it is left out or no snapshot can hold its disks */
function vmLevel(v, kopiaOn) {
  if ((v.snap && v.snap !== 'yes') || v.unheld || (v.mode === 'off' && v.own.length) || !v.share_mode || v.share_mode === 'off') return 'none';
  return ((v.share_mode === 'kopia' && !vmLeftOut(v)) || itemOf('vm', v.name)) && kopiaOn ? 'offsite' : 'local';
}

/** An unfolded VM row: how it is treated, what the last run did, where its disks lie, how long snapshots stay */
function vmDetail(v) {
  const set = state.settings || {};
  const box = el('div', 'bk-pdetail');
  const dl = el('dl', 'kv');
  const add = (term, ...content) => {
    const dd = el('dd');
    content.forEach((c) => dd.append(c));
    dl.append(el('dt', '', term), dd);
  };
  if (v.mode === 'off' && v.own.length) add(T('vm.d_snapshot'), T('vm.left_out'));
  else add(T('vm.d_snapshot'), v.configured ? T('vm.prep_text.' + v.prepare) : vmUnsetHint(v));
  if (v.last) add(T('vm.d_last'), T('vm.done_text.' + v.last.done, { s: dur(v.last.seconds) }), ' ', el('span', 'role', v.last.time ? fmt.relative(v.last.time) : ''));
  if (v.disks.length) {
    const ul = el('div', 'bk-rules');
    v.disks.forEach((d) => ul.append(el('code', '', d.source), ' ', el('span', 'role', d.dataset || d.fs || '?'), el('br')));
    add(T('vm.d_disks'), ul);
  }
  if (v.snap && v.snap !== 'yes') add(T('vm.d_problem'), T('setup.vm_cannot.' + v.snap));
  else if (v.unheld) add(T('vm.d_problem'), T('setup.vm_cannot.subvol'));
  else if (v.own.length) {
    const sh = (state.shares || []).find((x) => x.name === v.share);
    add(T('vm.d_keeps'), v.retention ? T('vm.keeps_own', { r: v.retention }) : T('vm.keeps_share', { r: (sh && sh.retention) || set.zfs_retention || '?' }));
  }
  else if (v.disks.length) add(T('vm.d_keeps'), T('vm.keeps_shared'));
  const notes = [];
  if (v.tpm) notes.push(T('vm.note_tpm'));
  if (v.hostdev) notes.push(T('vm.note_gpu', { n: v.hostdev }));
  if (notes.length) add(T('vm.d_notes'), notes.join(' '));
  // its package: XML, UEFI variables, TPM state - written while it was held
  const vi = set.kopia_enabled ? itemOf('vm', v.name) : null;
  if (vi) add(T('item.d_source'), copyCode(vi.path || '.vms/' + v.name), ' ', el('span', 'role', vi.retention ? T('item.keeps_own', { r: vi.retention }) : T('item.keeps_all')));
  const vp = vmPackage(v.name);
  if (vp) add(T('pk.d_package'), pkChip(vp), ' ', copyCode(vp.path), ' ', el('span', 'role', vp.time ? fmt.relative(vp.time) : ''));
  else if (packages()) add(T('pk.d_package'), el('span', 'role', T(v.mode === 'off' && v.own.length ? 'pk.vm_left_out' : 'pk.vm_none')));
  box.appendChild(dl);
  const foot = el('p', 'role bk-pfoot', T('vm.where_to_change') + ' ');
  const b = button(T('pd.change'), 'small', () => { setup.focus = 'vm:' + v.name; Office.go(`#/${ID}/setup`); });
  b.disabled = !(state.found && Office.agent.running);
  foot.appendChild(b);
  box.appendChild(foot);
  return box;
}

/** What the last check found for a share's Kopia policy: undefined = not compared */
function policyOf(s) {
  const list = state.drift && state.drift.policies;
  if (!Array.isArray(list)) return undefined;
  return list.find((p) => (s.flash ? p.kind === 'flash' : p.kind === 'share' && p.share === s.name));
}

const KEEP_FIELDS = ['latest', 'hourly', 'daily', 'weekly', 'monthly', 'annual'];

/** An unfolded row: what Kopia leaves out and keeps, what stays local, and whether Kopia is really set like that */
function protectionDetail(s, kopiaOn) {
  const set = state.settings || {};
  const box = el('div', 'bk-pdetail');
  const dl = el('dl', 'kv');
  const add = (term, ...content) => {
    const dd = el('dd');
    content.forEach((c) => dd.append(c));
    dl.append(el('dt', '', term), dd);
  };
  const rules = (list) => {
    const span = el('span', 'bk-rules');
    list.forEach((r) => span.append(el('code', '', r), ' '));
    return span;
  };

  if (s.mode === 'kopia' && kopiaOn) {
    // left out: the share's own rules, then the ones for all — Kopia reads those only where a source has none of its own
    add(T('pd.skips'), s.ignores.length ? rules(s.ignores) : el('span', 'role', T(s.flash ? 'pd.no_flash_rules' : 'pd.no_own_rules')));
    const inherited = set.kopia_ignore || [];
    if (inherited.length && s.own_rules === false) add(T('pd.inherited'), rules(inherited));
    else if (inherited.length && s.own_rules) add(T('pd.inherited'), el('span', 'role', T('pd.inherited_not')));
    // apps and VMs whose folders go to Kopia as sources of their own (their packages go with the backup place too: engine 2.86.2)
    const ownSrc = (state.items || []).filter((i) => i.folders.some((f) => f.split('/')[0] === s.name));
    if (ownSrc.length) add(T('pd.own_sources'), ownSrc.map((i) => srcLabel(i.kind + ':' + i.name)).join(', '), ' ', el('span', 'role', T('pd.own_sources_hint')));
    // kept: the share's own retention where it has one, the shared one otherwise
    const own = (s.kopia_retention || '').trim().split(/\s+/);
    const keep = set.kopia_keep || {};
    const parts = [];
    KEEP_FIELDS.forEach((f, i) => {
      const v = own[i] && own[i] !== 'inherit' ? own[i] : keep[f];
      if (v && v !== 'inherit' && Number(v) > 0) parts.push(T('keep.' + f, { n: Number(v) }));
    });
    add(T('pd.keeps'), parts.join(' · ') || T('pd.keeps_kopia'), ' ', el('span', 'role', s.kopia_retention ? T('pd.keeps_own') : T('pd.keeps_all')));
    if (set.kopia_compression && set.kopia_compression !== 'inherit') add(T('pd.compression'), set.kopia_compression);
  }

  // local snapshots, by the file systems the share lies on
  const fs = s.fs || [];
  const localParts = [];
  if (s.method !== 'live' && fs.includes('zfs')) {
    const [d, w, m] = (s.retention || set.zfs_retention || '').split(/\s+/).map(Number);
    if (!isNaN(d)) {
      const z = [T('local.zfs_d', { n: d })];
      if (w > 0) z.push(T('local.zfs_w', { n: w }));
      if (m > 0) z.push(T('local.zfs_m', { n: m }));
      localParts.push(T('local.zfs', { list: z.join(', ') }));
    }
  }
  if (s.method !== 'live' && fs.includes('btrfs') && set.btrfs_days) localParts.push(T('local.btrfs', { n: Number(set.btrfs_days) }));
  add(T('pd.local'), localParts.length ? localParts.join(' · ') : el('span', 'role', T('local.none')));
  if (s.excluded.length) add(T('pd.excluded'), rules(s.excluded));
  // every folder in it no snapshot can hold (the warning names five)
  const un = truth().unheld.filter((u) => !s.flash && u.share === s.name);
  if (un.length) {
    const open = un.filter((u) => !u.accepted);
    const meant = un.filter((u) => u.accepted);
    const click = (text, act) => { const b = button(text, 'small plain', act); b.disabled = !canAct() || live() || restoring(); return b; };
    if (open.length) add(T('pd.unheld'), rules(open.map((u) => u.path)), ' ', el('span', 'role', T('pd.unheld_hint')),
      ...(open.some((u) => u.key) ? [' ', click(T('parts.accept'), () => unheldAccept(open.map((u) => u.key)))] : []));
    meant.forEach((u) => add(T('pd.unheld'), rules([u.path]), ' ', el('span', 'role', T('pd.unheld_ok')), ' ', click(T('unheld.undo'), () => unheldUndo(u.key))));
  }

  if (s.mode === 'kopia' && kopiaOn) {
    const pol = policyOf(s);
    const root = Array.isArray(state.drift && state.drift.policies) ? state.drift.policies.find((p) => p.kind === 'root') : undefined;
    const st = el('div', 'bk-polstate');
    if (pol === undefined) st.appendChild(el('span', 'role', T('policy.unknown')));
    else {
      st.appendChild(pol.skipped ? chip(T('policy.skipped_short'), 'danger') : pol.ok ? chip(T('policy.ok_short'), 'ok') : chip(T('policy.differs_short'), 'warn'));
      st.append(' ', pol.skipped ? T('policy.skipped') : pol.ok ? T('policy.ok') : T('policy.differs'));
      if (state.drift.time) st.append(' ', el('span', 'role', T('drift_checked', { when: fmt.relative(state.drift.time) })));
      const diffs = [...pol.differences];
      if (diffs.length) {
        const ul = el('ul', 'bk-diffs');
        diffs.forEach((d) => ul.appendChild(el('li', '', T('diff.' + d.what, d))));
        st.appendChild(ul);
      }
      if (root && !root.ok) {
        st.appendChild(el('p', 'role', T('policy.root_differs')));
        const ul = el('ul', 'bk-diffs');
        root.differences.forEach((d) => ul.appendChild(el('li', '', T('diff.' + d.what, d))));
        st.appendChild(ul);
      }
    }
    add(T('pd.state'), st);
  }
  box.appendChild(dl);

  const foot = el('p', 'role bk-pfoot', T('pd.where_to_change') + ' ');
  const canSetup = state.found && Office.agent.running;
  const b = button(T('pd.change'), 'small', () => {
    if (!s.flash) { setup.open.add(s.name); setup.focus = s.name; }
    Office.go(`#/${ID}/setup`);
  });
  b.disabled = !canSetup;
  foot.appendChild(b);
  box.appendChild(foot);
  return box;
}

/** A backup run skipped because the lock was busy (engine 2.20): no log, no figures - its own chip and why */
function skipRow(k) {
  const row = el('div', 'row nocheck');
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', fmt.date(k.time, true)));
  const meta = el('div', 'row-meta');
  meta.appendChild(chip(T('result.skipped'), RESULT_CHIP.skipped, skipText(k)));
  // engine 2.82: one line for every scheduled start without settings - how many since when
  if (k.count > 1) meta.appendChild(el('span', '', T('skipped.times', { n: k.count, since: fmt.date(k.first || k.time) })));
  meta.appendChild(el('span', 'note', messageText(k.reason)));
  main.appendChild(meta);
  row.appendChild(main);
  row.appendChild(el('div', 'bar thin bk-hbar'));
  const fig = el('div', 'figures');
  fig.append(el('b', '', '–'), el('span', '', ''));
  row.appendChild(fig);
  return row;
}

const HIST_ID = 'bk-history';                 // the history's section (it holds the list and its bar)
/** The runs his history lists (and, between them, the runs that were skipped): newest first, at most 20 — with the
 *  words its bar meets (the date as the row shows it, the result, what the row says beside it). Pure. */
function historyRows() {
  const runs = state.history || [];
  const skips = state.skips || [];
  return [...runs.slice(0, 20).map((r) => ({ t: r.started, r })), ...skips.map((skip) => ({ t: skip.time, skip }))]
    .sort((a, b) => b.t - a.t).slice(0, 20).map((x) => ({ ...x, hay: x.skip
      ? [fmt.date(x.skip.time, true), T('result.skipped'), messageText(x.skip.reason),
        x.skip.count > 1 ? T('skipped.times', { n: x.skip.count, since: fmt.date(x.skip.first || x.skip.time) }) : '']
      : [fmt.date(x.r.started, true), T('result.' + x.r.result), x.r.message && x.r.result !== 'ok' ? messageText(x.r.message, x.r.message_params) : '',
        asleepUnits(x.r) ? T('asleep.left_out', { n: asleepUnits(x.r) }) : '', ...leftLines(x.r)] }));
}
/** The history's bar: words only (no «only …», no tile) — not kept */
function histFilterBar() {
  if (!histBar) {
    histBar = Office.filterBar({ key: 'backup.history', label: T('history_filter_label'), onChange: () => switcher().render() });
  }
  return histBar;
}

function historySection() {
  const runs = state.history || [];
  const box = section(T('history'), T('history_sub'), { place: 'history' });
  box.id = HIST_ID;
  const all = historyRows();
  if (!all.length) { box.appendChild(el('p', 'empty', T('bubble.no_runs'))); return box; }
  const bar = histFilterBar();
  box.appendChild(bar.el);
  const words = bar.read().words;
  const rows = all.filter((x) => Office.fits(words, x.hay));
  const list = el('div', 'box');
  const longest = Math.max(...runs.map((r) => (r.finished || r.started) - r.started), 1);
  if (!rows.length) list.appendChild(el('p', 'bk-filter-none', T('filter_none')));
  rows.forEach(({ r, skip }) => {
    if (skip) { list.appendChild(skipRow(skip)); return; }
    const row = Office.place(`run:${r.started}`, el('div', 'row nocheck unfolds'));
    row.onclick = () => showLog(r.log);           // the whole row opens the run's log
    const main = el('div', 'row-main');
    const name = el('div', 'row-name text link', fmt.date(r.started, true));
    name.title = T('show_log');
    main.appendChild(name);
    const meta = el('div', 'row-meta');
    meta.appendChild(resultChip(r.result));
    const k = r.kopia || [];
    const ks = (r.kopia_skipped || []).length;
    if (k.length || ks) meta.appendChild(el('span', '', T('kopia_count', { ok: k.filter((x) => x.ok).length, total: k.length + ks })));
    if (ks) meta.appendChild(el('span', '', T('kopia_skipped_count', { n: ks })));
    if (asleepUnits(r)) meta.appendChild(el('span', '', T('asleep.left_out', { n: asleepUnits(r) })));
    if (r.downtime) meta.appendChild(el('span', '', T('downtime_short', { duration: fmt.duration(r.downtime) })));
    if (orderText(r.order)) meta.appendChild(el('span', '', orderText(r.order)));
    if (r.packages && (r.packages.apps || r.packages.vms)) meta.appendChild(el('span', '', T('pk.history', { apps: nOf('apps', r.packages.apps), vms: nOf('vms', r.packages.vms) })));
    if (r.errors || r.warnings) meta.appendChild(el('span', '', T('counts', { errors: nOf('errors', r.errors), warnings: nOf('warnings', r.warnings) })));
    if (r.message && r.result !== 'ok') meta.append(el('span', 'note', messageText(r.message, r.message_params)));
    warnLines(r).forEach((w) => meta.append(el('span', 'note', w)));
    // 2.0.2: what stayed here of what went - a label while it is news, a plain word once it is known; not beside the run's own warning
    if (!(r.warning_items || []).some((w) => w && w.code === 'partner_left')) leftLines(r).forEach((x) => meta.append(leftNew() ? chip(x, 'warn', Office.t('protect.why_text.partner_lacks')) : el('span', 'note', x)));
    main.appendChild(meta);
    row.appendChild(main);
    const took = (r.finished || r.started) - r.started;
    const hbar = el('div', 'bar thin bk-hbar');
    const fill = el('i', r.result === 'ok' || r.result === 'warnings' ? 'snaps' : 'data');
    fill.style.width = Math.max(2, Math.round(took / longest * 100)) + '%';
    hbar.appendChild(fill);
    row.appendChild(hbar);
    const fig = el('div', 'figures');
    fig.append(el('b', '', took ? dur(took) : '–'), el('span', '', ''));
    row.appendChild(fig);
    list.appendChild(row);
  });
  box.appendChild(list);
  bar.done(rows.length, all.length);
  return box;
}

/**
 * A drift note's parameters: the engine's params (2.41+, strings), over the value of the codes from before 2.41 (as
 * share and value); derived: where (a new share's places and its size)
 */
function driftParams(d) {
  const v = typeof d.value === 'string' ? d.value : '';
  const own = d.params && typeof d.params === 'object' && !Array.isArray(d.params) ? d.params : {};
  const p = { share: v, value: v };
  Object.keys(own).forEach((k) => { if (typeof own[k] === 'string' || typeof own[k] === 'number') p[k] = String(own[k]); });
  if (p.locations !== undefined) {
    const b = Number(p.bytes);
    p.where = [p.locations, p.bytes && b > 0 ? fmt.size(b) : ''].filter(Boolean).join(', ');
  }
  return p;
}

/**
 * A difference in the office's words: drift_code.<code> with its parameters (2.41+; before: the value) — the engine's
 * English text when the code is unknown here or a placeholder of the sentence has no parameter (an older engine)
 */
function driftText(d) {
  const p = driftParams(d);
  const key = `${ID}.drift_code.${d.code}`;
  if (d.code && Office.has(key)) {
    const raw = Office.strings[key];
    const need = typeof raw === 'string' ? [...raw.matchAll(/\{(\w+)\}/g)].map((m) => m[1]) : [];
    if (need.every((k) => p[k] !== undefined)) return T('drift_code.' + d.code, p);
  }
  if (d.code && Office.has(`${ID}.message.${d.code}`)) return T('message.' + d.code, { detail: p.value });
  return d.text;
}

/**
 * A run's coded warnings in the office's words (engine 2.42, warning_items: a VM paused instead of shut down or frozen,
 * one that couldn't be paused; 2.46 partner_missed: the copy to a partner that did not arrive, its why in
 * partner.why_short) - warn_code.<code>; a code unknown here or a sentence missing a parameter is left out
 * (the count stays in the run's line, the log has the engine's English)
 */
function warnLines(r, now) {
  const items = (r && r.warning_items) || [];
  let moved = false;      // engine 2.87.4: why a source shrank on a new server is said once, the next ones say «… either» (warn_again.*)
  return items.map((w) => {
    const files = filesItem(w);
    const key = `${ID}.warn_code.${files ? files.code : w && w.code}`;
    if (!w || typeof w.code !== 'string' || !Office.has(key)) return '';
    if (files) return now ? '' : filesItemText(files);      // now: the bubble and its callout say them (filesSaid)
    if (w.code === 'btrfs_brake') return brakeLine(r, w, items);
    // now (the bubble): Nextcloud's open data folder is said by its callout with «Close the folder…» while open, and not
    // at all once closed - the run's row keeps it (an agent before 1.66.8 lists no nc_open: said as before)
    if (now && w.code === 'nc_datadir_readable' && state && Array.isArray(state.nc_open)) return '';
    // … a folder no snapshot can hold by its own (engine 2.86.3; an agent before it lists none: said as before)
    if (now && w.code === 'not_held_subvol' && unheldKnown()) return '';
    // … and what a partner's copy is without by its callout, until «I know, thanks» (2.0.2)
    if (now && w.code === 'partner_left' && state && 'partner_left' in state) return '';
    // … and a missing part by its callout with «That's intended…» while it is held, else the bubble says it is settled (engine 2.87)
    if (now && w.code.startsWith('part_') && w.params && w.params.key) return '';
    // … and a disk with another server's mark once its marker was read since and names none (taken over here at Mr. Restori, round 4 N5):
    // the head never advises a take-over after the take-over (its row says the same; an agent before 2.99.6 lists no `other`: said as before)
    if (now && w.code === 'target_other_server' && w.params && extraTargets().some((t) => t.id === w.params.id && t.other === null)) return '';
    const p = {};
    Object.entries(w.params && typeof w.params === 'object' ? w.params : {}).forEach(([k, v]) => { if (typeof v === 'string') p[k] = v; });
    if (p.why !== undefined) p.why = partnerWhyShort(p.why);      // engine 2.46 partner_missed: the reason in the office's words
    const again = (w.code === 'source_shrank_other' || w.code === 'source_empty_other') && moved && Office.has(`${ID}.warn_again.${w.code}`);
    const raw = Office.strings[again ? `${ID}.warn_again.${w.code}` : key];
    const need = typeof raw === 'string' ? [...raw.matchAll(/\{(\w+)\}/g)].map((m) => m[1]) : [];
    if (!need.every((k) => p[k] !== undefined)) return '';
    if (w.code === 'source_shrank_other' || w.code === 'source_empty_other') moved = true;
    // 2.0.2 (M11): a full partner with its own numbers of that run (bytes; an older engine, a door that says none: without)
    if (['partner_quota', 'partner_quota_aside'].includes(w.code) && /^\d+$/.test(p.used || '') && /^\d+$/.test(p.quota || '')) {
      return `${T('warn_code.' + w.code, p)} ${T('partner.quota_then', { used: fmt.size(Number(p.used)), quota: fmt.size(Number(p.quota)), when: fmt.date(r.finished || r.started, true) })}`;
    }
    return T((again ? 'warn_again.' : 'warn_code.') + w.code, p);
  }).filter(Boolean);
}

/**
 * A message about an unencrypted USB disk made ready for its words (the engine's notification does the same: common.sh
 * ub_files_item): units as people call them, sizes, the reason (files_why.<code>), the last complete state's date, the way
 * out of a full disk - and the code of its own words where one code says two things. null: any other message
 */
function filesItem(w) {
  const raw = w && w.params && typeof w.params === 'object' ? w.params : {};
  let code = w && typeof w.code === 'string' ? w.code : '';
  if (!code.startsWith('target_files_') && !(['target_full', 'target_yanked'].includes(code) && raw.mode === 'files')) return null;
  const p = {};
  Object.entries(raw).forEach(([k, v]) => { if (typeof v === 'string') p[k] = v; });
  if (p.n !== undefined) p.n = Number(p.n) || 0;
  const list = (k, most = 3) => {
    const all = (p[k] || '').split(/, (?=(?:Shares|Apps|VMs)\/|Flash)/).filter(Boolean).map(filesUnit);
    return all.slice(0, most).join(', ') + (all.length > most ? ' …' : '');
  };
  if (['target_full', 'target_files_no_room', 'target_files_tight', 'target_files_low'].includes(code)) {
    p.way = p.gone ? T('files_way_gone', { gone: list('gone') }) : p.frozen ? T('files_way_frozen', { frozen: list('frozen') }) : T('files_way');
    // taken over and its retention not said yet: that comes first - and alone, where nothing else on it can go
    if (p.ask === 'yes') p.way = p.gone || p.frozen ? `${T('files_way_ask')} ${p.way}` : T('files_way_ask');
    // (engine 2.99.12) what always stays free, and what a full disk did not get in that run
    if (code !== 'target_files_low' && Number(p.room) > 0) p.way = `${T('files_room_kept', { room: fmt.size(Number(p.room)) })} ${p.way}`;
    if (p.missed) p.way = `${T('files_missed', { missed: list('missed', 8) })} ${p.way}`;
  }
  if (p.unit) p.unit = filesUnit(p.unit);
  const m = /^(\d{4})-(\d\d)-(\d\d)_(\d\d)(\d\d)$/.exec(p.last || '');
  p.last = p.last === undefined ? '' : m ? T('files_last', { date: fmt.date(new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]).getTime() / 1000) }) : T('files_last_none');
  if (code === 'target_full' || code === 'target_yanked') code += '_files';
  else if (code === 'target_files_held' && p.why === 'writer') code += '_writer';
  else if (code === 'target_files_no_room' && !p.need) code += '_unknown';
  else if (code === 'target_files_suspect') {
    // review K6: what the run saw missing is back by now (the disk's row says so): said as the row says it, never «more than half is missing» beside it
    const t = extraTargets().find((x) => x.id === raw.id);
    const u = t && t.files ? filesUnits(t.files).find((x) => x.dir === raw.unit) : null;
    // round 4 (K6 again): the row judges every open loss against the newest state (backupTargetLoss()) - the head says what the row says,
    // never «more than half» above «something is missing» for the same unit
    // round 5 (N7): the newest loss made good again, an older one not: said in the past, never «is missing» now - round 6 (review 5
    // F1): unless more than half is still missing against the first loss, that comes first
    if (u && u.suspect) code += u.suspect.back ? '_back' : u.suspect.half ? '' : u.suspect.again ? '_again' : '_part';
    else if (!(p.files * 2 < p.files_before || p.bytes * 2 < p.bytes_before)) code += '_part';
  }
  if (p.why) p.why = filesWhy(p.why, p.value);
  ['free', 'size', 'need'].forEach((k) => { if (/^\d+$/.test(p[k] || '')) p[k] = fmt.size(Number(p[k])); });
  return { code, p };
}

/** Such a message's text - '' when a word of it is missing */
function filesItemText(files) {
  const raw = Office.strings[`${ID}.warn_code.${files.code}`];
  if (!raw) return '';
  const need = [...(typeof raw === 'string' ? raw : Object.values(raw).join(' ')).matchAll(/\{(\w+)\}/g)].map((m) => m[1]);
  return need.every((k) => files.p[k] !== undefined) ? T('warn_code.' + files.code, files.p).trim() : '';
}
/** A run's messages about unencrypted USB disks: {code, w, text, short: its first sentence (a full stop in a name ends none)} */
function filesItems(r) {
  return ((r && r.warning_items) || []).map((w) => {
    const files = filesItem(w);
    const text = files ? filesItemText(files) : '';
    if (!text) return null;
    const glued = filesItemText({ ...files, p: Object.fromEntries(Object.entries(files.p).map(([k, v]) => [k, typeof v === 'string' && k !== 'way' && k !== 'last' ? v.replace(/([.!?]) /g, '$1\u00a0') : v])) });
    return { code: files.code, w, text, short: glued.split(/(?<=[.!?]) /)[0] };
  }).filter(Boolean);
}
const FILES_IN_BUBBLE = 2;
// what costs data first: missing at the source, not readable there, then what got no new state, then what can wait
const FILES_RANK = ['target_files_suspect', 'target_files_suspect_part', 'target_files_suspect_again', 'target_files_suspect_back', 'target_files_missed', 'target_files_sync', 'target_files_incomplete', 'target_files_held', 'target_files_held_writer',
  'target_files_no_room', 'target_files_no_room_unknown', 'target_full_files', 'target_files_tight', 'target_yanked_files', 'target_files_hidden', 'target_files_undeleted', 'target_files_low', 'target_files_twin'];
/** The last run's messages about unencrypted USB disks in that order - without a loss that was confirmed since */
function filesSaid(r) {
  const rank = (m) => (FILES_RANK.indexOf(m.code) + FILES_RANK.length + 1) % (FILES_RANK.length + 1);       // one not listed: last
  const confirmed = ({ w }) => {
    if (w.code !== 'target_files_suspect') return false;
    const t = extraTargets().find((x) => x.id === w.params.id);
    const u = t && t.files ? filesUnits(t.files).find((x) => x.dir === w.params.unit) : null;
    return !!u && !u.suspect;
  };
  return filesItems(r).filter((m) => !confirmed(m)).map((m, i) => ({ m, i })).sort((a, b) => rank(a.m) - rank(b.m) || a.i - b.i).map((x) => x.m);
}

/** A snapshot's name (YYYYMMDD-HHMM, the engine's btrfs folders) as seconds, local time - 0 for anything else */
function snapSeconds(name) {
  const m = /^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})$/.exec(String(name || ''));
  return m ? new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]).getTime() / 1000 : 0;
}

/**
 * The btrfs emergency brake's early deletes (engine 2.63, warning_items btrfs_brake: base, free_gb, floor_gb, snap) -
 * one line per disk, at its first item: how much was free, where the brake stands, how many went (the run's btrfs facts
 * count them all when the items were cut short) and the oldest of them
 */
function brakeLine(r, w, items) {
  const p = w.params && typeof w.params === 'object' ? w.params : {};
  const same = items.filter((x) => x && x.code === 'btrfs_brake' && x.params && x.params.base === p.base);
  if (same[0] !== w) return '';
  const when = snapSeconds(p.snap);
  if (typeof p.base !== 'string' || typeof p.free_gb !== 'string' || typeof p.floor_gb !== 'string' || !when) return '';
  const facts = ((r && r.btrfs) || []).find((b) => b && b.base === p.base && !b.asleep);
  const n = Math.max(same.length, (facts && Number(facts.released)) || 0);
  return T('warn_code.btrfs_brake', { n, base: p.base, free_gb: p.free_gb, floor_gb: p.floor_gb, date: fmt.date(when) });
}

/**
 * What the btrfs emergency brake left behind, per disk or pool (engine 2.63, a run's btrfs facts), from the newest backup
 * run that looked at it (one asleep then: an earlier run's word); a disk the newest run with facts no longer lists is not
 * said. The retention not held (held false while the newest snapshot the brake released is younger than keep_days): how
 * many of his are left and the oldest. The brake reached with none of his left to release (none_left - never a warning,
 * engine 2.23: only space made outside the backup helps): said here, beside it
 */
function brakeGaps() {
  const runs = (state && state.history) || [];
  const newest = runs.find((r) => Array.isArray(r.btrfs));
  if (!newest) return [];
  return newest.btrfs.flatMap((b) => {
    const facts = b.asleep ? runs.map((r) => (Array.isArray(r.btrfs) ? r.btrfs.find((x) => x.base === b.base && !x.asleep) : null)).find(Boolean) : b;
    if (!facts) return [];
    const out = [];
    if (facts.held === false) {
      const keep = nOf('days', facts.keep_days);
      const oldest = snapSeconds(facts.oldest);
      out.push(!facts.kept || !oldest ? T('brake.gap_none', { base: facts.base, keep })
        : T('brake.gap', { n: facts.kept, base: facts.base, keep, date: fmt.date(oldest) }));
    }
    if (facts.none_left === true) out.push(T('brake.none_left', { base: facts.base, free_gb: String(facts.free_gb), floor_gb: String(facts.floor_gb) }));
    return out;
  });
}

function driftSection() {
  const items = driftItems();
  const box = section(T('drift'), T('drift_sub'), el('span', 'hint', state.drift.time ? T('drift_checked', { when: fmt.relative(state.drift.time) }) : ''),
    { place: 'drift' });
  const list = el('div', 'box');
  const order = { error: 0, warn: 1, info: 2 };
  [...items].sort((a, b) => order[a.level] - order[b.level]).forEach((d) => {
    const row = el('div', 'row nocheck');
    const main = el('div', 'row-main');
    const meta = el('div', 'row-meta');
    meta.appendChild(chip(T('level.' + d.level), d.level === 'error' ? 'danger' : d.level === 'warn' ? 'warn' : ''));
    main.append(el('div', 'row-name text', driftText(d)), meta);
    row.appendChild(main);
    list.appendChild(row);
  });
  box.appendChild(list);
  const hint = el('p', 'role', T('drift_hint') + ' ');
  hint.appendChild(button(T('setup_open'), 'small', () => Office.go(`#/${ID}/setup`)));
  box.appendChild(hint);
  return box;
}

/** «Schedule» as a section of one row: how often, the next backup and when it should be done — «Change…» opens the dialog */
/** A run that waited before it started (engine `order`, agent/lib/nightorder.php): for Ms. Moverelli's run (2.70) or for a
 *  live fetch of Jack Streamer (2.86), pure — '' for none */
function orderText(o) {
  if (!o || (o.code !== 'waited_night' && o.code !== 'waited_live')) return '';
  return T('order.' + o.code, { min: Math.max(1, Math.round((Number(o.seconds) || 0) / 60)) });
}

function scheduleSection() {
  const sc = state.schedule || {};
  const change = button(T('schedule.change'), 'small', scheduleDialog);
  change.disabled = !Office.agent.running;           // the messenger away: nobody would take the request
  const box = section(T('schedule.title'), T('schedule.section_sub'), change, { place: 'schedule.title' });
  const list = el('div', 'box');
  const row = el('div', 'row nocheck');
  const main = el('div', 'row-main');
  const meta = el('div', 'row-meta');
  if (!sc.script) {
    main.appendChild(el('div', 'row-name text', T('stat.not_scheduled')));
    meta.appendChild(el('span', 'note', T('schedule.no_settings')));
  } else if (!sc.enabled) {
    main.appendChild(el('div', 'row-name text', T('schedule.off')));
    meta.append(chip(T('stat.not_scheduled'), 'warn'), el('span', 'note', T('schedule.off_hint')));
  } else {
    main.appendChild(el('div', 'row-name text', sc.frequency === 'custom' ? fmt.cron(sc.custom) : T('freq.' + sc.frequency)));
    if (sc.next) {
      const next = el('span', '', T(sc.next < Date.now() / 1000 ? 'stat.next_due' : 'stat.next', { when: fmt.relative(sc.next) }));     // B14
      next.title = fmt.date(sc.next);
      meta.appendChild(next);
      const took = typicalDuration();
      if (took) meta.appendChild(el('span', '', T('schedule.duration', { duration: fmt.duration(took), end: fmt.time(sc.next + took) })));
    }
    // the same minute as Ms. Moverelli's run, from before the save refused it (agent/lib/nightorder.php) — said quietly
    if (sc.order_hint === true) meta.appendChild(el('span', 'note', T('schedule.order_hint')));
  }
  main.appendChild(meta);
  row.appendChild(main);
  list.appendChild(row);
  box.appendChild(list);
  return box;
}

// ---- «Retention at a glance» (2026-10-30, Benj: «does he know only one retention?» — three, never seen together): the
// agent's state.retention (backupRetention(): settings.ini, the pairs and the partners' last answers only). The tile beside
// the schedule says the rule for everything and Kopia's keeps, a label when units keep their own; its section a row per
// unit, read only — the setup's rows stay the place to change it («Where set»).
const RET_KEEPS = ['latest', 'hourly', 'daily', 'weekly', 'monthly', 'annual'];
/** Local snapshots in words: «7 d · 4 w · 6 m», a btrfs share's whole days «7 days (btrfs)»; nothing: '' */
function retLocalText(l) {
  if (!l) return '';
  if (l.days !== undefined) return T('ret.btrfs', { days: nOf('days', l.days) });
  return retFigure([['new', l.d], ['w', l.w], ['m', l.m]]);         // the first figure counts snapshots, not days (2.0.4): eight backups in a day, and the first is gone
}
/** Kopia's six keeps «7 · 0 · 7 · 4 · 12 · 3» (one Kopia keeps by its own: «–») */
const retKeeps = (k) => (k || []).map((x) => (x === null || x === undefined ? '–' : String(x))).join(' · ');
/** The tile's words, pure: the rule for everything as its value, Kopia's keeps (or «no offsite») under it, a label while units differ */
function retentionTile(rt) {
  const kopia = rt.kopia && rt.kopia.on ? T('ret.kopia', { keeps: retKeeps(rt.kopia.keep) }) : T('ret.no_offsite');
  return { value: retLocalText(rt.local), sub: [kopia], tip: rt.kopia && rt.kopia.on ? T('ret.keeps_tip', { list: RET_KEEPS.map((k) => T('setup.p_' + k)).join(' · ') }) : '',
    chip: rt.differ ? T('ret.differ', { n: rt.differ }) : '', chipTip: T('ret.differ_tip') };
}
/** A unit's name as the other sections say it */
function retUnitName(u) {
  return u.kind === 'vm' ? T('src.vm', { name: u.name }) : u.kind === 'app' ? T('partner.unit_app', { name: u.name }) : u.kind === 'flash' ? T('tile.flash') : u.name;
}
/** Where an inherited rule comes from, in words */
function retFrom(from) {
  const m = /^(share|place):(.*)$/.exec(from || '');
  return m ? T(m[1] === 'place' ? 'ret.from_place' : 'ret.from_share', { name: m[2] }) : T('ret.from_global');
}
/**
 * One unit's cells, pure: {local, kopia, partner} each {text, own (a rule of its own), muted (inherited or nothing),
 * tip}; partner a list of {text, tip}, with `via` when it goes with its share or the backup place
 */
function retentionCells(u) {
  let local;
  if (u.local_how === 'own') local = { text: retLocalText(u.local), own: true, muted: false, tip: T('ret.own_tip') };
  else if (u.local_how === 'btrfs') local = { text: retLocalText(u.local), own: false, muted: true, tip: T('ret.btrfs_tip') };
  else if (u.local_how === 'inherited') local = { text: retLocalText(u.local), own: false, muted: true, tip: retFrom(u.local_from) };
  else if (u.local_how === 'none') local = { text: T('ret.no_snaps'), own: false, muted: true, tip: T('ret.no_snaps_tip') };
  else local = { text: T('ret.off'), own: false, muted: true, tip: '' };
  let kopia;
  if (u.kopia_how === 'own') kopia = { text: retKeeps(u.kopia), own: true, muted: false, tip: T('ret.own_tip') };
  else if (u.kopia_how === 'inherited' && u.kopia) kopia = { text: retKeeps(u.kopia), own: false, muted: true, tip: retFrom(u.kopia_from) };
  else kopia = { text: '—', own: false, muted: true, tip: T('ret.no_offsite') };
  const via = u.partner_from ? retFrom(u.partner_from) : '';
  const partner = (u.partners || []).map((p) => ({
    text: Number.isInteger(p.holds) ? T('ret.partner_holds', { name: p.name, n: p.holds }) : T('ret.partner_unheard', { name: p.name }),
    tip: [via, p.at ? T('ret.partner_tip', { name: p.name, when: fmt.relative(p.at) }) : T('ret.partner_tip_never', { name: p.name })].filter(Boolean).join(' · '),
  }));
  return { local, kopia, partner };
}
/** The section's link to the unit's row in the setup: the row unfolded and in view (setupFocus()); the flash: «Basics» */
function retWhere(u) {
  const a = el('a', '', T('ret.where_link'));
  a.href = u.kind === 'flash' ? `#/${ID}/setup/basics` : `#/${ID}/setup`;
  a.title = T(u.kind === 'vm' ? 'setup.vms' : u.kind === 'app' ? 'setup.apps' : u.kind === 'flash' ? 'setup.kopia' : 'setup.shares');
  a.addEventListener('click', () => {
    if (u.kind === 'share') { setup.open.add(u.name); setup.focus = u.name; }
    else if (u.kind === 'vm') setup.focus = 'vm:' + u.name;
    else if (u.kind === 'app') setup.focus = 'app:name:' + u.name;
  });
  return a;
}
function retFilterBar() {
  retBar = retBar || Office.filterBar({ key: 'backup.retention', label: T('ret.filter_label'),
    only: { text: T('ret.only_own'), hint: T('ret.only_own_hint') }, onChange: () => switcher().render() });
  return retBar;
}
/** The rows the bar leaves, pure: the words over the unit's name and its cells, «only those with their own» */
function retentionView(units, f) {
  return units.filter((u) => {
    if (f.only && !u.differs) return false;
    const c = retentionCells(u);
    return Office.fits(f.words, [retUnitName(u), c.local.text, c.kopia.text, ...c.partner.map((p) => p.text)]);
  });
}

function retentionSection() {
  const rt = state.retention;
  const box = section(T('ret.title'), T('ret.sub'), { place: 'ret.title' });
  if (!rt || !rt.units) { box.appendChild(el('p', 'empty', T('ret.none_yet'))); return box; }
  box.appendChild(el('p', 'role bk-ret-note', T('ret.readonly')));
  const bar = retFilterBar();
  box.appendChild(bar.el);
  const all = rt.units;
  const fits = retentionView(all, bar.read());
  const wrap = el('div', 'box table-wrap');
  const table = el('table', 'grid bk-ret');
  const hr = el('tr');
  ['unit', 'local', 'kopia', 'partner', 'where'].forEach((k) => hr.appendChild(el('th', '', T('ret.col_' + k))));
  const thead = el('thead');
  thead.appendChild(hr);
  const body = el('tbody');
  const cell = (c) => {
    const td = el('td', c.muted ? 'bk-ret-inh' : c.own ? 'bk-ret-own' : '');
    td.append(c.text);
    if (c.own) td.append(' ', chip(T('ret.own'), 'accent', c.tip));
    else if (c.tip) td.title = c.tip;
    return td;
  };
  fits.forEach((u) => {
    const c = retentionCells(u);
    const tr = Office.place(`ret:${u.kind}:${u.name}`, el('tr'));
    tr.appendChild(el('th', '', retUnitName(u)));
    tr.append(cell(c.local), cell(c.kopia));
    const pt = el('td', c.partner.length ? 'bk-ret-partner' : 'bk-ret-inh');
    if (!c.partner.length) pt.append('—');
    c.partner.forEach((p) => { const d = el('div', '', p.text); d.title = p.tip; pt.appendChild(d); });
    const wt = el('td');
    wt.appendChild(retWhere(u));
    tr.append(pt, wt);
    body.appendChild(tr);
  });
  if (!fits.length) {
    const tr = el('tr');
    const td = el('td', 'bk-filter-none', T('filter_none'));
    td.colSpan = 5;
    tr.appendChild(td);
    body.appendChild(tr);
  }
  table.append(thead, body);
  wrap.appendChild(table);
  box.appendChild(wrap);
  bar.done(fits.length, all.length, { onlyAvail: all.some((u) => u.differs) });
  // a partner's rule is its own (never said to this office); what this office keeps of its partners: the pairs'
  if (all.some((u) => (u.partners || []).length)) box.appendChild(el('p', 'role bk-ret-note', T('ret.partner_rule')));
  const theirs = rt.keep_theirs || [];
  if (theirs.length) {
    const p = el('p', 'role bk-ret-note', T('ret.theirs', { list: theirs.map((x) => `${x.name} ${retLocalText(x.retention)}`).join(', ') }) + ' ');
    const a = el('a', '', T('ret.theirs_where'));
    a.href = '#/caretaker/partner';
    p.appendChild(a);
    box.appendChild(p);
  }
  return box;
}

/** 2.0.2 (F26): Kopia's own cache goes to a partner with its share - how much, and the way to keep it here */
// … where his keys go too, their way is the way: one folder, one piece of advice (2.1.2)
const kopiaCacheText = (c, name) => T(keysCache(c, name) ? 'partner.kopia_cache_keys' : 'partner.kopia_cache', { path: c.path, size: fmt.size(c.bytes), share: String(c.path).split('/')[0], container: c.container, target: c.target, name });

function keysCache(c, name) {
  const t = keysTarget();
  return !!t && `${c.path}/`.startsWith(`${t.share}/${t.dir}/`) && ((keysGo() || {}).folders || []).some((f) => f.kind === 'now' && f.names.includes(name));
}

/** What «I know, thanks» is said to: each way of Kopia's keys by itself, at a partner (or a USB disk) - a new one speaks up again */
const keysKnown = (id, w) => (w.what === 'env' ? ((state.kopia_keys || {}).env || []).map((n) => `${id}|goes|env:${n}`) : [`${id}|goes|${w.path}`]);
/**
 * 2.1.2: Kopia's own keys on their way off this server unencrypted (the agent's `kopia_keys`, lib/kopiakeys.php): {k, folders: [{path, share,
 * kind, names}], env: names, usb: {names, folders, env} | null, sure}. As it is set (`plan` null: what the agent says), or as the draft of
 * the setup has it: its partners, its backup place, what goes onto a USB disk of plain files. `fits(id, way)`: only these. `sure`: everything that goes was looked at - only then
 * nothing found means that nothing goes. Null: no Kopia here - or an older agent, that doesn't say
 */
function keysGo(plan = null, fits = () => true) {
  const k = state && state.kopia_keys;
  if (!k || !Array.isArray(k.folders)) return null;
  const saved = (path) => (k.partners || []).filter((p) => (p.ways || []).some((w) => (path ? w.path === path : w.what === 'env') && fits(p.id, w))).map((p) => p.name);
  const folders = k.folders.map((f) => ({ path: f.path, share: f.share, kind: f.kind, names: plan && !f.own ? shareGoesTo(f.share, plan).map((p) => p.name) : saved(f.path) })).filter((f) => f.names.length);
  const env = !plan ? saved(null) : (k.env || []).length ? placeGoesTo(plan).map((p) => p.name) : [];
  const disks = plan && Array.isArray(k.disks) ? k.disks : null;
  // (in the draft: by its levels and rules; an agent that names no disks: as it is set)
  const u = disks ? (disks.length ? { names: disks.map((d) => d.name), ids: disks.map((d) => d.id), folders: k.folders.filter(keysOnDisk), env: (k.env || []).length > 0, sure: true } : null) : k.usb;
  const on = (w) => (u.ids || []).some((id) => fits(id, w));
  const usb = u ? { names: u.names, folders: (u.folders || []).filter((f) => on({ what: 'folder', path: f.path })), env: u.env && on({ what: 'env' }) } : null;
  const apart = disks && disks.length ? ownSources().flatMap((x) => x.folders.map((d) => d.split('/')[0])) : null;
  const out = plan ? (plan.shares || []).map((sh) => sh.name).filter((n) => shareGoesTo(n, plan).length || (apart && (dget(`share|${n}|mode`, 'off') === 'kopia' || apart.includes(n)))) : [];
  const sure = !!k.env_sure && out.every((n) => (k.looked || []).includes(n)) && (plan || (k.partners || []).every((p) => p.sure)) && !(u && !u.sure);
  return { k, folders, env, usb: usb && (usb.folders.length || usb.env) ? usb : null, sure };
}
/** The apps and VMs with a Kopia source of their own in the draft: {key: «app|<name>», folders: «<share>/<folder>»} */
const ownSources = () => Object.keys(setup.draft || {}).map((x) => /^((?:app|vm)\|.+)\|kopia$/.exec(x)).filter((m) => m && dget(m[0]) === 'yes').map((m) => ({ key: m[1], folders: dget(`${m[1]}|folder`, []) || [] }));
/** Does a folder with keys go onto a USB disk of plain files as the draft stands? By its app's own source, else by its share's level, its rules and what it still waits for (the agent's kopiaKeysUsb()) */
function keysOnDisk(f) {
  if (dget(`share|${f.share}|mode`, 'off') === 'off') return false;
  const own = ownSources().find((x) => x.folders.some((d) => `${f.path}/`.startsWith(`${d}/`)));
  const known = dget(`share|${f.share}|kopia_known`);
  const top = f.rel.split('/')[0];
  if (!own && (dget(`share|${f.share}|mode`) !== 'kopia' || (top && Array.isArray(known) && !known.includes('*') && !known.includes(`/${top}/`)))) return false;
  const rules = [...(dget('kopia|ignore', []) || []), ...(dget(own ? `${own.key}|kopia_ignore` : `share|${f.share}|kopia_ignore`, []) || [])];
  const parts = (own ? f.path : f.rel).split('/').filter(Boolean);
  // a rule with a slash inside or in front counts from the top, a bare name at any depth; one this reading isn't sure of leaves nothing out
  return !parts.some((name, i) => rules.some((r) => {
    const bare = String(r).replace(/\/$/, '');
    if (!bare || /^!|\\|\/\//.test(bare)) return false;
    return bare.includes('/') ? globPath(bare.replace(/^\//, ''), parts.slice(0, i + 1)) : globMatch(bare, name);
  }));
}
/** A rule's pattern on a path, folder by folder («*» stays inside one) */
const globPath = (rule, parts) => { const p = rule.split('/'); return !p.includes('**') && p.length === parts.length && p.every((x, i) => globMatch(x, parts[i])); };
/** … whom they go to, in one list */
const keysWho = (go) => (go ? [...new Set([...go.folders.flatMap((f) => f.names), ...go.env, ...(go.usb ? go.usb.names : [])])] : []);
/** … in sentences: what goes where, and what to do so it stays here. `row`: in Kopia's own row of the setup, where the button stands below */
function keysLines(go, row = false) {
  if (!go) return [];
  const { k, folders, env, usb } = go;
  // the same folder on USB disks of plain files too: one text with one piece of advice, not a second one
  const onDisk = (path) => (usb && usb.folders.some((u) => u.path === path) ? usb.names.join(', ') : '');
  const out = folders.map((f) => {
    const disks = onDisk(f.path);
    const names = f.names.join(', ');
    const p = { path: f.path, share: f.share, names: disks && f.kind !== 'now' ? T('keys.to_both', { names, disks }) : names };
    if (f.kind === 'stored') return T((Office.desks.get('cleanup') || {}).hired ? 'keys.stored' : 'keys.stored_alone', p);
    if (f.kind !== 'now') return T('keys.old', p);
    return [disks ? T('keys.goes_both', { ...p, disks }) : T('keys.goes', p), T(!keysTarget() ? 'keys.way_share' : disks ? 'keys.way_both' : 'keys.way', p), keysTarget() && !row ? T('keys.way_button') : ''].filter(Boolean).join(' ');
  });
  (usb ? usb.folders : []).filter((f) => !folders.some((x) => x.path === f.path)).forEach((f) => out.push(T('keys.usb', { path: f.path, share: f.share, names: usb.names.join(', ') })));
  const where = [...env, ...(usb && usb.env ? usb.names : [])];
  if (where.length) out.push(T('keys.env', { vars: (k.env || []).join(', '), names: where.join(', ') }));
  return out;
}
/**
 * What «Make it a dataset of its own…» takes for Kopia's folder: a folder of its container (or its stack) alone at the top of its share; else null.
 * `back`: what «Back into a plain folder…» takes, once that folder is one
 */
function keysTarget(plan = setup.plan, back = false) {
  const k = state && state.kopia_keys;
  if (!k || !k.rel || !!k.own !== back) return null;
  const dir = k.rel.split('/')[0];
  if (back && !(plan && ownDataset(plan, k.share, dir))) return null;
  const all = (plan && plan.containers) || [];
  const users = all.filter((c) => (c.binds || []).some((b) => b.share === k.share && String(b.path || '').split('/')[0] === dir));
  const me = all.find((c) => c.name === k.container) || {};
  const mine = me.project ? all.filter((c) => c.project === me.project).map((c) => c.name) : [k.container];
  if (plan && users.some((c) => !mine.includes(c.name))) return null;
  return { kind: 'app', name: me.project || k.container, share: k.share, dir, stack: me.project || '', members: mine };
}
/** The chip of Kopia's row: whom its keys go to; none found that do - said only when all of it was looked at, and no more than that (how deep and when: its hint) */
function keysChip(go) {
  const who = keysWho(go).join(', ');
  if (who) return chip(T('setup.ct_kopia_goes', { names: who }), 'warn');
  const none = go && go.sure && go.k.path;
  return chip(T(go && !go.sure ? 'setup.ct_kopia_unknown' : none ? 'setup.ct_kopia' : 'setup.ct_kopia_runs'), 'quiet', none ? [T('setup.ct_kopia_hint'), go.k.time ? T('setup.ct_kopia_when', { when: fmt.relative(go.k.time) }) : ''].filter(Boolean).join(' ') : '');
}

/** «Partners» as a section: a row per partner office — what the last backup sent there, how fast, what was left out and why */
function partnersSection() {
  const box = section(T('partner.section'), T('partner.section_sub'), { place: 'partner.section' });
  const list = el('div', 'box');
  (state.partners || []).forEach((p) => {
    const row = Office.place(`partner:${p.id}`, el('div', 'row nocheck'));
    const main = el('div', 'row-main');
    const [first, ...rest] = partnerParts(p);
    main.appendChild(el('div', 'row-name text', first));
    const meta = el('div', 'row-meta');
    if (p.current) meta.appendChild(chip(T('result.running'), 'accent'));
    else if (p.last && p.last.failed.length) meta.appendChild(chip(T('failed'), 'danger'));
    else if (partnerTrouble(p)) meta.appendChild(chip(T('result.skipped'), 'warn'));
    rest.forEach((x) => meta.appendChild(el('span', '', x)));
    if (partnerSpace(p)) meta.appendChild(el('span', 'note', partnerSpace(p)));
    if (p.space && p.space.aside) meta.appendChild(el('span', 'note', [T('partner.space_aside_how', { name: p.name, host: Office.config.host }), restoriHired() ? T('partner.space_aside_see', { name: p.name }) : ''].filter(Boolean).join(' ')));
    if (state.kopia_cache && (state.kopia_cache.partners || []).includes(p.name)) meta.appendChild(el('span', 'note', kopiaCacheText(state.kopia_cache, p.name)));
    keysLines(keysGo(null, (id) => id === p.id)).forEach((t) => meta.appendChild(el('span', 'note', t)));
    if ((p.units || []).length) meta.appendChild(el('span', 'note', T('partner.units_line', { list: p.units.map(unitLabel).join(', ') })));
    if (p.apply) { const go = el('a', '', T('partner.open_setup')); go.href = '#/backup/setup'; meta.appendChild(go); }
    main.appendChild(meta);
    row.appendChild(main);
    list.appendChild(row);
  });
  box.appendChild(list);
  return box;
}

/**
 * Getting things back is Mr. Restori's job (his own desk, per app and VM). Here only where my backups
 * lie and the way to him - each desk works on its own: without him, this still says where everything is.
 */
function restoreSection() {
  const box = section(T('restore'), T('restore_sub'), { place: 'restore' });
  const set = state.settings || {};
  const prefixes = set.snap_prefixes || [set.snap_prefix || 'uso-backup-'];
  const dl = el('dl', 'kv bk-restore');
  const item = (title, ...parts) => {
    dl.appendChild(el('dt', '', title));
    const dd = el('dd');
    parts.forEach((p) => dd.append(p));
    dl.appendChild(dd);
  };
  item(T('restore.local'), T('restore.local_zfs'), ' ', el('code', '', `/mnt/<pool>/<share>/.zfs/snapshot/${prefixes[0]}…/`),
    ...(prefixes.length > 1 ? [' ', T('restore.local_older', { names: prefixes.slice(1).map((p) => `${p}…`).join(', ') })] : []),
    ' ', T('restore.local_btrfs'), ' ', el('code', '', `${set.view_root || '/mnt/addons/UnraidSecretaryOffice/btrfs-snap'}/<disk>/<…>/<share>/`));
  if (set.kopia_enabled) {
    // the Container Path Kopia names its sources after, as the engine last compared it - otherwise only an example
    const known = ((state.drift && Array.isArray(state.drift.policies) && state.drift.policies.find((p) => p.kind === 'root')) || {}).path;
    const root = known || KOPIA_ROOT_EXAMPLE;
    item(T('restore.kopia'), T('restore.kopia_text', { container: set.kopia_container || 'kopia', root }),
      ...(known ? [] : [' ', T('restore.kopia_example', { root })]),
      ...((state.items || []).length ? [' ', T('restore.kopia_items', { root, list: state.items.map((i) => `.${i.kind}s/${i.name}`).join(', ') })] : []));
  }
  const pk = packages();
  if (pk) item(T('restore.pk'), T('restore.pk_text', { path: pk.base }));
  box.appendChild(dl);
  const restori = Office.desks.get('restore');
  // Mr. Restori's drill: whether restoring was proven lately (his certificate, one line)
  const dr = state.drill;
  if (dr && restori && restori.hired) {
    const line = el('p', ['failed', 'unproven'].includes(dr.result) ? 'callout warn' : 'role');
    line.append(dr.result === 'failed' ? T('drill.line_failed', { when: fmt.date(dr.ended), names: (dr.failed || []).join(', ') || '–' })
      : dr.result === 'unproven' ? T('drill.line_unproven', { when: fmt.date(dr.ended), total: dr.total })
        : T('drill.line_passed', { when: fmt.date(dr.ended), proven: dr.proven, total: dr.total }), ' ');
    const go = el('a', '', T('drill.line_go'));
    go.href = '#/restore/drill';
    line.appendChild(go);
    box.appendChild(line);
  }
  const p = el('p', 'callout');
  if (restori && restori.hired) {
    p.append(T('restore.restori'), ' ');
    p.appendChild(button(T('restore.restori_go'), 'small', () => Office.go('#/restore')));
  } else {
    p.append(T('restore.restori_hire'), ' ');
    const a = el('a', '', T('restore.restori_hire_link'));
    a.href = '#/caretaker';
    p.appendChild(a);
  }
  box.appendChild(p);
  return box;
}

function copyCode(text) {
  const c = el('code', 'bk-copy', text);
  c.title = Office.t('common.copy');
  c.dataset.own = '1';                 // a click copies - it doesn't fold the row it sits in
  c.onclick = () => Office.copy(text);
  return c;
}

// ------------------------------------------------------------------ actions
// what starts, stops or changes something opens only on a fresh look at his state (Office.freshState()), never a stale one
async function chooseRun() {
  if (!(await Office.freshState(ID))) return;
  const box = el('div');
  let mode = 'backup';
  const kopia = state.settings && state.settings.kopia_enabled;
  const options = ['backup', ...(kopia ? ['nokopia'] : []), 'dryrun', 'check'];
  options.forEach((m) => {
    const label = el('label', 'check');
    const input = el('input');
    input.type = 'radio';
    input.name = 'bk-mode';
    input.checked = m === mode;
    input.onchange = () => { mode = m; };
    const text = el('span', '', T('mode.' + (m === 'nokopia' && takingNow(true).length ? 'nokopia_files' : m)));
    text.appendChild(el('small', '', runHint(m, kopia)));
    label.append(input, text);
    box.appendChild(label);
  });
  const hint = startHint();
  if (hint) box.appendChild(el('p', 'callout', hint));
  const taken = minuteTaken();
  const note = taken ? el('p', 'callout', T('minute.queue_note', { time: fmt.time(taken.at) })) : null;
  if (note) box.appendChild(note);
  const d = Office.dialog({
    title: T('start_title'),
    body: box,
    buttons: [{ text: Office.t('common.cancel') }, { text: T('start_go'), kind: '', act: () => startRun(mode) }],
    onClose: () => clearInterval(minuteTimer),
  });
  // one run a minute: its button grey until the minute changes (the head's buttons come back with the next drawing)
  if (d && d.buttons) minuteGuard([d.buttons[1]], () => false, () => { if (note) note.remove(); });
}

/** An extra target a run started now copies to: no problem, a USB disk plugged in */
// review K7: a USB disk whose last reading found another server's mark takes nothing either (the engine leaves it out) - never «the copy … is made»
const takesNow = (t) => t.ok !== false && !(t.kind === 'usb' && (t.present === false || typeof t.other === 'string'));
/** Their names; files: only the USB disks of plain files - they need neither Kopia nor Docker (the engine's phase loop) */
const takingNow = (files) => extraTargets().filter((t) => takesNow(t) && (!files || t.mode === 'files')).map((t) => t.name || t.id);

/**
 * «Start backup»'s word on how long it takes: the last runs' length - and, found on a real server (2026-12-14: «took about 29 min»
 * with a USB disk's first copy of hours still before it), the targets whose first copy this run makes, whose time nobody knows yet.
 * Only targets that take copies now (no problem, a USB disk plugged in); one full last time (K24) by itself: how much was free
 * and what had no room, never a first copy that can't come. '' without an earlier run to go by
 */
function startHint() {
  const est = (state && state.estimates) || {};
  if (!est.total) return '';
  const to = extraTargets().filter(takesNow);
  const first = to.filter((t) => !(t.last && t.last.first_done) && !targetFull(t.id)).map((t) => t.name || t.id);
  const full = to.filter((t) => fullNow(t.id)).map((t) => T('start_hint_full', { name: t.name || t.id, what: fullText(fullNow(t.id)) }));
  return [first.length ? T('start_hint_first', { duration: dur(est.total), names: first.join(', ') }) : T('start_hint', { duration: dur(est.total) }), ...full].join(' ');
}

/** «Stop the run?»: what stops right now in the step of the copies - plain files onto a USB disk, or Kopia's upload ('' otherwise) */
function abortNowText(s) {
  if (!s || s.phase !== 'kopia') return '';
  const ft = (Array.isArray(s.targets) ? s.targets : []).find((t) => t && t.result === 'running' && t.mode === 'files');
  return ft ? T('abort_files', { name: ft.name || ft.id }) : T('abort_kopia');
}

/**
 * What a run of this mode really does, said in its option (the truth review T26): a full backup sends to Kopia only while it is
 * switched on and the copy isn't held; the storage taking nothing makes its upload fail; a run without the offsite upload
 * still sends to the partners whose units have a partner level (engine 2.42). Docker stopped (engine 2.54): no dumps, no app
 * packages, no Kopia (its container), nothing stopped - the shares, VMs and the flash; Docker silent: the run ends at once.
 * That containers stand still is said only when one of the running ones would be stopped (2026-12-16: a server without any).
 */
function runHint(m, kopia) {
  const said = runHintBase(m, kopia);
  if (m !== 'backup' && m !== 'nokopia') return said;
  const marked = extraTargets().filter((t) => t.ok !== false && t.kind === 'usb' && t.present !== false && typeof t.other === 'string').map((t) => t.name || t.id);
  return marked.length ? `${said} ${T('mode_hint.other_mark', { names: marked.join(', ') })}` : said;
}
function runHintBase(m, kopia) {
  if (m !== 'backup' && m !== 'nokopia') return T('mode_hint.' + m);
  const c = state.containers || {};
  const to = (state.partners || []).filter((p) => (p.units || []).length).map((p) => p.name);
  // what goes to the extra targets all the same (P1, 2026-12-16: «nothing goes offsite» over a USB disk about to be written)
  const stops = (text) => (c.stopped > 0 && c.up !== false ? `${text} ${T('mode_hint.stops')}` : text);
  const also = (text, names) => stops(names.length ? `${text} ${T('mode_hint.and_targets', { names: names.join(', ') })}` : text);
  if (c.silent) return T('mode_hint.docker_silent');
  if (c.up === false) return also(to.length ? T('mode_hint.nodocker_partners', { partners: to.join(', ') }) : T('mode_hint.nodocker'), takingNow(true));
  if (m === 'nokopia') return also(to.length ? T('mode_hint.nokopia_partners', { partners: to.join(', ') }) : T('mode_hint.nokopia'), takingNow(true));
  if (!kopia) {
    const now = takingNow();
    if (now.length) return stops(T('mode_hint.backup_targets', { names: now.join(', ') }));
    const away = extraTargets().filter((t) => t.ok !== false).map((t) => t.name || t.id);
    if (to.length && !away.length) return stops(T('mode_hint.backup_local_partners', { partners: to.join(', ') }));       // 2.0.4: the partners get theirs all the same
    return stops(away.length ? T('mode_hint.targets_away', { names: away.join(', ') }) : T('mode_hint.backup_local'));
  }
  if (state.kopia_held) return also(T('mode_hint.backup_held'), takingNow());
  if (kopiaStuck()) return also(T('mode_hint.backup_stuck', { when: fmt.date(kopiaStuck().since) }), takingNow());
  return stops(T('mode_hint.backup'));
}

async function startRun(mode) {
  if (!(await Office.freshState(ID))) return false;
  const j = await Office.api.post(`${ID}.start`, { mode });
  if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
  if (j.state) state = j.state;
  // something took the lock between the agent's look and the start: the engine skipped it and says why
  if (j.skipped) Office.toast(skipText(j.skipped), true);
  else if (j.queued) Office.toast(T('minute.queued', { time: fmt.time(j.queued.at) }));
  else if (j.waits === 'live') Office.toast(T('live_wait.started'));     // a live fetch of Jack Streamer copies: it waits first
  else Office.toast(j.started ? T('started.' + mode) : T('started_pending'));
  render();
  schedule();
  return true;
}

async function abortRun() {
  if (!(await Office.freshState(ID))) return;
  const s = status();
  const mode = runMode();
  const box = el('div');
  box.appendChild(el('p', '', T(stopKey('abort_text', mode))));
  if (mode === 'backup') {
    if (abortNowText(s)) box.appendChild(el('p', 'callout', abortNowText(s)));
    if (s && s.phase === 'vm_shutdown') box.appendChild(el('p', 'callout', T('abort_vm_shutdown')));
    if (s && ['stopping', 'snapshots', 'starting'].includes(s.phase)) box.appendChild(el('p', 'callout warn', T('abort_downtime')));
  }
  Office.dialog({
    title: T(stopKey('abort_title', mode)),
    body: box,
    buttons: [
      { text: T('abort_stay') },                    // never «Cancel» beside «Cancel the backup»
      { text: T(stopKey('abort', mode)), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.abort`, {});
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        if (j.state) state = j.state;
        Office.toast(T(stopKey('aborting', mode)));
        render();
        schedule();
        return true;
      } },
    ],
  });
}

/** «The repository is new…» (engine 2.56): asked once more, the safe default «Cancel»; only the hold the page showed ends */
async function heldAccept() {
  if (!(await Office.freshState(ID))) return;
  const held = state.kopia_held;
  if (!held) { render(); return; }
  const d = Office.dialog({
    title: T('held.accept_title'),
    body: el('p', '', T('held.accept_text')),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('held.accept_go'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.kopia_accept`, { repo: held.repo });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); if (j.error && j.error.key === 'kopia_held_stale') load(true); return true; }
        if (j.state) state = j.state;
        Office.toast(T('held.accepted'));
        render();
        return true;
      } },
    ],
  });
  d.buttons[0].focus();           // safe default: Enter cancels
}

/** Engine 2.87: the parts that aren't there and what isn't backed up because of them (agent backupPartsHeld()) - an older agent: none */
const partsHeld = () => (state && Array.isArray(state.parts_held) ? state.parts_held : []);
// a dataset locked or not mounted can be a copy the user leaves so, one with another on top (1.99.6) may be meant to be replaced by
// it: the way out is the button beside it (none for the backup place's own)
const partText = (h) => [T('warn_code.part_' + h.why, { sources: h.sources.join(', ') || h.name, part: h.name, ...(h.why === 'covered' ? { over: h.over || '?' } : {}) }),
  h.accept && (h.why === 'locked' || h.why === 'unmounted') ? T('parts.copy') : h.accept && h.why === 'covered' ? T('parts.copy_covered') : ''].filter(Boolean).join(' ');
/** The last good backup of what is held (agent: good [oldest, newest], null when one isn't known) - one date, or between two */
const partLast = (h) => {
  if (!Array.isArray(h.good) || !(h.good[0] > 0)) return '';
  const [from, to] = h.good.map((t) => fmt.date(t));
  return from === to ? T('parts.last', { when: to }) : T('parts.last_between', { from, to });
};
/** The parts the run `r` missed (its coded errors), one name each: held now (its callout says it) or settled since */
const partsMissed = (r, held) => [...new Set(((r && r.warning_items) || [])
  .filter((w) => w && typeof w.code === 'string' && w.code.startsWith('part_') && w.params && typeof w.params.key === 'string' && typeof w.params.part === 'string'
    && partsHeld().some((h) => h.key === w.params.key) === held).map((w) => w.params.part))];

/** Engine 2.86.3: what no snapshot can hold - does the agent list it, its names as the engine's warning has them (the VMs'
 *  first, at most five), and what the run `r` named of it ('' when nothing) */
const unheldKnown = () => !!(state && state.truth && Array.isArray(state.truth.unheld));
const unheldNames = (l) => {
  const name = (u) => `${u.share}/${u.path}`;
  const vm = (u) => Array.isArray(u.vms) && u.vms.length > 0;
  const all = [...l.filter(vm).map((u) => `VM ${u.vms.join(', VM ')} (${name(u)})`), ...l.filter((u) => !vm(u)).map(name)];
  return all.slice(0, 5).join(', ') + (all.length > 5 ? ` + ${all.length - 5}` : '');
};
const unheldOpen = () => truth().unheld.filter((u) => !u.accepted);
/** Why one is named again after «That's intended…»: a VM or app uses it that wasn't there at the click ('' when none) */
const unheldLater = (l) => {
  const names = [...new Set(l.flatMap((u) => (Array.isArray(u.later) ? u.later : [])))].map((n) => n.replace(/^vm:/, 'VM ').replace(/^app:/, ''));
  return names.length ? T('unheld.later', { names: names.join(', ') }) : '';
};
const unheldMissed = (r) => {
  const w = unheldKnown() && ((r && r.warning_items) || []).find((x) => x && x.code === 'not_held_subvol' && x.params && typeof x.params.list === 'string');
  return w ? w.params.list : '';
};

/** «That's intended…»: asked once more, the safe default «Cancel»; only for the part the page showed */
async function partAccept(key) {
  if (!(await Office.freshState(ID))) return;
  const h = partsHeld().find((x) => x.key === key && x.accept);
  if (!h) { render(); return; }
  const d = Office.dialog({
    title: T(h.why === 'new' ? 'parts.accept_title_new' : 'parts.accept_title', { name: h.name }),
    body: el('p', '', T(h.why === 'covered' ? 'parts.accept_text_covered' : key.startsWith('ds:') ? 'parts.accept_text_ds' : h.why === 'new' ? 'parts.accept_text_new' : 'parts.accept_text', { name: h.name, sources: h.sources.join(', ') || h.name })),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('parts.accept_go'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.part_accept`, { key });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); if (j.error && j.error.key === 'part_stale') load(true); return true; }
        if (j.state) state = j.state;
        Office.toast(T(j.back ? 'parts.back' : 'parts.accepted', { name: h.name }));
        render();
        return true;
      } },
    ],
  });
  d.buttons[0].focus();           // safe default: Enter cancels
}

/** «That's intended…» at folders no snapshot can hold: says what it means — in no backup, and only the warning ends. One: it alone;
 *  several: each with a tick, none ticked. The safe default «Cancel»; only for those the page still shows */
async function unheldAccept(keys) {
  if (!(await Office.freshState(ID))) return;
  const list = unheldOpen().filter((u) => u.key && keys.includes(u.key));
  if (!list.length) { render(); return; }
  const one = list.length === 1;
  const ticked = new Set(one ? [list[0].key] : []);
  const box = el('div');
  let d = null;
  box.appendChild(el('p', '', T(one ? 'unheld.text' : 'unheld.text_more')));
  if (!one) {
    const rows = el('div', 'bk-orphans-list');
    list.forEach((u) => rows.appendChild(checkbox(unheldNames([u]), false, (v) => {
      if (v) ticked.add(u.key); else ticked.delete(u.key);
      d.buttons[1].disabled = !ticked.size;
    })));
    box.appendChild(rows);
  }
  d = Office.dialog({
    title: one ? T('unheld.title', { name: unheldNames(list) }) : T('unheld.title_more'),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('unheld.go'), kind: 'danger', act: () => (ticked.size ? unheldSend('unheld_accept', list.filter((u) => ticked.has(u.key)), 'unheld.accepted') : false) },
    ],
  });
  d.buttons[1].disabled = !ticked.size;
  d.buttons[0].focus();           // safe default: Enter cancels
}
/** … taken back: the runs warn about it again (nothing to ask, nothing is lost by it) */
async function unheldUndo(key) {
  if (!(await Office.freshState(ID))) return;
  const list = truth().unheld.filter((u) => u.accepted && u.key === key);
  if (list.length) await unheldSend('unheld_undo', list, 'unheld.undone');
  else render();
}
async function unheldSend(action, list, said) {
  const j = await Office.api.post(`${ID}.${action}`, { keys: list.map((u) => u.key) });
  if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); if (j.error && j.error.key === 'part_stale') load(true); return true; }
  if (j.state) state = j.state;
  Office.toast(j.back ? T('errors.part_stale') : T(said, { names: unheldNames(list) }));
  render();
  return true;
}

/** Engine 2.68: the offsite storage takes nothing since … (agent backupKopiaWrites()) - else null (also an older agent) */
/** Since when «main»'s storage is out of reach (unix), 0: it answered in the last run */
/** 2.0.1: what changed on the server since the setup - a repository that can't be reached (engine 2.66) is no change to take over: said by itself */
const driftItems = () => ((state && state.drift && state.drift.items) || []).filter((d) => d.code !== 'kopia_unreachable');
const driftAway = () => ((state && state.drift && state.drift.items) || []).some((d) => d.code === 'kopia_unreachable');
const kopiaAway = () => (state && state.offsite && typeof state.offsite.unreachable_since === 'number' ? state.offsite.unreachable_since : 0);
const kopiaStuck = () => (state && state.kopia_writes && state.kopia_writes.state === 'stuck' && typeof state.kopia_writes.since === 'number' ? state.kopia_writes : null);

/** «Restart Kopia…» (engine 2.68): asked once more, the safe default «Cancel»; only while the page still says it takes nothing */
async function kopiaRestart() {
  if (!(await Office.freshState(ID))) return;
  if (!kopiaStuck()) { render(); return; }
  const name = (state.settings && state.settings.kopia_container) || 'kopia';
  const d = Office.dialog({
    title: T('writes.restart_title'),
    body: el('p', '', T('writes.restart_text', { name })),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('writes.restart_go'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.kopia_restart`, {});
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); if (j.error && j.error.key === 'kopia_restart_gone') load(true); return true; }
        if (j.state) state = j.state;
        Office.toast(T('writes.restarted', { name: j.name || name }));
        render();
        return true;
      } },
    ],
  });
  d.buttons[0].focus();           // safe default: Enter cancels
}

/** The Nextcloud data folders the last run found readable by others and still open now (agent backupNcOpen()); null: an older agent */
const ncOpen = () => (state && Array.isArray(state.nc_open) ? state.nc_open : []);
const ncOwner = (x) => `${x.user}:${x.group}`;

/** «Close the folder…»: on a fresh look, what changes - the folder's root only, owner and permissions before → after */
async function ncOpenClose(name) {
  if (!(await Office.freshState(ID))) return;
  const o = ncOpen().find((x) => x.name === name);
  if (!o) { Office.toast(Office.errorText({ key: 'nc_open_gone', params: { name } }, ID), true); render(); return; }
  const box = el('div');
  box.appendChild(el('p', '', T('nc_open.text', { name: o.name })));
  const ul = el('ul', 'shortlist');
  [[T('nc_open.folder'), o.path], [T('nc_open.owner'), `${ncOwner(o.now)} → ${ncOwner(o.after)}`], [T('nc_open.mode'), `${o.now.mode} → ${o.after.mode}`]].forEach(([k, v]) => {
    const li = el('li', '', k);
    li.appendChild(el('span', '', v));
    ul.appendChild(li);
  });
  box.appendChild(ul);
  // Unraid 7.4 leaves a share's root alone only when it belongs to the group users and to someone other than nobody
  box.appendChild(o.comes_back ? el('p', 'callout warn', T('nc_open.comes_back', { owner: ncOwner(o.after) })) : el('p', 'role', T('nc_open.stays')));
  const d = Office.dialog({
    title: T('nc_open.title', { name: o.name }),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('nc_open.go'), kind: '', act: async () => {
        const j = await Office.api.post(`${ID}.nc_open_close`, { name: o.name });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); load(true); return true; }
        if (j.state) state = j.state;
        Office.toast(T('nc_open.done', { path: j.path, owner: ncOwner(j.after), mode: j.after.mode }));
        render();
        return true;
      } },
    ],
  });
  d.buttons[0].focus();           // safe default: Enter cancels
}

async function unmount() {
  if (!(await Office.freshState(ID))) return;
  const j = await Office.api.post(`${ID}.unmount`, {});
  if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return; }
  if (j.state) state = j.state;
  Office.toast(T('unmounted'));
  render();
}

async function showLog(name, follow) {
  if (!name) return;
  const pre = el('pre', 'code', Office.t('common.loading'));
  const box = el('div');
  box.appendChild(pre);
  let timer = null;
  const fetchLog = async (first) => {
    const atEnd = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 30;
    const j = await Office.api.post(`${ID}.log`, { log: name });
    if (!j.ok) { pre.textContent = Office.errorText(j.error, ID); return; }
    pre.textContent = (j.cut ? T('log_cut') + '\n' : '') + j.text;
    if (first || atEnd) pre.scrollTop = pre.scrollHeight;
    if (follow && live()) timer = setTimeout(() => fetchLog(false), LIVE_POLL);
  };
  Office.dialog({ title: name, body: box, wide: 'log', onClose: () => clearTimeout(timer) });
  fetchLog(true);
}

// ------------------------------------------------------------------ setup assistant (#/backup/setup)
// setup.sh --plan looks at the server and writes its proposals (P = the
// settings.ini keys) with reasons; the user changes what he wants here, and
// setup.sh --apply checks and writes it — the same engine as in a terminal.
const SETUP_POLL = 2000;
const LIST_KEY = /\|(ignore|no_stop|known|skip|kopia_ignore|kopia_known|exclude_dataset|tar_exclude|folder)$/;
let setup = { plan: null, draft: null, status: null, run: null, applied: null, open: new Set(), retire: null, asked: false, focus: null,
  model: null, levels: {}, held: {}, deps: new Set(), locks: {}, itemKeep: {},
  depsOff: new Set(), depNote: new Map(),   // «… mitsichern» unticked by the user, and the word a click left on its row
  ownCfg: new Set(),                        // apps whose config folder goes into their own source (appCfgFolders())
  viaShare: new Set(),       // apps and VMs offsite inside their share's Kopia source, as saved (setupInitLevels()), as item keys
  choice: null,             // the default chosen on this page, not applied yet: {kind: auto | local | kopia, all, items}
  newItems: new Set(),       // what is new since the last setup (setupNewItems()), as item keys
  later: new Set(),          // … of it, what the user left open («Decide later», laterRead()): Apply sends nothing of it
  no: new Set(),             // … and what the user said «No, for good» to on this page (noSet())
  laterWas: {} };            // the notes of «Decide later» an answer on this page took away: {key: {was, now}}, the server hears of it with Apply (noteTake())
let setupTimer = null;

/**
 * A <details> of the setup the user opened or closed stays so: the setup page is drawn anew often (each poll while a
 * plan or an apply runs, the messenger's word with every answer of the agent) — kept per key for this page's life,
 * its default (open while no backup place is chosen, the messages open with errors or warnings) only until touched
 */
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

const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
const clone = (o) => JSON.parse(JSON.stringify(o || {}));
const dget = (k, d) => (setup.draft[k] !== undefined ? setup.draft[k] : d);
function dset(k, v) {
  if (v === undefined || v === null) delete setup.draft[k];
  else setup.draft[k] = v;
  if (!setup.trial) setupBar();
}

/**
 * A share where no snapshot is possible (the plan's method live: XFS or btrfs-less disks, a share over XFS and ZFS) is
 * backed up by nothing at «local snapshot» (engine 2.55: the setup proposes «off» there and warns share_no_snapshots).
 * shareLocal(): what «local» means for a share — the snapshot, or «not backed up» where none is possible.
 */
const shareNoSnap = (sh) => !!sh && sh.exists !== false && sh.method === 'live';
/**
 * A share's size in the plan in bytes (2.87.4: the plan's `bytes` — its whole GB, `gb`, called a share under 1 GB «0 B»):
 * null not measured, -1 when measuring ran out of time
 */
const shareBytes = (sh) => (Number.isInteger(sh.bytes) ? sh.bytes : sh.gb === null || sh.gb === undefined ? null : sh.gb < 0 ? -1 : sh.gb * 1073741824);
/** … in words: '' not measured */
const shareSize = (sh) => { const b = shareBytes(sh); return b === null ? '' : b < 0 ? '> ?' : fmt.size(b); };
/** What is here of a share to hold against its copy in Kopia: its files uncompressed (`logical`), null when it wasn't really measured */
const shareHere = (sh) => {
  const b = Number.isInteger(sh.logical) ? sh.logical : Number.isInteger(sh.bytes) ? sh.bytes : sh.gb > 0 ? sh.gb * 1073741824 : null;
  return b !== null && b < 0 ? null : b;           // measuring ran out of time (-1): not known
};
/** … of a VM: its disk files whole, a sparse one's holes too, as Kopia counts them */
const vmHere = (v) => (v.apparent > 0 ? v.apparent : Number.isInteger(v.bytes) ? v.bytes : null);
const shareLocal = (name) => (shareNoSnap(((setup.plan && setup.plan.shares) || []).find((sh) => sh.name === name)) ? 'off' : 'snapshot');

/** A fresh draft from the plan, with the apps' and VMs' levels read from it */
function setupDraftFromPlan() {
  setup.draft = clone(setup.plan.P);
  setup.itemKeep = {};
  setup.placeAuto = new Set();
  setup.placeWords = new Map();
  setup.under = new Map();
  if (!setup.plan.have_settings) {
    // a new setup sends nothing to Kopia unasked: every share starts local, the user picks what goes to Kopia
    Object.keys(setup.draft).forEach((k) => { if (/^share\|.+\|mode$/.test(k) && setup.draft[k] === 'kopia') setup.draft[k] = shareLocal(k.slice(6, -5)); });
    // … and the flash: its snapshot would go on with an old server's source (_flash), the new stick over the old one's copies
    if (setup.draft['flash|mode'] === 'snapshot' && oldSourceOf('flash', '_flash')) setup.draft['flash|mode'] = 'tar';
  } else {
    // a share new since the last setup goes to Kopia only when asked, like a new app or VM (the engine proposes «new»
    // as kopia): unasked, the backup place followed it to Kopia too (setupDerive()) - two changes nobody chose
    // (2026-10-19, a share added in Unraid). The default for new things («local + Kopia») still sends it (presetApplyNew())
    setupNewItems(setup.plan, setupSaved()).forEach((it) => {
      const k = /^share:(.+)$/.test(it) ? `share|${it.slice(6)}|mode` : null;
      if (k && setup.draft[k] === 'kopia') setup.draft[k] = shareLocal(it.slice(6));
    });
  }
  // a default chosen on this page and not applied yet - Apply stores it (only an engine that knows the key, 2.31)
  if (setup.choice && setup.plan.preset_new !== undefined) setup.draft['general|preset_new'] = setup.choice.kind;
  setup.model = setupModel(setup.plan);
  setup.later = laterRead();
  setupInitLevels();
  setupDerive();
  // new folders that no app or VM owns: proposed "only local" - Kopia only when the user says so (engine 2.21)
  waitingFolders().forEach((w) => { if (!w.owner && !isLater(waitKey(w)) && waitChoice(w) === null) waitSet(w, 'local'); });
  // a default chosen «for everything now»: its levels for what was there when it was chosen
  const c = setup.choice;
  if (c && c.all) presetApply(c.kind, c.items);
  // the default for what is new (engine 2.31, [general] preset_new) - on what the choice above didn't cover
  setup.newItems = setupNewItems(setup.plan, setupSaved());
  const covered = (k) => isLater(k) || !!(c && c.all && (!c.items || c.items.has(k)));
  presetApplyNew(presetNow(), new Set([...setup.newItems].filter((k) => !covered(k))));
  setupMigrated();
  setupDeclinedApply();                    // 1.60.1: what the user declined stays declined (the same value)
  // a new share or VM whose mode was declined before 2.0.4: nothing is sent for it either, it stays new
  setup.newItems.forEach((k) => {
    const [, of, name] = /^(share|vm):(.+)$/.exec(k) || [];
    if (!of || (of === 'share' && setup.locks[name]) || setup.draft[`${of}|${name}|mode`] !== undefined) return;
    setup.later.add(k);
    laterKeep(`${of}|${name}|`);
  });
  placeFollow();                           // 2.0.1: units saved for a partner, the backup place not - proposed, never saved unasked
  setup.base = clone(setup.draft);         // what the assistant proposes (with the default), before the user clicks
  setup.baseLevels = { ...setup.levels };
  setup.baseHeld = { ...setup.held };
  setup.baseUnder = new Map(setup.under);
  setup.baseViaShare = new Set(setup.viaShare);
  setup.baseOwnCfg = new Set(setup.ownCfg);
}

/**
 * The units the pairs sent up to 1.59 (the migration step partner-simple, plan.migrated {id: [unit…]} — only those
 * settings.ini lacks the partner line for): proposed at «local + partner» as the draft's proposal, the user applies.
 * Only a unit that can travel and is backed up; the place through general|partner_place
 */
function setupMigrated() {
  const plan = setup.plan;
  const mig = plan.migrated && typeof plan.migrated === 'object' ? plan.migrated : {};
  const ids = setupPartners().map((p) => p.id);
  const place = dget('general|dumps_share', '');
  Object.entries(mig).forEach(([id, units]) => {
    if (!ids.includes(id) || !Array.isArray(units)) return;
    units.forEach((u) => {
      let key = null;
      let ok = false;
      const m = /^(share|vm):(.+)$/.exec(String(u));
      if (u === 'place') { const row = plan.shares.find((x) => x.name === place); key = row ? 'general|partner_place' : null; ok = !!(row && row.partner_ok && dget(`share|${place}|mode`, 'off') !== 'off'); }
      else if (m && m[1] === 'share') { const row = plan.shares.find((x) => x.name === m[2]); key = row && row.name !== place ? `share|${m[2]}|partner` : null; ok = !!(row && row.partner_ok && dget(`share|${m[2]}|mode`, 'off') !== 'off'); }
      else if (m && m[1] === 'vm') { const v = (plan.vms || []).find((x) => x.name === m[2]); key = v ? `vm|${m[2]}|partner` : null; ok = !!(v && v.partner_ok && levelOf('vm:' + m[2]) > 0); }
      if (!key || !ok) return;
      const now = dget(key, []) || [];
      if (!now.includes(id)) dset(key, [...now, id]);
    });
  });
}

/**
 * A new plan came in (a tour, measuring, the setup opened again): the proposals are read anew, but what the
 * user chose and hasn't applied stays - a key the engine still proposes as before keeps the user's value (one
 * it proposes differently now takes the new proposal; of a list his part goes onto it, listKeep()), a level or hold picked
 * stays while the app or VM is there
 */
function setupDraftKeep() {
  const old = setup.draft && setup.base ? { draft: setup.draft, under: setup.under || new Map(), baseUnder: setup.baseUnder || new Map(), base: setup.base, levels: setup.levels, held: setup.held,
    baseLevels: setup.baseLevels || {}, baseHeld: setup.baseHeld || {}, deps: setup.deps, depsOff: setup.depsOff, depNote: setup.depNote,
    placeAuto: setup.placeAuto || new Set(), placeWords: placeWords(), viaShare: setup.viaShare, baseViaShare: setup.baseViaShare || new Set(), ownCfg: setup.ownCfg, baseOwnCfg: setup.baseOwnCfg || new Set() } : null;
  setupDraftFromPlan();
  if (!old) return;
  const keys = new Set([...Object.keys(old.base), ...Object.keys(old.draft)]);
  let kept = 0;
  // a share's mode an app or VM had set (setup.under): from its level again below, or not at all - left open, it raises nothing. What the
  // user had set there himself stays beneath it (N3)
  const under = (all, k) => all.get((/^share\|(.+)\|mode$/.exec(k) || [])[1]);
  const his = (all, of, k) => { const u = under(all, k); return u ? u.own : of[k]; };
  keys.forEach((k) => {
    if (under(old.under, k)) {
      const [first, mine] = [his(old.baseUnder, old.base, k), under(old.under, k).own];
      if (same(first, mine) || !same(first, his(setup.baseUnder, setup.base, k))) return;
      setup.under.delete(k.slice(6, -5));
      if (mine === undefined) delete setup.draft[k];
      else setup.draft[k] = mine;
      kept++;
      return;
    }
    if (same(old.base[k], old.draft[k])) return;
    const three = [old.base[k], old.draft[k], setup.base[k]];
    if (three.some(Array.isArray) && three.every((v) => v === undefined || Array.isArray(v))) {
      const next = listKeep(k, ...three);
      if (same(asSet(k, next), asSet(k, setup.base[k] || []))) return;
      if (!next.length && old.draft[k] === undefined) delete setup.draft[k];
      else setup.draft[k] = next;
    } else if (!same(old.base[k], setup.base[k])) return;
    else if (old.draft[k] === undefined) delete setup.draft[k];
    else setup.draft[k] = old.draft[k];
    kept++;
  });
  // the place: the clicks count partner by partner, whatever is proposed now (a pair made anew keeps its forerunner's)
  old.placeAuto.forEach((id) => { if ((setup.draft[PLACE_KEY] || []).includes(id)) setup.placeAuto.add(id); });
  old.placeWords.forEach((on, id) => placeWords().set(pairNow(id), on));
  placeFollow();
  Object.keys(old.levels).forEach((k) => {
    if (old.levels[k] !== old.baseLevels[k] && k in setup.levels && !isLater(k)) { setup.levels[k] = old.levels[k]; kept++; }
  });
  Object.keys(old.held).forEach((k) => {
    if (old.held[k] !== old.baseHeld[k] && k in setup.held) { setup.held[k] = old.held[k]; kept++; }
  });
  // an app or VM whose level was clicked (a source of its own from then on) stays so
  old.baseViaShare.forEach((k) => { if (!old.viaShare.has(k) && setup.viaShare.delete(k)) kept++; });
  // the «… mitsichern» boxes clicked: kept while that app still uses that share
  const there = new Set(setup.model.apps.flatMap((a) => a.deps.map((d) => `${a.id}|${d.share}`)));
  old.deps.forEach((k) => { if (there.has(k)) { setup.deps.add(k); kept++; } });
  old.depsOff.forEach((k) => { if (there.has(k)) setup.depsOff.add(k); });
  old.depNote.forEach((v, k) => { if (there.has(k)) setup.depNote.set(k, v); });
  // an app's config folder taken into its own source by a click, or let go by one: kept while the app is there
  const apps = new Set(setup.model.apps.map((a) => a.id));
  old.ownCfg.forEach((id) => { if (!old.baseOwnCfg.has(id) && apps.has(id) && !setup.ownCfg.has(id)) { setup.ownCfg.add(id); kept++; } });
  old.baseOwnCfg.forEach((id) => { if (!old.ownCfg.has(id) && setup.ownCfg.delete(id)) kept++; });
  if (kept) setupDerive();
}

/**
 * The user's part of a list - what he added to the proposal and took out of it - on the new proposal (2.0.4: a list was kept or dropped
 * as a whole. One «Leave out» changes what is proposed for its share's rules, and the exception typed there a minute before was
 * gone: the folder went off the premises). Not his part: a rule or record of a folder an app, a VM or an open folder stands for
 * (its level says it, setupDerive()), and a partner that is no more.
 */
function listKeep(k, was, mine, now) {
  const share = (/^share\|(.+)\|kopia_(?:ignore|known)$/.exec(k) || [])[1];
  const owned = share === undefined ? new Set() : new Set([...setup.model.apps.flatMap((a) => a.folders.concat(appFoldersAll(a))), ...setup.model.vms.flatMap((x) => x.folders)]
    .filter((f) => f.share === share).map((f) => f.dir).concat(waitingFolders().filter((w) => w.share === share && isLater(waitKey(w))).map((w) => w.dir))
    .flatMap((d) => [`/${d}/`, `/${ruleName(d)}/`]));
  const partners = UNIT_PARTNER_KEY.test(k) ? new Set(setupPartners().map((p) => p.id)) : null;
  const his = (l) => (partners ? (l || []).map(pairNow).filter((id) => partners.has(id)) : (l || []).filter((x) => !owned.has(x)));
  const [a, b] = [his(was), his(mine)];
  const rest = (now || []).filter((x) => b.includes(x) || !a.includes(x));
  return [...rest, ...b.filter((x) => !a.includes(x) && !rest.includes(x))];
}

/** Keys whose values differ between two sets of settings (nothing and empty count the same) */
const empty = (v) => v === undefined || v === null || v === '' || (Array.isArray(v) && !v.length);
// lists that are sets: their order is Docker's of the moment (it changes when a container is made anew) — never a change
// in itself (2026-10-09: «2 Änderungen» every time he opened the setup, the same containers in another order)
const SET_KEYS = /^docker\|(no_stop|known|skip)$/;
const asSet = (k, v) => (SET_KEYS.test(k) && Array.isArray(v) ? [...v].map(String).sort() : v);
function diffKeys(a, b) {
  return [...new Set([...Object.keys(a), ...Object.keys(b)])]
    .filter((k) => !same(asSet(k, a[k]), asSet(k, b[k])) && !(empty(a[k]) && empty(b[k]))).sort();
}

/**
 * What settings.ini says today, key by key. It leaves out empty lists and defaults: a key
 * missing in a section it has means the plan's value; a whole section it lacks is new.
 */
function setupSaved() {
  const O = setup.plan.O || {};
  const P = setup.plan.P || {};
  const section = (k) => k.slice(0, k.lastIndexOf('|'));
  const have = new Set(Object.keys(O).map(section));
  const saved = {};
  // a share's id and locations the engine writes itself from what it finds - not a decision of the user's
  Object.keys(O).forEach((k) => { if (!/^share\|.+\|(id|locations)$/.test(k)) saved[k] = O[k]; });
  // kopia_known (engine 2.21) missing means "not recorded yet" - recording it is a change Apply makes
  Object.keys(P).forEach((k) => { if (!(k in O) && have.has(section(k)) && !/\|kopia_known$/.test(k)) saved[k] = P[k]; });
  // … but what it proposes for an app left open is nothing saved (setup.sh leaves empty lists out): these lines go without it (setupDerive())
  const open = new Set((setup.model ? setup.model.apps : []).flatMap((a) => (isLater('app:' + a.id) ? newCts(a) : [])));
  ['docker|no_stop', 'docker|skip'].forEach((k) => { if (!(k in O) && Array.isArray(saved[k])) saved[k] = saved[k].filter((n) => !open.has(n)); });
  // a key with a default of the engine's own: missing means that default, whatever the plan proposes (asleep_pools
  // missing = wake - a plan's «skip» must show as a change, not as what is saved)
  Object.entries(ENGINE_DEFAULTS).forEach(([k, v]) => { if (!(k in O) && (k in P || k in saved)) saved[k] = v; });
  // a share's method missing is auto (the engine writes only live): a new share's «auto» is nothing Apply writes
  Object.keys(P).forEach((k) => { if (/^share\|.+\|method$/.test(k) && !(k in O) && !(k in saved)) saved[k] = 'auto'; });
  // a partner's address and port: the run takes them from the Team Lead's pairs (engine 2.72) — the plan's — so a
  // changed address there («Change the address…») is nothing Apply would change (settings.ini's copy follows any Apply)
  Object.keys(P).forEach((k) => { if (/^partner\|[0-9a-f]{8}\|(address|port)$/.test(k) && k in O && P[k] !== undefined) saved[k] = P[k]; });
  return saved;
}

/** What the engine takes when settings.ini leaves a key out (setup.sh / lib/common.sh apply_settings()) */
const ENGINE_DEFAULTS = { 'general|asleep_pools': 'wake', 'general|preset_new': 'auto' };

/**
 * Keys Apply sends only when the user chose them on this page (2026-10-08 on a large server: its «skip» since the day
 * before went back to «wake» at an Apply that never listed it). The draft carries every key of the plan it was made
 * from; a page whose plan is older than settings.ini - a second tab, the same tab left open - would otherwise send the
 * old plan's value back, and the dialog, comparing with that plan's settings, could not see it. Left out, setup.sh
 * keeps what settings.ini says now. That holds for the general keys and the shares' only: of the apps ([app]), the dumps,
 * the Nextclouds and the VMs' own Kopia sources setup.sh writes what is sent and nothing else (decisions_load() drops their
 * lines first) - never leave one of those out here; what Apply takes out on purpose is named (setupDropped()).
 */
const ONLY_CHOSEN = ['general|asleep_pools'];

/** The [app] sections of settings.ini whose app is gone (engine 2.40, the plan's apps[] marked gone): Apply removes them */
const goneApps = (plan) => ((plan && Array.isArray(plan.apps)) ? plan.apps : []).filter((a) => a && a.gone && typeof a.name === 'string' && a.name !== '');
/** Is this key one of a gone app's section? */
const goneAppKey = (k, plan) => goneApps(plan).some((a) => k.startsWith(`app|${a.name}|`));
/** The [share] sections Apply removes: a share that no longer exists, or one renamed (its settings went to the new name) -
 *  setup.sh writes no section for them, whatever is sent (2026-10-19: removed without a word in the dialog) */
const goneShares = (plan) => ((plan && Array.isArray(plan.shares)) ? plan.shares : [])
  .filter((sh) => sh && (sh.why === 'gone' || sh.why === 'renamed_to') && typeof sh.name === 'string' && sh.name !== '');
/** Is this key one of a gone share's section? */
const goneShareKey = (k, plan) => goneShares(plan).some((sh) => k.startsWith(`share|${sh.name}|`));

/** The decisions Apply sends: the draft, without the keys of ONLY_CHOSEN the user didn't choose here, never a gone app's */
function setupDecisions() {
  const out = { ...setup.draft, _retire_sources: retireOn(setup.plan) ? 'yes' : 'no' };
  const base = setup.base || setup.plan.P || {};
  ONLY_CHOSEN.forEach((k) => { if (same(base[k], setup.draft[k])) delete out[k]; });
  Object.keys(out).forEach((k) => { if (goneAppKey(k, setup.plan)) delete out[k]; });
  if (PLACE_KEY in out) out[PLACE_KEY] = placeGoesTo(setup.plan).map((p) => p.id);      // the list the review names, nothing else
  return out;
}

/**
 * The saved lines Apply takes out on purpose (2.0.4: an app or VM set lower, its dump no longer wanted): only those the dialog shows as
 * going (`shown`, setupShown()) - the agent refuses decisions that lack any other one (backupSetupMissing()). Never a line the
 * plan no longer carries (a gone app's, a gone container's): should it be back since, the agent says so
 */
function setupDropped(sent = setupDecisions(), shown = setupShown().shown) {
  const P = setup.plan.P || {};
  return Object.keys(setup.plan.O || {}).filter((k) => /^(dump|nextcloud|app|vm)\|/.test(k) && k in P && !(k in sent) && shown.has(k)).sort();
}

const APPLY_LINES = 80;          // so many changes in the dialog, the rest counted - a line that goes is always among them
/**
 * The changes the dialog lists one by one: {rows: the keys in their order, more: how many it only counts, shown: every key it speaks
 * of}. What is new on the server stands in its own group below, with its proposal (the owner, 2026-10-12: a new share was in both) - but a
 * saved line that goes is said here, whoever it belongs to: a stack whose containers all got new names counts as new, and its
 * saved offsite copy would have ended without a word (2.0.4)
 */
function setupShown() {
  const { saved, view, items } = setupChangeItems();
  const news = setupNewRows();
  const goes = (k) => !empty(saved[k]) && empty(view[k]);
  const ownOf = (k) => !goes(k) && !!(news.find((r) => r.own && k.startsWith(r.own)) || newOnly(k, saved[k], view[k]));
  // the lines that go first, then the settings for the whole backup - never lost among 80 share lines
  const rank = (k) => (goes(k) ? 0 : k.startsWith('general|') ? 1 : 2);
  // a unit no partner gets any more: «→ removed» under «To partners» (partnerApplyLines()) - only a unit that group can name
  const named = (k) => { const [of, name] = k.split('|'); const u = k === PLACE_KEY ? 'place' : `${of}:${name}`; return (setup.plan.partners || []).some((p) => partnerUnits(saved, p.id).includes(u)); };
  const all = items.filter((x) => (x.kind === 'key' && !ownOf(x.id)) || (x.kind === 'unit' && goes(x.id) && !named(x.id))).map((x) => x.id).sort((a, b) => rank(a) - rank(b));
  const rows = all.slice(0, Math.max(APPLY_LINES, all.filter(goes).length));
  const shown = new Set([...rows, ...items.filter((x) => x.kind === 'unit' && goes(x.id) && named(x.id)).map((x) => x.id)]);
  return { rows, more: all.length - rows.length, shown, ownOf };
}

/**
 * What the apply dialog lists: against the saved settings, the values Apply really sends (a key it leaves out
 * stays as saved) - every `general|…` among them in words (changeLabel(), valueText())
 */
function setupApplyChanges(saved) {
  const sent = setupDecisions();
  const view = { ...setup.draft };
  ONLY_CHOSEN.forEach((k) => { if (!(k in sent)) { if (saved[k] === undefined) delete view[k]; else view[k] = saved[k]; } });
  if (PLACE_KEY in sent) view[PLACE_KEY] = sent[PLACE_KEY];
  Object.keys(view).forEach((k) => { if (goneAppKey(k, setup.plan) || goneShareKey(k, setup.plan)) delete view[k]; });
  return { view, keys: setupChanges(saved, view) };
}

/**
 * The apply dialog's mark (1.60.1, a user: one look throughout the list): + something comes, − something goes - a gone
 * app or partnership, a list's members, what is new on the server. Its word for a screen reader (setup.mark_*); a value
 * that changes stays «old → new» without one
 */
function diffMark(kind) {
  const b = el('b', `bk-diff ${kind}`, kind === 'add' ? '+' : '−');
  b.setAttribute('role', 'img');
  b.setAttribute('aria-label', T(kind === 'add' ? 'setup.mark_add' : 'setup.mark_gone'));
  b.title = T(kind === 'add' ? 'setup.mark_add' : 'setup.mark_gone');
  return b;
}

/** A list's change in the apply dialog: only what comes and what goes («+ drop · − Grafana», marked), not both lists
 * whole (2026-10-09: «wenn ich immer alles sehe, sehe ich nicht, welche 2 Apps geändert wurden»); order alone is none.
 * Nodes and text for append() */
function listChangeText(was, is) {
  const a = was.map(String);
  const b = is.map(String);
  const add = b.filter((x) => !a.includes(x));
  const gone = a.filter((x) => !b.includes(x));
  const parts = [];
  if (add.length) parts.push([diffMark('add'), ' ' + add.join(', ')]);
  if (gone.length) parts.push([diffMark('gone'), ' ' + gone.join(', ')]);
  return parts.length ? parts.flatMap((x, i) => (i ? [' · ', ...x] : x)) : [T('setup.list_order')];
}

/** What Apply changes against the saved settings: the differences, and a share's first record of its folders (even none) */
function setupChanges(saved, draft) {
  const keys = new Set(diffKeys(saved, draft));
  Object.keys(draft).forEach((k) => { if (/\|kopia_known$/.test(k) && saved[k] === undefined && draft[k] !== undefined) keys.add(k); });
  return [...keys].sort();
}

/** What the server boots from, as it really is: a USB stick or a boot pool (Unraid 7.3+, licence on the TPM) */
const flashLabel = (plan) => (plan.flash && plan.flash.dataset
  ? T('setup.g_flash_pool', { pool: plan.flash.dataset.split('/')[0] }) : T('setup.g_flash'));

/** How many shares go where, for the reception; one with a copy at a partner is never «only local» (2.0.4) */
function sharesFact() {
  const shares = state.shares || [];
  const off = shares.filter((s) => s.mode === 'off').length;
  const local = shares.filter((s) => s.mode === 'snapshot');
  const there = local.filter((s) => rowProt(s.flash ? 'flash' : 'share:' + s.name, 'local').partners.length).length;
  const kopia = nOf('shares', shares.filter((s) => s.mode === 'kopia').length);
  return there ? T('fact.shares_partner', { kopia, partner: there, local: local.length - there, off }) : T('fact.shares', { kopia, local: local.length, off });
}
/** The summary's word for a level: «local only» not while «To <partner>» stands below it (2.0.4) */
const sumLevel = (l) => T('setup.sum_level.' + (l === 1 && setupPartners().some((p) => partnerUnits(setup.draft, p.id).length) ? '1_partner' : l));

/** In words: what is backed up how (for a new setup instead of a list of differences) */
function setupSummary() {
  const m = setup.model;
  const groups = [0, 1, 2].map(() => ({ vms: [], apps: [], shares: [] }));     // not, local, local + Kopia
  m.vms.forEach((x) => groups[levelOf('vm:' + x.name)].vms.push(x.name));
  m.apps.forEach((a) => {
    const l = levelOf('app:' + a.id);
    groups[l].apps.push(l > 0 && setup.held[a.id] === 'run' ? `${a.name} ${T('setup.sum_running')}` : a.name);
  });
  setup.plan.shares.filter((x) => x.exists).forEach((x) => {
    groups[Math.max(0, LV.indexOf(dget(`share|${x.name}|mode`, 'off')))].shares.push(x.name);
  });
  const ul = el('ul', 'shortlist');
  [2, 1, 0].forEach((l) => {
    if (l === 2 && !kopiaCopies()) return;
    ['vms', 'apps', 'shares'].forEach((kind) => {
      if (!groups[l][kind].length) return;
      const li = el('li', '', `${sumLevel(l)} · ${T('setup.sum_' + kind)}`);
      li.appendChild(el('span', '', groups[l][kind].join(', ')));
      ul.appendChild(li);
    });
  });
  const li = el('li', '', flashLabel(setup.plan));
  li.appendChild(el('span', '', T('setup.flash.' + dget('flash|mode', 'off'))));
  ul.appendChild(li);
  return ul;
}

/** What Apply really changes in settings.ini (as its dialog lists it), split: `yours` the keys the user touched here,
    `mine` the rest — proposals of Mr. Backupsy's, each one the user can leave out in the dialog (setupDecline()) */
const UNIT_PARTNER_KEY = /^(share\|.+\|partner|vm\|.+\|partner|app\|.+\|partner|general\|partner_place)$/;

/**
 * What Apply changes, as the bar and the dialog both count it (1.60.1, a user: the bar said «9 changes», the dialog showed
 * two partnership rows and a unit): a key each, but a gone app's section once (engine 2.40), a [partner] section once
 * per partner (partnerSectionRows()), a unit's partner line once per unit (the dialog's «To <partner>» group).
 * An old server's source this Apply goes on with is one change too, until a backup ran here («goes on offsite», never
 * «own Kopia source: none → yes» - the tester of 1.99.9).
 * {saved, view, keys, items: [{id, kind: key|app_gone|share_gone|partner|unit|goes_on, keys, yours, what}]} - yours: the user touched one of its keys
 */
function setupChangeItems() {
  const saved = setupSaved();
  const { view, keys } = setupApplyChanges(saved);
  const touched = new Set(setupEdits());
  const groups = new Map();
  const goes = new Map();
  if (noRunYet()) {
    oldServerSources(setup.plan).filter(sourceTakenOver).forEach((o) => {
      // an app or VM by its real name here (its source carries the engine's safe one, safeName())
      const names = oldUnitsHere(o).map((x) => x.name);
      const ons = o.kind === 'share' ? [`share|${o.name}|mode`] : o.kind === 'flash' ? ['flash|mode'] : (names.length ? names : [o.name]).map((n) => `${o.kind}|${n}|kopia`);
      ons.filter((on) => touched.has(on) && keys.includes(on)).forEach((on) => {
        [on, ...(on.endsWith('|kopia') ? [on.replace(/kopia$/, 'folder')] : [])].forEach((k) => goes.set(k, o));
      });
    });
  }
  keys.forEach((k) => {
    const p = k.split('|');
    const [id, kind] = goes.has(k) ? [`goes|${goes.get(k).source}`, 'goes_on'] : goneAppKey(k, setup.plan) ? [`app|${p[1]}|`, 'app_gone'] : goneShareKey(k, setup.plan) ? [`share|${p[1]}|`, 'share_gone'] : p[0] === 'partner' ? [`partner|${p[1]}|`, 'partner']
      : UNIT_PARTNER_KEY.test(k) ? [k, 'unit'] : [k, 'key'];
    if (!groups.has(id)) groups.set(id, { id, kind, keys: [] });
    groups.get(id).keys.push(k);
    if (goes.has(k)) groups.get(id).what = oldWhat(goes.get(k));
  });
  const items = [...groups.values()].map((g) => ({ ...g, yours: g.keys.some((k) => touched.has(k)) }));
  // the backup place kept here for a partner (or no longer): stored with Apply too, though its list stays as it is
  if (!groups.has(PLACE_KEY) && !same(placeLocal(), placeStored())) items.push({ id: `${PLACE_KEY}|kept`, kind: 'place', keys: [], yours: true });
  return { saved, view, keys, items };
}

function setupSplit() {
  const { items } = setupChangeItems();
  return { yours: items.filter((x) => x.yours).map((x) => x.id), mine: items.filter((x) => !x.yours).map((x) => x.id) };
}

/** «Leave out»: a proposal of mine back to what settings.ini says now (2026-10-10: no way to apply his change
    without my proposal) — in the draft only; Apply then sends the saved value, the next plan may propose it again */
function setupDecline(k) {
  if (k.startsWith('partner|')) return;          // a [partner] section mirrors the Team Lead's pairs - never left out
  if (k === PLACE_KEY) { placeSet(partnerListOf(k).filter((id) => !placeSaved().includes(id)), false); return; }      // stored with Apply
  const proposed = setup.draft[k];
  const saved = setupSaved();
  // what a new thing under «New on the server» puts into this list goes with that row, not with this one (2.0.4)
  const mine = Array.isArray(proposed) ? newParts(k, saved[k], proposed) : [];
  if (saved[k] === undefined && !mine.length) delete setup.draft[k];
  else setup.draft[k] = Array.isArray(saved[k]) || mine.length ? [...(saved[k] || []), ...mine] : saved[k];
  if (setup.base) setup.base[k] = setup.draft[k];
  declineKeep(k, proposed === undefined ? null : mine.length ? proposed.filter((x) => !mine.includes(x)) : proposed);
}

// ---- «Decide later» (2.0.4) ----------------------------------------------------------------------------------------------
// Found on a real server: one new share to take in, everything else to be left as it is - the dialog had «Leave out» on its
// proposals, but the same things stood on under «New on the server», and Apply took them in. A new thing left open keeps
// nothing in the draft that settings.ini doesn't have (no section, not among the known containers, no rule for its folder),
// raises no share, and setup.sh leaves it new (engine 2.99.12) - so the overview goes on saying that it waits. Kept with the
// thing's own key in declined.json (share|<name>|decide_later …; for an app the containers it was said of, for a share's new
// folders their names): it ends with the thing (the agent's backupDeclineForget()), with a click on its row in the steps, or
// when something else of that app is new
const LATER = 'decide_later';
const LATER_DIRS = 'folders_later';
const isLater = (key) => !!setup.later && setup.later.has(key);
/**
 * Declined up to 2.0.3, when a new container was in the list proposed for [docker] known, no_stop or skip and «Leave out» left out
 * the whole list: the names it was said of. Since 2.0.4 a list's own «Leave out» never speaks of a new container (setupDecline())
 */
const saidNo = (k) => { const v = (((setup.plan && setup.plan.declined) || {})[k] || {}).value; const had = ((setup.plan && setup.plan.O) || {})[k] || []; return Array.isArray(v) ? v.filter((n) => !had.includes(n)) : []; };
const waitKey = (w) => `wait:${w.share}/${w.dir}`;
/** The containers of an app that are new: all of a new app, the ones that came to a known one */
const newCts = (a) => (a.isNew ? a.members : a.newMembers);
/** … and the ones the draft speaks for: without those left open */
const decidedCts = (a) => (isLater('app:' + a.id) ? a.members.filter((n) => !newCts(a).includes(n)) : a.members);
/** What was left open, of what the plan still calls new */
function laterRead() {
  const out = new Set();
  const plan = setup.plan;
  if (!plan.have_settings) return out;
  const said = (k) => ((plan.declined || {})[k] || {}).value;
  const news = setupNewItems(plan, setupSaved());
  const old = saidNo('docker|known');           // … also what 2.0.3 left out of the containers it knows: still new, still open
  setup.model.apps.forEach((a) => { const v = said(`app|${a.name}|${LATER}`); if (newCts(a).length && [v, old].some((l) => Array.isArray(l) && newCts(a).every((n) => l.includes(n)))) out.add('app:' + a.id); });
  setup.model.vms.forEach((x) => { if (x.isNew && said(`vm|${x.name}|${LATER}`)) out.add('vm:' + x.name); });
  (plan.shares || []).forEach((sh) => {
    if (news.has('share:' + sh.name) && said(`share|${sh.name}|${LATER}`)) out.add('share:' + sh.name);
    const dirs = said(`share|${sh.name}|${LATER_DIRS}`);
    if (Array.isArray(dirs)) (sh.waiting || []).forEach((w) => { if (dirs.includes(w.dir)) out.add(`wait:${sh.name}/${w.dir}`); });
  });
  return out;
}
/** One new thing left open, or taken up again: remembered, the draft made anew (the user's other choices stay) */
function laterSet(key, on) {
  laterPut(key, on);
  setupDraftKeep();
}
/**
 * A note an answer on this page takes away or shortens (`value` undefined: all of it). On this page only: the server drops it once the
 * engine wrote the Apply that carries the answer (laterAnswers(), the agent's backupAnsweredSettle()) - the tab closed or the Apply
 * refused, it is open as before, with its day and the reminder it had (K25)
 */
function noteTake(k, value) {
  const all = { ...(setup.plan.declined || {}) };
  const was = (setup.laterWas[k] || {}).was || all[k];
  if (!was) return;
  setup.laterWas[k] = { was, now: value };
  delete all[k];
  if (value !== undefined) all[k] = { ...was, value };
  setup.plan.declined = all;
}
/** A note made on this page: told to the server at once, together with what an answer here has taken off it meanwhile */
function notePut(k, value) {
  const had = setup.laterWas[k];
  if (!had) { declineKeep(k, value); return; }
  const list = Array.isArray(value) && Array.isArray(had.was.value);
  const whole = list ? [...had.was.value, ...value.filter((x) => !had.was.value.includes(x))] : value;
  const more = !same(whole, had.was.value);
  if (more) declineKeep(k, whole);
  const was = more ? setup.plan.declined[k] : had.was;
  if (list ? whole.every((x) => value.includes(x)) : same(value, whole)) { delete setup.laterWas[k]; setup.plan.declined = { ...(setup.plan.declined || {}), [k]: was }; return; }
  setup.laterWas[k] = { was, now: value };
  setup.plan.declined = { ...(setup.plan.declined || {}), [k]: { ...was, value } };
}
/** «Discard»: what was open before is open again, as it was; what was put there since stays */
function laterBack() {
  const back = setup.laterWas;
  setup.laterWas = {};
  setup.plan.declined = { ...(setup.plan.declined || {}), ...Object.fromEntries(Object.entries(back).map(([k, x]) => [k, x.was])) };
}
/** A new plan brings the server's notes: this page's answers go on top; a note that is gone there needs none */
function laterOver(plan) {
  const all = { ...(plan.declined || {}) };
  Object.entries(setup.laterWas).forEach(([k, { now }]) => {
    if (!all[k]) { delete setup.laterWas[k]; return; }
    setup.laterWas[k].was = all[k];
    if (now === undefined) delete all[k]; else all[k] = { ...all[k], value: now };
  });
  plan.declined = all;
  return plan;
}
/** What Apply tells the agent of them: key → what stays open of it, null for none of it */
const laterAnswers = () => Object.fromEntries(Object.entries(setup.laterWas).map(([k, { now }]) => [k, now === undefined ? null : now]));
/** The engine wrote it: the answers are in settings.ini, nothing is pending on this page */
function laterDone() {
  setup.no.clear();
  setup.laterWas = {};
}
function laterPut(key, on) {
  const of = key.slice(0, key.indexOf(':'));
  const name = key.slice(of.length + 1);
  if (on) setup.later.add(key); else setup.later.delete(key);
  if (of === 'wait') {
    const share = name.slice(0, name.indexOf('/'));
    const dirs = [...setup.later].filter((k) => k.startsWith(`wait:${share}/`)).map((k) => k.slice(6 + share.length)).sort();
    (on ? notePut : noteTake)(`share|${share}|${LATER_DIRS}`, dirs.length ? dirs : undefined);
    return;
  }
  const app = of === 'app' ? setup.model.apps.find((a) => a.id === name) : null;
  if (of === 'app' && !app) return;
  const k = `${of}|${app ? app.name : name}|`;
  if (on) { notePut(k + LATER, app ? newCts(app) : 'yes'); return; }
  // decided after all - also a single «Leave out» said of a new thing's own keys
  Object.keys(setup.plan.declined || {}).filter((x) => (app && !app.isNew ? x === k + LATER : x.startsWith(k) && !x.endsWith('|' + LATER_DIRS))).forEach((x) => noteTake(x));
  // … and its containers in the lists 2.0.3 left out as a whole; another one's name in them holds on
  if (app) ['docker|known', 'docker|no_stop', 'docker|skip'].filter((x) => saidNo(x).some((n) => newCts(app).includes(n))).forEach((x) => {
    const left = setup.plan.declined[x].value.filter((n) => !newCts(app).includes(n));
    noteTake(x, saidNo(x).some((n) => left.includes(n)) ? left : undefined);
  });
}
/** Everything decided after all (a default chosen for it) */
const laterClear = () => { [...setup.later].forEach((k) => laterPut(k, false)); setup.no.clear(); };

// ---- «No, for good» (K23, 2.1.1): «Leave out» on a new thing was read as «don't back it up», and it came back for ever. It is what the
// steps have for it already - an app or a VM at «off» (known from then on, not held, no package), a share not backed up, a folder a rule of its
// share keeps from the targets -, so with Apply it is new no more. setup.no: which rows say so on this page, nothing is remembered of it
/** Can this app be answered with no? A new one; of a known one's new container only while the app is off anyway: its level is the whole app's */
const noForApp = (a) => a.isNew || (decidedCts(a).length > 0 && a.members.filter((n) => !newCts(a).includes(n)).every((n) => ((setup.plan.O || {})['docker|skip'] || []).includes(n)));
/** What the draft has for it is a no */
function isOut(key) {
  const name = key.slice(key.indexOf(':') + 1);
  if (key.startsWith('share:')) return dget(`share|${name}|mode`, 'off') === 'off';
  if (!key.startsWith('wait:')) return levelOf(key) === 0;
  const w = waitingFolders().find((x) => waitKey(x) === key);
  return !w || waitChoice(w) === 'local';
}
const saidOut = (key) => setup.no.has(key) && !isLater(key) && isOut(key);
/** The draft's partner list of a new thing (a folder has none) */
function noPartnerKey(key) {
  const name = key.slice(key.indexOf(':') + 1);
  if (key.startsWith('wait:')) return null;
  const a = key.startsWith('app:') ? setup.model.apps.find((x) => x.id === name) : null;
  if (a) { const ap = appPartner(a, setup.plan); return ap.own ? ap.key : null; }
  return `${key.slice(0, key.indexOf(':'))}|${name}|partner`;
}
/** One new thing: no, for good - in the draft, Apply makes it so */
function noSet(key) {
  if (isLater(key)) laterSet(key, false);
  setup.no.add(key);
  const name = key.slice(key.indexOf(':') + 1);
  const pk = noPartnerKey(key);
  if (pk && partnerListOf(pk).length) partnerListSet(pk, false);
  if (key.startsWith('share:')) dset(`share|${name}|mode`, 'off');
  else if (key.startsWith('wait:')) waitingFolders().filter((w) => waitKey(w) === key).forEach((w) => waitSet(w, 'local'));
  else { setup.levels[key] = 0; setup.viaShare.delete(key); }
  setupDerive();
  setupDraftKeep();
}
/** … taken back: as proposed */
function noUndo(key) {
  setup.no.delete(key);
  const name = key.slice(key.indexOf(':') + 1);
  const pk = noPartnerKey(key);
  if (pk) dset(pk, clone(setup.base[pk]));
  if (key.startsWith('share:')) dset(`share|${name}|mode`, setup.base[`share|${name}|mode`]);
  else if (key.startsWith('wait:')) waitingFolders().filter((w) => waitKey(w) === key).forEach((w) => waitSet(w, waitChoice(w, setup.base) || 'local'));
  else {
    setup.levels[key] = setup.baseLevels[key] ?? 0;
    if ((setup.baseViaShare || new Set()).has(key)) setup.viaShare.add(key);
    if (key.startsWith('vm:')) ['mode', 'prepare'].forEach((x) => dset(`vm|${name}|${x}`, setup.base[`vm|${name}|${x}`]));
  }
  setupDerive();
  setupDraftKeep();
}
/** The new things one «no» for all can be said to: not an app that is backed up and got one more container, not a folder that goes with its app - and never what the user set by hand */
const noRows = (fits = () => true) => setupNewRows().filter((x) => x.key && !x.owned && !x.no && !x.hand && x.noable && fits(x));
/**
 * No to every new thing the list takes in: the apps and VMs first - a share one of them lies in, and its folder, are theirs until then.
 * `fits`: which rows - the ones left open are only answered by a button that stands over them (K25)
 */
function noAll(fits = (x) => !x.later) {
  for (let i = 0; i < 3; i++) {
    const keys = new Set(noRows(fits).map((x) => x.key));
    if (!keys.size) return;
    const first = [...keys].filter((k) => /^(app|vm):/.test(k));
    (first.length ? first : [...keys]).forEach(noSet);
  }
}
/** «off» in words: with its files in the snapshot of a share that has one (its own dataset or a VM's own: nothing is known here) */
function outWord(key) {
  const name = key.slice(key.indexOf(':') + 1);
  const a = key.startsWith('app:') ? setup.model.apps.find((x) => x.id === name) : null;
  const x = key.startsWith('vm:') ? setup.model.vms.find((v) => v.name === name) : null;
  const folders = a && !appPartner(a, setup.plan).own ? a.folders : x && !x.own ? x.folders : [];
  return T(folders.length && folders.every((f) => dget(`share|${f.share}|mode`, 'off') !== 'off' && !shareNoSnap(setup.plan.shares.find((sh) => sh.name === f.share) || {})) ? 'setup.no_in_snap' : 'setup.level.0');
}
/** The draft's keys of a thing left open: as settings.ini has them (mostly: none) */
function laterKeep(prefix) {
  const O = setup.plan.O || {};
  new Set([...Object.keys(setup.draft), ...Object.keys(O)]).forEach((k) => { if (k.startsWith(prefix) && !same(setup.draft[k], O[k])) dset(k, Array.isArray(O[k]) ? [...O[k]] : O[k]); });
}
/** A folder of a known app only its new, still open containers use */
const openOnly = (a, f) => isLater('app:' + a.id) && decidedCts(a).length > 0 && f.by.length > 0 && f.by.every((n) => newCts(a).includes(n));
/** The folders that belong only to what was left open: {key, share, dir} - no level speaks for them */
function openFolders() {
  const O = setup.plan.O || {};
  const m = setup.model;
  const own = (kind, name) => String(O[`${kind}|${name}|kopia`] || '') === 'yes';                    // goes offsite by itself, open or not
  const taken = new Set([...m.apps.filter((a) => decidedCts(a).length).flatMap((a) => a.folders.filter((f) => !openOnly(a, f))), ...m.vms.filter((x) => !isLater('vm:' + x.name)).flatMap((x) => x.folders)]
    .map((f) => `${f.share}|${f.dir}`));
  return [...m.apps.filter((a) => isLater('app:' + a.id) && !own('app', a.name)).flatMap((a) => a.folders.filter((f) => !decidedCts(a).length || openOnly(a, f)).map((f) => ({ key: 'app:' + a.id, share: f.share, dir: f.dir }))),
    ...m.vms.filter((x) => isLater('vm:' + x.name) && !own('vm', x.name)).flatMap((x) => x.folders.map((f) => ({ key: 'vm:' + x.name, share: f.share, dir: f.dir })))].filter((f) => !taken.has(`${f.share}|${f.dir}`));
}
/** A folder's owner with nothing decided of it (or not of what uses this folder): it waits with it */
const ownerLater = (key, dir) => isLater(key) && (key.startsWith('vm:') || setup.model.apps.some((a) => 'app:' + a.id === key && (!decidedCts(a).length || a.folders.some((f) => dir === `${f.share}/${f.dir}` && openOnly(a, f)))));
/** A share that went offsite before this Apply: set to it, and something took copies (setup.sh share_went_out()). A target alone doesn't count when
 *  «main» is switched on with this Apply (N5): what lay on a USB disk so far would go to the cloud for the first time, unasked */
const wentOut = (share) => { const O = (setup.plan.have_settings && setup.plan.O) || {}; return O[`share|${share}|mode`] === 'kopia' && ((O['kopia|enabled'] || 'yes') === 'yes' || (dget('kopia|enabled') !== 'yes' && extraTargets().some((t) => t.ok !== false))); };
/**
 * … of them those in a share Kopia gets with this Apply for the first time: a rule keeps each here (setupDerive()). Never in one that
 * went out so far without a record of its folders (N2): what lies there has its copy offsite, and «Leave out» takes none away
 */
const openHere = () => (kopiaCopies() ? openFolders() : []).filter((f) => dget(`share|${f.share}|mode`) === 'kopia' && (setup.plan.O || {})[`share|${f.share}|kopia_known`] === undefined && !wentOut(f.share));
/** A new share really left open: an app or VM taken in that lies in it decides it all the same (setupDerive()) */
const shareLater = (name) => isLater('share:' + name) && dget(`share|${name}|mode`) === undefined;
const laterChip = () => chip(T('setup.later_chip'), 'accent', T('setup.later_chip_hint'));
/**
 * What the things under «New on the server» that Apply takes in put into a list of the whole setup: a new app's containers into
 * [docker] known, no_stop and skip, a new app's, VM's or folder's rule into its share's kopia_ignore and kopia_known. That
 * row says it - the changes above it don't say it a second time (setupDecline(), setupApply())
 */
function newParts(k, was, is) {
  const add = (is || []).filter((x) => !(was || []).includes(x));
  if (!add.length || !setup.model) return [];
  if (/^docker\|(known|no_stop|skip)$/.test(k)) { const cts = new Set(setup.model.apps.flatMap(newCts)); return add.filter((n) => cts.has(n)); }
  const m = /^share\|(.+)\|kopia_(ignore|known)$/.exec(k);
  if (!m || (m[2] === 'known' && was === undefined)) return [];        // the first record of its folders is a change of its own
  const dirs = new Set([...waitingFolders().filter((w) => w.share === m[1]).flatMap((w) => [w.dir, ruleName(w.dir)]),
    ...setup.model.apps.filter((a) => a.isNew).flatMap((a) => appFoldersAll(a).filter((f) => f.share === m[1]).map((f) => f.dir)),
    ...setup.model.vms.filter((x) => x.isNew).flatMap((x) => x.folders.filter((f) => f.share === m[1]).map((f) => f.dir))]);
  return add.filter((r) => dirs.has(r.replace(/^\/|\/$/g, '')));
}
/** 1.60.1 (a user: declined proposals came back at every plan): remembered with the value proposed - the same proposal
 *  isn't made again; another value, or a re-proposal asked for («Propose again»), shows it once more */
function declineKeep(k, value) {
  setup.plan.declined = { ...(setup.plan.declined || {}), [k]: { value, time: Math.floor(Date.now() / 1000) } };
  if (!Office.api) return;                  // (the tests run the page without the messenger)
  Office.api.post(`${ID}.setup_decline`, { key: k, value }).then((j) => { if (!j.ok) Office.toast(Office.errorText(j.error, ID), true); });
}

// ---- the backup place and the partners (2.0.1) ------------------------------------------------------------------------
// Found by a user playing it through: a partner as the only target, every app «local + partner» - and the place on «local»,
// one switch among the basics that nothing spoke of: at the partner no dump, no template, no server settings, while the
// pages said «at the partner». So the place goes where the first unit goes, seen in the draft and in the review. The user's
// «stays here» is kept per partner (declined.json, this key: the ids) and stored with Apply, never by the click: one more
// unit is no new question, a new partner is one, a pair made anew carries over what held for the one it follows. A file of
// 2.0.0 holds the list proposed then: its ids, but never one the saved settings send the place to. Settings of 2.0.0 have no
// such word (nobody was asked there): they get the proposal, and nothing changes before Apply. A share that holds other
// things than the place is never taken along unasked: the whole share goes (placeOther()).
const PLACE_KEY = 'general|partner_place';
const LEFT_KNOWN = 'notice|partner_left';            // «I know, thanks» on the overview: these folders aren't in that partner's copy (2.0.2)
const KEYS_KNOWN = 'notice|kopia_keys_known';       // «I know, thanks» on the overview: Kopia's own keys go to that partner, or did (2.1.2)
const PLACE_KNOWN = 'notice|place_cannot';           // «Weiss ich, danke» on the overview: units go to these partners, the place can't
const placeWords = () => setup.placeWords || (setup.placeWords = new Map());      // id → goes there (true) | stays here (false) | asked anew (null): the clicks of this draft
/** A gone partner's id → the pair it became (the agent's plan.partner_now; one of several namesakes: the one chosen) */
const pairNow = (id) => { const pick = (setup.anewPick || {})[id]; return pick !== undefined ? pick : ((setup.plan.partner_now || {})[id] || id); };
/** The partners settings.ini sends the place to, as pairs of today */
const placeSaved = () => (((setup.plan && setup.plan.O) || {})[PLACE_KEY] || []).map(pairNow);
/** The partners the place was kept from by the last Apply (only pairs the plan knows) */
function placeStored() {
  const d = ((setup.plan && setup.plan.declined) || {})[PLACE_KEY];
  const ids = (Array.isArray(d && d.value) ? d.value : []).map(pairNow);
  const saved = placeSaved();
  return setupPartners().map((p) => p.id).filter((id) => ids.includes(id) && !saved.includes(id));
}
/** … as this draft has it: what Apply stores */
const placeLocal = () => { const st = placeStored(); const w = placeWords(); return setupPartners().map((p) => p.id).filter((id) => (w.has(id) ? w.get(id) === false : st.includes(id))); };
/** What else lies in the place's share: [] nothing, [names], null not known (its pool asleep; an older agent says nothing: []) */
const placeOther = (row) => (row && row.place_other !== undefined ? row.place_other : []);
const placeAlone = (row) => { const o = placeOther(row); return Array.isArray(o) && !o.length; };
/** The partners that get a unit as the draft says - the place itself not counted */
const unitPartners = () => setupPartners().filter((p) => partnerUnits(setup.draft, p.id).some((u) => u !== 'place'));
/**
 * The place follows the units: a partner that gets one gets the place too (setup.placeAuto: the ones added here, taken out
 * again with the last unit), while it can travel, is backed up, has its share for itself and the user didn't say otherwise
 */
function placeFollow() {
  if (!setup.plan || !setup.model || !setupPartners().length) return;
  const auto = setup.placeAuto || (setup.placeAuto = new Set());
  const row = placeRow();
  const can = !!(row && row.partner_ok) && dget(`share|${row.name}|mode`, 'off') !== 'off';
  const local = placeLocal();
  const ids = setupPartners().map((p) => p.id);
  const go = can && placeAlone(row) ? unitPartners().map((p) => p.id).filter((id) => !local.includes(id)) : [];
  const said = can ? ids.filter((id) => placeWords().get(id) === true) : [];
  const now = dget(PLACE_KEY, []) || [];
  const next = now.filter((id) => ids.includes(id) && !local.includes(id) && (!auto.has(id) || go.includes(id)));
  go.concat(said).filter((id) => !next.includes(id)).forEach((id) => { next.push(id); if (!said.includes(id)) auto.add(id); });
  [...auto].forEach((id) => { if (!next.includes(id)) auto.delete(id); });
  if (!same(now, next)) dset(PLACE_KEY, next);
}
/** A click on the place's own switch or a partner's chip: the user's word for these partners, as the list has them now */
function placeWord(ids) {
  const now = partnerListOf(PLACE_KEY);
  ids.forEach((id) => { placeWords().set(id, now.includes(id)); (setup.placeAuto || new Set()).delete(id); });
}
/** … said beside the switch: these partners get the place, or don't */
function placeSet(ids, on) {
  const now = partnerListOf(PLACE_KEY).filter((id) => !ids.includes(id));
  dset(PLACE_KEY, on ? now.concat(ids) : now);
  placeWord(ids);
  setupDerive();
}
/**
 * The partners that get units but not the place, as the draft says, a group each: {how, names, ids, why} - `cannot` (the
 * engine's reason why), `kept` (the user's word), `ask` (its share holds other things too), `stays` (its share is off)
 */
function placeHomes() {
  const row = placeRow();
  if (!row) return [];
  const got = placeGoesTo(setup.plan).map((p) => p.id);
  const list = unitPartners().filter((p) => !got.includes(p.id));
  const local = placeLocal();
  const off = dget(`share|${row.name}|mode`, 'off') === 'off';
  const how = (p) => (!row.partner_ok ? 'cannot' : local.includes(p.id) ? 'kept' : off || placeAlone(row) ? 'stays' : 'ask');
  return ['cannot', 'ask', 'stays', 'kept'].map((h) => ({ how: h, of: list.filter((p) => how(p) === h) })).filter((g) => g.of.length)
    .map((g) => ({ how: g.how, names: g.of.map((p) => p.name).join(', '), ids: g.of.map((p) => p.id), why: g.how === 'cannot' ? row.partner_why || 'no_dataset' : null }));
}
/** … in words */
const placeHomeText = (h) => (h.how === 'ask' ? [placeOtherText(), T(shareBytes(placeRow()) > 0 ? 'partner.place_ask_size' : 'partner.place_ask', { partners: h.names, size: shareSize(placeRow()) }), T('partner.place_without')].join(' ')
  : T(h.how === 'cannot' ? 'partner.place_cannot' : 'partner.place_stays', { partners: h.names, why: h.why ? T('partner.why_short.' + h.why) : '' }));
/** … as paragraphs, the open question with its two answers (`again` draws the page or the dialog anew) */
function placeHomeNodes(cls, again) {
  const known = (((setup.plan.declined || {})[PLACE_KNOWN] || {}).value) || [];
  return placeHomes().map((h) => {
    const quiet = h.how === 'kept' || (h.how === 'cannot' && h.ids.every((id) => known.includes(id)));
    const p = el('p', [quiet ? 'role' : 'callout warn', cls].filter(Boolean).join(' '), placeHomeText(h));
    if (h.how === 'ask') {
      [['partner.place_send', true], ['partner.place_keep', false]].forEach(([key, on]) => {
        const b = el('button', 'btn small plain', T(key));
        b.type = 'button';
        b.onclick = () => { placeSet(h.ids, on); again(p); };
        p.append(' ', b);
      });
    }
    return p;
  });
}
/** What lies in its share beside it, '' nothing */
function placeOtherText() {
  const row = placeRow();
  const o = placeOther(row);
  if (o === null) return T('partner.place_other_unknown', { share: row.name });
  return o.length ? T('partner.place_other', { share: row.name, list: o.slice(0, 5).join(', ') + (o.length > 5 ? ` … (+${o.length - 5})` : '') }) : '';
}
/**
 * What goes along with it: what lies there (backup.sh pkg_server, flash_tar: the archive is the whole flash - licence, password
 * hashes; an archive from before, the flash saved another way now, goes as well, by its file), the whole share with its size,
 * and in the office's own share what was brought back or set aside, when that is much of it
 */
function placeTakesText(names) {
  const row = placeRow() || {};
  const old = dget('flash|mode', 'off') !== 'tar' && row.place_flash > 0 ? fmt.date(row.place_flash) : '';
  const size = shareBytes(row) > 0 ? shareSize(row) : '';
  const left = row.place_left > 0 && shareBytes(row) > 0 && row.place_left >= 1073741824 && row.place_left * 5 >= shareBytes(row);
  return [T(old ? 'partner.place_takes_flash_old' : dget('flash|mode', 'off') === 'tar' ? 'partner.place_takes_flash' : 'partner.place_takes', { partners: names, when: old }),
    T(size ? 'partner.place_whole_size' : 'partner.place_whole', { share: row.name || '', size }), placeOtherText(),
    left ? T('partner.place_left', { size: fmt.size(row.place_left) }) : ''].filter(Boolean).join(' ');
}
/** The place's size against the room at a partner that gets it anew, both known: {text, warn} - it is sent first (backup.sh) */
function placeRoomLines(list) {
  const need = shareBytes(placeRow() || {});
  return list.filter((p) => need > 0 && p.room && Number.isInteger(p.room.free)).map((p) => ({ warn: p.room.free < need,
    text: T(p.room.free < need ? 'partner.place_room_less' : 'partner.place_room', { partner: p.name, free: fmt.size(p.room.free), size: fmt.size(need), when: fmt.date(p.room.time, true) }) }));
}
/** Where the units are set (steps VMs, apps, shares): the place can't go to the partner they go to - said there, with the reason */
function placeCannotLine(kind) {
  const h = setupPartners().length ? placeHomes().find((x) => x.how === 'cannot') : null;
  if (!h || !setupPartners().some((p) => partnerUnits(setup.draft, p.id).some((u) => u.startsWith(kind + ':')))) return null;
  return el('p', 'callout warn', placeHomeText(h));
}
/**
 * An app whose folder carries no package (its folder is a database's data folder: the engine writes nothing in there): a
 * partner that gets only the folder gets its data, neither dump nor template. By the last package (engine 2.99.9, `inside`),
 * before one by the plan (containers[].db_dir); an older engine says neither - then nothing is claimed
 */
function appPkgStays(a) {
  const own = ((a.ownFolders && a.ownFolders.length ? a.ownFolders : a.folders) || []).map((f) => `${f.share}/${f.dir}`);
  if (!own.length) return false;
  const pk = packages();
  const mine = pk ? (pk.apps || []).find((x) => x.name === a.name) : null;
  if (mine && Array.isArray(mine.inside)) return !own.some((d) => mine.inside.includes(d));
  const db = new Set((setup.plan.containers || []).filter((c) => a.members.includes(c.name) && c.db_dir).map((c) => c.db_dir));
  return own.every((d) => db.has(d));
}
/** The partners that get only an app's data by the draft: its folder goes there (with its share or alone), its package doesn't */
function appDataOnly(a, plan) {
  if (levelOf('app:' + a.id) === 0 || !setupPartners().length || !appPkgStays(a)) return [];
  const ap = appPartner(a, plan);
  const got = placeGoesTo(plan).map((p) => p.id);
  const ids = ap.own ? partnerListOf(ap.key) : ap.withShare.map((p) => p.id);
  return setupPartners().filter((p) => ids.includes(p.id) && !got.includes(p.id));
}

/** The declines (plan.declined: key → {value, time}) laid over a fresh draft: a key whose proposal is still the value
 *  declined keeps what settings.ini says; a proposal that changed since is shown again */
function setupDeclinedApply() {
  const dec = (setup.plan && setup.plan.declined) || {};
  const saved = setupSaved();
  Object.entries(dec).forEach(([k, d]) => {
    // (the backup place's «stays here»: placeFollow())
    if (k.startsWith('partner|') || k === PLACE_KEY || !d) return;
    const mine = Array.isArray(setup.draft[k]) ? newParts(k, saved[k], setup.draft[k]) : [];        // a new thing's part goes with its own row
    // declined without the new things' part (setupDecline()), up to 2.0.3 with it
    if (![setup.draft[k] === undefined ? null : setup.draft[k], ...(mine.length ? [setup.draft[k].filter((x) => !mine.includes(x))] : [])].some((v) => same(v, d.value))) return;
    if (saved[k] === undefined && !mine.length) delete setup.draft[k];
    else setup.draft[k] = Array.isArray(saved[k]) || mine.length ? [...(saved[k] || []), ...mine] : saved[k];
  });
}

/** A thing left open («Decide later») in words, '' any other declined key */
function laterLabel(k, value) {
  const m = /^(share|app|vm)\|(.+)\|(decide_later|folders_later)$/.exec(k);
  if (!m) return '';
  return m[3] === LATER_DIRS ? (Array.isArray(value) ? value : []).map((d) => `${m[2]}/${d}`).join(', ') : T('setup.new_' + m[1], { name: m[2] });
}

/** «Declined proposals» under the setup's general settings: each with «Propose again» */
function declinedList() {
  const dec = Object.entries((setup.plan && setup.plan.declined) || {}).filter(([k]) => !k.startsWith('partner|') && !k.startsWith('notice|') && k !== PLACE_KEY);
  const local = placeLocal();              // the backup place's as the draft has it: stored with Apply like the click that made it
  if (local.length) dec.push([PLACE_KEY, { value: local }]);
  if (!dec.length) return null;
  const f = el('div', 'field bk-declined');
  // left open is no refusal (K23): a list of its own, before the proposals declined
  const groups = [dec.filter(([k, d]) => laterLabel(k, d.value)), dec.filter(([k, d]) => !laterLabel(k, d.value))];
  let ul = null;
  groups.forEach((list, i) => list.forEach(([k, d], at) => {
    if (!at) {
      f.appendChild(el('div', 'field-title', T(i ? 'setup.declined' : 'setup.left_open', { n: list.length })));
      f.appendChild(ul = el('ul', 'shortlist'));
    }
    const later = laterLabel(k, d.value);
    const li = el('li', '', later || changeLabel(k));
    const what = el('span', '', later ? T('setup.later_chip') : valueText(d.value === null ? undefined : d.value, k));
    const again = el('button', 'btn small plain', T('setup.decline_undo'));
    again.type = 'button';
    again.onclick = async () => {
      if (k === PLACE_KEY) { local.forEach((id) => placeWords().set(id, null)); setupDerive(); renderSetup(); return; }
      if (later) { noteTake(k); setupDraftKeep(); renderSetup(); return; }        // left open: taken up with Apply, like on its row (K25)
      again.disabled = true;
      const j = await Office.api.post(`${ID}.setup_decline_undo`, { key: k });
      if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); again.disabled = false; return; }
      const next = { ...(setup.plan.declined || {}) };
      delete next[k];
      setup.plan.declined = next;
      setupDraftKeep();
      renderSetup();
    };
    what.append(' ', again);
    li.appendChild(what);
    ul.appendChild(li);
  }));
  return f;
}

/** Is a list's whole change the new things' (newParts())? Then their rows say it */
const newOnly = (k, was, is) => {
  if (!Array.isArray(is) || (was !== undefined && !Array.isArray(was))) return false;
  const n = newParts(k, was, is);
  return n.length > 0 && same(asSet(k, is.filter((x) => !n.includes(x))), asSet(k, was || []));
};

/** What the user changed against the assistant's proposal */
function setupEdits() {
  const out = [];
  const base = setup.base || setup.plan.P;
  const keys = new Set([...Object.keys(base), ...Object.keys(setup.draft)]);
  keys.forEach((k) => { if (!same(base[k], setup.draft[k])) out.push(k); });
  return out;
}

async function setupLoad() {
  const j = await Office.api.post(`${ID}.setup_get`, {});
  if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return; }
  const was = setup.status;
  setup.status = j.status;
  setup.run = j.run;
  // engine 2.67: an Apply that ended «errors» stays shown (its card and messages) until the user acts - after a reload too
  if (applyErrorsKept() && !setup.applied) setup.applied = j.run;
  Office.busy(`${ID}.setup`, !!(j.status && j.status.running) && (j.status.mode !== 'plan' || !setup.measuring));
  // a plan of an older engine (an update since) is made anew by the agent on this look, once (backupSetupReplan()):
  // no plan comes while it runs, the new one says so in its messages (setup.msg.replanned)
  if (j.plan && (!setup.plan || j.plan.time !== setup.plan.time)) {
    setup.plan = laterOver(j.plan);
    setupDraftKeep();
    Office.placesTook(ID, j.plan, 'setup');     // its rows for the office's search (setupSearchItems()) - the plan as it came
    setupPlaceMade();
  }
  const finishedForget = was && was.running && was.mode === 'forget' && !j.status.running;
  if (finishedForget) {
    if (j.run && j.run.result === 'ok') {
      Office.toast(T('setup.forgotten'));
      setup.plan = null;                     // the old plan went aside with the settings
      setup.draft = null;
      setup.applied = null;
      presetForget();                        // a new server again: the default's cards from the top
      if (page === 'setup') renderSetup();
      load(true);
      setup.asked = false;                   // look at the server as if it were new
      if (!(await setupPlan(false, true))) { setup.asked = false; setupTimer = setTimeout(setupLoad, SETUP_POLL); }
      return;
    }
    Office.toast(T('setup.forget_failed'), true);
  }
  if (was && was.running && was.mode === 'plan' && !j.status.running) setupAfterPlan();
  const finishedApply = was && was.running && was.mode === 'apply' && !j.status.running;
  if (finishedApply) {
    setup.applied = j.run;
    if (j.run && j.run.result === 'ok') {
      Office.toast(T('setup.applied'));
      presetForget();                        // applied: the default is in settings.ini from now on (preset_new)
      laterDone();
      setup.plan = { ...setup.plan, P: clone(setup.draft), pending: [] };   // until the new plan is in
      setupBar();
      // look again (the plan should now show no changes), then check against the new settings
      // (seconds, changes nothing) - one after the other, both need the engine's lock
      load(true);
      setup.checkNext = true;
      if (!(await setupPlan(false, true))) setupAfterPlan();
      return;
    }
    // engine 2.67: settings.ini written, but an error after it (a Kopia policy not set, Kopia not answering) - the
    // settings count as applied; no plan made anew at once, so the messages stay and a silent Kopia isn't asked again
    if (j.run && j.run.result === 'errors' && j.run.written) {
      Office.toast(T('setup.applied_errors'), true);
      presetForget();
      laterDone();
      setup.plan = { ...setup.plan, P: clone(setup.draft), pending: [] };
      setupBar();
      load(true);
    }
  }
  if (page === 'setup') renderSetup();
  clearTimeout(setupTimer);
  if (j.status.running) setupTimer = setTimeout(setupLoad, SETUP_POLL);
  else if (!setup.plan && !setup.asked && canPlan() && !applyErrorsKept()) setupPlan(false);
}

const canPlan = () => !!(state && state.found && state.compatible && Office.agent.running && !state.running);
/**
 * The last setup was an Apply that wrote settings.ini and ended «errors» (engine 2.67): no plan is made anew by itself
 * (opening the page, an old plan) - it would overwrite setup-status.json and its messages with «ok»; «Look again», Apply
 * and the other buttons are the user's and go as always.
 */
const applyErrorsKept = () => !!(setup.status && !setup.status.running && setup.status.mode === 'apply' && setup.status.result === 'errors' && setup.status.written);

async function setupPlan(measure, quiet) {
  setup.asked = true;
  setup.measuring = !!measure;            // measuring sizes can take minutes: no wave then
  const j = await Office.api.post(`${ID}.setup_plan`, { measure: !!measure });
  if (!j.ok) { if (!quiet) Office.toast(Office.errorText(j.error, ID), true); return false; }
  setTimeout(setupLoad, 500);
  return true;
}

/** After an apply: once the new plan is in, check against the new settings */
function setupAfterPlan() {
  if (!setup.checkNext) return;
  setup.checkNext = false;
  Office.api.post(`${ID}.start`, { mode: 'check' }).then(() => load(true));
}

/**
 * Engine 2.50: «0 0 0» local snapshots only for what goes to no partner office (a partner needs one snapshot both sides
 * still have). The draft's first unit that goes to a partner and would keep none, else null - the rule of the agent's
 * backupZeroPartner() and the engine's cfg_validate: a VM's own retention, else its share's (an app's first folder's,
 * the backup place's), else the shared one («7 4 6» unset).
 */
function setupZeroPartner() {
  const str = (k) => String(dget(k, '') || '').trim();
  const ret = (share) => (share && str(`share|${share}|retention`)) || str('zfs|retention') || '7 4 6';
  const zero = (r) => /^\d+ \d+ \d+$/.test(r) && r.split(' ').every((x) => Number(x) === 0);
  for (const k of Object.keys(setup.draft)) {
    const v = setup.draft[k];
    if (!Array.isArray(v) || !v.some((id) => typeof id === 'string' && /^[0-9a-f]{8}$/.test(id))) continue;
    let m;
    if (k === 'general|partner_place') { if (zero(ret(str('general|dumps_share')))) return str('general|dumps_share'); }
    else if ((m = /^share\|(.+)\|partner$/.exec(k))) { if (zero(ret(m[1]))) return m[1]; }
    else if ((m = /^vm\|(.+)\|partner$/.exec(k))) { if (zero(str(`vm|${m[1]}|retention`) || ret(''))) return m[1]; }
    else if ((m = /^app\|(.+)\|partner$/.exec(k))) {
      const f = dget(`app|${m[1]}|folder`, []);
      const first = Array.isArray(f) ? String(f.find((x) => typeof x === 'string') || '') : String(f || '');
      if (zero(ret(first.split('/')[0]))) return m[1];
    }
  }
  return null;
}

/**
 * The ignore rules this Apply brings (2.0.4: «*.txt» took 2010 of 2013 files of a share, and nobody said so): per unit that goes
 * to a target its new rules, for the agent to count (backup.ignore_look). Not among them: the rule of a folder an app, a VM or
 * a waiting folder stands for - its own row says it. A new global rule holds for every share going there (`all`)
 */
function newIgnores(saved, view) {
  const units = [];
  const rows = new Map(setup.plan.shares.map((sh) => [sh.name, sh]));
  const own = (share) => new Set([...setup.model.apps.flatMap((a) => appFoldersAll(a)), ...setup.model.vms.flatMap((x) => x.folders)].filter((f) => f.share === share)
    .map((f) => f.dir).concat(((rows.get(share) || {}).waiting || []).map((w) => w.dir)).flatMap((d) => [`/${d}/`, `/${ruleName(d)}/`]));
  const fresh = (k) => (view[k] || []).filter((r) => !(saved[k] || []).includes(r));
  const globals = view['kopia|ignore'] || [];
  Object.keys(view).forEach((k) => {
    const m = /^(share|app|vm)\|(.+)\|kopia_ignore$/.exec(k);
    if (!m || !Array.isArray(view[k])) return;
    if (m[1] === 'share' ? view[`share|${m[2]}|mode`] !== 'kopia' || !rows.has(m[2]) || rows.get(m[2]).exists === false : view[`${m[1]}|${m[2]}|kopia`] !== 'yes') return;
    const mine = m[1] === 'share' ? own(m[2]) : new Set();
    const add = fresh(k).filter((r) => !mine.has(r));
    if (add.length) units.push({ kind: m[1], name: m[2], add, keep: view[k].filter((r) => !add.includes(r)), ...(m[1] === 'share' ? {} : { folder: view[`${m[1]}|${m[2]}|folder`] || [] }) });
  });
  const add = fresh('kopia|ignore');
  if (add.length) {
    setup.plan.shares.filter((sh) => sh.exists && view[`share|${sh.name}|mode`] === 'kopia').forEach((sh) => {
      const its = view[`share|${sh.name}|kopia_ignore`] || [];
      units.push({ kind: 'share', name: sh.name, add, keep: [...its, ...globals].filter((r) => !add.includes(r)), all: true });
    });
  }
  return units.filter((u) => u.kind === 'share' || u.folder.length);
}
const IGNORE_UNITS = 60;          // so many in one look (the agent's own limit), a unit's own rules before a global one's
const IGNORE_MOST = 0.9;          // from here on a rule «takes (nearly) everything»: of the files, or of their bytes
/** … counted by the agent, in words: every unit with rules of its own, of a global rule only where it takes (nearly) everything */
function ignoreLines(units, answer) {
  const out = [];
  const unseen = [];               // of a rule for all shares: where nobody could look (whole) - said, never passed over in silence
  units.forEach((u, i) => {
    const r = (answer || [])[i];
    if (!r) { unseen.push(u.name); return; }
    const name = T('setup.new_' + u.kind, { name: u.name });
    const rules = u.add.slice(0, 4).join(', ') + (u.add.length > 4 ? ' …' : '');
    const most = r.files > 0 && (r.hit_files >= IGNORE_MOST * r.files || (r.bytes > 0 && r.hit_bytes >= IGNORE_MOST * r.bytes));
    if (u.all && !most) {
      if (r.part || r.asleep.length || r.unread.length) unseen.push(u.name);
      return;
    }
    const p = { name, rules, hit: fmt.number(r.hit_files), n: r.files, all: fmt.number(r.files), size: fmt.size(r.hit_bytes), total: fmt.size(r.bytes) };
    const text = [r.files ? T(most ? (r.hit_files === r.files ? 'setup.ignore.all' : 'setup.ignore.most') : 'setup.ignore.some', p) : r.asleep.length ? '' : T('setup.ignore.empty', p),
      r.part ? T('setup.ignore.part', p) : '', r.asleep.length ? T('setup.ignore.asleep', { ...p, disks: r.asleep.join(', ') }) : '',
      r.unread.length ? T('setup.ignore.unread', { ...p, rules: r.unread.join(', ') }) : ''].filter(Boolean).join(' ');
    if (text) out.push({ text, warn: most });
  });
  if (unseen.length) out.push({ text: T('setup.ignore.unseen', { n: unseen.length, list: unseen.slice(0, 6).join(', ') + (unseen.length > 6 ? ' …' : '') }), warn: false });
  return out;
}
/** The dialog's part: «counting …» with the wave, then the lines; `ready` once it is said (or can't be told) - Apply waits for it */
function ignoreBox(units, ready) {
  const box = el('div', 'bk-ignores');
  const wait = el('p', 'callout running');
  wait.append(el('span', 'spin'), ' ', T('setup.ignore.looking'));
  box.appendChild(wait);
  Office.api.post(`${ID}.ignore_look`, { units: units.slice(0, IGNORE_UNITS).map(({ all, ...u }) => u) }).then((j) => {
    box.innerHTML = '';
    const lines = j.ok ? ignoreLines(units, j.units) : [{ text: T('setup.ignore.failed'), warn: true }];
    lines.forEach((l) => box.appendChild(el('p', l.warn ? 'callout warn' : 'role', l.text)));
    ready();
  });
  return box;
}

function setupApply() {
  const ds = dget('general|dumps_share', '');
  if (!ds) { Office.toast(T('setup.ds_missing'), true); return; }
  if (dget(`share|${ds}|mode`, 'off') === 'off') { Office.toast(T('setup.ds_off', { share: ds }), true); return; }
  const zero = setupZeroPartner();
  // the place added by itself: said so, nobody chose to send it
  const added = zero === ds && !(dget(`share|${ds}|partner`, []) || []).length && (setup.placeAuto || new Set()).size > 0;
  if (zero !== null) { Office.toast(T(added ? 'partner.place_zero' : 'errors.setup_zero_partner', { name: zero }), true); return; }
  const open = anewOpen();
  if (open.length) { Office.toast(T('partner.choose_first', { name: open[0].name, id: open[0].id }), true); return; }
  const box = el('div');
  // before anything leaves the house for the first time: what, how much, in all - above everything else (2.0.4)
  let dlg = null;
  const first = firstOutBox(() => { if (dlg) dlg.close(); });
  if (first) box.appendChild(first);
  // new ignore rules: how much of its share each takes, counted before Apply can be clicked
  let counting = false;
  if (setup.plan.have_settings && Office.api) {
    const was = setupSaved();
    const units = newIgnores(was, setupApplyChanges(was).view);
    if (units.length) {
      counting = true;
      box.appendChild(ignoreBox(units, () => { counting = false; if (dlg) { dlg.buttons[1].disabled = false; dlg.fit(); } }));
    }
  }
  if (!setup.plan.have_settings) {
    // nothing saved yet: no list of differences, but what will be backed up how
    box.appendChild(el('p', '', T('setup.apply_new')));
    box.appendChild(setupSummary());
  } else {
    // what really changes in settings.ini - against the saved file, not against proposals
    const saved = setupSaved();
    // what Apply really sends (setupApplyChanges()); the units' partner lists have their own group below («To partners»)
    // counted as the bar counts (setupChangeItems()): a key each, a gone app and a [partner] section once, a unit's
    // partner line once per unit (listed in «To partners» below)
    const { view, keys, items } = setupChangeItems();
    const { rows: changes, more, ownOf } = setupShown();
    // a gone app's section (engine 2.40): one line «gone — entry will be removed», never key by key, never declined
    const gone = goneApps(setup.plan).filter((a) => keys.some((k) => k.startsWith(`app|${a.name}|`)));
    // a gone share's section the same way, said with why: gone, or renamed (its settings went along) - never declined
    const goneSh = goneShares(setup.plan).filter((sh) => keys.some((k) => k.startsWith(`share|${sh.name}|`)));
    // the [partner] sections mirror the Team Lead's pairs: one row per partner (partnerSectionRows()), never key by key
    // what is new on the server stands once, in its own group below with its proposal (setupShown()); still counted in `total`,
    // the bar's count (setupChangeItems())
    const news = setupNewRows();
    // … and of a list both have a part in, only what isn't the new things' (newParts())
    const rest = (k) => { const n = Array.isArray(view[k]) ? newParts(k, saved[k], view[k]) : []; return n.length ? view[k].filter((x) => !n.includes(x)) : view[k]; };
    const prows = partnerSectionRows(keys, saved, view);
    const total = items.length;
    box.appendChild(el('p', '', total ? T('setup.apply_text', { n: total }) : T('setup.apply_none')));
    if (total) {
      const ul = el('ul', 'shortlist');
      const touched = new Set(setupEdits());
      changes.forEach((k) => {
        const li = el('li', '', changeLabel(k));
        if (unknownKey(k)) li.title = T('setup.key_unknown_tip');
        const what = el('span');
        what.append(...[].concat(/\|kopia_known$/.test(k) ? knownText(saved[k], rest(k))
          : Array.isArray(saved[k]) && Array.isArray(view[k]) ? listChangeText(saved[k], rest(k))
          : valueChange(saved[k], view[k], k)));
        li.appendChild(what);
        // a proposal of mine (the user didn't touch it): said so, and it can stay out of this Apply
        // (a line the setup doesn't know is no proposal: declined or not, Apply can't keep it)
        if (!touched.has(k) && !/\|kopia_known$/.test(k) && !droppedKey(k)) {
          what.appendChild(document.createTextNode(' '));
          what.appendChild(chip(T('setup.proposal'), 'quiet', T('setup.proposal_tip')));
          const no = el('button', 'btn small plain', T('setup.decline'));
          no.type = 'button';
          no.onclick = () => { setupDecline(k); renderSetup(); setupApply(); };      // the list anew, without it
          what.appendChild(no);
        }
        ul.appendChild(li);
      });
      if (more) ul.appendChild(el('li', '', T('setup.apply_more', { n: more })));
      items.filter((x) => x.kind === 'goes_on' && !x.keys.some(ownOf)).forEach((x) => {
        const li = el('li', '', x.what);
        li.appendChild(el('span', '', T('setup.oldbox.row')));
        ul.appendChild(li);
      });
      items.filter((x) => x.kind === 'place').forEach(() => {
        const li = el('li', '', T('partner.unit_place'));
        const was = placeStored();
        const kept = setupPartners().filter((p) => placeLocal().includes(p.id) && !was.includes(p.id)).map((p) => p.name).join(', ');
        const free = setupPartners().filter((p) => !placeLocal().includes(p.id) && was.includes(p.id)).map((p) => p.name).join(', ');
        li.appendChild(el('span', '', [kept ? T('partner.kept_row', { partners: kept }) : '', free ? T('partner.free_row', { partners: free }) : ''].filter(Boolean).join(' · ')));
        ul.appendChild(li);
      });
      // a partnership gone or come (the Team Lead's pairs are the truth): a − / + row each, never declined
      prows.forEach((r) => ul.appendChild(r));
      gone.forEach((a) => {
        const li = el('li', 'bk-marked');
        li.append(diffMark('gone'), T('setup.ch_app_gone', { name: a.name }));
        li.appendChild(el('span', '', T('setup.why.gone')));
        ul.appendChild(li);
      });
      goneSh.forEach((sh) => {
        const li = el('li', 'bk-marked');
        li.append(diffMark('gone'), T('setup.ch_share_gone', { name: sh.name }));
        li.appendChild(el('span', '', sh.why === 'renamed_to' && sh.why_arg ? T('setup.ch_share_renamed', { name: sh.why_arg }) : T('setup.ch_share_gone_why')));
        ul.appendChild(li);
      });
      if (ul.children.length) box.appendChild(ul);      // units only: they stand in «To partners» below
    }
    // what is new on the server and how this Apply takes it in (engine 2.21: until now only local, kept running) - each with two
    // answers beside that (K23): no, for good (noSet()), or decide later (2.0.4: laterSet())
    const taken = news.filter((r) => !r.later && !r.no);
    const out = news.filter((r) => r.no);
    const left = news.filter((r) => r.later);
    const again = (f) => { f(); renderSetup(); setupApply(); };      // the list anew
    const small = (text, title, act) => {
      const b = el('button', 'btn small plain', text);
      b.type = 'button';
      b.title = title;
      b.onclick = () => again(act);
      return b;
    };
    const later = (key) => { setup.no.delete(key); laterSet(key, true); };
    const newList = (rows) => {
      const ul = el('ul', 'shortlist bk-newlist');
      rows.forEach(({ name, how, hand: mine, key, later: open, no, noable, owned }) => {
        const li = el('li', 'bk-marked');
        if (!open && !no) li.append(diffMark('add'));
        li.append(name);
        const what = el('span', '', how);
        if (mine) what.append(' ', chip(T('setup.preset.changed'), 'quiet'));
        if (key && !owned) {
          const acts = el('span', 'bk-answers');
          if (open || no) acts.append(small(T('setup.later_take'), T('setup.later_take_hint'), () => (open ? laterSet(key, false) : noUndo(key))));
          if (!no && noable) acts.append(small(T('setup.no'), T(key.startsWith('wait:') ? 'setup.waiting_local_hint' : 'setup.no_hint'), () => noSet(key)));
          if (!open) acts.append(small(T('setup.later_go'), T('setup.later_hint'), () => later(key)));
          what.append(' ', acts);
        }
        li.appendChild(what);
        ul.appendChild(li);
      });
      return ul;
    };
    // what the two answers mean, for each kind of thing: read here, not only on hover
    const meaning = () => { if (news.some((r) => r.key && !r.owned)) box.appendChild(el('p', 'role', T('setup.answers', { no: T('setup.no'), later: T('setup.later_go') }))); };
    if (!taken.length) meaning();
    if (taken.length) {
      // engine 2.31: decided in advance by the default for new things - said, so nothing goes along unseen; only while
      // no new row was changed by hand (such a row shows the hand's value and says so)
      const kind = presetNow();
      const hand = taken.some((r) => r.hand);
      box.appendChild(el('p', '', [T('setup.apply_group_new', { n: taken.length }),
        kind !== 'auto' && !hand ? T('setup.apply_new_default', { name: T('setup.preset.' + kind) }) : ''].filter(Boolean).join(' ')));
      meaning();
      const keys = [...new Set(taken.filter((r) => r.key && !r.owned).map((r) => r.key))];
      if (keys.length > 1) {
        const p = el('p', 'bk-answers');
        if (noRows((r) => !r.later).length > 1) p.append(small(T('setup.no_all'), T('setup.no_hint'), () => noAll()));
        p.append(small(T('setup.later_all'), T('setup.later_hint'), () => { keys.forEach((k) => laterPut(k, true)); setupDraftKeep(); }));
        box.appendChild(p);
      }
      box.appendChild(newList(taken));
    }
    if (out.length) box.append(el('p', '', T('setup.apply_group_no', { n: out.length })), newList(out));
    if (left.length) {
      box.append(el('p', '', T('setup.apply_group_later', { n: left.length })));
      // K25: a user with 16 open things had 16 clicks
      if (noRows((r) => r.later).length > 1) box.appendChild(el('p', 'bk-answers')).append(small(T('setup.no_all'), T('setup.no_hint'), () => noAll((x) => x.later)));
      box.appendChild(newList(left));
    }
  }
  oldApplyLines().forEach((p) => box.appendChild(p));
  // engine 2.27: what goes to each partner office
  const pl = (setup.plan.partners || []).length ? partnerApplyLines() : [];
  if (pl.length) {
    box.appendChild(el('p', '', T('partner.apply_group')));
    // engine 2.45: a partner ended at the Team Lead and paired anew - its units go to the new partnership with this Apply
    const choices = anewChoices();
    (setup.plan.messages || []).filter((m) => m && m.code === 'partner_anew' && !choices.some((c) => m.params && m.params.partner === c.name))
      .forEach((m) => box.appendChild(el('p', 'callout', T('setup.msg.partner_anew', setupMsgParams(m.params)))));
    // 2026-10-29: a gone partner of several namesakes — the pair the user chose, said by what tells it apart
    choices.forEach((c) => {
      const to = c.candidates.find((x) => x.id === (setup.anewPick || {})[c.id]);
      box.appendChild(el('p', 'callout', to ? T('partner.choose_applied', { name: c.name, n: c.units.length, to: `${to.name} · ${to.id} (${to.address})` })
        : T('partner.choose_applied_none', { name: c.name, n: c.units.length })));
    });
    const ul = el('ul', 'shortlist');
    pl.forEach(([name, how]) => {
      const li = el('li', '', name);
      li.appendChild(el('span', '', how));
      ul.appendChild(li);
    });
    box.appendChild(ul);
    partnerShareLines().forEach((t) => box.appendChild(el('p', 'role', t)));     // engine 2.45: what a share carries along
    partnerBareLines().forEach((t) => box.appendChild(el('p', 'callout warn', t)));
    placeApplyLines().forEach((n) => box.appendChild(n));
  }
  keysLines(keysGo(setup.plan)).forEach((t) => box.appendChild(el('p', 'callout warn', t)));       // 2.1.2: Kopia's own keys go along
  // the backup place in one word (placeVerdict()): yellow while its packages stay only here, grey when a copy goes off-site
  placeLines(placeRow()).forEach((l) => box.appendChild(el('p', l.warn ? 'callout warn' : 'role', l.text)));
  // the old Kopia sources this Apply sets to «manual» (T27): said, never done unseen - a warning while one is the user's own
  const old = setup.plan.kopia ? oldSources(setup.plan) : [];
  if (old.length && retireOn(setup.plan) && String(dget('kopia|enabled', '')).toLowerCase() === 'yes') {
    box.appendChild(el('p', old.some(foreignSource) ? 'callout warn' : 'role',
      T('setup.apply_sources_manual', { n: old.length, list: old.map((o) => oldUnit(o) || o.source).join(', ') })));
  }
  // engine 2.68: the offsite storage takes nothing - Kopia's policies won't be set by this Apply (the rest goes as usual)
  const stuck = kopiaStuck();
  if (stuck && String(dget('kopia|enabled', '')).toLowerCase() === 'yes') {
    box.appendChild(el('p', 'callout warn', T('setup.apply_kopia_stuck', { since: fmt.date(stuck.since) })));
  }
  box.appendChild(el('p', 'role', T(!setup.plan.have_settings ? 'setup.apply_hint_new' : 'setup.apply_hint')));
  box.appendChild(el('p', 'role', T('setup.apply_responsibility')));
  dlg = Office.dialog({
    title: T('setup.apply_title'),
    body: box,
    wide: true,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('setup.apply_go'), kind: '', act: async () => {
        const j = await Office.api.post(`${ID}.setup_apply`, { decisions: setupDecisions(), plan_time: setup.plan.time, place_local: placeLocal(), dropped: setupDropped(), answered: laterAnswers() });
        if (!j.ok) {
          Office.toast(Office.errorText(j.error, ID), true);
          // settings.ini changed after this plan was made (another tab, a terminal): look again - what the user
          // chose here stays (setupDraftKeep()), the list is made anew against what is saved now
          if (j.error && j.error.key === 'setup_plan_old') { setupPlan(false, true); return true; }
          if (j.error && j.error.key === 'setup_incomplete') { setupPlan(false, true); return true; }      // a unit is back since that plan
          return false;
        }
        setup.applied = null;
        Office.toast(T('setup.applying'));
        Office.busy(`${ID}.setup`, true);
        setupLoad();
        if (typeof window !== 'undefined') window.scrollTo(0, 0);     // applying: the tab from its top, where «Applying…» stands — not left at the bottom
        return true;
      } },
    ],
  });
  if (counting && dlg && dlg.buttons) dlg.buttons[1].disabled = true;
}

/** A share's record of the folders that go to Kopia (engine 2.21): the first one counted, later what comes and goes */
function knownText(before, after) {
  const a = before || [];
  const b = after || [];
  if (b.includes('*')) return T('setup.known_all');           // a collection: every folder goes, new ones too
  if (before === undefined) return T('setup.known_first', { n: b.length });
  const plus = b.filter((x) => !a.includes(x));
  const minus = a.filter((x) => !b.includes(x));
  const list = (l) => (l.length > 8 ? `${l.slice(0, 8).join(', ')} … (${l.length})` : l.join(', '));
  const parts = [plus.length ? [diffMark('add'), ' ' + list(plus)] : null, minus.length ? [diffMark('gone'), ' ' + list(minus)] : null].filter(Boolean);
  return parts.length ? parts.flatMap((x, i) => (i ? [' · ', ...x] : x)) : '–';
}

/** The apply dialog's group «New»: each new VM, app, container of a known app, share and folder, and how Apply takes it in */
function setupNewLines() {
  return setupNewRows().map(({ name, how }) => [name, how]);
}
/**
 * The same rows as {name, how, hand, noable, later, no}: noable = «No, for good» fits it (noForApp()), later = left open, no = said so; hand = the user changed that row against the proposal (the default for new things
 * decided it, then a click) — the dialog says «Your default for new things decided this» only while no row is (2026-10-11
 * on a test server: the sentence stood over a row changed by hand)
 */
function setupNewRows() {
  const m = setup.model;
  if (!m) return [];
  const out = [];
  const edited = new Set(setup.base ? setupEdits() : []);
  const baseLevels = setup.baseLevels || setup.levels;
  const baseHeld = setup.baseHeld || setup.held;
  const levelHand = (key) => (setup.levels[key] ?? 0) !== (baseLevels[key] ?? 0);
  // … a partner or the days picked on its row too (an app in its share's own list has none of its own)
  const keysHand = (own) => [...edited].some((k) => k.startsWith(own) && /\|(partner|mode|prepare|retention|kopia_retention)$/.test(k));
  const appHand = (a) => levelHand('app:' + a.id) || (setup.held[a.id] || 'stop') !== (baseHeld[a.id] || 'stop') || keysHand(`app|${a.name}|`);
  const appHow = (a) => {
    const l = levelOf('app:' + a.id);
    return l === 0 ? T('setup.level.0') : `${levelWord('app:' + a.id, `app|${a.name}|partner`)}, ${T('setup.app_hold.' + (setup.held[a.id] || 'stop'))}`;
  };
  m.vms.filter((x) => x.isNew).forEach((x) => {
    const l = levelOf('vm:' + x.name);
    out.push({ name: T('setup.new_vm', { name: x.name }), noable: true, own: `vm|${x.name}|`, key: 'vm:' + x.name,
      how: l === 0 ? T('setup.level.0') : `${levelWord('vm:' + x.name, `vm|${x.name}|partner`)}, ${T('setup.vm_prep.' + dget(`vm|${x.name}|prepare`, 'none'))}`,
      hand: levelHand('vm:' + x.name) || keysHand(`vm|${x.name}|`) });
  });
  m.apps.filter((a) => a.isNew).forEach((a) => out.push({ name: T('setup.new_app', { name: a.name }), noable: true, own: `app|${a.name}|`, key: 'app:' + a.id, how: appHow(a), hand: appHand(a) }));
  m.apps.filter((a) => a.newMembers.length).forEach((a) => out.push({ name: T('setup.new_member', { name: a.newMembers.join(', '), app: a.name }), noable: noForApp(a), key: 'app:' + a.id,
    how: appHow(a), hand: appHand(a) }));
  // (a new share an app or VM lies in, or the backup place: decided with that - no «Decide later» of its own)
  setup.plan.shares.filter((sh) => sh.exists && setup.newItems.has('share:' + sh.name))
    .forEach((sh) => out.push({ name: T('setup.new_share', { name: sh.name }), noable: true, own: `share|${sh.name}|`, key: setup.locks[sh.name] ? null : 'share:' + sh.name,
      how: T('setup.mode.' + dget(`share|${sh.name}|mode`, 'off')), hand: keysHand(`share|${sh.name}|`) }));
  waitingFolders().forEach((w) => out.push({ name: `${w.share}/${w.dir}`, noable: true, how: waitHow(w), key: w.owner ? w.owner.key : waitKey(w), owned: !!w.owner,
    hand: w.owner ? levelHand(w.owner.key) : !!setup.base && waitChoice(w) !== waitChoice(w, setup.base) }));
  // left open: a share is in no backup meanwhile, an app or VM as before - in a share that goes offsite with this Apply its folder stays here
  const first = openHere();
  const how = (key) => (key.startsWith('share:') ? T('setup.mode.off') : first.some((f) => f.key === key) ? T('setup.later_here') : '');
  return out.map((r) => (r.key && (r.owned ? ownerLater(r.key, r.name) : isLater(r.key)) ? { ...r, later: true, hand: false, how: how(r.key) }
    : r.key && saidOut(r.key) ? { ...r, no: true, hand: false, how: !r.owned && /^(app|vm):/.test(r.key) ? outWord(r.key) : r.how } : r));
}

/** A settings.ini line Apply drops: in the saved settings but in no proposal - setup.sh's settings_render() writes only what
 *  the plan carries (2026-10-17). No proposal of mine: declined or not, Apply can't keep it */
const droppedKey = (k) => !!setup.plan && k in (setup.plan.O || {}) && !(k in (setup.plan.P || {})) && !goneAppKey(k, setup.plan) && !goneShareKey(k, setup.plan);
/** Some part of the engine knows this key (engine 2.60: the plan's known_keys, per section type - lib/common.sh UB_SCHEMA).
 *  An older engine's plan names none: then nothing counts as known here */
const engineKnows = (k, plan) => {
  const kk = plan && plan.known_keys;
  if (!kk || typeof kk !== 'object') return false;
  const p = k.split('|');
  return Array.isArray(kk[p[0]]) && kk[p[0]].includes(p[p.length - 1]);
};
/** A settings.ini line the setup doesn't know (written by hand, e.g. `colour = …` in a section): dropped by Apply and no key
 *  any part of the engine knows. A known key is never «doesn't know» (2026-10-18: a stopped Nextcloud's
 *  preexisting_maintenance was said so) */
const unknownKey = (k) => droppedKey(k) && !engineKnows(k, setup.plan);

function changeLabel(k) {
  const p = k.split('|');
  // the word for a key; one unknown to the setup said so, a known one without a word of its own by its settings.ini name
  const word = (w, key = p[2]) => (Office.has(`${ID}.${w}`) ? T(w) : unknownKey(k) ? T('setup.key_unknown', { key }) : key);
  if (p[0] === 'partner') return T('partner.ch_section', { name: partnerName(p[1], setup.plan) || p[1], key: p[2] });
  if (p[0] === 'share') return T('setup.ch_share', { share: p[1], key: word('setup.key.' + p[2]) });
  if (p[0] === 'app') return T('setup.ch_app', { name: p[1], key: word('setup.key.item_' + p[2]) });
  if (p[0] === 'vm' && Office.has(`${ID}.setup.key.item_${p[2]}`)) return T('setup.ch_vm', { name: p[1], key: T('setup.key.item_' + p[2]) });
  if (p[0] === 'dump' && !unknownKey(k)) return T('setup.ch_dump', { name: p[1] });
  if (p[0] === 'nextcloud' && !unknownKey(k)) return T('setup.ch_nextcloud', { name: p[1] });
  if (p[0] === 'vm') return T('setup.ch_vm', { name: p[1], key: word('setup.key.vm_' + p[2]) });
  if (Office.has(`${ID}.setup.key.${p.join('_')}`)) return T('setup.key.' + p.join('_'));
  return T('setup.ch_section', { section: p.slice(0, -1).join(' '), key: unknownKey(k) ? T('setup.key_unknown', { key: p[p.length - 1] }) : p[p.length - 1] });
}
/** A value's change in the apply dialog, «old → new»; a side without a value says so in a word, coloured like the marks
 * (owner 2026-10-21: a grey «–» read like a minus): «ja → entfällt» when it goes, «keine → 3» when it comes */
function valueChange(a, b, k) {
  const none = (v) => valueText(v, k) === '–';
  if (none(b) && !none(a)) return [`${valueText(a, k)} `, el('b', 'bk-diff gone', `→ ${T('setup.value_gone')}`)];
  if (none(a) && !none(b)) return [el('b', 'bk-diff add', `${T('setup.value_none')} →`), ` ${valueText(b, k)}`];
  return [`${valueText(a, k)} → ${valueText(b, k)}`];
}

function valueText(v, k = '') {
  if (v === undefined || v === null) return '–';
  if (Array.isArray(v)) return v.length ? v.join(', ') : '–';
  if (v === '') return '–';
  // the words the page uses, not settings.ini's values
  const p = k.split('|');
  const word = p[0] === 'share' && p[2] === 'mode' ? `setup.mode.${v}`
    : p[0] === 'vm' && p[2] === 'mode' ? `setup.vm_mode.${v}`
      : p[0] === 'vm' && p[2] === 'prepare' ? `setup.vm_prep.${v}`
        : k === 'general|asleep_pools' ? `setup.asleep.short_${v}`
          : k === 'general|preset_new' ? `setup.preset.${v}` : '';
  if (word && Office.has(`${ID}.${word}`)) return T(word);
  if (v === 'yes' || v === 'no') return Office.t(`common.${v}`);
  return v;
}

/** Forget the settings and start the setup anew — nothing backed up is touched */
function setupForget() {
  const box = el('div');
  box.appendChild(el('p', '', T('setup.forget_text')));
  box.appendChild(el('p', 'callout warn', T('setup.forget_warn')));
  box.appendChild(el('p', '', T('setup.forget_keeps')));
  if (presetNow() !== 'auto') box.appendChild(el('p', '', T('setup.forget_default', { name: T('setup.preset.' + presetNow()) })));
  box.appendChild(el('p', 'role', T('setup.forget_snapshots')));
  Office.dialog({
    title: T('setup.forget_title'),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('setup.forget_go'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.setup_forget`, {});
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        if (j.state) state = j.state;
        setup.status = { ...(setup.status || {}), running: true, mode: 'forget' };
        renderSetup();
        setTimeout(setupLoad, 500);
        return true;
      } },
    ],
  });
}

// ---- the default (2026-10-07/08): three of them - my own proposals, everything local only, everything local +
// Kopia. Chosen «for everything now» it sets the levels and share modes the way a click on every row would; chosen
// «only for what is new» it does so for what came after the last setup. Either way it is stored at Apply as
// [general] preset_new (engine 2.31) and from then on fills in whatever is new each time the draft is made
// (setupDraftFromPlan()). setupDerive() does the rest as always, every row stays the user's to change, and
// nothing counts before Apply - the run reads settings.ini only.
const PRESETS = ['auto', 'local', 'partner', 'kopia', 'kopia_partner'];       // the engine's [general] preset_new values (2.31; 2.42 the two with a partner)
/** The cards: «local + partner» only with a pair; «local + offsite» carries the tick «also to the partner» (kopia_partner) */
const presetCardsOf = () => (setupPartners().length ? ['auto', 'local', 'partner', 'kopia'] : ['auto', 'local', 'kopia']);
const presetCardOf = (kind) => (kind === 'kopia_partner' ? 'kopia' : kind);
/** The partners this office sends to, as the plan has them (paired at the Team Lead; engine 2.27 partners[]) */
const setupPartners = () => ((setup.plan && setup.plan.partners) || []);
const presetToPartner = (kind) => kind === 'partner' || kind === 'kopia_partner';
/** The plan's reasons for a share the engine never backs up on its own (setup.sh share_propose()) */
const PRESET_KEEP = ['system', 'name_bad', 'kopia_workdir', 'syslog', 'timemachine', 'drift_ignore', 'domains'];
/** A Kopia container's own working folders (setup.sh kopia_workdir()) */
const KOPIA_WORKDIR = /^\/(config|cache|logs|tmp|backups|repo|repository|app\/config|app\/cache|app\/logs)(\/|$)/;
const UPLOAD_MBIT = 100;          // the upload speed a first upload to Kopia is reckoned at

/** A drift.ignore glob (bash's [[ name == $glob ]]) */
function globMatch(glob, name) {
  try {
    const re = String(glob).replace(/[.+^${}()|\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\?/g, '.').replace(/\[!/g, '[^');
    return new RegExp(`^${re}$`).test(name);
  } catch (e) {
    return false;
  }
}

/** The share a path is as a whole (a Kopia mapping's source): /mnt/user/<share>, /mnt/<pool or disk>/<share> */
function wholeShareOf(path, plan) {
  const m = /^\/mnt\/([^/]+)\/([^/]+)\/?$/.exec(path || '');
  if (!m) return null;
  return ['user', 'user0', ...(plan.bases || []).map((b) => b.name)].includes(m[1]) ? m[2] : null;
}

/**
 * Why a share keeps what the plan says under every start: what the engine never backs up on its own - the system
 * share (Docker image, libvirt), a name it can't use, the Kopia container's own folders, the share Unraid's syslog
 * server writes into (setup.sh syslog_share(): the plan's flag `syslog` since engine 2.32, every plan; the why code syslog of
 * a first plan), a Time Machine target, drift.ignore, VM disks without snapshots. From the plan's reason, or - for settings made earlier, «as before» -
 * the way the engine finds it (setup.sh share_propose(), timemachine_reason(), kopia_workdir())
 */
function presetKeep(sh, plan) {
  if (sh.syslog) return 'syslog';
  if (PRESET_KEEP.includes(sh.why)) return sh.why;
  const name = sh.name;
  if (name === 'system') return 'system';
  if (/[@:"|\n]/.test(name)) return 'name_bad';
  if (((plan.kopia || {}).mappings || []).some((mp) => !mp.main && KOPIA_WORKDIR.test(mp.target || '') && wholeShareOf(mp.source, plan) === name)) return 'kopia_workdir';
  if (/time[ _-]?machine/i.test(name)
      || (plan.containers || []).some((c) => /time-?machine/i.test(c.image || '') && (c.binds || []).some((b) => b.share === name))) return 'timemachine';
  if (((plan.P || {})['drift|ignore'] || []).some((g) => globMatch(g, name))) return 'drift_ignore';
  if (name === 'domains' && sh.method !== 'snap') return 'domains';
  return null;
}
/** A VM the engine can't snapshot (its disks lie where no snapshot reaches) keeps what the plan says */
const presetVmKeep = (x) => (x.v.snap && x.v.snap !== 'yes' ? 'vm_cannot' : null);

/** What a default chosen «for everything now» covers: what is on the page then - whatever comes later is new (presetApplyNew) */
function presetItemKeys() {
  const plan = setup.plan;
  return new Set([...setup.model.apps.map((a) => 'app:' + a.id), ...setup.model.vms.map((x) => 'vm:' + x.name),
    ...plan.shares.map((sh) => 'share:' + sh.name),
    ...plan.shares.flatMap((sh) => (sh.waiting || []).map((w) => `wait:${sh.name}/${w.dir}`))]);
}

/**
 * How an app is held under a start: media servers keep running (the rule); an app that ran only because nothing
 * of it was backed up (not backed up at all, or its data only in shares that were off) is held as the engine
 * proposes - stopped when it now writes into what is backed up, Docker volumes too; all others as the plan says
 */
function presetHold(a, before) {
  const cts = a.members.map((n) => setup.plan.containers.find((c) => c.name === n)).filter(Boolean);
  if (cts.some((c) => c.media)) return 'run';
  const idle = before === 0 || (setup.held[a.id] === 'run' && cts.length > 0 && cts.every((c) => c.why === 'no_data'));
  if (!idle) return setup.held[a.id];
  const writes = cts.some((c) => (c.volumes || []).length > 0
    || (c.binds || []).some((b) => b.rw && b.share.toLowerCase() !== 'system' && dget(`share|${b.share}|mode`, 'off') !== 'off'));
  return writes ? 'stop' : 'run';
}

/**
 * Fills the draft from a start: «local» puts every share, app and VM at local and Kopia off; «kopia» all of them at
 * local + Kopia (and a new folder nobody owns along). What the engine never backs up on its own stays as the plan
 * says (presetKeep, VMs it can't snapshot); the Kopia container and the office's own aren't apps; the backup place,
 * the user's Kopia ignore rules and setupDerive()'s rules stay; the flash and the VMs' configurations are backed up
 * too. `items`: only these (what was there when the start was chosen), null = everything. «auto» = the plan as it is.
 */
function presetApply(kind, items) {
  if (!PRESETS.includes(kind) || kind === 'auto') return;
  const m = setup.model;
  const plan = setup.plan;
  const has = (k) => !isLater(k) && (!items || items.has(k));
  const offsite = presetCardOf(kind) === 'kopia';
  const lv = offsite ? 2 : 1;
  // «local + Kopia» switches «main» on - unless an extra target (a USB disk) takes the copies already: a repository this
  // server doesn't have is never switched on by a preset (review B2); «local» switches it off
  if (!offsite) dset('kopia|enabled', 'no');
  else if (!copyTargets().length) dset('kopia|enabled', 'yes');
  // Kopia off: what went there stays local (like unticking «Back up with Kopia»)
  if (!offsite) Object.keys(setup.draft).forEach((k) => { if (/^share\|.+\|mode$/.test(k) && setup.draft[k] === 'kopia') setup.draft[k] = shareLocal(k.slice(6, -5)); });
  // the partner levels (2.42): every unit that can travel to every partner — or to none
  presetPartners(presetToPartner(kind), has);
  const before = { ...setup.levels };
  // a level picked for everything: like a click on each row (at «local + Kopia» a source of its own, setupDeriveItems())
  m.apps.forEach((a) => { if (has('app:' + a.id)) { setup.levels['app:' + a.id] = lv; setup.viaShare.delete('app:' + a.id); } });
  m.vms.forEach((x) => {
    if (!has('vm:' + x.name) || presetVmKeep(x)) return;
    // from «not» up: freeze or pause proposed again, like a click on its row (a VM of its own kept running at «not»)
    if (!before['vm:' + x.name]) dset(`vm|${x.name}|prepare`, undefined);
    setup.levels['vm:' + x.name] = lv;
    setup.viaShare.delete('vm:' + x.name);
  });
  plan.shares.forEach((sh) => {
    if (sh.exists && has('share:' + sh.name) && !presetKeep(sh, plan)) dset(`share|${sh.name}|mode`, lv === 1 ? shareLocal(sh.name) : LV[lv]);
  });
  if (dget('flash|mode', 'off') === 'off') dset('flash|mode', plan.flash && plan.flash.dataset ? 'snapshot' : 'tar');
  if (dget('libvirt|mode') === 'off') dset('libvirt|mode', 'tar');
  setupDerive();
  m.apps.forEach((a) => { if (has('app:' + a.id)) setup.held[a.id] = presetHold(a, before['app:' + a.id] ?? 0); });
  setupDerive();
  if (offsite) waitingFolders().forEach((w) => { if (!w.owner && has(`wait:${w.share}/${w.dir}`)) waitSet(w, 'kopia'); });
}

/**
 * The partner lists of a default: on — every share, VM and the backup place that is a dataset of its own (partner_ok)
 * goes to every partner; off — to none. Only the items `has` names (a default for new things: the new ones)
 */
function presetPartners(on, has) {
  const plan = setup.plan;
  const ids = setupPartners().map((p) => p.id);
  if (!ids.length) return;
  const set = (key, ok) => { if (on && ok) dset(key, [...ids]); else if (!on) dset(key, []); };
  const place = dget('general|dumps_share', '');
  plan.shares.forEach((sh) => {
    if (!sh.exists || !has('share:' + sh.name)) return;
    // kept here for a partner, or its share holds other things: a default for the units is no word on it
    if (sh.name === place) { const local = placeLocal(); if (!on) dset(PLACE_KEY, []); else if (sh.partner_ok && placeAlone(sh)) dset(PLACE_KEY, ids.filter((id) => !local.includes(id))); }
    else set(`share|${sh.name}|partner`, !!sh.partner_ok);
  });
  (plan.vms || []).forEach((v) => { if (has('vm:' + v.name)) set(`vm|${v.name}|partner`, !!v.partner_ok); });
  (setup.model ? setup.model.apps : []).forEach((a) => { if (has('app:' + a.id)) { const ap = appPartner(a, plan); set(ap.key, ap.own); } });
}

/** Under the default «local + Kopia» a new share the engine finds big (over 500 GB) or can't size waits for the user (2026-10-08) */
const PRESET_NEW_ASK = ['big', 'size_unknown'];
const presetNewAsk = (sh, kind) => kind === 'kopia' && PRESET_NEW_ASK.includes(sh.why);

/**
 * What is new since the last setup (engine 2.21), as item keys like presetItemKeys(): an app whose containers are all
 * new (not in [docker] known - the plan's why, as setup.sh decides it), a VM without a section of its own (why new), a
 * share settings.ini has no section for (not a renamed one: its settings carry over), every folder the plan lists as
 * waiting. A new server has nothing new: everything is, and the default chosen there covers it.
 */
function setupNewItems(plan, saved) {
  const out = new Set();
  if (!plan || !plan.have_settings) return out;
  const apps = new Map();
  (plan.containers || []).forEach((c) => {
    if (c.kopia || c.why === 'office') return;
    const id = c.project ? 'stack:' + c.project : 'ct:' + c.name;
    apps.set(id, (apps.get(id) ?? true) && c.why === 'new');
  });
  apps.forEach((fresh, id) => { if (fresh) out.add('app:' + id); });
  (plan.vms || []).forEach((v) => { if (v.why === 'new') out.add('vm:' + v.name); });
  (plan.shares || []).forEach((sh) => {
    if (sh.exists && sh.why !== 'renamed_from' && (saved || {})[`share|${sh.name}|mode`] === undefined) out.add('share:' + sh.name);
    (sh.waiting || []).forEach((w) => out.add(`wait:${sh.name}/${w.dir}`));
  });
  return out;
}

/**
 * The default for new things on the new items only (`items`, from setupNewItems()): what presetApply() does to a row,
 * without its global side effects - Kopia isn't switched on or off, nothing set up changes, the flash and libvirt stay.
 * «local»: a new app local and held like any app (stopped for the snapshot when it writes into what is backed up,
 * a media server keeps running - presetHold), a new VM local and held (freeze or pause), a new share local, a new
 * folder nobody owns only local; «kopia» the same with Kopia - while Kopia is on, else local -, and a new share the
 * engine finds big or can't size left to the user. What the engine never backs up on its own stays as the plan says
 * (presetKeep, a VM it can't snapshot). «auto»: nothing - my proposals, new things wait for a decision.
 */
function presetApplyNew(kind, items) {
  if (!PRESETS.includes(kind) || kind === 'auto' || !items || !items.size) return;
  const m = setup.model;
  const plan = setup.plan;
  const lv = presetCardOf(kind) === 'kopia' && kopiaCopies() ? 2 : 1;
  if (presetToPartner(kind)) presetPartners(true, (k) => items.has(k));       // new units that can travel go to the partners too
  const apps = m.apps.filter((a) => items.has('app:' + a.id));
  apps.forEach((a) => { if (!savedOut('app', a.name) || levelOf('app:' + a.id) < lv) setup.levels['app:' + a.id] = lv; });
  m.vms.forEach((x) => {
    if (!items.has('vm:' + x.name) || presetVmKeep(x)) return;
    dset(`vm|${x.name}|prepare`, undefined);       // held like any VM: freeze or pause proposed (the engine's «none» kept it running until decided)
    setup.levels['vm:' + x.name] = lv;
  });
  plan.shares.forEach((sh) => {
    if (sh.exists && items.has('share:' + sh.name) && !presetKeep(sh, plan) && !presetNewAsk(sh, presetCardOf(kind))) dset(`share|${sh.name}|mode`, lv === 1 ? shareLocal(sh.name) : LV[lv]);
  });
  setupDerive();
  apps.forEach((a) => { setup.held[a.id] = presetHold(a, 0); });   // kept running so far only because it was new
  setupDerive();
  waitingFolders().forEach((w) => { if (!w.owner && items.has(`wait:${w.share}/${w.dir}`)) waitSet(w, lv === 2 ? 'kopia' : 'local'); });
}

/** The default for new things: the one chosen on this page, else the draft's (settings.ini's) - auto without one */
function presetNow() {
  const v = setup.choice ? setup.choice.kind : setup.draft && setup.draft['general|preset_new'];
  return PRESETS.includes(v) ? v : 'auto';
}

/**
 * A default chosen. `newOnly` (only with settings): only what is new gets it now, the draft's other choices stay;
 * otherwise every row gets it now (what the user chose in the draft goes). Either way it is the default for whatever
 * is new from now on, stored at Apply; nothing applied changes before.
 */
function presetChoose(kind, newOnly) {
  if (!PRESETS.includes(kind)) return;
  const all = !newOnly || !(setup.plan && setup.plan.have_settings);
  if (kind !== 'auto' || all) laterClear();
  setup.choice = { kind, all, items: null };
  if (!all) { setupDraftKeep(); return; }
  setupDraftFromPlan();
  setup.choice.items = presetItemKeys();
}
function presetForget() {
  setup.choice = null;
}
/** A default of the user's at work: what it changes is the user's, not proposals of mine */
const presetChosen = () => !!setup.choice || (presetNow() !== 'auto' && setup.newItems.size > 0);
/** Something changed by hand since the default (or since my proposal) */
const presetChanged = () => !!(setup.draft && setup.base) && setupEdits().length > 0;
const presetStartText = () => [setup.choice && setup.choice.all ? T('setup.preset.start', { name: T('setup.preset.' + setup.choice.kind) }) : '',
  presetNow() !== 'auto' && setup.plan && setup.plan.have_settings && !(setup.choice && setup.choice.all)
    ? T('setup.preset.new_sub', { name: T('setup.preset.' + presetNow()) }) : '',
  presetChanged() ? T('setup.preset.changed') : ''].filter(Boolean).join(' · ');

/** Whether «local + Kopia» can start here: not without a Kopia container; otherwise what isn't ready yet */
function presetKopiaState(plan) {
  const k = plan.kopia || {};
  if ((plan.P || {})['kopia|enabled'] !== 'yes' && copyTargets().length) return { ok: true, why: 'target' };      // a USB disk takes them: no Kopia of the server's own needed
  if (!k.container && !(k.candidates || []).length) return { ok: false, why: 'none' };
  if ((plan.P || {})['kopia|enabled'] !== 'yes') return { ok: true, why: 'unchecked' };      // off so far: never looked at
  if (k.problem && !['off', 'no_shares'].includes(k.problem)) return { ok: true, why: 'problem', problem: k.problem };
  return { ok: true, why: null };
}

/**
 * What goes to Kopia for the first time: the shares going there (`modeOf`) that didn't before - on a new server all
 * of them -, with their sizes as far as the plan knows them (a share on the array only after «Measure sizes»); and
 * the VMs whose disks go along for the first time - with their share, or as a source of their own (`vmLevel` 2) -
 * counted by what Kopia really reads: a VM's first upload reads its disk files whole, a sparse vdisk's holes as
 * zeros (engine 2.26: the plan's `apparent` beside `bytes`, what the files take - a 1.6 TB vdisk holding 21 GB is
 * 1.6 TB of reading), so a share's measured size (what its files take) grows by the gap. `vms`, `vm_bytes` (what
 * their disks are) and `vm_used` (what they hold) say so in words.
 */
function firstUpload(modeOf, vmLevel) {      // (staysHere(): below)
  const plan = setup.plan;
  const O = plan.have_settings && (plan.O || {})['kopia|enabled'] === 'yes' ? plan.O : {};
  const out = { bytes: 0, shares: [], unknown: [], vms: [], vm_bytes: 0, vm_used: 0 };
  plan.shares.forEach((sh) => {
    if (!sh.exists || modeOf(sh) !== 'kopia' || O[`share|${sh.name}|mode`] === 'kopia') return;
    out.shares.push(sh.name);
    const size = shareBytes(sh);
    if (size === null || size < 0) out.unknown.push(sh.name);
    else out.bytes += Math.max(0, size - (vmLevel ? staysHere(sh.name, vmLevel) : 0));
  });
  const shareOf = (name) => plan.shares.find((sh) => sh.name === name);
  (setup.model ? setup.model.vms : []).forEach((x) => {
    const v = x.v;
    const lvl = vmLevel ? vmLevel(x) : 0;
    // with its share - unless it is below «local + Kopia» there: then setupDerive() leaves its folder out of Kopia
    const goes = lvl === 2 || x.shares.some((n) => shareOf(n) && shareOf(n).exists && modeOf(shareOf(n)) === 'kopia'
      && !(vmLevel && x.folders.some((f) => f.share === n)));
    if (!(v.apparent > 0) || !goes) return;
    // went before: with its share, or as its own source (same repository - nothing is read twice)
    if (O[`vm|${x.name}|kopia`] === 'yes' || x.shares.some((n) => O[`share|${n}|mode`] === 'kopia')) return;
    out.vms.push(x.name);
    out.vm_bytes += v.apparent;
    out.vm_used += v.bytes || 0;
    // its share's size (when counted above) holds what its disks take; the first upload reads what they are
    out.bytes += x.shares.some((n) => out.shares.includes(n)) ? Math.max(0, v.apparent - (v.bytes || 0)) : v.apparent;
  });
  return out;
}
/** What the disks of VMs below «local + Kopia», open or not, take of a share: their folders stay out of its source - and out of its size */
const staysHere = (share, vmLevel) => (setup.model ? setup.model.vms : []).filter((x) => vmLevel(x) < 2 && x.shares.length === 1 && x.folders.some((f) => f.share === share))
  .reduce((n, x) => n + (x.v.bytes || 0), 0);
/** «local + Kopia» before it is chosen: every share the engine doesn't keep, every VM it can snapshot */
const presetKopiaMode = (sh) => (presetKeep(sh, setup.plan) ? (setup.plan.P || {})[`share|${sh.name}|mode`] : 'kopia');
const presetKopiaVm = (x) => (presetVmKeep(x) ? 0 : 2);
const draftMode = (sh) => dget(`share|${sh.name}|mode`, 'off');
const draftVm = (x) => levelOf('vm:' + x.name);
/**
 * «local + Kopia» for what is new only, before it is chosen: the new shares it sends (not the big or unknown ones), the
 * shares new VMs and apps then take to Kopia with them (setupDerive() locks them so), the new VMs
 */
function presetNewMode(sh) {
  const n = setup.newItems;
  const m = setup.model || { vms: [], apps: [] };
  const pulled = [...m.vms.filter((x) => n.has('vm:' + x.name) && !presetVmKeep(x)).flatMap((x) => x.shares),
    ...m.apps.filter((a) => n.has('app:' + a.id)).flatMap((a) => a.folders.map((f) => f.share))];
  return (n.has('share:' + sh.name) && !presetKeep(sh, setup.plan) && !presetNewAsk(sh, 'kopia')) || pulled.includes(sh.name) ? 'kopia' : draftMode(sh);
}
const presetNewVm = (x) => (setup.newItems.has('vm:' + x.name) && !presetVmKeep(x) ? 2 : draftVm(x));

/**
 * What goes to Kopia's own repository («main») with this Apply and doesn't go there today, each with its size (2.0.4: with a USB
 * disk as the only target every share stands at «here and on all targets» - one tick, «Back up to USB, NAS or cloud», sent
 * them all off the premises, and the dialog said «Offsite (Kopia): no → yes»). Rows {name, bytes: null not measured, with: the VMs whose
 * disks lie in it, without: what of it stays here (apps and VMs below that level, open ones too), place: the backup place}, the biggest first, not measured on top; `bytes` their sum as firstUpload() reckons it (what Kopia really
 * reads), `unknown` how many have no size, `measure`: shares «Measure sizes» can size. null: nothing new goes there
 */
function firstOut() {
  if (!setup.draft || !setup.model || dget('kopia|enabled') !== 'yes') return null;
  const plan = setup.plan;
  const O = plan.have_settings && (plan.O || {})['kopia|enabled'] === 'yes' ? plan.O : {};
  const up = firstUpload(draftMode, draftVm);
  const ruled = (list, dir) => (list || []).some((r) => r === `/${dir}/` || r === `/${ruleName(dir)}/`);
  const here = (x, share) => x.folders.some((f) => f.share === share && ruled(dget(`share|${share}|kopia_ignore`, []), f.dir));
  const rows = up.shares.map((name) => {
    const b = shareBytes(plan.shares.find((sh) => sh.name === name));
    return { name, bytes: b === null || b < 0 ? null : Math.max(0, b - staysHere(name, draftVm)), with: [], place: name === dget('general|dumps_share', ''),
      without: [...setup.model.vms, ...setup.model.apps].filter((x) => here(x, name)).map((x) => x.name) };
  });
  const row = (name, bytes) => rows.push({ name, bytes, with: [], without: [], place: false });
  setup.model.vms.filter((x) => up.vms.includes(x.name)).forEach((x) => {
    const home = rows.find((r) => x.shares.includes(r.name));
    if (!home) { row(T('setup.new_vm', { name: x.name }), x.v.apparent); return; }
    home.with.push(x.name);
    if (home.bytes !== null) home.bytes += Math.max(0, x.v.apparent - (x.v.bytes || 0));
  });
  // an app or VM at this level whose share goes there already (or stays local): its own folder is new there, its size only
  // known while the folder waits as a new one
  const waits = (f) => ((plan.shares.find((sh) => sh.name === f.share) || {}).waiting || []).find((y) => y.dir === f.dir);
  const dirBytes = (f) => { const w = waits(f); return w && Number.isInteger(w.bytes) ? w.bytes : null; };
  // there with its share so far, or in a share that is a row above
  const goes = (f) => up.shares.includes(f.share) || (O[`share|${f.share}|mode`] === 'kopia' && !ruled(O[`share|${f.share}|kopia_ignore`], f.dir) && !waits(f));
  setup.model.apps.forEach((a) => {
    if (dget(`app|${a.name}|kopia`) !== 'yes' || O[`app|${a.name}|kopia`] === 'yes') return;
    const folders = appFoldersAll(a);
    if (folders.length && folders.every(goes)) return;
    const sizes = folders.map(dirBytes);
    row(T('setup.new_app', { name: a.name }), sizes.length && !sizes.includes(null) ? sizes.reduce((x, y) => x + y, 0) : null);
  });
  setup.model.vms.forEach((x) => {
    if (dget(`vm|${x.name}|kopia`) !== 'yes' || O[`vm|${x.name}|kopia`] === 'yes' || up.vms.includes(x.name)) return;
    if (x.folders.length ? x.folders.every(goes) : x.shares.some((n) => up.shares.includes(n) || O[`share|${n}|mode`] === 'kopia')) return;
    row(T('setup.new_vm', { name: x.name }), x.v.apparent > 0 ? x.v.apparent : null);
  });
  // a new folder of no app or VM the user sends there, in a share that goes already
  waitingFolders().filter((w) => !w.owner && !up.shares.includes(w.share) && waitChoice(w) === 'kopia').forEach((w) => row(`${w.share}/${w.dir}`, Number.isInteger(w.bytes) ? w.bytes : null));
  if (dget('flash|mode') === 'snapshot' && O['flash|mode'] !== 'snapshot') row(flashLabel(plan), null);
  if (!rows.length) return null;
  rows.sort((x, y) => (x.bytes === null ? 0 : 1) - (y.bytes === null ? 0 : 1) || (y.bytes || 0) - (x.bytes || 0) || x.name.localeCompare(y.name));
  return { rows, bytes: rows.reduce((n, r) => n + (r.bytes || 0), 0), unknown: rows.filter((r) => r.bytes === null).length, measure: up.unknown.length > 0, up };
}
/** … on the page (under the tick) and in the dialog before Apply: the list, its sum, how long, what it costs, and how something stays here */
function firstOutBox(onMeasure) {
  const out = firstOut();
  if (!out) return null;
  const box = el('div', 'callout warn bk-firstout');
  // a repository on a USB disk or on this server's own disks is no place off the premises
  box.appendChild(el('p', '', T(['usb', 'local'].includes(mainLevel()) ? 'setup.out.title_here' : 'setup.out.title', { n: out.rows.length })));
  const ul = el('ul', 'shortlist');
  out.rows.forEach((r) => {
    const more = [r.place ? T(dget('flash|mode', 'off') === 'tar' ? 'setup.out.place_flash' : 'setup.out.place') : '', r.with.length ? T('setup.out.with_vm', { list: r.with.join(', ') }) : '',
      r.without.length ? T('setup.out.without', { list: r.without.length > 6 ? `${r.without.slice(0, 6).join(', ')} …` : r.without.join(', ') }) : ''].filter(Boolean);
    const li = el('li', '', r.name + (more.length ? ` (${more.join('; ')})` : ''));
    li.appendChild(el('span', '', r.bytes === null ? T('setup.out.unmeasured') : fmt.size(r.bytes)));
    ul.appendChild(li);
  });
  box.appendChild(ul);
  const sum = el('p', 'bk-upload-size', out.unknown === out.rows.length ? T('setup.out.sum_unknown')
    : T(out.unknown ? 'setup.out.sum_least' : 'setup.out.sum', { size: fmt.size(out.bytes), n: out.unknown }));
  if (out.measure && canPlan() && !(setup.status && setup.status.running)) {
    const b = button(T('setup.measure'), 'small plain', () => { if (onMeasure) onMeasure(); setupPlan(true); });
    b.title = T('setup.measure_hint');
    sum.append(' ', b);
  }
  box.appendChild(sum);
  if (out.bytes > 0 && !['usb', 'local'].includes(mainLevel())) {
    box.appendChild(el('p', '', T(out.unknown ? 'setup.preset.kopia_time_least' : 'setup.preset.kopia_time', { time: fmt.duration(out.bytes * 8 / (UPLOAD_MBIT * 1e6)), speed: `${UPLOAD_MBIT} Mbit/s` })));
    box.appendChild(el('p', '', T('setup.preset.kopia_cost')));
  }
  box.appendChild(el('p', '', T(copyTargets().length ? 'setup.out.keep_all' : 'setup.out.keep', { local: T('setup.mode.snapshot') })));
  return box;
}

/** The first upload in words: how much, what isn't measured, how long at 100 Mbit/s, what it costs */
function uploadLines(up, measure) {
  const out = [];
  if (!up.shares.length && !up.vms.length) return out;
  out.push(el('div', 'bk-upload-size', T('setup.preset.kopia_size', { n: up.shares.length, size: fmt.size(up.bytes) })));
  if (up.vms.length) {
    out.push(el('div', '', T('setup.preset.kopia_vms', { n: up.vms.length, list: up.vms.length > 6 ? `${up.vms.slice(0, 6).join(', ')} …` : up.vms.join(', '),
      size: fmt.size(up.vm_bytes), used: fmt.size(up.vm_used) })));
  }
  if (up.unknown.length) {
    const list = up.unknown.length > 6 ? `${up.unknown.slice(0, 6).join(', ')} …` : up.unknown.join(', ');
    const line = el('div', '', T('setup.preset.kopia_unknown', { n: up.unknown.length, list }));
    if (measure && canPlan() && !(setup.status && setup.status.running)) line.append(' ', button(T('setup.measure'), 'small plain', () => setupPlan(true)));
    out.push(line);
  }
  if (up.bytes > 0 && !onlyUsb()) {           // a USB disk: no upload, nothing it costs
    const time = fmt.duration(up.bytes * 8 / (UPLOAD_MBIT * 1e6));
    out.push(el('div', '', T(up.unknown.length ? 'setup.preset.kopia_time_least' : 'setup.preset.kopia_time', { time, speed: `${UPLOAD_MBIT} Mbit/s` })));
  }
  if (!onlyUsb()) out.push(el('div', '', T('setup.preset.kopia_cost')));
  return out;
}

/** What every start leaves as it is: the shares the engine keeps, the VMs it can't snapshot */
function presetKeptList() {
  const plan = setup.plan;
  const out = plan.shares.filter((sh) => sh.exists).map((sh) => [sh.name, presetKeep(sh, plan)]).filter(([, w]) => w)
    .map(([name, w]) => T('setup.preset.keep.' + w, { name }));
  (setup.model ? setup.model.vms : []).forEach((x) => {
    const w = presetVmKeep(x);
    if (w) out.push(T('setup.preset.keep.' + w, { name: x.name }));
  });
  return out;
}

/** Where to read up on Kopia: the Consultant (he sets a container and its repository up), else the team lead */
function kopiaHelpLink() {
  const adv = Office.desks.get('advisor');
  const a = el('a', '', T(adv && adv.hired ? 'setup.preset.kopia_advisor' : 'setup.k_caretaker'));
  a.href = adv && adv.hired ? '#/advisor' : '#/caretaker';
  return a;
}

/** A card's honest notes: what a default doesn't protect against, what it needs and costs (`newOnly`: for what is new) */
function presetNotes(kind, kst, measure, newOnly) {
  const plan = setup.plan;
  const out = [];
  const note = (text, cls) => {
    const p = el('p', 'bk-preset-note' + (cls ? ' ' + cls : ''), text);
    out.push(p);
    return p;
  };
  if (kind === 'auto') return out;
  if (kind === 'local') note(T('setup.preset.local_note'), 'warn');
  if (kind === 'partner') note(T('setup.preset.partner_note'));
  if (kind === 'kopia') {
    if (!kst.ok) {
      // engine 2.54: Docker switched off - no Kopia container can run, the reason and where to switch it on
      if (plan.docker_service === false) note(T('setup.k_problem.docker_off'), 'warn');
      else note(T('setup.preset.kopia_none'), 'warn').append(' ', kopiaHelpLink());
      return out;
    }
    if (kst.why !== 'target') note(T('setup.preset.kopia_repo'));
    if (kst.why === 'problem') {
      const problem = kopiaProblemText(kst.problem, plan.kopia.container || 'kopia', plan);
      note(T('setup.preset.kopia_not_ready', { problem }), 'warn').append(' ', kopiaHelpLink());
    }
    if (newOnly && !kopiaCopies()) {
      note(T('setup.preset.kopia_off_new'), 'warn');       // a default for new things never switches Kopia on
      return out;
    }
    if (kst.why === 'unchecked') note(T('setup.kopia_recheck'));
    // the draft says it once this is chosen so; before, what it would send
    const now = setup.choice && setup.choice.kind === 'kopia' && setup.choice.all === !newOnly;
    const up = now ? firstUpload(draftMode, draftVm) : newOnly ? firstUpload(presetNewMode, presetNewVm) : firstUpload(presetKopiaMode, presetKopiaVm);
    if (newOnly && !up.shares.length && !up.vms.length) note(T('setup.preset.kopia_new_none'));
    const lines = uploadLines(up, measure);
    if (lines.length) {
      const box = el('div', 'bk-preset-note bk-upload');
      lines.forEach((l) => box.appendChild(l));
      out.push(box);
    }
  }
  return out;
}

/**
 * The ⟦Container Path⟧ the repository's sources of this identity were made under (2026-12-12, the tester of 1.99.8: on a new
 * server the setup asked for /mnt/addons/… → /mnt/addons/…, which would start every old source anew). Engine 2.87.4 says
 * it (`kopia.old_root`, null: none that is provably the office's). An older plan: from the sources of the same user@host whose
 * path only the office makes (<root>/.apps/…, <root>/.vms/…, <root>/_flash), the most common one — the user's own
 * (/source/photos) say nothing about it; null when there are none.
 */
function kopiaOldRoot(plan) {
  const k = plan && plan.kopia;
  if (k && k.old_root !== undefined) return typeof k.old_root === 'string' && /^\/[^\u0000-\u001f\u007f]{1,200}$/.test(k.old_root) ? k.old_root : null;
  if (!k || !k.identity || !Array.isArray(k.sources)) return null;
  const count = new Map();
  k.sources.forEach((o) => {
    const src = typeof o.source === 'string' ? o.source : '';
    if (!src.startsWith(k.identity + ':/') || o.state === 'foreign' || o.state === 'own') return;
    const parts = src.slice(k.identity.length + 1).split('/').filter(Boolean);
    const last = parts.pop();
    if (['.apps', '.vms'].includes(parts[parts.length - 1])) parts.pop();
    else if (last !== '_flash') return;
    if (!parts.length) return;
    const root = '/' + parts.join('/');
    count.set(root, (count.get(root) || 0) + 1);
  });
  let best = null;
  count.forEach((n, root) => { if (!best || n > count.get(best)) best = root; });
  return best;
}
/** A Kopia problem in words; no mapping on a server whose repository has old sources: their ⟦Container Path⟧ proposed */
function kopiaProblemText(problem, name, plan) {
  const old = problem === 'no_mapping' ? kopiaOldRoot(plan) : null;
  if (old && old !== plan.mount_root) return T('setup.k_problem.no_mapping_old', { name, root: plan.mount_root, old });
  return T('setup.k_problem.' + problem, { name, root: plan.mount_root });
}
/**
 * The mapping there, under another ⟦Container Path⟧ than the repository's old sources of this identity (a server never set
 * up here): Apply would start every source anew beside the old ones — said with the path to take, never changed for him
 */
function kopiaRootMismatch(plan) {
  const k = plan && plan.kopia;
  const main = k && (k.mappings || []).find((m) => m.main);
  const old = kopiaOldRoot(plan);
  if (!main || !old || plan.have_settings) return null;
  const now = String(main.target || '').replace(/\/+$/, '');
  return now && now !== old ? { now, old, host: main.source } : null;
}

/** The shares Unraid names as the place for app configs and VMs (engine 2.37, the plan's app_share) - joined as words */
function appSharesText() {
  const names = (setup.plan.shares || []).filter((x) => Array.isArray(x.app_share) && x.app_share.length).map((x) => x.name);
  if (!names.length) return '';
  try { return new Intl.ListFormat(Office.lang, { type: 'conjunction' }).format(names); } catch { return names.join(', '); }
}

/**
 * Under the cards, once for every start: what stays as it is, media servers, new folders (engine 2.37: they go with a
 * share that goes offsite; in the app/VM shares their app or VM decides), what comes later
 */
function presetCommon() {
  const plan = setup.plan;
  const kept = presetKeptList();
  const apps = appSharesText();
  const text = [kept.length ? T('setup.preset.kept', { list: kept.join(', ') }) : '',
    setup.model.apps.some((a) => a.members.some((n) => (plan.containers.find((c) => c.name === n) || {}).media)) ? T('setup.preset.media') : '',
    apps ? T('setup.preset.folders_follow', { list: apps }) : T('setup.preset.folders_follow_none'),
    plan.have_settings ? T('setup.preset.new_later') : ''].filter(Boolean).join(' ');
  return text ? el('p', 'role bk-preset-common', text) : null;
}

/** The three defaults as cards, a radio group: `current` marked, a click or Enter picks one (`onPick(kind, card)`); below them what holds for all */
function presetCards(current, onPick, measure, newOnly) {
  const plan = setup.plan;
  const g = el('div', 'bk-presets');
  g.setAttribute('role', 'radiogroup');
  g.setAttribute('aria-label', T('setup.preset.title'));
  const busy = !!(setup.status && setup.status.running);
  const kst = presetKopiaState(plan);
  const cards = presetCardsOf();
  const partnerNames = setupPartners().map((p) => p.name).join(', ');
  presetCards.partnerTick = presetCards.partnerTick === undefined ? true : presetCards.partnerTick;      // the offsite card's «also to the partner» (on until unticked)
  if (current === 'kopia_partner') presetCards.partnerTick = true;
  else if (current === 'kopia') presetCards.partnerTick = false;
  cards.forEach((kind) => {
    const on = kind === presetCardOf(current);
    const off = busy || (kind === 'kopia' && !kst.ok);
    const c = el('div', 'bk-preset' + (on ? ' on' : '') + (off ? ' off' : ''));
    c.dataset.preset = kind;
    c.setAttribute('role', 'radio');
    c.setAttribute('aria-checked', String(on));
    if (off) c.setAttribute('aria-disabled', 'true');
    else c.tabIndex = 0;
    const head = el('div', 'bk-preset-head');
    head.appendChild(el('strong', '', T('setup.preset.' + kind)));
    if (on) head.appendChild(chip(T('setup.preset.chosen'), 'accent'));
    if (on && kind === presetNow() && presetChanged()) head.appendChild(chip(T('setup.preset.changed'), 'quiet'));
    c.appendChild(head);
    c.appendChild(el('p', '', T(kind === 'auto' ? (plan.have_settings ? 'setup.preset.auto_have' : 'setup.preset.auto_new')
      : newOnly ? `setup.preset.${kind}_new_text` : `setup.preset.${kind}_text`, { partners: partnerNames })));
    presetNotes(kind, kst, measure, newOnly).forEach((n) => c.appendChild(n));
    // the offsite card with a pair: one line «also to {partner}» (on) — the default is then kopia_partner (2.42)
    const kindOf = () => (kind === 'kopia' && partnerNames && presetCards.partnerTick ? 'kopia_partner' : kind);
    if (kind === 'kopia' && partnerNames) {
      const line = el('label', 'check bk-preset-tick');
      const cb = el('input');
      cb.type = 'checkbox';
      cb.checked = presetCards.partnerTick;
      cb.disabled = off;
      cb.onchange = () => { presetCards.partnerTick = cb.checked; if (on) onPick(kindOf(), c); };
      const tickText = el('span', '', T('setup.preset.kopia_partner_tick', { partners: partnerNames }));
      // on a card not chosen the tick only waits for the card (2026-10-17, silent controls: a click that did nothing visible)
      if (!on && !off) tickText.appendChild(el('small', '', T('setup.preset.kopia_partner_tick_wait')));
      line.append(cb, tickText);
      c.appendChild(line);
    }
    const pick = (e) => {
      if (off || (e && e.target && e.target.closest && e.target.closest('a, button, input, label'))) return;   // its links, buttons and the tick keep their click
      onPick(kindOf(), c);
    };
    c.onclick = pick;
    c.onkeydown = (e) => {
      if ((e.key === 'Enter' || e.key === ' ') && e.target === c) { e.preventDefault(); pick(e); }
    };
    g.appendChild(c);
  });
  const wrap = el('div', 'bk-preset-wrap');
  wrap.appendChild(g);
  const common = presetCommon();
  if (common) wrap.appendChild(common);
  return wrap;
}

/** A card picked on the page (a new server: for everything): without changes it starts at once, otherwise it asks first */
function presetPick(kind, card) {
  if (kind === presetNow() && !presetChanged()) return;           // that is the default already
  const go = () => {
    presetChoose(kind, false);
    Office.toast(T('setup.preset.done', { name: T('setup.preset.' + kind) }));
    Office.keepInPlace(card, () => renderSetup());
  };
  if (!setup.plan.have_settings && !presetChanged()) { go(); return; }
  Office.dialog({
    title: T('setup.preset.confirm_title'),
    body: T(setup.plan.have_settings ? 'setup.preset.replace' : 'setup.preset.replace_new'),
    buttons: [{ text: Office.t('common.cancel') }, { text: T('setup.preset.confirm_go'), kind: '', act: () => { go(); return true; } }],
  });
}

/** On a new server: the default's cards at the top of the page, my proposal chosen until another one is */
function presetSection() {
  const s = section(T('setup.preset.title'), T('setup.preset.sub'), { place: 'setup.preset.title' });
  s.classList.add('bk-preset-section');
  s.appendChild(presetCards(presetNow(), presetPick, true, false));
  return s;
}

/** With settings applied: a default chosen here (or one at work on new things) and what goes to Kopia for the first time */
function presetStartLine() {
  if (!setup.draft || !(setup.choice || (presetNow() !== 'auto' && setup.newItems.size > 0))) return null;
  const out = el('div', 'bk-start');
  const text = presetStartText();
  if (text) out.appendChild(el('p', 'role', text));
  if (presetNow() === 'kopia') {
    const lines = uploadLines(firstUpload(draftMode, draftVm), true);
    if (lines.length) {
      const box = el('div', 'callout bk-upload');
      lines.forEach((l) => box.appendChild(l));
      out.appendChild(box);
    }
  }
  return out.childNodes.length ? out : null;      // «only what is new» with «Automatic» and nothing changed: nothing to say
}

/** Step 0 (engine 2.31, with settings): the default for new things, «change …» opens it; Kopia off under «local + Kopia» said */
function presetLine(plan) {
  if (plan.preset_new === undefined || !plan.have_settings || !setup.draft) return null;
  const kind = presetNow();
  const p = el('p', 'role bk-preset-line', kind === 'auto' ? T('setup.preset.line_auto') : T('setup.preset.line', { name: T('setup.preset.' + kind) }));
  const b = button(T('setup.preset.change') + ' …', 'small plain', presetDialog);
  b.disabled = !!(setup.status && setup.status.running);
  p.append(' ', b);
  if (kind === 'kopia' && !kopiaCopies()) p.appendChild(el('span', 'bk-preset-warn', ' ' + T('setup.preset.kopia_off_new')));
  return p;
}

/**
 * A new row's chip (engines 2.21/2.31): «new — please decide» while there is no default, or when the default leaves it
 * to the user (`ask`: 'big' - a big new share under «local + Kopia» -, 'keep' - a share the engine never backs up on its
 * own), else «new — default: … — change?» - a click opens the default
 */
function newChip(ask, share) {
  const kind = presetNow();
  // a new share is backed up by nothing until the setup takes it (the truth review T07) — an app or VM stays in its share's snapshot
  if (kind === 'auto' || ask) return chip(T('setup.new_chip'), 'accent', T(ask === 'big' ? 'setup.new_ask_hint' : share ? 'setup.new_chip_share_hint' : 'setup.new_chip_hint'));
  const b = el('button', 'chip accent bk-newchip', T('setup.new_chip_preset', { name: T('setup.preset.' + kind) }));
  b.type = 'button';
  b.title = T('setup.new_chip_hint_' + kind);
  b.onclick = (e) => { e.stopPropagation(); presetDialog(); };
  return b;
}
/** A big new share's size beside «please decide» under «local + Kopia» */
const newSizeChip = (sh) => chip(shareBytes(sh) === null ? T('setup.new_size_unknown') : T('setup.new_big', { size: shareSize(sh) }),
  'warn', T('setup.new_ask_hint'));

/** «Apply to everything now» / «Only to what is new — my settings stay» (a server with settings) */
function presetScope(newOnly, onChange) {
  const f = el('div', 'field bk-preset-scope');
  const opts = el('div', 'bk-asleep-opts');
  f.appendChild(opts);
  ['all', 'new'].forEach((o) => {
    const label = el('label', 'check');
    const input = el('input');
    input.type = 'radio';
    input.name = 'bk-preset-scope';
    input.checked = (o === 'new') === newOnly;
    input.onchange = () => onChange(o === 'new');
    const span = el('span', '', T('setup.preset.scope_' + o));
    span.appendChild(el('small', '', T('setup.preset.scope_' + o + '_hint')));
    label.append(input, span);
    opts.appendChild(label);
  });
  return f;
}

/** With settings applied: the default in a dialog - for what is new only (the settings stay) or for everything now */
function presetDialog() {
  if (!setup.plan || !setup.draft) return;
  let pick = presetNow();
  let newOnly = !!setup.plan.have_settings;
  const box = el('div', 'bk-preset-dialog');
  const draw = (focus) => {
    box.innerHTML = '';
    if (setup.plan.have_settings) box.appendChild(presetScope(newOnly, (v) => { newOnly = v; draw(); }));
    if (!newOnly) box.appendChild(el('p', 'callout', T('setup.preset.replace')));
    box.appendChild(presetCards(pick, (kind) => { pick = kind; draw(kind); }, false, newOnly));
    if (focus) box.querySelector(`[data-preset="${focus}"]`).focus();
  };
  draw();
  Office.dialog({
    title: T('setup.preset.dialog_title'),
    body: box,
    wide: true,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('setup.preset.go'), kind: '', act: () => {
        presetChoose(pick, newOnly);
        Office.toast(T(newOnly ? 'setup.preset.done_new' : 'setup.preset.done', { name: T('setup.preset.' + pick) }));
        renderSetup();
        return true;
      } },
    ],
  });
}

/** The bar at the bottom: how many changes, apply */
function setupBar() {
  const spec = page === 'setup' ? setupBarSpec() : null;
  const bar = Office.selbar(spec);
  // a button's title (core.js's bar has none): «Prüfen…» grey says why
  const box = bar && bar.sub && bar.sub.parentNode ? bar.sub.parentNode.parentNode : null;
  const btns = box && box.querySelectorAll ? box.querySelectorAll('.selbar-buttons button') : [];
  (spec ? spec.buttons : []).forEach((b, i) => { if (b.title && btns[i]) btns[i].title = b.title; });
}

/** The bar's spec for the setup page as it stands (null: no bar) — pure, tests/run.php testSetupFirstPlace */
function setupBarSpec() {
  if (!setup.plan || !setup.draft) return null;
  const fresh = !setup.plan.have_settings;     // nothing set up yet: Apply is how it starts
  // what Apply really changes in settings.ini, split (2026-10-10: «1 Vorschlag von mir und 1 Änderung von dir»):
  // the user's (a key they touched here) and mine (what changes although they clicked nothing — a proposal)
  const split = fresh ? { mine: [], yours: [] } : setupSplit();
  const proposals = split.mine.length;
  const edits = fresh ? setupEdits().length : split.yours.length;
  const busy = setup.status && setup.status.running;
  const discard = { text: T('setup.discard'), kind: 'plain', disabled: (!edits && (fresh || !proposals)) || busy, act: () => {
    if (!edits) Office.store('backup.proposals_dismissed', String(setup.plan.time || ''));   // proposals only: not now
    setup.no.clear();
    laterBack();
    setupDraftFromPlan();
    renderSetup();
  } };
  // the first step (2026-10-21): no backup place yet — the page is that step alone, nothing to apply (setupApply()'s toast
  // stays the last guard, for a page drawn before)
  if (setupNoPlace()) return null;
  if (!edits && !fresh && proposals <= 0) return null;      // nothing to apply: no bar that keeps offering it
  // proposals only, set aside with «Discard» for this plan (2026-10-09: the button was grey — no way to say no);
  // a new plan (another «Look at the server again», an update) offers again; the list of changes still shows them
  // 1.63.0 (a re-pairing on the test servers: the bar stayed away after an earlier «Discard»): a partnership that changed
  // at the Team Lead ([partner] sections) is never set aside — until applied, nothing goes to the new partner
  const dismissed = Office.store('backup.proposals_dismissed') === String(setup.plan.time || '')
    && !split.mine.some((id) => id.startsWith('partner|'));
  if (!edits && !fresh && dismissed) return null;
  const chosen = presetChosen();               // a start of the user's: what it changes is the user's, not proposals of mine
  return {
    title: fresh ? (edits ? T('setup.bar_changes', { n: edits }) : T('setup.bar_new'))
      : chosen ? T('setup.bar_changes', { n: edits + proposals })
      : [proposals ? T('setup.bar_proposals', { n: proposals }) : '', edits ? T('setup.bar_changes_yours', { n: edits }) : ''].filter(Boolean).join(' · '),
    sub: [chosen ? presetStartText() : '', T('setup.bar_sub', { when: fmt.relative(setup.plan.time) })].filter(Boolean).join(' · '),
    buttons: [
      discard,
      { text: T('setup.review'), disabled: busy || !Office.agent.running, act: setupApply },   // opens the list of changes; its dialog applies
    ],
  };
}

// ---- small form helpers
function field(label, input, hint) {
  const f = el('div', 'field');
  const l = el('label', '', label);
  f.append(l, input);
  if (hint) f.appendChild(el('small', '', hint));
  return f;
}
function textInput(key, pattern, placeholder) {
  const i = el('input', 'input small');
  i.value = dget(key, '') ?? '';
  if (placeholder) i.placeholder = placeholder;
  i.oninput = () => {
    const v = i.value.trim();
    const ok = !pattern || v === '' || pattern.test(v);
    i.classList.toggle('bad', !ok);
    if (ok) dset(key, v === '' && setup.plan.P[key] === undefined ? undefined : v);
  };
  return i;
}
function selectInput(key, options, labels) {
  const sel = el('select', 'picker');
  options.forEach((o) => sel.appendChild(new Option(labels ? labels(o) : o, o)));
  sel.value = dget(key, options[0]);
  sel.onchange = () => dset(key, sel.value);
  return sel;
}
function listInput(key, rows) {
  const ta = el('textarea', 'input mono');
  ta.rows = rows || 4;
  ta.value = (dget(key, []) || []).join('\n');
  ta.oninput = () => dset(key, ta.value.split('\n').map((x) => x.trim()).filter(Boolean));
  return ta;
}
function checkbox(text, checked, onchange, small) {
  const label = el('label', 'check');
  const input = el('input');
  input.type = 'checkbox';
  input.checked = !!checked;
  input.onchange = () => onchange(input.checked);
  const span = el('span', '', text);
  if (small) span.appendChild(el('small', '', small));
  label.append(input, span);
  return label;
}
const setupSection = (title, sub) => section(title, sub);

// ---- the setup's filter (2026-10-10; on Office.filterBar since the tiles rebuild, 2026-10-11): words (an app's, a VM's,
// a share's or a folder's name; accents folded; not kept: a new visit starts with every row) and «only what's new» (the
// rows marked new or waiting; not kept either). Rows that don't fit aren't drawn, a step with none says so in one line;
// «n of m fit» is the bar's. It only hides: no decision changes, nothing the user unfolded folds (setup.open stays).
let sfBar = null;
/** The bar: built once per visit (mount() drops it), so typing in it goes on while the page is drawn anew */
function setupFilter() {
  if (!sfBar) {
    sfBar = Office.filterBar({ key: 'backup.setup', label: T('setup.filter.label'),
      only: { text: T('setup.filter.only_new'), hint: T('setup.filter.only_new_hint') }, onChange: () => setupSwitcher().render() });
  }
  return sfBar;
}
/** Does a row fit? flt {words, onlyNew}; hay: its names (a string or a list); isNew: marked new / waiting */
function setupFits(flt, hay, isNew) {
  if (flt.onlyNew && !isNew) return false;
  return Office.fits(flt.words, [].concat(hay));
}
/** The filter of this drawing and what it met: rows in all (total), fitting (n), new ones (fresh), fitting in the step (step) */
let fitting = { flt: { words: [], onlyNew: false }, on: false, n: 0, total: 0, fresh: 0, step: 0 };
function fitStart() {
  const f = setupFilter().read();
  const flt = { words: f.words, onlyNew: f.only };
  fitting = { flt, on: !!(flt.words.length || flt.onlyNew), n: 0, total: 0, fresh: 0, step: 0 };
}
/** A row of a step: counted, true when it is drawn */
function fitRow(hay, isNew) {
  fitting.total++;
  if (isNew) fitting.fresh++;
  if (!setupFits(fitting.flt, hay, isNew)) return false;
  fitting.n++;
  fitting.step++;
  return true;
}
/** A step built with the filter: no row of it fits — its head and one line instead of its content */
function fitStep(build) {
  fitting.step = 0;
  const s = build();
  if (fitting.on && !fitting.step) {
    [...s.children].slice(1).forEach((c) => c.remove());
    s.appendChild(el('p', 'bk-filter-none', T('setup.filter.none')));
  }
  return s;
}
/** What is new on its row (the same rules as its chip): a VM, an app (or new containers in it), a share or its waiting folders */
const appIsNew = (a) => !!a.isNew || (a.newMembers || []).length > 0;
const shareIsNew = (sh, ws) => setup.newItems.has('share:' + sh.name) || ws.length > 0;

/**
 * After the steps drawn: «n of m fit» (of the steps under the row — the one chosen, or all), the switch «only what's new»
 * only while some step has something new (counted over every step, not only the one shown — setupNewCounts()), and the
 * chosen step as the note line's chip: «The list shows only: [2 · Your apps ×] · 8 of 8 fit», its × and «Show all» = every
 * step again — for a step with rows (VMs, apps, shares, old sources) or while words or «only what's new» filter (a step
 * of fields alone would read «0 of 0 fit»). The switcher's sw.note() names only a filter tile; a step's tile is a section
 * tile (kept as backup.setup.tile) — so the chip comes from here, through the bar's own `tile`.
 */
function setupFilterDone() {
  if (!sfBar) return;
  const id = setupSw ? setupSw.active() : '';
  const key = id && (fitting.total > 0 || fitting.on) ? (SETUP_TILES.find(([t]) => t === id) || [])[1] : '';
  const c = setup.plan && setup.model && setup.draft ? setupNewCounts(setup.plan) : { vms: 0, apps: 0, shares: 0 };
  sfBar.done(fitting.n, fitting.total, { tile: key ? T(key) : '', clear: () => setupSwitcher().clear(), onlyAvail: c.vms + c.apps + c.shares > 0 });
}
/** A new visit, or a deep link that must show its target: the whole setup again (words and «only what's new» off) */
function setupFilterReset() {
  setupFilter().reset();
}

/**
 * Where «Decide…» (the callout of what waits) or a row's «Change…» on the main page wants to go — the setup is made to
 * show it: the filter cleared (it would hide it); «waiting»: the first new thing in the order of the steps (a new VM, a
 * new app, a new share or a folder waiting in one) and the filter set to «only what's new»; the row unfolded where rows
 * unfold (a share's; a waiting folder: its share's row, the waiting folders are under it). Returns {anchor, part} for
 * Office.reveal() once drawn — scrolled into view and marked like the search's hit — or null.
 */
function setupFocus() {
  const f = setup.focus;
  setup.focus = null;
  setupFilterReset();
  if (!f) return null;
  if (f !== 'waiting') {
    if (f === 'place') return { anchor: 'partner.place', part: 'setup.kopia', name: T('partner.unit_place') };
    if (f.startsWith('vm:')) return { anchor: 'setup:' + f, part: 'setup.vms', name: f.slice(3) };
    if (f.startsWith('app:name:')) {      // «Retention at a glance»: settings.ini knows an app by its name, the setup's row by its id
      const a = ((setup.model && setup.model.apps) || []).find((x) => x.name === f.slice(9));
      return { anchor: a ? 'setup:app:' + a.id : 'setup:' + f, part: 'setup.apps', name: f.slice(9) };
    }
    if (f.startsWith('ct:')) return { anchor: 'setup:' + f, part: 'setup.apps', name: f.slice(3) };       // Kopia's own row (2.1.2)
    if (f.startsWith('app:')) return { anchor: 'setup:' + f, part: 'setup.apps', name: f.replace(/^app:(stack|ct):/, '') };
    return { anchor: 'setup:share:' + f, part: 'setup.shares', name: f };    // its row unfolded by the one who asked (protectionDetail())
  }
  const first = setupFirstNew();
  if (!first) return null;
  setupFilter().set({ only: true });
  if (first.open) setup.open.add(first.open);
  return { anchor: first.anchor, part: first.part, name: first.name };
}
/** The first new thing as the steps draw it: {anchor, part, open (a share's row to unfold)} or null */
function setupFirstNew() {
  const plan = setup.plan;
  const m = setup.model;
  if (!plan || !m || !setup.draft) return null;
  const vm = plan.vm_service ? m.vms.find((x) => x.isNew) : null;
  if (vm) return { anchor: 'setup:vm:' + vm.name, part: 'setup.vms', name: vm.name };
  const app = m.apps.find((a) => a.isNew) || m.apps.find(appIsNew);
  if (app) return { anchor: 'setup:app:' + app.id, part: 'setup.apps', name: app.name };
  const waits = waitingFolders();
  for (const sh of plan.shares || []) {
    const ws = waits.filter((w) => w.share === sh.name);
    const open = sh.exists ? sh.name : null;
    if (ws.length) return { anchor: `setup:wait:${ws[0].share}/${ws[0].dir}`, part: 'setup.shares', open, name: `${ws[0].share}/${ws[0].dir}` };
    if (shareIsNew(sh, ws)) return { anchor: 'setup:share:' + sh.name, part: 'setup.shares', open, name: sh.name };
  }
  return null;
}

// ---- rendering
function renderSetup() {
  const root = view;
  if (!root) return;
  root.innerHTML = '';
  const again = button(T('setup.replan'), 'plain', () => setupPlan(false));
  const measure = button(T('setup.measure'), 'plain', () => setupPlan(true));
  const forget = button(T('setup.forget_short') + ' …', 'plain', setupForget);
  // with settings applied, the three starts are a quiet entry here (on a new server they stand at the top of the page)
  const preset = button(T('setup.preset.open') + ' …', 'plain', presetDialog);
  const busy = setup.status && setup.status.running;
  [again, measure, forget].forEach((b) => { b.disabled = busy || !canPlan(); });
  preset.disabled = busy || !setup.draft;
  measure.title = T('setup.measure_hint');
  forget.title = T('help.forget');
  preset.title = T('setup.preset.sub');
  forget.hidden = !(setup.plan && setup.plan.have_settings);
  preset.hidden = forget.hidden;
  const pageSub = setup.plan && !setupNoPlace() ? T(setup.plan.have_settings ? 'setup.sub_have' : 'setup.sub_new') : '';   // the first step says its own
  root.appendChild(deskHeadOf('setup'));
  // the page's own head line under the tabs: its name, what it is, and the page's actions on the right
  const ph = el('div', 'bk-pagehead');
  const pt = el('div', 'bk-pagehead-text');
  pt.appendChild(el('div', 'bk-pagehead-title', T('setup.page')));
  if (pageSub) pt.appendChild(el('p', 'bk-pagehead-sub', pageSub));
  const guide = Office.place('guide', Office.guideLine(T('guide.line')));
  if (guide) pt.appendChild(guide);
  const pa = el('div', 'bk-pagehead-actions');
  pa.append(again, measure, preset, forget);
  ph.append(pt, pa);
  root.appendChild(ph);
  root.appendChild(Office.pageHelp(ID + '-setup', [
    [T('help.targets'), T('help.targets_text')],
    [T('help.files'), T('help.files_text')],
    [T('help.files_limits'), T('help.files_limits_text')],
    [T('help.files_read'), T('help.files_read_text')],
    [T('setup.preset.title'), T('help.preset_text')],
    [T('help.never'), T('help.never_text')],
    [T('help.partners'), T('help.partners_text')],
    [T('help.draft'), T('help.draft_text')],
    [T('setup.replan'), T('help.replan')],
    [T('setup.measure'), T('setup.measure_hint')],
    [T('help.reasons'), T('help.reasons_text')],
    [T('setup.more'), T('help.details')],
    [T('help.new'), T('help.new_text')],
    [T('help.filter'), T('help.filter_text')],
    [T('setup.apply'), T('help.apply')],
    [T('setup.forget_short'), T('help.forget')],
  ]));

  const untrusted = untrustedCallout();
  if (untrusted) root.appendChild(untrusted);
  if (setup.applied) root.appendChild(appliedCard(setup.applied));
  if (!busy && setup.plan && Date.now() / 1000 - setup.plan.time > SETUP_STALE) root.appendChild(el('p', 'callout warn', T('setup.bubble_old', { when: fmt.relative(setup.plan.time) })));
  if (!busy && !setup.plan && state && state.running) root.appendChild(el('p', 'callout', T('setup.bubble_backup_runs')));
  if (!busy && !setup.plan && !(state && state.running) && setup.status && setup.status.result === 'failed') root.appendChild(setupFailedCallout(setup.status));
  else if (!busy && !setup.plan && !(state && state.running)) root.appendChild(el('p', 'callout running', T('setup.bubble_loading')));
  if (busy) {
    const p = el('p', 'callout running');
    const mode = setup.status.mode;
    p.append(el('span', 'spin'), ' ', T(mode === 'apply' ? 'setup.applying_long' : mode === 'forget' ? 'setup.forgetting' : 'setup.planning_long'));
    root.appendChild(p);
  }
  if (!setup.plan) { setupBar(); return; }

  const plan = setup.plan;
  // the first step (2026-10-21, a fresh server: the whole setup opened without a backup place, the missing share a yellow
  // line among everything else): while the draft has none, «Einrichten» is this one step - the starts, the tiles, the
  // other steps, the bar and Apply come once it stands (a page left half-way lands here again: it follows the draft)
  if (setupNoPlace()) {
    setup.placeWas = true;
    root.appendChild(placeFirst(plan));
    setupBar();
    return;
  }
  // came from «Decide…» or «Change…» on the main page: the filter and the rows set so that it shows (setupFocus()) —
  // not while the plan is being made anew (SETUP_REPLAN, 2026-10-11 on a large server): the plan shown is the old one,
  // the new thing isn't in it yet, and the bar would switch «only what's new» off again (nothing new → onlyAvail false)
  const target = setup.focus && setup.model && setup.draft && !busy ? setupFocus() : null;
  const oldBox = oldServerBox();            // a new server whose Kopia holds an old one's copies: do they go on?
  if (oldBox) root.appendChild(oldBox);
  const start = plan.have_settings ? presetStartLine() : presetSection();   // a new server: where to start, the three cards;
  if (start) root.appendChild(start);                                       // set up: which start the draft came from, once chosen
  // the row of the steps and under it the step chosen (none: every step in order — the page as before the tiles); the ONE
  // filter bar stands between the row and the steps (typing in it while the page is drawn anew: the bar keeps its text,
  // focus and selection — setupFilterDone() gives them back after the steps)
  const sw = setupSwitcher();
  const bar = setupFilter().el;
  if (bar.parentNode !== sw.el) {
    [...sw.el.children].forEach((c) => { if (c !== sw.grid && c !== sw.body) c.remove(); });     // a bar of an earlier visit
    sw.el.insertBefore(bar, sw.body);
  }
  const fresh = setupNewHead();
  if (fresh) root.appendChild(fresh);
  root.appendChild(sw.el);
  // «Decide…» / «Change…»: the target's step shows alone (its tile picked like a link), then its row is revealed
  const tile = target ? STEP_TILE[target.part] : '';
  // the first step just done (a share made or chosen on it): «Grundlagen» opens with the backup place in view
  const placed = !!setup.placeWas;
  setup.placeWas = false;
  if (tile) sw.pick(tile, 'route'); else if (placed) setupPlaceStart(sw); else sw.render();
  setupBar();
  if (!tile && placed) setupShowPlace();
  if (target) Office.reveal(target.anchor, { part: target.part, name: target.name });
}

/** «No, for good, to all of it» over what is new (K25): the rows `fits` says; null while there is nothing to say it to more than once */
function noAllButton(fits = () => true) {
  if (noRows(fits).length < 2) return null;
  const b = el('button', 'btn small plain', T('setup.no_all'));
  b.type = 'button';
  b.title = T('setup.no_hint');
  b.disabled = !!(setup.status && setup.status.running);
  b.onclick = () => { noAll(fits); Office.keepInPlace(null, renderSetup); };
  return b;
}
/** Over the steps: how much waits for an answer (what was left open too), that «off» is one for good, and one button for all of it */
function setupNewHead() {
  if (!setup.plan.have_settings || !setup.model || setupNoPlace()) return null;
  const n = noRows().length;
  const no = setupNewRows().filter((x) => x.key && !x.owned && x.no).length;
  if (!n && !no) return null;
  const box = Office.place('setup.new', el('div', 'callout bk-newhead'));
  box.appendChild(el('span', '', [n ? T('setup.new_wait', { n }) : '', no ? T('setup.new_no', { n: no, review: T('setup.review') }) : ''].filter(Boolean).join(' ')));
  const b = noAllButton();
  if (b) box.append(' ', b);
  return box;
}

// ---- the steps as tiles (tiles v2, CLAUDE.md «Tiles», 2026-10-12): a row with a number tile per step; a click shows that
// step alone under the row, nothing chosen = every step in order, the second click = all again; the choice kept as
// backup.setup.tile, a step's route #/backup/setup/<tile>. Hints over the row stay at every click (the page's head line,
// the help, the applied card, the callouts, the start cards / start line); the filter bar is one for the whole page.
/** [tile id, lang key (the step's title: the tile's label, its place for the search)] in the steps' order */
const SETUP_TILES = [['basics', 'setup.kopia'], ['targets', 'setup.targets'], ['vms', 'setup.vms'], ['apps', 'setup.apps'], ['shares', 'setup.shares'],
  ['retention', 'setup.retention'], ['more', 'setup.general'], ['sources', 'setup.sources'], ['messages', 'setup.messages']];
/** The step (its place) a row of «Decide…» / «Change…» lies in → its tile */
const STEP_TILE = { 'setup.kopia': 'basics', 'setup.targets': 'targets', 'setup.vms': 'vms', 'setup.apps': 'apps', 'setup.shares': 'shares', 'setup.retention': 'retention',
  'setup.general': 'more', 'setup.sources': 'sources', 'setup.messages': 'messages' };
const setupRoute = (id) => `#/${ID}/setup/${id}`;
let setupSw = null;
/** First place (2026-10-12): the plan is in and no backup place is chosen on it — the page leads to «Grundlagen» first */
const setupNoPlace = () => !!(setup.plan && setup.draft && setup.model) && !setupPlaceStands();
/** The draft's backup place stands: chosen, and a share the plan finds (a share chosen once and gone since doesn't) */
function setupPlaceStands() {
  const ds = dget('general|dumps_share', '');
  return !!ds && (setup.plan.shares || []).some((x) => x.name === ds && x.exists !== false);
}
/**
 * The first step just done (a share made or chosen on it): the steps open on «Grundlagen» once, the backup place in
 * view. Never kept: backup.setup.tile stays what the user chose (none = every step).
 */
function setupPlaceStart(sw) {
  if (sw.active() !== 'basics') sw.pick('basics', 'start');     // 'start': shown, never kept (core's pick)
}
/**
 * The backup place in view: «Grundlagen»'s head at the top under Unraid's menu (on a phone the head stays there, sticky),
 * the place's field marked a moment like a place of the search
 */
function setupShowPlace() {
  const g = view && view.querySelector('.bk-place-field');
  const sec = g && g.closest('[data-section]');
  const head = sec && sec.querySelector('.section-head');
  if (!g || !head) return;
  const menu = document.getElementById('menu');
  const above = menu && /^(sticky|fixed)$/.test(getComputedStyle(menu).position) ? menu.offsetHeight : 0;
  window.scrollTo({ top: Math.max(0, Math.round(head.getBoundingClientRect().top + window.scrollY - above - 12)), behavior: 'auto' });
  g.classList.add('place-hit');
  setTimeout(() => g.classList.remove('place-hit'), 1800);
}
/** His word on the setup page while the first step waits: a share to create (or one to choose); '' else */
function bubblePlace() {
  if (!setupNoPlace()) return '';
  return T(placeFitting(setup.plan).length ? 'setup.bubble_place_choose' : 'setup.bubble_place');
}
/** The setup's row and its steps (core.js's section switcher) — one per page life, drawn anew with every plan and click */
function setupSwitcher() {
  if (setupSw) return setupSw;
  setupSw = Office.sections({
    id: `${ID}/setup`,           // the routes #/backup/setup/<tile>
    key: 'backup.setup.tile',
    bodyId: 'bk-setup-steps',
    grid: 'stats bk-setup-tiles',
    default: '',                 // the start: every step (the page as it always was)
    tiles: () => setupTileList(),
    wants: (sub) => SETUP_TILES.some(([id]) => id === sub),      // a route before the plan is in
  });
  return setupSw;
}
const oldSources = (plan) => ((plan.kopia && plan.kopia.sources) || []).filter((s) => (s.state === 'orphan' && !sourceTakenOver(s)) || s.state === 'gone');
/**
 * An app's or VM's name as the engine writes it into its Kopia source and its package (pkg_folder(), lib/common.sh): every
 * byte but A-Z a-z 0-9 . _ - becomes «_» (an umlaut is two bytes), a dot at the start too. «Windows 11», Unraid's own
 * default name, is `Windows_11` there (review 4: the page compared the two and never found the VM back).
 */
const safeNames = new Map();      // remembered: oldPlan() asks for every app and VM again on each of its trials (measured: 0.6 s with 100 apps)
function safeName(name) {
  const known = safeNames.get(name);
  if (known !== undefined) return known;
  let out = '';
  new TextEncoder().encode(String(name)).forEach((b) => { const c = String.fromCharCode(b); out += b < 128 && /[A-Za-z0-9._-]/.test(c) ? c : '_'; });
  out = out.replace(/^\./, '_') || '_';
  safeNames.set(name, out);
  return out;
}
/** Is the old source `o` the one of this unit? An app or a VM by its safe name, a share and the flash by their own */
const oldIsOf = (o, kind, name) => o.kind === kind && typeof o.name === 'string' && !!o.name && o.name === (kind === 'app' || kind === 'vm' ? safeName(name) : name);
/** The apps or VMs of this server an old source is of ([] for a share, the flash, one that isn't here) */
function oldUnitsHere(o) {
  const m = setup.model;
  if (!m || (o.kind !== 'app' && o.kind !== 'vm')) return [];
  return (o.kind === 'app' ? m.apps : m.vms).filter((x) => oldIsOf(o, o.kind, x.name));
}
/**
 * An old source of the office's (engine 2.59: kind, name) that the draft sends offsite again under the same path: it goes on
 * at Apply (the engine counts it active then), so it is never «no longer offsite», never set to «manual», never offered for
 * deleting (2026-12-09, the restore tester: on a new server the sources he had just restored from were all three, and stayed
 * so after he chose «local + offsite»). Only while a draft is there; the flash's source is its snapshot mode.
 */
function sourceTakenOver(o) {
  if (!setup.draft || dget('kopia|enabled') !== 'yes' || typeof o.name !== 'string' || !o.name) return false;
  if (o.kind === 'share') return dget(`share|${o.name}|mode`) === 'kopia';
  if (o.kind === 'app' || o.kind === 'vm') {
    const here = oldUnitsHere(o).map((x) => x.name);
    return (here.length ? here : [o.name]).some((n) => dget(`${o.kind}|${n}|kopia`) === 'yes');
  }
  if (o.kind === 'flash') return dget('flash|mode') === 'snapshot';
  return false;
}
/**
 * This server's first backup run (state.first_run), Infinity while none ran here: a source whose newest copy is older holds an
 * old server's copies. In doubt older: a copy without a time, an agent that doesn't say
 */
const firstRunHere = () => (state && Number.isInteger(state.first_run) ? state.first_run : Infinity);
const copyBeforeHere = (newest) => { const at = kopiaMs(newest); return isNaN(at) || at / 1000 < firstRunHere(); };
/**
 * Kopia connected to an old repository (a move, a new server): a unit's old source of the office's under the same path
 * (plan.kopia.sources: an orphan of its kind and name, or one this plan would continue, «active») — what Apply would
 * continue, or what stays as it is. Said on its row (oldLine()), never chosen for the user: «As before» is his click. After the
 * first Apply too, as long as its newest copy is older than this server's first run (fromOldServer()'s rule: a server whose
 * history dropped its oldest runs sees no such row): the next run goes on with it.
 */
function oldSourceOf(kind, name) {
  const plan = setup.plan;
  if (!plan || !plan.kopia || !Array.isArray(plan.kopia.sources)) return null;
  return plan.kopia.sources.find((o) => (o.state === 'orphan' || o.state === 'active') && oldIsOf(o, kind, name) && typeof o.source === 'string'
    && (!plan.have_settings || fromOldServer(o))) || null;
}
/** The old server's name, from the packages found here (server/run.json), or null */
const oldServerName = () => { const pk = packages(); return pk && pk.from === 'packages' && typeof pk.host === 'string' && pk.host ? pk.host : null; };
/** A text that names «your old server», in neutral words (key + `_unknown`) where no other server's name is known */
const oldKey = (key) => (oldServerName() ? key : key + '_unknown');
/** No backup has run on this server yet — only when the agent says so (an older one says nothing) */
const noRunYet = () => !!state && state.first_run === null;
/** … and the very first one is going: the tiles don't call «not protected» what it is just backing up */
const firstRunNow = () => noRunYet() && live() && runMode() === 'backup';
/**
 * A source of the office's whose copies an old server made: no backup ran here yet, or the newest copy is older than this
 * server's first run — in doubt (an agent that doesn't say, a history that dropped runs, a copy without a time) not: a
 * server that never moved sees no word of an old one.
 */
function fromOldServer(o) {
  if (!state || !(o.state === 'orphan' || o.state === 'active') || !oldUnit(o)) return false;
  if (noRunYet()) return true;
  const at = kopiaMs(o.newest);
  return Number.isInteger(state.first_run) && state.first_run_all !== false && !isNaN(at) && at / 1000 < state.first_run;
}
/** The old server's sources this server could go on with: apps, VMs, shares, the flash where it boots from a ZFS pool */
const oldServerSources = (plan) => ['app', 'vm', 'share', 'flash'].flatMap((kind) => ((plan.kopia && plan.kopia.sources) || [])
  .filter((o) => o.kind === kind && fromOldServer(o) && (kind !== 'flash' || !!(plan.flash && plan.flash.dataset))));
/** Such a source in words: the backup place by its name on this page, an app or VM that is here by its real name, else as oldUnit() */
function oldWhat(o) {
  if (o.kind === 'share' && o.name === dget('general|dumps_share', '')) return T('setup.oldbox.place');
  const here = oldUnitsHere(o);
  return here.length ? T('setup.orphans.kind_' + o.kind, { name: here[0].name }) : oldUnit(o);
}
/**
 * Old sources as a list. Two and more apps stand together at its end by their names («…, Apps Grafana, Nextcloud»), with
 * `count` and more than six of them only as a number («20 apps») — twenty names read as one, the box stays short
 */
function oldList(list, count) {
  const apps = list.filter((o) => o.kind === 'app');
  if (apps.length < 2) return list.map(oldWhat).join(', ');
  const names = apps.map((o) => { const here = oldUnitsHere(o); return here.length ? here[0].name : o.name; }).join(', ');
  return [...list.filter((o) => o.kind !== 'app').map(oldWhat),
    count && apps.length > 6 ? T('setup.oldbox.apps_n', { n: apps.length }) : T('setup.oldbox.apps_list', { list: names })].join(', ');
}
/**
 * What is here of a share that its old source can hold: that one left out the folders of every app and VM with a source of
 * its own (kopia_derived_ignores(), lib/common.sh), so those back here say nothing about the rest (review 5-6: the apps'
 * 50 GB «proved» 3 GB of loose folders back). Only such folders here → 0, else the size without the VMs' disks in them (an
 * app's folders have no size in the plan). null: not known
 */
function shareHereOwn(sh) {
  const m = setup.model;
  const here = shareHere(sh);
  if (!m) return here;
  const sources = (setup.plan.kopia && setup.plan.kopia.sources) || [];
  const own = (kind) => (x) => x.folders.some((f) => f.share === sh.name) && sources.some((o) => oldIsOf(o, kind, x.name));
  const vms = m.vms.filter(own('vm'));
  const dirs = new Set([...vms, ...m.apps.filter(own('app'))].flatMap((x) => x.folders).filter((f) => f.share === sh.name).map((f) => f.dir));
  if (!dirs.size) return here;
  if (Array.isArray(sh.top) && sh.top.length && !sh.top_many && !(sh.top_asleep || []).length && sh.top.every((d) => dirs.has(d))) return 0;
  if (here === null) return null;
  const disks = vms.flatMap((x) => (x.v.disks || []).filter((d) => d.share === sh.name)).reduce((n, d) => n + (d.apparent > 0 ? d.apparent : d.bytes > 0 ? d.bytes : 0), 0);
  return Math.max(0, here - disks);
}
/**
 * Is what an old source holds back here? {back, here, was, measure}: `back` «yes» only when it surely is — its size known
 * here and in its last copy, and at least half of it here; «no» when both are known and less is here, or the unit isn't on
 * this server at all; «unknown» else, and unknown isn't back (review 4: a share on array disks is never measured by itself,
 * one folder was enough; an app freshly installed counted as back against a 90 GB source). `measure`: «Measure sizes» can
 * find its size out (a share never measured). The plan has no size of an app's folders: an app is «unknown», its row's «As
 * before» is the owner's who knows. The flash has nothing to hold against it.
 */
function oldState(o) {
  const was = Number.isInteger(o.bytes) && o.bytes >= 0 ? o.bytes : null;
  if (o.kind === 'flash') return { back: 'yes', here: null, was, measure: false };
  let here = null;
  let measure = false;
  if (o.kind === 'share') {
    const sh = (setup.plan.shares || []).find((x) => x.name === o.name && x.exists !== false);
    if (!sh) return { back: 'no', here: null, was, measure: false };
    here = shareHereOwn(sh);
    if (sh.filling) return { back: 'no', here, was, measure: false };       // Mr. Restori's copy of it is still running or broke off
    measure = here === null && shareBytes(sh) === null;
  } else {
    const units = oldUnitsHere(o);
    if (!units.length) return { back: 'no', here: null, was, measure: false };
    here = o.kind === 'vm' ? vmHere(units[0].v) : null;
  }
  if (here === null || was === null) return { back: 'unknown', here, was, measure };
  return { back: here * 2 >= was ? 'yes' : 'no', here, was, measure: false };
}
/** An old source with the sizes on both sides, as far as known: «Share data: here 40 GB, old copy 8 TB» */
function oldSizes(o) {
  const s = oldState(o);
  return T('setup.oldbox.sizes' + (s.here === null && s.was === null ? '_unknown' : s.here === null ? '_here_unknown' : s.was === null ? '_was_unknown' : ''),
    { what: oldWhat(o), here: fmt.size(s.here || 0), was: fmt.size(s.was || 0) });
}
/** Old sources to their old level in the draft, each as its row's «As before»; a share its apps and VMs fix stays with them */
function oldRaiseList(list) {
  dset('kopia|enabled', 'yes');
  list.forEach((o) => {
    if (o.kind === 'app') oldUnitsHere(o).slice(0, 1).forEach((a) => oldRaise('app:' + a.id));
    else if (o.kind === 'vm') oldUnitsHere(o).slice(0, 1).forEach((x) => oldRaise('vm:' + x.name));
    else if (o.kind === 'flash') dset('flash|mode', 'snapshot');
  });
  setupDerive();
  list.filter((o) => o.kind === 'share').forEach((o) => dset(`share|${o.name}|mode`, 'kopia'));
  setupDerive();
}
/**
 * What a change would do, tried on a copy of the draft and the levels with setupDerive() — the real ones are untouched:
 * {taken: the old server's sources that would go on, kopia: the shares at offsite, empty: those of them whose own source
 * would hold nothing (ownSourceEmpty())}
 */
function setupTrial(change) {
  const real = ['draft', 'levels', 'viaShare', 'deps', 'ownCfg', 'locks', 'under', 'itemKeep'].map((k) => [k, setup[k]]);
  setup.trial = true;                    // dset() leaves the bar alone
  try {
    setup.draft = JSON.parse(JSON.stringify(setup.draft));
    setup.levels = { ...setup.levels };
    setup.viaShare = new Set(setup.viaShare);
    setup.deps = new Set(setup.deps);
    setup.ownCfg = new Set(setup.ownCfg);
    setup.itemKeep = JSON.parse(JSON.stringify(setup.itemKeep || {}));
    change();
    setupDerive();
    return { taken: oldServerSources(setup.plan).filter(sourceTakenOver),
      kopia: (setup.plan.shares || []).map((sh) => sh.name).filter((n) => dget('kopia|enabled') === 'yes' && dget(`share|${n}|mode`) === 'kopia'),
      empty: (setup.plan.shares || []).filter(ownSourceEmpty).map((sh) => sh.name) };
  } finally {
    real.forEach(([k, v]) => { setup[k] = v; });
    setup.trial = false;
  }
}
/** The newest copy among old sources younger than this: a server still running may be writing there (review 4, finding 5) */
const OLD_RECENT_HOURS = 36;
/**
 * THE answer to «what would All as before do?» — the box, its button and the window «Apply the settings?» all read this one
 * result, none decides on its own (review 4: the box said «not included», the button's setupDerive() took it along, and its
 * full old copies would have expired). Worked out on a copy of the draft (setupTrial()):
 *   all     the old server's sources; goes: those the draft continues already
 *   on      what the click would continue: only what is surely back (oldState()), with the shares and the backup place it
 *           pulls along — an app, VM or share that would pull along an old source that isn't surely back stays out too
 *   first   shares that would go offsite for the first time with them (no old source of their own; not one whose own
 *           source would stay empty, everything in it going in its VMs' and apps')
 *   whole   the click takes all of the old server's, none goes on yet («All as before»; else «These as before»,
 *           beside the list of what it continues)
 *   apps    the apps of this server whose size nobody knows, for the second button («These apps as before», the owner's
 *           yes): those that take along nothing unsure; appsWith: the old sources they pull along (surely back);
 *           appsFirst: shares offsite for the first time with them. Counted on the draft as it stands, so after the
 *           first button from what that left; both together take along nothing either wouldn't name
 *   away    not back (an app not installed here too); unknown: size not known, not an app of the second button
 *           (measure: «Measure sizes» can help); waits: [{o, on}] kept out because of `on`; held: shares that are back
 *           but go with their apps and VMs
 *   newest  the newest copy (ms, NaN none); recent: so young that another server may still be writing: no button for all
 */
function oldPlan() {
  const plan = setup.plan;
  const all = oldServerSources(plan);
  const st = new Map(all.map((o) => [o, oldState(o)]));
  const sure = (o) => st.get(o).back === 'yes';
  const base = setupTrial(() => {});
  const goes = all.filter((o) => base.taken.includes(o));
  const rest = all.filter((o) => !goes.includes(o));
  // from the candidates: those that go on without taking along an old source the owner's click doesn't stand for (`ok`)
  const settle = (cands, ok) => {
    const unsure = (t) => t.taken.filter((o) => !goes.includes(o) && !ok(o));
    let pick = cands;
    const waits = [];
    let after = setupTrial(() => oldRaiseList(pick));
    for (let turn = 0; unsure(after).length && pick.length && turn < 20; turn++) {
      // who pulls it along? each alone; if none does alone, nobody goes
      const alone = pick.map((o) => ({ o, on: unsure(setupTrial(() => oldRaiseList([o])))[0] })).filter((w) => w.on);
      const drop = alone.length ? alone : pick.map((o) => ({ o, on: unsure(after)[0] }));
      waits.push(...drop);
      pick = pick.filter((o) => !drop.some((w) => w.o === o));
      after = setupTrial(() => oldRaiseList(pick));
    }
    if (unsure(after).length) { waits.push(...pick.map((o) => ({ o, on: unsure(after)[0] }))); pick = []; after = base; }
    return { pick, waits, after, unsure };
  };
  const known = (name) => ((plan.kopia && plan.kopia.sources) || []).some((o) => o.kind === 'share' && o.name === name && (o.state === 'orphan' || o.state === 'active'));
  const firstOf = (t) => t.kopia.filter((n) => !base.kopia.includes(n) && !known(n) && !t.empty.includes(n));
  const main = settle(rest.filter(sure), sure);
  const on = main.after.taken.filter((o) => !goes.includes(o));
  // the apps of this server whose size nobody knows: the second button is the owner's yes for them, and for nothing else
  const appish = rest.filter((o) => o.kind === 'app' && st.get(o).back === 'unknown' && oldUnitsHere(o).length > 0);
  const yes = (o) => sure(o) || appish.includes(o);
  let apps = settle(appish, yes);
  // both buttons, in either order, take along nothing either of them wouldn't
  if (apps.pick.length && apps.unsure(setupTrial(() => oldRaiseList([...main.pick, ...apps.pick]))).length) {
    apps = { ...apps, waits: [...apps.waits, ...apps.pick.map((o) => ({ o, on: apps.unsure(setupTrial(() => oldRaiseList([...main.pick, ...apps.pick])))[0] }))], pick: [], after: base };
  }
  const waits = [...main.waits, ...apps.waits];
  const out = rest.filter((o) => !on.includes(o));
  const appsWith = apps.pick.length ? apps.after.taken.filter((o) => !goes.includes(o) && !apps.pick.includes(o)) : [];
  const times = all.map((o) => kopiaMs(o.newest)).filter((x) => !isNaN(x));
  const newest = times.length ? Math.max(...times) : NaN;
  const quiet = (o) => apps.pick.includes(o) || waits.some((w) => w.o === o);
  return { all, goes, pick: main.pick, on, whole: on.length === all.length,
    first: firstOf(main.after),
    apps: apps.pick, appsWith, appsFirst: apps.pick.length ? firstOf(apps.after) : [],
    away: out.filter((o) => st.get(o).back === 'no'),
    unknown: out.filter((o) => st.get(o).back === 'unknown' && !quiet(o)),
    measure: out.some((o) => st.get(o).back === 'unknown' && st.get(o).measure),
    waits,
    held: out.filter((o) => sure(o) && !waits.some((w) => w.o === o) && !appsWith.includes(o)),
    newest, recent: !plan.have_settings && !isNaN(newest) && Date.now() - newest < OLD_RECENT_HOURS * 3600000 };
}
/** «All as before» / «These as before»: what oldPlan() says the click continues, and nothing else */
function oldRaiseAll() {
  const p = oldPlan();
  if (p.recent || !p.on.length) return;
  oldRaiseList(p.pick);
}
/** «These apps as before»: the owner's yes for the apps oldPlan() names, with what it says they take along */
function oldRaiseApps() {
  const p = oldPlan();
  if (p.recent || !p.apps.length) return;
  oldRaiseList(p.apps);
}
/**
 * A row's «As before» (and what it pulls along, as a level click there): when that takes along another old source that
 * isn't surely back — the share the app lies in, the backup place — it asks first, in one sentence; else it just does it
 */
function oldAsk(o, raise, done) {
  const go = () => { raise(); setupDerive(); done(); };
  const base = setupTrial(() => {});
  const pulled = setupTrial(raise).taken.filter((x) => x !== o && !base.taken.includes(x) && oldState(x).back !== 'yes');
  if (!pulled.length) { go(); return; }
  Office.dialog({
    title: T('setup.old.pull_title'),
    body: el('p', '', T('setup.old.pull', { what: oldWhat(o), items: pulled.map(oldSizes).join('; ') })),
    buttons: [{ text: Office.t('common.cancel') }, { text: T('setup.old.as_before'), kind: '', act: () => { go(); return true; } }],
  });
}
/**
 * Before the first Apply on a new server: what the old one sent offsite, and whether it goes on (the tester of 1.99.9: the
 * proposal is local, so a trusting Apply ended every offsite copy without a word). It says the draft as it stands and what
 * the button would do (oldPlan()); short: a person after a fire reads it.
 */
function oldServerBox() {
  const plan = setup.plan;
  if (!plan || plan.have_settings || !setup.draft || !setup.model) return null;
  if (!oldServerSources(plan).length) return null;
  const p = oldPlan();
  const offer = p.on.length > 0 && !p.recent;
  const offerApps = p.apps.length > 0 && !p.recent;
  const busy = live() || !!(setup.status && setup.status.running);
  const box = el('div', 'callout bk-oldbox');
  const server = oldServerName();
  const go = (text, raise) => { const b = button(text, 'small', () => { raise(); Office.keepInPlace(box, () => renderSetup()); }); b.disabled = busy; return b; };
  const shares = (list) => list.map((name) => T('setup.orphans.kind_share', { name })).join(', ');
  box.appendChild(el('p', '', [T(oldKey('setup.oldbox.had'), { server: server || '', n: p.all.length, list: oldList(p.all, true) }),
    isNaN(p.newest) || p.recent ? '' : T('setup.oldbox.last', { when: fmt.date(Math.round(p.newest / 1000)) }),
    offer || offerApps ? T('setup.oldbox.ask', { n: p.all.length }) : ''].filter(Boolean).join(' ')));
  if (p.recent) box.appendChild(el('p', '', T('setup.oldbox.recent', { when: fmt.date(Math.round(p.newest / 1000)) })));
  if (p.goes.length) box.appendChild(el('p', '', T('setup.oldbox.goes', { list: oldList(p.goes) })));
  // the button takes all: «All as before» below; else «These as before» beside what it continues
  if (offer && !p.whole) {
    const line = el('p', '', T('setup.oldbox.takes', { list: oldList(p.on) }));
    line.append(' ', go(T('setup.oldbox.these'), oldRaiseAll));
    box.appendChild(line);
  }
  if (offer && p.first.length) box.appendChild(el('p', '', T('setup.oldbox.first', { list: shares(p.first) })));
  // the apps here: nobody knows their size, so they are the owner's to say - one click for all of them
  if (offerApps) {
    const names = p.apps.map((o) => oldUnitsHere(o)[0].name).join(', ');
    const line = el('p', '', T('setup.oldbox.apps', { n: p.apps.length, list: names }));
    line.append(' ', go(T('setup.oldbox.apps_go', { n: p.apps.length }), oldRaiseApps));
    box.appendChild(line);
    const more = [p.appsWith.length ? T('setup.oldbox.apps_with', { n: p.apps.length, list: oldList(p.appsWith) }) : '', p.appsFirst.length ? T('setup.oldbox.first', { list: shares(p.appsFirst) }) : ''].filter(Boolean);
    if (more.length) box.appendChild(el('p', '', more.join(' ')));
  }
  if (p.away.length) box.appendChild(el('p', '', T('setup.oldbox.away', { list: oldList(p.away) })));
  [...new Set(p.waits.map((w) => w.on))].forEach((on) => {
    const list = p.waits.filter((w) => w.on === on).map((w) => w.o);
    box.appendChild(el('p', '', T('setup.oldbox.waits_for', { n: list.length, list: oldList(list), what: oldWhat(on) })));
  });
  if (p.unknown.length) {
    const line = el('p', '', T('setup.oldbox.unknown', { list: oldList(p.unknown) }));
    if (p.measure) {
      const m = button(T('setup.measure'), 'small plain', () => setupPlan(true));
      m.title = T('setup.measure_hint');
      m.disabled = busy || !canPlan();
      line.append(' ', m);
    }
    box.appendChild(line);
  }
  if (p.held.length) box.appendChild(el('p', '', T('setup.oldbox.held', { n: p.held.length, list: oldList(p.held) })));
  if (offer && p.whole) box.appendChild(go(T('setup.oldbox.all'), oldRaiseAll));
  box.appendChild(el('p', 'role', T('setup.oldbox.rule')));
  return box;
}
/**
 * The same in «Apply the settings?» until a backup ran here: what of the old server's doesn't go offsite any more, what
 * waits for its data, what goes on (in the list of changes it has its own row, setupChangeItems()), and a share whose own
 * source would stay empty. In red: every old source that goes on though less is really here than in its last copy
 * (oldState() «no»), with the sizes — raised by its level, a row's «As before» or pulled along; where the size is only not
 * known (the apps the owner said yes for) the same fact once, in calm words, all names in one line. Before the first Apply
 * each of them, after it those this Apply turns on. No block: it is the owner's decision.
 */
function oldApplyLines() {
  const plan = setup.plan;
  if (plan.have_settings && !noRunYet()) return [];
  const all = oldServerSources(plan);
  const goes = all.filter(sourceTakenOver);
  const rest = all.filter((o) => !sourceTakenOver(o));
  const back = (o) => oldState(o).back;
  const stops = rest.filter((o) => back(o) !== 'no');       // back here, or nobody knows, and left out: the owner's to see; what isn't back only waits
  const waits = rest.filter((o) => back(o) === 'no');
  const now = plan.have_settings ? setupChangeItems().items.filter((x) => x.kind === 'goes_on').map((x) => x.id) : null;
  const mine = (o) => !now || now.includes(`goes|${o.source}`);
  const risk = goes.filter((o) => back(o) === 'no' && mine(o));            // less is really here: red, with the sizes
  const unsure = goes.filter((o) => back(o) === 'unknown' && mine(o));     // nobody knows: the same fact once, calmly
  return [...(goes.length && !plan.have_settings ? [el('p', '', T('setup.oldbox.goes', { list: oldList(goes, true) }))] : []),      // many apps as a number: the list above names them
    ...(risk.length ? [el('p', 'callout warn', `${risk.map(oldSizes).join('. ')}. ${T('setup.oldbox.risk', { n: risk.length })}`)] : []),
    ...(unsure.length ? [el('p', '', T('setup.oldbox.unsure', { list: oldList(unsure) }))] : []),
    ...(stops.length ? [el('p', 'callout warn', T('setup.oldbox.stops', { list: oldList(stops) }))] : []),
    ...(waits.length ? [el('p', '', T('setup.oldbox.waits', { list: oldList(waits) }))] : []),
    ...(plan.shares || []).filter(ownSourceEmpty).map((sh) => el('p', 'role', T('setup.old.own_empty', { share: sh.name })))];
}
/**
 * A share at offsite of which every folder goes in the own source of a VM or app: Kopia gets a source of the share's too, and
 * nothing lies in it (the tester of 1.99.9: /uso/domains, 0 B, announced by nobody). The engine keeps it — what is put into
 * the share later goes along that way. Said before the first backup here, where none of that share's is there yet.
 */
function ownSourceEmpty(sh) {
  if (!noRunYet() || !setup.model || sh.exists === false || dget(`share|${sh.name}|mode`) !== 'kopia' || dget('kopia|enabled') !== 'yes') return false;
  if (!Array.isArray(sh.top) || !sh.top.length || sh.top_many || (sh.top_asleep || []).length) return false;
  if (((setup.plan.kopia && setup.plan.kopia.sources) || []).some((o) => o.kind === 'share' && o.name === sh.name)) return false;
  const m = setup.model;
  const own = (key) => levelOf(key) === 2 && !setup.viaShare.has(key);
  const dirs = new Set([...m.vms.filter((x) => own('vm:' + x.name)).flatMap((x) => x.folders),
    ...m.apps.filter((a) => own('app:' + a.id)).flatMap((a) => appFoldersAll(a))].filter((f) => f.share === sh.name).map((f) => f.dir));
  return sh.top.every((d) => dirs.has(d));
}
/**
 * The setup's checks on a server with an old one's copies (the tester of 1.99.9: a recipe for deleting the only ones): the
 * engine's «still backups I no longer send» says of the old server's copies that they are to keep — the steps for deleting
 * stay with this server's own leftovers —, and nothing of one the page sends offsite again. Before the first Apply also
 * nothing the rows contradict: a source «in use», a share's folders «go offsite» while the draft keeps them local.
 */
function oldServerNotes(notes, plan) {
  if (!plan || !setup.draft) return notes;
  const sources = (plan.kopia && plan.kopia.sources) || [];
  const fresh = !plan.have_settings;
  const out = [];
  notes.forEach((g) => {
    const items = g.items || [];
    const par = (it) => it.params || {};
    const of = (it) => sources.find((o) => (par(it).source ? o.source === par(it).source : typeof o.source === 'string' && o.source.endsWith(':' + par(it).path))) || null;
    if (g.code === 'source_orphan') {
      const old = items.filter((it) => { const o = of(it); return o ? fromOldServer(o) : noRunYet(); });
      const says = old.filter((it) => { const o = of(it); return !o || !sourceTakenOver(o); });
      if (says.length) out.push({ level: 'hint', step: g.step, code: oldKey('source_old_server'), items: says.map((it) => ({ ...it, params: { what: of(it) ? oldWhat(of(it)) : par(it).path } })) });
      const mine = items.filter((it) => !old.includes(it));
      if (mine.length) out.push({ ...g, items: mine });
      return;
    }
    const keep = fresh && g.code === 'source_active' ? items.filter((it) => { const o = of(it); return !o || !oldUnit(o) || sourceTakenOver(o); })
      : fresh && g.code === 'share_recorded' ? items.filter((it) => dget(`share|${par(it).share}|mode`) === 'kopia') : items;
    if (keep.length || !items.length) out.push(keep === items ? g : { ...g, items: keep });
  });
  return out;
}
/** The setup's messages as the page shows them */
const pageNotes = (o) => oldServerNotes(placeNotes(setupNotes(o)), setup.plan);
/**
 * The line under a unit with an old source: going on («Continues the old source …, last copy …; here …», «not back yet?»
 * when far less is here than in its last copy, when both sizes are known; a size not known here is said), or staying local
 * («Offsite on <server> …» and «As before»). `here` bytes, null (not known, e.g. an app's folders) or undefined (the flash:
 * nothing to hold against it); `asBefore` the click (null: none offered, e.g. a share fixed by its apps).
 */
function oldLine(kind, name, here, asBefore) {
  const o = oldSourceOf(kind, name);
  if (!o) return null;
  const line = el('div', 'row-meta bk-old');
  const when = kopiaWhen(o.newest);
  const was = Number.isInteger(o.bytes) && o.bytes >= 0 ? o.bytes : null;
  if (sourceTakenOver(o)) {
    line.appendChild(el('span', '', T(was === null ? 'setup.old.goes_on' : 'setup.old.goes_on_size', { source: o.source, when, size: fmt.size(was || 0) })
      + (here === undefined ? '' : ' ' + (here === null ? T('setup.old.here_unknown') : T('setup.old.here', { size: fmt.size(here) })))));
    if (was !== null && Number.isFinite(here) && here * 2 < was) {
      line.append(' ', chip(T('setup.old.not_back'), 'warn', T('setup.old.not_back_hint', { here: fmt.size(here), was: fmt.size(was) })));
    }
    return line;
  }
  const server = oldServerName();
  line.appendChild(el('span', '', T(server ? 'setup.old.was' : 'setup.old.was_unknown', { server: server || '', source: o.source, when })));
  if (asBefore && dget('kopia|enabled') === 'yes') {
    const b = button(T('setup.old.as_before'), 'small plain', () => oldAsk(o, asBefore, () => Office.keepInPlace(line, () => renderSetup())));
    b.title = T('setup.old.as_before_hint');
    b.disabled = live();
    line.append(' ', b);
  }
  return line;
}
/** «As before» for an app or VM: offsite, as a level click there (an app's config folder goes along, depsHold()) */
function oldRaise(key) {
  depsHold(key, 2);
  setup.levels[key] = 2;
  setup.viaShare.delete(key);
}

/** An old source that isn't the office's (another path, KopiaUI's own): the user's schedule there */
const foreignSource = (o) => o.state === 'gone' || (o.state === 'orphan' && (o.why === 'other' || !oldUnit(o)));
/**
 * «Set them to manual» for this Apply (setup.sh --apply _retire_sources sets every old source to manual, the user's own ones
 * too - the truth review T27): ticked by default only while every old source is the office's; with one of the user's among
 * them it starts unticked, so their own schedule never stops unseen. A tick by hand counts (setup.retire true/false).
 * Unticked too with the old server's copies among them, and no question where there are only those: nothing is decided about
 * them here but whether they go on (oldServerBox()).
 */
const retireAsked = (old) => !old.length || !old.every(fromOldServer);
function retireOn(plan) {
  const old = plan ? oldSources(plan) : [];
  if (!retireAsked(old)) return false;
  return setup.retire === null ? !old.some((o) => foreignSource(o) || fromOldServer(o)) : !!setup.retire;
}

/** The tiles for the switcher: setupTileData() as it stands, each with its step as its section (none before the plan) */
function setupTileList() {
  const plan = setup.plan;
  if (!plan || !setup.draft || !setup.model) return [];
  const list = setupTileData(plan);
  const ids = list.map((d) => d.id);
  return list.map((d) => ({ id: d.id, key: d.key, place: `setup.tile.${d.id}`, tile: (a) => setupTileNode(d, a), section: () => setupStep(d.id, plan, ids) }));
}

/** One tile as Office.stat — the switcher's attributes (the click, aria-pressed, the mark, its place) spread in */
function setupTileNode(d, a) {
  const sub = d.sub.filter(Boolean);
  if (d.fresh) sub.push(chip(T('setup.tile.new', { n: d.fresh }), 'accent bk-tile-new'));
  return Office.stat({ label: T(d.key), value: d.value, sub, alert: d.alert, tip: d.tip, ...a });
}

/**
 * One step as a section of the switcher — through the filter (fitStep: a step with no fitting row keeps its head and one
 * line); the first step of this drawing starts the count, the last tells the bar «n of m» (ids: the row's order)
 */
function setupStep(id, plan, ids) {
  const shown = setupSw && setupSw.active() ? [setupSw.active()] : ids;
  if (id === shown[0]) fitStart();
  const s = id === 'messages' ? setupMessages(pageNotes(plan)) : fitStep(() => setupStepNode(id, plan));
  if (id === shown[shown.length - 1]) setupFilterDone();
  return s;
}
/** The step's own section */
function setupStepNode(id, plan) {
  if (id === 'basics') return setupKopia(plan);          // 0 basics: the backup place, the flash, the partners
  if (id === 'targets') return setupTargets(plan);       // the targets: «main» (Kopia) and the extra targets (2.0.0)
  if (id === 'vms') return setupVms(plan);               // 1
  if (id === 'apps') return setupApps(plan);             // 2
  if (id === 'shares') return setupShares(plan);         // 3 what is left
  if (id === 'retention') return setupRetention(plan);   // 4
  if (id === 'more') return setupGeneral(plan);          // everything else, rarely changed
  return setupSources(oldSources(plan));                 // old Kopia sources (a tile only when there are)
}

/** What is new per step (the same rules as the rows' chips): VMs, apps (or new containers in one), shares with new folders */
function setupNewCounts(plan) {
  const m = setup.model;
  const waits = waitingFolders();
  return {
    vms: plan.vm_service ? m.vms.filter((x) => x.isNew).length : 0,
    apps: m.apps.filter(appIsNew).length,
    shares: (plan.shares || []).filter((sh) => shareIsNew(sh, waits.filter((w) => w.share === sh.name))).length,
  };
}

/**
 * What the shares' tile counts as new: the plan's rows marked new, and what the page already calls a new share
 * (state.truth.new, looked at within seconds of the share being made; the plan only knows it from the next «Plan anew») —
 * the chip agrees with the page. The rows and the filter «only what's new» stay the plan's (setupNewCounts()).
 */
function setupNewShares(plan) {
  const waits = waitingFolders();
  const marked = (plan.shares || []).filter((sh) => shareIsNew(sh, waits.filter((w) => w.share === sh.name))).map((sh) => sh.name);
  return new Set([...marked, ...truth().fresh]).size;
}

/** A retention as short figures: «7 d · 4 w · 6 m» (the parts that are numbers; none → '') */
function retFigure(parts) {
  return parts.filter(([, n]) => /^\d+$/.test(String(n ?? '').trim())).map(([u, n]) => T('setup.tile.u_' + u, { n: Number(n) })).join(' · ');
}
/** The settings «More settings» shows (as setupGeneral() draws them) */
function moreKeys(plan) {
  const zfs = (plan.bases || []).some((b) => b.fs === 'zfs');
  const btrfs = (plan.bases || []).some((b) => b.fs === 'btrfs');
  return [...(zfs ? ['general|snap_prefix'] : []), ...(btrfs ? ['btrfs|min_free_gb', 'btrfs|snapshot_all'] : []),
    ...(plan.P && plan.P['libvirt|mode'] !== undefined ? ['libvirt|mode'] : []), 'general|notify_success',
    ...(kopiaRepos() ? ['kopia|compression'] : []), ...(kopiaCopies() ? ['kopia|ignore'] : [])];
}

/**
 * The setup's tiles, pure (no DOM): [{id, key, value, sub: [text], alert, fresh (rows marked new in its step), tip}] in the
 * steps' order — Basics (how many places the backups go to: local, offsite, partners), VMs, apps, shares (how many the plan
 * has, how many are backed up), retention (what the local snapshots keep, offsite Kopia's), more settings (changed here or
 * not), old Kopia sources (only when there are), what the setup checked (its messages). Needs setup.plan, draft and model.
 */
function setupTileData(plan) {
  const m = setup.model;
  const kopiaOn = dget('kopia|enabled') === 'yes';
  const fresh = setupNewCounts(plan);
  const out = [];
  // 0 basics: where the backups go — the backup place (local), Kopia (offsite), the partners something is sent to
  const ds = dget('general|dumps_share', '');
  // «main» by where it lies (S1) - «USB disk», «local», «offsite»; not told yet: its name
  const goes = [...(ds ? [T('setup.tile.local')] : []), ...(kopiaOn ? [mainLevel() ? T('targets.level.' + mainLevel()) : T('targets.main')] : []),
    ...copyTargets().map((t) => t.name || t.id),
    ...(plan.partners || []).filter((p) => partnerUnits(setup.draft, p.id).length).map((p) => p.name)];
  const kProblem = kopiaOn && plan.kopia && plan.kopia.problem && plan.kopia.problem !== 'off';
  out.push({ id: 'basics', key: 'setup.kopia', value: String(goes.length), sub: [ds ? goes.join(' + ') : T('setup.tile.no_place')],
    alert: !ds, fresh: 0, tip: ds ? T('setup.tile.place', { share: ds }) : '' });
  // the targets (2.0.0): «main» while switched on in the draft, and the extra targets - a target that needs the user alerts
  const extra = extraTargets();
  const tNames = [...(kopiaOn ? [T('targets.main')] : []), ...extra.map((t) => t.name || t.id)];
  const tBad = extra.filter((t) => t.ok === false).length;
  out.push({ id: 'targets', key: 'setup.targets', value: String(tNames.length), sub: [tNames.length ? tNames.join(' · ') : T('setup.tile.targets_none'),
    kProblem ? T('setup.tile.kopia_problem') : tBad ? T('setup.tile.targets_problem', { n: tBad }) : ''], alert: !!kProblem || tBad > 0, fresh: 0 });
  // 1 VMs, 2 apps: how many the plan has, how many are backed up (at least local)
  // backed up: at least local where a snapshot can hold it — «local» on a file system without snapshots holds nothing (T08)
  const vmsOn = m.vms.filter((x) => levelOf('vm:' + x.name) > 1 || (levelOf('vm:' + x.name) === 1 && (x.v || {}).snap === 'yes')).filter((x) => !(x.v || {}).unheld).length;
  out.push(plan.vm_service
    ? { id: 'vms', key: 'setup.vms', value: String(m.vms.length), sub: [T('setup.tile.on', { n: vmsOn })], alert: false, fresh: fresh.vms }
    : { id: 'vms', key: 'setup.vms', value: '–', sub: [T('setup.tile.vm_off')], alert: false, fresh: 0 });
  out.push(plan.docker_service === false && !m.apps.length
    ? { id: 'apps', key: 'setup.apps', value: '–', sub: [T('setup.tile.docker_off')], alert: false, fresh: 0 }
    : { id: 'apps', key: 'setup.apps', value: String(m.apps.length), sub: [T('setup.tile.on', { n: m.apps.filter((a) => levelOf('app:' + a.id) > 1 || (levelOf('app:' + a.id) === 1 && !appNoSnap(a, plan).length)).length })],
      alert: false, fresh: fresh.apps });
  // 3 shares: the table's rows, those backed up
  const shares = plan.shares || [];
  out.push({ id: 'shares', key: 'setup.shares', value: String(shares.length),
    sub: [T('setup.tile.on', { n: shares.filter((sh) => sh.exists !== false && (dget(`share|${sh.name}|mode`, 'off') === 'kopia'
      || (dget(`share|${sh.name}|mode`, 'off') === 'snapshot' && !shareNoSnap(sh)))).length })], alert: false, fresh: setupNewShares(plan) });
  // 4 retention: the local snapshots' (ZFS «d w m», else btrfs days), offsite Kopia's own
  const zfs = (plan.bases || []).some((b) => b.fs === 'zfs');
  const btrfs = (plan.bases || []).some((b) => b.fs === 'btrfs');
  const z = String(dget('zfs|retention', '') || '').trim().split(/\s+/);
  const local = zfs ? retFigure([['new', z[0]], ['w', z[1]], ['m', z[2]]]) : btrfs ? retFigure([['d', dget('btrfs|keep_days', '')]]) : '';
  const off = kopiaOn ? retFigure([['d', dget('kopia|keep_daily')], ['w', dget('kopia|keep_weekly')], ['m', dget('kopia|keep_monthly')], ['y', dget('kopia|keep_annual')]]) : '';
  out.push({ id: 'retention', key: 'setup.retention', value: local || '–',
    sub: [kopiaOn ? T('setup.tile.ret_offsite', { what: off || T('setup.tile.ret_kopia_own') }) : ''], alert: false, fresh: 0 });
  // more settings: changed here (not applied yet) or as they are
  const keys = moreKeys(plan);
  const base = setup.base || plan.P || {};
  const changed = keys.filter((k) => !same(asSet(k, base[k]), asSet(k, setup.draft[k])) && !(empty(base[k]) && empty(setup.draft[k]))).length;
  out.push({ id: 'more', key: 'setup.general', value: T(changed ? 'setup.tile.changed' : 'setup.tile.unchanged'),
    sub: [T('setup.tile.settings', { n: keys.length })], alert: false, fresh: 0 });
  // old Kopia sources: only when there are
  const old = oldSources(plan);
  if (old.length) out.push({ id: 'sources', key: 'setup.sources', value: String(old.length), sub: [T('setup.tile.sources_sub')], alert: false, fresh: 0 });
  // what the setup checked: its messages, errors and warnings
  const counts = { all: 0, error: 0, warn: 0 };
  pageNotes(plan).forEach((g) => {
    const n = (g.items || []).length;
    counts.all += n;
    if (counts[g.level] !== undefined) counts[g.level] += n;
  });
  out.push({ id: 'messages', key: 'setup.messages', value: String(counts.all),
    sub: [counts.error || counts.warn ? [counts.error ? nOf('errors', counts.error) : '', counts.warn ? nOf('warnings', counts.warn) : ''].filter(Boolean).join(' · ') : ''],
    alert: counts.error > 0, fresh: 0 });
  return out;
}

function appliedCard(run) {
  const ok = run.result === 'ok' && run.written;
  const box = el('div', 'callout' + (ok ? '' : ' warn'));
  box.appendChild(el('strong', '', T(ok ? 'setup.applied_ok' : run.result === 'errors' && run.written ? 'setup.applied_errors' : 'setup.applied_failed')));
  if (ok && state && state.schedule && state.schedule.script && !state.schedule.enabled) {
    const b = button(T('schedule.open'), 'small', scheduleDialog);
    b.disabled = !Office.agent.running;
    box.append(' ', T('schedule.after_setup'), ' ', b);
  }
  const bad = pageNotes(run).filter((g) => g.level === 'error' || g.level === 'warn' || /^source_old_server(_unknown)?$/.test(g.code));
  if (bad.length) {
    const ul = el('ul', 'bk-msgs');
    bad.forEach((g) => setupNoteItems(g, false).forEach((li) => ul.appendChild(li)));
    box.appendChild(ul);
  }
  return box;
}

/** A partner as the setup names it: several of one name (2026-10-29, test4's five «Tower») told apart by their id */
function partnerLabel(p) {
  const n = setupPartners().filter((q) => String(q.name).toLowerCase() === String(p.name).toLowerCase()).length;
  return n > 1 ? `${p.name} · ${p.id}` : p.name;
}

/**
 * A gone partner whose name several pairs this office sends to carry (2026-10-29, test4; the plan's partner_choose,
 * backupPlanPartnerChoice()): the engine would hand its units to the first of the same address or to none, saying only
 * «paired anew as Tower» — which pair gets them is the user's, asked here. setup.anewPick: gone id → the chosen pair's
 * id ('' none: they stay here); the units' partner lists in the draft follow (anewPickSet()), Apply sends them as
 * decisions and waits until each is chosen (setupApply()).
 */
const anewChoices = () => ((setup.plan && setup.plan.partner_choose) || []).filter((c) => c && Array.isArray(c.candidates) && c.candidates.length > 1 && (c.units || []).length);
const anewOpen = () => anewChoices().filter((c) => !Object.prototype.hasOwnProperty.call(setup.anewPick || {}, c.id));
/** A partner unit's list in the draft (settings.ini's unit words): the place's, a share's, a VM's, an app's */
const anewUnitKey = (u) => (u === 'place' ? 'general|partner_place' : (/^(share|vm|app):(.+)$/.exec(u) || []).slice(1, 3).join('|') + '|partner');
function anewPickSet(c, id) {
  setup.anewPick = { ...(setup.anewPick || {}), [c.id]: id };
  const saved = setup.plan.have_settings ? setupSaved() : {};
  const ids = c.candidates.map((x) => x.id);
  c.units.forEach((u) => {
    const key = anewUnitKey(u);
    if (!/^(general|share|vm|app)\|/.test(key)) return;
    const was = saved[key] || [];
    // the engine's guess goes, a namesake the unit already went to before stays
    const list = (dget(key, []) || []).filter((x) => !ids.includes(x) || was.includes(x));
    if (id && !list.includes(id)) list.push(id);
    dset(key, list);
  });
}
function anewChoiceBox() {
  const list = anewChoices();
  if (!list.length) return null;
  const box = el('div', 'bk-anew');
  list.forEach((c) => {
    const pick = (setup.anewPick || {})[c.id];
    const part = Office.place(`partner.choose:${c.id}`, el('div', 'callout' + (pick === undefined ? ' warn' : '')));
    part.appendChild(el('p', '', T('partner.choose_text', { name: c.name, id: c.id, address: c.address || '–', n: c.units.length, units: c.units.map(unitLabel).join(', ') })));
    const opts = [...c.candidates.map((x) => ({ id: x.id, text: [T('partner.choose_one', { name: x.name, id: x.id, address: `${x.address}:${x.port}`, when: fmt.date(x.paired) }),
      x.last_heard ? T('partner.choose_heard', { when: fmt.relative(x.last_heard) }) : T('partner.choose_never'), x.pick ? T('partner.choose_guess') : ''].filter(Boolean).join(' · ') })),
    { id: '', text: T('partner.choose_none', { n: c.units.length }) }];
    opts.forEach((o) => {
      const l = el('label', 'check bk-anew-pick');
      const r = el('input');
      r.type = 'radio';
      r.name = `bk-anew-${c.id}`;
      r.checked = pick === o.id;
      r.onchange = () => { anewPickSet(c, o.id); setupDerive(); Office.keepInPlace(part, () => renderSetup()); };
      l.append(r, el('span', '', o.text));
      part.appendChild(l);
    });
    box.appendChild(part);
  });
  return box;
}

/**
 * «also to <partner>» (engine 2.27): a toggle per partner this office sends to (the plan's partners[], from the Team
 * Lead's pairs) for a share's, a VM's or the backup place's partner list `key` - several allowed. Only a ZFS dataset of
 * its own travels: `ok` false disables them with the engine's reason; `off` (not backed up) disables them too.
 */
function partnerChips(key, ok, why, off) {
  const partners = (setup.plan && setup.plan.partners) || [];
  if (!partners.length) return null;
  const wrap = el('div', 'bk-partners');
  const on = dget(key, []) || [];
  partners.forEach((p) => {
    const sel = on.includes(p.id) && ok && !off;
    const b = el('button', 'chip bk-pchip' + (sel ? ' accent' : ''), (sel ? '✓ ' : '+ ') + T('partner.also', { name: partnerLabel(p) }));
    b.type = 'button';
    b.setAttribute('aria-pressed', String(sel));
    if (!ok) { b.disabled = true; b.title = T('partner.why.' + (why || 'no_dataset')); }
    else if (off) { b.disabled = true; b.title = T('partner.off_hint'); }
    else b.title = T(sel ? 'partner.also_on_hint' : 'partner.also_hint', { name: partnerLabel(p) });
    b.onclick = () => {
      const now = dget(key, []) || [];
      dset(key, now.includes(p.id) ? now.filter((x) => x !== p.id) : [...now, p.id]);
      if (key === PLACE_KEY) placeWord([p.id]);
      setupDerive();
      Office.keepInPlace(b, () => renderSetup());
    };
    wrap.appendChild(b);
  });
  return wrap;
}

/** The units the draft sends to a partner, as Apply will write them: ticked, a dataset of its own, backed up */
function partnerUnits(draft, id) {
  const plan = setup.plan;
  const mine = draft === setup.draft;
  const out = [];
  const place = draft['general|dumps_share'] || '';
  const placeRow = plan.shares.find((x) => x.name === place);
  if ((draft['general|partner_place'] || []).includes(id) && placeRow && placeRow.partner_ok) out.push('place');
  plan.shares.forEach((x) => {
    if (x.name !== place && x.partner_ok && (draft[`share|${x.name}|partner`] || []).includes(id) && (draft[`share|${x.name}|mode`] || 'off') !== 'off') out.push('share:' + x.name);
  });
  (plan.vms || []).forEach((v) => {
    const on = mine ? levelOf('vm:' + v.name) > 0 : (draft[`vm|${v.name}|mode`] || 'snapshot') !== 'off';
    if (v.partner_ok && on && (draft[`vm|${v.name}|partner`] || []).includes(id)) out.push('vm:' + v.name);
  });
  // engine 2.45: an app whose folder is a dataset of its own
  (setup.model ? setup.model.apps : []).forEach((a) => {
    const ap = appPartner(a, plan);
    const on = mine ? levelOf('app:' + a.id) > 0 : true;
    if (ap.own && on && (draft[ap.key] || []).includes(id) && !out.includes('app:' + a.name)) out.push('app:' + a.name);
  });
  return out;
}

/**
 * The apply dialog's [partner] sections, one row per partner (2026-10-12, a user: eight field rows «address 192.168.1.50
 * → –» didn't show what goes and what comes): a section gone «− Partnership X (address) goes», one new «+ Partnership Y
 * (address) comes», one changed lists only its changed fields. They mirror the Team Lead's pairs - no «Leave out»
 */
function partnerSectionRows(keys, saved, view) {
  const ids = [...new Set(keys.filter((k) => k.startsWith('partner|')).map((k) => k.split('|')[1]))].sort();
  const has = (o, id) => Object.keys(o).some((k) => k.startsWith(`partner|${id}|`) && !empty(o[k]));
  // several of one name among them (2026-10-29, test4: «Tower comes», «Tower comes», «Tower goes»): each with its id
  const nameOf = (id) => String(view[`partner|${id}|name`] || saved[`partner|${id}|name`] || id);
  const twins = (id) => ids.filter((x) => nameOf(x).toLowerCase() === nameOf(id).toLowerCase()).length > 1;
  const label = (o, id) => (o[`partner|${id}|name`] || id) + (twins(id) ? ` · ${id}` : '');
  return ids.map((id) => {
    const was = has(saved, id);
    const is = has(view, id);
    const li = el('li', 'bk-marked');
    if (was && !is) {
      li.append(diffMark('gone'), T('partner.ch_gone', { name: label(saved, id), address: saved[`partner|${id}|address`] || '–' }));
    } else if (!was && is) {
      li.append(diffMark('add'), T('partner.ch_new', { name: label(view, id), address: view[`partner|${id}|address`] || '–' }));
    } else {
      li.append(T('partner.ch_changed', { name: label(view[`partner|${id}|name`] ? view : saved, id) }));
      li.appendChild(el('span', '', keys.filter((k) => k.startsWith(`partner|${id}|`))
        .map((k) => `${k.split('|')[2]}: ${valueText(saved[k], k)} → ${valueText(view[k], k)}`).join(' · ')));
    }
    return li;
  });
}

/**
 * What a share's partner level carries along (engine 2.45, a user: the way back as clear as the way there): a share put
 * onto or taken off a partner names the apps that go with it (their folder inside the share's dataset) — and, taken
 * off, that the partner keeps its old copy until its retention ages it out. Apps with a dataset of their own keep
 * their own level either way (a dataset is never part of its share's transfer).
 */
function partnerShareLines() {
  if (!setup.plan.have_settings || !setup.model) return [];
  const saved = setupSaved();
  const out = [];
  // 1.60.1: an app going to a partner without a share it uses
  setup.model.apps.forEach((a) => appDepGaps(a, setup.plan).forEach((g) => out.push(T('partner.dep_gap', { app: a.name, partners: g.partners.map((x) => x.name).join(', '), share: g.share }))));
  (setup.plan.partners || []).forEach((p) => {
    (setup.plan.shares || []).forEach((sh) => {
      const k = `share|${sh.name}|partner`;
      const was = (saved[k] || []).includes(p.id);
      const is = (setup.draft[k] || []).includes(p.id);
      if (was === is) return;
      const apps = [...new Set(setup.model.apps.filter((a) => {
        const f = (a.folders || [])[0];
        return f && f.share === sh.name && !ownDataset(setup.plan, f.share, f.dir);
      }).map((a) => a.name))];
      if (!apps.length) return;
      const list = apps.length > 8 ? `${apps.slice(0, 8).join(', ')} … (+${apps.length - 8})` : apps.join(', ');
      out.push(T(is ? 'partner.apply_share_on' : 'partner.apply_share_off', { n: apps.length, partner: p.name, share: sh.name, list })
        + (is ? '' : ' ' + T('partner.apply_keeps', { partner: p.name, share: sh.name })));
    });
  });
  return out;
}

/** 2.0.1: «With appdata go 6 apps» - the ones among them (or going alone) whose dump and template don't: a line per partner */
function partnerBareLines() {
  const m = setup.model;
  if (!m) return [];
  return setupPartners().map((p) => {
    const apps = m.apps.filter((a) => appDataOnly(a, setup.plan).some((x) => x.id === p.id)).map((a) => a.name);
    const list = apps.length > 8 ? `${apps.slice(0, 8).join(', ')} … (+${apps.length - 8})` : apps.join(', ');
    return apps.length ? T('partner.apply_data_only', { n: apps.length, partner: p.name, list }) : '';
  }).filter(Boolean);
}

/**
 * 2.0.1: the backup place in the apply dialog, a line of its own: new to a partner with what goes along and that the copy there
 * isn't encrypted - a proposal of mine says so and can stay out -, or that it stays here while units go
 */
function placeApplyLines() {
  const out = [];
  // new there: a partner settings.ini doesn't send it to, or the place moved to another share
  const saved = setup.plan.have_settings && (setup.plan.O || {})['general|dumps_share'] === dget('general|dumps_share', '') ? placeSaved() : [];
  const fresh = placeGoesTo(setup.plan).filter((p) => !saved.includes(p.id));
  if (fresh.length) {
    const p = el('p', 'callout bk-place-go', placeTakesText(fresh.map((x) => x.name).join(', ')));
    if (fresh.some((x) => (setup.placeAuto || new Set()).has(x.id))) {
      const no = el('button', 'btn small plain', T('setup.decline'));
      no.type = 'button';
      no.onclick = () => { setupDecline(PLACE_KEY); renderSetup(); setupApply(); };
      p.append(' ', chip(T('setup.proposal'), 'quiet', T('setup.proposal_tip')), ' ', no);
    }
    out.push(p);
    placeRoomLines(fresh).forEach((l) => out.push(el('p', l.warn ? 'callout warn' : 'role', l.text)));
  }
  return out.concat(placeHomeNodes('', () => { renderSetup(); setupApply(); }));
}

/** What a partner gets with a unit, as far as the plan knows it; '' not measured (an app's folder only while it waits as a new one) */
function unitSize(u) {
  const [of, name] = u === 'place' ? ['place'] : [u.slice(0, u.indexOf(':')), u.slice(u.indexOf(':') + 1)];
  if (of === 'vm') { const x = setup.model.vms.find((v) => v.name === name); return x && x.v.bytes > 0 ? fmt.size(x.v.bytes) : ''; }
  if (of === 'app') {
    const a = setup.model.apps.find((x) => x.name === name);
    const sizes = (a ? a.folders : []).map((f) => (((setup.plan.shares.find((sh) => sh.name === f.share) || {}).waiting || []).find((w) => w.dir === f.dir) || {}).bytes);
    return sizes.length && sizes.every(Number.isInteger) ? fmt.size(sizes.reduce((n, b) => n + b, 0)) : '';
  }
  const row = of === 'place' ? placeRow() : setup.plan.shares.find((sh) => sh.name === name);
  return row && shareBytes(row) >= 0 ? shareSize(row) : '';
}

/**
 * The apply dialog's group «To partners»: per partner what goes there - a unit new to it «(new)», one taken over from
 * a partnership ended at the Team Lead (engine 2.45, the hint partner_anew) «(taken over from X)», and what no longer goes
 */
function partnerApplyLines() {
  const partners = setup.plan.partners || [];
  const saved = setup.plan.have_settings ? setupSaved() : null;
  // the sections settings.ini has that the plan no longer has: ended partners, by id -> name
  const goneIds = saved ? [...new Set(Object.keys(saved).filter((k) => /^partner\|[0-9a-f]{8}\|name$/.test(k)).map((k) => k.split('|')[1]))]
    .filter((id) => !partners.some((p) => p.id === id)) : [];
  const anew = (setup.plan.messages || []).filter((m) => m && m.code === 'partner_anew' && m.params);
  return partners.map((p) => {
    const now = partnerUnits(setup.draft, p.id);
    // 2.0.2: each with what stays here of it, also at the very first Apply; 2.0.4: what goes there for the first time with its size
    const less = (u) => { const l = unitLeft(u, [p.id], setup.plan); return unitLabel(u) + (l.length ? ` (${T('setup.partner_left', { list: namesSome(l.map((c) => c.folder || c.dataset)) })})` : ''); };
    const size = (u) => unitSize(u) || T('setup.out.unmeasured');
    if (!saved) return [T('partner.apply_to', { name: partnerLabel(p) }), now.length ? now.map((u) => `${less(u)} (${size(u)})`).join(', ') : T('partner.apply_none')];
    const before = partnerUnits(saved, p.id);
    // a gone partner of several namesakes: taken over by the pair chosen (anewChoiceBox()), never by its name
    const chosen = (id) => anewChoices().some((c) => c.id === id);
    const from = goneIds.filter((id) => (chosen(id) ? (setup.anewPick || {})[id] === p.id
      : anew.some((m) => m.params.partner === saved[`partner|${id}|name`] && m.params.new === p.name)));
    const fromOf = (u) => from.find((id) => partnerUnits(saved, id).includes(u));
    const label = (u) => {
      if (before.includes(u)) return less(u);
      const o = fromOf(u);
      return `${less(u)} (${o ? T('partner.apply_from', { name: saved[`partner|${o}|name`] }) : `${T('partner.apply_new')}, ${size(u)}`})`;
    };
    const minus = before.filter((u) => !now.includes(u));
    let text = now.length ? now.map(label).join(', ') : T('partner.apply_none');
    if (minus.length) text += ` (${T('partner.apply_removed', { list: minus.map(unitLabel).join(', ') })})`;
    return [T('partner.apply_to', { name: partnerLabel(p) }), text];
  });
}

function setupKopia(plan) {
  const s = Office.place('setup.kopia', setupSection(T('setup.kopia'), T('setup.kopia_sub')));
  const basics = el('div', 'bk-form');
  basics.appendChild(Office.place('setup.ds_label', dumpsShareField(plan)));
  const flashOpts = plan.flash.dataset ? ['snapshot', 'tar', 'off'] : ['tar', 'off'];
  const flashField = field(flashLabel(plan), selectInput('flash|mode', flashOpts, (o) => T('setup.flash.' + o)),
    plan.flash.dataset ? T('setup.g_flash_zfs', { ds: plan.flash.dataset }) : T('setup.g_flash_other', { fs: plan.flash.fs || '?' }));
  // a new server with a ZFS boot pool: the flash's old source (_flash) goes on at «snapshot» with Kopia on (oldLine())
  const oldF = plan.flash.dataset ? oldLine('flash', '_flash', undefined, () => dset('flash|mode', 'snapshot')) : null;
  if (oldF) flashField.appendChild(oldF);
  basics.appendChild(Office.place('setup.g_flash', flashField));
  const asleep = asleepChoice(plan);
  if (asleep) basics.appendChild(asleep);
  s.appendChild(basics);
  const pl = presetLine(plan);              // engine 2.31: the default for new things
  if (pl) s.appendChild(pl);
  // engine 2.27/2.42: the partner offices this office sends to (paired at the Team Lead) - and the backup place to them as a level
  if ((plan.partners || []).length) {
    const line = el('p', 'role bk-partners-line', T('partner.setup_line', { names: plan.partners.map((p) => partnerLabel(p) + (p.key ? '' : ` (${T('partner.no_key')})`)).join(', ') }));
    s.appendChild(line);
    const choose = anewChoiceBox();          // a gone partner whose name several pairs carry: which one gets its units (2026-10-29)
    if (choose) s.appendChild(choose);
    const pl = placeLevelPick(plan);
    if (pl) s.appendChild(Office.place('partner.place', pl));
  }
  s.appendChild(placeGuide());
  return s;
}

/**
 * «main» - Kopia's own repository as the KopiaUI (or the Consultant) set it up: the switch «Back up to USB, NAS or cloud
 * (Kopia)», the way to the Consultant, and Kopia's facts once it is on (the container, the mapping, the repository, its
 * problem) - the first part of the step «Targets» (under «Basics» before 2.0.0). Nodes, in order
 */
function setupKopiaMain(plan) {
  const k = plan.kopia;
  const out = [];
  const on = dget('kopia|enabled') === 'yes';
  // engine 2.54: Docker switched off - Kopia runs in a container: greyed with the reason (switched on earlier: it can be unticked)
  const dockerOff = plan.docker_service === false;
  const kbox = checkbox(T('setup.kopia_on'), on, (v) => {
    dset('kopia|enabled', v ? 'yes' : 'no');
    // «main» off: what went there stays local - unless an extra target (a USB disk) goes on taking it (review B2)
    if (!v && !kopiaCopies()) Object.keys(setup.draft).forEach((key) => { if (/^share\|.+\|mode$/.test(key) && setup.draft[key] === 'kopia') setup.draft[key] = 'snapshot'; });
    setupDerive();
    renderSetup();
  }, dockerOff ? T('setup.k_problem.docker_off') : T('setup.kopia_on_hint'));
  if (dockerOff && !on) { kbox.querySelector('input').disabled = true; kbox.classList.add('bk-off'); }
  out.push(kbox);
  if (!dockerOff) {
    const how = el('p', 'bk-note');
    how.appendChild(kopiaHelpLink());
    out.push(how);
  }
  if (!on || dockerOff) return out;
  if (!plan.P['kopia|enabled'] || plan.P['kopia|enabled'] !== 'yes') {
    const first = firstOutBox();
    if (first) out.push(first);
    out.push(el('p', 'callout', T('setup.kopia_recheck')));
    return out;
  }
  const facts = el('dl', 'kv');
  const fact = (label, value, bad) => {
    facts.appendChild(el('dt', '', label));
    facts.appendChild(el('dd', bad ? 'bk-bad' : '', value));
  };
  if (k.candidates.length > 1) {
    const sel = selectInput('kopia|container', k.candidates);
    facts.appendChild(el('dt', '', T('setup.k_container')));
    const dd = el('dd'); dd.appendChild(sel); facts.appendChild(dd);
  } else {
    fact(T('setup.k_container'), k.container ? `${k.container} (${k.image || '?'}) — ${T(k.running ? 'setup.k_running' : 'setup.k_stopped')}` : T('setup.k_none'), !k.container || !k.running);
  }
  const main = (k.mappings || []).find((m) => m.main);
  if (main) fact(T('setup.k_mapping'), `${main.source} → ${main.target} (${main.rw ? 'rw' : 'ro'}, ${main.propagation || 'private'})`, main.rw || !/slave|shared/.test(main.propagation));
  if (k.probe !== null) fact(T('setup.k_probe'), T('setup.k_probe_' + k.probe), k.probe !== 0);
  if (k.connected) fact(T('setup.k_repo'), `${k.identity} · ${k.storage || '?'}${k.version ? ' · Kopia ' + k.version : ''}`);
  if (k.server_uid !== '') fact(T('setup.k_uid'), k.server_uid === '0' ? 'root' : `UID ${k.server_uid}`, k.server_uid !== '0');
  out.push(facts);
  if (k.problem && k.problem !== 'off') {
    const p = el('p', 'callout warn', kopiaProblemText(k.problem, k.container || 'kopia', plan));
    if (Office.desks.has('caretaker')) {
      const a = el('a', '', T('setup.k_caretaker'));
      a.href = '#/caretaker';
      p.append(' ', a);
    }
    out.push(p);
  }
  if (k.host_is_container_id) out.push(el('p', 'callout warn', T('setup.k_hostid', { name: k.container })));
  const mis = kopiaRootMismatch(plan);
  if (mis) out.push(el('p', 'callout warn', T('setup.k_root_old', { name: k.container || 'kopia', now: mis.now, old: mis.old, host: mis.host })));
  return out;
}

/**
 * Engine 2.28: a pool (or disk) that sleeps at the run's time - woken for its snapshot as before, or left asleep: its
 * shares are left out that night. One honest sentence each; what sleeps right now from the plan's look at disks.ini.
 * Only with an engine that knows the key (the plan carries asleep_pools).
 */
function asleepChoice(plan) {
  if (plan.asleep_pools === undefined || !plan.bases.some((b) => b.fs === 'zfs' || b.fs === 'btrfs')) return null;
  const f = el('div', 'field bk-asleep');
  f.appendChild(el('span', 'field-title', T('setup.asleep.label')));
  const opts = el('div', 'bk-asleep-opts');            // the radios apart: «.field > label» is the field's title style
  f.appendChild(opts);
  const cur = dget('general|asleep_pools', 'wake') === 'skip' ? 'skip' : 'wake';
  ['wake', 'skip'].forEach((o) => {
    const label = el('label', 'check');
    const input = el('input');
    input.type = 'radio';
    input.name = 'bk-asleep';
    input.checked = cur === o;
    input.onchange = () => { dset('general|asleep_pools', o); Office.keepInPlace(input, () => renderSetup()); };
    const span = el('span', '', T('setup.asleep.' + o));
    span.appendChild(el('small', '', T('setup.asleep.' + o + '_hint', { n: plan.asleep_nights || 7 })));
    label.append(input, span);
    opts.appendChild(label);
  });
  const now = [...new Set([...plan.shares, ...(plan.vms || [])].flatMap((x) => x.asleep_bases || []))].sort();
  if (now.length) f.appendChild(el('small', '', T('setup.asleep.now', { names: now.join(', ') })));
  return f;
}

/**
 * «pool asleep now» on a share's or VM's row (engine 2.28, the plan's asleep_bases): what the backup does with it, in its tip.
 * The backup place's pool is woken whatever the choice (the packages are the point - backup.sh asleep_plan): a unit whose
 * sleeping parts all lie there is never «left out» (S9).
 */
function asleepChip(bases) {
  if (!bases || !bases.length) return null;
  const disk = bases.every((b) => /^disk\d+$/.test(b));
  const skip = dget('general|asleep_pools', 'wake') === 'skip';
  const place = setup.plan ? (setup.plan.shares || []).find((sh) => sh.name === dget('general|dumps_share')) : null;
  const placeBases = place ? String(place.locations || '').split(/[\s,]+/).filter(Boolean) : [];
  const woken = skip && bases.every((b) => placeBases.includes(b));
  return chip(T(disk ? 'setup.asleep.chip_disk' : 'setup.asleep.chip'), '',
    T(woken ? 'setup.asleep.chip_place' : skip ? 'setup.asleep.chip_skip' : 'setup.asleep.chip_wake', { names: bases.join(', ') }));
}

function shareWhy(sh) {
  const code = sh.why || '';
  if (!code) return sh.why_text || '';
  const arg = sh.why_arg;
  const gb = Number(arg);
  if (code === 'timemachine' && arg === 'name') return T('setup.why.timemachine_name');   // only a guess from the name
  return T('setup.why.' + code, { arg, size: isNaN(gb) || arg === '' ? arg : gb < 0 ? '> ?' : fmt.size(gb * 1073741824) });
}

/**
 * A setup row with «Details» / «Less» unfolds on a click of the row itself too (2026-10-08: «clicking the bar
 * doesn't open or close any more»), like the protection table's rows: `.unfolds` (cursor, hover), the name a button
 * for the keyboard (Enter / Space) with aria-expanded, the «Details» button beside it in step. A click on a field, a
 * select, a label, a chip, a link or another button inside keeps its own job; selecting text folds nothing.
 * `toggle()` folds or unfolds (the page is drawn anew: setupToggleOpen()).
 */
const UNFOLD_OWN = 'button, a, input, select, textarea, label, [data-own], .chip';
function setupUnfold(row, name, more, open, toggle) {
  row.classList.add('unfolds');
  if (open) row.classList.add('open');
  name.classList.add('bk-unfold-name');
  name.tabIndex = 0;
  name.setAttribute('role', 'button');
  name.setAttribute('aria-expanded', String(!!open));
  name.title = T('details');
  if (more) more.setAttribute('aria-expanded', String(!!open));
  row.onclick = (e) => {
    if (e.target && e.target.closest && e.target.closest(UNFOLD_OWN)) return;
    if (typeof window !== 'undefined' && window.getSelection && String(window.getSelection()).length) return;   // selecting text
    toggle();
  };
  name.onkeydown = (e) => {
    if (e.target !== name || (e.key !== 'Enter' && e.key !== ' ')) return;
    e.preventDefault();
    toggle();
  };
  return row;
}

/** Fold or unfold a setup row (its key in setup.open): drawn anew, the row stays where it was on screen, the focus too */
function setupToggleOpen(key, row) {
  const before = row && row.isConnected ? row.getBoundingClientRect().top : null;
  const focused = !!(row && document.activeElement && row.contains(document.activeElement));
  Office.keepInPlace(row, () => {
    if (setup.open.has(key)) setup.open.delete(key); else setup.open.add(key);
    renderSetup();
    const now = view && [...view.querySelectorAll('[data-unfold]')].find((r) => r.dataset.unfold === key);
    if (!now) return;
    if (before !== null) {
      const diff = now.getBoundingClientRect().top - before;
      if (Math.abs(diff) > 1) window.scrollBy(0, diff);
    }
    const name = focused && now.querySelector('.bk-unfold-name');
    if (name) name.focus({ preventScroll: true });
  });
}

/**
 * A share's mode select (step 3): off | local snapshot | snapshot + offsite — with a pair also «snapshot + partner» and
 * «snapshot + partner + offsite» (2.42; the value is the mode, the partner part the draft's list `pKey`); the partner
 * options are greyed with the engine's reason when the share isn't a ZFS dataset of its own
 */
function modeSelect(sh, modes, pKey) {
  const key = `share|${sh.name}|mode`;
  const withPartner = !!(pKey && setupPartners().length);
  const pOn = withPartner && partnerListOf(pKey).length > 0;
  const sel = el('select', 'picker');
  const options = [];
  modes.forEach((o) => {
    options.push({ value: o, mode: o, partner: false, text: T('setup.mode.' + o) });
    if (withPartner && o !== 'off') options.push({ value: o + '+partner', mode: o, partner: true, text: T('setup.mode.' + o + '_partner') });
  });
  const mode = dget(key, modes[modes.length - 1]);
  options.forEach((o) => {
    const opt = new Option(o.text, o.value);
    if (o.partner && !sh.partner_ok) { opt.disabled = true; opt.title = T('partner.why.' + (sh.partner_why || 'no_dataset')); }
    else if (o.mode === 'snapshot' && shareNoSnap(sh)) { opt.disabled = mode !== 'snapshot'; opt.title = T('setup.no_snap_opt'); }
    sel.appendChild(opt);
  });
  const now = options.find((o) => o.mode === mode && o.partner === (pOn && mode !== 'off')) || options.find((o) => o.mode === mode) || options[options.length - 1];
  sel.value = now.value;
  // a new share left open («Decide later»): said as its state, every other choice decides it
  const later = shareLater(sh.name);
  if (later) { const none = new Option(T('setup.later_chip'), ''); sel.insertBefore(none, sel.firstChild); sel.value = ''; }
  sel.onchange = () => {
    const o = options.find((x) => x.value === sel.value) || now;
    if (later && sel.value === '') return;
    if (later) laterSet('share:' + sh.name, false);
    dset(key, o.mode);
    if (withPartner) partnerListSet(pKey, o.partner);
    setupDerive();
    Office.keepInPlace(sel, () => renderSetup());
  };
  return sel;
}

function setupShares(plan) {
  const s = Office.place('setup.shares', setupSection(T('setup.shares'), T('setup.shares_sub')));
  const cannot = placeCannotLine('share');
  if (cannot) s.appendChild(cannot);
  const kopiaOn = kopiaCopies();
  const waits = waitingFolders();
  const wrap = el('div', 'box table-wrap');
  const table = el('table', 'grid bk-shares');
  const hr = el('tr');
  ['share', 'where', 'size', 'mode', 'why', ''].forEach((c) => hr.appendChild(el('th', '', c ? T('setup.col.' + c) : '')));
  const thead = el('thead'); thead.appendChild(hr); table.appendChild(thead);
  const body = el('tbody');
  plan.shares.forEach((sh) => {
    // the filter: its name, its folders at the top, its new folders; «only what's new»: a new share or one with new folders
    const ws = waits.filter((w) => w.share === sh.name);
    if (!fitRow([sh.name, ...(sh.top || []), ...ws.map((w) => w.dir)], shareIsNew(sh, ws))) return;
    const wordsFit = !fitting.flt.words.length || setupFits({ words: fitting.flt.words, onlyNew: false }, sh.name, false);
    const wsShown = wordsFit ? ws : ws.filter((w) => setupFits({ words: fitting.flt.words, onlyNew: false }, w.dir, true));
    const tr = Office.place('setup:share:' + sh.name, el('tr'));
    tr.dataset.share = sh.name;
    const nameCell = el('th');
    const shareName = el('span', '', sh.name);
    nameCell.appendChild(shareName);
    // new since the last setup (engine 2.31: the default decides it - a big one under «local + Kopia» waits for the user)
    if (setup.newItems.has('share:' + sh.name)) {
      const keep = !!presetKeep(sh, plan);                 // one the engine never backs up on its own: as the plan says
      const big = !keep && presetNewAsk(sh, presetNow());
      nameCell.append(' ', shareLater(sh.name) ? laterChip() : newChip(keep ? 'keep' : big ? 'big' : null, true));
      if (big) nameCell.append(' ', newSizeChip(sh));
    }
    tr.appendChild(nameCell);
    const whereCell = el('td', '', sh.where === '-' ? '' : sh.where);
    const ac = asleepChip(sh.asleep_bases);
    if (ac) whereCell.append(' ', ac);
    tr.appendChild(whereCell);
    tr.appendChild(el('td', 'num', shareSize(sh)));
    const modeCell = el('td');
    const lock = setup.locks[sh.name];
    const isPlace = sh.name === dget('general|dumps_share', '');
    // the share's partner list (2.42): the select's partner options set it — the backup place has its own switch in «Basics»
    const pKey = isPlace ? null : `share|${sh.name}|partner`;
    // the backup place: at least local, Kopia on top is the user's choice
    const atLeast = lock && lock.min ? LV.slice(lock.lv).filter((o) => kopiaOn || o !== 'kopia').reverse() : null;
    if (sh.exists && atLeast && atLeast.length > 1) {
      const sel = modeSelect(sh, atLeast, pKey);
      sel.title = T(isPlace ? 'setup.lock_place_hint' : 'setup.lock_min_hint');
      modeCell.appendChild(sel);
    } else if (sh.exists && lock) {
      // fixed by the VMs and apps above (or the backup place) — the partner part stays the user's
      const sel = modeSelect(sh, [LV[lock.lv]], pKey);
      if (!pKey || !setupPartners().length) sel.disabled = true;
      sel.title = T(lock.min ? 'setup.lock_place_hint' : 'setup.lock_hint');
      modeCell.appendChild(sel);
    } else if (sh.exists) {
      const opts = kopiaOn ? ['kopia', 'snapshot', 'off'] : ['snapshot', 'off'];
      modeCell.appendChild(modeSelect(sh, opts, pKey));
    } else {
      modeCell.appendChild(chip(T('setup.gone'), 'warn'));
    }
    if (sh.exists && pKey) {
      const pc = partnerChoice(pKey, !!sh.partner_ok, sh.partner_why, dget(`share|${sh.name}|mode`, 'off') === 'off');
      if (pc) modeCell.appendChild(pc);
      // 1.60.1: explained only - bringing it onto one pool, or making it a dataset, is the user's
      if (setupPartners().length && !sh.partner_ok && ['not_dataset', 'split'].includes(sh.partner_why)) {
        modeCell.appendChild(whyFold('share:' + sh.name, T('dsw.share_' + sh.partner_why), null));
      }
    }
    // engine 2.74: going to a partner without the datasets inside it — said on the row, by the draft (2.0.2: before, a share put
    // onto its first partner said nothing until the next look at the server)
    const lc = sh.exists ? leftChip(isPlace ? 'place' : 'share:' + sh.name) : null;
    if (lc) modeCell.append(' ', lc);
    // engine 2.55: said on the row — at «local snapshot» nothing backs it up, at «offsite» Kopia reads it live
    if (sh.exists && shareNoSnap(sh)) {
      const m = dget(`share|${sh.name}|mode`, 'off');
      if (m === 'snapshot') modeCell.append(' ', chip(T('setup.no_snap'), 'warn', T(kopiaOn ? 'setup.no_snap_hint' : 'setup.no_snap_hint_nokopia')));
      else if (m === 'kopia') modeCell.append(' ', chip(T('live'), '', T('live_hint')));
    }
    // a new server: the share's old offsite source, going on or staying as it is (oldLine())
    const old = sh.exists ? oldLine('share', sh.name, shareHere(sh),
      lock && !lock.min ? null : () => dset(`share|${sh.name}|mode`, 'kopia')) : null;
    if (old) modeCell.appendChild(old);
    if (ownSourceEmpty(sh)) modeCell.appendChild(el('div', 'row-meta bk-old', T('setup.old.own_empty', { share: sh.name })));
    tr.appendChild(modeCell);
    const why = el('td', 'bk-why', lock ? T('setup.lock', { list: lock.why.join(', ') }) : shareWhy(sh));
    if (sh.notes.length) why.title = sh.notes.join('\n');
    tr.appendChild(why);
    const more = el('td');
    if (sh.exists) {
      // the whole row unfolds to its details, the button beside it says so (setupUnfold())
      const toggle = () => setupToggleOpen(sh.name, tr);
      const b = button(setup.open.has(sh.name) ? T('setup.less') : T('setup.more'), 'small plain', toggle);
      more.appendChild(b);
      tr.dataset.unfold = sh.name;
      setupUnfold(tr, shareName, b, setup.open.has(sh.name), toggle);
    }
    tr.appendChild(more);
    body.appendChild(tr);
    if (setup.open.has(sh.name)) {
      const dtr = el('tr', 'bk-detail');
      const td = el('td');
      td.colSpan = 6;
      td.appendChild(shareDetails(sh, plan));
      dtr.appendChild(td);
      body.appendChild(dtr);
    }
    // its new folders: only local so far, waiting for a decision (engine 2.21) - with filter words those they meet
    if (wsShown.length) {
      const wtr = el('tr', 'bk-detail');
      const td = el('td');
      td.colSpan = 6;
      td.appendChild(waitingBox(wsShown));
      wtr.appendChild(td);
      body.appendChild(wtr);
    }
  });
  table.appendChild(body);
  wrap.appendChild(table);
  s.appendChild(wrap);
  return s;
}

function shareDetails(sh, plan) {
  const k = (x) => `share|${sh.name}|${x}`;
  const box = el('div', 'bk-form');
  if (sh.notes.length) box.appendChild(el('p', 'callout', sh.notes.join(' · ')));
  box.appendChild(field(T('setup.f_retention'), textInput(k('retention'), /^\d+ \d+ \d+$/, dget('zfs|retention', '')), T('setup.f_retention_hint')));
  if (kopiaCopies()) {
    if (kopiaRepos()) box.appendChild(field(T('setup.f_kopia_retention'), textInput(k('kopia_retention'), /^(\d+|inherit)( (\d+|inherit)){5}$/, T('setup.f_like_all')), T('setup.f_kopia_retention_hint')));
    const ign = listInput(k('kopia_ignore'), 3);
    box.appendChild(field(T(kopiaRepos() ? 'setup.f_ignore' : 'setup.f_ignore_files'), ign, T('setup.f_ignore_hint')));
    // every folder at the top of the share, with the containers that use it
    const users = new Map();
    (sh.top || []).forEach((d) => users.set(d, []));
    sh.folders.forEach((f) => {
      if (!users.has(f.dir)) users.set(f.dir, []);
      if (!users.get(f.dir).includes(f.container)) users.get(f.dir).push(f.container);
    });
    const asleep = sh.top_asleep || [];
    if (users.size || sh.top_many || asleep.length) {
      const sug = el('div', 'bk-chips');
      sug.appendChild(el('small', 'role', T(users.size ? 'setup.f_folders' : 'setup.f_folders_none')));
      users.forEach((cts, dir) => {
        const rule = `/${dir}/`;
        const have = (dget(k('kopia_ignore'), []) || []).includes(rule);
        const c = button(cts.length ? `${rule} · ${cts.join(', ')}` : rule, 'small ' + (have ? '' : 'plain'), () => {
          const list = [...(dget(k('kopia_ignore'), []) || [])];
          const i = list.indexOf(rule);
          if (i >= 0) list.splice(i, 1); else list.push(rule);
          dset(k('kopia_ignore'), list);
          renderSetup();
        });
        c.title = T(have ? 'setup.f_folder_on' : 'setup.f_folder_off');
        sug.appendChild(c);
      });
      if (sh.top_many) sug.appendChild(el('small', 'role', T('setup.f_folders_many')));
      if (asleep.length) sug.appendChild(el('small', 'role', T('setup.f_folders_asleep', { disks: asleep.join(', ') })));
      box.appendChild(sug);
    }
  }
  box.appendChild(field(T('setup.f_method'), selectInput(k('method'), ['auto', 'live'], (o) => T('setup.method.' + o)), T('setup.f_method_hint')));
  if (sh.children.length) {
    const kids = el('div');
    sh.children.forEach((ds) => {
      const list = dget(k('exclude_dataset'), []) || [];
      kids.appendChild(checkbox(ds, !list.includes(ds), (v) => {
        const now = [...(dget(k('exclude_dataset'), []) || [])].filter((x) => x !== ds);
        if (!v) now.push(ds);
        dset(k('exclude_dataset'), now);
      }));
    });
    box.appendChild(field(T('setup.f_children'), kids, T('setup.f_children_hint')));
  }
  return box;
}

// ---- what is new (engine 2.21): only local and kept running until the user decides here
/**
 * The new folders (the plan's shares[].waiting) of the shares that go to Kopia in the draft, each with the app or
 * VM it belongs to - then that one's level decides; the others the user decides: only local or local + Kopia.
 * Engine 2.37: only the app/VM shares (app_share) have such folders - in every other share a new folder goes with it.
 */
function waitingFolders() {
  const m = setup.model;
  if (!m || !kopiaCopies()) return [];
  const out = [];
  (setup.plan.shares || []).forEach((sh) => {
    if (!(sh.waiting || []).length || dget(`share|${sh.name}|mode`) !== 'kopia') return;
    if ('app_share' in sh && !(sh.app_share || []).length) return;
    sh.waiting.forEach((wf) => {
      const app = m.apps.find((a) => a.folders.some((f) => f.share === sh.name && f.dir === wf.dir));
      const vm = app ? null : m.vms.find((x) => x.folders.some((f) => f.share === sh.name && f.dir === wf.dir));
      const owner = app ? { name: app.name, key: 'app:' + app.id, step: 2 } : vm ? { name: vm.name, key: 'vm:' + vm.name, step: 1 } : null;
      out.push({ share: sh.name, dir: wf.dir, bytes: wf.bytes, since: wf.first_seen, owner });
    });
  });
  return out;
}
/** A folder as a part of a Kopia rule: what Kopia reads as a pattern becomes ? (like the engine's new_rule_name) */
const ruleName = (dir) => dir.replace(/[*?[\]\\]/g, '?');
/** local | kopia | null (not decided in the draft) */
function waitChoice(w, from = null) {          // from: other settings than the draft (the proposal: setup.base)
  const get = (k) => (from ? from[k] : dget(k, [])) || [];
  const known = get(`share|${w.share}|kopia_known`);
  const ign = get(`share|${w.share}|kopia_ignore`);
  if (known.includes(`/${w.dir}/`)) return 'kopia';
  if (ign.includes(`/${w.dir}/`) || ign.includes(`/${ruleName(w.dir)}/`)) return 'local';
  return null;
}
/** only local = a Kopia ignore rule; local + Kopia = recorded in kopia_known */
function waitSet(w, choice) {
  const kk = `share|${w.share}|kopia_known`;
  const ki = `share|${w.share}|kopia_ignore`;
  const rules = [`/${w.dir}/`, `/${ruleName(w.dir)}/`];
  const known = (dget(kk, []) || []).filter((x) => x !== rules[0]);
  const ign = (dget(ki, []) || []).filter((x) => !rules.includes(x));
  if (choice === 'kopia') known.push(rules[0]);
  else ign.push(rules[1]);
  dset(kk, known);
  dset(ki, ign);
}
const waitHow = (w) => (w.owner ? T('setup.waiting_follows', { name: w.owner.name, level: levelWord(w.owner.key, unitPartnerKey(w.owner.key)) })
  : T('setup.waiting_' + (waitChoice(w) || 'local')));

/** Step 3, under a share: its new folders, waiting for a decision - only local so far */
function waitingBox(ws) {
  const box = el('div', 'bk-waiting bk-isnew');
  const head = el('div', 'role', T('setup.waiting_head'));
  if (presetNow() !== 'auto') head.append(' ', newChip());      // engine 2.31: the default decided them - Apply takes them in so
  box.appendChild(head);
  ws.forEach((w) => {
    const row = Office.place(`setup:wait:${w.share}/${w.dir}`, el('div', 'bk-waitrow'));
    const name = el('span', 'mono', `/${w.dir}/`);
    const meta = [w.bytes ? fmt.size(w.bytes) : '', w.since ? T('setup.waiting_since', { when: fmt.relative(w.since) }) : ''].filter(Boolean).join(' · ');
    row.append(name);
    if (meta) row.appendChild(el('small', 'role', meta));
    if (w.owner) {
      row.appendChild(chip(waitHow(w), '', T('setup.waiting_follows_hint', { step: w.owner.step })));
    } else {
      const later = isLater(waitKey(w));                 // left open («Decide later»): none lit
      const now = later ? '' : waitChoice(w) || 'local';
      if (later) row.appendChild(laterChip());
      const g = el('div', 'bk-seg');
      g.setAttribute('role', 'radiogroup');
      ['local', 'kopia'].forEach((c) => {
        const b = el('button', c === now ? 'on' : '', T('setup.waiting_' + c));
        b.type = 'button';
        b.setAttribute('role', 'radio');
        b.setAttribute('aria-checked', String(c === now));
        b.title = T('setup.waiting_' + c + '_hint');
        b.onclick = () => {
          if (c === now) return;
          if (later) laterSet(waitKey(w), false);
          waitSet(w, c);
          Office.keepInPlace(g, () => renderSetup());
        };
        g.appendChild(b);
      });
      row.appendChild(g);
    }
    box.appendChild(row);
  });
  return box;
}

// ---- steps 1 and 2: the VMs and apps the user wants back decide the shares they live in
// A level per VM / app: 0 not backed up, 1 local snapshot, 2 local + Kopia. Shares,
// running containers, dumps and Kopia's exceptions follow from them (setupDerive).
const LV = ['off', 'snapshot', 'kopia'];

/** Each app's own folders (ownFolders) and the ones it only uses (otherFolders, with their owner's name or null) */
function ownFoldersOf(apps) {
  const users = new Map();
  apps.forEach((a) => a.folders.forEach((f) => {
    const k = `${f.share}|${f.dir}`;
    if (!users.has(k)) users.set(k, []);
    users.get(k).push(a);
  }));
  const ownerOf = new Map();
  users.forEach((list, k) => {
    const dir = k.slice(k.indexOf('|') + 1).toLowerCase();
    const named = list.find((a) => [a.name, ...a.members].some((n) => String(n).toLowerCase() === dir));
    const writers = list.filter((a) => a.rwDirs && a.rwDirs.has(k));
    ownerOf.set(k, named || (writers.length === 1 ? writers[0] : null));
  });
  apps.forEach((a) => {
    a.ownFolders = a.folders.filter((f) => ownerOf.get(`${f.share}|${f.dir}`) === a);
    a.otherFolders = a.folders.filter((f) => ownerOf.get(`${f.share}|${f.dir}`) !== a)
      .map((f) => ({ ...f, owner: (ownerOf.get(`${f.share}|${f.dir}`) || {}).name || null }));
    delete a.rwDirs;
  });
}

/** Apps (a compose stack or a single container) and VMs with the shares and folders they use */
function setupModel(plan) {
  const names = new Set(plan.shares.map((x) => x.name));
  // container shares (appdata & co.): folders of three or more containers - an app's home
  const homes = new Set(plan.shares.filter((x) => new Set((x.folders || []).map((f) => f.container)).size >= 3).map((x) => x.name));
  const groups = new Map();
  const skipped = [];
  plan.containers.forEach((c) => {
    if (c.kopia || c.why === 'office') { skipped.push(c); return; }
    const id = c.project ? 'stack:' + c.project : 'ct:' + c.name;
    if (!groups.has(id)) groups.set(id, { id, name: c.project || c.name, stack: !!c.project, members: [] });
    groups.get(id).members.push(c);
  });
  const apps = [...groups.values()].map((a) => {
    const members = a.members.map((c) => c.name);
    a.rwDirs = new Set(a.members.flatMap((c) => (c.binds || []).filter((b) => b.rw !== false && b.rw !== 'ro').map((b) => `${b.share}|${b.path.split('/')[0]}`)));
    const folders = [];
    const deps = new Map();
    a.members.forEach((c) => (c.binds || []).forEach((b) => {
      if (!names.has(b.share) || b.share.toLowerCase() === 'system') return;
      if (homes.has(b.share)) {
        const dir = b.path.split('/')[0];
        const has = folders.find((f) => f.share === b.share && f.dir === dir);
        if (dir && !has) folders.push({ share: b.share, dir, by: [c.name] });
        else if (has && !has.by.includes(c.name)) has.by.push(c.name);
        return;
      }
      const d = deps.get(b.share) || { share: b.share, paths: [] };
      if (b.path && !d.paths.includes(b.path)) d.paths.push(b.path);
      deps.set(b.share, d);
    }));
    // new since the last setup (engine 2.21: not in [docker] known): only local and keeps running until decided
    const fresh = !!plan.have_settings && a.members.every((c) => c.why === 'new');
    const newMembers = plan.have_settings && !fresh ? a.members.filter((c) => c.why === 'new').map((c) => c.name) : [];
    return {
      ...a, members, folders, deps: [...deps.values()], isNew: fresh, newMembers,
      dbs: plan.databases.filter((d) => members.includes(d.container)),
      ncs: plan.nextcloud.filter((n) => n.members.some((m) => members.includes(m))),
      // a cache that fills itself again apart from real data (the agent's volumes_cache, backupVolumeIsCache(); an older
      // agent's plan has none: all count as data)
      volumes: a.members.flatMap((c) => c.volumes.filter((v) => !(c.volumes_cache || []).includes(v)).map((v) => (a.stack ? `${c.name}: ${v}` : v))),
      volumesCache: a.members.flatMap((c) => c.volumes.filter((v) => (c.volumes_cache || []).includes(v)).map((v) => (a.stack ? `${c.name}: ${v}` : v))),
    };
  }).sort((x, y) => (y.stack - x.stack) || x.name.localeCompare(y.name, undefined, { sensitivity: 'base' }));
  const vms = (plan.vms || []).map((v) => {
    const disks = (v.disks || []).filter((d) => d.share && names.has(d.share));
    const folders = [];
    disks.forEach((d) => {
      const m = (d.source || '').match(/^\/mnt\/[^/]+\/[^/]+\/([^/]+)\//);
      if (m && !folders.some((f) => f.share === d.share && f.dir === m[1])) folders.push({ share: d.share, dir: m[1] });
    });
    return { name: v.name, v, own: v.own.length > 0, shares: [...new Set(disks.map((d) => d.share))], folders,
      isNew: !!plan.have_settings && v.why === 'new' };
  });
  // the new ones first in their step: they wait for a decision
  apps.sort((x, y) => (y.isNew - x.isNew));
  vms.sort((x, y) => (y.isNew - x.isNew));
  // 1.60.1 (a user: dropnook got «Make it a dataset…» for Nginx-Proxy-Manager-Official, a folder it only mounts read-only
  // for the certificates): a folder belongs to ONE app - the one named like it, else the only one writing to it; any other
  // app using it gets a note («also uses …»), never that folder's actions or partner level
  ownFoldersOf(apps);
  return { apps, vms, skipped, homes };
}

const levelOf = (key) => {
  const max = kopiaCopies() ? 2 : 1;
  return Math.min(setup.levels[key] ?? 0, max);
};

/**
 * Is this app or VM set up to go to a target or a partner? A stack whose containers all got new names (Compose v1 to v2, a changed
 * container_name) counts as new - its section is still there, and what the user set up is never lowered by itself (2.0.4)
 */
const savedOut = (kind, name) => { const O = (setup.plan.have_settings && setup.plan.O) || {}; return String(O[`${kind}|${name}|kopia`] || '') === 'yes' || !empty(O[`${kind}|${name}|partner`]); };

/** The levels as the draft says (settings.ini or the plan's proposals) */
function setupInitLevels() {
  const m = setup.model;
  const ignored = (share, dir) => (dget(`share|${share}|kopia_ignore`, []) || []).includes(`/${dir}/`);
  const onKopia = (folders) => folders.length > 0 && folders.every((f) => dget(`share|${f.share}|mode`) === 'kopia' && !ignored(f.share, f.dir));
  const fresh = !setup.plan.have_settings;          // a new setup sends nothing to Kopia unasked
  const nostop = (dget('docker|no_stop', []) || []).filter((n) => !saidNo('docker|no_stop').includes(n));
  const skip = dget('docker|skip', []) || [];
  setup.levels = {};
  setup.held = {};
  setup.deps = new Set();
  setup.depsOff = new Set();
  setup.depNote = new Map();
  setup.ownCfg = new Set();
  // at "local + Kopia" only through its share (its folders in a share at Kopia, no [app|vm] section of its own saved - a
  // settings.ini of an older office or of the terminal): it stays in the share's source until its level is clicked here.
  // Made a source of its own unasked, Apply listed its kopia and folder keys as changes nobody made (2026-10-22, the
  // update from 1.60: 15 of them) and its offsite history went on in a new source
  setup.viaShare = new Set();
  m.apps.forEach((a) => {
    // every app has at least its template or compose file: "not" only when the user said so (docker|skip)
    // a Kopia source of its own (engine 2.19) says "local + Kopia" also for an app without folders of its own
    let l = a.members.every((n) => skip.includes(n)) ? 0 : onKopia(a.folders) || dget(`app|${a.name}|kopia`) === 'yes' ? 2 : 1;
    if (fresh || (a.isNew && !savedOut('app', a.name))) l = Math.min(l, 1);           // new: never Kopia unasked
    if (!decidedCts(a).length) l = 0;                   // left open: no level lit (levelPick())
    if (l === 2 && dget(`app|${a.name}|kopia`) !== 'yes') setup.viaShare.add('app:' + a.id);
    setup.levels['app:' + a.id] = l;
    // its config folder saved in its own source (a folder line of an earlier Apply here): stays so, never a change
    const lines = dget(`app|${a.name}|folder`, []) || [];
    if (l === 2 && appCfgFolders(a).some((f) => lines.includes(`${f.share}/${f.dir}`))) setup.ownCfg.add(a.id);      // an app's further shares are never ticked unasked (they grow fast)
    // during the snapshot: the engine's proposal - media servers and apps without changing data keep running
    setup.held[a.id] = a.members.every((n) => nostop.includes(n) || skip.includes(n)) ? 'run' : 'stop';
  });
  m.vms.forEach((x) => {
    const k = (y) => `vm|${x.name}|${y}`;
    const shareOff = x.shares.some((sh) => dget(`share|${sh}|mode`, 'off') === 'off');
    // prepare none: "not" for a VM sharing its dataset (it isn't held); in a dataset of its own it can be
    // local and keep running (engine 2.21 proposes that for a new VM) - "not" is mode off there
    const unheld = dget(k('prepare')) === 'none' && !x.own;
    let l = shareOff || dget(k('mode')) === 'off' || unheld ? 0 : onKopia(x.folders) || dget(k('kopia')) === 'yes' ? 2 : 1;
    if (fresh || x.isNew) l = Math.min(l, 1);
    if (isLater('vm:' + x.name)) l = 0;
    if (l === 2 && dget(k('kopia')) !== 'yes') setup.viaShare.add('vm:' + x.name);
    setup.levels['vm:' + x.name] = l;
  });
}

/** Writes what the levels mean into the draft; remembers which shares they fix (setup.locks) */
function setupDerive() {
  const m = setup.model;
  if (!m) return;
  const need = new Map();
  const want = (share, l, who) => {
    if (l < 1) return;
    const n = need.get(share) || { lv: 0, why: [] };
    n.lv = Math.max(n.lv, l);
    if (!n.why.includes(who)) n.why.push(who);
    need.set(share, n);
  };
  const mins = new Map();
  // apps: not backed up = keeps running; backed up = stopped, its databases dumped
  const inApps = new Set(m.apps.flatMap((a) => a.members));
  const was = dget('docker|no_stop', []) || [];
  const wasSkip = dget('docker|skip', []) || [];
  const keep = was.filter((n) => !inApps.has(n));
  const skip = [];
  // left open («Decide later»): its containers stay as settings.ini has them - unknown there, so setup.sh leaves them new
  const open = new Set(m.apps.flatMap((a) => a.members.filter((n) => !decidedCts(a).includes(n))));
  if (open.size) {
    const O = setup.plan.O || {};
    keep.push(...(O['docker|no_stop'] || []).filter((n) => open.has(n)));
    skip.push(...(O['docker|skip'] || []).filter((n) => open.has(n)));
    if (dget('docker|known') !== undefined) dset('docker|known', dget('docker|known').filter((n) => !open.has(n)));
    open.forEach((n) => { laterKeep(`dump|${n}|`); laterKeep(`nextcloud|${n}|`); });
  }
  m.apps.forEach((a) => {
    const members = decidedCts(a);
    if (!members.length) return;
    const l = levelOf('app:' + a.id);
    if (l === 0) { skip.push(...members); keep.push(...members); }
    else if (setup.held[a.id] === 'run') keep.push(...members);
    else keep.push(...a.dbs.filter((d) => d.type === 'cache' && !open.has(d.container)).map((d) => d.container));   // a cache (redis) need not stop
    a.dbs.filter((d) => d.dumpable && !open.has(d.container)).forEach((d) => {
      const k = `dump|${d.container}|type`;
      dset(k, l > 0 ? (dget(k) ?? d.type) : undefined);
    });
    a.ncs.forEach((n) => n.members.filter((mb) => !open.has(mb)).forEach((mb) => {
      const k = `nextcloud|${mb}|preexisting_maintenance`;
      dset(k, l > 0 ? (dget(k) || n.preexisting || 'abort') : undefined);
    }));
    a.folders.forEach((f) => want(f.share, l, a.name));
    // its config folder in its own source: the share at least local (its snapshot is what Kopia reads), never raised
    // offsite for it — offsite stays the user's choice in step 3 (a lock with `min`, like the backup place's)
    appOwnCfg(a).forEach((f) => { const n = mins.get(f.share) || []; if (!n.includes(a.name)) n.push(a.name); mins.set(f.share, n); });
    // a share ticked to follow the app is raised to it, never lowered (it may go further than the app on its own)
    a.deps.forEach((d) => { if (setup.deps.has(`${a.id}|${d.share}`)) want(d.share, Math.max(l, LV.indexOf(dget(`share|${d.share}|mode`, 'off'))), a.name); });
  });
  const nostop = [...was.filter((n) => keep.includes(n)), ...keep.filter((n) => !was.includes(n))];
  dset('docker|no_stop', [...new Set(nostop)]);
  // a container in no app here (its Compose stack brought down, engine 2.60) keeps its place, as stored
  dset('docker|skip', [...new Set([...wasSkip.filter((n) => skip.includes(n) || !inApps.has(n)), ...skip.filter((n) => !wasSkip.includes(n))])]);
  // VMs: not backed up = not held (in a shared dataset it stays in the share's snapshot anyway)
  m.vms.forEach((x) => {
    const l = levelOf('vm:' + x.name);
    const k = (y) => `vm|${x.name}|${y}`;
    if (isLater('vm:' + x.name)) { laterKeep(`vm|${x.name}|`); return; }
    dset(k('mode'), x.own && l === 0 ? 'off' : 'snapshot');
    if (l === 0) dset(k('prepare'), 'none');
    else if (!dget(k('prepare')) || (dget(k('prepare')) === 'none' && !x.own)) dset(k('prepare'), ['yes', 'channel'].includes(x.v.agent) ? 'freeze' : 'pause');
    x.shares.forEach((sh) => want(sh, l, x.name));
  });
  setup.locks = {};
  // a lock writes over the share's mode; what stood there of its own - proposed, or set by the user - is kept beneath (setupDraftKeep())
  const under = new Map();
  const lockAt = (share, lock) => {
    const k = `share|${share}|mode`;
    const was = under.get(share) || (setup.under || under).get(share);
    under.set(share, { own: was && was.wrote === dget(k) ? was.own : dget(k), wrote: LV[lock.lv] });
    setup.locks[share] = lock;
    dset(k, LV[lock.lv]);
  };
  need.forEach((n, share) => lockAt(share, n));
  mins.forEach((who, share) => {
    if (setup.locks[share]) return;
    setup.locks[share] = { lv: 1, why: who, min: true };
    if (LV.indexOf(dget(`share|${share}|mode`, 'off')) < 1) dset(`share|${share}|mode`, 'snapshot');
  });
  // whatever goes to Kopia needs its templates, dumps and VM configurations there too: the backup share follows
  const ds = dget('general|dumps_share', '');
  if (ds && kopiaCopies()
      && Object.keys(setup.draft).some((k) => /^share\|.+\|mode$/.test(k) && k !== `share|${ds}|mode` && setup.draft[k] === 'kopia')) {
    lockAt(ds, { lv: 2, why: [T('setup.lock_pkg')] });
  }
  setup.under = under;
  // the packages keep their history in the backup share's snapshots: at least local (Kopia may be chosen on top)
  if (ds) {
    const lock = setup.locks[ds];
    if (lock) lock.why.push(T('setup.lock_place'));
    else {
      setup.locks[ds] = { lv: 1, why: [T('setup.lock_place')], min: true };
      if (LV.indexOf(dget(`share|${ds}|mode`, 'off')) < 1) dset(`share|${ds}|mode`, 'snapshot');
    }
  }
  // Kopia leaves out the folders of apps and VMs that are only local
  if (kopiaCopies()) {
    const dirs = new Map();
    const note = (f, l) => {
      const key = `${f.share}|${f.dir}`;
      dirs.set(key, Math.max(dirs.get(key) ?? 0, l));
    };
    m.apps.filter((a) => decidedCts(a).length).forEach((a) => appFoldersAll(a).forEach((f) => note(f, levelOf('app:' + a.id))));
    m.vms.filter((x) => !isLater('vm:' + x.name)).forEach((x) => x.folders.forEach((f) => note(f, levelOf('vm:' + x.name))));
    dirs.forEach((l, key) => {
      const [share, dir] = key.split('|');
      if (dget(`share|${share}|mode`) !== 'kopia') return;
      const k = `share|${share}|kopia_ignore`;
      const list = [...(dget(k, []) || [])];
      const rule = `/${dir}/`;
      const at = list.indexOf(rule);
      if (l < 2 && at < 0) list.push(rule);
      if (l >= 2 && at >= 0) list.splice(at, 1);
      dset(k, list);
      // only local: no longer among the folders that go to Kopia (engine 2.21)
      const kk = `share|${share}|kopia_known`;
      if (l < 2 && (dget(kk) || []).includes(rule)) dset(kk, dget(kk).filter((x) => x !== rule));
    });
    // what was left open, in a share Kopia gets for the first time: the engine's first record of it takes every folder no rule leaves
    // out (2.0.4: a VM nobody had decided about went off the premises with it). Once recorded, a new folder waits by itself
    openHere().forEach((f) => {
      const [k, kk] = [`share|${f.share}|kopia_ignore`, `share|${f.share}|kopia_known`];
      const rules = [`/${ruleName(f.dir)}/`, `/${f.dir}/`];
      if (!rules.some((r) => (dget(k, []) || []).includes(r))) dset(k, [...(dget(k, []) || []), rules[0]]);
      if ((dget(kk) || []).includes(rules[1])) dset(kk, dget(kk).filter((x) => x !== rules[1]));
    });
  }
  setupDeriveItems();
  // a new share left open - unless an app or VM taken in lies in it, or it is the backup place: then it is decided with that
  [...setup.later].filter((k) => k.startsWith('share:') && !setup.locks[k.slice(6)]).forEach((k) => laterKeep(`share|${k.slice(6)}|`));
  placeFollow();
}

/**
 * Apps and VMs at "local + Kopia" are Kopia sources of their own (engine 2.19): [app|vm "<name>"] kopia = yes
 * with the folders they keep (an app's folders in container shares, a VM's folder in domains); their package
 * comes along by itself. A folder several apps use goes to one of them: the one named like it, else the first.
 * Lower the level and the section goes (its own retention and rules are remembered for this page).
 */
function itemFolders() {
  const m = setup.model;
  const owner = new Map();
  m.apps.forEach((a) => {
    if (levelOf('app:' + a.id) < 2 || setup.viaShare.has('app:' + a.id)) return;     // in its share's source: none of its own
    appFoldersAll(a).forEach((f) => {
      const key = `${f.share}|${f.dir}`;
      const named = [a.name, ...a.members].some((n) => n.toLowerCase() === f.dir.toLowerCase());
      const now = owner.get(key);
      if (!now || (named && !now.named)) owner.set(key, { id: a.id, named });
    });
  });
  return owner;
}
const ITEM_KEYS = ['kopia', 'folder', 'kopia_retention', 'kopia_ignore'];
function setupDeriveItems() {
  const m = setup.model;
  const on = kopiaCopies();               // an app's or VM's own source goes to every Kopia target too (the engine's copies_any())
  const owner = itemFolders();
  const set = (kind, name, yes, folders) => {
    const pre = `${kind}|${name}|`;
    if (yes) {
      const kept = setup.itemKeep[pre] || {};
      dset(pre + 'kopia', 'yes');
      dset(pre + 'folder', folders);
      ['kopia_retention', 'kopia_ignore'].forEach((x) => { if (dget(pre + x) === undefined && kept[x] !== undefined) dset(pre + x, kept[x]); });
    } else {
      if (dget(pre + 'kopia') === 'yes') setup.itemKeep[pre] = { kopia_retention: dget(pre + 'kopia_retention'), kopia_ignore: dget(pre + 'kopia_ignore') };
      ITEM_KEYS.forEach((x) => dset(pre + x, undefined));
      // engine 2.45: an app whose folder is a dataset of its own keeps its folder in its section (the caller decides)
      if (kind === 'app' && folders.length) dset(pre + 'folder', folders);
    }
  };
  const names = new Set();
  m.apps.forEach((a) => {
    if (!decidedCts(a).length) { laterKeep(`app|${a.name}|`); return; }
    const yes = on && levelOf('app:' + a.id) === 2 && !setup.viaShare.has('app:' + a.id) && !names.has(a.name);
    names.add(a.name);
    const mine = appFoldersAll(a).filter((f) => (owner.get(`${f.share}|${f.dir}`) || {}).id === a.id).map((f) => `${f.share}/${f.dir}`);
    // a partner level: its own folders (ownFoldersOf()), the first being the unit's dataset. Its folder a dataset of its
    // own in a share going to a partner: kept at any level, so the engine knows the dataset as the app's from its section
    // too (engine 2.74 also knows it from Docker's binds; the share goes either way — the truth review T04)
    const ap = appPartner(a, setup.plan);
    const own = (a.ownFolders || []).map((f) => `${f.share}/${f.dir}`);
    const ownDs = ap.own ? (own.length ? own : [`${ap.f.share}/${ap.f.dir}`]) : [];
    const keep = (dget(`app|${a.name}|partner`, []) || []).length > 0
      || (ap.own && dget(`share|${ap.f.share}|mode`, 'off') !== 'off' && (dget(`share|${ap.f.share}|partner`, []) || []).length > 0);
    set('app', a.name, yes, yes ? mine : keep ? (own.length ? own : ownDs) : []);
  });
  m.vms.filter((x) => !isLater('vm:' + x.name)).forEach((x) => {
    const yes = on && levelOf('vm:' + x.name) === 2 && !setup.viaShare.has('vm:' + x.name);
    set('vm', x.name, yes, yes ? x.folders.map((f) => `${f.share}/${f.dir}`) : []);
  });
}

/**
 * An app and the partners (engine 2.45): its folder (the first) a dataset of its own → a unit of its own
 * (`app|<name>|partner`); a folder inside its share's dataset travels with the share when the share goes to a partner
 * (`withShare`, said as a chip, no choice). A dataset is never part of its share's transfer (zfs send per dataset), so
 * an app with its own dataset keeps its own level also when the share goes.
 */
function appPartner(a, plan) {
  const f = (a.ownFolders || a.folders || [])[0] || null;
  const own = !!(f && ownDataset(plan, f.share, f.dir));
  const withShare = f && !own ? shareGoesTo(f.share, plan) : [];
  return { f, own, withShare, key: `app|${a.name}|partner` };
}

/** The partners a share's dataset goes to as the draft says: backed up, able to go (partner_ok), in its partner list */
function shareGoesTo(share, plan) {
  const sh = ((plan && plan.shares) || []).find((x) => x.name === share);
  if (!sh || !sh.partner_ok || dget(`share|${share}|mode`, 'off') === 'off') return [];
  const ids = dget(`share|${share}|partner`, []) || [];
  return setupPartners().filter((p) => ids.includes(p.id));
}

/**
 * A share's child datasets that stay here while the share goes to a partner (engine 2.74, the plan's `partner_left`:
 * no VM's, no app's — by its folder or Docker's binds —, not excluded): zfs send without -R leaves them out. Up to
 * engine 2.73 one such child kept the whole share at home (`children`); since 2.74 the share goes without it.
 */
/**
 * 2.0.2: what stays here of a unit when it goes to these partners, as the draft says - the plan's child datasets of its share
 * (shares[].children), the topmost of each, but the ones that go themselves as a VM's or an app's own unit, are left out of the
 * backup, or were put aside. [{dataset, folder (in the share)}]. A plan that lists no children: the engine's partner_left.
 */
function unitLeft(unit, ids, plan) {
  if (!plan || !ids.length) return [];
  const m = setup.model || { apps: [], vms: [] };
  const all = (key) => { const l = dget(key, []) || []; return ids.every((id) => l.includes(id)); };
  const kind = unit.split(':')[0];
  const name = unit.slice(kind.length + 1);
  const vm = kind === 'vm' ? m.vms.find((x) => x.name === name) : null;
  const app = kind === 'app' ? m.apps.find((a) => a.name === name) : null;
  const af = app ? appPartner(app, plan).f : null;
  const share = kind === 'place' ? dget('general|dumps_share', '') : kind === 'share' ? name : af ? af.share : vm ? vm.shares[0] : '';
  const sh = (plan.shares || []).find((x) => x.name === share);
  if (!sh) return [];
  if (!Array.isArray(sh.children)) return kind === 'share' || kind === 'place' ? shareLeftOut(sh) : [];
  const told = new Map(shareLeftOut(sh).map((c) => [c.dataset, c.folder]));
  const excl = dget(`share|${share}|exclude_dataset`, []) || [];
  const folder = (ds) => { const p = ds.split('/').slice(1); return told.get(ds) || (p[0] === share && p.length > 1 ? p.slice(1).join('/') : ds); };
  const kids = sh.children.filter((ds) => typeof ds === 'string' && !/(^|\/)[._]UnraidSecretaryOffice-trash/.test(ds) && !/\.(aside|putback|restored)-\d{8}-\d{6}(\/|$)/.test(ds)
    && !excl.some((e) => ds === e || ds.startsWith(e + '/'))).map((ds) => ({ dataset: ds, folder: folder(ds) }));
  const top = vm ? (vm.v.own || []).map(String) : af ? kids.filter((k) => k.folder === af.dir).map((k) => k.dataset) : null;
  const mine = top ? kids.filter((k) => top.some((t) => k.dataset.startsWith(t + '/'))) : kids;
  return mine.filter((k) => {
    if (mine.some((x) => k.dataset.startsWith(x.dataset + '/'))) return false;             // inside another one: goes or stays with it
    if (top) return true;
    const v = m.vms.find((x) => ((x.v || {}).own || []).includes(k.dataset));
    if (v) return levelOf('vm:' + v.name) > 0 && !all(`vm|${v.name}|partner`);
    const a = m.apps.find((x) => { const p = appPartner(x, plan); return p.own && p.f.share === share && p.f.dir === k.folder; });
    return !(a && all(`app|${a.name}|partner`));
  });
}
/** … as a label on the unit's row in the setup, null: it goes to no partner, or whole. Kopia's own folder, here on purpose, is none to warn of (2.1.2) */
function leftChip(unit) {
  const stays = ((state && state.kopia_keys) || {}).stays || [];
  const share = unit === 'place' ? dget('general|dumps_share', '') : unit.replace(/^share:/, '');
  const left = unitLeft(unit, setupPartners().filter((p) => partnerUnits(setup.draft, p.id).includes(unit)).map((p) => p.id), setup.plan).filter((k) => !stays.includes(`${share}/${k.folder}`));
  return left.length ? chip(T('setup.partner_left', { list: namesSome(left.map((c) => c.folder || c.dataset)) }), 'warn', T('setup.partner_left_hint')) : null;
}
const shareLeftOut = (sh) => (sh && Array.isArray(sh.partner_left) ? sh.partner_left : []).filter((c) => c && (c.folder || c.dataset));

/** The partners the backup place goes to (its packages: templates, dumps, VM configurations) as the draft says */
function placeGoesTo(plan) {
  const ds = dget('general|dumps_share', '');
  const row = ((plan && plan.shares) || []).find((x) => x.name === ds);
  if (!row || !row.partner_ok || dget(`share|${ds}|mode`, 'off') === 'off') return [];
  const ids = partnerListOf('general|partner_place');
  return setupPartners().filter((p) => ids.includes(p.id));
}

/**
 * A VM and the partners, as appPartner() for an app (2026-10-23, the owner: a VM in domains at «local + partner» read as
 * «only local»): disks in a dataset of its own → a unit of its own (`vm|<name>|partner`); disks in its share's dataset
 * (one share, not split) travel with the share when the share goes to a partner (`withShare`) - its package inside its
 * folder (engine 2.44: XML, NVRAM, TPM state) along with them, so the partner's Mr. Restori can start it from there
 */
function vmPartner(x, plan) {
  const v = x.v || {};
  const share = x.shares.length === 1 ? x.shares[0] : '';
  const withShare = !v.partner_ok && v.partner_why !== 'split' && share ? shareGoesTo(share, plan) : [];
  return { share, withShare, key: `vm|${x.name}|partner` };
}

/** The partners a VM or app (its unit key) reaches inside its share, as the levels say it: [] for one at «not» */
function unitVia(key) {
  const m = setup.model;
  if (!m || !setupPartners().length || levelOf(key) === 0) return [];
  if (key.startsWith('vm:')) {
    const x = m.vms.find((y) => 'vm:' + y.name === key);
    return x ? vmPartner(x, setup.plan).withShare : [];
  }
  const a = m.apps.find((y) => 'app:' + y.id === key);
  return a ? appPartner(a, setup.plan).withShare : [];
}

/**
 * An app's further share (a «… mitsichern» row) backed up at least as far as the app — the rule of the Team Lead's hint
 * app_share_* (backupAppShareGaps() in agent/desks/backup.php) on the draft: not «off» (unless it goes to a partner), at
 * Kopia when the app is, at every partner the app goes to (its own and, for a folder that is no dataset of its own, its
 * share's). testBackupAppShare holds both to the same answers. (2026-10-17, the owner: the boxes started unticked on
 * every visit although the share was backed up like the app)
 */
function depCovered(a, share, plan) {
  const l = levelOf('app:' + a.id);
  if (l === 0) return true;
  const mode = dget(`share|${share}|mode`, 'off');
  const has = dget(`share|${share}|partner`, []) || [];
  if (mode === 'off' && !has.length) return false;
  if (l === 2 && mode !== 'kopia') return false;
  return depPartners(a, plan).every((p) => has.includes(p));
}
/** The partners an app goes to: its own and, for a folder that is no dataset of its own, its share's */
function depPartners(a, plan) {
  const partners = [...(dget(`app|${a.name}|partner`, []) || [])];
  (a.folders || []).forEach((f) => { if (!ownDataset(plan, f.share, f.dir)) partners.push(...(dget(`share|${f.share}|partner`, []) || [])); });
  return [...new Set(partners)];
}
/**
 * Would a tick raise the share at all (2026-10-24, StedyUnraid: «drop mitsichern» under dropnook going to its partner
 * through appdata — drop lies on two pools, so it can't go to a partner, and it had a local snapshot already: the tick
 * changed nothing, no bar, no word, «the page is broken»)? Its local part (off → the app's level, offsite → Kopia), or a
 * partner of the app's it can take (`sh.partner_ok`). No: the row says why instead of offering a box (depCannot()).
 */
function depGain(a, share, sh, plan) {
  const l = levelOf('app:' + a.id);
  const mode = dget(`share|${share}|mode`, 'off');
  if ((l >= 1 && mode === 'off') || (l === 2 && mode !== 'kopia')) return true;
  const has = dget(`share|${share}|partner`, []) || [];
  return !!(sh && sh.partner_ok) && depPartners(a, plan).some((p) => !has.includes(p));
}
/** The box as shown: ticked by the user, or the share already as far as the app and not unticked here */
const depTicked = (a, share, plan) => {
  const key = `${a.id}|${share}`;
  if (appConfigShare(plan, share) && appOwnCfg(a).length) return true;     // its folder in its own source
  return setup.deps.has(key) || (!setup.depsOff.has(key) && depCovered(a, share, plan));
};

/**
 * An app raised to a higher level: the «… mitsichern» box of the share Unraid names for app configs (the plan's app_share
 * ["docker"], appdata) shown ticked without a click (depTicked(): it already went as far as the app) stays ticked, so the
 * app's config folder follows the app (2026-12-09, the restore tester: «local + offsite» at an app whose folder lies in
 * appdata took the box away, and the app's folder went offsite nowhere — only its package). Raised to offsite, the folder
 * goes into the app's own source (a folder line, appCfgFolders()) and the share stays where it is (2026-12-12, round 3's
 * open point: the whole of appdata followed one app offsite, and on a new server it continued the old appdata source, so
 * the apps not back yet lost their old copies). Every other share's box (media, photos …) goes as before: unticked at the
 * higher level, the share stays where it is — never offsite unasked (the second review, N1).
 */
const appConfigShare = (plan, share) => ((plan && plan.shares) || []).some((x) => x.name === share && Array.isArray(x.app_share) && x.app_share.includes('docker'));
/** The app's folders in the share for app configs (its binds' top folders there), each once: what a folder line can take */
function appCfgFolders(a) {
  const out = [];
  (a.deps || []).filter((d) => appConfigShare(setup.plan, d.share)).forEach((d) => d.paths.forEach((p) => {
    const dir = String(p).split('/')[0];
    if (dir && !out.some((f) => f.share === d.share && f.dir === dir)) out.push({ share: d.share, dir });
  }));
  return out;
}
/** Its config folders while they go into its own source (offsite, clicked or saved so) */
const appOwnCfg = (a) => (setup.ownCfg.has(a.id) && levelOf('app:' + a.id) === 2 && !setup.viaShare.has('app:' + a.id) ? appCfgFolders(a) : []);
/** Its folders for its own source: those in a container share (homes) and its config folders taken in */
const appFoldersAll = (a) => [...a.folders.filter((f) => !openOnly(a, f)), ...appOwnCfg(a).filter((f) => !a.folders.some((x) => x.share === f.share && x.dir === f.dir))];
/** The box of the share for app configs at «offsite» takes the folder in, never the whole share — unless that is offsite already */
const cfgTakesFolder = (a, share, lv) => lv === 2 && appConfigShare(setup.plan, share) && dget(`share|${share}|mode`, 'off') !== 'kopia' && appCfgFolders(a).length > 0;
function depsHold(key, lv) {
  const a = key.startsWith('app:') && setup.model ? setup.model.apps.find((x) => 'app:' + x.id === key) : null;
  if (!a) return;
  a.deps.forEach((d) => {
    const k = `${a.id}|${d.share}`;
    if (!appConfigShare(setup.plan, d.share) || setup.deps.has(k) || !depTicked(a, d.share, setup.plan)) return;
    if (cfgTakesFolder(a, d.share, lv)) setup.ownCfg.add(a.id);
    else setup.deps.add(k);
  });
}

/**
 * A «… mitsichern» box clicked. Ticked: a share already as far as the app only says so (`same`, nothing changes, so no
 * bar); one that goes less far follows the app from now (raised, the bar counts it; 1.60.1: to the app's partners too
 * when it can). Unticked: the share stays where it is (`kept`, never lowered) - step 3 is where it changes.
 */
function depClick(a, share, v, sh, plan, row) {
  const key = `${a.id}|${share}`;
  setup.depNote.delete(key);
  if (v) {
    setup.depsOff.delete(key);
    if (depCovered(a, share, plan)) setup.depNote.set(key, 'same');
    else if (cfgTakesFolder(a, share, levelOf('app:' + a.id))) setup.ownCfg.add(a.id);    // its folder, not the whole share
    else {
      setup.deps.add(key);
      // 1.60.1 (a user, dropnook): ticked under an app that goes to partners, the share goes there too (when it can) —
      // its own partners and those it reaches through its share (2026-10-24: only its own were taken, so a tick under an
      // app «local + partner through appdata» sent nothing)
      const ap = depPartners(a, plan);
      if (ap.length && sh && sh.partner_ok) dset(`share|${share}|partner`, [...new Set([...(dget(`share|${share}|partner`, []) || []), ...ap])]);
    }
  } else {
    setup.deps.delete(key);
    if (appConfigShare(plan, share)) setup.ownCfg.delete(a.id);
    setup.depsOff.add(key);
    setup.depNote.set(key, 'kept');
  }
  setupDerive();
  Office.keepInPlace(row, () => renderSetup());
}

/** The «… mitsichern» row that can't raise its share (depGain()): what holds it back, what it has already, the why folded */
function depCannot(share, sh, modeText, key) {
  const why = (sh && sh.partner_why) || 'no_dataset';
  const box = el('div', 'bk-dep-cannot');
  box.appendChild(el('p', 'role', T('setup.app_dep_cannot', { share, why: T('partner.why_short.' + why), mode: modeText })));
  if (['not_dataset', 'split'].includes(why)) box.appendChild(whyFold('dep:' + key, T('dsw.share_' + why), null));
  return box;
}

/**
 * An app going to a partner whose further shares (its binds outside its own folder - the «… mitsichern» rows) don't
 * go there (a user, dropnook to Tower without its share drop: at the partner its data would be missing) → [{share,
 * partners [{id, name}], ok (the share can go: a dataset of its own), why}]
 */
function appDepGaps(a, plan) {
  const mine = dget(`app|${a.name}|partner`, []) || [];
  if (!mine.length || levelOf('app:' + a.id) === 0) return [];
  return (a.deps || []).map((d) => {
    const sh = (plan.shares || []).find((x) => x.name === d.share) || {};
    const has = dget(`share|${d.share}|partner`, []) || [];
    const partners = setupPartners().filter((p) => mine.includes(p.id) && !has.includes(p.id));
    return { share: d.share, partners, ok: !!sh.partner_ok, why: sh.partner_why || 'no_dataset' };
  }).filter((g) => g.partners.length);
}

/**
 * «Why?» at a unit that can't take a partner level (1.60.1, a user): snapshots and zfs send work per dataset, so only a
 * dataset of its own travels alone — said in plain words (dsw.<kind>), folded, kept open as the user left it. For an app's
 * or a VM's folder on a ZFS pool «Make it a dataset of its own…» (dsw.make): a job of Mr. Restori's (setupMakeDataset()).
 * `target` {kind, name, share, dir} or null (explain only: a share on several pools, a share in a pool's folder)
 */
function whyFold(key, text, target) {
  const det = keepFold(el('details', 'bk-why'), 'why:' + key, false);
  det.addEventListener('click', (e) => e.stopPropagation());     // inside a share's row, which unfolds on a click itself
  det.appendChild(el('summary', '', T('dsw.why')));
  det.appendChild(el('p', 'role', text));
  if (target) {
    const b = el('button', 'btn small', T('dsw.make'));
    b.type = 'button';
    b.disabled = !Office.agent.running || live();
    b.onclick = () => setupMakeDataset(target);
    det.appendChild(b);
  }
  return det;
}
/**
 * The way back (2026-10-29), beside «Make it a dataset of its own…»: an app's folder that is a dataset of its own says so,
 * folded like «Why?», with «Back into a plain folder…» (setupMakeFolder(): one of Mr. Restori's jobs too)
 */
function ownFold(key, text, target) {
  const det = keepFold(el('details', 'bk-why'), 'own:' + key, false);
  det.addEventListener('click', (e) => e.stopPropagation());     // inside a row, which unfolds on a click itself
  det.appendChild(el('summary', '', T('dfw.why')));
  det.appendChild(el('p', 'role', text));
  const b = el('button', 'btn small', T('dfw.make'));
  b.type = 'button';
  b.disabled = !Office.agent.running || live();
  b.onclick = () => setupMakeFolder(target);
  det.appendChild(b);
  return det;
}
/** A unit's folder in a share from a path (/mnt/<user|pool>/<share>/<dir>/…) */
function folderOf(path) {
  const m = /^\/mnt\/[^/]+\/([^/]+)\/([^/]+)\//.exec(String(path || ''));
  return m ? { share: m[1], dir: m[2] } : null;
}
/** Is the folder a dataset of its own already (the plan's share children: datasets inside the share)? */
const ownDataset = (plan, share, dir) => (((plan.shares || []).find((x) => x.name === share) || {}).children || [])
  .some((c) => String(c).split('/').pop() === dir);

/**
 * The job going on (a user: «no progress while it ran»): a dialog with the wave left of the step (stopping · moving aside ·
 * creating · copying n % · comparing · starting · storeroom), Mr. Restori's job file read every two seconds (api part
 * restore/job); at the end the result (done / rolled back / failed) and what to do next - and the setup planned anew so
 * the unit shows its partner levels (as «Look at the server again» does)
 */
function datasetProgress(target, id, stack, w = 'dsw') {      // w: the words - dsw (a dataset of its own), dfw (back into a plain folder)
  const box = el('div', 'bk-dsp');
  const line = el('p', 'running');
  const bar = el('div', 'bar thin');
  const fill = el('i', 'data');
  bar.appendChild(fill);
  bar.hidden = true;
  const after = el('p', 'role');
  box.append(line, bar, after);
  line.append(el('span', 'spin'), ' ', T('dsw.queued'));
  Office.dialog({ title: T(w + '.title', { name: target.dir }), body: box, buttons: [{ text: Office.t('common.close') }] });
  let fails = 0;
  const look = async () => {
    const j = await Office.api.get({ a: 'part', desk: 'restore', part: 'job' });
    fails = j.ok ? 0 : fails + 1;
    const job = j.ok && j.part && j.part.id === id ? j.part : null;
    if (!job || ['queued', 'running'].includes(job.result)) {
      const st = job ? (job.steps || []).find((x) => x.state === 'running') : null;
      const pct = st && st.progress && st.progress.percent !== null && st.progress.percent !== undefined ? Math.min(100, Number(st.progress.percent)) : null;
      line.textContent = '';
      line.append(el('span', 'spin'), ' ', st ? T('dsw.step.' + st.do) : T('dsw.queued'), pct !== null ? ` · ${pct} %` : '');
      bar.hidden = pct === null;
      fill.style.width = (pct || 0) + '%';
      setTimeout(look, Office.pollDelay(2000, fails));
      return;
    }
    line.classList.remove('running');
    bar.hidden = true;
    const ok = job.result === 'ok' || job.result === 'warnings';
    line.textContent = T(ok ? w + '.done' : ['md_rolled_back', 'mf_rolled_back'].includes(job.reason) ? w + '.rolled_back' : w + '.failed', { path: `${target.share}/${target.dir}` });
    after.textContent = stack ? T('dsw.done_stack', { stack }) : '';
    if (ok) Office.toast(T(w + '.done', { path: `${target.share}/${target.dir}` }));
    await setupPlan(false);           // the unit a dataset of its own now: its partner levels show
  };
  look();
}

/** 2.1.2: do Kopia's own keys lie in the folder a dialog is about, as the last look says? */
function keysIn(target) {
  return (((state && state.kopia_keys) || {}).folders || []).some((f) => `${f.path}/`.startsWith(`${target.share}/${target.dir}/`));
}

/**
 * «Make it a dataset of its own…»: the dialog says plainly that this step is delicate, when the last backup ran (none
 * fresh — «Make it» stays grey until the user says he knows, or «Back up first»), what stops and for about how long;
 * then Mr. Restori's job (backup.dataset_make) — its journal and run card on his page
 */
async function setupMakeDataset(target) {
  const j = await Office.api.post(`${ID}.dataset_look`, target);
  if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return; }
  const box = el('div');
  box.appendChild(el('p', 'callout warn', T('dsw.delicate', { path: (j.target && j.target.path) || `${target.share}/${target.dir}` })));
  // a Compose stack still running is no refusal: the dialog says to stop it in its own tool and looks again on asking
  const stackRunning = (j.blockers || []).find((b) => b.key === 'md_stack_running');
  const blockers = (j.blockers || []).filter((b) => b.key !== 'md_stack_running');
  if (blockers.length) {
    blockers.forEach((b) => box.appendChild(el('p', 'callout', T('dsw.no.' + b.key, b.params || {}))));
    Office.dialog({ title: T('dsw.title', { name: target.dir }), body: box, buttons: [{ text: Office.t('common.close') }] });
    return;
  }
  const last = j.last;
  const fresh = !!(last && last.fresh);
  // whether *this* app or VM is in that backup (agent: its package in the run's list; null = the run doesn't say)
  box.appendChild(el('p', '', !last || !last.time ? T('dsw.last_none')
    : last.unit === false ? T('dsw.last_without', { when: fmt.relative(last.time), name: target.name })
      : T(fresh ? (last.unit ? 'dsw.last_fresh_in' : 'dsw.last_fresh') : last.result === 'failed' ? 'dsw.last_failed' : 'dsw.last_old',
        { when: fmt.relative(last.time), name: target.name })));
  const st = j.stops || {};
  const what = [...(st.containers || []), ...(st.vm ? [st.vm] : [])];
  if (st.stack) {
    // a stack: its containers' order (depends_on, the database first) is its own tool's - the user stops and starts it
    box.appendChild(el('p', '', T('dsw.stack', { stack: st.stack })));
    // every container of the stack, the running ones marked (a user: the dialog named only «drop», not «drop-share»)
    const runs = new Set(String((stackRunning && stackRunning.params && stackRunning.params.names) || '').split(', ').filter(Boolean));
    const all = [...new Set([...(target.members || []), ...runs])];
    if (all.length) box.appendChild(el('p', '', T('dsw.stack_members', { list: all.map((n) => (runs.has(n) ? T('dsw.runs', { name: n }) : n)).join(', ') })));
    if (stackRunning) box.appendChild(el('p', 'callout warn', T('dsw.stack_running', { stack: st.stack, names: (stackRunning.params || {}).names || '' })));
  } else {
    box.appendChild(el('p', '', what.length ? T('dsw.stops', { list: what.join(', '), n: what.length }) : T('dsw.stops_none')));
  }
  if (j.downtime) box.appendChild(el('p', '', T('dsw.downtime', { duration: fmt.duration(j.downtime), size: fmt.size(j.bytes || 0) })));
  box.appendChild(el('p', '', T('dsw.no_swap', { share: target.share })));
  box.appendChild(el('p', 'role', T('dsw.how', { dataset: j.target.dataset })));
  // 2.0.4: Ms. Dustdevil not hired - nobody's page shows her storeroom then: where it is
  const dustdevil = !!(Office.desks.get('cleanup') || {}).hired;
  if (!dustdevil) box.appendChild(el('p', 'role', T('dsw.how_alone', { path: `/mnt/user/${target.share}/.UnraidSecretaryOffice-trash` })));
  // 2.1.2: Kopia's own keys in it: the old copy goes on travelling with its share until it is gone
  const gets = keysIn(target) ? shareGoesTo(target.share, setup.plan).map((p) => p.name) : [];
  if (gets.length) box.appendChild(el('p', 'callout warn', T(dustdevil ? 'dsw.keys' : 'dsw.keys_alone', { share: target.share, names: gets.join(', ') })));
  let ok = fresh && !stackRunning;
  const tick = el('label', 'check');
  const cb = el('input');
  cb.type = 'checkbox';
  if (!fresh) {
    tick.append(cb, ' ', T('dsw.no_fresh_ok'));
    box.appendChild(tick);
  }
  const d = Office.dialog({
    title: T('dsw.title', { name: target.dir }),
    body: box,
    wide: true,
    buttons: [
      { text: Office.t('common.cancel') },
      ...(fresh ? [] : [{ text: T('dsw.backup_first'), kind: 'plain', act: async () => { await startRun('backup'); } }]),
      ...(stackRunning ? [{ text: T('dsw.look_again'), kind: 'plain', act: () => { setTimeout(() => setupMakeDataset(target), 0); } }] : []),
      { text: T('dsw.go'), kind: '', act: async () => {
        const { members, ...req } = target;
        const r = await Office.api.post(`${ID}.dataset_make`, { ...req, no_fresh_ok: !fresh && cb.checked });
        if (!r.ok) { Office.toast(Office.errorText(r.error, ID), true); return false; }
        setTimeout(() => datasetProgress(target, r.id, st.stack || null), 0);
        return true;
      } },
    ],
  });
  // without a fresh backup «Make it» stays grey until the user says he knows
  const go = d && d.buttons ? d.buttons[d.buttons.length - 1] : null;
  if (go) go.disabled = !ok;
  cb.onchange = () => { ok = cb.checked && !stackRunning; if (go) go.disabled = !ok; };
}

/**
 * «Back into a plain folder…» (2026-10-29): the dialog says plainly that this step is delicate, what changes in the plan
 * (its own snapshots go with the dataset into the storeroom, its files travel in its share's from then on; a partner gets
 * it only inside the share; Kopia goes on), when the last backup ran (none fresh — «Make it» grey until the user says he
 * knows), what stops and for about how long; refusals named (datasets below it: which). Then Mr. Restori's job
 * (backup.folder_make) — its journal and run card on his page, followed here like the way there (datasetProgress())
 */
async function setupMakeFolder(target) {
  const { members, key, ...req } = target;
  const j = await Office.api.post(`${ID}.folder_look`, req);
  if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return; }
  const path = (j.target && j.target.path) || `${target.share}/${target.dir}`;
  const box = el('div');
  box.appendChild(el('p', 'callout warn', T('dfw.delicate', { path })));
  const stackRunning = (j.blockers || []).find((b) => b.key === 'md_stack_running');
  const blockers = (j.blockers || []).filter((b) => b.key !== 'md_stack_running');
  if (blockers.length) {
    blockers.forEach((b) => {
      const p = { ...(b.params || {}) };
      if (b.key === 'mf_room') { p.need = fmt.size(Number(p.need) || 0); p.free = fmt.size(Number(p.free) || 0); }
      box.appendChild(el('p', 'callout', T('dfw.no.' + b.key, p)));
    });
    Office.dialog({ title: T('dfw.title', { name: target.dir }), body: box, buttons: [{ text: Office.t('common.close') }] });
    return;
  }
  // what changes in the plan: its own snapshots end (into the storeroom with it), its share's carry it; partner; Kopia
  const sn = j.snapshots || { n: 0 };
  box.appendChild(el('p', '', sn.n ? T('dfw.snaps', { n: sn.n, share: target.share }) : T('dfw.snaps_none', { share: target.share })));
  if (dget(`share|${target.share}|mode`, 'off') === 'off') box.appendChild(el('p', 'callout warn', T('dfw.share_off', { share: target.share })));
  const pk = key ? unitPartnerKey(key) : null;
  const partners = pk ? setupPartners().filter((p) => partnerListOf(pk).includes(p.id)) : [];
  if (partners.length) box.appendChild(el('p', '', T('dfw.partner', { partners: partners.map((p) => p.name).join(', '), share: target.share })));
  if (key && levelOf(key) === 2) box.appendChild(el('p', '', T('dfw.kopia')));
  // 2.1.2: Kopia's own keys in it: as a plain folder they travel again
  const keyed = keysIn(target);
  const gets = keyed ? shareGoesTo(target.share, setup.plan).map((p) => p.name) : [];
  if (keyed) box.appendChild(el('p', gets.length ? 'callout warn' : '', gets.length ? T('dfw.keys', { share: target.share, names: gets.join(', ') }) : T('dfw.keys_later', { share: target.share })));
  const last = j.last;
  const fresh = !!(last && last.fresh);
  box.appendChild(el('p', '', !last || !last.time ? T('dsw.last_none')
    : last.unit === false ? T('dsw.last_without', { when: fmt.relative(last.time), name: target.name })
      : T(fresh ? (last.unit ? 'dsw.last_fresh_in' : 'dsw.last_fresh') : last.result === 'failed' ? 'dsw.last_failed' : 'dsw.last_old',
        { when: fmt.relative(last.time), name: target.name })));
  const st = j.stops || {};
  if (st.stack) {
    box.appendChild(el('p', '', T('dsw.stack', { stack: st.stack })));
    const runs = new Set(String((stackRunning && stackRunning.params && stackRunning.params.names) || '').split(', ').filter(Boolean));
    const all = [...new Set([...(members || []), ...runs])];
    if (all.length) box.appendChild(el('p', '', T('dsw.stack_members', { list: all.map((n) => (runs.has(n) ? T('dsw.runs', { name: n }) : n)).join(', ') })));
    if (stackRunning) box.appendChild(el('p', 'callout warn', T('dsw.stack_running', { stack: st.stack, names: (stackRunning.params || {}).names || '' })));
  } else {
    const what = st.containers || [];
    box.appendChild(el('p', '', what.length ? T('dsw.stops', { list: what.join(', '), n: what.length }) : T('dsw.stops_none')));
  }
  if (j.downtime) box.appendChild(el('p', '', T('dsw.downtime', { duration: fmt.duration(j.downtime), size: fmt.size(j.bytes || 0) })));
  box.appendChild(el('p', 'role', T('dfw.how', { dataset: (j.target && j.target.dataset) || '' })));
  let ok = fresh && !stackRunning;
  const tick = el('label', 'check');
  const cb = el('input');
  cb.type = 'checkbox';
  if (!fresh) {
    tick.append(cb, ' ', T('dsw.no_fresh_ok'));
    box.appendChild(tick);
  }
  const d = Office.dialog({
    title: T('dfw.title', { name: target.dir }),
    body: box,
    wide: true,
    buttons: [
      { text: Office.t('common.cancel') },
      ...(fresh ? [] : [{ text: T('dsw.backup_first'), kind: 'plain', act: async () => { await startRun('backup'); } }]),
      ...(stackRunning ? [{ text: T('dsw.look_again'), kind: 'plain', act: () => { setTimeout(() => setupMakeFolder(target), 0); } }] : []),
      { text: T('dfw.go'), kind: '', act: async () => {
        const r = await Office.api.post(`${ID}.folder_make`, { ...req, no_fresh_ok: !fresh && cb.checked });
        if (!r.ok) { Office.toast(Office.errorText(r.error, ID), true); return false; }
        setTimeout(() => datasetProgress(target, r.id, st.stack || null, 'dfw'), 0);
        return true;
      } },
    ],
  });
  const go = d && d.buttons ? d.buttons[d.buttons.length - 1] : null;
  if (go) go.disabled = !ok;
  cb.onchange = () => { ok = cb.checked && !stackRunning; if (go) go.disabled = !ok; };
}

/**
 * The level switch: off | local | local + partner | local + offsite | local + partner + offsite (2.42: the two partner
 * fields only with a pair — `partner` {key, ok, why} names the unit's partner list in the draft; grey with the engine's
 * reason when the unit isn't a ZFS dataset of its own). The kopia level (0, 1, 2) stays in setup.levels; the partner
 * part is the draft's list (every partner, or the chips' choice with two and more). Five fields wrap at 390 px (desk.css).
 */
const LEVEL_FIELDS = [{ id: 0, lv: 0, partner: false, key: '0' }, { id: 1, lv: 1, partner: false, key: '1' }, { id: 'p', lv: 1, partner: true, key: 'partner' },
  { id: 2, lv: 2, partner: false, key: '2' }, { id: 'pk', lv: 2, partner: true, key: 'partner_kopia' }];
/**
 * A unit's level in the words of its level picker (LEVEL_FIELDS), the partner part included: «local + partner +
 * offsite» when its partner list (`pKey`) names a partner of the plan — never «local + offsite» for what also goes to
 * a partner (a user, 2026-10-16: «Apply the settings?» said «App Jellyfin: local + offsite» for local + partner + offsite) -
 * or when it travels inside its share to one (unitVia())
 */
function levelWord(key, pKey) {
  const l = levelOf(key);
  if (l > 0 && ((pKey && partnerListOf(pKey).length) || unitVia(key).length)) return T(l === 1 ? 'setup.level.partner' : 'setup.level.partner_kopia');
  return T('setup.level.' + l);
}
/** The partner list key of a unit key (app:<id> → app|<name>|partner, vm:<name> → vm|<name>|partner) */
function unitPartnerKey(key) {
  if (key.startsWith('vm:')) return `vm|${key.slice(3)}|partner`;
  const a = key.startsWith('app:') && setup.model ? setup.model.apps.find((x) => 'app:' + x.id === key) : null;
  return a ? `app|${a.name}|partner` : null;
}
/** The draft's partner list of a unit, only partners of the plan */
function partnerListOf(key) {
  const ids = setupPartners().map((p) => p.id);
  return (dget(key, []) || []).filter((id) => ids.includes(id));
}
/** The partner level on: the list every partner (the first time), the chips' choice after */
function partnerListSet(key, on) {
  if (!on) { dset(key, []); return; }
  if (!partnerListOf(key).length) dset(key, setupPartners().map((p) => p.id));
}
/**
 * What travels inside a share, in words (2026-10-23, the owner: «it is not only appdata but everything - XML, stack, TPM»):
 * a VM's or app's whole folder with its configuration (the engine's package inside it, 2.44) goes where its share goes -
 * to `partners` (names), offsite in the share's Kopia source (`offsite`), or both
 */
function viaText(key, share, partners, offsite) {
  // a database's folder: the engine writes no package in there - its data alone travel (2.0.1)
  const app = partners && key.startsWith('app:') && setup.model ? setup.model.apps.find((a) => 'app:' + a.id === key) : null;
  if (app && appDataOnly(app, setup.plan).length) {
    return [T('partner.via_app_data', { share, partners }), T('partner.via_decides'), offsite ? T('partner.via_own_source') : ''].filter(Boolean).join(' ');
  }
  const where = T(partners && offsite ? 'partner.where_both' : partners ? 'partner.where_partner' : 'partner.where_offsite', { partners });
  return [T('partner.via_' + (key.startsWith('vm:') ? 'vm' : 'app'), { share, where }), partners ? T('partner.via_decides') : '',
    offsite ? T('partner.via_own_source') : ''].filter(Boolean).join(' ');
}
/** The chip on a unit's row for the same: «goes to <partner> with <share>», «… offsite with <share>», or both */
function viaChip(key, share, partners, offsite) {
  return chip(T(partners && offsite ? 'partner.with_share_both' : partners ? 'partner.with_share' : 'partner.with_share_offsite', { share, partners }), 'ok',
    viaText(key, share, partners, offsite));
}

/**
 * A unit at «not» whose files still lie in a share that is backed up: what that is worth, plainly - its files as they
 * were at that moment, never held, no dumps, no package (so not as a level: «local» would promise all three)
 */
function offChip(kind, shares) {
  const share = shares.join(', ');
  // a VM's configuration is in the archive of /etc/libvirt every backup writes (S7) - unless that archive is switched off
  const hint = kind === 'vm' && dget('libvirt|mode', 'tar') === 'off' ? 'setup.off_in_share_hint_vm_nolibvirt' : 'setup.off_in_share_hint_' + kind;
  return chip(T('setup.off_in_share', { share }), '', T(hint, { share }));
}

/**
 * A unit's level as a segment, its effective protection lit (2026-10-23, the owner: «the same for local and offsite»).
 * `partner` {key, ok, why} for a unit that can go to a partner on its own; {via, share} for one that travels inside its
 * share's dataset to a partner: its partner fields are the truth then and lit - no choice of its own (the share's level
 * decides, a zfs send can't leave a folder out), the fields without the partner greyed with the reason. `kopiaShare`: the
 * share whose Kopia source holds it while it is at «local + Kopia» without a source of its own (setup.viaShare, 2026-10-22)
 * - lit as before, said «offsite via <share>»; the other fields stay a choice (a click leaves its folder out of the share's
 * source, or makes it a source of its own). «Not» is always the unit's: not held, no dumps, no package (its files stay in
 * the share's snapshot - said on its row, never as a lit level).
 */
function levelPick(key, onPick, partner, kopiaShare) {
  const max = kopiaCopies() ? 2 : 1;
  const now = levelOf(key);
  const via = partner && partner.via && partner.via.length ? partner : null;
  const kVia = now === 2 && !!kopiaShare && setup.viaShare.has(key);
  const withPartner = !!(partner && setupPartners().length);
  const pOn = withPartner && (via ? true : partnerListOf(partner.key).length > 0);
  const fields = LEVEL_FIELDS.filter((f) => f.lv <= max && (withPartner || !f.partner));
  // left open («Decide later»): none lit, a click on any of them decides it - a known app's own level stays, only its new container is open
  const nowId = ownerLater(key) ? '' : (fields.find((f) => f.lv === now && f.partner === (now > 0 && pOn)) || fields[0]).id;
  const g = el('div', 'bk-seg' + (fields.length > 3 ? ' bk-seg-five' : ''));
  g.setAttribute('role', 'radiogroup');
  const names = (via ? via.via : setupPartners()).map((p) => p.name).join(', ');
  fields.forEach((f) => {
    const b = el('button', f.id === nowId ? 'on' : '', T('setup.level.' + f.key));
    b.type = 'button';
    b.setAttribute('role', 'radio');
    b.setAttribute('aria-checked', String(f.id === nowId));
    // a VM's words are its own (S5: no «folder in appdata», no dumps; its package holds XML, UEFI variables, TPM state)
    const vmKey = key.startsWith('vm:') ? ({ partner: 'partner_vm', 0: 'vm_0', 1: 'vm_1' })[f.key] : null;
    b.title = T('setup.level_hint.' + (vmKey || f.key), { partners: names });
    if (via && f.lv > 0 && !f.partner) { b.disabled = true; b.title = T('partner.via_fixed', { share: via.share, partners: names }); }
    else if (via && f.partner) b.title = [viaText(key, via.share, names, f.id === nowId && kVia), f.lv === 2 && !(f.id === nowId && kVia) ? T('setup.level_hint.2') : ''].filter(Boolean).join(' ');
    else if (f.partner && !partner.ok) { b.disabled = true; b.title = T('partner.why.' + (partner.why || 'no_dataset')); }
    else if (f.id === nowId && kVia) b.title = viaText(key, kopiaShare, '', true);
    b.onclick = () => {
      if (f.id === nowId) {
        if (!isLater(key)) return;
        laterSet(key, false);                // the level as it is, its new container with it
        Office.keepInPlace(g, () => renderSetup());
        return;
      }
      if (isLater(key)) laterSet(key, false);
      if (now > 0 && f.lv > now) depsHold(key, f.lv);    // a «… mitsichern» box it showed ticked stays ticked at the higher level
      setup.levels[key] = f.lv;
      setup.viaShare.delete(key);            // a level picked here: «local + Kopia» is then a source of its own (engine 2.19)
      if (withPartner && !via) partnerListSet(partner.key, f.partner);
      if (onPick) onPick(f.lv);
      setupDerive();
      Office.keepInPlace(g, () => renderSetup());
    };
    g.appendChild(b);
  });
  if (now === 0 || (!via && !kVia)) return g;
  // where the lit part comes from, right under it: the partner, offsite, or both through the share
  const share = via ? via.share : kopiaShare;
  const wrap = el('div', 'bk-via-seg');
  wrap.append(g, el('small', 'bk-via', T(via && kVia && share === kopiaShare ? 'partner.via_share' : via ? 'partner.via_share_partner' : 'partner.via_share_offsite', { share })));
  return wrap;
}

/** Two and more partners: a chip per partner under the switch while a partner level is on (unticking the last one = «local») */
function partnerChoice(key, ok, why, off) {
  if (setupPartners().length < 2 || !partnerListOf(key).length) return null;
  return partnerChips(key, ok, why, off);
}

/** The backup place in «Basics» (2.42): local · local + partner — its offsite part is its share's mode in step 3 */
function placeLevelPick(plan) {
  const ds = dget('general|dumps_share', '');
  const row = plan.shares.find((x) => x.name === ds);
  if (!row || !setupPartners().length) return null;
  const key = PLACE_KEY;
  const on = partnerListOf(key).length > 0;
  const off = dget(`share|${ds}|mode`, 'off') === 'off';
  const wrap = el('div', 'bk-place-level');
  const g = el('div', 'bk-seg');
  g.setAttribute('role', 'radiogroup');
  [{ id: 'l', partner: false, key: '1' }, { id: 'p', partner: true, key: 'partner' }].forEach((f) => {
    const now = f.partner === on;
    const b = el('button', now ? 'on' : '', T('setup.level.' + f.key));
    b.type = 'button';
    b.setAttribute('role', 'radio');
    b.setAttribute('aria-checked', String(now));
    b.title = T(f.partner ? 'partner.place_hint' : 'setup.level_hint.1', { partners: setupPartners().map((p) => p.name).join(', ') });
    if (f.partner && !row.partner_ok) { b.disabled = true; b.title = T('partner.why.' + (row.partner_why || 'no_dataset')); }
    else if (f.partner && off) { b.disabled = true; b.title = T('partner.off_hint'); }
    b.onclick = () => {
      const ids = setupPartners().map((p) => p.id);
      if (now && (f.partner || !unitPartners().some((p) => !placeLocal().includes(p.id)))) return;      // «local» lit, nobody's word yet: a click says it
      placeSet(ids, f.partner);
      Office.keepInPlace(g, () => renderSetup());
    };
    g.appendChild(b);
  });
  wrap.append(el('span', 'role', T('partner.place')), g);
  const chips = partnerChoice(key, !!row.partner_ok, row.partner_why, off);
  if (chips) wrap.appendChild(chips);
  // 2.0.1: what goes along - or that it stays while units go, or can't go
  const to = placeGoesTo(plan);
  if (to.length) wrap.appendChild(el('p', 'role bk-place-say', placeTakesText(to.map((p) => p.name).join(', '))));
  placeHomeNodes('bk-place-say', () => Office.keepInPlace(g, () => renderSetup())).forEach((p) => wrap.appendChild(p));
  return wrap;
}

/** Step 1: which VMs are wanted back, and how each one is held for the snapshot */
function setupVms(plan) {
  const s = Office.place('setup.vms', setupSection(T('setup.vms'), T('setup.vms_sub')));
  if (!plan.vm_service) { s.appendChild(el('p', 'empty', T('setup.vm_service_off'))); return s; }
  const vms = setup.model.vms;
  if (!vms.length) { s.appendChild(el('p', 'empty', T('setup.vm_none'))); return s; }
  const cannot = placeCannotLine('vm');
  if (cannot) s.appendChild(cannot);
  const list = el('div', 'box');
  vms.forEach((x) => {
    const v = x.v;
    if (!fitRow([v.name, ...x.folders.map((f) => f.dir)], x.isNew)) return;
    const k = (y) => `vm|${v.name}|${y}`;
    const l = levelOf('vm:' + v.name);
    const row = Office.place('setup:vm:' + v.name, el('div', 'row nocheck bk-vm' + (x.isNew ? ' bk-isnew' : '')));
    row.dataset.focus = 'vm:' + v.name;
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', v.name));
    const meta = el('div', 'row-meta');
    if (x.isNew) meta.appendChild(isLater('vm:' + x.name) ? laterChip() : newChip());
    meta.appendChild(el('span', '', T(v.state === 'running' ? 'setup.vm_running' : 'setup.vm_off')));
    meta.appendChild(chip(T('setup.vm_agent.' + v.agent), v.agent === 'yes' ? 'ok' : '', T('setup.vm_agent_hint.' + v.agent)));
    if (v.tpm) meta.appendChild(chip(T('setup.vm_tpm'), '', T('setup.vm_tpm_hint')));
    if (v.hostdev) meta.appendChild(chip(T('setup.vm_gpu', { n: v.hostdev }), '', T('setup.vm_gpu_hint')));
    const vac = asleepChip(v.asleep_bases);
    if (vac) meta.appendChild(vac);
    // 2026-10-23 (the owner): in its share's dataset at a partner it travels with the whole share - said like an app's
    // ... and offsite inside its share's Kopia source while it has none of its own (setup.viaShare)
    const vp = vmPartner(x, plan);
    const pNames = vp.withShare.map((p) => p.name).join(', ');
    const kShare = (x.folders[0] || {}).share || vp.share;
    const kVia = l === 2 && setup.viaShare.has('vm:' + v.name);
    if (v.unheld) meta.appendChild(chip(T('setup.vm_cannot.subvol'), 'danger', T('setup.vm_cannot_hint')));      // engine 2.86.3: only said - it is held as before
    if (v.snap !== 'yes') meta.appendChild(chip(T('setup.vm_cannot.' + v.snap), 'danger', T('setup.vm_cannot_hint')));
    else if (x.own) meta.appendChild(el('span', 'mono', v.own.join(', ')));
    else if ((vp.withShare.length || kVia) && l > 0) meta.appendChild(viaChip('vm:' + v.name, vp.withShare.length ? vp.share : kShare, pNames, kVia));
    else if (l === 0 && x.shares.some((sh) => dget(`share|${sh}|mode`, 'off') !== 'off')) meta.appendChild(offChip('vm', x.shares.filter((sh) => dget(`share|${sh}|mode`, 'off') !== 'off')));
    else meta.appendChild(chip(T('setup.vm_shared'), '', T('setup.vm_shared_hint')));
    // its configuration (engine 2.44: the package inside its folder) is written only while it is shut down or held: one
    // that keeps running unheld (or isn't backed up, its disks still in the share's copy) reaches the partner without it
    const toPartner = v.snap === 'yes' && (vp.withShare.length > 0 || (!!v.partner_ok && partnerListOf(k('partner')).length > 0 && l > 0));
    const unheld = chip(T('partner.vm_unheld'), 'warn', T('partner.vm_unheld_hint', { partners: pNames || partnerListOf(k('partner')).map((id) => (setupPartners().find((p) => p.id === id) || {}).name || id).join(', ') }));
    const unheldSync = () => { unheld.hidden = !(toPartner && (l === 0 || dget(k('prepare')) === 'none')); };
    unheldSync();
    meta.appendChild(unheld);
    const vLeft = leftChip('vm:' + v.name);
    if (vLeft) meta.appendChild(vLeft);
    // a VM's first upload to Kopia reads its disk files whole - a sparse vdisk's holes as zeros (engine 2.26: the
    // plan's `apparent` beside `bytes`, what the files take); the chip says what, its tip why
    if (v.apparent > 0 && !(kopiaCopies() && !kopiaRepos())) {
      meta.appendChild(chip(T('setup.vm_upload', { size: fmt.size(v.apparent) }), '',
        T('setup.vm_upload_hint', { size: fmt.size(v.apparent), used: fmt.size(v.bytes || 0) })));
    }
    main.appendChild(meta);
    const oldV = oldLine('vm', v.name, vmHere(v), () => oldRaise('vm:' + v.name));
    if (oldV) main.appendChild(oldV);
    const pc = partnerChoice(k('partner'), !!v.partner_ok, v.partner_why, l === 0);
    if (pc) main.appendChild(pc);
    // 1.60.1: why it can't go to a partner alone - and «Make it a dataset of its own…» for its folder
    if (setupPartners().length && !v.partner_ok && ['no_dataset', 'not_dataset', 'split'].includes(v.partner_why)) {
      const f = folderOf(((v.disks || [])[0] || {}).source);
      main.appendChild(whyFold('vm:' + v.name, T(v.partner_why === 'split' ? 'dsw.vm_split' : 'dsw.vm'),
        v.partner_why !== 'split' && f ? { kind: 'vm', name: v.name, share: f.share, dir: f.dir } : null));
    }
    row.appendChild(main);

    const right = el('div', 'bk-right');
    // from "off" up: freeze or pause proposed again (a VM of its own could keep running at "off")
    right.appendChild(levelPick('vm:' + v.name, (nl) => { if (l === 0 && nl > 0) dset(k('prepare'), undefined); },
      vp.withShare.length ? { via: vp.withShare, share: vp.share } : { key: k('partner'), ok: !!v.partner_ok, why: v.partner_why }, kShare));
    if (l > 0) {
      // keep running (none): only in a dataset of its own - sharing one, it would be "not" (engine 2.21: a new VM's proposal)
      const prep = selectInput(k('prepare'), x.own ? ['freeze', 'pause', 'shutdown', 'none'] : ['freeze', 'pause', 'shutdown'], (o) => T('setup.vm_prep.' + o));
      prep.title = T('setup.vm_prep_hint');
      // no snapshot can hold its disks: the run never holds it (it keeps running) — the choice changes nothing (T08)
      if (v.snap !== 'yes') { prep.disabled = true; prep.title = T('setup.vm_prep_no_snap'); }
      const warn = chip(T('setup.vm_noagent'), 'warn', T('setup.vm_noagent_hint'));
      const sync = () => { warn.hidden = !(prep.value === 'freeze' && (v.agent === 'no' || v.agent === 'none')); };
      prep.addEventListener('change', sync);
      prep.addEventListener('change', unheldSync);
      sync();
      right.append(warn, prep);
      if (x.own) {
        // own retention: labelled, the placeholder shows what applies when it stays empty (the share's)
        const share = x.shares[0] || '';
        const input = textInput(k('retention'), /^\d+ \d+ \d+$/, dget(`share|${share}|retention`, '') || dget('zfs|retention', ''));
        input.classList.add('bk-ret');
        const ret = el('label', 'bk-ret-field');
        ret.append(el('span', 'role', T('setup.vm_ret_label')), input);
        ret.title = T('setup.vm_ret_hint', { share: share || '?' });
        right.appendChild(ret);
      }
    }
    row.appendChild(right);
    list.appendChild(row);
  });
  s.appendChild(list);
  return s;
}

/** Step 2: apps - a compose stack or a single container; databases and the shares they need come along */
function setupApps(plan) {
  const s = Office.place('setup.apps', setupSection(T('setup.apps'), T('setup.apps_sub')));
  const m = setup.model;
  const gone = goneApps(plan);
  if (!m.apps.length && !m.skipped.length && !gone.length) { s.appendChild(el('p', 'empty', T(plan.docker_service === false ? 'setup.apps_docker_off' : 'setup.apps_none'))); return s; }
  const shareOf = (n) => plan.shares.find((x) => x.name === n);
  const cannot = placeCannotLine('app');
  if (cannot) s.appendChild(cannot);
  const list = el('div', 'box');
  let head = null;
  m.apps.forEach((a) => {
    if (!fitRow([a.name, ...a.members, ...a.folders.map((f) => f.dir), ...a.deps.map((d) => d.share)], appIsNew(a))) return;
    const kind = a.isNew ? 'new' : a.stack ? 'stacks' : 'single';      // the new ones first: they wait for a decision
    if (head !== kind) {
      const h = list.appendChild(el('div', 'bk-subhead', T('setup.apps_' + kind)));
      const b = kind === 'new' ? noAllButton((x) => /^app:/.test(x.key)) : null;
      if (b) h.append(' ', b);
      head = kind;
    }
    const l = levelOf('app:' + a.id);
    const row = Office.place('setup:app:' + a.id, el('div', 'row nocheck bk-app' + (a.isNew ? ' bk-isnew' : '')));
    row.dataset.focus = 'app:' + a.id;
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', a.name));
    const meta = el('div', 'row-meta');
    if (a.isNew) meta.appendChild(isLater('app:' + a.id) ? laterChip() : newChip());
    if (a.newMembers.length) meta.appendChild(chip(T('setup.new_members', { list: a.newMembers.join(', ') }), 'accent', T('setup.new_members_hint')));
    if (a.stack) meta.appendChild(el('span', '', a.members.join(', ')));
    else {
      const c = plan.containers.find((x) => x.name === a.name);
      if (c) meta.appendChild(el('span', '', c.running ? T('setup.ct_running') : T('setup.ct_stopped')));
    }
    a.dbs.forEach((d) => {
      if (d.dumpable) meta.appendChild(chip(T('setup.app_dump', { type: T('setup.dbtype.' + d.type) }), l > 0 ? 'ok' : '', T('setup.app_dump_hint')));
    });
    // engine 2.60: a Nextcloud stopped right now keeps its setting - its tip says so (occ is asked when it runs)
    if (a.ncs.length) {
      meta.appendChild(chip(T('setup.app_nc'), l > 0 ? 'ok' : '', [T('setup.nc_text'),
        ...a.ncs.filter((n) => n.running === false).map((n) => T('setup.msg.stopped_kept', { name: n.members.join(' + ') }))].join(' ')));
    }
    if (a.volumes.length) meta.appendChild(chip(T('setup.ct_volumes', { list: a.volumes.join(', ') }), 'danger', T('setup.ct_volumes_hint')));
    if (a.volumesCache.length) meta.appendChild(chip(T('setup.ct_volumes_cache', { list: a.volumesCache.join(', ') }), '', T('setup.ct_volumes_cache_hint')));
    if (!a.folders.length && !a.deps.length) {
      // backed up, its template or compose file goes into its package (S6); at «off» it has none - then only the flash's backup
      const flashOff = l === 0 && dget('flash|mode', 'off') === 'off';
      meta.appendChild(chip(T('setup.app_nodata'), flashOff ? 'warn' : '', T(l > 0 ? 'setup.app_nodata_hint' : flashOff ? 'setup.app_nodata_noflash' : 'setup.app_nodata_off')));
    }
    main.appendChild(meta);
    const oldA = oldLine('app', a.name, null, () => oldRaise('app:' + a.id));
    if (oldA) main.appendChild(oldA);
    // its folders in a share no snapshot is possible in (XFS, an array disk): «local» keeps nothing of it, stopping it changes nothing (T08)
    const noSnap = l > 0 ? appNoSnap(a, plan) : [];
    if (noSnap.length) {
      const w = el('div', 'bk-warnline');
      w.append(chip(T('setup.app_no_snap', { share: noSnap.join(', ') }), 'warn', T('setup.app_no_snap_hint', { share: noSnap.join(', ') })));
      main.appendChild(w);
    }
    appDataWarnings(a, l, plan).forEach((w) => main.appendChild(w));
    // the same picture for every level (2026-10-23): offsite inside its share's Kopia source; «not», its files still in a snapshot
    const aShares = [...new Set(a.folders.map((f) => f.share))].filter((sh) => dget(`share|${sh}|mode`, 'off') !== 'off');
    const aKVia = l === 2 && setup.viaShare.has('app:' + a.id) && !!a.folders.length;
    if (aKVia && !(setupPartners().length && appPartner(a, plan).withShare.length)) main.appendChild(el('div', 'row-meta')).appendChild(viaChip('app:' + a.id, a.folders[0].share, '', true));
    if (l === 0 && aShares.length) main.appendChild(el('div', 'row-meta')).appendChild(offChip('app', aShares));
    // 1.60.1: an app travels with its share - alone only as a dataset of its own («Make it a dataset of its own…»)
    const ap = appPartner(a, plan);
    if (setupPartners().length) {
      if (ap.withShare.length) {
        if (l > 0) main.appendChild(el('div', 'row-meta')).appendChild(viaChip('app:' + a.id, ap.f.share, ap.withShare.map((p) => p.name).join(', '), l === 2 && setup.viaShare.has('app:' + a.id)));
      } else if (ap.own && ap.f && (dget(`share|${ap.f.share}|partner`, []) || []).length) {
        main.appendChild(el('div', 'row-meta role', T('partner.own_too', { share: ap.f.share })));
      } else if (!ap.own) {
        (a.ownFolders || a.folders).filter((f) => !ownDataset(plan, f.share, f.dir)).slice(0, 3)
          .forEach((f) => main.appendChild(whyFold(`app:${a.id}:${f.share}/${f.dir}`, T('dsw.app', { share: f.share, dir: f.dir }),
            { kind: 'app', name: a.name, share: f.share, dir: f.dir, stack: a.stack ? a.name : '', members: a.members })));
      }
      // 2026-10-29: the way back - its folders that are datasets of their own («Back into a plain folder…»)
      if (ap.own) {
        (a.ownFolders || a.folders).filter((f) => ownDataset(plan, f.share, f.dir)).slice(0, 3)
          .forEach((f) => main.appendChild(ownFold(`app:${a.id}:${f.share}/${f.dir}`, T('dfw.app', { share: f.share, dir: f.dir }),
            { kind: 'app', name: a.name, share: f.share, dir: f.dir, stack: a.stack ? a.name : '', members: a.members, key: 'app:' + a.id })));
      }
      const bare = appDataOnly(a, plan).map((p) => p.name).join(', ');
      const aLeft = leftChip('app:' + a.name);
      if (aLeft) main.appendChild(el('div', 'row-meta')).appendChild(aLeft);
      if (bare) main.appendChild(el('div', 'row-meta')).appendChild(chip(T('partner.data_only', { partners: bare }), 'warn', T((placeRow() || {}).partner_ok ? 'partner.data_only_hint' : 'partner.data_only_hint_cannot', { partners: bare })));
      // no folder of its own (2026-10-23): its template travels only in its package in the backup place
      if (!ap.f && l > 0) {
        const pl = placeGoesTo(plan);
        const names = pl.map((p) => p.name).join(', ');
        if (pl.length) main.appendChild(el('div', 'row-meta')).appendChild(chip(T('partner.with_place', { partners: names }), 'ok', T('partner.with_place_hint', { partners: names })));
        else main.appendChild(el('div', 'row-meta role', T('partner.no_folder')));
      }
      // another app's folder it only uses: a note, never its actions
      (a.otherFolders || []).slice(0, 3).forEach((f) => main.appendChild(el('div', 'row-meta role',
        f.owner ? T('partner.uses_other', { folder: `${f.share}/${f.dir}`, owner: f.owner }) : T('partner.uses_folder', { folder: `${f.share}/${f.dir}` }))));
    }
    row.appendChild(main);
    const right = el('div', 'bk-right');
    // engine 2.45: «local + partner» for an app whose folder is a dataset of its own; lit, no choice, while it goes with
    // its share (2026-10-23); none for an app without a folder (its package lies in the backup place: placeLevelPick())
    const apPick = !setupPartners().length || !ap.f ? null : ap.withShare.length ? { via: ap.withShare, share: ap.f.share }
      : { key: ap.key, ok: ap.own, why: ap.own ? null : 'not_dataset' };
    right.appendChild(levelPick('app:' + a.id, null, apPick, (a.folders[0] || {}).share));
    if (l > 0) {
      const hold = el('select', 'picker');
      hold.append(new Option(T('setup.app_hold.stop'), 'stop'), new Option(T('setup.app_hold.run'), 'run'));
      hold.value = setup.held[a.id] || 'stop';
      hold.title = T('setup.app_hold_hint');
      hold.onchange = () => { setup.held[a.id] = hold.value; setupDerive(); };
      right.appendChild(hold);
    }
    row.appendChild(right);
    list.appendChild(row);
    // 1.60.1: it goes to a partner, a share it uses doesn't - said, with the way to send that share too
    appDepGaps(a, plan).forEach((g) => {
      const w = el('div', 'row nocheck bk-dep');
      const p = el('p', 'callout warn', T('partner.dep_gap', { app: a.name, partners: g.partners.map((x) => x.name).join(', '), share: g.share }) + ' ');
      if (g.ok) {
        const b = el('button', 'btn small', T('partner.dep_send', { share: g.share }));
        b.type = 'button';
        b.onclick = () => {
          setup.deps.add(`${a.id}|${g.share}`);
          dset(`share|${g.share}|partner`, [...new Set([...(dget(`share|${g.share}|partner`, []) || []), ...g.partners.map((x) => x.id)])]);
          setupDerive();
          Office.keepInPlace(w, () => renderSetup());
        };
        p.appendChild(b);
      } else {
        p.append(T('partner.dep_cannot', { share: g.share, why: T('partner.why_short.' + g.why) }));
      }
      w.appendChild(p);
      list.appendChild(w);
    });
    // the shares it uses besides its own folder: never ticked unasked - they can grow fast
    if (l > 0) {
      a.deps.forEach((d) => {
        const sh = shareOf(d.share);
        const key = `${a.id}|${d.share}`;
        const sub = el('div', 'row nocheck bk-dep');
        const size = (sh && shareSize(sh)) || T('setup.app_dep_unknown');
        const where = d.paths.length ? T('setup.app_dep_paths', { paths: d.paths.join(', ') }) : '';
        const mode = dget(`share|${d.share}|mode`, 'off');
        // its step-3 level in words, with its partners (as the level's own name says it)
        const modeText = T('setup.mode.' + mode + (mode !== 'off' && (dget(`share|${d.share}|partner`, []) || []).length ? '_partner' : ''));
        const ticked = depTicked(a, d.share, plan);
        // a click's word while the box still shows what it did (the app's level changed since: the box speaks)
        const note = [setup.depNote.get(key)].find((n) => n && (n === 'same') === ticked);
        const step3 = !ticked && !note && mode !== 'off' ? T('setup.app_dep_step3', { mode: modeText }) : '';
        sub.title = step3 ? T('setup.app_dep_step3_hint') : '';
        // a tick that could raise nothing is no switch: the row says why, and that it is backed up already (2026-10-24)
        if (!ticked && !note && mode !== 'off' && !depGain(a, d.share, sh, plan)) {
          sub.title = '';
          sub.appendChild(depCannot(d.share, sh, modeText, `${a.id}:${d.share}`));
          list.appendChild(sub);
          return;
        }
        // offsite, the share for app configs gives the app only its folder, into its own source (appCfgFolders())
        const own = appConfigShare(plan, d.share) ? appOwnCfg(a) : [];
        const ownList = own.map((f) => `${f.share}/${f.dir}`).join(', ');
        const box = checkbox(T('setup.app_dep', { share: d.share }), ticked, (v) => depClick(a, d.share, v, sh, plan, sub),
          [step3, own.length ? '' : size, where, T(own.length ? 'setup.app_dep_own_hint' : 'setup.app_dep_hint', { share: d.share })].filter(Boolean).join(' · '));
        // what the click did, said on the row at once (2026-10-17, the owner: three ticks, «nothing happened»)
        if (own.length) box.lastChild.appendChild(el('small', 'bk-dep-note', T('setup.app_dep_own', { folders: ownList, share: d.share, mode: modeText })));
        else if (note) box.lastChild.appendChild(el('small', 'bk-dep-note', T('setup.app_dep_' + note, { share: d.share, mode: modeText })));
        sub.appendChild(box);
        list.appendChild(sub);
      });
    }
  });
  m.skipped.forEach((c) => {
    if (!fitRow(c.name, false)) return;
    const row = Office.place('setup:ct:' + c.name, el('div', 'row nocheck'));
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', c.name));
    // Kopia itself: only its template and the user's access data matter for a restore
    if (c.kopia) main.appendChild(el('div', 'row-meta', T('setup.app_kopia_text')));
    // 2.1.2: … and where its own keys go as the draft stands
    const go = c.kopia && state.kopia_keys && state.kopia_keys.container === c.name ? keysGo(plan) : null;
    keysLines(go, true).forEach((t) => main.appendChild(el('p', 'callout warn', t)));
    if (go && go.folders.some((f) => f.kind === 'now') && keysTarget(plan)) {
      const b = el('button', 'btn small', T('dsw.make'));
      b.type = 'button';
      b.disabled = !Office.agent.running || live();
      b.onclick = () => setupMakeDataset(keysTarget(plan));
      main.appendChild(b);
    }
    // … and the way back from there: the dialog says that the keys travel again
    const back = go && keysTarget(plan, true);
    if (back) main.appendChild(ownFold(`ct:${c.name}`, T('dfw.kopia_own', { share: back.share, dir: back.dir }), back));
    row.appendChild(main);
    // in .bk-right like the other rows: at phone width it goes under the description instead of squeezing it
    const right = el('div', 'bk-right');
    right.appendChild(c.kopia ? keysChip(go) : chip(T('setup.ct_office'), 'quiet'));
    row.appendChild(right);
    list.appendChild(row);
  });
  // in settings.ini, gone from the server (engine 2.40): like a gone share — no level, Apply removes the entry
  let goneHead = false;
  gone.forEach((a) => {
    const folders = a.keys && Array.isArray(a.keys.folder) ? a.keys.folder : [];
    if (!fitRow([a.name, ...folders], false)) return;
    if (!goneHead) { list.appendChild(el('div', 'bk-subhead', T('setup.apps_gone'))); goneHead = true; }
    const row = el('div', 'row nocheck bk-app bk-gone');
    const main = el('div', 'row-main');
    main.appendChild(el('div', 'row-name', a.name));
    const meta = el('div', 'row-meta');
    meta.appendChild(el('span', '', T('setup.why.gone')));
    if (a.keys && a.keys.kopia === 'yes' && folders.length) meta.appendChild(el('span', '', T('setup.app_gone_had', { list: folders.join(', ') })));
    main.appendChild(meta);
    row.appendChild(main);
    const right = el('div', 'bk-right');
    right.appendChild(chip(T('setup.gone'), 'warn'));
    row.appendChild(right);
    list.appendChild(row);
  });
  s.appendChild(list);
  plan.missing_databases.filter((md) => !fitting.on || setupFits(fitting.flt, md.stack, false)).forEach((md) => s.appendChild(el('p', 'callout warn', T('setup.db_missing', { stack: md.stack, service: md.service, type: md.type }))));
  return s;
}

/**
 * Nextcloud's data folder and Immich's UPLOAD_LOCATION: when their share is backed up less than the app,
 * database and files don't match after a restore. A visible warning - the share is never ticked unasked.
 */
function appDataWarnings(a, l, plan) {
  if (l < 1) return [];
  const max = kopiaCopies() ? 2 : 1;
  const seen = new Set();
  const out = [];
  a.members.forEach((n) => {
    const c = plan.containers.find((x) => x.name === n);
    const d = c && c.data;
    if (!d || seen.has(`${d.share}|${d.path}`)) return;
    seen.add(`${d.share}|${d.path}`);
    const own = a.folders.some((f) => f.share === d.share && (d.path === f.dir || d.path.startsWith(f.dir + '/')));
    const cov = own ? l : Math.min(Math.max(0, LV.indexOf(dget(`share|${d.share}|mode`, 'off'))), max);
    if (cov >= l) return;
    const w = el('div', 'bk-warnline');
    w.append(chip(T('setup.data_chip.' + d.kind), 'warn'), ' ',
      T(cov === 0 ? 'setup.data_off' : 'setup.data_local', { what: T('setup.data_what.' + d.kind), share: d.share, path: d.path ? `${d.share}/${d.path}` : d.share }));
    out.push(w);
  });
  return out;
}

/** The shares an app's folders lie in where no snapshot is possible (shareNoSnap(): the plan's method live) */
const appNoSnap = (a, plan) => [...new Set((a.folders || []).map((f) => f.share))].filter((n) => shareNoSnap((plan.shares || []).find((x) => x.name === n)));

/** The backup place in a share — the engine's rule: the office's share has one folder per desk */
const OFFICE_SHARE = 'UnraidSecretaryOffice';
const dumpsPath = (share) => (share === OFFICE_SHARE ? `/mnt/user/${share}/backup` : `/mnt/user/${share}/unraid-backup`);
/** The shares the backup place may be (never appdata, system, domains - like the engine's dumps_share_problem) */
const placeShares = (plan) => plan.shares.map((x) => x.name).filter((n) => !['appdata', 'system', 'domains'].includes(n.toLowerCase()));

/**
 * Where the backup place's copies go besides this server, as the DRAFT says (ticking «local + offsite» or a partner for its
 * share changes it at once): 'kopia' (its share to Kopia, Kopia on), a partner's name (general|partner_place, a share
 * that can travel), an extra target's ({target}: the place goes to every one of them, whatever its share's mode), or null - only local
 */
function placeOffsite(sh) {
  if (!sh || !setup.draft) return null;
  if (dget('kopia|enabled') === 'yes' && dget(`share|${sh.name}|mode`, 'off') === 'kopia') return 'kopia';
  const t = extraTargets().find((x) => x.ok !== false);
  if (t) return { target: t.name || t.id };
  const ids = (sh.partner_ok && dget(`share|${sh.name}|mode`, 'off') !== 'off' && dget('general|partner_place', [])) || [];
  if (!ids.length) return null;
  const p = setupPartners().find((x) => x.id === ids[0]);
  return { partner: (p && p.name) || ids[0] };
}

/**
 * What speaks against the share chosen as the backup place (the agent's backupPlaceFacts(): same pool as appdata,
 * no snapshots, a secondary storage, no redundancy, none left now) - ONE question decides (owner 2026-10-17): does a copy of the
 * packages go off-site? Yes - the risks are a grey line «just so you know»; no - one yellow line that adds up the
 * reasons that apply and what helps (none: a short «only local»). A secondary storage stays a warning either way (the
 * mover moves the packages - a practical problem). Never red, never blocked: the choice stays the user's.
 * Pure but for the draft: sh the plan's share row, offsite placeOffsite()'s answer. → [{warn, text}]
 */
function placeVerdict(sh, offsite) {
  if (!sh) return [];
  const facts = sh.place || (sh.method === 'live' ? [{ code: 'no_history', where: '' }] : []);
  const out = [];
  const reasons = [];
  let risk = '';
  facts.forEach((p) => {
    if (p.code === 'secondary') out.push({ warn: true, text: T('setup.place_secondary', { where: p.where || T('setup.place_array') }) });
    else if (p.code === 'same_pool') { reasons.push(T('setup.place_why.same_pool', { where: p.where })); risk = 'same_pool'; }
    else if (p.code === 'no_redundancy') {
      reasons.push(p.where ? T('setup.place_why.no_redundancy', { where: p.where }) : T('setup.place_why.no_parity'));
      risk = risk || 'no_redundancy';
    } else if (p.code === 'no_reserve') {              // built to lose a drive, but not now (2.0.4)
      reasons.push(T('setup.place_why.no_reserve', { where: p.where || T('setup.place_array') }));
      risk = risk || 'no_reserve';
    } else if (p.code === 'no_history') reasons.push(p.where ? T('setup.place_why.no_history', { where: p.where }) : T('setup.place_why.no_snapshots'));
  });
  if (offsite) {
    if (reasons.length) {
      const head = offsite === 'kopia' ? T('setup.place_info_kopia') : offsite.target ? T('setup.place_info_target', { name: offsite.target }) : T('setup.place_info_partner', { partner: offsite.partner });
      out.unshift({ warn: false, text: `${head} ${T('setup.place_info_reasons', { reasons: reasons.join(', ') })}` });
    }
  } else if (reasons.length) {
    out.unshift({ warn: true, text: [T('setup.place_only_here', { reasons: reasons.join(', ') }), risk ? T('setup.place_risk.' + risk) : '', T(placeHelpKey(sh))].filter(Boolean).join(' ') });
  } else {
    out.unshift({ warn: true, text: T('setup.place_local_only') });
  }
  return out;
}
/** What helps a place that lies only here: a partner that is there already is no «connect a partner» - its switch, or not at all when it can't go */
const placeHelpKey = (sh) => (!setupPartners().length ? 'setup.place_help' : sh.partner_ok ? 'setup.place_help_send' : 'setup.place_help_other');
/** The chosen backup place's lines as the draft has it now */
const placeLines = (sh) => placeVerdict(sh, placeOffsite(sh));
/** The plan's row of the backup place the draft chose (or null) */
const placeRow = () => (setup.plan && setup.plan.shares.find((x) => x.name === dget('general|dumps_share', ''))) || null;

/**
 * The engine's two words about the place (place_not_kopia, place_no_history - of the settings saved) give way to the
 * place's lines as the draft has them (placeVerdict()), at the place of the first: said once, the same as on the card
 */
const PLACE_CODES = ['place_not_kopia', 'place_no_history'];
function placeNotes(notes) {
  const at = notes.findIndex((g) => PLACE_CODES.includes(g.code));
  if (at < 0) return notes;
  const step = notes[at].step;
  const lines = placeLines(placeRow()).map((l) => ({ level: l.warn ? 'warn' : 'hint', step, code: 'place_verdict', items: [{ text: l.text }] }));
  const rest = notes.filter((g) => !PLACE_CODES.includes(g.code));
  rest.splice(Math.min(at, rest.length), 0, ...lines);
  return rest;
}

/** The shares fit to be the backup place (placeShares(): never appdata, system, domains), without isos and shares gone */
const placeFitting = (plan) => placeShares(plan).filter((n) => n.toLowerCase() !== 'isos' && !(plan.shares || []).some((x) => x.name === n && x.exists === false));

/** What matters for the backup place (the five points), folded under the place's field once it stands */
function placeGuide() {
  const box = el('div', 'bk-place');
  const det = keepFold(el('details', 'bk-place-guide'), 'place_guide', false);
  det.appendChild(el('summary', '', T('setup.place_title')));
  const ol = el('ol');
  [T('setup.place_1'), T('setup.place_2'), T('setup.place_3'), T('setup.place_4'), T('setup.place_5')].forEach((t) => ol.appendChild(el('li', '', t)));
  det.appendChild(ol);
  box.appendChild(det);
  return box;
}

/**
 * The setup's first step (2026-10-21): what the backup place is and the five points, short; then three ways to it —
 * the office's share made here by Unraid's own «Add Share» (plan.place_offer, the agent's backupPlaceOffer(): where and
 * why, only while Unraid has no share of that name), made in Unraid by hand, or a share there already (only the fitting
 * ones; choosing one is the step done, its warnings stand under the field in «Grundlagen»)
 */
function placeFirst(plan) {
  const s = Office.place('setup.first.title', setupSection(T('setup.first.title'), T('setup.first.sub')));
  s.classList.add('bk-first');
  const ol = el('ol', 'bk-first-points');
  [1, 2, 3, 4, 5].forEach((n) => ol.appendChild(el('li', '', T('setup.first.point_' + n))));
  s.appendChild(ol);
  const offer = plan.place_offer || null;
  if (offer && offer.fresh) s.appendChild(placeFirstMake(offer));
  else if (offer) s.appendChild(el('p', 'callout warn', T('setup.first.known', { share: offer.share })));
  const own = el('div', 'bk-first-way');
  own.appendChild(el('strong', '', T('setup.first.own_title')));
  own.appendChild(el('p', '', T('setup.first.own_text', { name: OFFICE_SHARE })));
  const a = el('a', 'btn small plain', T('setup.first.own'));
  a.href = Office.safeHref('/Shares/Share?name=');
  own.append(a, el('small', '', T('setup.place_back')));
  s.appendChild(own);
  const fit = placeFitting(plan);
  if (fit.length) {
    const pick = el('div', 'bk-first-way');
    pick.appendChild(el('strong', '', T('setup.first.pick_title')));
    const sel = el('select', 'picker');
    sel.appendChild(new Option(T('setup.ds_choose'), ''));
    fit.forEach((n) => sel.appendChild(new Option(n, n)));
    sel.value = '';
    sel.onchange = () => { if (!sel.value) return; dset('general|dumps_share', sel.value); setupDerive(); renderSetup(); };
    pick.appendChild(field(T('setup.first.pick'), sel, T('setup.first.pick_hint')));
    s.appendChild(pick);
  }
  return s;
}

/** Where the office's share would go (the agent's offer): the proposal and, when it is second best, why */
function placeOfferLines(offer) {
  const fs = offer.fs ? offer.fs.toUpperCase().replace('BTRFS', 'btrfs') : '';
  const out = [offer.pool ? T(offer.mirror ? 'setup.first.offer_pool_mirror' : 'setup.first.offer_pool', { pool: offer.pool, fs: fs || '?' }) : T('setup.first.offer_array')];
  if (offer.why === 'same_pool') out.push(T('setup.first.why_same_pool', { pool: offer.pool }));
  else if (offer.why === 'no_zfs') out.push(T(offer.fs === 'btrfs' ? 'setup.first.why_no_zfs_btrfs' : 'setup.first.why_no_zfs', { pool: offer.pool }));
  else if (offer.why === 'no_pool') out.push(T('setup.first.why_no_pool'));
  return out;
}

/** «Create UnraidSecretaryOffice…»: the proposal, the button (grey while the pool sleeps - never woken) */
function placeFirstMake(offer) {
  const box = el('div', 'bk-first-way bk-first-make');
  box.appendChild(el('strong', '', T('setup.first.make_title')));
  placeOfferLines(offer).forEach((t) => box.appendChild(el('p', '', t)));
  const b = button(T('setup.first.make', { share: offer.share }) + ' …', '', () => placeMakeDialog(offer));
  const busy = !!(setup.status && setup.status.running);
  b.disabled = busy || !Office.agent.running || !!offer.asleep || !!setup.placeMade;     // made: the new plan is on its way
  box.appendChild(b);
  if (offer.asleep) box.appendChild(el('small', 'missing', T(offer.pool ? 'setup.first.asleep' : 'setup.first.asleep_array', { pool: offer.pool || '' })));
  return box;
}

/**
 * The confirmation: exactly what Unraid will make (name, primary storage, secondary none, exclusive access, SMB export
 * no — Unraid's own default for a new share, which keeps the packages off the network); «Create» asks the agent
 * (backup.place_make), then plans anew — the engine proposes the new share as the backup place
 */
function placeMakeDialog(offer) {
  const box = el('div');
  box.appendChild(el('p', '', T('setup.first.confirm_text')));
  const dl = el('div', 'bk-first-what');          // a grid of its own: the dialog lays a dl out as a form
  const row = (k, v) => dl.append(el('span', 'bk-first-k', k), el('span', 'bk-first-v', v));
  row(T('setup.first.c_name'), offer.share);
  row(T('setup.first.c_primary'), offer.pool ? `${offer.pool}${offer.fs ? ` (${offer.fs === 'btrfs' ? 'btrfs' : offer.fs.toUpperCase()})` : ''}` : T('setup.place_array'));
  row(T('setup.first.c_secondary'), T('setup.first.c_none'));
  row(T('setup.first.c_exclusive'), T(offer.exclusive ? 'setup.first.c_exclusive_yes' : offer.pool ? 'setup.first.c_exclusive_no' : 'setup.first.c_exclusive_array'));
  row(T('setup.first.c_export'), T('setup.first.c_export_no'));
  box.appendChild(dl);
  placeOfferLines(offer).slice(1).forEach((t) => box.appendChild(el('p', 'callout warn', t)));
  box.appendChild(el('p', 'role', T('setup.first.confirm_after')));
  Office.dialog({
    title: T('setup.first.confirm_title', { share: offer.share }),
    body: box,
    buttons: [{ text: Office.t('common.cancel') }, { text: T('setup.first.confirm_go'), kind: '', act: () => placeMake(offer) }],
  });
}

async function placeMake(offer) {
  if (!(await Office.freshState(ID))) return false;
  const j = await Office.api.post(`${ID}.place_make`, { pool: offer.pool || '' });
  if (!j.ok) {
    Office.toast(Office.errorText(j.error, ID), true);
    setupLoad();                                  // the look anew: the offer as it stands now
    return false;
  }
  Office.toast(T('setup.first.made', { share: j.made }));
  setup.placeMade = j.made;                       // chosen as the place once the new plan has it (setupPlaceMade())
  if (!(await setupPlan(false))) setupLoad();
  return true;
}

/** The share made on the first step, once the new plan has it: the backup place (the engine proposes it too) — changeable */
function setupPlaceMade() {
  const made = setup.placeMade;
  if (!made || !setup.plan || !setup.draft) return;
  if (!(setup.plan.shares || []).some((x) => x.name === made && x.exists !== false)) return;
  setup.placeMade = null;
  if (!setupPlaceStands()) { dset('general|dumps_share', made); setupDerive(); }
}

/** The backup place: its own share for the packages of apps and VMs — never appdata; required */
function dumpsShareField(plan) {
  const shares = placeShares(plan);
  const sel = el('select', 'picker');
  sel.appendChild(new Option(T('setup.ds_choose'), ''));
  shares.forEach((n) => sel.appendChild(new Option(n, n)));
  sel.value = dget('general|dumps_share', '') || '';
  const hint = el('small');
  const update = () => {
    const share = sel.value;
    hint.className = '';
    if (!share) { hint.textContent = T('setup.ds_missing'); hint.className = 'missing'; return; }
    const mode = dget(`share|${share}|mode`, 'off');
    if (mode === 'off') { hint.textContent = T('setup.ds_off', { share }); hint.className = 'missing'; return; }
    hint.textContent = T('setup.ds_ok', { path: dumpsPath(share) });
    if (setup.locks[share] && setup.locks[share].lv === 2) hint.textContent += ' · ' + T('setup.ds_kopia');
  };
  sel.onchange = () => { dset('general|dumps_share', sel.value || undefined); setupDerive(); Office.keepInPlace(sel, () => renderSetup()); };
  update();
  const f = field(T('setup.ds_label'), sel);
  f.classList.add('bk-place-field');
  f.appendChild(hint);
  // what speaks against it (another pool than appdata, snapshots, one place, redundancy): said, never blocked
  placeLines(plan.shares.find((x) => x.name === sel.value)).forEach((l) => f.appendChild(el('small', l.warn ? 'bk-place-warn' : 'bk-place-info', l.text)));
  return f;
}

function setupGeneral(plan) {
  const s = Office.place('setup.general', setupSection(T('setup.general'), T('setup.general_sub')));
  const box = el('div', 'bk-form');
  const zfs = plan.bases.some((b) => b.fs === 'zfs');
  const btrfs = plan.bases.some((b) => b.fs === 'btrfs');
  // like the engine's snap_prefix_ok(): words joined by -, ends with -; never Ms. Snapshotini's uso-plan- / auto-, never the USB targets' uso-usb-
  if (zfs) box.appendChild(Office.place('setup.g_prefix', field(T('setup.g_prefix'), textInput('general|snap_prefix', /^(?!uso-plan-|uso-usb-|auto-)[a-z0-9_]+(?:-[a-z0-9_]+)*-$/), T('setup.g_prefix_hint'))));
  if (btrfs) {
    box.appendChild(Office.place('setup.g_btrfs_free', field(T('setup.g_btrfs_free'), textInput('btrfs|min_free_gb', /^\d+$/), T('setup.g_btrfs_free_hint'))));
    // a snapshot needs the disk awake: with every disk, those that sleep at night are woken for it (2026-10-07)
    const disks = plan.bases.filter((b) => b.fs === 'btrfs' && b.kind === 'disk').map((b) => b.name);
    box.appendChild(Office.place('setup.g_btrfs_all', checkbox(T('setup.g_btrfs_all'), dget('btrfs|snapshot_all') === 'yes', (v) => dset('btrfs|snapshot_all', v ? 'yes' : 'no'),
      disks.length ? T('setup.g_btrfs_all_wake', { n: disks.length, names: disks.join(', ') }) : '')));
  }
  if (plan.P['libvirt|mode'] !== undefined) {
    box.appendChild(Office.place('setup.g_libvirt', field(T('setup.g_libvirt'), selectInput('libvirt|mode', ['tar', 'off'], (o) => T('setup.libvirt.' + o)), T('setup.g_libvirt_hint'))));
  }
  // since 1.68 the Team Lead's notification centre decides whether a successful backup is told (his «Reports» tile);
  // general|notify_success stays in settings.ini as it is (an older office reads it)
  const toCentre = el('a', 'btn small plain', Office.t('notifycenter.where_link'));
  toCentre.href = '#/caretaker/notify';
  const centre = el('div', 'field');
  const centreLink = el('div');
  centreLink.appendChild(toCentre);
  centre.append(el('div', 'field-title', T('setup.g_notify')), el('small', '', Office.t('notifycenter.where')), centreLink);
  box.appendChild(Office.place('setup.g_notify', centre));
  if (kopiaCopies()) {
    if (kopiaRepos()) box.appendChild(Office.place('setup.p_compression', field(T('setup.p_compression'), textInput('kopia|compression', /^[a-z0-9-]+$/), T('setup.p_compression_hint'))));
    box.appendChild(Office.place('setup.p_ignore', field(T('setup.p_ignore'), listInput('kopia|ignore', 4), T(kopiaRepos() ? 'setup.p_ignore_hint' : 'setup.p_ignore_hint_files'))));
  }
  s.appendChild(box);
  const dl = declinedList();          // 1.60.1: what the user declined, with «Propose again»
  if (dl) s.appendChild(dl);
  return s;
}

/** Step 4: two rows of numbers - how long local snapshots stay, how long Kopia keeps its states */
function setupRetention(plan) {
  const s = Office.place('setup.retention', setupSection(T('setup.retention'), T(kopiaCopies() && !kopiaRepos() ? 'setup.retention_sub_files' : 'setup.retention_sub')));
  const box = el('div', 'bk-form');
  if (plan.bases.some((b) => b.fs === 'zfs')) box.appendChild(Office.place('setup.g_zfs', field(T('setup.g_zfs'), textInput('zfs|retention', /^\d+ \d+ \d+$/), T('setup.g_zfs_hint'))));
  if (plan.bases.some((b) => b.fs === 'btrfs')) box.appendChild(Office.place('setup.g_btrfs_days', field(T('setup.g_btrfs_days'), textInput('btrfs|keep_days', /^\d+$/))));
  s.appendChild(box);
  if (kopiaCopies()) {
    const kb = el('div', 'bk-form');
    // the same retention in every Kopia repository, «main»'s and the targets'; a USB disk of plain files has its own, on its row
    const keep = el('div', 'bk-keep');
    ['latest', 'hourly', 'daily', 'weekly', 'monthly', 'annual'].forEach((x) => {
      keep.appendChild(field(T('setup.p_' + x), textInput(`kopia|keep_${x}`, /^(\d+|inherit)$/)));
    });
    if (kopiaRepos()) kb.appendChild(field(T('setup.r_kopia'), keep, T('setup.r_kopia_hint')));
    if (extraTargets().some((t) => t.mode === 'files')) {
      const p = el('p', 'role', T('setup.r_files') + ' ');
      const a = el('a', '', T('setup.targets'));
      a.href = setupRoute('targets');
      p.appendChild(a);
      kb.appendChild(p);
    }
    s.appendChild(kb);
    const items = setupItems(plan);
    if (items) s.appendChild(items);
  }
  s.appendChild(el('p', 'role', T(kopiaCopies() && !kopiaRepos() ? 'setup.r_exceptions_files' : 'setup.r_exceptions')));
  return s;
}

/**
 * Apps and VMs at "local + Kopia": each a Kopia source of its own - how long Kopia keeps it, and what it
 * leaves out of it. The rules the office offers (caches, transcodes, logs, Immich's thumbnails) are never set unasked.
 */
function setupItems(plan) {
  const m = setup.model;
  const apps = m.apps.filter((a) => dget(`app|${a.name}|kopia`) === 'yes');
  const vms = m.vms.filter((x) => dget(`vm|${x.name}|kopia`) === 'yes');
  if (!apps.length && !vms.length) return null;
  const wrap = el('div', 'bk-items');
  wrap.appendChild(el('p', 'role bk-items-sub', T(kopiaRepos() ? 'setup.items_sub' : 'setup.items_sub_files')));
  const list = el('div', 'box');
  list.appendChild(el('div', 'bk-subhead', T('setup.items')));
  const row = (kind, name, offers, isNew) => {
    const pre = `${kind}|${name}|`;
    const folders = dget(pre + 'folder', []) || [];
    if (!fitRow([name, ...folders.map((f) => f.split('/').slice(1).join('/'))], isNew)) return;
    const r = el('div', 'row nocheck bk-item');
    r.dataset.focus = `${kind}:${name}`;
    const main = el('div', 'row-main');
    const nameEl = el('div', 'row-name', name);
    main.appendChild(nameEl);
    const meta = el('div', 'row-meta');
    meta.appendChild(el('span', '', T('setup.item_kind.' + kind)));
    meta.appendChild(el('span', 'mono', folders.length ? folders.join(', ') : T('setup.item_pkg_only')));
    main.appendChild(meta);
    // offered rules: in its own folders -> its own rule; in a share that goes to Kopia by itself -> that share's rule
    if (offers.length) {
      const sug = el('div', 'bk-chips');
      offers.forEach((o) => {
        const mine = folders.some((f) => `${o.share}/${o.path}` === f || `${o.share}/${o.path}`.startsWith(f + '/'));
        const shareKopia = dget(`share|${o.share}|mode`) === 'kopia';
        if (!mine && !shareKopia) return;
        const key = mine ? pre + 'kopia_ignore' : `share|${o.share}|kopia_ignore`;
        const rule = mine ? `/${o.share}/${o.path}/` : `/${o.path}/`;
        const have = (dget(key, []) || []).includes(rule);
        const b = button(`${o.share}/${o.path}/ · ${T('setup.offer.' + o.kind)}`, 'small ' + (have ? '' : 'plain'), () => {
          const now = [...(dget(key, []) || [])];
          const i = now.indexOf(rule);
          if (i >= 0) now.splice(i, 1); else now.push(rule);
          dset(key, now);
          Office.keepInPlace(b, () => renderSetup());
        });
        b.title = T(have ? 'setup.offer_on' : 'setup.offer_off') + ' ' + T('setup.offer_hint.' + (['thumbs', 'video'].includes(o.kind) ? 'immich' : 'cache'));
        sug.appendChild(b);
      });
      if (sug.childNodes.length) {
        sug.prepend(el('small', 'role', T('setup.offers')));
        main.appendChild(sug);
      }
    }
    r.appendChild(main);
    const right = el('div', 'bk-right');
    const ret = textInput(pre + 'kopia_retention', /^(\d+|inherit)( (\d+|inherit)){5}$/, T('setup.item_like_all'));
    ret.classList.add('bk-kret');
    ret.title = T('setup.item_ret_hint');
    const lab = el('label', 'bk-ret-field');
    lab.append(el('span', 'role', T('setup.item_ret')), ret);
    if (kopiaRepos()) right.appendChild(lab);
    const open = setup.open.has(pre);
    // the whole row unfolds to what Kopia leaves out («otherwise you can't see the Kopia excludes»)
    const toggle = () => setupToggleOpen(pre, r);
    const more = button(open ? T('setup.less') : T('setup.more'), 'small plain', toggle);
    right.appendChild(more);
    r.appendChild(right);
    r.dataset.unfold = pre;
    setupUnfold(r, nameEl, more, open, toggle);
    list.appendChild(r);
    if (open) {
      const d = el('div', 'row nocheck bk-dep');
      const box = el('div', 'bk-form');
      box.appendChild(field(T(kopiaRepos() ? 'setup.item_ignore' : 'setup.f_ignore_files'), listInput(pre + 'kopia_ignore', 3), T('setup.item_ignore_hint', { example: `/${(folders[0] || 'appdata/' + name)}/cache/` })));
      d.appendChild(box);
      list.appendChild(d);
    }
  };
  apps.forEach((a) => row('app', a.name, a.members.flatMap((n) => ((plan.containers.find((c) => c.name === n) || {}).offers || [])), appIsNew(a)));
  vms.forEach((x) => row('vm', x.name, [], x.isNew));
  wrap.appendChild(list);
  return wrap;
}

/** Kopia's time (nanoseconds) in milliseconds, NaN when there is none */
const kopiaMs = (t) => Date.parse(String(t || '').replace(/(\.\d{3})\d+/, '$1'));      // Kopia's nanoseconds: milliseconds for every browser
/** Kopia's start time (nanoseconds) as the page's date, or «–» */
function kopiaWhen(t) {
  const at = kopiaMs(t);
  return isNaN(at) ? '–' : fmt.date(Math.round(at / 1000));
}
const OLD_KINDS = ['share', 'app', 'vm', 'flash'];
/** «App X», «VM Y», «Flash» — an old source's unit as the engine named it (kind, name), '' when it can't be said */
const oldUnit = (o) => (OLD_KINDS.includes(o.kind) && typeof o.name === 'string' && o.name ? T('setup.orphans.kind_' + o.kind, { name: o.name }) : '');
/**
 * What an old Kopia source is, in words (engine 2.59: the plan's kind, name, why, snapshots, newest): its unit gone, there
 * but no longer offsite (only older snapshots left), the flash as an archive in the backup place now, or not the office's
 * (another path, an old script's). An older engine's entry without why: the source as it is.
 */
function oldSourceWords(o) {
  // not the office's: «stays as it is» only while this Apply doesn't set it to manual (T27)
  const other = () => T(retireOn(setup.plan) ? 'setup.sources.row_other_manual' : 'setup.sources.row_other', { what: o.source });
  if (o.state === 'gone') return other();
  if (o.state !== 'orphan' || typeof o.why !== 'string') return o.source;
  if (fromOldServer(o)) {
    return o.snapshots > 0 ? T(oldKey('setup.sources.row_old_server'), { what: oldWhat(o), snapshots: T('setup.orphans.snapshots', { n: o.snapshots }), when: kopiaWhen(o.newest) }) : oldWhat(o);
  }
  const what = oldUnit(o);
  if (!what || o.why === 'other') return other();
  if (o.why === 'gone') return T('setup.sources.row_gone', { what });
  const n = Number.isInteger(o.snapshots) ? o.snapshots : 0;
  const older = n > 0 ? T('setup.sources.older', { snapshots: T('setup.orphans.snapshots', { n }), when: kopiaWhen(o.newest) }) : T('setup.sources.older_bare');
  if (o.kind === 'flash' && dget('flash|mode') === 'tar') return T('setup.sources.row_flash_tar', { older });
  return T(o.why === 'not_offsite' ? 'setup.sources.row_not_offsite' : 'setup.sources.row_unknown', { what, older });
}

function setupSources(old) {
  const s = Office.place('setup.sources', setupSection(T('setup.sources'), T(retireAsked(old) ? 'setup.sources_sub' : oldKey('setup.sources.old_server'))));
  const ul = el('ul', 'shortlist bk-oldsrc');         // words, not paths: the page's own type (the path is each row's title)
  old.forEach((o) => {
    const words = oldSourceWords(o);
    if (!fitRow(`${words} ${o.source}`, false)) return;
    const li = el('li', '', words);
    li.title = o.source;
    ul.appendChild(li);
  });
  s.appendChild(ul);
  // the old server's copies among others of this server's: what they are, below the list (only those: the section's own line)
  if (retireAsked(old) && old.some(fromOldServer)) s.appendChild(el('p', 'role', T(oldKey('setup.sources.old_server_some'))));
  // a one-time order for the next Apply (setup.sh --apply _retire_sources), no setting of settings.ini: said so on the row
  // (2026-10-17, silent controls: unticked, a reload ticked it again without a word)
  if (retireAsked(old)) {
    const once = checkbox(T('setup.sources_manual'), retireOn(setup.plan), (v) => { setup.retire = v; Office.keepInPlace(s, () => renderSetup()); }, T('setup.sources_manual_hint'));
    once.lastChild.appendChild(el('small', 'bk-once', T('setup.sources_manual_once')));
    s.appendChild(once);
  }
  // engine 2.51: the office's own sources under its mount root («orphan»; never «gone» - not the office's) can go in Kopia
  // Only on a server set up here: before its first Apply (a new server) the sources are the old server's copies, the ones it
  // brings things back from — none of them has ended yet (2026-12-09, the restore tester: «Delete in Kopia…» beside them)
  if (orphansOffered(old)) {
    const b = button(T('setup.orphans.button'), 'small', orphansDialog);
    b.title = T('setup.orphans.button_hint');
    b.disabled = !canAct() || !!(setup.status && setup.status.running);
    const p = el('p', 'bk-orphans-open');
    p.appendChild(b);
    s.appendChild(p);
  }
  return s;
}

/** «Delete in Kopia…» beside the old sources: one of the office's own, Kopia on, this server set up here (setupSources()) — and
 *  while no backup ran here yet not for the old server's copies */
const orphansOffered = (old) => old.some((o) => o.state === 'orphan' && !(noRunYet() && fromOldServer(o))) && dget('kopia|enabled') === 'yes' && !!setup.plan.have_settings;

// ---- old Kopia sources (engine 2.51): the office's own sources of shares, apps and VMs that are gone — and (2.59) of
// units still there that no longer go offsite (the flash too). The engine lists them (setup.sh --orphans: snapshots, the
// newest one's size and date, why), the user ticks, it lists anew and deletes for good only what it offers then
// (--orphans-delete). Never another identity's, a path of the user's own, a unit at a Kopia level.
let orphansTurn = 0;               // the dialog's turn: a closed or newer one stops the older one's polling
const ORPHANS_POLL = 1000;
const orphansTitle = () => T('setup.orphans.title');
/** The engine's word for why not (`busy_<holder>`: one text) */
function orphansCode(code) {
  const c = /^busy_/.test(code || '') ? 'busy' : String(code || '');
  return c && Office.has(`${ID}.setup.orphans.code.${c}`) ? T('setup.orphans.code.' + c) : T('setup.orphans.code.other');
}
/** The wave and what runs, in the dialog's body */
function orphansWaitBox(box, key) {
  const p = el('p', 'role');
  p.append(el('span', 'spin'), ' ', T(key));
  box.replaceChildren(p);
}
/** Until the engine's list (or deletion) that started at `started` has ended — null when the dialog went or it took too long */
async function orphansWait(turn, started) {
  for (let i = 0; i < 900 && turn === orphansTurn; i++) {
    const j = await Office.api.post(`${ID}.orphans_get`, {});
    if (!j.ok) return { error: j.error };
    const o = j.orphans;
    if (o && o.started >= started && !o.running) return { o };
    await new Promise((r) => setTimeout(r, ORPHANS_POLL));
  }
  return null;
}
/** One answer of the engine as a line of the dialog, or what went wrong */
async function orphansAfter(turn, j, box) {
  if (!j.ok) { box.replaceChildren(el('p', 'callout warn', Office.errorText(j.error, ID))); return null; }
  const got = j.started && j.orphans ? await orphansWait(turn, j.orphans.started) : null;
  if (turn !== orphansTurn) return null;
  if (!got || got.error) { box.replaceChildren(el('p', 'callout warn', got && got.error ? Office.errorText(got.error, ID) : T('setup.orphans.code.other'))); return null; }
  return got.o;
}

/** «Delete in Kopia…»: the engine looks, then the list to tick */
async function orphansDialog() {
  const turn = ++orphansTurn;
  const box = el('div', 'bk-orphans');
  orphansWaitBox(box, 'setup.orphans.looking');
  Office.dialog({ title: orphansTitle(), body: box, buttons: [{ text: Office.t('common.cancel') }],
    onClose: () => { if (turn === orphansTurn) orphansTurn++; } });
  const o = await orphansAfter(turn, await Office.api.post(`${ID}.orphans_look`, {}), box);
  if (!o || turn !== orphansTurn) return;
  if (o.result !== 'ok') { box.replaceChildren(el('p', 'callout warn', orphansCode(o.code))); return; }
  orphansPick(o);
}

/** The office's old sources with their snapshots, each with a tick (none ticked), in two sections — gone, no longer
 *  offsite (its own warning: the thing stays, no copy offsite afterwards) — and what deleting means */
function orphansPick(o) {
  const turn = ++orphansTurn;
  const box = el('div', 'bk-orphans');
  // a unit the page sends offsite again (not applied yet): its source goes on — never offered here (sourceTakenOver())
  o = { ...o, sources: (o.sources || []).filter((x) => !sourceTakenOver(x)) };
  if (!o.sources.length) {
    box.appendChild(el('p', '', T('setup.orphans.none')));
    Office.dialog({ title: orphansTitle(), body: box, buttons: [{ text: Office.t('common.close') }] });
    return;
  }
  box.appendChild(el('p', '', T('setup.orphans.intro')));
  const ticked = new Set();
  let d = null;
  const sync = () => {
    if (!d) return;
    d.buttons[1].textContent = T('setup.orphans.go', { n: ticked.size });
    d.buttons[1].disabled = !ticked.size || !Office.agent.running;
  };
  // newest copy older than this server's first backup run (state.first_run): the old server's copies — maybe the only ones
  // of what isn't back here yet (the review of 2026-12-09, L6): apart, said plainly. In doubt older, never this server's
  // own (the second review, N2): no run here yet (or an agent that doesn't say) → every copy; a copy without a time too;
  // a history longer than the engine keeps (first_run_all false) → older than its oldest run kept, said so
  const before = (x) => copyBeforeHere(x.newest);
  const beforeHead = state && state.first_run_all === false && firstRunHere() !== Infinity ? 'setup.orphans.before_head_kept' : 'setup.orphans.before_head';
  const part = (why, head, warn) => {
    const xs = o.sources.filter((x) => (why === 'before' ? before(x) : !before(x) && (x.why || 'gone') === why));
    if (!xs.length) return;
    box.appendChild(el('p', 'bk-orphans-head', T(head)));
    if (warn) box.appendChild(el('p', 'callout warn', T(warn)));
    const list = el('div', 'bk-orphans-list');
    xs.forEach((x) => {
      const line = T('setup.orphans.line', { snapshots: T('setup.orphans.snapshots', { n: x.snapshots }), when: kopiaWhen(x.newest), size: fmt.size(x.bytes) });
      const label = checkbox(oldUnit(x) || x.source, false,
        (v) => { if (v) ticked.add(x.source); else ticked.delete(x.source); sync(); }, line);
      label.title = x.source;
      list.appendChild(label);
    });
    box.appendChild(list);
  };
  part('before', beforeHead, 'setup.orphans.before_warn');
  part('gone', 'setup.orphans.gone_head', '');
  part('not_offsite', 'setup.orphans.offsite_head', 'setup.orphans.offsite_warn');
  box.appendChild(el('p', 'callout warn', T('setup.orphans.warn')));
  d = Office.dialog({
    title: orphansTitle(),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('setup.orphans.go', { n: 0 }), kind: 'danger', act: () => {
        if (!ticked.size || turn !== orphansTurn) return false;
        orphansDelete(o, [...ticked]);
        return true;
      } },
    ],
  });
  sync();
  d.buttons[0].focus();           // safe default: Enter cancels
}

/** Deletes the ticked ones for good, then says what went, what failed, what was no longer offered */
async function orphansDelete(o, sources) {
  const turn = ++orphansTurn;
  const box = el('div', 'bk-orphans');
  orphansWaitBox(box, 'setup.orphans.deleting');
  Office.dialog({ title: orphansTitle(), body: box, buttons: [{ text: Office.t('common.close') }],
    onClose: () => { if (turn === orphansTurn) orphansTurn++; } });
  const j = await Office.api.post(`${ID}.orphans_delete`, { sources, listed: String(o.started) });
  if (!j.ok && j.error && j.error.key === 'orphans_stale') {
    Office.toast(Office.errorText(j.error, ID));
    if (turn === orphansTurn) orphansDialog();
    return;
  }
  const r = await orphansAfter(turn, j, box);
  if (!r) return;
  if (r.deleted.length && setup.plan && setup.plan.kopia && Array.isArray(setup.plan.kopia.sources)) {
    // the engine took them out of the plan too (setup-plan.json): the page's copy the same way
    setup.plan.kopia.sources = setup.plan.kopia.sources.filter((x) => !r.deleted.includes(x.source));
  }
  const out = [];
  if (r.deleted.length) out.push(el('p', 'callout', T('setup.orphans.deleted', { n: r.deleted.length })));
  if (r.failed.length) out.push(el('p', 'callout warn', T('setup.orphans.failed', { n: r.failed.length })));
  if (r.refused.length) out.push(el('p', 'role', T('setup.orphans.refused', { n: r.refused.length })));
  if (!out.length) out.push(el('p', 'callout warn', orphansCode(r.code)));
  box.replaceChildren(...out);
  if (r.deleted.length) Office.toast(T('setup.orphans.deleted', { n: r.deleted.length }));
  if (page === 'setup' && setup.plan) renderSetup();
}

/** A setup message's level as a class of the desk's own: office.css styles `.hint` (one line, cut) — never the level bare */
const msgClass = (m) => 'bk-msg-' + String(m.level || 'info').replace(/[^a-z]/g, '');

/**
 * The setup's messages grouped (setup_get's `notes` beside `messages`, backupSetupNotes(): one entry per level and code
 * with an item per message; engine 2.39 codes every hint and warning); an answer without them: one entry per message
 */
const setupNotes = (o) => (o && Array.isArray(o.notes) ? o.notes
  : ((o && o.messages) || []).map((m) => ({ level: m.level, step: m.step, code: m.code, items: [{ text: m.text, params: m.params }] })));

/**
 * A coded message's params for T(): a count as a number (plurals), a partner's reason (`pwhy`) in the office's words,
 * the server named as the Team Lead's menu does (`host`, engine 2.34)
 */
function setupMsgParams(params) {
  const p = { ...(params && typeof params === 'object' && !Array.isArray(params) ? params : {}) };
  Object.keys(p).forEach((k) => { if (typeof p[k] === 'string' && /^\d{1,9}$/.test(p[k])) p[k] = Number(p[k]); });
  if (p.pwhy !== undefined) p.pwhy = Office.has(`${ID}.partner.why_short.${p.pwhy}`) ? T('partner.why_short.' + p.pwhy) : String(p.pwhy);
  p.host = Office.config.host || p.host || '';
  return p;
}

/**
 * The list items of one grouped setup message. A code the office knows: `setup.msg.<code>` per item; several items
 * under `setup.msg.<code>_group` ({n}) as one entry listing them (`<code>_item` each, else the full line) when the
 * group has such a heading, else a line each; `<code>_why` (what it means, what to do) once under the last line. A code
 * it doesn't know, or none: the engine's English text with its second lines — never lost.
 */
function setupNoteItems(g, withStep) {
  const head = (li) => { if (withStep) li.appendChild(el('span', 'bk-step', T('setup.step.' + (g.step || 'other')))); return li; };
  const items = Array.isArray(g.items) ? g.items : [];
  const key = 'setup.msg.' + g.code;
  if (!g.code || !Office.has(`${ID}.${key}`)) {
    return items.map((it) => {
      const li = head(el('li', msgClass(g)));
      li.appendChild(el('div', 'bk-msg-body', [it.text, ...(it.more || [])].filter(Boolean).join(' ')));
      return li;
    });
  }
  const lis = [];
  if (items.length > 1 && Office.has(`${ID}.${key}_group`)) {
    const li = head(el('li', msgClass(g)));
    const body = li.appendChild(el('div', 'bk-msg-body', T(key + '_group', { ...setupMsgParams(items[0].params), n: items.length })));
    const ul = body.appendChild(el('ul', 'bk-msg-items'));
    const itemKey = Office.has(`${ID}.${key}_item`) ? key + '_item' : key;
    items.forEach((it) => ul.appendChild(el('li', '', T(itemKey, setupMsgParams(it.params)))));
    lis.push(li);
  } else {
    items.forEach((it) => {
      const li = head(el('li', msgClass(g)));
      li.appendChild(el('div', 'bk-msg-body', T(key, setupMsgParams(it.params))));
      lis.push(li);
    });
  }
  if (lis.length && Office.has(`${ID}.${key}_why`)) {
    lis[lis.length - 1].lastChild.appendChild(el('div', 'bk-msg-why', T(key + '_why', setupMsgParams(items[0].params))));
  }
  return lis;
}

/** The plan failed before it could write one (engine messages, English): what went wrong and that «Neu planen» tries again */
function setupFailedCallout(st) {
  const p = el('p', 'callout warn', T('setup.bubble_failed', { n: Number(st.errors || 0) }));
  const errs = (st.messages || []).filter((m) => m && m.level === 'error' && m.text);
  if (errs.length) {
    const ul = el('ul', 'bk-msgs');
    // engine 2.54: an error with a code the office knows in its own words, else the engine's English text
    errs.forEach((m) => ul.appendChild(el('li', '', m.code && Office.has(`${ID}.setup.msg.${m.code}`) ? T('setup.msg.' + m.code, setupMsgParams(m.params)) : m.text)));
    p.appendChild(ul);
  }
  return p;
}

function setupMessages(notes) {
  const s = section(T('setup.messages'), T('setup.messages_sub'), { place: 'setup.messages' });
  const counts = { all: 0, error: 0, warn: 0 };
  notes.forEach((g) => {
    const n = (g.items || []).length;
    counts.all += n;
    if (counts[g.level] !== undefined) counts[g.level] += n;
  });
  const det = keepFold(el('details', 'bk-log'), 'messages', !!(counts.error || counts.warn));
  det.appendChild(el('summary', '', T('setup.messages_sum', { messages: nOf('messages', counts.all), errors: nOf('errors', counts.error), warnings: nOf('warnings', counts.warn) })));
  const ul = el('ul', 'bk-msgs');
  notes.forEach((g) => setupNoteItems(g, true).forEach((li) => ul.appendChild(li)));
  det.appendChild(ul);
  s.appendChild(det);
  return s;
}

// ------------------------------------------------------------------ desk
// ------------------------------------------------------------------ schedule
/** How long a run took lately (median of the last good runs), in seconds */
function typicalDuration() {
  const d = (state && state.history || []).filter((r) => r.finished && ['ok', 'warnings'].includes(r.result))
    .slice(0, 7).map((r) => r.finished - r.started).sort((a, b) => a - b);
  return d.length ? d[Math.floor(d.length / 2)] : 0;
}

/** When the nightly run starts: every night at a time, a cron expression of your own, or not at all */
async function scheduleDialog() {
  if (!(await Office.freshState(ID))) return;
  const sc = (state && state.schedule) || {};
  if (!sc.script) {
    Office.dialog({
      title: T('schedule.title'),
      body: T('schedule.no_settings'),
      buttons: [{ text: Office.t('common.close') }, { text: T('setup_open'), kind: '', act: () => { Office.go(`#/${ID}/setup`); } }],
    });
    return;
  }
  const daily = /^(\d{1,2}) (\d{1,2}) \* \* \*$/.exec((sc.custom || '').trim());
  let mode = sc.enabled ? (daily ? 'daily' : 'custom') : 'daily';
  const pad = (n) => String(n).padStart(2, '0');
  const time = el('input', 'input');
  time.type = 'time';
  time.value = daily ? `${pad(daily[2])}:${pad(daily[1])}` : '03:00';
  const cron = el('input', 'input mono');
  cron.value = sc.custom || '0 3 * * *';
  cron.spellcheck = false;
  const ends = el('small');
  const box = el('div', 'bk-schedule');
  box.appendChild(el('p', '', T('schedule.intro')));
  const option = (id, text, hint, extra) => {
    const label = el('label', 'check');
    const input = el('input');
    input.type = 'radio';
    input.name = 'bk-schedule';
    input.checked = mode === id;
    input.onchange = () => { mode = id; update(); };
    const span = el('span', '', text);
    if (hint) span.appendChild(el('small', '', hint));
    label.append(input, span);
    box.appendChild(label);
    if (extra) { extra.classList.add('bk-schedule-field'); box.appendChild(extra); }
  };
  const took = typicalDuration();
  const dailyField = el('div');
  dailyField.append(time, ends);
  option('daily', T('schedule.daily'), null, dailyField);
  const cronField = el('div');
  const examples = el('span', 'chip', T('schedule.examples'));
  examples.dataset.tip = T('schedule.examples_tip');
  cronField.append(cron, examples);
  option('custom', T('schedule.custom'), T('schedule.custom_hint'), cronField);
  option('off', T('schedule.off'), T('schedule.off_hint'));
  const update = () => {
    time.disabled = mode !== 'daily';
    cron.disabled = mode !== 'custom';
    ends.textContent = '';
    if (took && mode === 'daily' && /^\d\d:\d\d$/.test(time.value)) {
      const [h, m] = time.value.split(':').map(Number);
      const end = new Date(2000, 0, 1, h, m).getTime() / 1000 + took;
      ends.textContent = T('schedule.duration', { duration: dur(took), end: fmt.time(end) });
    }
  };
  time.oninput = update;
  update();
  Office.dialog({
    title: T('schedule.title'),
    body: box,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('schedule.save'), kind: '', act: async () => {
        let expr = '';
        if (mode === 'daily') {
          if (!/^\d\d:\d\d$/.test(time.value)) { Office.toast(T('schedule.need_time'), true); return false; }
          const [h, m] = time.value.split(':').map(Number);
          expr = `${m} ${h} * * *`;
        } else if (mode === 'custom') {
          expr = cron.value.trim();
        }
        const j = await Office.api.post(`${ID}.schedule`, { cron: expr });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return false; }
        if (j.state) state = j.state;
        if (!j.live) Office.toast(T('schedule.not_live'), true);
        else Office.toast(expr ? T('schedule.saved_on', { when: fmt.cron(expr) }) : T('schedule.saved_off'));
        if (view && page === 'main') render();
        else if (view && page === 'setup') renderSetup();        // «no backup is scheduled» and «only the schedule is missing» go
        return true;
      } },
    ],
  });
}

// ------------------------------------------------------------------ let go
/**
 * His part of the let-go dialog (core.js Office.fireDialog → the desk's letGo): one tick «Also clear away what he kept
 * here», off by default. Ticked, he looks first (backup.letgo_look: which packages go to Ms. Dustdevil's storeroom, how
 * many of his own snapshots go and what that frees, what stays) and «Let go» becomes «Let go and clear away» — only
 * once that look is shown, never while the engine is busy. The clearing runs before he is let go, as a job of the
 * host's atd (backup.letgo_clear {confirm: true} starts it; the dialog follows its job file, api part «letgo-job», and
 * says how far it got); he is let go when it ends, whatever came of it, and then a dialog says what was done.
 */
const LETGO_POLL = 2000;            // ms between looks at the job file
const LETGO_QUIET = 60000;          // ms without a new heartbeat: the agent is asked whether the job still lives
const LETGO_ENDED = ['done', 'refused', 'failed', 'interrupted'];
let letGoClock = { wait: (ms) => new Promise((r) => setTimeout(r, ms)), now: () => Date.now() };     // the tests' own
function letGoPart(box) {
  const wrap = el('div', 'bk-letgo');
  const label = el('label', 'check');
  const cb = el('input');
  cb.type = 'checkbox';
  cb.disabled = !Office.agent.running;
  const text = el('span', '', T('letgo.tick'));
  text.appendChild(el('small', '', T('letgo.tick_hint')));
  label.append(cb, text);
  const more = el('div', 'bk-letgo-more');
  more.hidden = true;
  wrap.append(label, more);
  box.appendChild(wrap);
  let look = null;
  let button = null;
  let asked = 0;
  let cleared = null;
  const sync = () => {
    if (!button) return;
    button.textContent = cb.checked ? T('letgo.button') : Office.t('office.fire');
    button.disabled = cb.checked && !(look && !look.busy);      // the look first: he clears only what he showed
  };
  cb.onchange = async () => {
    const mine = ++asked;
    look = null;
    more.hidden = !cb.checked;
    sync();
    if (!cb.checked) return;
    more.replaceChildren(el('p', 'role', T('letgo.looking')));
    const j = await Office.api.post(`${ID}.letgo_look`, {});
    if (mine !== asked || !cb.checked) return;
    more.replaceChildren(...letGoLines(j).map(([cls, line]) => el('p', cls, line)));
    if (j.ok && !j.busy) look = j;
    else { cb.checked = false; cb.disabled = !!(j.ok && j.busy); }    // busy: said, the tick waits for another time
    sync();
  };
  const progress = (v) => more.replaceChildren(el('p', 'callout running', T('letgo.clearing', { moved: Number(v.moved) || 0, deleted: Number(v.deleted) || 0 })));
  const clearAway = async () => {
    cb.disabled = true;
    progress({});
    const j = await Office.api.post(`${ID}.letgo_clear`, { confirm: true });
    return j.ok ? letGoWait(j.id, j.job, progress) : j;
  };
  return {
    bind(b) { button = b; sync(); },
    async before() {
      if (!cb.checked || !look) return null;
      cleared = cleared || clearAway();      // once, even if «Let go» is pressed again
      return cleared;
    },
    done: letGoDone,
  };
}

/**
 * Follows the clearing's job until it ends: the job file every LETGO_POLL (slower while asks fail, Office.pollDelay); when
 * its heartbeat stood still for LETGO_QUIET the agent is asked whether the job still lives (backup.letgo_job — a gone one
 * comes back interrupted). The answer in the shape letGoDone() takes.
 */
async function letGoWait(id, job, show) {
  let fails = 0;
  let beat = null;
  let since = letGoClock.now();
  for (;;) {
    if (job && job.id === id) {
      if (LETGO_ENDED.includes(job.result)) return letGoResult(job);
      if (job.heartbeat !== beat) { beat = job.heartbeat; since = letGoClock.now(); }
      show(job);
    }
    await letGoClock.wait(Office.pollDelay(LETGO_POLL, fails));
    let j = await Office.api.get({ a: 'part', desk: ID, part: 'letgo-job' });
    fails = j.ok ? 0 : fails + 1;
    if (j.ok && j.part && j.part.id === id && !LETGO_ENDED.includes(j.part.result) && j.part.heartbeat === beat
        && letGoClock.now() - since >= LETGO_QUIET) {
      since = letGoClock.now();
      const a = await Office.api.post(`${ID}.letgo_job`, { id });
      if (a.ok && a.job) j = { ok: true, part: a.job };
    }
    if (j.ok && j.part) job = j.part;
  }
}

/** The ended job as letGoDone() takes it: done — what was done; refused — why; failed or interrupted — what was done until then */
function letGoResult(job) {
  if (job.result === 'refused') return { ok: false, error: { key: job.reason || 'internal', params: job.reason_params || {} } };
  return { ok: true, moved: job.moved, deleted: job.deleted, failed: job.failed || [], failed_n: job.failed_n, kept: job.kept, place_asleep: job.place_asleep,
    journal: job.journal, broken: job.result !== 'done' ? job.result : null };
}

/** What the look says, line by line ([class, text]) */
function letGoLines(j) {
  if (!j.ok) return [['callout warn', Office.errorText(j.error, ID)]];
  if (j.busy) return [['callout warn', T('letgo.busy', { why: Office.errorText({ key: j.busy }, ID) })]];
  const out = [];
  const pk = j.packages || {};
  const names = pk.names || [];
  if (pk.asleep) out.push(['', T('letgo.packages_asleep')]);
  else if (pk.n) out.push(['', T('letgo.packages', { n: Number(pk.n), names: names.join(', ') + (pk.n > names.length ? ', …' : '') })]);
  else out.push(['', T('letgo.packages_none')]);
  const sn = j.snapshots || {};
  if (sn.n) {
    out.push(['', T('letgo.snaps', { n: Number(sn.n), size: fmt.size(sn.bytes || 0) })]);
    if (sn.unknown) out.push(['role', T('letgo.snaps_unknown', { n: Number(sn.unknown) })]);
  } else out.push(['', T('letgo.snaps_none')]);
  if (sn.held || sn.asleep) out.push(['role', T('letgo.snaps_kept', { n: (sn.held || 0) + (sn.asleep || 0) })]);
  // (his schedule goes once he is let go — agent/lib/letgo.php — so no warning about new packages; his settings staying
  // is his fire_note's, the copies staying the dialog's own line)
  out.push(['role', T('letgo.not_others')], ['callout', T('letgo.remote')]);
  return out;
}

/** After he was let go: what the clearing did (or why it didn't) */
function letGoDone(j) {
  const box = el('div');
  letGoDoneLines(j).forEach(([cls, line]) => box.appendChild(el('p', cls, line)));
  if (j.ok && (j.failed || []).length) {
    const ul = el('ul', 'shortlist');
    j.failed.forEach((f) => ul.appendChild(el('li', 'error', `${f.what}: ${Office.errorText({ key: f.key, params: f.params || {} }, f.desk || ID)}`)));
    box.appendChild(ul);
  }
  Office.dialog({ title: T('letgo.done_title'), body: box });
}

function letGoDoneLines(j) {
  if (!j.ok) return [['callout warn', T('letgo.failed', { error: Office.errorText(j.error, ID) })]];
  const out = [];
  if (j.moved) out.push(['', T('letgo.done_moved', { n: Number(j.moved) })]);
  if (j.deleted) out.push(['', T('letgo.done_deleted', { n: Number(j.deleted) })]);
  if (j.broken) out.push(['callout warn', T('letgo.done_broken')]);
  if (!j.moved && !j.deleted && !j.failed_n && !j.broken) out.push(['', T('letgo.done_none')]);
  if (j.place_asleep) out.push(['role', T('letgo.packages_asleep')]);
  if (j.failed_n) out.push(['callout warn', T('letgo.done_failed', { n: Number(j.failed_n) })]);
  out.push(['role', T('letgo.done_journal', { file: j.journal })]);
  return out;
}

// ------------------------------------------------------------------ the backup targets (2.0.0: «Targets», the USB wizard)
/*
 * Where the copies go: «main» (settings.ini [kopia] - the KopiaUI's repository) and the extra targets of targets.ini
 * (his state's `targets`, the agent's backupTargetsState(): files and device links only). One row each wherever they are
 * shown - the setup's step «Targets», the overview's tile and its section -, worst first. The USB wizard: the disks
 * (backup.target_disks), the verdict, the mode, what will be formatted, the formatting (target_format, polled through
 * target_format_job) and straight on to the Consultant's repository for that very target (#/advisor/repo/<id>): a target
 * left without its repository (no_repo) makes the engine warn at every run.
 */
/** A target's label words: what it is and how the copies lie there (targets.kind.<…>) */
const targetKind = (t) => (t.kind === 'usb' ? (t.mode === 'files' ? 'usb_files' : 'usb_kopia') : ['s3', 'folder'].includes(t.kind) ? t.kind : 'main');
/** The extra targets as his state has them (an older agent's state: none) */
const extraTargets = () => (state && Array.isArray(state.targets) ? state.targets : []).filter((t) => t && typeof t.id === 'string' && /^[0-9a-f]{8}$/.test(t.id));
/** The Kopia targets that take copies: whole, or waiting for their repository (a share set to Kopia stays local until it
 *  has one - the engine's copies_any() then counts it) */
const kopiaTargets = () => extraTargets().filter((t) => t.mode === 'kopia' && (t.ok !== false || t.problem === 'no_repo'));
/** Every extra target that takes copies: those, and the whole USB disks of plain files (the engine: the same units, no Kopia) */
const copyTargets = () => [...kopiaTargets(), ...extraTargets().filter((t) => t.mode === 'files' && t.ok !== false)];
/**
 * Something takes copies (review B2): «main» switched on in the draft, or an extra target of either mode - a server with a
 * USB disk alone backs its shares, apps and VMs up to it (setup.sh kopia_copies(), the engine's copies_any()). The gates of
 * the level «local + Kopia» go by this; what is Kopia's own (its retention, its compression) by kopiaRepos(), what is
 * «main»'s alone (its container, its policies, old sources) by the switch
 */
const kopiaCopies = () => dget('kopia|enabled') === 'yes' || copyTargets().length > 0;
/** … and one of them is a Kopia repository: without one nothing of Kopia's own settings is shown */
const kopiaRepos = () => dget('kopia|enabled') === 'yes' || kopiaTargets().length > 0;
/** Every target that takes copies is a USB disk, «main» too while it is on (as set in the draft, else as saved). One not told yet: no */
function onlyUsb() {
  const main = setup.draft ? dget('kopia|enabled') === 'yes' : !!(state && state.settings && state.settings.kopia_enabled);
  const levels = [...(main ? [mainLevel()] : []), ...copyTargets().map((t) => t.level)];
  return levels.length > 0 && levels.every((l) => l === 'usb');
}
/** The run going on has its Kopia part behind it (every planned source done) → {kopia, started: when the last one was done}, as the history has it, or null */
function mainRunDone() {
  const st = live() ? status() : null;
  const k = st && st.mode === 'backup' && st.kopia;
  const done = k && Array.isArray(k.done) ? k.done : [];
  const at = Math.max(0, ...done.map((x) => Number(x.finished) || 0));
  return at && !k.current && done.length >= (k.planned || []).length && !(k.skipped || []).length ? { kopia: done, started: at, finished: at } : null;
}
/** «main»'s last copy: the newest backup run that got as far as Kopia → {finished, result} or null */
function mainLast() {
  const r = mainRunDone() || ((state && state.history) || []).find((x) => (x.kopia || []).length);
  if (!r) return null;
  const ok = r.kopia.filter((x) => x.ok).length;
  // stopped in the middle (kopia_open: planned, never reached): what went before it is no copy of this run - never «up to date»
  if (r.kopia_open) return { finished: r.finished || r.started, result: 'aborted' };
  return { finished: r.finished || r.started, result: ok === r.kopia.length ? 'ok' : ok ? 'warnings' : 'failed' };
}

/**
 * Every target as a row, pure (no DOM), worst first: {id ('main' or the 8 hex), name, kind (targets.kind.<kind>), level
 * (usb | offsite | local), last {finished, result, first_done} | null, now: reading | writing | first | plugged |
 * unplugged | '' (what is going on with it), problem: no_repo | invalid | files_later (this office writes no
 * unencrypted copies yet) | held | stuck | away (its storage did not answer in the last run) | '' , full (fullNow(): no room), current (its last copy is
 * from the newest backup run and went, all of it), rank (0 problem, 1 never a copy, 2 not current, 3 current), t (the state's row)}
 */
function targetRows() {
  const st = status();
  const running = live() && st && st.mode === 'backup' ? st : null;
  const newest = lastRun();
  const since = newest ? newest.started || 0 : 0;
  const isCurrent = (last) => !!last && ['ok', 'warnings'].includes(last.result) && (last.finished || 0) >= since;
  const rank = (r) => (r.problem || r.full ? 0 : !r.last ? 1 : !r.current ? 2 : 3);
  const rows = [];
  if (state && state.settings && state.settings.kopia_enabled) {
    const last = mainLast();
    const stuck = kopiaStuck();
    // the storage did not answer in the last run (state/kopia-reach.json): the sources done before it went don't make it up to date
    const away = kopiaAway();
    const r = { id: 'main', name: T('targets.main'), kind: 'main', level: mainLevel() || 'unknown', last, current: isCurrent(last) && !away,
      now: running && running.kopia && running.kopia.current ? 'writing' : '', problem: state.kopia_held ? 'held' : stuck ? 'stuck' : away ? 'away' : '',
      since: stuck ? stuck.since : away || null, t: null };
    rows.push({ ...r, rank: rank(r) });
  }
  extraTargets().forEach((t) => {
    const last = t.last && typeof t.last === 'object' && t.last.finished ? t.last : null;
    const rt = running && Array.isArray(running.targets) ? running.targets.find((x) => x && x.id === t.id) : null;
    const usb = t.kind === 'usb';
    const now = t.reading ? 'reading' : rt && rt.result === 'running' ? (isFirstCopy(rt) ? 'first' : 'writing')
      : usb && t.present === true ? 'plugged' : usb && t.present === false ? 'unplugged' : '';
    const full = fullNow(t.id);
    const r = { id: t.id, name: t.name || t.id, kind: targetKind(t), full, level: ['usb', 'offsite', 'local'].includes(t.level) ? t.level : 'local', last,
      current: isCurrent(last) && !full, now, problem: t.ok === false ? (['no_repo', 'files_later'].includes(t.problem) ? t.problem : 'invalid')
        : last && last.why === 'unreachable' && !rt ? 'away' : '',
      since: now === 'unplugged' && t.disk && t.disk.absent_since ? t.disk.absent_since : null, t };
    rows.push({ ...r, rank: rank(r) });
  });
  return rows.map((r, i) => ({ r, i })).sort((a, b) => a.r.rank - b.r.rank || a.i - b.i).map((x) => x.r);
}

/** A target's state in words (the row's chip, the tile's line): what goes on with it, else its last copy */
function targetNowText(r) {
  if (r.now) return T('targets.state.' + r.now) + (r.now === 'unplugged' && r.since ? ' · ' + T('targets.since', { when: fmt.date(r.since) }) : '');
  return '';
}
function targetLastText(r) {
  if (!r.last) return T('targets.last_none');
  const when = fmt.relative(r.last.finished);
  if (r.full && r.full.nothing) return T('targets.last_tried', { when });
  if (r.last.result === 'skipped') return T('targets.last_skipped', { when });        // review K9: a try that wrote nothing is no «last copy»
  return r.last.result === 'ok' ? T('targets.last', { when }) : T('targets.last_result', { when, result: T('result.' + r.last.result) });
}
function targetProblemText(r) {
  if (!r.problem) return '';
  if (r.problem === 'stuck') return T('stat.kopia_stuck', { when: fmt.date(r.since) });
  if (r.problem === 'held') return T('stat.kopia_held');
  if (r.problem === 'away') return r.since ? T('stat.offsite_unreachable_since', { when: fmt.date(r.since) }) : T('targets.problem.away');
  if (r.problem === 'files_later') return T('targets.problem.files_later');
  return T('targets.problem.' + r.problem);
}
const TARGET_NOW_CHIP = { reading: 'warn', writing: 'accent', first: 'accent', plugged: 'ok', unplugged: '' };

/**
 * One target as a row: its name, what it is (label), its level, its last copy, what goes on with it; in the setup
 * (opts.setup) its actions - «Remove target…», the repository it still needs, the first copy
 */
function targetRowNode(r, opts = {}) {
  const row = Office.place('target:' + r.id, el('div', 'row nocheck bk-target'));
  const main = el('div', 'row-main');
  main.appendChild(el('div', 'row-name text', r.name));
  const meta = el('div', 'row-meta');
  meta.appendChild(chip(T('targets.kind.' + r.kind), 'accent', T('targets.kind_tip.' + r.kind)));
  meta.appendChild(chip(T('targets.level.' + r.level), r.level === 'local' ? 'warn' : r.level === 'unknown' ? '' : 'ok', T('targets.level_tip.' + r.level)));
  if (r.now) meta.appendChild(chip(targetNowText(r), TARGET_NOW_CHIP[r.now] || '', r.now === 'reading' ? T('targets.state.reading_tip') : ''));
  if (r.problem) meta.appendChild(chip(targetProblemText(r), 'danger'));
  else if (r.full) meta.appendChild(chip(T('targets.full.chip'), 'danger'));
  else if (r.last && !['ok', 'warnings'].includes(r.last.result)) meta.appendChild(chip(T('result.' + r.last.result), RESULT_CHIP[r.last.result] || 'warn'));
  meta.appendChild(el('span', '', targetLastText(r)));
  if (r.t && r.t.label) meta.appendChild(el('span', 'mono', r.t.label));
  // an unencrypted disk: which unit's newest state lies furthest back (or has none yet)
  const f = r.t && r.t.files && typeof r.t.files === 'object' ? r.t.files : null;
  if (f && f.oldest_unit) meta.appendChild(el('span', '', f.oldest_copy ? T('targets.oldest', { unit: filesUnit(f.oldest_unit), when: fmt.date(f.oldest_copy) }) : T('targets.oldest_none', { unit: filesUnit(f.oldest_unit) })));
  main.appendChild(meta);
  // no room (K24): since when, how much was free, what has no copy there - and the way out
  if (r.full) main.appendChild(el('div', 'row-meta bk-target-held bk-target-full', `${fullText(r.full)}. ${T(f || (r.t && r.t.mode === 'files') ? 'files_way' : 'targets.full.way')}`));
  // … and what its last backup left without a new state until someone says «That's intended…»
  (f && Array.isArray(f.held) ? f.held : []).forEach((h) => {
    const line = el('div', 'row-meta bk-target-held');
    line.appendChild(el('span', '', T('targets.held.' + (['empty', 'gone', 'disk_missing'].includes(h.code) ? h.code : 'empty'), { unit: filesUnit(h.unit), value: h.code === 'disk_missing' ? String(h.value).split(',').join(', ') : h.value })));
    (Array.isArray(h.keys) ? h.keys : []).forEach((key) => {
      const b = button(h.keys.length > 1 ? `${T('parts.accept')} (${key.replace(/^base:/, '')})` : T('parts.accept'), 'small plain', () => filesMeant(r.id, key));
      b.disabled = !canAct() || live();
      line.appendChild(b);
    });
    main.appendChild(line);
  });
  // review M1/W5: the last reading of its marker found another server's mark (a new USB stick here, or taken over), either mode: the user
  // decides - at Mr. Restori, or by removing it. `other` kept until the marker is read again; an agent before it: the last step's why
  const t = r.t || {};
  const other = typeof t.other === 'string' || t.other === null ? t.other : (r.last && r.last.why === 'other_server' ? '' : null);
  if (typeof other === 'string' && t.kind === 'usb') {
    const line = el('div', 'row-meta bk-target-held');
    // review K9: named as Mr. Restori names it; round 4 (W4): a server of this one's name (a new USB stick here) is never «another» that took it over
    line.appendChild(el('span', '', other ? T(t.other_same === true ? 'targets.other_server_same' : 'targets.other_server_named', { server: other }) : T('targets.other_server')));
    const a = el('a', 'btn small plain', T('targets.other_server_go'));
    a.href = '#/restore/usb';
    line.appendChild(a);
    main.appendChild(line);
  }
  if (f) filesRowLines(r, f, !!opts.setup).forEach((n) => main.appendChild(n));
  if (f && opts.setup) filesRowSetup(r, f).forEach((n) => main.appendChild(n));
  row.appendChild(main);
  if (!opts.setup || r.id === 'main') return row;
  const acts = el('div', 'bk-target-acts');
  if (r.problem === 'no_repo') {
    const a = el('a', 'btn small', T('targets.repo'));
    // the Consultant not hired yet: the way to the team lead, who hires him (as twDone() says it)
    const adv = Office.desks.get('advisor');
    a.href = adv && adv.hired ? `#/advisor/repo/${r.id}` : '#/caretaker';
    if (!adv || !adv.hired) a.title = T('tw.repo_no_advisor');
    acts.appendChild(a);
  } else if (!r.problem && !r.last && !r.now.match(/^(writing|first|reading)$/)) {
    const go = button(T('targets.first'), 'small', () => startRun('backup'));
    go.disabled = !canAct() || live() || restoring();
    go.title = T('targets.first_or');
    acts.appendChild(go);
  }
  const rm = button(T('targets.remove') + ' …', 'small plain', () => targetRemove(r.id));
  rm.disabled = !canAct() || live() || ['writing', 'first', 'reading'].includes(r.now);
  acts.appendChild(rm);
  row.appendChild(acts);
  return row;
}

/** A unit of an unencrypted disk in words: «Share Fotos», «App nextcloud», «VM Windows 11», «Flash» */
function filesUnit(dir) {
  const [kind, ...rest] = String(dir || '').split('/');
  const k = { Shares: 'share', Apps: 'app', VMs: 'vm', Flash: 'flash' }[kind];
  return k ? T('targets.unit.' + k, { name: rest.join('/') }) : String(dir || '');
}

/** Whose states lie in a unit's folder: its own - or, after a rename, those of the app or VM called `former` before */
const filesOwner = (u) => filesUnit(u.former ? u.dir.split('/')[0] + '/' + u.former : u.dir);
/** Units whose states can be deleted here: nobody backs them up any more, or they are a renamed app's or VM's earlier ones - not while that name is backed up, too */
const filesGone = (u) => (!u.current || (!!u.former && !u.former_on)) && u.states > 0;

/** Why a unit got no new state on an unencrypted disk, in words (the engine's codes); one without words of its own, or whose value is missing: see the log */
function filesWhy(code, value) {
  const raw = Office.strings[`${ID}.files_why.${code}`];
  const v = code === 'disk_missing' ? String(value || '').split(',').join(', ') : String(value || '');
  return typeof raw !== 'string' || (raw.includes('{value}') && !v) ? T('files_why.other') : T('files_why.' + code, { value: v });
}

const filesUnits = (f) => (f && Array.isArray(f.units) ? f.units : []).filter((u) => u && typeof u.dir === 'string');
const FILES_LINES = 5;          // so many lines of one kind under a target, the rest counted

/** An unencrypted disk's row: what its last backup could not copy and why, a loss nobody has confirmed («That's right…»), states being deleted. In the setup a renamed unit stands below, with its «Delete states…» */
function filesRowLines(r, f, setup = false) {
  const out = [];
  const line = (text, btn) => {
    const l = el('div', 'row-meta bk-target-held');
    l.appendChild(el('span', '', text));
    if (btn) l.appendChild(btn);
    out.push(l);
    return l;
  };
  filesUnits(f).filter((u) => u.suspect).forEach((u) => {
    const b = button(T('targets.right') + '…', 'small plain', () => filesRight(r.id, u.dir));
    b.disabled = !canAct() || (!!f.forget && f.forget.state === 'running' && f.forget.unit === u.dir);
    // more than half still missing comes before «was missing» (review 5 F1), as in the head (filesItem())
    line(T(u.suspect.back ? 'targets.suspect_back' : u.suspect.half ? 'targets.suspect' : u.suspect.again ? 'targets.suspect_again' : 'targets.suspect_part', { unit: filesUnit(u.dir) }), b).classList.add('bk-target-suspect');
  });
  // taken over, and nobody has said how long its states stay (2.0.4): no run deletes one there - the numbers stand in the setup's row
  if (f.keep_ask) {
    let go = null;
    if (!setup) { go = el('a', 'btn small plain', T('targets.keep_set')); go.href = '#/backup/setup'; }
    line(T('targets.keep_ask'), go);
  }
  const asked = new Set((Array.isArray(f.held) ? f.held : []).map((h) => h.unit));
  const why = filesUnits(f).filter((u) => u.last && !asked.has(u.dir) && !(setup && u.former && filesGone(u) && u.last.code === 'other_name'));
  why.slice(0, FILES_LINES).forEach((u) => line(T('targets.held.other', { unit: filesUnit(u.dir), why: filesWhy(u.last.code, u.last.value) })));
  if (why.length > FILES_LINES) line(T('targets.held.more', { n: why.length - FILES_LINES }));
  if (f.forget && f.forget.state === 'running') {
    const u = filesUnits(f).find((x) => x.dir === f.forget.unit);
    const name = u ? filesOwner(u) : filesUnit(f.forget.unit);
    const l = line(T('targets.forget_running', { unit: name }));
    l.prepend(el('span', 'spin'));
    filesForgetWatch(r.id, f.forget.unit, f.forget.started || 0, name);
  } else if (f.forget && f.forget.state === 'failed') {
    const u = filesUnits(f).find((x) => x.dir === f.forget.unit && filesGone(x));
    if (u) line(filesForgetFailed(filesOwner(u), f.forget.why));
  }
  return out;
}

const keepDraft = new Map();          // a target's retention while it is typed: a page drawn anew keeps it
const VM_COPIES = 2;                  // full copies of each VM when nobody chose (the engine's UB_TGT_KEEP_VMS)

/** A VM's disks as they lie here, in bytes, null when the setup's plan doesn't have it */
const vmBytes = (name) => { const x = (setup.model ? setup.model.vms : []).find((v) => v.name === name); return x && x.v && x.v.bytes > 0 ? x.v.bytes : null; };
/** What n full copies of these VMs take on a disk at the fullest moment: one VM at a time, its oldest copy goes once its new one is complete */
const vmsNeed = (n, sum, largest) => n * sum + largest;

/**
 * What one copy of every VM of an unencrypted disk takes: {sum, largest, lies, rough, unknown} - as the engine measured it there, for
 * a VM without a copy on it as its disks lie here (`rough`); before the first backup the setup's VMs that go offsite. null: no VM
 */
function filesVms(f) {
  const v = f.vms && typeof f.vms === 'object' ? f.vms : { n: 0, sum: 0, largest: 0, lies: 0, measured: true };
  const out = { sum: v.sum || 0, largest: v.largest || 0, lies: v.lies || 0, rough: v.n > 0 && !v.measured, unknown: 0 };
  const units = filesUnits(f).filter((u) => u.current);
  const names = units.length ? units.filter((u) => u.dir.startsWith('VMs/') && (!u.states || u.former)).map((u) => u.dir.slice(4))
    : (setup.model ? setup.model.vms : []).filter((x) => levelOf('vm:' + x.name) === 2).map((x) => x.name);
  names.forEach((name) => {
    const b = vmBytes(name);
    if (b === null) { out.unknown++; return; }
    out.sum += b;
    out.largest = Math.max(out.largest, b);
    out.rough = true;
  });
  return out.sum || out.unknown ? out : null;
}

/** The lines under the number of VM copies: what so many take, what the disk has for them, whether that is enough */
function filesVmsLines(f, n) {
  const v = filesVms(f);
  if (!v) return [];
  const out = [];
  if (v.sum) {
    const need = vmsNeed(n, v.sum, v.largest);
    const has = (f.free || 0) + v.lies;
    out.push(el('small', '', [T('targets.vms_need', { n, need: fmt.size(need), has: Number.isFinite(f.free) ? fmt.size(has) : '?' }), v.unknown ? T('targets.vms_unknown', { n: v.unknown }) : '', v.rough ? T('targets.vms_rough') : ''].filter(Boolean).join(' ')));
    if (Number.isFinite(f.free) && need > has) out.push(el('small', 'bk-target-short', T('targets.vms_short', { miss: fmt.size(need - has) })));
  }
  return out;
}

/** An unencrypted disk in the setup: its retention as three numbers and the full copies of each VM, large files that change every time, the units nobody backs up any more («Delete states…»), each unit's states */
function filesRowSetup(r, f) {
  const out = [];
  const keep = [...(Array.isArray(f.keep) && f.keep.length === 3 ? f.keep : [7, 4, 6]), f.keep_vms > 0 ? f.keep_vms : VM_COPIES];
  const draft = keepDraft.get(r.id) || keep.map(String);
  const form = el('div', 'bk-target-keep');
  const save = button(T(f.keep_ask ? 'targets.keep_set' : 'targets.keep_save'), 'small', () => filesKeep(r.id, draft));
  const okAt = (i) => /^\d{1,3}$/.test(draft[i]) && Number(draft[i]) >= (i === 0 || i === 3 ? 1 : 0);
  const good = () => draft.every((v, i) => okAt(i));
  const room = el('div', 'bk-target-room');
  const sync = () => {
    const changed = draft.some((v, i) => v !== String(keep[i]));
    if (changed) keepDraft.set(r.id, draft); else keepDraft.delete(r.id);
    save.hidden = !changed && !f.keep_ask;          // taken over: the numbers as they are can be said too
    save.disabled = !good() || !canAct();
    if (okAt(3)) room.replaceChildren(...filesVmsLines(f, Number(draft[3])));
  };
  const field = (k, i) => {
    const input = el('input', 'input small');
    input.inputMode = 'numeric';
    input.value = draft[i];
    input.setAttribute('aria-label', T('targets.keep_' + k));
    input.oninput = () => {
      draft[i] = input.value.trim();
      input.classList.toggle('bad', !okAt(i));
      sync();
    };
    const l = el('label', '');
    l.append(input, ' ', T('targets.keep_' + k));
    return l;
  };
  form.append(el('strong', '', T('targets.keep')), ...['days', 'weeks', 'months'].map(field), el('small', '', T('targets.keep_hint')),
    field('vms', 3), save, room, el('small', '', T('targets.vms_why')));
  sync();
  out.push(form);

  const big = (Array.isArray(f.big) ? f.big : []).filter((b) => b && b.path);
  big.slice(0, FILES_LINES).forEach((b) => out.push(el('div', 'row-meta bk-target-held bk-target-big', T('targets.big', { file: b.path, share: b.share, size: fmt.size(b.size), n: b.n }))));
  if (big.length > FILES_LINES) out.push(el('div', 'row-meta bk-target-held', T('targets.big_more', { n: big.length - FILES_LINES })));

  const running = !!(f.forget && f.forget.state === 'running');
  filesUnits(f).filter(filesGone).forEach((u) => {
    const l = el('div', 'row-meta bk-target-held bk-target-gone');
    l.appendChild(el('span', '', T(u.former ? 'targets.former' : 'targets.gone', { unit: filesUnit(u.dir), old: filesOwner(u), n: u.states, when: u.newest ? fmt.date(u.newest) : '?' })));
    const b = button(T('targets.forget') + '…', 'small plain', () => filesForget(r.id, u.dir));
    b.disabled = !canAct() || live() || restoring() || running || !(r.t && r.t.present) || ['writing', 'first', 'reading'].includes(r.now);
    if (r.t && !r.t.present) b.title = T('targets.forget_absent');
    l.appendChild(b);
    out.push(l);
  });

  const units = filesUnits(f).filter((u) => u.current);
  if (units.length) {
    const det = keepFold(el('details', 'bk-target-states'), 'states:' + r.id, false);
    det.appendChild(el('summary', '', T('targets.states_head', { n: units.length })));
    const ul = el('ul');
    units.forEach((u) => {
      const li = el('li');
      li.append(el('strong', '', filesUnit(u.dir)), ' ', el('span', '', u.states && !u.former ? T('targets.states_of', { n: u.states, when: u.newest ? fmt.date(u.newest) : '?' }) : T('targets.states_none')));
      if (u.former) { ul.appendChild(li); return; }          // what lies there is another one's
      if (u.live) li.append(' ', chip(T('targets.states_live'), 'warn', T('targets.states_live_tip')));
      if (u.missed) li.append(' ', chip(T('targets.states_missed', { n: u.missed }), 'warn', T('targets.states_missed_tip')));
      ul.appendChild(li);
    });
    det.appendChild(ul);
    out.push(det);
  }
  return out;
}

/** The files part of one extra target as the page has it now, null when it is gone or encrypted */
const filesOf = (id) => ((x) => (x && x.files && typeof x.files === 'object' ? x.files : null))(extraTargets().find((x) => x.id === id));
/** An action's answer about the targets: kept, its refusal said; a page that was out of date looks again */
function filesAnswer(j) {
  if (!j.ok) {
    Office.toast(Office.errorText(j.error, ID), true);
    if (j.error && j.error.key === 'target_stale') load(true);
    return false;
  }
  if (state && Array.isArray(j.targets)) state.targets = j.targets;
  return true;
}

/** The numbers saved: they count from the next backup on */
async function filesKeep(id, d = keepDraft.get(id)) {
  if (!d) return;
  const [days, weeks, months, vms] = d.map(Number);
  if (filesAnswer(await Office.api.post(`${ID}.target_keep`, { id, days, weeks, months, vms }))) {
    keepDraft.delete(id);
    Office.toast(T('targets.keep_saved'));
    renderAny();
  }
}

/** «That's right…»: every loss nobody has confirmed, in one pair of numbers (before the oldest one, now), asked once more - after it the older states go with the retention again */
async function filesRight(id, unit) {
  if (!(await Office.freshState(ID))) return;
  const u = filesUnits(filesOf(id)).find((x) => x.dir === unit);
  if (!u || !u.suspect) { renderAny(); return; }
  const s = u.suspect;
  const body = el('div');
  if (s.files && s.bytes) body.appendChild(el('p', '', T('targets.right_numbers', { was: fmt.number(s.files[0]), was_size: fmt.size(s.bytes[0]), now: fmt.number(s.files[1]), now_size: fmt.size(s.bytes[1]) })));
  body.appendChild(el('p', '', T('targets.right_text')));
  const d = Office.dialog({
    title: T('targets.right_title', { unit: filesUnit(unit) }),
    body,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('targets.right_go'), kind: 'danger', act: async () => {
        if (filesAnswer(await Office.api.post(`${ID}.target_confirm`, { id, unit, from: s.from, seq: s.seq }))) Office.toast(T('targets.right_done'));
        renderAny();
        return true;
      } },
    ],
  });
  d.buttons[0].focus();           // safe default: Enter cancels
}

/** «Delete states…» of a unit nobody backs up any more, or of a renamed one's earlier name: all of them, for good, on this disk alone */
async function filesForget(id, unit) {
  if (!(await Office.freshState(ID))) return;
  const u = filesUnits(filesOf(id)).find((x) => x.dir === unit);
  if (!u || !filesGone(u)) { renderAny(); return; }
  const what = { n: u.states, unit: filesUnit(unit), old: filesOwner(u) };
  const d = Office.dialog({
    title: T(u.former ? 'targets.former_title' : 'targets.forget_title', what),
    body: el('p', '', T(u.former ? 'targets.former_text' : 'targets.forget_text', what)),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('targets.forget_go'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.target_forget`, { id, unit, states: u.states });
        if (filesAnswer(j)) {
          const f = filesOf(id);
          if (f) f.forget = { unit, state: 'running', why: null, started: j.asked || 0 };
        }
        renderAny();
        return true;
      } },
    ],
  });
  d.buttons[0].focus();           // safe default: Enter cancels
}

const filesForgetFailed = (name, why) => T(Office.has(`${ID}.targets.forget_failed.${why}`) ? 'targets.forget_failed.' + why : 'targets.forget_failed.other', { unit: name });
const FORGET_POLL = 3000;
const FORGET_START = 90;             // seconds without a word: atd gave it nothing, or another job held the engine's lock
let forgetWatch = null;
/** Looks how a deletion stands until it ended - one at a time (the engine's lock), only while this page is shown */
function filesForgetWatch(id, unit, asked, name) {
  if (forgetWatch) return;
  const since = Date.now();
  const end = () => { clearTimeout(forgetWatch); forgetWatch = null; };
  const look = async () => {
    if (!view || !view.isConnected) { end(); return; }
    const j = await Office.api.post(`${ID}.target_forget_job`, { id, unit, asked });
    const job = j.ok ? j.job : null;
    if (job && job.state !== 'running') {
      end();
      if (Array.isArray(j.targets) && state) state.targets = j.targets;
      Office.toast(job.state === 'done' ? T('targets.forget_done', { unit: name }) : filesForgetFailed(name, job.why), job.state !== 'done');
      renderAny();
      return;
    }
    if (!job && (Date.now() - since) / 1000 > FORGET_START) {
      end();
      const f = filesOf(id);
      if (f) f.forget = null;
      Office.toast(T('targets.forget_failed.busy', { unit: name }), true);
      renderAny();
      return;
    }
    forgetWatch = setTimeout(look, FORGET_POLL);
  };
  forgetWatch = setTimeout(look, FORGET_POLL);
}

/** «That's intended…» for what an unencrypted disk's backup waits for: asked once more, the safe default «Cancel»; only what the page still shows */
async function filesMeant(id, key) {
  if (!(await Office.freshState(ID))) return;
  const t = extraTargets().find((x) => x.id === id);
  const h = t && t.files && Array.isArray(t.files.held) ? t.files.held.find((x) => Array.isArray(x.keys) && x.keys.includes(key)) : null;
  if (!h) { renderAny(); return; }
  const name = key.replace(/^(empty|base):/, '');
  const d = Office.dialog({
    title: T('targets.meant_title', { name }),
    body: el('p', '', T(key.startsWith('base:') ? 'targets.meant_text_base' : 'targets.meant_text_empty', { name, unit: filesUnit(h.unit) })),
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('parts.accept_go'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.part_accept`, { key });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); if (j.error && j.error.key === 'part_stale') load(true); return true; }
        if (j.state) state = j.state;
        Office.toast(T(j.back ? 'parts.back' : 'parts.accepted', { name }));
        renderAny();
        return true;
      } },
    ],
  });
  d.buttons[0].focus();           // safe default: Enter cancels
}

/**
 * The overview's tile «Targets» (was «Offsite»): «2 / 3 up to date», a line per target, worst first. main: «main»'s
 * part as the tile said it before ({what, trouble}: Kopia's container, the repository, its policies, the last run's
 * sources) - its line, and a trouble there puts it first and makes the tile alert. null: no target at all (no tile)
 */
function targetsTile(main) {
  const rows = targetRows().map((r) => (r.id === 'main' && main && main.trouble ? { ...r, rank: 0 } : r)).sort((a, b) => a.rank - b.rank);
  if (!rows.length) return null;
  // «up to date» is the copy's age alone: a target with a recent copy and something to look at (a policy that differs) is up to date and alerts
  const cur = rows.filter((r) => r.current).length;
  const what = (r) => (r.id === 'main' && main && main.what ? main.what : [targetProblemText(r), r.full && fullText(r.full, true), targetNowText(r), targetLastText(r)].filter(Boolean)[0]);
  // «main» alone (no extra target): its line as the tile said it before, without the name
  const sub = rows.length === 1 && rows[0].id === 'main' ? [what(rows[0])] : rows.map((r) => T('targets.line', { name: r.name, what: what(r) }));
  return { key: 'targets', label: T('tile.kopia'), value: T('targets.current', { n: cur, m: rows.length }), sub, alert: rows.some((r) => r.rank < 2),
    tip: [T('stat.kopia_sub'), ...sub].join('\n') };
}

/** The overview's section of the tile: every target as a row (worst first), the way to the setup's «Targets» */
function targetsSection() {
  const go = el('a', 'btn small plain', T('targets.setup_link'));
  go.href = setupRoute('targets');
  const box = section(T('tile.kopia'), T('stat.kopia_sub'), go, { place: 'tile.kopia' });
  const list = el('div', 'box');
  const rows = targetRows();
  if (!rows.length) list.appendChild(el('p', 'empty', T('targets.none')));
  rows.forEach((r) => list.appendChild(targetRowNode(r)));
  box.appendChild(list);
  return box;
}

/** «Remove target…»: what it does and what it never does (the disk is never wiped), then backup.target_remove */
async function targetRemove(id) {
  if (!(await Office.freshState(ID))) return;
  const t = extraTargets().find((x) => x.id === id);
  if (!t) { Office.toast(Office.t('office.stale_refused', { name: T('name') }), true); renderAny(); return; }
  const body = el('div');
  body.appendChild(el('p', '', T(t.kind === 'usb' ? 'targets.remove_text' : 'targets.remove_text_other')));
  if (t.kind === 'usb') body.appendChild(el('p', 'callout', T('targets.remove_after')));
  Office.dialog({
    title: T('targets.remove_title', { name: t.name }),
    body,
    buttons: [
      { text: Office.t('common.cancel') },
      { text: T('targets.remove_go'), kind: 'danger', act: async () => {
        const j = await Office.api.post(`${ID}.target_remove`, { id });
        if (!j.ok) { Office.toast(Office.errorText(j.error, ID), true); return true; }
        if (state && Array.isArray(j.targets)) state.targets = j.targets;
        Office.toast(T('targets.removed', { name: t.name }));
        renderAny();
        return true;
      } },
    ],
  });
}
/** Draws the page shown: the setup or the overview */
const renderAny = () => { if (view) (page === 'setup' ? renderSetup() : render()); };

/**
 * «Add target…»: a USB disk (the wizard here), the cloud or S3 and a folder on the network (the Consultant's Kopia
 * setup), a partner office (the Team Lead pairs them) - the last three are links, nothing else
 */
function targetAddDialog() {
  const body = el('div', 'bk-target-add');
  const opt = (title, text, act, href) => {
    const b = el(href ? 'a' : 'button', 'bk-target-opt');
    if (href) b.href = href; else { b.type = 'button'; b.onclick = act; }
    b.append(el('strong', '', title), el('span', '', text));
    body.appendChild(b);
    return b;
  };
  const lead = Office.desks.get('caretaker');
  opt(T('targets.add.usb'), T('targets.add.usb_hint'), () => { tw = null; setTimeout(() => targetWizard(), 0); });     // a new wizard: no old pick or name (S4)
  // 2.0.0 (review Q4): no flow makes a second S3 or network-folder target yet - cloud and NAS stay «main»'s way, the
  // Consultant's Kopia row; only what really adds a target is offered
  const p = opt(T('targets.add.partner'), T('targets.add.partner_hint'), null, '#/caretaker');
  if (!lead) p.hidden = true;
  const d = Office.dialog({ title: T('targets.add_title'), body, buttons: [{ text: Office.t('common.cancel') }] });
  body.querySelectorAll('a').forEach((a) => a.addEventListener('click', () => d.close()));
}

// ---- the USB wizard
/** The disk in a few words: model, size, the serial's last characters */
const twDiskName = (d) => [d.vendor && !String(d.model || '').startsWith(d.vendor) ? d.vendor : '', d.model || d.dev || '?'].filter(Boolean).join(' ')
  + ` · ${fmt.size(d.size || 0)}` + (d.serial_tail ? ` · …${d.serial_tail}` : '');
/** What was found on a disk, in words (tdisk.found.<kind>, its label and size) */
function twFound(v) {
  return ((v && v.found) || []).map((f) => [T('tdisk.found.' + f.kind, { type: f.type || '?' }), f.label ? `«${f.label}»` : '', f.size ? fmt.size(f.size) : '']
    .filter(Boolean).join(' ')).join(', ');
}
/** The verdict's key: tdisk.verdict.<…> (a disk of the office: whose) */
function twVerdictKey(v) {
  if (!v) return '';
  if (v.state === 'empty') return 'tdisk.verdict.empty_' + (v.why === 'table_empty' ? 'table' : 'blank');
  if (v.state === 'uso') {
    const w = v.uso && v.uso.whose;
    return w === 'other_server' ? 'tdisk.verdict.uso_other_server' : w === 'mine' || w === 'other_target' ? 'tdisk.verdict.uso_mine' : 'tdisk.verdict.uso_unknown';
  }
  return ['leftover', 'unfinished', 'foreign', 'unreadable'].includes(v.state) ? 'tdisk.verdict.' + v.state : 'tdisk.verdict.unreadable';
}
/**
 * May this disk be formatted - and with which word of the user's? → 'plain' (empty, unfinished), 'leftover' (only while
 * the agent allows it: leftover_allowed), 'uso' (the office's own disk: whose it is said first), or null (never: not
 * offered, asleep, foreign, unreadable - also a leftover the agent doesn't allow). A leftover is never «empty».
 */
function twFormattable(d, look) {
  if (!d || !d.offered || !d.key || !d.verdict) return null;
  const s = d.verdict.state;
  if (s === 'empty' || s === 'unfinished') return 'plain';
  if (s === 'leftover') return look && look.leftover_allowed === true ? 'leftover' : null;
  // the office's own disk only when it can tell whose - a value it doesn't know (an older agent, a new kind) never (S8)
  if (s === 'uso' && d.verdict.uso && ['mine', 'other_target', 'other_server'].includes(d.verdict.uso.whose)) return 'uso';
  return null;
}
/** A disk's why in words (tdisk.why.<why>, its params; asleep: not read) */
function twWhy(d) {
  if (d.asleep) return T('tdisk.why.asleep');
  if (!d.why) return '';
  return Office.has(`${ID}.tdisk.why.${d.why}`) ? T('tdisk.why.' + d.why, d.why_params || {}) : d.why;
}
/** The data that goes to every target, as far as the plan measured it: {bytes, unknown, vms} (both 0: nothing is set to go there yet,
 *  only the backup place does; `vms`: what an unencrypted disk needs beside it, as each VM's states are full copies) or null (no plan on this page) */
function twDataEstimate() {
  const plan = setup.plan;
  if (!plan || !Array.isArray(plan.shares) || !setup.draft) return null;
  let bytes = 0;
  let unknown = 0;
  plan.shares.forEach((sh) => {
    if (!sh.exists || dget(`share|${sh.name}|mode`, 'off') !== 'kopia') return;
    const size = shareBytes(sh);
    if (size === null || size < 0) unknown++; else bytes += size;
  });
  // a VM or an app going there on its own, its share not: the VM's disks as they lie here, the app's folders unmeasured
  const alone = (folders) => folders.some((f) => dget(`share|${f.share}|mode`, 'off') !== 'kopia');
  const m = setup.model || { vms: [], apps: [] };
  m.vms.forEach((x) => { if (levelOf('vm:' + x.name) === 2 && alone(x.folders)) { if (x.v && x.v.bytes > 0) bytes += x.v.bytes; else unknown++; } });
  m.apps.forEach((a) => { if (levelOf('app:' + a.id) === 2 && alone(a.folders)) unknown++; });
  const vms = m.vms.filter((x) => levelOf('vm:' + x.name) === 2).map((x) => vmBytes(x.name) || 0);
  const sum = vms.reduce((n, b) => n + b, 0);
  return { bytes, unknown, vms: sum ? vmsNeed(VM_COPIES, sum, Math.max(...vms)) - sum : 0 };
}

/** The wizard's own state between its dialogs (one at a time; forgotten when it ends) */
let tw = null;

/** Step 1: the USB disks - looked at on the user's click only; `wake` + `hint`: only that one disk is woken */
async function targetWizard(wake, hint) {
  if (!(await Office.freshState(ID))) return;
  if (!tw) tw = { pick: null, name: '', nameFor: null, typed: false, mode: 'kopia', tick: false, seen: false };
  const body = el('div', 'bk-tw');
  const wait = el('p', 'callout running');
  wait.append(el('span', 'spin'), ' ', T(wake ? 'tw.looking_wake' : 'tw.looking'));         // «Wake and look» wakes that one disk: never «not woken» then
  body.appendChild(wait);
  const d = Office.dialog({ title: T('tw.title'), body, wide: true, buttons: [{ text: Office.t('common.cancel'), act: () => { tw = null; return true; } }] });
  const j = await Office.api.post(`${ID}.target_disks`, wake ? { wake: true, hint } : {});
  if (!body.isConnected) return;               // closed meanwhile
  body.innerHTML = '';
  if (!j.ok) {
    body.appendChild(el('p', 'callout warn', Office.errorText(j.error, ID)));
    d.close();
    twDialog(body, [{ text: Office.t('common.close'), act: () => { tw = null; return true; } }, { text: T('tw.again'), kind: '', act: () => { setTimeout(() => targetWizard(), 0); return true; } }]);
    return;
  }
  tw.look = j;
  // a formatting going on (another tab, a click before): its progress, nothing else
  if (j.job && ['queued', 'running'].includes(j.job.result)) { d.close(); setTimeout(() => twProgress(j.job.id), 0); return; }
  twDisks(j);
}

/** Opens one of the wizard's dialogs (its body, its buttons) */
function twDialog(body, buttons) {
  return Office.dialog({ title: T('tw.title'), body, wide: true, buttons, onClose: () => {} });
}

/** Step 1 drawn: the disks that can become the target (a radio each), the others with their reason */
function twDisks(look) {
  const body = el('div', 'bk-tw');
  const disks = Array.isArray(look.disks) ? look.disks : [];
  const full = look.targets && look.targets.n >= look.targets.max;
  if (look.server && look.server.known === false) body.appendChild(el('p', 'callout warn', Office.t('errors.target_no_server_id')));
  if (full) body.appendChild(el('p', 'callout warn', Office.t('errors.target_format_max', { max: look.targets.max })));
  body.appendChild(el('p', '', T('tw.usb_honest')));
  if (!disks.length) body.appendChild(el('p', 'callout', T('tw.none', { size: fmt.size(look.min_bytes || 34359738368) })));
  const can = disks.filter((x) => twFormattable(x, look));
  const rest = disks.filter((x) => !twFormattable(x, look));
  // S10: the disks a radio group with its name (fieldset/legend)
  const group = el('fieldset', 'bk-tw-group');
  if (can.length) { group.appendChild(el('legend', 'field-title', T('tw.pick'))); body.appendChild(group); }
  if (!can.some((x) => x.key === tw.pick)) tw.pick = can.length === 1 ? can[0].key : null;
  let next = null;
  let dlg = null;
  can.forEach((x) => {
    const label = el('label', 'check bk-tw-disk');
    const r = el('input');
    r.type = 'radio';
    r.name = 'bk-tw-disk';
    r.checked = tw.pick === x.key;
    r.disabled = full;
    r.onchange = () => { tw.pick = x.key; tw.tick = false; tw.seen = false; if (next) next.disabled = false; };
    const span = el('span', '', twDiskName(x));
    span.appendChild(el('small', '', T(twVerdictKey(x.verdict), { server: (x.verdict.uso && x.verdict.uso.server_name) || '?' })));
    label.append(r, span);
    group.appendChild(label);
  });
  if (rest.length) {
    body.appendChild(el('div', 'field-title', T('tw.others')));
    rest.forEach((x) => {
      const p = el('div', 'bk-tw-other');
      p.appendChild(el('strong', '', twDiskName(x)));
      const v = x.verdict;
      // not offered: why; offered but never formatted (foreign, unreadable, a leftover not allowed): the verdict and what is on it
      const why = !x.offered || x.asleep ? twWhy(x) : v && v.state === 'leftover' ? T('tw.leftover_off') : v ? T(twVerdictKey(v), { server: (v.uso && v.uso.server_name) || '?' }) : '';
      if (why) p.appendChild(el('p', 'bk-tw-why', why));
      const found = x.offered && v ? twFound(v) : '';
      if (found) p.appendChild(el('p', 'bk-tw-why', T('tw.found', { what: found })));
      if (x.asleep && x.hint) {
        const b = button(T('tw.wake'), 'small plain', () => { if (dlg) dlg.close(); setTimeout(() => targetWizard(true, x.hint), 0); });
        b.title = T('tw.wake_hint');
        p.appendChild(b);
      }
      body.appendChild(p);
    });
  }
  dlg = twDialog(body, [
    { text: Office.t('common.cancel'), act: () => { tw = null; return true; } },
    { text: T('tw.again'), act: () => { setTimeout(() => targetWizard(), 0); return true; } },
    { text: T('tw.next'), kind: '', act: () => {
      const x = disks.find((y) => y.key === tw.pick);
      if (!x || !twFormattable(x, look)) return false;
      setTimeout(() => (twFormattable(x, look) === 'uso' ? twOffice(x) : twConfirm(x)), 0);
      return true;
    } },
  ]);
  next = dlg.buttons[2];
  next.disabled = full || !tw.pick;
}

/**
 * Step 1b, a backup disk of the office's (2.0.4: taken out of the targets and plugged in again, the only way on offered here was
 * to erase it): first and chosen, taking it up again with all that is on it - Mr. Restori's «Take over this disk…», opened there
 * for this very disk; erasing it behind that, with what goes
 */
function twOffice(x) {
  const look = tw.look || {};
  const u = (x.verdict || {}).uso || {};
  const mine = ['mine', 'other_target'].includes(u.whose);
  const body = el('div', 'bk-tw');
  body.appendChild(el('p', '', T(mine ? 'tw.uso_mine' : 'tw.uso_other', { disk: twDiskName(x) + (u.label ? ` · ${u.label}` : ''), server: u.server_name || '?', when: u.last_write ? fmt.date(u.last_write) : T('tw.f.never') })));
  let how = 'keep';
  const group = el('fieldset', 'bk-tw-group');
  group.appendChild(el('legend', 'field-title', T('tw.uso_what')));
  [['keep', mine ? 'tw.uso_keep' : 'tw.uso_take', u.mode === 'files' ? 'tw.uso_keep_text' : 'tw.uso_keep_text_kopia'], ['wipe', 'tw.uso_wipe', 'tw.uso_wipe_text']].forEach(([id, title, text]) => {
    const label = el('label', 'check');
    const r = el('input');
    r.type = 'radio';
    r.name = 'bk-tw-uso';
    r.checked = id === how;
    r.onchange = () => { how = id; };
    const span = el('span', '', T(title));
    span.appendChild(el('small', '', T(text)));
    label.append(r, span);
    group.appendChild(label);
  });
  body.appendChild(group);
  const restori = Office.desks.get('restore');
  const no = el('p', 'callout warn', T('tw.uso_no_restori'));
  no.hidden = true;
  body.appendChild(no);
  twDialog(body, [
    { text: T('tw.back'), act: () => { setTimeout(() => twDisks(look), 0); return true; } },
    { text: T('tw.next'), kind: '', act: () => {
      if (how === 'wipe') { setTimeout(() => twConfirm(x), 0); return true; }
      if (!restori || !restori.hired) { no.hidden = false; return false; }
      tw = null;
      Office.go(`#/restore/adopt?disk=${encodeURIComponent(u.fs_uuid || '')}`);
      return true;
    } },
  ]);
}

/**
 * Step 2: the name, the mode (what the agent offers - `modes`; Kopia proposed), what will be formatted (concept §5), the
 * warning and the user's word for exactly this disk (a leftover: its own sentence; the office's own disk: whose it is,
 * its server and its last copy first) - for the unencrypted mode a second word first: «Understood», whoever holds the
 * disk reads everything - then «Format»
 */
function twConfirm(x) {
  const look = tw.look || {};
  const how = twFormattable(x, look);
  const v = x.verdict || {};
  const body = el('div', 'bk-tw');
  // the name: proposed from this disk's model - another disk picked (Back, another radio) gets its own, unless the user
  // typed one (S4: disk A's name never lands on disk B's row, targets.ini and recovery sheet unasked)
  if (!tw.typed && (tw.nameFor !== x.key || !tw.name)) { tw.name = String(x.model || 'USB').slice(0, 40); tw.nameFor = x.key; }
  const name = el('input', 'input');
  name.id = 'bk-tw-name';
  name.value = tw.name;
  name.maxLength = 60;
  name.oninput = () => { tw.name = name.value; tw.typed = name.value.trim() !== ''; };
  const nf = el('div', 'field');
  const nl = el('label', '', T('tw.name'));
  nl.htmlFor = name.id;
  nf.append(nl, name, el('small', '', T('tw.name_hint')));
  body.appendChild(nf);
  // the mode: Kopia (encrypted) proposed, or plain files
  const mg = el('fieldset', 'bk-tw-group');
  mg.appendChild(el('legend', 'field-title', T('tw.mode')));
  body.appendChild(mg);
  const modes = ['kopia', 'files'].filter((m) => !Array.isArray(look.modes) || look.modes.includes(m));
  if (!modes.includes(tw.mode)) tw.mode = modes[0] || 'kopia';
  let modeChanged = () => {};
  modes.forEach((m) => {
    const label = el('label', 'check');
    const r = el('input');
    r.type = 'radio';
    r.name = 'bk-tw-mode';
    r.checked = tw.mode === m;
    r.onchange = () => { tw.mode = m; modeChanged(); };
    const span = el('span', '', T('tw.mode.' + m));
    span.appendChild(el('small', '', T('tw.mode.' + m + '_text')));
    label.append(r, span);
    mg.appendChild(label);
  });
  // what will be formatted
  body.appendChild(el('div', 'field-title', T('tw.facts')));
  const dl = el('dl', 'kv');
  const fact = (k, val) => { if (val) dl.append(el('dt', '', k), el('dd', '', val)); };
  fact(T('tw.f.disk'), [x.vendor && !String(x.model || '').startsWith(x.vendor) ? x.vendor : '', x.model || x.dev].filter(Boolean).join(' '));
  fact(T('tw.f.serial'), x.serial || (x.serial_tail ? '…' + x.serial_tail : ''));
  fact(T('tw.f.size'), fmt.size(x.size || 0));
  fact(T('tw.f.now'), (x.parts || []).length ? x.parts.map((p) => [p.fstype || T('tw.f.no_fs'), p.label ? `«${p.label}»` : '', p.size ? fmt.size(p.size) : ''].filter(Boolean).join(' ')).join(', ') : T('tw.f.no_parts'));
  fact(T('tw.f.verdict'), T(twVerdictKey(v), { server: (v.uso && v.uso.server_name) || '?' }));
  const found = twFound(v);
  if (found) fact(T('tw.f.found'), found);
  if (v.state === 'uso' && v.uso) {
    fact(T('tw.f.server'), v.uso.server_name || '?');
    fact(T('tw.f.last_write'), v.uso.last_write ? fmt.date(v.uso.last_write) : T('tw.f.never'));
  }
  fact(T('tw.f.mode'), T('tw.mode.' + tw.mode));
  const modeFact = dl.lastChild;
  const est = twDataEstimate();
  const needs = () => est.bytes + (tw.mode === 'files' ? est.vms : 0);
  const fitText = () => (est.bytes ? T(tw.mode === 'files' && est.vms ? 'tw.fit_vms' : 'tw.fit', { data: fmt.size(needs()), size: fmt.size(x.size || 0) }) + (est.unknown ? ' ' + T('tw.fit_unknown', { n: est.unknown }) : '') : T(est.unknown ? 'tw.fit_unmeasured' : 'tw.fit_none'));
  if (est) fact(T('tw.f.fit'), fitText());
  const fitFact = est ? dl.lastChild : null;
  body.appendChild(dl);
  const tight = el('p', 'callout warn');
  body.appendChild(tight);
  body.appendChild(el('p', 'callout warn', T('tw.warn')));
  const first = el('p', 'bk-note');
  body.appendChild(first);
  // the user's word for exactly this disk
  const sentence = how === 'leftover' ? T('tdisk.leftover.confirm') : how === 'uso'
    ? T('tw.confirm_uso', { server: (v.uso && v.uso.server_name) || '?', when: v.uso && v.uso.last_write ? fmt.date(v.uso.last_write) : T('tw.f.never') })
    : T('tw.confirm', { disk: twDiskName(x) });
  tw.tick = false;
  tw.seen = false;
  let go = null;
  const ready = () => tw.tick && (tw.mode !== 'files' || tw.seen);
  const seen = checkbox(T('tw.files_seen'), false, (on) => { tw.seen = on; if (go) go.disabled = !ready(); });
  seen.classList.add('bk-tw-tick', 'bk-tw-seen');
  const tick = checkbox(sentence, false, (on) => { tw.tick = on; if (go) go.disabled = !ready(); });
  tick.classList.add('bk-tw-tick', 'bk-tw-word');
  body.append(seen, tick);
  modeChanged = () => {
    modeFact.textContent = T('tw.mode.' + tw.mode);
    if (fitFact) fitFact.textContent = fitText();
    first.textContent = T(tw.mode === 'files' ? 'tw.first_time_files' : 'tw.first_time');
    // far too much for it is said as that (nostromo: 7.4 TB on 466 GB «may hardly fit») — Kopia's compression left room for
    const big = est && needs() > (x.size || 0) * (tw.mode === 'files' ? 1.1 : 2);
    tight.textContent = big ? T('tw.too_big', { need: fmt.size(needs()), size: fmt.size(x.size || 0) }) : T(tw.mode === 'files' ? 'tw.too_small_files' : 'tw.too_small');
    tight.hidden = !(est && needs() > (x.size || 0) * 0.9);
    seen.hidden = tw.mode !== 'files';
    if (go) go.disabled = !ready();
  };
  modeChanged();
  const msg = el('p', 'callout warn');
  msg.hidden = true;
  body.appendChild(msg);
  const dlg = twDialog(body, [
    { text: T('tw.back'), act: () => { setTimeout(() => (how === 'uso' ? twOffice(x) : twDisks(look)), 0); return true; } },
    { text: T('tw.format'), kind: 'danger', act: async () => {
      if (!ready()) return false;
      const j = await Office.api.post(`${ID}.target_format`, { disk: x.key, hint: x.hint || '', mode: tw.mode, name: tw.name.trim(),
        leftover_ok: how === 'leftover', wipe_uso: how === 'uso' });
      if (!j.ok) {
        msg.textContent = Office.errorText(j.error, ID);
        msg.hidden = false;
        return false;
      }
      setTimeout(() => twProgress(j.id, j.job), 0);
      return true;
    } },
  ]);
  go = dlg.buttons[1];
  go.disabled = true;
}

/** Step 3: the formatting's progress, polled until it ends; done → straight on to the repository */
async function twProgress(id, job) {
  const body = el('div', 'bk-tw');
  const line = el('p', 'callout running');
  line.setAttribute('role', 'status');           // S10: the stage changes are read out
  line.setAttribute('aria-live', 'polite');
  body.appendChild(line);
  const show = (v) => {
    line.innerHTML = '';
    line.append(el('span', 'spin'), ' ', T('tw.formatting', { disk: v && v.disk ? [v.disk.model, fmt.size(v.disk.size || 0)].filter(Boolean).join(' · ') : '' }),
      ' — ', T('tw.stage.' + (v && v.stage ? v.stage : 'queued')));
  };
  show(job);
  const d = twDialog(body, [{ text: T('tw.hide') }]);
  let v = job || null;
  const ended = () => !!(v && !['queued', 'running'].includes(v.result));
  let gone = false;
  for (let i = 0; i < 900 && body.isConnected; i++) {
    if (ended()) break;
    await new Promise((res) => setTimeout(res, 2000));
    const j = await Office.api.post(`${ID}.target_format_job`, { id });
    if (j.ok && j.job) { v = j.job; show(v); }
    else if (!j.ok && j.error && j.error.key === 'unknown_target') { gone = true; break; }      // no such job: asking on is useless
  }
  if (!body.isConnected && !ended()) return;     // hidden: the setup's row tells the rest
  d.close();
  load(true).then(renderAny);
  if (v && v.result === 'done') { twDone(v); return; }
  // S7: no end seen (the answers stopped, the job unknown, the patience used up) - never «didn't work» without knowing
  if (!ended() || gone) { twUnknown(); return; }
  twFailed(v);
}

/** The formatting's end not seen: the state is unknown - «Targets» says what became of it */
function twUnknown() {
  const body = el('div', 'bk-tw');
  body.appendChild(el('p', 'callout warn', T('tw.unknown')));
  twDialog(body, [{ text: Office.t('common.close'), act: () => { tw = null; return true; } }]);
}

/** A formatting that didn't end well: why, whether anything was written, the way back to the disks */
function twFailed(v) {
  const body = el('div', 'bk-tw');
  const why = v && v.reason ? Office.errorText({ key: v.reason, params: v.reason_params || {} }, ID) : T('tw.failed');
  body.appendChild(el('p', 'callout warn', why));
  if (v && v.wiped === false) body.appendChild(el('p', '', T('tw.nothing_written')));
  twDialog(body, [
    { text: Office.t('common.close'), act: () => { tw = null; return true; } },
    { text: T('tw.again'), kind: '', act: () => { setTimeout(() => targetWizard(), 0); return true; } },
  ]);
}

/**
 * Step 4: formatted - and straight on to the repository: the Consultant creates it for this target (the password),
 * then the recovery sheet; the first copy is offered on the target's row afterwards. Closing here leaves the target
 * waiting for its repository (its row says so and has the way there). An unencrypted disk is whole at once: the first
 * copy now, or with the next planned backup
 */
function twDone(v) {
  tw = null;
  const body = el('div', 'bk-tw');
  body.appendChild(el('p', 'callout', T('tw.done', { name: v.name || v.id, label: v.label || '' })));
  if (v.mode === 'files') {
    const est = twDataEstimate();
    const size = (v.disk && v.disk.size) || 0;
    const need = est ? est.bytes + est.vms : 0;
    // never «the first copy» alone of a disk it can't fit on, as the wizard's step before said it (K24)
    const big = size > 0 && need > size * 1.1;
    body.appendChild(el('p', big ? 'callout warn' : '', T(big ? 'tw.files_next_big' : 'tw.files_next', { need: fmt.size(need), size: fmt.size(size) })));
    if (est && !est.bytes && !est.unknown) body.appendChild(el('p', 'callout warn', T('tw.fit_none')));
    const now = canAct() && !live() && !restoring();
    twDialog(body, [{ text: now ? T('tw.later') : Office.t('common.close') }, ...(now ? [{ text: T('targets.first'), kind: '', act: () => { startRun('backup'); return true; } }] : [])]);
    return;
  }
  body.appendChild(el('p', '', T('tw.repo_next')));
  const adv = Office.desks.get('advisor');
  if (!adv || !adv.hired) body.appendChild(el('p', 'callout warn', T('tw.repo_no_advisor')));
  twDialog(body, [
    { text: T('tw.later') },
    ...(adv && adv.hired ? [{ text: T('targets.repo'), kind: '', act: () => { Office.go(`#/advisor/repo/${v.id}`); return true; } }] : []),
  ]);
}

/**
 * The setup's step «Targets»: «main» (the switch «Back up to USB, NAS or cloud (Kopia)» and Kopia's facts - as they
 * stood under «Basics» before), then every extra target as a row with its actions, then «Add target…»
 */
function setupTargets(plan) {
  const s = Office.place('setup.targets', setupSection(T('setup.targets'), T('setup.targets_sub')));
  if (fitRow([T('setup.kopia_on'), T('targets.main'), 'Kopia'], false)) setupKopiaMain(plan).forEach((n) => s.appendChild(n));
  const rows = targetRows().filter((r) => r.id !== 'main');
  const list = el('div', 'box bk-targets');
  rows.forEach((r) => { if (fitRow([r.name, T('targets.kind.' + r.kind), T('targets.level.' + r.level), r.t && r.t.label ? r.t.label : ''], false)) list.appendChild(targetRowNode(r, { setup: true })); });
  if (rows.length) s.appendChild(list);
  const fj = state && state.format && ['queued', 'running'].includes(state.format.result) ? state.format : null;
  if (fj) {
    const p = el('p', 'callout running');
    p.append(el('span', 'spin'), ' ', T('tw.formatting', { disk: fj.disk ? [fj.disk.model, fmt.size(fj.disk.size || 0)].filter(Boolean).join(' · ') : '' }), ' ');
    p.appendChild(button(T('tw.show'), 'small plain', () => twProgress(fj.id, fj)));
    s.appendChild(p);
  }
  const fresh = ((state && state.usb && state.usb.plugged) || []).filter((u) => u && u.new && !u.target);
  if (fresh.length) s.appendChild(el('p', 'callout', T('targets.usb_new', { what: fresh.map((u) => `${u.model || 'USB'} (${fmt.size(u.size || 0)})`).join(', ') })));
  const add = button(T('targets.add') + ' …', '', targetAddDialog);
  add.disabled = !canAct() || !!fj;
  const p = el('p', 'bk-target-add-line');
  p.appendChild(add);
  s.appendChild(p);
  return s;
}

Office.desk({
  id: ID,
  runs: (s) => !!(s.running || (s.setup && s.setup.running)),       // core.js: an old kept state saying so isn't shown
  async mount(root, sub) {
    view = root;
    clearTimeout(setupTimer);
    page = Office.pageFrom(PAGES(), sub) === 'setup' ? 'setup' : 'main';     // #/backup and every tile's route: the overview
    if (page === 'setup') {
      sfBar = null;                        // its bar built anew in the language of now
      setupFilterReset();                  // a new visit: every row again (words and «only …» are not kept)
      // #/backup/setup/<tile> (the search, a step's place) picks that step exactly like a click, the address keeps its page;
      // else the step chosen last (backup.setup.tile), none = every step
      // (no backup place in the draft: the first step alone, whatever the route — renderSetup())
      if (setupSwitcher().mount(String(sub || '').split('/').slice(1).join('/'))) Office.subroute('setup');
      renderSetup();
      if (!state) await load(false);
      await setupLoad();
      // an old plan doesn't know what changed since (a share made for the backup place, moved ones): read the server again
      if (setup.plan && Date.now() / 1000 - setup.plan.time > SETUP_REPLAN && canPlan() && !(setup.status && setup.status.running) && !applyErrorsKept()) {
        setupPlan(false, true);
      }
    } else {
      Office.selbar(null);
      // a new visit: the table and the history unfiltered (words, «only …» and a filter tile are never kept), the bars
      // built anew in the language of now; #/backup/<tile> (the search, its rows, the team lead's «Open» of the schedule)
      // picks that tile exactly like a click and the address goes back to #/backup — else the last section chosen
      if (sub === 'kopia') sub = 'targets';      // 2.0.0: #/backup/kopia (the tile «Offsite» before) is «Targets»'s
      retBar = null;
      protBar = null;
      histBar = null;
      switcher().mount(sub);
      render();
      await load(false);
    }
  },
  unmount() {
    view = null;
    clearInterval(minuteTimer);
    clearTimeout(liveTimer);
    clearTimeout(setupTimer);
  },
  letGo: letGoPart,
  poll() { if (page === 'main') load(false); },
  agentChanged() { if (view) (page === 'setup' ? renderSetup() : render()); },
  menu() {
    if (page === 'setup') {
      // writes the same settings again and aligns Kopia's policies — rarely needed, so not in the bar
      const ok = setup.plan && setup.draft && !(setup.status && setup.status.running) && Office.agent.running;
      return [{ text: T('setup.apply_again'), act: ok ? setupApply : null }];
    }
    const items = [{ text: T('menu.refresh'), act: () => load(true) }];
    if (state && state.found) {
      const ready = canAct() && !live();
      items.push({ text: T('schedule.open'), act: state.schedule && state.schedule.script && Office.agent.running ? scheduleDialog : null });
      const go = ready;                            // a tour or a dry run never waits for the minute (1.60.1)
      items.push({ text: T('mode.check'), act: go ? () => startRun('check') : null });
      items.push({ text: T('mode.dryrun'), act: go ? () => startRun('dryrun') : null });
      if ((state.mounted || []).length) items.push({ text: T('unmount'), act: ready ? unmount : null });
      const latest = (state.logs || [])[0];
      if (latest) items.push({ separator: true }, { text: T('menu.latest_log'), act: () => showLog(latest.name, live()) });
    }
    return items;
  },
  async reception() {
    if (!state) await load(false);
    const facts = [];
    if (state && state.found) {
      const last = lastRun();
      if (last) facts.push(T('fact.last', { when: fmt.date(last.started, true), result: T('result.' + last.result) }));
      facts.push(sharesFact());
      if (state.version) facts.push(T('fact.version', { version: state.version }));
    }
    return { bubble: bubbleText().join(' '), facts };
  },
});

// his places for the search (core.js «places and the search»; places.json beside desk.json lists the same keys): the main
// page, then the setup's steps and fixed settings (#/backup/setup) — the rows per share, app and VM are a later phase
const SETUP = { route: '#/backup/setup', crumb: 'setup.page' };
// what his pages draw only in some states (core.js shown, asked when the search looks; not known yet: listed): the main
// page's sections once the engine is found (a run going on: «now» instead of the row; drift and partners only with
// something drifted, a partner), the tiles the row has now, the setup's start cards for a new server, the old Kopia
// sources, the settings its plan has (ZFS, btrfs, libvirt, Kopia switched on)
const mainShown = (f) => () => !state || (!!state.found && f());
const planShown = (f) => () => !setup.plan || !setup.draft || !!f(setup.plan);
// the setup's first step stands alone while the draft has no backup place: the steps and settings behind it aren't there
const placeStands = () => !setup.plan || !setup.draft || !setup.model || !setupNoPlace();
const hasFs = (fs) => (p) => (p.bases || []).some((b) => b.fs === fs);
const SHOWN = {
  now: mainShown(() => live()), overview: mainShown(() => !live()), protection: mainShown(() => true), history: mainShown(() => true),
  drift: mainShown(() => driftItems().length > 0), restore: mainShown(() => true),
  'schedule.title': mainShown(() => true), 'ret.title': mainShown(() => !!state.retention), 'partner.section': mainShown(() => (state.partners || []).length > 0),
  'setup.preset.title': planShown((p) => !p.have_settings),
  'setup.sources': planShown((p) => ((p.kopia && p.kopia.sources) || []).some((x) => x.state === 'orphan' || x.state === 'gone')),
  'setup.g_prefix': planShown(hasFs('zfs')), 'setup.g_zfs': planShown(hasFs('zfs')),
  'setup.g_btrfs_free': planShown(hasFs('btrfs')), 'setup.g_btrfs_all': planShown(hasFs('btrfs')), 'setup.g_btrfs_days': planShown(hasFs('btrfs')),
  'setup.g_libvirt': planShown((p) => !!p.P && p.P['libvirt|mode'] !== undefined),
  'setup.p_compression': planShown(kopiaRepos), 'setup.p_ignore': planShown(kopiaCopies),
};
const PART = { 'setup.ds_label': 'setup.kopia', 'setup.g_flash': 'setup.kopia', 'setup.g_zfs': 'setup.retention', 'setup.g_btrfs_days': 'setup.retention' };
const when = (key) => ({ ...(key.startsWith('setup.') ? { shown: () => placeStands() && (!SHOWN[key] || SHOWN[key]()) } : SHOWN[key] ? { shown: SHOWN[key] } : {}),
  ...(PART[key] || key.startsWith('setup.g_') || key.startsWith('setup.p_')
  ? { part: PART[key] || 'setup.general' } : {}) });
// a section's route is its tile's: the switcher shows it alone, whatever was chosen before (the row and «now» are always there)
const SECTION_TILE = { protection: 'prot', history: 'last', 'schedule.title': 'schedule', 'ret.title': 'retention', 'partner.section': 'partners', drift: 'drift', restore: 'restore' };
Office.places(ID, [
  ...['now', 'overview', 'protection', 'history', 'schedule.title', 'ret.title', 'partner.section', 'drift', 'restore']
    .map((key) => ({ kind: 'section', key, ...(SECTION_TILE[key] ? { route: tileRoute(SECTION_TILE[key]) } : {}), ...when(key) })),
  // every tile of the row (the switcher gives each its place tile.<id>, #/backup/<tile> picks it like a click — mount()), listed
  // while the row has it (a run going on: no row; partners, drift: only when there are)
  ...TILES.map(([id, key]) => ({ kind: 'tile', key, anchor: `tile.${id}`, route: tileRoute(id),
    shown: mainShown(() => !live() && overviewTiles().some((d) => d.key === id)) })),
  // the setup's steps and settings by the route of their step's tile (a step stands under the row only while its tile is
  // chosen — or none is); the start cards over the row by the page's
  ...['setup.preset.title', 'setup.kopia', 'setup.targets', 'setup.vms', 'setup.apps', 'setup.shares', 'setup.retention', 'setup.general', 'setup.sources',
    'setup.messages'].map((key) => ({ kind: 'step', key, ...SETUP, ...(STEP_TILE[key] ? { route: setupRoute(STEP_TILE[key]) } : {}), ...when(key) })),
  { kind: 'step', key: 'setup.first.title', ...SETUP, shown: () => !placeStands() },
  // the line to the public backup guide in the page's head: found by «guide», «3-2-1», «ransomware»
  { kind: 'guide', key: 'guide.find', text: 'guide.line', anchor: 'guide', ...SETUP },
  ...['setup.ds_label', 'setup.g_flash', 'setup.g_prefix', 'setup.g_btrfs_free', 'setup.g_btrfs_all', 'setup.g_libvirt', 'setup.g_notify',
    'setup.p_compression', 'setup.p_ignore', 'setup.g_zfs', 'setup.g_btrfs_days']
    .map((key) => ({ kind: 'setting', key, ...SETUP, ...when(key), route: setupRoute(STEP_TILE[PART[key] || 'setup.general']) })),
  // the steps' tiles (the switcher gives each its place setup.tile.<id>, #/backup/setup/<tile> picks it like a click — mount());
  // their words are the steps' own, so the search keeps the step (above) as the one result
  ...SETUP_TILES.map(([id, key]) => ({ kind: 'tile', key, anchor: `setup.tile.${id}`, ...SETUP, route: setupRoute(id), ...when(key) })),
  ...['run', 'results', 'tiles', 'protection', 'rules', 'vms', 'packages', 'items', 'waiting', 'buttons'].map((x) => ({ kind: 'help', key: `help.${x}`, text: `help.${x}_text` })),
  ...[['setup_open', 'help.setup'], ['history', 'help.history'], ['drift', 'help.drift'], ['restore', 'help.restore']]
    .map(([key, text]) => ({ kind: 'help', key, text })),
  ...[['setup.preset.title', 'help.preset_text'], ['help.never', 'help.never_text'], ['help.partners', 'help.partners_text'],
    ['help.draft', 'help.draft_text'], ['setup.replan', 'help.replan'], ['setup.measure', 'setup.measure_hint'],
    ['help.reasons', 'help.reasons_text'], ['setup.more', 'help.details'], ['help.new', 'help.new_text'], ['help.filter', 'help.filter_text'], ['setup.apply', 'help.apply'],
    ['setup.forget_short', 'help.forget'], ['help.targets', 'help.targets_text'], ['help.files', 'help.files_text'],
    ['help.files_limits', 'help.files_limits_text'], ['help.files_read', 'help.files_read_text']].map(([key, text]) => ({ kind: 'help', key, text, ...SETUP })),
]);

/**
 * The setup's rows for the office's search (2026-10-17: «immich», «Mediathek» should find the row to change): every share,
 * VM and app of the plan the page loaded (setupLoad() hands it in, Office.placesTook(ID, plan, 'setup')) - never a request
 * of its own, never per keystroke. Each leads to its step's tile and its row (setup:share|vm|app|ct:…), which the search
 * scrolls to and marks; an app is found by its containers' names too. Each with its level (2026-10-29) as the setup holds it
 * when the plan came - the saved settings or the plan's proposals (setupInitLevels()); a plan the page doesn't hold: none
 */
function setupSearchItems(plan) {
  if (!plan || !Array.isArray(plan.shares)) return [];
  const held = setup.plan === plan && setup.model;
  const m = held ? setup.model : setupModel(plan);
  const sub = (step, level) => [T('setup.page'), T(step).replace(/^\d+\s*·\s*/, ''), ...(level ? [level] : [])].join(' · ');     // the step's name without its number («2 · »)
  const route = (step) => setupRoute(STEP_TILE[step]);
  const unit = (key, pKey) => (held && setup.draft && setup.levels && key in setup.levels ? (levelOf(key) ? levelWord(key, pKey) : T('setup.level.0')) : '');
  const share = (x) => (held && setup.draft ? T('setup.mode.' + dget(`share|${x.name}|mode`, 'off')) : '');
  return [
    ...plan.shares.filter((x) => x.exists).map((x) => ({ text: x.name, sub: sub('setup.shares', share(x)), anchor: `setup:share:${x.name}`, route: route('setup.shares') })),
    ...m.vms.map((v) => ({ text: v.name, sub: sub('setup.vms', unit('vm:' + v.name, `vm|${v.name}|partner`)), anchor: `setup:vm:${v.name}`, route: route('setup.vms') })),
    ...m.apps.map((a) => ({ text: a.name, sub: sub('setup.apps', unit('app:' + a.id, `app|${a.name}|partner`)), anchor: `setup:app:${a.id}`, route: route('setup.apps'),
      words: a.members.join(' ') })),
    ...m.skipped.filter((c) => c.kopia).map((c) => ({ text: c.name, sub: sub('setup.apps', ''), anchor: `setup:ct:${c.name}`, route: route('setup.apps'), words: T('keys.words') })),
  ];
}

// what his state holds for the search (core.js «items»): the main page's rows — every share, VM and app with how it is
// protected (its row's «Change…» leads into the setup), the runs his history shows, the partner offices he sends to;
// the setup's own rows from its plan as the page loaded it (part «setup», setupSearchItems())
Office.placesFrom(ID, (s, part) => {
  if (part === 'setup') return setupSearchItems(s);
  const out = [];
  if (!s.found) return out;
  const kopiaOn = !!(s.settings && s.settings.kopia_enabled);
  const level = (mode) => (mode === 'kopia' ? (kopiaOn ? 'offsite' : 'local') : mode === 'snapshot' ? 'local' : 'none');
  // a row's way is the tile showing its section alone (the table whole, the backups, the partners) — like a click
  const prot = tileRoute('prot');
  (s.shares || []).forEach((x) => out.push({ text: x.flash ? T('flash') : x.name, sub: `${T('protection')} · ${Office.t('protect.' + level(x.mode))}`,
    anchor: x.flash ? 'row:flash' : `row:share:${x.name}`, route: prot }));
  (s.vms || []).forEach((v) => out.push({ text: v.name, sub: `${T('protection')} · ${T('vm.group')}`, anchor: `row:vm:${v.name}`, route: prot }));
  const pk = s.packages;
  if (pk && pk.found) (pk.apps || []).forEach((a) => out.push({ text: a.name, sub: `${T('protection')} · ${T('pk.group')}`, anchor: `row:app:${a.folder}`, route: prot }));
  // the runs as his history lists them: the newest 20, the skipped ones between them
  [...(s.history || []).slice(0, 20).map((r) => ({ t: r.started, r })), ...(s.skips || []).map((k) => ({ t: k.time }))]
    .sort((a, b) => b.t - a.t).slice(0, 20).filter((x) => x.r)
    .forEach(({ r }) => out.push({ text: fmt.date(r.started, true), sub: `${T('history')} · ${T('result.' + r.result)}`, anchor: `run:${r.started}`, route: tileRoute('last') }));
  (s.partners || []).forEach((p) => out.push({ text: p.name, sub: T('partner.tile'), anchor: `partner:${p.id}`, route: tileRoute('partners') }));
  return out;
});

// tests/run.php runs the setup assistant's logic under node (Unraid's own) - never set in a browser
if (globalThis.OFFICE_DESK_TESTS) {
  globalThis.OFFICE_DESK_TESTS.backup = {
    get setup() { return setup; },
    get sf() { const f = setupFilter().read(); return { text: f.words.join(' '), onlyNew: f.only }; },
    setupFilter,
    lastRun, filesSaid, mainRunDone, mainLast, silentMinutes, runningCard, setupFits, setupFirstNew, setupFocus, setupTileData, setupTileList, setupNewCounts, setupSwitcher, SETUP_TILES, STEP_TILE,
    driftText, driftParams, messageText, orderText, scheduleSection, retentionTile, retentionCells, retentionView, retLocalText, retUnitName, retentionSection,
    overviewTiles, retireOn, foreignSource, oldSourceWords, asleepChip, runHint, missedRun, waitingUnsure, vmUnset, tileNode, tileList, protRows, protView, protTileCounts, protChip, protSum, lessThanSet, vmLevel, viaText, historyRows, PROT_TILES, PROT_ID, TILES,
    truth, rowProt, sharesFact, sumLevel, shareLeftOut, unitLeft, leftLines, partnerSpace, partnerShort, partnerParts, setupDeriveItems, appNoSnap,
    setState: (s) => { state = s; },
    setupDraftFromPlan, setupNewLines, setupNewRows, setupChanges, setupSaved, waitingFolders, waitChoice, waitSet, levelOf, waitingText, appSharesText,
    keysGo, keysLines, keysTarget, keysChip, leftChip, kopiaCacheText, setupMakeDataset, setupMakeFolder, placeLines, placeVerdict, placeOffsite, placeNotes, placeFitting, placeOfferLines, setupPlaceMade, setupDraftKeep, setupDerive, dset, setupEdits,
    PRESETS, presetChoose, presetForget, presetKeep, presetChanged, presetKopiaState, firstUpload, presetKeptList, presetStartText,
    presetCardsOf, presetCardOf, presetApply, presetPartners, levelPick, modeSelect, placeLevelPick, partnerListOf, partnerListSet, setupApply, placeFollow, placeWord, placeHomes, placeLocal, placeSet, lastCell, pkWhy, setupDecisions, setupDropped, setupShown, firstOut, firstOutBox, newIgnores, noSet, noUndo, noRows, noAllButton, setupNewHead, laterBack, laterOver, laterAnswers, laterDone, targetRowNode, noAll, leftOpen, ignoreLines, twOffice, setTw: (v) => { tw = v; }, laterSet, isLater, newParts, newOnly, laterLabel, placeCannotLine, placeApplyLines, partnerBareLines, appDataOnly, setupMigrated, LEVEL_FIELDS,
    partnerNowText, partnerRateOf, partnerTotalOf, runModeOf, progress, partnerUnits, partnerSectionRows, partnerApplyLines, setupChangeItems, listChangeText, knownText, diffMark, whyFold, folderOf, ownDataset, setupMakeDataset, setupMakeFolder, ownFold, appPartner, vmPartner, shareGoesTo, placeGoesTo, unitVia, levelWord, viaChip, offChip, partnerShareLines, appDepGaps, depCovered, depTicked, depClick, depGain, depPartners, setupInitLevels, setupDeclinedApply, declinedList, ownFoldersOf, setupModel, partnerApplyText, setupDecline, setupApplyChanges, minuteTaken, bubbleText, deskActions,
    presetKopiaMode, presetKopiaVm, draftMode, draftVm, setupNewItems, presetApplyNew, presetNow, presetChosen, presetNewMode, presetNewVm,
    letGoPart, letGoLines, letGoDoneLines, letGoResult, setLetGoClock: (c) => { letGoClock = c; }, setupUnfold, UNFOLD_OWN, setupDecisions, setupApplyChanges, changeLabel, valueText, valueChange, setupSplit, setupDecline,
    targetProblemText, warnLines, unheldNames, unheldAccept, unheldUndo, protectionDetail, notices, bubbleText, setupBarSpec, setupNoPlace, setupPlaceStart, bubblePlace, placeFirst, placeFirstNeeded, setupSearchItems, brakeLine, brakeGaps, snapSeconds,
    oldSourceWords, oldUnit, orphansPick, goneCallout, unknownKey, droppedKey, engineKnows, goneShares, goneShareKey,
    targetRows, targetsTile, targetRunLine, pendingTargets, startHint, abortNowText, targetKind, targetNowText, targetLastText, kopiaTargets, copyTargets, kopiaCopies, kopiaRepos, mainLevel, twFormattable, twVerdictKey, twFound, twDiskName, LEVEL_RANK,
    oldSources, sourceTakenOver, fromOldServer, oldServerBox, oldRaiseAll, oldRaiseApps, oldState, oldPlan, oldAsk, oldSizes, safeName, setupTrial, oldApplyLines, ownSourceEmpty, pageNotes, setupSources, setupApply, appliedCard, shareBytes, shareHere, scheduleDialog, itemChip, orphansOffered, depsHold, oldSourceOf, oldLine, oldRaise, appCfgFolders, kopiaOldRoot, kopiaProblemText, kopiaRootMismatch,
  };
}
})();
