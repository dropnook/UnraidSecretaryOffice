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
/** … these can't happen to a pool's disk, or Unraid has no word for them there */
const HIPPO_PAIRS_ARRAY = ['slots', 'new', 'failed', 'rebuild', 'operated', 'needs', 'pulled', 'undone'];
/** What is done on the operating table, and what only the record or Unraid's files know: it comes before, and after, what happens to the disks */
const HIPPO_PAIRS_FIRST = ['operated', 'needs', 'pulled', 'undone'];
const HIPPO_PAIRS_LAST = ['never', 'early', 'asked', 'rebuild', 'failed'];
/** What the page says, by its words; and the sheet's rules for any emergency, which hold on any day */
const HIPPO_PAIRS_SAYS = ['yes' => '/Du kannst das Array starten/', 'no' => '/[Ss]tarte das Array (?:noch )?nicht|[Ss]chliess \S+ (?:wieder )?an, bevor du das Array startest|Startest du das Array/', 'if' => '/Ist das so gewollt, starte das Array/', 'restart' => '/(?:Den Server|Starte den Server) einmal neu/',
    'stay' => '/nicht neu(?: starten|:)/', 'format' => '/nie auf ⟦Format⟧/', 'named' => '/nie untersucht/', 'auto' => '/⟦Enable auto start⟧/', 'silent' => '/bekomme gerade keine Antwort/'];
const HIPPO_PAIRS_PAPER = ['sheet.f1' => 1, 'sheet.w4' => 1, 'sheet.t2' => 1];

/** One server for many pairs: making one takes its time, putting one back hardly any. $luks: which of the two disks is encrypted */
final class HippoPairs
{
    public HippoOpBench $o;
    private array $kept = [];
    private array $ends = [];

    public function __construct(private array $luks)
    {
        $keys = $this->keys(...);
        $this->o = $o = new HippoOpBench('hippo-pairs', 'gpt', array_map(fn (string $x): array => ['fsType' => 'luks:' . $x], array_intersect_key(['disk1' => 'xfs', 'tank' => 'zfs'], array_flip($luks))), function (HippoOpBench $o) use ($keys, $luks): void {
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
    $here = array_diff_key($places, ['silent' => 1, 'buttons' => 1]);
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
    $says = fn (string $what): bool => array_filter(array_diff_key($places, ['silent' => 1, 'buttons' => 1]), fn (array $texts): bool => (bool) preg_grep(HIPPO_PAIRS_SAYS[$what], $texts)) !== [];
    return [...array_map(fn (string $x): string => "«{$x}»", array_values(array_filter(['yes', 'if', 'restart'], $says))), ...(isset($places['notice']) ? [] : ['the notice is silent'])];
}

/** … and once nobody has answered for a while: neither a yes nor a button that writes, whatever stood there */
function hippoPairSilent(array $places): array
{
    $says = fn (string $what): bool => (bool) preg_grep(HIPPO_PAIRS_SAYS[$what], $places['silent'] ?? []);
    $wrong = [];
    array_filter(['yes', 'if', 'restart'], $says) && $wrong[] = 'a yes';
    $says('silent') || $wrong[] = 'no word of it';
    array_filter($places['buttons'] ?? [], fn (string $x): bool => preg_match('/‹op\.(?:go|undo|look|again)›/', $x) === 1) && $wrong[] = 'a button';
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
    foreach ([[], ['disk1'], ['tank'], ['disk1', 'tank']] as $luks) {
        $s = new HippoPairs($luks);
        try {
            foreach (['stopped' => false, 'running' => true] as $how => $runs) {
                foreach ($all as $one) {
                    foreach (array_diff($all, HIPPO_PAIRS_ARRAY) as $two) {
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
                        $at = "$how: disk1 $one, tank $two";
                        if ($runs) {
                            $o->b->ini($o->ini);
                            $o->b->exam();
                            $make(HIPPO_PAIRS_LAST);
                            $var = array_diff_key($o->var, ['fsState' => 1, 'mdState' => 1]);
                            $o->b->ini($o->ini, $var);
                            $states[$at] = hippoAdviceRuns($o, $var);
                            $pairs[$at] = $pair;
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
            foreach ($luks === [] ? ['well' => true, 'zero' => false, 'absent' => false, 'swapped' => false] : [] as $two => $may) {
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
        same("hippo pairs: $at", [], isset($pairs[$at]) ? hippoPairWrong($pairs[$at], $places, $runs) : hippoPairOpen($places));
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

/** Every place of disks.ini, as Unraid writes it: what the start would change there. Only a place where all is as Unraid expects it, or that is empty and meant to be, says nothing */
function testHippoPlaces(): void
{
    $tmp = hardeningTmp('hippo-places');
    $place = function (string $name, string $type, string $id, string $due, string $status, string $parity = 'DISK_OK') use ($tmp): ?string {
        $one = fn (string $n, string $t, string $i, string $d, string $s): string => "[\"$n\"]\nname=\"$n\"\ntype=\"$t\"\ndevice=\"" . ($i === '' ? '' : 'sdx') . "\"\nid=\"$i\"\nidSb=\"$d\"\nstatus=\"$s\"\n";
        file_put_contents("$tmp/disks.ini", $one('parity', 'Parity', 'P', 'P', $parity) . $one($name, $type, $id, $due, $status) . $one('flash', 'Flash', 'F', '', 'DISK_OK'));
        return implode(' ', array_column(array_filter(hippoOpPlaces(['disks_ini' => "$tmp/disks.ini"], ['A' => ['name' => 'disk1'], 'B' => ['name' => 'disk2']]), fn (array $x): bool => $x['name'] === $name), 'how')) ?: null;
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
        $places = hippoOpPlaces(['disks_ini' => "$tmp/disks.ini"], []);
        same("hippo places: disks.ini: $what: nobody knows what the start would change, so it is no yes", ['main', ['do' => 'main']], [$places[0]['how'] ?? null, hippoMayStart([], [], $places, 'STOPPED', true)]);
    }
    same('hippo places: a new one, and no parity that would have to be kept right: Unraid empties nothing, and what it does he can\'t say', 'main', $place('disk1', 'Data', 'N', '', 'DISK_NEW', 'DISK_NP_DSBL'));
}
