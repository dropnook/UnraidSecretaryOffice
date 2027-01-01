<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash says ONE thing about a disk, wherever he is asked: the reception, the consulting hours, the disk record, the operating table — with the array running and stopped. Here every state a partition table can be in is made on
 * the bench's disks (tests/hippoop-tests.php), the agent looks, and the page's own code (desk.js, under node, with a stand-in for core.js that hands back the keys of its sentences) shows it at every place. What each place advises is then
 * compared with the table below, and no two of them may contradict each other.
 */

/** What a sentence or a button advises, by its key. A key that isn't here advises nothing */
const HIPPO_SAYS = [
    'board.stay' => 'no-restart', 'board.stay_op' => 'no-restart', 'board.lag' => 'restart', 'board.lag_later' => 'no-restart', 'op.next.restart' => 'restart', 'op.undone_reboot' => 'restart', 
    'board.back_op' => 'operate', 'op.to' => 'operate', 'op.go' => 'operate', 'file.todo.operate' => 'operate', 'op.next.first' => 'this-first',
    'board.back' => 'sheet', 'op.by_sheet' => 'sheet', 'file.todo.sheet' => 'sheet',
    'board.ask' => 'forum', 'op.by_forum' => 'forum', 'file.todo.forum' => 'forum', 'op.next.ask' => 'forum',
    'op.next.start' => 'start', 'op.next.start_pools' => 'start-but-never-format', 'op.next.missing' => 'no-start',
    'op.next.files' => 'open-files', 'op.next.examine' => 'examine', 'op.next.parity' => 'parity', 'board.exam_more' => 'examine', 'board.exam_ask' => 'examine', 'op.bad_runs' => 'examine', 'file.todo.examine' => 'examine',
    'file.todo.wait' => 'wait', 'op.no.placed' => 'wait', 'op.broken' => 'look-again', 'op.half' => 'again-or-undo', 'op.undo_half' => 'forum', 'op.astray_do' => 'forum', 'op.broken_undo' => 'look-again', 'op.look_first' => 'look', 'op.next.look' => 'look', 'file.mine' => 'that-was-me', 'op.copy' => 'no-hurry',
];
/** … never both on one page, nor at two places for the same disk */
const HIPPO_NEVER = [['restart', 'no-restart'], ['start', 'no-start'], ['start', 'this-first'], ['operate', 'forum'], ['operate', 'sheet'], ['sheet', 'forum'], ['start', 'forum'], ['restart', 'operate'], ['restart', 'this-first'], ['that-was-me', 'operate'], ['wait', 'operate'], ['start', 'look-again']];

/** The page's code under node: [state => [place => the keys of everything that stands there]] */
function hippoAdvicePage(string $tmp, array $states): array
{
    file_put_contents("$tmp/states.json", json_encode($states));
    file_put_contents("$tmp/page.js", <<<'JS'
const fs = require('fs');
class Node {
  constructor(tag, cls, text) { this.tag = tag; this.tagName = tag.toUpperCase(); this.className = cls || ''; this.children = []; this.dataset = {}; this.style = {}; this.nodeType = 1; this.own = text === undefined || text === null ? '' : String(text);
    this.classList = { add: () => {}, remove: () => {}, toggle: () => {}, contains: () => false }; }
  get childNodes() { return this.children; }
  get textContent() { return this.own + this.children.map((c) => (typeof c === 'string' ? c : c.textContent)).join(' '); }
  set textContent(t) { this.own = String(t); this.children = []; }
  appendChild(c) { this.children.push(c); return c; }
  append(...c) { this.children.push(...c); }
  prepend(...c) { this.children.unshift(...c); }
  replaceChildren(...c) { this.own = ''; this.children = c; }
  setAttribute(k, v) { (this.attrs ||= {})[k] = v; } addEventListener() {} before() {} after() {} remove() {} focus() {} querySelector() { return null; } querySelectorAll() { return []; } closest() { return null; } contains() { return false; } matches() { return false; }
}
const el = (tag, cls, text) => new Node(tag, cls, text);
const key = (at) => (k, p) => `‹${at}${k}›${p ? Object.values(p).filter((x) => typeof x === 'string').join(' ') : ''}`;
const words = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
globalThis.document = { activeElement: null, createElementNS: (ns, tag) => el(tag), createElement: (tag) => el(tag), getElementById: () => el('div') };
globalThis.location = { reload() {} };
globalThis.window = globalThis;
globalThis.getSelection = () => '';
const realTimeout = setTimeout;
globalThis.setTimeout = () => 0;
let desk = null, parts = [], answer = null, stopped = false;
const some = (l) => (l || []).join(', ');
const own = {
  el, fmt: new Proxy({}, { get: (t, k) => (x) => `${String(k)}:${x}` }), scope: () => key(''), t: key('office.'), has: (k) => k.replace(/^hippocrash\./, '') in words, sentence: (t) => t, namesSome: some,
  sections: (o) => { parts = o.tiles; const box = el('div'); return { el: box, render() {}, mount() {}, pick() {}, note: () => ({}), active: () => '', places: () => [] }; },
  desk: (d) => { desk = d; }, desks: new Map([['hippocrash', { id: 'hippocrash', hired: true }]]), agent: { running: true }, config: {}, lang: 'en',
  deskHead: (d, o) => { const head = el('div'); head.append(typeof o.bubble === 'string' ? el('p', '', o.bubble) : o.bubble); return { head }; }, sectionHead: () => el('div'), place: (k, x) => x, pageFrom: (l, s) => s || '', withGreeting: (id, t) => t,
  stillOpen: () => stopped, startedWithoutData: () => false, scheduleTile: () => ({ id: 'schedule' }), loadState: async (id, o, took) => took(answer), store: () => null, storeJson: () => null, filterBar: () => ({ el: el('div'), read: () => ({}), done() {}, reset() {} }), fits: () => true,
  keepInPlace: (x, f) => f(), places() {}, placesFrom() {}, pageHelp: () => el('div'), backupChip: () => el('span'), avatar: () => el('span'), subroute() {}, reveal() {},
};
globalThis.Office = new Proxy(own, { get: (t, k) => (k in t ? t[k] : () => el('div')) });
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const keys = (x) => [...new Set([...String(typeof x === 'string' ? x : x ? x.textContent : '').matchAll(/‹([\w.]+)›/g)].map((m) => m[1].replace(/^office\.hippocrash\./, '')))].sort();
const walk = (x, f) => { if (x && x.children) { f(x); x.children.forEach((c) => walk(c, f)); } };
const closed = (x) => x.attrs && x.attrs['aria-expanded'] === 'false';
/** A section with every row and card of it open */
const open = (id) => {
  const draw = () => parts.find((x) => x.id === id).section();
  walk(draw(), (x) => { if (x.tag === 'button' && /\bhc-pt\b/.test(x.className) && closed(x)) x.onclick(); });
  const s = draw();
  walk(s, (x) => { if (/\bunfolds\b/.test(x.className)) { let c = false; walk(x, (y) => { c = c || closed(y); }); if (c) x.onclick({ target: x }); } });
  return s;
};
(async () => {
  const out = {};
  const states = JSON.parse(fs.readFileSync(process.argv[4], 'utf8'));
  for (const [name, state] of Object.entries(states)) {
    stopped = !!state.stopped;
    answer = { ok: true, state, age: 0 };
    const show = async (page) => { const root = el('div'); desk.mount(root, page); await null; await new Promise((r) => realTimeout(r, 0)); const k = keys(root); return [k, () => desk.unmount()]; };
    const [table, off] = await show('table');
    off();
    out[name] = { table };
    if (stopped) { stopped = false; answer = { ok: false }; await show('').then((x) => x[1]()); continue; }
    const [consult, off2] = await show('');
    out[name] = { reception: keys((await desk.reception()).bubble), consult: [...new Set([...consult, ...keys(open('patients'))])], record: keys(open('file')), table };
    off2();
  }
  console.log(JSON.stringify(out));
})();
JS);
    exec('cd ' . escapeshellarg($tmp) . ' && ' . escapeshellarg(testsNode()) . ' page.js ' . implode(' ', array_map('escapeshellarg', [OFFICE_DIR . '/public/desks/hippocrash/desk.js', OFFICE_DIR . '/public/desks/hippocrash/lang/en.json', "$tmp/states.json"])) . ' 2>&1', $said);
    return json_decode(implode("\n", $said), true) ?? ['it said' => [implode("\n", array_slice($said, 0, 12))]];
}

/** The two rules every page takes its advice from, each line of them by itself */
function testHippoRules(): void
{
    $way = ['the good table, the kernel has another' => ['restart', 'lag', null, true], 'nothing is wrong' => [null, 'ok', 'proof', true], 'another table to the same files' => [null, 'alike', 'mine', true], 'nobody looked' => [null, 'unseen', null, true],
        'Unraid builds it anew' => ['wait', 'gone', 'placed', true], 'another file system has its place' => ['forum', 'changed', null, true], '… and the sheet has blocks' => ['forum', 'changed', 'fs', true], 'he can help' => ['operate', 'gone', null, true],
        'not examined well enough' => ['examine', 'gone', 'examine', true], 'it moved to another place' => ['examine', 'gone', 'moved', true], 'the flash has an older record' => ['examine', 'gone', 'flash', true],
        'its self-test runs' => ['again', 'gone', 'test', true], 'somebody has it open' => ['again', 'gone', 'held_open', true], 'a kind he can\'t read' => ['sheet', 'gone', 'fs', true], '… and no sheet for it' => ['forum', 'gone', 'fs', false],
        'its mark is gone' => ['sheet', 'gone', 'bare', true], 'nothing of it is there' => ['forum', 'gone', 'proof', true], 'an old table' => ['forum', 'gone', 'long', true]];
    foreach ($way as $what => [$want, $state, $cant, $sheet]) {
        same("hippo rules: what there is to do: $what", $want, hippoWay($state, $cant, $sheet));
    }
    same('hippo rules: … nothing of it is there, but the sheet has its encryption header', 'sheet', hippoWay('gone', 'proof', true, true));

    $row = fn (string $name, string $state, ?string $todo = null, array $more = []): array => $more + ['name' => $name, 'state' => $state, 'todo' => $todo, 'cant' => null, 'place' => 'pool', 'mates' => 1];
    $ok = $row('disk1', 'ok');
    $start = ['all is well' => [['do' => 'start', 'pools' => []], [$ok]], 'nobody looked yet' => [['do' => 'look'], [$ok], [], false], 'an ill one is missing' => [['do' => 'missing', 'name' => 'disk9'], [$ok, $row('tank', 'gone', 'operate')], [['name' => 'disk9']]],
        'broken off' => [['do' => 'look', 'name' => 'tank'], [$ok], [], true, ['name' => 'tank', 'broken' => true]], 'half written' => [['do' => 'first', 'name' => 'tank'], [$ok], [], true, ['name' => 'tank', 'broken' => false]],
        'he can help with one' => [['do' => 'first', 'name' => 'tank'], [$row('cache', 'gone', 'sheet'), $row('tank', 'gone', 'operate')]], 'the sheet can' => [['do' => 'first', 'name' => 'cache'], [$row('disk1', 'gone', 'forum', ['place' => 'data']), $row('cache', 'gone', 'sheet')]],
        'somebody has one open, so he could not look' => [['do' => 'first', 'name' => 'tank'], [$ok, $row('tank', 'unknown', null, ['cant' => 'held_zfs'])]], 'an array disk nobody can help' => [['do' => 'ask', 'name' => 'disk2'], [$row('disk2', 'gone', 'forum', ['place' => 'data'])]],
        'one of a pool of two' => [['do' => 'ask', 'name' => 'tank'], [$row('tank', 'gone', 'forum', ['mates' => 2])]], 'a pool\'s only disk' => [['do' => 'start', 'pools' => ['tank']], [$ok, $row('tank', 'gone', 'forum')]],
        'the kernel has another table' => [['do' => 'restart'], [$row('disk1', 'lag', 'restart')]], 'Unraid builds one anew' => [['do' => 'start', 'pools' => []], [$row('disk1', 'gone', 'wait', ['place' => 'data'])]]];
    foreach ($start as $what => $x) {
        same("hippo rules: may the array be started: $what", $x[0], hippoMayStart($x[1], $x[2] ?? [], $x[3] ?? true, $x[4] ?? null));
    }
}

/** The bench's server as it stands, running: what his page gets from the agent */
function hippoAdviceRuns(HippoOpBench $o): array
{
    $o->b->lab->look($o->ini, time(), watchDisksPool('ok'));
    hippoFlashIll($o->b->lab->facts['disks'], [], $o->b->lab->facts['file']);
    $state = json_decode((string) json_encode(hippoState($o->b->lab->facts, [], [])), true);
    return json_decode((string) json_encode(['looking' => false, 'mapping' => false, 'trouble' => null] + hippoPageNow($state) + $state), true);
}

function testHippoAdvice(): void
{
    if (testsNode() === '') {
        check('hippo advice: node is missing here - skipped', true);
        return;
    }
    $other = function (HippoOpBench $o, string $dev): void {          // laid out anew by the user, with another file system in it
        $size = (int) filesize($o->b->at[$dev][0]);
        $o->accident($dev, 'foreign');
        $o->b->write($dev, HIPPO_MIB + 1080, "\x53\xef");
        $o->b->write($dev, HIPPO_MIB + 1128, str_repeat("\x11", 16));
        unset($size);
    };
    $mine = function (HippoOpBench $o, string $dev): void {           // another table that leads to the same files: only its signature is another one
        $o->b->write($dev, 440, 'mine');
    };
    $bare = fn (HippoOpBench $o, string $dev) => $o->b->write($dev, 32768, "\0\0\0\0");
    $hole = fn (HippoOpBench $o, string $dev) => $o->b->write($dev, 32768, str_repeat("\0", 2 * HIPPO_MIB));
    $exam = function (HippoOpBench $o) use (&$ago): void { $o->up(); $o->b->exam(); $ago(); };
    $shut = ['fsStatus' => 'Unmountable: Unsupported or no file system'];
    $back = function (HippoOpBench $o): void {                         // the good table written back by another program, and the kernel not told
        [$f] = $o->b->at['sdc'];
        $tail = (int) filesize($f) - 33 * 512;
        [$a, $z] = [(string) file_get_contents($f, false, null, 0, 32768), (string) file_get_contents($f, false, null, $tail)];
        $o->accident('sdc', 'foreign');
        $o->b->write('sdc', 0, $a);
        $o->b->write('sdc', $tail, $z);
    };
    $undo = fn (HippoOpBench $o) => $o->job('undo', hippoOps()[0]['op']);
    // state: [which table the disks have, what happens, what the page is to advise — running: everywhere the same, unless a place has its own line]
    $gone = ['consult' => 'no-restart operate', 'record' => 'operate', 'table' => 'no-restart operate'];
    $runs = [
        'nothing happened' => ['mbr', fn ($o) => $exam($o), []],
        'its table is gone' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero', false); $exam($o); }, $gone],
        'its table is gone, a GPT' => ['gpt', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); }, $gone],
        'a foreign table, and the server knows it' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'foreign'); $exam($o); }, $gone],
        'a foreign table, and the server still works with the old one' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'foreign', false); $exam($o); }, $gone],
        'a pool\'s disk, a foreign table' => ['gpt', function ($o) use ($exam) { $o->accident('sdh', 'foreign'); $exam($o); }, $gone],
        'a pool\'s disk, its table gone, started since' => ['gpt', function ($o) use ($exam, $shut) { $o->accident('sdh', 'zero'); $GLOBALS['hippoBoot'] = 'boot-2'; $o->ini['tank'] = $shut + $o->ini['tank']; $o->up(); }, ['consult' => 'operate', 'record' => 'operate', 'table' => 'operate']],
        'another table that leads to the same files' => ['mbr', function ($o) use ($exam, $mine) { $mine($o, 'sdc'); $exam($o); }, []],
        'laid out anew, with another file system in it' => ['mbr', function ($o) use ($exam, $other) { $other($o, 'sdc'); $exam($o); }, ['consult' => 'that-was-me', 'record' => 'that-was-me', 'table' => 'that-was-me']],
        'the good table is there, the server works with another' => ['mbr', function ($o) use ($exam, $back) { $back($o); $exam($o); }, ['consult' => 'restart', 'table' => 'restart']],
        'its table is gone and its mark: only the sheet' => ['mbr', function ($o) use ($exam, $bare) { $bare($o, 'sdc'); $o->accident('sdc', 'zero', false); $exam($o); }, ['consult' => 'no-restart sheet', 'record' => 'sheet', 'table' => 'no-restart sheet']],
        'its table is gone and its file system: nobody here' => ['mbr', function ($o) use ($exam, $hole) { $hole($o, 'sdc'); $o->accident('sdc', 'zero', false); $exam($o); }, ['consult' => 'forum no-restart', 'record' => 'forum', 'table' => 'forum no-restart']],
        'operated, and it is back' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $o->up(); }, ['consult' => 'examine open-files parity', 'table' => 'examine open-files parity']],
        'operated, and examined since' => ['gpt', function ($o) use ($exam) { $o->accident('sdh', 'zero'); $exam($o); $o->stop(); $o->operate('tank'); $x = json_decode((string) file_get_contents(hippoOpLog()), true); $x['ops'][0]['at'] -= 3600; file_put_contents(hippoOpLog(), json_encode($x)); $exam($o); }, []],
        'operated, the server needs a start, and only the array got one' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'foreign'); $exam($o); $o->stop(); $o->told = 1; $o->operate('disk1'); $o->up(); }, ['consult' => 'parity restart', 'table' => 'parity restart']],
        'taken back' => ['mbr', function ($o) use ($exam, $undo) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $undo($o); $o->up(); }, $gone],
        'broken off before anything was written' => ['mbr', function ($o) use ($exam) {
            $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->before['write'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $o->operate('disk1'); $o->up();
        }, ['consult' => 'examine no-restart operate', 'record' => 'operate', 'table' => 'examine no-restart operate']],
        'only a GPT\'s second copy is missing' => ['gpt', function ($o) use ($exam) { $o->accident('sdc', 'end'); $exam($o); }, []],
        'the server works with another table at one disk, and at a second one it is gone' => ['gpt', function ($o) use ($exam, $back) { $back($o); $o->accident('sdh', 'foreign'); $exam($o); }, $gone],
        'he looked with the array stopped and can\'t help, and the array was started' => ['gpt', function ($o) use ($exam, $shut) { $exam($o); $o->b->write('sdh', HIPPO_MIB, str_repeat("\0", 2 * HIPPO_MIB)); $o->accident('sdh', 'zero'); $o->stop(); $o->job('look'); $o->kernel('sdh'); $o->ini['tank'] = $shut + $o->ini['tank']; $o->up(); }, ['consult' => 'examine forum', 'record' => 'forum', 'table' => 'examine forum']],
        'operated and examined since, parity is still due, and another disk is ill now' => ['gpt', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $x = json_decode((string) file_get_contents(hippoOpLog()), true); $x['ops'][0]['at'] -= 3600; file_put_contents(hippoOpLog(), json_encode($x)); $o->accident('sdh', 'zero'); $exam($o); }, ['consult' => 'operate', 'record' => 'operate', 'table' => 'operate']],
        'operated, and it can\'t be mounted' => ['gpt', function ($o) use ($exam, $shut) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $GLOBALS['hippoBoot'] = 'boot-2'; $o->ini['disk1'] = $shut + $o->ini['disk1']; $o->up(); }, ['consult' => 'examine', 'table' => 'examine']],
        'Unraid builds it anew' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); $o->ini['disk1']['status'] = 'DISK_INVALID'; $o->up(); }, ['record' => 'wait']],
    ];
    $stops = [
        'nobody looked yet' => ['mbr', fn ($o) => null, 'look'],
        'nothing happened' => ['mbr', fn ($o) => $o->job('look'), 'start'],
        'its table is gone' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->job('look'); }, 'operate this-first'],
        'a foreign table on a pool\'s disk' => ['gpt', function ($o) { $o->accident('sdh', 'foreign'); $o->job('look'); }, 'operate this-first'],
        'another table that leads to the same files' => ['mbr', function ($o) use ($mine) { $mine($o, 'sdc'); $o->job('look'); }, 'start'],
        'laid out anew, with another file system in it' => ['mbr', function ($o) use ($other) { $other($o, 'sdc'); $o->job('look'); }, 'forum'],
        'the good table is there, the server works with another' => ['mbr', function ($o) use ($back) { $back($o); $o->job('look'); }, 'restart'],
        'its table is gone and its mark: only the sheet' => ['mbr', function ($o) use ($bare) { $bare($o, 'sdc'); $o->accident('sdc', 'zero'); $o->job('look'); }, 'sheet this-first'],
        'an array\'s disk, its file system gone too' => ['mbr', function ($o) use ($hole) { $hole($o, 'sdc'); $o->accident('sdc', 'zero'); $o->job('look'); }, 'forum'],
        'a pool\'s disk, its file system gone too' => ['gpt', function ($o) { $o->b->write('sdh', HIPPO_MIB, str_repeat("\0", 2 * HIPPO_MIB)); $o->accident('sdh', 'zero'); $o->job('look'); }, 'forum start-but-never-format'],
        'operated, and it is back' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->operate('disk1'); }, 'parity start'],
        'operated, and another disk is still ill' => ['gpt', function ($o) { $o->accident('sdc', 'zero'); $o->accident('sdh', 'zero'); $o->operate('disk1'); $o->job('look'); }, 'operate this-first'],
        'operated, the array ran since, and another disk is ill now' => ['gpt', function ($o) { $o->accident('sdh', 'zero'); $o->operate('tank'); $o->var['sbEvents'] = '54'; $o->again(); $o->accident('sdc', 'zero'); $o->job('look'); }, 'operate this-first'],
        'operated, the array ran since, parity is still due, and another disk is ill now' => ['gpt', function ($o) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->var['sbEvents'] = '54'; $o->again(); $o->accident('sdh', 'zero'); $o->job('look'); }, 'operate this-first'],
        'operated, the array ran since, parity is still due, and a pool is beyond his help now' => ['gpt', function ($o) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->var['sbEvents'] = '54'; $o->again(); $o->b->write('sdh', HIPPO_MIB, str_repeat("\0", 2 * HIPPO_MIB)); $o->accident('sdh', 'zero'); $o->job('look'); }, 'forum start-but-never-format'],
        'operated, and the server needs a start' => ['mbr', function ($o) { $o->accident('sdc', 'foreign'); $o->told = 1; $o->operate('disk1'); }, 'parity restart'],
        'broken off before anything was written' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->before['write'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $o->operate('disk1'); }, 'look look-again operate'],
        'half written' => ['gpt', function ($o) { $o->accident('sdh', 'zero'); $o->instead['write'] = ['dd if=$GOOD-end of=$DISK', 'false if=$GOOD-end of=$DISK']; $o->operate('tank'); }, 'again-or-undo operate this-first'],
        'half written, looked at since, and only a second copy is missing' => ['gpt', function ($o) { $o->accident('sdh', 'zero'); $o->instead['write'] = ['dd if=$GOOD-end of=$DISK', 'false if=$GOOD-end of=$DISK']; $o->operate('tank'); $x = json_decode((string) file_get_contents(hippoOpLog()), true); $x['ops'][0]['at'] -= 60; file_put_contents(hippoOpLog(), json_encode($x)); $o->job('look'); }, 'no-hurry operate start'],
        'the way back broken off' => ['mbr', function ($o) use ($undo) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->before['undo'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $undo($o); }, 'look look-again'],
        'taken back' => ['mbr', function ($o) use ($undo) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $undo($o); }, 'operate this-first'],
        'only a GPT\'s second copy is missing' => ['gpt', function ($o) { $o->accident('sdc', 'end'); $o->job('look'); }, 'no-hurry operate start'],
        'its table was gone, and now he can\'t look at it' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); hippoAdviceRuns($o); $o->stop(); $o->b->say['sdc']['start'] = [1, '']; $o->job('look'); }, 'this-first'],
        'an ill disk is unplugged' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); hippoAdviceRuns($o); $o->stop(); $o->ini['disk1'] = ['id' => '', 'device' => '', 'status' => 'DISK_NP'] + $o->ini['disk1']; $o->again(); $o->job('look'); }, 'no-start'],
    ];
    $states = $want = [];
    $boot = $GLOBALS['hippoBoot'] ?? null;
    $ago = fn () => hippoFileChange(function (array $f): array {          // the examination was a while ago
        array_walk_recursive($f['disks'], function (&$x, string|int $k): void { $x = in_array($k, ['t', 'seen', 'last'], true) && is_int($x) ? $x - 600 : $x; });
        return $f;
    });
    foreach (['running' => $runs, 'stopped' => $stops] as $how => $all) {
        foreach ($all as $what => [$label, $do, $says]) {
            $o = new HippoOpBench('hippo-advice', $label);
            try {
                $how === 'running' && $o->up();
                $do($o);
                $states["$how: $what"] = $how === 'running' ? hippoAdviceRuns($o) : ['v' => 1, 'time' => time(), 'stopped' => true, 'op' => hippoOpState($GLOBALS['hippoPaths'])];
                $want["$how: $what"] = $says;
            } finally {
                $o->close();
                $GLOBALS['hippoBoot'] = $boot;
            }
        }
    }
    $tmp = hardeningTmp('hippo-advice-page');
    @mkdir($tmp, 0700, true);
    $page = hippoAdvicePage($tmp, $states);
    exec('rm -rf ' . escapeshellarg($tmp));
    getenv('HIPPO_SHOW') !== false && file_put_contents('/tmp/uso-op-suite-page.json', json_encode($page));
    if (isset($page['it said'])) {
        same('hippo advice: the page could be drawn', null, $page['it said'][0]);
        return;
    }
    same('hippo advice: the page drew every state', array_keys($states), array_keys($page));
    $advice = function (array $keys): array { $x = array_values(array_unique(array_intersect_key(HIPPO_SAYS, array_flip($keys)))); sort($x); return $x; };
    $missing = array_filter(array_keys(HIPPO_SAYS), fn (string $k): bool => !isset(json_decode((string) file_get_contents(OFFICE_DIR . '/public/desks/hippocrash/lang/en.json'), true)[$k]));
    same('hippo advice: every sentence it goes by is one of the page\'s', [], array_values($missing));
    foreach ($page as $what => $places) {
        $has = array_map(fn (array $k): string => implode(' ', $advice($k)), $places);
        $is = is_array($want[$what]) ? array_intersect_key($has, ['consult' => 1, 'record' => 1, 'table' => 1]) : $has;
        same("hippo advice: $what", is_array($want[$what]) ? array_replace(['consult' => '', 'record' => '', 'table' => ''], $want[$what]) : ['table' => $want[$what]], $is);
        $all = array_unique(explode(' ', implode(' ', $has)));
        same("hippo advice: $what: nothing contradicts anything else", [], array_values(array_filter(HIPPO_NEVER, fn (array $p): bool => !array_diff($p, $all))));
    }
    // … and what the reception says: the disk by its name, and what it is; quiet where nothing is wrong
    $first = fn (string $what): array => array_values(array_intersect($page["running: $what"]['reception'] ?? [], ['bubble.ok', 'bubble.back', 'case.table_gone', 'case.table_lag']));
    same('hippo advice: the reception: nothing · which disk, and that its table is gone · it is back', [['bubble.ok'], ['case.table_gone'], ['bubble.back']], [$first('nothing happened'), $first('its table is gone'), $first('operated, and it is back')]);
}
