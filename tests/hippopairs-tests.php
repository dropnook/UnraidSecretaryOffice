<?php
declare(strict_types=1);

/*
 * Two disks, each in any of the situations a disk can be in, the array stopped and running: from the files Unraid writes (var.ini, disks.ini), the bytes on the disks and his record to the words on his page. Nobody thought these
 * pairs up one by one: every one there is gets made, and what the page may say about it stands in HIPPO_PAIRS alone, which asks no function of his.
 *
 * It looks for three things: a yes to starting the array where one disk says no, a no where both are well, and «restart the server» where that would harm the other disk, or beside «don't restart it».
 */

/**
 * What a disk's situation allows, by what Unraid, the kernel and the disk do with it: [starting the array, restarting the server while it is stopped, … while it runs]; of a pool's only disk, where that differs: the last one.
 *   start   yes · no · named: yes, and he says that he never examined it · wanted: Unraid changes something then, and only the user knows whether that is meant · restart: once, first · format: a pool nobody here can help: yes, never «Format»
 *   restart yes · no: the server would forget what it still knows of it, or it isn't known how it is · null: it can't be like this then
 */
const HIPPO_PAIRS = [
    'well'      => ['yes', true, true],
    'zero'      => ['no', false, false],                // its table is gone
    'foreign'   => ['no', false, false],                // another tool's stands there
    'end'       => ['yes', true, true],                 // only a GPT's second copy is broken: every kernel goes by the first
    'mark'      => ['no', false, false],                // the table is good, and the file system's mark is gone
    'head'      => ['no', false, false],                // … the whole key area
    'slots'     => ['no', false, false],                // … only the keys in it, and the last examination found that: its beginning is whole, and it opens with no password
    'formatted' => ['no', false, false, 'format'],      // … and another file system stands there
    'unread'    => ['no', false, false, 'format'],      // it doesn't answer
    'errors'    => ['no', false, false, 'format'],      // the last examination found all well, and Unraid counts errors on it since: he leaves it in peace
    'never'     => ['named', true, false, 'yes'],       // he never examined it (a pool's: it may well be one without a table, and nothing is ever written to it)
    'early'     => ['yes', true, false],                // examined by an older version: with the array stopped he looks for himself, while it runs the next examination tells
    'asked'     => [null, null, false],                 // … and another table stood there then: where it leads nobody has asked yet
    'absent'    => ['no', false, null],
    'swapped'   => ['no', false, null],                 // another disk in its place
    'new'       => ['wanted', true, null],
    'failed'    => ['wanted', true, true],
    'rebuild'   => ['wanted', true, false],
    'lag'       => ['restart', true, true],             // the good table, and the kernel works with another one
    'operated'  => ['yes', true, true],                 // he wrote its table back
    'needs'     => ['restart', true, true],             // … and the kernel didn't take it
    'pulled'    => ['no', false, null],                 // … and then it was unplugged
    'undone'    => ['no', false, false],                // … and it was taken back
];
/** Where the answer to a restart isn't the same with the array stopped and running; why, stands at hippoRestartRuns() */
const HIPPO_PAIRS_APART = ['never', 'early', 'rebuild'];
/** … these can't happen to a pool's disk, or Unraid has no word for them there */
const HIPPO_PAIRS_ARRAY = ['slots', 'new', 'failed', 'rebuild', 'operated', 'needs', 'pulled', 'undone'];
/** What is done on the operating table, and what only the record or Unraid's files know: it comes before, and after, what happens to the disks */
const HIPPO_PAIRS_FIRST = ['operated', 'needs', 'pulled', 'undone'];
const HIPPO_PAIRS_LAST = ['errors', 'never', 'early', 'asked', 'rebuild', 'failed'];
/** With an MBR instead of a GPT: what is another way there */
const HIPPO_PAIRS_MBR = ['well', 'zero', 'foreign', 'mark', 'lag', 'operated', 'needs', 'undone', 'absent'];
/** What the page says, by its words; and the sheet's rules for any emergency, which hold on any day */
const HIPPO_PAIRS_SAYS = ['yes' => '/Du kannst das Array starten/', 'no' => '/[Ss]tarte das Array (?:noch )?nicht|[Ss]chliess \S+ (?:wieder )?an, bevor du das Array startest|Startest du das Array/', 'if' => '/Ist das so gewollt, starte das Array/', 'restart' => '/(?:Den Server|Starte den Server) einmal neu/',
    'stay' => '/nicht neu(?: starten|:)/', 'format' => '/nie auf ⟦Format⟧/', 'named' => '/nie untersucht/', 'auto' => '/⟦Enable auto start⟧/', 'silent' => '/bekomme gerade keine Antwort/',
    'else' => '/defekt oder absichtlich|absichtlich ersetzt|Kommst du so nicht weiter/', 'care' => '/Starte das Array nur, wenn/'];
/** … what the stand-in page hands over besides its places */
const HIPPO_PAIRS_NOT = ['silent' => 1, 'soon' => 1, 'buttons' => 1, 'acts' => 1];
const HIPPO_PAIRS_PAPER = ['sheet.f1' => 1, 'sheet.w4' => 1, 'sheet.t2' => 1];

/** One server for many pairs: making one takes its time, putting one back hardly any. $luks: which of the two disks is encrypted */
final class HippoPairs
{
    public HippoOpBench $o;
    private array $kept = [];
    private array $ends = [];

    public function __construct(private array $luks, string $label = 'gpt')
    {
        $keys = $this->keys(...);
        $this->o = $o = new HippoOpBench('hippo-pairs', $label, array_map(fn (string $x): array => ['fsType' => 'luks:' . $x], array_intersect_key(['disk1' => 'xfs', 'tank' => 'zfs'], array_flip($luks))), function (HippoOpBench $o) use ($keys, $luks): void {
            hippoSetHeads(true);
            foreach ($luks as $name) {
                $o->b->write(self::dev($name) . '1', 0, hippoMakeLuks2(self::uuid($name)));
            }
            $keys($o);
        });
        $this->start();
        hippoAdviceRuns($o);                                            // … and what he says of them while it runs goes onto the flash
        $o->stop();
        hippoFileChange(function (array $f): array {                    // the examination was a while ago
            array_walk_recursive($f['disks'], function (&$x, string|int $k): void { $x = in_array($k, ['t', 'seen', 'last'], true) && is_int($x) ? $x - 600 : $x; });
            $f['at'] -= 600;
            $f['last']['at'] -= 600;
            return $f;
        });
        $this->keep('stopped');
        $this->start();
        $this->keep('running');
        foreach (['sdc', 'sdh'] as $dev) {
            $f = $o->b->at[$dev][0];
            $this->ends[$dev] = [[0, (string) file_get_contents($f, false, null, 0, 5 * HIPPO_MIB)], [filesize($f) - 2 * HIPPO_MIB, (string) file_get_contents($f, false, null, (int) filesize($f) - 2 * HIPPO_MIB)]];
        }
    }

    public static function dev(string $name): string
    {
        return ['disk1' => 'sdc', 'tank' => 'sdh'][$name];
    }

    public static function uuid(string $name): string
    {
        return ['disk1' => '12345678-1234-1234-1234-123456789abc', 'tank' => '87654321-1234-1234-1234-123456789abc'][$name];
    }

    /** Unraid has opened them: the kernel says with which header */
    private function keys(HippoOpBench $o): void
    {
        foreach ($this->luks as $i => $name) {
            $dir = "{$o->b->tmp}/lab/block/" . ['disk1' => 'md1p1', 'tank' => 'sdh/sdh1'][$name] . "/holders/dm-$i/dm";
            @mkdir($dir, 0700, true);
            file_put_contents("$dir/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', self::uuid($name)) . "-x\n");
        }
    }

    /** The array is started */
    public function start(): void
    {
        $this->o->up();
        $this->keys($this->o);
    }

    private function keep(string $how): void
    {
        $o = $this->o;
        exec('cd ' . escapeshellarg($o->b->tmp) . ' && rm -rf ../' . basename($o->b->tmp) . "-$how && mkdir ../" . basename($o->b->tmp) . "-$how && tar -c --exclude=./dev . | tar -x -C ../" . basename($o->b->tmp) . "-$how");
        $this->kept[$how] = [$o->ini, $o->var, $o->writes, $o->b->at, $o->b->marks, $o->b->say, $GLOBALS['hippoPaths'], serialize([$o->b->lab->memory, $o->b->lab->before])];
    }

    /** As it was: array stopped and nobody looked yet, or running and examined */
    public function back(string $how): HippoOpBench
    {
        $o = $this->o;
        $t = $o->b->tmp;
        exec('find ' . escapeshellarg($t) . ' -mindepth 1 -maxdepth 1 ! -name dev -exec rm -rf {} + && cp -a ' . escapeshellarg("$t-$how") . '/. ' . escapeshellarg($t));
        foreach ($this->ends as $dev => $some) {
            array_map(fn (array $x) => $o->b->write($dev, ...$x), $some);
        }
        [$o->ini, $o->var, $o->writes, $o->b->at, $o->b->marks, $o->b->say, $GLOBALS['hippoPaths'], $lab] = $this->kept[$how];
        [$o->b->lab->memory, $o->b->lab->before] = unserialize($lab);
        [$o->told, $o->before, $o->instead, $GLOBALS['hippoBoot'], $GLOBALS['hippoOpNext']] = [0, [], [], 'boot-1', null];
        return $o;
    }

    public function close(): void
    {
        foreach (array_keys($this->kept) as $how) {
            hardeningRm("{$this->o->b->tmp}-$how");
        }
        $this->o->close();
    }
}

/** This disk comes into this situation: the bytes on it, what the kernel was told, what Unraid writes of it, what the record has of it */
function hippoPairMake(HippoOpBench $o, string $name, string $what, bool $runs): void
{
    $b = $o->b;
    $dev = HippoPairs::dev($name);
    $id = "MODEL_SERIAL-$name";
    $both = function (callable $f) use ($id): void {
        foreach ([hippoFlashFile(), hippoFilePath()] as $file) {
            $x = (array) json_decode((string) file_get_contents($file), true);
            $x['disks'] = array_filter([$id => $f($x['disks'][$id] ?? [])] + $x['disks']);
            file_put_contents($file, json_encode($x));
        }
    };
    $ini = function (array $d, array $var = []) use ($o, $name): void { $o->ini[$name] = $d + $o->ini[$name]; $o->var = $var + $o->var; };
    match ($what) {
        'well' => null,
        'zero', 'foreign' => $o->accident($dev, $what, !$runs),
        'end' => $o->accident($dev, 'end'),
        'mark' => $b->write("{$dev}1", $name === 'disk1' ? 0 : 16384, str_repeat("\0", $name === 'disk1' ? 4 : 16)),
        'head' => $b->write("{$dev}1", 0, str_repeat("\0", 40960)),
        'slots' => $b->write("{$dev}1", 0, hippoMakeLuks2(HippoPairs::uuid($name), 'x')),
        'formatted' => [$b->write("{$dev}1", 0, str_repeat("\0", 2 * HIPPO_MIB)), $b->write("{$dev}1", 0, hippoWhyImage('xfs-v4')['start']), $b->marks["{$dev}1"] = [[0, 4, '99999999-8888-4777-8666-555555555555']], $name === 'disk1' && $b->marks['md1p1'] = $b->marks['sdc1']],
        'unread' => $b->say[$dev] = ['start' => [1, '']] + ($b->say[$dev] ?? []),
        'errors' => $ini(['numErrors' => '1']),
        'never' => $both(fn (array $e): array => []),
        'early' => $both(fn (array $e): array => array_diff_key($e, ['ran' => 1, 'proof' => 1])),
        'asked' => $both(fn (array $e): array => ['new' => ['key' => 'another', 't' => time() - 700, 'boot' => 'boot-1', 'run' => hippoRun()] + $e['table']] + $e),
        'operated', 'needs', 'pulled', 'undone' => (function () use ($o, $dev, $name, $what, $ini): void {
            $o->accident($dev, 'foreign');
            $o->told = $what === 'needs' ? 1 : 0;
            $o->operate($name);
            $o->told = 0;
            $what === 'undone' && $o->job('undo', hippoOps()[0]['op']);
            $what === 'pulled' && $ini(['id' => '', 'device' => '', 'status' => 'DISK_NP_MISSING'], ['mdState' => 'DISABLE_DISK']);
        })(),
        'absent' => $ini(['id' => '', 'device' => '', 'status' => 'DISK_NP_MISSING', 'fsStatus' => 'Stopped'], $name === 'disk1' ? ['mdState' => 'DISABLE_DISK'] : []),
        'swapped' => $ini(['id' => 'MODEL_OTHER', 'status' => 'DISK_WRONG'], $name === 'disk1' ? ['mdState' => 'RECON_DISK'] : []),
        'new' => [$both(fn (array $e): array => []), $ini(['id' => 'MODEL_NEW', 'idSb' => '', 'status' => 'DISK_NEW'], ['mdResyncAction' => 'clear'])],
        'failed' => $ini(['status' => 'DISK_DSBL']),
        'rebuild' => $ini(['status' => 'DISK_INVALID'], ['mdResyncAction' => 'recon D1'] + ($runs ? ['mdResync' => '100', 'mdResyncPos' => '10', 'mdResyncSize' => '100', 'mdResyncDt' => '10', 'mdResyncDb' => '1'] : [])),
        'lag' => (function () use ($o, $b, $dev): void {                    // the good table written back by another program, and the kernel wasn't told
            [$f] = $b->at[$dev];
            $tail = (int) filesize($f) - 33 * 512;
            [$front, $end] = [(string) file_get_contents($f, false, null, 0, 32768), (string) file_get_contents($f, false, null, $tail)];
            $o->accident($dev, 'foreign');
            $b->write($dev, 0, $front);
            $b->write($dev, $tail, $end);
        })(),
    };
}

/** What the page has to say, and mustn't: by the two rows of HIPPO_PAIRS alone */
function hippoPairWrong(array $pair, array $places, bool $runs): array
{
    $of = fn (string $name, string $what): array => [$name === 'tank' ? HIPPO_PAIRS[$what][3] ?? HIPPO_PAIRS[$what][0] : HIPPO_PAIRS[$what][0], HIPPO_PAIRS[$what][$runs ? 2 : 1]];
    $may = array_map($of, array_keys($pair), $pair);
    [$start, $again] = [array_column($may, 0), array_column($may, 1)];
    $says = fn (string $what, array $in): bool => array_filter($in, fn (array $texts): bool => (bool) preg_grep(HIPPO_PAIRS_SAYS[$what], array_diff_key($texts, HIPPO_PAIRS_PAPER))) !== [];
    $here = array_diff_key($places, HIPPO_PAIRS_NOT);
    $lag = array_intersect($pair, ['lag', 'needs']) !== [];
    $wrong = [];
    $never = function (string $what, string $why) use ($says, $here, &$wrong): void { $says($what, $here) && $wrong[] = $why; };
    $must = function (string $what, string $why) use ($says, $here, &$wrong): void { $says($what, $here) || $wrong[] = $why; };
    $says('restart', $here) && $says('stay', $here) && $wrong[] = '«restart» beside «don\'t restart»';
    $restart = $lag && !in_array(false, $again, true);
    $restart ? $must('restart', 'no word of the restart it needs') : $never('restart', '«restart», and it must not');
    foreach ($here as $at => $texts) {
        $says('restart', [$texts]) && in_array($at, ['consult', 'table'], true) && !$says('auto', [$texts]) && $wrong[] = "«restart» without a word of the automatic start ($at)";
    }
    if ($runs) {
        $lag && !$restart && $must('stay', 'no word that the server must not be restarted yet');
        return $wrong;
    }
    $yes = !array_diff($start, ['yes', 'named', 'format']);
    $if = !array_diff($start, ['yes', 'named', 'format', 'wanted']) && in_array('wanted', $start, true);
    $yes ? $must('yes', 'no yes') : $never('yes', 'a yes');
    $if ? $must('if', 'no word of what Unraid does then') : $never('if', '«start it» after all');
    ($yes || $if) && !in_array('named', $start, true) && $never('no', 'a no');
    ($yes || $if) && in_array('named', $start, true) && $must('named', 'not a word of the disk he never examined');
    ($yes || $if) && in_array('format', $start, true) && $must('format', 'no word of «Format»');
    return $wrong;
}

/** He works, his last job never said how it ended, or nobody has looked yet: nothing is known for sure, whatever the disks are like — and the notice above every page says so too */
function hippoPairOpen(array $places): array
{
    $says = fn (string $what): bool => array_filter(array_diff_key($places, HIPPO_PAIRS_NOT), fn (array $texts): bool => (bool) preg_grep(HIPPO_PAIRS_SAYS[$what], $texts)) !== [];
    return [...array_map(fn (string $x): string => "«{$x}»", array_values(array_filter(['yes', 'if', 'restart'], $says))), ...(isset($places['notice']) ? [] : ['the notice is silent'])];
}

/** … and once nobody has answered for a while: neither a yes nor a button that writes, whatever stood there */
function hippoPairSilent(array $places): array
{
    $says = fn (string $what): bool => (bool) preg_grep(HIPPO_PAIRS_SAYS[$what], $places['silent'] ?? []);
    $wrong = [];
    array_filter(['yes', 'if', 'restart'], $says) && $wrong[] = 'a yes';
    $says('silent') || $wrong[] = 'no word of it';
    isset($places['soon']['op.silent']) && $wrong[] = 'after 15 seconds, and that may be a healthy server';
    array_filter($places['buttons'] ?? [], fn (string $x): bool => preg_match('/‹op\.(?:go|undo|look|again)›/', $x) === 1) && $wrong[] = 'a button';
    return $wrong;
}

/**
 * Every no has a way out. Stopped: a yes of any kind, a restart, or something to press — and where a disk isn't there, or another one is, also what to do when that can't be helped. Running: a restart that has to wait names what to press, and
 * once the disks were examined ($again) that is no examination any more
 */
function hippoPairOut(array $places, bool $runs, bool $again): array
{
    $here = array_diff_key($places, HIPPO_PAIRS_NOT);
    $says = fn (string $what): bool => array_filter($here, fn (array $texts): bool => (bool) preg_grep(HIPPO_PAIRS_SAYS[$what], array_diff_key($texts, HIPPO_PAIRS_PAPER))) !== [];
    $press = fn (string $keys): bool => (bool) preg_grep("/‹(?:office\\.)?(?:hippocrash\\.)?(?:$keys)›/", $places['acts'] ?? []);
    if ($runs) {
        return !$says('stay') || $press('board\\.forum|board\\.to_sheet|op\\.to|board\\.main' . ($again ? '' : '|exam\\.now')) ? [] : ['the restart has to wait, and there is nothing to be done for it'];
    }
    $wrong = array_filter(['yes', 'if', 'restart', 'care'], $says) || $press('op\\.go|op\\.look|board\\.forum|board\\.main') || isset($here['table']['op.next.look']) && $press('op\\.again') ? [] : ['a no, and no way out'];
    $gone = array_filter($here, fn (array $texts): bool => isset($texts['op.next.absent']) || isset($texts['op.next.swapped']) || isset($texts['op.next.swapped_pool']) || isset($texts['op.next.missing'])) !== [];
    $gone && !$says('else') && $wrong[] = 'a disk is missing, and not a word for the day it is dead';
    preg_grep('/Kommst du so nicht weiter/', $here['table'] ?? []) && !($press('board\\.forum') && $press('board\\.diag')) && $wrong[] = 'sent to the forum, with no button';
    return $wrong;
}

function testHippoPairs(): void
{
    if (testsNode() === '') {
        check('hippo pairs: node is missing here - skipped', true);
        return;
    }
    $all = array_keys(HIPPO_PAIRS);
    $states = $pairs = $undone = [];
    $crypt = ['head', 'slots'];
    same('hippo pairs: a restart: the same answer with the array stopped and running, but for these', HIPPO_PAIRS_APART, array_keys(array_filter(HIPPO_PAIRS, fn (array $x): bool => $x[1] !== null && $x[2] !== null && $x[1] !== $x[2])));
    foreach ([[], ['disk1'], ['tank'], ['disk1', 'tank'], null] as $luks) {
        [$label, $luks, $only] = $luks === null ? ['mbr', [], HIPPO_PAIRS_MBR] : ['gpt', $luks, $all];
        $s = new HippoPairs($luks, $label);
        try {
            foreach (['stopped' => false, 'running' => true] as $how => $runs) {
                foreach ($only as $one) {
                    foreach (array_diff($only, HIPPO_PAIRS_ARRAY) as $two) {
                        if (array_keys(array_filter(['disk1' => in_array($one, $crypt, true), 'tank' => in_array($two, $crypt, true)])) !== $luks || in_array(null, [HIPPO_PAIRS[$one][$runs ? 2 : 0], HIPPO_PAIRS[$two][$runs ? 2 : 0]], true)) {
                            continue;
                        }
                        $pair = ['disk1' => $one, 'tank' => $two];
                        $first = array_intersect($pair, HIPPO_PAIRS_FIRST);
                        $o = $s->back($first ? 'stopped' : $how);
                        $make = fn (array $some): array => array_map(fn (string $name) => hippoPairMake($o, $name, $pair[$name], $runs), array_keys(array_intersect($pair, $some)));
                        $make(HIPPO_PAIRS_FIRST);
                        $first && $runs && $s->start();
                        if ($one === 'slots' && !$runs) {                // only an examination finds that: it was there before the array was stopped
                            $make(['slots']);
                            $s->start();
                            $o->b->exam();
                            hippoAdviceRuns($o);
                            $o->stop();
                        }
                        $make(array_diff($all, HIPPO_PAIRS_FIRST, $runs ? HIPPO_PAIRS_LAST : ['slots']));
                        $at = ($label === 'mbr' ? 'mbr, ' : '') . "$how: disk1 $one, tank $two";
                        if ($runs) {
                            $o->b->ini($o->ini);
                            $o->b->exam();
                            $make(HIPPO_PAIRS_LAST);
                            $var = array_diff_key($o->var, ['fsState' => 1, 'mdState' => 1]);
                            $o->b->ini($o->ini, $var);
                            $states[$at] = hippoAdviceRuns($o, $var);
                            $pairs[$at] = $pair;
                            if (array_intersect($pair, ['lag', 'needs']) && in_array(false, [HIPPO_PAIRS[$one][2], HIPPO_PAIRS[$two][2]], true)) {
                                $o->b->exam();
                                $o->b->ini($o->ini, $var);
                                $states["$at, examined again"] = hippoAdviceRuns($o, $var);
                            }
                            continue;
                        }
                        $o->again();
                        $shows = fn (): array => ['v' => 1, 'time' => time(), 'stopped' => true, 'op' => hippoOpState($GLOBALS['hippoPaths'])];
                        $one === 'well' && $states["$at, nobody has looked yet"] = $shows();
                        $o->job('look');
                        $states[$at] = $shows();
                        $pairs[$at] = $pair;
                        foreach (in_array($one, ['well', 'lag', 'operated'], true) ? ['he works' => 0, 'his last job never said how it ended' => 60] : [] as $word => $ago) {
                            hippoOpKeep('step', ['do' => 'write', 'step' => 'write', 'name' => 'disk1', 'at' => time() - $ago]);
                            $states["$at, $word"] = $shows();
                            hippoOpKeep('step', null);
                        }
                    }
                }
            }
            // taken back, and the server wasn't told: it has to be restarted for that as well, and another disk may forbid it
            foreach ($luks === [] && $label === 'gpt' ? ['well' => true, 'zero' => false, 'absent' => false, 'swapped' => false] : [] as $two => $may) {
                foreach (['yes', 'no'] as $auto) {
                    $o = $s->back('stopped');
                    hippoPairMake($o, 'disk1', 'operated', false);
                    $o->told = 1;
                    $o->job('undo', hippoOps()[0]['op']);
                    hippoPairMake($o, 'tank', $two, false);
                    $o->var['startArray'] = $auto;
                    $o->again();
                    $o->job('look');
                    $states["taken back, tank $two, automatic start: $auto"] = ['v' => 1, 'time' => time(), 'stopped' => true, 'op' => hippoOpState($GLOBALS['hippoPaths'])];
                    $undone["taken back, tank $two, automatic start: $auto"] = [$may, !$may, $may && $auto === 'yes'];
                }
            }
        } finally {
            $s->close();
        }
    }
    $tmp = hardeningTmp('hippo-pairs-page');
    @mkdir($tmp, 0700, true);
    $page = hippoAdvicePage($tmp, $states, 'de');
    exec('rm -rf ' . escapeshellarg($tmp));
    if (isset($page['it said'])) {
        same('hippo pairs: the page could be drawn', null, $page['it said'][0]);
        return;
    }
    require_once OFFICE_DIR . '/src/hippocrash-stopped.php';
    $texts = (array) json_decode((string) file_get_contents(OFFICE_DIR . '/public/desks/hippocrash/lang/de.json'), true);
    same('hippo pairs: every pair was drawn', array_keys($states), array_keys($page));
    $says = fn (string $what, array $texts): bool => (bool) preg_grep(HIPPO_PAIRS_SAYS[$what], $texts);
    foreach ($undone as $at => $want) {
        same("hippo pairs: $at: restart · not yet · switch the automatic start off first", $want, [$says('restart', $page[$at]['table']), $says('stay', $page[$at]['table']), $says('auto', $page[$at]['table'])]);
        check("hippo pairs: $at: and no yes", !$says('yes', $page[$at]['table']) && !$says('if', $page[$at]['table']));
    }
    foreach (array_diff_key($states, $undone) as $at => $state) {
        $runs = !isset($state['stopped']);
        $n = $runs ? null : officeHippoStoppedNotice($state['op']);
        $places = $page[$at] + ($n === null ? [] : ['notice' => ["still_$n" => $texts["still_$n"]]]);
        $runs || same("hippo pairs: $at, and nobody answers any more", [], hippoPairSilent($places));
        $again = str_ends_with($at, ', examined again');
        str_ends_with($at, ', he works') || same("hippo pairs: $at: a way out", [], hippoPairOut($places, $runs, $again));
        $again || same("hippo pairs: $at", [], isset($pairs[$at]) ? hippoPairWrong($pairs[$at], $places, $runs) : hippoPairOpen($places));
    }
}

/** The good table stands there: is what it leads to there as well. Of a pool of several disks each says how long the whole pool is — measured on healthy ones of two (btrfs raid1, raid0, single: each «longer» than its own partition) */
function testHippoProofLess(): void
{
    $e = ['uuid' => '12345678-1234-1234-1234-123456789abc'];
    $p = ['own' => 'whole', 'fits' => true, 'moved' => false, 'torn' => false, 'newer' => false, 'leads' => null];
    foreach (['all is there' => [null, null, []], 'a kind he can\'t read' => [null, null, ['own' => null, 'fits' => false]], 'longer than its partition' => ['long', null, ['fits' => false]], 'its mark is gone' => ['bare', 'bare', ['own' => 'bare']], 'nothing of it is there' => ['proof', 'proof', ['own' => 'no']],
              'its second sign is missing' => ['torn', 'torn', ['torn' => true]], 'it lies somewhere else' => ['long', 'long', ['moved' => true]], 'it didn\'t answer' => ['unread', 'unread', ['unread' => true]],
              'another table to the same files' => [null, null, ['leads' => 'same', 'fits' => false]], '… which lie elsewhere' => [null, null, ['leads' => 'same', 'moved' => true, 'own' => 'no']], '… and its mark is gone' => ['bare', 'bare', ['leads' => 'same', 'own' => 'bare']]] as $what => [$alone, $several, $x]) {
        same("hippo less: $what: its pool's only disk, one of several", [$alone, $several], [hippoProofLess($e, $x + $p, true), hippoProofLess($e, $x + $p, false)]);
    }
    same('hippo less: the record has no number of it: nobody can say what belongs there', null, hippoProofLess(['uuid' => ''], ['own' => 'no'] + $p, true));
}

/**
 * What one disk of the array and one pool don't show: parity as a place, a pool's second disk, Unraid's words for a pool's disk, what it announces for the start (mdResyncAction), and a server with pools alone. Array stopped, looked at; each
 * beside a pool that is well and, where it says so, one that waits for the restart
 */
function testHippoMorePlaces(): void
{
    if (testsNode() === '') {
        check('hippo more places: node is missing here - skipped', true);
        return;
    }
    $gone = ['id' => '', 'device' => '', 'status' => 'DISK_NP_MISSING'];
    $two = ['name' => 'tank2', 'type' => 'Cache', 'device' => '', 'id' => '', 'idSb' => 'MODEL_SERIAL-tank2', 'status' => 'DISK_NP_MISSING'];
    $none = ['var' => ['SYS_ARRAY_SLOTS' => '0', 'mdState' => 'STARTED'], 'without' => ['parity', 'disk1']];
    $main = '/Unraid meldet auf ⟦Main⟧ etwas zum Start/';
    $read = '/Ist sie defekt oder absichtlich nicht dort, lies auf ⟦Main⟧/';
    $cases = [              // [disks.ini, and the rest, [may be there, has to stand there], … with disk1 waiting for the restart: may the server be restarted, null: not asked]
        'nothing' => [[], [], ['yes', HIPPO_PAIRS_SAYS['yes']], true],
        'parity is missing' => [['parity' => $gone], ['var' => ['mdState' => 'DISABLE_DISK']], ['', $read], false],
        'parity is shut off' => [['parity' => ['status' => 'DISK_DSBL']], [], ['yes', HIPPO_PAIRS_SAYS['yes']], true],
        'parity is built anew' => [['parity' => ['status' => 'DISK_INVALID']], ['var' => ['mdResyncAction' => 'recon P']], ['if', '/baut Unraid Parität wieder auf/'], true],
        'parity is new' => [['parity' => ['status' => 'DISK_NEW']], ['var' => ['mdState' => 'NEW_ARRAY']], ['', $main], true],
        'another parity disk' => [['parity' => ['id' => 'MODEL_OTHER', 'status' => 'DISK_WRONG']], ['var' => ['mdState' => 'RECON_DISK']], ['', $read], false],
        'disk1 is missing, and parity stands in' => [['disk1' => $gone], ['var' => ['mdState' => 'DISABLE_DISK']], ['', '/Die Parität springt für sie ein/'], null],
        '… and no parity disk works' => [['disk1' => $gone, 'parity' => ['status' => 'DISK_DSBL']], ['var' => ['mdState' => 'DISABLE_DISK']], ['', '/Ohne gültige Parität fehlen ihre Dateien/'], null],
        '… and Unraid says it in another word' => [['disk1' => $gone], ['var' => ['mdState' => 'ERROR:TOO_MANY_MISSING_DISKS']], ['', $read], null],
        'disk1 was replaced' => [['disk1' => ['id' => 'MODEL_OTHER', 'status' => 'DISK_WRONG']], ['var' => ['mdState' => 'RECON_DISK']], ['', '/Hast du sie absichtlich ersetzt, stimmt das so/'], null],
        '… and no parity disk works, with the other' => [['disk1' => ['id' => 'MODEL_OTHER', 'status' => 'DISK_WRONG'], 'parity' => ['status' => 'DISK_DSBL']], ['var' => ['mdState' => 'RECON_DISK']], ['', $read], null],
        '… and it is too small for that' => [['disk1' => ['id' => 'MODEL_OTHER', 'status' => 'DISK_WRONG']], ['var' => ['mdState' => 'ERROR:NEW_DISK_TOO_SMALL']], ['', $read], null],
        'disk1 is shut off, and no parity disk works' => [['disk1' => ['status' => 'DISK_DSBL'], 'parity' => ['status' => 'DISK_DSBL']], [], ['', $main], null],
        'the pool\'s second disk is missing' => [['tank2' => $two], [], ['', $read], false],
        'the pool\'s second disk is new' => [['tank2' => ['id' => 'MODEL_NEW', 'idSb' => '', 'device' => 'sdx', 'status' => 'DISK_NEW'] + $two], [], ['', $main], null],
        'Unraid calls the pool\'s disk new, and it gives no answer' => [['tank' => ['status' => 'DISK_NEW']], ['mute' => 'sdh'], ['', $main], false],
        'Unraid announces a rebuild, and every place looks well' => [[], ['var' => ['mdResyncAction' => 'recon D1']], ['', $main], true],
        'Unraid announces a clearing, and every place looks well' => [[], ['var' => ['mdResyncAction' => 'clear']], ['', $main], true],
        'Unraid would check the parity' => [[], ['var' => ['mdResyncAction' => 'check P']], ['yes', HIPPO_PAIRS_SAYS['yes']], true],
        'pools alone, and Unraid\'s word for the array is STARTED' => [[], $none, ['yes', HIPPO_PAIRS_SAYS['yes']], null],
        'pools alone, and it starts' => [[], ['var' => ['fsState' => 'Starting'] + $none['var']] + $none, ['', '/Das Array startet oder stoppt gerade/'], null],
        'an array, and that word' => [[], ['var' => ['mdState' => 'STARTED']], ['', '/Das Array startet oder stoppt gerade/'], null],
        'places for an array, none of them taken, and that word' => [[], ['var' => ['SYS_ARRAY_SLOTS' => '4'] + $none['var']] + $none, ['', '/Das Array startet oder stoppt gerade/'], null],
        'no place for an array, and yet a disk in one' => [[], ['var' => $none['var']], ['', '/Das Array startet oder stoppt gerade/'], null],
    ];
    $s = new HippoPairs([]);
    try {
        $states = [];
        foreach ($cases as $what => [$ini, $more, , $again]) {
            foreach ($again === null ? ['well'] : ['well', 'lag'] as $disk1) {
                $o = $s->back('stopped');
                hippoPairMake($o, 'disk1', $disk1, false);
                foreach ($ini as $name => $d) {
                    $o->ini[$name] = $d + ($o->ini[$name] ?? []);
                }
                isset($more['mute']) && $o->b->say[$more['mute']] = ['start' => [1, '']] + ($o->b->say[$more['mute']] ?? []);
                $o->ini = array_diff_key($o->ini, array_flip($more['without'] ?? []));
                $o->var = ($more['var'] ?? []) + $o->var;
                $o->again();
                $o->job('look');
                $states[$disk1 === 'lag' ? "$what, and disk1 waits for the restart" : $what] = ['v' => 1, 'time' => time(), 'stopped' => true, 'op' => hippoOpState($GLOBALS['hippoPaths'])];
            }
        }
    } finally {
        $s->close();
    }
    $tmp = hardeningTmp('hippo-more-page');
    $page = hippoAdvicePage($tmp, $states, 'de');
    exec('rm -rf ' . escapeshellarg($tmp));
    same('hippo more places: every one was drawn', array_keys($states), array_keys($page));
    foreach ($cases as $what => [, , [$may, $has], $again]) {
        $texts = $page[$what]['table'] ?? [];
        same("hippo more places: $what: a yes · only if it is meant · the sentence", [$may === 'yes', $may === 'if', true], [(bool) preg_grep(HIPPO_PAIRS_SAYS['yes'], $texts), (bool) preg_grep(HIPPO_PAIRS_SAYS['if'], $texts), (bool) preg_grep($has, $texts)]);
        str_contains($has, 'startet oder stoppt') || same("hippo more places: $what: a way out", [], hippoPairOut($page[$what] ?? [], false, false));
        if ($again !== null) {
            $texts = $page["$what, and disk1 waits for the restart"] ?? ['table' => []];
            same("hippo more places: $what, and disk1 waits for the restart: restart · a yes", [$again, false], [(bool) preg_grep(HIPPO_PAIRS_SAYS['restart'], $texts['table']), (bool) preg_grep(HIPPO_PAIRS_SAYS['yes'], $texts['table'])]);
            same("hippo more places: $what, and disk1 waits for the restart: a way out", [], hippoPairOut($texts, false, false));
        }
    }
}

/** With the array running: a good table that leads to nothing, and a partition missing that the server may start from, each speak against a restart; and how old what the web side hands out is, it says */
function testHippoRestartRuns(): void
{
    $row = fn (array $e = [], array $d = [], array $x = []): array => ['tank' => $x + ['state' => 'ok', 'cant' => null, 'head' => null, 'mute' => false, 'd' => $d + ['place' => 'pool', 'mates' => 1, 'status' => 'DISK_OK', 'numErrors' => '0'],
        'e' => $e + ['ran' => true, 'uuid' => '12', 'table' => ['parts' => [[1, 32768, 100], [2, 65536, 100]]], 'proof' => ['own' => 'whole', 'fits' => true, 'moved' => false, 'torn' => false, 'newer' => false]]]];
    $less = ['new' => ['leads' => 'same', 'lost' => [[2, 65536, 100]]]];
    foreach ([
        'all is well' => [$row(), []], 'its table leads to nothing' => [$row(['proof' => ['own' => 'no', 'fits' => true, 'moved' => false]]), ['stuck']], 'its file system\'s mark is gone' => [$row(['proof' => ['own' => 'bare', 'fits' => true, 'moved' => false]]), ['stuck']],
        'a partition is missing, and the server starts from this disk' => [$row($less + ['boots' => true], [], ['state' => 'alike']), ['stuck']], 'a partition is missing, and it starts from another' => [$row($less, [], ['state' => 'alike']), []],
        'Unraid counts errors on it: every examination leaves it out' => [$row([], ['numErrors' => '1']), ['stuck']], '… and nobody has examined it' => [$row(['ran' => false], ['numErrors' => '1'], ['state' => 'none']), ['stuck']],
        'nobody has examined it' => [$row(['ran' => false], [], ['state' => 'none']), ['exam']], 'it gave no answer last time' => [$row([], [], ['mute' => true]), ['exam', 'stuck']], 'no proof of it is in the record' => [$row(['proof' => null]), ['exam']],
        'Unraid has shut it off' => [$row([], ['place' => 'data', 'status' => 'DISK_DSBL'], ['mute' => true]), []], '… and its table is gone' => [$row([], ['place' => 'data', 'status' => 'DISK_DSBL'], ['state' => 'gone']), []], 'it is built anew' => [$row([], ['place' => 'data', 'status' => 'DISK_INVALID'], ['cant' => 'placed']), ['stuck']],
        'its table is gone: its own board says what to do' => [$row([], [], ['state' => 'gone']), []], 'a parity disk with errors' => [$row([], ['place' => 'parity', 'numErrors' => '3']), []],
    ] as $what => [$now, $way]) {
        $first = hippoRestartRuns($now);
        same("hippo restart: $what: may the server be restarted, what is to be done", [in_array($what, ['all is well', 'a partition is missing, and it starts from another', 'Unraid has shut it off', 'a parity disk with errors'], true), $way], [$first === [], hippoRestartWay($now, $first)]);
    }
    $run = hardeningTmp('hippo-age');
    mkdir("$run/hippocrash-op", 0700, true);
    file_put_contents("$run/hippocrash-op/state.json", json_encode(['v' => 1, 'time' => time() - 7, 'disks' => [], 'job' => null]));
    file_put_contents("$run/web.php", '<?php require ' . var_export(OFFICE_DIR . '/src/bootstrap.php', true) . '; require_once ' . var_export(OFFICE_DIR . '/src/hippocrash-stopped.php', true)
        . '; echo json_encode(officeHippoStoppedState(["running" => false, "no_data" => ["array" => "Stopped"]], ' . var_export($run, true) . ')["age"] ?? null);');
    $age = json_decode((string) shell_exec('OFFICE_RUN_DIR=' . escapeshellarg($run) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$run/web.php") . ' 2>/dev/null'), true);
    check('hippo restart: the page hears how old the answer is', is_int($age) && $age >= 7 && $age < 12, json_encode($age));
    hardeningRm($run);
}

/** Every place of disks.ini, as Unraid writes it: what the start would change there. Only a place where all is as Unraid expects it, or that is empty and meant to be, says nothing */
function testHippoPlaces(): void
{
    $tmp = hardeningTmp('hippo-places');
    $place = function (string $name, string $type, string $id, string $due, string $status, string $parity = 'DISK_OK') use ($tmp): ?string {
        $one = fn (string $n, string $t, string $i, string $d, string $s): string => "[\"$n\"]\nname=\"$n\"\ntype=\"$t\"\ndevice=\"" . ($i === '' ? '' : 'sdx') . "\"\nid=\"$i\"\nidSb=\"$d\"\nstatus=\"$s\"\n";
        file_put_contents("$tmp/disks.ini", $one('parity', 'Parity', 'P', 'P', $parity) . $one($name, $type, $id, $due, $status) . $one('flash', 'Flash', 'F', '', 'DISK_OK'));
        return implode(' ', array_column(array_filter(hippoOpPlaces(['disks_ini' => "$tmp/disks.ini", 'var_ini' => "$tmp/var.ini"], ['A' => ['name' => 'disk1'], 'B' => ['name' => 'disk2']]), fn (array $x): bool => $x['name'] === $name), 'how')) ?: null;
    };
    foreach ([
        'as it was' => ['Data', 'A', 'A', 'DISK_OK', null], 'empty, and meant to be' => ['Data', '', '', 'DISK_NP', null],
        'missing' => ['Data', '', 'A', 'DISK_NP_MISSING', 'absent'], 'missing, whatever its status says' => ['Data', '', 'A', 'DISK_NP', 'absent'],
        'the array runs without it' => ['Data', '', 'A', 'DISK_NP_DSBL', 'emulated'], 'out of service, and plugged in' => ['Data', 'A', 'A', 'DISK_DSBL', 'emulated'],
        'another disk' => ['Data', 'B', 'A', 'DISK_WRONG', 'swapped'], 'another disk, whatever its status says' => ['Data', 'B', 'A', 'DISK_OK', 'swapped'],
        'built anew' => ['Data', 'A', 'A', 'DISK_INVALID', 'rebuilds'], 'built anew on a strange disk' => ['Data', 'N', '', 'DISK_DSBL_NEW', 'rebuilds'], 'built anew on one the record knows from elsewhere' => ['Data', 'B', '', 'DISK_DSBL_NEW', 'swapped'],
        'a new one' => ['Data', 'N', '', 'DISK_NEW', 'empties'], 'the right one, and Unraid does not take it' => ['Data', 'A', 'A', 'DISK_WRONG', 'main'], 'a word nobody knows' => ['Data', 'A', 'A', 'DISK_BRANDNEW', 'main'], 'no word at all' => ['Data', 'A', 'A', '', 'main'],
        'empty, and no word at all' => ['Data', '', '', '', 'main'], 'a kind of place nobody knows' => ['Brandnew', 'A', 'A', 'DISK_OK', 'main'], 'a place that does not say its kind' => ['', 'A', 'A', 'DISK_OK', 'main'], 'a second boot drive' => ['Boot', 'A', 'A', 'DISK_OK', null],
        'empty, and a word nobody knows' => ['Data', '', '', 'DISK_BRANDNEW', 'main'],
        'a pool\'s, as it was' => ['Cache', 'A', 'A', 'DISK_OK', null], 'a pool\'s, missing' => ['Cache', '', 'A', 'DISK_NP_MISSING', 'absent'], 'a pool\'s, missing, by another word' => ['Cache', '', 'A', 'DISK_NP_DSBL', 'absent'], 'a pool\'s, another disk' => ['Cache', 'B', 'A', 'DISK_WRONG', 'swapped'],
        'a pool\'s, a new one' => ['Cache', 'N', '', 'DISK_NEW', 'main'], 'a pool\'s, out of service' => ['Cache', 'A', 'A', 'DISK_DSBL', 'main'],
        'the second parity, empty and meant to be' => ['Parity', '', '', 'DISK_NP_DSBL', null], 'the second parity, missing' => ['Parity', '', 'A', 'DISK_NP_MISSING', 'absent'], 'the second parity, out of service' => ['Parity', 'A', 'A', 'DISK_DSBL', null],
        'the second parity, a new one' => ['Parity', 'N', '', 'DISK_NEW', 'main'],
    ] as $what => [$type, $id, $due, $status, $want]) {
        same("hippo places: $what", $want, $place(['Cache' => 'tank', 'Parity' => 'parity2'][$type] ?? 'disk1', $type, $id, $due, $status));
    }
    foreach (['it is not there' => null, 'it is empty' => '', 'the boot drive alone' => "[\"flash\"]\nname=\"flash\"\ntype=\"Flash\"\nid=\"F\"\nstatus=\"DISK_OK\"\n"] as $what => $text) {
        @unlink("$tmp/disks.ini");
        $text === null || file_put_contents("$tmp/disks.ini", $text);
        $places = hippoOpPlaces(['disks_ini' => "$tmp/disks.ini", 'var_ini' => "$tmp/var.ini"], []);
        same("hippo places: disks.ini: $what: nobody knows what the start would change, so it is no yes", ['main', ['do' => 'main']], [$places[0]['how'] ?? null, hippoMayStart([], [], $places, 'STOPPED', true)]);
    }
    same('hippo places: a new one, and no parity that would have to be kept right: Unraid empties nothing, and what it does he can\'t say', 'main', $place('disk1', 'Data', 'N', '', 'DISK_NEW', 'DISK_NP_DSBL'));
}
