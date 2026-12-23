<?php
declare(strict_types=1);

/*
 * What state a disk or a pool is in (agent/lib/diskstate.php), what the Night Watchman tells of it (watchman-disks.php) and what
 * Ms. Dustdevil's «Where is what» counts as reserve (where.php) — 2.0.4, on what a real server showed: tests/fixtures/diskstate/,
 * recorded on Tower (Unraid 7.4.0, OpenZFS 2.4.4, 2026-12-23) with a virtual disk and throwaway pools on loop devices.
 *   zpool.json       `zpool status -j` by case (devices made to fail with device-mapper, taken away before an import, replaced …)
 *   zpool-text.json  the plain `zpool status -P` of the same moments
 *   btrfs.json       /sys/fs/btrfs/<uuid>/ by case: file => content
 *   unraid.json      disks.ini and var.ini by case: a new disk, its type changed, its superblock destroyed, maintenance mode …
 */

function diskstateFixture(string $file, string $case): mixed
{
    static $all = [];
    $all[$file] ??= json_decode((string) file_get_contents(__DIR__ . "/fixtures/diskstate/$file.json"), true);
    return $all[$file][$case];
}

/** /sys/fs/btrfs of a case below $dir; returns the UUID */
function diskstateSys(string $dir, string $case, array $over = []): string
{
    $uuid = '6b853aef-85e1-43bc-ac5d-02cab94b6436';
    hardeningRm($dir);
    @mkdir("$dir/features", 0700, true);
    foreach ($over + diskstateFixture('btrfs', $case) as $f => $text) {
        @mkdir(dirname("$dir/$uuid/$f"), 0700, true);
        file_put_contents("$dir/$uuid/$f", "$text\n");
    }
    return $uuid;
}

/** Unraid's disks.ini of a case, by section; $over: keys of the virtual pool's section changed */
function diskstateIni(string $case, array $over = [], string $section = 'uso204v'): array
{
    $ini = array_column(parse_ini_string(diskstateFixture('unraid', $case)['disks'], true, INI_SCANNER_RAW), null, 'name');
    $ini[$section] = array_replace($ini[$section] ?? [], $over);
    return $ini;
}

function diskstateIniText(array $ini): string
{
    $out = '';
    foreach ($ini as $s => $d) {
        $out .= "[\"$s\"]\n" . implode('', array_map(fn ($k, $v) => "$k=\"$v\"\n", array_keys($d), $d));
    }
    return $out;
}

function testDiskstateZpool(): void
{
    $sum = function (array $json): array {
        $p = diskstateZpools($json)['uso204'];
        return [$p['layout'], $p['plan'], $p['left'], $p['lost'], array_map(fn ($m) => diskstateMember($m, $p, false) . " {$m['state']}" . ($m['busy'] ? ' busy' : ''), $p['bad'])];
    };
    $cases = [
        // what the pool can bear by its layout, what it can bear now, lost, what doesn't work
        'ok'                   => ['2× mirror', 1, 1, false, []],
        '3way'                 => ['mirror', 2, 2, false, []],
        'data-dead'            => ['2× mirror', 1, 0, false, ['last FAULTED']],          // the pool and its mirror still call themselves ONLINE
        'special-one-dead'     => ['2× mirror', 1, 0, false, ['last FAULTED']],
        'log-dead'             => ['2× mirror', 1, 1, false, ['log FAULTED']],
        'import-missing'       => ['2× mirror', 1, 0, false, ['last UNAVAIL', 'aside UNAVAIL', 'aside UNAVAIL']],
        'offline-by-hand'      => ['2× mirror', 1, 0, false, ['offline OFFLINE']],
        'raidz2-one'           => ['raidz2', 2, 1, false, ['reserve FAULTED']],
        'raidz2-two'           => ['raidz2', 2, 0, false, ['last FAULTED', 'last FAULTED']],
        'stripe-ok'            => ['stripe', 0, 0, false, []],
        'stripe-dead'          => ['stripe', 0, 0, true, []],                              // it stands still, every device ONLINE
        // being filled: a device is ONLINE long before it holds everything — not known, never the layout's number
        'attach-filling'       => ['mirror', 1, null, false, []],
        'attach-done'          => ['mirror', 1, 1, false, []],
        'online-catching-up'   => ['mirror', 1, null, false, []],
        'replace-good-disk'    => ['mirror', 1, null, false, []],
        'replace-bad-disk'     => ['mirror', 1, 0, false, ['last UNAVAIL busy']],
        'spare-works'          => ['mirror', 1, 0, false, ['last FAULTED busy']],
        'spare-in'             => ['mirror', 1, 1, false, ['reserve FAULTED busy']],       // the spare is filled: it counts
        'removed-toplevel'     => ['single', 0, 0, false, []],
    ];
    foreach ($cases as $case => $want) {
        same("diskstate zfs: $case", $want, $sum(diskstateFixture('zpool', $case)));
    }
    same('diskstate zfs: Unraid would be told ONLINE for all of these', ['ONLINE', 'ONLINE', 'ONLINE', 'ONLINE'],
        array_map(fn ($c) => diskstateFixture('zpool', $c)['pools']['uso204']['state'], ['data-dead', 'special-one-dead', 'log-dead', 'raidz2-two']));
    // a ZFS without JSON: the plain status says the same (but for the device's guid)
    foreach (array_intersect(array_keys($cases), array_keys(json_decode((string) file_get_contents(__DIR__ . '/fixtures/diskstate/zpool-text.json'), true))) as $case) {
        same("diskstate zfs: $case, from the plain status", $cases[$case], $sum(diskstateZpoolText(diskstateFixture('zpool-text', $case))));
    }
    // one bare special device beside mirrors: without it the pool is gone — no reserve, whatever the mirrors are
    $j = diskstateFixture('zpool', 'ok');
    $sa = $j['pools']['uso204']['special']['mirror-2']['vdevs']['uso204-sa'];
    $j['pools']['uso204']['special'] = ['uso204-sa' => $sa];
    same('diskstate zfs: mirrors with a special device of its own: none may fail', [0, 0], array_slice($sum($j), 1, 2));
    $j['pools']['uso204']['special']['uso204-sa']['state'] = 'FAULTED';
    same('diskstate zfs: … and it fails: the pool is lost', [true, ['gone FAULTED']], array_slice($sum($j), 3));
    $j = diskstateFixture('zpool', 'ok');
    $j['pools']['uso204']['vdevs']['uso204']['vdevs']['mirror-0']['vdevs']['uso204-a']['state'] = 'DEGRADED';
    same('diskstate zfs: a device with too many errors that ZFS can\'t switch off doesn\'t count as a reserve', [0, ['last DEGRADED']], [$sum($j)[2], $sum($j)[4]]);
    $j['pools']['uso204']['vdevs']['uso204']['vdevs'] = ['newkind-0' => ['name' => 'newkind-0', 'vdev_type' => 'newkind', 'state' => 'ONLINE', 'vdevs' => []]];
    same('diskstate zfs: a layout nobody knows: not known', [null, null], array_slice($sum($j), 1, 2));
    same('diskstate zfs: no status, nothing said', [null, null, []], [diskstateZpools(null), diskstateZpools(['x' => 1]), diskstateZpools(['pools' => ['a' => 5]])]);
}

function testDiskstateBtrfs(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-diskbtrfs-' . getmypid();
    $sum = function (string $case, array $over = []) use ($tmp): array {
        $uuid = diskstateSys($tmp, $case, $over);
        $f = diskstateBtrfs($tmp)[$uuid];
        return [$f['profiles'], $f['plan'], $f['left'], $f['missing'], array_map(fn ($m) => $m['errors'], $f['members'])];
    };
    $real = [
        'ok'              => [['raid1'], 1, 1, 0, [1 => 0, 2 => 0]],
        'live-dead'       => [['raid1'], 1, 1, 0, [1 => 0, 2 => 23]],            // it failed while in use: only its counters say so
        'missing'         => [['raid1'], 1, 0, 1, [1 => 0, 2 => 11]],
        'missing-written' => [['raid1', 'single'], 0, 0, 1, [1 => 0, 2 => 11]],  // written while one was missing: «single» beside «raid1»
    ];
    foreach ($real as $case => $want) {
        same("diskstate btrfs: $case", $want, $sum($case));
    }
    same('diskstate btrfs: data raid1, metadata dup: nothing may fail', [0, 0], array_slice($sum('ok', ['allocation/metadata/dup/total_bytes' => '1048576']), 1, 2));
    same('diskstate btrfs: a kind of chunk nobody knows: not known', [null, null], array_slice($sum('ok', ['allocation/data/raid9/total_bytes' => '1048576']), 1, 2));
    same('diskstate btrfs: who is who', [1 => '/dev/sdb1', 3 => '/dev/mapper/sdc1'],
        diskstateBtrfsPaths("Label: none  uuid: x\n\tTotal devices 3 FS bytes used 1\n\tdevid    1 size 1 used 1 path /dev/sdb1\n\tdevid    2 size 0 used 0 path  MISSING\n\tdevid    3 size 1 used 1 path /dev/mapper/sdc1\n"));
    hardeningRm($tmp);
}

/** An unmountable disk: a broken one, a new one, one the user is changing — Unraid has the same two texts for all */
function testDiskstateUnmountable(): void
{
    $never = function (): string { throw new LogicException('looked at the disk'); };
    $say = fn (string $c) => fn (): string => $c;
    $d = fn (string $case, array $over = []) => diskstateIni($case, $over)['uso204v'];
    $xfs = ['n' => 'uso204v', 'fs' => 'xfs'];
    same('diskstate unmount: Unraid\'s words are the same for a new disk and a broken one', ['Unmountable: wrong or no file system', 'Unmountable: wrong or no file system'],
        [$d('new-blank-typed')['fsStatus'], $d('xfs-sb-gone')['fsStatus']]);
    $cases = [
        // what => [disk, seen mounted, what lies on it, situation]
        'mounted'                                          => [$d('xfs-ok'), $xfs, $never, null],
        'a new disk'                                       => [$d('new-blank'), null, $say('blank'), null],
        'a new disk, its type chosen'                      => [$d('new-blank-typed'), null, $say('blank'), null],
        'its superblock destroyed, it ran here'            => [$d('xfs-sb-gone'), $xfs, $never, 'lost'],
        '… set to «auto»'                                  => [$d('xfs-sb-gone', ['fsType' => 'auto']), $xfs, $never, 'lost'],
        '… nobody ever saw it mounted'                     => [$d('xfs-sb-gone'), null, $say('data'), 'unsure'],
        '… asleep'                                         => [$d('xfs-sb-gone'), null, $say('asleep'), 'asleep'],
        '… it can\'t be read'                              => [$d('xfs-sb-gone'), null, $say('unread'), 'unread'],
        'the user chose another type'                      => [$d('retyped'), ['n' => 'uso204v', 'fs' => 'btrfs'], $never, 'retyped'],
        '… the same one, encrypted'                        => [$d('xfs-sb-gone', ['fsType' => 'luks:xfs']), $xfs, $never, 'lost'],
        'encrypted, no key'                                => [$d('xfs-sb-gone', ['fsType' => 'luks:xfs', 'luksState' => '2']), $xfs, $never, 'locked'],
        'an array disk that is emulated'                   => [$d('xfs-sb-gone', ['type' => 'Data', 'status' => 'DISK_NP_DSBL', 'device' => '', 'id' => '']), $xfs, $never, 'emulated'],
        'maintenance mode'                                 => [$d('maint'), $xfs, $never, null],
        'being mounted'                                    => [$d('xfs-ok', ['fsStatus' => 'Mounting']), $xfs, $never, null],
        'being formatted'                                  => [$d('xfs-ok', ['fsStatus' => 'Formatting']), $xfs, $never, null],
    ];
    foreach ($cases as $what => [$disk, $was, $content, $want]) {
        same("diskstate unmount: $what", $want, diskstateUnmountable($disk, $was, $content));
    }
    $var = fn (array $o): bool => diskstateReady($o + ['fsState' => 'Started', 'mdState' => 'STARTED', 'startMode' => 'Normal']);
    same('diskstate: judged only with the array started for real', [true, false, false, false, false, false, false],
        [$var([]), $var(['startMode' => 'Maintenance']), ...array_map(fn ($s) => $var(['fsState' => $s]), ['Starting', 'Stopping', 'Stopped', 'Formatting']), diskstateReady([])]);
    same('diskstate: maintenance mode as Unraid writes it', [false, true, false],
        array_map(fn ($c) => diskstateReady(parse_ini_string(diskstateFixture('unraid', $c)['var'])), ['maint', 'xfs-sb-gone', 'missing-stopped']));

    // what lies on it: a few places, once; a sleeping disk is never read
    $tmp = sys_get_temp_dir() . '/office-tests-diskcontent-' . getmypid();
    @mkdir("$tmp/sde1", 0700, true);
    $gb = 1 << 30;
    file_put_contents("$tmp/sde1/size", (string) ($gb / 512) . "\n");
    $reads = [];
    $disk = function (int $at) use (&$reads): callable {
        return function (string $dev, int $from, int $n) use (&$reads, $at): string {
            $reads[] = [$dev, $from];
            return $at >= $from && $at < $from + $n ? str_repeat("\0", $at - $from) . 'x' . str_repeat("\0", $n - ($at - $from) - 1) : str_repeat("\0", $n);
        };
    };
    $x = $d('xfs-sb-gone');
    same('diskstate content: blank', 'blank', diskstateContent($x, $disk(-1), $tmp));
    check('diskstate content: … a few places, the partition', count($reads) >= 5 && count($reads) <= 8 && array_unique(array_column($reads, 0)) === ['sde1'], json_encode($reads));
    foreach (['XFS\' first group behind its superblock' => 4096, 'btrfs\' second superblock' => 64 << 20, 'XFS\' second group' => $gb / 4, 'XFS\' last group' => $gb / 4 * 3, 'ZFS\' label at the end' => $gb - 262144] as $what => $at) {
        same("diskstate content: $what is found", 'data', diskstateContent($x, $disk((int) $at), $tmp));
    }
    $reads = [];
    same('diskstate content: asleep — not read', ['asleep', []], [diskstateContent(['spundown' => '1'] + $x, $disk(-1), $tmp), $reads]);
    same('diskstate content: no answer, no such device', ['unread', 'unread'], [diskstateContent($x, fn () => null, $tmp), diskstateContent(['deviceSb' => 'sdz1'] + $x, $disk(-1), $tmp)]);
    hardeningRm($tmp);
}

function testDiskstateArray(): void
{
    $ini = diskstateIni('good-stopped');
    $p2 = ['device' => 'sdf', 'id' => 'P2', 'idSb' => 'P2', 'status' => 'DISK_OK'];
    $a = fn (array $over, array $building = []): array => waParity(array_replace_recursive($ini, $over), $building);
    $sum = fn (array $over, array $building = []): array => (fn ($x) => [$x['present'], $x['works'], $x['left'], $x['off'], $x['emulated']])($a($over, $building));
    same('array: as Tower has it — one parity disk, the second place empty', [1, 1, 1, [], []], $sum([]));
    same('array: disabled', [1, 0, 0, ['parity'], []], $sum(['parity' => ['status' => 'DISK_DSBL']]));
    same('array: not valid (never synced)', [1, 0, 0, ['parity'], []], $sum(['parity' => ['status' => 'DISK_INVALID']]));
    same('array: being built', [1, 0, 0, ['parity'], []], $sum([], ['parity' => ['what' => 'parity']]));
    same('array: gone, still assigned', [0, 0, 0, ['parity'], []], $sum(['parity' => ['device' => '', 'id' => '', 'status' => 'DISK_NP_DSBL']]));
    same('array: a data disk gone — what is left of one parity disk is none', [1, 1, 0, [], ['disk1']], $sum(['disk1' => ['device' => '', 'id' => '', 'status' => 'DISK_NP_DSBL']]));
    same('array: two parity disks, a data disk being rebuilt', [2, 2, 1, [], ['disk1']], $sum(['parity2' => $p2, 'disk1' => ['status' => 'DISK_INVALID']], ['disk1' => ['what' => 'rebuild']]));
    same('array: no parity disk', [0, 0, null, [], []], $sum(['parity' => ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP_DSBL']]));
}

/** «Where is what»: a pool's reserve is what is left, not how it was built (a stand-in zpool; bin() finds only the system's) */
function testWherePoolReserve(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-wherepool-' . getmypid();
    $uuid = diskstateSys("$tmp/sys", 'missing-written');
    $pools = array_column(waPoolRedundancy([], [['fs' => 'btrfs', 'mount' => '/mnt/uso204b', 'source' => '/dev/dm-0'], ['fs' => 'btrfs', 'mount' => '/mnt/disk9', 'source' => '/dev/dm-0']], "$tmp/sys"), null, 'name');
    same('where: a btrfs pool with a device missing and «single» chunks beside «raid1»: nothing may fail', [[0, 0, 2, ['devid 2']], false],
        [(fn ($p) => [$p['tolerates'], $p['plan'], $p['devices'], array_column($p['out'], 'name')])($pools['uso204b'] ?? ['tolerates' => '?', 'plan' => '?', 'devices' => 0, 'out' => []]), isset($pools['disk9'])]);
    diskstateSys("$tmp/sys", 'missing');
    same('where: … one missing of a «raid1»: built for one, none left', [0, 1], (fn ($p) => [$p['tolerates'], $p['plan']])(array_column(waPoolRedundancy([], [['fs' => 'btrfs', 'mount' => '/mnt/uso204b', 'source' => '/dev/dm-0']], "$tmp/sys"), null, 'name')['uso204b']));
    check('where: … by its UUID', preg_match('/^[0-9a-f-]{36}$/D', $uuid) === 1);
    hardeningRm($tmp);
}

/**
 * A server for the Night Watchman's disks: round($unraid case, $zpool case, $btrfs case, $time, …) looks and compares.
 */
final class WatchDisks
{
    public array $book = [];
    public array $st = [];
    public array $asked = [];           // what the stand-in zpool was asked
    public string $content = 'data';

    public function __construct(public string $tmp)
    {
        @mkdir("$tmp/sys", 0700, true);
        foreach (['zpool' => 'if [ "$1" = list ]; then echo cache; echo tank; exit 0; fi; [ -s %s/status.json ] && cat %s/status.json', 'btrfs' => 'cat %s/show 2>/dev/null'] as $bin => $sh) {
            file_put_contents("$tmp/$bin", "#!/bin/sh\necho \"\$*\" >> '$tmp/asked'\n" . str_replace('%s', $tmp, $sh) . "\n");
            chmod("$tmp/$bin", 0755);
        }
    }

    /** $ini: disks.ini by section; $zpool: a status by pool name; returns [kinds booked, open entries' situations] */
    public function round(array $ini, int $now, array $zpool = [], array $var = [], bool $fresh = false): array
    {
        file_put_contents("{$this->tmp}/disks.ini", diskstateIniText($ini));
        file_put_contents("{$this->tmp}/var.ini", implode('', array_map(fn ($k, $v) => "$k=\"$v\"\n", array_keys($var += ['fsState' => 'Started', 'mdState' => 'STARTED', 'startMode' => 'Normal']), $var)));
        file_put_contents("{$this->tmp}/status.json", $zpool ? json_encode(['pools' => $zpool]) : '');
        @unlink("{$this->tmp}/asked");
        $paths = ['disk_state' => true, 'var_ini' => "{$this->tmp}/var.ini", 'disks_ini' => "{$this->tmp}/disks.ini", 'zpool' => "{$this->tmp}/zpool", 'btrfs' => "{$this->tmp}/btrfs",
                  'sys_btrfs' => "{$this->tmp}/sys", 'sys_class_block' => "{$this->tmp}/block",
                  'disk_read' => fn (string $dev, int $at, int $n): ?string => ['blank' => str_repeat("\0", 4096), 'data' => 'x', 'unread' => null][$this->content]];
        $look = watchmanDisksLook($paths, watchmanDisksMem($this->st['disks'] ?? null));
        $this->asked = is_file("{$this->tmp}/asked") ? file("{$this->tmp}/asked", FILE_IGNORE_NEW_LINES) : [];
        return [watchmanDisksCompare($this->book, $this->st, $look, $now, $fresh), $this->open()];
    }

    public function open(): array
    {
        return array_values(array_map(fn ($e) => watchmanEntryVariant($e) . (!empty($e['important']) ? '!' : ''), array_filter($this->book, 'watchmanOpen')));
    }

    public function last(): array
    {
        return $this->book[array_key_last($this->book)];
    }
}

/** A ZFS status of the recorded pool under another name, its devices Unraid's */
function watchDisksPool(string $case, string $name = 'tank', array $dev = ['uso204-a' => 'sdh1', 'uso204-b' => 'sdi1']): array
{
    $j = str_replace(array_map(fn ($d) => "\"\\/dev\\/mapper\\/$d\"", array_keys($dev)), array_map(fn ($d) => "\"\\/dev\\/$d\"", $dev), (string) json_encode(diskstateFixture('zpool', $case)['pools']['uso204']));
    $p = json_decode($j, true);
    return [$name => ['name' => $name, 'pool_guid' => '77', 'vdevs' => [$name => $p['vdevs']['uso204']]] + $p];
}

/** disks.ini with a ZFS pool of two disks beside Tower's own */
function watchDisksIni(array $over = []): array
{
    $m = fn (string $n, string $dev, array $more = []) => ['name' => $n, 'device' => $dev, 'id' => "SERIAL-$n", 'rotational' => '1', 'spundown' => '0', 'status' => 'DISK_OK', 'type' => 'Cache',
        'idSb' => "SERIAL-$n", 'deviceSb' => "{$dev}1"] + $more;
    return array_replace_recursive(array_diff_key(diskstateIni('good-stopped'), ['uso204v' => 1, 'cache' => 1, 'cache2' => 1, 'disk2' => 1])
        + ['tank' => $m('tank', 'sdh', ['fsType' => 'zfs', 'fsStatus' => 'Mounted', 'uuid' => '77']), 'tank2' => $m('tank2', 'sdi')], ['disk1' => ['fsStatus' => 'Mounted']], $over);
}

/** An unmountable disk in his rounds: told once, with its board; quiet or silent when it is the user's own doing */
function testWatchmanDisksUnmount(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $w = new WatchDisks($tmp = sys_get_temp_dir() . '/office-tests-watchdisks-' . getmypid());
    @mkdir("$tmp/block/sde1", 0700, true);
    @mkdir("$tmp/block/sde", 0700, true);
    file_put_contents("$tmp/block/sde1/size", '2097088');
    file_put_contents("$tmp/block/sde/size", '2097152');
    // a new disk: assigned, unmountable, formatted — never a word; read once
    $w->content = 'blank';
    same('watch disks: a new empty disk, round after round: nothing', [[[], []], [[], []]], [$w->round(diskstateIni('new-blank'), $now), $w->round(diskstateIni('new-blank'), $now + 900)]);
    $w->content = 'data';          // whoever read it a second time would think otherwise
    same('watch disks: … looked at once', [[], []], $w->round(diskstateIni('new-blank-typed'), $now + 1800));
    same('watch disks: … formatted', [[], []], $w->round(diskstateIni('xfs-ok'), $now + 2100));
    // its superblock destroyed
    $r = $w->round(diskstateIni('xfs-sb-gone'), $now + 2400);
    same('watch disks: it ran, and can\'t be mounted any more: told at the first look', [['hw_unmount'], ['hw_unmount_lost!']], $r);
    same('watch disks: … once', [[], ['hw_unmount_lost!']], $w->round(diskstateIni('xfs-sb-gone'), $now + 2700));
    same('watch disks: … the array stops, starts, in maintenance mode, formats: nothing new, nothing over', array_fill(0, 4, [[], ['hw_unmount_lost!']]),
        [$w->round(diskstateIni('good-stopped'), $now + 3000, [], ['fsState' => 'Stopped', 'mdState' => 'STOPPED']), $w->round(diskstateIni('xfs-sb-gone', ['fsStatus' => '-']), $now + 3100, [], ['fsState' => 'Starting']),
         $w->round(diskstateIni('maint'), $now + 3200, [], ['startMode' => 'Maintenance']), $w->round(diskstateIni('xfs-sb-gone', ['fsStatus' => 'Formatting']), $now + 3300, [], ['fsState' => 'Formatting'])]);
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        $e = $w->last();
        $text = officeNotifyText('watchman', watchmanEntryKey($e), ['n' => 1] + watchmanText($e, $lang), $lang) . ' ' . watchmanDisksStop($e, $lang);
        check("watch disks: its words and its board in $lang, nothing left open", str_contains($text, 'uso204v') && str_contains($text, 'XFS') && !preg_match('/\{\w+\}|disk\.stop/', $text) && strlen($text) > 200, $text);
    }
    check('watch disks: an alert: one click from gone', watchmanDisksAlert([$w->last()]));
    $js = (string) file_get_contents(dirname(__DIR__) . '/public/desks/watchman/desk.js');
    same('watch disks: the page and the messenger call the same boards calm', DISKSTATE_CALM, preg_match('/STOP_CALM = \\[([^\\]]*)\\]/', $js, $m) ? array_map(fn ($x) => trim($x, " '"), explode(',', $m[1])) : null);
    foreach (DISKSTATE_RANK as $sit => $_) {            // every situation has its words; every board its text
        check("watch disks: words for $sit", officeNotifyText('watchman', "entry.hw_unmount_$sit") . officeNotifyText('watchman', "entry.hw_member_$sit") !== '');
        check("watch disks: board for $sit", diskstateStop($sit) === null ? in_array($sit, ['aside', 'offline'], true) : officeNotifyText('', 'disk.stop.' . diskstateStop($sit)) !== '');
    }

    // the same on an array disk that is emulated; the type changed by the user; a key missing
    $w2 = new WatchDisks("$tmp/2");
    $w2->round(diskstateIni('formatted'), $now);
    same('watch disks: the user chose another type: a quiet line', [['hw_unmount'], ['hw_unmount_retyped']], $w2->round(diskstateIni('retyped'), $now + 300));
    same('watch disks: … and formatted it: over by itself', [[], [], 'healed'], [...$w2->round(diskstateIni('xfs-ok'), $now + 600), $w2->last()['by']]);
    same('watch disks: a missing key: a quiet line', [['hw_unmount'], ['hw_unmount_locked']], $w2->round(diskstateIni('xfs-sb-gone', ['luksState' => '2']), $now + 900));
    check('watch disks: … no alert', !watchmanDisksAlert([$w2->last()]));
    $w3 = new WatchDisks("$tmp/3");
    $gone = ['disk1' => ['fsStatus' => 'Unmountable: wrong or no file system', 'device' => '', 'id' => '', 'status' => 'DISK_NP_DSBL']];
    $w3->round(watchDisksIni(), $now);
    same('watch disks: an emulated array disk that can\'t be mounted', [['hw_unmount'], ['hw_unmount_emulated!']], $w3->round(watchDisksIni($gone), $now + 300));

    // the first look ever (the update to 2.0.4) finds one: something on it — told once it stays so; asleep — a quiet line until it is awake
    $w4 = new WatchDisks("$tmp/4");
    rename("$tmp/block", "$tmp/4/block");
    same('watch disks: never seen mounted, something on it: not at once …', [[], []], $w4->round(diskstateIni('xfs-sb-gone'), $now));
    same('watch disks: … ten minutes later', [['hw_unmount'], ['hw_unmount_unsure!']], $w4->round(diskstateIni('xfs-sb-gone'), $now + 600));
    $w5 = new WatchDisks("$tmp/5");
    rename("$tmp/4/block", "$tmp/5/block");
    $w5->content = 'blank';
    same('watch disks: asleep: a quiet line, never read', [['hw_unmount'], ['hw_unmount_asleep']], $w5->round(diskstateIni('new-blank-typed', ['spundown' => '1']), $now));
    same('watch disks: … awake and empty: over', [[], []], $w5->round(diskstateIni('new-blank-typed'), $now + 300));
    hardeningRm($tmp);
}

/** A pool's device that fails: told once, by its name, with what is left — whatever the pool calls itself */
function testWatchmanDisksMember(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $w = new WatchDisks($tmp = sys_get_temp_dir() . '/office-tests-watchmember-' . getmypid());
    $ini = watchDisksIni();
    $p = fn (): array => array_intersect_key($w->last()['p'], ['pool' => 1, 'name' => 1, 'id' => 1, 'state' => 1, 'left' => 1]);
    same('watch member: all well', [[], []], $w->round($ini, $now, watchDisksPool('ok')));
    same('watch member: only awake pools of Unraid\'s are asked', ['list -H -o name', 'status -j tank'], $w->asked);
    same('watch member: one half of a mirror fails, the pool says ONLINE', [['hw_member'], ['hw_member_last!']], $w->round($ini, $now + 300, watchDisksPool('data-dead')));
    same('watch member: … by its name, with what is left', ['pool' => 'tank', 'name' => 'tank2', 'id' => 'SERIAL-tank2', 'state' => 'FAULTED', 'left' => 0], $p());
    same('watch member: … told once', [[], ['hw_member_last!']], $w->round($ini, $now + 600, watchDisksPool('data-dead')));
    same('watch member: … asleep: not asked, nothing over', [[[], ['hw_member_last!']], []], [$w->round(watchDisksIni(['tank2' => ['spundown' => '1']]), $now + 900, watchDisksPool('ok')), $w->asked]);
    same('watch member: … no answer: nothing over', [[], ['hw_member_last!']], $w->round($ini, $now + 1200));
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        $e = $w->last();
        $text = officeNotifyText('watchman', watchmanEntryKey($e), ['n' => 1] + watchmanText($e, $lang), $lang) . ' ' . watchmanDisksStop($e, $lang);
        check("watch member: its words, the reserve and its board in $lang", str_contains($text, officeNotifyText('watchman', 'reserve.none', [], $lang)) && !preg_match('/\{\w+\}|disk\.stop|reserve\./', $text), $text);
    }
    same('watch member: replaced and filled: over', [[], []], $w->round($ini, $now + 1500, watchDisksPool('replaced')));
    // gone at the next import: its path may be another disk's by now, its name is remembered
    $w2 = new WatchDisks("$tmp/2");
    $w2->round($ini, $now, watchDisksPool('ok'));
    $moved = watchDisksIni(['tank2' => ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP', 'deviceSb' => ''], 'disk1' => ['device' => 'sdi', 'deviceSb' => 'md1p1']]);
    $j = watchDisksPool('import-missing');
    // the recorded guids differ from pool to pool: the missing device is the one that was tank2
    $guid = $w2->st['disks']['members'];
    $j = json_decode(str_replace('4602785601959729931', (string) array_search('tank2', array_column($guid, 'n') ? array_combine(array_map('strval', array_keys($guid)), array_column($guid, 'n')) : [], true), (string) json_encode($j)), true);
    same('watch member: missing at the import; a cache and a spare gone with it: quiet lines', [['hw_member', 'hw_member', 'hw_member'], ['hw_member_last!', 'hw_member_aside', 'hw_member_aside']],
        $w2->round($moved, $now + 300, $j));
    same('watch member: … named as it was, never by the disk that has its place in /dev now', ['tank2', 'SERIAL-tank2'], [$w2->book[0]['p']['name'], $w2->book[0]['p']['id']]);
    // the first disk of the pool is the one that is gone: the pool has no serial of its own then, and is still his
    $f = watchDisksIni(['tank' => ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP', 'deviceSb' => '']]);
    $wf = new WatchDisks("$tmp/f");
    $wf->round($ini, $now, watchDisksPool('ok'));
    $wf->round($f, $now + 300, watchDisksPool('data-dead'));
    same('watch member: the first disk of the pool gone: nothing over while it lasts', [[], ['hw_member_last!']], $wf->round($f, $now + 600));
    same('watch member: … the pool can\'t be mounted at all any more: it ran here', [['hw_unmount'], 'lost'],
        [$wf->round(array_replace_recursive($f, ['tank' => ['fsStatus' => 'Unmountable: wrong or no file system']]), $now + 900)[0], $wf->last()['p']['sit']]);
    // the user's own work: replaced, switched off by hand
    $w3 = new WatchDisks("$tmp/3");
    $w3->round($ini, $now, watchDisksPool('ok'));
    same('watch member: a healthy disk being replaced, a gone one being replaced: nothing', [[[], []], [[], []]],
        [$w3->round($ini, $now + 300, watchDisksPool('replace-good-disk')), $w3->round($ini, $now + 600, watchDisksPool('replace-bad-disk'))]);
    same('watch member: switched off by hand: a quiet line', [['hw_member'], ['hw_member_offline']], $w3->round($ini, $now + 900, watchDisksPool('offline-by-hand')));
    // worse: told again
    $w4 = new WatchDisks("$tmp/4");
    $w4->round($ini, $now, watchDisksPool('ok'));
    same('watch member: one of a raidz2: one more may fail', [['hw_member'], ['hw_member_reserve!']], $w4->round($ini, $now + 300, watchDisksPool('raidz2-one')));
    $w4->book[0]['told'] = $now + 301;
    same('watch member: … then a second one: both without a reserve', [['hw_member', 'hw_member'], ['hw_member_last!', 'hw_member_last!']],
        (function () use ($w4, $ini, $now): array {
            $w4->book[0]['noted'] = $now + 400;         // the first one answered
            return $w4->round($ini, $now + 600, (function (): array {
                $a = watchDisksPool('raidz2-one');
                $a['tank']['vdevs']['tank']['vdevs']['raidz2-0']['vdevs']['uso204-c']['state'] = 'FAULTED';
                return $a;
            })());
        })());
    same('watch member: the pool stands still, every device says ONLINE', [['hw_member'], ['hw_member_gone!']], (new WatchDisks("$tmp/5"))->round($ini, $now, watchDisksPool('stripe-dead')));

    // btrfs: its counters grow, a device is missing
    $w6 = new WatchDisks("$tmp/6");
    $uuid = diskstateSys("$tmp/6/sys", 'missing');
    file_put_contents("$tmp/6/show", "\tdevid    1 size 1 used 1 path /dev/sdh1\n\tdevid    2 size 1 used 1 path /dev/sdi1\n");
    $b = watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]);
    diskstateSys("$tmp/6/sys", 'ok', ['devinfo/2/error_stats' => "write_errs 5\nread_errs 0\nflush_errs 0\ncorruption_errs 0\ngeneration_errs 0"]);
    same('watch member: btrfs with old errors: the count is no news', [[], []], $w6->round($b, $now));
    diskstateSys("$tmp/6/sys", 'live-dead');
    same('watch member: … it grows: told, by how much', [['hw_member'], ['hw_member_errors!'], 18, 23, 'tank2'],
        [...$w6->round($b, $now + 300), $w6->last()['p']['grew'], $w6->last()['p']['errors'], $w6->last()['p']['name']]);
    same('watch member: … still the same count: nothing', [[], ['hw_member_errors!']], $w6->round($b, $now + 600));
    diskstateSys("$tmp/6/sys", 'missing');
    same('watch member: … missing at the next start', [['hw_member'], ['hw_member_errors!', 'hw_member_btrfs!'], 'tank2'], [...$w6->round($b, $now + 900), $w6->last()['p']['name']]);
    $w7 = new WatchDisks("$tmp/7");
    diskstateSys("$tmp/7/sys", 'ok');
    $w7->book[] = watchmanEntry('hw_io', 'hw_io:x', $now, ['disk' => 'tank2', 'dev' => 'sdi']);
    $w7->round($b, $now);
    diskstateSys("$tmp/7/sys", 'live-dead');
    same('watch member: … the log told it already (hw_io): a quiet line', [['hw_member'], false], [$w7->round($b, $now + 300)[0], !empty($w7->last()['important'])]);
    // a ZFS disk of the array: its own words, never «replace it in the pool»
    $w8 = new WatchDisks("$tmp/8");
    file_put_contents("$tmp/8/zpool", str_replace('echo tank', 'echo disk1', (string) file_get_contents("$tmp/8/zpool")));
    same('watch member: a ZFS disk of the array', [['hw_member'], ['hw_member_array!']],
        $w8->round(watchDisksIni(['disk1' => ['fsType' => 'zfs']]), $now, watchDisksPool('data-dead', 'disk1', ['uso204-b' => 'md1p1'])));
    hardeningRm($tmp);
}

/** The whole way: his round reads disks.ini, books, keeps his memory — and Unraid is told at once, with the board, as an alert */
function testWatchmanDisksRound(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $tmp = sys_get_temp_dir() . '/office-tests-watchdiskround-' . getmypid();
    [$src, $day] = ["$tmp/src", "$tmp/data/watchman"];
    foreach (["$src/plugins", "$src/extra", "$src/ssh/root", "$tmp/data"] as $d) {
        @mkdir($d, 0700, true);
    }
    foreach (['syslog' => '', 'go' => "#!/bin/bash\n", 'passwd' => "root:x:0:0::/root:/bin/bash\n", 'shadow' => 'root:$6$aa$bb:20000:0:99999:7:::' . "\n", 'sec_nfs.ini' => '', 'sec.ini' => '',
              'share.cfg' => '', 'zpool' => "#!/bin/sh\nexit 1\n", 'notify' => "#!/bin/bash\n{ printf '%s|' \"\$@\"; echo '#'; } >> '$tmp/notified'\n"] as $f => $text) {
        file_put_contents("$src/$f", $text);
    }
    chmod("$src/zpool", 0755);
    chmod("$src/notify", 0755);
    $envBefore = getenv('OFFICE_NOTIFY_BIN');
    putenv("OFFICE_NOTIFY_BIN=$src/notify");
    $calls = fn (): array => array_values(array_filter(explode("|#\n", (string) @file_get_contents("$tmp/notified"))));
    $round = function (string $case, int $t, array $over = []) use ($tmp, $src, $day): array {
        file_put_contents("$tmp/disks.ini", diskstateIniText(array_diff_key(diskstateIni($case, $over), ['cache' => 1, 'cache2' => 1, 'disk2' => 1])));
        file_put_contents("$tmp/var.ini", diskstateFixture('unraid', $case)['var']);
        return watchmanRound(['syslog' => "$src/syslog", 'plugins' => "$src/plugins", 'go' => "$src/go", 'extra' => "$src/extra", 'passwd' => "$src/passwd", 'shadow' => "$src/shadow",
            'ssh' => "$src/ssh", 'sec' => "$src/sec.ini", 'sec_nfs' => "$src/sec_nfs.ini", 'share_cfg' => "$src/share.cfg", 'etc_passwd' => "$src/passwd",
            'disk_state' => true, 'var_ini' => "$tmp/var.ini", 'disks_ini' => "$tmp/disks.ini", 'zpool' => "$src/zpool"], $day, 1000, $t, fn (): array => [], true, "$tmp/acks.json");
    };
    $round('xfs-ok', $now);
    $r = $round('xfs-sb-gone', $now + 300);
    $lang = officeNotifyLang();
    same('watch disks round: booked and told, one notification', [['hw_unmount'], [['kind' => 'hw_unmount', 'n' => 1, 'sent' => true]], 1], [$r['added'], $r['told'], count($calls())]);
    check('watch disks round: … an alert, with the board of its situation', str_contains($calls()[0] ?? '', '|-i|alert|')
        && str_contains($calls()[0] ?? '', officeNotifyText('', 'disk.stop.lost', ['name' => 'uso204v'], $lang)) && str_contains($calls()[0] ?? '', officeNotifyText('', 'disk.stop.always', [], $lang)), $calls()[0] ?? '');
    $round('xfs-ok', $now + 600);
    $r = $round('xfs-sb-gone', $now + 900);
    same('watch disks round: healed and broken again within the hour: told at once, not after it', [['hw_unmount'], 2], [$r['added'], count($calls())]);
    // answered on his page («this time»): quiet while it stays broken — and only then
    watchmanAck($w = array_values(array_filter(watchmanLoad($day)['book'], 'watchmanOpen'))[0]['id'], $day, $now + 910, false);
    $quiet = $round('xfs-sb-gone', $now + 950)['added'];
    $round('xfs-ok', $now + 1000);
    $r = $round('xfs-sb-gone', $now + 1050);
    same('watch disks round: answered on his page: quiet; repaired and broken again: told again', [[], ['hw_unmount'], 3, 'page'],
        [$quiet, $r['added'], count($calls()), array_column(watchmanLoad($day)['book'], 'by', 'id')[$w] ?? null]);
    same('watch disks round: never an exception «always in order» for a broken disk', [], watchmanRuleOffers(array_values(array_filter(watchmanLoad($day)['book'], 'watchmanOpen'))[0], []));
    $page = watchmanPageState($day, $now + 1051, false);
    same('watch disks round: the page has it, in the area «hardware»', ['hw_unmount_lost', 'hw', true], [$page['book'][0]['v'], $page['book'][0]['group'], $page['book'][0]['open']]);
    check('watch disks round: the night shift doesn\'t look (the array is stopped)', isset(watchmanPaths()['disk_state']) && !isset(watchmanNightPaths()['disk_state']));
    $round('xfs-ok', $now + 1200);
    $r = $round('retyped', $now + 1500, ['fsType' => 'btrfs']);
    same('watch disks round: the user changes its type: in the book, nobody told', [['hw_unmount'], [], 3], [$r['added'], $r['told'], count($calls())]);
    // the kernel's log about btrfs: the disk whose counters grew, never the one the pool happens to be mounted by
    same('watch disks round: btrfs\' log names the disk that fails', ['sdg1', null, 'sdf1', 'sdc1'], array_map(fn ($l) => logsignsMatch("Dec 24 00:11:08 Tower kernel: $l")['thing'] ?? null,
        ['BTRFS error (device sdf1): bdev /dev/sdg1 errs: wr 10, rd 0, flush 0, corrupt 0, gen 0', 'BTRFS error (device sdf1): error writing primary super block to device 2',
         'BTRFS error (device sdf1): parent transid verify failed on logical 1', 'BTRFS error (device dm-3): bdev /dev/mapper/sdc1 errs: wr 1, rd 0, flush 0, corrupt 0, gen 0']));
    putenv($envBefore === false ? 'OFFICE_NOTIFY_BIN' : "OFFICE_NOTIFY_BIN=$envBefore");
    @unlink(watchmanLockFile($day, 'book'));
    @unlink(watchmanLockFile($day, 'round'));
    hardeningRm($tmp);
}

/** «Second time» (tests/second-time-tests.php): healed, then broken again — told again; answered — quiet only while it stays the same */
function testSecondTimeWatchmanDisks(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $w = new WatchDisks($tmp = sys_get_temp_dir() . '/office-tests-watchagain-' . getmypid());
    $note = function (WatchDisks $w, int $t): void {
        foreach ($w->book as $i => $e) {
            $w->book[$i]['noted'] ??= $t;
        }
    };
    $w->round(diskstateIni('xfs-ok'), $now);
    $a = $w->round(diskstateIni('xfs-sb-gone'), $now + 300);
    $note($w, $now + 400);
    $b = $w->round(diskstateIni('xfs-sb-gone'), $now + 600);
    $w->round(diskstateIni('xfs-ok'), $now + 900);
    $c = $w->round(diskstateIni('xfs-sb-gone'), $now + 1200);
    same('second time disks: told; answered — quiet; repaired, broken again — told again', [['hw_unmount'], [], ['hw_unmount']], [$a[0], $b[0], $c[0]]);
    $note($w, $now + 1300);
    same('second time disks: … another disk in the same place, broken too: told', [['hw_unmount'], 'OTHER'],
        [(function () use ($w, $now): array {
            $w->st['disks']['mounted']['OTHER'] = ['n' => 'disk7', 'fs' => 'xfs', 't' => $now];
            return $w->round(diskstateIni('xfs-sb-gone', ['id' => 'OTHER', 'idSb' => 'OTHER']), $now + 1500)[0];
        })(), $w->last()['p']['id']]);
    $note($w, $now + 1600);
    $w->round(array_diff_key(diskstateIni('xfs-ok'), ['uso204v' => 1]), $now + 1800);
    same('second time disks: … taken out of Unraid: forgotten', [], array_keys($w->st['disks']['known']));

    $m = new WatchDisks("$tmp/m");
    $ini = watchDisksIni();
    $m->round($ini, $now, watchDisksPool('ok'));
    $a = $m->round($ini, $now + 300, watchDisksPool('data-dead'));
    $note($m, $now + 400);
    $b = $m->round($ini, $now + 600, watchDisksPool('data-dead'));
    $m->round($ini, $now + 900, watchDisksPool('ok'));
    $c = $m->round($ini, $now + 1200, watchDisksPool('data-dead'));
    same('second time disks: a pool\'s device: told; answered — quiet; well again and failed again — told again', [['hw_member'], [], ['hw_member']], [$a[0], $b[0], $c[0]]);
    // an older office in between drops the entries it doesn't know: not answered — booked again; answered — quiet, also once the book has forgotten it
    $o = new WatchDisks("$tmp/o");
    $o->round(diskstateIni('xfs-ok'), $now);
    $o->round(diskstateIni('xfs-sb-gone'), $now + 300);
    $o->book = [];
    $a = $o->round(diskstateIni('xfs-sb-gone'), $now + 600)[0];
    $note($o, $now + 700);
    $o->round(diskstateIni('xfs-sb-gone'), $now + 900);
    $o->book = [];
    same('second time disks: its entry gone from the book unanswered: booked again; answered: quiet', [['hw_unmount'], []], [$a, $o->round(diskstateIni('xfs-sb-gone'), $now + 91 * 86400)[0]]);
    // taken over anew (hired again): what is broken is never normal
    $m->book = [];
    same('second time disks: hired anew: booked again', ['hw_member'], $m->round($ini, $now + 1500, watchDisksPool('data-dead'), [], true)[0]);
    // the clock was ahead when he saw it first
    $u = new WatchDisks("$tmp/u");
    @mkdir("$tmp/u/block/sde1", 0700, true);
    file_put_contents("$tmp/u/block/sde1/size", '2097088');
    $u->round(diskstateIni('xfs-sb-gone'), $now + 86400 * 400);
    $a = $u->round(diskstateIni('xfs-sb-gone'), $now)[0];
    same('second time disks: a clock that was ahead holds it back ten minutes, not a year', [[], ['hw_unmount']], [$a, $u->round(diskstateIni('xfs-sb-gone'), $now + 600)[0]]);
    hardeningRm($tmp);
}
