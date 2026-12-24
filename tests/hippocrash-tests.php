<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash (agent/desks/hippocrash*.php): his judgement, the loss and what he may read — on what real servers showed (tests/fixtures/diskstate/,
 * the helpers of tests/diskstate-tests.php). Where Unraid's or ZFS' own words are needed they are recorded ones; an array disk that failed was
 * never recorded, so what he says of one is «That I don't know» (testHippoUnknown).
 */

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
            'engine' => "$t/engine", 'devs_ini' => "$t/devs.ini", 'smart' => "$t/smart", 'mnt' => "$t/mnt", 'shares_ini' => "$t/shares.ini", 'app_shares' => ['appdata' => ['docker']], 'known' => $this->known,
            'pools' => fn (array $disks, array $known, array $ask): array => waPoolRedundancy($disks, array_values(array_map(fn ($d) => ['fs' => 'btrfs', 'mount' => "/mnt/{$d['name']}", 'source' => '/dev/' . basename((glob("$t/sys/*/devices/*") ?: ['none'])[0])],
                array_filter($disks, fn ($d) => ($d['fsType'] ?? '') === 'btrfs' && ($d['type'] ?? '') === 'Cache'))), "$t/sys", "$t/zpool", fn () => diskstateBtrfsRead((string) @file_get_contents("$t/sys.json")), $known, $ask)];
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
        $out = hippoPatients($f);
        foreach ($out as $i => $p) {
            $out[$i]['loss'] = hippoLoss($p, $f);
        }
        $this->facts = $f;
        $this->before = array_column(json_decode((string) json_encode($out), true), null, 'name');
        return array_column($out, null, 'name');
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
        'log-dead'               => ['look', ['log', 'unknown'], 'none', 'reserve', ['log']],
        'attach-filling'         => ['wait', null, 'unknown', 'filling', null],
    ] as $case => [$verdict, $sits, $one, $why, $say]) {
        $lab = new HippoLab("$tmp/$case");
        $p = $lab->look($ini, $now, watchDisksPool($case))['tank'];
        $seen = hippoSum($p);
        if ($case === 'attach-filling') {
            $seen[0] = in_array($seen[0], ['wait', 'ok'], true) ? 'wait' : $seen[0];
        }
        same("hippo cases: zfs $case", [$verdict, $sits ?? $seen[1], $one, $why], $seen);
        $say === null || same("hippo cases: zfs $case: its board is the office's", $say, array_slice(array_column($p['cases'][0]['board']['parts'] ?? [], 0), 0, count($say)));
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
    same('hippo cases: … «not yet assign it» first', 'shrunk_zfs', $b['cases'][0]['board']['parts'][0][0] ?? null);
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
    same('hippo unmount: it ran here: «don\'t format», what was on it named with its date', [['bad', ['lost'], 'unknown', 'unmounted'], ['lost', 'check', 'emptied'], ['Dokumente'], $now],
        [hippoSum($p), array_slice(array_column($p['cases'][0]['board']['parts'], 0), 0, 3), array_column($p['loss']['shares'], 'name'), $p['loss']['at']]);
    same('hippo unmount: … «lost» — and mounted again it is over', ['ok', []], array_slice(hippoSum($lab->look(diskstateIni('xfs-ok'), $now + 1800)['uso204v']), 0, 2));
    same('hippo unmount: … broken a second time: said again', ['bad', ['lost']], array_slice(hippoSum($lab->look(diskstateIni('xfs-sb-gone'), $now + 2700)['uso204v']), 0, 2));
    // hired only now, in the emergency: he has never seen it — the Night Watchman has
    $new = new HippoLab("$tmp/b");
    same('hippo unmount: never seen before: «not if there was something on it», a suspicion on the first day', ['look', ['unsure'], 'unsure'],
        (fn ($p) => [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['board']['parts'][0][0]])($new->look(diskstateIni('xfs-sb-gone'), $now)['uso204v']));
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
        [['bad', ['disabled'], 'held', 'emulated'], true, ['disabled', 'hands', 'always'], $id, ['Fotos']],
        [hippoSum($p['disk1']), $p['disk1']['loss']['last'] ?? null, $first($p['disk1']), $p['disk1']['cases'][0]['p']['id'], array_column($p['disk1']['loss']['shares'], 'name')]);
    same('hippo array: … and the parity disk must not fail now', ['all', 'parity_carries', ['disk1']], [$p['parity']['loss']['one'], $p['parity']['loss']['why'], $p['parity']['loss']['with'] ?? null]);
    $p = $step('array-without-it', 1800);
    same('hippo array: the array started without it: its card stays, its serial is remembered', [['bad', ['disabled'], 'held', 'emulated'], $id, ['disabled', 'hands', 'always'], 'all'],
        [hippoSum($p['disk1']), $p['disk1']['cases'][0]['p']['id'], $first($p['disk1']), $p['parity']['loss']['one']]);
    $p = $step('array-without-it', 0, new HippoLab("$tmp/new"));
    same('hippo array: … hired only now: which disks it is not', [['disabled', 'hands_unknown', 'always'], ['parity QEMU_HARDDISK_V4HDD300G-P1']], [$first($p['disk1']), $p['disk1']['cases'][0]['p']['others'] ?? null]);
    $p = $step('array-rebuilding', 2700);
    same('hippo array: the rebuild runs: no alarm, wait', ['wait', [], 'held', 'rebuilding'], hippoSum($p['disk1']));
    $p = $step('array-rebuild-stopped', 3600);
    same('hippo array: the rebuild was stopped: its files still hang on parity: let it run to its end', [['bad', ['unbuilt'], 'held', 'emulated'], ['unbuilt', 'always']], [hippoSum($p['disk1']), $first($p['disk1'])]);
    same('hippo array: … but the parity disk shows errors too: that nobody has tried', ['bad', ['unknown']], array_slice(hippoSum($step('array-rebuild-stopped', 3700, null, ['parity' => ['numErrors' => '3']])['disk1']), 0, 2));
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
    same('hippo green: then disk1 dies: Unraid says DISK_OK, green, «Mounted» — red here, first look at cables and power', [['bad', ['exposed'], 'all', 'parity_off'], ['overrun', 'always'], 'DISK_OK'],
        [hippoSum($p['disk1']), $first($p['disk1']), diskstateIni('array-two-out')['disk1']['status']]);
    same('hippo green: … it comes first, and nobody is sent to rebuild the parity now', [['disk1', 'parity'], ['overrun'], ['overrun', 'always']], [array_keys($p), array_column($p['parity']['cases'], 'sit'), $first($p['parity'])]);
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
    same('hippo green: Unraid\'s error count over two array starts: 5, 7, 0, 3 = ten errors', 10, hippoGrew($s, $now + 200)['n'] ?? null);
    hardeningRm($tmp);
}

/** What is in none of the known situations is said to be unknown — never guessed */
function testHippoUnknown(): void
{
    $tmp = hardeningTmp('hippo-unknown');
    $now = strtotime('2026-12-24 12:00:00');
    $ini = fn (array $over = []) => array_diff_key(watchDisksIni($over), ['tank' => 1, 'tank2' => 1]);
    foreach (['DISK_WRONG', 'DISK_SOMETHING_NEW', ...(isset(DISKSTATE_ARRAY_TRIED['disabled']) ? [] : DISKSTATE_DISABLED)] as $status) {
        $p = (new HippoLab("$tmp/$status"))->look($ini(['disk1' => ['status' => $status] + ($status === 'DISK_NP_DSBL' ? ['device' => '', 'id' => ''] : [])]), $now)['disk1'];
        same("hippo unknown: an array disk Unraid calls $status: needs the user, no advice but to change nothing and ask", ['bad', 'unknown', $status, ['unknown', 'always']],
            [$p['verdict'], $p['cases'][0]['sit'], $p['cases'][0]['p']['status'], array_column($p['cases'][0]['board']['parts'], 0)]);
    }
    // once recorded (DISKSTATE_ARRAY_TRIED): the boards of the office
    $known = function (array $over, string $name) use ($tmp, $ini, $now): array {
        $lab = new HippoLab("$tmp/" . md5(json_encode($over) . $name));
        $lab->tried = ['disabled' => 'x', 'unbuilt' => 'x', 'parity_off' => 'x', 'exposed' => 'x', 'overrun' => 'x'];
        $p = $lab->look($ini($over), $now)[$name];
        return [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['board']['parts'][0][0] ?? null, $p['loss']['one']];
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
    same('hippo btrfs: an older state than seen before: stop, write nothing, ask; its reserve isn\'t promised', [['bad', ['split'], 'unknown', 'split'], ['split', 'always']], [hippoSum($p), array_column($p['cases'][0]['board']['parts'], 0)]);
    same('hippo btrfs: … it stays while nobody answers', 'bad', $two->look($ini, $now + 20 * 86400)['tank']['verdict']);
    $two->look($ini, $now + 31 * 86400);
    same('hippo btrfs: … after a month what runs counts (second time: it ends)', ['ok', []], array_slice(hippoSum($two->look($ini, $now + 31 * 86400 + 900)['tank']), 0, 2));
    $two->w->btrfs('ok', null, 0, ['generation' => '200']);
    same('hippo btrfs: … and an older state again is said again', ['bad', ['split']], array_slice(hippoSum($two->look($ini, $now + 32 * 86400)['tank']), 0, 2));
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
    $lab->smart('disk1', [5 => 8, 197 => 50, 199 => 400]);
    $p = $lab->look($ini, $now)['disk1'];
    same('hippo smart: high values at the first look: no suspicion, but shown with «watched since»', ['ok', [['5', 8, 0], ['197', 50, 0], ['199', 400, 0]], $now], [$p['verdict'], $p['smart']['disk1']['v'], $p['smart']['disk1']['from']]);
    $lab->smart('disk1', [5 => 8, 197 => 50, 199 => 412]);
    $p = $lab->look($ini, $now + 5 * 86400)['disk1'];
    same('hippo smart: twelve new transfer errors: the cable, not «replace it»', ['look', ['crc'], 12, $now + 5 * 86400, ['@crc', 'hands', 'always']],
        [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['n'], $p['cases'][0]['p']['since'], array_column($p['cases'][0]['board']['parts'], 0)]);
    same('hippo smart: … a month without a new one: over', 'ok', $lab->look($ini, $now + 36 * 86400)['disk1']['verdict']);
    $lab->smart('disk1', [5 => 10, 197 => 53, 199 => 412]);
    $p = $lab->look($ini, $now + 37 * 86400)['disk1'];
    same('hippo smart: new unreadable sectors: the disk itself', ['look', ['wear'], ['5' => 2, '197' => 3]], [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['grew']]);
    // another disk in the same place has counters of its own
    $lab->smart('disk1', [5 => 90, 197 => 90, 199 => 900]);
    same('hippo smart: another disk in its place: watched anew', 'ok', $lab->look(array_replace_recursive($ini, ['disk1' => ['id' => 'NEW', 'idSb' => 'NEW']]), $now + 38 * 86400)['disk1']['verdict']);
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
    same('hippo smart: a pool\'s disk: its name and serial, and never started without it', ['crc', 'tank2', 'SERIAL-tank2', ['@crc', 'hands', 'start', 'always']], [$c['sit'], $c['p']['name'], $c['p']['id'], array_column($c['board']['parts'], 0)]);
    same('hippo smart: Unraid\'s own error count since the array started', ['look', ['reads'], 5], (fn ($p) => [$p['verdict'], array_column($p['cases'], 'sit'), $p['cases'][0]['p']['n']])((new HippoLab("$tmp/r"))->look(array_replace_recursive($ini, ['disk1' => ['numErrors' => '5']]), $now)['disk1']));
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
    hardeningRm($tmp);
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

/** Which shares lie where: awake disks only, in a process of its own, once a day; what no longer holds is not said */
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

        // when: once a day by himself, awake and well only; the one that hung last goes last
        $due = fn (array $over, array $m, int $age = HIPPO_MAP_DAY, array $z = []): array => (function () use ($lab, $over, $m, $age, $z, $now): array {
            $all = array_values($lab->look(watchDisksIni($over), $now, $z ?: watchDisksPool('ok')));
            return hippoMapDue($all, $lab->facts, $m, $age);
        })();
        same('hippo map: due: everything never looked at', ['disk1', 'tank'], (function ($l) { sort($l); return $l; })($due([], [])));
        $fresh = ['roots' => ['disk1' => ['id' => diskstateId($ini['disk1']), 't' => $now - 7200, 'shares' => []], 'tank' => ['id' => '77', 't' => $now - 7200, 'shares' => [], 'tried' => $now - 100]]];
        same('hippo map: … looked at two hours ago: not by himself; with his page open disk1 again, not the one just tried', [[], ['disk1']], [$due([], $fresh), $due([], $fresh, HIPPO_MAP_HOUR)]);
        same('hippo map: … a disk that sleeps, can\'t be mounted, is computed from parity or has read errors: not opened', [[], [], [], []],
            array_map(fn ($o) => array_values(array_intersect($due(['disk1' => $o], []), ['disk1'])), [['spundown' => '1'], ['fsStatus' => 'Unmountable: wrong or no file system'], ['status' => 'DISK_DSBL'], ['numErrors' => '3']]));
        $lab->look(watchDisksIni(['disk1' => ['status' => 'DISK_INVALID']]), $now, watchDisksPool('ok'), ['mdResyncPos' => '10', 'mdResyncAction' => 'recon D1', 'mdResyncSize' => '100', 'mdResyncDt' => '1', 'mdResyncDb' => '1']);
        same('hippo map: … a disk being rebuilt: it is computed from all the others, reading it would wake them', [], array_values(array_intersect(hippoMapDue(array_values($lab->before), $lab->facts, [], HIPPO_MAP_DAY), ['disk1'])));
        same('hippo map: … a pool that stands still, or whose last disk is in trouble: not opened', [], array_values(array_intersect($due([], [], HIPPO_MAP_DAY, watchDisksPool('stripe-dead')), ['tank'])));
        file_put_contents("$tmp/skip.json", json_encode(['pools' => ['tank'], 'array' => true]));
        same('hippo map: … a place the user left out', [], $due([], []));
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

/** He only reads: no notification, no finding, no command that changes, nobody else's data; let go, nothing of his stays */
function testHippoDesk(): void
{
    $d = desks()['hippocrash'] ?? null;
    check('hippo desk: registered, with one action, and that only looks', $d !== null && array_keys($d['actions']) === ['refresh']);
    same('hippo desk: no finding for the Team Lead, no numbers, no night work', [false, false, false], [!empty($d['checks']), !empty($d['metrics']), !empty($d['night'])]);
    $src = '';
    foreach (glob(OFFICE_DIR . '/agent/desks/hippocrash*.php') ?: [] as $f) {
        $src .= php_strip_whitespace($f);
    }
    check('hippo desk: he tells nobody anything', !preg_match('/officeNotify\(|\bfinding\(|OFFICE_NOTIFY/', $src));
    check('hippo desk: no command of his own but the look into the folders', substr_count($src, 'proc_open(') === 1 && !preg_match('/\brun(?:All)?\(|\bexec\(|shell_exec|system\(|hostLaunch|\bdd\b|smartctl|\'(?:scrub|online|offline|replace|repair|attach|detach|import|export)\'/', $src));
    check('hippo desk: nobody else\'s files: a colleague\'s only through the shared library', !preg_match('#(?<!BACKUP_)DATA_DIR \. \'/(?!\' \. HIPPO)#', $src) && !preg_match('#(?:watchman|cleanup|restore|snapshot|moverelli|jack|advisor|logs|caretaker)(?:/|-|\.json)#', $src));
    same('hippo desk: he isn\'t among the senders of notifications', false, in_array('hippocrash', OFFICE_NOTIFY_DESKS, true));
    same('hippo desk: let go: his two files go', ['hippocrash-map.json', 'hippocrash-memory.json'], (function (): array {
        $t = hardeningTmp('hippo-letgo');
        foreach ([HIPPO_MAP, HIPPO_MEMORY, 'hippocrash.json', 'hippo.json', 'watchman.json'] as $f) {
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
    hippoScan();
    same('hippo desk: not hired: a look leaves nothing behind, and starts no process', [$before, null], [$files(), $GLOBALS['hippoMap']]);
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
    $keep = [$GLOBALS['hippoMap'], $GLOBALS['hippoNext']];
    $GLOBALS['hippoMap'] = null;
    $looks = function (bool $running, bool $hired, bool $asleep): int {
        $n = 0;
        $GLOBALS['hippoNext'] = 0;
        for ($i = 0; $i < 2; $i++) {
            hippoTick($running, $hired, '/mnt/cache/appdata/x', ['cache' => $asleep], function () use (&$n): void { $n++; });
        }
        return $n;
    };
    same('hippo quiet: two passes of the agent: one look; none while the data folder sleeps, the array stands or he isn\'t hired', [1, 0, 0, 0], [$looks(true, true, false), $looks(true, true, true), $looks(false, true, false), $looks(true, false, false)]);
    [$GLOBALS['hippoMap'], $GLOBALS['hippoNext']] = $keep;
    hardeningRm($tmp);
}

/** His look into the folders while it hangs: ended, left behind, tried again later — the agent never waits */
function testSecondTimeHippo(): void
{
    $tmp = hardeningTmp('hippo-hang');
    $keep = [$GLOBALS['hippoMapCommand'] ?? null, $GLOBALS['hippoMap'], $GLOBALS['hippoNext']];
    try {
        $GLOBALS['hippoMapCommand'] = ['sleep', '30'];
        hippoMapStart([]);
        $t = hrtime(true);
        hippoTick(true, false);
        check('second time, doctor: a look going on: not waited for', $GLOBALS['hippoMap'] !== null && hrtime(true) - $t < 1e8);
        $GLOBALS['hippoMap']['until'] = 0;
        hippoTick(true, false);
        check('second time, doctor: … over its time: let go of, at once', $GLOBALS['hippoMap'] === null && hrtime(true) - $t < 1e9);
        runLeftSweep();
        // `tried`: the place that hung isn't first in line again, and it is looked at again a day later
        $now = 1800000000;
        $f = ['now' => $now, 'ready' => true, 'disks' => ['disk1' => ['type' => 'Data', 'id' => 'A', 'fsStatus' => 'Mounted'], 'disk2' => ['type' => 'Data', 'id' => 'B', 'fsStatus' => 'Mounted']], 'parity' => ['emulated' => []]];
        $p = array_map(fn ($n) => ['name' => $n, 'kind' => 'data', 'asleep' => false, 'cases' => []], ['disk1', 'disk2']);
        $none = ['shares' => [], 'pools' => [], 'array' => false];
        $m = ['roots' => ['disk1' => ['tried' => $now - 100]]];
        same('second time, doctor: a place that hung: not tried again at once; a day later again, last in line; the clock was ahead: not for ever', [['disk2'], ['disk2', 'disk1'], ['disk2']],
            [hippoMapDue($p, $f, $m, HIPPO_MAP_DAY, $none), hippoMapDue($p, ['now' => $now + 2 * 86400] + $f, $m, HIPPO_MAP_DAY, $none), hippoMapDue($p, $f, ['roots' => ['disk1' => ['tried' => $now + 900 * 86400]]], HIPPO_MAP_DAY, $none)]);
    } finally {
        [$GLOBALS['hippoMapCommand'], $GLOBALS['hippoMap'], $GLOBALS['hippoNext']] = $keep;
        if ($keep[0] === null) {
            unset($GLOBALS['hippoMapCommand']);
        }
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
    same('hippo words: a title for every situation he can meet', [], $miss('case', array_map(fn ($s) => $title[$s] ?? $s, [...array_keys(DISKSTATE_RANK), 'unknown', 'disabled', 'unbuilt', 'parity_off', 'parity_gone', 'exposed', 'overrun', 'filling', ...array_keys(HIPPO_PARTS)])));
    same('hippo words: … a word for every verdict, and what it means', [[], []], [$miss('verdict', HIPPO_LEVELS), $miss('verdict_text', HIPPO_LEVELS)]);
    $codes = ['phase', 'unseen', 'unmounted', 'unread', 'asleep', 'parity_off_self', 'parity_carries', 'parity_spare', 'parity_self', 'clear', 'emulated', 'rebuilding', 'too_many', 'no_parity', 'parity', 'parity_used', 'parity_building', 'parity_off',
        'strange', 'split', 'stands', 'single', 'stripe', 'reserve', 'reserve_used', 'filling', 'behind'];
    $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/hippocrash-loss.php');
    same('hippo words: every reason for a loss has its sentence, every sentence its reason in the code', [[], [], []], [$miss('loss.why', $codes), array_values(array_filter($codes, fn ($x) => !str_contains($src, "'$x'"))),
        array_values(array_diff(array_map(fn ($k) => substr($k, 9), array_values(array_filter(array_keys($de), fn ($k) => str_starts_with($k, 'loss.why.')))), $codes))]);
    same('hippo words: every phase, every kind of copy, every counter', [[], [], []], [$miss('phase', ['maintenance', 'stopped', 'starting', 'stopping', 'formatting', 'toomany', 'unread']),
        $miss('saved', array_values(array_diff(HIPPO_SAVED_ORDER, ['unset']))), $miss('attr', [...array_map('strval', HIPPO_WEAR), (string) HIPPO_CRC, 'media'])]);
    $wrong = [];
    foreach ($l as $c => $all) {
        foreach (HIPPO_PARTS as $k => $letters) {
            if (count(preg_split('/(?<=[.!?])\s+/u', (string) ($all["board.$k"] ?? '')) ?: []) !== strlen($letters)) {
                $wrong[] = "$c $k";
            }
        }
    }
    same('hippo words: his own sentences: as many as their letters', [], $wrong);
    // the operating table: planned, and nothing else is claimed
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    preg_match_all("/\{ id: '(\w+)', original: '(\w+)', act: null \}/", $js, $o);
    same('hippo words: the operating table: four operations, none of them there yet, each said when, what, and what happens to the original', [['rescue', 'files', 'repair', 'open'], [], []],
        [$o[1], array_merge(...array_map(fn ($x) => $miss("op.$x", ['title', 'when', 'what']), $o[1])), $miss('op', array_map(fn ($x) => "original_$x", $o[2]))]);
    check('hippo words: … every card says «comes later», and there is no button', str_contains($js, "chip: T('op.later')") && !preg_match('/op\\.\w*(?:start|do|go)\b/', $js));
    check('hippo page: read only: it asks the agent for nothing but its state', !str_contains($js, 'Office.api.post('));
    // taken apart under node
    $boards = [];
    foreach ([...array_keys(DISKSTATE_RANK), 'unknown', 'disabled', 'unbuilt', 'parity_off', 'exposed', 'overrun'] as $sit) {
        foreach (['xfs', 'zfs', 'btrfs'] as $fs) {
            $b = diskstateBoard(['sit' => $sit, 'fs' => $fs, 'was' => $fs, 'cache' => $fs !== 'xfs', 'id' => $fs === 'zfs' ? '' : 'S', 'old' => $fs === 'btrfs' ? 'S1' : '']);
            $b === null || $boards[] = ['name' => "$sit $fs", 'parts' => diskstateBoardParts($b)];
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
