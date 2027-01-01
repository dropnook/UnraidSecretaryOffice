<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash (agent/desks/hippocrash*.php): his judgement, the loss and what he may read — on what real servers showed (tests/fixtures/diskstate/,
 * the helpers of tests/diskstate-tests.php). Where Unraid's or ZFS' own words are needed they are recorded ones; what was not recorded is «That I don't
 * know» (testHippoUnknown).
 */

/** What runs, and when something is next: put aside by a test that starts something */
const HIPPO_T_SLOTS = ['hippoLook', 'hippoExam', 'hippoTest', 'hippoNext', 'hippoDone', 'hippoDueNext', 'hippoTestNext', 'hippoTrouble', 'hippoLast'];

/** His look at a made-up server: disks.ini, var.ini, a ZFS status, a btrfs, SMART readings — stand-ins, what was asked is noted */
final class HippoLab
{
    public WatchDisks $w;
    public array $memory;
    public array $before = [];
    public array $facts = [];
    public ?array $known = null;                // the Night Watchman's memory (null: he isn't hired)
    public array $saved = [];
    public ?array $tried = null;                // array disks' situations taken as recorded (null: as the code has them)

    public function __construct(public string $tmp)
    {
        $this->w = new WatchDisks($tmp);
        $this->memory = hippoMemory(null);
        @mkdir("$tmp/smart", 0700, true);
    }

    public function paths(): array
    {
        $t = $this->tmp;
        return ['disk_state' => true, 'var_ini' => "$t/var.ini", 'disks_ini' => "$t/disks.ini", 'zpool' => "$t/zpool", 'btrfs' => "$t/btrfs", 'sys_btrfs' => "$t/sys", 'btrfs_scrubs' => "$t/scrubs",
            'engine' => "$t/engine", 'devs_ini' => "$t/devs.ini", 'smart' => "$t/smart", 'mnt' => "$t/mnt", 'shares_ini' => "$t/shares.ini", 'app_shares' => ['appdata' => ['docker']], 'known' => $this->known, 'block' => "$t/block",
            'config' => "$t/config", 'dynamix' => "$t/dynamix.cfg",
            'pools' => fn (array $disks, array $known, array $ask, callable $stats): array => waPoolRedundancy($disks, array_values(array_map(fn ($d) => ['fs' => 'btrfs', 'mount' => "/mnt/{$d['name']}", 'source' => '/dev/' . basename((glob("$t/sys/*/devices/*") ?: ['none'])[0])],
                array_filter($disks, fn ($d) => ($d['fsType'] ?? '') === 'btrfs' && ($d['type'] ?? '') === 'Cache'))), "$t/sys", "$t/zpool", $stats, $known, $ask)];
    }

    /** One look: his patients by name, each with its loss */
    public function look(array $ini, int $now, array $zpool = [], array $var = [], array $map = []): array
    {
        $t = $this->tmp;
        file_put_contents("$t/disks.ini", diskstateIniText($ini));
        $var += ['fsState' => 'Started', 'mdState' => 'STARTED', 'startMode' => 'Normal'];
        file_put_contents("$t/var.ini", implode('', array_map(fn ($k, $v) => "$k=\"$v\"\n", array_keys($var), $var)));
        file_put_contents("$t/status.json", $zpool ? json_encode(['pools' => $zpool]) : '');
        @unlink("$t/asked");
        [$f, $this->memory] = hippoFacts($this->paths(), hippoMemory(json_decode((string) json_encode($this->memory), true)), $this->before, $now);
        $f['map'] = $map;
        $f['saved'] = $this->saved;
        $f += $this->tried === null ? [] : ['tried' => $this->tried];
        $out = hippoLosses(hippoPatients($f), $f);
        $this->facts = $f;
        $this->before = array_column(json_decode((string) json_encode($out), true), null, 'name');
        return array_column($out, null, 'name');
    }

    /** The devices the server has (/sys/class/block); without it nothing is compared */
    public function block(array $devices): void
    {
        array_map('unlink', glob("{$this->tmp}/block/*") ?: []);
        @mkdir("{$this->tmp}/block", 0700, true);
        array_map(fn (string $d) => touch("{$this->tmp}/block/$d"), $devices);
    }

    public function asked(): array
    {
        return is_file("{$this->tmp}/asked") ? file("{$this->tmp}/asked", FILE_IGNORE_NEW_LINES) : [];
    }

    /** Unraid's SMART reading of a disk with these raw values */
    public function smart(string $name, array $raw, string $more = ''): void
    {
        $line = fn (int $id, int $v): string => sprintf("%3d %-23s 0x0033   100   100   010    Pre-fail  Always       -       %d\n", $id, [5 => 'Reallocated_Sector_Ct', 197 => 'Current_Pending_Sector', 199 => 'UDMA_CRC_Error_Count'][$id] ?? "Attr_$id", $v);
        file_put_contents("{$this->tmp}/smart/$name", "ID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n" . implode('', array_map($line, array_keys($raw), $raw)) . $more);
    }
}

/** [verdict, his cases, whether one failure costs data, why] */
function hippoSum(array $p): array
{
    return [$p['verdict'], array_column($p['cases'], 'sit'), $p['loss']['one'], $p['loss']['why']];
}

/** Growth, not how high a counter stands — and every step has its end */
function testHippoCounters(): void
{
    $now = 1800000000;
    $day = 86400;
    $s = hippoCount([], 50, $now);
    same('hippo counters: the first reading is no growth, however high', [0, null, $now, 50], array_values(hippoGrew($s, $now) ?? []));
    $s = hippoCount($s, 50, $now + $day);
    same('hippo counters: unchanged: one step', 1, count($s));
    $s = hippoCount(hippoCount($s, 53, $now + 5 * $day), 62, $now + 9 * $day);
    same('hippo counters: grown: how much, since when', [12, $now + 5 * $day], array_slice(array_values(hippoGrew($s, $now + 10 * $day) ?? []), 0, 2));
    same('hippo counters: … a month after the first step only the second counts; two months later none (second time)', [9, 0], [hippoGrew($s, $now + 36 * $day)['n'] ?? null, hippoGrew($s, $now + 60 * $day)['n'] ?? null]);
    same('hippo counters: grown again after it was over: said again', 3, hippoGrew(hippoCount($s, 65, $now + 61 * $day), $now + 61 * $day)['n'] ?? null);
    same('hippo counters: a value that fell is another counter', [[$now + $day, 2]], hippoCount([[$now, 90]], 2, $now + $day));
    same('hippo counters: the clock was ahead: put to now', [[$now, 4], [$now, 5]], hippoCount([[$now + 400 * $day, 4]], 5, $now));
    $s = [];
    for ($i = 0; $i < 200; $i++) {
        $s = hippoCount($s, $i, $now + $i * 3600);
    }
    same('hippo counters: bounded, the start of the month kept', [HIPPO_LOG_MAX, 0], [count($s), $s[0][1]]);
    same('hippo counters: what isn\'t a step is left out', [[$now, 1]], hippoSteps([[1 => 5], 'x', [$now, 1], ['a', 'b']], $now));
}

/** Each situation as recorded: his verdict, its board, what it costs — and the same judgement as the Night Watchman's */
function testHippoCases(): void
{
    $tmp = hardeningTmp('hippo-cases');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = watchDisksIni();
    // what a ZFS pool of Unraid's showed => [verdict, cases, one, why, its board's first sentences]
    foreach ([
        'ok'                     => ['ok', [], 'none', 'reserve', null],
        'data-dead'              => ['bad', ['last', 'unknown'], 'all', 'reserve_used', ['last']],         // … and ZFS knows of two damaged files
        'import-missing'         => ['bad', null, 'all', 'reserve_used', null],
        'special-one-dead'       => ['bad', null, 'all', 'reserve_used', null],
        'stripe-ok'              => ['ok', [], 'all', 'stripe', null],
        'stripe-dead'            => ['bad', null, 'gone', 'stands', ['gone']],
        'raidz2-one'             => ['bad', ['reserve'], 'none', 'reserve', ['reserve']],
        'raidz2-two'             => ['bad', ['last', 'last'], 'all', 'reserve_used', ['last']],
        'cache-dead'             => ['look', ['unknown'], 'none', 'reserve', ['unknown']],         // ZFS still calls it ONLINE and counts its errors: no situation the office knows
        'log-dead'               => ['look', ['log', 'unknown'], 'unknown', 'damaged', ['log']],         // … and ZFS knows of damaged files
        'attach-filling'         => ['wait', [], 'unknown', 'filling', null],
    ] as $case => [$verdict, $sits, $one, $why, $say]) {
        $lab = new HippoLab("$tmp/$case");
        $p = $lab->look($ini, $now, watchDisksPool($case))['tank'];
        $seen = hippoSum($p);
        same("hippo cases: zfs $case", [$verdict, $sits ?? $seen[1], $one, $why], $seen);
        $say === null || same("hippo cases: zfs $case: its board is the office's, the diagnostics first", ['diag', ...$say], array_slice(array_column($p['cases'][0]['board']['parts'] ?? [], 0), 0, 1 + count($say)));
        // the Night Watchman, asked the same: the same situations (what he tells, he explains)
        $w = new WatchDisks("$tmp/w-$case");
        $w->round($ini, $now, watchDisksPool($case));
        $his = array_values(array_unique(array_map(fn ($e) => $e['p']['sit'], array_filter($w->book, 'watchmanOpen'))));
        $mine = array_values(array_unique(array_filter(array_column(array_filter($p['cases'], fn ($c) => $c['level'] !== 'wait'), 'sit'), fn ($x) => $x !== 'unknown')));
        sort($his);
        sort($mine);
        same("hippo cases: zfs $case: judged as the Night Watchman does", $his, $mine);
    }
    // a mirror's half gone at an array start: Unraid took it out by itself, everything calls itself healthy
    $lab = new HippoLab("$tmp/shrunk");
    $dev = ['sde1' => 'sdh1', 'sdf1' => 'sdi1'];
    $pool = function (string $case) use ($dev): array {
        $p = json_decode(str_replace(array_map(fn ($d) => "\"\\/dev\\/$d\"", array_keys($dev)), array_map(fn ($d) => "\"\\/dev\\/$d\"", $dev), (string) json_encode(diskstateFixture('zpool', $case)['pools'])), true);
        $x = reset($p);
        $root = $x['vdevs'][array_key_first($x['vdevs'])];
        return ['tank' => ['name' => 'tank', 'vdevs' => ['tank' => $root]] + $x];
    };
    $a = $lab->look($ini, $now, $pool('unraid-mirror'))['tank'];
    $one = array_replace_recursive($ini, ['tank2' => WATCH_DISK_GONE]);
    $b = $lab->look($one, $now + 900, $pool('unraid-mirror-went-on-with-one'))['tank'];
    same('hippo cases: a pool that shrank by itself: the reserve is gone, and it is said', [['ok', [], 'none', 'reserve'], ['bad', ['shrunk'], 'all', 'single']], [hippoSum($a), hippoSum($b)]);
    same('hippo cases: … «not yet assign it» first', 'shrunk_zfs', $b['cases'][0]['board']['parts'][1][0] ?? null);
    hardeningRm($tmp);
}

/** Disks that can't be mounted: with a history of its own, with the Night Watchman's, with none */
function testHippoUnmount(): void
{
    $tmp = hardeningTmp('hippo-unmount');
    $now = strtotime('2026-12-24 12:00:00');
    $lab = new HippoLab("$tmp/a");
    $lab->look(diskstateIni('xfs-ok'), $now);
    $p = $lab->look(diskstateIni('xfs-sb-gone'), $now + 900, map: ['uso204v' => ['id' => 'x', 't' => $now, 'shares' => ['Dokumente'], 'tops' => []]])['uso204v'];
    same('hippo unmount: it ran here: «don\'t format», what was on it named with its date', [['bad', ['lost'], 'unknown', 'unmounted'], ['diag', 'lost', 'check', 'emptied'], ['Dokumente'], $now],
        [hippoSum($p), array_slice(array_column($p['cases'][0]['board']['parts'], 0), 0, 4), array_column($p['loss']['shares'], 'name'), $p['loss']['at']]);
    same('hippo unmount: … «lost» — and mounted again it is over', ['ok', []], array_slice(hippoSum($lab->look(diskstateIni('xfs-ok'), $now + 1800)['uso204v']), 0, 2));
    same('hippo unmount: … broken a second time: said again', ['bad', ['lost']], array_slice(hippoSum($lab->look(diskstateIni('xfs-sb-gone'), $now + 2700)['uso204v']), 0, 2));
    // hired only now, in the emergency: he has never seen it — the Night Watchman has
    $new = new HippoLab("$tmp/b");
    same('hippo unmount: never seen before: «not if there was something on it», a suspicion on the first day', ['look', ['unsure'], 'unsure'],
        (fn ($p) => [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['board']['parts'][1][0]])($new->look(diskstateIni('xfs-sb-gone'), $now)['uso204v']));
    same('hippo unmount: … a day later it needs the user', 'bad', $new->look(diskstateIni('xfs-sb-gone'), $now + 86400)['uso204v']['verdict']);
    $w = new WatchDisks("$tmp/w");
    $w->round(diskstateIni('xfs-ok'), $now - 900);
    $new = new HippoLab("$tmp/c");
    $new->known = diskLookMem($w->st['disks']);
    same('hippo unmount: … where the Night Watchman saw it run: the same words as his', ['bad', ['lost']], array_slice(hippoSum($new->look(diskstateIni('xfs-sb-gone'), $now)['uso204v']), 0, 2));
    foreach (['retyped' => [['fsType' => 'xfs'], 'retyped'], 'xfs-sb-gone' => [['luksState' => '2', 'fsType' => 'luks:xfs'], 'locked']] as $case => [$over, $sit]) {
        $l = new HippoLab("$tmp/$case");
        $l->known = ['mounted' => [diskstateId(diskstateIni($case)['uso204v']) => ['n' => 'uso204v', 'fs' => 'btrfs', 't' => $now]]] + diskLookMem([]);
        same("hippo unmount: $sit: no alarm, but its board", ['look', [$sit], true], (fn ($p) => [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['board'] !== null])($l->look(diskstateIni($case, $over), $now)['uso204v']));
    }
    hardeningRm($tmp);
}

/** An array disk that fails, step by step as it was recorded (uso-test4, Unraid 7.4.1, 2026-12-24) */
function testHippoArrayFails(): void
{
    $tmp = hardeningTmp('hippo-dsbl');
    $now = strtotime('2026-12-24 16:00:00');
    $lab = new HippoLab($tmp);
    $step = function (string $case, int $t, ?HippoLab $l = null, array $over = []) use ($lab, $now): array {
        return ($l ?? $lab)->look(array_replace_recursive(array_intersect_key(diskstateIni($case), ['parity' => 1, 'parity2' => 1, 'disk1' => 1]), $over), $now + $t, [], parse_ini_string(diskstateFixture('unraid', $case)['var']),
            ['disk1' => ['id' => 'x', 't' => $now, 'shares' => ['Fotos'], 'tops' => []]]);
    };
    $first = fn (array $p): array => array_slice(array_column($p['cases'][0]['board']['parts'] ?? [], 0), 0, 3);
    $id = 'QEMU_HARDDISK_V4HDD300G-D1';
    $p = $step('array-ok', 0);
    same('hippo array: before: nothing stood out, no card for the empty second parity place', [['parity', 'disk1'], ['ok', [], 'none', 'parity']], [array_keys($p), hippoSum($p['disk1'])]);
    $p = $step('array-disabled', 900);
    same('hippo array: it fails while written to: the data is still there, hanging on parity; the 2048 errors that threw it out are no second story',
        [['bad', ['disabled'], 'held', 'emulated'], true, ['diag', 'disabled', 'hands'], $id, ['Fotos']],
        [hippoSum($p['disk1']), $p['disk1']['loss']['last'] ?? null, $first($p['disk1']), $p['disk1']['cases'][0]['p']['id'], array_column($p['disk1']['loss']['shares'], 'name')]);
    same('hippo array: … and the parity disk must not fail now', ['all', 'parity_carries', ['disk1']], [$p['parity']['loss']['one'], $p['parity']['loss']['why'], $p['parity']['loss']['with'] ?? null]);
    $p = $step('array-without-it', 1800);
    same('hippo array: the array started without it: its card stays, its serial is remembered', [['bad', ['disabled'], 'held', 'emulated'], $id, ['diag', 'disabled', 'hands'], 'all'],
        [hippoSum($p['disk1']), $p['disk1']['cases'][0]['p']['id'], $first($p['disk1']), $p['parity']['loss']['one']]);
    $p = $step('array-without-it', 0, new HippoLab("$tmp/new"));
    same('hippo array: … hired only now: which disks it is not', [['diag', 'disabled', 'hands_unknown'], ['parity QEMU_HARDDISK_V4HDD300G-P1']], [$first($p['disk1']), $p['disk1']['cases'][0]['p']['others'] ?? null]);
    $p = $step('array-rebuilding', 2700);
    same('hippo array: the rebuild runs: no alarm, wait', ['wait', [], 'held', 'rebuilding'], hippoSum($p['disk1']));
    $p = $step('array-rebuild-stopped', 3600);
    same('hippo array: the rebuild was stopped: its files still hang on parity: let it run to its end', [['bad', ['unbuilt'], 'held', 'emulated'], ['diag', 'unbuilt', 'always']], [hippoSum($p['disk1']), $first($p['disk1'])]);
    same('hippo array: … but the parity disk shows errors too: that nobody has tried', ['bad', ['unknown']], array_slice(hippoSum($step('array-rebuild-stopped', 3700, clone $lab, ['parity' => ['numErrors' => '3']])['disk1']), 0, 2));
    same('hippo array: … back as before: parity carries again, the errors that threw it out stay a suspicion for a month', [['look', ['reads'], 'none', 'parity'], ['ok', [], 'none', 'parity']],
        [hippoSum($step('array-ok', 4500)['disk1']), hippoSum($step('array-ok', 33 * 86400)['disk1'])]);
    hardeningRm($tmp);
}

/** Parity fails first, a data disk after it: Unraid shows the dead disk green (recorded, uso-test4, 7.4.1, 2026-12-24) — he must not */
function testHippoGreenButDead(): void
{
    $tmp = hardeningTmp('hippo-green');
    $now = strtotime('2026-12-24 16:00:00');
    $lab = new HippoLab($tmp);
    $step = fn (string $case, int $t): array => $lab->look(array_intersect_key(diskstateIni($case), ['parity' => 1, 'parity2' => 1, 'disk1' => 1]), $now + $t, [], parse_ini_string(diskstateFixture('unraid', $case)['var']));
    $first = fn (array $p): array => array_slice(array_column($p['cases'][0]['board']['parts'] ?? [], 0), 0, 3);
    $step('array-ok', 0);
    $p = $step('array-parity-out', 900);
    same('hippo green: parity out: needs the user, no file is lost by it; the data disk has no protection any more', [['bad', ['parity_off'], 'none', 'parity_off_self'], ['ok', [], 'all', 'parity_off']], [hippoSum($p['parity']), hippoSum($p['disk1'])]);
    $p = $step('array-two-out', 1800);
    same('hippo green: then disk1 dies: Unraid says DISK_OK, green, «Mounted» — red here, first copy away what can still be read', [['bad', ['exposed'], 'all', 'parity_off'], ['diag', 'exposed', 'always'], 'DISK_OK'],
        [hippoSum($p['disk1']), $first($p['disk1']), diskstateIni('array-two-out')['disk1']['status']]);
    same('hippo green: … it comes first; the parity disk has no board of its own beside it, only whose comes first', [['disk1', 'parity'], ['bad', ['beside']], null, ['disk1']], [array_keys($p), array_slice(hippoSum($p['parity']), 0, 2), $p['parity']['cases'][0]['board'], $p['parity']['cases'][0]['p']['with']]);
    $p = $step('array-too-many', 2700);
    same('hippo green: the array doesn\'t start any more: both said, though nothing else is examined', ['toomany', ['bad', ['overrun']], ['bad', ['overrun']]], [$lab->facts['phase'], array_slice(hippoSum($p['disk1']), 0, 2), array_slice(hippoSum($p['parity']), 0, 2)]);
    $p = $step('array-without-parity', 3600);
    same('hippo green: disk1 back, started without parity: its errors aren\'t forgotten though Unraid begins at 0 again', ['look', ['reads'], 20, 'all', 'no_parity'], [$p['disk1']['verdict'], array_column($p['disk1']['cases'], 'sit'), $p['disk1']['cases'][0]['p']['n'] ?? null, $p['disk1']['loss']['one'], $p['disk1']['loss']['why']]);
    same('hippo green: … and the parity disk that was here isn\'t either, though Unraid\'s place looks as if there had never been one', ['look', ['parity_gone'], 'QEMU_HARDDISK_V4HDD300G-P1', $now + 2700 - 900],
        [$p['parity']['verdict'] ?? null, array_column($p['parity']['cases'] ?? [], 'sit'), $p['parity']['cases'][0]['p']['id'] ?? null, $p['parity']['cases'][0]['p']['since'] ?? null]);
    $p = $step('array-without-parity', 33 * 86400);
    same('hippo green: … a month later both are over (second time: they end)', ['ok', false], [$p['disk1']['verdict'], isset($p['parity'])]);
    // Unraid's count begins at 0 with every array start: all runs together, and a second one is counted again
    $s = hippoErrors([], 5, null, $now);
    $s = hippoErrors($s, 7, 5, $now + 60);
    $s = hippoErrors($s, 0, 7, $now + 120);
    $s = hippoErrors($s, 3, 0, $now + 180);
    same('hippo green: Unraid\'s error count over two array starts: 5 before he came, then 7, 0, 3: five he saw coming', 5, hippoGrew($s, $now + 200)['n'] ?? null);
    hardeningRm($tmp);
}

/** A reserve that needs a sick disk is none anybody may promise: whatever makes up for a failed disk reads the others whole */
function testHippoReserveNeedsTheOthers(): void
{
    $tmp = hardeningTmp('hippo-sick');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = array_diff_key(watchDisksIni(), ['tank' => 1, 'tank2' => 1]);
    $ini['disk2'] = ['name' => 'disk2', 'device' => 'sdm', 'id' => 'D2', 'idSb' => 'D2'] + $ini['disk1'];
    $ini['disk3'] = ['name' => 'disk3', 'device' => 'sdn', 'id' => 'D3', 'idSb' => 'D3'] + $ini['disk1'];
    $two = ['parity2' => ['device' => 'sdz', 'id' => 'P2', 'idSb' => 'P2', 'status' => 'DISK_OK']];
    $loss = fn (array $p): array => [$p['loss']['one'], $p['loss']['why'], $p['loss']['with'] ?? []];
    // $sick: what a disk shows two days after the first look; what follows for each card
    $run = function (string $what, array $over, callable $sick) use ($tmp, $ini, $now): array {
        $lab = new HippoLab("$tmp/$what");
        $all = array_replace_recursive($ini, $over);
        foreach (['disk1', 'disk2', 'disk3', 'parity', 'parity2'] as $n) {
            $lab->smart($n, [5 => 0, 197 => 0]);
        }
        $lab->look($all, $now);
        return $lab->look(array_replace_recursive($all, $sick($lab) ?? []), $now + 2 * 86400);
    };
    $errors = fn (string $n): callable => fn (HippoLab $l): array => [$n => ['numErrors' => '900']];
    foreach (['900 new errors' => $errors('disk2'), '800 sectors it can\'t read' => fn (HippoLab $l) => $l->smart('disk2', [5 => 0, 197 => 800]), 'it is gone from the server' => fn (HippoLab $l) => $l->block(['sda', 'sdb', 'sdc', 'sdd', 'sde', 'sdf', 'sdg', 'sdh', 'sdi', 'sdj', 'sdk', 'sdn', 'sdz'])] as $what => $sick) {
        $all = $run(md5($what), [], $sick);
        $why = str_contains($what, 'gone') ? 'doubt_gone' : 'doubt';
        same("hippo sick: one parity disk, disk2 with $what: for every other disk «that I don't know», never «nothing»; its own files parity still carries, unless it is gone", [['unknown', $why, ['disk2']], ['unknown', $why, ['disk2']], $why === 'doubt_gone' ? ['unknown', 'away', []] : ['none', 'parity', []]],
            [$loss($all['disk1']), $loss($all['disk3']), $loss($all['disk2'])]);
        same("hippo sick: … nor «nothing» for parity: without it nothing could give back what disk2 can't be read for", ['unknown', $why, ['disk2'], 'unknown'], [...$loss($all['parity']), $all['parity']['loss']['rebuild']]);
        $all = $run(md5($what . 2), $two, $sick);
        same('hippo sick: … a second parity disk that is free makes up for it, for parity too', [['none', 'parity', []], ['none', 'parity_spare', []], ['none', 'parity_spare', []]], [$loss($all['disk1']), $loss($all['parity']), $loss($all['parity2'])]);
    }
    $all = $run('two sick', $two, fn (HippoLab $l): array => ['disk2' => ['numErrors' => '9'], 'disk3' => ['numErrors' => '9']]);
    same('hippo sick: … not for two sick ones', [['unknown', 'doubt', ['disk2', 'disk3']], ['none', 'parity', []], ['unknown', 'doubt', ['disk2', 'disk3']]], [$loss($all['disk1']), $loss($all['disk2']), $loss($all['parity'])]);
    $all = $run('parity sick', [], $errors('parity'));
    same('hippo sick: … the parity disk itself shows errors: its own failure costs no file', [['unknown', 'doubt', ['parity']], ['none', 'parity_self', []]], [$loss($all['disk1']), $loss($all['parity'])]);
    $all = $run('both', $two, fn (HippoLab $l): array => ['parity2' => ['numErrors' => '9'], 'disk2' => ['numErrors' => '9']]);
    same('hippo sick: … one of two parity disks and a data disk are sick: the well parity disk is the only one that counts', ['unknown', 'doubt', ['disk2']], $loss($all['parity']));
    $all = $run('failed', ['disk1' => ['status' => 'DISK_DSBL']], $errors('disk2'));
    same('hippo sick: a disk that failed already hangs on the sick one: not known', ['unknown', 'doubt', ['disk2']], $loss($all['disk1']));
    // «Rebuild» would read it whole: that board isn't shown (nobody has tried it) — also when the array was started since, and Unraid's count stands at 0 again
    $lab = new HippoLab("$tmp/since");
    $lab->look($ini, $now);
    $lab->look(array_replace_recursive($ini, ['disk2' => ['numErrors' => '40']]), $now + 86400, var: ['x' => '1']);
    $lab->look($ini, $now + 86400 + 900);
    $p = $lab->look(array_replace_recursive($ini, ['disk1' => ['status' => 'DISK_DSBL']]), $now + 2 * 86400)['disk1'];
    same('hippo sick: disk2 had 40 errors, the array was started anew, then disk1 fails: no «rebuild it», and who is meant', [['bad', ['unknown'], 'unknown', 'doubt'], ['disk2']], [hippoSum($p), $p['cases'][0]['p']['with'] ?? null]);

    // pools: the same
    $all = watchDisksIni();
    $z = function (string $section) : array { $z = watchDisksPool('ok'); $leaf = ['name' => 'x', 'vdev_type' => 'disk', 'guid' => '5', 'path' => '/dev/sdi1', 'state' => 'ONLINE', 'read_errors' => '7', 'write_errors' => '0', 'checksum_errors' => '0'];
        if ($section === '') { $m = &$z['tank']['vdevs']['tank']['vdevs']['mirror-0']['vdevs']; $k = array_key_last($m); $m[$k]['read_errors'] = '7'; } else { $z['tank'][$section] = ['x' => $leaf]; } return $z; };
    $p = (new HippoLab("$tmp/z"))->look($all, $now, $z(''))['tank'];
    same('hippo sick: a mirror, ZFS counts errors on one half: whether the other may fail isn\'t known', ['look', 'unknown', 'doubt_pool', ['tank2']], [$p['verdict'], ...$loss($p)]);
    $p = (new HippoLab("$tmp/zc"))->look($all, $now, $z('l2cache'))['tank'];
    same('hippo sick: … on its cache: no file lies on that alone', ['look', 'none', 'reserve', []], [$p['verdict'], ...$loss($p)]);
    $lab = new HippoLab("$tmp/b");
    $uuid = $lab->w->btrfs('ok');
    $b = watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]);
    $lab->look($b, $now);
    $lab->w->btrfs('ok', null, 0, ['stats/2' => ['read_io_errs' => 7]]);
    same('hippo sick: … btrfs, errors that grew', ['unknown', 'doubt_pool', ['tank2']], $loss($lab->look($b, $now + 900)['tank']));
    hardeningRm($tmp);
}

/** An array without a reserve: red only for errors he sees coming, never for a count that stands — and nobody is told to switch off a server that is building */
function testHippoBareArray(): void
{
    $tmp = hardeningTmp('hippo-bare');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = array_replace_recursive(array_diff_key(watchDisksIni(), ['tank' => 1, 'tank2' => 1]), ['parity' => ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP_DSBL']]);
    $err = fn (int $n): array => array_replace_recursive($ini, ['disk1' => ['numErrors' => (string) $n]]);
    $lab = new HippoLab("$tmp/a");
    $say = fn (int $n, int $t): array => array_slice(hippoSum($lab->look($err($n), $now + $t)['disk1']), 0, 2);
    same('hippo bare: no parity disk, wanted so; one error, and none since: a suspicion for a month, never red', [['look', ['reads']], ['look', ['reads']], ['ok', []], ['ok', []]], [$say(1, 0), $say(1, 86400), $say(1, 40 * 86400), $say(1, 200 * 86400)]);
    same('hippo bare: … a new one: red, and still at the next looks, when nobody read the disk', [['bad', ['exposed']], ['bad', ['exposed']], ['bad', ['exposed']]], [$say(2, 201 * 86400), $say(2, 201 * 86400 + 900), $say(2, 204 * 86400)]);
    same('hippo bare: … none since for a week: a suspicion again; the next one is told again (second time)', [['look', ['reads']], ['bad', ['exposed']]], [$say(2, 209 * 86400), $say(3, 210 * 86400)]);
    same('hippo bare: … the array was started anew and none came: a suspicion', ['look', ['reads']], $say(0, 210 * 86400 + 900));
    // the first parity is being built: old errors
    $sync = ['mdResyncPos' => '100', 'mdResyncAction' => 'recon P', 'mdResyncSize' => '1000', 'mdResyncDt' => '3', 'mdResyncDb' => '50'];
    $build = array_replace_recursive(array_diff_key(watchDisksIni(), ['tank' => 1, 'tank2' => 1]), ['parity' => ['status' => 'DISK_INVALID'], 'disk1' => ['numErrors' => '3']]);
    $lab = new HippoLab("$tmp/b");
    $p = $lab->look($build, $now, [], $sync);
    same('hippo bare: parity is being built, three old errors on disk1: no alarm, and nobody sent to a cable or the switch', [['look', ['reads']], ['diag', '@later', 'always'], ['wait', []]],
        [array_slice(hippoSum($p['disk1']), 0, 2), array_column($p['disk1']['cases'][0]['board']['parts'], 0), array_slice(hippoSum($p['parity']), 0, 2)]);
    $p = $lab->look(array_replace_recursive($build, ['disk1' => ['numErrors' => '9']]), $now + 900, [], $sync);
    same('hippo bare: … new ones meanwhile: nobody has tried what is best then — the same on both cards', array_fill(0, 2, ['bad', ['unknown'], ['diag', 'unknown'], 'building', ['disk1']]),
        array_map(fn (string $n): array => [$p[$n]['verdict'], array_column($p[$n]['cases'], 'sit'), array_column($p[$n]['cases'][0]['board']['parts'], 0), $p[$n]['cases'][0]['p']['what'], $p[$n]['cases'][0]['p']['with']], ['disk1', 'parity']));
    hardeningRm($tmp);
}

/** Unraid still shows a disk as mounted whose device the server no longer has: never «nothing stood out» (recorded: pulled-live, array-two-out) */
function testHippoGoneDevice(): void
{
    $tmp = hardeningTmp('hippo-gone');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = diskstateIni('pulled-live');
    $all = array_values(array_filter(array_map(fn (array $d): string => (string) ($d['device'] ?? ''), $ini)));
    $lab = new HippoLab("$tmp/p");
    $z = ['cache' => watchDisksPool('ok', 'cache', ['uso204-a' => 'nvme1n1p1', 'uso204-b' => 'nvme0n1p1'])['cache']];
    $lab->block($all);
    same('hippo gone: a pool of one XFS disk, everything there', ['ok', [], 'all', 'single'], hippoSum($lab->look($ini, $now, $z)['uso204v']));
    $lab->block(array_diff($all, [$ini['uso204v']['device']]));
    $p = $lab->look($ini, $now + 900, $z);
    same('hippo gone: … pulled while in use: Unraid says «Mounted», he says it is gone, and that he has no tested advice', ['Mounted', ['bad', ['away']], ['diag', 'unknown']],
        [$ini['uso204v']['fsStatus'], array_slice(hippoSum($p['uso204v']), 0, 2), array_column($p['uso204v']['cases'][0]['board']['parts'], 0)]);
    same('hippo gone: … the others are as before', ['ok', 'ok'], [$p['disk1']['verdict'], $p['cache']['verdict']]);
    $lab->block([...array_diff($all, [$ini['uso204v']['device']]), 'sdz']);
    same('hippo gone: … plugged in again it has another letter: still gone for Unraid', ['bad', ['away']], array_slice(hippoSum($lab->look($ini, $now + 1800, $z)['uso204v']), 0, 2));
    $lab->block($all);
    same('hippo gone: … back: over', 'ok', $lab->look($ini, $now + 2700, $z)['uso204v']['verdict']);
    // a btrfs mirror's half that is gone: errors counted on it don't make it less bad
    $lab = new HippoLab("$tmp/btrfs");
    $uuid = $lab->w->btrfs('ok');
    $b = watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]);
    $there = array_values(array_filter(array_map(fn (array $d): string => (string) ($d['device'] ?? ''), $b)));
    $lab->block($there);
    $lab->look($b, $now);
    $lab->block(array_diff($there, ['sdi']));
    same('hippo gone: a btrfs mirror, one half gone from the server', ['bad', ['away']], array_slice(hippoSum($lab->look($b, $now + 900)['tank']), 0, 2));
    $lab->w->btrfs('ok', null, 0, ['stats/2' => ['write_io_errs' => 70, 'read_io_errs' => 7]]);
    $p = $lab->look($b, $now + 1800)['tank'];
    same('hippo gone: … then its write errors grow: still red, still «gone», and the errors beside it', ['bad', 'away', true], [$p['verdict'], $p['cases'][0]['sit'], in_array('errors', array_column($p['cases'], 'sit'), true)]);
    // parity out, disk1 dead, and nobody read it since: Unraid counts no error
    $ini = array_replace_recursive(array_intersect_key(diskstateIni('array-two-out'), ['parity' => 1, 'parity2' => 1, 'disk1' => 1, 'disk2' => 1]), ['disk1' => ['numErrors' => '0']]);
    $lab = new HippoLab("$tmp/a");
    $lab->block(array_diff(['sda', 'sdb', 'sdd', 'sde'], [$ini['parity']['device'], $ini['disk1']['device']]));
    $p = $lab->look($ini, $now);
    same('hippo gone: parity out and disk1 gone, though Unraid counts no error yet: red, its own board, and that it is gone', [['bad', ['exposed'], 'all', 'parity_off'], true, ['bad', ['beside']]], [hippoSum($p['disk1']), $p['disk1']['cases'][0]['p']['gone'] ?? null, array_slice(hippoSum($p['parity']), 0, 2)]);
    // with a parity that works: said, without advice
    $ini['parity'] = ['status' => 'DISK_OK', 'numErrors' => '0', 'device' => 'sda'] + $ini['parity'];
    $lab = new HippoLab("$tmp/works");
    $lab->block(['sda', 'sdd', 'sde']);
    $p = $lab->look($ini, $now + 900);
    same('hippo gone: … parity works: gone all the same, but not «nothing protects it»; the others can\'t count on parity', [['bad', ['away'], 'unknown', 'away'], ['unknown', 'doubt_gone']], [hippoSum($p['disk1']), [$p['disk2']['loss']['one'], $p['disk2']['loss']['why']]]);
    $lab = new HippoLab("$tmp/none");
    same('hippo gone: nothing to compare with: nothing is claimed', 'ok', $lab->look($ini, $now)['disk1']['verdict']);
    same('hippo gone: names as the kernel writes them', ['a'], hippoGoneDevices(['a' => ['type' => 'Data', 'device' => 'cciss/c0d1', 'name' => 'a'], 'b' => ['type' => 'Data', 'device' => 'cciss/c0d0', 'name' => 'b'], 'c' => ['type' => 'Flash', 'device' => 'sdq', 'name' => 'c']], (function () use ($tmp): string { @mkdir("$tmp/blk"); touch("$tmp/blk/cciss!c0d0"); return "$tmp/blk"; })()));
    hardeningRm($tmp);
}

/** A pool that is smaller because the user wanted it so: no alarm for ever, a quiet line — his answer at the Night Watchman's counts, and a month without one */
function testHippoShrunk(): void
{
    $tmp = hardeningTmp('hippo-shrunk');
    $now = strtotime('2026-12-24 12:00:00');
    $dev = ['sde1' => 'sdh1', 'sdf1' => 'sdi1'];
    $pool = function (string $case, ?string $txg = null) use ($dev): array {
        $p = json_decode(str_replace(array_map(fn ($d) => "\"\\/dev\\/$d\"", array_keys($dev)), array_map(fn ($d) => "\"\\/dev\\/$d\"", $dev), (string) json_encode(diskstateFixture('zpool', $case)['pools'])), true);
        $x = reset($p);
        return ['tank' => ['name' => 'tank', 'vdevs' => ['tank' => $x['vdevs'][array_key_first($x['vdevs'])]]] + ($txg !== null ? ['txg' => $txg] : []) + $x];
    };
    $ini = watchDisksIni();
    $one = array_replace_recursive($ini, ['tank2' => WATCH_DISK_GONE]);
    $says = fn (array $p): array => [...hippoSum($p), $p['fewer'] ?? null];
    $lab = new HippoLab("$tmp/a");
    $lab->look($ini, $now, $pool('unraid-mirror'));
    $at = fn (int $t): array => $says($lab->look($one, $now + $t, $pool('unraid-mirror-went-on-with-one'))['tank']);
    same('hippo shrunk: nobody answered: a month long it needs the user, then a quiet line with its date — that nothing is left to lose stays said', [['bad', ['shrunk'], 'all', 'single', null], ['bad', ['shrunk'], 'all', 'single', null], ['ok', [], 'all', 'single', $now + 900], ['ok', [], 'all', 'single', $now + 900]],
        [$at(900), $at(29 * 86400), (function () use ($at): array { $at(31 * 86400); return $at(31 * 86400 + 900); })(), $at(300 * 86400)]);
    // answered at the Night Watchman's: quiet at once
    $w = new WatchDisks("$tmp/w");
    $w->round($ini, $now, $pool('unraid-mirror'));
    $w->round($one, $now + 300, $pool('unraid-mirror-went-on-with-one'));
    $b = new HippoLab("$tmp/b");
    $b->known = diskLookMem($w->st['disks']);
    same('hippo shrunk: the Night Watchman told it, not answered yet: needs the user here too', ['bad', ['shrunk']], array_slice(hippoSum($b->look($one, $now + 400, $pool('unraid-mirror-went-on-with-one'))['tank']), 0, 2));
    $w->answer($now + 500);
    $w->round($one, $now + 600, $pool('unraid-mirror-went-on-with-one'));
    $b->known = diskLookMem($w->st['disks']);
    $p = $b->look($one, $now + 700, $pool('unraid-mirror-went-on-with-one'))['tank'];
    same('hippo shrunk: … «all right, this time»: no red and no yellow, since when it runs so', ['ok', [], 'all', 'single', true], [...hippoSum($p), is_int($p['fewer'] ?? null) && $p['fewer'] <= $now + 400]);
    same('hippo shrunk: … the disk is back in it: the line goes', ['ok', [], 'none', 'reserve', null], $says($b->look($ini, $now + 86400, $pool('unraid-mirror', '99999999'))['tank']));
    hardeningRm($tmp);
}

/** The data folder takes nothing — full, or read-only, when its pool dies: the new state comes from RAM, and says that he can't keep it; not even that: he says that he knows nothing */
function testHippoUnsaved(): void
{
    $tmp = hardeningTmp('hippo-unsaved');
    $lab = new HippoLab("$tmp/lab");
    $lab->look(watchDisksIni(), time(), watchDisksPool('ok'));
    $memory = DATA_DIR . '/' . HIPPO_MEMORY;
    $file = deskFile('hippocrash');
    $was = is_file($file) ? file_get_contents($file) : null;
    $slots = HIPPO_T_SLOTS;
    $keep = array_map(fn (string $k) => $GLOBALS[$k], array_combine($slots, $slots));
    $staff = $GLOBALS['agentStaffFile'] ?? null;
    file_put_contents("$tmp/staff.json", '{"hired":{"hippocrash":1}}');
    $settings = $GLOBALS['hippoSettings'] ?? null;
    try {
        [$GLOBALS['hippoPaths'], $GLOBALS['agentStaffFile'], $GLOBALS['hippoRamFile'], $GLOBALS['hippoMapFile'], $GLOBALS['hippoSettings']] = [$lab->paths(), "$tmp/staff.json", "$tmp/ram.json", "$tmp/map.json", []];
        array_map(function (string $k): void { $GLOBALS[$k] = null; }, $slots);
        @unlink($memory);
        writeAtomic($file, jsonEncode(['v' => 1, 'time' => time() - 5 * 86400, 'patients' => []]));
        mkdir("$memory/x", 0700, true);         // nothing can take its place: as in a folder that takes nothing
        $t = time();
        hippoScan(true);
        $s = hippoKept();
        same('hippo unsaved: his memory can\'t be written: the state is the new one all the same, from RAM, and says so', [true, true, true], [$s['time'] >= $t, $s['unsaved'] ?? false, count($s['patients']) > 1]);
        $GLOBALS['hippoRamFile'] = "$tmp/none/ram.json";
        $threw = false;
        try {
            hippoScan(true);
        } catch (RuntimeException) {
            $threw = true;
        }
        check('hippo unsaved: … RAM takes nothing either: the look fails, and with it its process', $threw);
        $GLOBALS['hippoRamFile'] = "$tmp/ram.json";
        rmdir("$memory/x");
        rmdir($memory);
        hippoScan(true);
        same('hippo unsaved: … the folder takes it again: kept there, gone from RAM', [false, false, true], [is_file("$tmp/ram.json"), hippoKept()['unsaved'] ?? false, is_file($memory)]);
        // with the array stopped his memory is out of reach: who is ill goes to the flash with every look, to the disk file there — from nobody who isn't hired, and never as a file of its own
        $GLOBALS['hippoFlashFile'] = "$tmp/flash.json";
        $ill = fn (): array => array_intersect(readJson("$tmp/flash.json")['ill'] ?? [], ['SERIAL-tank']);
        file_put_contents("$tmp/lab/disks.ini", diskstateIniText(watchDisksIni(['tank' => ['numErrors' => '7']])));
        hippoScan(true);
        $none = is_file("$tmp/flash.json");
        file_put_contents("$tmp/flash.json", '{"v":1,"disks":{}}');
        file_put_contents("$tmp/staff.json", '{"hired":{}}');
        hippoScan(true);
        $gone = $ill();
        file_put_contents("$tmp/staff.json", '{"hired":{"hippocrash":1}}');
        hippoScan(true);
        same('hippo ill: a disk with read errors is named on the flash, for the operating table', [false, [], ['SERIAL-tank']], [$none, $gone, array_values($ill())]);
        // nothing at all is known
        unlink($file);
        $GLOBALS['hippoTrouble'] = 'failed';
        $GLOBALS['hippoDone'] = hrtime(true);
        $s = hippoPage(true);
        same('hippo unsaved: no state at all and a look that failed: «I know nothing», no empty page of a server without disks', ['nothing', 'failed', null], [$s['phase'], $s['trouble'], $s['looked']]);
        $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
        check('hippo unsaved: the page: no green «nothing stood out», no green «loses nothing» of a look that failed', str_contains($js, "(trouble() && p.verdict === 'ok') ? 'unseen'") && str_contains($js, "none: live() && !cases(p).some((c) => c.level === 'bad') ? 'ok' : ''") && str_contains($js, 'view.replaceChildren(...troubleNote(), head'));
    } finally {
        foreach ($keep as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        $GLOBALS['agentStaffFile'] = $staff;
        $GLOBALS['hippoSettings'] = $settings;
        unset($GLOBALS['hippoPaths'], $GLOBALS['hippoRamFile'], $GLOBALS['hippoMapFile'], $GLOBALS['hippoFlashFile']);
        is_dir($memory) ? array_map('rmdir', array_filter(["$memory/x", $memory], 'is_dir')) : @unlink($memory);
        $was === null ? @unlink($file) : file_put_contents($file, $was);
        hardeningRm($tmp);
    }
}

/** The Night Watchman is hired after Dr. Hippocrash saw an old state: it doesn't go away with him — he is shown it, and answering there ends it */
function testHippoLaterWatchman(): void
{
    $tmp = hardeningTmp('hippo-later');
    $now = strtotime('2026-12-24 12:00:00');
    $sum = fn (HippoLab $l, array $ini, int $t): array => array_slice(hippoSum($l->look($ini, $now + $t)['tank']), 0, 2);
    foreach (['he looked again before the answer' => true, 'he didn\'t look in between' => false] as $what => $between) {
        $dir = "$tmp/" . md5($what);
        $lab = new HippoLab("$dir/lab");
        $uuid = $lab->w->btrfs('ok', null, 0, ['generation' => '900']);
        $ini = watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]);
        $lab->look($ini, $now);
        $lab->w->btrfs('ok', null, 0, ['generation' => '400']);
        $sum($lab, $ini, 900);
        // he comes, and knows nothing of what was before
        $w = new WatchDisks("$dir/w");
        $w->btrfs('ok', null, 0, ['generation' => '400']);
        $w->round($ini, $now + 1000);
        $lab->known = diskLookMem($w->st['disks']);
        same("hippo later: $what: a Night Watchman without that history: the old state stays open", ['bad', ['split']], $sum($lab, $ini, 1200));
        // as his round really begins: what Dr. Hippocrash has open is shown to him
        $h = $lab->memory['disks'];
        @mkdir("$dir/data", 0700, true);
        file_put_contents("$dir/data/hippocrash-memory.json", json_encode(['disks' => $h]));
        $w = new WatchDisks("$dir/w2");
        $w->btrfs('ok', null, 0, ['generation' => '400']);
        $w->st = ['disks' => ['v' => 1] + array_diff_key(diskLookSeed(diskLookMem(null), "$dir/data", true), ['new' => 1])];
        same("hippo later: $what: … shown to him at his first round: he books it, so there is a place to answer", ['hw_member_split!'], $w->round($ini, $now + 1300)[1]);
        $lab->known = diskLookMem($w->st['disks']);
        $between && same("hippo later: $what: … open for both", ['bad', ['split']], $sum($lab, $ini, 1400));
        $w->answer($now + 1500);
        $w->round($ini, $now + 1600);
        $w->round($ini, $now + 1900);
        $w->round($ini, $now + 2200);
        $lab->known = diskLookMem($w->st['disks']);
        same("hippo later: $what: … answered there: over here too", ['ok', []], $sum($lab, $ini, 2300));
        $lab->known = null;
        same("hippo later: $what: … and it stays so when he is let go", ['ok', []], $sum($lab, $ini, 3300));
    }
    // he knows the pool himself, or nobody has anything open: his memory is his own
    $mine = diskLookMem($w->st['disks']);
    same('hippo later: whatever he saw himself isn\'t touched', $mine, diskLookSeed($mine, "$dir/data", true));
    same('hippo later: … nor anything while Dr. Hippocrash doesn\'t work here', diskLookMem(null), diskLookSeed(diskLookMem(null), "$dir/data", false));
    hardeningRm($tmp);
}

/** A pool got smaller, and that was fine — then ONE MORE disk goes: that is news, whatever was answered before */
function testHippoOneMoreGone(): void
{
    $tmp = hardeningTmp('hippo-more');
    $now = strtotime('2026-12-24 12:00:00');
    $day = 86400;
    $base = watchDisksIni();
    $names = ['tank', 'tank2', 'tank3', 'tank4'];
    $dev = ['tank' => 'sdh', 'tank2' => 'sdi', 'tank3' => 'sdj', 'tank4' => 'sdk'];
    // the pool with these disks: a mirror, or the one left alone
    $ini = function (array $there) use ($base, $names, $dev): array {
        $out = $base;
        foreach ($names as $n) {
            $d = ['name' => $n, 'device' => $dev[$n], 'id' => "SERIAL-$n", 'idSb' => "SERIAL-$n", 'deviceSb' => "{$dev[$n]}1"] + $base[$n === 'tank' ? 'tank' : 'tank2'];
            $out[$n] = in_array($n, $there, true) ? $d : WATCH_DISK_GONE + $d;
        }
        return $out;
    };
    $txg = 1000;
    $pool = function (array $there) use ($dev, &$txg): array {
        $leaf = [];
        foreach ($there as $n) {
            $leaf[$n] = ['name' => $n, 'vdev_type' => 'disk', 'guid' => '9' . crc32($n), 'path' => "/dev/{$dev[$n]}1", 'state' => 'ONLINE', 'read_errors' => '0', 'write_errors' => '0', 'checksum_errors' => '0'];
        }
        $v = count($leaf) === 1 ? $leaf : ['mirror-0' => ['name' => 'mirror-0', 'vdev_type' => 'mirror', 'guid' => '55', 'state' => 'ONLINE', 'vdevs' => $leaf]];
        return ['tank' => ['name' => 'tank', 'state' => 'ONLINE', 'pool_guid' => '77', 'txg' => (string) (++$txg), 'error_count' => '0', 'vdevs' => ['tank' => ['name' => 'tank', 'vdev_type' => 'root', 'guid' => '77', 'state' => 'ONLINE', 'vdevs' => $v]]]];
    };
    $say = function (HippoLab $l, array $there, int $t) use ($ini, $pool, $now): array {
        $p = $l->look($ini($there), $now + $t, $pool($there))['tank'];
        return [$p['verdict'], array_column($p['cases'], 'sit'), $p['fewer'] ?? null];
    };
    [$four, $three, $two, $one] = [$names, ['tank', 'tank2', 'tank3'], ['tank', 'tank2'], ['tank']];
    $red = ['bad', ['shrunk'], null];
    $quiet = fn (int $t): array => ['ok', [], $now + $t];

    // alone: a month without an answer is one
    $lab = new HippoLab("$tmp/a");
    $say($lab, $three, 0);
    same('hippo more: a mirror of three, one goes: red, after a month a quiet line', [$red, $quiet(900)], [$say($lab, $two, 900), (function () use ($say, $lab, $two, $day): array { $say($lab, $two, 31 * $day); return $say($lab, $two, 40 * $day); })()]);
    same('hippo more: … on day 41 a second one goes: red again, not «running with one disk less»', [$red, $red], [$say($lab, $one, 41 * $day), $say($lab, $one, 41 * $day + 900)]);
    same('hippo more: … for a month of its own', [$red, $quiet(41 * $day)], [$say($lab, $one, 70 * $day), (function () use ($say, $lab, $one, $day): array { $say($lab, $one, 72 * $day); return $say($lab, $one, 72 * $day + 900); })()]);
    // the same disk comes back, and goes once more
    $lab = new HippoLab("$tmp/b");
    $say($lab, $three, 0);
    $say($lab, $two, 900);
    $say($lab, $two, 31 * $day);
    same('hippo more: the disk comes back: no line; it goes once more: red again (second time)', [$quiet(900), ['ok', [], null], $red], [$say($lab, $two, 32 * $day), $say($lab, $three, 33 * $day), $say($lab, $two, 34 * $day)]);
    // two wanted, the third not
    $lab = new HippoLab("$tmp/c");
    $say($lab, $four, 0);
    $say($lab, $two, 900);
    $say($lab, $two, 31 * $day);
    same('hippo more: two gone and wanted so, the third not', [$quiet(900), $red], [$say($lab, $two, 32 * $day), $say($lab, $one, 33 * $day)]);
    // one of the two comes back: fewer missing is no news; it goes again: news
    $lab = new HippoLab("$tmp/d");
    $say($lab, $four, 0);
    $say($lab, $two, 900);
    $say($lab, $two, 31 * $day);
    $say($lab, $two, 32 * $day);
    same('hippo more: … one of them comes back: still quiet; and goes again: red', [['ok', []], $red], [array_slice($say($lab, $three, 33 * $day), 0, 2), $say($lab, $two, 34 * $day)]);

    // with the Night Watchman, who was answered: his answer was for the first one
    $lab = new HippoLab("$tmp/e");
    $w = new WatchDisks("$tmp/w");
    $round = function (array $there, int $t) use ($w, $lab, $ini, $pool, $now): void { $w->round($ini($there), $now + $t, $pool($there)); $lab->known = diskLookMem($w->st['disks']); };
    $round($three, 0);
    $say($lab, $three, 10);
    $round($two, 900);
    $first = $say($lab, $two, 910);
    $w->answer($now + 1000);
    $round($two, 1200);
    same('hippo more: told by the Night Watchman; answered there: quiet at once', [$red, ['ok', []]], [$first, array_slice($say($lab, $two, 1300), 0, 2)]);
    same('hippo more: … 40 days later a second one goes: red, also before his next round', $red, $say($lab, $one, 41 * $day));
    $round($one, 41 * $day + 300);
    same('hippo more: … and after it, where he tells it anew', [$red, 1], [$say($lab, $one, 41 * $day + 400), count(array_filter($w->book, 'watchmanOpen'))]);
    $w->answer($now + 41 * $day + 500);
    $round($one, 41 * $day + 600);
    same('hippo more: … answered too: quiet', ['ok', []], array_slice($say($lab, $one, 41 * $day + 700), 0, 2));
    // one more that nobody can name: the pool has fewer devices
    $x = fn (string $id): array => ['members' => ['zfs:77:shrunk' => ['sit' => 'shrunk', 'id' => $id, 'pool' => 'tank']], 'pools' => ['tank'], 'names' => ['tank']];
    $k = hippoAnswered([], $x('A'), $now, ['tank' => 3]);
    $k = hippoAnswered($k, $x('A'), $now + 31 * $day, ['tank' => 3]);
    $anew = hippoAnswered($k, $x('A'), $now + 32 * $day, ['tank' => 2]);
    $his = ['zfs:77:shrunk' => ['sit' => 'shrunk', 'id' => 'A', 't' => $now, 'ok' => true]];
    same('hippo more: … one nobody can name: the pool has a device less: begins anew, whatever was answered for fewer', [true, [$now + 32 * $day, false], [$now + 32 * $day, false]],
        [!empty($k['zfs:77:shrunk']['ok']), array_values(hippoKnown($anew, $his)['zfs:77:shrunk']), array_values(hippoKnown(hippoAnswered($anew, $x('A'), $now + 33 * $day, ['tank' => 0]), $his)['zfs:77:shrunk'])]);
    hardeningRm($tmp);
}

/** A copy at a partner without the datasets in the share is not the whole share — said as on every desk, from what the engine sent */
function testHippoPartner(): void
{
    $info = fn (array $partners, array $lacks): array => ['level' => 'local', 'set' => 'local', 'why' => [], 'since' => null, 'partners' => $partners, 'missed' => [], 'targets' => []] + ($lacks ? ['lacks' => $lacks] : []);
    $t = ['partner' => ['basel' => ['share:Fotos' => ['ok' => true, 'time' => 1700]]]];
    $x = hippoSaved('Fotos', $info(['Basel'], [['name' => 'Basel', 'list' => ['2024', 'Roh']]]), $t);
    same('hippo partner: only at Basel, two datasets stayed here: they are named, and the share is not saved whole', ['partner', ['Basel'], ['2024', 'Roh'], 2, false], [$x['kind'], $x['names'], $x['less'] ?? null, $x['less_n'] ?? null, hippoWhole($x)]);
    $y = hippoSaved('Fotos', $info(['Basel', 'Thun'], [['name' => 'Basel', 'list' => ['2024']]]), $t);
    same('hippo partner: … Thun has all of it: he counts', [['Thun'], null, true], [$y['names'], $y['less'] ?? null, hippoWhole($y)]);
    $z = hippoSaved('Fotos', $info(['Basel', 'Thun'], [['name' => 'Basel', 'list' => ['2024']], ['name' => 'Thun', 'list' => ['2024', 'Roh']]]), $t);
    same('hippo partner: … each lacks something: all of it is named', [['Basel', 'Thun'], ['2024', 'Roh']], [$z['names'], $z['less']]);
    same('hippo partner: a share saved only in part stands after the unsaved ones, before those saved whole, and weighs less than one without a copy', [['none', 'part', 'whole'], true],
        [array_column(hippoShares(['whole', 'part', 'none'], ['whole' => $y, 'part' => $x, 'none' => ['kind' => 'none']]), 'name'),
         hippoScore(['one' => 'all', 'shares' => [['name' => 'a'] + $x]]) < hippoScore(['one' => 'all', 'shares' => [['name' => 'a', 'kind' => 'none']]])
            && hippoScore(['one' => 'all', 'shares' => [['name' => 'a'] + $x]]) > hippoScore(['one' => 'all', 'shares' => [['name' => 'a', 'kind' => 'offsite']]])]);
    // from the engine's results, by the function every desk uses
    $set = ['general' => ['dumps_share' => ['x']], 'kopia' => ['enabled' => ['no']], 'partner|aabbccdd' => ['name' => ['Basel']], 'share|Fotos' => ['mode' => ['snapshot'], 'partner' => ['aabbccdd']]];
    $truth = ['runs' => 3, 'cleared' => null, 'no_snaps' => [], 'new' => [], 'parts' => [], 'unheld' => [], 'archive_out' => [], 'targets' => [], 'last_start' => 900, 'children' => [], 'kopia' => ['good' => [], 'level' => 'offsite'],
        'partner' => ['aabbccdd' => ['share:Fotos' => ['ok' => true, 'why' => '', 'code' => '', 'time' => 1700, 'left' => ['Fotos/2024', 'Fotos/Roh', 'Musik/x']]]]];
    $x = hippoSaved('Fotos', backupProtectionInfo('/mnt/user/Fotos', $set, [], $truth), $truth);
    same('hippo partner: … as the engine reports it', ['partner', 1700, ['Basel'], ['2024', 'Roh'], false], [$x['kind'], $x['at'] ?? null, $x['names'], $x['less'] ?? null, hippoWhole($x)]);
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    check('hippo partner: … the page counts it apart, in another colour than «saved»', str_contains($js, "T('loss.partly', { n: some })") && str_contains($js, "whole(x) ? 'yes' : saved(x) ? 'part' : lost(x) ? 'no' : 'open'"));
    // where he only doesn't know, the page doesn't say that it is lost
    check('hippo saved: no backup set up here, or only a copy on this server: not known, never «no backup»', str_contains($js, "const lost = (x) => !saved(x) && !['server', 'unset'].includes(x.kind);") && str_contains($js, "filter(lost).length"));
    $flat = [];
    foreach (['de' => 'kein Backup\\.', 'en' => 'no backup\\.', 'fr' => 'aucune sauvegarde\\.', 'es' => 'sin copia', 'it' => 'nessun backup'] as $lang => $no) {
        $w = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/hippocrash/lang/$lang.json"), true);
        foreach (['loss.unsure', 'loss.unset', 'fall.open', 'fall.unset', 'saved.unset', 'saved.server', 'home.unset', 'home.heads_unset'] as $k) {
            if (!isset($w[$k]) || preg_match("/^$no|: $no/i", implode("\n", (array) $w[$k]) . '.')) {
                $flat[] = "$lang $k";
            }
        }
    }
    same('hippo saved: … in none of the languages', [], $flat);
    $demo = fn (string $of): array => array_column(json_decode((string) file_get_contents(OFFICE_DIR . "/tests/ui/demo/hippocrash-$of.json"), true)['patients'], null, 'name');
    same('hippo loss: a disk whose header is broken: parity gives that back as it is, so nobody promises that nothing is lost', ['unknown', 'filed', ['disk1']], [($l = $demo('head-lost')['disk1']['loss'])['one'], $l['why'], $l['with'] ?? null]);
    check('hippo loss: … while a board says what to be careful with, nothing below it says «put in a new one»', (bool) preg_match("/function replaceText\(p\) \{\n.*\n  if \(cases\(p\)\.some\(\(c\) => c\.level === 'bad'\)\) return \[T\('fall\.board'\)/", $js));
    check('hippo smart: a solid-state disk\'s hours are never shown as its age', str_contains($js, "turns(d) && num(d.hours) ? T('smart.run'") && !str_contains($js, 'smart.col.age'));
}

/** The last parity check found errors: a sentence, no alarm — not while one runs, not after a rebuild */
function testHippoParityCheck(): void
{
    $v = ['sbSyncErrs' => '5000', 'sbSynced' => '1700000000', 'sbSynced2' => '1700050000', 'mdResyncPos' => '0', 'mdResyncAction' => 'check P'];
    same('hippo check: found errors; none; a rebuild was the last; one runs; never one', [['t' => 1700050000, 'n' => 5000], null, null, null, null],
        [hippoCheck($v, []), hippoCheck(['sbSyncErrs' => '0'] + $v, []), hippoCheck(['mdResyncAction' => 'recon D1'] + $v, []), hippoCheck(['mdResyncPos' => '7'] + $v, ['parity' => ['what' => 'check']]), hippoCheck(['sbSynced' => '0', 'sbSynced2' => '0'] + $v, [])]);
    $tmp = hardeningTmp('hippo-check');
    $lab = new HippoLab($tmp);
    $keep = $GLOBALS['hippoSettings'] ?? null;
    $GLOBALS['hippoSettings'] = [];
    $p = $lab->look(array_diff_key(watchDisksIni(), ['tank' => 1, 'tank2' => 1]), 1700060000, [], $v);
    $s = hippoState($lab->facts, [], null);
    $GLOBALS['hippoSettings'] = $keep;
    same('hippo check: … the page gets it, and nobody turns red', [['t' => 1700050000, 'n' => 5000], ['ok', [], 'none', 'parity']], [$s['array']['check'], hippoSum($p['disk1'])]);
    hardeningRm($tmp);
}

/** The agent never waits for a disk: the look is a process of its own, the page gets the last state at once — and a pool that gave no answer isn't asked twice */
function testHippoOwnProcess(): void
{
    $tmp = hardeningTmp('hippo-own');
    $slots = HIPPO_T_SLOTS;
    $keep = array_map(fn (string $k) => $GLOBALS[$k], array_combine($slots, $slots));
    $file = deskFile('hippocrash');
    $was = is_file($file) ? file_get_contents($file) : null;
    try {
        array_map(function (string $k): void { $GLOBALS[$k] = null; }, $slots);
        $GLOBALS['hippoCommand'] = ['sh', '-c', 'sleep 30'];
        writeAtomic($file, jsonEncode(['v' => 1, 'time' => 5, 'patients' => []]));
        $t = hrtime(true);
        $s = hippoPage(true);
        check('hippo own: the page: the last state at once, the new look under way', $s !== null && $s['time'] === 5 && $s['looking'] === true && hrtime(true) - $t < 5e8, json_encode($s));
        $first = $GLOBALS['hippoLook']['process'] ?? null;
        $s = hippoPage(true);
        check('hippo own: … asked again meanwhile: the same look, no second one', $first !== null && $GLOBALS['hippoLook']['process'] === $first && $s['looking'] === true);
        same('hippo own: … nobody lets him go while it writes', 'hippo_looking', hippoBusy());
        $GLOBALS['hippoLook']['until'] = 0;
        $GLOBALS['hippoNext'] = hrtime(true) + 9e12;
        hippoTick(true, true);
        $s = hippoPage(true);
        check('hippo own: … over its time: left behind, and the page is told that it never came back', $s['trouble'] === 'hung' && $s['looking'] === false && hrtime(true) - $t < 2e9, json_encode($s));
        runLeftSweep();
        // one that ends: what is asked for right after it gets what it made — or is told that it made nothing
        $run = function (string $sh, bool $page) use ($file): array {
            $GLOBALS['hippoCommand'] = ['sh', '-c', $sh];
            $GLOBALS['hippoDone'] = null;
            hippoLookStart($page);
            for ($i = 0; $i < 300 && $GLOBALS['hippoLook'] !== null; $i++) {
                usleep(10000);
                hippoReap(true);
            }
            $s = hippoPage(true);
            return [$s['trouble'], $s['looking'], $s['time'] === 5 ? 'old' : 'new'];
        };
        $new = 'printf \'{"v":1,"time":%s,"patients":[]}\' "$(date +%s)" > ' . escapeshellarg($file);
        same('hippo own: … it failed (the data folder full or read-only: no result): the old state is never handed on as a new one', ['failed', false, 'old'], $run('exit 1', true));
        same('hippo own: … it ended well and left no state newer than its start: failed too', ['failed', false, 'old'], $run('exit 0', true));
        same('hippo own: … failed a second time: still said', ['failed', false, 'old'], $run('exit 1', true));
        same('hippo own: … one of his own that had nothing new to write: no trouble', [null, false, 'old'], $run('exit 0', false));
        same('hippo own: … one that brought a state: no trouble, and no new look at once', [null, false, 'new'], $run($new, true));
        same('hippo own: … and one that fails after it: said again (second time)', ['failed', false, 'new'], [$run('exit 1', false)[0], false, 'new']);
        writeAtomic($file, jsonEncode(['v' => 1, 'time' => 5, 'patients' => []]));
        $GLOBALS['hippoTrouble'] = null;
        $GLOBALS['hippoLook'] = null;
        $GLOBALS['hippoDone'] = null;
        same('hippo own: not hired: nothing is started', [null, 5], [hippoPage(false)['looking'] ? 'started' : null, hippoPage(false)['time']]);
        // a pool that gives no answer: asked once a look, not looked at, no reserve claimed
        $lab = new HippoLab("$tmp/silent");
        $uuid = $lab->w->btrfs('ok');
        file_put_contents("$tmp/silent/btrfs", "#!/bin/sh\necho \"\$*\" >> '$tmp/silent/asked'\nexit 1\n");
        $p = $lab->look(watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]), time())['tank'];
        same('hippo own: a btrfs that gives no answer: asked once, not examined, its reserve not known', [1, ['unseen', [], 'unknown']], [count(array_filter($lab->asked(), fn (string $a): bool => str_contains($a, 'stats'))), array_slice(hippoSum($p), 0, 3)]);
    } finally {
        foreach ($keep as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        unset($GLOBALS['hippoCommand']);
        $was === null ? @unlink($file) : file_put_contents($file, $was);
        hardeningRm($tmp);
    }
}

/** An encrypted btrfs disk of the array, awake: it is looked at like any other — it never was until 2.1.0 («not examined») — and old errors in its counters are no suspicion */
function testHippoBtrfsCrypt(): void
{
    $now = 1800000000;
    $lab = new HippoLab($tmp = hardeningTmp('hippo-crypt'));
    try {
        $lab->block(['sdb']);
        WatchDisks::mapper("$tmp/block", ['dm-0' => 'md1p1']);
        $own = fn (int $n): string => $lab->w->btrfs('unraid-went-on-with-one', null, 0, ['stats/1' => ['device' => '/dev/mapper/md1p1', 'read_io_errs' => $n]]);
        $ini = watchDisksIni(['disk1' => ['fsType' => 'luks:btrfs', 'luksState' => '1', 'deviceSb' => 'mapper/md1p1', 'device' => 'sdb']]);
        $see = fn (int $t, array $over = []): array => (fn (array $p): array => [$p['verdict'], $p['looked'], array_column($p['cases'], 'sit')])($lab->look(array_replace_recursive($ini, $over), $t)['disk1']);
        $own(500);
        same('hippo btrfs crypt: awake: examined, nothing stood out', ['ok', $now, []], $see($now));
        same('hippo btrfs crypt: … asleep: as of the last look', ['asleep', $now, []], $see($now + 900, ['disk1' => ['spundown' => '1']]));
        $own(503);
        same('hippo btrfs crypt: … its errors grow: a suspicion', ['look', $now + 1800, ['errors']], $see($now + 1800));
    } finally {
        hardeningRm($tmp);
    }
}

/** What is in none of the known situations is said to be unknown — never guessed */
function testHippoUnknown(): void
{
    $tmp = hardeningTmp('hippo-unknown');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = fn (array $over = []) => array_diff_key(watchDisksIni($over), ['tank' => 1, 'tank2' => 1]);
    foreach (['DISK_WRONG', 'DISK_SOMETHING_NEW', ...(isset(DISKSTATE_ARRAY_TRIED['disabled']) ? [] : DISKSTATE_DISABLED)] as $status) {
        $p = (new HippoLab("$tmp/$status"))->look($ini(['disk1' => ['status' => $status] + ($status === 'DISK_NP_DSBL' ? ['device' => '', 'id' => ''] : [])]), $now)['disk1'];
        same("hippo unknown: an array disk Unraid calls $status: needs the user, no advice but to change nothing and ask", ['bad', 'unknown', $status, ['diag', 'unknown']],
            [$p['verdict'], $p['cases'][0]['sit'], $p['cases'][0]['p']['status'], array_column($p['cases'][0]['board']['parts'], 0)]);
    }
    // once recorded (DISKSTATE_ARRAY_TRIED): the boards of the office
    $known = function (array $over, string $name) use ($tmp, $ini, $now): array {
        $lab = new HippoLab("$tmp/" . md5(json_encode($over) . $name));
        $lab->tried = ['disabled' => 'x', 'unbuilt' => 'x', 'parity_off' => 'x', 'exposed' => 'x', 'overrun' => 'x'];
        $p = $lab->look($ini($over), $now)[$name];
        return [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['board']['parts'][1][0] ?? null, $p['loss']['one']];
    };
    $off = ['status' => 'DISK_DSBL'];
    same('hippo unknown: … recorded: a disabled disk that parity carries; the parity disk; both at once', [['bad', ['disabled'], 'disabled', 'held'], ['bad', ['parity_off'], 'parity_off', 'none'], ['bad', ['overrun'], 'overrun', 'unknown']],
        [$known(['disk1' => $off], 'disk1'), $known(['parity' => $off], 'parity'), $known(['disk1' => $off, 'parity' => $off], 'disk1')]);
    same('hippo unknown: … disabled and its content can\'t be mounted: the board that was there before', ['emulated'], $known(['disk1' => $off + ['fsStatus' => 'Unmountable: wrong or no file system']], 'disk1')[1]);
    // ZFS counts errors on a device that still works: 2.0.4 has no situation for it — «nothing stood out» would be wrong
    $z = watchDisksPool('ok');
    $z['tank']['vdevs']['tank']['vdevs']['mirror-0']['vdevs']['uso204-a']['checksum_errors'] = '1.4K';
    $p = (new HippoLab("$tmp/z"))->look(watchDisksIni(), $now, $z)['tank'];
    same('hippo unknown: ZFS counts checksum errors on a disk that works', ['look', ['unknown'], 'zfs_devs', 'tank'], [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['what'] ?? null, $p['cases'][0]['p']['devs'] ?? null]);
    $z = watchDisksPool('ok');
    $z['tank']['error_count'] = '3';
    $p = (new HippoLab("$tmp/zf"))->look(watchDisksIni(), $now, $z)['tank'];
    same('hippo unknown: … damaged files', ['look', 'zfs_files', 3], [$p['verdict'], $p['cases'][0]['p']['what'] ?? null, $p['cases'][0]['p']['n'] ?? null]);
    // ZFS doesn't answer: not examined — never «nothing stood out», never a reserve
    $p = (new HippoLab("$tmp/none"))->look(watchDisksIni(), $now, [])['tank'];
    same('hippo unknown: ZFS gives no answer: not examined, its reserve unknown', ['unseen', [], 'unknown', 'unread'], hippoSum($p));
    // a pool set up without any disk in it
    $p = (new HippoLab("$tmp/empty"))->look(watchDisksIni(['tank' => WATCH_DISK_GONE + ['fsStatus' => '-'], 'tank2' => WATCH_DISK_GONE]), $now)['tank'];
    same('hippo unknown: a pool without a disk', ['bad', ['unknown'], 'nodisk'], [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['what'] ?? null]);
    hardeningRm($tmp);
}

/** btrfs: errors that grew are a suspicion for a month, or until a clean scrub; a half that may hold the newer files: never which one is old */
function testHippoBtrfs(): void
{
    $tmp = hardeningTmp('hippo-btrfs');
    $now = strtotime('2026-12-24 12:00:00');
    $lab = new HippoLab($tmp);
    $uuid = $lab->w->btrfs('ok');
    $ini = watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]);
    same('hippo btrfs: a mirror as it should be', ['ok', [], 'none', 'reserve'], hippoSum($lab->look($ini, $now)['tank']));
    $lab->w->btrfs('ok', null, 0, ['stats/2' => ['read_io_errs' => 7]]);
    $p = $lab->look($ini, $now + 900)['tank'];
    same('hippo btrfs: seven new errors on one of its disks', ['look', ['errors'], 7, 'tank2'], [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['grew'] ?? null, $p['cases'][0]['p']['name'] ?? null]);
    same('hippo btrfs: … still said a week later, though nothing new came', ['look', ['errors']], array_slice(hippoSum($lab->look($ini, $now + 7 * 86400)['tank']), 0, 2));
    $lab->w->btrfs('ok', 'scrub-again', $now + 8 * 86400, ['stats/2' => ['read_io_errs' => 7]]);
    $lab->look($ini, $now + 9 * 86400);
    same('hippo btrfs: … a scrub since then found nothing: over (second time)', ['ok', []], array_slice(hippoSum($lab->look($ini, $now + 9 * 86400 + 900)['tank']), 0, 2));
    $lab->w->btrfs('ok', 'scrub-again', $now + 8 * 86400, ['stats/2' => ['read_io_errs' => 9]]);
    same('hippo btrfs: … and errors after it: said again', ['look', ['errors']], array_slice(hippoSum($lab->look($ini, $now + 10 * 86400)['tank']), 0, 2));

    // the pool runs on a state below the highest seen: only `split` speaks, nothing sends anybody to assign or replace
    $two = new HippoLab("$tmp/split");
    $two->w->btrfs('ok', null, 0, ['generation' => '900']);
    $two->look($ini, $now);
    $two->w->btrfs('ok', null, 0, ['generation' => '400']);
    $p = $two->look($ini, $now + 900)['tank'];
    same('hippo btrfs: an older state than seen before: stop, write nothing, ask; its reserve isn\'t promised', [['bad', ['split'], 'unknown', 'split'], ['diag', 'split', 'always']], [hippoSum($p), array_column($p['cases'][0]['board']['parts'], 0)]);
    same('hippo btrfs: … it stays while nobody answers', 'bad', $two->look($ini, $now + 20 * 86400)['tank']['verdict']);
    $two->look($ini, $now + 31 * 86400);
    $late = $two->look($ini, $now + 400 * 86400)['tank'];
    same('hippo btrfs: … a month later nobody is told to stop the array any more — but it never goes by itself: newer files may still lie on the other disk', [['look', ['split'], 'unknown', 'split'], ['diag', '@split_old', 'always'], $now + 900],
        [hippoSum($late), array_column($late['cases'][0]['board']['parts'], 0), $late['cases'][0]['p']['since']]);
    $two->w->btrfs('ok', null, 0, ['generation' => '901']);
    same('hippo btrfs: … nor because it was written to so long that its number is as high as ever: that says nothing about whose files these are', ['look', ['split']], array_slice(hippoSum($two->look($ini, $now + 401 * 86400)['tank']), 0, 2));
    // answered at the Night Watchman's: it counts here at once
    $w = new WatchDisks("$tmp/w");
    $w->btrfs('ok', null, 0, ['generation' => '900']);
    $w->round($ini, $now);
    $w->btrfs('ok', null, 0, ['generation' => '400']);
    $w->round($ini, $now + 300);
    $w->answer($now + 400);
    $w->round($ini, $now + 600);
    $w->round($ini, $now + 900);
    $three = new HippoLab("$tmp/three");
    $three->w->btrfs('ok', null, 0, ['generation' => '400']);
    $three->known = diskLookMem($w->st['disks']);
    same('hippo btrfs: … answered at the Night Watchman\'s: over for him too', ['ok', []], array_slice(hippoSum($three->look($ini, $now + 1200)['tank']), 0, 2));
    hardeningRm($tmp);
}

/** SMART: what grew is a suspicion — cable or disk —, what stands is only shown */
function testHippoSmart(): void
{
    $tmp = hardeningTmp('hippo-smart');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = array_diff_key(watchDisksIni(), ['tank' => 1, 'tank2' => 1]);
    $lab = new HippoLab($tmp);
    $lab->smart('disk1', [5 => 8, 188 => 3, 197 => 0, 199 => 400]);
    $p = $lab->look($ini, $now)['disk1'];
    same('hippo smart: high values that never go back, at the first look: no suspicion, but shown with «watched since»', ['ok', [['5', 8, 0], ['188', 3, 0], ['199', 400, 0]], $now], [$p['verdict'], $p['smart']['disk1']['v'], $p['smart']['disk1']['from']]);
    $lab->smart('disk1', [5 => 8, 188 => 3, 197 => 0, 199 => 412]);
    $p = $lab->look($ini, $now + 5 * 86400)['disk1'];
    same('hippo smart: twelve new transfer errors: the cable, not «replace it»', ['look', ['crc'], 12, $now + 5 * 86400, ['diag', '@crc', 'hands', 'always']],
        [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['n'], $p['cases'][0]['p']['since'], array_column($p['cases'][0]['board']['parts'], 0)]);
    same('hippo smart: … a month without a new one: over', 'ok', $lab->look($ini, $now + 36 * 86400)['disk1']['verdict']);
    $lab->smart('disk1', [5 => 10, 188 => 7, 197 => 0, 199 => 412]);
    $p = $lab->look($ini, $now + 37 * 86400)['disk1'];
    same('hippo smart: replaced sectors and timeouts that grew: the disk itself — the same values as the Night Watchman\'s', ['look', ['wear'], ['5' => 2, '188' => 4], array_keys(array_filter(WATCH_HW_WEAR_ATA))], [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['grew'], hippoWear()]);
    // another disk in the same place has counters of its own
    $lab->smart('disk1', [5 => 90, 188 => 90, 197 => 0, 199 => 900]);
    same('hippo smart: another disk in its place: watched anew', 'ok', $lab->look(array_replace_recursive($ini, ['disk1' => ['id' => 'NEW', 'idSb' => 'NEW']]), $now + 38 * 86400)['disk1']['verdict']);
    // sectors it can't read right now: any at all, grown or not, for as long as they are there
    $sick = new HippoLab("$tmp/pending197");
    $sick->smart('disk1', [5 => 0, 197 => 24]);
    $sick->look($ini, $now);
    $p = $sick->look($ini, $now + 90 * 86400)['disk1'];
    $sick->smart('disk1', [5 => 0, 197 => 0]);
    same("hippo smart: 24 of 197 that never grew: places it can't read right now — a suspicion, also after months; written anew: over", [['look', ['wear'], ['197' => 24], []], ['ok', []]],
        [[$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['pending'] ?? null, $p['cases'][0]['p']['grew'] ?? null], array_slice(hippoSum($sick->look($ini, $now + 91 * 86400)['disk1']), 0, 2)]);
    // on many disks 198 never goes back, also when nothing is unreadable any more: as all others it is judged by its growth
    $old = new HippoLab("$tmp/offline198");
    $old->smart('disk1', [5 => 0, 198 => 24]);
    $first = $old->look($ini, $now)['disk1']['verdict'];
    $old->smart('disk1', [5 => 0, 198 => 25]);
    $p = $old->look($ini, $now + 86400)['disk1'];
    same('hippo smart: 24 of 198 that stand there: no suspicion for ever; one more: a suspicion; a month later: over', ['ok', ['look', ['198' => 1]], 'ok'], [$first, [$p['verdict'], $p['cases'][0]['p']['grew'] ?? null], $old->look($ini, $now + 33 * 86400)['disk1']['verdict']]);
    // the disk itself says it fails: no alarm while another makes up for it, red where none does — never for parity, no file lies on it
    $fails = "184 End-to-End_Error        0x0032   001   001   097    Old_age   Always   FAILING_NOW 99\n";
    $bare = array_replace_recursive($ini, ['parity' => ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP_DSBL']]);
    $say = function (string $dir, array $ini, string $who) use ($tmp, $now, $fails): array {
        $lab = new HippoLab("$tmp/$dir");
        $lab->smart($who, [5 => 0], $fails);
        $p = $lab->look($ini, $now)[$who];
        return [$p['verdict'], array_column($p['cases'], 'sit'), array_column($p['cases'][0]['board']['parts'] ?? [], 0)];
    };
    same('hippo smart: the disk warns by itself: a suspicion with a reserve, needs the user without one; at parity no question about a backup of it', [['look', ['wear'], ['diag', '@wear', 'hands', 'always']], ['bad', ['wear'], ['diag', '@wear', 'hands', 'always']], ['look', ['wear'], ['diag', '@wear_parity', 'hands', 'always']]],
        [$say('fr', $ini, 'disk1'), $say('fb', $bare, 'disk1'), $say('fp', $ini, 'parity')]);
    // a disk that reports none of these counters (a virtual one, SAS) is not one whose counters stand at 0
    $row = function (string $dir, array $raw) use ($tmp, $ini, $now): array {
        $lab = new HippoLab("$tmp/$dir");
        $lab->smart('disk1', $raw);
        $s = $lab->look($ini, $now)['disk1']['smart']['disk1'];
        return [$s['none'], $s['v']];
    };
    same('hippo smart: none of the counters reported; all of them 0', [[true, []], [false, []]], [$row('none', [9 => 100]), $row('zero', [5 => 0, 197 => 0, 199 => 0])]);
    check('hippo smart: … and the page tells them apart', str_contains((string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js'), "T(s.none ? 'smart.none' : 'smart.zero')"));
    $pool = new HippoLab("$tmp/pool");
    $pool->smart('tank2', [199 => 1]);
    $pool->look(watchDisksIni(), $now, watchDisksPool('ok'));
    $pool->smart('tank2', [199 => 4]);
    $c = $pool->look(watchDisksIni(), $now + 900, watchDisksPool('ok'))['tank']['cases'][0];
    same('hippo smart: a pool\'s disk: its name and serial, and never started without it', ['crc', 'tank2', 'SERIAL-tank2', ['diag', '@crc', 'hands', 'start', 'always']], [$c['sit'], $c['p']['name'], $c['p']['id'], array_column($c['board']['parts'], 0)]);
    // Unraid's own count at his first look: nobody knows when those came — «since the array was started», never «in the last 30 days»
    $r = new HippoLab("$tmp/r");
    $err = fn (int $n, int $t, ?HippoLab $l = null): array => (function (array $p): array { $c = array_column($p['cases'], null, 'sit')['reads']['p'] ?? null; return [$p['verdict'], $c === null ? null : array_intersect_key($c, ['n' => 1, 'start' => 1, 'before' => 1])]; })(($l ?? $r)->look(array_replace_recursive($ini, ['disk1' => ['numErrors' => (string) $n]]), $now + $t)['disk1']);
    same('hippo smart: Unraid\'s own error count: at the first look, unchanged, five more, the array started anew, a month after the last (second time: over)',
        [['look', ['n' => 5, 'start' => true]], ['look', ['n' => 5, 'start' => true]], ['look', ['n' => 5]], ['look', ['n' => 5]], ['ok', null]], [$err(5, 0), $err(5, 900), $err(10, 1800), $err(0, 2700), $err(0, 33 * 86400)]);
    $two = new HippoLab("$tmp/r2");
    same('hippo smart: … started anew before any more came: «before the last start»', ['look', ['n' => 5, 'before' => true]], [$err(5, 0, $two), $err(0, 900, $two)][1]);
    hardeningRm($tmp);
}

/** Sleeping disks: nothing asked, nothing opened, the last known said with its date */
function testHippoSleep(): void
{
    $tmp = hardeningTmp('hippo-sleep');
    $now = strtotime('2026-12-24 12:00:00');
    $lab = new HippoLab($tmp);
    $ini = watchDisksIni();
    $night = watchDisksIni(['tank' => ['spundown' => '1'], 'disk1' => ['spundown' => '1']]);
    same('hippo sleep: never seen awake: nothing is claimed', [['asleep', [], 'unknown', 'asleep'], null], (fn ($p) => [hippoSum($p), $p['looked']])((new HippoLab("$tmp/n"))->look($night, $now, watchDisksPool('ok'))['tank']));
    $lab->look($ini, $now, watchDisksPool('data-dead'));
    $all = $lab->look($night, $now + 3600, watchDisksPool('ok'));
    $p = $all['tank'];
    same('hippo sleep: a sleeping pool isn\'t asked — no zpool status, no btrfs', [], array_values(array_filter($lab->asked(), fn ($a) => str_contains($a, 'status') || str_contains($a, 'stats'))));
    same('hippo sleep: … what was wrong with it stands, as of then; its reserve too', ['bad', 'last', $now, $now, 'reserve_used', $now], [$p['verdict'], $p['cases'][0]['sit'], $p['cases'][0]['kept'] ?? null, $p['looked'], $p['loss']['why'], $p['loss']['kept'] ?? null]);
    same('hippo sleep: … asleep for a second look: still as of the first', $now, $lab->look($night, $now + 7200)['tank']['cases'][0]['kept'] ?? null);
    same('hippo sleep: … awake and mended: over', ['ok', []], array_slice(hippoSum($lab->look($ini, $now + 9000, watchDisksPool('ok'))['tank']), 0, 2));
    same('hippo sleep: a sleeping array disk: not examined, parity still counts', ['asleep', [], 'none', 'parity'], hippoSum($all['disk1']));
    same('hippo sleep: an SSD in standby isn\'t asleep', 'ok', (new HippoLab("$tmp/s"))->look(watchDisksIni(['tank' => ['spundown' => '1', 'rotational' => '0'], 'tank2' => ['rotational' => '0']]), $now, watchDisksPool('ok'))['tank']['verdict']);
    hardeningRm($tmp);
}

/** The array: reserve is what is left. Not known is never a protection */
function testHippoLoss(): void
{
    $tmp = hardeningTmp('hippo-loss');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = array_diff_key(watchDisksIni(), ['tank' => 1, 'tank2' => 1]);
    $d = fn (int $n): array => ['name' => "disk$n", 'device' => "sd" . chr(107 + $n), 'id' => "D$n", 'idSb' => "D$n", 'status' => 'DISK_OK', 'type' => 'Data', 'fsType' => 'xfs', 'fsStatus' => 'Mounted', 'rotational' => '1', 'spundown' => '0'];
    $ini['disk1'] = $d(1);
    $ini['disk2'] = $d(2);
    $two = ['parity2' => ['device' => 'sdz', 'id' => 'P2', 'idSb' => 'P2', 'status' => 'DISK_OK']];
    $gone = ['device' => '', 'id' => '', 'status' => 'DISK_NP_DSBL'];
    $run = function (string $what, array $over, array $var = []) use ($tmp, $ini, $now): array {
        $all = (new HippoLab("$tmp/" . md5($what)))->look(array_replace_recursive($ini, $over), $now, [], $var);
        return array_map(fn ($p) => [$p['loss']['one'], $p['loss']['why'], $p['loss']['rebuild'], ...(isset($p['loss']['with']) ? [$p['loss']['with']] : [])], $all);
    };
    $r = $run('one parity', []);
    same('hippo loss: one parity disk', [['none', 'parity', 'yes'], ['none', 'parity_self', 'yes']], [$r['disk1'], $r['parity']]);
    $r = $run('two', $two);
    same('hippo loss: two', [['none', 'parity', 'yes'], ['none', 'parity_spare', 'yes']], [$r['disk1'], $r['parity']]);
    $r = $run('no parity', ['parity' => ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP_DSBL']]);
    same('hippo loss: none: what lies on it is gone, and no parity card', [['all', 'no_parity', 'no'], false], [$r['disk1'], isset($r['parity'])]);
    $r = $run('parity off', ['parity' => ['status' => 'DISK_DSBL']]);
    same('hippo loss: a parity disk that doesn\'t work protects nothing', [['all', 'parity_off', 'no'], ['none', 'parity_off_self', 'unknown']], [$r['disk1'], $r['parity']]);
    $r = $run('one gone', ['disk2' => $gone]);
    same('hippo loss: a disk failed already: the next one takes both, so does the parity disk',
        [['all', 'parity_used', 'no', ['disk2']], ['held', 'emulated', 'yes'], ['all', 'parity_carries', 'no', ['disk2']]], [$r['disk1'], $r['disk2'], $r['parity']]);
    $r = $run('one gone of two', $two + ['disk2' => $gone]);
    same('hippo loss: … with two parity disks nothing yet', [['none', 'parity', 'yes'], ['none', 'parity_self', 'yes']], [$r['disk1'], $r['parity']]);
    $r = $run('more than parity', ['disk1' => $gone, 'disk2' => $gone]);
    same('hippo loss: more gone than parity carries: not known, never «nothing»', [['unknown', 'too_many', 'unknown'], ['unknown', 'too_many', 'unknown']], [$r['disk1'], $r['disk2']]);
    $sync = ['mdResyncPos' => '100', 'mdResyncAction' => 'recon P', 'mdResyncSize' => '1000', 'mdResyncDt' => '3', 'mdResyncDb' => '50'];
    $r = $run('parity being built', ['parity' => ['status' => 'DISK_INVALID']], $sync);
    same('hippo loss: the first parity sync still runs: no protection yet', ['all', 'parity_building', 'no'], $r['disk1']);
    $all = (new HippoLab("$tmp/rebuild"))->look(array_replace_recursive($ini, ['disk2' => ['status' => 'DISK_INVALID']]), $now, [], ['mdResyncAction' => 'recon D2'] + $sync);
    same('hippo loss: a rebuild runs: no alarm, it waits; meanwhile another failure would cost both', [['wait', [], 'held', 'rebuilding'], ['ok', [], 'all', 'parity_used'], 10.0],
        [hippoSum($all['disk2']), hippoSum($all['disk1']), $all['disk2']['build']['percent']]);
    $all = (new HippoLab("$tmp/clear"))->look(array_replace_recursive($ini, ['disk2' => ['status' => 'DISK_NEW', 'fsStatus' => '-']]), $now, [], ['mdResyncAction' => 'clear'] + $sync);
    same('hippo loss: a new disk being cleared: nothing on it yet', ['wait', [], 'none', 'clear'], hippoSum($all['disk2']));
    $r = $run('strange', ['disk2' => ['status' => 'DISK_WRONG']]);
    same('hippo loss: a disk in a state nobody knows: what parity still carries isn\'t known for any of them', [['unknown', 'strange', 'unknown', ['disk2']], ['unknown', 'strange', 'unknown', ['disk2']]], [$r['disk1'], $r['disk2']]);
    // worst case first
    $sc = fn (array $l): float => hippoScore($l + ['shares' => null]);
    $bare = [['name' => 'a', 'kind' => 'none']];
    check('hippo loss: worst first: gone, lost without a copy, lost with one, held by the last parity, unknown, an empty one, unsaved in a pool with reserve, nothing', (function (array $x): bool { $y = $x; rsort($y); return $x === $y && count(array_unique($x)) === 8; })([
        $sc(['one' => 'gone']), $sc(['one' => 'all', 'shares' => $bare]), $sc(['one' => 'all', 'shares' => [['name' => 'a', 'kind' => 'offsite']]]), $sc(['one' => 'held', 'last' => true]), $sc(['one' => 'unknown']), $sc(['one' => 'all', 'shares' => []]), $sc(['one' => 'none', 'shares' => $bare]), $sc(['one' => 'none'])]));
    check('hippo loss: … where one failure costs nothing: a share without any backup before one saved in part', $sc(['one' => 'none', 'shares' => $bare]) > $sc(['one' => 'none', 'shares' => [['name' => 'a', 'kind' => 'offsite', 'less' => ['x']]]]));
    hardeningRm($tmp);
}

/**
 * No backup set up at Mr. Backupsy's (2.1.1): whoever backs up in another way is never told that there is none. The same once he was let go: his settings stay
 * (Mr. Restori finds the backups by them), but nobody backs up by them any more — a copy made elsewhere until then still counts
 */
function testHippoUnset(): void
{
    $tmp = hardeningTmp('hippo-unset');
    $names = ['hippoSettings', 'hippoTruth', 'hippoAppShares', 'agentStaffFile'];
    $keep = array_combine($names, array_map(fn (string $k) => $GLOBALS[$k] ?? null, $names));
    $set = ['general' => ['dumps_share' => ['x']], 'kopia' => ['enabled' => ['yes']], 'share|Fotos' => ['mode' => ['kopia']], 'share|Musik' => ['mode' => ['snapshot']], 'share|Akten' => ['mode' => ['snapshot']], 'flash' => ['mode' => ['snapshot']]];
    $truth = ['runs' => 3, 'cleared' => null, 'no_snaps' => [], 'new' => [], 'parts' => [], 'unheld' => [], 'archive_out' => [], 'targets' => ['aa' => ['name' => 'Kiste', 'level' => 'local', 'good' => ['Akten' => 700]]], 'partner' => [], 'last_start' => 900, 'children' => [],
        'kopia' => ['good' => ['Fotos' => 1000], 'last' => [], 'held' => false, 'gone' => false, 'docker_off' => false, 'stuck' => null, 'away' => null, 'storage' => 's3', 'level' => 'offsite']];
    $map = ['disk1' => ['t' => 1, 'shares' => ['Fotos', 'Musik', 'Akten', 'Filme'], 'tops' => []]];
    $kinds = function (array $hired, array $s, ?array $t) use ($map, $tmp): array {
        file_put_contents("$tmp/staff.json", jsonEncode(['hired' => array_fill_keys($hired, 1)]));
        [$GLOBALS['hippoSettings'], $GLOBALS['hippoTruth'], $GLOBALS['hippoAppShares'], $GLOBALS['agentStaffFile']] = [$s, $t, [], "$tmp/staff.json"];
        return array_map(fn (array $x): array => [$x['kind'], $x['at'] ?? null], hippoSavedAll($map));
    };
    $unset = ['unset', null];
    try {
        $all = ['Fotos' => $unset, 'Musik' => $unset, 'Akten' => $unset, 'Filme' => $unset];
        same('hippo unset: Mr. Backupsy never set up, whether he works here or not: of no share anything is said', [$all, $all], [$kinds(['hippocrash', 'backup'], [], null), $kinds(['hippocrash'], [], null)]);
        same('hippo unset: he is set up: what his runs made, and «none» where they made none', ['Fotos' => ['offsite', 1000], 'Musik' => ['snapshot', null], 'Akten' => ['server', 700], 'Filme' => ['none', null]], $kinds(['hippocrash', 'backup'], $set, $truth));
        same('hippo unset: he was let go, his settings are still there: the copy offsite still counts, with its time; of the others nothing is said', ['Fotos' => ['offsite', 1000]] + $all, $kinds(['hippocrash'], $set, $truth));
        // the whole state, as the page gets it: where the record lies goes by the same rule
        $lab = new HippoLab("$tmp/lab");
        $lab->look(array_diff_key(watchDisksIni(), ['tank' => 1, 'tank2' => 1]), 1700060000);
        $home = function (array $hired, array $s, ?array $t) use ($kinds, $lab): array {
            $kinds($hired, $s, $t);
            return array_intersect_key(hippoState($lab->facts, [], null)['home'], ['saved' => 1, 'unset' => 1]);
        };
        same('hippo unset: where the record lies: set up, he saves the stick; let go or never set up: not known', [['saved' => true, 'unset' => false], ['saved' => false, 'unset' => true], ['saved' => false, 'unset' => true]],
            [$home(['hippocrash', 'backup'], $set, $truth), $home(['hippocrash'], $set, $truth), $home(['hippocrash', 'backup'], [], null)]);
    } finally {
        foreach ($keep as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        hardeningRm($tmp);
    }
    // the page: said once, without a number (tools/ui-clicks.mjs unsetDoctor() goes through all of it, in five languages)
    foreach (['de', 'en', 'fr', 'it', 'es'] as $lang) {
        $w = langFile(OFFICE_WEB . "/desks/hippocrash/lang/$lang.json");
        check("hippo unset: the words ($lang): there, without a number", is_string($w['loss.unset'] ?? null) && !str_contains($w['loss.unset'], '{') && is_string($w['fall.unset'] ?? null) && !str_contains($w['fall.unset'], '{') && is_string($w['home.unset'] ?? null) && is_string($w['home.heads_unset'] ?? null));
    }
}

/** What counts as saved: only a copy that doesn't die with the disk, only from what a run made, with its own time */
function testHippoSaved(): void
{
    $s = ['general' => ['dumps_share' => ['x']], 'kopia' => ['enabled' => ['yes']], 'share|Fotos' => ['mode' => ['kopia']], 'share|Musik' => ['mode' => ['snapshot']], 'share|appdata' => ['mode' => ['kopia'], 'kopia_known' => ['/emby/'], 'kopia_ignore' => ['/cache/', '*.tmp']]];
    $t = ['runs' => 3, 'cleared' => null, 'no_snaps' => [], 'new' => [], 'parts' => [], 'unheld' => [], 'archive_out' => [], 'targets' => [], 'partner' => [], 'last_start' => 900, 'children' => [],
          'kopia' => ['good' => ['Fotos' => 1000, 'appdata' => 1100], 'last' => [], 'held' => false, 'gone' => false, 'docker_off' => false, 'stuck' => null, 'away' => null, 'storage' => 's3', 'level' => 'offsite']];
    $of = fn (string $share, array $s, ?array $t): array => hippoSaved($share, backupProtectionInfo("/mnt/user/$share", $s, [], $t), $t);
    $short = fn (array $x): array => [$x['kind'], $x['at'] ?? null];
    same('hippo saved: offsite with the time of its copy; only a local snapshot; not in the backup; no backup set up', [['offsite', 1000], ['snapshot', null], ['none', null], ['unset', null]],
        [$short($of('Fotos', $s, $t)), $short($of('Musik', $s, $t)), $short($of('Filme', $s, $t)), $short($of('Fotos', [], null))]);
    $never = ['kopia' => ['good' => []] + $t['kopia']] + $t;
    same('hippo saved: set to offsite, but Kopia made no copy yet: only the snapshot', ['snapshot', null], $short($of('Fotos', $s, $never)));
    same('hippo saved: no run yet: nothing', ['none', null], $short($of('Fotos', $s, ['runs' => 0] + $t)));
    $usb = ['targets' => ['aa' => ['name' => 'Stick', 'level' => 'usb', 'good' => ['Fotos' => 800]]]] + $never;
    same('hippo saved: on a USB disk — older than the last run, with its own time and the reason beside it', ['usb', 800, ['kopia_never', 'target_old']], [...$short($x = $of('Fotos', $s, $usb)), $x['note']['why'] ?? null]);
    $here = ['targets' => ['aa' => ['name' => 'NVMe', 'level' => 'local', 'good' => ['Fotos' => 950]]]] + $never;
    same('hippo saved: a copy on this very server doesn\'t count: nobody looked on which disk', ['server', 950], $short($of('Fotos', $s, $here)));
    $apps = ['appdata' => ['docker']];
    same('hippo saved: an app share offsite: the folders its copy doesn\'t hold are named', ['cache', 'neu'],
        hippoLess('appdata', backupProtectionInfo('/mnt/user/appdata', $s, $apps, $t), ['emby', 'neu'], $s, $t, $apps));
    same('hippo saved: … none are looked for where nothing is saved elsewhere', [], hippoLess('Musik', backupProtectionInfo('/mnt/user/Musik', $s, $apps, $t), ['x'], $s, $t, $apps));
    $one = fn (string $kind): float => hippoScore(['one' => 'all', 'shares' => [['name' => 'a', 'kind' => $kind]]]);
    same('hippo saved: a snapshot on the same pool, a copy on this server, none: as bad as each other; offsite, partner, USB count', [true, true, true, true, false],
        [$one('snapshot') === $one('none'), $one('server') === $one('none'), $one('offsite') === $one('usb'), $one('partner') === $one('usb'), $one('usb') === $one('none')]);
    check('hippo saved: … the page counts the same', str_contains((string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js'), "const COUNTS = ['" . implode("', '", HIPPO_SAVED) . "'];"));
    same('hippo saved: the unsaved first', ['none', 'snapshot', 'offsite'], array_column(hippoShares(['b', 'a', 'c'], ['a' => ['kind' => 'offsite'], 'b' => ['kind' => 'snapshot'], 'c' => ['kind' => 'none']]), 'kind'));
}

/** Which shares lie where: only in an examination, awake disks only unless the user had them woken, in a process of its own; what no longer holds is not said */
function testHippoMap(): void
{
    $tmp = hardeningTmp('hippo-map');
    $now = time();
    $lab = new HippoLab($tmp);
    $ini = watchDisksIni();
    foreach (['disk1/Filme/a', 'disk1/Leer', 'tank/appdata/emby', 'tank/appdata/.hidden', 'tank/Fotos/x', 'tank/NoShare/x'] as $d) {
        @mkdir("$tmp/mnt/$d", 0700, true);
    }
    @symlink("$tmp/mnt/tank/Fotos", "$tmp/mnt/tank/Link");
    file_put_contents("$tmp/shares.ini", implode('', array_map(fn ($s) => "[\"$s\"]\nname=\"$s\"\n", ['Filme', 'Leer', 'appdata', 'Fotos', 'Link'])));
    $was = [$GLOBALS['hippoMapFile'] ?? null, $GLOBALS['officeSkipFile'] ?? null];
    $GLOBALS['hippoMapFile'] = "$tmp/map.json";
    $GLOBALS['officeSkipFile'] = "$tmp/skip.json";
    try {
        $lab->look($ini, $now, watchDisksPool('ok'));
        hippoMapJob(['disk1', 'tank', 'parity', 'flash', '../etc', 'nobody'], $lab->paths());
        $map = readJson("$tmp/map.json");
        $roots = hippoMapRoots($map);
        same('hippo map: shares with anything in them; an empty folder left behind, a link and a folder that is no share are none', [['disk1', 'tank'], ['Filme'], ['Fotos', 'appdata'], ['emby']],
            [array_keys($roots), $roots['disk1']['shares'], (function ($l) { sort($l); return $l; })($roots['tank']['shares']), $roots['tank']['tops']['appdata'] ?? null]);
        // asleep between the plan and the look: not opened
        file_put_contents("$tmp/map.json", '{}');
        $lab->look(watchDisksIni(['disk1' => ['spundown' => '1'], 'tank2' => ['spundown' => '1']]), $now, watchDisksPool('ok'));
        hippoMapJob(['disk1', 'tank'], $lab->paths());
        same('hippo map: a sleeping disk, a pool one of whose disks sleeps: never opened', [], hippoMapRoots(readJson("$tmp/map.json")));

        // … unless the user had them woken for it
        hippoMapJob(['--wake', 'disk1'], $lab->paths());
        same('hippo map: … woken by the user\'s word: looked into', ['disk1'], array_keys(hippoMapRoots(readJson("$tmp/map.json"))));

        // whom an examination looks into: whatever is well, awake and mounted
        $may = function (array $over, array $z = [], array $var = []) use ($lab, $now): array {
            $l = hippoMapPlaces(array_values($lab->look(watchDisksIni($over), $now, $z ?: watchDisksPool('ok'), $var)), $lab->facts);
            sort($l);
            return $l;
        };
        same('hippo map: an examination looks into every array disk and pool, never into a parity disk', ['disk1', 'tank'], $may([]));
        same('hippo map: … a disk that sleeps, can\'t be mounted, is computed from parity or has read errors: not opened', [['tank'], ['tank'], ['tank'], ['tank']],
            array_map(fn ($o) => $may(['disk1' => $o]), [['spundown' => '1'], ['fsStatus' => 'Unmountable: wrong or no file system'], ['status' => 'DISK_DSBL'], ['numErrors' => '3']]));
        same('hippo map: … a disk being rebuilt: it is computed from all the others, reading it would wake them', false, in_array('disk1', $may(['disk1' => ['status' => 'DISK_INVALID']], [], ['mdResyncPos' => '10', 'mdResyncAction' => 'recon D1', 'mdResyncSize' => '100', 'mdResyncDt' => '1', 'mdResyncDb' => '1']), true));
        same('hippo map: … a pool that stands still, or whose last disk is in trouble: not opened', false, in_array('tank', $may([], watchDisksPool('stripe-dead')), true));
        file_put_contents("$tmp/skip.json", json_encode(['pools' => ['tank'], 'array' => true]));
        same('hippo map: … a place the user left out', [], $may([]));
        unlink("$tmp/skip.json");

        // does it still hold?
        $r = ['disk1' => ['id' => 'OLD', 't' => 1, 'shares' => ['Filme'], 'tops' => []]];
        $at = fn (array $d, array $em = []): bool => isset(hippoMapNow($r, ['disk1' => $d + ['type' => 'Data']], $em)['disk1']);
        same('hippo map: the same disk; another one; gone; being rebuilt; its place gone', [true, false, true, true, false],
            [$at(['id' => 'OLD', 'device' => 'sdb']), $at(['id' => 'NEW', 'device' => 'sdb']), $at(['id' => '', 'device' => '']), $at(['id' => 'NEW', 'device' => 'sdb'], ['disk1']), isset(hippoMapNow($r, [], [])['disk1'])]);
        // the file: what it doesn't know stays, a place gone from Unraid for two months goes
        file_put_contents("$tmp/map.json", json_encode(['v' => 1, 'later' => 'x', 'roots' => ['old' => ['id' => 'a', 't' => $now - 70 * 86400, 'shares' => []], 'young' => ['id' => 'a', 't' => $now - 86400, 'shares' => []], 'disk1' => ['new' => 1]]]));
        hippoMapKeep('disk1', ['t' => $now, 'id' => 'x', 'shares' => []], ['disk1']);
        $m = readJson("$tmp/map.json");
        same('hippo map: written: unknown keys kept, a place long gone forgotten', ['x', ['disk1', 'young'], 1], [$m['later'] ?? null, (function ($l) { sort($l); return $l; })(array_keys($m['roots'])), $m['roots']['disk1']['new'] ?? null]);
        same('hippo map: another shape is no entry', [], hippoMapRoots(['roots' => ['a' => ['t' => 'x'], 'b' => 5, 'c' => ['id' => 'x', 't' => 1]]]));
    } finally {
        [$GLOBALS['hippoMapFile'], $GLOBALS['officeSkipFile']] = $was;
        hardeningRm($tmp);
    }
}

/** Not running normally: said, nothing judged; the last look stands with its date. Servers of every kind get a page */
function testHippoPhases(): void
{
    $tmp = hardeningTmp('hippo-phases');
    $now = strtotime('2026-12-24 12:00:00');
    same('hippo phases: Unraid\'s states', ['ready', 'maintenance', 'stopped', 'starting', 'stopping', 'formatting', 'unread'],
        array_map('hippoPhase', [['fsState' => 'Started'], parse_ini_string(diskstateFixture('unraid', 'maint')['var']), ...array_map(fn ($s) => ['fsState' => $s], ['Stopped', 'Starting', 'Stopping', 'Formatting']), []]));
    $lab = new HippoLab($tmp);
    $ini = watchDisksIni();
    $keep = [$GLOBALS['hippoSettings'] ?? null, $GLOBALS['hippoTruth'] ?? null];
    $GLOBALS['hippoSettings'] = [];
    try {
        $lab->look($ini, $now, watchDisksPool('data-dead'));
        $first = json_decode((string) json_encode(hippoState($lab->facts, [], null)), true);
        $lab->look($ini, $now + 60, [], ['fsState' => 'Stopped']);
        $s = hippoState($lab->facts, $first, null);
        same('hippo phases: the array stopped: the last look stands, as of then', ['stopped', $now, 'bad'], [$s['phase'], $s['looked'], $s['patients'][0]['verdict']]);
        same('hippo phases: … nothing asked', [], $lab->asked());
        $none = new HippoLab("$tmp/none");
        $none->look($ini, $now, [], ['startMode' => 'Maintenance']);
        $s = hippoState($none->facts, [], null);
        same('hippo phases: maintenance mode, never looked before: every card there, all «not examined», nothing promised', ['maintenance', null, ['unseen'], ['phase']],
            [$s['phase'], $s['looked'], array_values(array_unique(array_column($s['patients'], 'verdict'))), array_values(array_unique(array_column(array_column($s['patients'], 'loss'), 'why')))]);
        // a server of pools alone
        $pools = new HippoLab("$tmp/pools");
        $pools->look(array_intersect_key($ini, ['tank' => 1, 'tank2' => 1]), $now, watchDisksPool('ok'), ['mdState' => 'STOPPED']);
        $s = hippoState($pools->facts, [], null);
        same('hippo phases: only pools: no array, one patient', [null, ['tank'], ['disks' => 0, 'pools' => 1]], [$s['array'], array_column($s['patients'], 'name'), array_intersect_key($s['tally'], ['disks' => 1, 'pools' => 1])]);
        same('hippo phases: an XFS pool has one disk and no reserve', ['ok', [], 'all', 'single'], hippoSum($pools->look(['tank' => ['fsType' => 'xfs', 'uuid' => ''] + $ini['tank']], $now + 900)['tank']));
        same('hippo phases: a pool called cache2 beside cache: two patients, none the other\'s disk', [['cache', 1], ['cache2', 1]],
            (function () use ($tmp, $ini, $now): array {
                $x = fn (string $n, string $d): array => ['name' => $n, 'device' => $d, 'id' => "S-$n", 'idSb' => "S-$n", 'fsType' => 'xfs', 'uuid' => ''] + $ini['tank'];
                return array_map(fn ($p) => [$p['name'], count($p['members'])], array_values((new HippoLab("$tmp/two"))->look(['cache' => $x('cache', 'sdq'), 'cache2' => $x('cache2', 'sdr')], $now)));
            })());
        same('hippo phases: would he fit: an array disk or a pool — not on a server with nothing', [true, false], [hippoFit($ini)['ok'], hippoFit(['flash' => ['type' => 'Flash', 'device' => 'sda']])['ok']]);
    } finally {
        [$GLOBALS['hippoSettings'], $GLOBALS['hippoTruth']] = $keep;
        hardeningRm($tmp);
    }
}

/** A big server: 24 array disks and 6 pools are judged in a moment, and the state stays small */
function testHippoBig(): void
{
    $tmp = hardeningTmp('hippo-big');
    $now = time();
    $lab = new HippoLab($tmp);
    $base = watchDisksIni();
    $ini = ['parity' => $base['parity']];
    $map = [];
    for ($i = 1; $i <= 24; $i++) {
        $ini["disk$i"] = ['name' => "disk$i", 'device' => "sda$i", 'id' => "D$i", 'idSb' => "D$i"] + $base['disk1'];
        $map["disk$i"] = ['id' => "D$i", 't' => $now, 'shares' => array_map(fn ($n) => "Share $n", range(1, 40)), 'tops' => []];
        $lab->smart("disk$i", [5 => 0, 187 => 0, 197 => 0, 198 => 0, 199 => $i]);
    }
    for ($i = 1; $i <= 6; $i++) {
        $n = 'pool' . chr(96 + $i);
        $ini[$n] = ['name' => $n, 'device' => "nvme{$i}n1", 'id' => "P$i", 'idSb' => "P$i", 'fsType' => 'xfs'] + $base['tank'];
    }
    $t = hrtime(true);
    $all = $lab->look($ini, $now, [], [], $map);
    $ms = (hrtime(true) - $t) / 1e6;
    same('hippo big: 24 array disks, a parity disk and 6 pools', 31, count($all));
    check('hippo big: judged in a moment', $ms < 400, round($ms) . ' ms');
    check('hippo big: the state stays small (40 shares on each disk)', strlen((string) json_encode($all)) < 200000, (string) strlen((string) json_encode($all)));
    hardeningRm($tmp);
}

/** He only reads: no notification, no finding, nobody else's data (what he asks a disk: testHippoReadsOnly()); let go, nothing of his stays */
function testHippoDesk(): void
{
    $d = desks()['hippocrash'] ?? null;
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    same('hippo desk: registered, and what the page can ask for: a look, an examination, its schedule, a self-test, the headers, «That was me»', ['refresh', 'examine', 'exam_stop', 'read', 'why', 'schedule', 'test', 'test_stop', 'heads', 'sheet_known', 'mine', 'head'], array_keys($d['actions'] ?? []));
    same('hippo desk: … each of them by the page\'s own hand', [], array_values(array_filter(array_diff(array_keys($d['actions'] ?? []), ['refresh']), fn (string $a): bool => !preg_match("/\\b(?:send\\(|begin\\('\\w+', )'$a'|\\$\\{ID\\}\\.$a`/", $js))));
    same('hippo desk: no finding for the Team Lead, no numbers; at night, while the array is stopped, his operating table alone', [false, false, true], [!empty($d['checks']), !empty($d['metrics']), !empty($d['night'])]);
    $src = '';
    foreach (glob(OFFICE_DIR . '/agent/desks/hippocrash*.php') ?: [] as $f) {
        $src .= php_strip_whitespace($f);
    }
    check('hippo desk: he tells nobody anything', !preg_match('/officeNotify\(|\bfinding\(|OFFICE_NOTIFY/', $src));
    check('hippo desk: nobody else\'s files: a colleague\'s only through the shared library', !preg_match('#(?<!BACKUP_)DATA_DIR \. \'/(?!\' \. HIPPO)#', $src) && !preg_match('#(?:watchman|cleanup|restore|snapshot|moverelli|jack|advisor|logs|caretaker)(?:/|-|\.json)#', $src));
    same('hippo desk: he isn\'t among the senders of notifications', false, in_array('hippocrash', OFFICE_NOTIFY_DESKS, true));
    same('hippo desk: let go: his files go, a neighbour\'s stay', ['hippocrash-file.json', 'hippocrash-map.json', 'hippocrash-memory.json', 'hippocrash-tests.json'], (function (): array {
        $t = hardeningTmp('hippo-letgo');
        foreach ([HIPPO_MAP, HIPPO_MEMORY, HIPPO_FILE, HIPPO_TESTS, 'hippocrash.json', 'hippo.json', 'watchman.json'] as $f) {
            file_put_contents("$t/$f", '{}');
        }
        $l = array_map('basename', letGoDataPaths('hippocrash', $t));
        hardeningRm($t);
        sort($l);
        return $l;
    })());
    // someone who isn't hired keeps nothing, and starts nothing
    $staff = $GLOBALS['agentStaffFile'] ?? null;
    $tmp = hardeningTmp('hippo-staff');
    file_put_contents("$tmp/none.json", '{"hired":{}}');
    $GLOBALS['agentStaffFile'] = "$tmp/none.json";
    $files = fn (): array => array_values(array_filter([deskFile('hippocrash'), DATA_DIR . '/' . HIPPO_MEMORY, DATA_DIR . '/' . HIPPO_MAP], 'is_file'));
    $before = $files();
    hippoScan(true);
    same('hippo desk: not hired: a look leaves nothing behind, and starts no process', [$before, null, null, null], [$files(), hippoPage(), $GLOBALS['hippoLook'], $GLOBALS['hippoExam']]);
    $GLOBALS['agentStaffFile'] = $staff;
    // introduced once after the update, as every new colleague — and never hires himself
    same('hippo desk: a newcomer from 2.0.4 on, hired by nobody but the user', ['2.0.4', true, false], [CARETAKER_NEWCOMERS['hippocrash'] ?? null, isset(langFile(OFFICE_WEB . '/desks/caretaker/lang/de.json')['newcomer.hippocrash']),
        !empty((json_decode((string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.json'), true) ?: [])['always'])]);
    hardeningRm($tmp);
}

/** A quiet look writes nothing: a data folder on hard disks may fall asleep — and his own look waits while it sleeps */
function testHippoQuiet(): void
{
    $tmp = hardeningTmp('hippo-quiet');
    $now = strtotime('2026-12-24 12:00:00');
    $lab = new HippoLab($tmp);
    $ini = watchDisksIni();
    $lab->smart('disk1', [199 => 3]);
    $print = function (array $ini, int $t, array $z) use ($lab): string { $p = $lab->look($ini, $t, $z); return hippoPrint(array_values($p), $lab->memory); };
    $a = $print($ini, $now, watchDisksPool('ok'));
    same('hippo quiet: nothing new in a day of looks: nothing to write', [$a, $a], [$print($ini, $now + 900, watchDisksPool('ok')), $print($ini, $now + 86400, watchDisksPool('ok'))]);
    $lab->smart('disk1', [199 => 4]);
    check('hippo quiet: a counter grew, a device failed: written', ($b = $print($ini, $now + 90000, watchDisksPool('ok'))) !== $a && ($c = $print($ini, $now + 90900, watchDisksPool('data-dead'))) !== $b);
    same('hippo quiet: … and then nothing new again: the suspicion and the failure as they were', $c, $print($ini, $now + 91800, watchDisksPool('data-dead')));
    file_put_contents("$tmp/appdata.cfg", "shareUseCache=\"prefer\"\nshareCachePool=\"cache\"\n");
    file_put_contents("$tmp/arr.cfg", "shareUseCache=\"no\"\n");
    $sleep = fn (string $dir, array $asleep): bool => hippoHomeAsleep($dir, $asleep, $tmp);
    same('hippo quiet: the data folder\'s own disks count, no others', [false, false, true, false, true, true, false],
        [$sleep('/mnt/cache/appdata/x', ['disk1' => false, 'cache' => false]), $sleep('/mnt/cache/appdata/x', ['disk1' => true, 'cache' => false]), $sleep('/mnt/cache/appdata/x', ['cache' => false, 'cache2' => true]),
         $sleep('/mnt/user/appdata/x', ['disk1' => true, 'cache' => false]), $sleep('/mnt/user/appdata/x', ['cache' => true]), $sleep('/mnt/user/arr/x', ['disk1' => true, 'cache' => false]), $sleep('/tmp/x', ['disk1' => true])]);
    // … and his own look every HIPPO_EVERY s asks that first
    $keep = [$GLOBALS['hippoNext'], $GLOBALS['hippoLook']];
    $GLOBALS['hippoLook'] = null;
    $looks = function (bool $running, bool $hired, bool $asleep): int {
        $n = 0;
        $GLOBALS['hippoNext'] = 0;
        for ($i = 0; $i < 2; $i++) {
            hippoTick($running, $hired, '/mnt/cache/appdata/x', ['cache' => $asleep], function () use (&$n): void { $n++; });
        }
        return $n;
    };
    same('hippo quiet: two passes of the agent: one look; none while the data folder sleeps, the array stands or he isn\'t hired', [1, 0, 0, 0], [$looks(true, true, false), $looks(true, true, true), $looks(false, true, false), $looks(true, false, false)]);
    [$GLOBALS['hippoNext'], $GLOBALS['hippoLook']] = $keep;
    hardeningRm($tmp);
}

/** An examination or a question to a disk that hangs: ended, left behind, said — the agent never waits, and the next click begins anew */
function testSecondTimeHippo(): void
{
    $tmp = hardeningTmp('hippo-hang');
    $keep = array_map(fn (string $k) => $GLOBALS[$k], array_combine(HIPPO_T_SLOTS, HIPPO_T_SLOTS));
    $was = $GLOBALS['hippoFile'] ?? null;
    $GLOBALS['hippoFile'] = "$tmp/file.json";
    try {
        array_map(function (string $k): void { $GLOBALS[$k] = null; }, HIPPO_T_SLOTS);
        $GLOBALS['hippoNext'] = hrtime(true) + 9e12;
        $GLOBALS['hippoCommand'] = ['sleep', '30'];
        foreach (['hippoExam' => 'an examination', 'hippoTest' => 'a question about a self-test'] as $slot => $what) {
            $GLOBALS[$slot] = hippoStart('x', [], false);
            $t = hrtime(true);
            hippoReap(false);
            check("second time, doctor: $what going on: not waited for", $GLOBALS[$slot] !== null && hrtime(true) - $t < 1e8);
            $GLOBALS[$slot]['until'] = 0;
            hippoReap($slot === 'hippoExam');
            check("second time, doctor: … over its time: let go of, at once", $GLOBALS[$slot] === null && hrtime(true) - $t < 1e9);
        }
        same('second time, doctor: … the page is told that the examination brought nothing', 'failed', hippoFile()['last']['how'] ?? null);
        $GLOBALS['hippoLook'] === null || proc_terminate($GLOBALS['hippoLook']['process'], 9);
        $GLOBALS['hippoLook'] = null;
        runLeftSweep();
        // `refused`: a disk that didn't take a self-test is asked again at the next click, and the word goes with the next answer
        $x = ['can' => true, 'short' => 2, 'long' => 9, 'run' => null, 'last' => null];
        same('second time, doctor: a self-test the disk refused: forgotten with the next answer', false, isset(hippoTestSeen(['refused' => 5, 'asked' => 5], $x, null, 9)['refused']));
    } finally {
        foreach ($keep as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        $GLOBALS['hippoFile'] = $was;
        unset($GLOBALS['hippoCommand']);
        hardeningRm($tmp);
    }
}

/** His words: five languages, every code has its text, never «healthy», no name cut when a board is taken apart */
function testHippoWords(): void
{
    $langs = ['en', 'de', 'it', 'fr', 'es'];
    $l = array_combine($langs, array_map(fn ($c) => langFile(OFFICE_WEB . "/desks/hippocrash/lang/$c.json"), $langs));
    same('hippo words: the same name everywhere, without Mr. or Ms.', ['Dr. Hippocrash'], array_values(array_unique(array_merge(array_column($l, 'name'), array_column($l, 'name_object')))));
    $healthy = ['en' => '/\bhealthy\b/iu', 'de' => '/gesund/iu', 'it' => '/\bsan[oi]\b/iu', 'fr' => '/\bsains?\b|bonne santé/iu', 'es' => '/\bsan[oa]s?\b/iu'];
    $said = [];
    foreach ($l as $c => $all) {
        foreach ($all as $k => $v) {
            if ($k !== 'help.verdicts_text' && preg_match($healthy[$c], implode(' ', (array) $v))) {        // where he says that he never says it
                $said[] = "$c $k";
            }
        }
    }
    same('hippo words: he never calls a disk healthy', [], $said);
    $de = $l['de'];
    $miss = fn (string $pre, array $codes): array => array_values(array_filter($codes, fn ($x) => !isset($de["$pre.$x"])));
    // as desk.js title(): what failed shares a title, so do those that can't be mounted
    $title = ['bare' => 'failed', 'last' => 'failed', 'reserve' => 'failed', 'lost_place' => 'lost', 'unsure' => 'lost'];
    same('hippo words: a title for every situation he can meet', [], $miss('case', array_map(fn ($s) => $title[$s] ?? $s, [...array_keys(DISKSTATE_RANK), 'unknown', 'disabled', 'unbuilt', 'parity_off', 'parity_gone', 'exposed', 'exposed_gone', 'beside', 'away', 'overrun', 'filling', 'crc', 'wear', 'reads', 'reads_start', 'reads_before', 'split_old', ...HIPPO_FILE_CASES, 'selftest'])));
    same('hippo words: … a word for every verdict, and what it means', [[], []], [$miss('verdict', HIPPO_LEVELS), $miss('verdict_text', HIPPO_LEVELS)]);
    $codes = ['phase', 'unseen', 'unmounted', 'unread', 'asleep', 'parity_off_self', 'parity_carries', 'parity_spare', 'parity_self', 'clear', 'emulated', 'rebuilding', 'too_many', 'no_parity', 'parity', 'parity_used', 'parity_building', 'parity_off',
        'strange', 'filed', 'away', 'doubt', 'doubt_gone', 'doubt_pool', 'damaged', 'split', 'stands', 'single', 'stripe', 'reserve', 'reserve_used', 'filling', 'behind'];
    $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/hippocrash-loss.php');
    same('hippo words: every reason for a loss has its sentence, every sentence its reason in the code', [[], [], []], [$miss('loss.why', $codes), array_values(array_filter($codes, fn ($x) => !str_contains($src, "'$x'"))),
        array_values(array_diff(array_map(fn ($k) => substr($k, 9), array_values(array_filter(array_keys($de), fn ($k) => str_starts_with($k, 'loss.why.')))), $codes))]);
    same('hippo words: every kind of trouble, and when it was', [], $miss('trouble', ['failed', 'hung', 'as_of', 'unsaved']));
    same('hippo words: every phase, every kind of copy, every counter', [[], [], []], [$miss('phase', ['maintenance', 'stopped', 'starting', 'stopping', 'formatting', 'toomany', 'unread', 'nothing']),
        $miss('saved', array_values(array_diff(HIPPO_SAVED_ORDER, ['unset']))), $miss('attr', [...array_map('strval', array_keys(WA_SMART_GROWS)), 'media'])]);
    // «Careful», no «what you leave alone»: below it stands «Format nothing», and leaving that alone would mean to format. The link at the Night Watchman's promises a card, no explanation
    same('hippo words: the heading over what is forbidden forbids nothing itself; a colleague\'s link names the card', [['Careful', 'Vorsicht', 'Attenzione', 'Attention', 'Cuidado'], []],
        [array_values(array_map(fn (array $all): string => (string) $all['board.leave'], $l)), array_values(array_filter($langs, fn (string $c): bool => preg_match('/erklär|expla|expli|spieg/iu', (string) (langFile(OFFICE_WEB . "/desks/watchman/lang/$c.json")['to_doctor'] ?? 'explains')) === 1))]);
    $wrong = [];
    foreach ($l as $c => $all) {
        foreach (HIPPO_PARTS as $k => $letters) {
            if (count(preg_split('/(?<=[.!?])\s+/u', (string) ($all["board.$k"] ?? '')) ?: []) !== strlen($letters)) {
                $wrong[] = "$c $k";
            }
        }
    }
    same('hippo words: his own sentences: as many as their letters', [], $wrong);
    // the operating table: one operation, and no promise of another. Neither his page nor any text of the office announces one
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    same('hippo words: the operating table: without a case he says that nobody needs an operation', ['Zurzeit braucht keine deiner Disks eine Operation.', false], [$de['op.none'] ?? null, isset($de['table.empty'])]);
    $later = ['en' => '/comes later|planned|coming soon|will be able/i', 'de' => '/kommt später|geplant|demnächst|bald möglich/iu', 'it' => '/arriverà|in arrivo|previst|più avanti/iu', 'fr' => '/plus tard|prévu|bientôt/iu', 'es' => '/más adelante|previst|próximamente/iu'];
    $said = [];
    foreach ($l as $c => $all) {
        foreach ($all as $k => $v) {
            preg_match($later[$c], implode(' ', (array) $v)) && $said[] = "$c $k";
        }
    }
    same('hippo words: … nothing is announced', [], $said);
    same('hippo words: what the page asks the agent for is what he can', [], (function () use ($js): array {
        preg_match_all('/\bsend\(\'(\w+)\'|api\.post\(`\$\{ID\}\.(\w+)`/', $js, $m);
        return array_values(array_diff(array_filter([...$m[1], ...$m[2]]), array_keys(desks()['hippocrash']['actions'])));
    })());
    // taken apart under node
    $boards = [];
    foreach ([...array_keys(DISKSTATE_RANK), 'unknown', 'disabled', 'unbuilt', 'parity_off', 'exposed', 'overrun'] as $sit) {
        foreach (['xfs', 'zfs', 'btrfs'] as $fs) {
            $b = diskstateBoard(['sit' => $sit, 'fs' => $fs, 'was' => $fs, 'cache' => $fs !== 'xfs', 'id' => $fs === 'zfs' ? '' : 'S', 'old' => $fs === 'btrfs' ? 'S1' : '']);
            $b === null || $boards[] = ['name' => "$sit $fs", 'parts' => diskstateBoardParts($b), 'stop' => $b + ['parts' => array_intersect_key(DISKSTATE_PARTS, array_flip($b['say']))]];
        }
    }
    foreach (HIPPO_PARTS as $k => $letters) {
        $boards[] = ['name' => $k, 'parts' => [["@$k", $letters], ['hands', DISKSTATE_PARTS['hands']], ['always', DISKSTATE_PARTS['always']]]];
    }
    if (($node = testsNode()) === '') {
        check('hippo page: node is missing here - skipped', true);
        return;
    }
    $f = sys_get_temp_dir() . '/office-tests-hippoboards-' . getmypid() . '.json';
    file_put_contents($f, json_encode($boards));
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/hippoboards.js') . ' ' . escapeshellarg(OFFICE_WEB) . ' ' . escapeshellarg($f) . ' 2>&1');
    @unlink($f);
    $r = json_decode((string) strrchr("\n" . trim($raw), "\n"), true);
    check('hippo page: the boards taken apart under node', is_array($r) && $r['pass'] > 500 && !$r['fail'], is_array($r) ? json_encode(array_slice($r['fail'], 0, 3)) . " {$r['pass']}" : $raw);
}
